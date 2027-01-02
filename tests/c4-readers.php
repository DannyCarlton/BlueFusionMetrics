<?php
declare(strict_types=1);

/**
 * C4 self-test, sections Z, C, O, V, F: the three readers (C4-BUILDPLAN.md
 * §4 "the readers", §11). Included by bin/c4-selftest.php, which supplies
 * $check(name, ok, detail).
 *
 *   Z  ZipReader: well-formed ZIPs; the name tricks; overlap, size and
 *      count caps; unpacking caps and checksums; ZIP64
 *   C  CfbReader: streams small and large; chains and trees that loop or
 *      point outside the file
 *   O  OldOffice: Word and Excel reports (macros, macro sheets, locks)
 *   V  BoxReader and LocationBlanker: where locations are written, blanking
 *      in place, HEIF brands, broken structures
 *   F  every reader on every cut-short copy and on 1,000 copies with one
 *      byte changed: a ReadError or a result, never a PHP warning, a hang,
 *      or any other exception
 */

use Bfm\Core\Files\LocationBlanker;
use Bfm\Core\Files\Read\BoxReader;
use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\CfbReader;
use Bfm\Core\Files\Read\OldOffice;
use Bfm\Core\Files\Read\ReadError;
use Bfm\Core\Files\Read\ZipReader;

require_once dirname(__DIR__) . '/tests/C4Fixtures.php';

/** The ReadError reason $fn throws, '' when it returns, or the other exception's class. */
$reason = static function (callable $fn): string
	{
	try
		{
		$fn();
		return '';
		}
	catch (ReadError $e)
		{
		return $e->reason;
		}
	catch (\Throwable $e)
		{
		return get_class($e) . ': ' . $e->getMessage();
		}
	};

$zipOf = static fn (string $bytes): ZipReader => ZipReader::open(ByteSource::bytes($bytes));
$cfbOf = static fn (string $bytes): CfbReader => CfbReader::open(ByteSource::bytes($bytes));
$boxOf = static fn (string $bytes): BoxReader => BoxReader::open(ByteSource::bytes($bytes));

// Warnings and notices become failures for the rest of the run.
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool
	{
	throw new \ErrorException($msg, 0, $no, $file, $line);
	});

// ------------------------------------------------------------------ Z

$text  = str_repeat("Lesson plan, week 1.\n", 50);
$plain = C4Fixtures::zip([
	['name' => 'notes/plan.txt', 'data' => $text],
	['name' => 'notes/', 'data' => '', 'method' => 0],
	['name' => 'photo.jpg', 'data' => 'not really a jpeg', 'method' => 0],
	]);

$z = $zipOf($plain);
$check('Z three entries', $z->count() === 3);
$check('Z names in order', array_map(static fn ($e) => $e->name, $z->entries()) === ['notes/plan.txt', 'notes/', 'photo.jpg']);
$check('Z folder entry', $z->find('notes/')->isFolder && !$z->find('photo.jpg')->isFolder);
$check('Z deflated entry reads back', $z->read($z->find('notes/plan.txt')) === $text);
$check('Z stored entry reads back', $z->read($z->find('photo.jpg')) === 'not really a jpeg');
$check('Z find ignoring case', $z->find('PHOTO.JPG', true) !== null && $z->find('PHOTO.JPG') === null);
$check('Z unpacked total', $z->unpackedTotal() === strlen($text) + 17);

$z = $zipOf(C4Fixtures::zip([['name' => "caf\x82.txt", 'data' => 'x']]));
$check('Z old DOS name decoded', $z->entries()[0]->name === 'café.txt');

$z = $zipOf(C4Fixtures::zip([['name' => 'café.txt', 'data' => 'x', 'flags' => 0x0800]]));
$check('Z UTF-8 name kept', $z->entries()[0]->name === 'café.txt');

