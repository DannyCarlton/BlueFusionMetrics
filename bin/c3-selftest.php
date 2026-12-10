<?php
declare(strict_types=1);

/**
 * C3 self-test (C3-BUILDPLAN.md section 11): comments and discussions
 * against the real database, in throwaway accounts removed at the end.
 *
 *   K  keys: the database itself refuses a comment in two link tables, in
 *      the wrong kind's, or twice; every comment has exactly one link row;
 *      project_id agrees with its thing, before and after moves
 *   1  Solo with a helper: comments in a project the helper cannot see
 *      answer not found (thread, show, locate, counts); the helper's
 *      mention of you works; yours of the helper outside her project is
 *      refused; "@login" becomes the stored form
 *   2  Homeschool: Anna (Restricted) comments but cannot start a
 *      discussion; Pat acting for Anna: author Anna, "Pat, for Anna", Anna
 *      may change it, the log says so, no seen row; closing a Lesson stops
 *      new comments, Anna's old one stays changeable; "edited by"
 *   3  Team with a client: the client sees no other project's discussion or
 *      comment through any call; moving a discussion lists the client as
 *      gaining sight and refuses a stale review; a Contributor cannot
 *      delete her own discussion once a teammate replied
 *   R  rules: lengths, closed, archived, completed items, the opening post,
 *      versions and removing one, the bin keeps the mark in place,
 *      binning an item hides its comments, "N new" from the join date and
 *      never one's own, seen at most once a minute, hostile mention text,
 *      one log row per change, explain() agrees with can()
 *   M  Part 3: mentions drawn with the current name, plain text once the
 *      person lost sight, the reader's own marked; the @ list (who is on
 *      it, names and numbers only, not found where unseen, "Start
 *      discussions" for a new one); who may remove a version
 *   P  purge: an item, a discussion and a project removed for good take
 *      their comments first; the cleanup job by the bin's day count; Copy
 *      project copies no comments
 *
 *   php bin\c3-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c3-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Comments\CommentRefused;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Comments\CommentStore;
use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Comments\MentionStore;
use Bfm\Core\Comments\SeenStore;
use Bfm\Core\Comments\VersionStore;
use Bfm\Core\Container;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Discussions\DiscussionStore;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Items\AssigneeStore;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Projects\ProjectStatusStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Projects\ProjectVisitStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsStore;
use Bfm\Core\Text\Markdown;

$ok   = 0;
$fail = [];

$check = static function (string $label, bool $pass, string $detail = '') use (&$ok, &$fail): void
	{
	if ($pass)
		{
		$ok++;
		return;
		}
	$fail[] = $label . ($detail !== '' ? '  [' . $detail . ']' : '');
	};

/** True when $fn throws $class (and, for CommentRefused, names $field when given). */
$throws = static function (callable $fn, string $class, ?string $field = null): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		if (!$e instanceof $class)
			{
			return false;
			}

		return $field === null || ($e instanceof CommentRefused && isset($e->fields[$field]));
		}

	return false;
	};

/** The message $fn is refused with, or '' when it is not refused. */
$refusal = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (CommentRefused $e)
		{
		return $e->getMessage();
		}

	return '';
	};

$container = new Container();
((require $basePath . '/core/services.php')(bfm_config()))($container);
$pdo = $container->get(\PDO::class);

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c3-selftest-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0775, true);

$accountIds = [];

