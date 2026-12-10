<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section SR (M2 Part 2 steps 2e and 2f): two site
 * rules, at upload and through the real services. Check names start with the
 * step's own code:
 *
 *   PH  the site's words in a module's lines (M2-Q21 A): a log line's `says`
 *       and a `notify` label take {project}, {members} and the rest; refused
 *       at upload: any other braces, {thing} twice in `says` or at all in a
 *       label, "a"/"an" right before a placeholder; accepted: "data {items}"
 *       (no false match). Drawn: the Site log says "to the course" for a line
 *       about a Course, "to the project" for a plain project's, and "to the
 *       class" once the account calls its Courses Classes (a line written
 *       before the change, read after it); the notify label reads the
 *       account's own word ("members", then "pupils")
 *   LF  a locked row's files (M2-Q6 A): a lesson page that places {part
 *       files} and {part comments} only inside {if l.state = "open"}; a file
 *       on the open lesson, and one on a comment on it, are sent; the same on
 *       the shut lesson answer 404 (also with ?original), for the teacher too
 *       (the page hides them from everyone); the shut lesson's page draws no
 *       file; once the lesson is opened, the same files are sent (drawn now,
 *       not remembered); someone outside the project: 404; the check marks
 *       no comment seen
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "SR <passed> <failed>". The engine draws for one reader a process and
 * reads a page's {data} once a request, so each reader and each lesson is a
 * child: this file run again with the child's name and a context file. Module
 * ids: zqsy (folders only) and zqsr (on the site). Everything is removed at
 * the end, and anything a crashed run left is removed first.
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
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\FeedService;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Words\Words;

