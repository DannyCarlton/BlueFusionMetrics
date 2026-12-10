<?php
declare(strict_types=1);

/**
 * C7 self-test, sections DB and R: the search tables against the real
 * database (C7-BUILDPLAN.md sections 2-4; build steps 1-3), in a
 * throwaway account removed at the end. Included by bin/c7-selftest.php,
 * which supplies $check(name, ok, detail), $throws(fn, class) and
 * $basePath.
 *
 * The things are written straight into their tables: the readers read
 * the tables, never the services, so this tests exactly what they see.
 *
 *   DB migration 0014's shape
 *   R  each kind refreshed: its row, needs, group, author, done and bin
 *      marks (its own and its place's), its words (title words only where
 *      the title is its own; link addresses never); unchanged text keeps
 *      its words; changed text replaces them; gone is removed; the cap;
 *      the account lock
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Container;
use Bfm\Core\Search\SearchIndexer;
use Bfm\Core\Search\SearchKinds;
use Bfm\Core\Search\SearchWords;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$boot = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($boot);
	$pdo = $boot->get(\PDO::class);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$accountId = null;

	try
		{
		// ===================================================================
		// DB  Migration 0014
		// ===================================================================
		$hasTable = static fn (string $t): bool => (int) $one(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t', ['t' => $t]) === 1;
		$keyCols = static fn (string $t, string $k): string => (string) $one(
			'SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :k',
			['t' => $t, 'k' => $k]);
		$fkDelete = static fn (string $t, string $name): string => (string) $one(
			'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = :n',
			['t' => $t, 'n' => $name]);
		$colType = static fn (string $t, string $c): string => strtolower((string) $one(
			'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', ['t' => $t, 'c' => $c]));

		foreach (['search_docs', 'search_words', 'search_state'] as $t)
			{
			$check("DB table {$t} exists", $hasTable($t));
			}

		$check('DB search_docs: one row per thing', $keyCols('search_docs', 'uq_search_docs_thing') === 'account_id,kind,thing_id');
		$check('DB search_docs: comments under their thing', $keyCols('search_docs', 'idx_search_docs_group') === 'account_id,group_kind,group_id');
		$check('DB search_docs: the permission check\'s index', $keyCols('search_docs', 'idx_search_docs_project') === 'account_id,project_id,kind');
		$check('DB search_docs: the rebuild\'s index', $keyCols('search_docs', 'idx_search_docs_rules') === 'account_id,rules');
		$check('DB search_words: the key leads with account and word', $keyCols('search_words', 'PRIMARY') === 'account_id,word,doc_id,in_title');
		$check('DB search_words: words are bytes, never a collation (Q5 A)', $colType('search_words', 'word') === 'varbinary(160)', $colType('search_words', 'word'));
		$check('DB search_words: no second index on account alone', (int) $one(
			"SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'search_words'") === 2,
			'expected PRIMARY and doc_id only');
		$check('DB words go with their piece', $fkDelete('search_words', 'fk_search_words_doc_id') === 'CASCADE');
		$check('DB pieces go with their project', $fkDelete('search_docs', 'fk_search_docs_project_id') === 'CASCADE');
		$check('DB everything goes with the account', $fkDelete('search_docs', 'fk_search_docs_account') === 'CASCADE'
			&& $fkDelete('search_words', 'fk_search_words_account') === 'CASCADE' && $fkDelete('search_state', 'fk_search_state_account_id') === 'CASCADE');
		$check('DB search_state: one row per account', $keyCols('search_state', 'PRIMARY') === 'account_id');

		// ===================================================================
		// Setup
		// ===================================================================
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c7-index', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);
		$a         = $accountId;

		$mkUser = static function (string $login, string $name) use ($pdo, $a, $keys): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, 0, 1, NOW())'
			)->execute(['a' => $a, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);

			return (int) $pdo->lastInsertId();
			};

		$pat  = $mkUser('pat@c7.local', 'Pat');
		$anna = $mkUser('anna@c7.local', 'Anna');

		$ins = static function (string $sql, array $p) use ($pdo): int
			{
			$pdo->prepare($sql)->execute($p);
			return (int) $pdo->lastInsertId();
			};

		$project = static fn (string $name, string $desc, ?int $parent = null): int => $ins(
			'INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
			[$a, $parent, $name, $desc, $pat]);
		$item = static fn (int $pid, string $title, ?string $notes, int $by): int => $ins(
			'INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at) VALUES (?, ?, NULL, 1, ?, ?, 1, ?, NOW())',
			[$a, $pid, $title, $notes, $by]);
		$comment = static fn (string $kind, int $pid, string $body, int $by): int => $ins(
			'INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
			[$a, $kind, $pid, $body, $by]);
		$link = static fn (string $table, string $col, int $commentId, string $kind, int $thing) => $q(
			"INSERT INTO `{$table}` (account_id, comment_id, kind, `{$col}`) VALUES (?, ?, ?, ?)", [$a, $commentId, $kind, $thing]);
		$folder = static function (int $pid, string $name, ?int $parent, string $parentPath) use ($ins, $q, $a, $pat): int
			{
			$depth = substr_count($parentPath, '/');
			$id    = $ins('INSERT INTO folders (account_id, project_id, parent_id, name, path, depth, author_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
				[$a, $pid, $parent, $name, 'tmp', max(1, $depth), $pat]);
			$q('UPDATE folders SET path = ? WHERE id = ?', [($parentPath === '' ? '/' : $parentPath) . $id . '/', $id]);

			return $id;
			};
		$file = static fn (string $kind, int $pid, ?int $folderId, string $name, int $by): int => $ins(
			'INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
			[$a, $kind, $pid, $folderId, $name, $by]);

		$ix = new SearchIndexer($pdo, SearchKinds::core());

		$doc = static fn (string $kind, int $id): array|false => $q(
			'SELECT * FROM search_docs WHERE account_id = ? AND kind = ? AND thing_id = ?', [$a, $kind, $id])->fetch(\PDO::FETCH_ASSOC);
		/** word => [in_title => uses] */
		$words = static function (string $kind, int $id) use ($q, $a): array
			{
			$out = [];

			foreach ($q('SELECT w.word, w.in_title, w.uses FROM search_words w JOIN search_docs d ON d.id = w.doc_id
				WHERE d.account_id = ? AND d.kind = ? AND d.thing_id = ?', [$a, $kind, $id])->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$out[(string) $r['word']][(int) $r['in_title']] = (int) $r['uses'];
				}

			return $out;
			};

		// ===================================================================
		// R  Refreshing each kind
		// ===================================================================
		$check('R no ids: nothing read, nothing written', $ix->refresh($a, 'item', []) === ['written' => 0, 'removed' => 0, 'words' => 0]);

		// ---------------------------------------------------------- project
		$eng = $project('English Literature', "**Read** the [chapter list](https://example.com/chapters) by Friday.\n\nAP *Biology* too");
		$r   = $ix->refresh($a, 'project', [$eng]);
		$d   = $doc('project', $eng);
		$pw  = $words('project', $eng);

		$check('R project: a row, written with its words', $d !== false && $r === ['written' => 1, 'removed' => 0, 'words' => 1], json_encode($r));
		$check('R project: shown as itself, in itself, needing only to see the project', $d !== false && $d['group_kind'] === 'project'
			&& (int) $d['group_id'] === $eng && (int) $d['project_id'] === $eng && $d['needs'] === '');
		$check('R project: title, author, rules', $d !== false && $d['title'] === 'English Literature' && (int) $d['author_id'] === $pat
			&& (int) $d['rules'] === SearchWords::RULES);
		$check('R project: its name\'s words are title words', ($pw['english'][1] ?? 0) === 1 && ($pw['literature'][1] ?? 0) === 1);
		$check('R project: its description\'s words are text words, short ones too', isset($pw['read'][0], $pw['chapter'][0], $pw['friday'][0], $pw['ap'][0], $pw['biology'][0]));
		$check('R project: a link\'s address is not a word', !isset($pw['example']) && !isset($pw['https']) && !isset($pw['chapters']));
		$check('R project: formatting is gone from the stored text', $d !== false && $d['body'] === 'Read the chapter list by Friday. AP Biology too', $d['body'] ?? '');

		// ------------------------------------------------------------ item
		$essay = $item($eng, 'Essay draft', 'Write about *photosynthesis* and photos', $anna);
		$ix->refresh($a, 'item', [$essay]);
		$d     = $doc('item', $essay);
		$iw    = $words('item', $essay);

		$check('R item: needs item.view, shown as itself', $d !== false && $d['needs'] === 'item.view' && $d['group_kind'] === 'item' && (int) $d['group_id'] === $essay);
		$check('R item: who added it', $d !== false && (int) $d['author_id'] === $anna);
		$check('R item: not done, not in the bin', $d !== false && (int) $d['done'] === 0 && (int) $d['in_bin'] === 0);
		$check('R item: title words and notes words', isset($iw['essay'][1], $iw['draft'][1], $iw['photosynthesis'][0], $iw['photos'][0]));
		$check('R item: the words are this account\'s', (int) $one('SELECT COUNT(*) FROM search_words WHERE account_id <> ? AND doc_id = ?', [$a, (int) $d['id']]) === 0);
		$check('R a starts-with search is one range of the key', (int) $one(
			"SELECT COUNT(*) FROM search_words WHERE account_id = ? AND word LIKE 'photo%'", [$a]) === 2);

		$docId = (int) $d['id'];
		$hash  = $d['words_hash'];
		$q('UPDATE items SET completed_at = NOW() WHERE id = ?', [$essay]);
		$r = $ix->refresh($a, 'item', [$essay]);
		$d = $doc('item', $essay);
		$check('R item: done after it is marked done', $d !== false && (int) $d['done'] === 1);
		$check('R unchanged text keeps its words (a mark costs one row)', $r === ['written' => 1, 'removed' => 0, 'words' => 0] && $d['words_hash'] === $hash
			&& $words('item', $essay) === $iw, json_encode($r));
		$check('R the row keeps its number', $d !== false && (int) $d['id'] === $docId);

		$r2 = $ix->refresh($a, 'item', [$essay]);
		$check('R refreshing twice changes nothing', $r2 === $r && $doc('item', $essay) == $d && $words('item', $essay) === $iw);

		$q('UPDATE items SET title = ? WHERE id = ?', ['Final essay', $essay]);
		$r  = $ix->refresh($a, 'item', [$essay]);
		$iw = $words('item', $essay);
		$check('R a changed title replaces its words', $r['words'] === 1 && isset($iw['final'][1], $iw['essay'][1]) && !isset($iw['draft']));

		$q('UPDATE items SET deleted_at = NOW() WHERE id = ?', [$essay]);
		$ix->refresh($a, 'item', [$essay]);
		$check('R item: in the bin after it is binned (kept, marked)', ($doc('item', $essay)['in_bin'] ?? null) === 1 || (int) ($doc('item', $essay)['in_bin'] ?? 0) === 1);
		$q('UPDATE items SET deleted_at = NULL, completed_at = NULL WHERE id = ?', [$essay]);
		$ix->refresh($a, 'item', [$essay]);

		// ------------------------------------------------------ discussion
		$open  = $comment('discussion', $eng, 'Meet at the museum, ask @[Anna](u:' . $anna . ')', $pat);
		$trip  = $ins('INSERT INTO discussions (account_id, project_id, title, opening_comment_id, last_activity_at, created_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
			[$a, $eng, 'Field trip', $open]);
		$link('discussion_comments', 'discussion_id', $open, 'discussion', $trip);

		$ix->refresh($a, 'discussion', [$trip]);
		$d  = $doc('discussion', $trip);
		$dw = $words('discussion', $trip);
		$check('R discussion: needs comment.view, written by its opening post\'s author', $d !== false && $d['needs'] === 'comment.view' && (int) $d['author_id'] === $pat);
		$check('R discussion: its title and its opening post', isset($dw['field'][1], $dw['trip'][1], $dw['museum'][0]));
		$check('R discussion: a mention is the name, not its number', isset($dw['anna'][0]) && !isset($dw['u']) && !isset($dw[(string) $anna]));

		$r = $ix->refresh($a, 'comment', [$open]);
		$check('R an opening post is not a comment of its own', $doc('comment', $open) === false && $r['written'] === 0);

		// --------------------------------------------------------- comments
		$onItem = $comment('item', $eng, 'Pat said the date is Friday', $anna);
		$link('item_comments', 'item_id', $onItem, 'item', $essay);
		$reply  = $comment('discussion', $eng, 'Bring a lunch', $anna);
		$link('discussion_comments', 'discussion_id', $reply, 'discussion', $trip);

		$ix->refresh($a, 'comment', [$onItem, $reply]);
		$d  = $doc('comment', $onItem);
		$cw = $words('comment', $onItem);
		$check('R comment on an item: shown under the item, needing its view too', $d !== false && $d['group_kind'] === 'item' && (int) $d['group_id'] === $essay
			&& $d['needs'] === 'comment.view,item.view');
		$check('R comment: its title is its thing\'s, for display only', $d !== false && $d['title'] === 'Final essay'
			&& array_filter($cw, static fn (array $f): bool => isset($f[1])) === [] && !isset($cw['final']));
		$check('R comment: its own words, and its author', isset($cw['date'][0], $cw['friday'][0]) && (int) $d['author_id'] === $anna);
		$d = $doc('comment', $reply);
		$check('R comment in a discussion: needs comment.view only', $d !== false && $d['group_kind'] === 'discussion' && (int) $d['group_id'] === $trip
			&& $d['needs'] === 'comment.view');

		$q('UPDATE items SET completed_at = NOW(), deleted_at = NOW() WHERE id = ?', [$essay]);
		$ix->refresh($a, 'comment', [$onItem]);
		$d = $doc('comment', $onItem);
		$check('R comment: done and in the bin with its item', $d !== false && (int) $d['done'] === 1 && (int) $d['in_bin'] === 1);
		$q('UPDATE items SET completed_at = NULL, deleted_at = NULL WHERE id = ?', [$essay]);
		$ix->refresh($a, 'comment', [$onItem]);

		$q('UPDATE comments SET deleted_at = NOW() WHERE id = ?', [$reply]);
		$ix->refresh($a, 'comment', [$reply]);
		$check('R comment: in the bin itself', (int) ($doc('comment', $reply)['in_bin'] ?? 0) === 1);

		// ----------------------------------------------- folders and files
		$top    = $folder($eng, 'Worksheets', null, '');
		$inner  = $folder($eng, 'Week 1', $top, '/' . $top . '/');
		$scan   = $file('project', $eng, $inner, 'scan0042.pdf', $pat);
		$ix->refresh($a, 'folder', [$top, $inner]);
		$ix->refresh($a, 'file', [$scan]);
		$d  = $doc('file', $scan);
		$fw = $words('file', $scan);
		$check('R file: needs file.view, shown as itself, by its name', $d !== false && $d['needs'] === 'file.view' && $d['group_kind'] === 'file'
			&& isset($fw['scan0042'][1], $fw['pdf'][1]) && $d['body'] === '');
		$check('R folder: needs file.view, by its name', ($doc('folder', $inner)['needs'] ?? '') === 'file.view' && isset($words('folder', $inner)['week'][1]));

		$q('UPDATE folders SET deleted_at = NOW() WHERE id = ?', [$top]);
		$ix->refresh($a, 'folder', [$top, $inner]);
		$ix->refresh($a, 'file', [$scan]);
		$check('R a folder in the bin takes the folders beneath it', (int) ($doc('folder', $inner)['in_bin'] ?? 0) === 1);
		$check('R ...and the files in them', (int) ($doc('file', $scan)['in_bin'] ?? 0) === 1);
		$q('UPDATE folders SET deleted_at = NULL WHERE id = ?', [$top]);

		$onFile = $comment('file', $eng, 'Page two is blurry', $anna);
		$link('file_comments', 'file_id', $onFile, 'file', $scan);
		$ix->refresh($a, 'comment', [$onFile]);
		$d = $doc('comment', $onFile);
		$check('R comment on a file: shown under the file, needing file.view too', $d !== false && $d['group_kind'] === 'file' && (int) $d['group_id'] === $scan
			&& $d['needs'] === 'comment.view,file.view' && $d['title'] === 'scan0042.pdf');

		$attached = $file('item', $eng, null, 'worksheet.docx', $anna);
		$q('INSERT INTO item_files (account_id, file_id, kind, item_id) VALUES (?, ?, ?, ?)', [$a, $attached, 'item', $essay]);
		$ix->refresh($a, 'file', [$attached]);
		$d = $doc('file', $attached);
		$check('R a file on an item: its own result, needing the item\'s view too', $d !== false && $d['group_kind'] === 'file' && $d['needs'] === 'file.view,item.view');
		$q('UPDATE items SET completed_at = NOW() WHERE id = ?', [$essay]);
		$ix->refresh($a, 'file', [$attached]);
		$check('R a file on a done item is done', (int) ($doc('file', $attached)['done'] ?? 0) === 1);
		$q('UPDATE items SET completed_at = NULL WHERE id = ?', [$essay]);

		$postFile = $file('comment', $eng, null, 'map.png', $pat);
		$q('INSERT INTO comment_files (account_id, file_id, kind, comment_id) VALUES (?, ?, ?, ?)', [$a, $postFile, 'comment', $open]);
		$ix->refresh($a, 'file', [$postFile]);
		$d = $doc('file', $postFile);
		$check('R a file on a discussion post: needs comment.view and file.view', $d !== false && $d['needs'] === 'comment.view,file.view');
		$q('UPDATE discussions SET deleted_at = NOW() WHERE id = ?', [$trip]);
		$ix->refresh($a, 'file', [$postFile]);
		$check('R ...in the bin with its discussion', (int) ($doc('file', $postFile)['in_bin'] ?? 0) === 1);
		$q('UPDATE discussions SET deleted_at = NULL WHERE id = ?', [$trip]);

		// ----------------------------------------------------- gone, cap
		$docOnItem = (int) $doc('comment', $onItem)['id'];
		$q('DELETE FROM comments WHERE id = ?', [$onItem]);
		$r = $ix->refresh($a, 'comment', [$onItem]);
		$check('R a thing gone for good is removed, words and all', $r['removed'] === 1 && $doc('comment', $onItem) === false
			&& (int) $one('SELECT COUNT(*) FROM search_words WHERE doc_id = ?', [$docOnItem]) === 0, json_encode($r));
		$check('R removing what is not there removes nothing', $ix->refresh($a, 'comment', [$onItem])['removed'] === 0);
		$check('R an unknown kind writes nothing', $ix->refresh($a, 'osh_lesson', [1]) === ['written' => 0, 'removed' => 0, 'words' => 0]);
		$check('R another account\'s thing is not read', $ix->refresh($a + 1000000, 'item', [$essay])['written'] === 0);

		$big = $comment('item', $eng, str_repeat('long words here ', 6000), $anna);
		$link('item_comments', 'item_id', $big, 'item', $essay);
		$ix->refresh($a, 'comment', [$big]);
		$check('R a long text is kept to 65,000 bytes', strlen((string) ($doc('comment', $big)['body'] ?? '')) <= SearchWords::MAX_TEXT
			&& strlen((string) ($doc('comment', $big)['body'] ?? '')) > 60000);

		// --------------------------------------------------- rebuild's walk
		$k = $ix->kinds();
		$check('R the rebuild\'s walk: ids after one, in order', $k->after('comment', $pdo, $a, 0, 2) === [$open, $reply]
			&& $k->after('comment', $pdo, $a, $reply, 100) === [$onFile, $big], json_encode($k->after('comment', $pdo, $a, 0, 100)));
		$check('R the walk is this account\'s', $k->after('item', $pdo, $a + 1000000, 0, 10) === []);

		// ----------------------------------------------------------- lock
		$other = new Container();
		((require $basePath . '/core/services.php')(bfm_config()))($other);
		$ix2 = new SearchIndexer($other->get(\PDO::class), SearchKinds::core());

		$inside = null;
		$ran    = $ix->withLock($a, 0, static function () use ($ix2, $a, &$inside): void
			{
			$inside = $ix2->withLock($a, 0, static function (): void {});
			});
		$check('R the account lock: held, a second writer is turned away', $ran === true && $inside === false);
		$check('R the account lock: released after', $ix2->withLock($a, 0, static function (): void {}) === true);
		$check('R the account lock: other accounts are not held', $ix->withLock($a, 0, static function () use ($ix2, $a, &$inside): void
			{
			$inside = $ix2->withLock($a + 1, 0, static function (): void {});
			}) && $inside === true);
		$check('R the lock\'s name carries the database, so installtest and the site never share one',
			preg_match('/\Abfm_search_[0-9a-f]{16}_' . $a . '\z/', $ix->lockName($a)) === 1 && strlen($ix->lockName($a)) <= 64);
		$check('R the lock is released when its work throws', $throws(static fn () => $ix->withLock($a, 0, static function (): void
			{
			throw new \RuntimeException('boom');
			}), \RuntimeException::class) && $ix2->withLock($a, 0, static function (): void {}) === true);

		// ------------------------------------------------- inside a caller's transaction
		$pdo->beginTransaction();
		$ix->refresh($a, 'project', [$eng]);
		$check('R refresh joins the caller\'s transaction, never commits it', $pdo->inTransaction());
		$pdo->rollBack();
		}
	finally
		{
		if ($accountId !== null)
			{
			bfm_selftest_purge($pdo, $accountId);
			$check('R purging the account\'s projects took its search rows', (int) $one('SELECT COUNT(*) FROM search_docs WHERE account_id = ?', [$accountId]) === 0
				&& (int) $one('SELECT COUNT(*) FROM search_words WHERE account_id = ?', [$accountId]) === 0);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
