<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Scan;

/**
 * ClamAV's daemon, clamd, over its INSTREAM command (C4 Q9 B, step 14).
 * Used when config files.clamav is set:
 *   "127.0.0.1:3310"            a network address (host:port)
 *   "/var/run/clamav/clamd.sock" a local socket (a path)
 *
 * The file is streamed in chunks (4-byte big-endian length, then the
 * bytes), ended by a zero length; clamd answers one line ending in a NUL
 * byte:
 *   "stream: OK"                          clean
 *   "stream: Eicar-Test-Signature FOUND"  infected; the name is kept
 *   "INSTREAM size limit exceeded. ERROR" and anything else: unavailable
 * Unavailable leaves the version 'pending' (cannot be downloaded) and the
 * cleanup job asks again. clamd's StreamMaxLength (default 25 MB) must be
 * at least files.max_mb, or every larger file waits for good; the
 * Settings page (step 15) states that.
 *
 * No extension needed: PHP's stream sockets. Every wait has a time limit,
 * so a scanner that hangs makes the upload wait at most that long, then
 * the file is stored as pending.
 */
final class ClamdScanner implements VirusScanner
	{
	/** Bytes sent per chunk. */
	private const CHUNK = 65536;

	/** Longest answer read; clamd's are one short line. */
	private const MAX_REPLY = 4096;

	public function __construct(
		private readonly string $address,
		private readonly float $timeout = 30.0,
	)
		{
		}

	public function enabled(): bool
		{
		return true;
		}

	/** The address as PHP's stream sockets take it: tcp://host:port or unix:///path. */
	public function target(): string
		{
		$a = trim($this->address);

		if (preg_match('/\A\[?([0-9A-Za-z.\-:]+?)\]?:(\d{1,5})\z/', $a, $m) === 1 && !str_contains($a, '/') && !str_contains($a, '\\'))
			{
			$host = str_contains($m[1], ':') ? '[' . $m[1] . ']' : $m[1];

			return 'tcp://' . $host . ':' . $m[2];
			}

		return 'unix://' . $a;
		}

	/**
	 * Is clamd answering? Sends PING and expects PONG, with a short time
	 * limit of its own, so the Files settings page (step 15) never waits the
	 * full scanning time for a scanner that is down.
	 *
	 * @return array{ok:bool, said:string}
	 */
	public function ping(float $timeout = 3.0): array
		{
		$errno  = 0;
		$errstr = '';
		$sock   = @stream_socket_client($this->target(), $errno, $errstr, $timeout);

		if ($sock === false)
			{
			return ['ok' => false, 'said' => 'Could not be reached (' . ($errstr !== '' ? $errstr : 'error ' . $errno) . ').'];
			}

		try
			{
			stream_set_timeout($sock, max(1, (int) ceil($timeout)));

			if (!$this->write($sock, "zPING\0"))
				{
				return ['ok' => false, 'said' => 'Stopped answering.'];
				}

			$reply = self::readReply($sock);

			if ($reply !== null && trim($reply) === 'PONG')
				{
				return ['ok' => true, 'said' => 'Answering.'];
				}

			return ['ok' => false, 'said' => $reply === null ? 'Stopped answering.' : 'Answered: ' . substr(preg_replace('/[^\x20-\x7E]/', '', $reply) ?? '', 0, 200)];
			}
		finally
			{
			fclose($sock);
			}
		}

	public function scan(string $path): array
		{
		$in = @fopen($path, 'rb');

		if ($in === false)
			{
			return ['state' => 'unavailable', 'found' => 'The file could not be read for scanning.'];
			}

		try
			{
			return $this->send($in);
			}
		finally
			{
			fclose($in);
			}
		}

	/**
	 * @param resource $in
	 * @return array{state:string, found:string}
	 */
	private function send($in): array
		{
		$errno  = 0;
		$errstr = '';
		$sock   = @stream_socket_client($this->target(), $errno, $errstr, $this->timeout);

		if ($sock === false)
			{
			return ['state' => 'unavailable', 'found' => 'The scanner could not be reached (' . ($errstr !== '' ? $errstr : 'error ' . $errno) . ').'];
			}

		try
			{
			stream_set_timeout($sock, (int) ceil($this->timeout));

			if (!$this->write($sock, "zINSTREAM\0"))
				{
				return self::lost($sock);
				}

			while (!feof($in))
				{
				$chunk = fread($in, self::CHUNK);

				if ($chunk === false)
					{
					return ['state' => 'unavailable', 'found' => 'The file could not be read for scanning.'];
					}

				if ($chunk === '')
					{
					continue;
					}

				if (!$this->write($sock, pack('N', strlen($chunk)) . $chunk))
					{
					// clamd stops reading once it passes StreamMaxLength,
					// and says so; read what it said.
					return self::verdict(self::readReply($sock));
					}
				}

			if (!$this->write($sock, pack('N', 0)))
				{
				return self::verdict(self::readReply($sock));
				}

			return self::verdict(self::readReply($sock));
			}
		finally
			{
			fclose($sock);
			}
		}

	/** @param resource $sock */
	private function write($sock, string $data): bool
		{
		$left = strlen($data);
		$done = 0;

		while ($done < $left)
			{
			$n = @fwrite($sock, substr($data, $done, self::CHUNK));

			if ($n === false || $n === 0)
				{
				return false;
				}

			if (stream_get_meta_data($sock)['timed_out'])
				{
				return false;
				}

			$done += $n;
			}

		return true;
		}

	/** @param resource $sock */
	private static function readReply($sock): ?string
		{
		$reply = '';

		while (!feof($sock) && strlen($reply) < self::MAX_REPLY)
			{
			$c = fread($sock, 512);

			if ($c === false || stream_get_meta_data($sock)['timed_out'])
				{
				return null;
				}

			$reply .= $c;

			if (str_contains($reply, "\0"))
				{
				return substr($reply, 0, (int) strpos($reply, "\0"));
				}
			}

		return $reply === '' ? null : rtrim($reply, "\r\n");
		}

	/**
	 * @param resource $sock
	 * @return array{state:string, found:string}
	 */
	private static function lost($sock): array
		{
		$r = self::readReply($sock);

		return $r === null ? ['state' => 'unavailable', 'found' => 'The scanner stopped answering.'] : self::verdict($r);
		}

	/**
	 * clamd's answer as a result. Public for the self-test.
	 *
	 * @return array{state:string, found:string}
	 */
	public static function verdict(?string $reply): array
		{
		if ($reply === null)
			{
			return ['state' => 'unavailable', 'found' => 'The scanner stopped answering.'];
			}

		$reply = trim($reply);

		if (preg_match('/\A(?:stream|[^:]*):\s*OK\z/', $reply) === 1)
			{
			return ['state' => 'clean', 'found' => ''];
			}

		if (preg_match('/\A(?:stream|[^:]*):\s*(.+?)\s+FOUND\z/', $reply, $m) === 1)
			{
			return ['state' => 'infected', 'found' => substr(preg_replace('/[^\x20-\x7E]/', '', $m[1]) ?? '', 0, 200)];
			}

		return ['state' => 'unavailable', 'found' => 'The scanner answered: ' . substr(preg_replace('/[^\x20-\x7E]/', '', $reply) ?? '', 0, 200)];
		}
	}
