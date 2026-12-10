<?php
declare(strict_types=1);

/**
 * M1 self-test, section AZ (M1 Part 14 step 24b): the site's words
 * (M1-P14-QUESTIONS-PROPOSED.md, Answers: P14-Q1, Q2, Q4, Q7, Q12 A).
 *
 *   rules    Words::mid() (P14-Q2 A), Words::refusal() (P14-Q7 A), core's
 *            words, an unknown key refused, bfm_label() with no Words
 *   table    migration 0020: account_words' columns and key
 *   tab      (a throwaway account) WordsService as the Owner: the seven in
 *            order; a saved word read back at once; the log row with old
 *            and new; saving the same again changes and logs nothing; each
 *            refusal named by its box, and nothing saved with one; spaces
 *            tidied; core's own word or two empty boxes keep no row; "UK
 *            office" kept as written mid-sentence; an unknown key ignored;
 *            someone without settings.manage refused (403) both ways;
 *            another account untouched
 *   order    P14-Q4 A: the account's word for a kind, then the module's,
 *            then the account's own, then core's; a kind that is not on
 *            reads as plain; the page's project when none is passed; a
 *            project of another account reads as plain; record() as
 *            $words' fields
 *   manifest (step 24c) a kind's `words` (P14-Q5 A): read in the site's
 *            order, and each refusal by name; the top-level `words` refused
 *            with where it went; a table's `label` and `plural` (P14-Q11
 *            A): read, both or neither, required where people meet its
 *            rows; tableWord()'s order; ModuleKinds' entries carry `words`
 *   kinds    (step 24c) the Words tab's kind sections (P14-Q6 A): one per
 *            kind on, each word's stored, module and grey word; saving a
 *            kind's word, logged; the module's own word typed keeps no
 *            row; a word the module gives none for is kept; refusals by
 *            box; a kind not on ignored and its rows kept; 403; "Delete its
 *            data" (ModuleKinds::clearAccount) removes the module's kinds'
 *            words only
 *   sheets   SheetHostBfm registers $words with WORD_FIELDS
 *   pages    the real Words tab: GET (rows, grey core words, sample line,
 *            the tab current in the nav), a refused POST (422, nothing
 *            saved), a good POST (303 to ?done=saved), the notice; the
 *            kind sections drawn; posted kinds not on here ignored
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "AZ <passed> <failed>". Everything it makes is removed at the end.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/settings-words.php';
// SheetHostBfm implements the engine's SheetHost, which the autoloader cannot find.
require_once $basePath . '/core/lib/cbs/SheetHost.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\Request;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\SheetHostBfm;
use Bfm\Core\Settings\SettingsRefused;
use Bfm\Core\Words\Words;
use Bfm\Core\Words\WordsService;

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
	echo '  FAIL  AZ ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
	};

/** The class of what $fn threw, or '' when it threw nothing. */
$threw = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return get_class($e);
		}

	return '';
	};

/** The fields of a SettingsRefused, or ['NOT REFUSED' => ...]. */
$refusal = static function (callable $fn): array
	{
	try
		{
		$fn();
		}
	catch (SettingsRefused $e)
		{
		return $e->fields;
		}
	catch (\Throwable $e)
		{
		return ['NOT REFUSED' => get_class($e) . ': ' . $e->getMessage()];
		}

	return ['NOT REFUSED' => 'nothing thrown'];
	};

$cfg = bfm_config();

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