$check('Z name flagged UTF-8 but not', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => "caf\x82.txt", 'data' => 'x', 'flags' => 0x0800]]))) === 'malformed');
$check('Z NUL in a name', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => "game.exe\0.txt", 'data' => 'x']]))) === 'malformed');

// marked runnable (Unix permission bits)
$z = $zipOf(C4Fixtures::zip([
	['name' => 'run-me', 'data' => '#!/bin/sh', 'madeBy' => 0x0314, 'attrs' => 0100755 << 16],
	['name' => 'README', 'data' => 'hi', 'madeBy' => 0x0314, 'attrs' => 0100644 << 16],
	['name' => 'tools/', 'data' => '', 'method' => 0, 'madeBy' => 0x0314, 'attrs' => 040755 << 16],
	['name' => 'dos-made', 'data' => 'x', 'attrs' => 0100755 << 16],
	]));
$check('Z Unix file marked runnable', $z->find('run-me')->runnable());
$check('Z Unix file not marked runnable', !$z->find('README')->runnable() && $z->find('README')->unixMode === 0100644);
$check('Z Unix folder is not a runnable file', !$z->find('tools/')->runnable());
$check('Z permission bits ignored from a non-Unix maker', $z->find('dos-made')->unixMode === 0 && !$z->find('dos-made')->runnable());

// the Unicode path field: judged as a second name
$u = C4Fixtures::unicodePath('readme.txt', 'game.exe');
$z = $zipOf(C4Fixtures::zip([['name' => 'readme.txt', 'data' => 'x', 'cdExtra' => $u, 'localExtra' => $u]]));
$check('Z Unicode path shown as a second name', $z->entries()[0]->altName === 'game.exe' && $z->entries()[0]->names() === ['readme.txt', 'game.exe']);
$check('Z Unicode path only in the table: refused', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'readme.txt', 'data' => 'x', 'cdExtra' => $u]]))) === 'mismatch');
$check('Z Unicode path only in front of the data: refused', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'readme.txt', 'data' => 'x', 'localExtra' => $u]]))) === 'mismatch');

// the table/header name trick
$check('Z different names in the two places', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'homework.txt', 'localName' => 'homework.exe', 'data' => 'MZ']]))) === 'mismatch');
$oneStored = C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x', 'method' => 0]]);
$check('Z different methods in the two places', $reason(static fn () => $zipOf(substr_replace($oneStored, pack('v', 8), 8, 2))) === 'mismatch');

// two entries, same name ignoring case
$check('Z duplicate names refused', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => '1'], ['name' => 'A.TXT', 'data' => '2']]))) === 'malformed');

// data added after, before, or a ZIP inside another file
$check('Z bytes after the end record', $reason(static fn () => $zipOf($plain . 'trailing')) === 'malformed');
$check('Z bytes before the ZIP (offsets left as they were)', $reason(static fn () => $zipOf("MZ\x90\x00" . $plain)) !== '');
$stub = "MZ\x90\x00 a program";
$prog = C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['prefix' => $stub]);
$fixed = $prog;
// offsets rewritten to count from the file's start, as "zip -A" does for self-unpacking programs
$cdAt = strpos($prog, "PK\x01\x02");
$fixed = substr_replace($fixed, pack('V', strlen($stub)), $cdAt + 42, 4);
$fixed = substr_replace($fixed, pack('V', $cdAt), strpos($fixed, "PK\x05\x06") + 16, 4);
$check('Z self-unpacking program refused', $reason(static fn () => $zipOf($fixed)) === 'malformed');
$check('Z table not ending at the end record', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['cdOffset' => 0]))) === 'malformed');
$check('Z a comment is fine', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['comment' => 'made by a test']))) === '');
$check('Z an empty ZIP opens', $zipOf(C4Fixtures::zip([]))->count() === 0);

