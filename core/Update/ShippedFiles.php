<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * core/files.json: every file a release ships, with its SHA-256 (UPD Part
 * 1). The release script writes it into the zip; the repository has none,
 * so a copy taken from Git has none either, and path() says so by not
 * being there.
 *
 * It answers two questions for an update: which shipped files has someone
 * changed on this site, and which files did the older version ship that the
 * newer does not (those, and no others, may be removed).
 *
 * It does not list itself. It is not proof of anything by itself: an
 * update's zip is proven by the SHA-256 in the signed notice.
 */
final class ShippedFiles
	{
	public const PATH      = 'core/files.json';
	public const MAX_BYTES = 4194304;
	private const MAX_FILES = 10000;

	/** @param array<string,string> $files path from the site's folder, with '/' => SHA-256 */
	private function __construct(public readonly string $version, public readonly array $files)
		{
		}

	/** The list for a folder holding one release, as files.json's text. */
	public static function make(string $folder, string $version): string
		{
		$files = [];
		$it    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));

		foreach ($it as $f)
			{
			$rel = str_replace('\\', '/', substr($f->getPathname(), strlen($folder) + 1));

			if ($f->isFile() && $rel !== self::PATH)
				{
				$files[$rel] = (string) hash_file('sha256', $f->getPathname());
				}
			}

		ksort($files, SORT_STRING);

		return json_encode(['version' => $version, 'files' => $files], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		}

	/** @throws \RuntimeException when the text is not such a list */
	public static function read(string $json): self
		{
		$in = strlen($json) > self::MAX_BYTES ? null : json_decode($json, true, 4);

		if (!is_array($in) || !is_string($in['version'] ?? null) || preg_match('/\A\d{1,4}\.\d{1,4}\.\d{1,4}\z/', $in['version']) !== 1
			|| !is_array($in['files'] ?? null) || $in['files'] === [] || count($in['files']) > self::MAX_FILES)
			{
			throw new \RuntimeException('core/files.json is not a list of shipped files.');
			}

		foreach ($in['files'] as $rel => $sha)
			{
			if (!self::isSafe((string) $rel) || !is_string($sha) || preg_match('/\A[0-9a-f]{64}\z/', $sha) !== 1)
				{
				throw new \RuntimeException('core/files.json holds a line that is not a shipped file.');
				}
			}

		return new self($in['version'], $in['files']);
		}

	/** The list of the release this site runs, or null for a copy without one (taken from Git). */
	public static function ofSite(string $basePath): ?self
		{
		$path = $basePath . '/' . self::PATH;

		return is_file($path) ? self::read((string) file_get_contents($path)) : null;
		}

	/** A plain path inside the site's folder: no step up, no drive, no hidden end. */
	public static function isSafe(string $rel): bool
		{
		if (preg_match('~\A[A-Za-z0-9._@+/-]{1,240}\z~', $rel) !== 1)
			{
			return false;
			}

		foreach (explode('/', $rel) as $part)
			{
			if ($part === '' || $part === '.' || $part === '..' || str_ends_with($part, '.'))
				{
				return false;
				}
			}

		return true;
		}

	/** @return array{changed:list<string>,missing:list<string>} this site's shipped files that are not as they were shipped */
	public function against(string $basePath): array
		{
		$out = ['changed' => [], 'missing' => []];

		foreach ($this->files as $rel => $sha)
			{
			$path = $basePath . '/' . $rel;

			if (!is_file($path))
				{
				$out['missing'][] = $rel;
				}
			elseif (!hash_equals($sha, (string) hash_file('sha256', $path)))
				{
				$out['changed'][] = $rel;
				}
			}

		return $out;
		}

	/** @return list<string> what this release shipped and $newer does not */
	public function droppedBy(self $newer): array
		{
		return array_values(array_map('strval', array_keys(array_diff_key($this->files, $newer->files))));
		}
	}
