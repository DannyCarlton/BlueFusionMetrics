<?php
declare(strict_types=1);

use CodeBaseEngine\SheetHost;
use CodeBaseEngine\SheetLoader;
use CodeBaseEngine\SheetParser;
use CodeBaseEngine\SheetRegistry;
use CodeBaseEngine\SheetWalker;

/**
 * M1 self-test (M1-BUILDPLAN.md section 17): the module system.
 *
 * Built up through the Parts; sections so far:
 *   PW  (Part 4) @plugins without a module, no database: the eight named
 *       points; the placeholder points are gone from the layouts and
 *       home.tpl fires home.blocks (P4-Q3 A); with no module on, the real
 *       home page renders with nothing added and no engine class but the
 *       SheetHost interface loaded; a point name that is not registered is
 *       refused through the real Engine
 *   MJ  (Part 5 step 11) module.json, read and checked: every field, every
 *       setting type, the fields a later Part reads refused by name, no
 *       `prefix`, every fault reported at once; core's version; values
 *   MF  (step 11) a module folder: the layout, the file kinds P-4 A allows,
 *       P5-Q3 A's limits, links and hidden files, the fingerprint; (Part 6b
 *       step 15d) what the bytes may hold: __HALT_COMPILER in any file, a
 *       NUL byte or bad UTF-8 in a .cbs, .tsv, .css or module.json
 *   PH  (Part 6b step 15c) the phar reader is off: core/bootstrap.php took
 *       the wrapper away, so phar:// opens nothing
 *   MR  (step 11) ModuleRegistry against the database, with throwaway
 *       module rows and folders in a temporary folder: what is drawn for an
 *       account and in what order (needs first), and every reason a module
 *       that is on is left out; settings; P5-Q1's reserved ids; folders();
 *       table facts refused before the engine's host is registered
 *   PD  (Parts 4 and 5) tests/modules/bfmtest0, copied to a temporary
 *       modules folder, drawn through the REAL ModuleRegistry (its modules
 *       and account_modules rows) in a throwaway account: $reader and
 *       $account; the real home.tpl through the real Engine draws the sheet
 *       inside <main>, with $setting filled from module.json (escaped) and
 *       another module's setting empty; rows in order and escaped, none of
 *       another account's or of a project the reader cannot see; the m_
 *       table (P5-Q1 A); table facts planned from install.cbs and saved;
 *       one query, one parse, a saved tree another loader reads without
 *       parsing; records and module entries of the wrong shape draw nothing
 *       and are faults; BlueFusionMetrics' rule for plugin.cbs; acting for
 *       someone (R-Q1 A); a second request in the same process draws
 *       nothing (one host per process)
 *
 *   MA  (step 12) the Modules page's work through ModuleAdminService, in a
 *       process of its own (tests/m1-modules-page.php): who may use it;
 *       ModuleZip's refusals; upload, review, confirm with the password;
 *       the table built by the site with its foreign keys and recorded
 *       step; assets copied; On and Off and what they refuse; updates
 *       (newer only, a new step, a changed or missing step refused, a
 *       failed step leaving the old files serving); every install.cbs,
 *       plugin.cbs, $setting and CSS refusal; needs; an FTP-copied folder
 *       accepted and then changed; the lock; old uploads swept; the
 *       review lists the module's permissions (Part 6 step 13)
 *
 *   MS  (Part 6 step 13) module permissions and settings, in a process of
 *       its own (tests/m1-perms-settings.php): permissions added only for
 *       modules drawn for the account (and per account for the
 *       notification jobs); Owners and site roles; a module switched off
 *       stops its grants and keeps them, also through a role save
 *       (correction 1); the role editor's headings and its "switched off"
 *       lines; the Module settings tab: every type saved, read back,
 *       refused, ignored, 403, a hand-edited row, a module switched off
 *       keeping its values; the page functions
 *
 *   MJ also covers (Part 6 step 13) `permissions` in module.json, a typed
 *   or stored setting value against its rule, and the permission add path
 *   (PermissionRegistry::registerModule)
 *
 *   MP  (Part 6 step 14) module pages and the named points, in a process of
 *       its own (tests/m1-pages-points.php): module.json's `pages` and every
 *       refusal; the address matched; the four fallback routes (only for an
 *       accepted module; core's addresses, 405s and unknown words as
 *       before); 404 and 403 for each check; site and project pages drawn
 *       in the theme's frame with $at, $project and $setting; a broken page;
 *       every named point on the real project, item, person and account
 *       pages; ModuleCheck's page checks and review; TemplatePoints;
 *       "Additions nobody can see"
 *
 *   MO  (Part 6 step 15) off, faults while drawing and the config switch, in
 *       a process of its own (tests/m1-off-faults.php): config.php's
 *       'modules' => ['load' => false] and every refused value; with it,
 *       nothing drawn, no point, no page, no permission, the Modules page's
 *       notice; a module switched off; ModuleFaults (counted, sheet, one
 *       write per module, the version condition, clear); drawing: a failing
 *       query counted, a plugin.cbs that stops reading setting the module
 *       Faulty site-wide; the Modules page's count, Clear, "Check it again"
 *
 *   AK  (Part 9 step 18a) declared actions at upload, in a process of its own
 *       (tests/m1-actions.php): module.json's `tables` and a page's `row`;
 *       ModuleCheck's step 9 refusals
 *
 *   AL  (step 18b) the form part, in a process of its own
 *       (tests/m1-forms.php): ModuleForms::draw() by control, and pages
 *       through the engine with stand-ins
 *
 *   AM  (step 18c, built at 18d) what a module's form posts, in processes of
 *       its own (tests/m1-posts.php, which runs itself twice more: the engine
 *       holds one reader a process): a module accepted through the Modules
 *       page's service; every refusal of ModulePages::post() in its order;
 *       every field check and message; the 422 redraw; a change and a set
 *       form's current values in two zones; the remove confirm page; a `row`
 *       page's 404; CSRF. Part 10 step 19b: the save (add, change, set,
 *       remove to the bin or at once), its log line, the redirect and its
 *       notice, nothing saved for a form the page does not draw now
 *
 *   AO  (Part 10 step 19c) owner-only rows, in a process of its own
 *       (tests/m1-owned.php): OwnerRule, the host's read condition on
 *       TEMPORARY tables, the Modules page's permissions in no role
 *
 *   AP  (Part 10 step 19d) the bin for module rows and module lines, in a
 *       process of its own (tests/m1-bin.php): the host's bin condition,
 *       ModuleRows' binned, lock and restore on TEMPORARY tables, feed lines
 *       as work and NotifyRules skipping them, the confirm page's words, and
 *       CleanupJob's module rows on a table made for the test and dropped
 *
 *   AT  (Part 11 step 21e) reactions and clean-ups, in processes of its own
 *       (tests/m1-reactions.php, which runs itself three times more:
 *       accepting a module registers the checking host, and the posts and
 *       the jobs need their own): ModuleCheck's upload cases for reactions,
 *       clean-ups, `with` and `one_of ... matching`; ModuleReactionJob::
 *       eventOf() for every event; in a throwaway account, a module accepted
 *       and switched on (the cursor at its switch-on), (step 21f) `with` and
 *       `matching` on its forms and saves through the real page functions,
 *       ModuleReactionJob and ModuleCleanupJob end to end, refusals, the
 *       automatic line's notifications, off
 *
 *   AU  (Part 12 step 22e) the site's words on actions, in processes of its
 *       own (tests/m1-verbs.php, which runs itself again for the accept,
 *       the learner's posts, each of two racing finishes and the lines):
 *       step 22c's upload cases and the review (owned steps said, P12
 *       reading 6 A); in a throwaway account, through the real page
 *       functions, at_least (a number, a setting in use, per step),
 *       all_steps_seen (what counts and what does not, right judged at the
 *       save, no steps), self_reported (on an add, on a finish, never
 *       cleared, on the row's page), the 422 page with both messages, the
 *       locked race, `self_reported` among an action's values; the mark in
 *       a feed, the Site log and a notification
 *
 *   AV, AW, AX, AY  (Part 13) project kinds (tests/m1-kinds.php), a page's
 *       kinds and tabs (tests/m1-tabs.php), the why page's Modules section
 *       (tests/m1-why.php; step 24h: the same page with "project" renamed),
 *       suggested roles (tests/m1-suggest.php), each in a process of its own
 *
 *   AZ  (Part 14 steps 24b, 24c) the site's words (tests/m1-words.php): the
 *       rules, account_words, the Words tab's service and page with each of
 *       its refusals (P14-Q7 A), the order of P14-Q4 A, a kind's `words` and
 *       a table's `label` and `plural` with each refusal (Q5 A, Q11 A),
 *       $words for sheets. MA (step 24h) refuses the same through the
 *       Modules page's own upload and review
 *
 *   BA  (Part 14 step 24h) real pages read with every word changed
 *       (tests/m1-words-pages.php): a project page, a Course page and its
 *       Members page, the Projects page, the feed, a notification mail,
 *       search results; none of core's words, each line in its own
 *       project's word
 *
 *   BB  (Part 15 step 25g) behavior verbs at upload and on the page drawn
 *       for no script (tests/m1-behaviors.php): 25d's 29 upload cases
 *       (ModuleCheck step 9e, the engine's own refusals, `beside`), 25e's
 *       configuration, data block, hide() and module-page.tpl
 *
 *   BC  (step 25g) behaviors and `post` on real pages
 *       (tests/m1-behaviors-pages.php, which runs itself for the accept and
 *       the learner): a project's take page with its wrapper, block and
 *       one-press forms beside each question; a `beside` post sent as
 *       behaviors.js sends it, and each refusal; at_least refusing in JSON
 *
 *   BD  (Part 16 step 26a) `{behavior check}` (tests/m1-check.php): each
 *       upload refusal of step 9e's check rules; the sitting's key and the
 *       hashes (ModuleCheckKeys); check in the configuration
 *
 *   BE  (Part 17 step 27f) a module's data through the real Modules pages
 *       (tests/m1-data-pages.php): the download's contents and formula guard
 *       (27b); "Delete its data" across every place it reaches, nothing of
 *       another module or account touched, each refusal, a delete cut off
 *       part way finished (27c)
 *
 *   BF  (step 27f) "Remove from the site" and its backup through the real
 *       pages (tests/m1-remove-pages.php): every removal refusal and a full
 *       removal (27d); the backup's page, restore, download and delete, each
 *       with the password (27d2)
 *
 *   BG  (step 27f) bundles through the real pages (tests/m1-bundle-pages.php):
 *       each refused bundle; a bundle reviewed, applied with one box
 *       unticked, a failed step and the re-apply that carries on, applied
 *       again with nothing to change, a plan changed since (409), a wrong
 *       password (27e)
 *
 *   BH  (Part 18 step 28b) the two test modules, tests/modules/bfmtesta and
 *       bfmtestb, through their whole life (tests/m1-test-modules.php):
 *       upload, every table made, on in the needs order; every page and
 *       named point drawn as a reader, and a row of another project at a
 *       project's address refused (404); a save through each action and the
 *       refusals; the reaction and the clean-up jobs; off; delete with
 *       download; removal, bfmtestb first
 *
 * Module rows are site-wide, so the test uses ids nobody ships (zq..,
 * bfmtest0, bfmtesta, bfmtestb, bfmtestx), removes any a crashed run left, and removes its own
 * at the end.
 *
 *   php bin\m1-selftest.php              every section
 *   php bin\m1-selftest.php --part=1     PW to the notifications section (m1-notify)
 *   php bin\m1-selftest.php --part=2     AT (reactions) to BH
 *
 * The two parts exist for the status page's runners, which stop a task at
 * 300 seconds (Part 18 step 28d: the whole run took 300 s and more on L830).
 * Together they run exactly the sections the whole run does.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("m1-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\SheetHostBfm;
use Bfm\Core\Template\Engine;

$started = microtime(true);
$pass    = 0;
$fail    = 0;
$m1Part  = 0;

foreach (array_slice($argv, 1) as $arg)
	{
	if (preg_match('/\A--part=([12])\z/', $arg, $pm) === 1)
		{
		$m1Part = (int) $pm[1];
		}
	else
		{
		echo "usage: m1-selftest.php [--part=1|2]\n";
		exit(2);
		}
	}

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

/** The message a call throws, or '' when it returns. */
$thrown = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return get_class($e) . ': ' . $e->getMessage();
		}

	return '';
	};