// counts and sizes that lie
$check('Z more entries stated than present', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['count' => 2]))) !== '');
$check('Z table size stated too large', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['cdSize' => 200]))) !== '');
$check('Z header offset outside the data area', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['offsets' => [5000]]))) === 'malformed');
$check('Z packed size past the data area', $reason(static fn () => $zipOf(substr_replace($oneStored, pack('V', 999), strpos($oneStored, "PK\x01\x02") + 20, 4))) === 'malformed');
$check('Z ZIP64 values without a ZIP64 record', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['count' => 0xFFFF]))) === 'malformed');

// overlapping entries: the second entry's header sits inside the first's data
$inner = C4Fixtures::zipLocal('b.txt', 'shared');
$ov    = C4Fixtures::zip([['name' => 'a.txt', 'data' => $inner, 'method' => 0], ['name' => 'b.txt', 'data' => 'shared', 'method' => 0]], ['offsets' => [1 => 30 + 5]]);
$check('Z overlapping entries refused', $reason(static fn () => $zipOf($ov)) === 'malformed');

// caps
$many = [];

for ($k = 0; $k <= ZipReader::MAX_ENTRIES; $k++)
	{
	$many[] = ['name' => 'f' . $k . '.txt', 'data' => '', 'method' => 0];
	}

$bigZip = C4Fixtures::zip($many);
$check('Z 10,001 entries refused', $reason(static fn () => $zipOf($bigZip)) === 'too-large');
array_pop($many);
$check('Z 10,000 entries accepted', $zipOf(C4Fixtures::zip($many))->count() === 10000);
unset($many, $bigZip);
$check('Z table over the cap refused', $reason(static fn () => ZipReader::open(ByteSource::bytes($plain), ZipReader::MAX_ENTRIES, 64)) === 'too-large');
$check('Z name over 1024 bytes refused', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => str_repeat('a', 1025) . '.txt', 'data' => 'x']]))) === 'malformed');

// locked
$check('Z encrypted table of contents refused', $reason(static fn () => $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x', 'flags' => 0x2000]]))) === 'encrypted');
$z = $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x', 'flags' => 0x0001]]));
$check('Z locked entry listed as locked', $z->entries()[0]->encrypted);
$check('Z locked entry not read', $reason(static fn () => $z->read($z->entries()[0])) === 'encrypted');

// unpacking: caps and checksums
$bomb = str_repeat("\0", 10 * 1048576);
$z = $zipOf(C4Fixtures::zip([['name' => 'small.txt', 'data' => $bomb, 'size' => 1000, 'crc' => 0]]));
$check('Z entry unpacking past its stated size stopped', $reason(static fn () => $z->read($z->entries()[0])) !== '');
$z = $zipOf(C4Fixtures::zip([['name' => 'big.txt', 'data' => $bomb]]));
$check('Z entry over the read cap not unpacked', $reason(static fn () => $z->read($z->entries()[0])) === 'too-large');
$check('Z entry under a raised cap unpacked', strlen($z->read($z->entries()[0], 11 * 1048576)) === strlen($bomb));
unset($bomb);
$z = $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'hello', 'crc' => 12345]]));
$check('Z checksum mismatch refused', $reason(static fn () => $z->read($z->entries()[0])) === 'mismatch');
$z = $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'hello', 'size' => 4]]));
$check('Z size mismatch refused', $reason(static fn () => $z->read($z->entries()[0])) !== '');
$z = $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'hello', 'methodId' => 12]]));
$check('Z unknown packing method not read', $reason(static fn () => $z->read($z->entries()[0])) === 'unsupported');
$z = $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'hello', 'rawData' => 'not deflate data at all']]));
$check('Z broken deflate data refused', $reason(static fn () => $z->read($z->entries()[0])) !== '');

// ZIP64
$z = $zipOf(C4Fixtures::zip([['name' => 'a.txt', 'data' => 'sixty-four']], ['zip64' => true]));
$check('Z ZIP64 end record read', $z->count() === 1 && $z->read($z->entries()[0]) === 'sixty-four');
$z64 = C4Fixtures::zip([['name' => 'a.txt', 'data' => 'x']], ['zip64' => true]);
$check('Z ZIP64 record misplaced', $reason(static fn () => $zipOf(substr_replace($z64, pack('P', 0), strpos($z64, "PK\x06\x07") + 8, 8))) === 'malformed');

