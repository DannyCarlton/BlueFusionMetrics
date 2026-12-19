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
		return function_exists('curl_init') || (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL) && in_array('https', stream_get_wrappers(), true));
		}

	public function read(string $address, int $maxBytes, int $seconds): string
		{
		$body = '';
		$this->fetch($address, $maxBytes, $seconds, static function (string $part) use (&$body): void
			{
			$body .= $part;
			});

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
				});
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

	/** @param \Closure(string):void $take each part of what is there, once it is known to be it */
	private function fetch(string $address, int $maxBytes, int $seconds, \Closure $take): void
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
				throw new UpdateRefused('There is nothing about updates at bluefusionmetrics.com at the moment.');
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
			CURLOPT_CONNECTTIMEOUT_MS => (int) ceil(min($left, 6) * 1000),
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

	/** @return array{0:int,1:?string,2:int} */
	private function byStream(string $address, int $max, float $left, \Closure $take): array
		{
		$end = microtime(true) + $left;
		$ctx = stream_context_create([
			'http' => ['method' => 'GET', 'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true, 'protocol_version' => 1.1,
				'timeout' => min($left, 6), 'user_agent' => self::AGENT, 'header' => 'Connection: close'],
			'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false, 'SNI_enabled' => true],
			]);

		$why = '';
		set_error_handler(static function (int $no, string $text) use (&$why): bool
			{
			$why .= $text . "\n";

			return true;
			});

		try
			{
			$in = fopen($address, 'rb', false, $ctx);

			if ($in === false)
				{
				throw match (true)
					{
					str_contains($why, 'certificate') || str_contains($why, 'SSL') => self::certificate(),
					stripos($why, 'timed out') !== false => self::slow(),
					default => self::unreachable(),
					};
				}

			$status = 0;
			$next   = null;

			foreach (stream_get_meta_data($in)['wrapper_data'] ?? [] as $line)
				{
				if (preg_match('~\AHTTP/\S+\s+(\d{3})~', (string) $line, $m) === 1)
					{
					$status = (int) $m[1];
					}
				elseif (stripos((string) $line, 'location:') === 0)
					{
					$next = trim(substr((string) $line, 9));
					}
				}

			$got = 0;

			while ($status === 200 && $got <= $max && !feof($in))
				{
				$now = $end - microtime(true);

				if ($now <= 0)
					{
					throw self::slow();
					}

				stream_set_timeout($in, (int) $now, (int) (($now - (int) $now) * 1000000));
				$part = fread($in, min(65536, $max + 1 - $got));

				if ($part === false || (stream_get_meta_data($in)['timed_out'] ?? false))
					{
					throw self::slow();
					}

				$got += strlen($part);

				if ($got <= $max && $part !== '')
					{
					$take($part);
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
