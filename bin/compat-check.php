<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/no-phar.php';   // the phar reader off (M1 Part 6b step 15c)

if (PHP_SAPI !== 'cli')   // E2 6b finding 2: every bin tool is the command line's only
	{
	http_response_code(403);
	exit("compat-check is CLI only.\n");
	}

/**
 * Forward-compatibility scanner: PHP 8.1 source, PHP 8.5 target.
 *
 * Development runs on PHP 8.1.6, which cannot emit deprecation notices for
 * anything introduced after it. Every check below finds code that is perfectly
 * legal and silent on 8.1 but deprecated in 8.2 through 8.5, and slated to
 * become a hard error in 9.0.
 *
 * This is a token scan, not a type checker. It is deliberately conservative:
 * it reports only patterns it can identify from syntax alone. It will not
 * catch runtime-only deprecations (null passed to internal function
 * parameters, destructuring a non-array, casting NAN). Those need an actual
 * 8.5 runtime.
 *
 * Usage:
 *   php bin\compat-check.php
 *   php bin\compat-check.php --path=core
 *   php bin\compat-check.php --quiet     only ERROR level
 *
 * Exit codes: 0 clean, 1 findings, 2 bad invocation.
 */

const LEVEL_ERROR  = 'ERROR';   // deprecated; becomes fatal in 9.0
const LEVEL_WARN   = 'WARN';    // deprecated; behavior change
const LEVEL_REVIEW = 'REVIEW';  // heuristic, needs human eyes

/**
 * Library mode.
 *
 * bin/compat-selftest.php defines this constant, then requires this file to get
 * at the CompatChecker class without triggering a scan. Top-level class
 * declarations are early-bound at compile time, so they survive this return.
 */
if (defined('BFM_COMPAT_CHECK_LIB'))
	{
	return;
	}

$root = dirname(__DIR__);

$scanDirs = ['core', 'bin', 'public', 'modules', 'themes'];
$quiet    = false;

foreach (array_slice($argv, 1) as $arg)
	{
	if ($arg === '--quiet')
		{
		$quiet = true;
		}
	elseif (str_starts_with($arg, '--path='))
		{
		$scanDirs = [substr($arg, 7)];
		}
	else
		{
		fwrite(STDERR, "Unknown argument: {$arg}\n");
		exit(2);
		}
	}

$files = [];
foreach ($scanDirs as $dir)
	{
	$full = $root . DIRECTORY_SEPARATOR . $dir;
	if (!is_dir($full))
		{
		continue;
		}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS)
	);
	foreach ($it as $file)
		{
		/** @var SplFileInfo $file */
		$ext = strtolower($file->getExtension());
		if ($file->isFile() && ($ext === 'php' || $ext === 'tpl'))
			{
			$files[] = $file->getPathname();
			}
		}
	}

sort($files);

// Templates (.tpl, A2) are scanned as their compiled PHP, so expressions inside
// {{ }} and @directive arguments are checked too -- in the raw .tpl they are
// just template text to the tokenizer. Compiled lines match source lines, so
// findings point at the right line of the .tpl. A template that does not
// compile is skipped here; bin/template-check.php reports it.
require_once $root . '/core/Template/TemplateError.php';
require_once $root . '/core/Template/Icons.php';      // @icon names are checked at compile (M3 5d)
require_once $root . '/core/Template/Compiler.php';
$tplCompiler = new \Bfm\Core\Template\Compiler();

$findings = [];
foreach ($files as $path)
	{
	$source = (string) file_get_contents($path);
	if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'tpl')
		{
		try
			{
			$source = $tplCompiler->compile($source, $path);
			}
		catch (\Bfm\Core\Template\TemplateError)
			{
			continue;
			}
		}
	$checker = new CompatChecker($path, $source, $root);
	foreach ($checker->run() as $finding)
		{
		$findings[] = $finding;
		}
	}

report($findings, $root, $quiet, count($files));
exit($findings === [] ? 0 : 1);


/**
 * One problem found in one file.
 */
final class Finding
	{
	public function __construct(
		public readonly string $file,
		public readonly int $line,
		public readonly string $level,
		public readonly string $since,
		public readonly string $rule,
		public readonly string $message,
		public readonly string $fix
	)
		{
		}
	}