$services = static function () use ($basePath): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c);

	return $c;
	};

/** Remove a folder and everything in it. */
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

/** Write files under a folder: relative path => contents. */
$put = static function (string $root, array $files): void
	{
	foreach ($files as $path => $text)
		{
		$full = $root . '/' . $path;

		if (!is_dir(dirname($full)))
			{
			mkdir(dirname($full), 0775, true);
			}

		file_put_contents($full, $text);
		}
	};

$json = static fn (array $data): string => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-m1-' . bin2hex(random_bytes(4));
mkdir($tmpRoot, 0775, true);

/** Module rows this test may make; any left by a crashed run are removed first and last. */
$clearRows = static function (\PDO $pdo): void
	{
	$pdo->exec("DELETE FROM module_cursors WHERE module_id LIKE 'zq%' OR module_id IN ('bfmtest0', 'bfmtestx')");
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zq%' OR module_id IN ('bfmtest0', 'bfmtestx')");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zq%' OR id IN ('bfmtest0', 'bfmtestx')");
	};

$addRow = static function (\PDO $pdo, string $id, string $version, string $state, ?string $fingerprint): void
	{
	$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
		->execute(['i' => $id, 'v' => $version, 's' => $state, 'f' => $fingerprint]);
	};

$turnOn = static function (\PDO $pdo, int $accountId, string $id, bool $off = false): void
	{
	$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), :o)')
		->execute(['a' => $accountId, 'm' => $id, 'o' => $off ? gmdate('Y-m-d H:i:s') : null]);
	};

$newAccount = static function (\PDO $pdo, string $name): int
	{
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);

	return (int) $pdo->lastInsertId();
	};

require_once $basePath . '/tests/throwaway-accounts.php';

if ($m1Part === 2)
	{
	goto m1_part2;
	}

// ------------------------------------------------------------------ PW

$points = ModulePoints::points();
$check('PW the eight named points, in SheetHostBfm\'s order', $points === ['home.blocks', 'project.tabs', 'project.sidebar',
	'project.after', 'item.after', 'item.sidebar', 'person.details', 'account.tabs'], implode(' ', $points));
$check('PW the point list loaded the SheetHost interface and no more of the engine',
	interface_exists(SheetHost::class, false) && !class_exists(SheetRegistry::class, false) && !class_exists(SheetParser::class, false));

foreach (['core/templates'] as $dir)   // M3 Part 2: one copy
	{
	$layout = (string) file_get_contents($basePath . '/' . $dir . '/layout.tpl');
	$home   = (string) file_get_contents($basePath . '/' . $dir . '/home.tpl');

	$check("PW {$dir}/layout.tpl fires no point (head and body.end removed, P4-Q3 A)", !str_contains($layout, '@plugins'));
	$check("PW {$dir}/home.tpl fires home.blocks and not home.after",
		str_contains($home, "@plugins('home.blocks')") && !str_contains($home, 'home.after'));
	}

$w      = $services();
$wHome  = '';
$wError = $thrown(static function () use ($w, &$wHome): void
	{
	$wHome = $w->get(Engine::class)->render('home', ['account' => 0, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI]);
	});

$check('PW with no module on, the real home page renders', $wError === '' && str_contains($wHome, '<main class="boot">'), $wError);
// Q4 A (2026-12-11): home.tpl is now the site's name and a Log in button,
// then home.blocks, then </main> (the details list and note are gone).
$check('PW ... and adds nothing between the Log in button and the end of <main>',
	preg_match('~>Log in</a></p>\s*</main>~', $wHome) === 1);
$check('PW ... and loads no engine class (the engine loads only when a module draws)',
	!class_exists(SheetRegistry::class, false) && !class_exists(SheetLoader::class, false) && !class_exists(SheetWalker::class, false));
$check('PW ... and nothing is a fault', $w->get(ModulePoints::class)->faults() === []);
$check('PW ... and with no account bound, the registry draws nothing and asks no database',
	$w->get(ModuleRegistry::class)->drawn() === [] && $w->get(ModuleRegistry::class)->faults() === []);

$bad = $thrown(static fn () => $w->get(Engine::class)->plugins('home.after'));
$check('PW a point that is not registered is refused through the real Engine',
	str_starts_with($bad, 'LogicException') && str_contains($bad, "@plugins('home.after') names no point"), $bad);
$check('PW ... even with no module on, so a typo shows on every site', $w->get(ModulePoints::class)->faults() === []);
$check('PW ... and an engine built by hand (no source) still draws nothing',
	(new Engine($w->get(\Bfm\Core\Template\ThemeResolver::class), new \Bfm\Core\Template\Compiler(), sys_get_temp_dir()))->plugins('home.after') === '');

// ------------------------------------------------------------------ MJ

$good = [
	'id'       => 'osh',
	'name'     => 'Open Schoolhouse',
	'version'  => '1.4.2',
	'core'     => '0.14.0',
	'needs'    => ['zz9' => '2.0.0', 'abc' => '1.0.0'],
	'settings' => [
		['name' => 'osh_pass_mark', 'type' => 'int', 'label' => 'Pass mark (%)', 'help' => 'The lowest score that passes.',
			'default' => 80, 'min' => 0, 'max' => 100],
		['name' => 'osh_hints', 'type' => 'bool', 'label' => 'Show hints', 'default' => true],
		['name' => 'osh_order', 'type' => 'choice', 'label' => 'Question order', 'choices' => ['as written', 'shuffled'],
			'default' => 'as written'],
		['name' => 'osh_motto', 'type' => 'text', 'label' => 'Motto', 'max' => 20, 'default' => ''],
		],
	];

$r = ModuleManifest::read($json($good), 'osh');
$m = $r['manifest'];

$check('MJ a full module.json reads', $m !== null && $r['faults'] === [], implode(' | ', $r['faults']));
$check('MJ ... id, name, version, core as written', $m !== null && $m['id'] === 'osh' && $m['name'] === 'Open Schoolhouse'
	&& $m['version'] === '1.4.2' && $m['core'] === '0.14.0');
$check('MJ ... needs, sorted by id', $m !== null && $m['needs'] === ['abc' => '1.0.0', 'zz9' => '2.0.0'], json_encode($m['needs'] ?? null));
$check('MJ ... settings by name, in the file\'s order', $m !== null
	&& array_keys($m['settings']) === ['osh_pass_mark', 'osh_hints', 'osh_order', 'osh_motto']);
$check('MJ ... an int setting keeps its range and help', $m !== null && $m['settings']['osh_pass_mark'] === ['type' => 'int',
	'label' => 'Pass mark (%)', 'help' => 'The lowest score that passes.', 'min' => 0, 'max' => 100, 'default' => 80],
	json_encode($m['settings']['osh_pass_mark'] ?? null));
$check('MJ ... a sheet reads 80, 1, "as written", ""', $m !== null
	&& ModuleManifest::value($m['settings']['osh_pass_mark']) === 80 && ModuleManifest::value($m['settings']['osh_hints']) === 1
	&& ModuleManifest::value($m['settings']['osh_order']) === 'as written' && ModuleManifest::value($m['settings']['osh_motto']) === '');

$minimal = ModuleManifest::read($json(['id' => 'osh', 'name' => 'O', 'version' => '0.0.1', 'core' => '0.1.0']), 'osh');
$check('MJ id, name, version and core alone are enough', $minimal['manifest'] !== null
	&& $minimal['manifest']['needs'] === [] && $minimal['manifest']['settings'] === [], implode(' | ', $minimal['faults']));
$check('MJ a byte-order mark at the start is allowed',
	ModuleManifest::read("\u{FEFF}" . $json(['id' => 'osh', 'name' => 'O', 'version' => '0.0.1', 'core' => '0.1.0']), 'osh')['manifest'] !== null);

$mj = static function (string $what, array|string $data, string $words, string $folder = 'osh') use ($check, $json): void
	{
	$r    = ModuleManifest::read(is_string($data) ? $data : $json($data), $folder);
	$said = implode(' | ', $r['faults']);
	$check('MJ ' . $what, $r['manifest'] === null && str_contains($said, $words), $said);
	};

$with = static function (array $change) use ($good): array
	{
	$out = $good;

	foreach ($change as $key => $value)
		{
		if ($value === null)
			{
			unset($out[$key]);
			}
		else
			{
			$out[$key] = $value;
			}
		}

	return $out;
	};

$setting = static fn (array $one): array => $with(['settings' => [$one]]);