const SR_MODULE   = 'zqsr';
const SR_PASSWORD = 'Right-pass-m2p2e';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'teacher', 'owner', 'fetch'], true))
	{
	echo "usage: m2-site-rules.php [accept|teacher|owner|fetch <context file>]\n";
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
	echo '  FAIL  SR ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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

$cfg = bfm_config();

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

/** Write a module folder: path => text (module.json as an array). */
$writeModule = static function (string $dir, array $files) use ($json): void
	{
	foreach ($files as $path => $content)
		{
		$file = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

		if (!is_dir(dirname($file)))
			{
			mkdir(dirname($file), 0775, true);
			}

		file_put_contents($file, is_array($content) ? $json($content) : $content);
		}
	};

/** A container acting as $user in account $a, with the test's modules folder. */
$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-site-rules');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module, as module $id: a Course kind; lessons (title, state, the
 * course) taking files and comments, whose own page places both parts only
 * while the lesson's state is "open"; two log lines and a notify kind using
 * the site's words.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id): array
	{
	return [
		'module.json' => [
			'id' => $id, 'name' => 'Site rules test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.take', 'scope' => 'project', 'label' => 'Take lessons', 'description' => 'Open the lessons.'],
				['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Teach', 'description' => 'Write and open lessons.'],
				],
			'kinds' => [
				['name' => $id . '_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Assignment', 'plural' => 'Assignments']]],
				],
			'pages' => [
				['path' => 'lessons', 'sheet' => 'lessons.cbs', 'kind' => 'project', 'permission' => $id . '.take', 'title' => 'Lessons'],
				['path' => 'lesson/#', 'sheet' => 'lesson.cbs', 'kind' => 'project', 'permission' => $id . '.take', 'title' => 'Lesson',
					'row' => 'lesson'],
				],
			'log' => [
				['name' => $id . '.lesson.added', 'says' => 'added the lesson {thing} to the {project}'],
				['name' => $id . '.lesson.opened', 'says' => 'opened {thing} to the {members}'],
				],
			'tables' => [
				'lesson' => ['shows' => 'title', 'page' => 'lesson/#', 'files' => true, 'comments' => true, 'label' => 'Lesson', 'plural' => 'Lessons',
					'fields' => ['title' => ['label' => 'Title'], 'state' => ['label' => 'State']]],
				],
			'notify' => [
				['name' => $id . '_lessons', 'label' => 'Lessons added for {members}', 'start' => 'summary', 'lines' => [$id . '.lesson.added'],
					'who' => ['project']],
				],
			],
		'install.cbs' => "{table lesson\n    title   text 100\n    state   text 10\n    course  project\n}\n",
		'actions.cbs' => "{action add_lesson\n    kind    add\n    table   lesson\n    fields  title, state\n    with    course = \$project.id\n"
			. "    allow   {$id}.teach\n    log     {$id}.lesson.added\n}\n\n"
			. "{action open_lesson\n    kind    set\n    table   lesson\n    fields  state\n    allow   {$id}.teach\n    rows    any\n"
			. "    log     {$id}.lesson.opened\n}\n\n"
			. "{field lesson.title\n    required\n    length  1 100\n}\n\n{field lesson.state\n    required\n    choices \"open\" \"shut\"\n}\n",
		'pages/lessons.cbs' => "{page project}<article><h2>Lessons</h2>{part form add_lesson}</article>{/page}\n",
		'pages/lesson.cbs'  => "{data this\n    from   lesson\n    where  id = \$at.id\n}\n\n"
			. "{page project}\n<h2>Lesson {\$at.id}</h2>\n"
			. "{each l in this}<p class=\"title\">{l.title}</p>{if l.state = \"open\"}<div class=\"opened\">{part files}{part comments}</div>{/if}{/each}\n"
			. "{part form open_lesson}\n{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'SR-' . $mode . " 0 1\n";
		exit(1);
		}

	$a    = (int) $ctx['account'];
	$mods = (string) $ctx['mods'];

	try
		{
		if ($mode === 'accept')
			{
			$admin = static fn (Container $c): ModuleAdminService => new ModuleAdminService(
				$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
				$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
				$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), $basePath,
				bfm_core_version(), static fn (): int => $a, null);

			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(SR_MODULE, SR_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqsr (placeholders in says and a label, parts inside {if})',
				($done['id'] ?? '') === SR_MODULE, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(SR_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/items.php';

			$who  = (string) ($ctx['as'] ?? ['teacher' => 'sam', 'owner' => 'owen'][$mode] ?? 'robin');
			$c    = $as($a, (int) $ctx[$who], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');

			$hit = static function (callable $fn): array
				{
				try
					{
					$r = $fn();

					return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'), 'thrown' => ''];
					}
				catch (\Throwable $e)
					{
					return ['status' => 0, 'body' => '', 'location' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at '
						. basename($e->getFile()) . ':' . $e->getLine()];
					}
				};
			$req = static function (int $P, string $method, string $path, array $post = []) use ($app): Request
				{
				$server = ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-site-rules'];

				return (new Request($method, '/projects/' . $P . '/' . SR_MODULE . '/' . $path, [], $post, $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => SR_MODULE, 'path' => $path]);
				};

			if ($mode === 'teacher')
				{
				// ---------------------- PH: two lines written, one on a Course, one on a plain project
				foreach (['course' => 'Fractions', 'plain' => 'Gardening'] as $where => $title)
					{
					$P = (int) $ctx['projects'][$where];
					$r = $hit(static fn (): Response => module_post_project($req($P, 'POST', 'lessons', [ModuleForms::ACTION_FIELD => 'add_lesson',
						ModuleForms::OCCURRENCE_FIELD => '1', 'f_title' => $title, 'f_state' => 'open']), $deps));
					$check('PH teacher: the lesson ' . $title . ' is added on the ' . $where . ' project (303)', $r['status'] === 303,
						$r['thrown'] . ' ' . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));
					}

				// ---------------------- LF: a file on each lesson, and a comment with a file on each
				$out   = [];
				$files = $deps->files();

				foreach (['open' => (int) $ctx['lessons']['open'], 'shut' => (int) $ctx['lessons']['shut']] as $which => $lesson)
					{
					$src = $ctx['tmp'] . DIRECTORY_SEPARATOR . $which . '.txt';
					file_put_contents($src, "Lesson notes, {$which}.\n");
					$got = $files->addToRow(SR_MODULE . '_lesson', $lesson, [UploadSource::local($src, $which . '-notes.txt')]);
					$check('LF teacher: a file goes onto the ' . $which . ' lesson', ($got[0]['ok'] ?? false) === true && is_int($got[0]['fileId'] ?? null),
						json_encode($got));
					$out[$which]['row'] = (int) ($got[0]['fileId'] ?? 0);

					$src = $ctx['tmp'] . DIRECTORY_SEPARATOR . $which . '-c.txt';
					file_put_contents($src, "Comment notes, {$which}.\n");
					$cm = $files->addComment(SR_MODULE . '_lesson', $lesson, 'Notes for the ' . $which . ' lesson.',
						[UploadSource::local($src, $which . '-comment.txt')]);
					$check('LF teacher: a comment with a file goes onto the ' . $which . ' lesson', ($cm['commentId'] ?? 0) > 0
						&& count($cm['files'] ?? []) === 1, json_encode($cm));
					$out[$which]['comment'] = (int) (($cm['files'] ?? [0])[0]);
					}

				file_put_contents((string) $ctx['out'], $json($out));
				}
			elseif ($mode === 'owner')
				{
				// ---------------------- PH: the Site log and the notify label, as the account words them now
				$site  = (string) json_encode($c->get(FeedService::class)->site(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				$want  = (array) $ctx['want'];
				$phase = (string) $ctx['phase'];

				$check('PH ' . $phase . ': the Site log says the Course\'s line "' . $want['course'] . '"', str_contains($site, $want['course']),
					substr($site, 0, 900));
				$check('PH ' . $phase . ': ... and the plain project\'s "' . $want['plain'] . '"', str_contains($site, $want['plain']),
					substr($site, 0, 900));
				$check('PH ' . $phase . ': ... and no placeholder is left in it', !str_contains($site, '{project}') && !str_contains($site, '{members}'),
					substr($site, 0, 900));

				$c->get(Words::class);
				$label = $c->get(NotifyKinds::class)->name(SR_MODULE . '_lessons');
				$check('PH ' . $phase . ': the notify label reads "' . $want['label'] . '"', $label === $want['label'], $label);
				}
			else
				{
				// ---------------------------------------- LF: fetching one lesson's files
				$P    = (int) $ctx['projects']['course'];
				$send = static function (int $fileId, bool $original = false) use ($deps): string
					{
					try
						{
						$f = $deps->files()->download($fileId, null, $original);

						return is_file($f->path) ? 'sent ' . $f->name : 'sent, but no file at ' . $f->path;
						}
					catch (NotFound)
						{
						return '404';
						}
					catch (\Throwable $e)
						{
						return get_class($e) . ': ' . $e->getMessage();
						}
					};

				foreach ((array) $ctx['fetch'] as [$label, $fileId, $want, $original])
					{
					$got = $send((int) $fileId, (bool) $original);
					$check('LF ' . $ctx['as'] . ': ' . $label . ': ' . ($want === '404' ? '404' : 'sent'), $want === '404' ? $got === '404'
						: str_starts_with($got, 'sent ') && str_contains($got, $want), $got);
					}

				if (isset($ctx['page']))
					{
					$r = $hit(static fn (): Response => module_page_project($req($P, 'GET', 'lesson/' . (int) $ctx['page']['lesson']), $deps));
					$check('LF ' . $ctx['as'] . ': the lesson\'s page opens (200) ' . ($ctx['page']['files'] ? 'with' : 'without') . ' its files',
						$r['status'] === 200 && str_contains($r['body'], 'class="opened"') === (bool) $ctx['page']['files']
						&& str_contains($r['body'], 'notes.txt') === (bool) $ctx['page']['files'], $r['thrown'] . ' ' . $r['status'] . ' '
						. substr(strip_tags($r['body']), 0, 300));
					}
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'SR-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-sr-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

/** Run this file again as a child: its checks are counted here. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	static $n = 0;

	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '-' . (++$n) . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ASR-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-site-rules.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqsr\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqsr'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqsr'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqsr%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqsr.%'");
	$pdo->exec("DELETE FROM search_docs WHERE kind LIKE 'zqsr\\_%'");
	};

// ================================================================= upload
$swap = static function (array $m, string $line, string $key, string $to): array
	{
	foreach ($m['module.json'][$key] as $n => $entry)
		{
		if ($entry['name'] === $line)
			{
			$m['module.json'][$key][$n][$key === 'log' ? 'says' : 'label'] = $to;

			return $m;
			}
		}

	throw new \LogicException('The test\'s own change found nothing to change: ' . $line);
	};
// The line no notify kind is fed by, so a refused `says` is that one fault alone.
$says  = static fn (string $to): \Closure => static fn (array $m): array => $swap($m, 'zqsy.lesson.opened', 'log', $to);
$label = static fn (string $to): \Closure => static fn (array $m): array => $swap($m, 'zqsy_lessons', 'notify', $to);

// [name, change to the base, how many faults, words the fault list must hold]
$cases = [
	['the base: {project} in says, {members} in says and in a label, parts inside {if}', static fn (array $m): array => $m, 0, []],
	['the first seven placeholders in says', $says('moved {thing}: {project} {projects} {item} {items} {member} {members} {discussion}'),
		0, []],
	['the other seven in says', $says('moved {thing}: {discussions} {file} {files} {folder} {folders} {comment} {comments}'), 0, []],
	['"data {items}" is no "a" before a word', $says('updated the data {items} for {thing}'), 0, []],
	['another word in braces in says', $says('added {title} to the {project}'), 1, ['`says` may hold {thing} (the row\'s name) once,'
		. ' the site\'s words ({project}, {projects}', 'and no other { or }']],
	['a capital letter is not a placeholder', $says('added {thing} to the {Project}'), 1, ['and no other { or }']],
	['{thing} twice in says', $says('moved {thing} into {thing} of the {project}'), 1, ['may hold {thing} (the row\'s name) once']],
	['"a" right before a placeholder in says', $says('added a {project} lesson {thing}'), 1, ['`says` puts "a" right before {project}',
		'"the {project}", "one of the {projects}"']],
	['"An" right before a placeholder in says', $says('added {thing}. An {item} waits'), 1, ['puts "An" right before {item}']],
	['{thing} in a label', $label('Lessons added for {thing}'), 1, ['`label` holds {thing}. A kind of notification is about many rows']],
	['another word in braces in a label', $label('Lessons added {soon}'), 1, ['`label` may hold the site\'s words', 'and no other { or }']],
	['"a" right before a placeholder in a label', $label('Lessons added to a {project}'), 1, ['`label` puts "a" right before {project}']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $make, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqsy';

		try
			{
			$writeModule($dir, $make($moduleOf('zqsy')));
			}
		catch (\Throwable $e)
			{
			$check('PH upload ' . $n . ': ' . $name . ': the case could be made', false, $e->getMessage());
			continue;
			}

		$out    = ModuleCheck::check($registry, $dir, 'zqsy', [], [], null, $options, [], []);
		$faults = (array) $out['faults'];
		$ok     = count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check('PH upload ' . $n . ': ' . $name . ': ' . $count . ' fault(s)', $ok, implode(' | ', $faults));
		}

	// ============================================================== the site
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Site rules', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(SR_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen  = $person('owen@sr.local', 'Owen Owner', true);
	$sam   = $person('sam@sr.local', 'Sam Teacher', false);
	$robin = $person('robin@sr.local', 'Robin Pupil', false);
	$olive = $person('olive@sr.local', 'Olive Outside', false);

	$project = static fn (string $name, ?string $kind): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, kind,'
		. ' created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, $name, '', $kind, $owen]);
	$projects = ['course' => $project('Year 5 maths', SR_MODULE . '_course'), 'plain' => $project('Garden club', null)];

	foreach ($projects as $P)
		{
		foreach ([[$owen, 'lead'], [$sam, 'lead'], [$robin, 'contributor']] as [$u, $role])
			{
			$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
				. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $P, $u, $keys[$role]]);
			}
		}

	foreach (['full' => ['zqsr.take', 'zqsr.teach'], 'lead' => ['zqsr.take', 'zqsr.teach'], 'contributor' => ['zqsr.take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], $perm]);
			}
		}

	$writeModule($mods . DIRECTORY_SEPARATOR . SR_MODULE, $moduleOf(SR_MODULE));

	if (!$child('accept', ['account' => $a, 'owen' => $owen, 'mods' => $mods]))
		{
		throw new \RuntimeException('zqsr was not accepted and switched on, so its lines and pages cannot be tried');
		}

	// Two lessons of the Course, one open and one shut, written a day ago by Sam.
	$lesson  = static fn (string $title, string $state): int => $ins('INSERT INTO m_zqsr_lesson (account_id, title, state, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY)',
		[$a, $title, $state, $projects['course'], $sam]);
	$lessons = ['open' => $lesson('Halves', 'open'), 'shut' => $lesson('Thirds', 'shut')];

	$ctx = ['account' => $a, 'mods' => $mods, 'tmp' => $tmp, 'owen' => $owen, 'sam' => $sam, 'robin' => $robin, 'olive' => $olive,
		'projects' => $projects, 'lessons' => $lessons];

	// ------------------------------------------------------------ PH, drawn
	$child('teacher', $ctx + ['out' => $tmp . DIRECTORY_SEPARATOR . 'files.json']);
	$child('owner', $ctx + ['phase' => 'core words', 'want' => ['course' => ' to the course', 'plain' => ' to the project',
		'label' => 'Lessons added for members']]);

	// The account calls its Courses Classes, and members Pupils; the lines were written before.
	$word = $pdo->prepare('INSERT INTO account_words (account_id, kind, word_key, singular, plural, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())');
	$word->execute([$a, SR_MODULE . '_course', 'project', 'Class', 'Classes']);
	$word->execute([$a, '', 'member', 'Pupil', 'Pupils']);

	$child('owner', $ctx + ['phase' => 'renamed', 'want' => ['course' => ' to the class', 'plain' => ' to the project',
		'label' => 'Lessons added for pupils']]);

	// ------------------------------------------------------------- LF
	$ids = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'files.json'), true);

	if (!is_array($ids) || (int) ($ids['open']['row'] ?? 0) < 1 || (int) ($ids['shut']['comment'] ?? 0) < 1)
		{
		throw new \RuntimeException('the teacher child did not put the files on the lessons: ' . json_encode($ids));
		}

	$seenBefore = (int) $one('SELECT COUNT(*) FROM m_zqsr_lesson_seen');

	$open = static fn (string $who): array => [
		['the open lesson\'s file', $ids['open']['row'], 'open-notes.txt', false],
		['a file on a comment on the open lesson', $ids['open']['comment'], 'open-comment.txt', false],
		];
	$shut = static fn (string $who): array => [
		['the shut lesson\'s file', $ids['shut']['row'], '404', false],
		['... with ?original', $ids['shut']['row'], '404', true],
		['a file on a comment on the shut lesson', $ids['shut']['comment'], '404', false],
		];

	$child('fetch', $ctx + ['as' => 'robin', 'fetch' => $open('robin')]);
	$check('LF the check marks no comment seen (a download draws the page and throws the drawing away)',
		(int) $one('SELECT COUNT(*) FROM m_zqsr_lesson_seen') === $seenBefore);
	$child('fetch', $ctx + ['as' => 'robin', 'fetch' => $shut('robin'), 'page' => ['lesson' => $lessons['shut'], 'files' => false]]);
	$child('fetch', $ctx + ['as' => 'sam', 'fetch' => $shut('sam')]);
	$child('fetch', $ctx + ['as' => 'olive', 'fetch' => [['someone outside the project, the open lesson\'s file', $ids['open']['row'], '404', false]]]);

	// The lesson is opened: the same addresses now send, drawn now.
	$q("UPDATE m_zqsr_lesson SET state = 'open' WHERE id = ?", [$lessons['shut']]);
	$child('fetch', $ctx + ['as' => 'robin', 'fetch' => [
		['once opened, the lesson\'s file', $ids['shut']['row'], 'shut-notes.txt', false],
		['once opened, the comment\'s file', $ids['shut']['comment'], 'shut-comment.txt', false],
		], 'page' => ['lesson' => $lessons['shut'], 'files' => true]]);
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
		$clear();

		if (isset($a))
			{
			bfm_selftest_purge($pdo, $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$a]);
			$rmTree($c->get(FileStorage::class)->root() . DIRECTORY_SEPARATOR . $a);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqsr table, module row, stored file or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqsr\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqsr', 'zqsy')") === 0 && !is_dir($tmp)
		&& (!isset($a) || !is_dir($c->get(FileStorage::class)->root() . DIRECTORY_SEPARATOR . $a)));
	}

echo 'SR ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