// ------------------------------------------------------------------ C

$small = 'small stream content';
$large = str_repeat('0123456789', 600);
$cf = C4Fixtures::cfb(['Small' => $small, 'Large' => $large, 'Folder/Inner' => 'inside']);
$c = $cfbOf($cf['bytes']);
$paths = array_column($c->entries(), 'path');
$check('C entries listed', in_array('Small', $paths, true) && in_array('Large', $paths, true) && in_array('Folder', $paths, true) && in_array('Folder/Inner', $paths, true), implode(',', $paths));
$check('C storage typed', $c->find('Folder')['type'] === 'storage' && $c->find('Small')['type'] === 'stream');
$check('C small stream read', $c->read('Small') === $small);
$check('C large stream read', $c->read('Large') === $large);
$check('C nested stream read', $c->read('Folder/Inner') === 'inside');
$check('C names ignore case', $c->has('folder/INNER') && $c->read('LARGE') === $large);
$check('C part of a large stream across sectors', $c->readPart('Large', 500, 30) === substr($large, 500, 30));
$check('C part of a small stream across small sectors', $c->readPart('Small', 3, 15) === substr($small, 3, 15));
$check('C read past a stream refused', $reason(static fn () => $c->readPart('Small', 10, 100)) === 'truncated');
$check('C read cap', $reason(static fn () => $c->read('Large', 100)) === 'too-large');
$check('C storage is not a stream', $reason(static fn () => $c->read('Folder')) === 'malformed');

$bad = static function (array $cf, int $at, string $bytes): string
	{
	return substr_replace($cf['bytes'], $bytes, $at, strlen($bytes));
	};

$check('C wrong signature', $reason(static fn () => $cfbOf($bad($cf, 0, 'XXXXXXXX'))) === 'malformed');
$check('C unknown version', $reason(static fn () => $cfbOf($bad($cf, 0x1A, pack('v', 5)))) === 'unsupported');
$check('C sector size not matching the version', $reason(static fn () => $cfbOf($bad($cf, 0x1E, pack('v', 12)))) === 'unsupported');
$check('C too short', $reason(static fn () => $cfbOf(substr($cf['bytes'], 0, 300))) === 'truncated');
$check('C allocation table count larger than the file', $reason(static fn () => $cfbOf($bad($cf, 0x2C, pack('V', 500)))) === 'malformed');

$ls = $cf['first']['Large'];
$check('C sector chain looping', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::fatAt($ls + 1), pack('V', $ls)))->read('Large')) === 'loop');
$check('C sector chain pointing outside the file', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::fatAt($ls), pack('V', 900000)))->read('Large')) === 'malformed');
$check('C sector chain ending early', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::fatAt($ls + 2), pack('V', 0xFFFFFFFE)))->read('Large')) === 'truncated');
$check('C folder list chain looping', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::fatAt($cf['dirSector']), pack('V', $cf['dirSector'])))) === 'loop');

$idSmall = $cf['ids']['Small'];
$check('C sibling pointing at itself', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $idSmall) + 0x48, pack('V', $idSmall)))) === 'loop');
$check('C child pointing back at the root', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $cf['ids']['Folder']) + 0x4C, pack('V', 0)))) === 'loop');
$check('C tree pointing outside the list', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $idSmall) + 0x48, pack('V', 4000)))) === 'malformed');
$check('C tree pointing at an unused entry', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $idSmall) + 0x48, pack('V', count($cf['ids']))))) === 'malformed');
$check('C entry of an unknown type', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $idSmall) + 0x42, "\x07"))) === 'malformed');
$check('C entry name length odd', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $idSmall) + 0x40, pack('v', 11)))) === 'malformed');
$check('C small stream longer than its small sectors', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $idSmall) + 0x78, pack('V', 4000)))->read('Small')) !== '');
$check('C large stream longer than its sectors', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, $cf['ids']['Large']) + 0x78, pack('V', 900000)))->read('Large', 1000000)) !== '');
$check('C no root entry', $reason(static fn () => $cfbOf($bad($cf, C4Fixtures::dirAt($cf, 0) + 0x42, "\x01"))) === 'malformed');