try
	{
	// =======================================================================
	// Accounts, services
	// =======================================================================
	$mkAccount = static function (string $name) use ($pdo, &$accountIds): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$id           = (int) $pdo->lastInsertId();
		$accountIds[] = $id;

		return $id;
		};

	$accountId = $mkAccount('c3-selftest');
	$otherId   = $mkAccount('c3-selftest other');
	$keys      = bfm_selftest_seed($pdo, $accountId);
	bfm_selftest_seed($pdo, $otherId);

	$tenant = new TenantContext();
	$tenant->bind($accountId);

	$logger   = new Logger($tmp);
	$registry = PermissionRegistry::core();
	$tool     = new ToolAccess('c3-selftest');
	$toolLog  = new ActivityLog($pdo, $tenant, null);
	$settings = new Settings(new SettingsStore($pdo, $tenant), $logger);
	$q        = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$mkEngine = static fn (): PermissionEngine => new PermissionEngine(
		$registry, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant),
		new ProjectStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $logger,
	);

	$mkProjects = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx): ProjectService => new ProjectService(
		$g, new ProjectStore($pdo, $tenant), new ProjectStatusStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
		new ItemStore($pdo, $tenant), new ProjectVisitStore($pdo, $tenant), new MembershipStore($pdo, $tenant), new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $e, new ProjectPurger($pdo), $settings, $log, new Transaction($pdo), $ctx,
		new AssigneeStore($pdo, $tenant),
	);

	$mkItems = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx): ItemService => new ItemService(
		$g, new ItemStore($pdo, $tenant), new AssigneeStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $e, new ItemPurger($pdo), $settings, $log, new Transaction($pdo), $ctx,
		new UserLinkStore($pdo, $tenant),
	);

	/** CommentService and DiscussionService for one guard, pointing at each other through CommentKinds. */
	$mkComments = static function (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ItemService $it) use ($pdo, $tenant, $settings): array
		{
		$dstore = new DiscussionStore($pdo, $tenant);
		$holder = new \stdClass();
		$kinds  = CommentKinds::core(
			static fn (int $id): CommentThing => $it->commentThing($id),
			static fn (int $id): CommentThing => $holder->d->commentThing($id),
			static function (int $id) use ($dstore): void
				{
				$dstore->touch($id);
				},
			);

		$c = new CommentService(
			$g, $kinds, new CommentStore($pdo, $tenant), new MentionStore($pdo, $tenant), new VersionStore($pdo, $tenant),
			new SeenStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $e,
			$settings, $log, new Transaction($pdo),
		);
		$d = new DiscussionService(
			$g, $dstore, $c, new CommentStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $e,
			new CommentPurger($pdo), $settings, $log, new Transaction($pdo),
		);
		$holder->d = $d;

		return [$c, $d];
		};

	$toolEngine = $mkEngine();
	$roles      = new RoleService($tool, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new UserLinkStore($pdo, $tenant), $toolEngine, $registry, $toolLog, new Transaction($pdo), null);
	$tProjects  = $mkProjects($tool, $toolLog, $toolEngine, null);
	$tItems     = $mkItems($tool, $toolLog, $toolEngine, null);
	$tMembers   = new MembershipService(
		$tool, new MembershipStore($pdo, $tenant), new ProjectStore($pdo, $tenant), new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $toolEngine, $toolLog, new Transaction($pdo), null,
	);
	$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));
	$links    = new UserLinkStore($pdo, $tenant);

	/** A logged-in person (acting for $for when given) with the web services, checked against them. */
	$as = static function (int $uid, ?int $for = null) use ($pdo, $tenant, $sessions, $mkEngine, $mkProjects, $mkItems, $mkComments): array
		{
		$new = $sessions->create($uid, 'browser', 'password', '192.0.2.1', 'c3-selftest');
		[$rec] = $sessions->find($new->token);

		if ($for !== null)
			{
			$sessions->setActingFor($rec->id, $uid, $for);
			}

		[$rec, $user] = $sessions->find($new->token);
		$ctx = new SessionContext();
		$ctx->bind($rec, $user);
		$eng   = $mkEngine();
		$perm  = new Permissions($eng, $ctx);
		$log   = new ActivityLog($pdo, $tenant, $ctx);
		$items = $mkItems($perm, $log, $eng, $ctx);
		[$comments, $discussions] = $mkComments($perm, $log, $eng, $items);

		return [
			'perm'        => $perm,
			'engine'      => $eng,
			'items'       => $items,
			'projects'    => $mkProjects($perm, $log, $eng, $ctx),
			'comments'    => $comments,
			'discussions' => $discussions,
			];
		};

	$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();
	$logged  = static fn (int $after): array => array_column((new ActivityLog($pdo, $tenant, null))->since($after), 'action');
	$logRows = static fn (int $after): array => (new ActivityLog($pdo, $tenant, null))->since($after);
	$role    = static fn (string $key): int => $keys[$key];

	/** @param list<string> $siteRoles */
	$mkUser = static function (string $login, array $siteRoles, string $limitKey, ?string $name = null) use ($pdo, $accountId, $keys, $roles): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
			->execute(['a' => $accountId, 'l' => $login, 'd' => $name ?? ucfirst((string) strtok($login, '@')), 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys[$limitKey]]);
		$id = (int) $pdo->lastInsertId();

		foreach ($siteRoles as $k)
			{
			$roles->giveSiteRole($id, $keys[$k]);
			}

		return $id;
		};

	$course = [
		['name' => 'Unit', 'plural' => 'Units'],
		['name' => 'Lesson', 'plural' => 'Lessons'],
		['name' => 'Assignment', 'plural' => 'Assignments'],
		];
	$lists = [['name' => 'List', 'plural' => 'Lists'], ['name' => 'Task', 'plural' => 'Tasks']];

	// =======================================================================
	// K  Keys: the database refuses what the service must never write
	// =======================================================================
	$pa    = $mkUser('pa@st.local', ['admin'], 'full', 'Pa');
	$kProj = $tProjects->create(['name' => 'Keys', 'levels' => $lists], null, $pa);
	$kItem = $tItems->create($kProj, null, ['title' => 'Key item'])[0];

	$store = new CommentStore($pdo, $tenant);
	$cid   = $store->insert('item', $kProj, 'Raw', $pa, null);
	$store->link('item_comments', 'item_id', $cid, 'item', $kItem);

	$dstoreK = new DiscussionStore($pdo, $tenant);
	$kDisc   = $dstoreK->create($kProj, 'Raw discussion');

	$check('keys: a comment in the wrong kind\'s link table is refused (CHECK)', $throws(fn () => $q(
		'INSERT INTO discussion_comments (account_id, comment_id, kind, discussion_id) VALUES (:a, :c, \'item\', :d)',
		['a' => $accountId, 'c' => $cid, 'd' => $kDisc]), \PDOException::class));
	$check('keys: claiming another kind for it is refused (two-column key)', $throws(fn () => $q(
		'INSERT INTO discussion_comments (account_id, comment_id, kind, discussion_id) VALUES (:a, :c, \'discussion\', :d)',
		['a' => $accountId, 'c' => $cid, 'd' => $kDisc]), \PDOException::class));
	$check('keys: a second link row for one comment is refused', $throws(fn () => $q(
		'INSERT INTO item_comments (account_id, comment_id, kind, item_id) VALUES (:a, :c, \'item\', :i)',
		['a' => $accountId, 'c' => $cid, 'i' => $kItem]), \PDOException::class));
	$check('keys: an item with comments cannot be deleted under them', $throws(fn () => $q(
		'DELETE FROM items WHERE id = :i', ['i' => $kItem]), \PDOException::class));
	$check('keys: a person with comments cannot be deleted', $throws(fn () => $q(
		'DELETE FROM users WHERE id = :u', ['u' => $pa]), \PDOException::class));
	$check('keys: a project holding comments cannot be deleted', $throws(fn () => $q(
		'DELETE FROM projects WHERE id = :p', ['p' => $kProj]), \PDOException::class));
	$q('DELETE FROM comments WHERE id = :c', ['c' => $cid]);
	$check('keys: deleting a comment takes its link row', (int) $one('SELECT COUNT(*) FROM item_comments WHERE comment_id = :c', ['c' => $cid]) === 0);
	$q('DELETE FROM discussions WHERE id = :d', ['d' => $kDisc]);

	// =======================================================================
	// 1  Solo with a helper
	// =======================================================================
	$toolEngine->forget();
	$helen  = $mkUser('helen@st.local', ['basic'], 'full', 'Helen');
	$book   = $tProjects->create(['name' => 'Book', 'levels' => $lists], null, $pa);
	$draft  = $tProjects->create(['name' => 'Draft', 'levels' => $lists], $book);
	$cover  = $tProjects->create(['name' => 'Cover', 'levels' => $lists], $book);
	$tMembers->add($draft, $helen, $role('contributor'));

	$bookIt  = $tItems->create($book, null, ['title' => 'Outline'])[0];
	$draftIt = $tItems->create($draft, null, ['title' => 'Chapter 1'])[0];
	$coverIt = $tItems->create($cover, null, ['title' => 'Front'])[0];

	$PA = $as($pa);
	$H  = $as($helen);

	$paOnBook = $PA['comments']->add('item', $bookIt, 'Private note on the outline.');
	$check('solo: the owner comments on his item', $paOnBook > 0);

	$check('solo: the helper\'s thread on a project she cannot see answers not found', $throws(fn () => $H['comments']->thread('item', $bookIt), NotFound::class));
	$check('solo: and on a sibling project', $throws(fn () => $H['comments']->thread('item', $coverIt), NotFound::class));
	$check('solo: a comment there answers not found (show)', $throws(fn () => $H['comments']->show($paOnBook), NotFound::class));
	$check('solo: and locate (the redirect)', $throws(fn () => $H['comments']->locate($paOnBook), NotFound::class));
	$check('solo: and changing it', $throws(fn () => $H['comments']->update($paOnBook, 'x'), NotFound::class));
	$check('solo: adding there answers not found', $throws(fn () => $H['comments']->add('item', $bookIt, 'x'), NotFound::class));
	$check('solo: an unknown kind answers not found', $throws(fn () => $H['comments']->thread('nothing', $draftIt), NotFound::class));
	$counts = $H['comments']->counts('item', [$bookIt, $draftIt, $coverIt]);
	$check('solo: counts leave out what she cannot see', array_keys($counts) === [$draftIt], json_encode($counts));

	$hMention = $H['comments']->add('item', $draftIt, "Done. @pa@st.local can you look?");
	$row      = $store->find($hMention);
	$check('solo: "@login" becomes the stored mention', str_contains($row['body'], "@[Pa](u:{$pa})"), $row['body']);
	$check('solo: the mention is stored by person number', (new MentionStore($pdo, $tenant))->forComment($hMention) === [$pa]);
	$check('solo: an unknown login is left as plain text', str_contains($store->find($H['comments']->add('item', $draftIt, 'ask @nobody@st.local'))['body'], '@nobody@st.local'));

	$why = $refusal(fn () => $PA['comments']->add('item', $bookIt, "@[Helen](u:{$helen}) see this"));
	$check('solo: mentioning the helper where she cannot see is refused', str_contains($why, "Helen can't see this item"), $why);
	$check('solo: nothing was saved by the refused comment', (int) $one('SELECT COUNT(*) FROM item_comments WHERE item_id = :i', ['i' => $bookIt]) === 1);
	$check('solo: but in her project it works', $PA['comments']->add('item', $draftIt, "@[Helen](u:{$helen}) thanks") > 0);

	// =======================================================================
	// 2  Homeschool
	// =======================================================================
	$toolEngine->forget();
	$par  = $mkUser('par@st.local', ['admin'], 'full', 'Parent');
	$pat  = $mkUser('pat@st.local', ['admin'], 'full', 'Pat');
	$anna = $mkUser('anna@st.local', ['basic'], 'restricted', 'Anna');
	$ben  = $mkUser('ben@st.local', ['basic'], 'restricted', 'Ben');
	$links->add($pat, $anna, null);

	$year   = $tProjects->create(['name' => 'Year', 'levels' => $course], null, $par);
	$tMembers->add($year, $pat, $role('lead'));
	$tMembers->add($year, $anna, $role('contributor'));
	$tMembers->add($year, $ben, $role('contributor'));
	$unit   = $tItems->create($year, null, ['title' => 'Unit 1'])[0];
	$lesson = $tItems->create($year, $unit, ['title' => 'Lesson 3'])[0];

	$A  = $as($anna);
	$PR = $as($par);

	$check('home: the Restricted Limit stops "Start discussions" (P-2 B)', !$A['engine']->allows($anna, 'discussion.start', $year)
		&& $A['engine']->allows($anna, 'comment.own', $year));
	$check('home: Anna may comment, not start', $A['discussions']->abilities($year) === ['view' => true, 'start' => false, 'workable' => true],
		json_encode($A['discussions']->abilities($year)));
	$check('home: Anna starting one is 403', $throws(fn () => $A['discussions']->start($year, 'Help', 'Can we go?'), Forbidden::class));
	$annaOwn = $A['comments']->add('item', $lesson, 'I finished page 4.');
	$check('home: Anna comments on the Lesson', $annaOwn > 0);

	// Pat acting for Anna (Q11 B).
	$PfA    = $as($pat, $anna);
	$before = $lastLog();
	$forA   = $PfA['comments']->add('item', $lesson, 'Anna says: page 5 too.');
	$r      = $store->find($forA);
	$check('home: acting for Anna: the author is Anna, Pat wrote it', $r['authorId'] === $anna && $r['writtenBy'] === $pat);
	$shown = $A['comments']->show($forA);
	$check('home: shown "Pat, for Anna"', $shown['authorName'] === 'Anna' && $shown['writtenByName'] === 'Pat');
	$rows = $logRows($before);
	$check('home: the log says Pat, for Anna (one row)', count($rows) === 1 && $rows[0]['action'] === 'comment.added' && $rows[0]['actor'] === $pat && $rows[0]['for'] === $anna);
	$check('home: Anna may change it as her own', $A['comments']->update($forA, 'Anna says: pages 5 and 6.'));
	$r = $store->find($forA);
	$check('home: changed by Anna: written by stays Pat, edited by Anna', $r['writtenBy'] === $pat && $r['editedBy'] === $anna);
	$check('home: acting for Anna writes no seen row', $PfA['comments']->markSeen('item', $lesson) === false
		&& (int) $one('SELECT COUNT(*) FROM item_seen WHERE item_id = :i', ['i' => $lesson]) === 0);
	$check('home: Ben cannot change Anna\'s comment (403)', $throws(fn () => $as($ben)['comments']->update($annaOwn, 'x'), Forbidden::class));

	// "Change any comment" (Q7 A).
	$check('home: the parent changes Anna\'s comment', $PR['comments']->update($annaOwn, 'I finished page 4 (checked).'));
	$shown = $PR['comments']->show($annaOwn);
	$check('home: marked edited by the parent', $shown['editedByName'] === 'Parent' && $shown['versions'] === 1);

	// Closing (Q9 B).
	$check('home: Anna cannot close the Lesson\'s comments (403)', $throws(fn () => $A['comments']->close('item', $lesson), Forbidden::class));
	$before = $lastLog();
	$PR['comments']->close('item', $lesson);
	$check('home: closing is logged once', $logged($before) === ['comments.closed']);
	$check('home: closed: Anna\'s form goes', $as($anna)['comments']->abilities('item', $lesson)['add'] === false
		&& $as($anna)['comments']->abilities('item', $lesson)['reason'] === 'Comments are closed.');
	$check('home: closed: a new comment is refused', str_contains($refusal(fn () => $as($anna)['comments']->add('item', $lesson, 'one more')), 'closed'));
	$check('home: closed: Anna\'s old comment stays changeable', $as($anna)['comments']->update($annaOwn, 'Page 4 done.'));
	$check('home: closing twice is refused', $refusal(fn () => $as($par)['comments']->close('item', $lesson)) === 'Comments are already closed.');
	$as($par)['comments']->reopen('item', $lesson);
	$check('home: reopened: Anna may comment again', $as($anna)['comments']->add('item', $lesson, 'Thanks!') > 0);

	// A discussion the teacher starts; the child replies.
	$trip  = $PR['discussions']->start($year, 'Field trip Friday?', 'Bring a lunch.');
	$check('home: the parent starts a discussion', $trip > 0);
	$reply = $as($anna)['comments']->add('discussion', $trip, 'Can Ben come?');
	$check('home: Anna replies', $reply > 0);
	$check('home: Anna cannot delete the discussion (403)', $throws(fn () => $as($anna)['discussions']->delete($trip), Forbidden::class));

	// =======================================================================
	// 3  Team with a client
	// =======================================================================
	$toolEngine->forget();
	$s1 = $mkUser('s1@st.local', ['member'], 'full', 'Sam');
	$s2 = $mkUser('s2@st.local', ['member'], 'full', 'Sue');
	$cl = $mkUser('cl@st.local', ['basic'], 'full', 'Client');
	$pA = $tProjects->create(['name' => 'Client site', 'levels' => $lists], null, $s1);
	$pB = $tProjects->create(['name' => 'Internal', 'levels' => $lists], null, $s1);
	$tMembers->add($pA, $s2, $role('contributor'));
	$tMembers->add($pB, $s2, $role('contributor'));
	$tMembers->add($pA, $cl, $role('commenter'));

	$aItem = $tItems->create($pA, null, ['title' => 'Homepage'])[0];
	$bItem = $tItems->create($pB, null, ['title' => 'Margins'])[0];

	$S1 = $as($s1);
	$C  = $as($cl);
	$bDisc = $S1['discussions']->start($pB, 'Pricing', 'Our margins on this client.');
	$bCom  = $S1['comments']->add('item', $bItem, 'Do not show the client.');
	$aDisc = $S1['discussions']->start($pA, 'Launch', 'Launch on Monday.');

	$check('team: the client sees pA\'s discussions', array_column($C['discussions']->list($pA), 'id') === [$aDisc]);
	$check('team: pB\'s list answers not found', $throws(fn () => $C['discussions']->list($pB), NotFound::class));
	$check('team: pB\'s discussion page answers not found', $throws(fn () => $C['discussions']->show($bDisc), NotFound::class));
	$check('team: its thread answers not found', $throws(fn () => $C['comments']->thread('discussion', $bDisc), NotFound::class));
	$check('team: "show earlier" too', $throws(fn () => $C['comments']->thread('item', $bItem, 999999), NotFound::class));
	$check('team: the redirect too', $throws(fn () => $C['comments']->locate($bCom), NotFound::class));
	$check('team: counts too', $C['comments']->counts('item', [$aItem, $bItem]) === [$aItem => ['total' => 0, 'new' => 0]]
		&& $C['comments']->counts('discussion', [$aDisc, $bDisc]) === [$aDisc => ['total' => 0, 'new' => 0]]);
	$check('team: versions too', $throws(fn () => $C['comments']->versions($bCom), NotFound::class));
	$check('team: a commenter cannot start a discussion (403)', $throws(fn () => $C['discussions']->start($pA, 'Q', 'Hi'), Forbidden::class));
	$why = $refusal(fn () => $S1['comments']->add('item', $bItem, "@[Client](u:{$cl}) fyi"));
	$check('team: mentioning the client in pB is refused', str_contains($why, "Client can't see this item"), $why);

	// Moving a discussion (section 4).
	$S1 = $as($s1);
	$review = $S1['discussions']->moveReview($bDisc, $pA);
	$check('team: the move review shows the client gaining sight', $review['gains'] === ['Client'] && $review['losses'] === [], json_encode($review));
	$check('team: a Contributor cannot move it (needs Change any comment in both)', $throws(fn () => $as($s2)['discussions']->moveReview($bDisc, $pA), Forbidden::class));
	$check('team: a stale review is refused', str_contains($refusal(fn () => $as($s1)['discussions']->move($bDisc, $pA, 'stale')), 'changed since the review'));
	$S1['comments']->add('discussion', $bDisc, 'And one reply.');
	$before = $lastLog();
	$as($s1)['discussions']->move($bDisc, $pA, $as($s1)['discussions']->moveReview($bDisc, $pA)['fingerprint']);
	$check('team: moved, logged once', $logged($before) === ['discussion.moved']);
	$check('team: its comments followed it', (int) $one(
		'SELECT COUNT(*) FROM comments c JOIN discussion_comments l ON l.comment_id = c.id WHERE l.discussion_id = :d AND c.project_id <> :p',
		['d' => $bDisc, 'p' => $pA]) === 0
		&& (int) $one('SELECT COUNT(*) FROM discussion_comments WHERE discussion_id = :d', ['d' => $bDisc]) === 2);
	$check('team: the client now sees it', $as($cl)['discussions']->show($bDisc)['title'] === 'Pricing');

	// Moving an item carries its comments (C2 move).
	$S1     = $as($s1);
	$itRev  = $S1['items']->moveReview($bItem, $pA, null);
	$S1['items']->move($bItem, $pA, null, $itRev['fingerprint']);
	$check('team: an item moved takes its comments', (int) $one('SELECT project_id FROM comments WHERE id = :c', ['c' => $bCom]) === $pA);

	// "Own" stops at other people's words.
	$S2    = $as($s2);
	$sDisc = $S2['discussions']->start($pA, 'Sue\'s idea', 'What if we used blue?');
	$as($s1)['comments']->add('discussion', $sDisc, 'Maybe.');
	$why = $refusal(fn () => $as($s2)['discussions']->delete($sDisc));
	$check('team: a Contributor cannot delete her discussion once a teammate replied', $why === '1 comment by others; ask someone who can change any comment.', $why);
	$check('team: she may still change its title', $as($s2)['discussions']->update($sDisc, 'Sue\'s colour idea', null));
	$own2 = $as($s2)['discussions']->start($pA, 'Typo', 'Ignore this.');
	$as($s2)['discussions']->delete($own2);
	$check('team: with no replies she may delete her own', $as($s2)['discussions']->binList($pA) !== [] && $throws(fn () => $as($s2)['discussions']->show($own2), NotFound::class));
	$as($s2)['discussions']->restore($own2);
	$check('team: and restore it', $as($s2)['discussions']->show($own2)['title'] === 'Typo');

	// =======================================================================
	// R  Rules
	// =======================================================================
	$S1 = $as($s1);
	$check('rules: empty text is refused', $throws(fn () => $S1['comments']->add('item', $aItem, "  \n "), CommentRefused::class, 'body'));
	$check('rules: 20,000 characters are allowed', $S1['comments']->add('item', $aItem, str_repeat('a', 20000)) > 0);
	$check('rules: 20,001 are refused', $throws(fn () => $as($s1)['comments']->add('item', $aItem, str_repeat('a', 20001)), CommentRefused::class, 'body'));
	$check('rules: bytes that are not UTF-8 are refused', $throws(fn () => $as($s1)['comments']->add('item', $aItem, "bad \xC3\x28"), CommentRefused::class, 'body'));

	$done = $tItems->create($pA, null, ['title' => 'Finished'])[0];
	$tItems->complete($done);
	$check('rules: comments on a completed item are allowed (Q10 A)', $as($s1)['comments']->add('item', $done, 'Done, but #3 was wrong.') > 0);

	// Hostile mention text.
	$S1   = $as($s1);
	$h1   = $S1['comments']->add('item', $aItem, 'Hi @[Evil](u:abc) and @[x]](u:1)');
	$check('rules: a forged mention number is plain text, no mention row', (new MentionStore($pdo, $tenant))->forComment($h1) === []);
	$check('rules: a mention of nobody here is refused', $throws(fn () => $as($s1)['comments']->add('item', $aItem, '@[Ghost](u:999999999)'), CommentRefused::class, 'body'));
	$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
		->execute(['a' => $otherId, 'l' => 'stranger@st.local', 'd' => 'Stranger', 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => (int) $one("SELECT id FROM roles WHERE account_id = :a AND role_key = 'full'", ['a' => $otherId])]);
	$stranger = (int) $pdo->lastInsertId();
	$check('rules: a person from another account cannot be mentioned', $throws(fn () => $as($s1)['comments']->add('item', $aItem, "@[Stranger](u:{$stranger})"), CommentRefused::class, 'body'));
	$q('UPDATE users SET display_name = :n WHERE id = :u', ['n' => 'Sue ]evil[', 'u' => $s2]);
	$m2 = $as($s1)['comments']->add('item', $aItem, "@[Whoever](u:{$s2}) hello");
	$check('rules: the stored name is the person\'s own, brackets made harmless', str_contains($store->find($m2)['body'], "@[Sue )evil(](u:{$s2})"), $store->find($m2)['body']);
	$q('UPDATE users SET display_name = :n WHERE id = :u', ['n' => 'Susan', 'u' => $s2]);
	$as($s1)['comments']->update($m2, $store->find($m2)['body'] . ' again');
	$check('rules: a renamed person\'s mention takes the new name on the next save; same number', str_contains($store->find($m2)['body'], "@[Susan](u:{$s2})")
		&& (new MentionStore($pdo, $tenant))->forComment($m2) === [$s2]);
	$tMembers->remove($pA, $s2);
	$toolEngine->forget();
	$check('rules: a mention already there stays when that person loses sight', $as($s1)['comments']->update($m2, $store->find($m2)['body'] . '!'));
	$check('rules: but a new one of them is refused', $throws(fn () => $as($s1)['comments']->add('item', $aItem, "@[S](u:{$s2})"), CommentRefused::class, 'body'));
	$tMembers->add($pA, $s2, $role('contributor'));

	// The opening post.
	$S1   = $as($s1);
	$post = $S1['discussions']->show($aDisc)['post'];
	$check('rules: the opening post is shown as the post, not in the thread', $post['opening'] === true
		&& !in_array($post['id'], array_column($S1['comments']->thread('discussion', $aDisc)['comments'], 'id'), true));
	$check('rules: the opening post cannot be deleted alone', str_contains($refusal(fn () => $as($s1)['comments']->delete($post['id'])), 'Delete the discussion instead'));
	$check('rules: the opening post is not counted', $as($s1)['comments']->counts('discussion', [$aDisc])[$aDisc]['total'] === 0);

	// Versions (P-1 B) and removing one (P-4 A).
	$v   = $as($s2)['comments']->add('item', $aItem, 'Call me at 555-0100.');
	$as($s2)['comments']->update($v, 'Call me.');
	$as($s2)['comments']->update($v, 'Call me please.');
	$vs = $as($cl)['comments']->versions($v);
	$check('rules: earlier versions kept, readable by anyone who sees the comment', count($vs) === 3 && $vs[0]['body'] === 'Call me at 555-0100.' && $vs[2]['current'] === true);
	$check('rules: a Contributor cannot remove a version (403)', $throws(fn () => $as($s2)['comments']->removeVersion((int) $vs[0]['id']), Forbidden::class));
	$before = $lastLog();
	$as($s1)['comments']->removeVersion((int) $vs[0]['id']);
	$rows = $logRows($before);
	$check('rules: removed at once, logged without the text', count($as($cl)['comments']->versions($v)) === 2 && count($rows) === 1
		// The removed text's own words, not "555": the line also holds the item's id, which once ran 555xx (2026-11-09).
		&& $rows[0]['action'] === 'comment.version_removed' && !str_contains(json_encode($rows[0]['details']), '555-0100')
		&& !str_contains(json_encode($rows[0]['details']), 'Call me'),
		// M1 Part 16 26b (2026-11-09): say which part failed.
		'versions ' . count($as($cl)['comments']->versions($v)) . '; rows ' . json_encode($rows, JSON_UNESCAPED_SLASHES));

	// The bin keeps the mark in place (Q8 B).
	$t1 = $as($s1)['comments']->add('item', $done, 'First');
	$t2 = $as($s2)['comments']->add('item', $done, 'Second');
	$t3 = $as($s1)['comments']->add('item', $done, 'Third');
	$as($s2)['comments']->delete($t2);
	$th  = $as($s1)['comments']->thread('item', $done)['comments'];
	$ids = array_column($th, 'id');
	$mid = $th[array_search($t2, $ids, true)];
	$check('rules: a deleted comment keeps its place, without its text', array_slice($ids, -3) === [$t1, $t2, $t3] && $mid['deleted'] && $mid['body'] === null && $mid['deletedByName'] === 'Susan');
	$check('rules: counts leave the deleted one out', $as($s1)['comments']->counts('item', [$done])[$done]['total'] === 3);
	$check('rules: the project bin lists it for its author', in_array($t2, array_column($as($s2)['comments']->binList($pA), 'id'), true));
	$as($s2)['comments']->restore($t2);
	$th = $as($s1)['comments']->thread('item', $done)['comments'];
	$check('rules: restored, its text is back in the same place', $th[array_search($t2, array_column($th, 'id'), true)]['body'] === 'Second');

	// Binning an item hides its comments; restoring brings them back.
	$as($s1)['items']->delete($done);
	$check('rules: an item in the bin hides its comments', $throws(fn () => $as($s1)['comments']->thread('item', $done), NotFound::class)
		&& $throws(fn () => $as($s1)['comments']->show($t1), NotFound::class));
	$as($s1)['items']->restore($done);
	$check('rules: restoring the item brings them back', count($as($s1)['comments']->thread('item', $done)['comments']) === 4);

	// "Show earlier" (Q5 A).
	$many = $tItems->create($pA, null, ['title' => 'Busy'])[0];
	$S1   = $as($s1);
	for ($n = 1; $n <= 53; $n++)
		{
		$S1['comments']->add('item', $many, "Comment {$n}");
		}
	$page = $S1['comments']->thread('item', $many);
	$check('rules: the latest 50, oldest first, "3 earlier"', count($page['comments']) === 50 && $page['earlier'] === 3
		&& $page['comments'][0]['body'] === 'Comment 4' && $page['comments'][49]['body'] === 'Comment 53');
	$prev = $S1['comments']->thread('item', $many, $page['comments'][0]['id']);
	$check('rules: show earlier gives the first 3', array_column($prev['comments'], 'body') === ['Comment 1', 'Comment 2', 'Comment 3'] && $prev['earlier'] === 0);

	// "N new" (Q13 B).
	$toolEngine->forget();
	$late = $mkUser('late@st.local', ['basic'], 'full', 'Late');
	$news = $tItems->create($pA, null, ['title' => 'News'])[0];
	$early = $as($s1)['comments']->add('item', $news, 'Before you joined');
	$q('UPDATE comments SET created_at = NOW() - INTERVAL 2 DAY WHERE id = :c', ['c' => $early]);
	$tMembers->add($pA, $late, $role('commenter'));
	$q('UPDATE project_users SET created_at = NOW() - INTERVAL 1 DAY WHERE project_id = :p AND user_id = :u', ['p' => $pA, 'u' => $late]);
	$as($s1)['comments']->add('item', $news, 'After you joined');
	$check('rules: a never-opened thing counts from the join date', $as($late)['comments']->counts('item', [$news])[$news] === ['total' => 2, 'new' => 1],
		json_encode($as($late)['comments']->counts('item', [$news])));
	$L = $as($late);
	$check('rules: opening it writes a seen mark', $L['comments']->markSeen('item', $news) && (int) $one('SELECT COUNT(*) FROM item_seen WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]) === 1);
	$check('rules: then nothing is new', $as($late)['comments']->counts('item', [$news])[$news]['new'] === 0);
	$as($late)['comments']->add('item', $news, 'My own');
	$check('rules: one\'s own comments are never new', $as($late)['comments']->counts('item', [$news])[$news]['new'] === 0);
	$q('UPDATE item_seen SET seen_at = NOW() - INTERVAL 30 SECOND WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]);
	$at = (string) $one('SELECT seen_at FROM item_seen WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]);
	$as($late)['comments']->markSeen('item', $news);
	$check('rules: seen marks are written at most once a minute', (string) $one('SELECT seen_at FROM item_seen WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]) === $at);
	$q('UPDATE item_seen SET seen_at = NOW() - INTERVAL 2 MINUTE WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]);
	$at = (string) $one('SELECT seen_at FROM item_seen WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]);
	$as($late)['comments']->markSeen('item', $news);
	$check('rules: and refreshed after a minute', (string) $one('SELECT seen_at FROM item_seen WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]) > $at);
	$q('UPDATE comments c JOIN item_comments l ON l.comment_id = c.id SET c.created_at = NOW() - INTERVAL 1 HOUR'
		. ' WHERE l.item_id = :i AND c.created_at > NOW() - INTERVAL 1 HOUR', ['i' => $news]);
	$q('UPDATE item_seen SET seen_at = NOW() - INTERVAL 10 SECOND WHERE user_id = :u AND item_id = :i', ['u' => $late, 'i' => $news]);
	$as($s1)['comments']->add('item', $news, 'Brand new');
	$th = $as($late)['comments']->thread('item', $news)['comments'];
	$check('rules: the thread marks the new one', array_column(array_filter($th, static fn (array $c): bool => $c['isNew']), 'body') === ['Brand new']);

	// Archived (rule 9).
	$arch     = $tProjects->create(['name' => 'Old', 'levels' => $lists], null, $s1);
	$archIt   = $tItems->create($arch, null, ['title' => 'Old item'])[0];
	$archCom  = $as($s1)['comments']->add('item', $archIt, 'Before archiving');
	$archDisc = $as($s1)['discussions']->start($arch, 'Old talk', 'Hello');
	$tProjects->archive($arch);
	$toolEngine->forget();
	$S1 = $as($s1);
	$check('rules: archived: comments stay readable', count($S1['comments']->thread('item', $archIt)['comments']) === 1 && $S1['discussions']->show($archDisc)['title'] === 'Old talk');
	$check('rules: archived: new comments refused, saying why', str_contains($refusal(fn () => $as($s1)['comments']->add('item', $archIt, 'x')), 'archived'));
	$check('rules: archived: changes refused', str_contains($refusal(fn () => $as($s1)['comments']->update($archCom, 'x')), 'archived'));
	$check('rules: archived: no discussions started', $throws(fn () => $as($s1)['discussions']->start($arch, 'x', 'y'), CommentRefused::class));
	$check('rules: archived: abilities say why', $as($s1)['comments']->abilities('item', $archIt)['reason'] !== null && !$as($s1)['comments']->abilities('item', $archIt)['add']);

	// Every link row, every project_id.
	$check('integrity: every comment has exactly one link row', (int) $one(
		'SELECT COUNT(*) FROM comments c WHERE c.account_id = :a AND'
		. ' (SELECT COUNT(*) FROM item_comments WHERE comment_id = c.id) + (SELECT COUNT(*) FROM discussion_comments WHERE comment_id = c.id) <> 1',
		['a' => $accountId]) === 0);
	$check('integrity: every comment\'s project agrees with its thing', (int) $one(
		'SELECT COUNT(*) FROM comments c LEFT JOIN item_comments li ON li.comment_id = c.id LEFT JOIN items i ON i.id = li.item_id'
		. ' LEFT JOIN discussion_comments ld ON ld.comment_id = c.id LEFT JOIN discussions d ON d.id = ld.discussion_id'
		. ' WHERE c.account_id = :a AND c.project_id <> COALESCE(i.project_id, d.project_id)',
		['a' => $accountId]) === 0);

	// One log row per change.
	$S1 = $as($s1);
	$checks = [
		'comment.added'      => fn () => $S1['comments']->add('item', $aItem, 'Log me'),
		'comment.changed'    => fn () => $S1['comments']->update((int) $one('SELECT MAX(id) FROM comments WHERE account_id = :a', ['a' => $accountId]), 'Logged'),
		'comment.deleted'    => fn () => $S1['comments']->delete((int) $one('SELECT MAX(id) FROM comments WHERE account_id = :a', ['a' => $accountId])),
		'comment.restored'   => fn () => $S1['comments']->restore((int) $one('SELECT MAX(id) FROM comments WHERE account_id = :a', ['a' => $accountId])),
		'comments.closed'    => fn () => $S1['comments']->close('item', $aItem),
		'comments.reopened'  => fn () => $S1['comments']->reopen('item', $aItem),
		'discussion.started' => fn () => $S1['discussions']->start($pA, 'Logged talk', 'Body'),
		'discussion.changed' => fn () => $S1['discussions']->update($aDisc, 'Launch (moved)', null),
		'discussion.deleted' => fn () => $S1['discussions']->delete($aDisc),
		'discussion.restored' => fn () => $S1['discussions']->restore($aDisc),
		];
	$oneEach = true;
	$got     = [];

	foreach ($checks as $action => $fn)
		{
		$b = $lastLog();
		$fn();
		$got[$action] = $logged($b);
		$oneEach = $oneEach && $got[$action] === [$action];
		}

	$check('log: every change writes exactly one row of its own', $oneEach, json_encode($got));
	$check('log: looking writes nothing', (function () use ($S1, $aItem, $aDisc, $pA, $lastLog, $logged): bool
		{
		$b = $lastLog();
		$S1['comments']->thread('item', $aItem);
		$S1['comments']->counts('item', [$aItem]);
		$S1['comments']->markSeen('item', $aItem);
		$S1['discussions']->list($pA);
		$S1['discussions']->show($aDisc);
		return $logged($b) === [];
		})());

	// explain() and can() agree on the comment permissions.
	$e     = $mkEngine();
	$agree = true;

	foreach ([$pa, $helen, $par, $pat, $anna, $ben, $s1, $s2, $cl] as $u)
		{
		foreach ([$book, $draft, $year, $pA, $pB, $arch] as $p)
			{
			foreach (['comment.view', 'comment.own', 'comment.any', 'discussion.start'] as $perm)
				{
				$agree = $agree && ($e->decide($u, $perm, $p)['allowed'] === $e->allows($u, $perm, $p));
				}
			}
		}

	$check('engine: explain() and can() agree on the comment permissions', $agree);
	$check('engine: discussion.start: Lead and Contributor yes, Commenter no', $e->allows($s1, 'discussion.start', $pA) && $e->allows($s2, 'discussion.start', $pA) && !$e->allows($cl, 'discussion.start', $pA));

	// =======================================================================
	// M  Part 3: mentions shown, the @ list, removing versions
	// =======================================================================
	$lk = [
		5 => ['name' => 'New <b>', 'shown' => true, 'me' => false],
		6 => ['name' => 'Gone', 'shown' => false, 'me' => false],
		7 => ['name' => 'Me', 'shown' => true, 'me' => true],
		];
	$h = Markdown::toHtml('Hi @[Old](u:5), @[Was](u:6), @[Self](u:7), @[Nobody](u:8) and [a link](https://example.com).', $lk);
	$check('mentions: shown by the current name, escaped, highlighted', str_contains($h, '<span class="mention">@New &lt;b&gt;</span>') && !str_contains($h, '@Old'), $h);
	$check('mentions: someone who cannot see it is plain text', str_contains($h, '@Gone') && !str_contains($h, '">@Gone'), $h);
	$check('mentions: the reader\'s own is marked', str_contains($h, '<span class="mention mention-me">@Me</span>'), $h);
	$check('mentions: a number not in the lookup shows its stored name as text', str_contains($h, '@Nobody') && !str_contains($h, '">@Nobody'), $h);
	$check('mentions: links still work beside them', str_contains($h, '<a href="https://example.com" rel='), $h);
	$check('mentions: without a lookup the syntax stays plain text (item notes)', str_contains(Markdown::toHtml('@[Old](u:5)'), '@[Old](u:5)'));
	$hostile = Markdown::toHtml('@[<script>x</script>](u:9) @[a"b](u:5)', [5 => ['name' => '"><img>', 'shown' => true, 'me' => false]]);
	$check('mentions: hostile names are escaped', !str_contains($hostile, '<script>') && !str_contains($hostile, '<img>') && str_contains($hostile, '&lt;script&gt;'), $hostile);
	$check('mentions: plain previews show @Name', Markdown::toPlain('Ask @[Pat Carlton](u:42) today') === 'Ask @Pat Carlton today', Markdown::toPlain('Ask @[Pat Carlton](u:42) today'));

	$mc = $as($s1)['comments']->add('item', $aItem, "For @[Susan](u:{$s2}) and @[Client](u:{$cl}).");
	$q('UPDATE users SET display_name = :n WHERE id = :u', ['n' => 'Sue Renamed', 'u' => $s2]);
	$html = $as($s1)['comments']->show($mc)['html'];
	$check('mentions: the page shows the current name without a new save', str_contains($html, '<span class="mention">@Sue Renamed</span>')
		&& str_contains($store->find($mc)['body'], "@[Susan](u:{$s2})"), $html);
	$check('mentions: the thread draws them too', str_contains((string) array_column($as($s1)['comments']->thread('item', $aItem)['comments'], 'html', 'id')[$mc], '@Sue Renamed'));
	$check('mentions: the person mentioned sees theirs marked', str_contains($as($s2)['comments']->show($mc)['html'], '<span class="mention mention-me">@Sue Renamed</span>'));
	$tMembers->remove($pA, $cl);
	$toolEngine->forget();
	$html = $as($s1)['comments']->show($mc)['html'];
	$check('mentions: someone who lost sight shows as plain text', str_contains($html, '@Client') && !str_contains($html, '">@Client'), $html);
	$tMembers->add($pA, $cl, $role('commenter'));
	$toolEngine->forget();

	$names = $as($s1)['comments']->mentionable('item', $aItem);
	$ids   = array_column($names, 'id');
	$check('@ list: people who can read the comments, not the writer', in_array($s2, $ids, true) && in_array($cl, $ids, true) && !in_array($s1, $ids, true), json_encode($names));
	$check('@ list: nobody who cannot see the project', !in_array($helen, $ids, true) && !in_array($anna, $ids, true) && !in_array($stranger, $ids, true), json_encode($ids));
	$check('@ list: numbers and names only', $names !== [] && array_keys($names[0]) === ['id', 'name'] && is_int($names[0]['id']));
	$check('@ list: by name', array_column($names, 'name') === (static function (array $n): array { usort($n, 'strcasecmp'); return $n; })(array_column($names, 'name')));
	$q('UPDATE users SET is_active = 0 WHERE id = :u', ['u' => $cl]);
	$check('@ list: not someone made inactive', !in_array($cl, array_column($as($s1)['comments']->mentionable('item', $aItem), 'id'), true));
	$q('UPDATE users SET is_active = 1 WHERE id = :u', ['u' => $cl]);
	$check('@ list: a Commenter gets it too', in_array($s1, array_column($as($cl)['comments']->mentionable('item', $aItem), 'id'), true));
	$check('@ list: not found where the thing cannot be seen', $throws(fn () => $as($helen)['comments']->mentionable('item', $aItem), NotFound::class)
		&& $throws(fn () => $as($cl)['comments']->mentionable('discussion', 999999999), NotFound::class));
	$check('@ list: on a discussion', in_array($cl, array_column($as($s1)['comments']->mentionable('discussion', $aDisc), 'id'), true));
	$check('@ list, starting a discussion: needs "Start discussions"', $throws(fn () => $as($cl)['comments']->mentionableForNew('discussion', $pA), Forbidden::class)
		&& in_array($cl, array_column($as($s2)['comments']->mentionableForNew('discussion', $pA), 'id'), true));
	$check('@ list, starting a discussion: not found in a project not seen', $throws(fn () => $as($cl)['comments']->mentionableForNew('discussion', $pB), NotFound::class)
		&& $throws(fn () => $as($cl)['comments']->mentionableForNew('nothing', $pA), NotFound::class));

	$as($s1)['comments']->update($mc, "For @[X](u:{$s2}) only.");
	$vv = $as($cl)['comments']->versions($mc);
	$check('versions: earlier text draws mentions by the current name too', count($vv) === 2 && str_contains($vv[0]['html'], '@Sue Renamed') && str_contains($vv[1]['html'], '@Sue Renamed'),
		json_encode(array_column($vv, 'html')));
	$check('versions: "Change any comment" may remove one; a Contributor or Commenter may not', $as($s1)['comments']->mayRemoveVersions($mc)
		&& !$as($s2)['comments']->mayRemoveVersions($mc) && !$as($cl)['comments']->mayRemoveVersions($mc));
	$check('versions: not found where unseen', $throws(fn () => $as($helen)['comments']->mayRemoveVersions($mc), NotFound::class));
	$q('UPDATE users SET display_name = :n WHERE id = :u', ['n' => 'Susan', 'u' => $s2]);

	// =======================================================================
	// P  Purge
	// =======================================================================
	$exists = static fn (string $table, int $id): bool => (int) $one("SELECT COUNT(*) FROM `{$table}` WHERE id = :id", ['id' => $id]) === 1;

	// An item removed for good takes its comments (and the deleted ones).
	$gone   = $tItems->create($pA, null, ['title' => 'Gone soon'])[0];
	$gc1    = $as($s1)['comments']->add('item', $gone, 'One');
	$gc2    = $as($s1)['comments']->add('item', $gone, "Two @[Sam](u:{$s1})");
	$as($s1)['comments']->update($gc2, "Two, changed @[Sam](u:{$s1})");
	$as($s1)['comments']->delete($gc1);
	$as($s1)['comments']->markSeen('item', $gone);
	$as($s1)['items']->delete($gone);
	$roles->giveSiteRole($s1, $keys['admin']);       // settings.manage, for "Delete for good"
	$as($s1)['items']->purgeNow($gone, 'Gone soon');
	$check('purge: an item removed for good takes its comments, links, mentions, versions and seen marks',
		!$exists('items', $gone) && !$exists('comments', $gc1) && !$exists('comments', $gc2)
		&& (int) $one('SELECT COUNT(*) FROM comment_mentions WHERE comment_id = :c', ['c' => $gc2]) === 0
		&& (int) $one('SELECT COUNT(*) FROM comment_versions WHERE comment_id = :c', ['c' => $gc2]) === 0
		&& (int) $one('SELECT COUNT(*) FROM item_seen WHERE item_id = :i', ['i' => $gone]) === 0);

	// A discussion removed for good, by hand.
	$pd  = $as($s1)['discussions']->start($pA, 'Purge me', 'Post');
	$pdc = $as($s2)['comments']->add('discussion', $pd, 'Reply');
	$check('purge: only from the bin', str_contains($refusal(fn () => $as($s1)['discussions']->purgeNow($pd, 'Purge me')), 'in the bin'));
	$as($s1)['discussions']->delete($pd);
	$check('purge: the title must match', $throws(fn () => $as($s1)['discussions']->purgeNow($pd, 'Purge'), CommentRefused::class, 'confirm_title'));
	$check('purge: a Contributor cannot (settings.manage)', $throws(fn () => $as($s2)['discussions']->purgeNow($pd, 'Purge me'), Forbidden::class));
	$before = $lastLog();
	$n      = $as($s1)['discussions']->purgeNow($pd, 'Purge me');
	$check('purge: the discussion and both its comments removed, logged once', $n === 2 && !$exists('discussions', $pd) && !$exists('comments', $pdc)
		&& $logged($before) === ['discussion.purged']);

	// The cleanup job, by the bin's day count (default 30).
	$old1 = $as($s1)['comments']->add('item', $aItem, 'Old deleted');
	$old2 = $as($s1)['comments']->add('item', $aItem, 'Recent deleted');
	$as($s1)['comments']->delete($old1);
	$as($s1)['comments']->delete($old2);
	$q('UPDATE comments SET deleted_at = NOW() - INTERVAL 31 DAY WHERE id = :c', ['c' => $old1]);
	$q('UPDATE comments SET deleted_at = NOW() - INTERVAL 29 DAY WHERE id = :c', ['c' => $old2]);
	$od  = $as($s1)['discussions']->start($pA, 'Old binned', 'Post');
	$odc = $as($s1)['comments']->add('discussion', $od, 'Reply');
	$as($s1)['discussions']->delete($od);
	$q('UPDATE discussions SET deleted_at = NOW() - INTERVAL 31 DAY WHERE id = :d', ['d' => $od]);

	$cp    = new CommentPurger($pdo);
	$dueC  = array_column(array_filter($cp->dueComments(5000), static fn (array $d): bool => $d['accountId'] === $accountId), 'id');
	$check('cleanup: a comment is due after 30 days, not before', in_array($old1, $dueC, true) && !in_array($old2, $dueC, true), json_encode($dueC));
	$before = $lastLog();
	(new CleanupJob($pdo, new ProjectPurger($pdo), new ItemPurger($pdo), $cp))->run(10);
	$check('cleanup: the old comment goes, its mark with it (P-3 B)', !$exists('comments', $old1) && $exists('comments', $old2));
	$check('cleanup: the old discussion goes with its comments', !$exists('discussions', $od) && !$exists('comments', $odc));
	$labels = $q("SELECT action FROM activity_log WHERE account_id = :a AND id > :b AND actor_label = 'cleanup job' ORDER BY id", ['a' => $accountId, 'b' => $before])->fetchAll(\PDO::FETCH_COLUMN);
	$check('cleanup: logged as the cleanup job', $labels === ['discussion.purged', 'comment.purged'], json_encode($labels));

	// Copy project copies no comments or discussions.
	$copy = $as($s1)['projects']->copy($pA, null, ['name' => 'Copy of site', 'items' => true, 'dates' => 'keep']);
	$check('copy: no comments and no discussions come along', (int) $one('SELECT COUNT(*) FROM comments WHERE project_id = :p', ['p' => $copy]) === 0
		&& (int) $one('SELECT COUNT(*) FROM discussions WHERE project_id = :p', ['p' => $copy]) === 0
		&& (int) $one('SELECT COUNT(*) FROM items WHERE project_id = :p', ['p' => $copy]) > 0);

	// A project removed for good takes discussions, then item comments, then items.
	$toolEngine->forget();
	$tProjects->delete($pA);
	$toolEngine->forget();
	$pdo->beginTransaction();
	$removed = (new ProjectPurger($pdo))->purgeTree($accountId, $pA);
	$pdo->commit();
	$check('purge: a project removed for good takes its discussions and comments first', $removed !== [] && !$exists('projects', $pA)
		&& (int) $one('SELECT COUNT(*) FROM comments WHERE project_id = :p', ['p' => $pA]) === 0
		&& (int) $one('SELECT COUNT(*) FROM discussions WHERE project_id = :p', ['p' => $pA]) === 0);

	// Wiring.
	$deps    = $container->get(Deps::class);
	$guardOf = static fn (object $svc): mixed => (new \ReflectionProperty($svc, 'guard'))->getValue($svc);
	$check('services: Deps::comments() and discussions() are the web services', $deps->comments() === $container->get(CommentService::class)
		&& $guardOf($deps->comments()) instanceof Permissions && $guardOf($deps->discussions()) instanceof Permissions);
	$check('services: the comment stores and the purger are not on Deps', !method_exists($deps, 'commentStore') && !method_exists($deps, 'commentPurger'));
	}
catch (\Throwable $e)
	{
	$fail[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}
finally
	{
	foreach ($accountIds as $aid)
		{
		foreach (['sessions', 'login_attempts'] as $t)
			{
			$pdo->prepare("DELETE FROM {$t} WHERE account_id = :a")->execute(['a' => $aid]);
			}
		bfm_selftest_purge($pdo, $aid);
		$pdo->prepare("DELETE FROM accounts WHERE id = :a AND slug LIKE 'selftest-%'")->execute(['a' => $aid]);
		}

	if ($accountIds !== [])
		{
		$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
		$check('cleanup: no throwaway accounts left', $left === 0);
		}

	foreach ((array) glob($tmp . DIRECTORY_SEPARATOR . '*') as $f)
		{
		@unlink((string) $f);
		}
	@rmdir($tmp);
	}

echo 'c3-selftest (PHP ' . PHP_VERSION . "): {$ok} passed, " . count($fail) . " failed\n";
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}
exit($fail === [] ? 0 : 1);
