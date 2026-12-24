<?php
declare(strict_types=1);

/**
 * Web installer.
 *
 * Flow:
 *   1. Environment checks
 *   2. Token gate -- prove filesystem access to the server. The one-file setup
 *      (setup/) hands the token over itself: steps 1 and 2 are then not seen
 *   3. Database details, connection test, write config/config.php
 *   4. Run migrations
 *   5. Create the first account and admin user
 *   6. Mail and scheduled work (B2 step 6): rewrite config/config.php with
 *      the 'mail' and 'cron' blocks, or skip mail; then lock
 *
 * The installer locks at step 6, not step 5. Someone who closes the tab after
 * step 5 comes back to step 6 (the token gate still applies); step 5 is not
 * offered again once an account exists.
 *
 * Destructive operations are NOT available here. Rollback lives in
 * bin/migrate.php, which needs shell access.
 *
 * Every link and form action here is relative ("?step=...", "themes/..."), so
 * the installer works in a subfolder install too (L830's installtest copy).
 */

$basePath = dirname(__DIR__);

require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Auth\LoginName;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Cron\CronConfig;
use Bfm\Core\Db\ConnectionFailed;
use Bfm\Core\Db\Schema\SchemaViolation;
use Bfm\Core\Install\DatabaseHelp;
use Bfm\Core\Install\InstallGuard;
use Bfm\Core\Install\Installer;
use Bfm\Core\Install\MailSetup;
use Bfm\Core\Install\Requirements;
use Bfm\Core\Mail\MailComposer;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\Engine;
use Bfm\Core\Template\ThemeResolver;

// The installer's own PHP session holds "token confirmed". Named per package
// folder and limited to this folder's URL, so two installers on one host name
// (the main copy and a subfolder copy) never share it: confirming one
// copy's token must not unlock the other (the P-7 reasoning, applied here).
session_name('bfm_install_' . substr(sha1(strtolower(str_replace('\\', '/', $basePath))), 0, 12));
session_set_cookie_params([
	'lifetime' => 0,
	'path'     => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/',
	'secure'   => !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off',
	'httponly' => true,
	'samesite' => 'Lax',
]);
ini_set('session.use_strict_mode', '1');
session_start();

$guard = new InstallGuard($basePath);
$installer = new Installer($basePath);

/** The last SMTP password typed at the mail step (never written back into the page). */
const BFM_INSTALL_SMTP_PASSWORD = 'bfm_install_smtp_password';

/** Escape for HTML output. Everything echoed goes through this. */
function e(?string $v): string
	{
	return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

// ---------------------------------------------------------------- locked out

if ($guard->isInstalled())
	{
	$dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
	$home = e($dir);
	http_response_code(403);
	render('Already installed', <<<HTML
        <p>This installation is complete and the installer is disabled.</p>
        <p><a class="btn" href="{$home}/">Go to the site</a></p>
        <p class="detail">To run the installer again, delete <code>config/installed.lock</code>
        on the server. Only do that if you intend to reinstall.</p>
    HTML);
	exit;
	}

$step = $_GET['step'] ?? 'checks';
$errors = [];
$notices = [];
$testResult = null;

// ------------------------------------------------- handed over by the setup

// The one-file setup's last button. No form code of ours can be in it, and none
// is needed: the token is a secret only the server's owner has, and a page that
// does not know it changes nothing here.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? null) === 'handover')
	{
	$token = $_POST['token'] ?? null;

	if (is_string($token) && $guard->verify($token))
		{
		$guard->authorize();
		$guard->remember();
		header('Cache-Control: no-store');
		header('Location: ?step=' . (Requirements::passed(Requirements::check($basePath)) ? 'database' : 'checks'), true, 303);
		exit;
		}

	$errors[] = 'The setup could not open the installer by itself, so it asks you for its token once.';
	$step = 'token';
	}

// -------------------------------------------------------------- POST routing

elseif ($_SERVER['REQUEST_METHOD'] === 'POST')
	{
	if (!$guard->checkCsrf($_POST['csrf'] ?? null))
		{
		$errors[] = 'This page was open for so long that your host forgot it. Nothing is lost: fill in what is missing, and press the button again.';
		$step = $_GET['step'] ?? 'checks';
		}
	else
		{
		$step = handlePost($_POST, $guard, $installer, $basePath, $errors, $notices, $testResult);
		}
	}

// Already proved, by this session or this browser's cookie: the first two steps
// are not gone through again on coming back, unless there is something to read.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($step === 'token' || !isset($_GET['step'])) && $guard->isAuthorized()
	&& Requirements::passed(Requirements::check($basePath)))
	{
	$step = 'database';
	}

// Every step past the token gate requires authorization.
if (!in_array($step, ['checks', 'token'], true) && !$guard->isAuthorized())
	{
	$errors[] = 'Confirm the installation token before continuing.';
	$step = 'token';
	}

// Steps 5 and 6 depend on whether the account exists: the admin step is not
// offered twice, and the mail step needs an account (it is the last step).
if ($step === 'admin' || $step === 'mail')
	{
	$hasAccount = accountExists($installer);

	if ($step === 'admin' && $hasAccount)
		{
		$notices[] = 'The account and its administrator already exist.';
		$step = 'mail';
		}
	elseif ($step === 'mail' && !$hasAccount)
		{
		$step = 'admin';
		}
	}

// ------------------------------------------------------------------ dispatch

switch ($step)
	{
	case 'token':
		renderTokenStep($guard, $errors);
		break;

	case 'database':
		renderDatabaseStep($guard, $installer, $basePath, $errors, $_POST);
		break;

	case 'migrate':
		renderMigrateStep($guard, $installer, $errors, $notices);
		break;

	case 'admin':
		renderAdminStep($guard, $errors, $_POST);
		break;

	case 'mail':
		renderMailStep($guard, $installer, $basePath, $errors, $notices, $_POST, $testResult);
		break;

	case 'done':
		renderDoneStep($notices);
		break;

	case 'checks':
	default:
		renderChecksStep($guard, $basePath, $errors);
		break;
	}

// =============================================================== POST handler

/**
 * @param array<string,mixed> $post
 * @param list<string> $errors
 * @param list<string> $notices
 * @param array{ok:bool, text:string}|null $testResult
 */
