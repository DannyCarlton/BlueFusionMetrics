<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * The web addresses (origins: scheme + host + port) this site accepts form
 * posts and, in Part 2, passkeys from.
 *
 * The first is always app.url's origin. Any others come from app.extra_origins,
 * which is DEV ONLY (G5 B: http://localhost:8085 for passkey testing on L830)
 * and must stay empty on a real site. L830's dev status page warns while it
 * is not; that page never ships, so installs get no warning (decision
 * 2026-09-24: no further guard, since the installer never writes it).
 *
 * Every value is normalized the way browsers write an Origin header: lower-
 * case scheme and host, no default port (80 for http, 443 for https), no path.
 * "HTTP://Example.com:443" in config and "https://example.com" from a browser
 * therefore compare equal only when they really are the same origin.
 *
 * A bad entry stops the boot with a message naming it (the AuthConfig rule):
 * an origin silently ignored would look like a CSRF bug.
 */
final class AllowedOrigins
	{
	/**
	 * @param list<string> $origins normalized; [0] is app.url's
	 */
	private function __construct(private readonly array $origins)
		{
		}

	/**
	 * @param array<string,mixed> $config the whole loaded config.php
	 */
	public static function fromConfig(array $config): self
		{
		$app = $config['app'] ?? [];
		$app = \is_array($app) ? $app : [];

		// app.url may carry a path (a site installed under /app/), so it is
		// read leniently: the path is ignored, the origin kept.
		$primary = self::normalize((string) ($app['url'] ?? ''), false);

		if ($primary === null)
			{
			throw new \RuntimeException(
				"config.php: 'app' => 'url' must be a full address such as https://example.com."
			);
			}

		$list  = [$primary];
		$extra = $app['extra_origins'] ?? [];

		if (!\is_array($extra))
			{
			throw new \RuntimeException("config.php: 'app' => 'extra_origins' must be a list.");
			}

		foreach ($extra as $entry)
			{
			$n = \is_string($entry) ? self::normalize($entry, true) : null;

			if ($n === null)
				{
				throw new \RuntimeException(sprintf(
					"config.php: 'extra_origins' entry %s is not an origin. Use scheme, host"
					. ' and optional port only, such as http://localhost:8085.',
					var_export($entry, true),
				));
				}

			if (!\in_array($n, $list, true))
				{
				$list[] = $n;
				}
			}

		return new self($list);
		}

	/** app.url's origin. */
	public function primary(): string
		{
		return $this->origins[0];
		}

	/**
	 * @return list<string>
	 */
	public function all(): array
		{
		return $this->origins;
		}

	public function hasExtras(): bool
		{
		return \count($this->origins) > 1;
		}

	/**
	 * Whether an Origin header value is one of ours. "null" (sent by sandboxed
	 * frames and some redirects) and anything that is not a bare origin fail.
	 */
	public function allows(string $origin): bool
		{
		$n = self::normalize($origin, true);
		return $n !== null && \in_array($n, $this->origins, true);
		}

	/**
	 * Whether $origin, which allows() refused, is most likely this same site
	 * opened at another address: the address the request itself was sent to
	 * ($host, its Host header; a page on another website never has the two
	 * equal), or app.url's own name with another scheme, another port or a
	 * www. more or less (behind a proxy that rewrites Host). For the words of
	 * the refusal only: the form is refused either way.
	 */
	public function isThisSiteElsewhere(string $origin, ?string $host): bool
		{
		$n = self::normalize($origin, true);

		if ($n === null)
			{
			return false;
			}

		$at = substr($n, (int) strpos($n, '://') + 3);

		if ($host !== null && $host !== '')
			{
			$asked = self::normalize(substr($n, 0, (int) strpos($n, '://')) . '://' . $host, true);

			if ($asked === $n)
				{
				return true;
				}
			}

		$bare = static fn (string $h): string => (string) preg_replace('/\Awww\./', '', (string) preg_replace('/:\d+\z/', '', $h));
		$own  = $this->origins[0];

		return $bare($at) === $bare(substr($own, (int) strpos($own, '://') + 3));
		}

	/**
	 * scheme://host[:port], lower-cased, default port dropped; or null when
	 * the value is not an http/https origin.
	 *
	 * $strict: the value must be an origin only. A path of "/" is tolerated
	 * (people write "http://localhost:8085/" in config); any other path, a
	 * query, a fragment or user:password is refused.
	 */
	public static function normalize(string $value, bool $strict): ?string
		{
		// Whitespace, control characters and backslashes have no place in an
		// origin, and parse_url() is too forgiving to be trusted with them.
		if ($value === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $value))
			{
			return null;
			}

		$p = parse_url($value);

		if ($p === false || !isset($p['scheme'], $p['host']) || $p['host'] === '')
			{
			return null;
			}

		$scheme = strtolower($p['scheme']);

		if ($scheme !== 'http' && $scheme !== 'https')
			{
			return null;
			}

		if (isset($p['user']) || isset($p['pass']))
			{
			return null;
			}

		if ($strict)
			{
			$path = $p['path'] ?? '';
			if (isset($p['query']) || isset($p['fragment']) || ($path !== '' && $path !== '/'))
				{
				return null;
				}
			}

		$port = $p['port'] ?? null;

		if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))
			{
			$port = null;
			}

		return $scheme . '://' . strtolower($p['host']) . ($port === null ? '' : ':' . $port);
		}
	}
