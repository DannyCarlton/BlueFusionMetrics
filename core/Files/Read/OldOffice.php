<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * What an old Word or Excel file holds that matters to C4 F4b, read from
 * its container (CfbReader). Reports; decides nothing.
 *
 * Report keys:
 *   main        the stream that makes it this kind is there (WordDocument;
 *               Workbook or Book). False: it is some other old Office file.
 *   vba         a VBA macro project is inside (Word: the Macros storage;
 *               Excel: _VBA_PROJECT_CUR; either: any VBA storage or
 *               _VBA_PROJECT stream, wherever it sits)
 *   macroSheets Excel 4.0 macro sheets in the workbook's sheet list
 *   encrypted   locked with a password. Excel hides the sheet list's kinds
 *               under the lock, so a locked xls cannot be checked
 *   old         Word 6/95 or earlier (WordBasic macros live inside the main
 *               stream, where this does not look); Excel 95 is read
 *   objects     embedded objects (Word: ObjectPool storage; Excel: MBD...
 *               storages), counted, for a later decision
 */
final class OldOffice
	{
	private const MAX_RECORDS = 2000000;
	private const CHUNK       = 65536;

	/** @return array{main:bool, vba:bool, macroSheets:int, encrypted:bool, old:bool, objects:int} */
	public static function word(CfbReader $cfb): array
		{
		$r = self::common($cfb);

		if (!$cfb->has('WordDocument'))
			{
			return $r;
			}

		$r['main'] = true;

		if ($cfb->size('WordDocument') < 12)
			{
			throw new ReadError('truncated', 'WordDocument is too short.');
			}

		$fib  = $cfb->readPart('WordDocument', 0, 12);
		$nFib = unpack('v', $fib, 2)[1];

		if (unpack('v', $fib, 0)[1] !== 0xA5EC)
			{
			throw new ReadError('malformed', 'WordDocument does not start as a Word file.');
			}

		// Word 97 and later write nFib 0x00C1 here (later versions keep it).
		$r['old']       = $nFib < 0x00C1;
		$r['encrypted'] = (unpack('v', $fib, 0x0A)[1] & 0x0100) !== 0;
		$r['objects']   = count(array_filter($cfb->entries(), static fn (array $e): bool => $e['type'] === 'storage' && substr_count($e['path'], '/') === 1 && stripos($e['path'], 'ObjectPool/') === 0));

		return $r;
		}

	/** @return array{main:bool, vba:bool, macroSheets:int, encrypted:bool, old:bool, objects:int} */
	public static function excel(CfbReader $cfb): array
		{
		$r      = self::common($cfb);
		$stream = $cfb->has('Workbook') ? 'Workbook' : ($cfb->has('Book') ? 'Book' : '');

		if ($stream === '')
			{
			return $r;
			}

		$r['main']    = true;
		$r['objects'] = count(array_filter($cfb->entries(), static fn (array $e): bool => $e['type'] === 'storage' && !str_contains($e['path'], '/') && str_starts_with(strtoupper($e['name']), 'MBD')));

		// The globals part of the workbook: records [type u16][length u16][data],
		// from BOF to EOF. Read in chunks; only record headers and the few
		// records that matter are looked at.
		$size  = $cfb->size($stream);
		$pos   = 0;
		$buf   = '';
		$bufAt = 0;
		$first = true;

		$get = static function (int $at, int $n) use ($cfb, $stream, $size, &$buf, &$bufAt): string
			{
			if ($at + $n > $size)
				{
				throw new ReadError('truncated', 'The workbook ends inside a record.');
				}

			if ($at < $bufAt || $at + $n > $bufAt + strlen($buf))
				{
				$bufAt = $at;
				$buf   = $cfb->readPart($stream, $at, min($size - $at, max($n, self::CHUNK)));
				}

			return substr($buf, $at - $bufAt, $n);
			};

		for ($k = 0; ; $k++)
			{
			if ($k >= self::MAX_RECORDS)
				{
				throw new ReadError('too-large', 'The workbook has more records than any real one.');
				}

			if ($pos + 4 > $size)
				{
				throw new ReadError('truncated', 'The workbook ends before its sheet list does.');
				}

			$head = $get($pos, 4);
			$type = unpack('v', $head, 0)[1];
			$len  = unpack('v', $head, 2)[1];

			if ($len > 8224)
				{
				throw new ReadError('malformed', 'A workbook record is longer than Excel allows.');
				}

			$data = $type === 0x0809 || $type === 0x0085 || $type === 0x002F ? $get($pos + 4, $len) : '';

			if ($first)
				{
				// BOF of the globals substream (BIFF5/8): dt 0x0005
				if ($type !== 0x0809 || $len < 4 || unpack('v', $data, 2)[1] !== 0x0005)
					{
					throw new ReadError('malformed', 'The workbook does not start with its globals.');
					}

				$first = false;
				}
			elseif ($type === 0x002F)
				{
				$r['encrypted'] = true;
				break;
				}
			elseif ($type === 0x0085)
				{
				// BoundSheet: lbPlyPos(4) hsState(1) dt(1) name
				if ($len < 6)
					{
					throw new ReadError('malformed', 'A sheet entry is too short.');
					}

				if (ord($data[5]) === 0x01)
					{
					$r['macroSheets']++;
					}
				}
			elseif ($type === 0x000A)
				{
				break;
				}
			elseif ($type === 0x0809)
				{
				throw new ReadError('malformed', 'A second start record inside the workbook globals.');
				}

			$pos += 4 + $len;
			}

		return $r;
		}

	/** @return array{main:bool, vba:bool, macroSheets:int, encrypted:bool, old:bool, objects:int} */
	private static function common(CfbReader $cfb): array
		{
		$vba = false;

		foreach ($cfb->entries() as $e)
			{
			$name = strtoupper($e['name']);

			if (($e['type'] === 'storage' && in_array($name, ['MACROS', '_VBA_PROJECT_CUR', 'VBA'], true))
				|| ($e['type'] === 'stream' && $name === '_VBA_PROJECT'))
				{
				$vba = true;
				}
			}

		return ['main' => false, 'vba' => $vba, 'macroSheets' => 0, 'encrypted' => false, 'old' => false, 'objects' => 0];
		}
	}