// ------------------------------------------------------------------ O

$doc = static fn (array $extra = [], int $nFib = 0x00C1, bool $locked = false): CfbReader => $cfbOf(C4Fixtures::cfb(['WordDocument' => C4Fixtures::wordDocument($nFib, $locked), '1Table' => str_repeat("\0", 100)] + $extra)['bytes']);

$r = OldOffice::word($doc());
$check('O plain doc', $r['main'] && !$r['vba'] && !$r['old'] && !$r['encrypted'] && $r['objects'] === 0, json_encode($r));
$r = OldOffice::word($doc(['Macros/VBA/dir' => 'x', 'Macros/VBA/ThisDocument' => 'y', 'Macros/PROJECT' => 'z']));
$check('O doc with macros', $r['vba']);
$r = OldOffice::word($doc(['macros/vba/dir' => 'x']));
$check('O doc with macros, lower-case names', $r['vba']);
$r = OldOffice::word($doc(['Hidden/Deeper/VBA/dir' => 'x']));
$check('O doc with a VBA storage anywhere', $r['vba']);
$r = OldOffice::word($doc([], 0x0065));
$check('O Word 6/95 doc reported old', $r['old']);
$r = OldOffice::word($doc([], 0x00C1, true));
$check('O locked doc reported', $r['encrypted']);
$r = OldOffice::word($doc(['ObjectPool/_1234/CONTENTS' => 'eq', 'ObjectPool/_5678/Ole' => 'x']));
$check('O doc embedded objects counted', $r['objects'] === 2, json_encode($r));
$r = OldOffice::word($cfbOf(C4Fixtures::cfb(['Workbook' => C4Fixtures::workbook([0])])['bytes']));
$check('O an xls named .doc: no WordDocument', !$r['main']);
$check('O WordDocument without the Word mark', $reason(static fn () => OldOffice::word($cfbOf(C4Fixtures::cfb(['WordDocument' => str_repeat('x', 600)])['bytes']))) === 'malformed');

$xls = static fn (string $wb, array $extra = [], string $name = 'Workbook'): CfbReader => $cfbOf(C4Fixtures::cfb([$name => $wb] + $extra)['bytes']);

$r = OldOffice::excel($xls(C4Fixtures::workbook([0, 0, 2])));
$check('O plain xls', $r['main'] && !$r['vba'] && $r['macroSheets'] === 0 && !$r['encrypted'], json_encode($r));
$r = OldOffice::excel($xls(C4Fixtures::workbook([0, 1, 1])));
$check('O xls with two Excel 4.0 macro sheets', $r['macroSheets'] === 2);
$r = OldOffice::excel($xls(C4Fixtures::workbook([0]), ['_VBA_PROJECT_CUR/VBA/dir' => 'x', '_VBA_PROJECT_CUR/PROJECT' => 'y']));
$check('O xls with VBA', $r['vba']);
$r = OldOffice::excel($xls(C4Fixtures::workbook([0, 1], true)));
$check('O locked xls reported, sheet kinds not trusted', $r['encrypted'] && $r['macroSheets'] === 0);
$r = OldOffice::excel($xls(C4Fixtures::workbook([0, 1], false, 3000)));
$check('O macro sheet after 3,000 records (large stream, read in chunks)', $r['macroSheets'] === 1, json_encode($r));
$r = OldOffice::excel($xls(C4Fixtures::workbook([1]), [], 'Book'));
$check('O Excel 95 workbook read', $r['main'] && $r['macroSheets'] === 1);
$r = OldOffice::excel($xls(C4Fixtures::workbook([0]), ['MBD0001A2B3/CONTENTS' => 'x']));
$check('O xls embedded objects counted', $r['objects'] === 1);
$check('O workbook not starting with its globals', $reason(static fn () => OldOffice::excel($xls(C4Fixtures::workbook([0], false, 0, false)))) === 'malformed');
$check('O workbook cut off before its sheet list ends', $reason(static fn () => OldOffice::excel($xls(substr(C4Fixtures::workbook([0, 0]), 0, -4)))) === 'truncated');
$check('O a doc named .xls: no Workbook', !OldOffice::excel($doc())['main']);

