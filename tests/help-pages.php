<?php
declare(strict_types=1);

/**
 * help-selftest section HP (U1 Part 1f): the help pages through their page
 * functions, as a visitor, the Owner and a Basic person, in a throwaway
 * account removed at the end. Included by bin/help-selftest.php, which
 * supplies $check(name, ok, detail) and $basePath.
 *
 *   the help home: a visitor sees only the public topics and a way to log
 *   in; the Owner sees every group as theirs; a Basic person sees Running
 *   the site and the server's group under "Every other topic"
 *   the tour (T1 Part 1): its topic's Start the tour button, HelpService::tour();
 *   the Projects page's tour box (T1, Danny 12-12): shown to everyone, gone
 *   after No thanks for that person only, never while acting for someone
 *   a topic: a public one opens for a visitor, any other sends them to log
 *   in (303 /login), an unknown one 404; logged in, words are the account's
 *   own (Project renamed to Course), and with ?p= a project's
 *   the search: a word in a title, a word in no topic
 *   the top bar's Help link: from a project's page to its overview topic
 *   with ?p=, from the login page to Logging in
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\CurrentRoute;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;

require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/help.php';
require_once $basePath . '/core/pages/projects.php';
require_once $basePath . '/core/pages/account.php';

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
			['The Help School', 'selftest-' . bin2hex(random_bytes(4)), 'America/Chicago']);
		$keys    = bfm_selftest_seed($pdo, $account);
		$hash    = PasswordHasher::hash('Help-pass-77-check');
		$person  = static function (string $login, string $name, bool $owner) use ($ins, $pdo, $account, $keys, $hash): int
			{
			$id = $ins('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (?, ?, ?, ?, ?, ?, 1, NOW())', [$account, $login, $name, $hash, $keys['full'], $owner ? 1 : 0]);

			if (!$owner)
				{
				$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (?, ?, ?, NOW())')
					->execute([$account, $id, $keys['basic']]);
				}

			return $id;
			};
		$owner   = $person('owner@help.local', 'Hana Owner', true);
		$pupil   = $person('pupil@help.local', 'Pip Pupil', false);
		// T1 Part 4: a Member (may start courses, may not manage people).
		$starter = $person('starter@help.local', 'Sam Starter', false);
		$pdo->prepare('UPDATE user_site_roles SET role_id = ? WHERE account_id = ? AND user_id = ?')->execute([$keys['member'], $account, $starter]);
		$garden  = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at) VALUES (?, NULL, ?, ?, NULL, ?, NOW())',
			[$account, 'Garden club', '', $owner]);
		$pdo->prepare("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())")->execute([$account, $garden, $pupil, $keys['contributor']]);

		// The account calls a project a Course (Access > Settings > Words).
		$pdo->prepare("INSERT INTO account_words (account_id, kind, word_key, singular, plural, created_at, updated_at)"
			. " VALUES (?, '', 'project', 'Course', 'Courses', NOW(), NOW())")->execute([$account]);

		// A container a request: as $uid, or a visitor when null; $route is the page drawn.
		$as = static function (?int $uid, string $route = 'help', array $params = []) use ($basePath, $cfg, $pdo, $account): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($account);
			$c->get(CurrentRoute::class)->set($route, $params);

			if ($uid === null)
				{
				// A visitor: SessionMiddleware resolves the session with nobody in it.
				$c->get(SessionContext::class)->bindGuest();
				}
			else
				{
				$t = new TenantContext();
				$t->bind($account);
				$sessions = new SessionStore($pdo, $t, AuthConfig::fromConfig([]));
				$new = $sessions->create($uid, 'browser', 'password', '192.0.2.9', 'help-selftest');
				[$rec, $user] = $sessions->find($new->token);
				$c->get(SessionContext::class)->bind($rec, $user);
				}

			return $c;
			};
		$req = static fn (string $path, array $query = [], array $params = []): Request => (new Request('GET', $path, $query, [],
			['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'help-selftest'], [], $appUrl))->withRouteParams($params);
		$hit = static function (callable $fn): array
			{
			try
				{
				$r = $fn();

				return ['status' => $r->status, 'body' => $r->body(), 'location' => $r->header('Location') ?? ''];
				}
			catch (NotFound)
				{
				return ['status' => 404, 'body' => '', 'location' => ''];
				}
			};
		$h2s = static function (string $html): array
			{
			$main = (string) preg_replace('~<details class="help-others">.*?</details>~s', '', $html);
			preg_match_all('~<h2>(.*?)</h2>~', $main, $m);
			preg_match('~<details class="help-others">(.*?)</details>~s', $html, $d);
			preg_match_all('~<h2>(.*?)</h2>~', $d[1] ?? '', $o);

			return ['mine' => array_map('html_entity_decode', $m[1]), 'others' => array_map('html_entity_decode', $o[1])];
			};

		// ------------------------------------------------------------ a visitor
		$c = $as(null, 'login');
		$r = $hit(static fn () => help_index($req('/help'), $c->get(Deps::class)));
		$g = $h2s($r['body']);
		$check('a visitor: the help home holds one group, the public topics, and a way to log in', $r['status'] === 200
			&& $g['mine'] === ['Logging in'] && $g['others'] === [] && str_contains($r['body'], 'href="' . $base . '/help/logging-in"')
			&& !str_contains($r['body'], '/help/items') && str_contains($r['body'], 'once you <a href="' . $base . '/login">log in</a>'), json_encode($g));
		$check('a visitor: the top bar\'s Help link from the login page is Logging in, beside Log in',
			str_contains($r['body'], '<a class="nav-link site-help" href="' . $base . '/help/logging-in">'), '');
		$r = $hit(static fn () => help_topic($req('/help/logging-in', [], ['topic' => 'logging-in']), $as(null)->get(Deps::class)));
		$check('a visitor: a public topic opens (200)', $r['status'] === 200 && str_contains($r['body'], '<h1>Logging in</h1>'), (string) $r['status']);
		$r = $hit(static fn () => help_topic($req('/help/items', [], ['topic' => 'items']), $as(null)->get(Deps::class)));
		$check('a visitor: any other topic sends them to log in (303)', $r['status'] === 303 && str_ends_with($r['location'], '/login'), json_encode($r['location']));
		$r = $hit(static fn () => help_topic($req('/help/nothing-here', [], ['topic' => 'nothing-here']), $as(null)->get(Deps::class)));
		$check('a visitor: an unknown topic 404', $r['status'] === 404);

		// ------------------------------------------------------------ the Owner
		$r = $hit(static fn () => help_index($req('/help'), $as($owner)->get(Deps::class)));
		$g = $h2s($r['body']);
		$check('the Owner: every group is theirs, in order, the renamed word in the titles', $r['status'] === 200 && $g['mine'] === ['Getting started',
			'Working in courses', 'Running courses', 'Running the site', 'Installing and running the server'] && $g['others'] === [], json_encode($g));
		$r = $hit(static fn () => help_topic($req('/help/projects-page', [], ['topic' => 'projects-page']), $as($owner)->get(Deps::class)));
		$check('the Owner: a topic\'s title in the account\'s words ("The Courses page"), its group above it', $r['status'] === 200
			&& str_contains($r['body'], '<h1>The Courses page</h1>') && str_contains($r['body'], '>Working in courses</a>'), substr(strip_tags($r['body']), 0, 300));
		$check('the Owner: the next topic in its group is offered', str_contains($r['body'], 'Next: <a href="' . $base . '/help/overview">'));
		$r = $hit(static fn () => help_index($req('/help', ['q' => 'courses page']), $as($owner)->get(Deps::class)));
		$check('the search: "courses page" finds The Courses page', str_contains($r['body'], '<a href="' . $base . '/help/projects-page">The Courses page</a>'),
			'');
		$r = $hit(static fn () => help_index($req('/help', ['q' => 'zqnothingatall']), $as($owner)->get(Deps::class)));
		$check('the search: a word in no topic says so', str_contains($r['body'], 'No topic holds every word of that.'));

		// ---------------------------------------------------- a Basic person
		$r = $hit(static fn () => help_index($req('/help'), $as($pupil)->get(Deps::class)));
		$g = $h2s($r['body']);
		$check('a Basic person: Getting started and Working in courses theirs; Running courses, the site and the server among the others',
			$g['mine'] === ['Getting started', 'Working in courses'] && $g['others'] === ['Running courses', 'Running the site',
			'Installing and running the server'], json_encode($g));
		$r = $hit(static fn () => help_topic($req('/help/site-log', [], ['topic' => 'site-log']), $as($pupil)->get(Deps::class)));
		$check('a Basic person: an Owner\'s topic still opens (only the home orders them)', $r['status'] === 200);

		// ------------------------------------------- the Help link on a page
		$c = $as($pupil, 'project', ['id' => (string) $garden]);
		$r = $hit(static fn () => project_show($req('/projects/' . $garden, [], ['id' => (string) $garden]), $c->get(Deps::class)));
		$check('a project\'s page: the top bar\'s Help link is its overview topic, for that project', $r['status'] === 200
			&& str_contains($r['body'], '<a class="nav-link site-help" href="' . $base . '/help/overview?p=' . $garden . '"'), '');
		$c = $as($pupil, 'project', ['id' => '999999999']);
		$check('a project the person cannot see: the link carries no project', $c->get(\Bfm\Core\Help\HelpService::class)->linkFor() === $base . '/help/overview');
		$c = $as($pupil, 'notifications.count');
		$check('a route with no topic of its own: the help home', $c->get(\Bfm\Core\Help\HelpService::class)->linkFor() === $base . '/help');

		// ------------------------------------------------------ the tour (T1 Part 1)
		$r = $hit(static fn () => help_topic($req('/help/tutorial', [], ['topic' => 'tutorial']), $as($owner)->get(Deps::class)));
		$check('the tour\'s topic: opens, its Start the tour button drawn hidden, no tour line, the School names', $r['status'] === 200
			&& str_contains($r['body'], '<p class="help-tour-start" hidden><button type="button" class="btn btn-primary" data-tour-start>Start the tour</button></p>')
			&& !str_contains($r['body'], '@tour') && !str_contains($r['body'], '{eg:') && str_contains($r['body'], '<strong>School year</strong>'),
			substr(strip_tags($r['body']), 0, 300));
		$check('the tour\'s topic: each tour\'s steps folded under a closed Read every step (Danny 12-12), the introduction before them',
			substr_count($r['body'], '<details class="help-steps"><summary>Read every step</summary>') === 2 && !str_contains($r['body'], '<details class="help-steps" open')
			&& strpos($r['body'], 'To begin, click') < strpos($r['body'], '<details class="help-steps">')
			&& strpos($r['body'], '<details class="help-steps">') < strpos($r['body'], '1. What will you use this site for?'));
		$r = $hit(static fn () => help_topic($req('/help/tags', [], ['topic' => 'tags']), $as($owner)->get(Deps::class)));
		$check('another topic has no Start the tour button', $r['status'] === 200 && !str_contains($r['body'], 'data-tour-start'));
		$t = $as($owner)->get(\Bfm\Core\Help\HelpService::class)->tour();
		$check('HelpService::tour(): four sets, 21 and 7 steps, titles in the account\'s words, {eg:top} left for the script', is_array($t)
			&& count($t['examples']) === 4 && count($t['full']) === 21 && count($t['short']) === 7
			&& $t['full'][1]['title'] === 'Start your first course' && str_contains($t['full'][2]['html'], '<strong>{eg:top}</strong>')
			&& $t['full'][2]['fill'] === [['mark' => 'project-name', 'value' => 'top']], json_encode($t === null ? null : $t['full'][1]));
		$check('HelpService::tour(): none for a visitor', $as(null)->get(\Bfm\Core\Help\HelpService::class)->tour() === null);

		// -------------------------------------- the tour box (T1; Danny 12-12, a box until dismissed)
		// No box until the tour can run (its script, T1 Part 3): made here for these checks when it is
		// not there yet, and removed again.
		$box    = '<section class="alert alert-primary tour-offer" aria-labelledby="tour-offer-heading">';
		$script = $basePath . '/public/themes/default/js/tour.js';
		$made   = false;

		// The tour's switch (Danny 12-15): as shipped it is on (T1 Part 5, 12-18); off, nothing of the tour
		// shows, whatever files are there. Put back as it was at the end.
		$check('the tour\'s switch is on as shipped', \Bfm\Core\Help\HelpService::$tourOn === true);
		$switch = \Bfm\Core\Help\HelpService::$tourOn;
		\Bfm\Core\Help\HelpService::$tourOn = false;
		$r   = $hit(static fn () => projects_index($req('/projects'), $as($owner, 'projects')->get(Deps::class)));
		$off = $hit(static fn () => help_tour_steps($req('/tour/steps'), $as($owner, 'tour.steps')->get(Deps::class)));
		$check('the tour\'s switch off: no box, no tour.js, /tour/steps 404, whether the script is there or not',
			$r['status'] === 200 && !str_contains($r['body'], 'tour-offer') && !str_contains($r['body'], 'tour.js') && $off['status'] === 404
			&& $as($owner)->get(\Bfm\Core\Help\HelpService::class)->tourReady() === false, $r['status'] . ' ' . $off['status']);
		\Bfm\Core\Help\HelpService::$tourOn = true;

		if (!is_file($script))
			{
			$r = $hit(static fn () => projects_index($req('/projects'), $as($owner, 'projects')->get(Deps::class)));
			$check('the tour box: none while the tour\'s script is not there (Danny 12-12)', $r['status'] === 200 && !str_contains($r['body'], 'tour-offer')
				&& $as($owner)->get(\Bfm\Core\Help\HelpService::class)->tourReady() === false);
			$made = file_put_contents($script, "// help-selftest: a stand-in for T1 Part 3's tour script, removed at once.\n") !== false;
			}

		try
		{
		$r   = $hit(static fn () => projects_index($req('/projects'), $as($owner, 'projects')->get(Deps::class)));
		$check('the tour box: on the Owner\'s Courses page, heading, Take the tour to the tour\'s topic, No thanks posting to /tour/close',
			$r['status'] === 200 && str_contains($r['body'], $box) && str_contains($r['body'], 'New here? Take a first tour of the site')
			&& str_contains($r['body'], '<a class="btn btn-primary" href="' . $base . '/help/tutorial" data-tour-start>Take the tour</a>')
			&& str_contains($r['body'], 'action="' . $base . '/tour/close"') && str_contains($r['body'], '>No thanks</button>'),
			substr(strip_tags($r['body']), 0, 300));
		$r = $hit(static fn () => projects_index($req('/projects'), $as($pupil, 'projects')->get(Deps::class)));
		$check('the tour box: a Basic person gets it too (everyone, T1-Q10 C)', $r['status'] === 200 && str_contains($r['body'], $box));
		$post = new Request('POST', '/tour/close', [], [], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'help-selftest'], [], $appUrl);
		$r = $hit(static fn () => account_tour_close($post, $as($owner, 'tour.close')->get(Deps::class)));
		$check('No thanks: back to the Courses page', $r['status'] === 303 && str_ends_with($r['location'], '/projects'), $r['status'] . ' ' . $r['location']);
		$r = $hit(static fn () => projects_index($req('/projects'), $as($owner, 'projects')->get(Deps::class)));
		$check('No thanks: the box is gone for the Owner, on a new login too', $r['status'] === 200 && !str_contains($r['body'], 'tour-offer'));
		$closed = $pdo->prepare('SELECT id, tour_closed_at IS NULL AS open FROM users WHERE account_id = ? AND id IN (?, ?) ORDER BY id');
		$closed->execute([$account, $owner, $pupil]);
		$rows = $closed->fetchAll(\PDO::FETCH_KEY_PAIR);
		$check('No thanks: stored for that person only (users.tour_closed_at)', (int) $rows[$owner] === 0 && (int) $rows[$pupil] === 1, json_encode($rows));
		$r = $hit(static fn () => account_tour_close($post, $as($owner, 'tour.close')->get(Deps::class)));
		$check('No thanks a second time: harmless', $r['status'] === 303);
		// Acting for someone: the same login's session with the switch on, bound before any service is made.
		$c = new Container();
		((require $basePath . '/core/services.php')($cfg))($c);
		$c->get(TenantContext::class)->bind($account);
		$c->get(CurrentRoute::class)->set('projects', []);
		$t = new TenantContext();
		$t->bind($account);
		$sessions = new SessionStore($pdo, $t, AuthConfig::fromConfig([]));
		[$rec, $user] = $sessions->find($sessions->create($pupil, 'browser', 'password', '192.0.2.9', 'help-selftest')->token);
		$c->get(SessionContext::class)->bind(new \Bfm\Core\Auth\SessionRecord($rec->id, $rec->userId, $rec->lengthKind, $rec->loginMethod,
			$rec->csrfSecret, $rec->cookieExpires, $rec->touchDue, $owner), $user);
		$check('the tour box: never while acting for someone (the page is theirs)', $c->get(\Bfm\Core\Auth\AccountService::class)->tourOffered() === false
			&& $as($pupil, 'projects')->get(\Bfm\Core\Auth\AccountService::class)->tourOffered() === true);

		// -------------------------------------- the tour's script and its steps (T1 Part 3)
		$r = $hit(static fn () => projects_index($req('/projects'), $as($owner, 'projects')->get(Deps::class)));
		$check('the layout loads tour.js with its steps, close and page addresses (T1 Part 3)', $r['status'] === 200
			&& preg_match('~<script src="' . preg_quote($base, '~') . '/themes/default/js/tour\.js\?v=[0-9a-f]+" data-steps-url="'
				. preg_quote($base, '~') . '/tour/steps" data-close-url="' . preg_quote($base, '~') . '/tour/close" data-page="projects" defer></script>~', $r['body']) === 1,
			preg_match('~<script[^>]*tour\.js[^>]*>~', $r['body'], $tm) === 1 ? $tm[0] : 'no tour.js');
		$r = $hit(static fn () => projects_index($req('/projects'), $c->get(Deps::class)));
		$check('no tour.js while acting for someone (it would make things as them)', $r['status'] === 200 && !str_contains($r['body'], 'tour.js'));
		$r = $hit(static fn () => help_index($req('/help'), $as(null)->get(Deps::class)));
		$check('no tour.js for a visitor', $r['status'] === 200 && !str_contains($r['body'], 'tour.js'));
		$steps = static function (Container $as) use ($hit, $req): array
			{
			$r = $hit(static fn () => help_tour_steps($req('/tour/steps'), $as->get(Deps::class)));

			return [$r['status'], json_decode($r['body'], true)];
			};
		[$st, $j] = $steps($as($owner, 'tour.steps'));
		$check('GET /tour/steps for the Owner: the full tour, its sets and steps, the name question in the account\'s words', $st === 200
			&& ($j['ok'] ?? null) === true && ($j['which'] ?? null) === 'full' && count($j['examples'] ?? []) === 4
			&& count($j['full'] ?? []) === 21 && count($j['short'] ?? []) === 7 && ($j['askName'] ?? null) === 'What will you call your first course?'
			&& ($j['full'][1]['title'] ?? null) === 'Start your first course', $st . ' ' . substr((string) json_encode($j), 0, 200));
		[$st, $j] = $steps($as($pupil, 'tour.steps'));
		$check('GET /tour/steps for a Basic person (may not start a course): the short tour', $st === 200 && ($j['which'] ?? null) === 'short',
			$st . ' ' . ($j['which'] ?? '-'));
		[$st, $j] = $steps($c);
		$check('GET /tour/steps while acting for someone: 404', $st === 404 && ($j['ok'] ?? null) === false, (string) $st);
		// T1 Part 4: the invite steps only for someone who may manage people.
		$invite = \Bfm\Core\Help\HelpService::INVITE_MARKS;
		[$st, $j] = $steps($as($owner, 'tour.steps'));
		$check('GET /tour/steps for the Owner: the invite steps 16 to 19 are there, Skip to 20',
			array_column(array_slice($j['full'] ?? [], 15, 4), 'on') === $invite && array_column(array_slice($j['full'] ?? [], 15, 4), 'skip') === [20, 20, 20, 20],
			json_encode(array_column($j['full'] ?? [], 'on')));
		[$st, $j] = $steps($as($starter, 'tour.steps'));
		$check('GET /tour/steps for a Member (may start, may not manage people): the full tour without the invite steps, 17 numbered 1 to 17',
			$st === 200 && ($j['which'] ?? null) === 'full' && count($j['full'] ?? []) === 17 && array_column($j['full'], 'n') === range(1, 17)
			&& array_intersect(array_column($j['full'], 'on'), $invite) === [] && array_filter(array_column($j['full'], 'skip')) === []
			&& ($j['full'][16]['do'] ?? null) === 'finish' && count($j['short'] ?? []) === 7, $st . ' ' . ($j['which'] ?? '-') . ' ' . count($j['full'] ?? []));
		}
		finally
		{
		\Bfm\Core\Help\HelpService::$tourOn = $switch;

		if ($made)
			{
			@unlink($script);
			}
		}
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
