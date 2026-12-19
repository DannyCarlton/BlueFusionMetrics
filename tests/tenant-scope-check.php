<?php
declare(strict_types=1);

/**
 * The tenant-scope check (E2 Part 7b): every query in core/ that names a
 * tenant table (one with an account_id column) either goes through
 * TenantRepository::scoped() (whose {SCOPE} the class itself enforces) or
 * names account_id in its own SQL. In the repository only; it never ships.
 *
 *   php tests/tenant-scope-check.php [-v] [--root=<a copy of the package>]
 *
 * How it reads: the tenant tables from core/migrations ($t->tenant() in a
 * create, account_id in a CREATE TABLE or an ALTER TABLE ... ADD COLUMN);
 * then every ->scoped(), ->unscoped(), ->prepare(), ->query(), ->exec() and
 * ->run() call in core/ (migrations aside), by PHP's own tokenizer. Its SQL
 * is the string literals of the first argument; when that argument is one
 * variable, the literals assigned to it (= and .=) earlier in the same
 * function. A call holding no SQL word is not a query ($request->query('q')),
 * unless its argument is built at run time, when it is "unread".
 *
 * Two lists hold what was read by hand (E2 6b, 12-08; this check, 12-09):
 *   SITE_WIDE  functions whose queries name a tenant table without account_id
 *              on purpose (they work across every account);
 *   UNREAD     functions whose SQL is built at run time, so this check cannot
 *              see it.
 * Each entry is "file::function" => [how many, why]. The check fails on a
 * query in neither list, on a count that differs (a new query in a listed
 * function must be read too), and on an entry that matches nothing (so the
 * lists never hold stale lines). -v prints every query it read.
 *
 * Exit 0 when clean, 1 when not.
 */

const SITE_WIDE = [
	'core/Auth/KnownBrowsers.php::purgeStale'          => [1, 'hourly clean-up: browsers unseen for KnownBrowsers::DAYS days, in every account'],
	'core/Cron/CleanupJob.php::emptySentMail'          => [1, 'hourly clean-up: a sent mail\'s text emptied (C8 P-2 A), in every account'],
	'core/Cron/CleanupJob.php::run'                    => [8, 'hourly clean-up by age (C6 P-4): ended sessions, challenges, tokens, reset requests, login tries, resend marks, browsers, old mail, in every account'],
	'core/Mail/MailQueue.php::sendDue'                 => [3, 'the mail sender works one queue for every account: due rows, the claim by id, the claimed row by id'],
	'core/Mail/MailQueue.php::recoverStuck'            => [1, 'the mail sender puts back rows a stopped process left "sending", in every account'],
	'core/Mail/MailQueue.php::attempt'                 => [1, 'the mail sender, by the id it claimed'],
	'core/Mail/MailQueue.php::finish'                  => [1, 'the mail sender, by the id it claimed'],
	'core/Modules/ModuleAdminService.php::onAnywhere'  => [1, 'which modules are on in any account: a module\'s files are the whole site\'s'],
	'core/Modules/ModuleKinds.php::inUse'              => [1, 'removing or updating a module is refused while any account has a project of its kinds (P13-Q6 A)'],
	'core/Modules/ModuleRemover.php::plan'             => [4, '"Remove from the site": refused while any account has it on or deleting; counts what removal takes from every account'],
	'core/Modules/ModuleRemover.php::run'              => [7, '"Remove from the site" takes the module\'s settings, grants, words, notifications, account rows, cursors and download receipts from every account (P17-Q3 A)'],
	'core/Notify/NotifyMailJob.php::moveLate'          => [1, 'the notify job moves mail waiting too long to the daily summary, by age, in every account'],
	];

const UNREAD = [
	'core/Db/Schema/Schema.php::create'                => [1, 'a migration\'s CREATE TABLE, written by Blueprint::toSql(): not a row query'],
	'core/Modules/ModuleData.php::plan'                => [1, 'fileQueries(): each holds "l.`account_id` = :a" and joins files on the same account_id'],
	'core/Modules/ModuleData.php::write'               => [1, 'fileQueries(): as plan()'],
	'core/Update/DatabaseBackup.php::settled'          => [1, 'SET SESSION: the connection\'s own settings put back, no row'],
	'core/Update/DatabaseRestore.php::make'            => [1, 'a CREATE TABLE from the backup\'s own file, checked against its SHA-256'],
	'core/Update/DatabaseRestore.php::rows'            => [1, 'the INSERTs of the whole site\'s backup: every account\'s rows on purpose (UPD Part 3)'],
	'core/Update/DatabaseRestore.php::settled'         => [1, 'as DatabaseBackup::settled'],
	'core/services.php::(file)'                        => [1, 'the CodeBase Engine\'s query runner for module sheets: SheetHostBfm writes "`account_id` = ?" into every query on a module table (its "What every query on a module table must meet")'],
	];