// ------------------------------------------------------------------ V

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-box-' . bin2hex(random_bytes(6));

$blankFile = static function (string $bytes) use ($tmp): array
	{
	file_put_contents($tmp, $bytes);
	$result = LocationBlanker::blank($tmp);
	$after  = (string) file_get_contents($tmp);
	@unlink($tmp);

	return [$result, $after];
	};

$coords = '+40.7128-074.0060/';
$xyz    = C4Fixtures::box('udta', C4Fixtures::box("\xA9xyz", pack('nn', strlen($coords), 0x15C7) . $coords));
$mov    = C4Fixtures::movie($xyz);
$b      = $boxOf($mov);
$check('V movie recognised', $b->isMovie() && !$b->isHeif());
$check('V brands read', $b->brands() === ['isom', 'isom', 'mp41'], implode(',', $b->brands()));
$check('V udta/©xyz found', count($b->locationSpans()) === 1 && $b->locationSpans()[0]['mode'] === 'free');
[$res, $after] = $blankFile($mov);
$check('V ©xyz blanked', $res['blanked'] === 1 && $res['remaining'] === 0);
$check('V size unchanged', strlen($after) === strlen($mov));
$check('V coordinates gone', !str_contains($after, $coords));
$check('V box relabelled free', str_contains($after, 'free') && !str_contains($after, "\xA9xyz"));
$check('V picture data untouched', substr($after, -256) === substr($mov, -256));
$check('V blanked file still reads', $reason(static fn () => $boxOf($after)) === '' && $boxOf($after)->isMovie());

$mov = C4Fixtures::movie(C4Fixtures::qtMeta(['com.apple.quicktime.make' => 'Apple', 'com.apple.quicktime.location.ISO6709' => $coords, 'com.apple.quicktime.location.name' => 'Home']));
$b   = $boxOf($mov);
$check('V Apple location keys found (two)', count($b->locationSpans()) === 2 && $b->locationSpans()[0]['mode'] === 'zero', json_encode($b->locationSpans()));
[$res, $after] = $blankFile($mov);
$check('V Apple location values zeroed', $res['remaining'] === 0 && !str_contains($after, $coords) && !str_contains($after, 'Home'));
$check('V other metadata kept', str_contains($after, 'Apple'));

$mov = C4Fixtures::movie(C4Fixtures::box('udta', C4Fixtures::box('loci', str_repeat("\x01", 30))));
$check('V 3GPP loci found', count($boxOf($mov)->locationSpans()) === 1);

$mov = C4Fixtures::movie(C4Fixtures::box('udta', C4Fixtures::box('meta', pack('N', 0) . C4Fixtures::box('hdlr', str_repeat("\0", 25)) . C4Fixtures::box('ilst', C4Fixtures::box("\xA9xyz", C4Fixtures::box('data', pack('NN', 1, 0) . $coords))))));
$b = $boxOf($mov);
$check('V iTunes-style ilst/©xyz found', count($b->locationSpans()) === 1 && $b->locationSpans()[0]['mode'] === 'zero', json_encode($b->locationSpans()));

