<?php
declare(strict_types=1);

/**
 * Checks that stored files and their rows agree (C4 plan section 10), for
 * a server owner after a disk problem, a restore from backup, or a move to
 * another server. Changes nothing.
 *
 *   php bin\file-check.php [--account=<slug>] [--quick]
 *
 * Reads every stored_files row of the account and its file on disk:
 *   missing      a row whose file is not on disk (downloads of it fail)
 *   changed      a file whose size or SHA-256 is not what its row says
 *                (--quick compares sizes only, without reading the files)
 *   not used     a row no version points at and that is not the
 *                account's logo (M3 Part 6b; the hourly sweep removes
 *                these once a day old)
 * then every file under the account's storage folder:
 *   no row       a stored name with no row (the sweep removes these once
 *                a day old)
 *   unexpected   anything else in the folder (not a stored name)
 *
 * Exit: 0 everything agrees (rows not used yet are not a problem); 1
 * something is missing, changed, has no row or is unexpected; 2 usage
 * or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("file-check is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Files\FileStorage;

$usage = "Usage: php bin\\file-check.php [--account=<slug>] [--quick]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['account', 'quick', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || $words !== [] || (isset($opts['quick']) && $opts['quick'] !== ''))
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool    = ToolContext::open($basePath, 'bin/file-check.php', $opts['account'] ?? null);
	$storage = $tool->fileStorage();
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$quick   = isset($opts['quick']);
$aid     = $tool->accountId;
$pdo     = $tool->pdo;
$found   = ['missing' => [], 'changed' => [], 'not used' => [], 'no row' => [], 'unexpected' => []];
$rows    = 0;
$bytes   = 0;
$known   = [];
$started = microtime(true);

// ---------------------------------------------------- rows to disk
// In batches by id, so a large store never sits in memory at once.
// Every query names the account (a tool, not a page: P-4*).
$lastId = 0;
$batch  = $pdo->prepare('SELECT id, storage_name, size, sha256 FROM stored_files WHERE account_id = :a AND id > :after ORDER BY id LIMIT 500');

do
	{
	$batch->execute(['a' => $aid, 'after' => $lastId]);
	$list = $batch->fetchAll(\PDO::FETCH_ASSOC);

	foreach ($list as $r)
		{
		$lastId = (int) $r['id'];
		$name   = (string) $r['storage_name'];
		$rows++;
		$known[$name] = true;

		if (preg_match(FileStorage::NAME, $name) !== 1)
			{
			$found['unexpected'][] = "row #{$lastId}: \"{$name}\" is not a stored name";
			continue;
			}

		$path = $storage->path($aid, $name);

		if (!is_file($path))
			{
			$found['missing'][] = "row #{$lastId}: {$name} (" . (int) $r['size'] . ' bytes)';
			continue;
			}

		$size   = (int) filesize($path);
		$bytes += $size;

		if ($size !== (int) $r['size'])
			{
			$found['changed'][] = "row #{$lastId}: {$name} is {$size} bytes on disk, " . (int) $r['size'] . ' in its row';
			continue;
			}

		if (!$quick && !hash_equals((string) $r['sha256'], (string) hash_file('sha256', $path, true)))
			{
			$found['changed'][] = "row #{$lastId}: {$name} has the right size but different contents";
			}
		}
	}
while (count($list) === 500);

$unused = $pdo->prepare(
	'SELECT s.id, s.storage_name, s.created_at FROM stored_files s WHERE s.account_id = :a AND NOT EXISTS ('
	. 'SELECT 1 FROM file_versions v WHERE v.account_id = s.account_id'
	. ' AND (v.stored_file_id = s.id OR v.original_stored_file_id = s.id OR v.thumb_stored_file_id = s.id)'
	// M3 Part 6b: the account's logo is in use, though no version points at it.
	. ') AND NOT ' . \Bfm\Core\Settings\SiteLogo::referencedSql('s') . ' ORDER BY s.id'
);
$unused->execute(['a' => $aid]);

foreach ($unused->fetchAll(\PDO::FETCH_ASSOC) as $r)
	{
	$found['not used'][] = 'row #' . (int) $r['id'] . ': ' . $r['storage_name'] . ' (made ' . $r['created_at'] . ')';
	}

// ---------------------------------------------------- disk to rows
$top = $storage->root() . DIRECTORY_SEPARATOR . $aid;

if (is_dir($top))
	{
	$walk = new \RecursiveIteratorIterator(
		new \RecursiveDirectoryIterator($top, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::LEAVES_ONLY,
	);

	foreach ($walk as $f)
		{
		/** @var \SplFileInfo $f */
		if (!$f->isFile())
			{
			continue;
			}

		$name = $f->getFilename();
		$rel  = substr($f->getPathname(), strlen($top) + 1);
		$want = preg_match(FileStorage::NAME, $name) === 1
			? substr($name, 0, 2) . DIRECTORY_SEPARATOR . substr($name, 2, 2) . DIRECTORY_SEPARATOR . $name
			: null;

		if ($want === null || $rel !== $want)
			{
			$found['unexpected'][] = $rel . ' (' . $f->getSize() . ' bytes)';
			continue;
			}

		if (!isset($known[$name]))
			{
			$found['no row'][] = $rel . ' (' . $f->getSize() . ' bytes, changed ' . gmdate('Y-m-d H:i', (int) $f->getMTime()) . ' UTC)';
			}
		}
	}

// ---------------------------------------------------- report
fwrite(STDOUT, sprintf(
	"%d stored file row(s), %s on disk, checked %s in %.1f s.\n",
	$rows,
	number_format($bytes) . ' bytes',
	$quick ? 'by size only' : 'by size and SHA-256',
	microtime(true) - $started,
));

$bad = 0;

foreach ($found as $what => $lines)
	{
	if ($lines === [])
		{
		continue;
		}

	if ($what !== 'not used')
		{
		$bad += count($lines);
		}

	fwrite(STDOUT, "\n" . ucfirst($what) . ' (' . count($lines) . "):\n");

	foreach (array_slice($lines, 0, 200) as $line)
		{
		fwrite(STDOUT, '  ' . $line . "\n");
		}

	if (count($lines) > 200)
		{
		fwrite(STDOUT, '  ... and ' . (count($lines) - 200) . " more\n");
		}
	}

fwrite(STDOUT, $bad === 0 ? "\nEverything agrees.\n" : "\n{$bad} problem(s). Nothing was changed.\n");
exit($bad === 0 ? 0 : 1);