/** A container acting as $user in account $a. */
$as = static function (int $a, int $user) use ($services): Container
	{
	$c      = $services();
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-words');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

$app = (string) ($cfg['app']['url'] ?? '');
$req = static fn (string $method, string $path, array $query = [], array $post = []): Request => (new Request($method, $path, $query, $post,
	['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm1-words'], [], $app))->withRouteParams([]);

// =============================================================== rules
foreach ([
	['Task list', 'task list'], ['Course', 'course'], ['UK office', 'UK office'], ['PDF', 'PDF'], ['X', 'X'], ['', ''],
	['Élève', 'élève'], ['Bible study', 'bible study'], ['3D print', '3D print'], ['iPad', 'iPad'],
	] as [$in, $out])
	{
	$check('rules: mid("' . $in . '") is "' . $out . '" (P14-Q2 A)', Words::mid($in) === $out, Words::mid($in));
	}

$check('rules: an ordinary word is allowed', Words::refusal('Course of study') === null);
$check('rules: 50 characters are allowed, 51 are not', Words::refusal(str_repeat('é', 50)) === null
	&& Words::refusal(str_repeat('é', 51)) === 'At most 50 characters.');

foreach (['a<b', 'a>b', '{x', 'x}'] as $bad)
	{
	$check('rules: "' . $bad . '" is refused (no < > { })', Words::refusal($bad) === 'Use no < > { or } in a word.', (string) Words::refusal($bad));
	}

foreach (["Two\tparts", "Two\nlines", "Zero\u{200B}width", "Line\u{2028}sep", "Bell\x07"] as $bad)
	{
	$check('rules: ' . json_encode($bad) . ' is refused (one line, no control characters)', Words::refusal($bad) !== null);
	}

$check('rules: bytes that are not text are refused', Words::refusal("\xC3\x28") !== null);
$check('rules: core\'s words, every form', Words::coreWord('project') === 'Project' && Words::coreWord('project', true) === 'Projects'
	&& Words::coreWord('discussion', true, true) === 'discussions' && Words::coreWord('comment', false, true) === 'comment');
$check('rules: KEYS are P14-Q1 A\'s seven, in order', Words::KEYS === ['project', 'item', 'member', 'discussion', 'file', 'folder', 'comment']);
$check('rules: an unknown key throws (task_list was the old stub\'s)', $threw(static fn () => Words::coreWord('task_list')) === \InvalidArgumentException::class);

Words::activate(null);
$check('rules: bfm_label() with no Words built is core\'s word', bfm_label('project') === 'Project' && bfm_label('item', true) === 'Items'
	&& bfm_label('folder', true, true) === 'folders');

// ============================================================ manifest
// Step 24c. Pure: ModuleManifest::read() opens nothing.
$mf = static function (array $extra, bool $kind = true): array
	{
	$base = ['id' => 'zqwd', 'name' => 'Words test', 'version' => '1.0.0', 'core' => '0.14.0'];

	return ModuleManifest::read((string) json_encode($base + $extra, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'zqwd');
	};
$kindWith = static fn (mixed $words): array => ['kinds' => [['name' => 'zqwd_course', 'label' => 'Course', 'plural' => 'Courses',
	'levels' => [['name' => 'Unit', 'plural' => 'Units']], 'words' => $words]]];
$faultOf = static fn (array $got): string => implode(' | ', $got['faults']);

$got = $mf($kindWith(['discussion' => ['singular' => 'Forum', 'plural' => 'Forums'], 'member' => ['singular' => 'Student', 'plural' => 'Students']]));
$check('manifest: a kind\'s `words` are read, in the site\'s order (P14-Q5 A)', $got['faults'] === []
	&& ($got['manifest']['kinds']['zqwd_course']['words'] ?? null) === ['member' => ['Student', 'Students'], 'discussion' => ['Forum', 'Forums']],
	$faultOf($got) . json_encode($got['manifest']['kinds'] ?? null));
$got = $mf(['kinds' => [['name' => 'zqwd_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit']]]]]);
$check('manifest: ... a kind without `words` has []', ($got['manifest']['kinds']['zqwd_course']['words'] ?? null) === [], $faultOf($got));

foreach ([
	['`project` (its label and plural say it)', ['project' => ['singular' => 'Class', 'plural' => 'Classes']], 'names `project`. A kind\'s word for "project" is its own `label` and `plural`'],
	['an unknown key', ['lesson' => ['singular' => 'Lesson', 'plural' => 'Lessons']], 'names `lesson`, which is not one of the site\'s words. It may name: item, member, discussion, file, folder, comment'],
	['a missing plural', ['member' => ['singular' => 'Student']], '`words` `member` needs `plural`: the plural is never made by adding "s".'],
	['a missing singular', ['member' => ['plural' => 'Students']], '`words` `member` needs `singular`.'],
	['over 50 characters', ['file' => ['singular' => 'Doc', 'plural' => str_repeat('d', 51)]], '`plural`: At most 50 characters.'],
	['< > { }', ['file' => ['singular' => '<b>Doc', 'plural' => 'Docs']], '`singular`: Use no < > { or } in a word.'],
	['a control character', ['file' => ['singular' => "Do\tc", 'plural' => 'Docs']], '`singular`: Use one line of ordinary text'],
	['spaces at an end', ['file' => ['singular' => ' Doc', 'plural' => 'Docs']], 'with no spaces at either end'],
	['a key a word does not take', ['file' => ['singular' => 'Doc', 'plural' => 'Docs', 'article' => 'a']], 'a word takes only `singular` and `plural`'],
	['a list for a word', ['file' => ['Doc', 'Docs']], '`words` `file` must be an object'],
	] as [$what, $words, $said])
	{
	$got = $mf($kindWith($words));
	$check('manifest: a kind\'s `words` refuses ' . $what . ', by name', $got['manifest'] === null && str_contains($faultOf($got), $said),
		$faultOf($got));
	}

$got = $mf($kindWith(['Student']));
$check('manifest: `words` as a list is refused', $got['manifest'] === null && str_contains($faultOf($got), '`words` must be an object'), $faultOf($got));
$got = $mf($kindWith(new \stdClass()));
$check('manifest: `words` naming nothing is refused', $got['manifest'] === null && str_contains($faultOf($got), '`words` names no word'), $faultOf($got));
$got = $mf(['words' => ['member' => ['singular' => 'Student', 'plural' => 'Students']]]);
$check('manifest: a top-level `words` is refused, saying where words go', $got['manifest'] === null
	&& in_array(ModuleManifest::WORDS_MOVED, $got['faults'], true) && ModuleManifest::LATER === [], $faultOf($got));

