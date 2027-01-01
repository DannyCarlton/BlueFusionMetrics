<?php
declare(strict_types=1);

/**
 * M2 self-test, section BC (M2 Part 9 steps 9a to 9d; M2-Q19 A, P9-Q1 to Q7 A
 * in M2-P9-QUESTIONS-PROPOSED.md): a bundle's starting content, with the real
 * OpenSchoolhouse bundle (modules-src/openschoolhouse/) and the real modules
 * it carries, modules-src/learn/ as zqbl and modules-src/hsrecords/ as zqbs
 * (the id rewrite of modules-src/hsrecords.md, applied to the content files
 * too), through the Modules page's service and its real page functions, in a
 * family's account of its own that the Modules page is told is the site's
 * first. Check names start BC, then the stage.
 *
 *   upload  (Mia, the Owner) refused at the review, nothing changed: a
 *           content file that is not valid JSON (by its line), a row whose
 *           `at` names a row of the wrong table (by row and short name),
 *           more than 700 rows (P9-Q1 A); then the real bundle: both modules
 *           to add, its one content line ticked with its counts (1 unit, 3
 *           lessons, 1 quiz, 10 questions, 40 choices, 1 graded work: 56
 *           rows), the theme it was made for offered as "Use the
 *           OpenSchoolhouse look", ticked (M3 Part 8b); applied with every
 *           box ticked: both modules on, the content waiting, nothing of it
 *           made yet, the account's theme osh-storybook with its Site log
 *           line naming the bundle
 *   make    (Mia, the next request) the page says the site uses the theme
 *           and loads its stylesheet; it offers "Make the starting
 *           content", its line ticked; made (303): one Course, Mia its Lead,
 *           every row through Learning's own actions with its own log line
 *           (P9-Q7 A), the second lesson opening after the first, the quiz on
 *           the third with 10 questions of 4 choices and one right, the
 *           bundle_content row, one module.bundle_content_made line; the
 *           upload gone; the Lessons tab shows the lessons
 *   again   (Mia) the same bundle again: nothing to change, the line "made
 *           before"; renamed: still made, "now called"; in the bin: "in the
 *           bin now"; purged (its record's project gone, as SET NULL leaves
 *           it): its line back with a tick box, unticked (P9-Q3 A); applied
 *           with it unticked: nothing made, the upload gone; uploaded and
 *           applied again with it ticked: waiting
 *   remake  (Mia) made again: a new Course, the record now naming it
 *   kit     (Mia) "Two courses": one sound file and one whose lesson title is
 *           one character (a rule only the save checks); applied, both waiting
 *   kitmake (Mia) the sound one made, the other refused by file, row, short
 *           name and reason, nothing of it saved (P9-Q2 A), the page naming
 *           both (200); the upload kept with the refused one only
 *   kid     (Abe, not an Owner) the content step 404, nothing made; then
 *           Mia deletes the upload
 *   look    (Mia; M3 Part 8b) the account set back to the default theme on
 *           the Look tab: the same bundle offers its look unticked, naming
 *           the theme she chose; applied unticked, the theme stays and the
 *           line counts as left; a page drawn before she chose the theme
 *           again is refused (the plan's hash holds the offer); a bundle
 *           naming a theme not installed says so, with no tick box; one
 *           naming an installed theme that fails the checks (zq8b<hex>, a
 *           color in light only, put in themes/ for the stage) names each
 *           reason, with no tick box
 *
 * Run by bin/m2-selftest.php (part 4) in a process of its own; prints FAIL
 * lines and, last, "BC <passed> <failed>". One child is one stage: a request
 * that checks a module cannot draw one (the sheet engine takes one host a
 * process). Everything is removed at the end, and anything a crashed run left
 * is removed first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\BundleContentWriter;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRefused;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleZip;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Settings\LookService;

const BC_PASSWORD = 'Right-pass-m2p9-bc';
const BC_LEARN    = 'zqbl';
const BC_RECORDS  = 'zqbs';
const BC_COURSE   = 'Getting started with OpenSchoolhouse';
const BC_KEY      = 'content:getting-started.json';
const BC_THEME    = 'osh-storybook';
const BC_LOOK     = 'theme:osh-storybook';

$stages = ['upload', 'make', 'again', 'remake', 'kit', 'kitmake', 'kid', 'look'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-bundle-content.php [' . implode('|', $stages) . " <context file>]\n";
	exit(2);
	}

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, $mode): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  BC ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

$rmTree = static function (string $dir): void
	{
	if (!is_dir($dir))
		{
		return;
		}

	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $item)
		{
		$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}

	@rmdir($dir);
	};

$json = static fn (array $d): string => json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$has  = static function (array $lines, string $words): bool
	{
	foreach ($lines as $l)
		{
		if (str_contains((string) $l, $words))
			{
			return true;
			}
		}

	return false;
	};

$cfg = bfm_config();
$app = (string) ($cfg['app']['url'] ?? '');

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

/** The Modules page's service, answering for $a as the site's first account, with starting content. */
$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id),
	activeTheme: static fn (): string => 'default', content: static fn (): BundleContentWriter => $c->get(BundleContentWriter::class),
	look: static fn (): LookService => $c->get(LookService::class));

/** One request: a container acting as $user in account $a, its Modules page answering for $a. */
$as = static function (int $a, int $user, string $mods) use ($services, $admin): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-bundle-content');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);
	$c->shared(ModuleAdminService::class, static fn (Container $c): ModuleAdminService => $admin($c, $a));

	return $c;
	};

/**
 * The OpenSchoolhouse bundle's zip entries, its modules and content with the
 * ids rewritten (modules-src/hsrecords.md's rule): `"learn"`, `learn.`,
 * `learn_`, `/learn/`, and the same for hsrecords. $content: file name =>
 * text, replacing or adding content files.
 */