function handlePost(
	array $post,
	InstallGuard $guard,
	Installer $installer,
	string $basePath,
	array &$errors,
	array &$notices,
	?array &$testResult,
): string
	{
	$action = (string) ($post['action'] ?? '');

	if ($action === 'verify_token')
		{
		if ($guard->verify((string) ($post['token'] ?? '')))
			{
			$guard->authorize();
			$guard->remember();
			return 'database';
			}
		$errors[] = 'That token does not match. Re-read the file on the server and paste the whole value.';
		return 'token';
		}

	// Everything below needs the token confirmed; the dispatch check after
	// this function would catch it too, but no action should run first.
	if (!$guard->isAuthorized())
		{
		return 'token';
		}

	if ($action === 'use_existing')
		{
		$existing = $installer->existingConfig();

		if ($existing === null)
			{
			$errors[] = 'config/config.php could not be read.';
			return 'database';
			}

		try
			{
			$installer->testConnection([
				'host'     => (string) $existing['db']['host'],
				'port'     => (int) $existing['db']['port'],
				'database' => (string) $existing['db']['database'],
				'username' => (string) $existing['db']['username'],
				'password' => (string) $existing['db']['password'],
			]);
			}
		catch (ConnectionFailed $e)
			{
			$errors[] = DatabaseHelp::plain($e->getMessage(), ['host' => (string) $existing['db']['host'], 'port' => (int) $existing['db']['port'],
				'database' => (string) $existing['db']['database'], 'username' => (string) $existing['db']['username'], 'password' => '']);
			return 'database';
			}

		// An older config.php without an install id cannot boot the site
		// (B2, P-7). Add one now, keeping everything the installer manages.
		if (!is_string($existing['app']['install_id'] ?? null))
			{
			$settings = $installer->currentSettings();

			if ($settings !== null && !$installer->writeConfig($settings))
				{
				$errors[] = "config/config.php has no 'install_id' in its 'app' block and could not be "
					. "rewritten. Add 'install_id' => '" . $settings['install_id'] . "' there, then continue.";
				return 'database';
				}
			}

		return 'migrate';
		}

	if ($action === 'save_database')
		{
		$existing = $installer->existingConfig();

		// A blank password field means "keep what is already configured" rather
		// than "set an empty password". The existing value is never rendered
		// into the form, so blank is the only way to express "unchanged".
		$password = (string) ($post['password'] ?? '');
		if ($password === '' && $existing !== null)
			{
			$password = (string) $existing['db']['password'];
			}

		$db = [
			'host'     => trim((string) ($post['host'] ?? '')) ?: 'localhost',
			'port'     => (int) ($post['port'] ?? 0) ?: 3306,
			'database' => trim((string) ($post['database'] ?? '')),
			'username' => trim((string) ($post['username'] ?? '')),
			'password' => $password,
		];
		$appUrl = trim((string) ($post['app_url'] ?? '')) ?: Installer::detectAppUrl();

		try
			{
			$db = DatabaseHelp::connect($db, $basePath, $installer->testConnection(...));
			}
		catch (ConnectionFailed $e)
			{
			// Message is pre-sanitized by Connection::explain(); it never
			// contains the password.
			$errors[] = DatabaseHelp::plain($e->getMessage(), $db);
			return 'database';
			}

		$settings = Installer::settings($db, $appUrl, $existing);

		if (!$installer->writeConfig($settings))
			{
			$_SESSION['bfm_pending_config'] = Installer::configContents($settings);
			$errors[] = 'Could not write config/config.php. Create it manually with the '
				. 'content shown below, then continue.';
			return 'database';
			}

		unset($_SESSION['bfm_pending_config']);
		$notices[] = 'config/config.php written.';
		return 'migrate';
		}

	if ($action === 'run_migrations')
		{
		return 'migrate';
		}

	if ($action === 'create_admin')
		{
		if (accountExists($installer))
			{
			$notices[] = 'The account and its administrator already exist.';
			return 'mail';
			}

		$loginName = LoginName::normalize((string) ($post['login_name'] ?? ''));
		$contact = trim((string) ($post['contact_email'] ?? ''));
		$name = trim((string) ($post['display_name'] ?? ''));
		$pass = (string) ($post['password'] ?? '');
		$confirm = (string) ($post['password_confirm'] ?? '');
		$accountName = trim((string) ($post['account_name'] ?? '')) ?: 'My Account';
		$timezone = trim((string) ($post['timezone'] ?? 'UTC'));

		if (!LoginName::isValid($loginName))
			{
			$errors[] = 'The login name must look like an email address (name@something.something). '
				. 'It does not have to be a real mailbox.';
			}
		if ($contact !== '' && filter_var($contact, FILTER_VALIDATE_EMAIL) === false)
			{
			$errors[] = 'The contact address is not a valid email address. Leave it blank if you have none.';
			}
		if ($name === '')
			{
			$errors[] = 'Enter a display name.';
			}

		// Length is only one of several checks now -- see PasswordPolicy for why
		// a high length minimum is a weak proxy for strength.
		$policy = new PasswordPolicy();
		foreach ($policy->validate($pass, [
			'login'   => $loginName,
			'contact' => $contact,
			'name'    => $name,
			'account' => $accountName,
			'host'    => (string) ($_SERVER['HTTP_HOST'] ?? ''),
		]) as $problem)
			{
			$errors[] = $problem;
			}

		if ($pass !== $confirm)
			{
			$errors[] = 'The two passwords do not match.';
			}
		if (!in_array($timezone, timezone_identifiers_list(), true))
			{
			$errors[] = 'Choose a valid time zone.';
			}

		if ($errors !== [])
			{
			return 'admin';
			}

		try
			{
			$pdo = configuredPdo($installer);

			$installer->createAccountAndAdmin(
				$pdo,
				$accountName,
				$timezone,
				$loginName,
				$name,
				$pass,
				$contact !== '' ? $contact : null,
			);

			// The contact address, if any, is the natural place for the
			// mail step's test message.
			$_SESSION['bfm_install_contact'] = $contact;

			$notices[] = 'Account and administrator created. One more step: mail.';
			return 'mail';
			}
		catch (Throwable $e)
			{
			$errors[] = 'Could not create the account: ' . $e->getMessage();
			return 'admin';
			}
		}

	if ($action === 'mail_test' || $action === 'mail_save' || $action === 'mail_skip')
		{
		return handleMailPost($action, $post, $guard, $installer, $basePath, $errors, $notices, $testResult);
		}

	if ($action === 'finish_install')
		{
		// Only after the mail step's config.php could not be written and the
		// owner placed it by hand: check it before locking.
		$problem = checkFinalConfig($installer);

		if ($problem !== null)
			{
			$errors[] = $problem;
			return 'mail';
			}

		if (!$guard->lock())
			{
			$errors[] = 'The installer could not lock itself: config/installed.lock could not be written. Let the web server write to the config folder, then press the button again.';
			return 'mail';
			}

		unset($_SESSION['bfm_pending_config'], $_SESSION[BFM_INSTALL_SMTP_PASSWORD]);
		$notices[] = 'config/config.php checked. Installer locked.';
		return 'done';
		}

	return 'checks';
	}

