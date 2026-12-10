<?php
declare(strict_types=1);

/**
 * C4 self-test, sections N, L, T, X, E, P, I, H: the intake (C4-BUILDPLAN.md
 * §4, step 5). Included by bin/c4-selftest.php, which supplies
 * $check(name, ok, detail).
 *
 *   N  FileName::clean
 *   L  FileLimits
 *   T  FileStorage: placement (inside public, links), storing, work folders
 *   X  ContentSniffer: content that is a risky kind whatever its name
 *   E  ExifReader: orientation and location in JPEG and PNG
 *   P  PictureRedraw: turned upright, location gone, thumbnails, alpha
 *   I  FileIntake: every check code, P-5 to P-8, scanner, site total, store
 *   H  PostSizeGuard (only where the package's Request class is loaded)
 */

use Bfm\Core\Files\CheckedUpload;
use Bfm\Core\Files\ContentCheck;
use Bfm\Core\Files\ContentSniffer;
use Bfm\Core\Files\FileIntake;
use Bfm\Core\Files\FileKindRules;
use Bfm\Core\Files\FileLimits;
use Bfm\Core\Files\FileName;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\PictureRedraw;
use Bfm\Core\Files\Read\BoxReader;
use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\ExifReader;
use Bfm\Core\Files\Scan\NoScanner;
use Bfm\Core\Files\UploadRefused;

require_once dirname(__DIR__) . '/tests/C4Fixtures.php';
require_once dirname(__DIR__) . '/tests/C4PretendScanner.php';

// Warnings and notices become failures, except where the code silences them with @.
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool
	{
	if ((error_reporting() & $no) === 0)
		{
		return false;
		}

	throw new \ErrorException($msg, 0, $no, $file, $line);
	});

// ------------------------------------------------------------- setup

$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-intake-' . bin2hex(random_bytes(6));
$pkg  = $base . DIRECTORY_SEPARATOR . 'pkg';
mkdir($pkg . DIRECTORY_SEPARATOR . 'public', 0770, true);
mkdir($pkg . DIRECTORY_SEPARATOR . 'storage', 0770, true);

$rmTree = static function (string $dir) use (&$rmTree): void
	{
	if (is_link($dir) || (is_file($dir)))
		{
		@unlink($dir);
		return;
		}

	if (!is_dir($dir))
		{
		return;
		}

	// A Windows junction reports as a folder: remove the junction, never its target's files.
	if (DIRECTORY_SEPARATOR === '\\' && realpath($dir) !== false && strcasecmp(realpath($dir), $dir) !== 0 && @rmdir($dir))
		{
		return;
		}

	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			$rmTree($dir . DIRECTORY_SEPARATOR . $f);
			}
		}

	@rmdir($dir);
	};

$storeRoot = $pkg . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'files';
$storage   = new FileStorage($storeRoot, $pkg . DIRECTORY_SEPARATOR . 'public');
$storage->checkPlacement();

$tmpFile = static function (string $bytes) use ($base): string
	{
	$p = $base . DIRECTORY_SEPARATOR . 'in-' . bin2hex(random_bytes(4));
	file_put_contents($p, $bytes);

	return $p;
	};

$intake = static function (array $rows = [], $scanner = null, int $max = 26214400, ?Closure $space = null, ?int $pixels = null) use ($storage): FileIntake
	{
	return new FileIntake(new FileKindRules($rows), $storage, $scanner ?? new NoScanner(), $max, $space, $pixels);
	};

/** Runs one file through the intake: a CheckedUpload, or the refusal text. */
$try = static function (string $bytes, string $name, ?FileIntake $in = null) use ($intake, $tmpFile)
	{
	$in ??= $intake();
	$p  = $tmpFile($bytes);

	try
		{
		return $in->checkLocal($p, $name);
		}
	catch (UploadRefused $e)
		{
		return $e->getMessage();
		}
	finally
		{
		@unlink($p);
		}
	};

$ok = static function ($r) use ($intake): bool
	{
	if ($r instanceof CheckedUpload)
		{
		$intake()->discard($r);
		return true;
		}

	return false;
	};

$says = static fn ($r, string $part): bool => is_string($r) && str_contains($r, $part);