$bundleEntries = static function (array $content = [], ?array $about = null) use ($basePath): array
	{
	$src  = $basePath . DIRECTORY_SEPARATOR . 'modules-src';
	$from = ['"learn"', 'learn.', 'learn_', '/learn/', '"hsrecords"', 'hsrecords.', 'hsrecords_', '/hsrecords/', 'help:learn/', 'help:hsrecords/'];
	$to   = ['"' . BC_LEARN . '"', BC_LEARN . '.', BC_LEARN . '_', '/' . BC_LEARN . '/', '"' . BC_RECORDS . '"', BC_RECORDS . '.',
		BC_RECORDS . '_', '/' . BC_RECORDS . '/', 'help:' . BC_LEARN . '/', 'help:' . BC_RECORDS . '/'];
	$out  = ['bundle.json' => $about !== null ? (string) json_encode($about)
		: (string) file_get_contents($src . '/openschoolhouse/bundle.json')];

	$walk = static function (string $dir): array
		{
		$list = [];

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
			{
			$list[str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1))] = (string) file_get_contents($f->getPathname());
			}

		ksort($list);

		return $list;
		};

	foreach ($walk($src . '/openschoolhouse/content') as $rel => $text)
		{
		$out['content/' . $rel] = str_replace($from, $to, $text);
		}

	foreach ($content as $rel => $text)
		{
		if ($text === null)
			{
			unset($out['content/' . $rel]);
			continue;
			}

		$out['content/' . $rel] = str_replace($from, $to, $text);
		}

	foreach (['learn' => BC_LEARN, 'hsrecords' => BC_RECORDS] as $module => $id)
		{
		foreach ($walk($src . '/' . $module) as $rel => $text)
			{
			$out['modules/' . $id . '/' . $rel] = preg_match('/\.(json|cbs|md)\z/', $rel) === 1 ? str_replace($from, $to, $text) : $text;
			}
		}

	return $out;
	};

