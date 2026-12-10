<?php
declare(strict_types=1);

/**
 * M1 self-test section AR, its database part (M1 Part 10b step 20c): the
 * purges with comments and files on module rows, and the core stores with a
 * module table's own project column. Included by tests/m1-things.php, which
 * holds $check, $throws and the container $c. One throwaway account, module
 * tables made by ModuleTables (the site's own SQL), everything removed at the
 * end, and anything a crashed run left removed first.
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Comments\CommentStore;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Files\FileStore;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Modules\ModuleTables;
use Bfm\Core\Modules\ModuleThingPurger;
use Bfm\Core\Projects\ProjectPurger;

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
$count = static fn (string $sql, array $p = []): int => (int) $q($sql, $p)->fetchColumn();

$a       = null;
$made    = [];
$dropAll = static function () use ($pdo, &$made): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach (array_reverse($made) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
	};

try
	{
	// A run stopped part-way may have left its tables: gone first.
	$made = ['m_zqth_lesson', 'm_zqth_lesson_comments', 'm_zqth_lesson_seen', 'm_zqth_lesson_files', 'm_zqth_lesson_follows', 'm_zqth_note'];
	$dropAll();
	$made = [];

	$a    = $ins('INSERT INTO accounts (name, slug, created_at) VALUES (?, ?, NOW())', ['m1-things', 'selftest-' . bin2hex(random_bytes(4))]);
	$keys = bfm_selftest_seed($pdo, $a);
	$pat  = $ins('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (?, ?, ?, ?, ?, 0, 1, NOW())', [$a, 'pat@m1things.local', 'Pat', PasswordHasher::hash('Unused-pass-9x'), $keys['full']]);

	$project = static fn (string $name): int => $ins(
		'INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, NULL, NOW())', [$a, $name, '']);
	$p1 = $project('English');
	$p2 = $project('Science');
	$p3 = $project('Doomed');
	$i2 = $ins('INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at) VALUES (?, ?, NULL, 1, ?, NULL, 1, ?, NOW())',
		[$a, $p2, 'Unit in Science', $pat]);

	// ------------------------------------------------------ the tables
	$blocks = [
		['kind' => 'table', 'name' => 'lesson', 'version' => null, 'owned' => false, 'columns' => [
			['name' => 'title', 'type' => 'text', 'size' => 200], ['name' => 'course', 'type' => 'project'], ['name' => 'topic', 'type' => 'item'],
			]],
		['kind' => 'table', 'name' => 'note', 'version' => null, 'owned' => false, 'columns' => [
			['name' => 'title', 'type' => 'text', 'size' => 100], ['name' => 'course', 'type' => 'project'],
			]],
		];
	$steps = ModuleTables::steps($blocks, ['lesson' => ['comments' => true, 'tags' => false, 'files' => true, 'follows' => true]]);
	$sql   = ModuleTables::sql('zqth', $steps, $c->get(\Bfm\Core\Db\Platform::class)->tableOptions());

	foreach ($steps as $step)
		{
		if (($step['site'] ?? null) !== null && isset(ModuleTables::EVERY_TABLE[$step['site']]))
			{
			continue;
			}

		$name = 'm_zqth_' . $step['table'] . (isset(ModuleTables::LINKS[$step['site'] ?? '']) ? ModuleTables::LINKS[$step['site']] : '');

		if (!in_array($name, $made, true))
			{
			$made[] = $name;
			}

		$pdo->exec($sql[$step['name']]);
		}

	$check('db: the lesson table and its link tables are made', count(array_intersect(['m_zqth_lesson', 'm_zqth_lesson_comments',
		'm_zqth_lesson_files', 'm_zqth_lesson_seen', 'm_zqth_note'], $made)) === 5, json_encode($made));

	// ------------------------------------------------------ rows and what hangs on them
	$lesson = static fn (string $title, ?int $course, ?int $topic = null, ?string $binned = null): int => $ins(
		'INSERT INTO m_zqth_lesson (account_id, title, course, topic, added_by_id, deleted_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, $course, $topic, $pat, $binned]);
	$comment = static function (int $pid, int $row) use ($ins, $q, $a, $pat): int
		{
		$cid = $ins('INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
			[$a, 'zqth_lesson', $pid, 'On lesson ' . $row, $pat]);
		$q('INSERT INTO m_zqth_lesson_comments (account_id, comment_id, kind, row_id) VALUES (?, ?, ?, ?)', [$a, $cid, 'zqth_lesson', $row]);

		return $cid;
		};
	$file = static function (int $pid, int $row) use ($ins, $q, $a, $pat): int
		{
		$fid = $ins('INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (?, ?, ?, NULL, ?, ?, NOW())',
			[$a, 'zqth_lesson', $pid, 'sheet-' . $row . '.pdf', $pat]);
		$q('INSERT INTO m_zqth_lesson_files (account_id, file_id, kind, row_id) VALUES (?, ?, ?, ?)', [$a, $fid, 'zqth_lesson', $row]);

		return $fid;
		};
	$commentFile = static function (int $pid, int $cid) use ($ins, $q, $a, $pat): int
		{
		$fid = $ins('INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (?, ?, ?, NULL, ?, ?, NOW())',
			[$a, 'comment', $pid, 'with-comment-' . $cid . '.png', $pat]);
		$q('INSERT INTO comment_files (account_id, file_id, kind, comment_id) VALUES (?, ?, ?, ?)', [$a, $fid, 'comment', $cid]);

		return $fid;
		};
	$gone = static fn (string $table, int $id): bool => $count('SELECT COUNT(*) FROM `' . $table . '` WHERE account_id = ? AND id = ?', [$a, $id]) === 0;

	// ------------------------------------------------------ which tables
	$purger = new ModuleThingPurger($pdo, new CommentPurger($pdo));
	$tables = $purger->tables();
	$check('db: the purger finds the table things hang on, its links and keys', ($tables['m_zqth_lesson'] ?? null) === ['comments' => 'm_zqth_lesson_comments',
		'files' => 'm_zqth_lesson_files', 'projects' => ['course'], 'items' => ['topic']], json_encode($tables['m_zqth_lesson'] ?? null));
	$check('db: ...and not one nothing hangs on, nor a link table', !isset($tables['m_zqth_note']) && !isset($tables['m_zqth_lesson_comments'])
		&& !isset($tables['m_zqth_lesson_files']));

	// ------------------------------------------------------ one row
	$r1 = $lesson('Volcano basics', $p1);
	$c1 = $comment($p1, $r1);
	$f1 = $file($p1, $r1);
	$f2 = $commentFile($p1, $c1);
	$q('INSERT INTO m_zqth_lesson_seen (account_id, user_id, row_id, seen_at) VALUES (?, ?, ?, NOW())', [$a, $pat, $r1]);

	$refused = false;

	try
		{
		$q('DELETE FROM m_zqth_lesson WHERE account_id = ? AND id = ?', [$a, $r1]);
		}
	catch (\PDOException)
		{
		$refused = true;
		}

	$check('db: the database refuses to remove a row with a comment or a file on it', $refused && !$gone('m_zqth_lesson', $r1));

	$pdo->beginTransaction();
	$n = $purger->purgeRows($a, 'm_zqth_lesson', [$r1]);
	$q('DELETE FROM m_zqth_lesson WHERE account_id = ? AND id = ?', [$a, $r1]);
	$pdo->commit();
	$check('db: purgeRows() removes its comments, the files on them and its files, so the row goes', $n >= 2 && $gone('comments', $c1)
		&& $gone('files', $f1) && $gone('files', $f2) && $gone('m_zqth_lesson', $r1), 'removed ' . $n);
	$check('db: ...its "N new" marks go with it', $count('SELECT COUNT(*) FROM m_zqth_lesson_seen WHERE account_id = ? AND row_id = ?', [$a, $r1]) === 0);
	$check('db: purgeRows() of a table nothing hangs on, or no rows, is nothing', $purger->purgeRows($a, 'm_zqth_note', [1]) === 0
		&& $purger->purgeRows($a, 'm_zqth_lesson', []) === 0);

	// ------------------------------------------------------ an item's purge
	$r2 = $lesson('On a Science unit', $p1, $i2);
	$c3 = $comment($p1, $r2);
	$f3 = $file($p1, $r2);
	$pdo->beginTransaction();
	$itemGone = (new ItemPurger($pdo))->purgeTree($a, $i2);
	$pdo->commit();
	$check('db: an item\'s purge removes what hangs on rows pointing at it, in another project too', count($itemGone) === 1
		&& $gone('items', $i2) && $gone('m_zqth_lesson', $r2) && $gone('comments', $c3) && $gone('files', $f3), json_encode($itemGone));

	// ------------------------------------------------------ a project's purge
	$r3 = $lesson('In a doomed project', $p3);
	$c4 = $comment($p3, $r3);
	$f4 = $file($p3, $r3);
	$commentFile($p3, $c4);
	$pdo->beginTransaction();
	$projGone = (new ProjectPurger($pdo))->purgeTree($a, $p3);
	$pdo->commit();
	$check('db: a project\'s purge removes what hangs on its rows, then them', count($projGone) === 1 && $gone('projects', $p3)
		&& $gone('m_zqth_lesson', $r3) && $gone('comments', $c4) && $gone('files', $f4), json_encode($projGone));

	// ------------------------------------------------------ the cleanup job
	$r4 = $lesson('Binned long ago', $p1, null, '2020-01-02 03:04:05');
	$c5 = $comment($p1, $r4);
	$f5 = $file($p1, $r4);
	$r5 = $lesson('Binned today', $p1, null, gmdate('Y-m-d H:i:s'));
	$c6 = $comment($p1, $r5);

	$job = new CleanupJob($pdo, new ProjectPurger($pdo), new ItemPurger($pdo));
	// Only the module rows' part of the job (private; no setAccessible() since PHP 8.1).
	$run = new \ReflectionMethod(CleanupJob::class, 'purgeModuleRows');
	$run->invoke($job);

	$check('db: the cleanup job removes a binned row whose days are up, with its comments and files', $gone('m_zqth_lesson', $r4)
		&& $gone('comments', $c5) && $gone('files', $f5));
	$check('db: ...with its line', $count("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = 'module.row_purged' AND target_type = 'zqth_lesson'"
		. ' AND target_id = ?', [$a, $r4]) === 1);
	$check('db: ...and leaves one binned today, and what is on it', !$gone('m_zqth_lesson', $r5) && !$gone('comments', $c6));

	// ------------------------------------------------------ core's stores, a module table's project column
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);

	$r6 = $lesson('No project', null);
	$po = (new CommentStore($pdo, $tenant))->projectsOf('m_zqth_lesson', [$r5, $r6], 'course');
	$check('db: projectsOf() reads a module table\'s project column; a row with none is left out', $po === [$r5 => $p1], json_encode($po));

	$f6 = $file($p1, $r5);
	$fs = new FileStore($pdo, $tenant);
	$lk = ['zqth_lesson' => ['link' => 'm_zqth_lesson_files', 'column' => 'row_id', 'table' => 'm_zqth_lesson', 'project' => 'course']];
	$check('db: linkProblems() with a module table\'s project column: none', $fs->linkProblems($lk) === [], json_encode($fs->linkProblems($lk)));
	$q('UPDATE files SET project_id = ? WHERE account_id = ? AND id = ?', [$p2, $a, $f6]);
	$check('db: ...and a file in another project than its row is found', count($fs->linkProblems($lk)) === 1, json_encode($fs->linkProblems($lk)));
	$q('UPDATE files SET project_id = ? WHERE account_id = ? AND id = ?', [$p1, $a, $f6]);
	$st = $fs->stateOf('m_zqth_lesson', 'm_zqth_lesson_files', 'row_id', 'file_id', $f6, 'course');
	$check('db: stateOf() reads its project from that column', is_array($st) && $st['id'] === $r5 && $st['projectId'] === $p1 && $st['deletedAt'] !== null,
		json_encode($st));
	}
catch (\Throwable $e)
	{
	$check('db: ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());

	if ($pdo->inTransaction())
		{
		$pdo->rollBack();
		}
	}
finally
	{
	try
		{
		$dropAll();

		if ($a !== null)
			{
			bfm_selftest_purge($pdo, $a);
			$q('DELETE FROM accounts WHERE id = ?', [$a]);
			}
		}
	catch (\Throwable $e)
		{
		$check('db: everything made is removed', false, get_class($e) . ': ' . $e->getMessage());
		}
	}
