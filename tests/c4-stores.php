<?php
declare(strict_types=1);

/**
 * C4 self-test, sections Q, D, R, M, U, A: the stores and saving
 * (C4-BUILDPLAN.md §2, §4 step 12, §6; build step 6), against the real
 * database in throwaway accounts removed at the end, with a storage folder
 * of its own. Included by bin/c4-selftest.php, which supplies
 * $check(name, ok, detail) and $basePath.
 *
 *   Q  keys: what the database itself refuses (a folder on a non-project
 *      file, the wrong kind's link table, a second link row, another
 *      file's version, a stored file still in use, two folders of one name,
 *      a 16th level) and what deleting a file takes with it
 *   D  folders: paths and depth, the trail, moving (into itself or below
 *      refused, too deep refused, a name clash refused, between projects
 *      with their files), 15 levels and no more, paths agree after moves
 *   R  stored files and versions: totals, nothing removed while a version
 *      points at it, orphans, numbering, current, untouched originals
 *   M  no-login links (live, used, withdrawn, expired) and added kinds
 *   U  saving: rows and disk together, a new version, the caller's own
 *      rows in the same transaction, a failure leaves nothing on disk or
 *      in the database, the site total checked again under a lock (two
 *      uploads into the last space: one fits), every file's link rows
 *   A  wiring: the stores and FileSaver are machinery, not on Deps
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Comments\CommentStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Connection;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Files\CheckedUpload;
use Bfm\Core\Files\FileKindRules;
use Bfm\Core\Files\FileKindStore;
use Bfm\Core\Files\FileLinkStore;
use Bfm\Core\Files\FileSaver;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\FileStore;
use Bfm\Core\Files\FileVersionStore;
use Bfm\Core\Files\FolderStore;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Files\UploadRefused;
use Bfm\Core\Items\AssigneeStore;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Projects\ProjectStatusStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Projects\ProjectVisitStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsStore;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
require_once dirname(__DIR__) . '/tests/C4Fixtures.php';

(static function () use ($check, $basePath): void
	{
	$container = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($container);
	$pdo = $container->get(\PDO::class);

	$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-stores-' . bin2hex(random_bytes(6));
	$pkg  = $base . DIRECTORY_SEPARATOR . 'pkg';
	mkdir($pkg . DIRECTORY_SEPARATOR . 'public', 0770, true);
	mkdir($pkg . DIRECTORY_SEPARATOR . 'storage', 0770, true);
	$storeRoot = $pkg . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'files';

	$rmTree = static function (string $dir) use (&$rmTree): void
		{
		if (is_file($dir) || is_link($dir))
			{
			@unlink($dir);
			return;
			}

		if (!is_dir($dir))
			{
			return;
			}

		foreach (scandir($dir) ?: [] as $f)
			{
			if ($f !== '.' && $f !== '..')
				{
				$rmTree($dir . DIRECTORY_SEPARATOR . $f);
				}
			}

		@rmdir($dir);
		};

	/** True when $fn throws a PDOException whose message names $needle. */
	$refusedBy = static function (callable $fn, string $needle): bool
		{
		try
			{
			$fn();
			}
		catch (\PDOException $e)
			{
			return str_contains($e->getMessage(), $needle);
			}

		return false;
		};

	/** The message $fn throws with (of $class), or '' when it does not. */
	$thrown = static function (callable $fn, string $class = \Throwable::class): string
		{
		try
			{
			$fn();
			}
		catch (\Throwable $e)
			{
			return $e instanceof $class ? ($e->getMessage() !== '' ? $e->getMessage() : get_class($e)) : '';
			}

		return '';
		};

	$accountIds = [];
	$pdo2       = null;

	try
		{
		// ===================================================================
		// Setup: an account, people, projects, an item, a comment
		// ===================================================================
		$mkAccount = static function (string $name) use ($pdo, &$accountIds): int
			{
			$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
				->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4))]);
			$id           = (int) $pdo->lastInsertId();
			$accountIds[] = $id;

			return $id;
			};

		$accountId = $mkAccount('c4-selftest');
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);

		$logger   = new Logger($base);
		$tool     = new ToolAccess('c4-selftest');
		$toolLog  = new ActivityLog($pdo, $tenant, null);
		$setStore = new SettingsStore($pdo, $tenant);
		$settings = new Settings($setStore, $logger);
		$engine   = new PermissionEngine(
			PermissionRegistry::core(), new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant),
			new ProjectStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $logger,
		);
		$projects = new ProjectService(
			$tool, new ProjectStore($pdo, $tenant), new ProjectStatusStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
			new ItemStore($pdo, $tenant), new ProjectVisitStore($pdo, $tenant), new MembershipStore($pdo, $tenant), new RoleStore($pdo, $tenant),
			new UserAccessStore($pdo, $tenant), $engine, new ProjectPurger($pdo), $settings, $toolLog, new Transaction($pdo), null,
			new AssigneeStore($pdo, $tenant),
		);
		$items = new ItemService(
			$tool, new ItemStore($pdo, $tenant), new AssigneeStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
			new UserAccessStore($pdo, $tenant), $engine, new ItemPurger($pdo), $settings, $toolLog, new Transaction($pdo), null,
			new UserLinkStore($pdo, $tenant),
		);

		$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
			{
			$s = $pdo->prepare($sql);
			$s->execute($p);
			return $s;
			};
		$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

		$mkUser = static function (string $login, string $name) use ($pdo, $accountId, $keys): int
			{
			$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
				->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);

			return (int) $pdo->lastInsertId();
			};

		$owner = $mkUser('owner@c4.local', 'Owner');
		$anna  = $mkUser('anna@c4.local', 'Anna');
		$pat   = $mkUser('pat@c4.local', 'Pat');
		$lists = [['name' => 'List', 'plural' => 'Lists'], ['name' => 'Task', 'plural' => 'Tasks']];
		$P     = $projects->create(['name' => 'Files', 'levels' => $lists], null, $owner);
		$P2    = $projects->create(['name' => 'Other', 'levels' => $lists], null, $owner);
		$I     = $items->create($P, null, ['title' => 'Worksheet item'])[0];

		$storage = new FileStorage($storeRoot, $pkg . DIRECTORY_SEPARATOR . 'public');
		$storage->checkPlacement();

		$sf = new StoredFileStore($pdo, $tenant);
		$fs = new FileStore($pdo, $tenant);
		$vs = new FileVersionStore($pdo, $tenant);
		$fo = new FolderStore($pdo, $tenant);
		$ls = new FileLinkStore($pdo, $tenant);
		$ks = new FileKindStore($pdo, $tenant);
		$cs = new CommentStore($pdo, $tenant);

		$blob = static fn (int $size = 10): int => $sf->add(bin2hex(random_bytes(16)), $size, random_bytes(32));

		/** A file with version 1 pointing at a new stored file, written straight to the stores. */
		$rawFile = static function (string $kind, ?int $folder = null, string $name = 'a.txt', string $ending = 'txt', int $project = 0) use ($fs, $vs, $blob, $owner, $P): array
			{
			$fid = $fs->insert($kind, $project !== 0 ? $project : $P, $folder, $name, $owner, null);
			$sid = $blob();
			$vid = $vs->add([
				'fileId' => $fid, 'number' => 1, 'storedFileId' => $sid, 'originalStoredFileId' => null, 'thumbStoredFileId' => null,
				'uploadedName' => $name, 'ending' => $ending, 'contentType' => 'text/plain', 'width' => null, 'height' => null,
				'locationFound' => false, 'scanState' => 'none', 'uploadedBy' => $owner, 'writtenBy' => null,
				]);
			$fs->setCurrentVersion($fid, $vid);

			return ['file' => $fid, 'version' => $vid, 'stored' => $sid];
			};

		$dropFile = static function (int $fileId) use ($q): void
			{
			$q('UPDATE files SET current_version_id = NULL WHERE id = :f', ['f' => $fileId]);
			$q('DELETE FROM files WHERE id = :f', ['f' => $fileId]);
			};

		// ===================================================================
		// Q  Keys: the database refuses what the stores must never write
		// ===================================================================
		$F1 = $rawFile('item');
		$fs->link('item_files', 'item_id', $F1['file'], 'item', $I);
		$docs = $fo->create($P, null, 'Docs', $owner);

		$check('Q a file on an item cannot sit in a folder (CHECK)', $refusedBy(fn () => $q(
			"INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (:a, 'item', :p, :f, 'x', :u, NOW())",
			['a' => $accountId, 'p' => $P, 'f' => $docs, 'u' => $owner]), 'chk_files_folder'));
		$check('Q and the store refuses it first', $thrown(fn () => $fs->insert('item', $P, $docs, 'x', $owner, null), \LogicException::class) !== '');
		$check('Q a link row of the wrong kind is refused (CHECK)', $refusedBy(fn () => $q(
			"INSERT INTO item_files (account_id, file_id, kind, item_id) VALUES (:a, :f, 'comment', :i)",
			['a' => $accountId, 'f' => $F1['file'], 'i' => $I]), 'chk_item_files_kind'));
		$check('Q a second link row for one file is refused', $refusedBy(fn () => $fs->link('item_files', 'item_id', $F1['file'], 'item', $I), 'Duplicate'));
		$check('Q an item holding files cannot be deleted under them', $refusedBy(fn () => $q('DELETE FROM items WHERE id = :i', ['i' => $I]), 'item_files'));

		$F2 = $rawFile('project');
		$check('Q a file\'s current version must be its own', $refusedBy(fn () => $fs->setCurrentVersion($F2['file'], $F1['version']), 'fk_files_current_version'));
		$check('Q a stored file a version uses cannot be deleted', $refusedBy(fn () => $q('DELETE FROM stored_files WHERE id = :s', ['s' => $F1['stored']]), 'fk_file_versions_stored_file_id'));
		$check('Q a no-login link to another file\'s version is refused', $refusedBy(fn () => $ls->create($F2['file'], $F1['version'], random_bytes(32), $owner, 7), 'fk_file_links_version'));
		$check('Q version number 0 is refused (CHECK)', $refusedBy(fn () => $q('UPDATE file_versions SET number = 0 WHERE id = :v', ['v' => $F1['version']]), 'chk_file_versions_number'));
		$check('Q two top-level folders of one name are refused (letter case ignored)', $refusedBy(fn () => $fo->create($P, null, 'docs', $owner), 'uq_folders_name'));
		$check('Q the same name inside another folder is fine', $fo->create($P, $docs, 'Docs', $owner) > 0);
		$check('Q the same name in another project is fine', $fo->create($P2, null, 'Docs', $owner) > 0);
		$check('Q a folder 16 levels deep is refused (CHECK)', $refusedBy(fn () => $q('UPDATE folders SET depth = 16 WHERE id = :f', ['f' => $docs]), 'chk_folders_depth'));

		$cid = $cs->insert('item', $P, 'A comment', $owner, null);
		$cs->link('item_comments', 'item_id', $cid, 'item', $I);
		$check('Q an item file cannot also be a comment\'s (two-column key)', $refusedBy(fn () => $q(
			"INSERT INTO comment_files (account_id, file_id, kind, comment_id) VALUES (:a, :f, 'comment', :c)",
			['a' => $accountId, 'f' => $F1['file'], 'c' => $cid]), 'fk_comment_files_file'));
		$check('Q a comment on an item cannot be put on a file (file_comments needs kind file)', $refusedBy(fn () => $q(
			"INSERT INTO file_comments (account_id, comment_id, kind, file_id) VALUES (:a, :c, 'file', :f)",
			['a' => $accountId, 'c' => $cid, 'f' => $F2['file']]), 'fk_file_comments_comment'));

		$F3 = $rawFile('item');
		$fs->link('item_files', 'item_id', $F3['file'], 'item', $I);
		$ls->create($F3['file'], $F3['version'], random_bytes(32), $owner, 7);
		$check('Q a file cannot be deleted while it points at its current version', $refusedBy(fn () => $q('DELETE FROM files WHERE id = :f', ['f' => $F3['file']]), 'fk_'));
		$dropFile($F3['file']);
		$check('Q deleting a file takes its versions, link row and links', (int) $one('SELECT COUNT(*) FROM file_versions WHERE file_id = :f', ['f' => $F3['file']]) === 0
			&& (int) $one('SELECT COUNT(*) FROM item_files WHERE file_id = :f', ['f' => $F3['file']]) === 0
			&& (int) $one('SELECT COUNT(*) FROM file_links WHERE file_id = :f', ['f' => $F3['file']]) === 0);
		$check('Q but leaves its stored file, for the purge to decide', $sf->find($F3['stored']) !== null);
		$dropFile($F2['file']);

		// ===================================================================
		// D  Folders
		// ===================================================================
		$A  = $fo->create($P, null, 'Alpha', $owner);
		$B  = $fo->create($P, $A, 'Beta', $owner);
		$C  = $fo->create($P, $B, 'Gamma', $owner);
		$Z  = $fo->create($P, null, 'Zeta', $owner);
		$fA = $fo->find($A);
		$fC = $fo->find($C);
		$check('D paths hold every folder above', $fA['path'] === "/{$A}/" && $fC['path'] === "/{$A}/{$B}/{$C}/", $fC['path']);
		$check('D depth counts from 1 at the top', $fA['depth'] === 1 && $fC['depth'] === 3);
		$check('D the trail runs top first', array_column($fo->trail($C), 'name') === ['Alpha', 'Beta', 'Gamma']);
		$check('D a subtree is the folder and all under it', $fo->subtreeIds($A) === [$A, $B, $C]);
		$check('D height', $fo->height($A) === 3 && $fo->height($C) === 1);
		$check('D the top level by name', array_column($fo->children($P, null), 'name') === ['Alpha', 'Docs', 'Zeta']);
		$check('D nameTaken ignores letter case and the folder itself', $fo->nameTaken($P, null, 'ALPHA') && !$fo->nameTaken($P, null, 'Alpha', $A) && !$fo->nameTaken($P, $A, 'Alpha'));

		$check('D moving into itself is refused', $fo->moveProblem($A, $A) === 'A folder cannot be moved into itself.');
		$check('D moving into a folder inside it is refused', $fo->moveProblem($A, $C) === 'A folder cannot be moved into a folder inside it.');
		$check('D and move() refuses it too', $thrown(fn () => $fo->move($A, $C), \LogicException::class) !== '');
		$check('D a folder of another project is not found', $fo->moveProblem($A, $fo->children($P2, null)[0]['id']) === 'That folder was not found.');

		$fo->move($B, $Z);
		$check('D moved: the folder and everything under it have new paths', $fo->find($B)['path'] === "/{$Z}/{$B}/" && $fo->find($C)['path'] === "/{$Z}/{$B}/{$C}/"
			&& $fo->find($B)['parentId'] === $Z && $fo->find($C)['parentId'] === $B);
		$fo->move($B, null);
		$check('D moved to the top: depth goes down', $fo->find($B)['depth'] === 1 && $fo->find($C)['depth'] === 2 && $fo->find($B)['parentId'] === null);
		$check('D paths agree with their parents after the moves', $fo->treeProblems() === [], implode('; ', $fo->treeProblems()));

		$fo->create($P, $A, 'Beta', $owner);
		$check('D moving next to a folder of the same name is refused', $refusedBy(fn () => $fo->move($B, $A), 'uq_folders_name'));
		$check('D nothing moved', $fo->find($B)['parentId'] === null && $fo->treeProblems() === []);

		// 15 levels and no more
		$chain = [];
		$parent = null;

		for ($n = 1; $n <= FolderStore::MAX_DEPTH; $n++)
			{
			$parent  = $fo->create($P, $parent, "L{$n}", $owner);
			$chain[] = $parent;
			}

		$check('D 15 levels are fine', $fo->find($chain[14])['depth'] === 15);
		$check('D a 16th is refused', $thrown(fn () => $fo->create($P, $chain[14], 'L16', $owner), \LogicException::class) !== '');
		$check('D moving a tree too deep is refused', $fo->moveProblem($B, $chain[13]) === 'Moved there, its folders would go more than 15 levels deep.');
		$check('D moving it as deep as allowed is fine', $fo->moveProblem($B, $chain[12]) === '');

		// between projects, with the files inside following
		$inC = $rawFile('project', $C, 'inside.txt');
		$pdo->beginTransaction();
		$moved = $fo->move($B, null, $P2);
		$fs->setProjectInFolders($moved, $P2);
		$pdo->commit();
		$check('D moved to another project: the tree goes', $moved === [$B, $C] && $fo->find($B)['projectId'] === $P2 && $fo->find($C)['projectId'] === $P2);
		$check('D and the files inside follow', $fs->find($inC['file'])['projectId'] === $P2);
		$check('D paths still agree', $fo->treeProblems() === [], implode('; ', $fo->treeProblems()));

		$check('D the files of one folder, by name', array_column($fs->inFolder($P2, $C), 'name') === ['inside.txt']);
		$check('D same name in the same place found (Q3 B)', ($fs->named($P2, $C, 'INSIDE.TXT')['id'] ?? 0) === $inC['file'] && $fs->named($P2, null, 'inside.txt') === null);

		// ===================================================================
		// R  Stored files and versions
		// ===================================================================
		$check('R a stored file needs a proper name', $thrown(fn () => $sf->add('../x', 1, random_bytes(32)), \InvalidArgumentException::class) !== '');
		$check('R and a 32-byte SHA-256', $thrown(fn () => $sf->add(bin2hex(random_bytes(16)), 1, 'short'), \InvalidArgumentException::class) !== '');
		$check('R the total is the sum of sizes', $sf->total() === (int) $one('SELECT SUM(size) FROM stored_files WHERE account_id = :a', ['a' => $accountId]));
		$check('R lockedTotal() needs a transaction', $thrown(fn () => $sf->lockedTotal(), \LogicException::class) !== '');

		$orphan = $blob(77);
		$check('R a stored file in use is not unreferenced', $sf->unreferenced([$F1['stored'], $orphan]) === [$orphan]);
		$check('R orphans lists rows nothing points at', in_array($orphan, array_column($sf->orphans(), 'id'), true) && in_array($F3['stored'], array_column($sf->orphans(), 'id'), true));
		$orphanName = $sf->find($orphan)['name'];
		$pdo->beginTransaction();
		$gone = $sf->removeUnreferenced([$F1['stored'], $orphan]);
		$pdo->commit();
		$check('R removeUnreferenced removes only what nothing uses', $gone === [$orphanName] && $sf->find($orphan) === null && $sf->find($F1['stored']) !== null);
		$check('R known() names the rows that exist', $sf->known([$sf->find($F1['stored'])['name'], $orphanName, 'not a name']) === [$sf->find($F1['stored'])['name']]);

		$check('R nextNumber() needs a transaction', $thrown(fn () => $vs->nextNumber($F1['file']), \LogicException::class) !== '');
		$pdo->beginTransaction();
		$next = $vs->nextNumber($F1['file']);
		$pdo->rollBack();
		$check('R the next version of a file with one is 2', $next === 2);
		$check('R current() is the file\'s current version', ($vs->current($F1['file'])['id'] ?? 0) === $F1['version']);
		$check('R currentOf() for many files', array_keys($vs->currentOf([$F1['file'], $inC['file']])) === [$F1['file'], $inC['file']]
			|| array_keys($vs->currentOf([$F1['file'], $inC['file']])) === [$inC['file'], $F1['file']]);
		$check('R findNumber', ($vs->findNumber($F1['file'], 1)['id'] ?? 0) === $F1['version'] && $vs->findNumber($F1['file'], 9) === null);
		$check('R a bad scan state is refused', $thrown(fn () => $vs->setScanState($F1['version'], 'infected'), \LogicException::class) !== '');
		$vs->setScanState($F1['version'], 'pending');
		$check('R pending versions are listed for the scanner', in_array($F1['version'], array_column($vs->pending(), 'id'), true));
		$vs->setScanState($F1['version'], 'none');

		$v = $vs->find($F1['version']);
		$check('R a text file is not an untouched original', !FileVersionStore::isUntouchedOriginal($v));
		$check('R a JPEG with its original beside it is not', !FileVersionStore::isUntouchedOriginal(['ending' => 'jpg', 'originalStoredFileId' => 5] + $v));
		$check('R a JPEG with no original is (not redrawn)', FileVersionStore::isUntouchedOriginal(['ending' => 'jpg', 'originalStoredFileId' => null] + $v));
		$check('R a HEIC always is', FileVersionStore::isUntouchedOriginal(['ending' => 'heic'] + $v));
		$check('R an added kind is not', !FileVersionStore::isUntouchedOriginal(['ending' => 'dwg'] + $v));
		$check('R storedIdsOf skips the empty ones', FileVersionStore::storedIdsOf(['storedFileId' => 1, 'originalStoredFileId' => null, 'thumbStoredFileId' => 3]) === [1, 3]);

		// ===================================================================
		// M  No-login links and added kinds
		// ===================================================================
		$code = bin2hex(random_bytes(16));
		$hash = hash('sha256', $code, true);
		$lid  = $ls->create($F1['file'], $F1['version'], $hash, $owner, 7);
		$link = $ls->findByHash($hash);
		$check('M a link is found by its code\'s hash, live', $link !== null && $link['id'] === $lid && $link['live'] && $link['versionId'] === $F1['version']);
		$check('M a wrong code finds nothing', $ls->findByHash(hash('sha256', $code . 'x', true)) === null);
		$check('M it expires after the days given', (int) $one('SELECT TIMESTAMPDIFF(DAY, created_at, expires_at) FROM file_links WHERE id = :l', ['l' => $lid]) === 7);
		$check('M a use is counted', $ls->used($lid) && $ls->find($lid)['useCount'] === 1 && $ls->find($lid)['lastUsedAt'] !== null);
		$check('M it can be shortened, not lengthened', !$ls->expireBy($lid, '2099-01-01 00:00:00') && $ls->expireBy($lid, '2001-01-01 00:00:00'));
		$check('M once expired it is not live and not counted', !$ls->find($lid)['live'] && !$ls->used($lid));
		$lid2 = $ls->create($F1['file'], $F1['version'], random_bytes(32), $owner, 1);
		$check('M withdrawn: not live', $ls->withdraw($lid2, $owner) && !$ls->find($lid2)['live'] && !$ls->withdraw($lid2, $owner));
		$check('M 91 days are refused', $thrown(fn () => $ls->create($F1['file'], $F1['version'], random_bytes(32), $owner, 91), \InvalidArgumentException::class) !== '');
		$check('M the code itself is never stored', (int) $one('SELECT COUNT(*) FROM file_links WHERE account_id = :a AND HEX(code_hash) = :c', ['a' => $accountId, 'c' => strtoupper(bin2hex($code))]) === 0);

		$check('M no rows: kinds.php as written', $ks->rows() === []);
		$ks->set('exe', 'added', $owner);
		$ks->set('pdf', 'off', $owner);
		$ks->set('case:office-macros', 'added', $owner);
		$check('M rows read back', $ks->rows() === ['case:office-macros' => 'added', 'exe' => 'added', 'pdf' => 'off'], json_encode($ks->rows()));
		$rules = new FileKindRules($ks->rows());
		$check('M the rows drive the rules', $rules->judge('setup.exe')->accepted && !$rules->judge('a.pdf')->accepted && $rules->judge('Grades.docm')->accepted);
		$ks->set('pdf', 'added', $owner);
		$check('M a second set replaces the first', $ks->rows()['pdf'] === 'added');
		$check('M clear', $ks->clear('pdf') && !isset($ks->rows()['pdf']) && !$ks->clear('pdf'));
		$check('M a bad key is refused', $thrown(fn () => $ks->set('a b', 'added', $owner), \LogicException::class) !== ''
			&& $thrown(fn () => $ks->set('exe', 'maybe', $owner), \LogicException::class) !== '');
		$ks->set('php', 'added', $owner);
		$check('M a stored row for php still cannot add it', !(new FileKindRules($ks->rows()))->judge('x.php')->accepted);
		foreach (['exe', 'php', 'case:office-macros'] as $k)
			{
			$ks->clear($k);
			}

		// ===================================================================
		// U  Saving
		// ===================================================================
		$config = FilesConfig::fromConfig(['files' => ['storage' => $storeRoot]], $pkg);
		$mkSaver = static fn (\PDO $db, TenantContext $t, Settings $s): FileSaver => new FileSaver(
			$storage, $config, $s, new FileKindStore($db, $t), new StoredFileStore($db, $t),
			new FileStore($db, $t), new FileVersionStore($db, $t), new Transaction($db),
		);
		$saver = $mkSaver($pdo, $tenant, $settings);

		$tmpFile = static function (string $bytes) use ($base): string
			{
			$p = $base . DIRECTORY_SEPARATOR . 'in-' . bin2hex(random_bytes(4));
			file_put_contents($p, $bytes);

			return $p;
			};
		$checked = static function (FileSaver $s, string $bytes, string $name) use ($tmpFile): CheckedUpload
			{
			$p = $tmpFile($bytes);

			try
				{
				return $s->intake()->checkLocal($p, $name);
				}
			finally
				{
				@unlink($p);
				}
			};
		$onDisk = static function () use ($storeRoot, $accountId): int
			{
			$dir = $storeRoot . DIRECTORY_SEPARATOR . $accountId;

			if (!is_dir($dir))
				{
				return 0;
				}

			$n = 0;

			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
				{
				$n += $f->isFile() ? 1 : 0;
				}

			return $n;
			};
		$workDirs = static fn (): int => count(glob($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*') ?: []);
		$rows     = static fn (): int => (int) $one('SELECT COUNT(*) FROM stored_files WHERE account_id = :a', ['a' => $accountId])
			+ (int) $one('SELECT COUNT(*) FROM files WHERE account_id = :a', ['a' => $accountId])
			+ (int) $one('SELECT COUNT(*) FROM file_versions WHERE account_id = :a', ['a' => $accountId]);

		// a photo on an item, uploaded by Pat for Anna
		$photo  = $checked($saver, C4Fixtures::picture('jpeg', 1000, 500), 'Worksheet photo.jpg');
		$calls  = [];
		$saved  = $saver->saveNew($photo, ['kind' => 'item', 'projectId' => $P, 'folderId' => null, 'authorId' => $anna, 'writtenBy' => $pat],
			static function (int $fileId, int $versionId) use ($fs, $I, &$calls): void
				{
				$fs->link('item_files', 'item_id', $fileId, 'item', $I);
				$calls[] = [$fileId, $versionId];
				});
		$file = $fs->find($saved['fileId']);
		$ver  = $vs->find($saved['versionId']);
		$check('U saved: the caller\'s rows ran once, with the new ids', $calls === [[$saved['fileId'], $saved['versionId']]]);
		$check('U the file: its name, author and who uploaded it', $file['name'] === 'Worksheet photo.jpg' && $file['authorId'] === $anna && $file['writtenBy'] === $pat && $file['kind'] === 'item');
		$check('U version 1 is current', $saved['number'] === 1 && $file['currentVersionId'] === $saved['versionId'] && $ver['number'] === 1);
		$check('U the version: kind, type, size and who', $ver['ending'] === 'jpg' && $ver['contentType'] === 'image/jpeg' && $ver['width'] === 1000 && $ver['height'] === 500
			&& $ver['uploadedBy'] === $anna && $ver['writtenBy'] === $pat && $ver['scanState'] === 'none' && $ver['uploadedName'] === 'Worksheet photo.jpg');
		$three = $sf->findMany(FileVersionStore::storedIdsOf($ver));
		$check('U three stored files: the copy, the original, the thumbnail', count($three) === 3 && $ver['originalStoredFileId'] !== null && $ver['thumbStoredFileId'] !== null);
		$diskOk = true;

		foreach ($three as $s)
			{
			$path    = $storage->path($accountId, $s['name']);
			$diskOk  = $diskOk && is_file($path) && filesize($path) === $s['size'] && hash_file('sha256', $path, true) === $s['sha256'];
			}

		$check('U each is on disk, its size and SHA-256 as recorded', $diskOk);
		$check('U the work folder is gone', !is_dir($photo->workDir) && $workDirs() === 0);
		$check('U the photo is not an untouched original', !FileVersionStore::isUntouchedOriginal($ver));
		$check('U the item lists it', array_column($fs->forThings('item_files', 'item_id', [$I])[$I] ?? [], 'id') !== []
			&& in_array($saved['fileId'], array_column($fs->forThings('item_files', 'item_id', [$I])[$I], 'id'), true));
		$check('U counts', ($fs->counts('item_files', 'item_id', [$I])[$I] ?? 0) === 2);

		// a new version
		$v2 = $saver->saveVersion($checked($saver, "Corrected worksheet\n", 'Worksheet v2.txt'), $saved['fileId'], $anna, null, static function (): void
			{
			});
		$file = $fs->find($saved['fileId']);
		$check('U a new version is number 2 and current', $v2['number'] === 2 && $file['currentVersionId'] === $v2['versionId']);
		$check('U the file keeps its name; the version keeps the name it came as', $file['name'] === 'Worksheet photo.jpg' && $vs->find($v2['versionId'])['uploadedName'] === 'Worksheet v2.txt');
		$check('U the earlier version is still there', count($vs->forFile($saved['fileId'])) === 2 && $vs->forFile($saved['fileId'])[0]['number'] === 2);

		// a failure in the caller's rows leaves nothing behind
		$beforeRows = $rows();
		$beforeDisk = $onDisk();
		$why = $thrown(fn () => $saver->saveNew($checked($saver, C4Fixtures::picture('png', 800, 600), 'diagram.png'),
			['kind' => 'item', 'projectId' => $P, 'folderId' => null, 'authorId' => $owner, 'writtenBy' => null],
			static function (): void
				{
				throw new \RuntimeException('log write failed');
				}));
		$check('U the caller\'s failure comes back', $why === 'log write failed');
		$check('U and nothing is left in the database', $rows() === $beforeRows);
		$check('U or on disk', $onDisk() === $beforeDisk && $workDirs() === 0, $onDisk() . ' vs ' . $beforeDisk);

		// a file in the wrong place, refused by the database, leaves nothing either
		$why = $thrown(fn () => $saver->saveNew($checked($saver, "x\n", 'x.txt'),
			['kind' => 'item', 'projectId' => $P, 'folderId' => $docs, 'authorId' => $owner, 'writtenBy' => null],
			static function (): void
				{
				}), \LogicException::class);
		$check('U a file on an item in a folder is refused', $why !== '');
		$check('U nothing left after it', $rows() === $beforeRows && $onDisk() === $beforeDisk);

		// saving joins no one else's transaction
		$c = $checked($saver, "notes\n", 'notes.txt');
		$pdo->beginTransaction();
		$why = $thrown(fn () => $saver->saveNew($c, ['kind' => 'project', 'projectId' => $P, 'folderId' => null, 'authorId' => $owner, 'writtenBy' => null], static function (): void
			{
			}), \LogicException::class);
		$pdo->rollBack();
		$check('U saving inside an open transaction is refused', $why !== '');
		$check('U and its work folder is removed', !is_dir($c->workDir) && $onDisk() === $beforeDisk);

		// a file on a comment
		$onComment = $saver->saveNew($checked($saver, "%PDF-1.4\n%%EOF\n", 'Answers.pdf'),
			['kind' => 'comment', 'projectId' => $P, 'folderId' => null, 'authorId' => $owner, 'writtenBy' => null],
			static function (int $fileId) use ($fs, $cid): void
				{
				$fs->link('comment_files', 'comment_id', $fileId, 'comment', $cid);
				});
		$check('U a file on a comment', $fs->thingId('comment_files', 'comment_id', $onComment['fileId']) === $cid);

		// every file has the link rows its kind says, and its thing's project
		$linkKinds = [
			'item'    => ['link' => 'item_files', 'column' => 'item_id', 'table' => 'items'],
			'comment' => ['link' => 'comment_files', 'column' => 'comment_id', 'table' => 'comments'],
			];
		$check('U every file has exactly the link rows its kind says', $fs->linkProblems($linkKinds) === [], implode('; ', $fs->linkProblems($linkKinds)));
		$q('UPDATE files SET project_id = :p WHERE id = :f', ['p' => $P2, 'f' => $saved['fileId']]);
		$check('U a file whose project differs from its item\'s is found', count($fs->linkProblems($linkKinds)) === 1);
		$check('U files follow their thing (setProjectFor)', $fs->setProjectFor('item_files', 'item_id', [$I], $P) >= 1 && $fs->linkProblems($linkKinds) === []);
		$orphanFile = $fs->insert('item', $P, null, 'lost.txt', $owner, null);
		$check('U an item file with no link row is found', count($fs->linkProblems($linkKinds)) === 1);
		$q('DELETE FROM files WHERE id = :f', ['f' => $orphanFile]);

		// the site total, checked again under a lock (Q10 B)
		$used  = $sf->total();
		$limit = (intdiv($used, 1048576) + 1) * 1048576;
		$left  = $limit - $used;
		$half  = intdiv($left, 2) + 1;
		$setStore->set('files.site_total_mb', (string) intdiv($limit, 1048576), $owner);
		$settings->forget();
		$saver->forgetRules();

		$why = $thrown(fn () => $checked($saver, str_repeat('a', $left + 1), 'big.txt'), UploadRefused::class);
		$check('U over the total: refused when checked', str_contains($why, 'not enough space'), $why);

		// a second connection: someone else uploading at the same moment
		$db     = bfm_config()['db'];
		$pdo2   = (new Connection((string) $db['host'], (string) $db['database'], (string) $db['username'], (string) $db['password'], (int) $db['port']))->pdo();
		$tenant2 = new TenantContext();
		$tenant2->bind($accountId);
		$saver2 = $mkSaver($pdo2, $tenant2, new Settings(new SettingsStore($pdo2, $tenant2), $logger));

		$mine   = $checked($saver, str_repeat('m', $half), 'mine.txt');
		$theirs = $checked($saver2, str_repeat('t', $half), 'theirs.txt');
		$check('U both fit when checked, each alone', $mine->bytes() === $half && $theirs->bytes() === $half);
		$beforeDisk = $onDisk();
		$saver->saveNew($mine, ['kind' => 'project', 'projectId' => $P, 'folderId' => null, 'authorId' => $owner, 'writtenBy' => null], static function (): void
			{
			});
		$why = $thrown(fn () => $saver2->saveNew($theirs, ['kind' => 'project', 'projectId' => $P, 'folderId' => null, 'authorId' => $owner, 'writtenBy' => null], static function (): void
			{
			}), UploadRefused::class);
		$check('U two uploads into the last space: the second is refused when saved', str_contains($why, 'not enough space'), $why);
		$check('U and its file is removed from disk', $onDisk() === $beforeDisk + 1);
		$check('U the total stays within the limit', $sf->total() <= $limit);

		// the lock itself: while one saving holds it, another waits
		$pdo2->exec('SET SESSION innodb_lock_wait_timeout = 1');
		$pdo->beginTransaction();
		$sf->lockedTotal();
		$pdo2->beginTransaction();
		$waited = $refusedBy(fn () => (new StoredFileStore($pdo2, $tenant2))->lockedTotal(), 'Lock wait timeout');
		$pdo2->rollBack();
		$pdo->rollBack();
		$check('U while one upload checks the total, another waits for it', $waited);

		$setStore->set('files.site_total_mb', '0', $owner);
		$settings->forget();
		$saver->forgetRules();

		// ===================================================================
		// A  Wiring
		// ===================================================================
		$check('A FileSaver and the stores are registered', $container->get(FileSaver::class) instanceof FileSaver
			&& $container->get(StoredFileStore::class) instanceof StoredFileStore && $container->get(FileStore::class) instanceof FileStore
			&& $container->get(FileVersionStore::class) instanceof FileVersionStore && $container->get(FolderStore::class) instanceof FolderStore
			&& $container->get(FileLinkStore::class) instanceof FileLinkStore && $container->get(FileKindStore::class) instanceof FileKindStore);
		$depsMethods = array_map('strtolower', get_class_methods(Deps::class));
		$check('A none of them is on Deps', array_filter($depsMethods, static fn (string $m): bool => str_contains($m, 'store') || str_contains($m, 'saver')) === []);
		}
	catch (\Throwable $e)
		{
		$check('stores: unexpected ' . get_class($e), false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');

		foreach ([$pdo, $pdo2] as $db)
			{
			if ($db instanceof \PDO && $db->inTransaction())
				{
				$db->rollBack();
				}
			}
		}
	finally
		{
		$pdo2 = null;

		foreach ($accountIds as $aid)
			{
			bfm_selftest_purge($pdo, $aid);
			$pdo->prepare("DELETE FROM accounts WHERE id = :a AND slug LIKE 'selftest-%'")->execute(['a' => $aid]);
			}

		if ($accountIds !== [])
			{
			$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
			$check('stores: no throwaway accounts left', $left === 0);
			}

		$rmTree($base);
		}
	})();