/** A stored zip of path => bytes, UTF-8 names, written to $file. */
$zipTo = static function (array $files, string $file): string
	{
	$local   = '';
	$central = '';
	$n       = 0;

	foreach ($files as $name => $data)
		{
		$name = (string) $name;
		$crc  = crc32($data);
		$len  = strlen($data);
		$at   = strlen($local);

		$local   .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0) . $name . $data;
		$central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $at)
			. $name;
		$n++;
		}

	file_put_contents($file, $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($local), 0));

	return $file;
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['mods'], $ctx['tmp'], $ctx['run']['account'], $ctx['run']['user']))
		{
		echo 'BC-' . $mode . " 0 1\n";
		exit(1);
		}

	require_once $basePath . '/core/Template/helpers.php';
	require_once $basePath . '/core/pages/module-pages.php';
	require_once $basePath . '/core/pages/modules.php';

	$mods = (string) $ctx['mods'];
	$tmp  = (string) $ctx['tmp'];
	$a    = (int) $ctx['run']['account'];
	$user = (int) $ctx['run']['user'];
	$c    = $as($a, $user, $mods);
	$deps = $c->get(Deps::class);
	$svc  = $c->get(ModuleAdminService::class);
	$pdo  = $c->get(\PDO::class);

	$rows = static function (string $sql, array $p = []) use ($pdo): array
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);

		return $s->fetchAll(\PDO::FETCH_ASSOC);
		};
	$one   = static function (string $sql, array $p = []) use ($rows): mixed
		{
		$r = $rows($sql, $p);

		return $r === [] ? null : array_values($r[0])[0];
		};
	$count = static fn (string $table, string $where = '1', array $p = []): int => (int) ($rows('SELECT COUNT(*) AS n FROM `' . $table . '` WHERE account_id = ?'
		. ' AND ' . $where, array_merge([$a], $p))[0]['n'] ?? 0);
	$req   = static function (string $method, string $path, array $route = [], array $post = [], array $query = []) use ($app): Request
		{
		return (new Request($method, $path, array_map('strval', $query), $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10',
			'HTTP_USER_AGENT' => 'm2-bundle-content'], [], $app))->withRouteParams(array_map('strval', $route));
		};
	$hit = static function (callable $fn): array
		{
		try
			{
			$r = $fn();

			return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'), 'thrown' => ''];
			}
		catch (NotFound)
			{
			return ['status' => 404, 'body' => '', 'location' => '', 'thrown' => '404'];
			}
		catch (Forbidden)
			{
			return ['status' => 403, 'body' => '', 'location' => '', 'thrown' => '403'];
			}
		catch (\Throwable $e)
			{
			return ['status' => 0, 'body' => '', 'location' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at '
				. basename($e->getFile()) . ':' . $e->getLine()];
			}
		};
	$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
		ENT_QUOTES | ENT_HTML5, 'UTF-8')));
	$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);

	/** An upload of $entries: its token, or the refusal's faults. */
	$upload = static function (array $entries, string $name) use ($svc, $zipTo, $tmp): string|array
		{
		try
			{
			return $svc->bundleUpload($zipTo($entries, $tmp . DIRECTORY_SEPARATOR . $name . '.zip'), $name . '.zip');
			}
		catch (ModuleRefused $e)
			{
			return $e->faults;
			}
		};
	$faultsOf = static function (array $review): array
		{
		return array_merge($review['faults'], ...array_map(static fn (array $m): array => $m['faults'], $review['modules']));
		};
	$saveToken = static fn (string $name, string $token) => file_put_contents($tmp . DIRECTORY_SEPARATOR . 'token-' . $name . '.txt', $token);
	$token     = static fn (string $name): string => trim((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'token-' . $name . '.txt'));
	$incoming  = static fn (string $t): string => dirname(__DIR__) . '/storage/modules-incoming/' . $t;
	$apply     = static function (string $t, array $ticked) use ($svc): array
		{
		try
			{
			return ['done' => $svc->bundleApply($t, $ticked, (string) $svc->bundleReview($t)['hash'], BC_PASSWORD, '192.0.2.10'), 'why' => ''];
			}
		catch (\Throwable $e)
			{
			return ['done' => null, 'why' => get_class($e) . ': ' . $e->getMessage() . ($e instanceof ModuleRefused ? ' | '
				. implode(' | ', $e->faults) : '')];
			}
		};
	$lineOf = static fn (array $review, string $key): ?array => array_values(array_filter($review['content'], static fn (array $l): bool
		=> $l['key'] === $key))[0] ?? null;
	$course = static fn (): array => $rows('SELECT id, name, kind, deleted_at FROM projects WHERE account_id = ? AND name = ? ORDER BY id',
		[$a, BC_COURSE]);
	$logs   = static fn (string $action): int => $count('activity_log', 'action = ?', [$action]);

	try
		{
		if ($mode === 'upload')
			{
			// ------------------------------------------------ refused at the review
			$good   = (string) file_get_contents($basePath . '/modules-src/openschoolhouse/content/getting-started.json');
			$broken = "{\n  \"project\": { \"name\": \"Broken\" }\n  \"rows\": []\n}\n";
			$t      = $upload($bundleEntries(['getting-started.json' => $broken]), 'bc-broken');
			$f      = is_string($t) ? $faultsOf($svc->bundleReview($t)) : $t;
			$check('upload: a content file that is not valid JSON refused at the review, by its line', $has($f,
				'content/getting-started.json is not valid JSON (reading stops on line 3)'), json_encode($f));
			is_string($t) && $svc->bundleDiscard($t);

			$wrong = str_replace('"at": "l3"', '"at": "u1"', $good);
			$t     = $upload($bundleEntries(['getting-started.json' => $wrong]), 'bc-wrong-at');
			$f     = is_string($t) ? $faultsOf($svc->bundleReview($t)) : $t;
			$check('upload: a quiz `at` a unit refused, by row and short name', $has($f, 'content/getting-started.json, row 5 (q1): `at` names u1,'
				. ' a row of `' . BC_LEARN . '.unit`; `' . BC_LEARN . '.add_quiz` is placed on the page of a row of `' . BC_LEARN . '.lesson`.'),
				json_encode($f));
			is_string($t) && $svc->bundleDiscard($t);

			$many = ['title' => 'Many', 'questions' => []];

			for ($i = 1; $i <= 140; $i++)
				{
				$many['questions'][] = ['question' => 'Question number ' . $i, 'options' => ['One ' . $i, 'Two ' . $i, 'Three ' . $i, 'Four ' . $i],
					'correct' => 0];
				}

			$t = $upload($bundleEntries(['getting-started-quiz.json' => (string) json_encode($many)]), 'bc-many');
			$f = is_string($t) ? $faultsOf($svc->bundleReview($t)) : $t;
			$check('upload: 706 rows refused (at most 700 a bundle, P9-Q1 A)', $has($f, 'The starting content makes 706 rows; a bundle may make at'
				. ' most 700'), json_encode($f));
			is_string($t) && $svc->bundleDiscard($t);
			$check('upload: ... none of them changed anything: no module row, no Course', (int) $one("SELECT COUNT(*) AS n FROM modules WHERE id IN"
				. " ('" . BC_LEARN . "', '" . BC_RECORDS . "')") === 0 && $course() === []);

			// ---------------------------------------------------- the real bundle
			$t = $upload($bundleEntries(), 'bc-osh');

			if (!is_string($t))
				{
				throw new \RuntimeException('the OpenSchoolhouse bundle was refused at its upload: ' . implode(' | ', $t));
				}

			$saveToken('osh', $t);
			$r    = $svc->bundleReview($t);
			$line = $lineOf($r, BC_KEY);
			$check('upload: the OpenSchoolhouse bundle reads with no fault: both modules to add, in order', $r['ok'] && $faultsOf($r) === []
				&& array_column($r['modules'], 'id') === [BC_LEARN, BC_RECORDS] && array_column($r['modules'], 'action') === ['add', 'add'],
				json_encode($faultsOf($r)) . ' ' . json_encode(array_column($r['modules'], 'action', 'id')));
			$check('upload: its content line: the Course, new and ticked, 56 rows by table', $line !== null && $line['state'] === 'new'
				&& $line['tick'] && $line['ticked'] && $line['project'] === BC_COURSE && $line['kind'] === 'Course' && $line['total'] === 56
				&& $line['counts'] === ['Units' => 1, 'Lessons' => 3, 'Quizzes' => 1, 'Questions' => 10, 'Choices' => 40, 'Graded work' => 1],
				json_encode($line));

			$th = $r['theme'];
			$check('upload: the theme it was made for, installed and passing, offered, ticked (none chosen; M3 Part 8b)',
				$th['state'] === 'offer' && $th['wanted'] === BC_THEME && $th['title'] === 'OpenSchoolhouse: Storybook' && $th['key'] === BC_LOOK
				&& $th['tick'] === true && $th['stored'] === null && $th['here'] === 'default' && $th['hereTitle'] === 'BlueFusionMetrics'
				&& $th['faults'] === [] && $r['nothing'] === false, json_encode($th));

			$p = $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t]), $deps));
			$check('upload: the review page draws the line with its tick box, ticked, and the theme it was made for', $p['status'] === 200
				&& str_contains($p['body'], 'name="apply[]" value="' . BC_KEY . '" checked')
				&& str_contains($plain($p), BC_COURSE . ' Course Units 1, Lessons 3, Quizzes 1, Questions 10, Choices 40, Graded work 1')
				&& str_contains($plain($p), 'Made for the OpenSchoolhouse: Storybook theme; this site uses BlueFusionMetrics.')
				&& str_contains($plain($p), 'The ticked starting content is made next, on the page that follows.'), $text($p));
			$check('upload: ... and "Use the OpenSchoolhouse look" under Look, ticked, in the apply form (M3 Part 8b)',
				str_contains($p['body'], 'name="apply[]" value="' . BC_LOOK . '" checked') && str_contains($plain($p), 'Look Use the OpenSchoolhouse: Storybook look')
				&& !str_contains($plain($p), 'left unticked'), $text($p));

			$keys = array_merge(array_column($r['changes'], 'key'), [BC_KEY, BC_LOOK]);
			$res  = $apply($t, $keys);
			$meta = json_decode((string) @file_get_contents($incoming($t) . '/upload.json'), true);
			$check('upload: applied with every box ticked: both modules on, the content waiting in the upload, nothing of it made',
				($res['done']['content'] ?? null) === 1 && ($res['done']['on'] ?? null) === [BC_LEARN, BC_RECORDS]
				&& ($meta['content'] ?? null) === [BC_KEY] && isset($meta['contents']['getting-started.json']) && $course() === [],
				$res['why'] . ' ' . json_encode($res['done']) . ' ' . json_encode($meta['content'] ?? null));
			$check('upload: ... the apply\'s Site-log line says one content file waits', (int) ($one("SELECT JSON_EXTRACT(details, '$.content') AS n"
				. " FROM activity_log WHERE account_id = ? AND action = 'module.bundle_applied' ORDER BY id DESC LIMIT 1", [$a]) ?? -1) === 1);
			$applied = $rows("SELECT details FROM activity_log WHERE account_id = ? AND action = 'module.bundle_applied' ORDER BY id DESC LIMIT 1", [$a]);
			$chose   = $rows("SELECT details FROM activity_log WHERE account_id = ? AND action = 'setting.changed'"
				. " AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.setting')) = 'look.theme'", [$a]);
			$cd      = json_decode((string) ($chose[0]['details'] ?? ''), true);
			$check('upload: ... the look ticked: the account\'s theme is osh-storybook, one Site log line naming the bundle, and the apply\'s line names it (M3 Part 8b)',
				($res['done']['theme'] ?? null) === BC_THEME && $one("SELECT setting_value FROM settings WHERE account_id = ? AND setting_key = 'look.theme'", [$a])
				=== BC_THEME && count($chose) === 1 && ($cd['from'] ?? null) === 'default' && ($cd['to'] ?? null) === BC_THEME
				&& ($cd['bundle'] ?? null) === 'OpenSchoolhouse 1.1.0'
				&& (json_decode((string) ($applied[0]['details'] ?? ''), true)['theme'] ?? null) === BC_THEME
				&& (json_decode((string) ($applied[0]['details'] ?? ''), true)['left'] ?? null) === 0,
				json_encode($res['done']['theme'] ?? null) . ' ' . json_encode($chose) . ' ' . json_encode($applied));
			}
		elseif ($mode === 'make')
			{
			$t = $token('osh');
			$p = $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t], [], ['done' => 'applied']),
				$deps));
			$check('make: the page after the apply says it was applied and offers "Make the starting content", its line ticked', $p['status'] === 200
				&& str_contains($plain($p), 'The bundle was applied.') && str_contains($p['body'], '/admin/modules/bundle/' . $t . '/content"') && str_contains($p['body'], 'name="content[]" value="' . BC_KEY . '" checked')
				&& str_contains($plain($p), 'Make the starting content') && !str_contains($p['body'], 'name="current_password"'), $text($p));
			$check('make: ... the page says the site uses the OpenSchoolhouse theme, and loads its stylesheet after the default\'s (M3 Part 8b)',
				str_contains($plain($p), 'Made for the OpenSchoolhouse: Storybook theme, which this site uses.')
				&& preg_match('~themes/default/css/app\.css.*themes/osh-storybook/css/look\.css~s', $p['body']) === 1
				&& !str_contains($p['body'], 'value="' . BC_LOOK . '"'), $text($p));

			$p = $hit(static fn (): Response => modules_bundle_content($req('POST', '/admin/modules/bundle/' . $t . '/content', ['token' => $t],
				['content' => [BC_KEY]]), $deps));
			$made = $course();
			$P    = (int) ($made[0]['id'] ?? 0);
			$check('make: made (303, back to the Modules page): one Course of Learning\'s kind', $p['status'] === 303
				&& str_contains($p['location'], '/admin/modules?done=bundle-content') && count($made) === 1
				&& $made[0]['kind'] === BC_LEARN . '_course', $text($p) . ' ' . json_encode($made));
			$check('make: ... Mia is its Lead', (string) ($one('SELECT r.role_key AS k FROM project_users pu JOIN roles r ON r.id = pu.role_id'
				. ' WHERE pu.account_id = ? AND pu.project_id = ? AND pu.user_id = ? AND pu.state = \'member\'', [$a, $P, $user]) ?? '') === 'lead');

			$n = static fn (string $t): int => (int) ($one('SELECT COUNT(*) AS n FROM m_' . BC_LEARN . '_' . $t . ' WHERE account_id = ? AND course = ?',
				[$a, $P]) ?? 0);
			$check('make: ... its rows: 1 unit, 3 lessons, 1 quiz, 10 questions, 40 choices, 1 graded work', [$n('unit'), $n('lesson'), $n('quiz'),
				$n('question'), $n('choice'), $n('work')] === [1, 3, 1, 10, 40, 1], json_encode([$n('unit'), $n('lesson'), $n('quiz'),
				$n('question'), $n('choice'), $n('work')]));

			$lessons = $rows('SELECT id, title, unit, opens_after, position FROM m_' . BC_LEARN . '_lesson WHERE account_id = ? AND course = ? ORDER BY'
				. ' position', [$a, $P]);
			$unit    = (int) ($one('SELECT id FROM m_' . BC_LEARN . '_unit WHERE account_id = ? AND course = ?', [$a, $P]) ?? 0);
			$quiz    = $rows('SELECT id, lesson FROM m_' . BC_LEARN . '_quiz WHERE account_id = ? AND course = ?', [$a, $P]);
			$check('make: ... each lesson in the unit, the second opening after the first, the quiz on the third', count($lessons) === 3
				&& array_map('intval', array_column($lessons, 'unit')) === [$unit, $unit, $unit] && $lessons[0]['opens_after'] === null
				&& (int) $lessons[1]['opens_after'] === (int) $lessons[0]['id'] && $lessons[2]['opens_after'] === null
				&& (int) ($quiz[0]['lesson'] ?? 0) === (int) $lessons[2]['id'] && $lessons[0]['title'] === 'Lessons and their locks',
				json_encode($lessons) . ' ' . json_encode($quiz));
			$right = $rows('SELECT q.id, COUNT(c.id) AS choices, SUM(c.correct) AS rights FROM m_' . BC_LEARN . '_question q JOIN m_' . BC_LEARN
				. '_choice c ON c.question = q.id WHERE q.account_id = ? AND q.course = ? GROUP BY q.id', [$a, $P]);
			$check('make: ... each of the 10 questions with 4 choices, exactly one right', count($right) === 10
				&& array_unique(array_map('intval', array_column($right, 'choices'))) === [4]
				&& array_unique(array_map('intval', array_column($right, 'rights'))) === [1], json_encode($right));
			$check('make: ... every row with its own log line in the Course (P9-Q7 A)', $count('activity_log', 'project_id = ? AND action = ?',
				[$P, BC_LEARN . '.lesson.added']) === 3 && $count('activity_log', 'project_id = ? AND action = ?', [$P, BC_LEARN . '.choice.added'])
				=== 40 && $count('activity_log', 'project_id = ? AND action = ?', [$P, BC_LEARN . '.work.added']) === 1);
			$rec = $rows('SELECT bundle_name, file_name, project_name, project_id, user_id FROM bundle_content WHERE account_id = ?', [$a]);
			$check('make: ... remembered: one bundle_content row naming the Course, and one module.bundle_content_made line', count($rec) === 1
				&& $rec[0]['bundle_name'] === 'OpenSchoolhouse' && $rec[0]['file_name'] === 'getting-started.json' && (int) $rec[0]['project_id'] === $P
				&& (int) $rec[0]['user_id'] === $user && $logs('module.bundle_content_made') === 1, json_encode($rec));
			$check('make: ... the upload is gone', !is_dir($incoming($t)));

			$lp = $hit(static fn (): Response => module_page_project((new Request('GET', '/projects/' . $P . '/' . BC_LEARN . '/lessons', [], [],
				['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10'], [], $app))->withRouteParams(['id' => (string) $P, 'module' => BC_LEARN,
				'path' => 'lessons']), $deps));
			$check('make: the Course\'s Lessons tab lists its three lessons', $lp['status'] === 200 && str_contains($plain($lp),
				'Lessons and their locks') && str_contains($plain($lp), 'Quizzes, checked and practice')
				&& str_contains($plain($lp), 'The gradebook and final grades'), $text($lp));
			}
		elseif ($mode === 'again')
			{
			$t    = $upload($bundleEntries(), 'bc-osh2');
			$r    = is_string($t) ? $svc->bundleReview($t) : ['ok' => false, 'faults' => $t, 'modules' => [], 'content' => [], 'nothing' => false];
			$line = $lineOf($r, BC_KEY);
			$check('again: the same bundle again: both modules kept as the site\'s own, nothing to change, its line "made before"', $r['ok']
				&& $r['nothing'] && array_column($r['modules'], 'action') === ['use', 'use'] && ($line['state'] ?? '') === 'made'
				&& ($line['tick'] ?? true) === false, json_encode($r['faults']) . ' ' . json_encode($line));
			$check('again: ... its theme in use, nothing offered (M3 Part 8b)', ($r['theme']['state'] ?? '') === 'here' && (array_key_exists('key', (array) ($r['theme'] ?? [])) && $r['theme']['key'] === null),
				json_encode($r['theme'] ?? null));
			$p = is_string($t) ? $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t]), $deps)) : [];
			$check('again: ... the page says nothing changes, with no apply form', ($p['status'] ?? 0) === 200
				&& str_contains($plain($p), 'Nothing to change') && !str_contains($p['body'] ?? '', 'name="current_password"'), $text($p));
			is_string($t) && $svc->bundleDiscard($t);

			$P = (int) ($course()[0]['id'] ?? 0);
			$pdo->prepare('UPDATE projects SET name = ? WHERE id = ?')->execute(['My first course', $P]);
			$t    = $upload($bundleEntries(), 'bc-osh3');
			$line = is_string($t) ? $lineOf($svc->bundleReview($t), BC_KEY) : null;
			$check('again: renamed, it is still made before, now called its new name', ($line['state'] ?? '') === 'made'
				&& ($line['now'] ?? '') === 'My first course', json_encode($line));
			is_string($t) && $svc->bundleDiscard($t);

			$pdo->prepare('UPDATE projects SET deleted_at = NOW(), deleted_by_id = ? WHERE id = ?')->execute([$user, $P]);
			$t = $upload($bundleEntries(), 'bc-osh4');
			$p = is_string($t) ? $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t]), $deps)) : [];
			$check('again: in the bin, its line says so and offers no tick box', ($p['status'] ?? 0) === 200
				&& str_contains($plain($p), 'made before, and in the bin now (My first course): restore it there to have it back.')
				&& !str_contains($p['body'] ?? '', 'value="' . BC_KEY . '"'), $text($p));
			is_string($t) && $svc->bundleDiscard($t);

			// Purged: the record's project gone, as the key's SET NULL leaves it.
			$pdo->prepare('UPDATE bundle_content SET project_id = NULL WHERE account_id = ?')->execute([$a]);
			$t    = $upload($bundleEntries(), 'bc-osh5');
			$r    = is_string($t) ? $svc->bundleReview($t) : ['content' => [], 'nothing' => true, 'changes' => []];
			$line = $lineOf($r, BC_KEY);
			$check('again: purged, its line comes back with a tick box, unticked at first (P9-Q3 A)', ($line['state'] ?? '') === 'purged'
				&& ($line['tick'] ?? false) && ($line['ticked'] ?? true) === false && $r['nothing'] === false, json_encode($line));

			$res = is_string($t) ? $apply($t, array_column($r['changes'], 'key')) : ['done' => null, 'why' => 'no upload'];
			$check('again: applied with it unticked: nothing waits, nothing made, the upload gone', ($res['done']['content'] ?? null) === 0
				&& $course() === [] && !is_dir($incoming((string) $t)), $res['why'] . ' ' . json_encode($res['done']));

			$t   = $upload($bundleEntries(), 'bc-osh6');
			$res = is_string($t) ? $apply($t, [BC_KEY]) : ['done' => null, 'why' => 'no upload'];
			$check('again: uploaded and applied again with it ticked: it waits', ($res['done']['content'] ?? null) === 1, $res['why']);
			is_string($t) && $saveToken('osh6', $t);
			}
		elseif ($mode === 'remake')
			{
			$t = $token('osh6');
			$p = $hit(static fn (): Response => modules_bundle_content($req('POST', '/admin/modules/bundle/' . $t . '/content', ['token' => $t],
				['content' => [BC_KEY]]), $deps));
			$all = $course();
			$rec = $rows('SELECT project_id FROM bundle_content WHERE account_id = ?', [$a]);
			$check('remake: made again: a new Course of that name (the old one renamed, in the bin), the record naming the new one', $p['status'] === 303 && count($all) === 1
				&& count($rec) === 1 && (int) $rec[0]['project_id'] === (int) ($all[0]['id'] ?? 0), $text($p) . ' ' . json_encode($all)
				. ' ' . json_encode($rec));
			}
		elseif ($mode === 'kit')
			{
			$course2 = static fn (string $name, string $title): string => (string) json_encode(['project' => ['name' => $name, 'kind' => 'learn_course'],
				'rows' => [['name' => 'u1', 'add' => 'learn.add_unit', 'fields' => ['title' => $name . ' unit', 'position' => 1]],
				['name' => 'l1', 'add' => 'learn.add_lesson', 'fields' => ['title' => $title, 'unit' => 'u1', 'position' => 1]]]]);
			$entries = $bundleEntries(['getting-started.json' => null, 'getting-started-quiz.json' => null,
				'sound.json' => $course2('Sound course', 'A sound lesson'), 'short.json' => $course2('Short course', 'A')],
				['bundle' => 1, 'name' => 'Two courses', 'version' => '1.0.0', 'content' => ['sound.json', 'short.json']]);
			$t = $upload($entries, 'bc-kit');
			$r = is_string($t) ? $svc->bundleReview($t) : ['ok' => false, 'faults' => $t, 'modules' => [], 'content' => []];
			$check('kit: "Two courses" reads with no fault (a one-character title is the save\'s to refuse), both lines ticked', $r['ok']
				&& count(array_filter($r['content'], static fn (array $l): bool => $l['ticked'])) === 2, json_encode($faultsOf($r)));
			$res = is_string($t) ? $apply($t, ['content:sound.json', 'content:short.json']) : ['done' => null, 'why' => 'no upload'];
			$check('kit: applied: both wait', ($res['done']['content'] ?? null) === 2, $res['why']);
			is_string($t) && $saveToken('kit', $t);
			}
		elseif ($mode === 'kitmake')
			{
			$t = $token('kit');
			$p = $hit(static fn (): Response => modules_bundle_content($req('POST', '/admin/modules/bundle/' . $t . '/content', ['token' => $t],
				['content' => ['content:sound.json', 'content:short.json']]), $deps));
			$named = static fn (string $name): array => $rows('SELECT id FROM projects WHERE account_id = ? AND name = ?', [$a, $name]);
			$check('kitmake: the page again (200), naming the Course made and the refusal by file, row, short name and reason', $p['status'] === 200
				&& str_contains($plain($p), 'Made, with every row: Sound course') && str_contains($plain($p), 'content/short.json, row 2 (l1):')
				&& str_contains($plain($p), 'Nothing of Short course was made.'), $text($p));
			$check('kitmake: ... Sound course made with its unit and lesson; nothing of Short course saved, its unit neither (P9-Q2 A)',
				count($named('Sound course')) === 1 && $named('Short course') === []
				&& (int) ($one('SELECT COUNT(*) AS n FROM m_' . BC_LEARN . '_unit WHERE account_id = ? AND title = ?', [$a, 'Short course unit']) ?? -1)
				=== 0 && $count('bundle_content', 'bundle_name = ?', ['Two courses']) === 1);
			$meta = json_decode((string) @file_get_contents($incoming($t) . '/upload.json'), true);
			$check('kitmake: ... the upload kept, waiting with the refused one only', ($meta['content'] ?? null) === ['content:short.json'],
				json_encode($meta['content'] ?? null));
			}
		elseif ($mode === 'kid')
			{
			$t      = $token('kit');
			$before = $count('projects');
			$p      = $hit(static fn (): Response => modules_bundle_content($req('POST', '/admin/modules/bundle/' . $t . '/content', ['token' => $t],
				['content' => ['content:short.json']]), $deps));
			$check('kid: Abe (not an Owner) gets 404 from the content step, and nothing is made', $p['status'] === 404 && $count('projects') === $before,
				$text($p));
			$r = $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t]), $deps));
			$check('kid: ... and 404 from the review, so no look offered to him (M3 Part 8b)', $r['status'] === 404, $text($r));
			}
		elseif ($mode === 'look')
			{
			// M3 Part 8b: the theme's tick box when an Owner chose another, and the lines when it cannot be offered.
			$look   = $c->get(LookService::class);
			$stored = static fn (): ?string => ($v = $one("SELECT setting_value FROM settings WHERE account_id = ? AND setting_key = 'look.theme'", [$a]))
				=== null ? null : (string) $v;
			$look->choose('default');
			$check('look: Mia sets the default theme again on the Look tab', $stored() === 'default');

			$t = $upload($bundleEntries(), 'bc-look');
			$r = is_string($t) ? $svc->bundleReview($t) : ['theme' => [], 'nothing' => true, 'changes' => []];
			$check('look: the same bundle offers its look again, unticked, since an Owner chose BlueFusionMetrics', ($r['theme']['state'] ?? '') === 'offer'
				&& ($r['theme']['tick'] ?? true) === false && ($r['theme']['stored'] ?? '') === 'default'
				&& ($r['theme']['storedTitle'] ?? '') === 'BlueFusionMetrics' && $r['nothing'] === false, json_encode($r['theme'] ?? null));
			$p = is_string($t) ? $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t]), $deps)) : [];
			$check('look: ... the page draws its tick box unticked, saying why, with the apply form', ($p['status'] ?? 0) === 200
				&& str_contains($p['body'] ?? '', 'name="apply[]" value="' . BC_LOOK . '" >')
				&& str_contains($plain($p), 'Use the OpenSchoolhouse: Storybook look') && str_contains($plain($p), 'left unticked: an Owner chose BlueFusionMetrics on Access > Look')
				&& str_contains($p['body'] ?? '', 'name="current_password"'), $text($p));

			// A page drawn before the theme changed: its hash no longer matches.
			$old = (string) ($r['hash'] ?? '');
			$look->choose(BC_THEME);
			$why = '';
			try
				{
				is_string($t) && $svc->bundleApply($t, [BC_LOOK], $old, BC_PASSWORD, '192.0.2.10');
				}
			catch (ModuleRefused $e)
				{
				$why = (string) $e->field;
				}
			$check('look: a page drawn before an Owner chose the theme elsewhere is refused as changed, the upload kept', $why === 'plan'
				&& is_dir($incoming((string) $t)) && $stored() === BC_THEME);
			$r = is_string($t) ? $svc->bundleReview($t) : ['theme' => [], 'nothing' => false];
			$check('look: ... drawn again: the theme in use, nothing to change', ($r['theme']['state'] ?? '') === 'here' && $r['nothing'] === true,
				json_encode($r['theme'] ?? null));

			$look->choose('default');
			$r    = is_string($t) ? $svc->bundleReview($t) : ['hash' => '', 'theme' => []];
			$left = $logs('module.bundle_applied');
			$res  = is_string($t) ? $apply($t, []) : ['done' => null, 'why' => 'no upload'];
			$last = json_decode((string) ($one("SELECT details FROM activity_log WHERE account_id = ? AND action = 'module.bundle_applied' ORDER BY id DESC LIMIT 1",
				[$a]) ?? ''), true);
			$check('look: applied with the look unticked: the theme stays BlueFusionMetrics, the line counted as left', (array_key_exists('theme', (array) ($res['done'] ?? [])) && $res['done']['theme'] === null)
				&& $stored() === 'default' && $logs('module.bundle_applied') === $left + 1 && (array_key_exists('theme', (array) ($last ?? [])) && $last['theme'] === null) && ($last['left'] ?? 0) === 1,
				$res['why'] . ' ' . json_encode($last));

			// Not installed: named, no tick box.
			$about          = json_decode((string) file_get_contents($basePath . '/modules-src/openschoolhouse/bundle.json'), true);
			$about['theme'] = 'zqnothere';
			$t = $upload($bundleEntries([], $about), 'bc-nothere');
			$p = is_string($t) ? $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t]), $deps)) : [];
			$r = is_string($t) ? $svc->bundleReview($t) : ['theme' => []];
			$check('look: a bundle naming a theme not installed: says so, with no tick box', ($r['theme']['state'] ?? '') === 'missing'
				&& (array_key_exists('key', (array) ($r['theme'] ?? [])) && $r['theme']['key'] === null) && str_contains($plain($p), 'Made for the zqnothere theme, which is not installed here, so this site keeps its look.')
				&& !str_contains($p['body'] ?? '', 'value="' . BC_THEME . '"') && !str_contains($p['body'] ?? '', 'value="theme:'), $text($p));
			is_string($t) && $svc->bundleDiscard($t);

			// Installed but failing the Look tab's checks: each reason, no tick box.
			$bad = 'zq8b' . bin2hex(random_bytes(3));
			$zqJ = json_decode((string) file_get_contents($basePath . '/tests/themes/zqcolors/theme.json'), true);
			try
				{
				@mkdir($basePath . '/themes/' . $bad, 0775, true);
				@mkdir($basePath . '/public/themes/' . $bad . '/css', 0775, true);
				file_put_contents($basePath . '/themes/' . $bad . '/theme.json', (string) json_encode(['name' => $bad, 'title' => 'Light only'] + $zqJ));
				file_put_contents($basePath . '/public/themes/' . $bad . '/css/colors.css', ":root { --bfm-bar-bg: #0b6e4f; }\n");
				$about['theme'] = $bad;
				$t = $upload($bundleEntries([], $about), 'bc-faulty');
				$r = is_string($t) ? $svc->bundleReview($t) : ['theme' => []];
				$p = is_string($t) ? $hit(static fn (): Response => modules_bundle($req('GET', '/admin/modules/bundle/' . $t, ['token' => $t]), $deps)) : [];
				$check('look: a bundle naming an installed theme that fails the checks: each reason named, no tick box', ($r['theme']['state'] ?? '') === 'faulty'
					&& count($r['theme']['faults'] ?? []) === 1 && str_contains($plain($p), 'Made for the Light only theme, which is installed here but fails one check')
					&& str_contains($plain($p), '--bfm-bar-bg is set in the theme\'s own light block') && !str_contains($p['body'] ?? '', 'value="theme:'),
					json_encode($r['theme'] ?? null) . ' ' . $text($p));
				is_string($t) && $svc->bundleDiscard($t);
				}
			finally
				{
				$rmTree($basePath . '/themes/' . $bad);
				$rmTree($basePath . '/public/themes/' . $bad);
				}
			$check('look: ... the throwaway theme removed', !is_dir($basePath . '/themes/' . $bad) && !is_dir($basePath . '/public/themes/' . $bad));
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'BC-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-bc-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

