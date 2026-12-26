<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * The only code in core that asks another web server for anything (UPD Part
 * 2; UPD-Q2 A). By curl when PHP has it, else by PHP's own streams.
 *
 *   - https only, the server's certificate and name checked, always;
 *   - only HOSTS, for the address given and for every address it passes us on
 *     to (at most HOPS): bluefusionmetrics.com passes on to GitHub, and
 *     GitHub to its own file server. Passing on is done here, one step at a
 *     time, so neither curl nor PHP ever follows one unchecked;
 *   - it sends a plain GET and the name "BlueFusionMetrics": no version, no
 *     site address, no cookie, nothing about the site or anyone in it;
 *   - it stops at the size and the time it was given.
 *
 * What comes back is not trusted for coming from the right place: UpdateFile
 * takes only what is signed.
 */
final class HttpsReader implements WebReader
	{
	public const AGENT = 'BlueFusionMetrics';
	public const HOPS  = 5;

	/** Seconds one connection may take to be made, within the time given for the whole. It was 6 up to 1.3.0: a slow moment ended a look early. */
	public const CONNECT = 20;

	/** A name on its own is that host only; one starting with a dot, any host under it. */
	public const HOSTS = ['bluefusionmetrics.com', 'www.bluefusionmetrics.com', 'github.com', '.githubusercontent.com'];

	/** @param ?bool $curl null: curl when PHP has it; a test says which */
	public function __construct(private readonly ?bool $curl = null)
		{
		}

	/** https, one of HOSTS, the usual port, no name or password in it. */
	public static function allowed(string $address): bool
		{
		if (preg_match('~\Ahttps://[A-Za-z0-9.-]+/[\x21-\x7E]*\z~', $address) !== 1 || strlen($address) > 4000)
			{
			return false;
			}

		$host = strtolower((string) parse_url($address, PHP_URL_HOST));

		foreach (self::HOSTS as $h)
			{
			if ($host === $h || ($h[0] === '.' && str_ends_with($host, $h) && preg_match('/\A[a-z0-9-]+\z/', substr($host, 0, -strlen($h))) === 1))
				{
				return true;
				}
			}

		return false;
		}

	/** Whether this PHP can ask another server anything at all. */
	public static function can(): bool
		{
		return function_exists('curl_init') || (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL) && in_array('ssl', stream_get_transports(), true));
		}

	public function read(string $address, int $maxBytes, int $seconds): string
		{
		$body = '';
		$this->fetch($address, $maxBytes, $seconds, static function (string $part) use (&$body): void
			{
			$body .= $part;
			}, 'There is nothing about updates at bluefusionmetrics.com at the moment.');

		return $body;
		}

	public function save(string $address, string $path, int $maxBytes, int $seconds): void
		{
		$out = @fopen($path, 'wb');

		if ($out === false)
			{
			throw new UpdateRefused('The new version could not be downloaded: the site cannot write it down.');
			}

		$ok = false;

		try
			{
			$this->fetch($address, $maxBytes, $seconds, static function (string $part) use ($out): void
				{
				if (@fwrite($out, $part) !== strlen($part))
					{
					throw new UpdateRefused('The new version could not be downloaded: the disk is full, or the space this site may use is.');
					}
				}, 'The new version could not be downloaded: it is not on GitHub, where its notice says it is. Try again later.');
			$ok = true;
			}
		finally
			{
			fclose($out);

			if (!$ok)
				{
				@unlink($path);
				}
			}
		}

	/**
	 * @param \Closure(string):void $take each part of what is there, once it is known to be it
	 * @param string $missing what to say when there is nothing at the address: the notice and the zip are kept in different places
	 */
	private function fetch(string $address, int $maxBytes, int $seconds, \Closure $take, string $missing): void
		{
		$until = microtime(true) + max(1, $seconds);
		$curl  = $this->curl ?? function_exists('curl_init');

		if (!$curl && !self::can())
			{
			throw new UpdateRefused('PHP on this server may not open other web addresses. Your host can allow it: PHP\'s curl extension, or its allow_url_fopen setting.');
			}

		for ($hop = 0; $hop <= self::HOPS; $hop++)
			{
			if (!self::allowed($address))
				{
				throw new UpdateRefused('The address for updates led somewhere it should not, so it was not followed.');
				}

			$left = $until - microtime(true);

			if ($left <= 0)
				{
				throw self::slow();
				}

			[$status, $next, $got] = $curl ? $this->byCurl($address, $maxBytes, $left, $take) : $this->byStream($address, $maxBytes, $left, $take);

			if ($status >= 300 && $status < 400 && $next !== null)
				{
				$address = $next;
				continue;
				}

			if ($status === 404)
				{
				throw new UpdateRefused($missing);
				}

			if ($status !== 200)
				{
				throw new UpdateRefused("The server that holds the updates answered with an error ({$status}).");
				}

			if ($got > $maxBytes)
				{
				throw new UpdateRefused('What came back is larger than it should be.');
				}

			return;
			}

		throw new UpdateRefused('The address for updates passed the site on too many times.');
		}

	/**
	 * What curl needs told on some servers (1.2.1; both found on a Windows server on the day 1.2.0 came out). Neither changes what is
	 * checked: a certificate nobody on the list vouches for is refused as before.
	 *
	 *   - On Windows curl brings no list of trusted certificates, and php.ini often names none: then it trusts nobody, GitHub
	 *     included. This adds Windows' own list (PHP's streams use that one by themselves). By its number, 16: PHP names
	 *     it CURLSSLOPT_NATIVE_CA from 8.2 on, and curl knows it since 7.71.
	 *   - A new curl, when a finished request is closed, waits for a name lookup still under way. With a DNS server that never
	 *     answers that took 11 seconds a request, more than a look may take. Quick exit does not wait (PHP 8.3 on, curl 7.87).
	 *
	 * @return array<int,int|bool> curl options
	 */
	public static function forThisServer(): array
		{
		$out = [];

		if (PHP_OS_FAMILY === 'Windows' && (int) (curl_version()['version_number'] ?? 0) >= 0x074700)
			{
			$out[CURLOPT_SSL_OPTIONS] = 16;
			}

		if (defined('CURLOPT_QUICK_EXIT'))
			{
			$out[(int) constant('CURLOPT_QUICK_EXIT')] = true;
			}

		return $out;
		}

	/** @return array{0:int,1:?string,2:int} status, where it passes us on to, how many bytes came (over $max: it was stopped there) */
	private function byCurl(string $address, int $max, float $left, \Closure $take): array
		{
		$got  = 0;
		$next = null;
		$over = false;
		$why  = null;
		$ch   = curl_init($address);

		curl_setopt_array($ch, [
			CURLOPT_HTTPGET           => true,
			CURLOPT_PROTOCOLS         => CURLPROTO_HTTPS,
			CURLOPT_FOLLOWLOCATION    => false,
			CURLOPT_SSL_VERIFYPEER    => true,
			CURLOPT_SSL_VERIFYHOST    => 2,
			CURLOPT_USERAGENT         => self::AGENT,
			CURLOPT_NOSIGNAL          => true,
			CURLOPT_CONNECTTIMEOUT_MS => (int) ceil(min($left, self::CONNECT) * 1000),
			CURLOPT_TIMEOUT_MS        => (int) ceil($left * 1000),
			CURLOPT_HEADERFUNCTION    => static function ($ch, string $line) use (&$next): int
				{
				if (stripos($line, 'location:') === 0)
					{
					$next = trim(substr($line, 9));
					}

				return strlen($line);
				},
			CURLOPT_WRITEFUNCTION     => static function ($ch, string $part) use (&$got, &$over, &$why, $max, $take): int
				{
				if ((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200)
					{
					return strlen($part);        // the words of an error or of a passing-on: not wanted
					}

				$got += strlen($part);

				if ($got > $max)
					{
					$over = true;

					return 0;        // enough: curl stops
					}

				try
					{
					$take($part);
					}
				catch (UpdateRefused $e)
					{
					$why = $e;

					return 0;
					}

				return strlen($part);
				},
			]);

		// One at a time, after the rest: curl_setopt_array() stops at the first one a curl does not take, and would leave out what follows.
		foreach (self::forThisServer() as $option => $value)
			{
			@curl_setopt($ch, $option, $value);
			}

		$ok     = curl_exec($ch);
		$fault  = curl_errno($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		unset($ch);

		if ($why !== null)
			{
			throw $why;
			}

		if ($ok === false && !$over)
			{
			throw match (true)
				{
				$fault === CURLE_OPERATION_TIMEDOUT => self::slow(),
				in_array($fault, [CURLE_SSL_CACERT, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CONNECT_ERROR, 77], true) => self::certificate(),
				default => self::unreachable(),
				};
			}

		return [$status, $next, $got];
		}

	/**
	 * Without curl: the connection made here, so the time given holds for all of it, the answer's first lines included.
	 * PHP's https:// wrapper times out a read at a time, so a server sending a byte now and then could keep it for ever
	 * (UPD Part 8c, finding 8). HTTP/1.0: the answer is never in chunks, and it ends when the server closes.
	 *
	 * @return array{0:int,1:?string,2:int}
	 */
	private function byStream(string $address, int $max, float $left, \Closure $take): array
		{
		$end  = microtime(true) + $left;
		$url  = (array) parse_url($address);
		$host = strtolower((string) ($url['host'] ?? ''));
		$path = (string) ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');
		$ctx  = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'allow_self_signed' => false,
			'SNI_enabled' => true]]);

		$why = '';
		set_error_handler(static function (int $no, string $text) use (&$why): bool
			{
			$why .= $text . "\n";

			return true;
			});

		try
			{
			$in = stream_socket_client('ssl://' . $host . ':' . (int) ($url['port'] ?? 443), $errno, $error, min($left, self::CONNECT), STREAM_CLIENT_CONNECT, $ctx);

			if ($in === false)
				{
				$why .= $error;

				throw match (true)
					{
					stripos($why, 'timed out') !== false => self::slow(),        // first: PHP says "SSL: ... timed out" when the server is slow to begin
					str_contains($why, 'certificate') || str_contains($why, 'SSL') => self::certificate(),
					default => self::unreachable(),
					};
				}

			$ask = "GET {$path} HTTP/1.0\r\nHost: {$host}\r\nUser-Agent: " . self::AGENT . "\r\nAccept: */*\r\nConnection: close\r\n\r\n";

			if (@fwrite($in, $ask) !== strlen($ask))
				{
				throw self::unreachable();
				}

			// Whatever comes, a part at a time, never past the end.
			$part = static function (int $most) use ($in, $end): string
				{
				$now = $end - microtime(true);

				if ($now <= 0)
					{
					throw self::slow();
					}

				stream_set_timeout($in, (int) $now, (int) (($now - (int) $now) * 1000000));
				$got = fread($in, $most);

				if ($got === false || (stream_get_meta_data($in)['timed_out'] ?? false))
					{
					throw self::slow();
					}

				return $got;
				};

			$head = '';

			while (($at = strpos($head, "\r\n\r\n")) === false)
				{
				if (strlen($head) > 65536 || feof($in))
					{
					throw self::unreachable();
					}

				$head .= $part(8192);
				}

			$rest   = substr($head, $at + 4);
			$lines  = explode("\r\n", substr($head, 0, $at));
			$status = preg_match('~\AHTTP/\d(?:\.\d)?\s+(\d{3})~', (string) array_shift($lines), $m) === 1 ? (int) $m[1] : 0;
			$next   = null;

			foreach ($lines as $line)
				{
				if (stripos($line, 'location:') === 0)
					{
					$next = trim(substr($line, 9));
					}
				elseif (stripos($line, 'transfer-encoding:') === 0 && stripos($line, 'identity') === false)
					{
					throw self::unreachable();        // not asked for, not read
					}
				}

			$got = 0;

			while ($status === 200 && $got <= $max)
				{
				$bit  = $rest !== '' ? $rest : $part(min(65536, $max + 1 - $got));
				$rest = '';

				if ($bit === '')
					{
					if (feof($in))
						{
						break;
						}

					continue;
					}

				$bit  = substr($bit, 0, $max + 1 - $got);
				$got += strlen($bit);

				if ($got <= $max)
					{
					$take($bit);
					}
				}

			fclose($in);
			}
		finally
			{
			restore_error_handler();
			}

		return [$status, $next, $got];
		}

	private static function slow(): UpdateRefused
		{
		return new UpdateRefused('The server that holds the updates took too long to answer.');
		}

	private static function unreachable(): UpdateRefused
		{
		return new UpdateRefused('This server could not reach bluefusionmetrics.com. Its host may not let sites open other web addresses.');
		}

	private static function certificate(): UpdateRefused
		{
		return new UpdateRefused('This server could not make sure it was really talking to bluefusionmetrics.com, so it stopped. PHP\'s list of trusted certificates may be missing or old; your host can see to that.');
		}
	}
