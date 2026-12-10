<?php
declare(strict_types=1);

/**
 * M1 self-test, section BA (M1 Part 14 step 24h; M1-P14-QUESTIONS-PROPOSED.md,
 * the "regardless" list, item 7): real pages read with every word changed.
 *
 * One throwaway account changes all seven words on its Words tab (Venture,
 * Piece, Crew mate, Thread, Document, Binder, Remark) and has module zqwp on,
 * whose kind zqwp_course (Course) brings Student and Forum; the account's own
 * word for the kind's comments is Reply (P14-Q6 A). Each page is drawn
 * through its real page function, in a fresh container (one request each,
 * as the site draws them), and read as a person reads it: text between tags,
 * and title, alt, placeholder, aria-label and a button's value; scripts,
 * styles and comments left out.
 *
 *   rules     the reader finds core's words in text, a title and a button, and
 *             not in a script, a style, an HTML comment, a tag or an address
 *   project   a plain project's page: none of core's seven words; the
 *             account's words for items and discussions
 *   course    a Course's page and its Members page: the kind's words
 *             (Course, Forum, Student), never the account's Thread or
 *             Crew mate
 *   projects  the Projects page: none of core's words; Ventures, and the
 *             Course's row says Course
 *   feed      /activity: a line about the Course says forum, a line about
 *             the plain project says thread (each line its own project's
 *             word, P14-Q4 A)
 *   mail      the right-away mail for an item assigned in the Course
 *             (subject, text and HTML), built by BFM Cron's own job
 *   search    a result in the Course is a Forum, one in the plain project a
 *             Thread
 *
 * The why page's renamed word is section AX's (tests/m1-why.php).
 *
 * A hit on one of core's seven words is a FAIL naming the page and the words
 * around it, unless the words around it are one of BA_ORDINARY (the ordinary
 * English word, each with its reason, as {{-- word: --}} gives one in a
 * template).
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BA <passed> <failed>". Module id zqwp; everything it makes is
 * removed at the end, and the module rows a crashed run left, first.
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
require_once $basePath . '/core/pages/projects.php';
require_once $basePath . '/core/pages/feed.php';
require_once $basePath . '/core/pages/search.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Container;
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Http\Request;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Search\SearchSweep;
use Bfm\Core\Words\WordsService;

/** One of core's seven words, either form, any case, as a whole word. */
const BA_CORE = '~\b(projects?|items?|members?|discussions?|files?|folders?|comments?)\b~i';

/**
 * Words around a hit that make it the ordinary English word, not the site's
 * thing (each with its reason). Matched against the 40 characters either
 * side of the hit.
 */
const BA_ORDINARY = [
	];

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
	echo '  FAIL  BA ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 1500) . ')' : '') . "\n";
	};

$rmTree = static function (string $dir): void
	{
	if (!is_dir($dir))
		{
		return;
		}

	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $f)
		{
		$f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
		}

	@rmdir($dir);
	};

/** What a person reads on a page (see the header). */
$read = static function (string $html): string
	{
	$html = (string) preg_replace('~<!--.*?-->|<(script|style|template)\b[^>]*>.*?</\1>~is', ' ', $html);
	preg_match_all('~\s(?:title|alt|placeholder|aria-label)="([^"]*)"~i', $html, $attrs);
	preg_match_all('~<(?:input|button)\b[^>]*\stype="(?:submit|button|reset)"[^>]*\svalue="([^"]*)"~i', $html, $buttons);
	$text = strip_tags(str_replace('<', ' <', $html));
	$all  = $text . ' | ' . implode(' | ', $attrs[1]) . ' | ' . implode(' | ', $buttons[1]);

	$all  = html_entity_decode($all, ENT_QUOTES | ENT_HTML5, 'UTF-8');

	// An address is not words (a mail's text part prints its links whole: /projects/12/items/40).
	return trim((string) preg_replace(['~https?://[^\s)<>"]+~', '~\s+~u'], [' ', ' '], $all));
	};

/** Each hit on core's words, with the words around it; ordinary uses left out. */
$strays = static function (string $text): array
	{
	$out = [];

	if (preg_match_all(BA_CORE, $text, $m, PREG_OFFSET_CAPTURE) > 0)
		{
		foreach ($m[0] as [$word, $at])
			{
			$around = mb_strcut($text, max(0, $at - 40), strlen($word) + 80, 'UTF-8');

			foreach (BA_ORDINARY as $phrase => $why)
				{
				if (str_contains($around, $phrase))
					{
					continue 2;
					}
				}

			$out[] = '"' . trim($around) . '"';
			}
		}

	return array_values(array_unique($out));
	};

