<?php
declare(strict_types=1);

/**
 * C7 self-test, sections S, B and G: keeping the search list up to date
 * (C7-BUILDPLAN.md section 5; build steps 5-7), against the real database
 * in a throwaway account removed at the end. Included by
 * bin/c7-selftest.php, which supplies $check(name, ok, detail),
 * $throws(fn, class) and $basePath.
 *
 * Things are written straight into their tables and log entries straight
 * into activity_log, in the shapes the services write (target, project,
 * details as read from their record() calls): the sweep reads the log and
 * the tables, never the services.
 *
 *   S  the sweep: a new account is built; entries refresh what they name,
 *      once per thing per batch; named, tree, comment, listed, gone,
 *      projects; an unknown action; a database error re-reads the batch;
 *      a bad thing is stepped over; the catch-up and the lock
 *   B  the build: stops and carries on, a rules change, stale rows removed
 *   G  the log-prune guard (P-6 A): neither sweep's unread entries go
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Container;
use Bfm\Core\Error\Logger;
use Bfm\Core\Log\LogRetention;
use Bfm\Core\Search\CoreSearchKinds;
use Bfm\Core\Search\SearchActions;
use Bfm\Core\Search\SearchIndexer;
use Bfm\Core\Search\SearchJob;
use Bfm\Core\Search\SearchKinds;
use Bfm\Core\Search\SearchSweep;
use Bfm\Core\Search\SearchWords;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$boot = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($boot);
	$pdo    = $boot->get(\PDO::class);
	$logger = $boot->get(Logger::class);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$accountId = null;
	$lock      = null;

	try
		{
		// The real sweep (BFM Cron, run by any visit to the site) must not
		// touch this account while the checks below run (found 2026-10-19:
		// it built the new account first, and later held the lock so the
		// test's runs waited). The account is made inside a transaction, so
		// no other connection sees it before this one holds its search lock,
		// and the lock is held to the end. Named locks can be taken again by
		// the session holding them (MySQL 5.7+, MariaDB 10.0.2+), so this
		// test's own sweep runs still get it; the real sweep skips the
		// account. It is let go only where a check needs another connection
		// to hold it ("S catch-up while the sweep holds the lock").
		$pdo->beginTransaction();
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c7-sweep', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId = (int) $pdo->lastInsertId();
		$lock      = (new SearchIndexer($pdo, SearchKinds::core()))->lockName($accountId);
		$held      = $pdo->prepare('SELECT GET_LOCK(?, 10)');
		$held->execute([$lock]);
		$pdo->commit();
		$check('S the test holds the new account\'s search lock before anyone can see the account', (int) $held->fetchColumn() === 1);
		$keys      = bfm_selftest_seed($pdo, $accountId);
		$a         = $accountId;

		$ins = static function (string $sql, array $p) use ($pdo): int
			{
			$pdo->prepare($sql)->execute($p);
			return (int) $pdo->lastInsertId();
			};

		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, 0, 1, NOW())'
		)->execute(['a' => $a, 'l' => 'pat@c7s.local', 'd' => 'Pat', 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
		$pat = (int) $pdo->lastInsertId();

		$project = static fn (string $name, ?int $parent = null): int => $ins(
			'INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
			[$a, $parent, $name, '', $pat]);
		$item = static fn (int $pid, string $title, ?int $parent = null, int $level = 1): int => $ins(
			'INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at) VALUES (?, ?, ?, ?, ?, NULL, 1, ?, NOW())',
			[$a, $pid, $parent, $level, $title, $pat]);
		$comment = static fn (string $kind, int $pid, string $body): int => $ins(
			'INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
			[$a, $kind, $pid, $body, $pat]);
		$link = static fn (string $table, string $col, int $commentId, string $kind, int $thing) => $q(
			"INSERT INTO `{$table}` (account_id, comment_id, kind, `{$col}`) VALUES (?, ?, ?, ?)", [$a, $commentId, $kind, $thing]);
		$file = static fn (string $kind, int $pid, string $name): int => $ins(
			'INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (?, ?, ?, NULL, ?, ?, NOW())',
			[$a, $kind, $pid, $name, $pat]);
		$log = static fn (string $action, string $type, ?int $id, ?int $pid, array $d = [], int $daysAgo = 0): int => $ins(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
			 VALUES (?, 'c7-selftest', ?, ?, ?, ?, ?, NOW() - INTERVAL {$daysAgo} DAY)",
			[$a, $action, $type, $id, $pid, $d === [] ? null : json_encode($d)]);

		$doc = static fn (string $kind, int $id): array|false => $q(
			'SELECT * FROM search_docs WHERE account_id = ? AND kind = ? AND thing_id = ?', [$a, $kind, $id])->fetch(\PDO::FETCH_ASSOC);
		$state = static fn (): array|false => $q('SELECT * FROM search_state WHERE account_id = ?', [$a])->fetch(\PDO::FETCH_ASSOC);
		$place = static fn (): int => (int) ($state()['last_log_id'] ?? -1);

		$ix    = new SearchIndexer($pdo, SearchKinds::core());
		$sweep = new SearchSweep($pdo, $ix, new SearchActions(), $logger);
		// The tests wait up to 5 seconds for the lock: BFM Cron's own sweep
		// may be on this account for a moment.
		$run = static fn (?int $maxBuildSteps = null): array => $sweep->runAccount($a, null, true, 5, $maxBuildSteps ?? PHP_INT_MAX);

		// ===================================================================
		// S  A new account is built
		// ===================================================================
		$eng   = $project('English');
		$essay = $item($eng, 'Essay draft');
		$open  = $comment('discussion', $eng, 'Meet at the museum');
		$trip  = $ins('INSERT INTO discussions (account_id, project_id, title, opening_comment_id, last_activity_at, created_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
			[$a, $eng, 'Field trip', $open]);
		$link('discussion_comments', 'discussion_id', $open, 'discussion', $trip);
		$before = $log('item.created', 'item', $essay, $eng, ['title' => 'Essay draft']);

		$check('S a new account is being prepared before anything has run', $sweep->isBuilding($a) && $sweep->state($a) === null);

		$r = $run();
		$s = $state();
		$check('S its first run makes its row, its place the newest entry', $s !== false && (int) $s['last_log_id'] === $before && (int) $s['rules'] === SearchWords::RULES);
		$check('S ...and builds it from its tables in the same run (P-2 A)', $s !== false && $s['building'] === 'no' && $r['built'] >= 3 && !$sweep->isBuilding($a), json_encode($r));
		$check('S ...so what was there before is found', $doc('project', $eng) !== false && $doc('item', $essay) !== false && $doc('discussion', $trip) !== false);
		$check('S entries before its place are not read again', $r['entries'] === 0);

		// ===================================================================
		// S  Entries refresh what they name
		// ===================================================================
		$second = $item($eng, 'Book report');
		$e1     = $log('item.created', 'item', $second, $eng, ['title' => 'Book report']);
		$r      = $run();
		$check('S item.created: the item is found', $doc('item', $second) !== false && $r['entries'] === 1);
		$check('S the place moves to the entry read', $place() === $e1);
		$check('S nothing more to read', !$sweep->hasNew($a) && !$r['more']);

		$q('UPDATE items SET title = ? WHERE id = ?', ['Book review', $second]);
		$log('item.updated', 'item', $second, $eng, ['title' => ['from' => 'Book report', 'to' => 'Book review']]);
		$log('item.updated', 'item', $second, $eng);
		$log('item.assigned', 'item', $second, $eng, ['added_ids' => [$pat]]);
		$r = $run();
		$check('S three entries about one item: it is refreshed once', $r['entries'] === 3 && $r['refreshed'] === 1, json_encode($r));
		$check('S ...with its new title', ($doc('item', $second)['title'] ?? '') === 'Book review');

		// named: a rename reaches the comments on it
		$onItem = $comment('item', $eng, 'Due on Friday');
		$link('item_comments', 'item_id', $onItem, 'item', $second);
		$log('comment.added', 'comment', $onItem, $eng, ['on' => 'item', 'thing' => $second, 'title' => 'Book review']);
		$run();
		$check('S comment.added: the comment is found, under its item', ($doc('comment', $onItem)['group_id'] ?? 0) == $second);

		$q('UPDATE items SET title = ? WHERE id = ?', ['Book review (final)', $second]);
		$log('item.updated', 'item', $second, $eng, ['title' => ['from' => 'Book review', 'to' => 'Book review (final)']]);
		$run();
		$check('S named: a renamed item\'s comments carry its new name', ($doc('comment', $onItem)['title'] ?? '') === 'Book review (final)');

		// tree: the bin carries down to sub-items, comments and attached files
		$sub      = $item($eng, 'Outline', $second, 2);
		$attached = $file('item', $eng, 'notes.docx');
		$q('INSERT INTO item_files (account_id, file_id, kind, item_id) VALUES (?, ?, ?, ?)', [$a, $attached, 'item', $sub]);
		$log('item.created', 'item', $sub, $eng, ['title' => 'Outline']);
		$log('file.added', 'file', $attached, $eng, ['on' => 'item', 'thing' => $sub, 'name' => 'notes.docx']);
		$run();
		$check('S file.added: an attached file is found', $doc('file', $attached) !== false);

		$q('UPDATE items SET deleted_at = NOW() WHERE id IN (?, ?)', [$second, $sub]);
		$log('item.deleted', 'item', $second, $eng, ['title' => 'Book review (final)', 'with' => ['Outline']]);
		$run();
		$check('S tree: into the bin with its sub-item, its comment and the file on the sub-item',
			(int) ($doc('item', $sub)['in_bin'] ?? 0) === 1 && (int) ($doc('comment', $onItem)['in_bin'] ?? 0) === 1 && (int) ($doc('file', $attached)['in_bin'] ?? 0) === 1);

		$q('UPDATE items SET deleted_at = NULL WHERE id IN (?, ?)', [$second, $sub]);
		$log('item.restored', 'item', $second, $eng, ['title' => 'Book review (final)']);
		$run();
		$check('S tree: back out of the bin, all of it', (int) ($doc('file', $attached)['in_bin'] ?? 1) === 0 && (int) ($doc('item', $sub)['in_bin'] ?? 1) === 0);

		// comment: an opening post's edit reaches its discussion
		$q('UPDATE comments SET body = ?, edited_at = NOW() WHERE id = ?', ['Meet at the planetarium instead', $open]);
		$log('comment.changed', 'comment', $open, $eng, ['on' => 'discussion', 'thing' => $trip, 'title' => 'Field trip']);
		$run();
		$check('S comment: an edited opening post is found with its discussion', str_contains((string) ($doc('discussion', $trip)['body'] ?? ''), 'planetarium')
			&& $doc('comment', $open) === false);

		// comment: files added with a comment
		$withFiles = $comment('item', $eng, 'Here are the scans');
		$link('item_comments', 'item_id', $withFiles, 'item', $essay);
		$scan = $file('comment', $eng, 'scan1.pdf');
		$q('INSERT INTO comment_files (account_id, file_id, kind, comment_id) VALUES (?, ?, ?, ?)', [$a, $scan, 'comment', $withFiles]);
		$log('files.added', 'comment', $withFiles, $eng, ['on' => 'item', 'thing' => $essay, 'title' => 'Essay draft', 'files' => ['scan1.pdf']]);
		$run();
		$check('S files.added: the comment and the files on it are found', $doc('comment', $withFiles) !== false && $doc('file', $scan) !== false);

		// listed: Add several
		$l1 = $item($eng, 'Chapter 1');
		$l2 = $item($eng, 'Chapter 2');
		$log('item.added_several', 'item', null, $eng, ['parent' => null, 'count' => 2, 'items' => ['Chapter 1', 'Chapter 2'], 'item_ids' => [$l1, $l2]]);
		$run();
		$check('S listed: every item Add several made is found', $doc('item', $l1) !== false && $doc('item', $l2) !== false);

		// gone: a free-standing file with a comment, removed for good
		$poster = $file('project', $eng, 'poster.png');
		$onFile = $comment('file', $eng, 'Colors look great');
		$link('file_comments', 'file_id', $onFile, 'file', $poster);
		$log('file.added', 'file', $poster, $eng, ['name' => 'poster.png']);
		$log('comment.added', 'comment', $onFile, $eng, ['on' => 'file', 'thing' => $poster, 'title' => 'poster.png']);
		$run();
		$check('S a free-standing file and its comment are found', $doc('file', $poster) !== false && $doc('comment', $onFile) !== false);

		$q('DELETE FROM file_comments WHERE comment_id = ?', [$onFile]);
		$q('DELETE FROM comments WHERE id = ?', [$onFile]);
		$q('DELETE FROM files WHERE id = ?', [$poster]);
		$log('file.purged', 'file', $poster, $eng, ['name' => 'poster.png', 'on' => 'project', 'how' => 'deleted for good']);
		$r = $run();
		$check('S gone: removed for good takes the comment that was on it, which nothing else names',
			$doc('file', $poster) === false && $doc('comment', $onFile) === false && $r['removed'] >= 2, json_encode($r));
		$check('S gone: what is still there stays', $doc('item', $essay) !== false && $doc('comment', $withFiles) !== false);

		// projects: Copy project (the copy and a sub-project, everything in them)
		$copy    = $project('English (copy)');
		$copySub = $project('Unit 1', $copy);
		$copied  = $item($copySub, 'Essay draft');
		$log('project.copied', 'project', $copy, $copy, ['from' => 'English', 'from_id' => $eng, 'name' => 'English (copy)']);
		$run();
		$check('S projects: the copy, its sub-project and what is in them are found',
			$doc('project', $copy) !== false && $doc('project', $copySub) !== false && ($doc('item', $copied)['project_id'] ?? 0) == $copySub);

		// unknown and empty entries
		$unknown = $log('osh.lesson_added', 'osh_lesson', 4, $eng);
		$r       = $run();
		$check('S an action search does not know: read, nothing refreshed', $r['entries'] === 1 && $r['refreshed'] === 0 && $place() === $unknown);
		$member = $log('member.added', 'user', $pat, $eng, ['project' => 'English', 'role' => 'Lead']);
		$run();
		$check('S an action that changes no text: read, place moves', $place() === $member);

		// ===================================================================
		// S  A database error re-reads the batch; a bad thing is stepped over
		// ===================================================================
		$boom   = false;
		$badId  = 0;
		$after  = static fn (string $table): \Closure => static function (\PDO $p, int $acc, int $afterId, int $limit) use ($table): array
			{
			$s = $p->prepare("SELECT id FROM `{$table}` WHERE account_id = ? AND id > ? ORDER BY id LIMIT " . max(1, $limit));
			$s->execute([$acc, $afterId]);

			return array_map('intval', $s->fetchAll(\PDO::FETCH_COLUMN));
			};
		$k2 = new SearchKinds();
		$k2->add('project', 'project', CoreSearchKinds::projects(...), $after('projects'), null, 'projects', 'id');
		$k2->add('item', 'item', static function (\PDO $p, int $acc, array $ids) use (&$boom, &$badId): array
			{
			if ($boom)
				{
				throw new \PDOException('c7-selftest: the database went away');
				}

			if (in_array($badId, $ids, true))
				{
				throw new \LogicException('c7-selftest: a reader that cannot read one thing');
				}

			return CoreSearchKinds::items($p, $acc, $ids);
			}, $after('items'), CoreSearchKinds::underItems(...), 'items');
		$k2->add('discussion', 'discussion', CoreSearchKinds::discussions(...), $after('discussions'), CoreSearchKinds::underDiscussions(...), 'discussions');
		$k2->add('comment', 'comment', CoreSearchKinds::comments(...), $after('comments'), CoreSearchKinds::underComments(...), 'comments');
		$k2->add('file', 'file', CoreSearchKinds::files(...), $after('files'), CoreSearchKinds::underFiles(...), 'files');
		$k2->add('folder', 'folder', CoreSearchKinds::folders(...), $after('folders'), CoreSearchKinds::underFolders(...), 'folders');
		$sweep2 = new SearchSweep($pdo, new SearchIndexer($pdo, $k2), new SearchActions(), $logger, 2);

		$x1 = $item($eng, 'Poem one');
		$x2 = $item($eng, 'Poem two');
		$x3 = $item($eng, 'Poem three');
		$at = $place();
		$log('item.created', 'item', $x1, $eng);
		$log('item.created', 'item', $x2, $eng);
		$e3 = $log('item.created', 'item', $x3, $eng);

		$boom = true;
		$check('S a database error stops the run', $throws(static fn () => $sweep2->runAccount($a, null, false, 5), \PDOException::class));
		$check('S ...and the place does not move, so the batch is read again', $place() === $at);
		// The test's own hold is one count; if the failed run had kept its
		// count, the lock would still be this session's after one release.
		// Released and taken again in one statement, so nothing slips in.
		$rel = $q('SELECT RELEASE_LOCK(?) AS r, IS_USED_LOCK(?) AS u, CONNECTION_ID() AS me, GET_LOCK(?, 10) AS g', [$lock, $lock, $lock])->fetch(\PDO::FETCH_ASSOC);
		$check('S ...and the lock is let go', (int) $rel['r'] === 1 && ($rel['u'] === null || (int) $rel['u'] !== (int) $rel['me']) && (int) $rel['g'] === 1,
			json_encode($rel));

		$boom = false;
		$r    = $sweep2->runAccount($a, null, false, 5);
		$check('S the next run reads it all, in batches of 2', $r['entries'] === 3 && $place() === $e3 && $doc('item', $x3) !== false, json_encode($r));

		$y1    = $item($eng, 'Story one');
		$y2    = $item($eng, 'Story two');
		$badId = $y1;
		$log('item.created', 'item', $y1, $eng);
		$e5 = $log('item.created', 'item', $y2, $eng);
		$r  = $sweep2->runAccount($a, null, false, 5);
		$check('S a thing its reader cannot read is left out; the rest is done and the place moves',
			$doc('item', $y1) === false && $doc('item', $y2) !== false && $place() === $e5, json_encode($r));
		$badId = 0;

		// ===================================================================
		// S  Catching up before a search
		// ===================================================================
		$z = [];

		foreach (['Map one', 'Map two', 'Map three'] as $t)
			{
			$id   = $item($eng, $t);
			$z[]  = $id;
			$last = $log('item.created', 'item', $id, $eng);
			}

		$c = $sweep->catchUp($a, 2, 5);
		$check('S catch-up reads at most what it is allowed', $c['ran'] && $c['entries'] === 2 && $c['behind'] && $doc('item', $z[1]) !== false && $doc('item', $z[2]) === false, json_encode($c));
		$c = $sweep->catchUp($a, 300, 5);
		$check('S ...and the rest next time', $c['entries'] === 1 && !$c['behind'] && !$c['building'] && $place() === $last);

		$wideCopy = $project('History (copy)');
		$wide     = $log('project.copied', 'project', $wideCopy, $wideCopy, ['name' => 'History (copy)']);
		$afterId  = $item($eng, 'After the copy');
		$log('item.created', 'item', $afterId, $eng);
		$c = $sweep->catchUp($a, 300, 5);
		$check('S catch-up never does project-wide work: it stops before Copy project', $c['entries'] === 0 && $c['behind'] && $place() === $last
			&& $doc('project', $wideCopy) === false, json_encode($c));
		$run();
		$check('S ...which the sweep does, and what came after', $doc('project', $wideCopy) !== false && $doc('item', $afterId) !== false && $place() > $wide);

		$other = new Container();
		((require $basePath . '/core/services.php')(bfm_config()))($other);
		$ix2   = new SearchIndexer($other->get(\PDO::class), SearchKinds::core());
		$late  = $item($eng, 'Late item');
		$log('item.created', 'item', $late, $eng);
		$c     = null;
		$took  = 0.0;
		// Here another connection must hold the lock: the test lets go of
		// its own until the job check below.
		$q('SELECT RELEASE_LOCK(?)', [$lock]);
		$ix2->withLock($a, 10, static function () use ($sweep, $a, &$c, &$took): void
			{
			$t0   = microtime(true);
			$c    = $sweep->catchUp($a, 300, 1);
			$took = microtime(true) - $t0;
			});
		$check('S catch-up while the sweep holds the lock: waits, then searches anyway', is_array($c) && !$c['ran'] && $c['behind'] && $took >= 0.9 && $took < 3,
			json_encode($c) . ' ' . round($took, 2) . ' s');
		$r = $sweep->runAccount($a, null, true, 0);
		$check('S the job does not wait for a held lock either; with it free, it reads on', !$r['locked'] && $doc('item', $late) !== false);
		$check('S the test holds the lock again', (int) $q('SELECT GET_LOCK(?, 10)', [$lock])->fetchColumn() === 1);

		$job = new SearchJob($pdo, $sweep);
		$check('S the job: named "search", every minute', $job->name() === 'search' && $job->everySeconds() === 60);

		// ===================================================================
		// B  The build
		// ===================================================================
		$sweepB = new SearchSweep($pdo, $ix, new SearchActions(), $logger, SearchSweep::BATCH, 1);
		$check('B starting over marks the account as being prepared', $sweepB->startOver($a, 5) && $sweepB->isBuilding($a));
		$s = $state();
		$check('B ...from the first kind', $s !== false && $s['build_kind'] === null && (int) $s['build_after_id'] === 0);

		$r = $sweepB->runAccount($a, null, true, 5, 2);
		$s = $state();
		$check('B it stops anywhere and records where it got to', $r['built'] === 2 && $s !== false && $s['building'] === 'yes'
			&& $s['build_kind'] === 'project' && (int) $s['build_after_id'] > 0, json_encode($r) . ' ' . json_encode($s));

		$stale = $ins(
			'INSERT INTO search_docs (account_id, kind, thing_id, group_kind, group_id, project_id, needs, author_id, title, body, done, in_bin, changed_at, rules, words_hash)
			 VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, 0, 0, NOW(), 0, ?)',
			[$a, 'item', 999999999, 'item', 999999999, $eng, 'item.view', 'Gone long ago', '', str_repeat("\0", 32)]);
		$q('INSERT INTO search_words (account_id, word, doc_id, in_title, uses) VALUES (?, ?, ?, 1, 1)', [$a, 'gone', $stale]);

		$r = $sweep->runAccount($a, null, true, 5);
		$s = $state();
		$check('B ...and carries on from there to the end', $s !== false && $s['building'] === 'no' && !$r['building'] && !$sweep->isBuilding($a));
		$check('B at the end, rows made under older rules are removed, words and all', $doc('item', 999999999) === false
			&& (int) $one('SELECT COUNT(*) FROM search_words WHERE doc_id = ?', [$stale]) === 0);
		$check('B every row is now under the current rules', (int) $one('SELECT COUNT(*) FROM search_docs WHERE account_id = ? AND rules <> ?', [$a, SearchWords::RULES]) === 0
			&& $doc('item', $x2) !== false && $doc('discussion', $trip) !== false);

		// Part 4: against a deadline (BFM Cron's budget) a build step goes 50
		// things at a time and stops after the chunk that passes it, its place
		// saved; before, a whole step of 500 ran to its end (~40 s on L830).
		for ($n = 1; $n <= 120; $n++)
			{
			$item($eng, "Filler {$n}");
			}

		$k3 = new SearchKinds();
		$k3->add('project', 'project', CoreSearchKinds::projects(...), $after('projects'), null, 'projects', 'id');
		$k3->add('item', 'item', static function (\PDO $p, int $acc, array $ids): array
			{
			// A slow reader: each chunk of items takes longer than the budget.
			usleep(1200000);

			return CoreSearchKinds::items($p, $acc, $ids);
			}, $after('items'), CoreSearchKinds::underItems(...), 'items');
		$k3->add('discussion', 'discussion', CoreSearchKinds::discussions(...), $after('discussions'), CoreSearchKinds::underDiscussions(...), 'discussions');
		$k3->add('comment', 'comment', CoreSearchKinds::comments(...), $after('comments'), CoreSearchKinds::underComments(...), 'comments');
		$k3->add('file', 'file', CoreSearchKinds::files(...), $after('files'), CoreSearchKinds::underFiles(...), 'files');
		$k3->add('folder', 'folder', CoreSearchKinds::folders(...), $after('folders'), CoreSearchKinds::underFolders(...), 'folders');
		$sweepT = new SearchSweep($pdo, new SearchIndexer($pdo, $k3), new SearchActions(), $logger);

		$sweepT->startOver($a, 5);
		$t0   = microtime(true);
		$r    = $sweepT->runAccount($a, microtime(true) + 1.0, true, 5);
		$took = microtime(true) - $t0;
		$s    = $state();
		$at50 = (int) $one('SELECT id FROM items WHERE account_id = ? ORDER BY id LIMIT 1 OFFSET 49', [$a]);
		// The place saved after the 50th item is the proof that it stopped
		// there (a run that ignored the deadline would save it after the
		// 120th). The time only guards against a run that hangs: it was 4 s,
		// which a busy L830 went past (4.0-9.0 s on 2026-10-19, the place
		// correct every time).
		$check('B against a deadline, a build stops after the 50 things that pass it, its place saved (Part 4)', $s !== false && $s['building'] === 'yes'
			&& $s['build_kind'] === 'item' && (int) $s['build_after_id'] === $at50 && $took < 15.0,
			json_encode([$r, $s['build_kind'] ?? null, $s['build_after_id'] ?? null, $at50, round($took, 2)]));
		$sweep->runAccount($a, null, true, 5);
		$lastFill = (int) $one("SELECT id FROM items WHERE account_id = ? AND title = 'Filler 120'", [$a]);
		$check('B ...and the next run carries on from there to the end', !$sweep->isBuilding($a) && $doc('item', $lastFill) !== false);

		$q('UPDATE search_state SET rules = 0 WHERE account_id = ?', [$a]);
		$check('B a list built under other word rules is being prepared (Q13 A)', $sweep->isBuilding($a));
		$sweep->runAccount($a, null, true, 5);
		$s = $state();
		$check('B ...and the sweep rebuilds it under the current ones', $s !== false && (int) $s['rules'] === SearchWords::RULES && $s['building'] === 'no');

		$out = $sweep->buildNow($a, null, 5);
		$check('B the tool\'s build: reads the log and finishes', $out !== null && !$sweep->isBuilding($a));

		// ===================================================================
		// G  The log-prune guard (P-6 A)
		// ===================================================================
		$ret = new LogRetention($pdo, $boot->get(\Bfm\Core\Log\Actions::class));
		$o1  = $log('item.updated', 'item', $essay, $eng, [], 400);
		$o2  = $log('item.updated', 'item', $essay, $eng, [], 400);
		$o3  = $log('item.updated', 'item', $essay, $eng, [], 400);

		$q('UPDATE search_state SET last_log_id = ? WHERE account_id = ?', [$o1, $a]);
		$q('DELETE FROM notify_cursor WHERE account_id = ?', [$a]);
		$check('G the newest entry that may go is the search sweep\'s place', $ret->upTo($a) === $o1);
		$check('G the settings page\'s count leaves out what the sweep has not read', $ret->preview($a, 30)['count'] >= 1
			&& (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND id IN (?, ?)', [$a, $o2, $o3]) === 2);
		$ret->prune($a, 30, 'c7-selftest');
		$check('G old entries the search sweep has not read are kept', (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND id IN (?, ?, ?)', [$a, $o1, $o2, $o3]) === 2
			&& (int) $one('SELECT COUNT(*) FROM activity_log WHERE id = ?', [$o1]) === 0);

		// BFM Cron's notify job may have made the row meanwhile.
		$q('INSERT INTO notify_cursor (account_id, last_log_id, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE last_log_id = VALUES(last_log_id)', [$a, $o2 - 1]);
		$q('UPDATE search_state SET last_log_id = ? WHERE account_id = ?', [$o3, $a]);
		$check('G the notify sweep\'s place counts too: the lower of the two', $ret->upTo($a) === $o2 - 1);
		$ret->prune($a, 30, 'c7-selftest');
		$check('G ...so what it has not read is kept', (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND id IN (?, ?)', [$a, $o2, $o3]) === 2);

		$q('UPDATE notify_cursor SET last_log_id = ? WHERE account_id = ?', [$o3, $a]);
		$ret->prune($a, 30, 'c7-selftest');
		$check('G once both have read them, they may go', (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND id IN (?, ?)', [$a, $o2, $o3]) === 0);

		$q('DELETE FROM notify_cursor WHERE account_id = ?', [$a]);
		$q('DELETE FROM search_state WHERE account_id = ?', [$a]);
		$check('G an account neither sweep has seen holds nothing back', $ret->upTo($a) === null);
		}
	finally
		{
		if ($pdo->inTransaction())
			{
			$pdo->rollBack();
			}

		if ($lock !== null)
			{
			$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
			}

		if ($accountId !== null)
			{
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