$base    = dirname(__DIR__);
$verbose = false;

foreach (array_slice($argv, 1) as $a)
	{
	if ($a === '-v')
		{
		$verbose = true;
		}
	elseif (preg_match('/\A--root=(\S+)\z/', $a, $m) === 1 && is_dir($m[1] . '/core/migrations'))
		{
		$base = rtrim($m[1], '/\\');   // a copy of the package, for trying the check on planted faults
		}
	else
		{
		echo "usage: php tests/tenant-scope-check.php [-v] [--root=<package copy>]\n";
		exit(2);
		}
	}

// ------------------------------------------------------------- tenant tables

$tenant = [];

foreach (glob($base . '/core/migrations/*.php') ?: [] as $file)
	{
	$src = (string) file_get_contents($file);

	if (preg_match_all("/->create\\('(\\w+)',\\s*function(.*?)\\n\\t\\t\\t?\\}\\);/s", $src, $m, PREG_SET_ORDER) > 0)
		{
		foreach ($m as $c)
			{
			if (str_contains($c[2], '$t->tenant('))
				{
				$tenant[$c[1]] = true;
				}
			}
		}

	if (preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?\s*\((.*?)\)\s*ENGINE/s', $src, $m, PREG_SET_ORDER) > 0)
		{
		foreach ($m as $c)
			{
			if (preg_match('/`?account_id`?\s/', $c[2]) === 1)
				{
				$tenant[$c[1]] = true;
				}
			}
		}

	if (preg_match_all('/ALTER TABLE\s+`?(\w+)`?[^;]*?ADD COLUMN\s+`?account_id`?/s', $src, $m, PREG_SET_ORDER) > 0)
		{
		foreach ($m as $c)
			{
			$tenant[$c[1]] = true;
			}
		}
	}

if (count($tenant) < 20)
	{
	echo "FAIL: only " . count($tenant) . " tenant tables found in core/migrations: the reading is broken\n";
	exit(1);
	}

// ------------------------------------------------------------------ the calls

const CALLS = ['scoped', 'unscoped', 'prepare', 'query', 'exec', 'run'];

/** The text of a string token, unquoted. */
function tsc_text(array|string $t): string
	{
	if (!is_array($t))
		{
		return '';
		}

	if ($t[0] === T_CONSTANT_ENCAPSED_STRING)
		{
		return stripcslashes(substr($t[1], 1, -1));
		}

	if ($t[0] === T_ENCAPSED_AND_WHITESPACE)
		{
		return $t[1];
		}

	return '';
	}

/**
 * The tokens of one argument from $i (just after the opening parenthesis), to
 * the comma or closing parenthesis at its own depth.
 *
 * @return list<array|string>
 */
function tsc_arg(array $tokens, int $i): array
	{
	$out   = [];
	$depth = 0;
	$n     = count($tokens);

	for (; $i < $n; $i++)
		{
		$t = $tokens[$i];

		if ($t === '(' || $t === '[' || $t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES)))
			{
			$depth++;
			}
		elseif ($t === ')' || $t === ']' || $t === '}')
			{
			if ($depth === 0)
				{
				break;
				}

			$depth--;
			}
		elseif ($t === ',' && $depth === 0)
			{
			break;
			}

		$out[] = $t;
		}

	return $out;
	}

/** @return list<array|string> the tokens without whitespace and comments */
function tsc_solid(array $tokens): array
	{
	return array_values(array_filter($tokens, static fn ($t): bool => !(is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))));
	}

/**
 * The literals of a run of tokens, and whether anything in it is worked out
 * at run time (a variable, a call or a constant).
 *
 * @return array{0:string,1:bool}
 */
function tsc_literals(array $tokens): array
	{
	$sql = '';
	$runtime = false;

	foreach ($tokens as $a)
		{
		$s = tsc_text($a);
		$sql .= $s === '' ? '' : $s . ' ';   // apart, so one literal's last word never joins the next's first

		if ($s === '' && is_array($a) && in_array($a[0], [T_VARIABLE, T_STRING], true))
			{
			$runtime = true;
			}
		}

	return [$sql, $runtime];
	}

/**
 * What one variable holds at $i in the function starting at $from: the
 * literals assigned to it (= and .=) and those of a foreach it is the value of.
 *
 * @return array{0:string,1:bool}
 */
