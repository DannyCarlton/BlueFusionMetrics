<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/no-phar.php';   // the phar reader off (M1 Part 6b step 15c)

/**
 * Self-test for bin/compat-check.php.
 *
 * A linter nobody tests is a linter that quietly stops working. This runs the
 * checker against a fixture of known-bad and known-good code and asserts that
 * every rule fires where it should and stays silent where it should not.
 *
 * Run it after touching compat-check.php or polyfill.php:
 *
 *   php bin\compat-selftest.php
 *
 * Exit codes: 0 all rules behaved, 1 at least one rule is broken.
 */

define('BFM_COMPAT_CHECK_LIB', true);
require __DIR__ . '/compat-check.php';

$root    = dirname(__DIR__);
$fixture = $root . '/tests/compat/fixture-violations.php.txt';

if (!is_file($fixture))
	{
	fwrite(STDERR, "Fixture missing: {$fixture}\n");
	exit(1);
	}

/**
 * Rules that must fire, and the minimum number of times.
 *
 * Counts are minimums rather than exact figures so that adding cases to the
 * fixture does not break the test. A rule silently dying still fails, which is
 * the failure mode that matters.
 */
$expected = [
	'non-canonical-cast'   => 4,
	'backtick-operator'    => 1,
	'dollar-curly'         => 1,
	'deprecated-function'  => 1,
	'deprecated-constant'  => 2,
	'filter-default'       => 1,
	'partial-callable'     => 2,
	'case-semicolon'       => 3,
	'unshimmed-function'   => 2,
	'implicit-nullable'    => 2,
	'dynamic-property'     => 2,
	'legacy-serialization' => 1,
];

$checker  = new CompatChecker($fixture, (string) file_get_contents($fixture), $root);
$findings = $checker->run();

$byRule = [];
foreach ($findings as $f)
	{
	$byRule[$f->rule] = ($byRule[$f->rule] ?? 0) + 1;
	}

$failures = [];

// 1. Every expected rule fired often enough.
foreach ($expected as $rule => $minimum)
	{
	$actual = $byRule[$rule] ?? 0;

	if ($actual === 0)
		{
		$failures[] = "RULE DEAD      {$rule} produced no findings at all. "
			. 'Either the rule is broken or the fixture no longer contains its pattern.';
		}
	elseif ($actual < $minimum)
		{
		$failures[] = "UNDER-COUNT    {$rule} fired {$actual} time(s), expected at least {$minimum}.";
		}
	}

// 2. Nothing fired on a line the fixture marks OK.
$lines = file($fixture, FILE_IGNORE_NEW_LINES);

foreach ($findings as $f)
	{
	$line = $lines[$f->line - 1] ?? '';

	if (str_contains($line, '// OK'))
		{
		$failures[] = sprintf(
			'FALSE POSITIVE line %d [%s] on a line marked OK: %s',
			$f->line,
			$f->rule,
			trim($line)
		);
		}
	}

// 3. Every line marked with a rule name got that rule on that line.
//    Counts alone let a wrong finding stand in for a missing right one
//    (added 2026-09-22 after exactly that hid two false positives).
$hits = [];
foreach ($findings as $f)
	{
	$hits[$f->line][$f->rule] = true;
	}

foreach ($lines as $index => $text)
	{
	if (!preg_match('~//\s*([a-z0-9-]+)~', $text, $m) || !isset($expected[$m[1]]))
		{
		continue;
		}
	$lineNo = $index + 1;
	if (!isset($hits[$lineNo][$m[1]]))
		{
		$failures[] = sprintf(
			'MISSED         line %d should fire [%s]: %s',
			$lineNo,
			$m[1],
			trim($text)
		);
		}
	}

// 4. No rule fired that the fixture does not expect at all.
foreach ($byRule as $rule => $count)
	{
	if (!isset($expected[$rule]))
		{
		$failures[] = "UNEXPECTED     {$rule} fired {$count} time(s) but is not in the expected list. "
			. 'Add it to $expected if the rule is new, or investigate if it is not.';
		}
	}

// -------------------------------------------------------------------- report

echo "compat-selftest\n";
echo str_repeat('-', 60) . "\n";

foreach ($expected as $rule => $minimum)
	{
	printf(
		"  %-22s %s  (%d found, %d required)\n",
		$rule,
		($byRule[$rule] ?? 0) >= $minimum ? 'pass' : 'FAIL',
		$byRule[$rule] ?? 0,
		$minimum
	);
	}

echo str_repeat('-', 60) . "\n";

if ($failures === [])
	{
	printf(
		"All %d rules verified. %d findings on the fixture, 0 false positives.\n",
		count($expected),
		count($findings)
	);
	exit(0);
	}

foreach ($failures as $failure)
	{
	echo $failure . "\n";
	}

printf("\n%d problem(s). The checker cannot be trusted until these are fixed.\n", count($failures));
exit(1);