$mj('not JSON', '{"id": "osh",', 'not valid JSON');
$mj('a list, not an object', '[1, 2]', 'must be one object');
$mj('a bare string', '"osh"', 'must be one object');
$mj('larger than 256 KB', '{"id": "osh", "name": "' . str_repeat('a', ModuleManifest::MAX_BYTES) . '"}', 'at most 256 KB');
$mj('not UTF-8', "{\"id\": \"osh\", \"name\": \"\xC3\x28\"}", 'not UTF-8');
$mj('JSON nested too deep', str_repeat('[', 40) . str_repeat(']', 40), 'not valid JSON');
$mj('a field nobody reads', $with(['colour' => 'blue']), '`colour` is not a module.json field');
// `log` is read since Part 10 step 19a (AK checks it).
// `notify` is read since Part 10b step 20a (AK checks it); `kinds` since Part 13 step 23b (P13-Q1 A):
$course = ['name' => 'osh_course', 'label' => 'Course', 'plural' => 'Courses',
	'levels' => [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson']]];
$kr     = ModuleManifest::read($json($with(['kinds' => [$course, ['name' => 'osh_family_project', 'label' => 'Family project',
	'plural' => 'Family projects', 'levels' => [['name' => 'Chore']]]]])), 'osh');
$check('MJ kinds (Part 13 step 23b): two kinds read, by name, in the file\'s order; a level\'s missing plural is its name and s',
	($kr['manifest']['kinds'] ?? null) === [
		'osh_course'         => ['label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit', 'plural' => 'Units'],
			['name' => 'Lesson', 'plural' => 'Lessons']], 'words' => []],
		'osh_family_project' => ['label' => 'Family project', 'plural' => 'Family projects', 'levels' => [['name' => 'Chore', 'plural' => 'Chores']],
			'words' => []],   // no `words`: the account's (Part 14 step 24c)
		], implode(' | ', $kr['faults']) . ' ' . json_encode($kr['manifest']['kinds'] ?? null));
$check('MJ ... a module.json without kinds has none', ($m['kinds'] ?? null) === []);
$check('MJ ... a kind\'s module is the part before its first _', \Bfm\Core\Modules\ModuleKinds::moduleOf('osh_family_project') === 'osh');
$kind = static fn (array $change): array => $with(['kinds' => [array_filter(array_merge($course, $change), static fn (mixed $v): bool => $v !== null)]]);
$mj('kinds: not a list', $with(['kinds' => ['a' => $course]]), '`kinds` must be a list');
$mj('kinds: 11 of them', $with(['kinds' => array_map(static fn (int $n): array => ['name' => 'osh_k' . $n, 'label' => 'K' . $n,
	'plural' => 'Ks' . $n, 'levels' => [['name' => 'L']]], range(1, 11))]), 'at most 10');
$mj('kinds: an entry that is not an object', $with(['kinds' => ['osh_course']]), '`kinds` entry 1 must be an object');
$mj('kinds: a name without the module\'s id', $kind(['name' => 'abc_course']), 'must start with this module\'s id and _ (osh_)');
$mj('kinds: a name that is only the id', $kind(['name' => 'osh']), 'must have a `name` of the module\'s id');
$mj('kinds: a name with a capital', $kind(['name' => 'osh_Course']), 'must have a `name`');
$mj('kinds: a name with two _ together', $kind(['name' => 'osh__course']), 'must have a `name`');
$mj('kinds: a name of 41 characters', $kind(['name' => 'osh_' . str_repeat('c', 37)]), 'at most 40 in all');
// Part 14 step 24c (P14-Q5 A): a kind's `words` is read; its refusals are AZ's (tests/m1-words.php).
$mj('kinds: a kind\'s `words` of the wrong shape is refused by name', $kind(['words' => ['item' => 'Lesson']]),
	'`kinds` `osh_course` `words` `item` must be an object, {"singular": ..., "plural": ...}.');
$mj('kinds: a kind lists no tabs (P13-Q5 A)', $kind(['tabs' => ['grades']]), 'a kind lists no tabs');
$mj('kinds: a key a kind does not take', $kind(['icon' => 'book']), 'which a kind does not take');
$mj('kinds: no label', $kind(['label' => null]), 'needs `label`');
$mj('kinds: a label of 51 characters', $kind(['label' => str_repeat('C', 51)]), 'needs `label`');
$mj('kinds: a label with a line break', $kind(['label' => "Co\nurse"]), 'needs `label`');
$mj('kinds: no plural', $kind(['plural' => null]), 'needs `plural`');
$mj('kinds: no levels', $kind(['levels' => null]), 'needs `levels`');
$mj('kinds: no level at all', $kind(['levels' => []]), 'needs `levels`');
$mj('kinds: five levels', $kind(['levels' => array_fill(0, 5, ['name' => 'L'])]), 'needs `levels`');
$mj('kinds: a level that is not an object', $kind(['levels' => ['Unit']]), '`levels` entry 1 must be an object');
$mj('kinds: a level with another key', $kind(['levels' => [['name' => 'Unit', 'color' => 'red']]]), 'a level takes only `name` and `plural`');
$mj('kinds: a level with no name', $kind(['levels' => [['plural' => 'Units']]]), 'needs a `name`');
$mj('kinds: a level with an empty plural', $kind(['levels' => [['name' => 'Unit', 'plural' => '']]]), '`plural` must be 1 to 50');
$mj('kinds: a level whose name and s is too long', $kind(['levels' => [['name' => str_repeat('u', 50)]]]), 'give `plural`');
$mj('kinds: one name twice', $with(['kinds' => [$course, $course]]), '`kinds` names `osh_course` twice');
$mj('kinds: two kinds of one module called the same', $with(['kinds' => [$course, ['name' => 'osh_class'] + $course + ['label' => 'course']]]),
	'are both called');
$mj('kinds: two kinds of one module called the same, whatever the case', $with(['kinds' => [$course,
	array_merge($course, ['name' => 'osh_class', 'label' => 'COURSE'])]]), 'are both called');
$mj('top-level `comments` is refused: put it under tables (P10b-Q3 A)', $with(['comments' => ['lesson']]), 'put it under tables');
// `pages` is read since Part 6 step 14 (MP checks it). A top-level `words` became a kind's `words` and a
// table's `label` and `plural` (Part 14 step 24c), so it is refused saying where they go.
$mj('... and words, saying where words go', $with(['words' => []]), '`words` is said where the words belong');
$mj('`prefix` is not a field (worked out from the id)', $with(['prefix' => 'osh_']), '`prefix` is not a field');
$mj('no id', $with(['id' => null]), '`id` must be');
$mj('an id with a capital', $with(['id' => 'Osh']), '`id` must be');
$mj('an id of one letter', $with(['id' => 'o']), '`id` must be');
$mj('an id of 13', $with(['id' => 'oshoshoshoshx']), '`id` must be');
$mj('an id starting with a digit', $with(['id' => '9sh']), '`id` must be');
$mj('an id that is not the folder\'s name', $with(['id' => 'abc']), 'folder is named `osh`');
$mj('no name', $with(['name' => null]), '`name` must be');
$mj('an empty name', $with(['name' => '']), '`name` must be');
$mj('a name with a line break', $with(['name' => "Open\nSchoolhouse"]), '`name` must be');
$mj('a name with a space at the end', $with(['name' => 'Open ']), '`name` must be');
$mj('a name of 81', $with(['name' => str_repeat('n', 81)]), '`name` must be');
$mj('a version of two numbers', $with(['version' => '1.4']), '`version` must be');
$mj('a version with a leading zero', $with(['version' => '01.4.2']), '`version` must be');
$mj('a version given as a number', $with(['version' => 1.4]), '`version` must be');
$mj('no core', $with(['core' => null]), '`core` must be');
$mj('needs as a list', $with(['needs' => ['abc']]), '`needs` must be an object');
$mj('needs naming itself', $with(['needs' => ['osh' => '1.0.0']]), 'names this module itself');
$mj('needs naming a bad id', $with(['needs' => ['A-B' => '1.0.0']]), 'which is not a module id');
$mj('needs with a bad version', $with(['needs' => ['abc' => 'latest']]), 'not three whole numbers');
$mj('settings as an object', $with(['settings' => ['osh_x' => 1]]), '`settings` must be a list');
$mj('51 settings', $with(['settings' => array_map(static fn (int $i): array => ['name' => 'osh_s' . $i, 'type' => 'bool',
	'label' => 'S', 'default' => true], range(1, 51))]), 'at most 50');
$mj('a setting that is not an object', $with(['settings' => ['osh_x']]), 'must be an object');
$mj('a setting named without the id', $setting(['name' => 'abc_x', 'type' => 'bool', 'label' => 'X', 'default' => true]),
	'must start with this module\'s id');
$mj('a setting name with a dot', $setting(['name' => 'osh.x', 'type' => 'bool', 'label' => 'X', 'default' => true]),
	'must have a `name`');
$mj('a setting name of 65', $setting(['name' => 'osh_' . str_repeat('x', 61), 'type' => 'bool', 'label' => 'X', 'default' => true]),
	'at most 64');
$mj('a setting type that does not exist', $setting(['name' => 'osh_x', 'type' => 'float', 'label' => 'X', 'default' => 1]),
	'must have a `type`');
$mj('a setting with no label', $setting(['name' => 'osh_x', 'type' => 'bool', 'default' => true]), 'needs a `label`');
$mj('a bool with a min', $setting(['name' => 'osh_x', 'type' => 'bool', 'label' => 'X', 'default' => true, 'min' => 0]),
	'which a bool setting does not take');
$mj('a bool with no default', $setting(['name' => 'osh_x', 'type' => 'bool', 'label' => 'X']), 'needs `default`');
$mj('a bool default of "yes"', $setting(['name' => 'osh_x', 'type' => 'bool', 'label' => 'X', 'default' => 'yes']), 'true or false');
$mj('an int default below min', $setting(['name' => 'osh_x', 'type' => 'int', 'label' => 'X', 'min' => 1, 'max' => 9, 'default' => 0]),
	'from `min` to `max`');
$mj('an int with min above max', $setting(['name' => 'osh_x', 'type' => 'int', 'label' => 'X', 'min' => 9, 'max' => 1, 'default' => 5]),
	'from `min` to `max`');
$mj('an int default of 80.5', $setting(['name' => 'osh_x', 'type' => 'int', 'label' => 'X', 'min' => 0, 'max' => 100, 'default' => 80.5]),
	'whole number');
$mj('an int max of two thousand million', $setting(['name' => 'osh_x', 'type' => 'int', 'label' => 'X', 'min' => 0,
	'max' => 2000000000, 'default' => 1]), 'whole number from');
$mj('a choice default that is not a choice', $setting(['name' => 'osh_x', 'type' => 'choice', 'label' => 'X',
	'choices' => ['a', 'b'], 'default' => 'c']), 'must be one of `choices`');
$mj('a choice named twice', $setting(['name' => 'osh_x', 'type' => 'choice', 'label' => 'X', 'choices' => ['a', 'a'],
	'default' => 'a']), 'names one choice twice');
$mj('no choices', $setting(['name' => 'osh_x', 'type' => 'choice', 'label' => 'X', 'choices' => [], 'default' => 'a']),
	'`choices` must be a list');
$mj('a text default longer than max', $setting(['name' => 'osh_x', 'type' => 'text', 'label' => 'X', 'max' => 3, 'default' => 'four']),
	'no longer than `max`');
$mj('a text max of 2000', $setting(['name' => 'osh_x', 'type' => 'text', 'label' => 'X', 'max' => 2000, 'default' => '']),
	'from 1 to 1000');