function tsc_variable(array $tokens, string $var, int $from, int $i): array
	{
	$sql = '';
	$runtime = false;
	$found = false;

	for ($j = $from; $j < $i; $j++)
		{
		$a = $tokens[$j];

		if (is_array($a) && $a[0] === T_VARIABLE && $a[1] === $var && isset($tokens[$j + 1])
			&& ($tokens[$j + 1] === '=' || (is_array($tokens[$j + 1]) && $tokens[$j + 1][0] === T_CONCAT_EQUAL)))
			{
			$run = [];

			for ($k = $j + 2; $k < $i && $tokens[$k] !== ';'; $k++)
				{
				$run[] = $tokens[$k];
				}

			[$s, $r] = tsc_literals($run);
			$sql .= $s;
			$runtime = $runtime || $r;
			$found = true;
			}

		// foreach (<subject> as [$key =>] $var): the subject's literals.
		if (is_array($a) && $a[0] === T_AS)
			{
			$k = $j + 1;
			$end = $k;

			while (isset($tokens[$end]) && $tokens[$end] !== ')')
				{
				$end++;
				}

			$names = array_map(static fn ($t): string => is_array($t) ? $t[1] : $t, array_slice($tokens, $k, $end - $k));

			if (end($names) !== $var)
				{
				continue;
				}

			$depth = 0;

			for ($b = $j - 1; $b > $from; $b--)
				{
				if ($tokens[$b] === ')' || $tokens[$b] === ']')
					{
					$depth++;
					}
				elseif ($tokens[$b] === '(' || $tokens[$b] === '[')
					{
					if ($depth === 0)
						{
						break;
						}

					$depth--;
					}
				}

			[$s, $r] = tsc_literals(array_slice($tokens, $b + 1, $j - $b - 1));
			$sql .= $s;
			$runtime = $runtime || $r;
			$found = true;
			}
		}

	return [$sql, $runtime || !$found];
	}

/**
 * Each function in a file: name => [first token, parameter names].
 *
 * @return array<int,array{0:string,1:list<string>}> keyed by token position
 */
function tsc_functions(array $tokens): array
	{
	$out = [];
	$n = count($tokens);

	for ($i = 0; $i < $n; $i++)
		{
		$t = $tokens[$i];

		if (is_array($t) && $t[0] === T_FUNCTION && isset($tokens[$i + 1]) && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_STRING)
			{
			$params = [];

			for ($k = $i + 3; $k < $n && $tokens[$k] !== ')'; $k++)
				{
				if (is_array($tokens[$k]) && $tokens[$k][0] === T_VARIABLE)
					{
					$params[] = $tokens[$k][1];
					}
				}

			$out[$i] = [$tokens[$i + 1][1], $params];
			}
		}

	return $out;
	}

/** A statement that changes tables, not rows: CREATE, ALTER, DROP, TRUNCATE. */
function tsc_ddl(string $sql): bool
	{
	return preg_match('/\b(CREATE|ALTER|DROP|TRUNCATE)\s+TABLE\b/i', $sql) === 1;
	}

$flagged = [];   // key => list of lines
$unread  = [];   // key => list of lines
$read    = 0;
$files   = 0;
$helpers = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/core', FilesystemIterator::SKIP_DOTS));
$paths = [];

foreach ($it as $f)
	{
	$p = str_replace('\\', '/', $f->getPathname());

	if ($f->isFile() && str_ends_with($p, '.php') && !str_contains($p, '/core/migrations/'))
		{
		$paths[] = $p;
		}
	}

sort($paths);