$workDirs = static fn (): int => count(glob($storeRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*') ?: []);

// ------------------------------------------------------------------ N

$check('N folder parts removed (Windows)', FileName::clean('C:\\Users\\anna\\homework.pdf') === 'homework.pdf');
$check('N folder parts removed (Unix)', FileName::clean('../../etc/passwd.txt') === 'passwd.txt');
$check('N direction-reversing character removed', FileName::clean("invoice\u{202E}fdp.exe") === 'invoicefdp.exe');
$check('N invisible characters removed', FileName::clean("re\u{200B}port\u{FEFF}.pdf") === 'report.pdf');
$check('N control characters removed', FileName::clean("a\x00b\x1Fc\x7F.txt") === 'abc.txt');
$check('N trailing dots and spaces removed', FileName::clean('game.exe. . ') === 'game.exe');
$check('N spaces collapsed', FileName::clean("  my\u{00A0}\u{00A0}notes .txt") === 'my notes .txt');
$check('N not UTF-8 made safe', mb_check_encoding(FileName::clean("caf\xE9.txt"), 'UTF-8'));
$check('N composed form', !class_exists(Normalizer::class) || FileName::clean("cafe\u{0301}.txt") === "caf\u{00E9}.txt");
$long = FileName::clean(str_repeat('a', 400) . '.pdf');
$check('N long name cut, ending kept', mb_strlen($long) === 255 && str_ends_with($long, '.pdf'));
$check('N empty becomes "file"', FileName::clean(" \u{200B} ") === 'file' && FileName::clean('...') === 'file');

// ------------------------------------------------------------------ L

$check('L iniBytes', FileLimits::iniBytes('8M') === 8388608 && FileLimits::iniBytes('512K') === 524288 && FileLimits::iniBytes('2G') === 2147483648 && FileLimits::iniBytes('100') === 100 && FileLimits::iniBytes('-1') === -1);
$check('L words', FileLimits::words(8388608) === '8 MB' && FileLimits::words(1572864) === '1.5 MB' && FileLimits::words(500) === '1 KB' && FileLimits::words(2147483648) === '2 GB');
$check('L max bytes never above PHP', FileLimits::maxBytes(10000) <= FileLimits::phpMaxBytes());
$check('L max pixels positive', FileLimits::maxPixels() > 1000000, (string) FileLimits::maxPixels());

// ------------------------------------------------------------------ T

$pub = $pkg . DIRECTORY_SEPARATOR . 'public';
$check('T storage beside public is fine', FileStorage::placementProblem($storeRoot, $pub) === null);
mkdir($pub . DIRECTORY_SEPARATOR . 'up', 0770);
$check('T storage inside public refused', str_contains((string) FileStorage::placementProblem($pub . DIRECTORY_SEPARATOR . 'up', $pub), 'inside'));
$check('T storage that is public refused', FileStorage::placementProblem($pub, $pub) !== null);
$check('T public inside storage refused', FileStorage::placementProblem($pkg, $pub) !== null);
$check('T missing storage refused', FileStorage::placementProblem($pkg . DIRECTORY_SEPARATOR . 'nope', $pub) !== null);
$check('T different letter case on Windows', DIRECTORY_SEPARATOR !== '\\' || FileStorage::placementProblem(strtoupper($pub) . DIRECTORY_SEPARATOR . 'up', $pub) !== null);

// a link from outside into public: the real path gives it away
$link = $pkg . DIRECTORY_SEPARATOR . 'innocent';

if (DIRECTORY_SEPARATOR === '\\')
	{
	exec('mklink /J ' . escapeshellarg($link) . ' ' . escapeshellarg($pub . DIRECTORY_SEPARATOR . 'up') . ' 2>&1', $out, $code);
	$made = $code === 0;
	}
else
	{
	$made = @symlink($pub . DIRECTORY_SEPARATOR . 'up', $link);
	}

$check('T a link (junction on Windows) into public refused', $made && FileStorage::placementProblem($link, $pub) !== null, $made ? '' : 'could not make the link');
$rmTree($link);

$check('T deny-all .htaccess written', is_file($storeRoot . DIRECTORY_SEPARATOR . '.htaccess') && str_contains((string) file_get_contents($storeRoot . DIRECTORY_SEPARATOR . '.htaccess'), 'Require all denied'));

$bad = new FileStorage($pub . DIRECTORY_SEPARATOR . 'up', $pub);
$threw = false;

try
	{
	$bad->checkPlacement();
	}
catch (RuntimeException $e)
	{
	$threw = str_contains($e->getMessage(), 'inside the public folder') && str_contains($e->getMessage(), (string) realpath($pub));
	}

$check('T checkPlacement stops the site, naming the public folder', $threw);

$src  = $tmpFile('stored content');
$blob = $storage->store($src, 7);
$path = $storage->path(7, $blob['name']);
$check('T stored under a 32-character random name', preg_match(FileStorage::NAME, $blob['name']) === 1 && !file_exists($src));
$check('T two levels of folders', str_ends_with($path, DIRECTORY_SEPARATOR . '7' . DIRECTORY_SEPARATOR . substr($blob['name'], 0, 2) . DIRECTORY_SEPARATOR . substr($blob['name'], 2, 2) . DIRECTORY_SEPARATOR . $blob['name']));
$check('T size and SHA-256 recorded', $blob['size'] === 14 && $blob['sha256'] === hash('sha256', 'stored content', true));
$check('T delete', $storage->delete(7, $blob['name']) && !is_file($path) && $storage->delete(7, $blob['name']));
$check('T a name that is not a stored name refused', (static function () use ($storage): bool
	{
	try
		{
		$storage->path(7, '../../config');
		return false;
		}
	catch (InvalidArgumentException)
		{
		return true;
		}
	})());
$w = $storage->newWorkDir();
file_put_contents($w . DIRECTORY_SEPARATOR . 'x', 'x');
$storage->removeWorkDir($pub);
$check('T removeWorkDir touches only work folders', is_dir($pub));
$storage->removeWorkDir($w);
$check('T removeWorkDir removes its folder', !is_dir($w));

// ------------------------------------------------------------------ X

$sniff = static function (string $bytes) use ($tmpFile): string
	{
	$p = $tmpFile($bytes);
	$k = ContentSniffer::riskyKind($p);
	@unlink($p);

	return $k;
	};

$check('X Windows program', $sniff("MZ\x90\0" . str_repeat("\0", 100)) === 'exe');
$check('X Linux program', $sniff("\x7FELF" . str_repeat("\0", 60)) === 'exe');
$check('X Mac program', $sniff("\xCF\xFA\xED\xFE" . str_repeat("\0", 60)) === 'app');
$check('X script', $sniff("#!/bin/sh\nrm -rf ~\n") === 'sh');
$check('X web page', $sniff("\xEF\xBB\xBF  <!DOCTYPE html><html><script>x</script>") === 'html');
$check('X web page in UTF-16', $sniff("\xFF\xFE" . mb_convert_encoding('<html><body>x</body></html>', 'UTF-16LE', 'UTF-8')) === 'html');
$check('X SVG', $sniff('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>x</script></svg>') === 'svg');
// (not a real web shell: Windows Defender removes test files that look like one)
$check('X PHP', $sniff("GIF89a<?php echo 'lesson'; ?>") === 'php');
$check('X shortcut', $sniff("L\0\0\0\x01\x14\x02\0" . str_repeat("\0", 60)) === 'lnk');
$check('X disk image', $sniff(str_repeat("\0", 32769) . 'CD001' . str_repeat("\0", 100)) === 'iso');
$check('X installer (by its class id)', $sniff(C4Fixtures::cfb(['Data' => 'x'], [], ['' => '000C1084-0000-0000-C000-000000000046'])['bytes']) === 'msi');
$check('X Office macros in a container', $sniff(C4Fixtures::cfb(['Macros/VBA/dir' => 'x'])['bytes']) === 'docm');
$check('X Java program in a ZIP', $sniff(C4Fixtures::zip([['name' => 'META-INF/MANIFEST.MF', 'data' => 'Main-Class: X']])) === 'jar');
$check('X drawing data is nothing', $sniff('AC1027' . str_repeat("\x01\x02", 500)) === '');
$check('X plain text is nothing', $sniff("Lesson 1\nRead chapter 2.\n") === '');

// ------------------------------------------------------------------ E

$exif = static fn (string $bytes): array => ExifReader::read(ByteSource::bytes($bytes));
$jpeg = C4Fixtures::picture('jpeg', 200, 100);

$check('E plain JPEG: upright, no location', $exif($jpeg) === ['orientation' => 1, 'gps' => false]);
// E2 6d finding 25: TIFF and Photoshop files, location only.
$check('E TIFF: location found (both byte orders), none when the GPS list has no place',
	$exif(C4Fixtures::tiff(true))['gps'] && $exif(C4Fixtures::tiff(true, false))['gps'] && !$exif(C4Fixtures::tiff(false))['gps']);
$check('E Photoshop: location found in its XMP and in its EXIF, none otherwise',
	$exif(C4Fixtures::psd(true))['gps'] && $exif(C4Fixtures::psd(true, true))['gps'] && !$exif(C4Fixtures::psd(false)) ['gps'] && !$exif(C4Fixtures::psd(false, true))['gps']);
$check('E a cut-off TIFF or Photoshop file: no location, no error', !$exif(substr(C4Fixtures::tiff(true), 0, 20))['gps'] && !$exif(substr(C4Fixtures::psd(true), 0, 40))['gps']);
$check('E orientation 6 read', $exif(C4Fixtures::withSegment($jpeg, C4Fixtures::exif(6, false)))['orientation'] === 6);
$check('E location found', $exif(C4Fixtures::withSegment($jpeg, C4Fixtures::exif(1, true)))['gps']);
$check('E location in JPEG XMP found', $exif(C4Fixtures::withSegment($jpeg, "\xFF\xE1" . pack('n', 2 + 29 + 40) . "http://ns.adobe.com/xap/1.0/\0" . str_pad('<exif:GPSLatitude>40N</exif:GPSLatitude>', 40)))['gps']);
$png  = C4Fixtures::picture('png', 50, 50);
$tiff = substr(C4Fixtures::exif(8, true), 4 + 6);
$pngX = substr($png, 0, 33) . pack('N', strlen($tiff)) . 'eXIf' . $tiff . pack('N', crc32('eXIf' . $tiff)) . substr($png, 33);
$check('E PNG eXIf read', $exif($pngX) === ['orientation' => 8, 'gps' => true]);
$check('E damaged EXIF is upright, no location', $exif(C4Fixtures::withSegment($jpeg, "\xFF\xE1\x00\x10Exif\0\0IIjunkjunk"))['orientation'] === 1);
$check('E not a picture', $exif('hello') === ['orientation' => 1, 'gps' => false]);

// ------------------------------------------------------------------ P

$redraw = static function (string $bytes, string $which, int $pixels = 50000000) use ($base): array
	{
	$in  = $base . DIRECTORY_SEPARATOR . 'p-in';
	$out = $base . DIRECTORY_SEPARATOR . 'p-out';
	$th  = $base . DIRECTORY_SEPARATOR . 'p-thumb';
	@unlink($out);
	@unlink($th);
	file_put_contents($in, $bytes);
	$r = PictureRedraw::run($in, $which, $out, $th, $pixels);
	$r['out']   = is_file($out) ? (string) file_get_contents($out) : '';
	$r['thumb'] = is_file($th) ? (string) file_get_contents($th) : '';

	return $r;
	};

$turned = C4Fixtures::withSegment($jpeg, C4Fixtures::exif(6, true));
$r = $redraw($turned, 'jpeg');
$size = getimagesizefromstring($r['out']);
$check('P JPEG redrawn', $r['state'] === 'redrawn' && $size[2] === IMAGETYPE_JPEG);
$check('P turned upright (200x100, orientation 6, becomes 100x200)', $r['width'] === 100 && $r['height'] === 200 && $size[0] === 100 && $size[1] === 200);
$check('P location found in the upload', $r['gps']);
$check('P no EXIF left in the redrawn copy', !str_contains($r['out'], 'Exif') && $exif($r['out']) === ['orientation' => 1, 'gps' => false]);
$im = imagecreatefromstring($r['out']);
$top = imagecolorsforindex($im, imagecolorat($im, 50, 10));
$check('P the right way round (red on top after a quarter turn clockwise)', $top['red'] > 200 && $top['blue'] < 60, json_encode($top));

$r = $redraw(C4Fixtures::picture('jpeg', 1000, 500), 'jpeg');
$t = getimagesizefromstring($r['thumb']);
$check('P thumbnail 400 on the long side', $r['thumbType'] === 'image/jpeg' && $t[0] === 400 && $t[1] === 200);
$r = $redraw(C4Fixtures::picture('jpeg', 300, 200), 'jpeg');
$check('P no thumbnail for a small picture', $r['thumbType'] === '' && $r['thumb'] === '');

$r = $redraw(C4Fixtures::picture('png', 800, 800, true), 'png');
$im = imagecreatefromstring($r['out']);
$check('P PNG transparency kept', $r['state'] === 'redrawn' && (imagecolorat($im, 0, 0) >> 24) === 127);
$im = imagecreatefromstring($r['thumb']);
$check('P PNG thumbnail keeps transparency', $r['thumbType'] === 'image/png' && (imagecolorat($im, 0, 0) >> 24) === 127);

$r = $redraw(C4Fixtures::picture('gif', 500, 300), 'gif');
$check('P GIF redrawn, thumbnail as PNG', $r['state'] === 'redrawn' && getimagesizefromstring($r['out'])[2] === IMAGETYPE_GIF && $r['thumbType'] === 'image/png');
$r = $redraw(C4Fixtures::picture('webp', 500, 300), 'webp');
$check('P WebP redrawn', $r['state'] === 'redrawn' && getimagesizefromstring($r['out'])[2] === IMAGETYPE_WEBP && $r['thumbType'] === 'image/webp');

$r = $redraw(C4Fixtures::picture('jpeg', 1000, 1000), 'jpeg', 999999);
$check('P too large to redraw: nothing written', $r['state'] === 'too-large' && $r['out'] === '');
$r = $redraw(substr($png, 0, 60), 'png');
$check('P unreadable picture: nothing written', $r['state'] === 'unreadable' && $r['out'] === '', $r['state']);

// ------------------------------------------------------------------ I

// size and name
$check('I empty file refused', $says($try('', 'a.txt'), 'empty'));
$check('I over the largest size refused', $says($try(str_repeat('a', 2000), 'a.txt', $intake([], null, 1000)), 'largest this site accepts'));
$check('I refused name refused', $says($try('<?php', 'shell.php'), 'never accepted'));
$check('I unknown ending refused', $says($try('x', 'a.xyz'), 'not accepted on this site'));
$check('I work folder removed after a refusal', $workDirs() === 0, (string) $workDirs());

// text
$r = $try("Name,Age\nAnna,9\n", 'class.csv');
$check('I UTF-8 CSV accepted', $r instanceof CheckedUpload && $r->type === 'text/csv' && $r->show === 'download');
$ok($r);
$check('I Excel-style 8-bit CSV accepted', $ok($try("Caf\xE9,3\r\n", 'menu.csv')));
$check('I UTF-16 text accepted', $ok($try("\xFF\xFE" . mb_convert_encoding("Hello\r\n", 'UTF-16LE', 'UTF-8'), 'note.txt')));
$check('I NUL bytes in text refused', is_string($try("abc\0def", 'a.txt')));
$check('I a PNG named .txt refused, saying so', $says($try($png, 'notes.txt'), 'contains a PNG picture'));
$check('I calendar accepted', $ok($try("BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n", 'term.ics')));
$check('I text named .ics refused', is_string($try("Not a calendar\n", 'term.ics')));

// PDF and pictures
$check('I PDF accepted', $ok($try("%PDF-1.7\n1 0 obj\n", 'worksheet.pdf')));
$check('I a JPEG named .pdf refused', $says($try($jpeg, 'worksheet.pdf'), 'contains a JPEG picture'));
$check('I a PDF named .jpg refused', $says($try("%PDF-1.7\n", 'photo.jpg'), 'contains a PDF'));
$check('I a PNG named .jpg refused', $says($try($png, 'photo.jpg'), 'contains a PNG picture'));

$r = $try($turned, 'IMG_0001.JPG');
$check('I photo: redrawn copy is what people get', $r instanceof CheckedUpload && $r->mainPath !== $r->originalPath && $r->originalPath !== null && $r->show === 'picture' && !$r->originalsOnly);
$check('I photo: location found, none in the copy', $r instanceof CheckedUpload && $r->locationFound && !str_contains((string) file_get_contents($r->mainPath), 'Exif'));
$check('I photo: no notice (P-1)', $r instanceof CheckedUpload && $r->notices === []);
$check('I photo: size known', $r instanceof CheckedUpload && $r->width === 100 && $r->height === 200);
$ok($r);

$r = $try(C4Fixtures::picture('jpeg', 1000, 1000), 'big.jpg', $intake([], null, 26214400, null, 999999));
$check('I picture too large to redraw: kept, download only, originals only, with a notice', $r instanceof CheckedUpload && $r->show === 'download' && $r->originalsOnly && $r->originalPath === null && count($r->notices) === 1);
$ok($r);

// phone pictures and video
$heic = C4Fixtures::ftyp('heic', ['mif1', 'heic']) . C4Fixtures::box('meta', pack('N', 0) . C4Fixtures::box('hdlr', pack('NN', 0, 0) . 'pict' . str_repeat("\0", 13))) . C4Fixtures::box('mdat', 'pixels');
$r = $try($heic, 'IMG_0002.HEIC');
$check('I HEIC accepted: originals only, download, with the location notice', $r instanceof CheckedUpload && $r->originalsOnly && $r->show === 'download' && $says($r->notices[0] ?? null, 'place it was taken'));
$ok($r);
$check('I a JPEG named .heic refused', is_string($try($jpeg, 'x.heic')));

// E2 6d finding 25 (Danny's A): a TIFF or Photoshop file carrying a place is treated like HEIC.
$r = $try(C4Fixtures::tiff(true), 'scan.tif');
$check('I TIFF with a location: originals only, download, location found, with a notice',
	$r instanceof CheckedUpload && $r->originalsOnly && $r->show === 'download' && $r->locationFound && $says($r->notices[0] ?? null, 'cannot be shared by link'),
	is_string($r) ? $r : json_encode($r->notices ?? null));
$ok($r);
$r = $try(C4Fixtures::tiff(false), 'scan.tiff');
$check('I TIFF without one: as before', $r instanceof CheckedUpload && !$r->originalsOnly && !$r->locationFound && $r->notices === [], is_string($r) ? $r : '');
$ok($r);
$r = $try(C4Fixtures::psd(true), 'poster.psd');
$check('I Photoshop file with a location: originals only, with a notice', $r instanceof CheckedUpload && $r->originalsOnly && $r->locationFound && count($r->notices) === 1, is_string($r) ? $r : '');
$ok($r);
$check('I the stored rule: a TIFF or PSD version with a location is an untouched original, one without is not',
	\Bfm\Core\Files\FileVersionStore::isUntouchedOriginal(['ending' => 'tif', 'locationFound' => true, 'originalStoredFileId' => null])
	&& \Bfm\Core\Files\FileVersionStore::isUntouchedOriginal(['ending' => 'psd', 'locationFound' => true, 'originalStoredFileId' => null])
	&& !\Bfm\Core\Files\FileVersionStore::isUntouchedOriginal(['ending' => 'tiff', 'locationFound' => false, 'originalStoredFileId' => null])
	&& !\Bfm\Core\Files\FileVersionStore::isUntouchedOriginal(['ending' => 'pdf', 'locationFound' => true, 'originalStoredFileId' => null]));

$coords = '+40.7128-074.0060/';
$movie  = C4Fixtures::movie(C4Fixtures::box('udta', C4Fixtures::box("\xA9xyz", pack('nn', strlen($coords), 0) . $coords)));
$r = $try($movie, 'clip.MOV');
$check('I video: location blanked, no notice', $r instanceof CheckedUpload && $r->locationFound && $r->notices === [] && !str_contains((string) file_get_contents($r->mainPath), $coords) && filesize($r->mainPath) === strlen($movie));
$ok($r);
$r = $try(C4Fixtures::movie('', 'gpmd'), 'gopro.mp4');
$check('I video with a GPS track: kept, with a notice', $r instanceof CheckedUpload && $says($r->notices[0] ?? null, 'place it was recorded'));
$ok($r);
$check('I HEIC named .mp4 refused', is_string($try($heic, 'clip.mp4')));

// Office Open XML
$check('I docx accepted', $ok($try(C4Fixtures::ooxml('word'), 'Lesson.docx')));
$check('I xlsx accepted', $ok($try(C4Fixtures::ooxml('excel'), 'Grades.xlsx')));
$check('I pptx accepted', $ok($try(C4Fixtures::ooxml('powerpoint'), 'Talk.pptx')));
$check('I xlsx named .docx refused', is_string($try(C4Fixtures::ooxml('excel'), 'Lesson.docx')));
$check('I plain ZIP named .docx refused', is_string($try(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']]), 'Lesson.docx')));
$check('I docx with vbaProject.bin refused', $says($try(C4Fixtures::ooxml('word', false, ['word/vbaProject.bin' => 'x']), 'Lesson.docx'), 'macros'));
$check('I macro-enabled main part refused', $says($try(C4Fixtures::ooxml('word', true), 'Lesson.docx'), 'Save it without macros, as .docx'));
$check('I xlsx with an Excel 4.0 macro sheet refused', $says($try(C4Fixtures::ooxml('excel', false, ['xl/macrosheets/sheet1.xml' => '<x/>']), 'Grades.xlsx'), 'macros'));
$check('I docx with macros accepted once the case is added', $ok($try(C4Fixtures::ooxml('word', false, ['word/vbaProject.bin' => 'x']), 'Lesson.docx', $intake(['case:office-macros' => 'added']))));
$check('I docx with a wrapped file refused (P-7 B)', $try(C4Fixtures::ooxml('word', false, ['word/embeddings/oleObject1.bin' => C4Fixtures::packageObject()]), 'Lesson.docx') === ContentCheck::OBJECTS);
$check('I docx with an old equation refused (P-7 B)', $try(C4Fixtures::ooxml('word', false, ['word/embeddings/oleObject1.bin' => C4Fixtures::equationObject()]), 'Lesson.docx') === ContentCheck::OBJECTS);
$check('I docx with an embedded Excel sheet accepted (P-7 B)', $ok($try(C4Fixtures::ooxml('word', false, ['word/embeddings/oleObject1.bin' => C4Fixtures::sheetObject()]), 'Lesson.docx')));
$check('I docx with a wrapped file accepted once the case is added', $ok($try(C4Fixtures::ooxml('word', false, ['word/embeddings/oleObject1.bin' => C4Fixtures::packageObject()]), 'Lesson.docx', $intake(['case:office-objects' => 'added']))));
$check('I locked docx refused (P-5 A)', $try(C4Fixtures::cfb(['EncryptionInfo' => str_repeat("\0", 100), 'EncryptedPackage' => str_repeat("\x11", 5000)])['bytes'], 'Lesson.docx') === ContentCheck::LOCKED);
$check('I docx with a locked entry refused', $try(C4Fixtures::zip([['name' => '[Content_Types].xml', 'data' => 'x', 'flags' => 1]]), 'Lesson.docx') === ContentCheck::LOCKED);

// old Office
$doc = static fn (array $extra = [], int $nFib = 0x00C1, bool $locked = false): string => C4Fixtures::cfb(['WordDocument' => C4Fixtures::wordDocument($nFib, $locked), '1Table' => str_repeat("\0", 100)] + $extra)['bytes'];
$check('I doc accepted', $ok($try($doc(), 'Old.doc')));
$check('I doc with macros refused', $says($try($doc(['Macros/VBA/dir' => 'x']), 'Old.doc'), 'as .docx'));
$check('I Word 95 doc refused (P-6 A)', $try($doc([], 0x0065), 'Old.doc') === ContentCheck::OLD_WORD);
$check('I Word 95 doc accepted with macros added', $ok($try($doc([], 0x0065), 'Old.doc', $intake(['case:office-macros' => 'added']))));
$check('I locked doc refused (P-5 A)', $try($doc([], 0x00C1, true), 'Old.doc') === ContentCheck::LOCKED);
$check('I doc with a wrapped file refused', $try($doc(["ObjectPool/_123/\x01Ole10Native" => 'MZ']), 'Old.doc') === ContentCheck::OBJECTS);
$check('I doc with an embedded sheet accepted', $ok($try($doc(["ObjectPool/_123/\x01CompObj" => 'Excel.Sheet.8', 'ObjectPool/_123/Workbook' => 'x']), 'Old.doc')));
$xlsBytes = static fn (array $sheets, bool $locked = false, array $extra = []): string => C4Fixtures::cfb(['Workbook' => C4Fixtures::workbook($sheets, $locked)] + $extra)['bytes'];
$check('I xls accepted', $ok($try($xlsBytes([0, 0]), 'Old.xls')));
$check('I xls with an Excel 4.0 macro sheet refused', $says($try($xlsBytes([0, 1]), 'Old.xls'), 'as .xlsx'));
$check('I locked xls refused', $try($xlsBytes([0], true), 'Old.xls') === ContentCheck::LOCKED);
$check('I xls named .doc refused', is_string($try($xlsBytes([0]), 'Old.doc')));
$check('I docx named .doc refused', is_string($try(C4Fixtures::ooxml('word'), 'Old.doc')));

// RTF
$check('I RTF accepted', $ok($try('{\\rtf1\\ansi Hello}', 'note.rtf')));
$check('I RTF with an embedded sheet accepted (P-7 B)', $ok($try(C4Fixtures::rtfObject('Excel.Sheet.8'), 'note.rtf')));
$check('I RTF with a wrapped file refused', $try(C4Fixtures::rtfObject('Package'), 'note.rtf') === ContentCheck::OBJECTS);
$check('I RTF with an old equation refused', $try(C4Fixtures::rtfObject('Equation.3'), 'note.rtf') === ContentCheck::OBJECTS);
$check('I RTF with scrambled object data refused', $try(C4Fixtures::rtfObject('Excel.Sheet.8', '{\\*\\x}zz'), 'note.rtf') === ContentCheck::OBJECTS);
$check('I RTF with a wrapped file accepted once the case is added', $ok($try(C4Fixtures::rtfObject('Package'), 'note.rtf', $intake(['case:office-objects' => 'added']))));
$check('I text named .rtf refused', is_string($try('Hello', 'note.rtf')));

// OpenDocument
$check('I odt accepted', $ok($try(C4Fixtures::odf('text'), 'Essay.odt')));
$check('I ods named .odt refused', is_string($try(C4Fixtures::odf('spreadsheet'), 'Essay.odt')));
$check('I odt with Basic macros refused', $says($try(C4Fixtures::odf('text', ['Basic/Standard/Module1.xml' => '<script/>']), 'Essay.odt'), 'macros'));
$check('I odt with only the empty Basic library accepted', $ok($try(C4Fixtures::odf('text', ['Basic/script-lc.xml' => '<x/>', 'Basic/Standard/script-lb.xml' => '<x/>']), 'Essay.odt')));
$check('I locked odt refused', $try(C4Fixtures::zip([['name' => 'mimetype', 'data' => 'application/vnd.oasis.opendocument.text', 'method' => 0], ['name' => 'META-INF/manifest.xml', 'data' => '<manifest:encryption-data/>']]), 'Essay.odt') === ContentCheck::LOCKED);
$check('I odt with a wrapped file refused', $try(C4Fixtures::odf('text', ['Object 1' => C4Fixtures::packageObject()]), 'Essay.odt') === ContentCheck::OBJECTS);

// other ZIP-based kinds
$check('I EPUB accepted', $ok($try(C4Fixtures::zip([['name' => 'mimetype', 'data' => 'application/epub+zip', 'method' => 0], ['name' => 'OEBPS/a.xhtml', 'data' => '<x/>']]), 'Book.epub')));
$check('I EPUB with mimetype not first refused', is_string($try(C4Fixtures::zip([['name' => 'OEBPS/a.xhtml', 'data' => '<x/>'], ['name' => 'mimetype', 'data' => 'application/epub+zip', 'method' => 0]]), 'Book.epub')));
$check('I Pages accepted', $ok($try(C4Fixtures::zip([['name' => 'Index/Document.iwa', 'data' => 'x']]), 'Essay.pages')));
$check('I Scratch accepted', $ok($try(C4Fixtures::zip([['name' => 'project.json', 'data' => '{}'], ['name' => 'cat.svg', 'data' => '<svg/>']]), 'Game.sb3')));
$check('I MuseScore accepted', $ok($try(C4Fixtures::zip([['name' => 'Song.mscx', 'data' => '<x/>']]), 'Song.mscz')));
$check('I Scratch without project.json refused', is_string($try(C4Fixtures::zip([['name' => 'a.json', 'data' => '{}']]), 'Game.sb3')));

// plain ZIP (F3, P-8 B)
$zipOf = static fn (array $entries): string => C4Fixtures::zip($entries);
$check('I ZIP of documents accepted', $ok($try($zipOf([['name' => 'Week 1/plan.pdf', 'data' => '%PDF'], ['name' => 'Week 1/', 'data' => '', 'method' => 0], ['name' => 'notes.txt', 'data' => 'x']]), 'Unit.zip')));
$check('I ZIP holding a program refused', $says($try($zipOf([['name' => 'game.exe', 'data' => 'MZ']]), 'Unit.zip'), 'Inside this ZIP, game.exe'));
$check('I ZIP holding a program accepted once .exe is added', $ok($try($zipOf([['name' => 'game.exe', 'data' => 'MZ']]), 'Unit.zip', $intake(['exe' => 'added']))));
$check('I ZIP holding .htaccess refused, even with nothing added', $says($try($zipOf([['name' => 'site/.htaccess', 'data' => 'x']]), 'Unit.zip', $intake(['exe' => 'added'])), 'never accepted'));
$check('I ZIP holding a shortcut refused', $says($try($zipOf([['name' => 'Click me.lnk', 'data' => 'x']]), 'Unit.zip'), 'never accepted'));
$check('I ZIP holding an SVG refused (warning list)', is_string($try($zipOf([['name' => 'logo.svg', 'data' => '<svg/>']]), 'Unit.zip')));
$check('I ZIP holding another ZIP refused', $says($try($zipOf([['name' => 'inner.zip', 'data' => 'PK']]), 'Unit.zip'), 'another archive'));
$check('I ZIP with README and .gitignore accepted (P-8 B)', $ok($try($zipOf([['name' => 'README', 'data' => 'x'], ['name' => 'LICENSE', 'data' => 'x'], ['name' => '.gitignore', 'data' => 'x']]), 'Unit.zip')));
$check('I ZIP with a runnable file with no ending refused (P-8 B)', $says($try($zipOf([['name' => 'install', 'data' => '#!/bin/sh', 'madeBy' => 0x0314, 'attrs' => 0100755 << 16]]), 'Unit.zip'), 'marked as a program'));
$check('I ZIP with a runnable PDF accepted (judged by its ending)', $ok($try($zipOf([['name' => 'a.pdf', 'data' => '%PDF', 'madeBy' => 0x0314, 'attrs' => 0100755 << 16]]), 'Unit.zip')));
// E2 6d finding 26 (Danny's A): a link inside an uploaded ZIP.
$check('I ZIP holding a link refused, saying so (finding 26)', $says($try($zipOf([['name' => 'notes.txt', 'data' => '/home/someone/.bashrc', 'madeBy' => 0x0314, 'attrs' => 0120777 << 16]]), 'Unit.zip'), 'it is a link'));
$check('I ...a plain file with the same name accepted', $ok($try($zipOf([['name' => 'notes.txt', 'data' => 'Notes', 'madeBy' => 0x0314, 'attrs' => 0100644 << 16]]), 'Unit.zip')));
$check('I ZIP entry unpacking outside its folder refused', $says($try($zipOf([['name' => '../../evil.txt', 'data' => 'x']]), 'Unit.zip'), 'outside the folder'));
$check('I ZIP entry with a drive letter refused', $says($try($zipOf([['name' => 'C:/Windows/evil.txt', 'data' => 'x']]), 'Unit.zip'), 'outside the folder'));
$check('I ZIP with a locked entry refused (P-5 A)', $try($zipOf([['name' => 'a.txt', 'data' => 'x', 'flags' => 1]]), 'Unit.zip') === ContentCheck::LOCKED);
$u = C4Fixtures::unicodePath('readme.txt', 'game.exe');
$check('I ZIP entry hiding a program in its Unicode name refused', $says($try($zipOf([['name' => 'readme.txt', 'data' => 'x', 'cdExtra' => $u, 'localExtra' => $u]]), 'Unit.zip'), 'game.exe'));
$check('I damaged ZIP refused', $says($try(substr($zipOf([['name' => 'a.txt', 'data' => 'x']]), 0, -5), 'Unit.zip'), 'could not be read'));

// audio by fileinfo
$check('I an MP3 named .wav refused', is_string($try('ID3' . str_repeat("\0", 200), 'song.wav')));

// added kinds
$dwg = $intake(['dwg' => 'added']);
$r   = $try('AC1027' . random_bytes(500), 'Plan.dwg', $dwg);
$check('I added kind accepted, sent as plain data', $r instanceof CheckedUpload && $r->type === FileKindRules::ADDED_TYPE && $r->show === 'download');
$ok($r);
$check('I added kind that is really a program refused', $says($try("MZ\x90\0" . str_repeat("\0", 200), 'Plan.dwg', $dwg), 'contains a'));
$check('I added kind that is really a web page refused', $says($try('<html><script>x</script></html>', 'Plan.dwg', $dwg), 'web page'));
$check('I added kind that is a program accepted once .exe is added too', $ok($try("MZ\x90\0" . str_repeat("\0", 200), 'Plan.dwg', $intake(['dwg' => 'added', 'exe' => 'added']))));
$check('I added kind holding PHP refused even with everything added', is_string($try('<?php echo 1;', 'Plan.dwg', $intake(['dwg' => 'added', 'exe' => 'added']))));

// site total (Q10 B)
$space = static fn (int $bytes): string => $bytes > 100 ? 'There is no more space for files on this site.' : '';
$check('I over the site total refused', $says($try(str_repeat('a', 200), 'a.txt', $intake([], null, 26214400, $space)), 'no more space'));
$seen = 0;
$count = static function (int $bytes) use (&$seen): string
	{
	$seen = $bytes;
	return '';
	};
$r = $try(C4Fixtures::picture('jpeg', 1000, 500), 'p.jpg', $intake([], null, 26214400, $count));
$check('I the total counts original, copy and thumbnail', $r instanceof CheckedUpload && $seen === $r->bytes() && $seen > filesize($r->mainPath) + filesize((string) $r->originalPath));
$ok($r);

// virus scanning (Q9 B, F8 B)
$scanner = new C4PretendScanner();
$r = $try('Lesson notes ' . C4PretendScanner::MARK, 'notes.txt', $intake([], $scanner));
$check('I infected file refused', $says($r, 'virus'));
$r = $try('Lesson notes', 'notes.txt', $intake([], $scanner));
$check('I clean file marked clean', $r instanceof CheckedUpload && $r->scanState === 'clean');
$ok($r);
$scanner->setDown(true);
$r = $try('Lesson notes', 'notes.txt', $intake([], $scanner));
$check('I scanner down: pending, with a notice', $r instanceof CheckedUpload && $r->scanState === 'pending' && $says($r->notices[0] ?? null, 'checked for viruses'));
$ok($r);
$r = $try('Lesson notes', 'notes.txt');
$check('I no scanner: none', $r instanceof CheckedUpload && $r->scanState === 'none');
$ok($r);

// storing (step 12)
$in = $intake();
$r  = $try(C4Fixtures::picture('jpeg', 1000, 500), 'p.jpg', $in);
$stored = $r instanceof CheckedUpload ? $in->store($r, 3) : null;
$check('I store: three files under three random names', is_array($stored) && $stored['main'] !== null && $stored['original'] !== null && $stored['thumb'] !== null
	&& count(array_unique([$stored['main']['name'], $stored['original']['name'], $stored['thumb']['name']])) === 3);
$check('I store: all on disk, work folder gone', is_array($stored) && $storage->exists(3, $stored['main']['name']) && $storage->exists(3, $stored['thumb']['name']) && $r instanceof CheckedUpload && !is_dir($r->workDir));
$check('I store: the copy people get is the redrawn one', is_array($stored) && !str_contains((string) file_get_contents($storage->path(3, $stored['main']['name'])), 'Exif'));
$check('I no work folders left behind', $workDirs() === 0, (string) $workDirs());

// uploads through PHP's own route are refused unless PHP received them
$check('I a path PHP did not receive is refused', $says((static function () use ($intake)
	{
	try
		{
		$intake()->checkUpload(['name' => 'a.txt', 'tmp_name' => __FILE__, 'error' => UPLOAD_ERR_OK, 'size' => 10]);
		return '';
		}
	catch (UploadRefused $e)
		{
		return $e->getMessage();
		}
	})(), 'No file was received'));
$check('I PHP upload error explained', $says((static function () use ($intake)
	{
	try
		{
		$intake()->checkUpload(['name' => 'a.txt', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]);
		return '';
		}
	catch (UploadRefused $e)
		{
		return $e->getMessage();
		}
	})(), 'larger than this server accepts'));

// ------------------------------------------------------------------ H

if (class_exists(\Bfm\Core\Http\Request::class) && method_exists(\Bfm\Core\Http\Request::class, 'contentLength'))
	{
	$guard = new \Bfm\Core\Http\PostSizeGuard(8388608);
	$req   = static fn (string $method, array $post, string $length): \Bfm\Core\Http\Request => new \Bfm\Core\Http\Request(
		method: $method,
		path: '/x',
		query: [],
		post: $post,
		server: ['CONTENT_LENGTH' => $length],
		cookies: [],
		appUrl: 'http://example.test',
		);
	$next  = static fn (): \Bfm\Core\Http\Response => \Bfm\Core\Http\Response::text('ok');
	$guarded = static function (\Bfm\Core\Http\Request $r) use ($guard, $next): string
		{
		try
			{
			$guard->process($r, $next);
			return 'passed';
			}
		catch (\Bfm\Core\Http\PayloadTooLarge $e)
			{
			return $e->statusCode() . ' ' . $e->publicMessage();
			}
		};

	$check('H over-size post with nothing in it: 413 with the limit', str_starts_with($guarded($req('POST', [], '20000000')), '413 The file is larger than this server accepts (limit'));
	$check('H over-size post that still has fields passes', $guarded($req('POST', ['_csrf' => 'x'], '20000000')) === 'passed');
	$check('H post within the limit passes', $guarded($req('POST', [], '1000')) === 'passed');
	$check('H GET passes', $guarded($req('GET', [], '20000000')) === 'passed');
	}

// ------------------------------------------------------------- tidy up

$rmTree($base);
restore_error_handler();