/** Which of $words (whole words, any case) the text lacks. */
$lacks = static fn (string $text, array $words): array => array_values(array_filter($words,
	static fn (string $w): bool => preg_match('~\b' . preg_quote($w, '~') . '\b~iu', $text) !== 1));

/** Which of $words (whole words, any case) the text has. */
$holds = static fn (string $text, array $words): array => array_values(array_filter($words,
	static fn (string $w): bool => preg_match('~\b' . preg_quote($w, '~') . '\b~iu', $text) === 1));

// The reader itself, so a clean page cannot be a reader that sees nothing.
$check('rules: core\'s words are found in text, in a title and on a button', $strays($read('<p>3 comments</p>')) !== []
	&& $strays($read('<a title="Open the project">Open</a>')) !== [] && $strays($read('<input type="submit" value="Add item">')) !== []);
$check('rules: ... and not in a script, a style, a comment, a tag or an id', $strays($read('<script>var items = 1;</script><style>.files{}</style>'
	. '<!-- members --><div class="comments" id="project-1">Ventures</div> (https://site.example/projects/3/items/4)')) === []);

$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');
$tmp    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ba-' . bin2hex(random_bytes(4));
$mods   = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods . DIRECTORY_SEPARATOR . 'zqwp', 0775, true);

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

$boot = $services();
$boot->value('modules.dir', $mods);
$pdo  = $boot->get(\PDO::class);

$clear = static function (\PDO $pdo): void
	{
	$pdo->exec("DELETE FROM module_cursors WHERE module_id = 'zqwp'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id = 'zqwp'");
	$pdo->exec("DELETE FROM modules WHERE id = 'zqwp'");
	};

$req = static fn (string $method, string $path, array $query = [], array $route = []): Request => (new Request($method, $path,
	array_map('strval', $query), [], ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm1-words-pages'], [],
	$appUrl))->withRouteParams(array_map('strval', $route));

/** A page drawn: status, what a person reads, and what went wrong. */
$draw = static function (callable $fn) use ($read): array
	{
	try
		{
		$r = $fn();

		return ['status' => $r->status, 'text' => $read($r->body()), 'thrown' => ''];
		}
	catch (\Throwable $e)
		{
		return ['status' => 0, 'text' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':'
			. $e->getLine()];
		}
	};

$accountIds = [];