$mov = C4Fixtures::ftyp('isom', ['isom']) . C4Fixtures::box('moov', C4Fixtures::box('mvhd', str_repeat("\0", 100)) . C4Fixtures::box('trak', '')) . C4Fixtures::xmp('<x:xmpmeta><exif:GPSLatitude>40,42.77N</exif:GPSLatitude></x:xmpmeta>');
$check('V XMP with GPS found', count($boxOf($mov)->locationSpans()) === 1);
[$res, $after] = $blankFile($mov);
$check('V XMP with GPS blanked', $res['remaining'] === 0 && !str_contains($after, 'GPSLatitude'));
$mov = C4Fixtures::ftyp('isom', ['isom']) . C4Fixtures::xmp('<x:xmpmeta><dc:rights>CC-BY</dc:rights></x:xmpmeta>') . C4Fixtures::box('moov', C4Fixtures::box('trak', ''));
$check('V XMP without GPS left alone', $boxOf($mov)->locationSpans() === []);

$check('V GoPro GPS track listed', $boxOf(C4Fixtures::movie('', 'gpmd'))->locationTracks() === ['gpmd']);
$check('V no location in a plain movie', $boxOf(C4Fixtures::movie())->locationSpans() === [] && $boxOf(C4Fixtures::movie())->locationTracks() === []);

$heic = C4Fixtures::ftyp('heic', ['mif1', 'heic']) . C4Fixtures::box('meta', pack('N', 0) . C4Fixtures::box('hdlr', pack('NN', 0, 0) . 'pict' . str_repeat("\0", 13))) . C4Fixtures::box('mdat', 'pixels');
$check('V HEIC recognised', $boxOf($heic)->isHeif() && !$boxOf($heic)->isMovie());
$check('V a movie is not HEIC', !$boxOf(C4Fixtures::movie())->isHeif());
$check('V HEIC brand without meta is not HEIC', !$boxOf(C4Fixtures::ftyp('heic', ['heic']) . C4Fixtures::box('mdat', 'x'))->isHeif());

// old QuickTime: no ftyp
$check('V QuickTime without ftyp read', $boxOf(C4Fixtures::box('wide', '') . C4Fixtures::box('mdat', 'x') . C4Fixtures::box('moov', C4Fixtures::box('trak', '')))->isMovie());

// large box sizes
$check('V 64-bit box size read', $boxOf(C4Fixtures::ftyp('isom', ['isom']) . pack('N', 1) . 'mdat' . pack('J', 16 + 4) . 'data')->first('mdat')['header'] === 16);

$good = C4Fixtures::movie($xyz);
$check('V bytes after the last box', $reason(static fn () => $boxOf($good . 'tail')) === 'malformed');
$check('V bytes before the first box', $reason(static fn () => $boxOf('<html>' . $good)) !== '');
$check('V a web page is not a movie', $reason(static fn () => $boxOf('<html><body>hello</body></html>')) !== '');
$check('V unexpected first box', $reason(static fn () => $boxOf(C4Fixtures::box('abcd', '') . $good)) === 'malformed');
$check('V box larger than the file', $reason(static fn () => $boxOf(substr_replace($good, pack('N', 999999), strpos($good, 'moov') - 4, 4))) === 'malformed');
$check('V box smaller than its header', $reason(static fn () => $boxOf(substr_replace($good, pack('N', 4), strpos($good, 'moov') - 4, 4))) === 'malformed');
$check('V "to the end" size inside another box', $reason(static fn () => $boxOf(substr_replace($good, pack('N', 0), strpos($good, 'trak') - 4, 4))) === 'malformed');
$check('V cut short', $reason(static fn () => $boxOf(substr($good, 0, -10))) === 'malformed');

$deep = C4Fixtures::box('trak', '');

for ($k = 0; $k < 20; $k++)
	{
	$deep = C4Fixtures::box('udta', $deep);
	}

