<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * update.json: what a release says about itself, signed (UPD Part 1; UPD-Q2
 * A, Q3 A). Attached to each GitHub release beside the zip;
 * https://bluefusionmetrics.com/download/update/ passes a site on to the
 * newest one.
 *
 *   {"format": 1,
 *    "signed": "<base64 of the text below>",
 *    "signatures": [{"key": "<ReleaseKeys::id>", "signature": "<base64>"}]}
 *
 * and the signed text, JSON itself:
 *
 *   product    "bluefusionmetrics"
 *   version    "1.2.1"
 *   released   "2027-01-04"
 *   from       the oldest version that can take this update by itself
 *   zip        {address, bytes, sha256}
 *   php        {min: "8.1", below: "8.6"}   from min up to, not including, below
 *   mariadb    {min: "10.2.1"}
 *   notes      what changed: CHANGELOG.md's section, Markdown
 *
 * THE SIGNATURE IS CHECKED BEFORE ANYTHING IS READ. It covers the exact
 * bytes of `signed` behind PREFIX, so a signature made for anything else
 * can never pass for one of these. Then every field is held to its shape,
 * and the zip's address to this project's own releases: a signed file says
 * who wrote it, not that he made no slip.
 *
 * A file of a later format is refused with a sentence of its own: the site
 * is then upgraded by hand once. Only when it is signed, though: the format
 * number is part of what is signed ("bluefusionmetrics update <format>\n"
 * before the text), and the outer shape ({format, signed, signatures}) is the
 * same for every format, so whoever holds the website cannot tell every site
 * to upgrade by hand (UPD Part 8c, finding 2).
 */
