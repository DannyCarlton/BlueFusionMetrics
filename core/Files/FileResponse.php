<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Http\ByteRange;
use Bfm\Core\Http\Response;
use Bfm\Core\Http\SecurityHeaders;

/**
 * The response for a file (C4 §7). Every one carries:
 *
 *   Content-Type             from the fixed map, never the uploader's
 *   X-Content-Type-Options   nosniff: the browser may not guess another kind
 *   Content-Security-Policy  sandbox; default-src 'none' (SecurityHeaders
 *                            keeps it instead of the site's)
 *   Cross-Origin-Resource-Policy  same-origin: another site cannot embed it
 *   Cache-Control            private, no-cache: never kept by a shared
 *                            cache; the browser asks again each time, so a
 *                            person who lost access stops getting it
 *   ETag                     from the SHA-256; a matching If-None-Match
 *                            answers 304 with no body
 *   Content-Disposition      inline for redrawn pictures, audio, video and
 *                            thumbnails (Q13 B), attachment for everything
 *                            else; the cleaned name both plain (filename)
 *                            and exactly (filename*, RFC 6266)
 *   Accept-Ranges            bytes: one range per request (ByteRange), 206;
 *                            several, or If-Range not matching, the whole
 *                            file, 200; past the end, 416
 *
 * Pure apart from reading the request's headers given to it: tested in
 * bin/c4-selftest.php (section Y) without a web server.
 */
final class FileResponse
	{
	public static function make(FileSend $f, ?string $range = null, ?string $ifRange = null, ?string $ifNoneMatch = null): Response
		{
		$headers = [
			'Content-Type'                 => $f->type,
			'X-Content-Type-Options'       => 'nosniff',
			'Content-Security-Policy'      => SecurityHeaders::FILE_CSP,
			'Cross-Origin-Resource-Policy' => 'same-origin',
			'Cache-Control'                => 'private, no-cache',
			'ETag'                         => $f->etag,
			'Accept-Ranges'                => 'bytes',
			'Content-Disposition'          => self::disposition($f->inline, $f->name),
			];

		if ($ifNoneMatch !== null && self::matches($ifNoneMatch, $f->etag))
			{
			return Response::bare(304, array_intersect_key($headers, array_flip(['ETag', 'Cache-Control', 'Content-Security-Policy', 'X-Content-Type-Options', 'Cross-Origin-Resource-Policy'])));
			}

		// If-Range: the part asked for is only good for the version the
		// browser has; otherwise send it all.
		if ($range !== null && $ifRange !== null && trim($ifRange) !== $f->etag)
			{
			$range = null;
			}

		$part = ByteRange::parse($range, $f->size);

		if ($part === false)
			{
			return Response::bare(416, $headers + ['Content-Range' => 'bytes */' . $f->size, 'Content-Length' => '0']);
			}

		if ($part === null)
			{
			return Response::file($f->path, 0, $f->size, $headers);
			}

		[$first, $last] = $part;

		return Response::file($f->path, $first, $last - $first + 1, $headers + ['Content-Range' => "bytes {$first}-{$last}/{$f->size}"], 206);
		}

	/**
	 * "attachment; filename="Plan _ 3.pdf"; filename*=UTF-8''Plan%20%E2%80%93%203.pdf".
	 * The plain name keeps printable ASCII only, quotes and backslashes made
	 * "_", so no name can break out of the header; the exact name follows,
	 * percent-encoded, for every current browser.
	 */
	public static function disposition(bool $inline, string $name): string
		{
		$name  = (string) preg_replace('/[\x00-\x1f\x7f]/u', '', $name);
		// One "_" per letter, not per byte (/u); a name FileName::clean let
		// through is valid UTF-8.
		$plain = (string) preg_replace('/[^\x20-\x7e]/u', '_', $name);
		$plain = str_replace(['"', '\\'], '_', $plain);

		// Nothing readable left before the ending ("____.jpg"): "file.jpg".
		if (trim((string) pathinfo($plain, PATHINFO_FILENAME), '_ .') === '')
			{
			$ending = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
			$plain  = 'file' . (preg_match('/\A[a-z0-9]{1,20}\z/', $ending) === 1 ? '.' . $ending : '');
			}

		if ($name === '')
			{
			$name = $plain;
			}

		return ($inline ? 'inline' : 'attachment') . '; filename="' . $plain . '"; filename*=UTF-8\'\'' . rawurlencode($name);
		}

	/** If-None-Match: "*", or a list of tags (weak ones compared by their value). */
	private static function matches(string $header, string $etag): bool
		{
		$header = trim($header);

		if ($header === '*')
			{
			return true;
			}

		foreach (explode(',', $header) as $tag)
			{
			$tag = trim($tag);

			if (str_starts_with($tag, 'W/'))
				{
				$tag = substr($tag, 2);
				}

			if ($tag === $etag)
				{
				return true;
				}
			}

		return false;
		}
	}
