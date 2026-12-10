<?php
declare(strict_types=1);

/**
 * C4 self-test, section AV: the real ClamAV scanner's code
 * (Files\Scan\ClamdScanner, build step 14) against a pretend clamd
 * (tests/c4-fake-clamd.php) run as its own process on a free local port,
 * so the INSTREAM conversation itself is tested: chunks, the end mark,
 * the answers, a scanner that is down, one that hangs, one that refuses
 * a large file. Included by bin/c4-selftest.php, which supplies $check.
 *
 * The test files carry C4PretendScanner::MARK, never the EICAR string:
 * Windows Defender on L830 removes an EICAR file before it can be read.
 */

use Bfm\Core\Files\Scan\ClamdScanner;

require_once dirname(__DIR__) . '/tests/C4PretendScanner.php';

(static function () use ($check, $basePath): void
	{
	// The address forms config files.clamav takes.
	$check('AV host:port is a network address', (new ClamdScanner('127.0.0.1:3310'))->target() === 'tcp://127.0.0.1:3310');
	$check('AV a name and port too', (new ClamdScanner('clamd.local:3310'))->target() === 'tcp://clamd.local:3310');
	$check('AV a path is a local socket', (new ClamdScanner('/var/run/clamav/clamd.ctl'))->target() === 'unix:///var/run/clamav/clamd.ctl');
	$check('AV the scanner says it is on', (new ClamdScanner('127.0.0.1:3310'))->enabled());

	// clamd's answers.
	$check('AV "stream: OK" is clean', ClamdScanner::verdict('stream: OK') === ['state' => 'clean', 'found' => '']);
	$check('AV "FOUND" is infected, with the name', ClamdScanner::verdict('stream: Win.Test.EICAR_HDB-1 FOUND') === ['state' => 'infected', 'found' => 'Win.Test.EICAR_HDB-1']);
	$v = ClamdScanner::verdict('INSTREAM size limit exceeded. ERROR');
	$check('AV the size limit is unavailable, saying why', $v['state'] === 'unavailable' && str_contains($v['found'], 'size limit'));
	$check('AV no answer is unavailable', ClamdScanner::verdict(null)['state'] === 'unavailable');
	$check('AV control characters never reach the log', !str_contains(ClamdScanner::verdict("stream: Bad\x1b[31mName FOUND")['found'], "\x1b"));

	if (!function_exists('proc_open') || !function_exists('stream_socket_server'))
		{
		$check('AV proc_open and sockets for the pretend clamd', false, 'not available in this PHP');
		return;
		}

	$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-clamd-' . bin2hex(random_bytes(5));
	mkdir($work, 0770, true);

	$file = static function (string $name, string $bytes) use ($work): string
		{
		$p = $work . DIRECTORY_SEPARATOR . $name;
		file_put_contents($p, $bytes);

		return $p;
		};

	$clean = $file('clean.txt', "Ordinary notes\n");
	$big   = $file('big.bin', random_bytes(200000) . "end\n");
	// The mark straddles the first chunk's end (ClamdScanner sends 65536 at a time).
	$bad   = $file('bad.txt', str_repeat('x', 65530) . C4PretendScanner::MARK . "\n");
	$large = $file('large.txt', "BFM-TOO-BIG\n");
	$hang  = $file('hang.txt', "BFM-HANG\n");
	$empty = $file('empty.txt', '');

	$report = $work . DIRECTORY_SEPARATOR . 'report.txt';
	$errors = $work . DIRECTORY_SEPARATOR . 'errors.txt';
	$cmd    = [PHP_BINARY, '-n', $basePath . '/tests/c4-fake-clamd.php', '6', $report];
	$proc   = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $errors, 'a'], 2 => ['file', $errors, 'a']], $pipes);
	$port   = 0;
	$seen   = 0;

	// The pretend clamd's next report line, waiting at most $secs.
	$line = static function (float $secs) use ($report, &$seen): string
		{
		$until = microtime(true) + $secs;

		do
			{
			clearstatcache();
			$lines = is_file($report) ? file($report, FILE_IGNORE_NEW_LINES) : [];

			if (is_array($lines) && count($lines) > $seen)
				{
				return (string) $lines[$seen++];
				}

			usleep(20000);
			}
		while (microtime(true) < $until);

		return '';
		};

	try
		{
		if (!is_resource($proc))
			{
			$check('AV the pretend clamd starts', false, 'proc_open failed');
			return;
			}

		fclose($pipes[0]);

		$first = $line(10);
		$port  = preg_match('/\Aport (\d+)\z/', $first, $m) === 1 ? (int) $m[1] : 0;
		$check('AV the pretend clamd listens', $port > 0, $first . ' ' . (string) @file_get_contents($errors));

		if ($port === 0)
			{
			return;
			}

		$scanner = new ClamdScanner('127.0.0.1:' . $port, 2.0);

		$r = $scanner->scan($clean);
		$check('AV a clean file: clean', $r === ['state' => 'clean', 'found' => ''], json_encode($r));
		$check('AV it received the whole file', $line(5) === 'got ' . filesize($clean) . ' ' . hash_file('sha256', $clean));

		$r = $scanner->scan($big);
		$check('AV a file of several chunks: clean', $r['state'] === 'clean', json_encode($r));
		$check('AV every chunk arrived, in order', $line(5) === 'got ' . filesize($big) . ' ' . hash_file('sha256', $big));

		$r = $scanner->scan($bad);
		$check('AV the mark across a chunk boundary: infected, named', $r === ['state' => 'infected', 'found' => 'Bfm-Pretend-Signature'], json_encode($r));
		$line(5);

		$r = $scanner->scan($large);
		$check('AV refused as too large: unavailable (the file waits)', $r['state'] === 'unavailable' && str_contains($r['found'], 'size limit'), json_encode($r));
		$line(5);

		$r = $scanner->scan($empty);
		$check('AV an empty file: clean, nothing but the end mark sent', $r['state'] === 'clean' && $line(5) === 'got 0 ' . hash('sha256', ''), json_encode($r));

		$t0 = microtime(true);
		$r  = $scanner->scan($hang);
		$el = microtime(true) - $t0;
		$check('AV a scanner that hangs: unavailable within the time limit', $r['state'] === 'unavailable' && $el < 3.5, json_encode($r) . ' ' . round($el, 2) . ' s');

		$r = $scanner->scan($work . DIRECTORY_SEPARATOR . 'missing.txt');
		$check('AV a file that cannot be read: unavailable', $r['state'] === 'unavailable');
		}
	finally
		{
		if (is_resource($proc))
			{
			proc_terminate($proc);
			proc_close($proc);
			}
		}

	if ($port === 0)
		{
		return;
		}

	// The pretend clamd has stopped: nothing listens on the port now.
	$t0 = microtime(true);
	$r  = (new ClamdScanner('127.0.0.1:' . $port, 2.0))->scan($clean);
	$check('AV a scanner that is down: unavailable, quickly', $r['state'] === 'unavailable' && str_contains($r['found'], 'could not be reached') && microtime(true) - $t0 < 3.0, json_encode($r));

	foreach (glob($work . DIRECTORY_SEPARATOR . '*') ?: [] as $f)
		{
		@unlink($f);
		}
	@rmdir($work);
	})();
