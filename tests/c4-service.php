<?php
declare(strict_types=1);

/**
 * C4 self-test, sections W, 1, 2, 3, G: FileService (C4-BUILDPLAN.md
 * section 5; build step 7), against the real database in throwaway
 * accounts removed at the end, with a storage folder of its own. Included
 * by bin/c4-selftest.php, which supplies $check(name, ok, detail) and
 * $basePath.
 *
 *   W  wiring: FileKinds (the core's kinds, what it refuses, unknown kinds
 *      404), UploadSource (fields left empty, several files, forged
 *      uploads refused), FileService on Deps
 *   1  Solo with a helper: files in a project the helper cannot see answer
 *      not found (show, the list, abilities, uploading, the Files page);
 *      her own uploads work
 *   2  Homeschool: Anna uploads to an item she did not make; Pat for Anna:
 *      author Anna, "Pat, for Anna", the log agrees; a photo is shown as a
 *      picture with its thumbnail; a comment with a file is saved together
 *      (two log rows), a refused file saves neither; closed comments
 *   3  Team with a client: a Commenter cannot attach to a comment (Q12 A)
 *      but can comment; nothing of the other project's files is reachable;
 *      an item and a discussion moved take their files (and their
 *      comments' files) with them
 *   G  rules: nothing chosen, too many; one refused file does not cost the
 *      others; a Viewer cannot upload; same name in the same place (Q3 B);
 *      folders (another project's, binned); archived; a binned item or
 *      deleted comment hides its files; who may change what; one log row
 *      per file; every file's link rows and project at the end
 *   D  sending (step 9, section 7): what download() and thumb() give whom;
 *      the originals rule (a child's: the child and the people
 *      responsible for them; anyone else's: members; never someone who
 *      sees an open project without joining), taking effect at once; HEIC;
 *      thumbnails; versions by number; a file still being virus-checked;
 *      a moved file's project; the list's hasOriginal / mayOriginal
 */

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
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Discussions\DiscussionStore;
use Bfm\Core\Error\Logger;
use Bfm\Core\Files\FileKinds;
use Bfm\Core\Files\FileKindStore;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Files\FileSaver;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\FileStore;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Files\FileVersionStore;
use Bfm\Core\Files\FolderStore;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Files\UploadRefused;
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
require_once dirname(__DIR__) . '/tests/C4Fixtures.php';