$mj('a setting named twice', $with(['settings' => [
	['name' => 'osh_x', 'type' => 'bool', 'label' => 'X', 'default' => true],
	['name' => 'osh_x', 'type' => 'bool', 'label' => 'Y', 'default' => false],
	]]), 'names `osh_x` twice');

// Part 6 step 13: permissions.
$perm   = static fn (array $one): array => $with(['permissions' => [$one]]);
$okPerm = ['name' => 'osh.quiz.take', 'scope' => 'project', 'label' => 'Take quizzes', 'description' => 'Answer the quizzes.'];
$pr     = ModuleManifest::read($json($with(['permissions' => [$okPerm + ['group' => 'Quizzes'],
	['name' => 'osh.grades.see_all', 'scope' => 'site', 'label' => 'See every grade', 'description' => 'Every grade on the site.']]])), 'osh');

$check('MJ permissions read by name, in the file\'s order, with scope, group, label and description', $pr['manifest'] !== null
	&& ($pr['manifest']['permissions'] ?? null) === [
		'osh.quiz.take'      => ['scope' => 'project', 'group' => 'Quizzes', 'label' => 'Take quizzes', 'description' => 'Answer the quizzes.',
			'roles' => []],
		'osh.grades.see_all' => ['scope' => 'site', 'group' => '', 'label' => 'See every grade', 'description' => 'Every grade on the site.',
			'roles' => []],
		], json_encode($pr));
$check('MJ no permissions: an empty list', ($m['permissions'] ?? null) === []);
$mj('permissions as an object', $with(['permissions' => ['osh.x.y' => 1]]), '`permissions` must be a list');
$mj('51 permissions', $with(['permissions' => array_map(static fn (int $i): array => ['name' => 'osh.p' . $i . '.x', 'scope' => 'site',
	'label' => 'P', 'description' => 'D'], range(1, 51))]), 'at most 50');
$mj('a permission that is not an object', $with(['permissions' => ['osh.quiz.take']]), 'must be an object');
$mj('a permission name with a capital', $perm(['name' => 'osh.Quiz'] + $okPerm), 'must have a `name`');
$mj('a permission name of one part', $perm(['name' => 'osh'] + $okPerm), 'must have a `name`');
$mj('a permission named for another module', $perm(['name' => 'abc.quiz.take'] + $okPerm), 'must start with this module\'s id and a dot');
$mj('a permission named with the id and _ (a setting\'s form)', $perm(['name' => 'osh_quiz.take'] + $okPerm), 'must start with this module\'s id and a dot');
$mj('a permission with no scope', $perm(array_diff_key($okPerm, ['scope' => 1])), 'needs a `scope`');
$mj('a permission scope of "account"', $perm(['scope' => 'account'] + $okPerm), 'needs a `scope`');
$mj('a permission with no label', $perm(array_diff_key($okPerm, ['label' => 1])), 'needs a `label`');
$mj('a permission label of 101', $perm(['label' => str_repeat('l', 101)] + $okPerm), 'needs a `label`');
$mj('a permission with no description', $perm(array_diff_key($okPerm, ['description' => 1])), 'needs a `description`');
$mj('a permission description of 301', $perm(['description' => str_repeat('d', 301)] + $okPerm), 'needs a `description`');
$mj('a permission group of 61', $perm($okPerm + ['group' => str_repeat('g', 61)]), '`group` must be 1 to 60');
$mj('a permission group that is empty', $perm($okPerm + ['group' => '']), '`group` must be 1 to 60');
// Part 13 step 23e turned this round: `roles` is read; a role's name in it
// (not its key) is refused as such. Every other case is in section AY.
$mj('suggested roles name keys, not names (Part 13)', $perm($okPerm + ['roles' => ['Lead']]), '`Lead` is not the key of a starting role');
$mj('a permission key nobody reads', $perm($okPerm + ['colour' => 'red']), 'which a permission does not take');
$mj('a permission named twice', $with(['permissions' => [$okPerm, $okPerm]]), 'names `osh.quiz.take` twice');

// Part 6 step 13: a typed or stored setting value, checked.
$sInt  = $m['settings']['osh_pass_mark'];
$sBool = $m['settings']['osh_hints'];
$sCh   = $m['settings']['osh_order'];
$sText = $m['settings']['osh_motto'];
$check('MJ value int: "90" and " 90 " are 90; "-5", "101", "9.5", "", "1e2" are refused', ModuleManifest::check($sInt, '90') === 90
	&& ModuleManifest::check($sInt, ' 90 ') === 90 && ModuleManifest::check($sInt, '-5') === null && ModuleManifest::check($sInt, '101') === null
	&& ModuleManifest::check($sInt, '9.5') === null && ModuleManifest::check($sInt, '') === null && ModuleManifest::check($sInt, '1e2') === null);
$check('MJ value int: a negative range works (-10 in -20..-5)', ModuleManifest::check(['type' => 'int', 'min' => -20, 'max' => -5,
	'default' => -10, 'label' => 'X'], '-10') === -10);
$check('MJ value bool: "1" is 1, "0" is 0, "on", "true", " 1" refused', ModuleManifest::check($sBool, '1') === 1
	&& ModuleManifest::check($sBool, '0') === 0 && ModuleManifest::check($sBool, 'on') === null && ModuleManifest::check($sBool, 'true') === null
	&& ModuleManifest::check($sBool, ' 1') === null);
$check('MJ value choice: exactly one of the choices', ModuleManifest::check($sCh, 'shuffled') === 'shuffled'
	&& ModuleManifest::check($sCh, 'Shuffled') === null && ModuleManifest::check($sCh, ' shuffled') === null);
$check('MJ value text: line breaks kept as \n, ends trimmed', ModuleManifest::check($sText, " a\r\nb\rc \n") === "a\nb\nc");
$check('MJ value text: a tab is allowed; another control character, more than max, or bad UTF-8 is refused',
	ModuleManifest::check($sText, "a\tb") === "a\tb" && ModuleManifest::check($sText, "a\x07b") === null
	&& ModuleManifest::check($sText, str_repeat('x', 21)) === null && ModuleManifest::check($sText, str_repeat('é', 20)) === str_repeat('é', 20)
	&& ModuleManifest::check($sText, "\xC3\x28") === null);
$check('MJ value: stored as text the check reads back', ModuleManifest::check($sInt, ModuleManifest::stored(90)) === 90
	&& ModuleManifest::check($sBool, ModuleManifest::stored(0)) === 0 && ModuleManifest::stored('a') === 'a');
$check('MJ value: each type\'s rule in words', ModuleManifest::ruleText($sInt) === 'Pass mark (%): a whole number from 0 to 100.'
	&& ModuleManifest::ruleText($sBool) === 'Show hints: on or off.' && ModuleManifest::ruleText($sCh) === 'Question order: one of the choices listed.'
	&& ModuleManifest::ruleText($sText) === 'Motto: text of at most 20 characters, with no control characters.');

// Part 6 step 13: the permission add path.
$reg = \Bfm\Core\Permissions\PermissionRegistry::core();
$reg->registerModule('osh', 'Open Schoolhouse', $pr['manifest']['permissions']);
$check('MJ registerModule: each permission registered in its scope, from the module', $reg->scopeOf('osh.quiz.take') === 'project'
	&& $reg->scopeOf('osh.grades.see_all') === 'site' && ($reg->get('osh.quiz.take')['source'] ?? '') === 'module osh');
$check('MJ ... grouped as the module\'s own, headed by its name (and group)', $reg->groupTitle('module:osh:Quizzes') === 'Open Schoolhouse: Quizzes'
	&& $reg->groupTitle('module:osh') === 'Open Schoolhouse' && $reg->groupTitle('items') === null
	&& ($reg->grouped('project')['module:osh:Quizzes'] ?? null) === ['osh.quiz.take']);
$check('MJ ... after every core group on the editor', array_slice(array_keys($reg->grouped('project')), -1) === ['module:osh:Quizzes']
	&& array_slice(array_keys($reg->grouped('site')), -1) === ['module:osh']);
$reg2 = \Bfm\Core\Permissions\PermissionRegistry::core();
$said = $thrown(static fn () => $reg2->registerModule('osh', 'O', ['osh.a.b' => $pr['manifest']['permissions']['osh.quiz.take'],
	'abc.x.y' => $pr['manifest']['permissions']['osh.quiz.take']]));
$check('MJ ... all or none: a name outside the prefix refuses the lot and adds nothing', str_contains($said, 'must start with "osh."')
	&& !$reg2->has('osh.a.b'), $said);
$reg3 = \Bfm\Core\Permissions\PermissionRegistry::core();
$reg3->registerModule('osh', 'O', ['osh.a.b' => ['scope' => 'site', 'group' => 'people', 'label' => 'A', 'description' => 'D']]);
$check('MJ ... a module group named like a core group stays apart from it', ($reg3->grouped('site')['people'] ?? [])
	=== \Bfm\Core\Permissions\PermissionRegistry::core()->grouped('site')['people'] && $reg3->groupTitle('module:osh:people') === 'O: people');

$many = ModuleManifest::read($json($with(['id' => 'Osh', 'version' => 'x', 'colour' => 1])), 'osh');
$check('MJ every fault is reported at once, not only the first', $many['manifest'] === null && count($many['faults']) >= 3,
	implode(' | ', $many['faults']));
$check('MJ a fault quotes a strange key safely (no line breaks)', !str_contains(implode(' ',
	ModuleManifest::read("{\"a\\nb\": 1, \"id\": \"osh\"}", 'osh')['faults']), "\n"));

$check('MJ core 0.15.0 on a 0.14.0 site is too new, said plainly',
	ModuleManifest::coreFault(['core' => '0.15.0'], '0.14.0') === 'It needs BlueFusionMetrics 0.15.0 or later; this site is 0.14.0.');
$check('MJ core 0.14.0 and older are fine', ModuleManifest::coreFault(['core' => '0.14.0'], '0.14.0') === null
	&& ModuleManifest::coreFault(['core' => '0.9.0'], '0.14.0') === null);
$check('MJ versions compare number by number (1.10.0 is newer than 1.9.0)',
	ModuleManifest::compare('1.10.0', '1.9.0') === 1 && ModuleManifest::compare('1.0.0', '1.0.0') === 0
	&& ModuleManifest::compare('0.9.9', '1.0.0') === -1);
$check('MJ this site is 1.1.0 (T1 Part 5; changed with core/version.php at each release)', bfm_core_version() === '1.1.0', bfm_core_version());

// ------------------------------------------------------------------ MF

$mf = $tmpRoot . DIRECTORY_SEPARATOR . 'mf';