/**
 * The mail step's three buttons.
 *
 * @param array<string,mixed> $post
 * @param list<string> $errors
 * @param list<string> $notices
 * @param array{ok:bool, text:string}|null $testResult
 */
function handleMailPost(
	string $action,
	array $post,
	InstallGuard $guard,
	Installer $installer,
	string $basePath,
	array &$errors,
	array &$notices,
	?array &$testResult,
): string
	{
	$settings = $installer->currentSettings();

	if ($settings === null)
		{
		$errors[] = 'config/config.php could not be read. Complete the database step first.';
		return 'database';
		}

	if (!accountExists($installer))
		{
		return 'admin';
		}

	if ($action === 'mail_skip')
		{
		$settings['mail'] = MailSetup::skipped();
		$cron = (string) ($post['cron_mode'] ?? 'bfm');
		$settings['cron'] = in_array($cron, CronConfig::MODES, true) ? $cron : 'bfm';

		return writeFinalConfig($installer, $guard, $settings, $errors, $notices,
			'Mail skipped. Password reset by email stays off until mail is set up in config/config.php.');
		}

	$held = (string) ($_SESSION[BFM_INSTALL_SMTP_PASSWORD] ?? '');
	$form = MailSetup::fromForm($post, $held, $settings['app_url'], MailSetup::mailAvailable());

	// Keep a typed password for the next press, even if something else on the
	// form was wrong. Cleared once the installer finishes.
	if (is_string($post['smtp_password'] ?? null) && $post['smtp_password'] !== '')
		{
		$_SESSION[BFM_INSTALL_SMTP_PASSWORD] = $post['smtp_password'];
		}

	if ($form['errors'] !== [])
		{
		array_push($errors, ...$form['errors']);
		return 'mail';
		}

	/** @var MailConfig $mailConfig */
	$mailConfig = $form['config'];

	if ($action === 'mail_test')
		{
		$to = trim((string) ($post['test_to'] ?? ''));

		if ($to === '')
			{
			$errors[] = 'Type an address to send the test message to.';
			return 'mail';
			}

		try
			{
			$engine = new Engine(
				new ThemeResolver($basePath, $settings['theme']),
				new Compiler(),
				$basePath . '/storage/cache/templates',
			);

			$testResult = MailSetup::sendTest(
				$mailConfig,
				new MailComposer($engine, $mailConfig->fromName, $settings['app_url']),
				$to,
			);
			}
		catch (Throwable $e)
			{
			// A broken mail template or an unwritable template cache: say
			// what, never a trace.
			$testResult = ['ok' => false, 'text' => 'The test message could not be built: ' . $e->getMessage()];
			}

		return 'mail';
		}

	// mail_save
	$settings['mail'] = $form['mail'];
	$settings['cron'] = $form['cron'];

	return writeFinalConfig($installer, $guard, $settings, $errors, $notices, 'Mail settings saved.');
	}

/**
 * Writes the finished config.php and locks the installer, or, when the file
 * cannot be written, shows its text for the owner to place by hand.
 *
 * @param array<string,mixed> $settings
 * @param list<string> $errors
 * @param list<string> $notices
 */
function writeFinalConfig(
	Installer $installer,
	InstallGuard $guard,
	array $settings,
	array &$errors,
	array &$notices,
	string $doneMessage,
): string
	{
	if (!$installer->writeConfig($settings))
		{
		$_SESSION['bfm_pending_config'] = Installer::configContents($settings);
		$errors[] = 'Could not write config/config.php. Replace its contents with the text shown '
			. 'below, then press "Finish installation".';
		return 'mail';
		}

	$problem = checkFinalConfig($installer);

	if ($problem !== null)
		{
		$errors[] = $problem;
		return 'mail';
		}

	if (!$guard->lock())
		{
		$errors[] = 'The installer could not lock itself: config/installed.lock could not be written. Let the web server write to the config folder, then press the button again.';
		return 'mail';
		}

	unset($_SESSION['bfm_pending_config'], $_SESSION[BFM_INSTALL_SMTP_PASSWORD]);

	$notices[] = $doneMessage;
	$notices[] = 'Installer locked.';
	return 'done';
	}

/**
 * Checks config.php the way the site will at boot. Null when it is usable.
 */
function checkFinalConfig(Installer $installer): ?string
	{
	$config = $installer->existingConfig();

	if ($config === null)
		{
		return 'config/config.php could not be read.';
		}

	try
		{
		AuthCookies::configure($config);
		MailConfig::fromConfig($config);
		CronConfig::fromConfig($config);
		}
	catch (Throwable $e)
		{
		return 'config/config.php is not usable yet: ' . $e->getMessage();
		}

	if (!isset($config['mail']))
		{
		return "config/config.php has no 'mail' block yet.";
		}

	return null;
	}

/** A connection from the config.php already written. */
function configuredPdo(Installer $installer): PDO
	{
	$config = $installer->existingConfig();

	if ($config === null)
		{
		throw new RuntimeException('config/config.php could not be read.');
		}

	return $installer->testConnection([
		'host'     => (string) $config['db']['host'],
		'port'     => (int) $config['db']['port'],
		'database' => (string) $config['db']['database'],
		'username' => (string) $config['db']['username'],
		'password' => (string) $config['db']['password'],
	]);
	}

/** False when there is no database yet, or no account in it. */
function accountExists(Installer $installer): bool
	{
	try
		{
		return $installer->hasAccounts(configuredPdo($installer));
		}
	catch (Throwable)
		{
		return false;
		}
	}

// ==================================================================== screens

