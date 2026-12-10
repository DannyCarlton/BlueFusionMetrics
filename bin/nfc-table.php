<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/no-phar.php';   // the phar reader off (M1 Part 6b step 15c)

/**
 * Writes core/Text/nfc-table.php: what core/Text/Nfc.php needs to put tag and
 * file names in Unicode's composed form on a host without PHP's intl
 * extension (E2 decisions 7 A, 12-10). A maintainer's tool, not part of
 * running the site; it needs intl to work the table out.
 *
 * From every code point this PHP's intl knows (Hangul syllables left out:
 * Nfc does those by Unicode's arithmetic):
 *   ccc     its canonical combining class, where not 0
 *   decomp  its full canonical decomposition (NFD of the character alone)
 *   comp    first => second => the character, for each canonical
 *           decomposition of two that NFC puts back together (so Unicode's
 *           composition exclusions and singletons are left out)
 *
 * Unicode keeps these fixed for every character once assigned, so a table
 * from a newer Unicode gives the same answers for older characters.
 *
 *   php bin\nfc-table.php          write the table
 *   php bin\nfc-table.php --check  compare only; exit 1 if it differs
 *                                  (2 if this PHP's Unicode is not the table's)
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("nfc-table is CLI only.\n");
	}

if (!class_exists(\Normalizer::class) || !class_exists(\IntlChar::class))
	{
	fwrite(STDERR, "nfc-table needs PHP's intl extension (Normalizer, IntlChar) to work the table out.\n");
	exit(2);
	}

$uv      = \IntlChar::getUnicodeVersion();
$unicode = $uv[0] . '.' . $uv[1];

$ccc    = [];
$decomp = [];
$comp   = [];

for ($cp = 0; $cp <= 0x10FFFF; $cp++)
	{
	if (($cp >= 0xD800 && $cp <= 0xDFFF) || ($cp >= 0xAC00 && $cp <= 0xD7A3) || !\IntlChar::isdefined($cp))
		{
		continue;
		}

	$class = \IntlChar::getCombiningClass($cp);

	if ($class > 0)
		{
		$ccc[$cp] = $class;
		}

	$ch = mb_chr($cp, 'UTF-8');
	$d  = \Normalizer::normalize($ch, \Normalizer::FORM_D);

	if (is_string($d) && $d !== $ch)
		{
		$decomp[$cp] = array_map(static fn (string $c): int => mb_ord($c, 'UTF-8'), mb_str_split($d, 1, 'UTF-8'));
		}

	$raw = \Normalizer::getRawDecomposition($ch);

	if (is_string($raw))
		{
		$parts = mb_str_split($raw, 1, 'UTF-8');

		if (count($parts) === 2 && \Normalizer::normalize($raw, \Normalizer::FORM_C) === $ch)
			{
			$comp[mb_ord($parts[0], 'UTF-8')][mb_ord($parts[1], 'UTF-8')] = $cp;
			}
		}
	}

ksort($comp);

foreach ($comp as &$seconds)
	{
	ksort($seconds);
	}
unset($seconds);

$hex   = static fn (int $cp): string => sprintf('0x%04X', $cp);
$lines = [];

// ccc: eight a line.
$row = [];
foreach ($ccc as $cp => $class)
	{
	$row[] = $hex($cp) . ' => ' . $class;

	if (count($row) === 8)
		{
		$lines['ccc'][] = "\t\t" . implode(', ', $row) . ',';
		$row            = [];
		}
	}
if ($row !== [])
	{
	$lines['ccc'][] = "\t\t" . implode(', ', $row) . ',';
	}

foreach ($decomp as $cp => $parts)
	{
	$lines['decomp'][] = "\t\t" . $hex($cp) . ' => [' . implode(', ', array_map($hex, $parts)) . '],';
	}

foreach ($comp as $first => $seconds)
	{
	$pairs = [];

	foreach ($seconds as $second => $cp)
		{
		$pairs[] = $hex($second) . ' => ' . $hex($cp);
		}

	$lines['comp'][] = "\t\t" . $hex($first) . ' => [' . implode(', ', $pairs) . '],';
	}

$file = "<?php\ndeclare(strict_types=1);\n\n"
	. "/**\n"
	. " * Unicode's composed form without intl (E2 decisions 7 A): read by\n"
	. " * core/Text/Nfc.php. Made by bin/nfc-table.php from Unicode " . $unicode . "; do not\n"
	. " * edit by hand. Unicode Character Database data, Unicode License v3.\n"
	. " *\n"
	. " *   ccc     code point => canonical combining class (0 left out)\n"
	. " *   decomp  code point => its full canonical decomposition\n"
	. " *   comp    first => [second => the two joined]\n"
	. " */\n"
	. "return [\n"
	. "\t'unicode' => '" . $unicode . "',\n"
	. "\t'ccc' => [\n" . implode("\n", $lines['ccc']) . "\n\t],\n"
	. "\t'decomp' => [\n" . implode("\n", $lines['decomp']) . "\n\t],\n"
	. "\t'comp' => [\n" . implode("\n", $lines['comp']) . "\n\t],\n"
	. "];\n";

$path  = dirname(__DIR__) . '/core/Text/nfc-table.php';
$count = count($ccc) . ' classes, ' . count($decomp) . ' decompositions, ' . array_sum(array_map('count', $comp)) . ' pairs';

if (in_array('--check', array_slice($argv, 1), true))
	{
	$old = is_file($path) ? require $path : null;

	if (is_array($old) && ($old['unicode'] ?? '') !== $unicode)
		{
		echo "nfc-table.php was made from Unicode " . ($old['unicode'] ?? '?') . "; this PHP's intl has Unicode {$unicode}: not compared.\n";
		exit(2);
		}

	$same = is_file($path) && file_get_contents($path) === $file;
	echo $same ? "nfc-table.php is current (Unicode {$unicode}: {$count}).\n" : "nfc-table.php differs from what this tool makes.\n";
	exit($same ? 0 : 1);
	}

if (file_put_contents($path, $file) === false)
	{
	fwrite(STDERR, "Could not write {$path}.\n");
	exit(1);
	}

echo "Wrote core/Text/nfc-table.php (Unicode {$unicode}: {$count}).\n";
