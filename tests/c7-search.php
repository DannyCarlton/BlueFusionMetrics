<?php
declare(strict_types=1);

/**
 * C7 self-test, section F: searching and the page (C7-BUILDPLAN.md
 * sections 6-8; build steps 8-10), against the real database in two
 * throwaway accounts removed at the end. Included by bin/c7-selftest.php,
 * which supplies $check(name, ok, detail), $throws(fn, class) and
 * $basePath.
 *
 * Projects are made through ProjectService and members added through
 * MembershipService (so permissions are the real ones); things are
 * written straight into their tables, in the shapes the services write,
 * and the search list is built from the tables (SearchSweep::buildNow).
 * Every person is a fresh container from core/services.php, logged in.
 *
 * The people:
 *   Owner  makes every project (so is Lead of each)
 *   Anna   Contributor in English (and so in English Unit 1)
 *   Ben    Contributor in English; removed part-way
 *   Dad    in no project; responsible for Anna; acts for her
 *   Mel    site role Member (may see open projects); in no project
 *   Vic    in English with a role that sees items only
 *   Res    Contributor in English under the Restricted Limit
 *   Out    in no project
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Search\SearchFinder;
use Bfm\Core\Search\SearchService;
use Bfm\Core\Search\SearchSweep;
use Bfm\Core\Tags\TagName;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$boot = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($boot);
	$pdo   = $boot->get(\PDO::class);
	$sweep = $boot->get(SearchSweep::class);
	$cfg   = bfm_config();

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
	$ins = static function (string $sql, array $p) use ($pdo): int
		{
		$pdo->prepare($sql)->execute($p);
		return (int) $pdo->lastInsertId();
		};

	$accountId = null;
	$otherId   = null;

	try
		{
		// ===================================================================
		// Setup
		// ===================================================================
		$newAccount = static function (string $name) use ($pdo): int
			{
			$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
				->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4))]);

			return (int) $pdo->lastInsertId();
			};

		$accountId = $newAccount('c7-search');
		$a         = $accountId;
		$keys      = bfm_selftest_seed($pdo, $a);

		$tenant = new TenantContext();
		$tenant->bind($a);
		$sessions = new SessionStore($pdo, $tenant, \Bfm\Core\Auth\AuthConfig::fromConfig([]));

		$as = static function (int $uid, ?int $for = null) use ($basePath, $cfg, $a, $sessions): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($a);

			$new   = $sessions->create($uid, 'browser', 'password', '192.0.2.9', 'c7-selftest');
			[$rec] = $sessions->find($new->token);

			if ($for !== null)
				{
				$sessions->setActingFor($rec->id, $uid, $for);
				}

			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};

		$mkUser = static function (string $login, string $name, array $siteRoles, string $limit = 'full', bool $owner = false) use ($pdo, $a, $keys): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
			)->execute(['a' => $a, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys[$limit], 'o' => $owner ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			foreach ($siteRoles as $r)
				{
				$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
					->execute(['a' => $a, 'u' => $id, 'r' => $keys[$r]]);
				}

			return $id;
			};

		$owner = $mkUser('owner@c7f.local', 'Owner', [], 'full', true);
		$anna  = $mkUser('anna@c7f.local', 'Anna', ['basic']);
		$ben   = $mkUser('ben@c7f.local', 'Ben', ['basic']);
		$dad   = $mkUser('dad@c7f.local', 'Dad', ['basic']);
		$mel   = $mkUser('mel@c7f.local', 'Mel', ['member']);
		$vic   = $mkUser('vic@c7f.local', 'Vic', ['basic']);
		$res   = $mkUser('res@c7f.local', 'Res', ['basic'], 'restricted');
		$out   = $mkUser('out@c7f.local', 'Out', ['basic']);

		$O      = $as($owner);
		$P      = $O->get(ProjectService::class);
		$course = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']];
		$mk     = static fn (string $name, ?int $parent = null): int => $P->create(['name' => $name, 'levels' => $course], $parent);

		$school   = $mk('School');
		$english  = $mk('English', $school);
		$unit     = $mk('English Unit 1', $english);
		$staff    = $mk('Staff room');
		$history  = $mk('History');
		$oldYear  = $mk('Old year');
		$trash    = $mk('Trash');
		$trashSub = $mk('Trash sub', $trash);
		$finished = $mk('Finished');
		$cap      = $mk('Cap');

		$members = $O->get(MembershipService::class);
		$members->setVisibility($history, 'open');

		foreach ([$anna, $ben] as $u)
			{
			$members->add($english, $u, $keys['contributor']);
			}

		$members->add($english, $res, $keys['contributor']);

		// A role that sees items only (no comments, no files).
		$itemsOnly = $ins("INSERT INTO roles (account_id, scope, role_key, name, description, position, created_at) VALUES (?, 'project', NULL, 'Items only', '', 500, NOW())", [$a]);

		foreach (['project.view', 'item.view'] as $perm)
			{
			$q('INSERT INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $itemsOnly, $perm]);
			}

		// A fresh container, so the new role is read.
		$as($owner)->get(MembershipService::class)->add($english, $vic, $itemsOnly);

		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)', [$a, $dad, $anna]);

		// ----------------------------------------------------------- things
		$item = static fn (int $pid, string $title, ?string $notes = null, ?int $by = null, int $acc = 0): int => $ins(
			'INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at) VALUES (?, ?, NULL, 1, ?, ?, 1, ?, NOW())',
			[$acc ?: $a, $pid, $title, $notes, $by ?? $owner]);
		$comment = static function (string $kind, int $pid, int $thing, string $body, int $by) use ($ins, $q, $a): int
			{
			$id = $ins('INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())', [$a, $kind, $pid, $body, $by]);
			[$table, $col] = ['item' => ['item_comments', 'item_id'], 'discussion' => ['discussion_comments', 'discussion_id']][$kind];
			$q("INSERT INTO `{$table}` (account_id, comment_id, kind, `{$col}`) VALUES (?, ?, ?, ?)", [$a, $id, $kind, $thing]);

			return $id;
			};

		$essay    = $item($english, 'Essay draft', 'Write about the museum trip and the planetarium.', $anna);
		$slip     = $item($english, 'Field trip permission slip', 'Sign and return.');
		$weekly   = $item($english, 'Weekly notes', 'The field trip details are below.');
		$oldVisit = $item($english, 'Old museum visit');
		$binned   = $item($english, 'Binned museum notes');
		$markup   = $item($english, 'Markup test', '<b>museum</b> markup');
		$q('UPDATE items SET completed_at = NOW() WHERE id = ?', [$oldVisit]);
		$q('UPDATE items SET deleted_at = NOW() WHERE id = ?', [$binned]);
		// The newest change, for "Newest first".
		$q('UPDATE items SET updated_at = NOW() + INTERVAL 1 DAY WHERE id = ?', [$weekly]);

		$post = $ins('INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
			[$a, 'discussion', $english, 'Meet at the museum at nine.', $owner]);
		$trip = $ins('INSERT INTO discussions (account_id, project_id, title, opening_comment_id, last_activity_at, created_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
			[$a, $english, 'Field trip', $post]);
		$q('INSERT INTO discussion_comments (account_id, comment_id, kind, discussion_id) VALUES (?, ?, ?, ?)', [$a, $post, 'discussion', $trip]);

		$friday = $comment('item', $english, $essay, 'The date is Friday.', $ben);
		$photos = $comment('item', $english, $essay, 'Bring photographs please.', $anna);
		$buses  = [];

		for ($n = 1; $n <= 5; $n++)
			{
			$buses[] = $comment('discussion', $english, $trip, "The bus leaves at 8 (note {$n}).", $ben);
			}

		$map = $ins('INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (?, ?, ?, NULL, ?, ?, NOW())',
			[$a, 'project', $english, 'museum-map.pdf', $anna]);

		$urgent = $ins('INSERT INTO tags (account_id, project_id, name, name_key, color, created_by_id, created_at) VALUES (?, ?, ?, ?, NULL, ?, NOW())',
			[$a, $english, 'Urgent', TagName::key('Urgent'), $owner]);
		$q('INSERT INTO item_tags (account_id, tag_id, item_id, project_id, added_by_id, written_by_id, added_at) VALUES (?, ?, ?, ?, ?, NULL, NOW())',
			[$a, $urgent, $slip, $english, $owner]);

		$item($unit, 'Unit museum quiz');
		$item($staff, 'Staff museum plan');
		$item($history, 'Museum of history');
		$item($oldYear, 'Museum archive');
		$item($trash, 'Trash museum');
		$item($trashSub, 'Trash sub museum');
		$item($finished, 'Finished museum work');

		for ($n = 1; $n <= 505; $n++)
			{
			$item($cap, "Capword {$n}");
			}

		$q('UPDATE projects SET archived_at = NOW() WHERE id = ?', [$oldYear]);
		$q('UPDATE projects SET deleted_at = NOW() WHERE id = ?', [$trash]);
		$q('UPDATE projects SET completed_at = NOW() WHERE id = ?', [$finished]);

		// A second account with the same words.
		$otherId = $newAccount('c7-search-other');
		$okeys   = bfm_selftest_seed($pdo, $otherId);
		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at) VALUES (?, ?, ?, ?, ?, 1, 1, NOW())'
		)->execute([$otherId, 'owner@c7o.local', 'Other owner', PasswordHasher::hash('Unused-pass-9x'), $okeys['full']]);
		$otherOwner = (int) $pdo->lastInsertId();
		$otherProj  = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
			[$otherId, 'English', 'museum', $otherOwner]);
		$item($otherProj, 'Museum secret', 'the museum trip', $otherOwner, $otherId);

		// Build both lists from their tables.
		foreach ([$a, $otherId] as $acc)
			{
			$sweep->startOver($acc, 10);
			$sweep->buildNow($acc, null, 10);
			}

		$check('F setup: both lists are built', !$sweep->isBuilding($a) && !$sweep->isBuilding($otherId));

		$S      = static fn (int $uid, array $s, ?int $for = null): array => $as($uid, $for)->get(SearchService::class)->search($s);
		$titles = static fn (array $r): array => array_map(static fn (array $x): string => $x['title'], $r['results']);
		$get    = static function (array $r, string $title): ?array
			{
			foreach ($r['results'] as $x)
				{
				if ($x['title'] === $title)
					{
					return $x;
					}
				}

			return null;
			};
		$bolds  = static function (array $pieces): array
			{
			$out = [];

			foreach ($pieces as $piece)
				{
				foreach ($piece as $p)
					{
					if ($p['bold'])
						{
						$out[] = $p['text'];
						}
					}
				}

			return $out;
			};

		// ===================================================================
		// F  Matching
		// ===================================================================
		$r = $S($anna, ['q' => 'museum']);
		$t = $titles($r);
		$check('F Anna finds the essay by its notes, the discussion by its post, the file by its name, and the sub-project\'s item',
			in_array('Essay draft', $t, true) && in_array('Field trip', $t, true) && in_array('museum-map.pdf', $t, true) && in_array('Unit museum quiz', $t, true), implode(' | ', $t));
		$check('F ...the done item, marked Done', ($get($r, 'Old museum visit')['done'] ?? false) === true && ($get($r, 'Essay draft')['done'] ?? true) === false);
		$check('F never what is in the bin, nor Staff room, nor History (not open to her), nor another account',
			array_intersect($t, ['Binned museum notes', 'Staff museum plan', 'Museum of history', 'Museum secret']) === []);
		$check('F the count matches the results', $r['count'] === count($r['results']) && !$r['more'] && $r['pages'] === 1);
		$e = $get($r, 'Essay draft');
		// Anna is not in School, so its name is not shown to her.
		$check('F a result: its kind, link, where it is (the projects she may see) and its pieces with the word in bold', $e !== null && $e['kind'] === 'item'
			&& $e['url'] === '/projects/' . $english . '/items/' . $essay && $e['path'] === 'English' && $bolds($e['pieces']) === ['museum'], json_encode($e));
		$check('F ...the Owner, who sees School, is shown the whole path', ($get($S($owner, ['q' => 'essay']), 'Essay draft')['path'] ?? '') === 'School › English');
		$check('F a free-standing file opens on its page', ($get($r, 'museum-map.pdf')['url'] ?? '') === '/projects/' . $english . '/files/' . $map);
		$check('F a discussion found by its post: its pieces come from the post', $bolds($get($r, 'Field trip')['pieces'] ?? []) === ['museum']);

		$r = $S($anna, ['q' => 'photo']);
		$e = $get($r, 'Essay draft');
		$check('F starts-of-words: "photo" finds the comment "photographs", shown under its item', count($r['results']) === 1 && $e !== null
			&& $e['pieces'] === [] && count($e['comments']) === 1 && $bolds($e['comments'][0]['pieces']) === ['photographs']
			&& $e['comments'][0]['author'] === 'Anna' && $e['comments'][0]['url'] === '/projects/' . $english . '/comments/' . $photos, json_encode($r['results']));

		$check('F a 2-letter word is a whole word: "mu" finds nothing', $S($anna, ['q' => 'mu'])['count'] === 0);
		$r = $S($anna, ['q' => 'at']);
		$check('F ...and "at" finds "at nine" and "leaves at 8"', ($get($r, 'Field trip')['comments'] ?? []) !== [] && $bolds($get($r, 'Field trip')['pieces'] ?? []) === ['at', 'at']);
		$check('F accents ignored: "MUSÉE" is not "museum" but "muse" is a start of it', $S($anna, ['q' => 'MUSÉE'])['count'] === 0 && $S($anna, ['q' => 'MUSÉ'])['count'] >= 4);
		$check('F every word in one piece (P-1 A): "museum friday" does not join the essay\'s notes and a comment', $get($S($anna, ['q' => 'museum friday']), 'Essay draft') === null);
		$check('F ..."friday date" is in one comment, so the essay is found through it', ($get($S($anna, ['q' => 'friday date']), 'Essay draft')['comments'][0]['author'] ?? '') === 'Ben');

		// ===================================================================
		// F  Ranking
		// ===================================================================
		$t   = $titles($S($anna, ['q' => 'field trip']));
		$pos = static fn (string $x): int => (int) array_search($x, $t, true);
		$check('F a thing whose title holds every word comes before one whose text does (Q8 A)', count($t) >= 3
			&& $pos('Weekly notes') > $pos('Field trip') && $pos('Weekly notes') > $pos('Field trip permission slip'), implode(' | ', $t));
		$t = $titles($S($anna, ['q' => 'field trip', 'newest' => true]));
		$check('F Newest first: the newest change leads', ($t[0] ?? '') === 'Weekly notes', implode(' | ', $t));

		// ===================================================================
		// F  Comments under their thing
		// ===================================================================
		$f = $get($S($anna, ['q' => 'bus']), 'Field trip');
		$check('F one result per thing, up to 3 matching comments under it, and "2 more" (Q9 A)', $f !== null && count($f['comments']) === 3 && $f['moreComments'] === 2
			&& $f['pieces'] === [], json_encode($f));
		$check('F each comment: its own piece, author, time and a link to it', $f !== null && $bolds($f['comments'][0]['pieces']) === ['bus']
			&& $f['comments'][0]['author'] === 'Ben' && preg_match('#\A/projects/' . $english . '/comments/\d+\z#', (string) $f['comments'][0]['url']) === 1
			&& $f['comments'][0]['at'] !== '');

		// ===================================================================
		// F  Phrases and limits
		// ===================================================================
		$t = $titles($S($anna, ['q' => '"field trip"']));
		$check('F a quoted phrase: in order, side by side', in_array('Field trip', $t, true) && in_array('Field trip permission slip', $t, true) && in_array('Weekly notes', $t, true), implode(' | ', $t));
		$check('F ...the other order finds nothing', $S($anna, ['q' => '"trip field"'])['count'] === 0);
		$check('F ...a phrase in a post', $titles($S($anna, ['q' => '"museum at nine"'])) === ['Field trip']);
		$check('F ...a phrase in a comment shows the thing with that comment', ($get($S($anna, ['q' => '"leaves at 8"']), 'Field trip')['moreComments'] ?? -1) === 2);

		$r = $S($owner, ['q' => 'capword']);
		$check('F counting stops past 500: "More than 500", 25 pages of 20', $r['count'] === 500 && $r['more'] && $r['pages'] === 25 && count($r['results']) === 20 && $r['hasNext'],
			json_encode(['count' => $r['count'], 'more' => $r['more'], 'pages' => $r['pages']]));
		$r = $S($owner, ['q' => 'capword', 'page' => 25]);
		$check('F ...the last page holds 20, with nothing after', count($r['results']) === 20 && !$r['hasNext'] && $r['page'] === 25);
		$check('F a page past the end is the last', $S($owner, ['q' => 'capword', 'page' => 99])['page'] === 25);
		// Item 39 within the 25-page ceiling (found missing by c7-pages-check).
		$r = $S($anna, ['q' => 'museum', 'page' => 3]);
		$check('F ...also when there are fewer results: page 3 of one page shows page 1, not an empty page', $r['page'] === 1 && $r['results'] !== [] && !$r['hasNext'],
			json_encode(['page' => $r['page'], 'n' => count($r['results'])]));
		$r = $S($anna, ['q' => '"field trip"', 'page' => 4]);
		$check('F ...and for a phrase', $r['page'] === 1 && $r['results'] !== [], json_encode(['page' => $r['page'], 'n' => count($r['results'])]));
		$check('F more than 10 words: the first 10 are used and the page is told', $S($anna, ['q' => 'a b c d e f g h i j museum'])['cut']);
		$r = $S($anna, ['q' => '  !! ']);
		$check('F nothing to search for: no results, no error', $r['empty'] && $r['results'] === []);

		// ===================================================================
		// F  Permissions (section 7)
		// ===================================================================
		$check('F someone in no project finds nothing', $S($out, ['q' => 'museum'])['count'] === 0);
		$check('F a members-only project only for its members (Owner is its Lead)', $get($S($owner, ['q' => 'museum']), 'Staff museum plan') !== null
			&& $get($S($anna, ['q' => 'staff']), 'Staff museum plan') === null);
		$m = $S($mel, ['q' => 'museum']);
		$check('F an open project: found by someone who may see open projects, marked "not a member" (Q4 A)', $titles($m) === ['Museum of history']
			&& $m['results'][0]['notMember'] === true, implode(' | ', $titles($m)));
		$check('F ...and a member is not marked', ($get($S($anna, ['q' => 'essay']), 'Essay draft')['notMember'] ?? true) === false);

		$check('F Dad, in no project, finds nothing of his own', $S($dad, ['q' => 'essay'])['count'] === 0);
		$check('F acting for Anna, Dad finds what Anna finds (B3)', $titles($S($dad, ['q' => 'museum'], $anna)) === $titles($S($anna, ['q' => 'museum'])));

		$v = $S($vic, ['q' => 'museum']);
		$check('F a role that sees items only: items, no discussion, no file', $get($v, 'Essay draft') !== null && $get($v, 'Field trip') === null
			&& $get($v, 'museum-map.pdf') === null, implode(' | ', $titles($v)));
		$check('F ...and never comments, even on an item it sees', $S($vic, ['q' => 'photo'])['count'] === 0);

		$canRes = $as($res)->get(Permissions::class)->can('comment.view', $english);
		$check('F the Restricted Limit: comments are found exactly when Permissions lets Res read them', ($S($res, ['q' => 'photo'])['count'] === 1) === $canRes);

		$check('F Ben finds the essay', $get($S($ben, ['q' => 'essay']), 'Essay draft') !== null);
		// A fresh container: the one above has Ben's (empty) memberships loaded.
		$as($owner)->get(MembershipService::class)->remove($english, $ben);
		$check('F removed from English, Ben finds nothing on his next search', $S($ben, ['q' => 'essay'])['count'] === 0 && $S($ben, ['q' => 'museum'])['count'] === 0);

		$check('F a project the person may not see answers 404', $throws(static fn () => $S($anna, ['q' => 'museum', 'project' => $staff]), NotFound::class)
			&& $throws(static fn () => $S($anna, ['q' => 'museum', 'project' => 999999999]), NotFound::class));

		// ===================================================================
		// F  The bin, done and archived
		// ===================================================================
		$o = $S($owner, ['q' => 'museum']);
		$t = $titles($o);
		$check('F a project in the bin, and every project beneath it, are left out (Part 2 item 16)', array_intersect($t, ['Trash museum', 'Trash sub museum']) === [], implode(' | ', $t));
		$check('F archived: found and marked Archived (Q3 A)', ($get($o, 'Museum archive')['archived'] ?? false) === true);
		$check('F a done project\'s things: found and marked Done', ($get($o, 'Finished museum work')['done'] ?? false) === true);
		$h = $titles($S($owner, ['q' => 'museum', 'hideDone' => true]));
		$check('F Hide done (P-4 A): done items, archived and done projects go; the rest stays', array_intersect($h, ['Old museum visit', 'Museum archive', 'Finished museum work']) === []
			&& in_array('Essay draft', $h, true), implode(' | ', $h));

		// ===================================================================
		// F  Filters (Q10 A)
		// ===================================================================
		$k = $S($owner, ['q' => 'museum', 'kind' => 'item']);
		$check('F Kind: items only', $k['results'] !== [] && array_filter($k['results'], static fn (array $x): bool => $x['kind'] !== 'item') === []);
		$check('F Kind: files only', $titles($S($owner, ['q' => 'museum', 'kind' => 'file'])) === ['museum-map.pdf']);
		$check('F Kind: comments shows things only through their comments', $S($owner, ['q' => 'museum', 'kind' => 'comment'])['count'] === 0
			&& ($get($S($owner, ['q' => 'photo', 'kind' => 'comment']), 'Essay draft')['comments'] ?? []) !== []);
		$check('F Kind: a kind not on the list is ignored', $S($owner, ['q' => 'museum', 'kind' => 'everything'])['count'] === $o['count']);

		$e = $titles($S($owner, ['q' => 'museum', 'project' => $english]));
		$check('F Project: it and its sub-projects', in_array('Unit museum quiz', $e, true) && in_array('Essay draft', $e, true) && !in_array('Staff museum plan', $e, true), implode(' | ', $e));
		$check('F Project: "This project only"', !in_array('Unit museum quiz', $titles($S($owner, ['q' => 'museum', 'project' => $english, 'only' => true])), true));
		$check('F Project: the scope is reported for the page', ($S($owner, ['q' => 'museum', 'project' => $english])['scope']['project']['name'] ?? '') === 'English'
			&& $S($owner, ['q' => 'museum', 'project' => $english])['scope']['hasSubs'] === true);

		$pp = $titles($S($owner, ['q' => 'museum', 'person' => $anna]));
		$check('F Person: what Anna wrote or added (P-5 A)', in_array('Essay draft', $pp, true) && in_array('museum-map.pdf', $pp, true) && !in_array('Field trip', $pp, true), implode(' | ', $pp));

		$tg = $S($owner, ['q' => 'field', 'tag' => 'URGENT']);
		$check('F Tag: by name, letter case ignored', $titles($tg) === ['Field trip permission slip'], implode(' | ', $titles($tg)));
		$check('F Tag: the choices are the tags of the projects searched', in_array('Urgent', $S($anna, ['q' => ''])['tags'], true) && $S($out, ['q' => ''])['tags'] === []);
		$check('F filters together', $titles($S($owner, ['q' => 'field', 'tag' => 'urgent', 'kind' => 'discussion'])) === []
			&& $titles($S($owner, ['q' => 'field', 'tag' => 'urgent', 'kind' => 'item', 'project' => $english])) === ['Field trip permission slip']);

		// ===================================================================
		// F  Two accounts
		// ===================================================================
		$check('F two accounts with the same words never see each other\'s', $get($S($owner, ['q' => 'secret']), 'Museum secret') === null
			&& (int) $one('SELECT COUNT(*) FROM search_words WHERE account_id = ? AND word = ?', [$otherId, 'secret']) === 1);
		$f = new SearchFinder($pdo, \Bfm\Core\Search\SearchKinds::core());
		$check('F the finder names the account in every query: the other account\'s scope finds nothing here',
			$f->find($a, \Bfm\Core\Search\SearchQuery::parse('secret'), [['needs' => ['', 'item.view'], 'projects' => [$otherProj]]], [])['count'] === 0
			&& $f->find($otherId, \Bfm\Core\Search\SearchQuery::parse('secret'), [['needs' => ['', 'item.view'], 'projects' => [$otherProj]]], [])['count'] === 1);

		// ===================================================================
		// F  The rarest word first (P-8 A) finds exactly what the plain way does
		// ===================================================================
		// Every word here is rare (under RAREST_ROWS), so the searches above
		// all led with the rarest word; this keeps the plain way (used when
		// every word is common) checked against it.
		$plain = new SearchFinder($pdo, \Bfm\Core\Search\SearchKinds::core(), 0);
		$all   = [[
			'needs'    => array_map('strval', $q('SELECT DISTINCT needs FROM search_docs WHERE account_id = ?', [$a])->fetchAll(\PDO::FETCH_COLUMN)),
			'projects' => array_map('intval', $q('SELECT id FROM projects WHERE account_id = ?', [$a])->fetchAll(\PDO::FETCH_COLUMN)),
			]];
		$diff = [];

		foreach ([
			['field trip', [], 1, false], ['trip field', [], 1, true], ['the museum', [], 1, false], ['friday date', [], 1, false],
			['museum zzzz', [], 1, false], ['capword 5', [], 1, false], ['capword 1', [], 2, false], ['capword 1', [], 9, false],
			['museum at', ['hideDone' => true], 1, false], ['bus the', ['groupKinds' => ['discussion']], 1, true], ['"field trip" the', [], 1, false],
			] as [$typed, $filters, $pg, $newest])
			{
			$sq = \Bfm\Core\Search\SearchQuery::parse($typed);
			$x  = $f->find($a, $sq, $all, $filters, $pg, $newest);
			$y  = $plain->find($a, $sq, $all, $filters, $pg, $newest);

			if ($x !== $y)
				{
				$diff[] = $typed . ' p' . $pg;
				}
			}

		$check('F the rarest word first gives the same results, count and page as the plain way (P-8 A)', $diff === [], implode(', ', $diff));
		$r = $f->find($a, \Bfm\Core\Search\SearchQuery::parse('capword'), $all, [], 7);
		$check('F the count and the page come from one query: 500 and more, page 7 of 25, a next page', $r['count'] === 500 && $r['more']
			&& $r['page'] === 7 && count($r['groups']) === 20 && $r['hasNext'], json_encode(['count' => $r['count'], 'page' => $r['page'], 'n' => count($r['groups'])]));

		// ===================================================================
		// F  Nothing of a search is kept
		// ===================================================================
		// (Notifications are left out: BFM Cron's notify job may make some
		// from the setup's entries at any moment; a search never does.)
		$counts = static fn (): string => $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ?', [$a]) . '/' . $one('SELECT COUNT(*) FROM settings WHERE account_id = ?', [$a]);
		$before = $counts();
		$S($anna, ['q' => 'secret plan museum']);
		$S($owner, ['q' => '"field trip"', 'tag' => 'urgent', 'person' => $anna]);
		$check('F a search writes no log entry or setting', $counts() === $before, $before . ' then ' . $counts());

		// ===================================================================
		// F  The last check before showing (stated)
		// ===================================================================
		$q('UPDATE items SET title = ? WHERE id = ?', ['Permission form (field trip)', $slip]);
		$check('F a thing renamed since the list was updated is shown by its name now', $titles($S($anna, ['q' => 'permission'])) === ['Permission form (field trip)']);

		$q('UPDATE items SET deleted_at = NOW() WHERE id = ?', [$essay]);
		$r = $S($anna, ['q' => 'museum']);
		$check('F a thing put in the bin since is dropped from the page, and the page says so', $get($r, 'Essay draft') === null && $r['dropped'] >= 1);
		$check('F ...and its stored row is refreshed', (int) $one('SELECT in_bin FROM search_docs WHERE account_id = ? AND kind = ? AND thing_id = ?', [$a, 'item', $essay]) === 1
			|| (int) $one('SELECT IS_USED_LOCK(?) IS NOT NULL', [$boot->get(\Bfm\Core\Search\SearchIndexer::class)->lockName($a)]) === 1);
		$q('UPDATE items SET deleted_at = NULL WHERE id = ?', [$essay]);
		$boot->get(\Bfm\Core\Search\SearchIndexer::class)->refresh($a, 'item', [$essay]);

		$q('UPDATE comments SET deleted_at = NOW() WHERE id = ?', [$photos]);
		$check('F a comment put in the bin since: the thing found only through it is dropped', $S($anna, ['q' => 'photo'])['count'] <= 1
			&& $S($anna, ['q' => 'photo'])['results'] === []);
		$q('UPDATE comments SET deleted_at = NULL WHERE id = ?', [$photos]);
		$boot->get(\Bfm\Core\Search\SearchIndexer::class)->refresh($a, 'comment', [$photos]);

		// ===================================================================
		// F  The page
		// ===================================================================
		require_once $basePath . '/core/pages/search.php';

		$appUrl = (string) ($cfg['app']['url'] ?? '');
		$req = static fn (array $query): Request => new Request('GET', '/search', $query, [], ['REQUEST_METHOD' => 'GET'], [], $appUrl);
		$DA  = $as($anna)->get(Deps::class);

		$resp = search_page($req(['q' => 'museum']), $DA);
		$b    = $resp->body();
		$check('F /search: 200, the count, the results, sent no-store', $resp->status === 200 && str_contains($b, '<h1>Search</h1>')
			&& preg_match('/\d+ results/', $b) === 1 && str_contains((string) $resp->header('Cache-Control'), 'no-store'));
		$check('F the typed word is bold, with no space added around it', str_contains($b, 'the <strong>museum</strong> trip'));
		$check('F text is escaped before the bold is added', str_contains($b, '&lt;b&gt;<strong>museum</strong>&lt;/b&gt;') && !str_contains($b, '<b>museum'));
		$check('F the top bar has the search box', str_contains($b, 'class="site-search"') && str_contains($b, 'search.js'));
		$check('F what was typed is shown back, escaped', str_contains(search_page($req(['q' => '"><script>x']), $DA)->body(), 'value="&quot;&gt;&lt;script&gt;x"'));
		$check('F a bad filter value is ignored, never printed', !str_contains(search_page($req(['q' => 'museum', 'kind' => '<zz>', 'page' => 'x']), $DA)->body(), 'zz'));
		$check('F a project not hers: 404', $throws(static fn () => search_page($req(['q' => 'museum', 'project' => (string) $staff]), $DA), NotFound::class));
		$b = search_page($req(['q' => 'museum', 'project' => (string) $english]), $DA)->body();
		$check('F inside a project: "Searched: English and its sub-projects", "Search all"', str_contains($b, 'Searched: English and its sub-') && str_contains($b, 'Search all '));
		$b = search_page($req(['q' => 'zzzz', 'project' => (string) $english]), $DA)->body();
		$check('F nothing found: says so, offers all projects', str_contains($b, 'Nothing matches “zzzz” in English.') && str_contains($b, 'Search all '));
		$b = search_page($req(['q' => 'museum', 'person' => (string) $out]), $DA)->body();
		$check('F nothing found with a filter: says the filters are why (item 46)', str_contains($b, 'Nothing matches “museum” with these filters.'));
		$check('F paging links keep the search', str_contains(search_page($req(['q' => 'museum']), $as($owner)->get(Deps::class))->body(), '/search?q=museum'));

		$was = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/projects/' . $english . '/items/' . $essay;
		$b = search_page($req([]), $as($anna)->get(Deps::class))->body();
		$check('F on a project\'s page the box searches that project (Q11 A)', str_contains($b, 'name="project" value="' . $english . '"') && str_contains($b, 'Search in English'));
		$_SERVER['REQUEST_URI'] = '/projects/' . $staff;
		$b = search_page($req([]), $as($anna)->get(Deps::class))->body();
		$check('F ...but never a project the person may not see', !str_contains($b, 'name="project" value="' . $staff . '"') && !str_contains($b, 'Staff room'));

		if ($was === null)
			{
			unset($_SERVER['REQUEST_URI']);
			}
		else
			{
			$_SERVER['REQUEST_URI'] = $was;
			}

		// ===================================================================
		// F  Wiring
		// ===================================================================
		$check('F Deps::search() is the service; the finder, sweep and indexer are not on Deps', $DA->search() instanceof SearchService
			&& !method_exists(Deps::class, 'searchFinder') && !method_exists(Deps::class, 'searchIndexer') && !method_exists(Deps::class, 'searchSweep'));
		}
	catch (\Throwable $e)
		{
		$where = [];

		foreach ($e->getTrace() as $f)
			{
			if (isset($f['file']) && (str_contains($f['file'], 'c7-search') || str_contains($f['file'], 'Search') || str_contains($f['file'], 'pages')))
				{
				$where[] = basename($f['file']) . ':' . $f['line'];
				}
			}

		$check('c7-search ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()
			. ' via ' . implode(' < ', array_slice($where, 0, 6)));
		}
	finally
		{
		foreach ([$accountId, $otherId] as $acc)
			{
			if ($acc !== null)
				{
				if ($pdo->inTransaction())
					{
					$pdo->rollBack();
					}

				bfm_selftest_purge($pdo, $acc);
				$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $acc]);
				}
			}
		}
	})();