/** @param list<string> $errors */
function renderChecksStep(InstallGuard $guard, string $basePath, array $errors): void
	{
	$results = Requirements::check($basePath);
	$passed = Requirements::passed($results);

	$rows = '';
	foreach ($results as $r)
		{
		$icon = $r['ok'] ? '&#10003;' : ($r['fatal'] ? '&#10007;' : '!');
		$cls = $r['ok'] ? 'ok' : ($r['fatal'] ? 'bad' : 'warn');
		$rows .= '<tr class="' . $cls . '"><td class="mark">' . $icon . '</td><td>'
			. e($r['label']) . '</td><td class="detail">' . e($r['detail']) . '</td></tr>';
		}

	$next = $passed
		? '<p><a class="btn" href="?step=token">Continue</a></p>'
		: '<p class="bad">Resolve the items marked &#10007; before continuing, then reload.</p>';

	if ($passed && Requirements::hasWarnings($results))
		{
		$next = '<p class="warn">The lines marked ! do not stop you. Each says what it means.</p>'
			. $next;
		}

	// Without public/.htaccess only the installer opens, and every page of the finished site is "not found". Only the
	// browser can tell: an address that is no file comes back here when the file is read, and is a 404 when it is not.
	$rewrite = '<div id="no-rewrite" hidden><ul class="errors"><li><strong>This web server does not read the site\'s .htaccess file.</strong>
        The installer would run, but no other page of the site would open. Put this right first, then load this page again.<br>
        On hosting, ask the help desk: &ldquo;Please allow .htaccess files with mod_rewrite for this address (AllowOverride All).&rdquo;<br>
        On your own Apache server: AllowOverride All for the public folder, and a2enmod rewrite.</li></ul></div>
        <script>
        fetch("rewrite-check", {cache: "no-store"}).then(function (r) {
          if (r.status === 404) { document.getElementById("no-rewrite").hidden = false; }
        }).catch(function () {});
        </script>';

	render('Requirements', errorBlock($errors) . $rewrite
		. '<table class="checks">' . $rows . '</table>' . $next);
	}

