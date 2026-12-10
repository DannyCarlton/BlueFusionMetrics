<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/no-phar.php';   // the phar reader off (M1 Part 6b step 15c)

/**
 * Writes core/Search/fold-table.php: the letters search treats as the same
 * without their accents (C7 Q7 A, P-3 A). A maintainer's tool, not part of
 * running the site: the table is a plain data file in the package, so
 * every host gives the same results with or without PHP's intl extension.
 * This tool needs intl (Normalizer) to work the table out.
 *
 * For each letter in the ranges below, case-folded: decomposed (NFD), the
 * combining marks removed, put back together (NFC). Where that differs
 * from the letter, the letter maps to it. Then EXTRA: letters whose accent
 * is part of the letter's shape (o with a stroke, d with a bar, dotless
 * i), which decomposition leaves alone.
 *
 * Changing the table changes which words match, so it also means raising
 * SearchWords::RULES (a rebuild of every account's search list).
 *
 *   php bin\search-fold-table.php          write the table
 *   php bin\search-fold-table.php --check  compare only; exit 1 if it differs
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("search-fold-table is CLI only.\n");
	}

if (!class_exists(\Normalizer::class))
	{
	fwrite(STDERR, "search-fold-table needs PHP's intl extension (Normalizer) to work the table out.\n");
	exit(2);
	}

/** First and last code point of each range. */
const RANGES = [
	[0x00C0, 0x024F],   // Latin-1 Supplement letters, Latin Extended-A and B
	[0x0370, 0x03FF],   // Greek
	[0x0400, 0x04FF],   // Cyrillic
	[0x1E00, 0x1EFF],   // Latin Extended Additional (Vietnamese)
	[0x1F00, 0x1FFF],   // Greek Extended
	];

/** Letters decomposition leaves alone. Folded (lower case) forms. */
const EXTRA = [
	'ø' => 'o', 'đ' => 'd', 'ð' => 'd', 'ł' => 'l', 'ħ' => 'h', 'ŧ' => 't',
	'ı' => 'i', 'ŀ' => 'l', 'ƀ' => 'b', 'ƈ' => 'c', 'ɗ' => 'd', 'ƒ' => 'f',
	'ɠ' => 'g', 'ƙ' => 'k', 'ƚ' => 'l', 'ɲ' => 'n', 'ƥ' => 'p', 'ƭ' => 't',
	'ʋ' => 'v', 'ƴ' => 'y', 'ƶ' => 'z', 'ǥ' => 'g', 'æ' => 'ae', 'œ' => 'oe',
	'þ' => 'th',
	];

$table = [];

foreach (RANGES as [$from, $to])
	{
	for ($cp = $from; $cp <= $to; $cp++)
		{
		$ch = mb_chr($cp, 'UTF-8');

		if ($ch === false || preg_match('/\A\p{L}\z/u', $ch) !== 1)
			{
			continue;
			}

		$folded = mb_convert_case($ch, MB_CASE_FOLD, 'UTF-8');

		// Only single folded letters are keys: SearchWords applies the
		// table after case-folding, so a folded letter is what it meets.
		if (mb_strlen($folded, 'UTF-8') !== 1)
			{
			continue;
			}

		$d = \Normalizer::normalize($folded, \Normalizer::FORM_D);

		if (!is_string($d))
			{
			continue;
			}

		$bare = \Normalizer::normalize((string) preg_replace('/\p{Mn}+/u', '', $d), \Normalizer::FORM_C);

		if (is_string($bare) && $bare !== '' && $bare !== $folded)
			{
			$table[$folded] = $bare;
			}
		}
	}

foreach (EXTRA as $from => $to)
	{
	$table[$from] = $to;
	}

// A value that is itself a key (none expected) is followed to its end, so
// one pass of strtr is enough.
foreach ($table as $from => $to)
	{
	$seen = 0;

	while (isset($table[$to]) && $seen++ < 5)
		{
		$to = $table[$to];
		}

	$table[$from] = $to;
	}

uksort($table, static fn (string $a, string $b): int => mb_ord($a, 'UTF-8') <=> mb_ord($b, 'UTF-8'));

$lines = [];

foreach ($table as $from => $to)
	{
	$lines[] = sprintf("\t'%s' => '%s', // U+%04X", $from, $to, mb_ord($from, 'UTF-8'));
	}

$file = "<?php\ndeclare(strict_types=1);\n\n"
	. "/**\n"
	. " * Letters search treats as the same without their accents (C7 Q7 A,\n"
	. " * P-3 A). Made by bin/search-fold-table.php; do not edit by hand.\n"
	. " * Changing it means raising SearchWords::RULES.\n"
	. " *\n"
	. " *   folded letter => the same letter without its accent\n"
	. " */\n"
	. "return [\n" . implode("\n", $lines) . "\n];\n";

$path = dirname(__DIR__) . '/core/Search/fold-table.php';

if (in_array('--check', array_slice($argv, 1), true))
	{
	$same = is_file($path) && file_get_contents($path) === $file;
	echo $same ? "fold-table.php is current (" . count($table) . " letters).\n" : "fold-table.php differs from what this tool makes.\n";
	exit($same ? 0 : 1);
	}

if (!is_dir(dirname($path)))
	{
	mkdir(dirname($path), 0775, true);
	}

file_put_contents($path, $file);
echo 'Wrote core/Search/fold-table.php: ' . count($table) . " letters.\n";
