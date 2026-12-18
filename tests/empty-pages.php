<?php
declare(strict_types=1);

/**
 * help-selftest section HE (T1 Part 3b; T1-Q17 to Q28 A): the pages a
 * newcomer finds empty, through their page functions, in a throwaway
 * account removed at the end. Each is read twice: by someone who may take
 * the next step (the page says what it is) and by someone who may not (the
 * page says who can, or the plain line). Included by bin/help-selftest.php,
 * which supplies $check(name, ok, detail) and $basePath.
 *
 *   the Projects page: the Owner with nothing yet (the panel, its one large
 *   button holding the tour's mark, no small button, no empty Due box), a
 *   Basic person, everything archived, after the first is made
 *   a project's overview, its Discussions, Files, files bin, Activity and
 *   Tags pages; an item's comments and files; Notifications; Activity
 *   an archived project: nobody is told to add anything
 *   the words are the account's own (Project renamed to Course)
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\CurrentRoute;
use Bfm\Core\Http\Request;

require_once $basePath . '/tests/throwaway-accounts.php';

foreach (['projects', 'items', 'discussions', 'files', 'files-page', 'feed', 'tags', 'notifications'] as $page)
	{
	require_once $basePath . '/core/pages/' . $page . '.php';
	}

(static function () use ($check, $basePath): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo     = $boot->get(\PDO::class);
	$appUrl  = (string) ($cfg['app']['url'] ?? '');
	$base    = \Bfm\Core\Http\BasePath::fromAppUrl($appUrl);
	$account = null;

	$ins = static function (string $sql, array $p) use ($pdo): int
		{
		$pdo->prepare($sql)->execute($p);

		return (int) $pdo->lastInsertId();
		};

	try
		{
		$account = $ins('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (?, ?, ?, NOW())',
			['The Empty School', 'selftest-' . bin2hex(random_bytes(4)), 'America/Chicago']);
		$keys   = bfm_selftest_seed($pdo, $account);
		$hash   = PasswordHasher::hash('Empty-pass-77-check');
		$person = static function (string $login, string $name, bool $owner) use ($ins, $pdo, $account, $keys, $hash): int
			{
			$id = $ins('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (?, ?, ?, ?, ?, ?, 1, NOW())', [$account, $login, $name, $hash, $keys['full'], $owner ? 1 : 0]);
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (?, ?, ?, NOW())')
				->execute([$account, $id, $keys[$owner ? 'admin' : 'basic']]);

			return $id;
			};
		$owner  = $person('owner@empty.local', 'Hana Owner', true);
		$viewer = $person('viewer@empty.local', 'Vic Viewer', false);

		// The account calls a project a Course (Access > Settings > Words).
		$pdo->prepare("INSERT INTO account_words (account_id, kind, word_key, singular, plural, created_at, updated_at)"
			. " VALUES (?, '', 'project', 'Course', 'Courses', NOW(), NOW())")->execute([$account]);

		$as = static function (int $uid, string $route, array $params = []) use ($basePath, $cfg, $pdo, $account): Deps
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($account);
			$c->get(CurrentRoute::class)->set($route, $params);
			$t = new TenantContext();
			$t->bind($account);
			$sessions     = new SessionStore($pdo, $t, AuthConfig::fromConfig([]));
			[$rec, $user] = $sessions->find($sessions->create($uid, 'browser', 'password', '192.0.2.9', 'help-selftest')->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c->get(Deps::class);
			};

		// One page as one person: its status, its HTML, and its words with the spaces evened out.
		$page = static function (int $uid, string $route, callable $fn, string $path, array $params = [], array $query = []) use ($as, $appUrl): array
			{
			$req = (new Request('GET', $path, $query, [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10',
				'HTTP_USER_AGENT' => 'help-selftest'], [], $appUrl))->withRouteParams($params);
			$r    = $fn($req, $as($uid, $route, $params));
			$html = $r->body();
			$main = preg_match('~<main\b.*</main>~s', $html, $m) === 1 ? $m[0] : '';
			$text = trim((string) preg_replace('~\s+~', ' ', html_entity_decode(strip_tags($main), ENT_QUOTES | ENT_HTML5)));

			return ['ok' => $r->status === 200, 'html' => $main, 'text' => $text];
			};
		$has  = static fn (array $r, string ...$words): bool => $r['ok'] && array_filter($words, static fn (string $w): bool => !str_contains($r['text'], $w)) === [];
		$none = static fn (array $r, string ...$words): bool => $r['ok'] && array_filter($words, static fn (string $w): bool => str_contains($r['text'], $w)) === [];
		$home = static fn (int $uid, array $q = []): array => $page($uid, 'projects', 'projects_index', '/projects', [], $q);

		// ------------------------------------------------- the Projects page
		$r = $home($owner);
		$check('the Projects page, nothing yet, may start one: the panel, its words in the account\'s own', $has($r, 'Start your first course',
			'Each course holds the work for one goal: its items, discussions, files and the people working on it.')
			&& $none($r, 'you can see yet'), $r['text']);
		$check('the same: one New button, large, holding the tour\'s mark; no empty Due box',
			substr_count($r['html'], 'data-tour="new-project"') === 1 && substr_count($r['html'], $base . '/projects/new"') === 1
			&& preg_match('~<a class="btn btn-primary btn-lg" href="[^"]*/projects/new" data-tour="new-project">~', $r['html']) === 1
			&& !str_contains($r['html'], 'data-tour="due-list"'), $r['text']);
		$r = $home($viewer);
		$check('the same page for someone who may not: told who adds them, no button, the Due box as before (the short tour points at it)', $has($r,
			'You are not in any course yet. Whoever runs this site adds you to the courses you work in, and they show up here.')
			&& !str_contains($r['html'], '/projects/new') && str_contains($r['html'], 'data-tour="due-list"'), $r['text']);

		$levels  = ['levels' => [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']]];
		$garden  = $as($owner, 'projects.new')->projects()->create(['name' => 'Garden club'] + $levels, null);
		$shut    = $as($owner, 'projects.new')->projects()->create(['name' => 'Closed club'] + $levels, null);

		foreach ([$garden, $shut] as $p)
			{
			$pdo->prepare("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
				. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())")->execute([$account, $p, $viewer, $keys['viewer']]);
			}

		$r = $home($owner);
		$check('with one there: no panel, the small New button holds the mark again, the Due box is back', $none($r, 'Start your first', 'Each course holds')
			&& preg_match('~<a class="btn btn-secondary btn-sm" href="[^"]*/projects/new" data-tour="new-project">~', $r['html']) === 1
			&& str_contains($r['html'], 'data-tour="due-list"'), $r['text']);

		// ------------------------------------------------------ the overview
		$over = static fn (int $uid, int $p): array => $page($uid, 'project', 'project_show', '/projects/' . $p, ['id' => (string) $p]);
		$r    = $over($owner, $garden);
		$check('an overview, its Lead: items (the top level\'s own name)', $has($r, 'No items yet. Type the first unit in the box below and click Add.'), $r['text']);
		$check('an overview, its Lead: discussions, files with the one link to their page, inside it', $has($r,
			'No discussions yet. Start one to talk something over with the course\'s members.', 'No files yet. Upload them on the Files page.',
			'None yet. Each course inside this one has its own items and the same members.')
			&& preg_match('~Upload them on the <a href="[^"]*/projects/' . $garden . '/files">Files</a> page\.~', $r['html']) === 1
			&& substr_count($r['html'], '/projects/' . $garden . '/files"') === 1, $r['text']);
		$r = $over($viewer, $garden);
		$check('an overview, a Viewer: who adds items, discussions and files; nothing to click', $has($r,
			'No items yet. The course\'s Lead and Contributors add them (unless your site changed the roles).',
			'No discussions yet. The Lead and Contributors can start one (unless your site changed the roles).',
			'No files yet. The Lead and Contributors can upload them (unless your site changed the roles).', 'No courses inside this one.')
			&& $none($r, 'in the box below', 'Start one to talk', 'Upload them', 'None yet'), $r['text']);
		$r = $page($owner, 'project', 'project_show', '/projects/' . $garden, ['id' => (string) $garden], ['sort' => 'due']);
		$check('the items sorted by due date (no box on that view): the plain line', $has($r, 'No items yet.') && $none($r, 'in the box below'), $r['text']);

		// ------------------------------------------------------ the tabs
		$tab = static fn (int $uid, int $p, string $route, string $fn, string $end): array => $page($uid, $route, $fn, '/projects/' . $p . $end, ['id' => (string) $p]);
		$r   = $tab($owner, $garden, 'discussions', 'discussions_index', '/discussions');
		$check('the Discussions tab, may start: the panel, with the one New button inside it', $has($r, 'Start the first discussion',
			'Each discussion is one conversation on one subject (a question, an idea, news) that the course\'s members can read and reply to.')
			&& substr_count($r['html'], '/discussions/new"') === 1 && preg_match('~<div class="empty-start">.*?/discussions/new".*?</div>~s', $r['html']) === 1, $r['text']);
		$r = $tab($viewer, $garden, 'discussions', 'discussions_index', '/discussions');
		$check('the Discussions tab, a Viewer: who can start one, no button', $has($r, 'No discussions yet. The Lead and Contributors can start one')
			&& !str_contains($r['html'], 'empty-start') && !str_contains($r['html'], '/discussions/new'), $r['text']);
		$r = $tab($owner, $garden, 'files', 'files_index', '/files');
		$check('the Files tab, may add: the box below', $has($r, 'No files yet. Choose them in the box below, or drag them onto it.'), $r['text']);
		$r = $tab($viewer, $garden, 'files', 'files_index', '/files');
		$check('the Files tab, a Viewer: who can upload', $has($r, 'No files yet. The Lead and Contributors can upload them') && $none($r, 'in the box below'), $r['text']);
		$r = $tab($owner, $garden, 'files.bin', 'files_bin', '/files/bin');
		$check('the files bin: what comes there and for how long', $has($r, 'Nothing in the bin. Deleted files stay here for 30 days and can be restored.'), $r['text']);
		$pdo->prepare("INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at) VALUES (?, 'projects.bin_days', '1', NULL, NOW())")->execute([$account]);
		$r = $tab($owner, $garden, 'files.bin', 'files_bin', '/files/bin');
		$check('the files bin: the site\'s own number, one day', $has($r, 'stay here for 1 day and can be restored.'), $r['text']);
		$r = $tab($owner, $garden, 'tags', 'tags_index', '/tags');
		$check('the Tags tab, may manage: make one below, then where it goes', $has($r,
			'No tags yet. Make one under New tag below, then put it on items, discussions and files from their own pages.'), $r['text']);
		$r = $tab($viewer, $garden, 'tags', 'tags_index', '/tags');
		$check('the Tags tab, a Viewer: the plain line', $has($r, 'No tags yet.') && $none($r, 'Make one'), $r['text']);

		// --------------------------------------------- an item's own page
		$item = $as($owner, 'items.new')->items()->create($garden, null, ['title' => 'Plant the beans'])[0];
		$one  = static fn (int $uid): array => $page($uid, 'item', 'item_show', '/projects/' . $garden . '/items/' . $item, ['id' => (string) $garden, 'item' => (string) $item]);
		$r    = $one($owner);
		$check('an item, may comment and add files: the next step for each', $has($r, 'No comments yet. Write the first one below.', 'No files yet. Choose them in the box below'), $r['text']);
		$r = $one($viewer);
		$check('an item, a Viewer: no comments, plainly', $has($r, 'No comments yet.') && $none($r, 'Write the first one'), $r['text']);

		// ------------------------------------- activity and notifications
		$pdo->prepare('DELETE FROM activity_log WHERE account_id = ?')->execute([$account]);
		$r = $tab($owner, $garden, 'project.activity', 'feed_project', '/activity');
		$check('a project\'s Activity tab, empty', $has($r, 'No activity yet. What anyone does in this course shows here, newest first.'), $r['text']);
		$check('an overview\'s Recent activity, empty', $has($over($owner, $garden), 'No activity yet. What anyone does in this course shows here, newest first.'));
		$r = $page($owner, 'activity', 'feed_all', '/activity');
		$check('the site-wide Activity page, empty', $has($r, 'No activity yet. What people do in your courses shows here, newest first.'), $r['text']);
		$r = $page($viewer, 'notifications', 'notifications_index', '/notifications');
		$check('Notifications, empty: what comes there, and Follow', $has($r, 'Nothing here yet. You are told here when work is given to you, someone mentions your name,'
			. ' or something you follow changes. To follow any item, discussion, file or a whole course, click Follow on its page.'), $r['text']);

		// --------------------------------------------- archived: plain lines
		$as($owner, 'project')->projects()->archive($shut);

		foreach ([['its Lead', $owner], ['a Viewer', $viewer]] as [$who, $uid])
			{
			$all = [$over($uid, $shut), $tab($uid, $shut, 'discussions', 'discussions_index', '/discussions'), $tab($uid, $shut, 'files', 'files_index', '/files')];
			$bad = array_filter($all, static fn (array $r): bool => !$none($r, 'in the box below', 'Start one', 'Start the first', 'Upload them', 'Lead and Contributors', 'None yet.'));
			$check('an archived project, ' . $who . ': nobody is told to add anything', $bad === [] && $has($all[0], 'No items yet.', 'No discussions yet.', 'No files yet.'),
				implode(' | ', array_column($bad, 'text')));
			}

		$as($owner, 'project')->projects()->archive($garden);
		$r = $home($owner);
		$check('everything archived: "Start a new course", not "your first"', $has($r, 'Start a new course', 'Archived (2)') && $none($r, 'your first'), $r['text']);
		}
	finally
		{
		if ($account !== null)
			{
			bfm_selftest_purge($pdo, (int) $account);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $account]);
			}
		}
	})();