$got = $mf(['tables' => ['answer' => ['label' => 'Answer', 'plural' => 'Answers', 'comments' => true], 'note' => ['shows' => 'body']]]);
$check('manifest: a table\'s `label` and `plural` are read; a table people do not meet may leave them out (P14-Q11 A)', $got['faults'] === []
	&& ($got['manifest']['tables']['answer']['label'] ?? null) === 'Answer' && ($got['manifest']['tables']['answer']['plural'] ?? null) === 'Answers'
	&& array_key_exists('label', $got['manifest']['tables']['note'] ?? []) && $got['manifest']['tables']['note']['label'] === null, $faultOf($got));

foreach (['comments' => true, 'tags' => true, 'files' => true, 'search' => [], 'page' => 'answer/#'] as $use => $v)
	{
	$got = $mf(['tables' => ['answer' => [$use => $v]]]);
	$check('manifest: a table with `' . $use . '` needs `label` and `plural`', $got['manifest'] === null
		&& str_contains($faultOf($got), '`tables` `answer` needs `label` and `plural`') && str_contains($faultOf($got), '`' . $use . '`'), $faultOf($got));
	}

$got = $mf(['permissions' => [['name' => 'zqwd.answer.all', 'scope' => 'site', 'label' => 'See all', 'description' => 'Every answer.']],
	'tables' => ['answer' => ['see_all' => 'zqwd.answer.all']]]);
$check('manifest: ... and one with `see_all`', $got['manifest'] === null && str_contains($faultOf($got), 'it has `see_all`'), $faultOf($got));
$got = $mf(['tables' => ['answer' => ['label' => 'Answer', 'comments' => true]]]);
$check('manifest: `label` without `plural` is refused (never made by adding "s")', $got['manifest'] === null
	&& str_contains($faultOf($got), 'has `label` and not `plural`'), $faultOf($got));
$got = $mf(['tables' => ['answer' => ['label' => 'Ans{wer}', 'plural' => 'Answers']]]);
$check('manifest: a table\'s word follows the Words tab\'s rule', $got['manifest'] === null && str_contains($faultOf($got), 'Use no < > { or }'),
	$faultOf($got));

$check('manifest: tableWord() is the label, or the plural', ModuleManifest::tableWord(['tables' => ['answer' => ['label' => 'Answer', 'plural' => 'Answers',
	'page' => 'a/#']], 'pages' => [['path' => 'a/#', 'title' => 'An answer']]], 'answer', true) === 'Answers'
	&& ModuleManifest::tableWord(['tables' => ['answer' => ['label' => 'Answer', 'plural' => 'Answers']]], 'answer') === 'Answer');
$check('manifest: ... else its row page\'s title, the same for both forms', ModuleManifest::tableWord(['tables' => ['grade_entry' => ['page' => 'grade/#']],
	'pages' => [['path' => 'other', 'title' => 'Other'], ['path' => 'grade/#', 'title' => 'Grade']]], 'grade_entry', true) === 'Grade');
$check('manifest: ... else a page whose `row` it is', ModuleManifest::tableWord(['tables' => ['note' => ['shows' => 'body']],
	'pages' => [['path' => 'n/#', 'row' => 'note', 'title' => 'Note']]], 'note') === 'Note');
$check('manifest: ... else its name, spaced and capitalised, never with an "s" added', ModuleManifest::tableWord([], 'grade_entry', true) === 'Grade entry');

$entry = new \ReflectionMethod(ModuleKinds::class, 'entry');
$e     = $entry->invoke(null, 'zqwd_course', ['label' => 'Course', 'plural' => 'Courses', 'levels' => [], 'words' => ['member' => ['Student', 'Students']]],
	'zqwd', 'Words test');
$check('manifest: ModuleKinds\' entries carry `words` as Words reads them', ($e['words'] ?? null) === ['member' => ['Student', 'Students']], json_encode($e));
$e = $entry->invoke(null, 'zqwd_course', ['label' => 'Course', 'plural' => 'Courses', 'levels' => []], 'zqwd', 'Words test');
$check('manifest: ... and [] for a manifest cached before step 24c', ($e['words'] ?? null) === [], json_encode($e));

// =============================================================== table
$c   = $services();
$pdo = $c->get(\PDO::class);

$cols = $pdo->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
	. " AND TABLE_NAME = 'account_words' ORDER BY ORDINAL_POSITION")->fetchAll(\PDO::FETCH_ASSOC);
$check('table: account_words has its eight columns, in order', array_column($cols, 'COLUMN_NAME') === ['account_id', 'kind', 'word_key',
	'singular', 'plural', 'updated_by_id', 'created_at', 'updated_at'], json_encode(array_column($cols, 'COLUMN_NAME')));
$byName = array_column($cols, null, 'COLUMN_NAME');
$check('table: word_key is the seven, singular and plural 50 and required', str_contains((string) ($byName['word_key']['COLUMN_TYPE'] ?? ''),
	"'project','item','member','discussion','file','folder','comment'") && ($byName['singular']['COLUMN_TYPE'] ?? '') === 'varchar(50)'
	&& ($byName['plural']['IS_NULLABLE'] ?? '') === 'NO', json_encode($byName['word_key'] ?? null));
