<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Files\Read\BoxReader;
use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\CfbReader;
use Bfm\Core\Files\Read\OldOffice;
use Bfm\Core\Files\Read\ReadError;
use Bfm\Core\Files\Read\ZipEntry;
use Bfm\Core\Files\Read\ZipReader;

/**
 * The content check (C4 §4 step 6): a file's content must agree with its
 * name (Q7 B), and Office, ZIP and RTF files must hold nothing refused:
 *   - macros (F4b) and Word 6/95 files (P-6), unless an admin has added
 *     "Office files with macros";
 *   - files wrapped inside a document, or old equation objects (P-7 B),
 *     unless an admin has added "Office files with dangerous embedded
 *     objects";
 *   - anything locked with a password (P-5 A), always;
 *   - in a ZIP, any entry that could not be uploaded on its own (F3),
 *     except entries with no ending that are not marked runnable (P-8 B).
 *
 * run() returns '' when the file passes, or the uploader's message.
 */
final class ContentCheck
	{
	/** Largest embedded object read whole; a larger one counts as dangerous. */
	private const MAX_EMBEDDED = 33554432;   // 32 MB

	/** Largest single entry read to check a ZIP-based file's structure. */
	private const MAX_PART = 4194304;

	private const CHUNK = 1048576;

	/** Old equation editors (the 2017 attack) and the "package" that wraps a file. */
	private const DANGEROUS_CLSIDS = [
		'0002CE02-0000-0000-C000-000000000046',   // Microsoft Equation 3.0
		'0002CE03-0000-0000-C000-000000000046',
		'00021700-0000-0000-C000-000000000046',   // Microsoft Equation 2.0
		'0003000C-0000-0000-C000-000000000046',   // Package
		'F20DA720-C02F-11CE-927B-0800095AE340',   // Packager
		];

	/** Archives a ZIP may not hold: they hide what is inside them (F3). */
	private const ARCHIVES = ['zip', '7z', 'rar', 'cab', 'gz', 'tgz', 'tar', 'bz2', 'tbz', 'tbz2', 'xz', 'txz', 'zst', 'lz', 'lzma', 'arj', 'lzh', 'z', 'war', 'ear'];

	/** What an Office file with macros should be saved as instead. */
	private const PLAIN = ['docx' => 'docx', 'doc' => 'docx', 'xlsx' => 'xlsx', 'xls' => 'xlsx', 'pptx' => 'pptx', 'odt' => 'odt', 'ods' => 'ods', 'odp' => 'odp'];

	public const LOCKED  = 'This file is locked with a password, so it cannot be checked. Remove the password and upload again.'; // word: a computer file
	public const OBJECTS = 'This file holds an embedded object of a kind used to attack computers (a file wrapped inside it, or an old equation object). Remove it and upload again.'; // word: a computer file
	public const OLD_WORD = 'This is a very old Word file (Word 95 or earlier), which cannot be checked for macros. Save it as .docx and upload again.'; // word: a computer file

	public function __construct(private readonly FileKindRules $rules)
		{
		}

	public function run(string $path, KindVerdict $kind): string
		{
		$check = $kind->check;
		[$code, $arg] = array_pad(explode(':', $check, 2), 2, '');

		try
			{
			return match ($code)
				{
				'picture'  => $this->picture($path, $kind, $arg),
				'finfo'    => $this->finfo($path, $kind, explode(',', $arg)),
				'pdf'      => $this->pdf($path, $kind),
				'text'     => $this->text($path, $kind),
				'ics'      => $this->ics($path, $kind),
				'heic'     => BoxReader::open(ByteSource::file($path))->isHeif() ? '' : $this->mismatch($path, $kind),
				'mp4box'   => $this->movie($path, $kind),
				'ooxml'    => $this->ooxml($path, $kind, $arg),
				'cfb'      => $this->cfb($path, $kind, $arg),
				'rtf'      => $this->rtf($path, $kind),
				'odf'      => $this->odf($path, $kind, $arg),
				'iwork'    => $this->iwork($path, $kind),
				'epub'     => $this->epub($path, $kind),
				'zip'      => $this->zip($path),
				'zipentry' => $this->zipEntry($path, $kind, $arg),
				'added'    => $this->added($path, $kind),
				default    => throw new \LogicException("No content check '{$check}'."),
				};
			}
		catch (ReadError $e)
			{
			return $e->reason === 'encrypted' ? self::LOCKED : $this->damaged($path, $kind);
			}
		}

	// ------------------------------------------------------------ kinds

	private function picture(string $path, KindVerdict $kind, string $which): string
		{
		$want = ['jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP][$which];
		$info = @getimagesize($path);

		return is_array($info) && $info[2] === $want && $info[0] > 0 && $info[1] > 0 ? '' : $this->mismatch($path, $kind);
		}

	/** @param list<string> $types */
	private function finfo(string $path, KindVerdict $kind, array $types): string
		{
		$mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($path));

		return in_array($mime, $types, true) ? '' : $this->mismatch($path, $kind);
		}

	private function pdf(string $path, KindVerdict $kind): string
		{
		$src = ByteSource::file($path);

		return str_contains($src->read(0, min(1024, $src->size())), '%PDF-') ? '' : $this->mismatch($path, $kind);
		}

	/**
	 * Text: UTF-8, or UTF-16 with a byte-order mark, or an older 8-bit
	 * encoding (Excel saves CSV that way); never NUL bytes or control
	 * characters other than tab, line breaks, form feed and the old DOS
	 * end-of-file mark.
	 */
	private function text(string $path, KindVerdict $kind): string
		{
		$h    = fopen($path, 'rb');
		$head = (string) fread($h, 2);
		$u16  = $head === "\xFF\xFE" || $head === "\xFE\xFF";

		if (!$u16)
			{
			rewind($h);
			}

		$carry = '';
		$ok    = true;

		while ($ok && !feof($h))
			{
			$chunk = $carry . (string) fread($h, self::CHUNK);

			if ($u16)
				{
				$carry = strlen($chunk) % 2 === 1 ? substr($chunk, -1) : '';
				$chunk = substr($chunk, 0, strlen($chunk) - strlen($carry));
				$chunk = (string) @mb_convert_encoding($chunk, 'UTF-8', $head === "\xFF\xFE" ? 'UTF-16LE' : 'UTF-16BE');
				}

			$ok = preg_match('/[\x00-\x08\x0B\x0E-\x19\x1B-\x1F\x7F]/', $chunk) !== 1;
			}

		fclose($h);

		return $ok && $carry === '' ? '' : $this->mismatch($path, $kind);
		}

	private function ics(string $path, KindVerdict $kind): string
		{
		$text = $this->text($path, $kind);

		if ($text !== '')
			{
			return $text;
			}

		$src  = ByteSource::file($path);
		$head = ltrim(preg_replace('/\A\xEF\xBB\xBF/', '', $src->read(0, min(64, $src->size()))) ?? '');

		return stripos($head, 'BEGIN:VCALENDAR') === 0 ? '' : $this->mismatch($path, $kind);
		}

	private function movie(string $path, KindVerdict $kind): string
		{
		$box = BoxReader::open(ByteSource::file($path));

		return $box->isMovie() && !$box->isHeif() ? '' : $this->mismatch($path, $kind);
		}

	// ----------------------------------------------------------- Office

	/** docx, xlsx, pptx: a ZIP with the right main part, checked for macros and objects. */
	private function ooxml(string $path, KindVerdict $kind, string $app): string
		{
		$src = ByteSource::file($path);

		// A locked docx is not a ZIP: Office wraps it in the old container.
		if ($this->isCfb($src))
			{
			$cfb = CfbReader::open($src);

			return $cfb->has('EncryptedPackage') ? self::LOCKED : $this->mismatch($path, $kind);
			}

		$zip = ZipReader::open($src);

		if (($locked = $this->lockedEntries($zip)) !== '')
			{
			return $locked;
			}

		$types = $zip->find('[Content_Types].xml', true);

		if ($types === null)
			{
			return $this->mismatch($path, $kind);
			}

		$xml   = $zip->read($types, self::MAX_PART);
		$mains = [
			'word'       => ['wordprocessingml.document.main+xml', 'wordprocessingml.template.main+xml', 'ms-word.document.macroenabled.main+xml', 'ms-word.template.macroenabledtemplate.main+xml'],
			'excel'      => ['spreadsheetml.sheet.main+xml', 'spreadsheetml.template.main+xml', 'ms-excel.sheet.macroenabled.main+xml', 'ms-excel.template.macroenabled.main+xml', 'ms-excel.addin.macroenabled.main+xml', 'ms-excel.sheet.binary.macroenabled.main'],
			'powerpoint' => ['presentationml.presentation.main+xml', 'presentationml.slideshow.main+xml', 'presentationml.template.main+xml', 'ms-powerpoint.presentation.macroenabled.main+xml', 'ms-powerpoint.slideshow.macroenabled.main+xml', 'ms-powerpoint.template.macroenabled.main+xml', 'ms-powerpoint.addin.macroenabled.main+xml'],
			][$app];

		$lowXml = strtolower($xml);
		$isKind = false;

		foreach ($mains as $m)
			{
			if (str_contains($lowXml, $m))
				{
				$isKind = true;
				}
			}

		if (!$isKind)
			{
			return $this->mismatch($path, $kind);
			}

		$macros = str_contains($lowXml, 'macroenabled') || str_contains($lowXml, 'vbaproject') || str_contains($lowXml, 'macrosheet');

		foreach ($zip->entries() as $e)
			{
			$n = strtolower($e->name);

			if (str_ends_with($n, 'vbaproject.bin') || str_ends_with($n, 'vbaprojectsignature.bin') || str_ends_with($n, 'vbadata.xml') || str_starts_with($n, 'xl/macrosheets/'))
				{
				$macros = true;
				}
			}

		if ($macros && !$this->rules->caseAdded('office-macros'))
			{
			return $this->macroMessage($kind);
			}

		return $this->embeddedInZip($zip, '#(^|/)embeddings/[^/]+$#i');
		}

	/** doc, xls: the old container, read by OldOffice. */
	private function cfb(string $path, KindVerdict $kind, string $app): string
		{
		$src = ByteSource::file($path);

		if (!$this->isCfb($src))
			{
			return $this->mismatch($path, $kind);
			}

		$cfb = CfbReader::open($src);

		if ($cfb->has('EncryptedPackage'))
			{
			return self::LOCKED;
			}

		$r = $app === 'word' ? OldOffice::word($cfb) : OldOffice::excel($cfb);

		if (!$r['main'])
			{
			return $this->mismatch($path, $kind);
			}

		if ($r['encrypted'])
			{
			return self::LOCKED;
			}

		$macrosAllowed = $this->rules->caseAdded('office-macros');

		if ($r['old'] && !$macrosAllowed)
			{
			return self::OLD_WORD;
			}

		if (($r['vba'] || $r['macroSheets'] > 0) && !$macrosAllowed)
			{
			return $this->macroMessage($kind);
			}

		if ($this->cfbDangerous($cfb, false) && !$this->rules->caseAdded('office-objects'))
			{
			return self::OBJECTS;
			}

		return '';
		}

	/**
	 * RTF: must start as RTF. Each embedded object's data starts with the
	 * kind of object it is; a package or an old equation is refused, and
	 * so is an object whose kind cannot be read (RTF attacks scramble the
	 * data to hide it).
	 */
	private function rtf(string $path, KindVerdict $kind): string
		{
		$text = (string) file_get_contents($path);

		if (!str_starts_with($text, '{\\rtf'))
			{
			return $this->mismatch($path, $kind);
			}

		if (str_contains($text, '\\objdata') || str_contains($text, '\\object'))
			{
			$dangerous = !str_contains($text, '\\objdata');   // an object with no data to read

			$offset = 0;

			while (($at = strpos($text, '\\objdata', $offset)) !== false)
				{
				$offset = $at + 8;
				$end    = strpos($text, '}', $offset);
				$hex    = (string) preg_replace('/\s+/', '', substr($text, $offset, ($end === false ? strlen($text) : $end) - $offset));
				$first  = substr($hex, 0, 1024);
				$first  = substr($first, 0, strlen($first) - strlen($first) % 2);

				if ($hex === '' || preg_match('/\A[0-9a-fA-F]+\z/', $hex) !== 1 || !$this->oleClassIsSafe((string) hex2bin($first)))
					{
					$dangerous = true;
					}
				}

			if ($dangerous && !$this->rules->caseAdded('office-objects'))
				{
				return self::OBJECTS;
				}
			}

		return '';
		}

	/** OpenDocument: a ZIP whose first entry, stored, names the kind. */
	private function odf(string $path, KindVerdict $kind, string $what): string
		{
		$zip = ZipReader::open(ByteSource::file($path));

		if (($locked = $this->lockedEntries($zip)) !== '')
			{
			return $locked;
			}

		if (!$this->firstEntryIs($zip, 'application/vnd.oasis.opendocument.' . $what))
			{
			return $this->mismatch($path, $kind);
			}

		$manifest = $zip->find('META-INF/manifest.xml');

		if ($manifest !== null && str_contains($zip->read($manifest, self::MAX_PART), 'encryption-data'))
			{
			return self::LOCKED;
			}

		foreach ($zip->entries() as $e)
			{
			$n = $e->name;

			if ($e->isFolder)
				{
				continue;
				}

			$macro = (stripos($n, 'Scripts/') === 0)
				|| (stripos($n, 'Basic/') === 0 && preg_match('#/script-l[bc]\.xml\z#i', $n) !== 1);

			if ($macro && !$this->rules->caseAdded('office-macros'))
				{
				return $this->macroMessage($kind);
				}
			}

		return $this->embeddedInZip($zip, '#\AObject \d+\z#');
		}

	// ------------------------------------------------------ other ZIPs

	private function iwork(string $path, KindVerdict $kind): string
		{
		$zip = ZipReader::open(ByteSource::file($path));

		if (($locked = $this->lockedEntries($zip)) !== '')
			{
			return $locked;
			}

		foreach ($zip->entries() as $e)
			{
			if ($e->name === 'Index.zip' || str_starts_with($e->name, 'Index/'))
				{
				return '';
				}
			}

		return $this->mismatch($path, $kind);
		}

	private function epub(string $path, KindVerdict $kind): string
		{
		$zip = ZipReader::open(ByteSource::file($path));

		if (($locked = $this->lockedEntries($zip)) !== '')
			{
			return $locked;
			}

		return $this->firstEntryIs($zip, 'application/epub+zip') ? '' : $this->mismatch($path, $kind);
		}

	/** Scratch, GeoGebra, MuseScore, compressed MusicXML: the entry that defines the kind must be there. */
	private function zipEntry(string $path, KindVerdict $kind, string $needed): string
		{
		$zip = ZipReader::open(ByteSource::file($path));

		if (($locked = $this->lockedEntries($zip)) !== '')
			{
			return $locked;
			}

		foreach ($zip->entries() as $e)
			{
			$hit = str_starts_with($needed, '*.')
				? str_ends_with(strtolower($e->name), strtolower(substr($needed, 1)))
				: $e->name === $needed;

			if ($hit && !$e->isFolder)
				{
				return '';
				}
			}

		return $this->mismatch($path, $kind);
		}

	/**
	 * A plain ZIP holds only what could be uploaded on its own (F3), and
	 * no other archive. P-8 B: an entry with no ending (README, .gitignore)
	 * passes unless it is marked runnable. Names that would unpack outside
	 * the folder ("../x", "/etc/x", "C:\x") are refused.
	 */
	private function zip(string $path): string
		{
		$zip = ZipReader::open(ByteSource::file($path));

		if (($locked = $this->lockedEntries($zip)) !== '')
			{
			return $locked;
			}

		foreach ($zip->entries() as $e)
			{
			if ($e->isFolder)
				{
				continue;
				}

			// E2 6d (finding 26, Danny's A): a link (symlink) is not a file
			// that could be uploaded on its own, and some unpacking programs
			// write through one onto the downloader's own files.
			if (($e->unixMode & 0170000) === 0120000)
				{
				return 'Inside this ZIP, ' . $e->name . ': it is a link to another place on a computer, not a file, so this ZIP is not accepted.'; // word: a folder inside an archive
				}

			foreach ($e->names() as $name)
				{
				$problem = $this->zipName($name, $e);

				if ($problem !== '')
					{
					return 'Inside this ZIP, ' . $name . ': ' . $problem;
					}
				}
			}

		return '';
		}

	private function zipName(string $name, ZipEntry $e): string
		{
		$path = str_replace('\\', '/', $name);

		if (str_starts_with($path, '/') || preg_match('#\A[A-Za-z]:#', $path) === 1 || in_array('..', explode('/', $path), true))
			{
			return 'this name would unpack outside the folder it is unpacked into.'; // word: a folder inside an archive
			}

		$slash   = strrpos($path, '/');
		$base    = $slash === false ? $path : substr($path, $slash + 1);
		$verdict = $this->rules->judge(FileName::clean($base));

		if ($verdict->accepted)
			{
			return in_array($verdict->ending, self::ARCHIVES, true)
				? 'a ZIP may not hold another archive, which would hide what is inside it.'
				: '';
			}

		if ($verdict->never)
			{
			return lcfirst($verdict->refusal);
			}

		// No ending, or only a leading dot (".gitignore")
		$plain = !str_contains(ltrim($base, '.'), '.');

		if ($plain)
			{
			return $e->runnable() ? 'it is marked as a program that runs when opened.' : '';
			}

		return lcfirst($verdict->refusal);
		}

	// ----------------------------------------------------- added kinds

	/** Any content, except content that is itself a kind not accepted here. */
	private function added(string $path, KindVerdict $kind): string
		{
		$risky = ContentSniffer::riskyKind($path);

		if ($risky !== '' && $this->rules->blocked($risky))
			{
			$what = ContentSniffer::describe($path);

			return 'This file is named .' . $kind->ending . ' but contains ' . ($what !== '' ? $what : 'a .' . $risky . ' file') . ', which is not accepted on this site.'; // word: a computer file
			}

		return '';
		}

	// ----------------------------------------------------------- helpers

	private function lockedEntries(ZipReader $zip): string
		{
		foreach ($zip->entries() as $e)
			{
			if ($e->encrypted)
				{
				return self::LOCKED;
				}
			}

		return '';
		}

	private function firstEntryIs(ZipReader $zip, string $mimetype): bool
		{
		$first = $zip->entries()[0] ?? null;

		return $first !== null
			&& $first->name === 'mimetype'
			&& $first->method === 0
			&& trim($zip->read($first, 256)) === $mimetype;
		}

	/** Embedded objects in a ZIP-based file, at entries whose names match $pattern. */
	private function embeddedInZip(ZipReader $zip, string $pattern): string
		{
		if ($this->rules->caseAdded('office-objects'))
			{
			return '';
			}

		foreach ($zip->entries() as $e)
			{
			if ($e->isFolder || preg_match($pattern, $e->name) !== 1)
				{
				continue;
				}

			if ($e->size > self::MAX_EMBEDDED)
				{
				return self::OBJECTS;
				}

			$data = $zip->read($e, self::MAX_EMBEDDED);

			if (str_starts_with($data, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"))
				{
				try
					{
					if ($this->cfbDangerous(CfbReader::open(ByteSource::bytes($data)), true))
						{
						return self::OBJECTS;
						}
					}
				catch (ReadError)
					{
					return self::OBJECTS;
					}
				}
			}

		return '';
		}

	/**
	 * A package or old equation object anywhere in an old-format container:
	 * by its class id, by the stream a package keeps the wrapped file in
	 * ("\1Ole10Native"), by the stream an equation keeps its data in, or
	 * by the program name written in its "\1CompObj" stream.
	 */
	private function cfbDangerous(CfbReader $cfb, bool $checkRoot): bool
		{
		if ($checkRoot && in_array($cfb->rootClsid(), self::DANGEROUS_CLSIDS, true))
			{
			return true;
			}

		foreach ($cfb->entries() as $e)
			{
			if (in_array($e['clsid'], self::DANGEROUS_CLSIDS, true))
				{
				return true;
				}

			if ($e['type'] !== 'stream')
				{
				continue;
				}

			if ($e['name'] === "\x01Ole10Native" || strcasecmp($e['name'], 'Equation Native') === 0)
				{
				return true;
				}

			if ($e['name'] === "\x01CompObj" && $e['size'] <= 4096)
				{
				if (preg_match('/Package|Equation\.[0-9]/', $cfb->read($e['path'], 4096)) === 1)
					{
					return true;
					}
				}
			}

		return false;
		}

	/**
	 * The start of an RTF object's data (OLE1): version(4), format(4),
	 * then the class name, length-prefixed. Safe unless it is a package or
	 * an old equation, or cannot be read.
	 */
	private function oleClassIsSafe(string $head): bool
		{
		if (strlen($head) < 12)
			{
			return false;
			}

		$len = unpack('V', $head, 8)[1];

		if ($len < 1 || $len > 256 || strlen($head) < 12 + $len)
			{
			return false;
			}

		$class = rtrim(substr($head, 12, $len), "\0");

		return preg_match('/\A[\x20-\x7E]+\z/', $class) === 1
			&& preg_match('/\A(Package|Packager|Equation\.\d|OLE2Link)/i', $class) !== 1;
		}

	private function isCfb(ByteSource $src): bool
		{
		return $src->size() >= 8 && $src->read(0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
		}

	private function macroMessage(KindVerdict $kind): string
		{
		$plain = self::PLAIN[$kind->ending] ?? $kind->ending;

		return 'This file contains macros, which are not accepted on this site. Save it without macros, as .' . $plain . ', and upload again.'; // word: a computer file
		}

	private function mismatch(string $path, KindVerdict $kind): string
		{
		$what = ContentSniffer::describe($path);

		return $what !== ''
			? 'This file is named .' . $kind->ending . ' but contains ' . $what . '. Rename it, or choose the right file.' // word: a computer file
			: 'This file does not hold what a .' . $kind->ending . ' file holds. It may be damaged, or be another kind of file renamed.'; // word: a computer file
		}

	private function damaged(string $path, KindVerdict $kind): string
		{
		return 'This .' . $kind->ending . ' file could not be read. It may be damaged, or be another kind of file renamed.'; // word: a computer file
		}
	}