foreach ($paths as $path)
	{
	$rel    = substr($path, strlen(str_replace('\\', '/', $base)) + 1);
	$tokens = tsc_solid(token_get_all((string) file_get_contents($path)));
	$n      = count($tokens);
	$funcs  = tsc_functions($tokens);
	$files++;

	/** The function a token is in: [name, first token, parameters]. */
	$within = static function (int $i) use ($funcs): array
		{
		$at = 0;
		$name = '(file)';
		$params = [];

		foreach ($funcs as $pos => [$fn, $ps])
			{
			if ($pos > $i)
				{
				break;
				}

			[$at, $name, $params] = [$pos, $fn, $ps];
			}

		return [$name, $at, $params];
		};

	// Every query-running call in the file, read: [line, call, name of function,
	// sql, built at run time, the variable when the argument is one].
	$calls = [];

	for ($i = 0; $i < $n; $i++)
		{
		$t = $tokens[$i];

		if (!(is_array($t) && in_array($t[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)))
			{
			continue;
			}

		$name = $tokens[$i + 1] ?? null;

		if (!is_array($name) || $name[0] !== T_STRING || ($tokens[$i + 2] ?? null) !== '(')
			{
			continue;
			}

		$self = is_array($tokens[$i - 1] ?? null) && in_array($tokens[$i - 1][1], ['$this', 'self', 'static'], true);
		[$fn, $fnAt, $params] = $within($i);
		$arg = tsc_arg($tokens, $i + 3);
		$var = count($arg) === 1 && is_array($arg[0]) && $arg[0][0] === T_VARIABLE ? $arg[0][1] : null;
		[$sql, $runtime] = $var !== null ? tsc_variable($tokens, $var, $fnAt, $i) : tsc_literals($arg);

		$calls[] = ['i' => $i, 'line' => $name[2], 'call' => $name[1], 'self' => $self, 'fn' => $fn, 'sql' => $sql,
			'runtime' => $runtime, 'param' => $var !== null && in_array($var, $params, true) || ($runtime && in_array('$sql', $params, true))];
		}

	// SQL helpers: a function of this file that runs SQL its caller hands it
	// (its own call's argument is one of its parameters). Calls to it from this
	// file are read as queries; the helper's own call is not.
	$help = [];

	foreach ($calls as $c)
		{
		if (in_array($c['call'], CALLS, true) && !$c['self'] && $c['param'] && $c['fn'] !== '(file)')
			{
			$help[$c['fn']] = true;
			}
		}

	$helpers += count($help);

	foreach ($calls as $c)
		{
		$isCall = in_array($c['call'], CALLS, true);

		// $this->prepare() and the like are the class's own methods, not PDO's;
		// scoped() is TenantRepository's, which refuses SQL without {SCOPE}.
		if ($isCall && $c['self'] && $c['call'] !== 'unscoped')
			{
			continue;
			}

		if (!$isCall && !($c['self'] && isset($help[$c['call']])))
			{
			continue;
			}

		if ($isCall && $c['param'] && isset($help[$c['fn']]))
			{
			continue;   // the helper itself: its callers are read
			}

		$key = $rel . '::' . $c['fn'];
		$sql = $c['sql'];

		if (tsc_ddl($sql))
			{
			continue;
			}

		if (preg_match('/\b(SELECT|UPDATE|DELETE|INSERT|REPLACE)\b/i', $sql) !== 1)
			{
			// No SQL word: not a query, unless the argument is worked out at
			// run time by a call that only runs SQL.
			if ($c['runtime'] && in_array($c['call'], ['prepare', 'exec', 'unscoped'], true))
				{
				$unread[$key][] = $c['line'];
				}

			continue;
			}

		$read++;

		preg_match_all('/\b(?:FROM|JOIN|UPDATE|INTO)\s+`?(\w+)`?/i', $sql, $m);
		$tables = array_values(array_unique(array_filter($m[1], static fn (string $x): bool => isset($tenant[$x]))));

		if ($tables === [] && !str_contains($sql, '{T}'))
			{
			continue;
			}

		if (str_contains($sql, '{SCOPE}') || str_contains($sql, 'account_id'))
			{
			if ($verbose)
				{
				echo "  ok  {$rel}:{$c['line']} {$c['call']}\n";
				}

			continue;
			}

		$flagged[$key][] = $c['line'];

		if ($verbose)
			{
			echo "  --  {$rel}:{$c['line']} {$c['call']} [" . ($tables === [] ? '{T}' : implode(', ', $tables)) . '] ' . substr((string) preg_replace('/\s+/', ' ', $sql), 0, 160) . "\n";
			}
		}
	}

// ----------------------------------------------------------------- judging

$faults = [];

foreach ([['site-wide', SITE_WIDE, $flagged], ['unread', UNREAD, $unread]] as [$label, $list, $found])
	{
	foreach ($found as $key => $lines)
		{
		if (!isset($list[$key]))
			{
			$faults[] = "{$key} (lines " . implode(', ', $lines) . "): " . count($lines) . " {$label} quer" . (count($lines) === 1 ? 'y' : 'ies')
				. ($label === 'unread' ? ' built at run time: read them, then list the function in UNREAD with why' : ' naming a tenant table without account_id: scope it, or list the function in SITE_WIDE with why');
			}
		elseif ($list[$key][0] !== count($lines))
			{
			$faults[] = "{$key}: {$label} list says {$list[$key][0]}, found " . count($lines) . ' (lines ' . implode(', ', $lines) . '): read the new one';
			}
		}

	foreach ($list as $key => [$count, $why])
		{
		if (!isset($found[$key]))
			{
			$faults[] = "{$key}: in the {$label} list, but nothing there now: drop the entry";
			}
		}
	}

echo "tenant-scope-check: {$files} files, " . count($tenant) . " tenant tables, {$read} queries read ({$helpers} helpers followed); "
	. array_sum(array_map('count', $flagged)) . ' site-wide in ' . count($flagged) . ' functions, '
	. array_sum(array_map('count', $unread)) . ' built at run time in ' . count($unread) . " functions\n";

foreach ($faults as $f)
	{
	echo "FAIL: {$f}\n";
	}

echo $faults === [] ? "clean\n" : count($faults) . " problem(s)\n";

exit($faults === [] ? 0 : 1);