$pk = $pdo->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'account_words'"
	. " AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION")->fetchAll(\PDO::FETCH_COLUMN);
$check('table: its key is account, kind, word', $pk === ['account_id', 'kind', 'word_key'], json_encode($pk));

$one = static function (string $sql, array $p = []) use ($pdo): mixed
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);

	return $s->fetchColumn();
	};

$accounts = [];

try
	{
	$newAccount = static function (string $name) use ($pdo, &$accounts): array
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$a          = (int) $pdo->lastInsertId();
		$accounts[] = $a;

		return [$a, bfm_selftest_seed($pdo, $a)];
		};

	$newUser = static function (int $a, int $limit, string $login, bool $owner) use ($pdo): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => ucfirst(strtok($login, '@')),
			'h' => PasswordHasher::hash('Right-pass-24b'), 'lim' => $limit, 'o' => $owner ? 1 : 0]);

		return (int) $pdo->lastInsertId();
		};

	[$a, $keys] = $newAccount('M1 Words');
	$owner      = $newUser($a, $keys['full'], 'owen@az.local', true);
	$plain      = $newUser($a, $keys['full'], 'pat@az.local', false);
	[$b]        = $newAccount('M1 Words other');

	$logRows = static fn (): int => (int) $one("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = 'setting.changed'"
		. " AND details LIKE '%words.%'", [$a]);
	$stored  = static fn (string $key, string $kind = ''): mixed => $one('SELECT CONCAT(singular, \' / \', plural) FROM account_words'
		. ' WHERE account_id = ? AND kind = ? AND word_key = ?', [$a, $kind, $key]);

	// ============================================================= tab
	$co = $as($a, $owner);
	$ws = $co->get(WordsService::class);
	$w  = $co->get(Words::class);
	Words::activate($w);

	$tab = $ws->tab();
	$check('tab: the seven, in order, none saved, core\'s beside each', array_column($tab, 'key') === Words::KEYS
		&& array_column($tab, 'stored') === array_fill(0, 7, null) && $tab[0]['core'] === ['Project', 'Projects'], json_encode($tab));
	$check('tab: with no rows, bfm_label() is core\'s', bfm_label('project') === 'Project' && bfm_label('project', true, true) === 'projects');

	$changed = $ws->save(['project' => ['singular' => 'Course', 'plural' => 'Courses']]);
	$check('tab: a saved word is stored and named as changed', $changed === ['project'] && $stored('project') === 'Course / Courses',
		json_encode($changed));
	$check('tab: ... read back at once, every form (P14-Q2 A)', bfm_label('project') === 'Course' && bfm_label('project', true) === 'Courses'
		&& bfm_label('project', false, true) === 'course' && bfm_label('project', true, true) === 'courses', bfm_label('project'));
	$details = (string) $one("SELECT details FROM activity_log WHERE account_id = ? AND action = 'setting.changed' ORDER BY id DESC LIMIT 1", [$a]);
	$d       = json_decode($details, true);
	$check('tab: ... logged setting.changed with the old and the new (P14-Q7 A)', is_array($d) && ($d['setting'] ?? '') === 'words.project'
		&& ($d['from'] ?? '') === "core's word" && ($d['to'] ?? '') === 'Course / Courses', $details);
	$check('tab: ... who saved it', (int) $one("SELECT updated_by_id FROM account_words WHERE account_id = ? AND word_key = 'project'", [$a]) === $owner);

	$logs = $logRows();
	$check('tab: saving the same again changes and logs nothing', $ws->save(['project' => ['singular' => 'Course', 'plural' => 'Courses']]) === []
		&& $logRows() === $logs);

	$f = $refusal(static fn () => $ws->save(['item' => ['singular' => 'Task', 'plural' => '']]));
	$check('tab: a singular without a plural is refused on the plural box', array_keys($f) === ['item.plural']
		&& str_contains($f['item.plural'], 'never made by adding "s"'), json_encode($f));
	$f = $refusal(static fn () => $ws->save(['item' => ['singular' => '', 'plural' => 'Tasks']]));
	$check('tab: a plural without a singular is refused on the singular box', array_keys($f) === ['item.singular'], json_encode($f));
	$f = $refusal(static fn () => $ws->save(['project' => ['singular' => 'Class', 'plural' => 'Classes'],
		'member' => ['singular' => '<b>Pupil', 'plural' => str_repeat('x', 51)], 'file' => ['singular' => "Doc\tument", 'plural' => 'Docs']]));
	$check('tab: every bad box is named at once', array_keys($f) === ['member.singular', 'member.plural', 'file.singular'], json_encode($f));
	$check('tab: ... and nothing is saved, the good word beside them included', $stored('project') === 'Course / Courses'
		&& $stored('member') === false && $logRows() === $logs);

	$ws->save(['item' => ['singular' => "  Task   list\t", 'plural' => ' Task lists ']]);
	$check('tab: spaces at the ends and runs of spaces are tidied', $stored('item') === 'Task list / Task lists', (string) $stored('item'));
	$check('tab: ... and mid-sentence it is "task list"', bfm_label('item', false, true) === 'task list');

	$ws->save(['member' => ['singular' => 'Member', 'plural' => 'Members']]);
	$check('tab: core\'s own word typed keeps no row', $stored('member') === false);

	$ws->save(['folder' => ['singular' => 'UK office', 'plural' => 'UK offices']]);
	$check('tab: "UK office" stays as written mid-sentence (P14-Q2 A)', bfm_label('folder', false, true) === 'UK office'
		&& bfm_label('folder', true, true) === 'UK offices');

	$check('tab: an unknown key is ignored, not an error', $ws->save(['task_list' => ['singular' => 'Step', 'plural' => 'Steps']]) === []);

	$logs = $logRows();
	$ws->save(['item' => ['singular' => '', 'plural' => '']]);
	$details = (string) $one("SELECT details FROM activity_log WHERE account_id = ? AND action = 'setting.changed' ORDER BY id DESC LIMIT 1", [$a]);
	$check('tab: two empty boxes delete the row, logged back to core\'s word', $stored('item') === false && $logRows() === $logs + 1
		&& str_contains($details, '"to":"core\'s word"') && bfm_label('item') === 'Item', $details);

	$cp = $as($a, $plain);
	$check('tab: someone without settings.manage may not read the tab (403)', $threw(static fn () => $cp->get(WordsService::class)->tab())
		=== Forbidden::class);
	$check('tab: ... nor save (403), and nothing changes', $threw(static fn () => $cp->get(WordsService::class)->save(['project'
		=> ['singular' => 'Job', 'plural' => 'Jobs']])) === Forbidden::class && $stored('project') === 'Course / Courses');
	$check('tab: ... but the words still reach that person\'s pages', $cp->get(Words::class)->word('project') === 'Course');

	$cb = $services();
	$cb->get(TenantContext::class)->bind($b);
	$check('tab: another account keeps core\'s words', $cb->get(Words::class)->word('project') === 'Project'
		&& $cb->get(Words::class)->word('folder', true) === 'Folders');

	// =========================================================== order
	// P14-Q4 A, with a stand-in for ModuleKinds::on(): zqwd_course is on and
	// carries words (as step 24c will read them); zqwd_club is not on here.
	$ins = $pdo->prepare('INSERT INTO account_words (account_id, kind, word_key, singular, plural, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
	$ins->execute([$a, '', 'discussion', 'Thread', 'Threads']);
	$ins->execute([$a, 'zqwd_course', 'item', 'Lesson', 'Lessons']);
	$ins->execute([$a, 'zqwd_club', 'item', 'Meeting', 'Meetings']);

	$proj = static function (int $acct, string $name, ?string $kind) use ($pdo): int
		{
		$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at, kind) VALUES (?, NULL, ?, \'\', NULL,'
			. ' NOW(), ?)')->execute([$acct, $name, $kind]);

		return (int) $pdo->lastInsertId();
		};

	$plainP  = $proj($a, 'Plain one', null);
	$courseP = $proj($a, 'Algebra', 'zqwd_course');
	$clubP   = $proj($a, 'Chess', 'zqwd_club');
	$otherP  = $proj($b, 'Elsewhere', 'zqwd_course');

	$kindsOn = static fn (): array => ['zqwd_course' => ['name' => 'zqwd_course', 'label' => 'Unit course', 'plural' => 'Unit courses',
		'levels' => [], 'module' => 'zqwd', 'moduleName' => 'Words test', 'words' => ['member' => ['Student', 'Students']]]];
	$wo = new Words(static fn (): \PDO => $pdo, $co->get(TenantContext::class), $kindsOn);

	$check('order: a kind\'s project word is its label when the account gave none (the module\'s)',
		$wo->word('project', false, false, $courseP) === 'Unit course' && $wo->word('project', true, false, $courseP) === 'Unit courses');
	$check('order: the account\'s word for the kind comes first', $wo->word('item', true, false, $courseP) === 'Lessons');
	$check('order: then the module\'s word for the kind', $wo->word('member', false, true, $courseP) === 'student');
	$check('order: then the account\'s own word', $wo->word('discussion', false, false, $courseP) === 'Thread'
		&& $wo->word('project', false, false, $plainP) === 'Course');
	$check('order: then core\'s', $wo->word('comment', true, false, $courseP) === 'Comments');
	$check('order: a kind not on here reads as plain, its own rows unused (P13-Q6 A)', $wo->word('item', false, false, $clubP) === 'Item'
		&& $wo->word('project', false, false, $clubP) === 'Course');
	$check('order: a project row or head with `kind` needs no query', $wo->word('project', false, false, ['id' => 0, 'kind' => 'zqwd_course'])
		=== 'Unit course' && $wo->word('project', false, false, ['kind' => null]) === 'Course');
	$check('order: another account\'s project, or none at all, reads as plain', $wo->word('item', false, false, $otherP) === 'Item'
		&& $wo->word('item', false, false, 999999999) === 'Item');

	$ins->execute([$a, 'zqwd_course', 'project', 'Class', 'Classes']);
	$wo->forget();
	$check('order: the account\'s word for a kind beats its label', $wo->word('project', true, true, $courseP) === 'classes');

	$check('order: with no project and no page, the account\'s own word', $wo->word('project') === 'Course');
	$wo->setPage($courseP, 'zqwd_course');
	$check('order: with no project, the page\'s project decides (setPage)', $wo->word('project') === 'Class' && $wo->word('member') === 'Student');
	$check('order: ... a line about another project still uses its own', $wo->word('project', false, false, $plainP) === 'Course');
	$wo->clearPage();
	$check('order: ... and clearPage() ends it', $wo->word('project') === 'Course');

	$rec = $wo->record('zqwd_course');
	$check('order: record() is $words\' fields, in order (P14-Q12 A)', array_keys($rec) === SheetHostBfm::WORD_FIELDS, json_encode(array_keys($rec)));
	$check('order: ... worded for the kind, heading form', $rec['project'] === 'Class' && $rec['items'] === 'Lessons' && $rec['members'] === 'Students'
		&& $rec['discussion'] === 'Thread' && $rec['folders'] === 'UK offices' && $rec['comment'] === 'Comment', json_encode($rec));
	$check('order: record(null) and a kind not on are the account\'s', $wo->record(null)['project'] === 'Course'
		&& $wo->record('zqwd_club')['item'] === 'Item');
	$check('order: recordFor() takes a project as word() does', $wo->recordFor($courseP)['project'] === 'Class');

	// The real ProjectService::head() sets the page's project for bfm_label():
	// a project the Owner made, so they are its member (head() answers 404 to
	// anyone else, an Owner included).
	$w->clearPage();
	$w->forget(); // the rows above were written past it, and it reads once a request
	$ps   = $co->get(\Bfm\Core\Projects\ProjectService::class);
	$mine = $ps->create(['name' => 'Words head'], null);
	$ps->head($mine);
	$check('order: ProjectService::head() makes its project the page\'s', $w->pageProject() === $mine && bfm_label('discussion', true) === 'Threads',
		var_export($w->pageProject(), true));
	$w->clearPage();

	// =========================================================== kinds
	// Step 24c (P14-Q6 A), with the same stand-in: zqwd_course on, zqwd_club
	// not. Rows so far: '' discussion Thread, project Course, item (none),
	// folder UK office, file Document (pages, below); zqwd_course item Lesson,
	// project Class; zqwd_club item Meeting.
	$wo->forget();
	$wso = new WordsService($co->get(\Bfm\Core\Permissions\Permissions::class), $wo, static fn (): \PDO => $pdo,
		$co->get(TenantContext::class), $co->get(\Bfm\Core\Log\ActivityLog::class), $co->get(\Bfm\Core\Db\Transaction::class));

	$kt = $wso->kindsTab();
	$check('kinds: one section per kind on here, none for a kind not on', array_keys($kt) === ['zqwd_course']
		&& $kt['zqwd_course']['label'] === 'Unit course' && $kt['zqwd_course']['moduleName'] === 'Words test', json_encode(array_keys($kt)));
	$kw = $kt['zqwd_course']['words'] ?? [];
	$check('kinds: the seven, in order', array_keys($kw) === Words::KEYS, json_encode(array_keys($kw)));
	$check('kinds: "project" is the label and plural; the account\'s word for the kind is stored',
		($kw['project']['module'] ?? null) === ['Unit course', 'Unit courses'] && ($kw['project']['stored'] ?? null) === ['Class', 'Classes'],
		json_encode($kw['project'] ?? null));
	$check('kinds: a word the module gives is grey when none is stored', array_key_exists('stored', $kw['member'] ?? []) && $kw['member']['stored'] === null
		&& ($kw['member']['applies'] ?? null) === ['Student', 'Students'], json_encode($kw['member'] ?? null));
	$check('kinds: where the module gives none, the account\'s own word is grey, else core\'s', array_key_exists('module', $kw['discussion'] ?? [])
		&& $kw['discussion']['module'] === null
		&& ($kw['discussion']['applies'] ?? null) === ['Thread', 'Threads'] && ($kw['comment']['applies'] ?? null) === ['Comment', 'Comments'],
		json_encode([$kw['discussion'] ?? null, $kw['comment'] ?? null]));

	$logs    = $logRows();
	$changed = $wso->save([], ['zqwd_course' => ['member' => ['singular' => 'Pupil', 'plural' => 'Pupils']]]);
	$details = (string) $one("SELECT details FROM activity_log WHERE account_id = ? AND action = 'setting.changed' ORDER BY id DESC LIMIT 1", [$a]);
	$d       = json_decode($details, true);
	$check('kinds: a kind\'s word is saved for that kind, named <kind>.<key>', $changed === ['zqwd_course.member']
		&& $stored('member', 'zqwd_course') === 'Pupil / Pupils' && $stored('member') === false, json_encode($changed));
	$check('kinds: ... logged as words.<kind>.<key>, from the module\'s word', $logRows() === $logs + 1 && is_array($d)
		&& ($d['setting'] ?? '') === 'words.zqwd_course.member' && ($d['from'] ?? '') === "the module's word" && ($d['to'] ?? '') === 'Pupil / Pupils',
		$details);
	$check('kinds: ... and read at once for a project of the kind only', $wo->word('member', true, true, $courseP) === 'pupils'
		&& $wo->word('member', false, false, $plainP) === 'Member');

	$wso->save([], ['zqwd_course' => ['project' => ['singular' => 'Unit course', 'plural' => 'Unit courses']]]);
	$details = (string) $one("SELECT details FROM activity_log WHERE account_id = ? AND action = 'setting.changed' ORDER BY id DESC LIMIT 1", [$a]);
	$check('kinds: typing the module\'s own word keeps no row, so a newer module\'s word is followed', $stored('project', 'zqwd_course') === false
		&& str_contains($details, '"to":"the module\'s word"') && $wo->word('project', false, false, $courseP) === 'Unit course', $details);

	$wso->save([], ['zqwd_course' => ['discussion' => ['singular' => 'Thread', 'plural' => 'Threads']]]);
	$check('kinds: a word the module gives none for is kept even when it matches the account\'s', $stored('discussion', 'zqwd_course')
		=== 'Thread / Threads');
	$wso->save([], ['zqwd_course' => ['discussion' => ['singular' => '', 'plural' => '']]]);
	$details = (string) $one("SELECT details FROM activity_log WHERE account_id = ? AND action = 'setting.changed' ORDER BY id DESC LIMIT 1", [$a]);
	$check('kinds: ... two empty boxes remove it, logged back to the account\'s word', $stored('discussion', 'zqwd_course') === false
		&& str_contains($details, '"to":"the account\'s word"'), $details);

	$logs = $logRows();
	$f    = $refusal(static fn () => $wso->save(['comment' => ['singular' => 'Note', 'plural' => 'Notes']],
		['zqwd_course' => ['file' => ['singular' => 'Handout', 'plural' => ''], 'folder' => ['singular' => 'Box}', 'plural' => 'Boxes']]]));
	$check('kinds: a kind\'s refused boxes are named <kind>.<key>.<box>', array_keys($f) === ['zqwd_course.file.plural', 'zqwd_course.folder.singular']
		&& str_contains($f['zqwd_course.file.plural'] ?? '', 'Or empty both boxes to use "Files"'), json_encode($f));   // the word in grey
	$check('kinds: ... and nothing is saved, the account\'s own word beside them included', $stored('comment') === false
		&& $stored('file', 'zqwd_course') === false && $logRows() === $logs);

	$check('kinds: a kind not on here is ignored, and its rows kept', $wso->save([], ['zqwd_club' => ['item' => ['singular' => 'Game',
		'plural' => 'Games']], 'zqwd_nope' => ['item' => ['singular' => 'X', 'plural' => 'Xs']]]) === []
		&& $stored('item', 'zqwd_club') === 'Meeting / Meetings' && $stored('item', 'zqwd_nope') === false);
	$check('kinds: someone without settings.manage may not read the sections (403)', $threw(static fn () => $cp->get(WordsService::class)->kindsTab())
		=== Forbidden::class);
	$check('kinds: ... nor save a kind\'s word', $threw(static fn () => $cp->get(WordsService::class)->save([], ['zqwd_course'
		=> ['member' => ['singular' => 'Kid', 'plural' => 'Kids']]])) === Forbidden::class && $stored('member', 'zqwd_course') === 'Pupil / Pupils');

	// The kind sections drawn: the template with what settings_words_page() hands it.
	$sections = [];

	foreach ($wso->kindsTab() as $kind => $k)
		{
		$krows = [];

		foreach ($k['words'] as $key => $kword)
			{
			$krows[] = settings_words_row($key, 'kinds[' . $kind . '][' . $key . ']', 'word-' . $kind . '-' . $key, Words::CORE[$key],
				$kword['applies'], $kword['stored'], null, [], $kind . '.' . $key) + ['fromModule' => $kword['module'] !== null];
			}

		$sections[] = ['kind' => $kind, 'label' => $k['label'], 'moduleName' => $k['moduleName'], 'id' => 'kind-' . $kind, 'rows' => $krows];
		}

	$html = $as($a, $owner)->get(Deps::class)->view()->render('admin/settings-words', ['tab' => 'words', 'notice' => null, 'error' => null,
		'rows' => [], 'sections' => $sections, 'max' => Words::MAX]);
	$check('kinds: the page draws a section per kind, headed by its label and module', str_contains($html, 'id="kind-zqwd_course"')
		&& str_contains($html, 'Unit course <span class="sub">(Words test)</span>') && substr_count($html, 'data-word-row') === 7,
		substr(strip_tags($html), 0, 600));
	$check('kinds: ... a stored word in its box, the module\'s word in grey where empty', str_contains($html,
		'name="kinds[zqwd_course][member][singular]" value="Pupil" placeholder="Student"')
		&& str_contains($html, 'name="kinds[zqwd_course][project][plural]" value="" placeholder="Unit courses"'));
	$check('kinds: ... where the module gives none, the account\'s word in grey', str_contains($html,
		'name="kinds[zqwd_course][discussion][singular]" value="" placeholder="Thread"'));

	// "Delete its data" (Part 17): ModuleKinds::clearAccount().
	$cleared = $co->get(ModuleKinds::class)->clearAccount('zqwd');
	$check('kinds: "Delete its data" removes the module\'s kinds\' words, on and off kinds alike', (int) $one("SELECT COUNT(*) FROM account_words"
		. " WHERE account_id = ? AND kind LIKE 'zqwd\\_%'", [$a]) === 0 && count($cleared) === 2);
	$check('kinds: ... and nothing else: the account\'s own words stay', $stored('project') === 'Course / Courses' && $stored('discussion') === 'Thread / Threads');

	// ========================================================== sheets
	foreach (ModulePoints::ENGINE as $class)
		{
		require_once $basePath . '/core/lib/cbs/' . $class . '.php';
		}

	SheetHostBfm::register(new SheetHostBfm(static fn (): int => $a, static fn (): array => [], static fn (): array => [],
		static fn (string $m, string $t): ?array => null, static fn (): \DateTimeZone => new \DateTimeZone('UTC')));
	$spec = \CodeBaseEngine\SheetRegistry::variableSpec('words');
	$check('sheets: $words is registered with WORD_FIELDS (P14-Q12 A)', is_array($spec) && ($spec['fields'] ?? null) === SheetHostBfm::WORD_FIELDS,
		json_encode($spec));
	$check('sheets: WORD_FIELDS are each key and its plural, as Words::record() makes them', SheetHostBfm::WORD_FIELDS
		=== array_keys(Words::active()?->record(null) ?? []));
	$check('sheets: no |label filter (it left the vocabulary)', !str_contains((string) file_get_contents($basePath . '/core/Modules/SheetHostBfm.php'),
		"filter('label'"));

	// =========================================================== pages
	$deps = $as($a, $owner)->get(Deps::class);
	$r    = settings_words($req('GET', '/admin/settings/words'), $deps);
	$body = $r->body();
	$check('pages: the Words tab draws the seven rows', $r->status === 200 && substr_count($body, 'data-word-row') === 7
		&& str_contains($body, 'name="words[comment][plural]"'), substr(strip_tags($body), 0, 600));
	$check('pages: ... a saved word in its box, core\'s word in grey where empty', str_contains($body, 'name="words[project][singular]" value="Course"')
		&& str_contains($body, 'name="words[comment][singular]" value="" placeholder="Comment"'));
	$check('pages: ... the sample line by the same rule', str_contains($body, 'Courses · 3 courses in the bin · open this course')
		&& str_contains($body, 'UK offices · 3 UK offices in the bin · open this UK office'));
	$check('pages: ... the Words tab is current in the nav', preg_match('~/admin/settings/words" aria-current=page>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?Words</a>~', $body) === 1);
	$check('pages: ... the sample script is loaded', str_contains($body, '/themes/default/js/words-sample.js'));

	$r = settings_words_save($req('POST', '/admin/settings/words', [], ['words' => ['file' => ['singular' => 'Doc<', 'plural' => 'Docs']]]), $deps);
	$check('pages: a refused save draws the page again (422) with the box\'s reason and what was typed', $r->status === 422
		&& str_contains($r->body(), 'One word needs fixing. Nothing was saved.') && str_contains($r->body(), 'value="Doc&lt;"')
		&& $stored('file') === false, (string) $r->status);

	$r = settings_words_save($req('POST', '/admin/settings/words', [], ['words' => ['file' => ['singular' => 'Document', 'plural' => 'Documents']]]),
		$as($a, $owner)->get(Deps::class));
	$check('pages: a good save goes back to the tab (303)', $r->status === 303 && $stored('file') === 'Document / Documents', (string) $r->status);
	$r = settings_words($req('GET', '/admin/settings/words', ['done' => 'saved']), $as($a, $owner)->get(Deps::class));
	$check('pages: ... which says so', str_contains($r->body(), 'Saved. Every page uses the new words from now on'));

	$check('pages: someone without settings.manage gets 403', $threw(static fn () => settings_words($req('GET', '/admin/settings/words'),
		$as($a, $plain)->get(Deps::class))) === Forbidden::class);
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
		foreach ($accounts as $id)
			{
			bfm_selftest_purge($pdo, (int) $id);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $id]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$check('nothing left: no words of the test\'s accounts', $accounts === [] || (int) $one('SELECT COUNT(*) FROM account_words WHERE account_id IN ('
		. implode(',', array_map('intval', $accounts)) . ')') === 0);
	}

echo 'AZ ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
