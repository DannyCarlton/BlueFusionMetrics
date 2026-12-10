<?php
declare(strict_types=1);

/**
 * C4 self-test, section TL: the command-line tools (build step 16), run as
 * their own processes against a throwaway account (--account=<its slug>),
 * removed at the end with everything it put on disk. Included by
 * bin/c4-selftest.php, which supplies $check(name, ok, detail) and
 * $basePath.
 *
 *   TL  file-bin.php: usage refused (2), the list, restoring a folder,
 *       a wrong name refused (1), removing for good, nothing left, an
 *       unknown id (1); item-bin.php and discussion-bin.php still list
 *       (they now ask FileService too); file-check.php: everything
 *       agrees (a row no version uses is not a problem), a disk file with
 *       no row, a changed file (and --quick, which compares sizes only),
 *       a row whose file is missing
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Files\StoredFileStore;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $basePath): void
	{
	$container = new \Bfm\Core\Container();
	((require $basePath . '/core/services.php')(bfm_config()))($container);
	$pdo = $container->get(\PDO::class);

	$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-tools-' . bin2hex(random_bytes(5));
	mkdir($work, 0770, true);

	$accountId = 0;
	$slug      = 'selftest-' . bin2hex(random_bytes(4));
	$storeTop  = null;

	/**
	 * Runs a bin tool as its own process. Output goes through files, not
	 * pipes (on Windows a full pipe can stall the child).
	 *
	 * @param list<string> $args
	 * @return array{code:int, out:string, err:string}
	 */
	$run = static function (string $tool, array $args) use ($basePath, $work, &$slug): array
		{
		$out  = $work . DIRECTORY_SEPARATOR . 'out.txt';
		$err  = $work . DIRECTORY_SEPARATOR . 'err.txt';
		@unlink($out);
		@unlink($err);
		$cmd  = array_merge([PHP_BINARY, $basePath . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $tool], $args, ['--account=' . $slug]);
		$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes);

		if (!is_resource($proc))
			{
			return ['code' => -1, 'out' => '', 'err' => 'proc_open failed'];
			}

		fclose($pipes[0]);
		$code = proc_close($proc);

		return ['code' => $code, 'out' => (string) @file_get_contents($out), 'err' => (string) @file_get_contents($err)];
		};

	if (!function_exists('proc_open'))
		{
		$check('TL proc_open for running the tools', false, 'not available in this PHP');
		return;
		}

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')->execute(['n' => 'c4-tools', 's' => $slug]);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
			->execute(['a' => $accountId, 'l' => 'tllead', 'd' => 'Tl Lead', 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
		$lead = (int) $pdo->lastInsertId();

		$tool = ToolContext::open($basePath, 'c4-selftest', $slug);
		$tool->roles()->giveSiteRole($lead, $keys['admin']);

		$projectId = (int) $tool->projects()->create(['name' => 'Tools ' . $slug, 'levels' => [['name' => 'List', 'plural' => 'Lists'], ['name' => 'Task', 'plural' => 'Tasks']]], null, $lead);
		$tool->engine()->forget();

		// A folder needs a person as its author, which a tool is not: made
		// and binned straight in the store, as the lead's.
		$box = (new \Bfm\Core\Files\FolderStore($pdo, $tool->tenant))->create($projectId, null, 'Old box', $lead);
		$bin = static function () use ($pdo, $accountId, $box, $lead): void
			{
			$pdo->prepare('UPDATE folders SET deleted_at = NOW(), deleted_by_id = :u WHERE account_id = :a AND id = :id')
				->execute(['u' => $lead, 'a' => $accountId, 'id' => $box]);
			};
		$bin();

		// ------------------------------------------------------ file-bin

		foreach ([[['--restore=abc']], [['--purge=5']], [['--list', '--folder']], [['--bogus']], [[]]] as [$args])
			{
			$r = $run('file-bin.php', $args);
			$check('TL file-bin ' . implode(' ', $args) . ': usage, exit 2', $r['code'] === 2 && str_contains($r['err'], 'Usage'), json_encode($r));
			}

		$r = $run('file-bin.php', ['--list']);
		$check('TL file-bin --list: the binned folder', $r['code'] === 0 && str_contains($r['out'], "folder #{$box}  Old box"), json_encode($r));

		$r = $run('file-bin.php', ['--restore=' . $box, '--folder']);
		$deleted = $pdo->prepare('SELECT deleted_at FROM folders WHERE account_id = :a AND id = :id');
		$deleted->execute(['a' => $accountId, 'id' => $box]);
		$check('TL file-bin --restore --folder: out of the bin', $r['code'] === 0 && str_contains($r['out'], 'out of the bin') && $deleted->fetchColumn() === null, json_encode($r));

		$bin();
		$r = $run('file-bin.php', ['--purge=' . $box, '--folder', '--name=Old crate']);
		$check('TL file-bin --purge with the wrong name: refused, exit 1, still there', $r['code'] === 1 && (int) $pdo->query("SELECT COUNT(*) FROM folders WHERE id = {$box}")->fetchColumn() === 1, json_encode($r));

		$r = $run('file-bin.php', ['--purge=' . $box, '--folder', '--name=Old box']);
		$check('TL file-bin --purge: removed for good', $r['code'] === 0 && str_contains($r['out'], 'Removed for good') && (int) $pdo->query("SELECT COUNT(*) FROM folders WHERE id = {$box}")->fetchColumn() === 0, json_encode($r));
		$logged = $pdo->prepare("SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND actor_label = 'bin/file-bin.php'");
		$logged->execute(['a' => $accountId]);
		$check('TL file-bin: its changes logged under its name', (int) $logged->fetchColumn() >= 2);

		$r = $run('file-bin.php', ['--list']);
		$check('TL file-bin --list: empty now', $r['code'] === 0 && str_contains($r['out'], 'The Files bin is empty.'), json_encode($r));

		$r = $run('file-bin.php', ['--restore=999999999']);
		$check('TL file-bin --restore of no such file: exit 1', $r['code'] === 1 && str_contains($r['err'], 'No such file'), json_encode($r));

		$r = $run('item-bin.php', ['--list']);
		$check('TL item-bin --list still works', $r['code'] === 0 && str_contains($r['out'], 'empty'), json_encode($r));
		$r = $run('discussion-bin.php', ['--list']);
		$check('TL discussion-bin --list still works', $r['code'] === 0 && str_contains($r['out'], 'empty'), json_encode($r));

		// ---------------------------------------------------- file-check

		$storage  = $tool->fileStorage();
		$storeTop = $storage->root() . DIRECTORY_SEPARATOR . $accountId;
		$stored   = new StoredFileStore($pdo, $tool->tenant);

		$r = $run('file-check.php', []);
		$check('TL file-check on nothing: agrees, exit 0', $r['code'] === 0 && str_contains($r['out'], 'Everything agrees.'), json_encode($r));

		$src = $work . DIRECTORY_SEPARATOR . 'a.txt';
		file_put_contents($src, "Some notes\n");
		$dir  = $storage->newWorkDir();
		copy($src, $dir . DIRECTORY_SEPARATOR . 'a.txt');
		$kept = $storage->store($dir . DIRECTORY_SEPARATOR . 'a.txt', $accountId);
		$storage->removeWorkDir($dir);
		$stored->add($kept['name'], $kept['size'], $kept['sha256']);

		$r = $run('file-check.php', []);
		$check('TL file-check: a row no version uses is listed, not a problem', $r['code'] === 0 && str_contains($r['out'], 'Not used (1)') && str_contains($r['out'], 'Everything agrees.'), json_encode($r));

		$stray     = bin2hex(random_bytes(16));
		$strayPath = $storage->path($accountId, $stray);
		@mkdir(dirname($strayPath), 0770, true);
		file_put_contents($strayPath, 'left behind');
		$r = $run('file-check.php', []);
		$check('TL file-check: a disk file with no row, exit 1', $r['code'] === 1 && str_contains($r['out'], 'No row (1)') && str_contains($r['out'], $stray), json_encode($r));
		@unlink($strayPath);

		file_put_contents($storage->path($accountId, $kept['name']), "Some NOTES\n");
		$r = $run('file-check.php', []);
		$check('TL file-check: changed contents of the same size, exit 1', $r['code'] === 1 && str_contains($r['out'], 'different contents'), json_encode($r));
		$r = $run('file-check.php', ['--quick']);
		$check('TL file-check --quick: sizes only, so it agrees', $r['code'] === 0 && str_contains($r['out'], 'by size only'), json_encode($r));
		file_put_contents($storage->path($accountId, $kept['name']), "Some notes, longer\n");
		$r = $run('file-check.php', ['--quick']);
		$check('TL file-check --quick: a different size, exit 1', $r['code'] === 1 && str_contains($r['out'], 'bytes on disk'), json_encode($r));

		@unlink($storage->path($accountId, $kept['name']));
		$r = $run('file-check.php', []);
		$check('TL file-check: a row whose file is missing, exit 1', $r['code'] === 1 && str_contains($r['out'], 'Missing (1)'), json_encode($r));
		$check('TL file-check changed nothing', $stored->find((int) $pdo->query("SELECT id FROM stored_files WHERE account_id = {$accountId}")->fetchColumn()) !== null);

		$r = $run('file-check.php', ['--quick=yes']);
		$check('TL file-check --quick=yes: usage, exit 2', $r['code'] === 2);
		}
	catch (\Throwable $e)
		{
		$check('TL ran without an exception', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if ($accountId > 0)
			{
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		if ($storeTop !== null && is_dir($storeTop))
			{
			$walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($storeTop, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

			foreach ($walk as $f)
				{
				$f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
				}

			@rmdir($storeTop);
			}

		foreach (glob($work . DIRECTORY_SEPARATOR . '*') ?: [] as $f)
			{
			@unlink($f);
			}

		@rmdir($work);
		}
	})();