$check('V nesting deeper than 16 refused', $reason(static fn () => $boxOf(C4Fixtures::ftyp('isom', ['isom']) . C4Fixtures::box('moov', $deep))) === 'too-large');
$check('V metadata key longer than its box', $reason(static fn () => $boxOf(C4Fixtures::movie(str_replace(pack('N', 8 + strlen('com.apple.quicktime.make')) . 'mdta', pack('N', 9999) . 'mdta', C4Fixtures::qtMeta(['com.apple.quicktime.make' => 'Apple']))))) === 'malformed');

$items = [];

for ($k = 0; $k < 20000; $k++)
	{
	$items['com.apple.quicktime.location.n' . $k] = 'x';
	}

// The best of three tries: another program busy on the same computer can slow any one of them (4.16 s once, 2027-01-01).
$movie = C4Fixtures::movie(C4Fixtures::qtMeta($items));
$best  = INF;
$found = 0;

for ($k = 0; $k < 3 && $best >= 2.0; $k++)
	{
	$t0    = microtime(true);
	$found = count($boxOf($movie)->locationSpans());
	$best  = min($best, microtime(true) - $t0);
	}

$check('V 20,000 location items found in under 2 s', $found === 20000 && $best < 2.0, round($best, 2) . ' s');
unset($items, $movie);

// ------------------------------------------------------------------ F

$samples = [
	'zip'  => [$plain, static function (string $b) use ($zipOf): void
		{
		$z = $zipOf($b);

		foreach ($z->entries() as $e)
			{
			$z->read($e);
			}
		}],
	'cfb'  => [C4Fixtures::cfb(['WordDocument' => C4Fixtures::wordDocument(), 'Macros/VBA/dir' => 'x', 'Large' => $large])['bytes'], static function (string $b) use ($cfbOf): void
		{
		$c = $cfbOf($b);
		OldOffice::word($c);

		foreach ($c->entries() as $e)
			{
			if ($e['type'] === 'stream')
				{
				$c->read($e['path']);
				}
			}
		}],
	'xls'  => [C4Fixtures::cfb(['Workbook' => C4Fixtures::workbook([0, 1], false, 200)])['bytes'], static function (string $b) use ($cfbOf): void
		{
		OldOffice::excel($cfbOf($b));
		}],
	'mp4'  => [C4Fixtures::movie($xyz . C4Fixtures::qtMeta(['com.apple.quicktime.location.ISO6709' => $coords])), static function (string $b) use ($boxOf): void
		{
		$x = $boxOf($b);
		$x->locationSpans();

		if (!$x->isMovie())
			{
			throw new ReadError('malformed', 'not a movie');
			}
		}],
	];

mt_srand(20261008);

foreach ($samples as $label => [$bytes, $run])
	{
	$problems = [];
	$len      = strlen($bytes);
	$step     = max(1, intdiv($len, 300));

	// cut short at many lengths
	for ($n = $len - 1; $n >= 0; $n -= $step)
		{
		$r = $reason(static fn () => $run(substr($bytes, 0, $n)));

		if ($r === '' && $label !== 'cfb' && $label !== 'xls')
			{
			$problems[] = "cut at {$n} accepted";
			}
		elseif ($r !== '' && !in_array($r, ReadError::REASONS, true))
			{
			$problems[] = "cut at {$n}: {$r}";
			}
		}

	// one byte changed
	for ($k = 0; $k < 1000; $k++)
		{
		$at  = mt_rand(0, $len - 1);
		$alt = substr_replace($bytes, chr(mt_rand(0, 255)), $at, 1);
		$t0  = microtime(true);
		$r   = $reason(static fn () => $run($alt));

		if ($r !== '' && !in_array($r, ReadError::REASONS, true))
			{
			$problems[] = "byte {$at}: {$r}";
			}

		if (microtime(true) - $t0 > 2.0)
			{
			$problems[] = "byte {$at}: took over 2 s";
			}
		}

	$check("F {$label}: cut-short and changed copies only ever refused cleanly", $problems === [], implode('; ', array_slice($problems, 0, 5)));
	}

restore_error_handler();
