<?php
declare(strict_types=1);

/**
 * M1 self-test, section AX (M1 Part 13 step 23d; M1-P13-QUESTIONS-PROPOSED.md,
 * P13-Q8 A and P13-Q9 A): the why page's Modules section and its "Not shown"
 * lines.
 *
 *   rule      OwnerRule::seesEvery(), and sees() still the same answers
 *   lines     (one account, module zqwy drawn: owned tables `answer` with a
 *             project column and a project "see all", `journal` with none and
 *             a site "see all", `plain` with no "see all"; `note` not owned and
 *             a link table with person_id and row_id, both left out) ModuleWhy
 *             for a teacher who sees all of two projects, a parent responsible
 *             for two children, a holder of the site "see all"; the reader's
 *             unseen projects counted, not named; a chosen project answered
 *             for that project; the row page's title as the table's name; the
 *             page's facts the same as the reads' OwnerRule for that person;
 *             an owned table of a module not drawn here gives no line
 *   notShown  off here, faulty, needs its tables updated, needs a module that
 *             is off, each once, with its permission count
 *   page      the real /admin/access page: the section for another person
 *             (names escaped), for a chosen project, the deactivated note, the
 *             Not shown lines, and a person's own page
 *   renamed   (Part 14 step 24h) the same page with the account's word for
 *             "project" changed to Venture: the lines say "venture", for a
 *             person, the Owner's view of them and a chosen project; and the
 *             whole page, permission labels included, says "project" nowhere
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "AX <passed> <failed>". Module ids zqw* and tables m_zqw* only;
 * everything is removed at the end, and anything a crashed run left first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/Template/helpers.php';
require_once $basePath . '/core/pages/admin.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModuleWhy;
use Bfm\Core\Modules\OwnerRule;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  AX ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

// ================================================================== rule
$f = ['people' => [5], 'all' => false, 'projects' => [11]];
$check('rule: seesEvery in a project where they see all', OwnerRule::seesEvery($f, 11));
$check('rule: seesEvery not in another project, nor with no project', !OwnerRule::seesEvery($f, 10) && !OwnerRule::seesEvery($f, null));
$check('rule: seesEvery with "all", anywhere', OwnerRule::seesEvery(['people' => [], 'all' => true, 'projects' => []], null));
$check('rule: sees() unchanged: own, see-all project, neither', OwnerRule::sees($f, 5, null) && OwnerRule::sees($f, 7, 11)
	&& !OwnerRule::sees($f, 7, 10));
$check('rule: andList', ModuleWhy::andList(['A']) === 'A' && ModuleWhy::andList(['A', 'B']) === 'A and B'
	&& ModuleWhy::andList(['A', 'B', 'C']) === 'A, B and C');

// ============================================================ the database
$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');
$tmp    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ax-' . bin2hex(random_bytes(4));
$mods   = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

$boot = $services();
$pdo  = $boot->get(\PDO::class);

$tables = ['m_zqwy_answer_follows', 'm_zqwy_answer', 'm_zqwy_journal', 'm_zqwy_plain', 'm_zqwy_note', 'm_zqwx_secret'];

$clear = static function (\PDO $pdo) use ($tables): void
	{
	foreach ($tables as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec("DELETE FROM module_cursors WHERE module_id LIKE 'zqw%'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zqw%'");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zqw%'");
	};

$req = static function (array $query) use ($appUrl): Request
	{
	return new Request('GET', '/admin/access', array_map('strval', $query), [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10',
		'HTTP_USER_AGENT' => 'm1-why'], [], $appUrl);
	};

$accountIds = [];

try
	{
	$clear($pdo);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Why', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$accountId    = (int) $pdo->lastInsertId();
	$accountIds[] = $accountId;
	$keys         = bfm_selftest_seed($pdo, $accountId);

	$addUser = static function (string $login, string $name, bool $owner, string $siteRole = 'basic') use ($pdo, $accountId, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $accountId, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash('Right-pass-23d'), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $accountId, 'u' => $id, 'r' => $keys[$siteRole]]);
			}

		return $id;
		};

	$owner = $addUser('owner@ax.local', 'Olive Owner', true);
	$tess  = $addUser('tess@ax.local', 'Tess Teacher', false);
	$pat   = $addUser('pat@ax.local', 'Pat Parent', false);
	$kim   = $addUser('kim@ax.local', 'Kim Kid', false);
	$lee   = $addUser('lee@ax.local', 'Lee <Kid>', false);
	$vic   = $addUser('vic@ax.local', 'Vic Viewer', false, 'member');

	$link = $pdo->prepare('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices)'
		. ' VALUES (:a, :u, :f, NULL, NOW(), 0)');
	$link->execute(['a' => $accountId, 'u' => $pat, 'f' => $kim]);
	$link->execute(['a' => $accountId, 'u' => $pat, 'f' => $lee]);

	// The module's permissions: the project "see all" for Leads, the site one
	// for the Member site role; both let through by the Full Limit.
	$grant = $pdo->prepare('INSERT INTO role_permissions (account_id, role_id, permission) VALUES (:a, :r, :p)');

	foreach ([['lead', 'zqwy.answer.see_all'], ['member', 'zqwy.journal.see_all'], ['full', 'zqwy.answer.see_all'],
		['full', 'zqwy.journal.see_all'], ['full', 'zqwy.view']] as [$role, $perm])
		{
		$grant->execute(['a' => $accountId, 'r' => $keys[$role], 'p' => $perm]);
		}

	// ------------------------------------------------------------ modules
	$module = static function (string $id, array $manifest, string $state, bool $on, array $files = []) use ($mods, $json, $pdo, $accountId): void
		{
		$dir = $mods . '/' . $id;
		mkdir($dir . '/pages', 0775, true);
		file_put_contents($dir . '/module.json', $json($manifest + ['id' => $id, 'name' => 'Module ' . strtoupper($id), 'version' => '1.0.0',
			'core' => '0.14.0']));

		foreach ($files as $path => $text)
			{
			file_put_contents($dir . '/' . $path, $text);
			}

		$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
			->execute(['i' => $id, 'v' => '1.0.0', 's' => $state, 'f' => ModuleFolder::walk($dir)['fingerprint']]);

		if ($on)
			{
			$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), NULL)')
				->execute(['a' => $accountId, 'm' => $id]);
			}
		};

	$module('zqwy', [
		'permissions' => [
			['name' => 'zqwy.view', 'scope' => 'project', 'label' => 'See answers', 'description' => 'Open the answers.'],
			['name' => 'zqwy.answer.see_all', 'scope' => 'project', 'label' => 'See every answer', 'description' => 'Every answer.'],
			['name' => 'zqwy.journal.see_all', 'scope' => 'site', 'label' => 'See every journal', 'description' => 'Every journal.'],
			],
		'pages'  => [['path' => 'answer/#', 'sheet' => 'answer.cbs', 'kind' => 'project', 'permission' => 'zqwy.view', 'title' => 'Answers',
			'row' => 'answer']],
		'tables' => [
			'answer'  => ['see_all' => 'zqwy.answer.see_all', 'page' => 'answer/#', 'label' => 'Answer', 'plural' => 'Answers'],
			'journal' => ['see_all' => 'zqwy.journal.see_all', 'label' => 'Journal', 'plural' => 'Journals'],
			],
		], 'ready', true, ['pages/answer.cbs' => "{page project}<article><h2>Answer {\$at.id}</h2></article>{/page}\n"]);
	$module('zqwx', ['permissions' => [
		['name' => 'zqwx.a', 'scope' => 'site', 'label' => 'A', 'description' => 'A.'],
		['name' => 'zqwx.b', 'scope' => 'site', 'label' => 'B', 'description' => 'B.'],
		]], 'ready', false);
	$module('zqwn', ['needs' => ['zqwx' => '1.0.0'], 'permissions' => [
		['name' => 'zqwn.a', 'scope' => 'site', 'label' => 'A', 'description' => 'A.'],
		]], 'ready', true);
	$module('zqwf', [], 'faulty', true);
	$module('zqwu', [], 'needs_update', true);

	// Tables as the site makes them, by hand: ModuleWhy reads them from the
	// database, keys to projects included.
	$idType = (string) $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
		. " AND TABLE_NAME = 'projects' AND COLUMN_NAME = 'id'")->fetchColumn();
	$base = '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `account_id` ' . $idType . ' NOT NULL';
	$pdo->exec('CREATE TABLE `m_zqwy_answer` (' . $base . ', `person_id` ' . $idType . ' NOT NULL, `course` ' . $idType . ' NULL,'
		. ' CONSTRAINT `fk_zqwy_ax_course` FOREIGN KEY (`course`) REFERENCES `projects` (`id`)) ENGINE=InnoDB');
	$pdo->exec('CREATE TABLE `m_zqwy_answer_follows` (' . $base . ', `person_id` ' . $idType . ' NOT NULL, `row_id` BIGINT UNSIGNED NOT NULL)'
		. ' ENGINE=InnoDB');
	$pdo->exec('CREATE TABLE `m_zqwy_journal` (' . $base . ', `person_id` ' . $idType . ' NOT NULL, `words` VARCHAR(100) NULL) ENGINE=InnoDB');
	$pdo->exec('CREATE TABLE `m_zqwy_plain` (' . $base . ', `person_id` ' . $idType . ' NOT NULL) ENGINE=InnoDB');
	$pdo->exec('CREATE TABLE `m_zqwy_note` (' . $base . ', `words` VARCHAR(100) NULL) ENGINE=InnoDB');
	$pdo->exec('CREATE TABLE `m_zqwx_secret` (' . $base . ', `person_id` ' . $idType . ' NOT NULL) ENGINE=InnoDB');

	$as = static function (int $user) use ($services, $mods, $accountId): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($accountId);
		$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
		$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-why');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $u);

		return $c;
		};

	$setup = $as($owner);
	$ps    = $setup->get(ProjectService::class);
	$alg   = $ps->create(['name' => 'Algebra & 1', 'kind' => ''], null);
	$bio   = $ps->create(['name' => 'Biology', 'kind' => ''], null);
	$ms    = $setup->get(MembershipService::class);
	$ms->add($alg, $tess, $keys['lead']);
	$ms->add($bio, $tess, $keys['lead']);
	$ms->add($alg, $kim, $keys['viewer']);
	$ms->add($alg, $pat, $keys['viewer']);

	$names = array_column($setup->get(\Bfm\Core\Permissions\UserAccessStore::class)->everyone(), 'name', 'id');
	$nameOf = static fn (int $id): string => (string) ($names[$id] ?? '#' . $id);

	$why   = static fn (int $user): ModuleWhy => $as($user)->get(ModuleWhy::class);
	$texts = static fn (array $lines): array => array_column($lines, 'text');

	// ================================================================ lines
	$answer  = 'Answers (Module ZQWY, owner-only): sees their own';
	$journal = 'Journals (Module ZQWY, owner-only): sees their own';   // the table's plural (P14-Q11 A, step 24c)
	$plain   = 'Plain (Module ZQWY, owner-only): sees their own; nobody sees every row (the module gives no permission for it)';

	$t = $texts($why($tess)->lines($tess, null, $tess, $nameOf));
	$check('lines: the teacher, read by herself: both projects named; the three owned tables in name order', $t === [
		$answer . '; every row in Algebra & 1 and Biology (holds See every answer there)',
		$journal . '; not every row (needs See every journal)',
		$plain,
		], json_encode($t));

	$t = $texts($why($kim)->lines($tess, null, $kim, $nameOf));
	$check('lines: ... read by a child who sees only Algebra: Biology counted, not named', ($t[0] ?? '')
		=== $answer . '; every row in Algebra & 1 and 1 project you cannot see (holds See every answer there)', json_encode($t));
	$check('lines: ... and Biology\'s name appears nowhere', !str_contains(implode(' ', $t), 'Biology'));

	// Step 24g: lines() takes no word; it asks bfm_label() (the account's own word here, core's
	// in this account). A renamed word on the why page is 24h's real-page check.
	$t = $texts($why($pat)->lines($pat, null, $pat, $nameOf));
	$check('lines: the parent: the two children\'s rows, by name, sorted; no project "see all"; the account\'s word', $t === [
		$answer . '; Kim Kid\'s and Lee <Kid>\'s (responsible for them); not every row in any project (needs See every answer in the project)',
		$journal . '; Kim Kid\'s and Lee <Kid>\'s (responsible for them); not every row (needs See every journal)',
		'Plain (Module ZQWY, owner-only): sees their own; Kim Kid\'s and Lee <Kid>\'s (responsible for them); nobody sees every row (the module gives no permission for it)',
		], json_encode($t));

	$t = $texts($why($vic)->lines($vic, null, $vic, $nameOf));
	$check('lines: a holder of the site "see all": every journal', ($t[1] ?? '') === $journal . '; every row (holds See every journal)',
		json_encode($t));

	$t = $texts($why($tess)->lines($tess, $alg, $tess, $nameOf));
	$check('lines: a chosen project, where she sees all: answered for it; journal says its rows are in no project', $t === [
		$answer . '; every row in this project (holds See every answer here)',
		$journal . '; not every row (needs See every journal); its rows are in no project',
		$plain,
		], json_encode($t));

	$t = $texts($why($pat)->lines($pat, $alg, $pat, $nameOf));
	$check('lines: a chosen project, where he does not', ($t[0] ?? '') === $answer . '; Kim Kid\'s and Lee <Kid>\'s (responsible for them);'
		. ' not every row in this project (needs See every answer here)', json_encode($t));

	$check('lines: no line for the follows table, the note table or the off module\'s owned table', count($why($tess)->lines($tess, null, $tess,
		$nameOf)) === 3 && !str_contains(implode(' ', $texts($why($tess)->lines($tess, null, $tess, $nameOf))), 'ecret'));

	$facts = $as($tess)->get(OwnerRule::class)->facts('zqwy.answer.see_all', true);
	$check('lines: the reads\' own OwnerRule, in the teacher\'s session, has the facts the line says', $facts === ['people' => [$tess],
		'all' => false, 'projects' => array_values(array_map('intval', [min($alg, $bio), max($alg, $bio)]))], json_encode($facts));
	$facts = $as($pat)->get(OwnerRule::class)->facts('zqwy.answer.see_all', true);
	$check('lines: ... and in the parent\'s', $facts['people'] === [$pat, $kim, $lee] && $facts['projects'] === [] && $facts['all'] === false,
		json_encode($facts));

	// ============================================================ not shown
	$ns = array_values(array_filter($texts($why($owner)->notShown()), static fn (string $s): bool => str_contains($s, 'Module ZQW')));
	$check('notShown: one line each, by id, with its permission count; zqwy (drawn) not among them', $ns === [
		'Not shown: Module ZQWF is faulty (no permissions)',
		'Not shown: Module ZQWN needs Module ZQWX, which is off (1 permission)',
		'Not shown: Module ZQWU needs its tables updated (no permissions)',
		'Not shown: Module ZQWX is off for this account (2 permissions)',
		], json_encode($ns));

	// ================================================================ page
	$deps = $as($owner)->get(Deps::class);
	$r    = admin_access($req(['user' => $tess]), $deps);
	$b    = $r->body();
	$check('page: the Owner\'s view of the teacher has the Modules section', $r->status === 200 && str_contains($b, '<h2>Modules</h2>')
		&& str_contains($b, 'Answers (Module ZQWY, owner-only): sees their own; every row in Algebra &amp; 1'), substr(strip_tags($b), -1500));
	$check('page: ... and the Not shown lines, after it', str_contains($b, 'Not shown: Module ZQWX is off for this account (2 permissions)')
		&& strpos($b, 'Not shown: Module ZQWX') > strpos($b, '<h2>Modules</h2>'));
	$check('page: ... the off module\'s permissions are not in the yes/no lists', !str_contains($b, '>A</td>') && !str_contains($b, '>B</td>'));

	$b = admin_access($req(['user' => $pat]), $deps)->body();
	$check('page: names escaped', str_contains($b, 'Lee &lt;Kid&gt;&apos;s (responsible for them)') && !str_contains($b, 'Lee <Kid>'),
		substr(strip_tags($b), -800));

	$b = admin_access($req(['user' => $tess, 'project' => $alg]), $deps)->body();
	$check('page: a chosen project: answered for it, named in the lead line', str_contains($b, 'in &quot;Algebra &amp; 1&quot;')
		&& str_contains($b, 'every row in this project (holds See every answer here)'), substr(strip_tags($b), -800));

	$pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :u')->execute(['u' => $lee]);
	$b = admin_access($req(['user' => $lee]), $as($owner)->get(Deps::class))->body();
	$check('page: a deactivated person: the note', str_contains($b, 'They are deactivated, so they see nothing'), substr(strip_tags($b), -600));
	$pdo->prepare('UPDATE users SET is_active = 1 WHERE id = :u')->execute(['u' => $lee]);

	$r = admin_access($req([]), $as($kim)->get(Deps::class));
	$b = $r->body();
	$check('page: a person\'s own page has their lines', $r->status === 200 && str_contains($b, '<h2>Modules</h2>')
		&& str_contains($b, 'Answers (Module ZQWY, owner-only): sees their own; not every row in any project'), substr(strip_tags($b), -800));

	// Step 24h (Part 14's "regardless" list, item 7): the why page with the
	// account's word for "project" changed on its Words tab. No project here
	// has a kind, so every line takes the account's own word (P14-Q4 A).
	$as($owner)->get(\Bfm\Core\Words\WordsService::class)->save(['project' => ['singular' => 'Venture', 'plural' => 'Ventures']]);

	$r = admin_access($req([]), $as($kim)->get(Deps::class));
	$b = $r->body();
	$check('renamed: a person\'s own lines say "venture"', $r->status === 200
		&& str_contains($b, 'Answers (Module ZQWY, owner-only): sees their own; not every row in any venture'), substr(strip_tags($b), -800));

	$b = admin_access($req(['user' => $kim]), $as($owner)->get(Deps::class))->body();
	$check('renamed: ... and so does the Owner\'s view of them', str_contains($b,
		'Answers (Module ZQWY, owner-only): sees their own; not every row in any venture'), substr(strip_tags($b), -800));

	$b = admin_access($req(['user' => $tess, 'project' => $alg]), $as($owner)->get(Deps::class))->body();
	$check('renamed: a chosen project\'s lines say "this venture"', str_contains($b, 'every row in this venture (holds See every answer here)'),
		substr(strip_tags($b), -800));

	// The whole page, as a person reads it: no "project" left anywhere on it.
	$text = html_entity_decode(strip_tags(str_replace('<', ' <', (string) preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $b))),
		ENT_QUOTES | ENT_HTML5, 'UTF-8');
	preg_match_all('~.{0,40}\bprojects?\b.{0,40}~iu', (string) preg_replace('~\s+~u', ' ', $text), $left);
	$check('renamed: ... and the whole page says "project" nowhere, the yes/no lists\' permission labels included', $left[0] === [],
		implode(' | ', $left[0]));
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$clear($pdo);

	foreach ($accountIds as $id)
		{
		bfm_selftest_purge($pdo, $id);
		$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
		}

	foreach (['zqwy', 'zqwx', 'zqwn', 'zqwf', 'zqwu'] as $id)
		{
		@unlink($basePath . '/storage/cache/modules/' . $id . '.json');
		$rmTree($basePath . '/storage/cache/sheets/' . $id);
		}

	$rmTree($tmp);
	}

echo 'AX ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