$layout = [
	'module.json'          => '{}',
	'plugin.cbs'           => 'x',
	'install.cbs'          => 'x',
	'actions.cbs'          => 'x',
	'pages/quiz.cbs'       => 'x',
	'pages/grade-book.cbs' => 'x',
	'mail/reminder.cbs'    => 'x',
	'data/questions.tsv'   => "a\tb\n",
	'assets/site.css'      => 'p{}',
	'assets/img/icon.png'  => 'png',
	'assets/a/b/c/x.webp'  => 'w',
	'assets/fonts/f.woff2' => 'f',
	'assets/photo_1.jpg'   => 'j',
	];

$put($mf . '/good', $layout);
$walk = ModuleFolder::walk($mf . '/good');

$check('MF every allowed kind in every allowed place: no fault', $walk['faults'] === [], implode(' | ', $walk['faults']));
$check('MF ... every file listed by its path with /, sorted', array_keys($walk['files']) === (static function () use ($layout): array
	{
	$k = array_keys($layout);
	sort($k, SORT_STRING);

	return $k;
	})(), implode(' ', array_keys($walk['files'])));
$check('MF ... the fingerprint is 32 bytes', is_string($walk['fingerprint']) && strlen($walk['fingerprint']) === 32);
$check('MF ... and the same when walked again', ModuleFolder::walk($mf . '/good')['fingerprint'] === $walk['fingerprint']);

touch($mf . '/good/pages/quiz.cbs', time() + 120);
clearstatcache();
$touched = ModuleFolder::walk($mf . '/good')['fingerprint'];
$check('MF a file touched changes the fingerprint', $touched !== null && $touched !== $walk['fingerprint']);

$put($mf . '/good', ['data/more.tsv' => 'x']);
$added = ModuleFolder::walk($mf . '/good')['fingerprint'];
$check('MF a file added changes it again', $added !== null && $added !== $touched);

file_put_contents($mf . '/good/data/more.tsv', 'xy');
clearstatcache();
$check('MF a file\'s size changed changes it again', ModuleFolder::walk($mf . '/good')['fingerprint'] !== $added);

$mfBad = static function (string $what, array $files, string $words) use ($check, $put, $mf): void
	{
	static $n = 0;
	$dir = $mf . '/bad' . ++$n;
	$put($dir, ['module.json' => '{}'] + $files);
	$walk = ModuleFolder::walk($dir);
	$said = implode(' | ', $walk['faults']);
	$check('MF ' . $what, str_contains($said, $words), $said);
	};

$mfBad('a README.md at the top', ['README.md' => 'x'], 'README.md: at the top of the folder a module holds only');
$mfBad('a .php file', ['pages/x.php' => '<?php'], 'pages/x.php: pages/ holds only .cbs');
$mfBad('a .php file at the top', ['run.php' => '<?php'], 'run.php: at the top');
$mfBad('a .tpl file', ['pages/x.tpl' => 'x'], 'pages/ holds only .cbs');
$mfBad('an SVG, with the reason', ['assets/icon.svg' => '<svg/>'], 'SVG can carry script');
$mfBad('an .htaccess', ['.htaccess' => 'x'], '.htaccess: at the top');
$mfBad('a hidden folder', ['.git/config' => 'x'], '.git/: a module\'s folders are');
$mfBad('a folder that is not one of the four', ['lib/x.cbs' => 'x'], 'lib/: a module\'s folders are');
$mfBad('a folder inside pages/', ['pages/sub/x.cbs' => 'x'], 'pages/sub/: pages/ holds files, not folders');
$mfBad('assets four folders deep', ['assets/a/b/c/d/x.png' => 'x'], 'at most 3 folders deep');
$mfBad('a capital in a file name', ['pages/Quiz.cbs' => 'x'], 'a file name is lower-case');
$mfBad('a space in a folder name', ['assets/my img/x.png' => 'x'], 'a folder name is lower-case');
$mfBad('a file with no extension in data/', ['data/notes' => 'x'], 'data/ holds only .tsv');
$mfBad('a .cbs over 256 KB', ['plugin.cbs' => str_repeat('x', ModuleFolder::MAX_SHEET_BYTES + 1)], 'at most 256 KB');
$mfBad('a file over 5 MB', ['assets/big.png' => str_repeat('x', ModuleFolder::MAX_FILE_BYTES + 1)], 'a file may be at most 5 MB');

$noJson = $mf . '/nojson';
$put($noJson, ['plugin.cbs' => 'x']);
$check('MF no module.json', in_array('There is no module.json at the top of the folder.', ModuleFolder::walk($noJson)['faults'], true));
$check('MF a folder that is not there', ModuleFolder::walk($mf . '/nothing')['faults'] === ['The module\'s folder is not there.']
	&& ModuleFolder::walk($mf . '/nothing')['fingerprint'] === null);

$crowd = $mf . '/crowd';
$put($crowd, ['module.json' => '{}', 'assets/f0.css' => '']);

for ($i = 1; $i < ModuleFolder::MAX_FILES; $i++)
	{
	file_put_contents($crowd . '/assets/f' . $i . '.png', '');
	}

$cw = ModuleFolder::walk($crowd);
$check('MF 501 files: refused, the walk stops, no fingerprint', $cw['fingerprint'] === null
	&& str_contains(implode(' ', $cw['faults']), 'more than 500 files') && count($cw['files']) === ModuleFolder::MAX_FILES,
	count($cw['files']) . ' files, ' . implode(' | ', $cw['faults']));

$check('MF pathFault (for a zip entry): pages/a.cbs is fine', ModuleFolder::pathFault('pages/a.cbs', 10) === null);
$check('MF pathFault: ../x.cbs is refused', ModuleFolder::pathFault('../x.cbs', 10) !== null);
$check('MF pathFault: a 6 MB picture is refused', str_contains((string) ModuleFolder::pathFault('assets/a.png', 6 * 1048576), 'at most 5 MB'));

// Part 6b step 15d: what the bytes may hold (host guide rules 6 and 8).
$cf = static fn (string $path, string $bytes): ?string => ModuleFolder::contentFault($path, $bytes);

$check('MF content: a clean .cbs, .tsv, .css, module.json (with a byte-order mark) and a picture with NUL bytes pass',
	$cf('plugin.cbs', "{on home.blocks}<p>é</p>{/on}\n") === null && $cf('data/a.tsv', "a\tb\n") === null
	&& $cf('assets/a.css', 'p{}') === null && $cf('module.json', "\u{FEFF}{}") === null
	&& $cf('assets/a.png', "\x89PNG\r\n\x1a\n\0\0\xFF") === null);
$check('MF content: a .png holding __HALT_COMPILER is refused, naming the file',
	$cf('assets/img/a.png', "\x89PNG\r\n\x1a\n<?php __HALT_COMPILER(); ?>")
	=== 'assets/img/a.png holds __HALT_COMPILER, which only a PHP archive needs. A module may not carry it, in any kind of file.',
	(string) $cf('assets/img/a.png', "\x89PNG<?php __HALT_COMPILER(); ?>"));
$check('MF content: ... in any case, in any kind of file (a .woff2, a .tsv, a .jpg)', $cf('assets/f.woff2', 'x__Halt_Compiler') !== null
	&& $cf('data/a.tsv', "a\t__halt_compiler\n") !== null && $cf('assets/b.jpg', "\xFF\xD8__HALT_COMPILER") !== null);
$check('MF content: a NUL byte in a .cbs is refused, naming its byte',
	$cf('plugin.cbs', "{* a\0 *}") === 'plugin.cbs: a .cbs file must be UTF-8 text with no NUL byte, and byte 5 is a NUL byte.',
	(string) $cf('plugin.cbs', "{* a\0 *}"));
$check('MF content: ... and in a .tsv, a .css and module.json', str_contains((string) $cf('data/a.tsv', "a\0"), 'byte 2 is a NUL byte')
	&& str_contains((string) $cf('assets/a.css', "\0p{}"), 'a .css file must be UTF-8 text with no NUL byte, and byte 1')
	&& str_contains((string) $cf('module.json', "{}\0"), 'module.json must be UTF-8 text with no NUL byte, and byte 3'));
$check('MF content: invalid UTF-8 in a .css is refused at its first bad byte',
	$cf('assets/a.css', "p{}\xC3\x28") === 'assets/a.css: a .css file must be UTF-8 text, and byte 4 is not valid UTF-8.',
	(string) $cf('assets/a.css', "p{}\xC3\x28"));
$check('MF content: an overlong form, a surrogate, a code point past U+10FFFF and a cut-off sequence are each refused at their byte',
	str_contains((string) $cf('a.cbs', "ab\xC0\xAF"), 'byte 3 is not') && str_contains((string) $cf('a.cbs', "\xED\xA0\x80"), 'byte 1 is not')
	&& str_contains((string) $cf('a.cbs', "x\xF4\x90\x80\x80"), 'byte 2 is not') && str_contains((string) $cf('a.cbs', "é\xE2\x82"), 'byte 3 is not'));
$check('MF content: a NUL byte before bad UTF-8 is the one named', str_contains((string) $cf('a.tsv', "\0\xFF"), 'byte 1 is a NUL byte')
	&& str_contains((string) $cf('a.tsv', "\xFF\0"), 'byte 1 is not valid UTF-8'));
$check('MF content: a phar hidden in gzip data in a .tsv is refused (rule 8 covers what rule 6 cannot see)',
	$cf('data/a.tsv', (string) gzencode("<?php __HALT_COMPILER(); ?>" . str_repeat('x', 200))) !== null);

$put($mf . '/bytes', ['module.json' => '{}', 'plugin.cbs' => "x\0", 'assets/a.png' => 'PNG __HALT_COMPILER', 'data/a.tsv' => "ok\n",
	'assets/b.css' => 'p{}']);
$bw = ModuleFolder::walk($mf . '/bytes');
$bf = ModuleFolder::contentFaults($mf . '/bytes', $bw['files']);
$check('MF contentFaults: walk() reads no contents, so the folder walks without fault', $bw['faults'] === [], implode(' | ', $bw['faults']));
$check('MF contentFaults: one fault per refused file, by path; the clean files none', count($bf) === 2
	&& str_starts_with($bf[0], 'assets/a.png holds __HALT_COMPILER') && str_starts_with($bf[1], 'plugin.cbs: a .cbs file'), implode(' | ', $bf));
$check('MF contentFaults: every file of the good folder passes',
	ModuleFolder::contentFaults($mf . '/good', ModuleFolder::walk($mf . '/good')['files']) === []);
$check('MF contentFaults: a folder named through a stream wrapper is not read', ModuleFolder::contentFaults('phar://' . $mf . '/bytes',
	$bw['files']) === ['The module\'s folder is not a plain path, so its files were not read.']);
file_put_contents($mf . '/bytes/data/a.tsv', "ok, and longer now\n");
clearstatcache();
$check('MF contentFaults: a file whose size changed since the walk is not passed', in_array('data/a.tsv could not be read whole.'
	. ' Check the module again once its files have stopped changing.', ModuleFolder::contentFaults($mf . '/bytes', $bw['files']), true));

