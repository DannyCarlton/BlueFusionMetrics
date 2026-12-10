<?php
declare(strict_types=1);

/**
 * A pretend clamd for the C4 self-test (step 14): speaks the INSTREAM
 * command over a real network socket, so ClamdScanner's own code is what
 * gets tested. Run by the self-test as its own process:
 *
 *   php tests/c4-fake-clamd.php <connections> <report file>
 *
 * Writes "port N" to the report file once listening on 127.0.0.1 (a free
 * port the system picks), then for each connection one line "got <bytes>
 * <sha256>", and answers as clamd would, judged by what the stream holds.
 * A file, not standard output: on Windows, stream_select() cannot wait on
 * a process's pipes, so the self-test reads the file instead.
 *
 *   C4PretendScanner::MARK   "stream: Bfm-Pretend-Signature FOUND"
 *   BFM-TOO-BIG              "INSTREAM size limit exceeded. ERROR"
 *   BFM-HANG                 nothing for 3 seconds, then closes
 *   anything else            "stream: OK"
 * and to zPING (step 15) with "PONG".
 * Stops after <connections> connections, or 30 seconds with none. Tests
 * only; never part of the site.
 */

if (PHP_SAPI !== 'cli')
	{
	exit(1);
	}

const FAKE_MARK = 'BFM-PRETEND-VIRUS-TEST-FILE';

$want   = max(1, (int) ($argv[1] ?? 1));
$report = (string) ($argv[2] ?? '');

if ($report === '')
	{
	exit(1);
	}

$say = static function (string $line) use ($report): void
	{
	file_put_contents($report, $line . "\n", FILE_APPEND | LOCK_EX);
	};

$errno  = 0;
$errstr = '';
$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

if ($server === false)
	{
	$say("error {$errstr}");
	exit(1);
	}

$name = (string) stream_socket_get_name($server, false);
$say('port ' . substr($name, (int) strrpos($name, ':') + 1));

$readExact = static function ($c, int $n): ?string
	{
	$buf = '';

	while (strlen($buf) < $n)
		{
		$part = fread($c, $n - strlen($buf));

		if ($part === false || ($part === '' && feof($c)))
			{
			return null;
			}

		$buf .= $part;
		}

	return $buf;
	};

for ($i = 0; $i < $want; $i++)
	{
	$c = @stream_socket_accept($server, 30);

	if ($c === false)
		{
		break;
		}

	stream_set_timeout($c, 10);

	// A command is "z", its name, then a NUL (at most 20 bytes).
	$cmd = '';

	while (strlen($cmd) < 20 && !str_ends_with($cmd, "\0"))
		{
		$one = $readExact($c, 1);

		if ($one === null)
			{
			break;
			}

		$cmd .= $one;
		}

	if ($cmd === "zPING\0")
		{
		// Step 15: the Files settings page asks whether clamd answers.
		fwrite($c, "PONG\0");
		$say('ping');
		fclose($c);
		continue;
		}

	if ($cmd !== "zINSTREAM\0")
		{
		fwrite($c, "UNKNOWN COMMAND\0");
		$say('bad command');
		fclose($c);
		continue;
		}

	$body = '';
	$ok   = true;

	while (true)
		{
		$len = $readExact($c, 4);

		if ($len === null)
			{
			$ok = false;
			break;
			}

		$n = unpack('N', $len)[1];

		if ($n === 0)
			{
			break;
			}

		$chunk = $readExact($c, $n);

		if ($chunk === null)
			{
			$ok = false;
			break;
			}

		$body .= $chunk;
		}

	$say('got ' . strlen($body) . ' ' . hash('sha256', $body) . ($ok ? '' : ' cut'));

	if (str_contains($body, 'BFM-HANG'))
		{
		sleep(3);
		}
	elseif (str_contains($body, 'BFM-TOO-BIG'))
		{
		fwrite($c, "INSTREAM size limit exceeded. ERROR\0");
		}
	elseif (str_contains($body, FAKE_MARK))
		{
		fwrite($c, "stream: Bfm-Pretend-Signature FOUND\0");
		}
	else
		{
		fwrite($c, "stream: OK\0");
		}

	fclose($c);
	}

fclose($server);
exit(0);
