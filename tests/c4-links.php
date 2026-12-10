<?php
declare(strict_types=1);

/**
 * C4 self-test, section J: no-login links (C4-BUILDPLAN.md section 7,
 * Q14 B, P-2 A; build step 10), against the real database in a throwaway
 * account removed at the end, with a storage folder of its own. Included
 * by bin/c4-selftest.php, which supplies $check(name, ok, detail) and
 * $basePath.
 *
 *   J  wiring and the code's shape; links switched off; who may make,
 *      list and withdraw: "Change any file" only (Danny 2026-10-09, B):
 *      Pat and Parent, not Anna on her own file, not Pat acting for
 *      Anna, not Ben, a Viewer or an outsider; the code shown once, only
 *      its hash kept, never logged; opening without a login: the version
 *      the link was made
 *      for (P-2 A), the redrawn copy of a photo, counted and logged with
 *      the address, a later part not counted; everything that stops a
 *      link: withdrawn, expired, the file, its item, its comment, the
 *      comment's item or discussion, its folder or its project in the
 *      bin, archived (a project above it too), its maker removed, given
 *      a role without "Change any file", or deactivated, links switched
 *      off; a photo kept as sent is never shared, even by a row made by
 *      hand; a file being virus-checked is
 *      409; wrong codes per address with the login lockout's numbers,
 *      codes of expired or withdrawn links not counted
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
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Discussions\DiscussionStore;
use Bfm\Core\Error\Logger;
use Bfm\Core\Files\FileKinds;
use Bfm\Core\Files\FileKindStore;
use Bfm\Core\Files\FileLinkAttempts;
use Bfm\Core\Files\FileLinkService;
use Bfm\Core\Files\FileLinkStore;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Files\FileSaver;
use Bfm\Core\Files\FileSend;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\FileStore;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Files\FileVersionStore;
use Bfm\Core\Files\FolderStore;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\Conflict;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Route;
use Bfm\Core\Http\TooManyRequests;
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

	$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-links-' . bin2hex(random_bytes(6));
	$pkg  = $base . DIRECTORY_SEPARATOR . 'pkg';
	mkdir($pkg . DIRECTORY_SEPARATOR . 'public', 0770, true);
	mkdir($pkg . DIRECTORY_SEPARATOR . 'storage', 0770, true);
	$storeRoot = $pkg . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'files';
	$appUrl    = 'https://pm.example.test/school';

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

	/** The exception $fn throws, when it is a $class; else null. */
	$caught = static function (callable $fn, string $class): ?\Throwable
		{
		try
			{
			$fn();
			}
		catch (\Throwable $e)
			{
			return $e instanceof $class ? $e : null;
			}

		return null;
		};
	$throws = static fn (callable $fn, string $class): bool => $caught($fn, $class) !== null;
	$thrown = static fn (callable $fn, string $class): string => (string) $caught($fn, $class)?->getMessage();

	$accountIds = [];

	try
		{
		// ===================================================================
		// Setup
		// ===================================================================
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c4-links', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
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

		/**
		 * One guard's comments, discussions, files and links. Settings is
		 * made fresh each time, so a setting changed by the test counts at
		 * once (as on the next page load).
		 */
		$mkServices = static function (Permissions $g, ActivityLog $log, PermissionEngine $e, ItemService $it) use ($pdo, $tenant, $logger, $storage, $config, $appUrl): array
			{
			$fresh  = new Settings(new SettingsStore($pdo, $tenant), $logger);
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
				$fresh, $log, new Transaction($pdo),
			);
			$d = new DiscussionService(
				$g, $dstore, $c, new CommentStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $e,
				new CommentPurger($pdo), $fresh, $log, new Transaction($pdo),
			);
			$holder->d = $d;

			$fkinds = FileKinds::core(
				static fn (int $id): FileThing => $it->fileThing($id),
				static fn (int $id): FileThing => $c->fileThing($id),
				);
			$saver = new FileSaver(
				$storage, $config, $fresh, new FileKindStore($pdo, $tenant), new StoredFileStore($pdo, $tenant),
				new FileStore($pdo, $tenant), new FileVersionStore($pdo, $tenant), new Transaction($pdo),
			);
			$f = new FileService(
				$g, $fkinds, new FileStore($pdo, $tenant), new FileVersionStore($pdo, $tenant), new StoredFileStore($pdo, $tenant),
				new FolderStore($pdo, $tenant), $saver, $c, $ckinds, new UserAccessStore($pdo, $tenant), $e, $log,
				new UserLinkStore($pdo, $tenant), $storage, $fresh,
			);
			$l = new FileLinkService(
				$g, $f, new FileLinkStore($pdo, $tenant), new FileLinkAttempts($pdo, $tenant, AuthConfig::fromConfig([])),
				new FileStore($pdo, $tenant), new FileVersionStore($pdo, $tenant), new StoredFileStore($pdo, $tenant),
				new FolderStore($pdo, $tenant), $fkinds, $ckinds, new UserAccessStore($pdo, $tenant), $e, $fresh, $log,
				new Transaction($pdo), $storage, $appUrl,
			);

			return [$c, $d, $f, $l];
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
		$ulinks   = new UserLinkStore($pdo, $tenant);

		/** A logged-in person (acting for $for when given). */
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
			[$comments, $discussions, $files, $links] = $mkServices($perm, $log, $eng, $items);

			return ['comments' => $comments, 'discussions' => $discussions, 'files' => $files, 'links' => $links];
			};

		/** Nobody logged in: the /f/{code} page's view. */
		$pub = static function () use ($pdo, $tenant, $mkEngine, $mkItems, $mkServices): FileLinkService
			{
			$ctx = new SessionContext();
			$ctx->bindGuest();
			$eng  = $mkEngine();
			$perm = new Permissions($eng, $ctx);
			$log  = new ActivityLog($pdo, $tenant, $ctx);

			return $mkServices($perm, $log, $eng, $mkItems($perm, $log, $eng, $ctx))[3];
			};

		$open   = static fn (string $code, string $ip = '192.0.2.10', bool $count = true): FileSend => $pub()->open($code, $ip, $count);
		$gone   = static fn (string $code, string $ip = '192.0.2.10'): bool => $throws(fn () => $open($code, $ip), NotFound::class);
		$codeOf = static fn (array $made): string => substr((string) $made['url'], strlen($appUrl . '/f/'));
		$uses   = static fn (int $linkId): int => (int) $one('SELECT use_count FROM file_links WHERE id = :i', ['i' => $linkId]);
		$linkRow = static fn (array $page, int $id): array => array_values(array_filter($page['links'], static fn (array $l): bool => $l['id'] === $id))[0] ?? [];

		$setLinks = static function (bool $on) use ($pdo, $tenant): void
			{
			(new SettingsStore($pdo, $tenant))->set('files.links_on', $on ? '1' : '0', null);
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

		$src = static function (string $bytes, string $name) use ($base): UploadSource
			{
			$p = $base . DIRECTORY_SEPARATOR . 'src-' . bin2hex(random_bytes(5));
			file_put_contents($p, $bytes);

			return UploadSource::local($p, $name);
			};
		$txt  = static fn (string $name): UploadSource => $src("Some notes\n", $name);
		$pdf  = static fn (string $name, string $extra = ''): UploadSource => $src("%PDF-1.4\n%" . $extra . "\n%%EOF\n", $name);
		$jpg  = static fn (string $name): UploadSource => $src(C4Fixtures::picture('jpeg', 1000, 500), $name);
		$heic = static fn (string $name): UploadSource => $src(C4Fixtures::ftyp('heic', ['mif1', 'heic'])
			. C4Fixtures::box('meta', pack('N', 0) . C4Fixtures::box('hdlr', pack('NN', 0, 0) . 'pict' . str_repeat("\0", 13)))
			. C4Fixtures::box('mdat', 'pixels'), $name);

		$lists  = [['name' => 'List', 'plural' => 'Lists'], ['name' => 'Task', 'plural' => 'Tasks']];
		$course = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons'], ['name' => 'Assignment', 'plural' => 'Assignments']];

		// ===================================================================
		// J  Wiring and the code
		// ===================================================================
		$check('J FileLinkService is registered', $container->get(FileLinkService::class) instanceof FileLinkService);
		$check('J pages get it as Deps::fileLinks()', method_exists(Deps::class, 'fileLinks')
			&& (new \ReflectionMethod(Deps::class, 'fileLinks'))->getReturnType()?->getName() === FileLinkService::class);

		$codes = [];

		for ($n = 0; $n < 200; $n++)
			{
			$codes[] = FileLinkService::newCode();
			}

		$check('J codes: 32 letters and digits each', count(array_filter($codes, static fn (string $c): bool => preg_match(FileLinkService::CODE_PATTERN, $c) === 1)) === 200);
		$check('J codes: no two alike in 200', count(array_unique($codes)) === 200);
		$joined = implode('', $codes);
		$check('J codes: capitals, small letters and digits all used', preg_match('/[A-Z]/', $joined) === 1 && preg_match('/[a-z]/', $joined) === 1 && preg_match('/[0-9]/', $joined) === 1);

		$route = new Route('GET', '/f/{code:linkcode}', 'x', 'x');
		$check('J the address takes a code', $route->match('/f/' . $codes[0]) === ['code' => $codes[0]]);
		$check('J and nothing else', $route->match('/f/' . substr($codes[0], 1)) === null && $route->match('/f/' . $codes[0] . 'x') === null
			&& $route->match('/f/' . str_repeat('a', 31) . '-') === null && $route->match('/f/' . str_repeat('a', 31) . '_') === null);

		// ===================================================================
		// The homeschool: Parent's year, Pat responsible for Anna
		// ===================================================================
		$toolEngine->forget();
		$par  = $mkUser('par@c4l.local', ['admin'], 'full', 'Parent');
		$pat  = $mkUser('pat@c4l.local', ['admin'], 'full', 'Pat');
		$anna = $mkUser('anna@c4l.local', ['basic'], 'restricted', 'Anna');
		$ben  = $mkUser('ben@c4l.local', ['basic'], 'restricted', 'Ben');
		$vw   = $mkUser('vw@c4l.local', ['basic'], 'full', 'Viewer');
		$out  = $mkUser('out@c4l.local', ['member'], 'full', 'Outsider');
		$ulinks->add($pat, $anna, null);

		$year = $tProjects->create(['name' => 'Year', 'levels' => $course], null, $par);
		$tMembers->add($year, $pat, $role('lead'));
		$tMembers->add($year, $anna, $role('contributor'));
		$tMembers->add($year, $ben, $role('contributor'));
		$tMembers->add($year, $vw, $role('viewer'));
		$unit   = $tItems->create($year, null, ['title' => 'Unit 1'])[0];
		$lesson = $tItems->create($year, $unit, ['title' => 'Lesson 3'])[0];

		$ws = (int) $as($anna)['files']->addToItem($lesson, [$pdf('Worksheet 3.pdf')])[0]['fileId'];

		// ------------------------------------------------------------- off
		$check('J off: Anna may change her worksheet, but no Share link', $as($anna)['files']->show($ws)['can']['change'] === true
			&& $as($anna)['files']->show($ws)['can']['link'] === false);
		$check('J off: the links page answers not found', $throws(fn () => $as($anna)['links']->forFile($ws), NotFound::class));
		$check('J off: no link can be made', $throws(fn () => $as($anna)['links']->make($ws, 7), NotFound::class));

		$setLinks(true);

		// ------------------------------------------------------------- who
		// "Change any file" only (Danny 2026-10-09, B).
		$check('J on: Anna may change her own worksheet, but is not offered Share link', $as($anna)['files']->show($ws)['can']['change'] === true
			&& $as($anna)['files']->show($ws)['can']['link'] === false);
		$why = $thrown(fn () => $as($anna)['links']->make($ws, 7), Forbidden::class);
		$check('J Anna is refused making one (403), told who can', str_contains($why, 'Change any file'), $why);
		$check('J and the links page (403)', $throws(fn () => $as($anna)['links']->forFile($ws), Forbidden::class));
		$check('J Pat acting for Anna is refused too: her rights apply', $as($pat, $anna)['files']->show($ws)['can']['link'] === false
			&& $throws(fn () => $as($pat, $anna)['links']->make($ws, 7), Forbidden::class));
		$check('J Ben (Contributor) is not offered it', $as($ben)['files']->show($ws)['can']['link'] === false
			&& $throws(fn () => $as($ben)['links']->make($ws, 7), Forbidden::class));
		$check('J a Viewer is refused (403)', $throws(fn () => $as($vw)['links']->make($ws, 7), Forbidden::class));
		$check('J someone outside the project: not found', $throws(fn () => $as($out)['links']->forFile($ws), NotFound::class)
			&& $throws(fn () => $as($out)['links']->make($ws, 7), NotFound::class));
		$check('J Pat (Lead: Change any file) is offered it on Anna\'s worksheet', $as($pat)['files']->show($ws)['can']['link'] === true);
		$check('J and Parent', $as($par)['files']->show($ws)['can']['link'] === true);
		$page = $as($pat)['links']->forFile($ws);
		$check('J Pat\'s links page: none yet, 7 days at most, shareable', $page['links'] === [] && $page['maxDays'] === 7 && $page['shareable'] === true
			&& $page['file']['id'] === $ws);

		// ------------------------------------------------------------ make
		$before = $lastLog();
		$m1     = $as($pat)['links']->make($ws, 3);
		$code1  = $codeOf($m1);
		$check('J make: an address on app.url with a 32-character code', str_starts_with($m1['url'], $appUrl . '/f/')
			&& preg_match(FileLinkService::CODE_PATTERN, $code1) === 1, $m1['url']);
		$row = $q('SELECT * FROM file_links WHERE id = :i', ['i' => $m1['id']])->fetch(\PDO::FETCH_ASSOC);
		$check('J only the code\'s SHA-256 is kept', is_array($row) && $row['code_hash'] === hash('sha256', $code1, true)
			&& !in_array($code1, array_map('strval', $row), true));
		$check('J Pat\'s, for version 1, for 3 days', (int) $row['created_by_id'] === $pat && $m1['version'] === 1
			&& (int) $one('SELECT TIMESTAMPDIFF(HOUR, created_at, expires_at) FROM file_links WHERE id = :i', ['i' => $m1['id']]) === 72);
		$rows = $logRows($before);
		$check('J one log row, file.link_made, without the code', count($rows) === 1 && $rows[0]['action'] === 'file.link_made'
			&& $rows[0]['actor'] === $pat && $rows[0]['details']['link'] === $m1['id'] && !str_contains((string) json_encode($rows), $code1));

		$e = $caught(fn () => $as($pat)['links']->make($ws, 0), FileRefused::class);
		$check('J 0 days refused, beside the field', $e instanceof FileRefused && isset($e->fields['days']));
		$check('J 8 days refused: 7 at most', str_contains($thrown(fn () => $as($pat)['links']->make($ws, 8), FileRefused::class), '1 to 7'));

		$mP = $as($pat)['links']->make($ws, 7);

		// ------------------------------------------------------------ open
		$member = $as($ben)['files']->download($ws);
		$before = $lastLog();
		$s      = $open($code1, '192.0.2.10');
		$check('J open without a login: the worksheet, as members get it', $s->etag === $member->etag && $s->name === 'Worksheet 3.pdf'
			&& $s->type === 'application/pdf' && !$s->inline && is_file($s->path) && $s->size === filesize($s->path));
		$check('J counted once, the time noted', $uses($m1['id']) === 1
			&& $one('SELECT last_used_at FROM file_links WHERE id = :i', ['i' => $m1['id']]) !== null);
		$rows = $logRows($before);
		$check('J logged as "no-login link", with the address', count($rows) === 1 && $rows[0]['action'] === 'file.link_used'
			&& $rows[0]['label'] === FileLinkService::LOG_LABEL && $rows[0]['actor'] === null && $rows[0]['targetId'] === $ws
			&& ($rows[0]['details']['ip'] ?? '') === '192.0.2.10' && ($rows[0]['details']['link'] ?? 0) === $m1['id'], json_encode($rows));
		$before = $lastLog();
		$open($code1, '192.0.2.10', false);
		$check('J a request for a later part: sent, not counted, not logged', $uses($m1['id']) === 1 && $logged($before) === []);
		$l1 = $linkRow($as($par)['links']->forFile($ws), $m1['id']);
		$check('J the page lists it (to Parent too): live, opened once, Pat\'s, version 1', ($l1['state'] ?? '') === 'live' && ($l1['useCount'] ?? 0) === 1
			&& ($l1['createdByName'] ?? '') === 'Pat' && ($l1['version'] ?? 0) === 1);

		// A second version, made by hand (step 12 builds uploading one).
		$fixed    = (int) $as($anna)['files']->addToItem($lesson, [$pdf('Corrected.pdf', 'corrected')])[0]['fileId'];
		$fixedSid = (int) $one('SELECT stored_file_id FROM file_versions WHERE file_id = :f', ['f' => $fixed]);
		$vs       = new FileVersionStore($pdo, $tenant);
		$pdo->beginTransaction();
		$v2 = $vs->add([
			'fileId' => $ws, 'number' => $vs->nextNumber($ws), 'storedFileId' => $fixedSid, 'originalStoredFileId' => null,
			'thumbStoredFileId' => null, 'uploadedName' => 'Worksheet 3 corrected.pdf', 'ending' => 'pdf', 'contentType' => 'application/pdf',
			'width' => null, 'height' => null, 'locationFound' => false, 'scanState' => 'none', 'uploadedBy' => $anna, 'writtenBy' => null,
			]);
		(new FileStore($pdo, $tenant))->setCurrentVersion($ws, $v2);
		$pdo->commit();

		$old = $open($code1);
		$check('J a newer version: the link still gives the one it was made for (P-2 A)', $old->etag === $member->etag && $old->name === 'Worksheet 3.pdf');
		$m2    = $as($pat)['links']->make($ws, 7);
		$code2 = $codeOf($m2);
		$new   = $open($code2);
		$check('J a new link gives the new version', $m2['version'] === 2 && $new->etag === $as($ben)['files']->download($ws)->etag && $new->etag !== $member->etag);

		// A photo: the redrawn copy, never the original.
		$photo   = (int) $as($pat, $anna)['files']->addToItem($lesson, [$jpg('Page 5 photo.jpg')])[0]['fileId'];
		$picCode = $codeOf($as($pat)['links']->make($photo, 7));
		$ps      = $open($picCode);
		$check('J a photo: the redrawn copy, shown in the page', $ps->inline && $ps->type === 'image/jpeg' && $ps->etag === $as($ben)['files']->download($photo)->etag);
		$check('J never its original', $ps->etag !== $as($anna)['files']->download($photo, null, true)->etag);

		// A photo kept as sent.
		$hId = (int) $as($anna)['files']->addToItem($lesson, [$heic('IMG_0042.HEIC')])[0]['fileId'];
		$check('J a phone photo kept as sent: no Share link, even for Pat', $as($pat)['files']->show($hId)['can']['link'] === false);
		$check('J its page says it cannot be shared', $as($pat)['links']->forFile($hId)['shareable'] === false);
		$why = $thrown(fn () => $as($pat)['links']->make($hId, 7), FileRefused::class);
		$check('J making one is refused in plain words', str_contains($why, 'cannot be shared by link'), $why);
		$forged = FileLinkService::newCode();
		(new FileLinkStore($pdo, $tenant))->create($hId, (int) $one('SELECT current_version_id FROM files WHERE id = :f', ['f' => $hId]), hash('sha256', $forged, true), $pat, 7);
		$check('J a link row to it made by hand opens nothing', $gone($forged));
		// E2 6d finding 25: a TIFF carrying a place is kept like a phone photo: no link.
		$tId = (int) $as($anna)['files']->addToItem($lesson, [$src(C4Fixtures::tiff(true), 'map-scan.tif')])[0]['fileId'];
		$check('J a TIFF carrying a place: no Share link, refused in plain words (finding 25)', $as($pat)['files']->show($tId)['can']['link'] === false
			&& str_contains($thrown(fn () => $as($pat)['links']->make($tId, 7), FileRefused::class), 'cannot be shared by link'));
		$uId = (int) $as($anna)['files']->addToItem($lesson, [$src(C4Fixtures::tiff(false), 'plain-scan.tif')])[0]['fileId'];
		$check('J ...one without a place may be shared', $as($pat)['files']->show($uId)['can']['link'] === true);

		// ===================================================================
		// What stops a link
		// ===================================================================
		$tItems->delete($lesson);
		$check('J the item in the bin: the link stops', $gone($code1));
		$tItems->restore($lesson);
		$check('J restored: it works again', !$gone($code1));

		$cf    = $as($anna)['files']->addComment('item', $lesson, 'Page 6.', [$pdf('Page 6.pdf', 'six')]);
		$cCode = $codeOf($as($pat)['links']->make($cf['files'][0], 7));
		$check('J a comment\'s file opens', !$gone($cCode));
		$as($anna)['comments']->delete($cf['commentId']);
		$check('J the comment deleted: stops', $gone($cCode));
		$as($anna)['comments']->restore($cf['commentId']);
		$check('J the comment restored: works', !$gone($cCode));
		$tItems->delete($unit);
		$check('J the item above in the bin: the comment\'s file and the item\'s both stop', $gone($cCode) && $gone($code1));
		$tItems->restore($unit);
		$check('J restored: both work', !$gone($cCode) && !$gone($code1));

		$disc  = $as($par)['discussions']->start($year, 'Field trip', 'Where shall we go?');
		$dc    = $as($par)['files']->addComment('discussion', $disc, 'The form.', [$pdf('Form.pdf', 'form')]);
		$dCode = $codeOf($as($par)['links']->make($dc['files'][0], 7));
		$check('J a file on a discussion reply opens', !$gone($dCode));
		$q('UPDATE discussions SET deleted_at = NOW() WHERE id = :d', ['d' => $disc]);
		$check('J the discussion in the bin: stops', $gone($dCode));
		$q('UPDATE discussions SET deleted_at = NULL WHERE id = :d', ['d' => $disc]);
		$check('J the discussion restored: works', !$gone($dCode));

		$fo    = new FolderStore($pdo, $tenant);
		$week  = $fo->create($year, null, 'Week 1', $par);
		$mon   = $fo->create($year, $week, 'Monday', $par);
		$free  = (int) $as($par)['files']->addToProject($year, $mon, [$txt('Plan.txt')])[0]['fileId'];
		$fCode = $codeOf($as($par)['links']->make($free, 7));
		$check('J a free-standing file in a folder opens', !$gone($fCode));
		$fo->bin($week, $par);
		$check('J the folder above it in the bin: stops', $gone($fCode));
		$fo->restore($week);
		$check('J the folder restored: works', !$gone($fCode));
		(new FileStore($pdo, $tenant))->bin($free, $par);
		$check('J the file itself in the bin: stops', $gone($fCode));
		(new FileStore($pdo, $tenant))->restore($free);
		$check('J the file restored: works', !$gone($fCode));

		$q('UPDATE projects SET archived_at = NOW() WHERE id = :p', ['p' => $year]);
		$check('J the project archived: every link stops', $gone($code1) && $gone($fCode) && $gone($dCode));
		$why = $thrown(fn () => $as($pat)['links']->forFile($ws), FileRefused::class);
		$check('J archived: the links page says why', str_contains($why, 'archived'), $why);
		$check('J archived: no Share link, no new link', $as($par)['files']->show($ws)['can']['link'] === false
			&& str_contains($thrown(fn () => $as($par)['links']->make($ws, 7), FileRefused::class), 'archived'));
		$q('UPDATE projects SET archived_at = NULL WHERE id = :p', ['p' => $year]);
		$check('J unarchived: they work again', !$gone($code1) && !$gone($fCode));

		$q('UPDATE projects SET deleted_at = NOW() WHERE id = :p', ['p' => $year]);
		$check('J the project in the bin: stops', $gone($code1));
		$q('UPDATE projects SET deleted_at = NULL WHERE id = :p', ['p' => $year]);
		$check('J the project restored: works', !$gone($code1));

		$term     = $tProjects->create(['name' => 'Term 1', 'levels' => $lists], $year);
		$termItem = $tItems->create($term, null, ['title' => 'Reading'])[0];
		$tCode    = $codeOf($as($par)['links']->make((int) $as($par)['files']->addToItem($termItem, [$txt('Books.txt')])[0]['fileId'], 7));
		$check('J a file in a project inside Year opens', !$gone($tCode));
		$q('UPDATE projects SET archived_at = NOW() WHERE id = :p', ['p' => $year]);
		$check('J Year archived: the link inside it stops too', $gone($tCode));
		$q('UPDATE projects SET archived_at = NULL WHERE id = :p', ['p' => $year]);
		$check('J and works again after', !$gone($tCode));

		$pu = ['a' => $accountId, 'p' => $year, 'u' => $pat];
		$q("UPDATE project_users SET state = 'removed' WHERE account_id = :a AND project_id = :p AND user_id = :u", $pu);
		$check('J Pat removed from the project: his links stop', $gone($code1) && $gone($picCode));
		$check('J Parent\'s do not', !$gone($fCode));
		$q("UPDATE project_users SET state = 'member' WHERE account_id = :a AND project_id = :p AND user_id = :u", $pu);
		$check('J Pat back: his work again', !$gone($code1));
		$q('UPDATE project_users SET role_id = :r WHERE account_id = :a AND project_id = :p AND user_id = :u', $pu + ['r' => $role('contributor')]);
		$check('J Pat made a Contributor (no Change any file): his links stop', $gone($code1));
		$q('UPDATE project_users SET role_id = :r WHERE account_id = :a AND project_id = :p AND user_id = :u', $pu + ['r' => $role('lead')]);
		$check('J Pat Lead again: they work', !$gone($code1));
		$q('UPDATE users SET is_active = 0 WHERE id = :u', ['u' => $pat]);
		$check('J Pat deactivated: his links stop', $gone($code1));
		$q('UPDATE users SET is_active = 1 WHERE id = :u', ['u' => $pat]);
		$check('J Pat active again: they work', !$gone($code1));

		$q("UPDATE file_versions SET scan_state = 'pending' WHERE file_id = :f", ['f' => $photo]);
		$why = $thrown(fn () => $open($picCode), Conflict::class);
		$check('J a file being virus-checked: 409, in plain words', str_contains($why, 'still being checked'), $why);
		$q("UPDATE file_versions SET scan_state = 'none' WHERE file_id = :f", ['f' => $photo]);

		$setLinks(false);
		$check('J links switched off: every link stops at once', $gone($picCode) && $gone($fCode));
		$check('J and no Share link is offered', $as($par)['files']->show($free)['can']['link'] === false);
		$setLinks(true);
		$check('J switched on again: they work', !$gone($picCode));

		// Withdrawing.
		$before = $lastLog();
		$as($pat)['links']->withdraw($ws, $m1['id']);
		$check('J withdrawn: stops at once', $gone($code1));
		$check('J one log row, file.link_withdrawn', $logged($before) === ['file.link_withdrawn']);
		$check('J withdrawing it again is refused in plain words', str_contains($thrown(fn () => $as($pat)['links']->withdraw($ws, $m1['id']), FileRefused::class), 'already withdrawn'));
		$l1 = $linkRow($as($pat)['links']->forFile($ws), $m1['id']);
		$check('J the page shows it withdrawn, by Pat', ($l1['state'] ?? '') === 'withdrawn' && ($l1['withdrawnByName'] ?? '') === 'Pat');
		$check('J a link of another file: not found', $throws(fn () => $as($pat)['links']->withdraw($photo, $m2['id']), NotFound::class));
		$check('J Ben and Anna may not withdraw (403)', $throws(fn () => $as($ben)['links']->withdraw($ws, $m2['id']), Forbidden::class)
			&& $throws(fn () => $as($anna)['links']->withdraw($ws, $m2['id']), Forbidden::class));
		$check('J Parent may withdraw a link Pat made', (static function () use ($as, $par, $ws, $mP, $gone, $codeOf): bool
			{
			$as($par)['links']->withdraw($ws, $mP['id']);
			return $gone($codeOf($mP));
			})());

		// Expiring.
		$q('UPDATE file_links SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = :i', ['i' => $m2['id']]);
		$check('J expired: stops', $gone($code2));
		$check('J the page shows it expired', ($linkRow($as($pat)['links']->forFile($ws), $m2['id'])['state'] ?? '') === 'expired');
		$check('J withdrawing an expired link is refused', str_contains($thrown(fn () => $as($pat)['links']->withdraw($ws, $m2['id']), FileRefused::class), 'expired'));

		// ===================================================================
		// Wrong codes, per address
		// ===================================================================
		$ipA     = '198.51.100.7';
		$ipB     = '198.51.100.8';
		$ipC     = '2001:db8::c';
		$tries   = static fn (string $ip): int => (int) $one('SELECT COUNT(*) FROM file_link_attempts WHERE account_id = :a AND ip_address = :ip', ['a' => $accountId, 'ip' => $ip]);
		$allGone = true;

		for ($n = 0; $n < 5; $n++)
			{
			$allGone = $allGone && $gone(FileLinkService::newCode(), $ipA);
			}

		$check('J five wrong codes: each not found, each counted', $allGone && $tries($ipA) === 5);
		$e = $caught(fn () => $open($picCode, $ipA), TooManyRequests::class);
		$check('J the sixth try from that address waits (429), even with a working code', $e instanceof TooManyRequests
			&& (int) ($e->headers()['Retry-After'] ?? 0) > 0 && str_contains($e->publicMessage(), 'minute'), $e?->getMessage() ?? '');
		$caught(fn () => $open(FileLinkService::newCode(), $ipA), TooManyRequests::class);
		$check('J while it waits, nothing more is counted', $tries($ipA) === 5);
		$check('J another address is not held up', $open($picCode, $ipB) instanceof FileSend);

		for ($n = 0; $n < 8; $n++)
			{
			$gone($code1, $ipC);
			$gone($code2, $ipC);
			}

		$check('J codes of withdrawn and expired links are not counted', $tries($ipC) === 0 && $open($picCode, $ipC) instanceof FileSend);
		$check('J the wrong page was 404 every time, the same words', $thrown(fn () => $open($code1, $ipC), NotFound::class) === $thrown(fn () => $open(FileLinkService::newCode(), $ipB), NotFound::class));
		$q('DELETE FROM file_link_attempts WHERE account_id = :a AND ip_address = :ip', ['a' => $accountId, 'ip' => $ipA]);
		$check('J once its wrong codes are older than the window, the address may try again', $open($picCode, $ipA) instanceof FileSend);
		}
	catch (\Throwable $e)
		{
		$check('links: unexpected ' . get_class($e), false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');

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
		$check('links: no throwaway accounts left', $left === 0);

		$rmTree($base);
		}
	})();
