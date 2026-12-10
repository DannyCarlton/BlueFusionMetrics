<?php
declare(strict_types=1);

namespace Bfm\Core\Text;

/**
 * Unicode's composed form (NFC) for tag and file names: a letter typed with a
 * separate accent mark becomes the one accented letter, so "é" typed two ways
 * is one name (C4, C5). E2 decisions 7 A (12-10): the same on every host.
 *
 * compose() uses PHP's intl (Normalizer) when the host has it. Without intl,
 * fallback() does the same work from core/Text/nfc-table.php, a plain data
 * table worked out once with intl by bin/nfc-table.php (as search's
 * fold-table.php). Hangul syllables are joined and split by Unicode's own
 * arithmetic, not by the table. c5-selftest compares fallback() with intl
 * over every code point the table's Unicode version knows.
 *
 * The steps are Unicode's (UAX #15): each character split into its full
 * canonical decomposition, the marks in each run put in order of their
 * combining class, then joined back pairwise where nothing between blocks.
 */
final class Nfc
	{
	private const S_BASE  = 0xAC00;
	private const L_BASE  = 0x1100;
	private const V_BASE  = 0x1161;
	private const T_BASE  = 0x11A7;
	private const L_COUNT = 19;
	private const V_COUNT = 21;
	private const T_COUNT = 28;
	private const N_COUNT = 588;     // V_COUNT * T_COUNT
	private const S_COUNT = 11172;   // L_COUNT * N_COUNT

	/** @var array{unicode:string, ccc:array<int,int>, decomp:array<int,list<int>>, comp:array<int,array<int,int>>}|null */
	private static ?array $table = null;

	/** The composed form; text that is not valid UTF-8 is returned as it came. */
	public static function compose(string $text): string
		{
		if (class_exists(\Normalizer::class))
			{
			$normal = \Normalizer::normalize($text, \Normalizer::FORM_C);

			return is_string($normal) ? $normal : $text;
			}

		return self::fallback($text);
		}

	/** compose() without intl. Public for c5-selftest. */
	public static function fallback(string $text): string
		{
		// Below U+0300 every character is already composed and none joins
		// the one before it. Not valid UTF-8: preg_match gives false.
		if ($text === '' || preg_match('/[\x{0300}-\x{10FFFF}]/u', $text) !== 1)
			{
			return $text;
			}

		$t    = self::table();
		$ccc  = $t['ccc'];
		$cps  = [];

		// 1. Split.
		foreach (mb_str_split($text, 1, 'UTF-8') as $ch)
			{
			$cp = mb_ord($ch, 'UTF-8');

			if ($cp >= self::S_BASE && $cp < self::S_BASE + self::S_COUNT)
				{
				$s     = $cp - self::S_BASE;
				$cps[] = self::L_BASE + intdiv($s, self::N_COUNT);
				$cps[] = self::V_BASE + intdiv($s % self::N_COUNT, self::T_COUNT);

				if ($s % self::T_COUNT !== 0)
					{
					$cps[] = self::T_BASE + $s % self::T_COUNT;
					}
				}
			elseif (isset($t['decomp'][$cp]))
				{
				foreach ($t['decomp'][$cp] as $d)
					{
					$cps[] = $d;
					}
				}
			else
				{
				$cps[] = $cp;
				}
			}

		// 2. Marks in order of their combining class (stable).
		$n = count($cps);

		for ($i = 1; $i < $n; $i++)
			{
			$c  = $cps[$i];
			$cc = $ccc[$c] ?? 0;

			if ($cc === 0)
				{
				continue;
				}

			$j = $i;

			while ($j > 0 && ($ccc[$cps[$j - 1]] ?? 0) > $cc)
				{
				$cps[$j] = $cps[$j - 1];
				$j--;
				}

			$cps[$j] = $c;
			}

		// 3. Join. A character joins the last starter unless a character
		// between them has class 0 or a class at least its own.
		$out     = [];
		$starter = -1;
		$lastCc  = 0;

		foreach ($cps as $c)
			{
			$cc = $ccc[$c] ?? 0;

			if ($starter >= 0 && (count($out) - 1 === $starter || ($lastCc !== 0 && $lastCc < $cc)))
				{
				$joined = self::pair($out[$starter], $c, $t['comp']);

				if ($joined !== null)
					{
					$out[$starter] = $joined;
					continue;
					}
				}

			if ($cc === 0)
				{
				$starter = count($out);
				}

			$out[]  = $c;
			$lastCc = $cc;
			}

		$result = '';

		foreach ($out as $c)
			{
			$result .= mb_chr($c, 'UTF-8');
			}

		return $result;
		}

	/** The Unicode version the table was made from ("15.1"). */
	public static function tableVersion(): string
		{
		return self::table()['unicode'];
		}

	/** @param array<int,array<int,int>> $comp */
	private static function pair(int $a, int $b, array $comp): ?int
		{
		if ($a >= self::L_BASE && $a < self::L_BASE + self::L_COUNT && $b >= self::V_BASE && $b < self::V_BASE + self::V_COUNT)
			{
			return self::S_BASE + (($a - self::L_BASE) * self::V_COUNT + ($b - self::V_BASE)) * self::T_COUNT;
			}

		if ($a >= self::S_BASE && $a < self::S_BASE + self::S_COUNT && ($a - self::S_BASE) % self::T_COUNT === 0
			&& $b > self::T_BASE && $b < self::T_BASE + self::T_COUNT)
			{
			return $a + ($b - self::T_BASE);
			}

		return $comp[$a][$b] ?? null;
		}

	/** @return array{unicode:string, ccc:array<int,int>, decomp:array<int,list<int>>, comp:array<int,array<int,int>>} */
	private static function table(): array
		{
		if (self::$table === null)
			{
			$path = __DIR__ . '/nfc-table.php';
			$t    = is_file($path) ? require $path : null;

			if (!is_array($t) || !isset($t['unicode'], $t['ccc'], $t['decomp'], $t['comp']))
				{
				throw new \LogicException('core/Text/nfc-table.php is missing: run bin/nfc-table.php.');
				}

			self::$table = $t;
			}

		return self::$table;
		}
	}
