<?php
declare(strict_types=1);

/**
 * C4 self-test, section Y: sending a file (C4-BUILDPLAN.md section 7;
 * build step 9), without a web server or a database. Included by
 * bin/c4-selftest.php, which supplies $check(name, ok, detail).
 *
 *   ByteRange: one range (all three forms), several (whole file), not
 *     understood (whole file), past the end (416), the last bytes of a
 *     small file
 *   FileResponse: every header the plan names; inline and attachment;
 *     206 with Content-Range; 416; If-Range not matching; 304 for a
 *     matching If-None-Match; the body is the file, never read into memory
 *   disposition: plain and exact names, quotes and backslashes, a name of
 *     only non-ASCII letters, control characters
 *   SecurityHeaders keeps a file's policy and replaces any other
 *   copyFileTo() writes exactly the part asked for; send() for HEAD
 *     writes no body
 */

use Bfm\Core\Files\FileResponse;
use Bfm\Core\Files\FileSend;
use Bfm\Core\Http\ByteRange;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Http\SecurityHeaders;

(static function () use ($check): void
	{
	// ------------------------------------------------------- ByteRange

	$check('Y range: none sends the whole file', ByteRange::parse(null, 1000) === null);
	$check('Y range: bytes=0-499', ByteRange::parse('bytes=0-499', 1000) === [0, 499]);
	$check('Y range: bytes=500- to the end', ByteRange::parse('bytes=500-', 1000) === [500, 999]);
	$check('Y range: bytes=-200 the last 200', ByteRange::parse('bytes=-200', 1000) === [800, 999]);
	$check('Y range: the last 5000 of 1000 is all of it', ByteRange::parse('bytes=-5000', 1000) === [0, 999]);
	$check('Y range: an end past the file is cut to it', ByteRange::parse('bytes=900-5000', 1000) === [900, 999]);
	$check('Y range: spaces and letter case allowed', ByteRange::parse(' Bytes = 10 - 19 ', 1000) === [10, 19]);
	$check('Y range: several ranges send the whole file', ByteRange::parse('bytes=0-1,5-9', 1000) === null);
	$check('Y range: another unit is ignored', ByteRange::parse('items=0-1', 1000) === null);
	$check('Y range: nonsense is ignored', ByteRange::parse('bytes=a-b', 1000) === null && ByteRange::parse('bytes=-', 1000) === null
		&& ByteRange::parse('bytes=5-2', 1000) === null && ByteRange::parse('bytes=' . str_repeat('9', 30) . '-', 1000) === null);
	$check('Y range: a start past the end is 416', ByteRange::parse('bytes=1000-', 1000) === false && ByteRange::parse('bytes=5000-6000', 1000) === false);
	$check('Y range: bytes=-0 is 416', ByteRange::parse('bytes=-0', 1000) === false);
	$check('Y range: the last byte alone', ByteRange::parse('bytes=999-999', 1000) === [999, 999]);

	// ---------------------------------------------------- FileResponse

	$dir  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-send-' . bin2hex(random_bytes(5));
	mkdir($dir, 0770, true);
	$path = $dir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
	$data = '';

	// About 180 KB: more than two of send()'s 64 KB pieces.
	for ($i = 0; $i < 30000; $i++)
		{
		$data .= sprintf('%05d|', $i);
		}

	file_put_contents($path, $data);
	$size = strlen($data);

	try
		{
		$etag = '"' . str_repeat('ab', 20) . '"';
		$pdf  = new FileSend($path, $size, 'application/pdf', 'Worksheet 3.pdf', false, $etag, 7);
		$mp4  = new FileSend($path, $size, 'video/mp4', 'Lesson.mp4', true, $etag, 7);

		$r = FileResponse::make($pdf);
		$h = $r->headers();
		$check('Y whole file: 200, the file as the body, not read into memory', $r->status === 200 && $r->body() === ''
			&& $r->bodyFile() === ['path' => $path, 'offset' => 0, 'length' => $size]);
		$check('Y Content-Type from the map', ($h['Content-Type'] ?? '') === 'application/pdf');
		$check('Y Content-Length is the file\'s size', ($h['Content-Length'] ?? '') === (string) $size);
		$check('Y nosniff', ($h['X-Content-Type-Options'] ?? '') === 'nosniff');
		$check('Y sandbox policy', ($h['Content-Security-Policy'] ?? '') === "sandbox; default-src 'none'" && SecurityHeaders::FILE_CSP === "sandbox; default-src 'none'");
		$check('Y same-origin resource policy', ($h['Cross-Origin-Resource-Policy'] ?? '') === 'same-origin');
		$check('Y private, never kept by a shared cache', ($h['Cache-Control'] ?? '') === 'private, no-cache');
		$check('Y ETag', ($h['ETag'] ?? '') === $etag);
		$check('Y Accept-Ranges', ($h['Accept-Ranges'] ?? '') === 'bytes');
		$check('Y a PDF is an attachment, with its name', ($h['Content-Disposition'] ?? '') === "attachment; filename=\"Worksheet 3.pdf\"; filename*=UTF-8''Worksheet%203.pdf", $h['Content-Disposition'] ?? '');
		$check('Y a video is inline', str_starts_with(FileResponse::make($mp4)->headers()['Content-Disposition'] ?? '', 'inline; '));

		$r = FileResponse::make($mp4, 'bytes=10-19');
		$check('Y one range: 206, Content-Range, Content-Length 10, the part', $r->status === 206
			&& ($r->headers()['Content-Range'] ?? '') === "bytes 10-19/{$size}" && ($r->headers()['Content-Length'] ?? '') === '10'
			&& $r->bodyFile() === ['path' => $path, 'offset' => 10, 'length' => 10]);
		$r = FileResponse::make($mp4, 'bytes=0-1,5-9');
		$check('Y several ranges: 200, the whole file', $r->status === 200 && $r->bodyFile()['length'] === $size && !isset($r->headers()['Content-Range']));
		$r = FileResponse::make($mp4, "bytes={$size}-");
		$check('Y past the end: 416, Content-Range bytes */size, no body', $r->status === 416 && ($r->headers()['Content-Range'] ?? '') === "bytes */{$size}"
			&& $r->bodyFile() === null && $r->body() === '');
		$r = FileResponse::make($mp4, 'bytes=10-19', '"something else"');
		$check('Y If-Range not matching: the whole file', $r->status === 200 && $r->bodyFile()['length'] === $size);
		$r = FileResponse::make($mp4, 'bytes=10-19', $etag);
		$check('Y If-Range matching: the part', $r->status === 206);
		$r = FileResponse::make($pdf, null, null, $etag);
		$check('Y If-None-Match matching: 304, no body, ETag kept', $r->status === 304 && $r->bodyFile() === null && ($r->headers()['ETag'] ?? '') === $etag
			&& !isset($r->headers()['Content-Disposition']));
		$check('Y If-None-Match in a list, or weak: 304', FileResponse::make($pdf, null, null, '"x", W/' . $etag)->status === 304
			&& FileResponse::make($pdf, null, null, '*')->status === 304);
		$check('Y If-None-Match not matching: 200', FileResponse::make($pdf, null, null, '"x"')->status === 200);

		// ------------------------------------------------- disposition

		$check('Y name: plain and exact', FileResponse::disposition(false, 'Plan – 3.pdf') === "attachment; filename=\"Plan _ 3.pdf\"; filename*=UTF-8''Plan%20%E2%80%93%203.pdf");
		$d = FileResponse::disposition(false, 'a"b\\c;d.txt');
		$check('Y name: a quote or backslash cannot end the plain name', str_contains($d, 'filename="a_b_c;d.txt"') && str_contains($d, "filename*=UTF-8''a%22b%5Cc%3Bd.txt"), $d);
		$d = FileResponse::disposition(true, 'Фото.jpg');
		$check('Y name: only non-ASCII letters: plain "file.jpg", exact kept', str_starts_with($d, 'inline; filename="file.jpg"') && str_contains($d, "filename*=UTF-8''%D0%A4%D0%BE%D1%82%D0%BE.jpg"), $d);
		$d = FileResponse::disposition(false, "bad\r\nX-Evil: 1.txt");
		$check('Y name: no line break can reach the header', !str_contains($d, "\r") && !str_contains($d, "\n"), $d);

		// --------------------------------------------- SecurityHeaders

		$mw   = new SecurityHeaders();
		$req  = new Request('GET', '/x', [], [], [], [], 'https://example.test');
		$kept = $mw->process($req, static fn (): Response => FileResponse::make($pdf));
		$check('Y SecurityHeaders keeps a file\'s policy', ($kept->headers()['Content-Security-Policy'] ?? '') === SecurityHeaders::FILE_CSP);
		$check('Y and the file body with it', $kept->bodyFile() !== null);
		$loose = $mw->process($req, static fn (): Response => Response::html('x')->withHeader('Content-Security-Policy', "default-src *"));
		$check('Y and replaces a looser one a page set', ($loose->headers()['Content-Security-Policy'] ?? '') === SecurityHeaders::headers()['Content-Security-Policy']);

		// ------------------------------------------------------- send()

		$mem = fopen('php://memory', 'w+b');
		$n   = FileResponse::make($mp4, 'bytes=5-14')->copyFileTo($mem);
		rewind($mem);
		$out = (string) stream_get_contents($mem);
		fclose($mem);
		$check('Y the body written is exactly the part asked for', $n === 10 && $out === substr($data, 5, 10), var_export($out, true));

		$mem = fopen('php://memory', 'w+b');
		$n   = FileResponse::make($pdf)->copyFileTo($mem);
		rewind($mem);
		$check('Y and the whole file, across several 64 KB pieces when large', $n === $size && stream_get_contents($mem) === $data);
		fclose($mem);

		ob_start();
		FileResponse::make($pdf)->send(true);
		$check('Y send(): HEAD sends no body', (string) ob_get_clean() === '');
		}
	finally
		{
		@unlink($path);
		@rmdir($dir);
		}
	})();