// ------------------------------------------------------------------ PH
// Part 6b step 15c: core/bootstrap.php (required above, as every bin/
// script and public/index.php require it) took the phar reader away.

$check('PH the phar wrapper is gone', !in_array('phar', stream_get_wrappers(), true), implode(' ', stream_get_wrappers()));
$check('PH ... so phar:// opens nothing', @file_get_contents('phar://' . __FILE__ . '/x.php') === false
	&& !@is_file('phar://' . __FILE__ . '/x.php') && @fopen('phar://' . __FILE__ . '/x.php', 'rb') === false);
$check('PH ... and the plain-file wrapper is still there', in_array('file', stream_get_wrappers(), true)
	&& is_file(__FILE__));

// ------------------------------------------------------------------ MR

(static function () use ($check, $thrown, $services, $basePath, $tmpRoot, $put, $json, $rmTree, $clearRows, $addRow, $turnOn, $newAccount): void
	{
	$boot      = $services();
	$pdo       = $boot->get(\PDO::class);
	$accountId = null;
	$mods      = $tmpRoot . DIRECTORY_SEPARATOR . 'mr';

	$module = static function (string $id, array $extra = []) use ($put, $json, $mods): void
		{
		$put($mods . '/' . $id, ['module.json' => $json($extra + ['id' => $id, 'name' => 'Module ' . $id, 'version' => '1.0.0',
			'core' => '0.14.0']), 'plugin.cbs' => '']);
		};

	try
		{
		$clearRows($pdo);
		$accountId = $newAccount($pdo, 'm1-registry');
		bfm_selftest_seed($pdo, $accountId);

		$module('zqaa', ['settings' => [['name' => 'zqaa_x', 'type' => 'bool', 'label' => 'X', 'default' => true]]]);
		$module('zqab', ['needs' => ['zqaa' => '1.0.0'], 'settings' => [['name' => 'zqab_y', 'type' => 'int', 'label' => 'Y',
			'min' => 0, 'max' => 5, 'default' => 2]]]);
		$module('zqac', ['needs' => ['zqab' => '2.0.0']]);
		$module('zqad', ['needs' => ['zqzz' => '1.0.0']]);
		$module('zqae', ['needs' => ['zqaf' => '1.0.0']]);
		$module('zqaf', ['needs' => ['zqae' => '1.0.0']]);
		$module('zqag', ['core' => '9.0.0']);
		$module('zqah', ['settings' => [['name' => 'zqah_z', 'type' => 'bool', 'label' => 'Z', 'default' => false]]]);
		$module('zqai');
		$module('zqaj');
		$module('zqak');
		$module('zqal', ['needs' => ['zqak' => '1.0.0']]);
		$module('zqam', ['needs' => ['zqan' => '1.0.0']]);
		$module('zqan');
		$module('zqao');
		$put($mods . '/zqao', ['notes.md' => 'x']);
		mkdir($mods . '/.zqaa-previous');

		$fp = static fn (string $id): ?string => ModuleFolder::walk($mods . '/' . $id)['fingerprint'];

		foreach (['zqaa', 'zqab', 'zqac', 'zqad', 'zqae', 'zqaf', 'zqag', 'zqak', 'zqal', 'zqam', 'zqan'] as $id)
			{
			$addRow($pdo, $id, '1.0.0', 'ready', $fp($id));
			}

		$addRow($pdo, 'zqah', '1.0.0', 'needs_update', $fp('zqah'));
		$addRow($pdo, 'zqai', '1.0.0', 'ready', str_repeat("\0", 32));
		$addRow($pdo, 'zqaj', '0.9.0', 'ready', $fp('zqaj'));
		$addRow($pdo, 'zqao', '1.0.0', 'ready', $fp('zqao'));

		foreach (['zqaa', 'zqab', 'zqac', 'zqad', 'zqae', 'zqaf', 'zqag', 'zqah', 'zqai', 'zqaj', 'zqal', 'zqam', 'zqan', 'zqao'] as $id)
			{
			$turnOn($pdo, $accountId, $id);
			}

		$turnOn($pdo, $accountId, 'zqak', true);

		$make = static function (?int $account) use ($mods, $pdo, $basePath): ModuleRegistry
			{
			$tenant = new TenantContext();

			if ($account !== null)
				{
				$tenant->bind($account);
				}

			return new ModuleRegistry($mods, static fn (): \PDO => $pdo, $tenant, new Logger(sys_get_temp_dir()), '0.14.0',
				sys_get_temp_dir(), $basePath);
			};

		$reg    = $make($accountId);
		$drawn  = $reg->drawn();
		$ids    = array_column($drawn, 'id');
		$faults = implode(' | ', $reg->faults());

		$check('MR drawn: only the modules that pass every rule, needs first, then by id (zqan before zqam)',
			$ids === ['zqaa', 'zqab', 'zqan', 'zqam'], implode(' ', $ids));
		$check('MR ... each with its folder, version and settings (a bool reads 1)',
			($drawn[0] ?? null) === ['id' => 'zqaa', 'dir' => $mods . DIRECTORY_SEPARATOR . 'zqaa', 'version' => '1.0.0',
				'settings' => ['zqaa_x' => 1]] && ($drawn[1]['settings'] ?? null) === ['zqab_y' => 2], json_encode($drawn[0] ?? null));

		foreach ([
			['zqac', 'needs `zqab` 2.0.0 or later, and 1.0.0 is on', 'a module needing a newer version of another'],
			['zqad', 'needs `zqzz`, which is not drawn', 'a module needing one the site does not have'],
			['zqae', 'need each other in a circle', 'two modules needing each other (one)'],
			['zqaf', 'need each other in a circle', '... (the other)'],
			['zqag', 'needs BlueFusionMetrics 9.0.0 or later', 'a module needing a newer core (P5-Q7 A)'],
			['zqah', 'not ready (needs update)', 'a module that is not ready'],
			['zqai', 'files have changed since the Modules page checked them', 'a folder changed since its check (P5 note 8)'],
			['zqaj', 'files are version 1.0.0 and the site checked version 0.9.0', 'files of another version than the row'],
			['zqal', 'needs `zqak`', 'a module needing one that is off for the account'],
			['zqao', 'notes.md: at the top', 'a folder holding a file a module may not carry'],
		] as [$id, $words, $what])
			{
			$check('MR left out: ' . $what, str_contains($faults, 'Module `' . $id . '`: ') && str_contains($faults, $words), $faults);
			}

		$check('MR a module that is off is left out and is no fault', !str_contains($faults, 'Module `zqak`'), $faults);

		touch($mods . '/zqaa/plugin.cbs', time() + 120);
		clearstatcache();
		$after = $make($accountId);
		$check('MR a file touched in zqaa: zqaa is left out, and zqab with it (it needs zqaa)',
			array_column($after->drawn(), 'id') === ['zqan', 'zqam'], implode(' ', array_column($after->drawn(), 'id')));

		$check('MR the list is worked out once a request (the same answer, nothing asked again)', $reg->drawn() === $drawn);
		$check('MR no account bound: nothing drawn', $make(null)->drawn() === []);

		$names = $make($accountId)->settingNames();
		$check('MR settingNames: every setting of every READY module on the site, sorted (zqah is not ready)',
			in_array('zqaa_x', $names, true) && in_array('zqab_y', $names, true) && !in_array('zqah_z', $names, true)
			&& $names === (static function () use ($names): array { $s = $names; sort($s, SORT_STRING); return $s; })(),
			implode(' ', $names));

		$check('MR folders(): every module folder, sorted, without the site\'s own .zqaa-previous',
			$reg->folders() === ['zqaa', 'zqab', 'zqac', 'zqad', 'zqae', 'zqaf', 'zqag', 'zqah', 'zqai', 'zqaj', 'zqak', 'zqal',
				'zqam', 'zqan', 'zqao'], implode(' ', $reg->folders()));

		$one = $reg->read('zqaa');
		$check('MR read(): a good folder has no fault and its manifest', $one['faults'] === [] && ($one['manifest']['id'] ?? '') === 'zqaa',
			implode(' | ', $one['faults']));
		$check('MR read(): a folder holding a file it may not, says so', str_contains(implode(' ', $reg->read('zqao')['faults']), 'notes.md'));
		$check('MR read(): core too old, says so', str_contains(implode(' ', $reg->read('zqag')['faults']), 'needs BlueFusionMetrics 9.0.0'));
		$check('MR read(): a folder name that is no id', str_contains(implode(' ', $reg->read('Bad-Name')['faults']), 'named with its id'));

		$reserved = $reg->reservedIds();

		foreach (['core', 'm', 'modules', 'projects', 'login', 'admin', 'files', 'item', 'auth', 'log', 'themes'] as $word)
			{
			$check('MR P5-Q1: `' . $word . '` is reserved (read from core\'s own lists)', in_array($word, $reserved, true));
			}

		$router = new \Bfm\Core\Http\Router();
		((require $basePath . '/core/routes.php')())($router);
		$tails  = [];

		foreach ($router->all() as $route)
			{
			if (preg_match('~\A/projects/\{[^}]+\}/([a-z][a-z0-9_-]*)~', $route['pattern'], $hit) === 1)
				{
				$tails[$hit[1]] = true;
				}
			}

		$check('MR P5-Q1: every address part after /projects/{id}/ is reserved (' . implode(', ', array_keys($tails)) . ')',
			$tails !== [] && array_diff(array_keys($tails), $reserved) === []);
		$check('MR P5-Q1: osh, zqaa and bfmtest0 are not', !in_array('osh', $reserved, true) && !in_array('zqaa', $reserved, true)
			&& !in_array('bfmtest0', $reserved, true));
		$check('MR idFault names the clash in plain words', str_contains((string) $reg->idFault('files'), 'a word BlueFusionMetrics itself uses')
			&& $reg->idFault('osh') === null);

		$early = $thrown(static fn () => $reg->tableInfo('zqaa', $mods . '/zqaa', 'note'));
		$check('MR table facts are refused before the engine\'s host is registered (they would seal the lists)',
			str_starts_with($early, 'LogicException') && !class_exists(SheetParser::class, false), $early);
		}
	catch (\Throwable $e)
		{
		$check('MR ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		$clearRows($pdo);

		if ($accountId !== null)
			{
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		$rmTree($mods);
		}
	})();

// ------------------------------------------------------------------ PD

(static function () use ($check, $thrown, $services, $basePath, $tmpRoot, $put, $json, $rmTree, $clearRows, $addRow, $turnOn, $newAccount): void
	{
	$boot      = $services();
	$pdo       = $boot->get(\PDO::class);
	$accountId = null;
	$c         = null;
	$saved     = $basePath . '/storage/cache/sheets';
	$mods      = $tmpRoot . DIRECTORY_SEPARATOR . 'pd';
	$module    = $mods . DIRECTORY_SEPARATOR . 'bfmtest0';

	try
		{
		$clearRows($pdo);

		// bfmtest0, copied as it ships in tests/, and bfmtestx: a second ready
		// module with one setting, so $setting carries a field not bfmtest0's.
		foreach (['module.json', 'install.cbs', 'plugin.cbs'] as $file)
			{
			$put($module, [$file => (string) file_get_contents($basePath . '/tests/modules/bfmtest0/' . $file)]);
			}

		$put($mods . '/bfmtestx', ['module.json' => $json(['id' => 'bfmtestx', 'name' => 'Test module x', 'version' => '0.1.0',
			'core' => '0.14.0', 'settings' => [['name' => 'bfmtestx_other', 'type' => 'text', 'label' => 'Other', 'max' => 10,
			'default' => 'OTHER']]])]);

		$accountId = $newAccount($pdo, 'm1-points');
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => 'owner@m1.local', 'd' => 'Olive Owner', 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
		$owner = (int) $pdo->lastInsertId();

		foreach (['bfmtest0', 'bfmtestx'] as $id)
			{
			$walk = ModuleFolder::walk($mods . DIRECTORY_SEPARATOR . $id);
			$check('PD the ' . $id . ' folder passes the walk', $walk['faults'] === [], implode(' | ', $walk['faults']));
			$addRow($pdo, $id, '0.1.0', 'ready', $walk['fingerprint']);
			$turnOn($pdo, $accountId, $id);
			}

		// ------------------------------------------------- a visitor
		$v = $services();
		$v->value('modules.dir', $mods);
		$v->get(TenantContext::class)->bind($accountId);
		$own = $v->get(ModulePoints::class)->own();

		$check('PD a visitor: $reader has no id and no name, and the account\'s zone',
			$own['reader'] === ['id' => null, 'name' => null, 'zone' => 'America/Chicago'], json_encode($own['reader']));
		$check('PD $account is the account\'s name', $own['account'] === ['name' => 'm1-points'], json_encode($own['account']));
		$check('PD working out a visitor\'s records loads no engine class', !class_exists(SheetRegistry::class, false));

		// ------------------------------------------------- logged in as the Owner
		$tenant   = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$c = $services();
		$c->value('modules.dir', $mods);
		$c->get(TenantContext::class)->bind($accountId);
		$new = $sessions->create($owner, 'browser', 'password', '192.0.2.8', 'm1-selftest');
		[$rec, $user] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $user);

		$registry = $c->get(ModuleRegistry::class);
		$drawn    = $registry->drawn();

		$check('PD the registry draws bfmtest0 and bfmtestx from their rows, by id',
			array_column($drawn, 'id') === ['bfmtest0', 'bfmtestx'] && $registry->faults() === [],
			implode(' ', array_column($drawn, 'id')) . ' ' . implode(' | ', $registry->faults()));
		$check('PD ... bfmtest0 with its settings\' defaults from module.json',
			($drawn[0]['settings'] ?? null) === ['bfmtest0_greeting' => 'Hello <there>', 'bfmtest0_count' => 3], json_encode($drawn[0] ?? null));

		// The table, as step 12 will make it, named m_ (P5-Q1 A), on this
		// request's own connection: TEMPORARY, so nothing is left behind. With
		// the bin's columns (Part 10 step 19a), which every read asks of since
		// step 19b (a binned row is hidden).
		$cpdo = $c->get(\PDO::class);
		$cpdo->exec('CREATE TEMPORARY TABLE `m_bfmtest0_note` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,'
			. ' `account_id` BIGINT UNSIGNED NOT NULL, `created_at` DATETIME NULL, `updated_at` DATETIME NULL,'
			. ' `title` VARCHAR(200) NULL, `proj` BIGINT UNSIGNED NULL, `deleted_at` DATETIME NULL, `deleted_by_id` BIGINT UNSIGNED NULL)');
		$ins = $cpdo->prepare('INSERT INTO `m_bfmtest0_note` (account_id, created_at, title, proj) VALUES (:a, UTC_TIMESTAMP(), :t, :p)');

		foreach ([
			[$accountId, 'Beta', null],
			[$accountId, 'Alpha', null],
			[$accountId, '<b>bold</b>', null],
			[$accountId + 1000000, 'Another account', null],
			[$accountId, 'A project nobody may see', 999999999],
		] as [$a, $t, $p])
			{
			$ins->execute(['a' => $a, 't' => $t, 'p' => $p]);
			}

		// A clean start, so the first draw parses and saves.
		foreach (glob($saved . '/bfmtest0/*.php') ?: [] as $old)
			{
			@unlink($old);
			}

		$html  = '';
		$error = $thrown(static function () use ($c, $accountId, &$html): void
			{
			$html = $c->get(Engine::class)->render('home', ['account' => $accountId, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI]);
			});

		$mp    = $c->get(ModulePoints::class);
		$block = (int) strpos($html, '<div class="bfmtest0">');

		$check('PD the real home.tpl through the real Engine draws bfmtest0\'s {on home.blocks}',
			$error === '' && $block > 0, $error !== '' ? $error : implode(' | ', $mp->faults()));
		$check('PD ... inside <main>, after the Log in button, where home.tpl fires it',
			strpos($html, '>Log in</a>') !== false
			&& $block > (int) strpos($html, '>Log in</a>') && $block < (int) strpos($html, '</main>'));
		$check('PD ... with $reader.name and $account.name filled by the site', str_contains($html, '<p>Notes for Olive Owner at m1-points</p>'));
		$check('PD ... $setting: bfmtest0\'s own values, escaped; bfmtestx\'s field empty for it (P-8 A)',
			str_contains($html, '<p class="setting">Hello &lt;there&gt; 3 []</p>') && !str_contains($html, 'OTHER'),
			(string) substr($html, $block, 220));
		$check('PD ... $setting has every ready module\'s settings as its fields, sorted',
			(SheetRegistry::variableSpec('setting')['fields'] ?? null) === ['bfmtest0_count', 'bfmtest0_greeting', 'bfmtestx_other'],
			json_encode(SheetRegistry::variableSpec('setting')));
		$check('PD ... the account\'s rows, in the sheet\'s order',
			str_contains($html, '<li>Alpha</li>') && str_contains($html, '<li>Beta</li>')
			&& (int) strpos($html, '<li>Alpha</li>') < (int) strpos($html, '<li>Beta</li>'));
		$check('PD ... a title holding markup printed as text',
			str_contains($html, '<li>&lt;b&gt;bold&lt;/b&gt;</li>') && !str_contains($html, '<b>bold</b>'));
		$check('PD ... nothing of another account (the host\'s scope, outside the sheet\'s where)', !str_contains($html, 'Another account'));
		$check('PD ... nothing in a project the reader cannot see (real Permissions)', !str_contains($html, 'nobody may see'));
		$check('PD ... and no fault', $mp->faults() === [], implode(' | ', $mp->faults()));
		$check('PD one query and one parse', $mp->queries() === 1 && $mp->parsed() === 1, $mp->queries() . ' queries, ' . $mp->parsed() . ' parsed');
		$check('PD the engine is loaded now, with SheetHostBfm as its host, debug off',
			class_exists(SheetLoader::class, false) && SheetRegistry::service() instanceof SheetHostBfm && !SheetRegistry::debug());
		$check('PD the query read m_bfmtest0_note (P5-Q1 A)', SheetRegistry::service()->table('bfmtest0', 'note') === 'm_bfmtest0_note');

		$facts = $registry->tableInfo('bfmtest0', $module, 'note');
		$check('PD table facts planned from install.cbs: note\'s columns and types, not shipped, not owned',
			$facts === ['shipped' => false, 'columns' => ['title' => 'text', 'proj' => 'project'], 'owned' => false], json_encode($facts));
		$check('PD ... a table install.cbs does not declare: none', $registry->tableInfo('bfmtest0', $module, 'nope') === null);

		$again = $mp->fire('home.blocks');
		$check('PD fired again: the same block, from the row cache (still one query)',
			str_contains($html, $again) && $again !== '' && $mp->queries() === 1);

		$files = glob($saved . '/bfmtest0/*.php') ?: [];
		$check('PD the parsed tree and the table facts are saved under storage/cache/sheets/bfmtest0/', count($files) === 2,
			implode(' ', array_map('basename', $files)));

		$second = new ModuleRegistry($mods, static fn (): \PDO => $pdo, $tenant, new Logger(sys_get_temp_dir()), '0.14.0', $saved, $basePath);
		$check('PD another registry reads the same table facts back', $second->tableInfo('bfmtest0', $module, 'note') === $facts);

		$other = new SheetLoader($saved, static fn (string $sql, array $p): array => []);
		// The same paths ModulePoints gives (the stamp holds them as written).
		$other->read('bfmtest0', $module . DIRECTORY_SEPARATOR . 'plugin.cbs', $module . DIRECTORY_SEPARATOR . 'install.cbs',
			'bfmtest0/plugin.cbs', ModulePoints::pluginRule());
		$check('PD another loader reads the saved tree without parsing', $other->parsed() === 0 && $other->slots('bfmtest0', 'bfmtest0/plugin.cbs') === ['home.blocks']);

		// ------------------------------------------------- records of the wrong shape
		$project = ['id' => 1, 'name' => 'P', 'kind' => null, 'archived' => 0];

		foreach ([
			['project.after', [], 'was not handed `project`', 'a record the point needs, missing'],
			['home.blocks', ['project' => $project], 'which this point does not carry', 'a record the point does not take'],
			['home.blocks', ['reader' => ['id' => 9, 'name' => 'x', 'zone' => 'UTC']], 'which the site fills itself', 'a $reader from a template'],
			// Part 14 step 24b: $setting and $words are the site's to fill, said as such.
			['home.blocks', ['setting' => ['bfmtest0_count' => 9]], 'which the site fills itself', 'a $setting from a template'],
			['home.blocks', ['words' => ['project' => 'Course']], 'which the site fills itself', 'a $words from a template'],
			['project.after', ['project' => ['id' => 1, 'name' => 'P']], 'it lacks kind, archived', 'fields missing'],
			['project.after', ['project' => $project + ['secret' => 'x']], 'it has secret as well', 'a field too many'],
			['project.after', ['project' => ['name' => ['x']] + $project], 'not a single value', 'a field that is not a single value'],
		] as [$point, $records, $words, $what])
			{
			$before = count($mp->faults());
			$out    = $mp->fire($point, $records);
			$said   = array_slice($mp->faults(), $before);
			$check('PD ' . $what . ': nothing drawn, a fault said', $out === '' && count($said) === 1 && str_contains($said[0], $words),
				implode(' | ', $said));
			}

		$before = count($mp->faults());
		$check('PD project.after with a right $project: no fault (bfmtest0 adds nothing there)',
			$mp->fire('project.after', ['project' => $project]) === '' && count($mp->faults()) === $before);

		// ------------------------------------------------- module entries of the wrong shape
		foreach ([
			[['id' => 'bfmtest0', 'dir' => $module], 'no settings'],
			[['id' => 'bfmtest0', 'dir' => $module, 'settings' => ['bfmtestx_other' => 'x']], 'another module\'s setting'],
			[['id' => 'bfmtest0', 'dir' => $module, 'settings' => ['bfmtest0_count' => [3]]], 'a setting that is not a single value'],
		] as [$entry, $what])
			{
			$s = $services();
			$s->get(TenantContext::class)->bind($accountId);
			$s->value('modules.drawn', [$entry]);
			$sp = $s->get(ModulePoints::class);
			$check('PD a module entry with ' . $what . ' is left out, and said', $sp->fire('home.blocks') === ''
				&& str_contains(implode(' ', $sp->faults()), 'its settings (its own names'), implode(' | ', $sp->faults()));
			}

		// ------------------------------------------------- BFM's rule for plugin.cbs
		$rule = $thrown(static fn () => (new SheetLoader('', static fn (): array => []))->check('bfmtest0',
			"{page site}<article><p>x</p></article>{/page}\n", null, 'bfmtest0/plugin.cbs', ModulePoints::pluginRule()));
		$check('PD a plugin.cbs that draws a page is refused, in BlueFusionMetrics\' words', str_contains($rule, 'draws no page'), $rule);

		// ------------------------------------------------- acting for someone (R-Q1 A)
		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, 0, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => 'anna@m1.local', 'd' => 'Anna', 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
		$anna = (int) $pdo->lastInsertId();
		$pdo->prepare('UPDATE users SET timezone = :z WHERE id = :u')->execute(['z' => 'Europe/London', 'u' => $anna]);
		// Acting for someone needs a "responsible for" link (SessionStore re-checks it on every request).
		$pdo->prepare('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :c, NOW())')
			->execute(['a' => $accountId, 'p' => $owner, 'c' => $anna]);

		$f    = $services();
		$f->get(TenantContext::class)->bind($accountId);
		$fNew = $sessions->create($owner, 'browser', 'password', '192.0.2.8', 'm1-selftest');
		$pdo->prepare('UPDATE sessions SET acting_for_user_id = :f WHERE id = :s')->execute(['f' => $anna, 's' => $fNew->record->id]);
		[$fRec, $fUser] = $sessions->find($fNew->token);
		$f->get(SessionContext::class)->bind($fRec, $fUser);
		$fOwn = $f->get(ModulePoints::class)->own();

		$check('PD acting for Anna: $reader is Anna, named "Anna (via Olive Owner)", in Anna\'s zone (R-Q1 A)',
			$fOwn['reader'] === ['id' => $anna, 'name' => 'Anna (via Olive Owner)', 'zone' => 'Europe/London'], json_encode($fOwn['reader']));
		$check('PD not acting: the plain name', $mp->own()['reader']['name'] === 'Olive Owner', (string) $mp->own()['reader']['name']);

		// ------------------------------------------------- one host per process
		$vp = $v->get(ModulePoints::class);
		$check('PD a second request in the same process draws nothing',
			$vp->fire('home.blocks') === '' && str_contains(implode(' ', $vp->faults()), 'another request\'s host'), implode(' | ', $vp->faults()));

		$other->uncache('bfmtest0');
		$check('PD the saved tree and table facts are removed again', (glob($saved . '/bfmtest0/*.php') ?: []) === [] && !is_dir($saved . '/bfmtest0'));
		}
	catch (\Throwable $e)
		{
		$check('PD ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if ($c !== null)
			{
			$c->get(\PDO::class)->exec('DROP TEMPORARY TABLE IF EXISTS `m_bfmtest0_note`');
			}

		$clearRows($pdo);

		if ($accountId !== null)
			{
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		$rmTree($mods);
		}
	})();

$rmTree($tmpRoot);

// ------------------------------------------------------------------ MA
// tests/m1-modules-page.php, in a process of its own: checking a module
// registers the engine's checking host, and the engine allows one host a
// process (PD above registered the drawing host).

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-modules-page.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AMA (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('MA ran (tests/m1-modules-page.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ MS
// tests/m1-perms-settings.php, in a process of its own, as MA.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-perms-settings.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AMS (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('MS ran (tests/m1-perms-settings.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ MP
// tests/m1-pages-points.php, in a process of its own: it draws, and the
// engine allows one drawing host a process.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-pages-points.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AMP (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('MP ran (tests/m1-pages-points.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ MO
// tests/m1-off-faults.php, in a process of its own: it draws, as MP.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-off-faults.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AMO (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('MO ran (tests/m1-off-faults.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AK
// tests/m1-actions.php (Part 9 step 18a), in a process of its own: it checks
// modules, which registers the engine's checking host, as MA.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-actions.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAK (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AK ran (tests/m1-actions.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AL
// tests/m1-forms.php (Part 9 step 18b), in a process of its own: it draws
// module pages through the engine, which allows one host a process.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-forms.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAL (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AL ran (tests/m1-forms.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AM
// tests/m1-posts.php (Part 9 step 18d), in a process of its own: it accepts a
// module, then posts to its pages through the engine, as two readers, each in
// a process of its own (it runs itself for them).

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-posts.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAM (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AM ran (tests/m1-posts.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AO
// tests/m1-owned.php (Part 10 step 19c), in a process of its own: owner-only
// rows (OwnerRule and the host's read condition, on MariaDB through
// TEMPORARY tables) and the Modules page's permissions in no role.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-owned.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAO (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AO ran (tests/m1-owned.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AP
// tests/m1-bin.php (Part 10 step 19d), in a process of its own: the bin for
// module rows (the host's bin condition, ModuleRows, the cleanup job) and
// module lines (feed lines as work, no notification), the confirm page.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-bin.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAP (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AP ran (tests/m1-bin.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AQ
// tests/m1-search.php (Part 10b step 20b), in a process of its own: module
// rows in search (ModuleSearchKinds, comments and files on them, the sweep's
// rules, marked kinds) on module tables made for it, and ModuleThing.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-search.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAQ (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AQ ran (tests/m1-search.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AR
// tests/m1-things.php (Part 10b step 20c), in a process of its own: comments
// and files on module rows below the real pages (CommentKinds and FileKinds'
// module kinds, the rows' addresses, the parts, the feed's reading of a line)
// and every purge with comments and files on a row, on tables made for it.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-things.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAR (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AR ran (tests/m1-things.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AS
// tests/m1-notify.php (Part 10b step 20d), in a process of its own: tags on
// module rows (TagKinds' module kinds, ModuleThing's shown() and label()),
// NotifyKinds' module kinds, the tags and follow addresses, and on tables
// made for it: who may see a module row, who is told about it, its lines,
// its follows, migration 0018.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-notify.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAS (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AS ran (tests/m1-notify.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

if ($m1Part === 1)
	{
	goto m1_done;
	}

m1_part2:
$rmTree($tmpRoot);

// ------------------------------------------------------------------ AT
// tests/m1-reactions.php (Part 11 step 21e), in processes of its own: the
// upload checks for reactions and clean-ups, every event's values, and in a
// throwaway account ModuleReactionJob and ModuleCleanupJob end to end.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-reactions.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAT (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AT ran (tests/m1-reactions.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AU
// tests/m1-verbs.php (Part 12 step 22e), in processes of its own: the
// upload checks for the site's three words, and in a throwaway account the
// words judged in the save end to end, the locked race, and the mark in
// feeds, the Site log and notifications.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-verbs.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAU (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AU ran (tests/m1-verbs.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AV
// tests/m1-kinds.php (Part 13 step 23b), in processes of its own: project
// kinds in a throwaway account, module zqkd: "New <kind>", sub-projects, the
// change rule and its refusal, the Projects page's filter, a module off, an
// update that would take back a kind in use, and ModuleKinds' Part 17 rules.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-kinds.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAV (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AV ran (tests/m1-kinds.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AW
// tests/m1-tabs.php (Part 13 step 23c), in a process of its own: a project
// page's `kinds` and `tab` in module.json, the header's module tabs by kind
// and permission, 404 on another kind (GET and post), and ModuleCheck's
// after_remove and row-page rules.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-tabs.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAW (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AW ran (tests/m1-tabs.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AX
// tests/m1-why.php (Part 13 step 23d), in a process of its own: the why
// page's Modules section (owned tables by OwnerRule for the person the page
// is about, a chosen project, projects the reader cannot see counted) and
// its "Not shown" lines, through ModuleWhy and the real page.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-why.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAX (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AX ran (tests/m1-why.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AY
// tests/m1-suggest.php (Part 13 step 23e), in a process of its own: a
// permission's `roles` in module.json, ModuleSuggestedRoles::plan(), the
// Modules page's "Add suggested roles", the review page and its one confirm.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-suggest.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAY (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AY ran (tests/m1-suggest.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ AZ
// tests/m1-words.php (Part 14 step 24b), in a process of its own: the site's
// words: the mid-sentence rule and the refusals, account_words (0020), the
// Words tab's service and real page, P14-Q4 A's order, and $words for sheets.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-words.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAZ (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('AZ ran (tests/m1-words.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ BA
// tests/m1-words-pages.php (Part 14 step 24h), in a process of its own: real
// pages read with every word changed (a project page, a Course page and its
// Members page, the Projects page, the feed, a notification mail, search
// results): none of core's words left, and each line in its own project's.

(static function () use ($check, $basePath, &$pass, &$fail): void
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/m1-words-pages.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ABA (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check('BA ran (tests/m1-words-pages.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	})();

// ------------------------------------------------------------------ BB, BC
// tests/m1-behaviors.php and tests/m1-behaviors-pages.php (Part 15 step 25g),
// each in a process of its own: behavior verbs at upload and for no script;
// behaviors and `post` on real pages.

// BD (Part 16 step 26a): `check` at upload, its keys and hashes, its configuration.
// BE, BF, BG (Part 17 step 27f): a module's data, its removal and backup, bundles, through the real Modules pages.
// BH (Part 18 step 28b): the test modules bfmtesta and bfmtestb through their whole life.
foreach (['BB' => 'm1-behaviors', 'BC' => 'm1-behaviors-pages', 'BD' => 'm1-check', 'BE' => 'm1-data-pages', 'BF' => 'm1-remove-pages',
	'BG' => 'm1-bundle-pages', 'BH' => 'm1-test-modules'] as $section => $file)
	{
	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/' . $file . '.php') . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\A' . $section . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($section . ' ran (tests/' . $file . '.php)', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		continue;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];
	}

m1_done:
$secs = round(microtime(true) - $started, 1);
echo 'm1-selftest' . ($m1Part > 0 ? ' part ' . $m1Part : '') . ' (PHP ' . PHP_VERSION . "): {$pass} passed, {$fail} failed, {$secs} s\n";
exit($fail === 0 ? 0 : 1);