(static function () use ($check, $basePath): void
	{
	$container = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($container);
	$pdo = $container->get(\PDO::class);

	$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-service-' . bin2hex(random_bytes(6));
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

	/** True when $fn throws $class. */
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

	try
		{
		// ===================================================================
		// Setup: an account, services per person, sources of uploads
		// ===================================================================
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c4-service', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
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

		$storage = new FileStorage($storeRoot, $pkg . DIRECTORY_SEPARATOR . 'public');
		$storage->checkPlacement();
		$config  = FilesConfig::fromConfig(['files' => ['storage' => $storeRoot]], $pkg);

		/** One guard's comments, discussions and files, pointing at each other through the two registries. */
		$mkServices = static function (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ItemService $it) use ($pdo, $tenant, $settings, $storage, $config): array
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
				);

			$c = new CommentService(
				$g, $ckinds, new CommentStore($pdo, $tenant), new MentionStore($pdo, $tenant), new VersionStore($pdo, $tenant),
				new SeenStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $e,
				$settings, $log, new Transaction($pdo),
			);
			$d = new DiscussionService(
				$g, $dstore, $c, new CommentStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $e,
				new CommentPurger($pdo), $settings, $log, new Transaction($pdo),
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
				new UserLinkStore($pdo, $tenant), $storage,
			);

			return [$c, $d, $f, $fkinds];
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
		$as = static function (int $uid, ?int $for = null) use ($pdo, $tenant, $sessions, $mkEngine, $mkItems, $mkServices): array
			{
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.1', 'c4-selftest');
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
			[$comments, $discussions, $files] = $mkServices($perm, $log, $eng, $items);

			return ['perm' => $perm, 'items' => $items, 'comments' => $comments, 'discussions' => $discussions, 'files' => $files];
			};

		$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();
		$logged  = static fn (int $after): array => array_column((new ActivityLog($pdo, $tenant, null))->since($after), 'action');
		$logRows = static fn (int $after): array => (new ActivityLog($pdo, $tenant, null))->since($after);
		$role    = static fn (string $key): int => $keys[$key];

		/** @param list<string> $siteRoles */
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

		/** An upload from bytes, as the command line makes one. */
		$src = static function (string $bytes, string $name) use ($base): UploadSource
			{
			$p = $base . DIRECTORY_SEPARATOR . 'src-' . bin2hex(random_bytes(5));
			file_put_contents($p, $bytes);

			return UploadSource::local($p, $name);
			};
		$txt = static fn (string $name): UploadSource => $src("Some notes\n", $name);
		$pdf = static fn (string $name): UploadSource => $src("%PDF-1.4\n%%EOF\n", $name);
		$jpg = static fn (string $name): UploadSource => $src(C4Fixtures::picture('jpeg', 1000, 500), $name);
		$exe = static fn (string $name): UploadSource => $src('MZ' . str_repeat("\0", 64), $name);

		$fileProject = static fn (int $fileId): int => (int) $one('SELECT project_id FROM files WHERE id = :f', ['f' => $fileId]);
		$counts      = static fn (): array => [
			(int) $one('SELECT COUNT(*) FROM files WHERE account_id = :a', ['a' => $accountId]),
			(int) $one('SELECT COUNT(*) FROM comments WHERE account_id = :a', ['a' => $accountId]),
			(int) $one('SELECT COUNT(*) FROM stored_files WHERE account_id = :a', ['a' => $accountId]),
			];
		$workDirs = static fn (): int => count(glob($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*') ?: []);

		$lists  = [['name' => 'List', 'plural' => 'Lists'], ['name' => 'Task', 'plural' => 'Tasks']];
		$course = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons'], ['name' => 'Assignment', 'plural' => 'Assignments']];

		// ===================================================================
		// W  Wiring
		// ===================================================================
		$noThing = static fn (int $id): FileThing => throw new NotFound();
		$fk      = FileKinds::core($noThing, $noThing);
		$check('W the core\'s linked kinds are item and comment', $fk->kinds() === ['item', 'comment']);
		$check('W every kind needs project.view and file.view', array_slice($fk->get('item')['view'], 0, 2) === ['project.view', 'file.view']
			&& in_array('item.view', $fk->get('item')['view'], true) && in_array('comment.view', $fk->get('comment')['view'], true));
		$check('W linkKinds() is what linkProblems() takes', $fk->linkKinds()['comment'] === ['link' => 'comment_files', 'column' => 'comment_id', 'table' => 'comments', 'project' => 'project_id']);
		$check('W the free-standing kind cannot be registered', $throws(fn () => $fk->add('project', 'project', 'projects', 'project_files', 'project_id', [], $noThing), \InvalidArgumentException::class));
		$check('W a kind cannot be registered twice', $throws(fn () => $fk->add('item', 'item', 'items', 'item_files', 'item_id', [], $noThing), \InvalidArgumentException::class));
		$check('W names must be plain lower_snake', $throws(fn () => $fk->add('x', 'x', 'items; DROP', 'x_files', 'x_id', [], $noThing), \InvalidArgumentException::class));
		$check('W an unknown kind answers not found', $throws(fn () => $fk->resolve('nothing', 1), NotFound::class));
		$wrong = FileKinds::core(static fn (int $id): FileThing => new FileThing('item', $id + 1, 1, 'x', null), $noThing);
		$check('W a resolver returning the wrong thing is a coding error', $throws(fn () => $wrong->resolve('item', 5), \LogicException::class));

		$tmpExisting = $base . DIRECTORY_SEPARATOR . 'existing.txt';
		file_put_contents($tmpExisting, "on the server\n");
		$check('W a field left empty gives no uploads', UploadSource::fromFiles(['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]) === []);
		$several = UploadSource::fromFiles([
			'name'     => ['a.txt', '', 'b.pdf'],
			'type'     => ['', '', ''],
			'tmp_name' => ['/tmp/x1', '', '/tmp/x2'],
			'error'    => [0, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_INI_SIZE],
			'size'     => [1, 0, 0],
			]);
		$check('W several files: the empty one left out, the too-large one kept for its message', count($several) === 2
			&& $several[0]->name === 'a.txt' && $several[1]->name === 'b.pdf');
		$check('W anything not shaped as PHP builds it gives none', UploadSource::fromFiles('x') === [] && UploadSource::fromFiles(['name' => 'a']) === []
			&& UploadSource::fromFiles(['name' => 'a', 'tmp_name' => 'b', 'error' => '0']) === []);
		$check('W the name shown is cleaned', UploadSource::fromFiles(['name' => "C:\\Users\\anna\\home\u{202E}fdp.exe", 'tmp_name' => 'x', 'error' => 0])[0]->name === 'homefdp.exe');

		$wSaver = new FileSaver($storage, $config, $settings, new FileKindStore($pdo, $tenant), new StoredFileStore($pdo, $tenant), new FileStore($pdo, $tenant), new FileVersionStore($pdo, $tenant), new Transaction($pdo));
		$forged = UploadSource::fromFiles(['name' => 'existing.txt', 'tmp_name' => $tmpExisting, 'error' => 0]);
		$why    = $thrown(fn () => $forged[0]->check($wSaver->intake()), UploadRefused::class);
		$check('W a file on the server passed as an upload is refused', str_contains($why, 'No file was received'), $why);
		$check('W and is left where it was', is_file($tmpExisting));
		$check('W a too-large upload gives PHP\'s reason', str_contains($thrown(fn () => $several[1]->check($wSaver->intake()), UploadRefused::class), 'larger than this server accepts'));

		$check('W FileService is registered', $container->get(FileService::class) instanceof FileService && $container->get(FileKinds::class) instanceof FileKinds);
		$check('W pages get it as Deps::files()', method_exists(Deps::class, 'files')
			&& (new \ReflectionMethod(Deps::class, 'files'))->getReturnType()?->getName() === FileService::class);

		// ===================================================================
		// 1  Solo with a helper
		// ===================================================================
		$toolEngine->forget();
		$pa    = $mkUser('pa@c4s.local', ['admin'], 'full', 'Pa');
		$helen = $mkUser('helen@c4s.local', ['basic'], 'full', 'Helen');
		$book  = $tProjects->create(['name' => 'Book', 'levels' => $lists], null, $pa);
		$draft = $tProjects->create(['name' => 'Draft', 'levels' => $lists], $book);
		$tMembers->add($draft, $helen, $role('contributor'));
		$bookIt  = $tItems->create($book, null, ['title' => 'Outline'])[0];
		$draftIt = $tItems->create($draft, null, ['title' => 'Chapter 1'])[0];

		$PA  = $as($pa);
		$out = $PA['files']->addToItem($bookIt, [$txt('Outline notes.txt')]);
		$check('solo: the owner uploads to his item', count($out) === 1 && $out[0]['ok'] && $out[0]['fileId'] > 0, json_encode($out));
		$paFile = (int) $out[0]['fileId'];
		$PA['files']->addToProject($book, null, [$txt('Contract.txt')]);

		$H = $as($helen);
		$check('solo: the helper\'s view of his file answers not found', $throws(fn () => $H['files']->show($paFile), NotFound::class));
		$check('solo: and the item\'s list', $throws(fn () => $H['files']->forThing('item', $bookIt), NotFound::class));
		$check('solo: and its abilities', $throws(fn () => $H['files']->abilities('item', $bookIt), NotFound::class));
		$check('solo: and uploading there', $throws(fn () => $H['files']->addToItem($bookIt, [$txt('x.txt')]), NotFound::class));
		$check('solo: and the project\'s Files page', $throws(fn () => $H['files']->forThing('project', $book), NotFound::class));
		$check('solo: and uploading onto it', $throws(fn () => $H['files']->addToProject($book, null, [$txt('x.txt')]), NotFound::class));
		$check('solo: an unknown kind answers not found', $throws(fn () => $H['files']->forThing('nothing', $draftIt), NotFound::class));

		$hOut = $H['files']->addToItem($draftIt, [$txt('Chapter 1 notes.txt')]);
		$check('solo: the helper uploads in her project', $hOut[0]['ok']);
		$hList = $as($pa)['files']->forThing('item', $draftIt);
		$check('solo: the owner sees it, by her', count($hList) === 1 && $hList[0]['authorName'] === 'Helen' && $hList[0]['writtenByName'] === null);
		$check('solo: he may change it (Change any file)', $hList[0]['can']['change'] === true);
		$check('solo: she sees her own', $as($helen)['files']->show((int) $hOut[0]['fileId'])['name'] === 'Chapter 1 notes.txt');

		// ===================================================================
		// 2  Homeschool
		// ===================================================================
		$toolEngine->forget();
		$par  = $mkUser('par@c4s.local', ['admin'], 'full', 'Parent');
		$pat  = $mkUser('pat@c4s.local', ['admin'], 'full', 'Pat');
		$anna = $mkUser('anna@c4s.local', ['basic'], 'restricted', 'Anna');
		$ben  = $mkUser('ben@c4s.local', ['basic'], 'restricted', 'Ben');
		$links->add($pat, $anna, null);

		$year   = $tProjects->create(['name' => 'Year', 'levels' => $course], null, $par);
		$tMembers->add($year, $pat, $role('lead'));
		$tMembers->add($year, $anna, $role('contributor'));
		$tMembers->add($year, $ben, $role('contributor'));
		$unit   = $tItems->create($year, null, ['title' => 'Unit 1'])[0];
		$lesson = $tItems->create($year, $unit, ['title' => 'Lesson 3'])[0];

		$A = $as($anna);
		$ab = $A['files']->abilities('item', $lesson);
		$check('home: Anna may see and add files on a Lesson she did not make', $ab['view'] && $ab['add'] && $ab['reason'] === null, json_encode($ab));
		$check('home: the form states the largest file', $ab['maxBytes'] > 0 && $ab['maxWords'] !== '');

		$before = $lastLog();
		$aOut   = $A['files']->addToItem($lesson, [$pdf('Worksheet 3.pdf')]);
		$check('home: Anna hands in her worksheet', $aOut[0]['ok']);
		$check('home: logged once, as file.added', $logged($before) === ['file.added']);

		$PfA    = $as($pat, $anna);
		$before = $lastLog();
		$pOut   = $PfA['files']->addToItem($lesson, [$jpg('Page 5 photo.jpg')]);
		$check('home: Pat, for Anna, uploads a photo', $pOut[0]['ok'], json_encode($pOut));
		$photo  = (int) $pOut[0]['fileId'];
		$check('home: the file is Anna\'s; Pat uploaded it', (int) $one('SELECT author_id FROM files WHERE id = :f', ['f' => $photo]) === $anna
			&& (int) $one('SELECT written_by_id FROM files WHERE id = :f', ['f' => $photo]) === $pat);
		$rows = $logRows($before);
		$check('home: the log says Pat, for Anna (one row)', count($rows) === 1 && $rows[0]['action'] === 'file.added' && $rows[0]['actor'] === $pat && $rows[0]['for'] === $anna);
		$shown = $as($ben)['files']->show($photo);
		$check('home: Ben sees it "Pat, for Anna"', $shown['authorName'] === 'Anna' && $shown['writtenByName'] === 'Pat');
		$check('home: shown as a picture with its own thumbnail', $shown['show'] === 'picture' && $shown['thumb'] === 'own' && $shown['width'] === 1000 && $shown['height'] === 500);
		$check('home: Ben may not change Anna\'s file', $shown['can']['change'] === false);
		$check('home: Anna may change her own', $as($anna)['files']->show($photo)['can']['change'] === true);
		$check('home: where it is', $shown['on']['kind'] === 'item' && $shown['on']['id'] === $lesson && $shown['on']['projectId'] === $year);
		$check('home: no storage name or path comes back', !array_key_exists('storageName', $shown) && !str_contains(json_encode($shown) ?: '', $storeRoot));

		// A comment with a file (Q12 A).
		$before = $lastLog();
		$withFile = $as($anna)['files']->addComment('item', $lesson, 'Here is page 6.', [$pdf('Page 6.pdf')]);
		$check('home: a comment with a file is saved', $withFile['commentId'] > 0 && count($withFile['files']) === 1);
		$check('home: two log rows: the comment and its files', $logged($before) === ['comment.added', 'files.added'], json_encode($logged($before)));
		$thread = $as($ben)['files']->forThread('item', $lesson);
		$check('home: the thread lists the file under its comment', array_keys($thread) === [$withFile['commentId']] && $thread[$withFile['commentId']][0]['name'] === 'Page 6.pdf');
		$onComment = $as($ben)['files']->show($withFile['files'][0]);
		$check('home: the file is on the comment, the comment on the Lesson', $onComment['kind'] === 'comment' && $onComment['on']['kind'] === 'comment'
			&& $onComment['on']['id'] === $withFile['commentId'] && $onComment['on']['onKind'] === 'item' && $onComment['on']['onId'] === $lesson);
		$check('home: Pat for Anna: the comment and its file are Anna\'s', ($c = $as($pat, $anna)['files']->addComment('item', $lesson, 'Anna says hi.', [$txt('hi.txt')]))['commentId'] > 0
			&& (int) $one('SELECT author_id FROM comments WHERE id = :c', ['c' => $c['commentId']]) === $anna
			&& (int) $one('SELECT author_id FROM files WHERE id = :f', ['f' => $c['files'][0]]) === $anna
			&& (int) $one('SELECT written_by_id FROM files WHERE id = :f', ['f' => $c['files'][0]]) === $pat);

		// A refused file saves neither the comment nor the other file.
		$was = $counts();
		$why = $thrown(fn () => $as($anna)['files']->addComment('item', $lesson, 'Two files.', [$pdf('fine.pdf'), $exe('game.exe')]), UploadRefused::class);
		$check('home: a refused file is named in the refusal', str_starts_with($why, 'game.exe: '), $why);
		$check('home: and nothing is saved: no comment, no file, nothing stored', $counts() === $was, json_encode([$counts(), $was]));
		$check('home: and no work folder is left', $workDirs() === 0);

		// A refused comment saves no file either.
		$was = $counts();
		$check('home: an empty comment with a file is refused', $throws(fn () => $as($anna)['files']->addComment('item', $lesson, '   ', [$pdf('alone.pdf')]), CommentRefused::class));
		$check('home: and its file is not kept', $counts() === $was && $workDirs() === 0);

		// Closed comments (Q9 B).
		$as($par)['comments']->close('item', $lesson);
		$check('home: closed: a comment with a file is refused in plain words', $thrown(fn () => $as($anna)['files']->addComment('item', $lesson, 'Late.', [$txt('late.txt')]), CommentRefused::class) === 'Comments are closed here.');
		$check('home: closed: the form offers no file field', $as($anna)['files']->commentAbilities('item', $lesson)['add'] === false);
		$check('home: closed: files can still go on the Lesson itself', $as($anna)['files']->addToItem($lesson, [$txt('still.txt')])[0]['ok']);
		$as($par)['comments']->reopen('item', $lesson);
		$check('home: without files it is an ordinary comment', $as($anna)['files']->addComment('item', $lesson, 'No files.', [])['files'] === []);

		// ===================================================================
		// 3  Team with a client
		// ===================================================================
		$toolEngine->forget();
		$s1 = $mkUser('s1@c4s.local', ['member'], 'full', 'Sam');
		$s2 = $mkUser('s2@c4s.local', ['member'], 'full', 'Sue');
		$cl = $mkUser('cl@c4s.local', ['basic'], 'full', 'Client');
		$vw = $mkUser('vw@c4s.local', ['basic'], 'full', 'Viewer');
		$pA = $tProjects->create(['name' => 'Client site', 'levels' => $lists], null, $s1);
		$pB = $tProjects->create(['name' => 'Internal', 'levels' => $lists], null, $s1);
		$tMembers->add($pA, $s2, $role('contributor'));
		$tMembers->add($pB, $s2, $role('contributor'));
		$tMembers->add($pA, $cl, $role('commenter'));
		$tMembers->add($pA, $vw, $role('viewer'));
		$aItem = $tItems->create($pA, null, ['title' => 'Homepage'])[0];
		$bItem = $tItems->create($pB, null, ['title' => 'Margins'])[0];

		$S1    = $as($s1);
		$bFile = (int) $S1['files']->addToItem($bItem, [$txt('Margins.txt')])[0]['fileId'];
		$bCom  = $S1['files']->addComment('item', $bItem, 'Do not show the client.', [$txt('Costs.txt')]);
		$bFree = (int) $S1['files']->addToProject($pB, null, [$txt('Pricing.txt')])[0]['fileId'];

		$C = $as($cl);
		$check('team: the client may comment on pA', $C['comments']->abilities('item', $aItem)['add'] === true);
		$check('team: but the form offers no file field (Q12 A)', $C['files']->commentAbilities('item', $aItem)['add'] === false);
		$was = $counts();
		$check('team: a comment with a file from the client is refused (403)', $throws(fn () => $as($cl)['files']->addComment('item', $aItem, 'See this', [$txt('mine.txt')]), Forbidden::class));
		$check('team: and nothing is saved', $counts() === $was && $workDirs() === 0);
		$check('team: without a file it goes through', $as($cl)['files']->addComment('item', $aItem, 'Looks good', [])['commentId'] > 0);
		$cab = $as($cl)['files']->abilities('item', $aItem);
		$check('team: the client sees pA\'s files but cannot add', $cab['view'] === true && $cab['add'] === false);
		$check('team: uploading onto an item is refused (403)', $throws(fn () => $as($cl)['files']->addToItem($aItem, [$txt('x.txt')]), Forbidden::class));

		$C = $as($cl);
		$check('team: pB\'s file answers not found', $throws(fn () => $C['files']->show($bFile), NotFound::class));
		$check('team: its comment\'s file too', $throws(fn () => $C['files']->show($bCom['files'][0]), NotFound::class));
		$check('team: its free-standing file too', $throws(fn () => $C['files']->show($bFree), NotFound::class));
		$check('team: the item\'s list', $throws(fn () => $C['files']->forThing('item', $bItem), NotFound::class));
		$check('team: the thread\'s files', $throws(fn () => $C['files']->forThread('item', $bItem), NotFound::class));
		$check('team: the Files page', $throws(fn () => $C['files']->forThing('project', $pB), NotFound::class));
		$check('team: the abilities', $throws(fn () => $C['files']->abilities('item', $bItem), NotFound::class));
		$check('team: a file id that does not exist answers the same', $throws(fn () => $C['files']->show(999999999), NotFound::class));

		$check('team: a Viewer sees files', $as($vw)['files']->forThing('item', $aItem) === []);
		$check('team: but cannot upload (403)', $throws(fn () => $as($vw)['files']->addToItem($aItem, [$txt('v.txt')]), Forbidden::class)
			&& $throws(fn () => $as($vw)['files']->addToProject($pA, null, [$txt('v.txt')]), Forbidden::class));

		// An item moved takes its files and its comments' files.
		$S1  = $as($s1);
		$rev = $S1['items']->moveReview($bItem, $pA, null);
		$S1['items']->move($bItem, $pA, null, $rev['fingerprint']);
		$check('team: an item moved takes its files', $fileProject($bFile) === $pA);
		$check('team: and the files on its comments', $fileProject($bCom['files'][0]) === $pA);
		$check('team: the client now sees them', $as($cl)['files']->show($bFile)['name'] === 'Margins.txt'
			&& isset($as($cl)['files']->forThread('item', $bItem)[$bCom['commentId']]));
		$check('team: a free-standing file stays in its project', $fileProject($bFree) === $pB);

		// A discussion moved takes its comments' files.
		$S1   = $as($s1);
		$disc = $S1['discussions']->start($pB, 'Pricing', 'Our margins.');
		$dCom = $S1['files']->addComment('discussion', $disc, 'The sheet.', [$txt('Sheet.txt')]);
		$check('team: a file on a discussion\'s comment', $dCom['commentId'] > 0 && $fileProject($dCom['files'][0]) === $pB);
		$S1 = $as($s1);
		$S1['discussions']->move($disc, $pA, $S1['discussions']->moveReview($disc, $pA)['fingerprint']);
		$check('team: a discussion moved takes its comments\' files', $fileProject($dCom['files'][0]) === $pA);

		// ===================================================================
		// G  Rules
		// ===================================================================
		$S1 = $as($s1);
		$check('rules: nothing chosen is refused', $thrown(fn () => $S1['files']->addToItem($aItem, []), FileRefused::class) === 'Choose a file to upload.');
		$many = array_fill(0, FileService::MAX_PER_UPLOAD + 1, $txt('n.txt'));
		$check('rules: more than 20 at once is refused', str_contains($thrown(fn () => $as($s1)['files']->addToItem($aItem, $many), FileRefused::class), 'At most 20 files at once'));

		$before = $lastLog();
		$mixed  = $as($s1)['files']->addToItem($aItem, [$txt('Good.txt'), $exe('Bad.exe'), $pdf('Also good.pdf')]);
		$check('rules: one refused file does not cost the others', array_column($mixed, 'ok') === [true, false, true], json_encode($mixed));
		$check('rules: the refused one says why', str_contains($mixed[1]['message'], '.exe') && $mixed[1]['fileId'] === null);
		$check('rules: one log row per file saved', $logged($before) === ['file.added', 'file.added']);
		$check('rules: the list, by name', array_column($as($s1)['files']->forThing('item', $aItem), 'name') === ['Also good.pdf', 'Good.txt']);

		$good = $as($s1)['files']->forThing('item', $aItem)[1];
		$check('rules: a text file is a download, sized', $good['show'] === 'download' && $good['thumb'] === null && $good['size'] === 11 && $good['sizeWords'] === '1 KB' && $good['version'] === 1);
		$check('rules: Sue (Contributor) may not change Sam\'s file', $as($s2)['files']->forThing('item', $aItem)[1]['can']['change'] === false);
		$sOwn = (int) $as($s2)['files']->addToItem($aItem, [$txt('Sue.txt')])[0]['fileId'];
		$check('rules: but may change her own', $as($s2)['files']->show($sOwn)['can']['change'] === true);

		// Same name in the same place (Q3 B).
		$S1    = $as($s1);
		$first = $S1['files']->addToProject($pA, null, [$txt('Plan.txt')]);
		$again = $as($s1)['files']->addToProject($pA, null, [$txt('PLAN.txt')]);
		$check('rules: the same name again is not saved; the file there is named', $again[0]['ok'] === false && $again[0]['sameNameId'] === $first[0]['fileId']
			&& str_contains($again[0]['message'], 'already here'), json_encode($again));
		$check('rules: and no work folder is left', $workDirs() === 0);
		$sep = $as($s1)['files']->addToProject($pA, null, [$txt('PLAN.txt')], true);
		$check('rules: "separate file" saves it beside the other', $sep[0]['ok'] && count($as($s1)['files']->forThing('project', $pA)) === 2);
		$check('rules: the same name on an item is fine', $as($s1)['files']->addToItem($aItem, [$txt('Good.txt')])[0]['ok']);

		// Folders.
		$fo     = new FolderStore($pdo, $tenant);
		$specs  = $fo->create($pA, null, 'Specs', $s1);
		$inner  = $fo->create($pA, $specs, 'Drafts', $s1);
		$bOnly  = $fo->create($pB, null, 'Secret', $s1);
		$inF    = $as($s1)['files']->addToProject($pA, $inner, [$txt('Spec v1.txt')]);
		$check('rules: a file into a folder', $inF[0]['ok'] && array_column($as($s1)['files']->forThing('project', $pA, $inner), 'name') === ['Spec v1.txt']);
		$check('rules: the same name in another place is fine', $as($s1)['files']->addToProject($pA, $specs, [$txt('Plan.txt')])[0]['ok']);
		$check('rules: another project\'s folder answers not found', $throws(fn () => $as($s1)['files']->addToProject($pA, $bOnly, [$txt('x.txt')]), NotFound::class)
			&& $throws(fn () => $as($s1)['files']->forThing('project', $pA, $bOnly), NotFound::class));
		$check('rules: a folder on an item\'s list answers not found', $throws(fn () => $as($s1)['files']->forThing('item', $aItem, $specs), NotFound::class));
		$fo->bin($specs, $s1);
		$check('rules: a file inside a binned folder is hidden', $throws(fn () => $as($s1)['files']->show((int) $inF[0]['fileId']), NotFound::class)
			&& $throws(fn () => $as($s1)['files']->forThing('project', $pA, $inner), NotFound::class)
			&& $throws(fn () => $as($s1)['files']->addToProject($pA, $inner, [$txt('y.txt')]), NotFound::class));
		$fo->restore($specs);
		$check('rules: and back when it is restored', $as($s1)['files']->show((int) $inF[0]['fileId'])['name'] === 'Spec v1.txt');

		// Archived (rule 9).
		$q('UPDATE projects SET archived_at = NOW() WHERE id = :p', ['p' => $pA]);
		$S1  = $as($s1);
		$why = $thrown(fn () => $S1['files']->addToItem($aItem, [$txt('late.txt')]), FileRefused::class);
		$check('rules: archived: uploading is refused in plain words', str_contains($why, 'archived'), $why);
		$check('rules: archived: so is the Files page', str_contains($thrown(fn () => $as($s1)['files']->addToProject($pA, null, [$txt('late.txt')]), FileRefused::class), 'archived'));
		$aAb = $as($s1)['files']->abilities('item', $aItem);
		$check('rules: archived: abilities say why', $aAb['add'] === false && $aAb['view'] === true && str_contains((string) $aAb['reason'], 'archived'));
		$check('rules: archived: files are still readable, nobody may change them', $as($s1)['files']->show($sOwn)['can']['change'] === false
			&& count($as($s1)['files']->forThing('item', $aItem)) > 0);
		$q('UPDATE projects SET archived_at = NULL WHERE id = :p', ['p' => $pA]);

		// A binned item, a deleted comment.
		$hide  = $tItems->create($pA, null, ['title' => 'To bin'])[0];
		$hFile = (int) $as($s1)['files']->addToItem($hide, [$txt('Gone.txt')])[0]['fileId'];
		$tItems->delete($hide);
		$check('rules: a binned item hides its files', $throws(fn () => $as($s1)['files']->show($hFile), NotFound::class)
			&& $throws(fn () => $as($s1)['files']->forThing('item', $hide), NotFound::class));
		$tItems->restore($hide);
		$check('rules: and they come back with it', $as($s1)['files']->show($hFile)['name'] === 'Gone.txt');

		$dc = $as($s1)['files']->addComment('item', $hide, 'Wrong file, sorry.', [$txt('Wrong.txt')]);
		$as($s1)['comments']->delete($dc['commentId']);
		$check('rules: a deleted comment hides its files', $throws(fn () => $as($s1)['files']->show($dc['files'][0]), NotFound::class)
			&& !isset($as($s1)['files']->forThread('item', $hide)[$dc['commentId']]));
		$as($s1)['comments']->restore($dc['commentId']);
		$check('rules: and they come back with it', isset($as($s1)['files']->forThread('item', $hide)[$dc['commentId']]));

		// Every file has its link rows and its thing's project.
		$fs = new FileStore($pdo, $tenant);
		$lp = $fs->linkProblems($fk->linkKinds());
		$check('rules: every file has exactly the link rows its kind says, in its thing\'s project', $lp === [], implode('; ', $lp));
		$check('rules: no work folder is left at the end', $workDirs() === 0);

		// ===================================================================
		// D  Sending
		// ===================================================================
		$toolEngine->forget();
		$heic = static fn (string $name): UploadSource => $src(C4Fixtures::ftyp('heic', ['mif1', 'heic'])
			. C4Fixtures::box('meta', pack('N', 0) . C4Fixtures::box('hdlr', pack('NN', 0, 0) . 'pict' . str_repeat("\0", 13)))
			. C4Fixtures::box('mdat', 'pixels'), $name);
		$png  = static fn (string $name, int $w, int $h): UploadSource => $src(C4Fixtures::picture('png', $w, $h), $name);
		$etagOf = static fn (\Bfm\Core\Files\FileSend $s): string => $s->etag;

		// Anna's photo (uploaded by Pat for her, in section 2): Pat is
		// responsible for Anna, so the child rule applies.
		$main = $as($ben)['files']->download($photo);
		$check('send: Ben gets Anna\'s photo: the redrawn copy, shown in the page', $main->inline && $main->type === 'image/jpeg' && $main->name === 'Page 5 photo.jpg'
			&& $main->projectId === $year && is_file($main->path) && $main->size === filesize($main->path) && preg_match('/\A"[0-9a-f]{40}"\z/', $main->etag) === 1);
		$why = $thrown(fn () => $as($ben)['files']->download($photo, null, true), Forbidden::class);
		$check('send: but not its original (a child\'s: not responsible for her)', str_contains($why, 'Only the person it belongs to and the people responsible for them'), $why);
		$orig = $as($anna)['files']->download($photo, null, true);
		$check('send: Anna gets her own original, as a download, not the redrawn bytes', !$orig->inline && $orig->type === 'image/jpeg' && $orig->etag !== $main->etag && $orig->path !== $main->path);
		$check('send: Pat (responsible for her) gets it', $etagOf($as($pat)['files']->download($photo, null, true)) === $orig->etag);
		$check('send: and Pat acting for Anna', $etagOf($as($pat, $anna)['files']->download($photo, null, true)) === $orig->etag);
		$check('send: Parent (a member, not responsible for her) does not', $throws(fn () => $as($par)['files']->download($photo, null, true), Forbidden::class));
		$links->add($par, $anna, null);
		$check('send: once Parent is made responsible for Anna, at once', $etagOf($as($par)['files']->download($photo, null, true)) === $orig->etag);
		$links->remove($par, $anna);
		$check('send: and refused again once that is undone', $throws(fn () => $as($par)['files']->download($photo, null, true), Forbidden::class));

		$benRow  = array_values(array_filter($as($ben)['files']->forThing('item', $lesson), static fn (array $f): bool => $f['id'] === $photo))[0] ?? [];
		$annaRow = array_values(array_filter($as($anna)['files']->forThing('item', $lesson), static fn (array $f): bool => $f['id'] === $photo))[0] ?? [];
		$check('send: the list says there is an original, and who may have it', ($benRow['hasOriginal'] ?? null) === true && ($benRow['mayOriginal'] ?? null) === false
			&& ($annaRow['mayOriginal'] ?? null) === true);

		// Parent's own photo: nobody is responsible for Parent, so members.
		$parPhoto = (int) $as($par)['files']->addToItem($lesson, [$jpg('Field trip.jpg')])[0]['fileId'];
		$check('send: Parent\'s original goes to any member (Ben)', !$as($ben)['files']->download($parPhoto, null, true)->inline);
		$check('send: and to Anna (a member, Restricted Limit)', $as($anna)['files']->download($parPhoto, null, true)->type === 'image/jpeg');

		// An open project: someone who looks without joining.
		$visitor = $mkUser('visitor@c4s.local', ['member'], 'full', 'Visitor');
		$open    = $tProjects->create(['name' => 'Open house', 'levels' => $lists], null, $par);
		$q("UPDATE projects SET visibility = 'open' WHERE id = :p", ['p' => $open]);
		$openIt  = $tItems->create($open, null, ['title' => 'Photos'])[0];
		$openPic = (int) $as($par)['files']->addToItem($openIt, [$jpg('Garden.jpg')])[0]['fileId'];
		$V       = $as($visitor);
		$check('send: the visitor sees the open project\'s picture', $V['files']->download($openPic)->inline);
		$why = $thrown(fn () => $as($visitor)['files']->download($openPic, null, true), Forbidden::class);
		$check('send: but not its original (not a member)', str_contains($why, 'Only members of this project'), $why);

		// HEIC: the stored file is itself the original (F5 B).
		$hOut = $as($anna)['files']->addToItem($lesson, [$heic('IMG_0042.HEIC')]);
		$check('send: Anna\'s phone photo is taken, with its notice', $hOut[0]['ok'] && $hOut[0]['notices'] !== [], json_encode($hOut));
		$hId  = (int) $hOut[0]['fileId'];
		$hRow = array_values(array_filter($as($ben)['files']->forThing('item', $lesson), static fn (array $f): bool => $f['id'] === $hId))[0] ?? [];
		$check('send: listed as an original Ben may not have', ($hRow['show'] ?? '') === 'original' && ($hRow['mayOriginal'] ?? null) === false);
		$check('send: Ben cannot download it, as it is or with ?original', $throws(fn () => $as($ben)['files']->download($hId), Forbidden::class)
			&& $throws(fn () => $as($ben)['files']->download($hId, null, true), Forbidden::class));
		$hs = $as($anna)['files']->download($hId);
		$check('send: Anna can, as a download, image/heic', !$hs->inline && $hs->type === 'image/heic' && $hs->name === 'IMG_0042.HEIC');
		$check('send: and with ?original the same file', $as($pat)['files']->download($hId, null, true)->etag === $hs->etag);
		$check('send: a HEIC has no thumbnail', $throws(fn () => $as($anna)['files']->thumb($hId), NotFound::class));

		// Thumbnails.
		$t = $as($ben)['files']->thumb($photo);
		$check('send: a large picture\'s thumbnail: its own small JPEG, inline', $t->inline && $t->type === 'image/jpeg' && $t->name === 'Page 5 photo (small).jpg'
			&& $t->size < $main->size && $t->etag !== $main->etag);
		$check('send: and its size is at most 400 px', ($dim = @getimagesize($t->path)) !== false && max($dim[0], $dim[1]) <= 400);
		$small = (int) $as($ben)['files']->addToItem($lesson, [$png('Icon.png', 300, 200)])[0]['fileId'];
		$st    = $as($anna)['files']->thumb($small);
		$check('send: a picture already small: the redrawn picture itself', $st->type === 'image/png' && $st->etag === $as($anna)['files']->download($small)->etag);
		$smallRow = array_values(array_filter($as($ben)['files']->forThing('item', $lesson), static fn (array $f): bool => $f['id'] === $small))[0] ?? [];
		$check('send: Ben\'s own redrawn picture: an original, his to have', ($smallRow['hasOriginal'] ?? null) === true && ($smallRow['mayOriginal'] ?? null) === true);
		$check('send: a worksheet has no thumbnail', $throws(fn () => $as($ben)['files']->thumb((int) $aOut[0]['fileId']), NotFound::class));

		// Ordinary files, versions, ?original on a file without one.
		$ws = $as($ben)['files']->download((int) $aOut[0]['fileId']);
		$check('send: a PDF is a download, application/pdf', !$ws->inline && $ws->type === 'application/pdf' && $ws->name === 'Worksheet 3.pdf');
		$check('send: ?v=1 is the current version here', $as($ben)['files']->download((int) $aOut[0]['fileId'], 1)->etag === $ws->etag);
		$check('send: a version that does not exist answers not found', $throws(fn () => $as($ben)['files']->download((int) $aOut[0]['fileId'], 2), NotFound::class));
		$check('send: ?original on a file without one answers not found', $throws(fn () => $as($anna)['files']->download((int) $aOut[0]['fileId'], null, true), NotFound::class));

		// Who may not see it at all.
		$check('send: someone outside the project: not found, for all three', $throws(fn () => $as($helen)['files']->download($photo), NotFound::class)
			&& $throws(fn () => $as($helen)['files']->download($photo, null, true), NotFound::class)
			&& $throws(fn () => $as($helen)['files']->thumb($photo), NotFound::class));
		$check('send: a file id that does not exist: not found', $throws(fn () => $as($ben)['files']->download(999999999), NotFound::class));
		$check('send: a client\'s view of another project\'s file: not found', $throws(fn () => $as($cl)['files']->download($bFree), NotFound::class));
		$check('send: a file on a binned item: not found', $throws(fn () => (static function () use ($tItems, $hide, $as, $s1, $hFile): void
			{
			$tItems->delete($hide);

			try
				{
				$as($s1)['files']->download($hFile);
				}
			finally
				{
				$tItems->restore($hide);
				}
			})(), NotFound::class));

		// A moved file reports where it is now.
		$check('send: a file moved with its item reports its project now', $as($s1)['files']->download($bFile)->projectId === $pA);

		// Being checked for viruses (Q9 B).
		$q("UPDATE file_versions SET scan_state = 'pending' WHERE file_id = :f", ['f' => $photo]);
		$why = $thrown(fn () => $as($anna)['files']->download($photo), \Bfm\Core\Http\Conflict::class);
		$check('send: a file being checked is not sent (409), in plain words', str_contains($why, 'still being checked'), $why);
		$check('send: nor its thumbnail or original', $throws(fn () => $as($anna)['files']->thumb($photo), \Bfm\Core\Http\Conflict::class)
			&& $throws(fn () => $as($anna)['files']->download($photo, null, true), \Bfm\Core\Http\Conflict::class));
		$check('send: the list marks it pending', (array_values(array_filter($as($ben)['files']->forThing('item', $lesson), static fn (array $f): bool => $f['id'] === $photo))[0]['pending'] ?? null) === true);
		$q("UPDATE file_versions SET scan_state = 'none' WHERE file_id = :f", ['f' => $photo]);

		// A stored file missing from disk is a fault, not a 404.
		$gone = $as($ben)['files']->download((int) $aOut[0]['fileId']);
		rename($gone->path, $gone->path . '.away');
		$why = $thrown(fn () => $as($ben)['files']->download((int) $aOut[0]['fileId']), \RuntimeException::class);
		rename($gone->path . '.away', $gone->path);
		$check('send: a stored file missing from disk is a fault (500, logged)', str_contains($why, 'missing from disk'), $why);
		}
	catch (\Throwable $e)
		{
		$check('service: unexpected ' . get_class($e), false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');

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

		$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
		$check('service: no throwaway accounts left', $left === 0);

		$rmTree($base);
		}
	})();