try
	{
	$clear($pdo);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Words pages', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a            = (int) $pdo->lastInsertId();
	$accountIds[] = $a;
	$keys         = bfm_selftest_seed($pdo, $a);

	$addUser = static function (string $login, string $name, bool $owner, ?string $email) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at,'
			. ' contact_email, contact_verified_at, timezone) VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW(), :e, '
			. ($email === null ? 'NULL' : 'NOW()') . ', :z)')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash('Right-pass-24h'), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0, 'e' => $email,
			'z' => 'America/Chicago']);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};

	$owner = $addUser('owen@ba.local', 'Owen Owner', true, null);
	$cara  = $addUser('cara@ba.local', 'Cara Carter', false, 'cara@ba.example');

	// Module zqwp: one kind with words of its own (P14-Q5 A), on for the account.
	$dir = $mods . DIRECTORY_SEPARATOR . 'zqwp';
	file_put_contents($dir . DIRECTORY_SEPARATOR . 'module.json', (string) json_encode([
		'id' => 'zqwp', 'name' => 'Words pages test', 'version' => '1.0.0', 'core' => '0.14.0',
		'kinds' => [['name' => 'zqwp_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit', 'plural' => 'Units']],
			'words' => ['member' => ['singular' => 'Student', 'plural' => 'Students'], 'discussion' => ['singular' => 'Forum', 'plural' => 'Forums']]]],
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
	$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
		->execute(['i' => 'zqwp', 'v' => '1.0.0', 's' => 'ready', 'f' => ModuleFolder::walk($dir)['fingerprint']]);
	$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), NULL)')
		->execute(['a' => $a, 'm' => 'zqwp']);

	$as = static function (int $user) use ($services, $mods, $a): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($a);
		$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
		$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-words-pages');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $u);

		return $c;
		};

	// Every word changed, through the Words tab's own service (P14-Q7 A).
	$changed = $as($owner)->get(WordsService::class)->save([
		'project'    => ['singular' => 'Venture', 'plural' => 'Ventures'],
		'item'       => ['singular' => 'Piece', 'plural' => 'Pieces'],
		'member'     => ['singular' => 'Crew mate', 'plural' => 'Crew mates'],
		'discussion' => ['singular' => 'Thread', 'plural' => 'Threads'],
		'file'       => ['singular' => 'Document', 'plural' => 'Documents'],
		'folder'     => ['singular' => 'Binder', 'plural' => 'Binders'],
		'comment'    => ['singular' => 'Remark', 'plural' => 'Remarks'],
		], ['zqwp_course' => ['comment' => ['singular' => 'Reply', 'plural' => 'Replies']]]);
	$check('setup: all seven words and the Course\'s comment word saved', count($changed) === 8, json_encode($changed));

	$O      = $as($owner);
	$ps     = $O->get(ProjectService::class);
	$plain  = $ps->create(['name' => 'Harbor plan', 'kind' => '', 'levels' => [['name' => 'Stage', 'plural' => 'Stages']]], null);
	$course = $ps->create(['name' => 'Algebra', 'kind' => 'zqwp_course'], null);
	$ms     = $O->get(MembershipService::class);
	$ms->add($plain, $cara, $keys['contributor']);
	$ms->add($course, $cara, $keys['contributor']);

	// BFM Cron's notify job reads the log on from where it last stopped; its first run for an
	// account sets that place, so it runs once before anything is made (as c6-mail does).
	$jobs = [];

	foreach ($boot->get(JobRegistry::class)->all() as $j)
		{
		$jobs[$j->name()] = $j;
		}

	$jobs['notify']->runAccount($a);

	$kindOf = $pdo->prepare('SELECT kind FROM projects WHERE account_id = ? AND id = ?');
	$kindOf->execute([$a, $course]);
	$check('setup: the Course is of kind zqwp_course', $kindOf->fetchColumn() === 'zqwp_course');

	$items       = $O->get(ItemService::class);
	$seawall     = $items->create($plain, null, ['title' => 'Seawall'], [$cara])[0];
	$quadratics  = $items->create($course, null, ['title' => 'Quadratics'], [$cara])[0];
	$disc        = $O->get(DiscussionService::class);
	$tide        = $disc->start($plain, 'Tide tables', 'When is low water?');
	$homework    = $disc->start($course, 'Homework help', 'Ask here.');
	$asCara      = $as($cara);
	$asCara->get(CommentService::class)->add('discussion', $homework, 'Page four, please.');
	$asCara->get(CommentService::class)->add('item', $seawall, 'Started on the north end.');

	// ========================================================== project
	$p = $draw(static fn () => project_show($req('GET', '/projects/' . $plain, [], ['id' => $plain]), $as($owner)->get(Deps::class)));
	$check('project: a plain project\'s page draws', $p['status'] === 200, $p['thrown']);
	$check('project: ... with none of core\'s words', $strays($p['text']) === [], implode(' ', $strays($p['text'])));
	$check('project: ... and the account\'s words for its items and discussions', $lacks($p['text'], ['Harbor plan', 'Seawall', 'Tide tables'])
		=== [] && $holds($p['text'], ['Piece', 'Pieces']) !== [] && $holds($p['text'], ['Thread', 'Threads']) !== [],
		substr($p['text'], 0, 1200));

	// =========================================================== course
	$p = $draw(static fn () => project_show($req('GET', '/projects/' . $course, [], ['id' => $course]), $as($owner)->get(Deps::class)));
	$check('course: a Course\'s page draws', $p['status'] === 200, $p['thrown']);
	$check('course: ... with none of core\'s words', $strays($p['text']) === [], implode(' ', $strays($p['text'])));
	$check('course: ... the kind\'s words: Course, and Forum for its discussions', $holds($p['text'], ['Course']) !== []
		&& $holds($p['text'], ['Forum', 'Forums']) !== [], substr($p['text'], 0, 1200));
	$check('course: ... never the account\'s Thread or Crew mate', $holds($p['text'], ['Thread', 'Threads', 'Crew mate', 'Crew mates']) === [],
		json_encode($holds($p['text'], ['Thread', 'Threads', 'Crew mate', 'Crew mates'])));

	$p = $draw(static fn () => project_members($req('GET', '/projects/' . $course . '/members', [], ['id' => $course]), $as($owner)->get(Deps::class)));
	$check('course: its Members page draws', $p['status'] === 200, $p['thrown']);
	$check('course: ... with none of core\'s words', $strays($p['text']) === [], implode(' ', $strays($p['text'])));
	$check('course: ... Students, never Crew mates', $holds($p['text'], ['Student', 'Students']) !== []
		&& $holds($p['text'], ['Crew mate', 'Crew mates']) === [], substr($p['text'], 0, 1200));

	// ========================================================= projects
	$p = $draw(static fn () => projects_index($req('GET', '/projects'), $as($owner)->get(Deps::class)));
	$check('projects: the Projects page draws', $p['status'] === 200, $p['thrown']);
	$check('projects: ... with none of core\'s words', $strays($p['text']) === [], implode(' ', $strays($p['text'])));
	$check('projects: ... Ventures, and the Course\'s row says Course', $holds($p['text'], ['Ventures']) !== []
		&& $lacks($p['text'], ['Harbor plan', 'Algebra', 'Course']) === [], substr($p['text'], 0, 1200));

	// ============================================================= feed
	$p = $draw(static fn () => feed_all($req('GET', '/activity'), $as($owner)->get(Deps::class)));
	$check('feed: /activity draws', $p['status'] === 200, $p['thrown']);
	$check('feed: ... with none of core\'s words', $strays($p['text']) === [], implode(' ', $strays($p['text'])));
	$check('feed: ... each line in its own project\'s word: forum for the Course, thread for the plain one (P14-Q4 A)',
		$holds($p['text'], ['forum', 'Forum']) !== [] && $holds($p['text'], ['thread', 'Thread']) !== [], substr($p['text'], 0, 1500));

	$p = $draw(static fn () => feed_project($req('GET', '/projects/' . $course . '/activity', [], ['id' => $course]), $as($owner)->get(Deps::class)));
	$check('feed: the Course\'s Activity tab, none of core\'s words and no Thread', $p['status'] === 200 && $strays($p['text']) === []
		&& $holds($p['text'], ['Thread', 'Threads', 'thread']) === [], $p['thrown'] . implode(' ', $strays($p['text'])));

	// ============================================================= mail
	if (!$boot->get(Mailer::class)->isSetUp())
		{
		$check('mail: mail is set up on this site (the mail check needs it)', false, 'transport is none');
		}
	else
		{
		$jobs['notify']->runAccount($a);
		$pdo->prepare("UPDATE notifications SET mail_due_at = NOW() - INTERVAL 1 MINUTE WHERE account_id = ? AND user_id = ? AND mail_state = 'waiting'")
			->execute([$a, $cara]);
		$jobs['notify.mail']->person(($boot->get('notify.accountFor'))($a), $cara);

		$s = $pdo->prepare("SELECT subject, body_text, body_html FROM mail_queue WHERE account_id = ? AND to_address = ? AND kind = 'notify.now' ORDER BY id");
		$s->execute([$a, 'cara@ba.example']);
		$mails  = $s->fetchAll(\PDO::FETCH_ASSOC);
		$mailOf = null;

		foreach ($mails as $m)
			{
			if (str_contains((string) $m['subject'], 'Quadratics'))
				{
				$mailOf = $m;
				}
			}

		$check('mail: the right-away mail for the Course\'s item was built', $mailOf !== null, json_encode(array_column($mails, 'subject')));

		if ($mailOf !== null)
			{
			$text = $read(htmlspecialchars($mailOf['subject'] . ' | ' . $mailOf['body_text'])) . ' | ' . $read((string) $mailOf['body_html']);
			$check('mail: ... its subject, text and HTML hold none of core\'s words', $strays($text) === [], implode(' ', $strays($text)));
			$check('mail: ... and never the account\'s Thread or Crew mate', $holds($text, ['Thread', 'Threads', 'Crew mate', 'Crew mates']) === []);
			}

		foreach ($mails as $m)
			{
			if (str_contains((string) $m['subject'], 'Seawall'))
				{
				$text = $read(htmlspecialchars($m['subject'] . ' | ' . $m['body_text'])) . ' | ' . $read((string) $m['body_html']);
				$check('mail: the plain project\'s mail too', $strays($text) === [], implode(' ', $strays($text)));
				}
			}
		}

	// =========================================================== search
	$boot->get(SearchSweep::class)->buildNow($a);

	$p = $draw(static fn () => search_page($req('GET', '/search', ['q' => 'Homework']), $as($owner)->get(Deps::class)));
	$check('search: a search finding the Course\'s discussion draws', $p['status'] === 200 && str_contains($p['text'], 'Homework help'),
		$p['thrown'] . substr($p['text'], 0, 600));
	$check('search: ... with none of core\'s words', $strays($p['text']) === [], implode(' ', $strays($p['text'])));
	$check('search: ... the result is a Forum (its own project\'s word)', $holds($p['text'], ['Forum']) !== [], substr($p['text'], 0, 1200));

	$p = $draw(static fn () => search_page($req('GET', '/search', ['q' => 'Tide']), $as($owner)->get(Deps::class)));
	$check('search: one finding the plain project\'s discussion: none of core\'s words, a Thread', $p['status'] === 200
		&& str_contains($p['text'], 'Tide tables') && $strays($p['text']) === [] && $holds($p['text'], ['Thread']) !== [],
		$p['thrown'] . implode(' ', $strays($p['text'])) . ' ' . substr($p['text'], 0, 600));
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		$clear($pdo);

		foreach ($accountIds as $id)
			{
			bfm_selftest_purge($pdo, $id);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	@unlink($basePath . '/storage/cache/modules/zqwp.json');
	$rmTree($basePath . '/storage/cache/sheets/zqwp');
	$rmTree($tmp);
	}

echo 'BA ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