final class UpdateFile
	{
	public const PRODUCT   = 'bluefusionmetrics';
	public const FORMAT    = 1;
	public const PREFIX    = "bluefusionmetrics update 1\n";        // prefix(FORMAT)
	public const MAX_BYTES = 65536;
	public const MAX_ZIP   = 104857600;     // 100 MB; 1.1.0's is 2.5 MB
	public const MAX_NOTES = 20000;

	/** Where a release's zip may be: each is followed by v<version>/<zip name>. */
	public const ZIP_HOMES = [
		'https://github.com/DannyCarlton/BlueFusionMetrics/releases/download/',
		];        // only GitHub: a stolen key is not enough without the GitHub account too (UPD Part 8c, finding 6; Q5 A)

	private function __construct(
		public readonly string $version,
		public readonly string $released,
		public readonly string $from,
		public readonly string $zipAddress,
		public readonly int $zipBytes,
		public readonly string $zipSha256,
		public readonly string $phpMin,
		public readonly string $phpBelow,
		public readonly string $mariadbMin,
		public readonly string $notes,
		public readonly string $signedBy,
	)
		{
		}

	public static function zipName(string $version): string
		{
		return 'bluefusionmetrics-' . $version . '.zip';
		}

	/** @throws UpdateRefused */
	public static function read(string $json, ReleaseKeys $keys): self
		{
		if ($keys->isEmpty())
			{
			throw new UpdateRefused('This copy of BlueFusionMetrics has no keys to check an update with, so it cannot take one by itself.');
			}

		if (strlen($json) > self::MAX_BYTES)
			{
			throw new UpdateRefused('What came back about updates is too large to be an update notice.');
			}

		$outer = json_decode($json, true, 6);

		if (!is_array($outer) || !is_int($outer['format'] ?? null) || $outer['format'] < 1 || $outer['format'] > 999)
			{
			throw new UpdateRefused('What came back about updates is not an update notice.');
			}

		$text = is_string($outer['signed'] ?? null) ? base64_decode($outer['signed'], true) : false;
		$by   = null;

		if ($text !== false && $text !== '' && is_array($outer['signatures'] ?? null))
			{
			foreach (array_slice($outer['signatures'], 0, 4) as $s)
				{
				$sig = is_array($s) && is_string($s['signature'] ?? null) ? base64_decode($s['signature'], true) : false;

				if ($sig !== false && is_string($s['key'] ?? null) && $keys->fits($s['key'], self::prefix($outer['format']) . $text, $sig))
					{
					$by = $s['key'];
					break;
					}
				}
			}

		if ($by === null)
			{
			throw new UpdateRefused('The update notice is not signed by the maker of BlueFusionMetrics, so it was not used.');
			}

		if ($outer['format'] !== self::FORMAT)
			{
			throw new UpdateRefused('The newest version describes itself in a way this version cannot read. Upgrade by hand this once, as the Help page Upgrading shows.');
			}

		$in = json_decode((string) $text, true, 6);

		if (!is_array($in))
			{
			throw self::wrong('its text');
			}

		return self::held($in, $by);
		}

	/** What goes before the signed text: it names the format, so a notice of one format cannot pass for another. */
	public static function prefix(int $format): string
		{
		return 'bluefusionmetrics update ' . $format . "\n";
		}

	/** @param array<string,mixed> $in */
	private static function held(array $in, string $by): self
		{
		$str = static fn (mixed $v, string $pattern): ?string => is_string($v) && preg_match($pattern, $v) === 1 ? $v : null;
		$sub = static fn (string $k): array => is_array($in[$k] ?? null) ? $in[$k] : [];
		$n   = '(?:0|[1-9]\d{0,3})';

		if (($in['product'] ?? null) !== self::PRODUCT)
			{
			throw self::wrong('what it is for');
			}

		$version = $str($in['version'] ?? null, "/\\A{$n}\\.{$n}\\.{$n}\\z/") ?? throw self::wrong('its version');
		$from    = $str($in['from'] ?? null, "/\\A{$n}\\.{$n}\\.{$n}\\z/") ?? throw self::wrong('the versions it updates');
		$day     = $str($in['released'] ?? null, '/\A\d{4}-\d{2}-\d{2}\z/') ?? throw self::wrong('its date');
		$zip     = $sub('zip');
		$address = $str($zip['address'] ?? null, '~\Ahttps://[A-Za-z0-9./_-]{1,200}\z~');
		$homes   = array_map(static fn (string $h): string => $h . 'v' . $version . '/' . self::zipName($version), self::ZIP_HOMES);

		if ($address === null || !in_array($address, $homes, true))
			{
			throw self::wrong('where its zip is');
			}

		$bytes = $zip['bytes'] ?? null;

		if (!is_int($bytes) || $bytes < 1 || $bytes > self::MAX_ZIP)
			{
			throw self::wrong("its zip's size");
			}

		$sha   = $str($zip['sha256'] ?? null, '/\A[0-9a-f]{64}\z/') ?? throw self::wrong("its zip's checksum");
		$min   = $str($sub('php')['min'] ?? null, "/\\A{$n}\\.{$n}(?:\\.{$n})?\\z/") ?? throw self::wrong('the PHP it needs');
		$below = $str($sub('php')['below'] ?? null, "/\\A{$n}\\.{$n}(?:\\.{$n})?\\z/") ?? throw self::wrong('the PHP it needs');
		$maria = $str($sub('mariadb')['min'] ?? null, "/\\A{$n}\\.{$n}(?:\\.{$n})?\\z/") ?? throw self::wrong('the MariaDB it needs');
		$notes = $in['notes'] ?? null;

		if (!is_string($notes) || $notes === '' || strlen($notes) > self::MAX_NOTES || !mb_check_encoding($notes, 'UTF-8'))
			{
			throw self::wrong('what changed');
			}

		return new self($version, $day, $from, $address, $bytes, $sha, $min, $below, $maria, $notes, $by);
		}

	private static function wrong(string $what): UpdateRefused
		{
		return new UpdateRefused("The update notice is signed, but {$what} is missing or wrong in it, so it was not used.");
		}

	public function isNewerThan(string $version): bool
		{
		return version_compare($this->version, $version, '>');
		}

	/** The third number alone went up: 1.2.1 over 1.2.0 (UPD-Q1 A's "small fixes"). */
	public function isSmallFixFor(string $version): bool
		{
		[$a, $b] = explode('.', $this->version);
		[$c, $d] = explode('.', $version);

		return $this->isNewerThan($version) && $a === $c && $b === $d;
		}

	/**
	 * Why this site cannot take it, one sentence each; [] when it can.
	 *
	 * @param string $php     PHP_VERSION
	 * @param string $mariadb the server's number alone, "10.11.7"
	 * @return list<string>
	 */
	public function whyNot(string $version, string $php, string $mariadb): array
		{
		$why = [];
		$php = (string) preg_replace('/\A(\d+\.\d+\.\d+).*\z/s', '$1', $php);

		if (!$this->isNewerThan($version))
			{
			$why[] = "This site is on {$version} already.";
			}

		if (version_compare($version, $this->from, '<'))
			{
			$why[] = "It updates sites on {$this->from} or newer by itself. From {$version}, upgrade by hand once, as the Help page Upgrading shows.";
			}

		if (version_compare($php, $this->phpMin, '<'))
			{
			$why[] = "It needs PHP {$this->phpMin} or newer, and this site runs on PHP {$php}. Your host can change that.";
			}
		elseif (version_compare($php, $this->phpBelow, '>='))
			{
			$why[] = "It was not made for PHP {$php} (it runs on versions below {$this->phpBelow}).";
			}

		if (version_compare($mariadb, $this->mariadbMin, '<'))
			{
			$why[] = "It needs MariaDB {$this->mariadbMin} or newer, and this site's database is MariaDB {$mariadb}. Your host can change that.";
			}

		return $why;
		}
	}
