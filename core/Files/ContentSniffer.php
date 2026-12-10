<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\CfbReader;
use Bfm\Core\Files\Read\ReadError;
use Bfm\Core\Files\Read\ZipReader;

/**
 * What a file's content is, regardless of its name (C4 §4 step 6).
 *
 * riskyKind(): for an added kind, which accepts any content, the one thing
 * checked is that the content is not itself a kind on the warning or refuse
 * list ("drawing.dwg" that is really a Windows program). Returns that kind
 * as an ending from kinds.php, or '' for anything else.
 *
 * describe(): a few plain words for the mismatch message ("This file is
 * named .jpg but contains a PDF."), or '' when the kind is not one people
 * would recognise.
 */
final class ContentSniffer
	{
	private const HEAD = 8192;

	private const MSI_CLSID = '000C1084-0000-0000-C000-000000000046';

	public static function riskyKind(string $path): string
		{
		$src  = ByteSource::file($path);
		$size = $src->size();
		$head = $src->read(0, min($size, self::HEAD));

		// Programs: Windows, Linux, macOS; Java classes and macOS universal programs
		if (str_starts_with($head, 'MZ') || str_starts_with($head, "\x7FELF"))
			{
			return 'exe';
			}

		foreach (["\xFE\xED\xFA\xCE", "\xCE\xFA\xED\xFE", "\xFE\xED\xFA\xCF", "\xCF\xFA\xED\xFE"] as $macho)
			{
			if (str_starts_with($head, $macho))
				{
				return 'app';
				}
			}

		if (str_starts_with($head, "\xCA\xFE\xBA\xBE"))
			{
			return 'jar';
			}

		if (str_starts_with($head, "L\0\0\0\x01\x14\x02\0"))
			{
			return 'lnk';
			}

		if (str_starts_with($head, 'ITSF'))
			{
			return 'chm';
			}

		if (str_starts_with($head, "\xC5\xD0\xD3\xC6"))
			{
			return 'eps';
			}

		if (str_starts_with($head, '%!'))
			{
			return str_contains(strtok(substr($head, 0, 200), "\r\n") ?: '', 'EPSF') ? 'eps' : 'ps';
			}

		if (str_starts_with($head, 'conectix'))
			{
			return 'vhd';
			}

		if (str_starts_with($head, 'vhdxfile'))
			{
			return 'vhdx';
			}

		// Text kinds: look past a byte-order mark and spaces; UTF-16 too.
		$text = self::asText($head);
		$low  = strtolower(ltrim($text));

		if (str_contains($low, '<?php') || preg_match('/<\?=/', $low) === 1)
			{
			return 'php';
			}

		if (str_starts_with($low, '#!'))
			{
			return 'sh';
			}

		if (str_starts_with($low, 'regedit4') || str_starts_with($low, 'windows registry editor'))
			{
			return 'reg';
			}

		if (str_starts_with($low, '[internetshortcut]'))
			{
			return 'url';
			}

		if (str_starts_with($low, '[shell]'))
			{
			return 'scf';
			}

		if (preg_match('/\A(<!--.*?-->\s*)*<(!doctype\s+html|html|head|body|script|iframe|hta:)/s', $low) === 1)
			{
			return 'html';
			}

		if (preg_match('/\A(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!doctype\s+svg[^>]*>\s*)?<svg[\s>]/s', $low) === 1)
			{
			return 'svg';
			}

		// Disk images are marked away from the start.
		if ($size > 32774 && $src->read(32769, 5) === 'CD001')
			{
			return 'iso';
			}

		if ($size >= 512)
			{
			$tail = $src->read($size - 512, 8);

			if (str_starts_with($tail, 'koly'))
				{
				return 'dmg';
				}

			if ($tail === 'conectix')
				{
				return 'vhd';
				}
			}

		// Containers: an installer or a macro file inside an old Office
		// container; a Java or Android program inside a ZIP.
		try
			{
			if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"))
				{
				$cfb = CfbReader::open($src);

				if ($cfb->rootClsid() === self::MSI_CLSID)
					{
					return 'msi';
					}

				foreach ($cfb->entries() as $e)
					{
					if (in_array(strtoupper($e['name']), ['MACROS', '_VBA_PROJECT_CUR', 'VBA', '_VBA_PROJECT'], true))
						{
						return 'docm';
						}
					}
				}

			if (str_starts_with($head, "PK\x03\x04"))
				{
				$zip = ZipReader::open($src);

				foreach ($zip->entries() as $e)
					{
					$n = strtolower($e->name);

					if ($n === 'meta-inf/manifest.mf')
						{
						return 'jar';
						}

					if ($n === 'androidmanifest.xml')
						{
						return 'apk';
						}

					if (str_ends_with($n, 'vbaproject.bin'))
						{
						return 'docm';
						}
					}
				}
			}
		catch (ReadError)
			{
			// a damaged container is judged by its name like anything else
			}

		return '';
		}

	public static function describe(string $path): string
		{
		$finfo = new \finfo(FILEINFO_MIME_TYPE);
		$mime  = (string) $finfo->file($path);

		$words = [
			'application/pdf'                => 'a PDF',
			'image/jpeg'                     => 'a JPEG picture',
			'image/png'                      => 'a PNG picture',
			'image/gif'                      => 'a GIF picture',
			'image/webp'                     => 'a WebP picture',
			'image/heic'                     => 'an iPhone photo (HEIC)',
			'image/heif'                     => 'an iPhone photo (HEIC)',
			'image/tiff'                     => 'a TIFF picture',
			'image/bmp'                      => 'a BMP picture',
			'image/svg+xml'                  => 'an SVG picture',
			'text/html'                      => 'a web page',
			'text/plain'                     => 'plain text',
			'application/zip'                => 'a ZIP file',
			'application/x-dosexec'          => 'a Windows program',
			'application/vnd.microsoft.portable-executable' => 'a Windows program',
			'application/x-msi'              => 'a Windows installer',
			'application/msword'             => 'an old Word file',
			'application/vnd.ms-excel'       => 'an old Excel file',
			'application/vnd.ms-powerpoint'  => 'an old PowerPoint file',
			'application/x-ole-storage'      => 'an old Office file',
			'application/cdfv2'              => 'an old Office file',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'a Word file (.docx)',
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'an Excel file (.xlsx)',
			'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'a PowerPoint file (.pptx)',
			'application/vnd.oasis.opendocument.text'         => 'a LibreOffice text file (.odt)',
			'application/vnd.oasis.opendocument.spreadsheet'  => 'a LibreOffice spreadsheet (.ods)',
			'application/vnd.oasis.opendocument.presentation' => 'a LibreOffice presentation (.odp)',
			'application/epub+zip'           => 'an EPUB book',
			'application/rtf'                => 'an RTF document',
			'text/rtf'                       => 'an RTF document',
			'video/mp4'                      => 'an MP4 video',
			'video/quicktime'                => 'a QuickTime video',
			'video/webm'                     => 'a WebM video',
			'audio/mpeg'                     => 'an MP3',
			'audio/x-wav'                    => 'a WAV sound file',
			'audio/wav'                      => 'a WAV sound file',
			];

		if (isset($words[strtolower($mime)]))
			{
			return $words[strtolower($mime)];
			}

		return match (self::riskyKind($path))
			{
			'exe', 'app'  => 'a program',
			'msi'         => 'a Windows installer',
			'html'        => 'a web page',
			'svg'         => 'an SVG picture',
			'php'         => 'a PHP script',
			'sh'          => 'a script',
			default       => '',
			};
		}

	/** $head as UTF-8 text when it is UTF-16 with a byte-order mark; else as it is, less a UTF-8 mark. */
	private static function asText(string $head): string
		{
		if (str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF"))
			{
			$body = substr($head, 2, (strlen($head) - 2) & ~1);

			return (string) @mb_convert_encoding($body, 'UTF-8', str_starts_with($head, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
			}

		return str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head;
		}
	}