/** Run this file again as a child: its checks are counted here. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ABC-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-bundle-content.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return false;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return (int) $m[2] === 0;
	};

$c   = $services();
$pdo = $c->get(\PDO::class);

$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);
	return $s;
	};
$ins = static function (string $sql, array $p) use ($pdo): int
	{
	$pdo->prepare($sql)->execute($p);
	return (int) $pdo->lastInsertId();
	};
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

$clear = static function () use ($pdo): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ([BC_RECORDS, BC_LEARN] as $id)
		{
		foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_" . $id . "\\_%'")
			->fetchAll(\PDO::FETCH_COLUMN) as $t)
			{
			$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
			}
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach ([BC_RECORDS, BC_LEARN] as $id)
		{
		foreach (['migrations', 'module_cursors', 'account_modules', 'module_data_downloads'] as $t)
			{
			$pdo->exec("DELETE FROM `{$t}` WHERE module_id = '{$id}'");
			}

		$pdo->exec("DELETE FROM question_imports WHERE module_id = '{$id}'");
		$pdo->exec("DELETE FROM modules WHERE id = '{$id}'");
		$pdo->exec("DELETE FROM settings WHERE setting_key LIKE '{$id}%'");
		$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE '{$id}.%'");
		$pdo->exec("DELETE FROM account_words WHERE kind LIKE '{$id}\\_%'");
		$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE '{$id}\\_%'");
		}
	};

$accounts = [];

// M3 Part 8b: a throwaway theme a stopped run of the look stage left in themes/.
$oldThemes = static function () use ($basePath, $rmTree): void
	{
	foreach (array_merge(glob($basePath . '/themes/zq8b*', GLOB_ONLYDIR) ?: [], glob($basePath . '/public/themes/zq8b*', GLOB_ONLYDIR) ?: []) as $d)
		{
		$rmTree($d);
		}
	};

try
	{
	$clear();
	$oldThemes();

	$hash = PasswordHasher::hash(BC_PASSWORD);
	$a    = $ins('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (?, ?, ?, NOW())',
		['M2 bundle content: a family', 'selftest-' . bin2hex(random_bytes(4)), 'America/Chicago']);
	$accounts[] = $a;
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $hash, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name, 'h' => $hash,
			'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$U = ['mia' => $person('mia@bc.local', 'Mia Home', true), 'abe' => $person('abe@bc.local', 'Abe Home', false)];

	$base = ['mods' => $mods, 'tmp' => $tmp];
	$mia  = $base + ['run' => ['account' => $a, 'user' => $U['mia']]];

	if ($child('upload', $mia))
		{
		$child('make', $mia);
		$child('again', $mia);
		$child('remake', $mia);
		$child('kit', $mia);
		$child('kitmake', $mia);
		$child('kid', $base + ['run' => ['account' => $a, 'user' => $U['abe']]]);
		$child('look', $mia);
		}
	}
catch (\Throwable $e)
	{
	if ($pdo->inTransaction())
		{
		$pdo->rollBack();
		}

	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		// Uploads this run left in storage/modules-incoming/.
		foreach (glob($tmp . DIRECTORY_SEPARATOR . 'token-*.txt') ?: [] as $f)
			{
			$t = trim((string) file_get_contents($f));

			if (preg_match('/\A[0-9a-f]{32}\z/', $t) === 1)
				{
				$rmTree($basePath . '/storage/modules-incoming/' . $t);
				}
			}

		$clear();
		$oldThemes();

		foreach ($accounts as $acct)
			{
			$pdo->prepare('DELETE FROM activity_log WHERE account_id = ?')->execute([(int) $acct]);
			bfm_selftest_purge($pdo, (int) $acct);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $acct]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqbl or zqbs table, module row, project of their kinds, account or folder', (int) $one("SELECT COUNT(*) FROM"
		. " information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqbl\\_%' OR table_name LIKE 'm\\_zqbs\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqbl', 'zqbs')") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqbl\\_%' OR kind LIKE 'zqbs\\_%'") === 0 && !is_dir($tmp)
		&& ($accounts === [] || (int) $one('SELECT COUNT(*) FROM accounts WHERE id IN (' . implode(',', array_map('intval', $accounts)) . ')') === 0));
	}

echo 'BC ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
