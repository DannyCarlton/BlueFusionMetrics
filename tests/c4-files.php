<?php
declare(strict_types=1);

/**
 * C4 self-test, section K2: the Files page, folders, moving, the bin,
 * removing for good, and the sweep (C4-BUILDPLAN.md sections 5, 6, 9;
 * build step 11), against the real database in a throwaway account removed
 * at the end, with a storage folder of its own. Included by
 * bin/c4-selftest.php, which supplies $check(name, ok, detail) and
 * $basePath.
 *
 *   page     place(): folders, files, sorting, what may be done; folders
 *            made (names, clashes, P-4 A, 15 levels); "Attached elsewhere"
 *   rename   files keep their ending; clashes; own and any
 *   move     within a project (into itself, below itself, too deep, name
 *            clashes), to another project through the review and its
 *            fingerprint; paths agree after every move
 *   bin      files and folders; "own stops at other people's"; what a
 *            binned folder hides; binList(); restoring; clashes
 *   purge    purgeNow(): settings.manage, the name typed; stored files
 *            deleted from disk only after the commit and only when nothing
 *            points at them; a rollback deletes nothing; folders with all
 *            in them; ItemPurger and ProjectPurger with files on items and
 *            comments
 *   cleanup  the cleanup job's days-are-up files and folders; the sweep:
 *            disk files with no row, stored rows nothing points at, work
 *            folders, each only when older than a day
 *   version  versions, "new version or separate file?" (step 12)
 *   fcomment comments on free-standing files (step 13)
 *   copy     Copy project's files: folders, free-standing and item files,
 *            one version sharing the stored file, nothing binned or on
 *            comments; deleting the original keeps the copy's bytes
 *            (step 14)
 *   rescan   pending versions asked again: clean, infected (removed, with
 *            its log row), scanner down (step 14)
 *   end      every file's link rows and project; every folder's path
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Comments\CommentPurger;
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
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Discussions\DiscussionStore;
use Bfm\Core\Error\Logger;
use Bfm\Core\Files\FileCopier;
use Bfm\Core\Files\FileHolds;
use Bfm\Core\Files\FileKinds;
use Bfm\Core\Files\FileKindStore;
use Bfm\Core\Files\FilePurger;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Files\FileSaver;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\FileStore;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Files\FileVersionStore;
use Bfm\Core\Files\FolderStore;
use Bfm\Core\Files\PendingScans;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Files\UploadSource;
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

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $basePath): void
	{
	$container = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($container);
	$pdo = $container->get(\PDO::class);

	$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-files-' . bin2hex(random_bytes(6));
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

	$throws = static function (callable $fn, string $class): bool
		{
		try
			{
			$fn();
			}
		catch (\Throwable $e)
			{
			return $e instanceof $class;
			}

		return false;
		};

	$thrown = static function (callable $fn, string $class = \Throwable::class): string
		{
		try
			{
			$fn();
			}
		catch (\Throwable $e)
			{
			return $e instanceof $class ? ($e->getMessage() !== '' ? $e->getMessage() : get_class($e)) : 'other: ' . get_class($e) . ' ' . $e->getMessage();
			}

		return '';
		};

	$accountIds = [];

	try
		{
		// ===================================================================
		// Setup
		// ===================================================================
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c4-files', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId    = (int) $pdo->lastInsertId();
		$accountIds[] = $accountId;
		$keys         = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);

		$logger   = new Logger($base);
		$registry = PermissionRegistry::core();
		$tool     = new ToolAccess('c4-selftest');
		$toolLog  = new ActivityLog($pdo, $tenant, null);
		$settings = new Settings(new SettingsStore($pdo, $tenant), $logger);

		$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
			{
			$s = $pdo->prepare($sql);
			$s->execute($p);
			return $s;
			};
		$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

		$storage = new FileStorage($storeRoot, $pkg . DIRECTORY_SEPARATOR . 'public');
		$storage->checkPlacement();
		$config  = FilesConfig::fromConfig(['files' => ['storage' => $storeRoot]], $pkg);

		// One transaction object and one file purger for everything, as
		// services.php shares them: the purger books its disk deletes on it.
		$tx      = new Transaction($pdo);
		$fPurger = new FilePurger($pdo, $storage, $tx);
		$cPurger = new CommentPurger($pdo, $fPurger);
		$iPurger = new ItemPurger($pdo, $cPurger);
		$pPurger = new ProjectPurger($pdo, $iPurger, $cPurger);

		$mkEngine = static fn (): PermissionEngine => new PermissionEngine(
			$registry, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant),
			new ProjectStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $logger,
		);

		$mkProjects = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e): ProjectService => new ProjectService(
			$g, new ProjectStore($pdo, $tenant), new ProjectStatusStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
			new ItemStore($pdo, $tenant), new ProjectVisitStore($pdo, $tenant), new MembershipStore($pdo, $tenant), new RoleStore($pdo, $tenant),
			new UserAccessStore($pdo, $tenant), $e, $pPurger, $settings, $log, $tx, null,
			new AssigneeStore($pdo, $tenant), new FileCopier($pdo, $tenant),
		);

		$mkItems = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx): ItemService => new ItemService(
			$g, new ItemStore($pdo, $tenant), new AssigneeStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
			new UserAccessStore($pdo, $tenant), $e, $iPurger, $settings, $log, $tx, $ctx,
			new UserLinkStore($pdo, $tenant),
		);

		$mkServices = static function (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ItemService $it) use ($pdo, $tenant, $settings, $storage, $config, $tx, $fPurger, $cPurger): array
			{
			$dstore = new DiscussionStore($pdo, $tenant);
			$holder = new \stdClass();
			$ckinds = CommentKinds::core(
				static fn (int $id): CommentThing => $it->commentThing($id),
				static fn (int $id): CommentThing => $holder->d->commentThing($id),
				static function (int $id) use ($dstore): void
					{
					$dstore->touch($id);
					},
				// Step 13: comments on free-standing files.
				static fn (int $id): CommentThing => $holder->f->commentThing($id),
				);

			$c = new CommentService(
				$g, $ckinds, new CommentStore($pdo, $tenant), new MentionStore($pdo, $tenant), new VersionStore($pdo, $tenant),
				new SeenStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $e,
				$settings, $log, $tx,
			);
			$d = new DiscussionService(
				$g, $dstore, $c, new CommentStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $e,
				$cPurger, $settings, $log, $tx,
			);
			$holder->d = $d;

			$fkinds = FileKinds::core(
				static fn (int $id): FileThing => $it->fileThing($id),
				static fn (int $id): FileThing => $c->fileThing($id),
				);
			$saver = new FileSaver(
				$storage, $config, $settings, new FileKindStore($pdo, $tenant), new StoredFileStore($pdo, $tenant),
				new FileStore($pdo, $tenant), new FileVersionStore($pdo, $tenant), new Transaction($pdo),
			);
			$f = new FileService(
				$g, $fkinds, new FileStore($pdo, $tenant), new FileVersionStore($pdo, $tenant), new StoredFileStore($pdo, $tenant),
				new FolderStore($pdo, $tenant), $saver, $c, $ckinds, new UserAccessStore($pdo, $tenant), $e, $log,
				new UserLinkStore($pdo, $tenant), $storage, $settings, $tx, $fPurger, new FileHolds($storage),
			);
			$holder->f = $f;

			return [$c, $d, $f, $fkinds];
			};

		$toolEngine = $mkEngine();
		$roles      = new RoleService($tool, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new UserLinkStore($pdo, $tenant), $toolEngine, $registry, $toolLog, new Transaction($pdo), null);
		$tProjects  = $mkProjects($tool, $toolLog, $toolEngine);
		$tItems     = $mkItems($tool, $toolLog, $toolEngine, null);
		[, , $tFiles, $tKinds] = $mkServices($tool, $toolLog, $toolEngine, $tItems);
		$tMembers   = new MembershipService(
			$tool, new MembershipStore($pdo, $tenant), new ProjectStore($pdo, $tenant), new RoleStore($pdo, $tenant),
			new UserAccessStore($pdo, $tenant), $toolEngine, $toolLog, new Transaction($pdo), null,
		);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$as = static function (int $uid) use ($pdo, $tenant, $sessions, $mkEngine, $mkItems, $mkServices): array
			{
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.1', 'c4-selftest');
			[$rec, $user] = $sessions->find($new->token);
			$ctx = new SessionContext();
			$ctx->bind($rec, $user);
			$eng   = $mkEngine();
			$perm  = new Permissions($eng, $ctx);
			$log   = new ActivityLog($pdo, $tenant, $ctx);
			$items = $mkItems($perm, $log, $eng, $ctx);
			[$comments, , $files] = $mkServices($perm, $log, $eng, $items);

			return ['perm' => $perm, 'items' => $items, 'comments' => $comments, 'files' => $files];
			};

		$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();
		$logged  = static fn (int $after): array => array_column((new ActivityLog($pdo, $tenant, null))->since($after), 'action');
		$role    = static fn (string $key): int => $keys[$key];

		$mkUser = static function (string $login, array $siteRoles, string $limitKey, string $name) use ($pdo, $accountId, $keys, $roles): int
			{
			$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
				->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys[$limitKey]]);
			$id = (int) $pdo->lastInsertId();

			foreach ($siteRoles as $k)
				{
				$roles->giveSiteRole($id, $keys[$k]);
				}

			return $id;
			};

		$src = static function (string $bytes, string $name) use ($base): UploadSource
			{
			$p = $base . DIRECTORY_SEPARATOR . 'src-' . bin2hex(random_bytes(5));
			file_put_contents($p, $bytes);

			return UploadSource::local($p, $name);
			};
		$txt = static fn (string $name, string $text = "Some notes\n"): UploadSource => $src($text, $name);
		$pdf = static fn (string $name): UploadSource => $src("%PDF-1.4\n%%EOF\n", $name);

		/** The stored file people get for a file's current version, and its path on disk. */
		$disk = static function (int $fileId) use ($one, $storage, $accountId): array
			{
			$name = (string) $one(
				'SELECT s.storage_name FROM files f JOIN file_versions v ON v.id = f.current_version_id JOIN stored_files s ON s.id = v.stored_file_id WHERE f.id = :f',
				['f' => $fileId],
			);

			return [$name, $name === '' ? '' : $storage->path($accountId, $name)];
			};

		$lists = [['name' => 'List', 'plural' => 'Lists'], ['name' => 'Task', 'plural' => 'Tasks']];

		$lead   = $mkUser('lead@c4f.local', ['admin'], 'full', 'Lee');
		$ben    = $mkUser('ben@c4f.local', ['basic'], 'full', 'Ben');
		$anna   = $mkUser('anna@c4f.local', ['basic'], 'restricted', 'Anna');
		$viewer = $mkUser('vic@c4f.local', ['basic'], 'full', 'Vic');
		$outer  = $mkUser('out@c4f.local', ['basic'], 'full', 'Otto');

		$pA = $tProjects->create(['name' => 'School year', 'levels' => $lists], null, $lead);
		$pB = $tProjects->create(['name' => 'Next year', 'levels' => $lists], null, $lead);
		$tMembers->add($pA, $ben, $role('contributor'));
		$tMembers->add($pA, $anna, $role('contributor'));
		$tMembers->add($pA, $viewer, $role('viewer'));
		$tMembers->add($pB, $ben, $role('contributor'));
		$toolEngine->forget();

		$L = static fn (): array => $as($lead);
		$B = static fn (): array => $as($ben);
		$A = static fn (): array => $as($anna);

		// ===================================================================
		// page: place(), folders made
		// ===================================================================
		$p0 = $L()['files']->place($pA, null);
		$check('page: an empty Files page', $p0['folder'] === null && $p0['folders'] === [] && $p0['files'] === [] && $p0['trail'] === []);
		$check('page: the Lead may add files and folders', $p0['can']['add'] && $p0['can']['addFolder'] && $p0['can']['bin']);
		$check('page: the Viewer may add neither', !$as($viewer)['files']->place($pA, null)['can']['add'] && !$as($viewer)['files']->place($pA, null)['can']['addFolder']);
		$check('page: an outsider: not found', $throws(fn () => $as($outer)['files']->place($pA, null), NotFound::class));

		$before = $lastLog();
		$ws     = $L()['files']->makeFolder($pA, null, 'Worksheets');
		$check('folder: made, one log row', $ws > 0 && $logged($before) === ['folder.added']);
		$check('folder: the same name beside it is refused', str_contains($thrown(fn () => $L()['files']->makeFolder($pA, null, 'Worksheets'), FileRefused::class), 'already there'));
		$check('folder: letter case ignored', str_contains($thrown(fn () => $L()['files']->makeFolder($pA, null, 'WORKSHEETS'), FileRefused::class), 'already there'));
		$check('folder: no name refused', str_contains($thrown(fn () => $L()['files']->makeFolder($pA, null, '   '), FileRefused::class), 'Give the folder a name'));
		$slash = $L()['files']->makeFolder($pA, null, 'Term 1/Term 2');
		$check('folder: slashes become dashes', (string) $one('SELECT name FROM folders WHERE id = :f', ['f' => $slash]) === 'Term 1-Term 2');
		$check('folder: 101 characters refused', str_contains($thrown(fn () => $L()['files']->makeFolder($pA, null, str_repeat('a', 101)), FileRefused::class), '100'));
		$check('folder: the Viewer may not make one (403)', $throws(fn () => $as($viewer)['files']->makeFolder($pA, null, 'Mine'), Forbidden::class));
		$check('folder: an outsider: not found', $throws(fn () => $as($outer)['files']->makeFolder($pA, null, 'Mine'), NotFound::class));
		$annaF = $A()['files']->makeFolder($pA, $ws, 'Anna work');
		$check('folder: Anna (Restricted, Upload files) makes one (P-4 A)', $annaF > 0);
		$check('folder: one in another project as parent: not found', $throws(fn () => $L()['files']->makeFolder($pB, $ws, 'X'), NotFound::class));

		$chain = [];
		$at    = null;

		for ($n = 1; $n <= FolderStore::MAX_DEPTH; $n++)
			{
			$at      = $L()['files']->makeFolder($pA, $at, 'L' . $n);
			$chain[] = $at;
			}

		$check('folder: 15 levels made', count($chain) === 15 && (int) $one('SELECT depth FROM folders WHERE id = :f', ['f' => $at]) === 15);
		$check('folder: a 16th refused in plain words', str_contains($thrown(fn () => $L()['files']->makeFolder($pA, $at, 'L16'), FileRefused::class), 'levels deep'));
		$check('page: at 15 levels no new-folder form', $L()['files']->place($pA, $at)['can']['addFolder'] === false);
		$deepPlace = $L()['files']->place($pA, $chain[2]);
		$check('page: a folder\'s path, top first', array_column($deepPlace['trail'], 'name') === ['L1', 'L2', 'L3'] && $deepPlace['folder']['id'] === $chain[2]);

		// Files in places.
		$bOut  = $B()['files']->addToProject($pA, $ws, [$txt('Ben sheet.txt')]);
		$bFile = (int) $bOut[0]['fileId'];
		$aOut  = $A()['files']->addToProject($pA, $annaF, [$txt('Anna answers.txt')]);
		$aFile = (int) $aOut[0]['fileId'];
		$L()['files']->addToProject($pA, null, [$txt('b notes.txt'), $pdf('a plan.pdf'), $txt('C list.txt')]);
		$top = $L()['files']->place($pA, null, 'name');
		$check('page: sorted by name, case ignored', array_column($top['files'], 'name') === ['a plan.pdf', 'b notes.txt', 'C list.txt'], implode(',', array_column($top['files'], 'name')));
		$check('page: sorted by kind', array_column($L()['files']->place($pA, null, 'kind')['files'], 'name')[0] === 'a plan.pdf');
		$check('page: an unknown sort is name', $L()['files']->place($pA, null, 'x; DROP')['sort'] === 'name');
		$wsRow = array_values(array_filter($top['folders'], static fn (array $f): bool => $f['id'] === $ws))[0] ?? null;
		$check('page: a folder shows how many files are directly in it', $wsRow !== null && $wsRow['files'] === 1);
		$check('page: a folder in another project: not found', $throws(fn () => $L()['files']->place($pB, $ws), NotFound::class));

		// Attached elsewhere.
		$item  = $tItems->create($pA, null, ['title' => 'Lesson 1'])[0];
		$iOut  = $L()['files']->addToItem($item, [$txt('On the item.txt')]);
		$iFile = (int) $iOut[0]['fileId'];
		$com   = $L()['files']->addComment('item', $item, 'With a file', [$txt('On the comment.txt')]);
		$cFile = (int) $com['files'][0];
		$else  = $B()['files']->elsewhere($pA);
		$check('page: "Attached elsewhere" lists item and comment files', count($else) === 2 && in_array('item', array_column(array_column($else, 'on'), 'kind'), true) && in_array('comment', array_column(array_column($else, 'on'), 'kind'), true));
		$tItems->delete($item);
		$check('page: a binned item\'s files are left out', $B()['files']->elsewhere($pA) === []);
		$tItems->restore($item);
		$check('page: an outsider: not found', $throws(fn () => $as($outer)['files']->elsewhere($pA), NotFound::class));

		// ===================================================================
		// rename
		// ===================================================================
		$plan = (int) array_values(array_filter($top['files'], static fn (array $f): bool => $f['name'] === 'b notes.txt'))[0]['id'];
		$before = $lastLog();
		$check('rename: no ending typed: the ending is added', $L()['files']->renameFile($plan, 'Plan') && (string) $one('SELECT name FROM files WHERE id = :f', ['f' => $plan]) === 'Plan.txt');
		$check('rename: one log row', $logged($before) === ['file.renamed']);
		$why = $thrown(fn () => $L()['files']->renameFile($plan, 'Plan.pdf'), FileRefused::class);
		$check('rename: another kind\'s ending refused', str_contains($why, 'Keep the ending .txt'), $why);
		$check('rename: a refused ending refused', str_contains($thrown(fn () => $L()['files']->renameFile($plan, 'evil.php'), FileRefused::class), 'Keep the ending'));
		$L()['files']->renameFile($plan, 'Plan v2.1');
		$check('rename: a dot that is no kind keeps the name, ending added', (string) $one('SELECT name FROM files WHERE id = :f', ['f' => $plan]) === 'Plan v2.1.txt');
		$check('rename: the same name: nothing changed', $L()['files']->renameFile($plan, 'Plan v2.1.txt') === false);
		$check('rename: another file\'s name in the place refused', str_contains($thrown(fn () => $L()['files']->renameFile($plan, 'c list.txt'), FileRefused::class), 'already here'));
		$check('rename: Ben may not rename the Lead\'s file (403)', $throws(fn () => $B()['files']->renameFile($plan, 'Mine'), Forbidden::class));
		$check('rename: Ben renames his own', $B()['files']->renameFile($bFile, 'Ben sheet 2'));
		$check('rename: a file on an item too', $L()['files']->renameFile($iFile, 'Item notes'));
		$check('rename: a folder', $L()['files']->renameFolder($slash, 'Term 1'));
		$check('rename: a folder to a name beside it refused', str_contains($thrown(fn () => $L()['files']->renameFolder($slash, 'worksheets'), FileRefused::class), 'already there'));

		// ===================================================================
		// move
		// ===================================================================
		$before = $lastLog();
		$check('move: a file into a folder', $L()['files']->moveFile($plan, $slash) && (int) $one('SELECT folder_id FROM files WHERE id = :f', ['f' => $plan]) === $slash);
		$check('move: one log row', $logged($before) === ['file.moved']);
		$check('move: where it is already: nothing changed', $L()['files']->moveFile($plan, $slash) === false);
		$L()['files']->addToProject($pA, null, [$txt('Plan v2.1.txt')]);
		$check('move: onto a file of its name refused', str_contains($thrown(fn () => $L()['files']->moveFile($plan, null), FileRefused::class), 'already there'));
		$check('move: a file on an item moves with it', str_contains($thrown(fn () => $L()['files']->moveFile($iFile, $ws), FileRefused::class), 'moves with it'));
		$check('move: a folder into itself refused', str_contains($thrown(fn () => $L()['files']->moveFolder($chain[0], $chain[0]), FileRefused::class), 'into itself'));
		$check('move: a folder below itself refused', str_contains($thrown(fn () => $L()['files']->moveFolder($chain[0], $chain[5]), FileRefused::class), 'inside it'));
		$check('move: too deep refused', str_contains($thrown(fn () => $L()['files']->moveFolder($ws, $chain[14]), FileRefused::class), 'levels deep'));
		$check('move: Ben may not move the Lead\'s folder (403)', $throws(fn () => $B()['files']->moveFolder($slash, $ws), Forbidden::class));
		$check('move: a whole 15-level chain cannot go one deeper', str_contains($thrown(fn () => $L()['files']->moveFolder($chain[0], $ws), FileRefused::class), 'levels deep'));
		$check('move: a folder with what is in it', $L()['files']->moveFolder($chain[10], $ws));
		$check('move: paths agree with parents', (new FolderStore($pdo, $tenant))->treeProblems() === []);
		$check('move: everything under it moved up', (int) $one('SELECT depth FROM folders WHERE id = :f', ['f' => $chain[14]]) === 6);
		$L()['files']->moveFolder($chain[10], $chain[9]);
		$check('move: and back', (int) $one('SELECT depth FROM folders WHERE id = :f', ['f' => $chain[14]]) === 15 && (new FolderStore($pdo, $tenant))->treeProblems() === []);

		// To another project.
		$check('move: Ben may not move to another project (Change any file in both)', $throws(fn () => $B()['files']->moveReview('folder', $annaF, $pB), Forbidden::class));
		$check('move: projectChoices: the Lead\'s other project', array_column($L()['files']->projectChoices($pA), 'projectId') === [$pB]);
		$check('move: projectChoices: none for Ben', $B()['files']->projectChoices($pA) === []);
		$review = $L()['files']->moveReview('folder', $ws, $pB);
		$check('move: the review counts files and folders', $review['files'] === 2 && $review['folders'] === 2, json_encode($review));
		$check('move: the review names who loses sight', in_array('Anna', $review['losses'], true) && in_array('Vic', $review['losses'], true) && !in_array('Ben', $review['losses'], true));
		$check('move: a wrong fingerprint refused', str_contains($thrown(fn () => $L()['files']->moveToProject('folder', $ws, $pB, str_repeat('0', 64)), FileRefused::class), 'changed since the review'));
		$before = $lastLog();
		$L()['files']->moveToProject('folder', $ws, $pB, $review['fingerprint']);
		$check('move: folders and files went with it', (int) $one('SELECT project_id FROM folders WHERE id = :f', ['f' => $annaF]) === $pB
			&& (int) $one('SELECT project_id FROM files WHERE id = :f', ['f' => $aFile]) === $pB && (int) $one('SELECT project_id FROM files WHERE id = :f', ['f' => $bFile]) === $pB);
		$check('move: at the top of the other project', $one('SELECT parent_id FROM folders WHERE id = :f', ['f' => $ws]) === null);
		$check('move: one log row', $logged($before) === ['folder.moved']);
		$check('move: Anna no longer sees her file', $throws(fn () => $A()['files']->show($aFile), NotFound::class));
		$check('move: links and paths agree', (new FileStore($pdo, $tenant))->linkProblems($tKinds->linkKinds()) === [] && (new FolderStore($pdo, $tenant))->treeProblems() === []);
		$review = $L()['files']->moveReview('folder', $ws, $pA);
		$L()['files']->moveToProject('folder', $ws, $pA, $review['fingerprint']);
		$check('move: and back again', (int) $one('SELECT project_id FROM files WHERE id = :f', ['f' => $aFile]) === $pA);

		// ===================================================================
		// bin
		// ===================================================================
		$benF = $B()['files']->makeFolder($pA, null, 'Ben box');
		$A()['files']->addToProject($pA, $benF, [$txt('Anna in Ben box.txt')]);
		$why = $thrown(fn () => $B()['files']->deleteFolder($benF), FileRefused::class);
		$check('bin: own stops at other people\'s files', str_contains($why, 'belong to others'), $why);
		$inBox = (int) $one('SELECT id FROM files WHERE folder_id = :f', ['f' => $benF]);
		$before = $lastLog();
		$L()['files']->deleteFolder($benF);
		$check('bin: Change any file may; one log row', $logged($before) === ['folder.deleted']);
		$check('bin: the folder answers not found', $throws(fn () => $L()['files']->place($pA, $benF), NotFound::class));
		$check('bin: a file in it answers not found', $throws(fn () => $L()['files']->show($inBox), NotFound::class) && $throws(fn () => $L()['files']->download($inBox), NotFound::class));
		$check('bin: the files in it are not marked themselves', $one('SELECT deleted_at FROM files WHERE id = :f', ['f' => $inBox]) === null);
		$check('bin: a folder of its name cannot be made there', str_contains($thrown(fn () => $L()['files']->makeFolder($pA, null, 'Ben box'), FileRefused::class), 'in the bin there'));
		$bl = $B()['files']->binList($pA);
		$check('bin: Ben sees his folder in the bin, not its files one by one', array_column($bl['folders'], 'id') === [$benF] && $bl['files'] === [] && $bl['folders'][0]['files'] === 1);
		$check('bin: Anna does not see Ben\'s folder', $A()['files']->binList($pA)['folders'] === []);
		$check('bin: the Viewer cannot restore it', $throws(fn () => $as($viewer)['files']->restoreFolder($benF), NotFound::class));
		$B()['files']->restoreFolder($benF);
		$check('bin: restored, with what it hid', $L()['files']->show($inBox)['name'] === 'Anna in Ben box.txt');

		$before = $lastLog();
		$A()['files']->deleteFile($inBox);
		$check('bin: Anna bins her own file; one log row', $logged($before) === ['file.deleted']);
		$check('bin: Ben cannot bin the Lead\'s file (403)', $throws(fn () => $B()['files']->deleteFile($plan), Forbidden::class));
		$check('bin: it is in Anna\'s bin list', array_column($A()['files']->binList($pA)['files'], 'id') === [$inBox]);
		$A()['files']->addToProject($pA, $benF, [$txt('Anna in Ben box.txt')]);
		$check('bin: restoring onto a new file of its name refused', str_contains($thrown(fn () => $A()['files']->restoreFile($inBox), FileRefused::class), 'in its place now'));
		$L()['files']->deleteFolder($benF);
		$check('bin: a file whose folder is binned is not offered on its own', !in_array($inBox, array_column($L()['files']->binList($pA)['files'], 'id'), true));
		$B()['files']->restoreFolder($benF);
		$L()['files']->deleteFile($iFile);
		$onTitle = array_column($L()['files']->binList($pA)['files'], 'onTitle', 'id')[$iFile] ?? null;
		$check('bin: an item\'s file is in the bin list with its item', $onTitle === 'Lesson 1', (string) $onTitle);
		$L()['files']->restoreFile($iFile);
		$check('bin: and restored', $L()['files']->forThing('item', $item)[0]['id'] === $iFile);

		// ===================================================================
		// purge
		// ===================================================================
		[$inName, $inPath] = $disk($inBox);
		$check('purge: Ben may not (settings.manage)', $throws(fn () => $B()['files']->purgeNow('file', $inBox, 'Anna in Ben box.txt'), Forbidden::class));
		$check('purge: the name must be typed exactly', str_contains($thrown(fn () => $L()['files']->purgeNow('file', $inBox, 'anna'), FileRefused::class), 'exactly'));
		$check('purge: a file not in the bin: not found', $throws(fn () => $L()['files']->purgeNow('file', $plan, 'Plan v2.1.txt'), NotFound::class));
		$check('purge: the file is on disk before', is_file($inPath));
		$before = $lastLog();
		$L()['files']->purgeNow('file', $inBox, 'Anna in Ben box.txt');
		$check('purge: the row is gone; one log row', $one('SELECT id FROM files WHERE id = :f', ['f' => $inBox]) === false && $logged($before) === ['file.purged']);
		$check('purge: its stored row is gone', $one('SELECT id FROM stored_files WHERE storage_name = :n', ['n' => $inName]) === false);
		$check('purge: and its bytes, after the commit', !is_file($inPath));
		$check('purge: nothing left waiting', $fPurger->pendingCount() === 0);

		// A stored file a second file uses stays (Q5, P-3).
		[$planName, $planPath] = $disk($plan);
		$vs   = new FileVersionStore($pdo, $tenant);
		$copy = $tx->run(static function () use ($pdo, $tenant, $vs, $plan, $pB, $lead): int
			{
			$fs  = new FileStore($pdo, $tenant);
			$v   = (array) $vs->current($plan);
			$fid = $fs->insert('project', $pB, null, 'Shared copy.txt', $lead, null);
			$vid = $vs->add(['fileId' => $fid, 'number' => 1] + $v);
			$fs->setCurrentVersion($fid, $vid);

			return $fid;
			});
		$L()['files']->deleteFile($plan);
		$L()['files']->purgeNow('file', $plan, 'Plan v2.1.txt');
		$check('purge: a stored file another file uses stays, row and bytes', $one('SELECT id FROM stored_files WHERE storage_name = :n', ['n' => $planName]) !== false && is_file($planPath));
		$check('purge: the copy still downloads', $L()['files']->download($copy)->path === $planPath);

		// A rollback deletes nothing.
		$keep = (int) $L()['files']->addToProject($pA, null, [$txt('Keep me.txt')])[0]['fileId'];
		[$keepName, $keepPath] = $disk($keep);
		try
			{
			$tx->run(static function () use ($fPurger, $accountId, $keep): void
				{
				$fPurger->purgeFiles($accountId, [$keep]);
				throw new \RuntimeException('stop');
				});
			}
		catch (\RuntimeException)
			{
			}
		$check('purge: rolled back: the row stays', $one('SELECT id FROM files WHERE id = :f', ['f' => $keep]) !== false);
		$check('purge: rolled back: the bytes stay', is_file($keepPath));
		$fPurger->flush();
		$check('purge: rolled back: a later flush deletes nothing', is_file($keepPath) && $fPurger->pendingCount() === 0);

		// A folder with folders and files in it.
		$deepFile = (int) $L()['files']->addToProject($pA, $chain[9], [$txt('Deep.txt')])[0]['fileId'];
		[, $deepPath] = $disk($deepFile);
		$L()['files']->deleteFolder($chain[0]);
		$check('purge: a folder\'s name typed', str_contains($thrown(fn () => $L()['files']->purgeNow('folder', $chain[0], 'L2'), FileRefused::class), 'exactly'));
		$n = $L()['files']->purgeNow('folder', $chain[0], 'L1');
		$check('purge: a folder with everything in it', $n === 1 && (int) $one('SELECT COUNT(*) FROM folders WHERE id IN (' . implode(',', $chain) . ')') === 0);
		$check('purge: its file\'s bytes too', !is_file($deepPath));

		// ItemPurger: files on the item and on its comments.
		[, $iPath] = $disk($iFile);
		[, $cPath] = $disk($cFile);
		$tItems->delete($item);
		$tItems->purgeNow($item, 'Lesson 1');
		$check('purge: an item with files on it and its comments', (int) $one('SELECT COUNT(*) FROM files WHERE id IN (:a, :b)', ['a' => $iFile, 'b' => $cFile]) === 0);
		$check('purge: and their bytes', !is_file($iPath) && !is_file($cPath));

		// ProjectPurger: a project with folders, free-standing files, item files.
		$pC   = $tProjects->create(['name' => 'Old year', 'levels' => $lists], null, $lead);
		$toolEngine->forget();
		$cf   = $L()['files']->makeFolder($pC, null, 'Old');
		$sub  = $L()['files']->makeFolder($pC, $cf, 'Older');
		$cIt  = $tItems->create($pC, null, ['title' => 'Old item'])[0];
		$old1 = (int) $L()['files']->addToProject($pC, $sub, [$txt('Old 1.txt')])[0]['fileId'];
		$old2 = (int) $L()['files']->addToItem($cIt, [$txt('Old 2.txt')])[0]['fileId'];
		$old3 = (int) $L()['files']->addComment('item', $cIt, 'Old comment', [$txt('Old 3.txt')])['files'][0];
		$paths = [$disk($old1)[1], $disk($old2)[1], $disk($old3)[1]];
		$tx->run(static function () use ($pPurger, $accountId, $pC): void
			{
			$pPurger->purgeTree($accountId, $pC);
			});
		$check('purge: a project with folders and files of every kind', (int) $one('SELECT COUNT(*) FROM files WHERE project_id = :p', ['p' => $pC]) === 0
			&& (int) $one('SELECT COUNT(*) FROM folders WHERE project_id = :p', ['p' => $pC]) === 0 && $one('SELECT id FROM projects WHERE id = :p', ['p' => $pC]) === false);
		$check('purge: and every byte', !is_file($paths[0]) && !is_file($paths[1]) && !is_file($paths[2]));

		// ===================================================================
		// cleanup: days up, and the sweep
		// ===================================================================
		$dueF = (int) $L()['files']->addToProject($pA, null, [$txt('Old enough.txt')])[0]['fileId'];
		[, $duePath] = $disk($dueF);
		$L()['files']->deleteFile($dueF);
		$dueD = $L()['files']->makeFolder($pA, null, 'Old folder');
		$L()['files']->deleteFolder($dueD);
		$q('UPDATE files SET deleted_at = NOW() - INTERVAL 40 DAY WHERE id = :f', ['f' => $dueF]);
		$q('UPDATE folders SET deleted_at = NOW() - INTERVAL 40 DAY WHERE id = :f', ['f' => $dueD]);
		$before = $lastLog();
		$job    = new CleanupJob($pdo, $pPurger, $iPurger, $cPurger, $fPurger);
		$said   = $job->run(10);
		$check('cleanup: a file whose days are up is removed', $one('SELECT id FROM files WHERE id = :f', ['f' => $dueF]) === false && !is_file($duePath), $said);
		$check('cleanup: a folder whose days are up is removed', $one('SELECT id FROM folders WHERE id = :f', ['f' => $dueD]) === false);
		$check('cleanup: logged as the cleanup job', in_array('file.purged', $logged($before), true) && in_array('folder.purged', $logged($before), true));
		$check('cleanup: the run reports files and folders', str_contains($said, 'files ') && str_contains($said, 'folders ') && str_contains($said, 'swept '), $said);

		// The sweep.
		$orphanOld = bin2hex(random_bytes(16));
		$orphanNew = substr($orphanOld, 0, 2) . bin2hex(random_bytes(15));
		foreach ([$orphanOld, $orphanNew] as $nm)
			{
			$p = $storage->path($accountId, $nm);
			@mkdir(dirname($p), 0770, true);
			file_put_contents($p, 'left behind');
			}
		touch($storage->path($accountId, $orphanOld), time() - 2 * 86400);

		$rowName = bin2hex(random_bytes(16));
		$rowPath = $storage->path($accountId, $rowName);
		@mkdir(dirname($rowPath), 0770, true);
		file_put_contents($rowPath, 'no version');
		$q('INSERT INTO stored_files (account_id, storage_name, size, sha256, created_at) VALUES (:a, :n, 10, :h, NOW() - INTERVAL 2 DAY)',
			['a' => $accountId, 'n' => $rowName, 'h' => str_repeat("\0", 32)]);
		$freshRow = bin2hex(random_bytes(16));
		$q('INSERT INTO stored_files (account_id, storage_name, size, sha256, created_at) VALUES (:a, :n, 10, :h, NOW())',
			['a' => $accountId, 'n' => $freshRow, 'h' => str_repeat("\0", 32)]);

		$work = $storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
		@mkdir($work, 0770, true);
		$aged = @touch($work, time() - 2 * 86400);

		$swept = $fPurger->sweep(hexdec(substr($orphanOld, 0, 2)) % 24);
		$check('sweep: a disk file with no row, older than a day, removed', !is_file($storage->path($accountId, $orphanOld)), json_encode($swept));
		$check('sweep: one newer than a day kept', is_file($storage->path($accountId, $orphanNew)));
		$check('sweep: reported by name', in_array(['accountId' => $accountId, 'name' => $orphanOld], $swept['disk'], true));
		$check('sweep: a stored row nothing points at, older than a day: row and bytes gone', $one('SELECT id FROM stored_files WHERE storage_name = :n', ['n' => $rowName]) === false && !is_file($rowPath));
		$check('sweep: a new one kept (it may be mid-save)', $one('SELECT id FROM stored_files WHERE storage_name = :n', ['n' => $freshRow]) !== false);
		$check('sweep: an old work folder removed', !$aged || !is_dir($work));
		$check('sweep: live files untouched', is_file($keepPath) && is_file($planPath));
		$q('DELETE FROM stored_files WHERE storage_name = :n', ['n' => $freshRow]);

		// The project page's Files block.
		$want  = (int) $one("SELECT COUNT(*) FROM files f LEFT JOIN folders d ON d.id = f.folder_id WHERE f.project_id = :p AND f.kind = 'project' AND f.deleted_at IS NULL AND (d.id IS NULL OR d.deleted_at IS NULL)", ['p' => $pA]);
		$block = $as($viewer)['files']->latest($pA);
		$check('block: the newest five and how many', $block !== null && count($block['files']) === min(5, $want) && $block['total'] === $want, json_encode([$want, $block['total'] ?? null]));
		$L()['files']->deleteFolder($benF);
		$after = $as($viewer)['files']->latest($pA);
		$check('block: files in a binned folder are not counted or shown', $after['total'] < $want && !in_array($benF, array_column($after['files'], 'folderId'), true));
		$B()['files']->restoreFolder($benF);
		$check('block: an outsider: not found', $throws(fn () => $as($outer)['files']->latest($pA), NotFound::class));

		// ===================================================================
		// versions (step 12, Q3 B)
		// ===================================================================
		$work  = static fn (): array => glob($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
		$sheet = (int) $B()['files']->addToProject($pA, null, [$txt('Sheet.txt', "first\n")])[0]['fileId'];
		$out   = $B()['files']->addToProject($pA, null, [$txt('sheet.TXT', "second\n")]);
		$tok   = (string) ($out[0]['held'] ?? '');
		$check('version: the same name waits, with a token', !$out[0]['ok'] && $out[0]['sameNameId'] === $sheet && preg_match('/\A[0-9a-f]{32}\z/', $tok) === 1
			&& str_contains($out[0]['message'], 'new version'), json_encode($out));
		$check('version: it waits in its work folder with its note', is_file($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . $tok . DIRECTORY_SEPARATOR . FileHolds::FILE));
		$check('version: nothing saved yet', (int) $one('SELECT COUNT(*) FROM file_versions WHERE file_id = :f', ['f' => $sheet]) === 1);
		$check('version: another person cannot answer (not found)', $throws(fn () => $A()['files']->resolveHeld($pA, $tok, 'version'), NotFound::class)
			&& $throws(fn () => $L()['files']->resolveHeld($pA, $tok, 'separate'), NotFound::class));
		$check('version: nor in another project', $throws(fn () => $B()['files']->resolveHeld($pB, $tok, 'version'), NotFound::class));
		$check('version: a made-up token: not found', $throws(fn () => $B()['files']->resolveHeld($pA, str_repeat('a', 32), 'version'), NotFound::class)
			&& $throws(fn () => $B()['files']->resolveHeld($pA, '../x', 'version'), NotFound::class));
		$before = $lastLog();
		$res    = $B()['files']->resolveHeld($pA, $tok, 'version');
		$check('version: "New version": version 2, current, one log row', $res['fileId'] === $sheet && $res['choice'] === 'version'
			&& (int) $one('SELECT COUNT(*) FROM file_versions WHERE file_id = :f', ['f' => $sheet]) === 2 && $logged($before) === ['file.version_added']);
		$check('version: the file still has its name; the download is the new bytes', (string) $one('SELECT name FROM files WHERE id = :f', ['f' => $sheet]) === 'Sheet.txt'
			&& file_get_contents($B()['files']->download($sheet)->path) === "second\n");
		$check('version: version 1 still downloads, by its own name', file_get_contents($B()['files']->download($sheet, 1)->path) === "first\n"
			&& $B()['files']->download($sheet, 2)->name === 'sheet.TXT');
		$check('version: the token is spent', $throws(fn () => $B()['files']->resolveHeld($pA, $tok, 'version'), NotFound::class) && !is_dir($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . $tok));
		$vl = $B()['files']->versions($sheet);
		$check('version: the list, newest first, the current marked', array_column($vl['list'], 'number') === [2, 1] && $vl['list'][0]['current'] && !$vl['list'][1]['current']);
		$check('version: Ben may add, not remove', $vl['add'] && !$vl['remove']);
		$check('version: the Lead may remove', $L()['files']->versions($sheet)['remove']);

		$tok = (string) $B()['files']->addToProject($pA, null, [$txt('Sheet.txt', "third\n")])[0]['held'];
		$res = $B()['files']->resolveHeld($pA, $tok, 'separate');
		$check('version: "Separate file": saved beside it as "Sheet (2).txt"', $res['choice'] === 'separate' && $res['name'] === 'Sheet (2).txt'
			&& (string) $one('SELECT name FROM files WHERE id = :f', ['f' => $res['fileId']]) === 'Sheet (2).txt');
		$tok = (string) $B()['files']->addToProject($pA, null, [$txt('Sheet.txt', "fourth\n")])[0]['held'];
		$res = $B()['files']->resolveHeld($pA, $tok, 'separate');
		$check('version: and the next as "Sheet (3).txt"', $res['name'] === 'Sheet (3).txt');
		$check('version: the log row has the size', (int) (json_decode((string) $one("SELECT details FROM activity_log WHERE account_id = :a AND action = 'file.added' AND target_id = :f", ['a' => $accountId, 'f' => $res['fileId']]), true)['bytes'] ?? 0) === strlen("fourth\n"));
		$n0  = (int) $one('SELECT COUNT(*) FROM files WHERE account_id = :a', ['a' => $accountId]);
		$tok = (string) $B()['files']->addToProject($pA, null, [$txt('Sheet.txt', "fifth\n")])[0]['held'];
		$res = $B()['files']->resolveHeld($pA, $tok, 'cancel');
		$check('version: "Drop it": nothing saved, the folder gone', $res['fileId'] === null && (int) $one('SELECT COUNT(*) FROM files WHERE account_id = :a', ['a' => $accountId]) === $n0
			&& !is_dir($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . $tok));
		$tok  = (string) $B()['files']->addToProject($pA, null, [$txt('Sheet.txt', "late\n")])[0]['held'];
		$note = $storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . $tok . DIRECTORY_SEPARATOR . FileHolds::FILE;
		$data = json_decode((string) file_get_contents($note), true);
		$data['at'] = time() - FileHolds::WAIT - 5;
		file_put_contents($note, json_encode($data));
		$check('version: after an hour: not found, and removed', $throws(fn () => $B()['files']->resolveHeld($pA, $tok, 'version'), NotFound::class) && !is_dir(dirname($note)));
		$tok  = (string) $B()['files']->addToProject($pA, null, [$txt('Sheet.txt', "swept\n")])[0]['held'];
		$note = $storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . $tok . DIRECTORY_SEPARATOR . FileHolds::FILE;
		$tok2 = (string) $B()['files']->addToProject($pA, null, [$txt('Sheet.txt', "kept\n")])[0]['held'];
		touch($note, time() - FileHolds::WAIT - 60);
		$fPurger->sweep(0);
		$check('version: the sweep removes a held upload after its hour, not before', !is_dir(dirname($note))
			&& is_dir($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . $tok2));
		$B()['files']->resolveHeld($pA, $tok2, 'cancel');

		// Uploading a version on the file's page.
		$before = $count = count($work());
		$why    = $thrown(fn () => $B()['files']->addVersion($sheet, $pdf('Sheet.pdf')), FileRefused::class);
		$check('version: another kind refused, in plain words', str_contains($why, 'a new version must be one too'), $why);
		$check('version: and its work folder removed', count($work()) === $count);
		$check('version: Anna cannot add one to Ben\'s file (403)', $throws(fn () => $A()['files']->addVersion($sheet, $txt('x.txt')), Forbidden::class));
		$check('version: nor the Viewer (403)', $throws(fn () => $as($viewer)['files']->addVersion($sheet, $txt('x.txt')), Forbidden::class));
		$v3 = $L()['files']->addVersion($sheet, $txt('Lead edit.txt', "lead\n"));
		$check('version: the Lead adds one to anyone\'s (Change any file)', $v3['number'] === 3);
		$cv = $L()['files']->versions($cFile2 = (int) $L()['files']->addComment('item', $tItems->create($pA, null, ['title' => 'Q'])[0], 'c', [$txt('Comment file.txt')])['files'][0]);
		$check('version: a comment\'s file takes none, and says why', !$cv['add'] && str_contains((string) $cv['reason'], 'comment'));
		$check('version: adding one is refused', str_contains($thrown(fn () => $L()['files']->addVersion($cFile2, $txt('Comment file.txt')), FileRefused::class), 'comment'));

		// Removing one.
		[, $v1Path] = (static function () use ($one, $storage, $accountId, $sheet): array
			{
			$n = (string) $one('SELECT s.storage_name FROM file_versions v JOIN stored_files s ON s.id = v.stored_file_id WHERE v.file_id = :f AND v.number = 1', ['f' => $sheet]);

			return [$n, $storage->path($accountId, $n)];
			})();
		$check('version: Ben cannot remove one (403)', $throws(fn () => $B()['files']->removeVersion($sheet, 1), Forbidden::class));
		$check('version: the current one cannot be removed', str_contains($thrown(fn () => $L()['files']->removeVersion($sheet, 3), FileRefused::class), 'people get now'));
		$check('version: one that does not exist: not found', $throws(fn () => $L()['files']->removeVersion($sheet, 99), NotFound::class));
		$before = $lastLog();
		$L()['files']->removeVersion($sheet, 1);
		$check('version: removed at once, one log row', $logged($before) === ['file.version_removed'] && $one('SELECT id FROM file_versions WHERE file_id = :f AND number = 1', ['f' => $sheet]) === false);
		$check('version: its bytes too, after the commit', !is_file($v1Path));
		$check('version: ?v=1 is now not found; 2 and 3 remain', $throws(fn () => $L()['files']->download($sheet, 1), NotFound::class)
			&& array_column($L()['files']->versions($sheet)['list'], 'number') === [3, 2]);
		$check('version: the next one is 4, not a reused number', $L()['files']->addVersion($sheet, $txt('again.txt', "again\n"))['number'] === 4);

		// ===================================================================
		// comments on a free-standing file (step 13, Q4 B)
		// ===================================================================
		$before = $lastLog();
		$fc1    = $B()['comments']->add('file', $sheet, 'Looks good');
		$check('fcomment: Ben comments on the file; one log row', $fc1 > 0 && $logged($before) === ['comment.added']
			&& (int) $one('SELECT file_id FROM file_comments WHERE comment_id = :c', ['c' => $fc1]) === $sheet
			&& (int) $one('SELECT project_id FROM comments WHERE id = :c', ['c' => $fc1]) === $pA);
		$thread = $as($viewer)['comments']->thread('file', $sheet);
		$check('fcomment: the Viewer reads the thread', count($thread['comments']) === 1 && $thread['thing']['title'] === 'Sheet.txt');
		$check('fcomment: the Viewer may not add (no comment.own)', $as($viewer)['comments']->abilities('file', $sheet)['add'] === false);
		$check('fcomment: an outsider: not found', $throws(fn () => $as($outer)['comments']->thread('file', $sheet), NotFound::class));
		$check('fcomment: a file on a comment is not commentable: not found', $throws(fn () => $L()['comments']->add('file', $cFile2, 'x'), NotFound::class));
		$fcf = $B()['files']->addComment('file', $sheet, 'With a note', [$txt('Note.txt')]);
		$fcFile = (int) $fcf['files'][0];
		$check('fcomment: a comment with a file, the file on the comment', (string) $one('SELECT kind FROM files WHERE id = :f', ['f' => $fcFile]) === 'comment'
			&& (int) $one('SELECT comment_id FROM comment_files WHERE file_id = :f', ['f' => $fcFile]) === $fcf['commentId']);
		$check('fcomment: that file says it is on the file', ($B()['files']->show($fcFile)['on']['onKind'] ?? null) === 'file' && $B()['files']->show($fcFile)['on']['onId'] === $sheet);
		$check('fcomment: Anna may not close the file\'s comments', $throws(fn () => $A()['comments']->close('file', $sheet), \Throwable::class)
			&& $one('SELECT comments_closed_at FROM files WHERE id = :f', ['f' => $sheet]) === null);
		$B()['comments']->close('file', $sheet);
		$check('fcomment: Ben (its author) closes them', $one('SELECT comments_closed_at FROM files WHERE id = :f', ['f' => $sheet]) !== null);
		$check('fcomment: closed: a new comment refused', $throws(fn () => $A()['comments']->add('file', $sheet, 'late'), \Bfm\Core\Comments\CommentRefused::class));
		$B()['comments']->reopen('file', $sheet);

		// Moving the file takes its comments, and their files.
		$review = $L()['files']->moveReview('file', $sheet, $pB);
		$L()['files']->moveToProject('file', $sheet, $pB, $review['fingerprint']);
		$check('fcomment: moved with the file: its comments', (int) $one('SELECT COUNT(*) FROM comments WHERE id IN (:a, :b) AND project_id = :p', ['a' => $fc1, 'b' => $fcf['commentId'], 'p' => $pB]) === 2);
		$check('fcomment: and the file on a comment', (int) $one('SELECT project_id FROM files WHERE id = :f', ['f' => $fcFile]) === $pB);
		$check('fcomment: links and projects agree', (new FileStore($pdo, $tenant))->linkProblems($tKinds->linkKinds()) === []);

		// In the bin, hidden; removed for good, gone with it.
		[, $notePath] = $disk($fcFile);
		$L()['files']->deleteFile($sheet);
		$check('fcomment: the file binned: its thread not found', $throws(fn () => $L()['comments']->thread('file', $sheet), NotFound::class));
		$L()['files']->purgeNow('file', $sheet, 'Sheet.txt');
		$check('fcomment: removed for good: its comments and their files', (int) $one('SELECT COUNT(*) FROM comments WHERE id IN (:a, :b)', ['a' => $fc1, 'b' => $fcf['commentId']]) === 0
			&& $one('SELECT id FROM files WHERE id = :f', ['f' => $fcFile]) === false && !is_file($notePath));

		// ===================================================================
		// copy project: files (step 14, Q5 B, P-3 A)
		// ===================================================================
		$pS = $tProjects->create(['name' => 'Copy source', 'levels' => $lists], null, $lead);
		$toolEngine->forget();
		$sTop = $L()['files']->makeFolder($pS, null, 'Units');
		$sSub = $L()['files']->makeFolder($pS, $sTop, 'Unit 1');
		$sBin = $L()['files']->makeFolder($pS, null, 'Binned box');
		$sF1  = (int) $L()['files']->addToProject($pS, $sSub, [$txt('Worksheet.txt', "one\n")])[0]['fileId'];
		$L()['files']->addVersion($sF1, $txt('Worksheet.txt', "two\n"));
		$sF2  = (int) $L()['files']->addToProject($pS, null, [$txt('Top.txt')])[0]['fileId'];
		$L()['files']->addToProject($pS, $sBin, [$txt('Hidden.txt')]);
		$L()['files']->deleteFolder($sBin);
		$sF4  = (int) $L()['files']->addToProject($pS, null, [$txt('Gone.txt')])[0]['fileId'];
		$L()['files']->deleteFile($sF4);
		$sIt  = $tItems->create($pS, null, ['title' => 'Lesson'])[0];
		$L()['files']->addToItem($sIt, [$txt('On lesson.txt')]);
		$L()['files']->addComment('item', $sIt, 'A note', [$txt('On comment.txt')]);
		$L()['comments']->add('file', $sF2, 'A comment on Top');
		$L()['comments']->close('file', $sF2);

		$opts = $tProjects->copyOptions($pS);
		$check('copy: the Copy page counts the files: 2 free-standing, 1 on an item', $opts['files'] === 3, json_encode($opts['files']));

		$before = $lastLog();
		// A tool's copy has no members (no one copying it): its files are read through the tool.
		$pCopy  = $tProjects->copy($pS, null, ['name' => 'Copy target', 'items' => true, 'files' => true, 'dates' => 'keep']);
		$cLog   = json_decode((string) $one("SELECT details FROM activity_log WHERE account_id = :a AND action = 'project.copied' ORDER BY id DESC LIMIT 1", ['a' => $accountId]), true);
		$check('copy: one log row, with the file and folder counts', $logged($before) === ['project.copied'] && ($cLog['files'] ?? null) === 3 && ($cLog['folders'] ?? null) === 2, json_encode($cLog));
		$cFolders = $q('SELECT id, parent_id, name, depth FROM folders WHERE project_id = :p ORDER BY depth, id', ['p' => $pCopy])->fetchAll(\PDO::FETCH_ASSOC);
		$check('copy: the folder tree, without the binned folder', array_column($cFolders, 'name') === ['Units', 'Unit 1']
			&& (int) $cFolders[1]['parent_id'] === (int) $cFolders[0]['id'] && (int) $cFolders[1]['depth'] === 2, json_encode($cFolders));
		$cFiles = $q('SELECT id, kind, folder_id, name FROM files WHERE project_id = :p ORDER BY name', ['p' => $pCopy])->fetchAll(\PDO::FETCH_ASSOC);
		$check('copy: free-standing and item files; nothing binned, nothing from comments', array_column($cFiles, 'name') === ['On lesson.txt', 'Top.txt', 'Worksheet.txt'], implode(',', array_column($cFiles, 'name')));
		$cWs = (int) array_values(array_filter($cFiles, static fn (array $f): bool => $f['name'] === 'Worksheet.txt'))[0]['id'];
		$check('copy: in the copied folder', (int) $one('SELECT folder_id FROM files WHERE id = :f', ['f' => $cWs]) === (int) $cFolders[1]['id']);
		$check('copy: one version, number 1, the latest bytes (P-3 A)', (int) $one('SELECT COUNT(*) FROM file_versions WHERE file_id = :f', ['f' => $cWs]) === 1
			&& (int) $one('SELECT number FROM file_versions WHERE file_id = :f', ['f' => $cWs]) === 1
			&& file_get_contents($tFiles->download($cWs)->path) === "two\n");
		$check('copy: the same stored file, no bytes copied', $disk($cWs)[0] !== '' && $disk($cWs)[0] === $disk($sF1)[0]);
		$cLesson = (int) $one('SELECT f.id FROM files f JOIN item_files l ON l.file_id = f.id WHERE f.project_id = :p', ['p' => $pCopy]);
		$check('copy: the item\'s file is on the copied item', $cLesson > 0
			&& (int) $one('SELECT i.project_id FROM item_files l JOIN items i ON i.id = l.item_id WHERE l.file_id = :f', ['f' => $cLesson]) === $pCopy
			&& (int) $one('SELECT l.item_id FROM item_files l WHERE l.file_id = :f', ['f' => $cLesson]) !== $sIt);
		$check('copy: no comments came, and the copy\'s comments are open', (int) $one('SELECT COUNT(*) FROM file_comments l JOIN files f ON f.id = l.file_id WHERE f.project_id = :p', ['p' => $pCopy]) === 0
			&& $one("SELECT comments_closed_at FROM files WHERE project_id = :p AND name = 'Top.txt'", ['p' => $pCopy]) === null);
		$check('copy: links and paths agree', (new FileStore($pdo, $tenant))->linkProblems($tKinds->linkKinds()) === [] && (new FolderStore($pdo, $tenant))->treeProblems() === []);

		$pBare = $tProjects->copy($pS, null, ['name' => 'Copy bare', 'items' => true, 'dates' => 'keep']);
		$check('copy: Files not ticked: no files, no folders', (int) $one('SELECT COUNT(*) FROM files WHERE project_id = :p', ['p' => $pBare]) === 0
			&& (int) $one('SELECT COUNT(*) FROM folders WHERE project_id = :p', ['p' => $pBare]) === 0);
		$pNoItems = $tProjects->copy($pS, null, ['name' => 'Copy no items', 'files' => true, 'dates' => 'keep']);
		$check('copy: Files without Items: the free-standing ones only', (int) $one('SELECT COUNT(*) FROM files WHERE project_id = :p', ['p' => $pNoItems]) === 2);
		$check('copy: someone who cannot see the project: not found', $throws(fn () => $mkProjects($as($outer)['perm'], $toolLog, $mkEngine())->copyOptions($pS), NotFound::class));

		// Deleting the original for good leaves the copy's bytes.
		[, $wsPath] = $disk($cWs);
		$tx->run(static function () use ($pPurger, $accountId, $pS): void
			{
			$pPurger->purgeTree($accountId, $pS);
			});
		$check('copy: the original removed for good, the copy\'s file stays, bytes and all', $one('SELECT id FROM projects WHERE id = :p', ['p' => $pS]) === false
			&& is_file($wsPath) && file_get_contents($tFiles->download($cWs)->path) === "two\n");

		// ===================================================================
		// rescan: pending versions asked again (step 14)
		// ===================================================================
		require_once dirname(__DIR__) . '/tests/C4PretendScanner.php';
		$pretend = new C4PretendScanner(true);
		$scans   = new PendingScans($pdo, $storage, $pretend, $fPurger);
		$okF     = (int) $L()['files']->addToProject($pA, null, [$txt('Waiting.txt', "fine\n")])[0]['fileId'];
		$badF    = (int) $L()['files']->addToProject($pA, null, [$txt('Bad.txt', 'x ' . C4PretendScanner::MARK . "\n")])[0]['fileId'];
		$twoF    = (int) $L()['files']->addToProject($pA, null, [$txt('Two.txt', "v1\n")])[0]['fileId'];
		$L()['files']->addVersion($twoF, $txt('Two.txt', 'v2 ' . C4PretendScanner::MARK . "\n"));
		$q("UPDATE file_versions SET scan_state = 'pending' WHERE file_id IN (:a, :b) OR (file_id = :c AND number = 2)", ['a' => $okF, 'b' => $badF, 'c' => $twoF]);
		[, $badPath] = $disk($badF);
		[, $twoPath] = $disk($twoF);
		$pendingN = static fn (): int => (int) $one("SELECT COUNT(*) FROM file_versions WHERE account_id = :a AND scan_state = 'pending'", ['a' => $accountId]);

		$r = $scans->run(50, $accountId);
		$check('rescan: scanner down: nothing changes, the run stops', $r['down'] && $r['clean'] === 0 && $r['infected'] === [] && $pendingN() === 3, json_encode($r));
		$check('rescan: while pending, it cannot be downloaded', $throws(fn () => $L()['files']->download($okF), \Throwable::class));

		$pretend->setDown(false);
		$before = $lastLog();
		$r      = $scans->run(50, $accountId);
		$check('rescan: the clean one: clean, and downloadable', $r['clean'] === 1 && (string) $one('SELECT scan_state FROM file_versions WHERE file_id = :f', ['f' => $okF]) === 'clean'
			&& file_get_contents($L()['files']->download($okF)->path) === "fine\n", json_encode($r));
		$check('rescan: an infected only version: the file removed for good, its bytes too', $one('SELECT id FROM files WHERE id = :f', ['f' => $badF]) === false && !is_file($badPath));
		$check('rescan: an infected newer version: removed; the earlier one is what people get', (int) $one('SELECT COUNT(*) FROM file_versions WHERE file_id = :f', ['f' => $twoF]) === 1
			&& file_get_contents($L()['files']->download($twoF)->path) === "v1\n" && !is_file($twoPath));
		$check('rescan: one log row per infected version, naming what was found', $logged($before) === ['file.infected', 'file.infected'] && count($r['infected']) === 2
			&& $r['infected'][0]['found'] === 'Bfm-Pretend-Signature' && $r['infected'][0]['fileRemoved'] && !$r['infected'][1]['fileRemoved'], json_encode($r));
		$check('rescan: nothing left pending', $pendingN() === 0);
		$q("UPDATE file_versions SET scan_state = 'pending' WHERE file_id = :f", ['f' => $okF]);
		$check('rescan: with no scanner set up, nothing is asked and it stays pending', (new PendingScans($pdo, $storage, new \Bfm\Core\Files\Scan\NoScanner(), $fPurger))->run(50, $accountId) === ['clean' => 0, 'infected' => [], 'down' => false]
			&& $pendingN() === 1);
		$q("UPDATE file_versions SET scan_state = 'clean' WHERE file_id = :f", ['f' => $okF]);

		// ===================================================================
		// end
		// ===================================================================
		$check('end: every file\'s link rows and project agree', (new FileStore($pdo, $tenant))->linkProblems($tKinds->linkKinds()) === [], implode('; ', (new FileStore($pdo, $tenant))->linkProblems($tKinds->linkKinds())));
		$check('end: every folder\'s path agrees with its parents', (new FolderStore($pdo, $tenant))->treeProblems() === []);
		$check('end: every stored row has its bytes', (static function () use ($pdo, $accountId, $storage): bool
			{
			$s = $pdo->prepare('SELECT storage_name FROM stored_files WHERE account_id = :a');
			$s->execute(['a' => $accountId]);

			foreach ($s->fetchAll(\PDO::FETCH_COLUMN) as $n)
				{
				if (!$storage->exists($accountId, (string) $n))
					{
					return false;
					}
				}

			return true;
			})());
		}
	catch (\Throwable $e)
		{
		$check('files: unexpected ' . get_class($e), false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');

		if ($pdo->inTransaction())
			{
			$pdo->rollBack();
			}
		}
	finally
		{
		foreach ($accountIds as $aid)
			{
			bfm_selftest_purge($pdo, $aid);
			$pdo->prepare("DELETE FROM accounts WHERE id = :a AND slug LIKE 'selftest-%'")->execute(['a' => $aid]);
			}

		$rmTree($base);
		}
	})();