/** @param list<string> $errors */
function renderTokenStep(InstallGuard $guard, array $errors): void
	{
	try
		{
		$path = $guard->ensureToken();
		}
	catch (RuntimeException $e)
		{
		render('Requirements', errorBlock([$e->getMessage()]));
		return;
		}

	render('Confirm you control this server', errorBlock($errors) . '
        <p>This makes sure that the site is yours, and not a stranger\'s who found this page first.
        The installer has written a line of letters and numbers, its token, into this file on your host:</p>
        <p><code>' . e($path) . '</code></p>
        <p>Open the file, for example with your host\'s File Manager, copy the line and paste it here.
        Never send it to anyone.</p>
        <form method="post" action="?step=token">
            ' . csrfField($guard) . '
            <input type="hidden" name="action" value="verify_token">
            <label>Token
                <input type="text" name="token" autocomplete="off" spellcheck="false" required autofocus>
            </label>
            <button class="btn" type="submit">Confirm</button>
        </form>');
	}

/**
 * @param list<string> $errors
 * @param array<string,mixed> $post
 */
function renderDatabaseStep(InstallGuard $guard, Installer $installer, string $basePath, array $errors, array $post): void
	{
	$existing = $installer->existingConfig();

	// Values already on file win over blank form fields; the password is never
	// among them -- see below.
	$v = static function (string $k, string $default = '') use ($post, $existing): string
		{
		if (isset($post[$k]) && $post[$k] !== '')
			{
			return e((string) $post[$k]);
			}
		if ($existing !== null && isset($existing['db'][$k]))
			{
			return e((string) $existing['db'][$k]);
			}
		return e($default);
		};

	$found = '';
	if ($existing !== null)
		{
		$found = '<ul class="notices"><li>Found an existing <code>config/config.php</code> '
			. '(database <code>' . e((string) $existing['db']['database']) . '</code> on '
			. '<code>' . e((string) $existing['db']['host']) . '</code>). '
			. 'The fields below are filled in from it.</li></ul>
            <form method="post" action="?step=database">
                ' . csrfField($guard) . '
                <input type="hidden" name="action" value="use_existing">
                <button class="btn" type="submit">Use this configuration</button>
            </form>
            <hr>
            <p class="detail">Or change it:</p>';
		}

	// The site URL is derived from the request rather than typed. Shown for
	// confirmation because HTTP_HOST is client-supplied and a reverse proxy or
	// TLS terminator can make the detected value wrong.
	$detectedUrl = Installer::detectAppUrl();
	$appUrl = e((string) ($post['app_url'] ?? ($existing['app']['url'] ?? $detectedUrl)));

	$passwordNote = $existing !== null
		? 'Leave blank to keep the configured password.'
		: '';

	// Three things to type. The rest is right as it is on nearly every host, and
	// opens by itself when it is not what the page suggests.
	$more = $v('host', 'localhost') !== 'localhost' || $v('port', '3306') !== '3306' || $appUrl !== e($detectedUrl)
		|| array_filter($errors, static fn (string $t): bool => str_contains($t, 'More settings')) !== [];

	render('Database', errorBlock($errors) . pendingConfigBlock() . $found
		. ($existing === null ? DatabaseHelp::steps(DatabaseHelp::host($basePath), $errors === []) . '<h2>Then type it here</h2>' : '') . '
        <form method="post" action="?step=database">
            ' . csrfField($guard) . '
            <input type="hidden" name="action" value="save_database">
            <label>Database name <input type="text" name="database" value="' . $v('database') . '" required
                autocomplete="off" autocapitalize="none" spellcheck="false"></label>
            <label>User name <input type="text" name="username" value="' . $v('username') . '" required
                autocomplete="off" autocapitalize="none" spellcheck="false">
                <span class="detail">The database user you made, not your login for the control panel.</span></label>
            <label>Password <input type="password" name="password" autocomplete="new-password" data-password-toggle>
                <span class="detail">' . ($passwordNote !== '' ? e($passwordNote) : 'The database user\'s password.') . '</span></label>
            <p class="detail">Your site\'s address will be <strong id="site-address">' . $appUrl . '</strong>. Not right? Change it under More settings.</p>
            <details class="block"' . ($more ? ' open' : '') . '>
            <summary>More settings</summary>
            <p class="detail">Leave these as they are, unless your host told you otherwise.</p>
            <label>Host <input type="text" name="host" value="' . $v('host', 'localhost') . '"
                autocomplete="off" autocapitalize="none" spellcheck="false">
                <span class="detail">Where the database is. On most hosts: localhost.</span></label>
            <label>Port <input type="number" name="port" value="' . $v('port', '3306') . '"></label>
            <label>Site address <input type="url" name="app_url" value="' . $appUrl . '">
                <span class="detail">Your site\'s address. Change it only if people will reach the site
                by another address than the one you see above this page now.</span></label>
            </details>
            <button class="btn" type="submit">Test connection and continue</button>
        </form>
        <p class="detail">The installer makes the tables in the database, not the database itself.</p>
        <script>
        (function () {
          var field = document.querySelector("[name=app_url]"), shown = document.getElementById("site-address");
          // Behind some proxies this server does not know that the page came by https. The browser does.
          if (location.protocol === "https:" && field.value.indexOf("http://" + location.host) === 0) {
            field.value = "https" + field.value.slice(4);
          }
          function show() { shown.textContent = field.value; }
          field.addEventListener("input", show);
          show();
        })();
        </script>');
	}

/**
 * @param list<string> $errors
 * @param list<string> $notices
 */
function renderMigrateStep(InstallGuard $guard, Installer $installer, array $errors, array $notices): void
	{
	$body = noticeBlock($notices);

	try
		{
		$pdo = configuredPdo($installer);

		$result = $installer->migrate($pdo);
		$platform = $result['platform'];

		$body .= '<p class="detail">Server: ' . e($platform->describe())
			. '<br>PHP: ' . e(PHP_VERSION) . '</p>';

		if (($warning = $platform->versionWarning()) !== null)
			{
			$body .= '<p class="warn">' . e($warning) . '</p>';
			}

		if ($result['ran'] === [])
			{
			$body .= '<p>Schema is already up to date.</p>';
			}
		else
			{
			$body .= '<ul>';
			foreach ($result['ran'] as $name)
				{
				$body .= '<li>' . e($name) . '</li>';
				}
			$body .= '</ul>';
			}

		$body .= '<p><a class="btn" href="?step=admin">Continue</a></p>';
		}
	catch (SchemaViolation $e)
		{
		$body .= errorBlock(['Schema violation: ' . $e->getMessage()]);
		}
	catch (ConnectionFailed $e)
		{
		$body .= errorBlock([$e->getMessage()]);
		}
	catch (Throwable $e)
		{
		// Never render a trace to the browser.
		$body .= errorBlock(['Migration failed: ' . $e->getMessage()]);
		}

	render('Create tables', errorBlock($errors) . $body);
	}

/**
 * Time zone picker.
 *
 * Three things going on:
 *
 * 1. Grouped by region with the current UTC offset shown, because "UTC+05:45"
 *    is how people recognize their zone, not "Asia/Kathmandu".
 * 2. A filter box that rebuilds the option list as you type. Filtering by
 *    hiding <option> elements does not work in Safari, so the select is
 *    repopulated from an array instead.
 * 3. The browser's own zone is detected and preselected, which for most people
 *    means never touching the field.
 *
 * Works without JavaScript: you get a plain grouped select. The filter box is
 * added by script only if script runs, so it can never become a dead input.
 */
function timezoneField(string $selected = 'UTC'): string
	{
	$groups = [];

	foreach (timezone_identifiers_list() as $tz)
		{
		$zone = new DateTimeZone($tz);
		$offset = $zone->getOffset(new DateTimeImmutable('now', $zone));

		$sign = $offset < 0 ? '-' : '+';
		$abs = abs($offset);
		$label = sprintf(
			'%s (UTC%s%02d:%02d)',
			str_replace('_', ' ', $tz),
			$sign,
			intdiv($abs, 3600),
			intdiv($abs % 3600, 60),
		);

		$region = str_contains($tz, '/') ? strstr($tz, '/', true) : 'Other';
		$groups[$region][$tz] = $label;
		}

	ksort($groups);

	$html = '';
	foreach ($groups as $region => $zones)
		{
		$html .= '<optgroup label="' . e($region) . '">';
		foreach ($zones as $tz => $label)
			{
			$sel = $tz === $selected ? ' selected' : '';
			$html .= '<option value="' . e($tz) . '"' . $sel . '>' . e($label) . '</option>';
			}
		$html .= '</optgroup>';
		}

	return '
    <label for="tz-filter">Time zone
      <input type="text" id="tz-filter" placeholder="Type to search, e.g. Chicago or +05:30"
             autocomplete="off" spellcheck="false" hidden>
    </label>
    <select name="timezone" id="tz-select" size="1" required>' . $html . '</select>
    <p class="detail" id="tz-hint"></p>

    <script>
    (function () {
      var select = document.getElementById("tz-select");
      var filter = document.getElementById("tz-filter");
      var hint   = document.getElementById("tz-hint");
      if (!select || !filter) { return; }

      // Snapshot the full list before any filtering touches the DOM.
      var all = [];
      Array.prototype.forEach.call(select.querySelectorAll("optgroup"), function (group) {
        Array.prototype.forEach.call(group.querySelectorAll("option"), function (option) {
          all.push({ region: group.label, value: option.value, label: option.textContent });
        });
      });

      // Preselect whatever the browser thinks we are in. Most people stop here.
      // Q5 (2026-12-11): the hint keeps a "Use it" button, so the detected
      // zone is one click away again after a search changed the choice.
      var detected = null;
      try { detected = Intl.DateTimeFormat().resolvedOptions().timeZone; } catch (e) {}
      if (detected && all.some(function (z) { return z.value === detected; })) {
        select.value = detected;
        hint.textContent = "Detected from your browser: " + detected.replace(/_/g, " ") + ". ";
        var use = document.createElement("button");
        use.type = "button";
        use.className = "btn btn-quiet";
        use.textContent = "Use it";
        use.addEventListener("click", function () {
          filter.value = "";
          repopulate("");
          select.value = detected;
          select.focus();
        });
        hint.appendChild(use);
      }

      filter.hidden = false;

      function repopulate(term) {
        var needle = term.toLowerCase().replace(/_/g, " ");
        var keep = select.value;
        var groups = {};

        all.forEach(function (zone) {
          if (needle && zone.label.toLowerCase().indexOf(needle) === -1) { return; }
          (groups[zone.region] = groups[zone.region] || []).push(zone);
        });

        select.textContent = "";

        Object.keys(groups).forEach(function (region) {
          var group = document.createElement("optgroup");
          group.label = region;
          groups[region].forEach(function (zone) {
            var option = document.createElement("option");
            option.value = zone.value;
            option.textContent = zone.label;
            group.appendChild(option);
          });
          select.appendChild(group);
        });

        // Keep the current choice if it survived the filter, otherwise take the
        // first match so the field is never left without a value.
        if (Array.prototype.some.call(select.options, function (o) { return o.value === keep; })) {
          select.value = keep;
        } else if (select.options.length) {
          select.selectedIndex = 0;
        }

        select.size = select.options.length > 1 && needle ? Math.min(8, select.options.length) : 1;
      }

      filter.addEventListener("input", function () { repopulate(filter.value); });

      // Enter in the filter box should not submit the form mid-search.
      filter.addEventListener("keydown", function (event) {
        if (event.key === "Enter") { event.preventDefault(); select.focus(); }
      });

      // Q5 A (2026-12-11): picking from the open list (a click on a zone, or
      // Enter on it) closes the list to one line showing the choice and clears
      // the search, so the pick is visibly made. A click on the scroll bar of
      // the list is not a pick (its target is the select, not an option).
      function choose() {
        filter.value = "";
        repopulate("");
        select.focus();
      }
      select.addEventListener("click", function (event) {
        if (select.size > 1 && event.target && event.target.tagName === "OPTION") { choose(); }
      });
      select.addEventListener("keydown", function (event) {
        if (event.key === "Enter" && select.size > 1) { event.preventDefault(); choose(); }
      });
    })();
    </script>';
	}

/**
 * @param list<string> $errors
 * @param array<string,mixed> $post
 */
function renderAdminStep(InstallGuard $guard, array $errors, array $post): void
	{
	$v = static fn (string $k, string $default = ''): string
		=> e((string) ($post[$k] ?? $default));

	render('Administrator', errorBlock($errors) . '
        <form method="post" action="?step=admin">
            ' . csrfField($guard) . '
            <input type="hidden" name="action" value="create_admin">
            <label>Account name <input type="text" name="account_name" value="' . $v('account_name', 'My Account') . '" required></label>
            ' . timezoneField((string) ($post['timezone'] ?? 'UTC')) . '
            <hr>
            <label>Your name <input type="text" name="display_name" value="' . $v('display_name') . '" required></label>
            <label>Login name <input type="text" name="login_name" value="' . $v('login_name') . '" required
                autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="' . LoginName::MAX_LENGTH . '">
                <span class="detail">Shaped like an email address, but it does not have to be
                a real one &mdash; <code>you@family.home</code> works. Nothing is ever sent to it.</span></label>
            <label>Contact email (optional) <input type="email" name="contact_email" value="' . $v('contact_email') . '"
                autocomplete="email">
                <span class="detail">Where password-reset and notice mail will go. You can add it later.</span></label>
            <label>Password <input type="password" name="password" autocomplete="new-password" required minlength="' . PasswordPolicy::MINIMUM_LENGTH . '" data-password-toggle></label>
            <label>Confirm password <input type="password" name="password_confirm" autocomplete="new-password" required minlength="' . PasswordPolicy::MINIMUM_LENGTH . '" data-password-toggle></label>
            <button class="btn" type="submit">Create and continue</button>
        </form>
        <p class="detail">At least ' . PasswordPolicy::MINIMUM_LENGTH . ' characters. No
        upper/lower/digit/symbol requirements &mdash; those push people toward
        predictable patterns. Passwords found on breach lists, or built from your
        name or login name, are rejected. Stored with Argon2id where available.</p>');
	}

/**
 * Step 6: mail and scheduled work (B2 plan section 9).
 *
 * @param list<string> $errors
 * @param list<string> $notices
 * @param array<string,mixed> $post
 * @param array{ok:bool, text:string}|null $testResult
 */
function renderMailStep(
	InstallGuard $guard,
	Installer $installer,
	string $basePath,
	array $errors,
	array $notices,
	array $post,
	?array $testResult,
): void
	{
	$settings = $installer->currentSettings();

	if ($settings === null)
		{
		render('Mail', errorBlock(['config/config.php could not be read. Go back to the database step.'])
			. '<p><a class="btn" href="?step=database">Database step</a></p>');
		return;
		}

	$saved  = is_array($settings['mail']) ? $settings['mail'] : [];
	$savedS = is_array($saved['smtp'] ?? null) ? $saved['smtp'] : [];
	// Only this step's own buttons count as "posted": arriving from the
	// admin step's form (action create_admin) must show the defaults, not
	// that form's missing fields as blanks (found U1 Part 7, 12-04).
	$posted = in_array($post['action'] ?? null, ['mail_test', 'mail_save', 'mail_skip'], true);

	// A posted form shows what was typed; otherwise what config.php holds;
	// otherwise the defaults.
	$val = static function (string $field, mixed $fromConfig, string $default = '') use ($post, $posted): string
		{
		if ($posted)
			{
			return is_string($post[$field] ?? null) ? $post[$field] : '';
			}
		return is_scalar($fromConfig) && (string) $fromConfig !== '' ? (string) $fromConfig : $default;
		};

	$from       = $val('mail_from', $saved['from'] ?? null, MailSetup::defaultFrom($settings['app_url']));
	$fromName   = $val('mail_from_name', $saved['from_name'] ?? null, 'BlueFusionMetrics');
	$host       = $val('smtp_host', $savedS['host'] ?? null);
	$port       = $val('smtp_port', $savedS['port'] ?? null, '587');
	$encryption = $val('smtp_encryption', $savedS['encryption'] ?? null, 'tls');
	$username   = $val('smtp_username', $savedS['username'] ?? null);
	$cafile     = $val('smtp_cafile', $savedS['cafile'] ?? null);
	$noVerify   = $posted ? (($post['smtp_no_verify'] ?? '') === '1') : (($savedS['verify_peer'] ?? true) === false);
	$cron       = $val('cron_mode', $settings['cron'], 'bfm');
	$testTo     = $val('test_to', $_SESSION['bfm_install_contact'] ?? null);

	$held = (string) ($_SESSION[BFM_INSTALL_SMTP_PASSWORD] ?? '') !== '';

	$mailOk = MailSetup::mailAvailable();

	$encOptions = '';
	foreach ([
		'tls'  => 'STARTTLS (usually port 587)',
		'ssl'  => 'Encrypted from the start (usually port 465)',
		'none' => 'No encryption (only for a mail server on this same machine)',
	] as $value => $label)
		{
		$encOptions .= '<option value="' . e($value) . '"' . ($encryption === $value ? ' selected' : '') . '>'
			. e($label) . '</option>';
		}

	$result = '';
	if ($testResult !== null)
		{
		$result = $testResult['ok']
			? '<ul class="notices"><li>' . e($testResult['text']) . '</li></ul>'
			: '<ul class="errors"><li>' . e($testResult['text']) . '</li></ul>';
		}

	$pending = pendingConfigBlock();
	if ($pending !== '')
		{
		$pending .= '<form method="post" action="?step=mail">' . csrfField($guard) . '
            <input type="hidden" name="action" value="finish_install">
            <button class="btn" type="submit">Finish installation</button>
            </form><hr>';
		}

	render('Mail and scheduled work', errorBlock($errors) . noticeBlock($notices) . $pending . '
        <p>The site sends mail for password reset links, contact-address confirmations
        and security notices. There are two ways to send it:</p>
        <ul class="ways">
          <li><strong>PHP&rsquo;s mail()</strong> needs no setup, but mail sent this way often
            lands in spam. ' . ($mailOk
				? '<span class="ok-text">Available on this server.</span>'
				: '<span class="bad-text">Switched off on this server: use SMTP, or skip for now.</span>') . '</li>
          <li><strong>SMTP</strong> uses a real mailbox&rsquo;s server, user name and password,
            and delivers reliably. With SMTP details, SMTP is tried first and mail() only
            if SMTP fails.</li>
        </ul>

        <form method="post" action="?step=mail" id="mail-form">
            ' . csrfField($guard) . '

            <fieldset><legend>Sender</legend>
            <label>From address <input type="email" name="mail_from" value="' . e($from) . '" required autocomplete="off">
                <span class="detail">Mail comes from this address. People cannot usefully reply
                to it, so a noreply@ address is normal.</span></label>
            <label>From name <input type="text" name="mail_from_name" value="' . e($fromName) . '" maxlength="100"></label>
            </fieldset>

            <details class="block"' . ($host !== '' ? ' open' : '') . '>
            <summary>Add SMTP details (recommended)</summary>
            <p class="detail">Leave the server blank to use mail() only.</p>
            <label>SMTP server <input type="text" name="smtp_host" value="' . e($host) . '"
                placeholder="smtp.example.com" autocomplete="off" spellcheck="false" autocapitalize="none"></label>
            <label>Encryption <select name="smtp_encryption" id="smtp-encryption">' . $encOptions . '</select></label>
            <label>Port <input type="number" name="smtp_port" id="smtp-port" value="' . e($port) . '" min="1" max="65535"></label>
            <label>User name <input type="text" name="smtp_username" value="' . e($username) . '"
                autocomplete="off" spellcheck="false" autocapitalize="none">
                <span class="detail">Often the mailbox&rsquo;s full address. Leave blank if the
                server needs no login.</span></label>
            <label>Password <input type="password" name="smtp_password" autocomplete="new-password" data-password-toggle>
                <span class="detail">' . ($held
					? 'The password you typed before is kept. Leave this blank to use it again.'
					: 'Stored in config/config.php, which only the server can read.') . '</span></label>

            <details class="block">
            <summary>Certificate checking</summary>
            <p class="detail">The mail server&rsquo;s certificate is always checked, which proves
            the site is talking to the real server before it sends the password. If the check
            fails on a server you know is right, this host lacks a list of trusted certificate
            authorities. Download one (cacert.pem from curl.se/docs/caextract.html), put it on
            the server, and give its full path here.</p>
            <label>Certificate list file <input type="text" name="smtp_cafile" value="' . e($cafile) . '"
                placeholder="/home/you/cacert.pem" autocomplete="off" spellcheck="false"></label>
            <label class="check"><input type="checkbox" name="smtp_no_verify" value="1"' . ($noVerify ? ' checked' : '') . '>
                Do not check the certificate (last resort)</label>
            <p class="warn">With checking off, anyone able to sit between this site and the mail
            server can pretend to be it, read every message, and collect the SMTP password.
            Every mail error will say that checking is off.</p>
            </details>
            </details>

            <fieldset><legend>Scheduled work</legend>
            <p class="detail">Queued mail and hourly cleanup run in the background. Mail
            someone is waiting for, like a reset link, is sent at once either way.</p>
            <label class="check"><input type="radio" name="cron_mode" value="bfm"' . ($cron !== 'server' ? ' checked' : '') . '>
                BFM Cron (recommended): open pages start it in the background. Nothing to set up.</label>
            <label class="check"><input type="radio" name="cron_mode" value="server"' . ($cron === 'server' ? ' checked' : '') . '>
                The server&rsquo;s own cron, every minute. Add this line to the crontab:</label>
            <pre>' . e(MailSetup::cronLine($basePath)) . '</pre>
            <p class="detail">On Windows, use Task Scheduler to run the same command every minute.</p>
            </fieldset>

            <fieldset><legend>Test</legend>
            ' . $result . '
            <label>Send a test message to <input type="email" name="test_to" value="' . e($testTo) . '" autocomplete="email"></label>
            <button class="btn btn-quiet" type="submit" name="action" value="mail_test">Send a test message</button>
            <p class="detail">Sent at once with the settings above, before anything is saved.
            With SMTP details it tries SMTP alone, so a broken SMTP setup shows here instead of
            being covered by mail().</p>
            </fieldset>

            <hr>
            <button class="btn" type="submit" name="action" value="mail_save">Save and finish</button>
            <button class="btn btn-quiet" type="submit" name="action" value="mail_skip" formnovalidate>Skip: set up mail later</button>
            <p class="detail">Skipping turns password reset by email off. Mail can be set up later
            in config/config.php (config.sample.php explains every setting).</p>
        </form>

        <script>
        (function () {
          // Changing the encryption moves the port between the usual numbers,
          // unless someone typed another one.
          var enc = document.getElementById("smtp-encryption");
          var port = document.getElementById("smtp-port");
          if (!enc || !port) { return; }
          var usual = { tls: "587", ssl: "465" };
          enc.addEventListener("change", function () {
            if (usual[enc.value] && (port.value === "" || port.value === "587" || port.value === "465")) {
              port.value = usual[enc.value];
            }
          });
        })();
        </script>');
	}

/** @param list<string> $notices */
function renderDoneStep(array $notices): void
	{
	$dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');

	render('Installed', noticeBlock($notices) . '
        <p>Installation is complete and the installer has locked itself.</p>
        <p><a class="btn" href="' . e($dir) . '/">Go to the site</a></p>
        <p class="detail">For good measure, delete <code>public/install.php</code> from
        the server. The lock file makes it inert, but removing it entirely is better.</p>');
	}

// ==================================================================== helpers

function csrfField(InstallGuard $guard): string
	{
	return '<input type="hidden" name="csrf" value="' . e($guard->csrfToken()) . '">';
	}

/** The config.php text to place by hand, when the installer could not write it. */
function pendingConfigBlock(): string
	{
	if (empty($_SESSION['bfm_pending_config']))
		{
		return '';
		}

	return '<p>Create <code>config/config.php</code> containing exactly:</p><pre>'
		. e((string) $_SESSION['bfm_pending_config']) . '</pre>';
	}

/** @param list<string> $errors */
function errorBlock(array $errors): string
	{
	if ($errors === [])
		{
		return '';
		}
	$items = '';
	foreach ($errors as $error)
		{
		$items .= '<li>' . nl2br(e($error)) . '</li>';
		}
	return '<ul class="errors">' . $items . '</ul>';
	}

/** @param list<string> $notices */
function noticeBlock(array $notices): string
	{
	if ($notices === [])
		{
		return '';
		}
	$items = '';
	foreach ($notices as $notice)
		{
		$items .= '<li>' . e($notice) . '</li>';
		}
	return '<ul class="notices">' . $items . '</ul>';
	}

function render(string $title, string $body): void
	{
	header('Content-Type: text/html; charset=utf-8');
	header('X-Robots-Tag: noindex, nofollow');
	header('Referrer-Policy: no-referrer');
	header('Cache-Control: no-store');
	// from PHP too: not every host sends public/.htaccess's headers
	header('X-Frame-Options: DENY');
	header("Content-Security-Policy: frame-ancestors 'none'");
	header('X-Content-Type-Options: nosniff');

	echo '<!doctype html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>' . e($title) . ' &mdash; BlueFusionMetrics installer</title>
    <link rel="stylesheet" href="themes/default/css/tokens.css">
    <link rel="stylesheet" href="themes/default/css/password-field.css">
    <style>
      :root { --ink:#1b1f24; --muted:#5b6470; --line:#dfe3e8; --bad:#b3261e; --warn:#8a6100; --ok:#1a7f37; --accent:#1f4e79; }
      * { box-sizing:border-box; }
      body { margin:0; padding:2.5rem 1.25rem; font:16px/1.55 system-ui,-apple-system,Segoe UI,sans-serif; color:var(--ink); background:#f6f7f9; }
      main { max-width:44rem; margin:0 auto; background:#fff; border:1px solid var(--line); border-radius:6px; padding:1.75rem 2rem; }
      h1 { margin:0 0 1.25rem; font-size:1.4rem; letter-spacing:-0.01em; }
      h2 { margin:1.4rem 0 0.6rem; font-size:1.12rem; }
      ol { padding-left:1.4rem; } ol li { margin-bottom:0.5rem; }
      p.say { background:#eef4fd; border:1px solid #b4cdf0; border-radius:4px; padding:0.7rem 0.9rem; }
      code { background:#f0f2f5; padding:0.1em 0.35em; border-radius:3px; font-size:0.9em; word-break:break-all; }
      pre { background:#f0f2f5; padding:1rem; overflow:auto; border-radius:4px; font-size:0.82rem; }
      label { display:block; margin:0 0 0.9rem; font-weight:600; font-size:0.9rem; }
      label.check { display:flex; gap:0.55rem; align-items:flex-start; font-weight:400; }
      label.check input { display:inline-block; width:auto; margin:0.3rem 0 0; flex:none; }
      input, select { display:block; width:100%; margin-top:0.3rem; padding:0.55rem 0.65rem; font:inherit; font-weight:400; border:1px solid var(--line); border-radius:4px; background:#fff; }
      input:focus, select:focus { outline:2px solid var(--accent); outline-offset:1px; }
      fieldset { border:1px solid var(--line); border-radius:4px; margin:0 0 1.25rem; padding:0.9rem 1rem 0.2rem; }
      legend { font-weight:700; padding:0 0.35rem; }
      details.block { border:1px solid var(--line); border-radius:4px; margin:0 0 1.25rem; padding:0.6rem 1rem 0.2rem; }
      details.block > summary { cursor:pointer; font-weight:700; margin-bottom:0.6rem; }
      ul.ways li { margin-bottom:0.4rem; }
      .ok-text { color:var(--ok); } .bad-text { color:var(--bad); }
      .btn { display:inline-block; margin-top:0.6rem; padding:0.6rem 1.15rem; background:var(--accent); color:#fff; border:0; border-radius:4px; font:inherit; text-decoration:none; cursor:pointer; }
      .btn-quiet { background:#fff; color:var(--accent); border:1px solid var(--accent); }
      table.checks { width:100%; border-collapse:collapse; margin-bottom:1.25rem; }
      table.checks td { padding:0.45rem 0.5rem; border-bottom:1px solid var(--line); vertical-align:top; }
      #tz-filter { margin-bottom:0.4rem; }
      #tz-hint { margin:0.4rem 0 1rem; min-height:1.2em; }
      td.mark { width:1.5rem; font-weight:700; }
      tr.ok td.mark { color:var(--ok); } tr.bad td.mark { color:var(--bad); } tr.warn td.mark { color:var(--warn); }
      .detail, td.detail { color:var(--muted); font-size:0.86rem; font-weight:400; }
      .warn { color:var(--warn); }
      ul.errors, ul.notices { margin:0 0 1.25rem; padding:0.8rem 1rem 0.8rem 2rem; border-radius:4px; }
      ul.errors { background:#fdf0ef; border:1px solid #f3c9c5; color:var(--bad); }
      ul.notices { background:#eef7f0; border:1px solid #c6e3cd; color:var(--ok); }
      hr { border:0; border-top:1px solid var(--line); margin:1.25rem 0; }
    </style></head><body><main><h1>' . e($title) . '</h1>' . $body . '</main>
    <script src="themes/default/js/password-field.js"></script>
    </body></html>';
	}