final class CompatChecker
	{
	/**
	 * Standard library functions added after 8.1, and the version that added
	 * them. Calling one on 8.1 is a fatal error unless core/polyfill.php
	 * shims it.
	 *
	 * Not exhaustive -- it covers what this codebase might plausibly reach
	 * for. Add entries as needed.
	 */
	private const POST_81_FUNCTIONS = [
		// 8.2
		'ini_parse_quantity'              => '8.2',
		'memory_reset_peak_usage'         => '8.2',
		'mysqli_execute_query'            => '8.2',
		'openssl_cipher_key_length'       => '8.2',
		// 8.3
		'json_validate'                   => '8.3',
		'mb_str_pad'                      => '8.3',
		'str_increment'                   => '8.3',
		'str_decrement'                   => '8.3',
		'stream_context_set_options'      => '8.3',
		// 8.4
		'array_find'                      => '8.4',
		'array_find_key'                  => '8.4',
		'array_any'                       => '8.4',
		'array_all'                       => '8.4',
		'mb_ucfirst'                      => '8.4',
		'mb_lcfirst'                      => '8.4',
		'mb_trim'                         => '8.4',
		'mb_ltrim'                        => '8.4',
		'mb_rtrim'                        => '8.4',
		'request_parse_body'              => '8.4',
		'http_get_last_response_headers'  => '8.4',
		'http_clear_last_response_headers' => '8.4',
		'bcdivmod'                        => '8.4',
		'grapheme_str_split'              => '8.4',
		'fpow'                            => '8.4',
		// 8.5
		'array_first'                     => '8.5',
		'array_last'                      => '8.5',
		'get_error_handler'               => '8.5',
		'get_exception_handler'           => '8.5',
		'locale_is_right_to_left'         => '8.5',
		'curl_multi_get_handles'          => '8.5',
	];

	/** @var array<int, array{0:int, 1:string, 2:int}|string> */
	private array $tokens;

	/** @var list<Finding> */
	private array $findings = [];

	public function __construct(
		private readonly string $path,
		string $source,
		private readonly string $root = ''
	)
		{
		$this->tokens = token_get_all($source);
		}

	/** @return list<Finding> */
	public function run(): array
		{
		$this->checkNonCanonicalCasts();
		$this->checkBackticks();
		$this->checkDollarCurly();
		$this->checkDeprecatedFunctions();
		$this->checkDeprecatedConstants();
		$this->checkMagicMethods();
		$this->checkCallableStrings();
		$this->checkCaseSemicolon();
		$this->checkFilterArity();
		$this->checkImplicitNullableParams();
		$this->checkDynamicProperties();
		$this->checkPost81Functions();

		return $this->findings;
		}

	// ---------------------------------------------------------------- checks

	/**
	 * PHP 8.5: (boolean) (integer) (double) (binary) deprecated in favor of
	 * the canonical (bool) (int) (float) (string).
	 */
	private function checkNonCanonicalCasts(): void
		{
		$canonical = [
			'boolean' => '(bool)',
			'integer' => '(int)',
			'double'  => '(float)',
			'binary'  => '(string)',
		];

		$castTokens = [T_BOOL_CAST, T_INT_CAST, T_DOUBLE_CAST, T_STRING_CAST];

		foreach ($this->tokens as $i => $token)
			{
			if (!$this->isType($i, $castTokens))
				{
				continue;
				}
			$name = strtolower(trim($token[1], "() \t\r\n"));
			if (isset($canonical[$name]))
				{
				$this->add(
					$token[2],
					LEVEL_ERROR,
					'8.5',
					'non-canonical-cast',
					"Cast ({$name}) is deprecated.",
					"Use {$canonical[$name]}."
				);
				}
			}
		}

	/**
	 * PHP 8.5: the backtick shell operator is deprecated. It also has no place
	 * in this codebase at all -- see the injection surface.
	 */
	private function checkBackticks(): void
		{
		foreach ($this->tokens as $i => $token)
			{
			if ($token === '`')
				{
				$this->add(
					$this->lineAt($i),
					LEVEL_ERROR,
					'8.5',
					'backtick-operator',
					'Backtick shell execution is deprecated.',
					'Use shell_exec() -- or better, do not shell out at all.'
				);
				}
			}
		}

	/**
	 * PHP 8.2: ${var} interpolation and ${expr} variable-variables deprecated.
	 */
	private function checkDollarCurly(): void
		{
		foreach ($this->tokens as $i => $token)
			{
			if ($this->isType($i, [T_DOLLAR_OPEN_CURLY_BRACES]))
				{
				$this->add(
					$token[2],
					LEVEL_ERROR,
					'8.2',
					'dollar-curly',
					'The ${...} syntax is deprecated.',
					'Use "{$var}" for interpolation, or $$name / ${$name} rewritten as an array lookup.'
				);
				}
			}
		}

	private function checkDeprecatedFunctions(): void
		{
		$deprecated = [
			'utf8_encode' => ['8.2', 'Use mb_convert_encoding($s, "UTF-8", "ISO-8859-1").'],
			'utf8_decode' => ['8.2', 'Use mb_convert_encoding($s, "ISO-8859-1", "UTF-8").'],
			'assert_options' => ['8.3', 'Configure assertions via ini settings.'],
			'get_defined_functions' => ['8.4', 'Do not pass exclude_disabled explicitly.'],
		];

		foreach ($this->tokens as $i => $token)
			{
			if (!$this->isType($i, [T_STRING]))
				{
				continue;
				}
			$name = strtolower($token[1]);
			if (!isset($deprecated[$name]))
				{
				continue;
				}
			// Skip method calls and declarations of the same name.
			$prev = $this->prevSignificant($i);
			if ($prev !== null
				&& $this->isType($prev, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])
			)
				{
				continue;
				}
			[$since, $fix] = $deprecated[$name];
			$this->add(
				$token[2],
				LEVEL_ERROR,
				$since,
				'deprecated-function',
				"{$name}() is deprecated.",
				$fix
			);
			}
		}

	private function checkDeprecatedConstants(): void
		{
		$deprecated = [
			'E_STRICT'       => ['8.4', 'E_STRICT no longer has any effect. Remove it from error_reporting().'],
			'FILTER_DEFAULT' => ['8.5', 'Name the filter you actually want. FILTER_DEFAULT is an alias for FILTER_UNSAFE_RAW and filters nothing.'],
		];

		foreach ($this->tokens as $i => $token)
			{
			if (!$this->isType($i, [T_STRING]))
				{
				continue;
				}
			$name = strtoupper($token[1]);
			if (!isset($deprecated[$name]) || $token[1] !== $name)
				{
				continue;
				}
			$prev = $this->prevSignificant($i);
			if ($prev !== null
				&& $this->isType($prev, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
			)
				{
				continue;
				}
			[$since, $fix] = $deprecated[$name];
			$this->add($token[2], LEVEL_ERROR, $since, 'deprecated-constant', "{$name} is deprecated.", $fix);
			}
		}

	/**
	 * PHP 8.5: __sleep() and __wakeup() soft-deprecated.
	 */
	private function checkMagicMethods(): void
		{
		foreach ($this->tokens as $i => $token)
			{
			if (!$this->isType($i, [T_FUNCTION]))
				{
				continue;
				}
			$next = $this->nextSignificant($i);
			if ($next === null || !$this->isType($next, [T_STRING]))
				{
				continue;
				}
			$name = strtolower($this->tokens[$next][1]);
			if ($name === '__sleep' || $name === '__wakeup')
				{
				$this->add(
					$this->tokens[$next][2],
					LEVEL_WARN,
					'8.5',
					'legacy-serialization',
					"{$name}() is deprecated.",
					'__serialize() and __unserialize() replace them, but they exchange different '
					. 'data -- read the body before converting.'
				);
				}
			}
		}

	/**
	 * PHP 8.2: "self::method", "parent::method", "static::method" as callable
	 * strings are deprecated -- they resolve against the calling scope, which
	 * is why they were always a bug magnet.
	 */
	private function checkCallableStrings(): void
		{
		foreach ($this->tokens as $i => $token)
			{
			if (!$this->isType($i, [T_CONSTANT_ENCAPSED_STRING]))
				{
				continue;
				}
			$value = strtolower(trim($token[1], "'\""));
			foreach (['self::', 'parent::', 'static::'] as $prefix)
				{
				// A prefix with nothing after it is not a callable, it is just
				// a string. Without this guard the checker flags its own rule
				// table.
				if (str_starts_with($value, $prefix) && strlen($value) > strlen($prefix))
					{
					$this->add(
						$token[2],
						LEVEL_ERROR,
						'8.2',
						'partial-callable',
						"Callable string {$token[1]} is deprecated.",
						'Use a first-class callable: ' . rtrim($prefix, ':') . '::method(...)'
					);
					}
				}
			}
		}

	/**
	 * PHP 8.5: "case FOO;" and "default;" -- semicolon instead of colon.
	 * A PHP/FI 2 leftover almost nobody knows exists.
	 */
	private function checkCaseSemicolon(): void
		{
		$count     = count($this->tokens);
		$enumCases = $this->enumCaseIndexes();

		for ($i = 0; $i < $count; $i++)
			{
			if (!$this->isType($i, [T_CASE, T_DEFAULT]) || isset($enumCases[$i]))
				{
				continue;
				}
			$isCase = $this->isType($i, [T_CASE]);
			$depth  = 0;

			for ($j = $i + 1; $j < $count; $j++)
				{
				$tok = $this->tokens[$j];
				if ($tok === '(' || $tok === '[' || $tok === '{')
					{
					$depth++;
					}
				elseif ($tok === ')' || $tok === ']' || $tok === '}')
					{
					if ($depth === 0)
						{
						break;
						}
					$depth--;
					}
				elseif ($depth === 0 && $tok === ':')
					{
					break;
					}
				elseif ($depth === 0 && $tok === ';')
					{
					$this->add(
						$this->tokens[$i][2],
						LEVEL_ERROR,
						'8.5',
						'case-semicolon',
						($isCase ? 'case' : 'default') . ' terminated with a semicolon.',
						'Use a colon.'
					);
					break;
					}
				elseif ($depth === 0 && $this->isType($j, [T_DOUBLE_ARROW]))
					{
					break; // match arm ("default =>"), not a switch case
					}
				}
			}
		}

	/**
	 * PHP 8.5: relying on the default filter in filter_*() is deprecated.
	 */
	private function checkFilterArity(): void
		{
		$functions = [
			'filter_var'         => 2,
			'filter_input'       => 3,
			'filter_var_array'   => 2,
			'filter_input_array' => 2,
		];

		foreach ($this->tokens as $i => $token)
			{
			if (!$this->isType($i, [T_STRING]))
				{
				continue;
				}
			$name = strtolower($token[1]);
			if (!isset($functions[$name]))
				{
				continue;
				}
			$open = $this->nextSignificant($i);
			if ($open === null || $this->tokens[$open] !== '(')
				{
				continue;
				}
			$close = $this->matchingParen($open);
			if ($close === null)
				{
				continue;
				}
			$args = $this->countArgs($open, $close);
			if ($args > 0 && $args < $functions[$name])
				{
				$this->add(
					$token[2],
					LEVEL_ERROR,
					'8.5',
					'filter-default',
					"{$name}() called without an explicit filter.",
					'The implicit default is FILTER_UNSAFE_RAW, which validates nothing. Name a filter.'
				);
				}
			}
		}

	/**
	 * PHP 8.4: implicitly nullable parameter types.
	 *
	 *   function f(Foo $x = null)   deprecated
	 *   function f(?Foo $x = null)  correct
	 *
	 * The single most common finding in any pre-8.4 codebase.
	 */
	private function checkImplicitNullableParams(): void
		{
		$count = count($this->tokens);

		for ($i = 0; $i < $count; $i++)
			{
			if (!$this->isType($i, [T_FUNCTION, T_FN]))
				{
				continue;
				}
			$open = $i + 1;
			while ($open < $count && $this->tokens[$open] !== '(')
				{
				// Bail if we hit something that means this is not a signature.
				if ($this->tokens[$open] === '{' || $this->tokens[$open] === ';')
					{
					continue 2;
					}
				$open++;
				}
			if ($open >= $count)
				{
				continue;
				}
			$close = $this->matchingParen($open);
			if ($close === null)
				{
				continue;
				}

			foreach ($this->splitArgs($open, $close) as $param)
				{
				$this->inspectParam($param);
				}
			}
		}

	/**
	 * @param list<int> $indexes token indexes making up one parameter
	 */
	private function inspectParam(array $indexes): void
		{
		$typeParts = [];
		$varIndex  = null;
		$hasQuestion = false;
		$defaultIsNull = false;
		$sawEquals = false;

		foreach ($indexes as $idx)
			{
			$tok = $this->tokens[$idx];

			if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
				{
				continue;
				}

			if ($tok === '=')
				{
				$sawEquals = true;
				continue;
				}

			if ($sawEquals)
				{
				if (is_array($tok) && $tok[0] === T_STRING && strtolower($tok[1]) === 'null')
					{
					$defaultIsNull = true;
					}
				continue;
				}

			if ($varIndex === null)
				{
				if ($tok === '?')
					{
					$hasQuestion = true;
					}
				elseif (is_array($tok) && $tok[0] === T_VARIABLE)
					{
					$varIndex = $idx;
					}
				elseif (is_array($tok)
					&& in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_CALLABLE, T_STATIC], true)
				)
					{
					$lower = strtolower($tok[1]);
					// Visibility / readonly modifiers are not part of the type.
					if (!in_array($lower, ['public', 'protected', 'private', 'readonly'], true))
						{
						$typeParts[] = $lower;
						}
					}
				}
			}

		if ($varIndex === null || !$defaultIsNull || $typeParts === [])
			{
			return;
			}
		if ($hasQuestion)
			{
			return;
			}
		if (in_array('null', $typeParts, true) || in_array('mixed', $typeParts, true))
			{
			return;
			}

		$type = implode('|', $typeParts);
		$name = $this->tokens[$varIndex][1];

		$this->add(
			$this->tokens[$varIndex][2],
			LEVEL_ERROR,
			'8.4',
			'implicit-nullable',
			"Parameter {$name} has type {$type} with a null default.",
			"Write ?{$type} {$name} = null."
		);
		}

	/**
	 * PHP 8.2: creation of dynamic properties is deprecated.
	 *
	 * Heuristic. Reports $this->foo = ... where foo is not declared in the
	 * class body and not a promoted constructor parameter. Classes that
	 * extend something are reported at REVIEW level, because the property may
	 * be declared by the parent -- this checker does not resolve inheritance.
	 */
	private function checkDynamicProperties(): void
		{
		foreach ($this->classRegions() as $region)
			{
			[$start, $end, $extends, $allowsDynamic] = $region;

			if ($allowsDynamic)
				{
				continue;
				}

			$declared = $this->declaredProperties($start, $end);
			$level    = $extends ? LEVEL_REVIEW : LEVEL_ERROR;

			for ($i = $start; $i <= $end; $i++)
				{
				if (!$this->isType($i, [T_VARIABLE]) || $this->tokens[$i][1] !== '$this')
					{
					continue;
					}
				$arrow = $this->nextSignificant($i);
				if ($arrow === null || !$this->isType($arrow, [T_OBJECT_OPERATOR]))
					{
					continue;
					}
				$prop = $this->nextSignificant($arrow);
				if ($prop === null || !$this->isType($prop, [T_STRING]))
					{
					continue;
					}
				$after = $this->nextSignificant($prop);
				if ($after === null)
					{
					continue;
					}
				$isWrite = $this->tokens[$after] === '='
					|| $this->tokens[$after] === '['
					|| $this->isType($after, [T_PLUS_EQUAL, T_MINUS_EQUAL, T_CONCAT_EQUAL, T_COALESCE_EQUAL]);

				// "==" and "=>" are their own tokens (T_IS_EQUAL, T_DOUBLE_ARROW),
				// never a bare '=', so they cannot reach here as writes.
				if (!$isWrite)
					{
					continue;
					}

				$name = $this->tokens[$prop][1];
				if (in_array($name, $declared, true))
					{
					continue;
					}

				$this->add(
					$this->tokens[$prop][2],
					$level,
					'8.2',
					'dynamic-property',
					"Assignment to undeclared property \$this->{$name}.",
					$extends
						? 'Declare it, or confirm the parent class declares it.'
						: 'Declare the property in the class body.'
				);
				}
			}
		}

	/**
	 * Calls to post-8.1 standard library functions that core/polyfill.php does
	 * not shim.
	 *
	 * On 8.1 these are fatal, but only on the line that actually executes --
	 * so an untested branch ships broken and fails later on someone else's
	 * 8.1 host. Catching it statically is the whole point.
	 *
	 * The shimmed list is read out of core/polyfill.php rather than duplicated
	 * here, so the two cannot drift apart.
	 */
	private function checkPost81Functions(): void
		{
		// The polyfill file defines these; it is not calling them.
		if (basename($this->path) === 'polyfill.php')
			{
			return;
			}

		$shimmed = $this->polyfilledFunctions();

		foreach ($this->tokens as $i => $token)
			{
			if (!$this->isType($i, [T_STRING]))
				{
				continue;
				}

			$name = strtolower($token[1]);
			if (!isset(self::POST_81_FUNCTIONS[$name]))
				{
				continue;
				}

			// Must be a call, not a method, a declaration, or a bare string.
			$next = $this->nextSignificant($i);
			if ($next === null || $this->tokens[$next] !== '(')
				{
				continue;
				}
			$prev = $this->prevSignificant($i);
			if ($prev !== null && $this->isType($prev, [
				T_OBJECT_OPERATOR,
				T_NULLSAFE_OBJECT_OPERATOR,
				T_DOUBLE_COLON,
				T_FUNCTION,
				T_NEW,
			]))
				{
				continue;
				}

			if (in_array($name, $shimmed, true))
				{
				continue;
				}

			$since = self::POST_81_FUNCTIONS[$name];

			$this->add(
				$token[2],
				LEVEL_ERROR,
				$since,
				'unshimmed-function',
				"{$name}() was added in PHP {$since}. Fatal on 8.1.",
				'Add a shim to core/polyfill.php, or rewrite without it. '
				. 'Some functions are deliberately excluded -- read the rules at the top of that file.'
			);
			}
		}

	/**
	 * Function names guarded by function_exists() in core/polyfill.php.
	 *
	 * @return list<string>
	 */
	private function polyfilledFunctions(): array
		{
		static $cache = null;

		if ($cache !== null)
			{
			return $cache;
			}

		$cache = [];
		$path  = $this->root . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'polyfill.php';

		if (!is_file($path))
			{
			return $cache;
			}

		$source = (string) file_get_contents($path);

		if (preg_match_all(
			'/function_exists\s*\(\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*\)/',
			$source,
			$matches
		))
			{
			foreach ($matches[1] as $name)
				{
				$cache[] = strtolower($name);
				}
			}

		return $cache;
		}

	// --------------------------------------------------------------- helpers

	/**
	 * @return list<array{0:int, 1:int, 2:bool, 3:bool}> start, end, extends, allowsDynamic
	 */
	private function classRegions(): array
		{
		$regions = [];
		$count   = count($this->tokens);

		for ($i = 0; $i < $count; $i++)
			{
			if (!$this->isType($i, [T_CLASS, T_TRAIT]))
				{
				continue;
				}
			// "Foo::class" is not a declaration.
			$prev = $this->prevSignificant($i);
			if ($prev !== null && $this->isType($prev, [T_DOUBLE_COLON]))
				{
				continue;
				}

			$extends = false;
			$brace   = null;

			for ($j = $i + 1; $j < $count; $j++)
				{
				if ($this->isType($j, [T_EXTENDS]))
					{
					$extends = true;
					}
				if ($this->tokens[$j] === '{')
					{
					$brace = $j;
					break;
					}
				}
			if ($brace === null)
				{
				continue;
				}

			$end = $this->matchingBrace($brace);
			if ($end === null)
				{
				continue;
				}

			$allowsDynamic = $this->hasAttribute($i, 'AllowDynamicProperties');
			// A __set() handler means undeclared writes are intentional.
			for ($k = $brace; $k <= $end; $k++)
				{
				if ($this->isType($k, [T_STRING]) && strtolower($this->tokens[$k][1]) === '__set')
					{
					$allowsDynamic = true;
					break;
					}
				}

			$regions[] = [$brace, $end, $extends, $allowsDynamic];
			}

		return $regions;
		}

	/**
	 * Indexes of "case" tokens that declare enum cases: directly in an enum
	 * body, not inside a method's braces. A switch inside an enum method is
	 * still checked.
	 *
	 * @return array<int,true>
	 */
	private function enumCaseIndexes(): array
		{
		$found = [];
		$count = count($this->tokens);

		for ($i = 0; $i < $count; $i++)
			{
			if (!$this->isType($i, [T_ENUM]))
				{
				continue;
				}
			$brace = null;
			for ($j = $i + 1; $j < $count; $j++)
				{
				if ($this->tokens[$j] === '{')
					{
					$brace = $j;
					break;
					}
				if ($this->tokens[$j] === ';')
					{
					break;
					}
				}
			if ($brace === null)
				{
				continue;
				}
			$end = $this->matchingBrace($brace);
			if ($end === null)
				{
				continue;
				}

			$depth = 0;
			for ($k = $brace + 1; $k < $end; $k++)
				{
				if ($this->tokens[$k] === '{' || $this->isType($k, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]))
					{
					$depth++;
					}
				elseif ($this->tokens[$k] === '}')
					{
					$depth--;
					}
				elseif ($depth === 0 && $this->isType($k, [T_CASE]))
					{
					$found[$k] = true;
					}
				}
			}

		return $found;
		}

	/**
	 * Whether the declaration keyword at $index carries the named attribute.
	 *
	 * Walks back over modifiers (final, abstract, readonly) and whole
	 * attribute groups only, so an attribute on an earlier class cannot leak
	 * onto this one. Matches Name, \Name and Some\Ns\Name by last segment:
	 * PHP 8 reads \Name as one T_NAME_FULLY_QUALIFIED token, not T_STRING.
	 */
	private function hasAttribute(int $index, string $name): bool
		{
		$k = $this->prevSignificant($index);

		while ($k !== null)
			{
			if ($this->isType($k, [T_FINAL, T_ABSTRACT, T_READONLY]))
				{
				$k = $this->prevSignificant($k);
				continue;
				}
			if ($this->tokens[$k] !== ']')
				{
				return false;
				}

			// Back to the "#[" that opens this group.
			$depth = 0;
			for ($a = $k; $a >= 0; $a--)
				{
				$tok = $this->tokens[$a];
				if ($tok === ']')
					{
					$depth++;
					}
				elseif ($tok === '[' || $this->isType($a, [T_ATTRIBUTE]))
					{
					$depth--;
					if ($depth === 0)
						{
						break;
						}
					}
				elseif ($depth === 1 && $this->isType($a, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]))
					{
					$parts = explode('\\', $tok[1]);
					if (strcasecmp((string) end($parts), $name) === 0)
						{
						return true;
						}
					}
				}
			if ($a < 0 || !$this->isType($a, [T_ATTRIBUTE]))
				{
				return false;   // a plain array, not an attribute group
				}
			$k = $this->prevSignificant($a);
			}

		return false;
		}

	/** @return list<string> property names, without the leading $ */
	private function declaredProperties(int $start, int $end): array
		{
		$names     = [];
		$modifiers = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_READONLY, T_STATIC];

		for ($i = $start; $i <= $end; $i++)
			{
			if (!$this->isType($i, $modifiers))
				{
				continue;
				}
			for ($j = $i + 1; $j <= $end; $j++)
				{
				if ($this->isType($j, [T_VARIABLE]))
					{
					$names[] = ltrim($this->tokens[$j][1], '$');
					break;
					}
				if ($this->isType($j, [T_FUNCTION, T_CONST]))
					{
					break;
					}
				if ($this->tokens[$j] === ';' || $this->tokens[$j] === '{')
					{
					break;
					}
				}
			}

		return array_values(array_unique($names));
		}

	private function matchingParen(int $open): ?int
		{
		return $this->matchDelimiter($open, '(', ')');
		}

	private function matchingBrace(int $open): ?int
		{
		$count = count($this->tokens);
		$depth = 0;

		for ($i = $open; $i < $count; $i++)
			{
			$tok = $this->tokens[$i];
			if ($tok === '{' || $this->isType($i, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]))
				{
				$depth++;
				}
			elseif ($tok === '}')
				{
				$depth--;
				if ($depth === 0)
					{
					return $i;
					}
				}
			}

		return null;
		}

	private function matchDelimiter(int $open, string $openChar, string $closeChar): ?int
		{
		$count = count($this->tokens);
		$depth = 0;

		for ($i = $open; $i < $count; $i++)
			{
			if ($this->tokens[$i] === $openChar)
				{
				$depth++;
				}
			elseif ($this->tokens[$i] === $closeChar)
				{
				$depth--;
				if ($depth === 0)
					{
					return $i;
					}
				}
			}

		return null;
		}

	/** @return list<list<int>> */
	private function splitArgs(int $open, int $close): array
		{
		$args    = [];
		$current = [];
		$depth   = 0;

		for ($i = $open + 1; $i < $close; $i++)
			{
			$tok = $this->tokens[$i];

			if ($tok === '(' || $tok === '[' || $tok === '{')
				{
				$depth++;
				}
			elseif ($tok === ')' || $tok === ']' || $tok === '}')
				{
				$depth--;
				}

			if ($depth === 0 && $tok === ',')
				{
				if ($current !== [])
					{
					$args[] = $current;
					}
				$current = [];
				continue;
				}

			$current[] = $i;
			}

		if ($current !== [])
			{
			$args[] = $current;
			}

		return $args;
		}

	private function countArgs(int $open, int $close): int
		{
		return count($this->splitArgs($open, $close));
		}

	/** @param list<int> $types */
	private function isType(int $index, array $types): bool
		{
		$tok = $this->tokens[$index] ?? null;

		return is_array($tok) && in_array($tok[0], $types, true);
		}

	private function nextSignificant(int $index): ?int
		{
		$count = count($this->tokens);

		for ($i = $index + 1; $i < $count; $i++)
			{
			if (!$this->isType($i, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_ATTRIBUTE]))
				{
				return $i;
				}
			}

		return null;
		}

	private function prevSignificant(int $index): ?int
		{
		for ($i = $index - 1; $i >= 0; $i--)
			{
			if (!$this->isType($i, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]))
				{
				return $i;
				}
			}

		return null;
		}

	private function lineAt(int $index): int
		{
		for ($i = $index; $i >= 0; $i--)
			{
			if (is_array($this->tokens[$i]))
				{
				return $this->tokens[$i][2];
				}
			}

		return 0;
		}

	private function add(
		int $line,
		string $level,
		string $since,
		string $rule,
		string $message,
		string $fix
	): void
		{
		$this->findings[] = new Finding($this->path, $line, $level, $since, $rule, $message, $fix);
		}
	}

/**
 * @param list<Finding> $findings
 */
function report(array $findings, string $root, bool $quiet, int $scanned): void
	{
	if ($scanned === 0)
		{
		fwrite(STDERR, "compat-check: scanned 0 files. Check the --path argument "
			. "and that the directories exist. This is a failure, not a pass.\n");
		exit(2);
		}

	if ($quiet)
		{
		$findings = array_values(array_filter(
			$findings,
			static fn (Finding $f): bool => $f->level === LEVEL_ERROR
		));
		}

	if ($findings === [])
		{
		echo "compat-check: {$scanned} files scanned, clean. No 8.2-8.5 deprecations found.\n";
		return;
		}

	usort(
		$findings,
		static fn (Finding $a, Finding $b): int
			=> [$a->file, $a->line] <=> [$b->file, $b->line]
	);

	$currentFile = null;
	foreach ($findings as $f)
		{
		if ($f->file !== $currentFile)
			{
			$currentFile = $f->file;
			$relative = str_replace($root . DIRECTORY_SEPARATOR, '', $f->file);
			echo "\n" . $relative . "\n";
			}
		printf(
			"  %-6s line %-5d [%s, deprecated in %s]\n         %s\n         -> %s\n",
			$f->level,
			$f->line,
			$f->rule,
			$f->since,
			$f->message,
			$f->fix
		);
		}

	$counts = [];
	foreach ($findings as $f)
		{
		$counts[$f->level] = ($counts[$f->level] ?? 0) + 1;
		}

	echo "\n";
	echo "{$scanned} files scanned.  ";
	foreach ([LEVEL_ERROR, LEVEL_WARN, LEVEL_REVIEW] as $level)
		{
		if (isset($counts[$level]))
			{
			echo "{$level}: {$counts[$level]}  ";
			}
		}
	echo "\n";
	echo "Not detectable statically: null passed to internal function parameters, "
	   . "destructuring non-arrays, NAN casts. Those need a real 8.5 runtime.\n";
	}
