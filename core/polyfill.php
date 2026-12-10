<?php
declare(strict_types=1);

/**
 * Polyfills for functions added in PHP 8.2 through 8.5.
 *
 * Development runs on PHP 8.1.6. These shims let core code call newer standard
 * library functions without version branching at every call site. On a runtime
 * that already has the function, nothing here defines anything.
 *
 * -------------------------------------------------------------------------
 * RULES FOR ADDING TO THIS FILE
 * -------------------------------------------------------------------------
 *
 * 1. Gate on function_exists(), never on PHP_VERSION_ID.
 *
 *    Distributions backport. Other polyfill packages may already be loaded in
 *    the same process. A version check gets both cases wrong; function_exists()
 *    gets both right and self-disables the moment the native function lands.
 *
 * 2. Only shim functions whose behavior can be reproduced exactly.
 *
 *    A shim that is *almost* right is worse than no shim. It works here on 8.1
 *    and changes behavior silently on 8.5 -- precisely the class of bug this
 *    project is trying to avoid, except now it is our fault rather than PHP's.
 *
 *    Deliberately NOT polyfilled:
 *
 *      request_parse_body()  (8.4) -- parses multipart PUT/PATCH bodies. Writing
 *                            a multipart parser by hand is a security surface
 *                            (boundary handling, filename sanitization, memory
 *                            limits). Document the workaround instead.
 *      Anything touching crypto, streams, or the filesystem.
 *
 * 3. Every entry is mirrored in bin/compat-check.php's POST_81_FUNCTIONS table.
 *
 *    That check flags calls to post-8.1 functions that are NOT shimmed here, so
 *    an unshimmed call fails at commit time rather than fataling at runtime on
 *    a line that testing happened not to reach.
 *
 * 4. Polyfills cover functions. They cannot cover syntax.
 *
 *    Property hooks, asymmetric visibility, typed class constants, readonly
 *    classes, the pipe operator, clone-with, DNF types -- all parse errors on
 *    8.1, before any of this executes. The "cannot use" list in
 *    BlueFusionMetricsNotes.md still applies in full.
 *
 * Loaded by core/bootstrap.php ahead of the autoloader.
 */

// -------------------------------------------------------------- PHP 8.3

if (!function_exists('json_validate'))
	{
	/**
	 * Checks whether a string is valid JSON without building the value.
	 *
	 * The native 8.3 version avoids materializing the decoded structure. This
	 * shim cannot, so it is slower on large payloads -- but the result is
	 * identical, including the error state left for json_last_error().
	 *
	 * @param int<1, max> $depth
	 * @param int-mask-of<JSON_*> $flags
	 */
	function json_validate(string $json, int $depth = 512, int $flags = 0): bool
		{
		if ($depth < 1)
			{
			throw new ValueError('json_validate(): Argument #2 ($depth) must be greater than 0');
			}

		if (($flags & ~JSON_INVALID_UTF8_IGNORE) !== 0)
			{
			throw new ValueError(
				'json_validate(): Argument #3 ($flags) must be a valid flag (allowed flags: JSON_INVALID_UTF8_IGNORE)'
			);
			}

		json_decode($json, null, $depth, $flags);

		return json_last_error() === JSON_ERROR_NONE;
		}
	}

// -------------------------------------------------------------- PHP 8.4

if (!function_exists('array_find'))
	{
	/**
	 * Returns the first element for which the callback returns true, or null.
	 *
	 * Callback receives ($value, $key), in that order.
	 *
	 * @param array<array-key, mixed> $array
	 */
	function array_find(array $array, callable $callback): mixed
		{
		foreach ($array as $key => $value)
			{
			if ($callback($value, $key))
				{
				return $value;
				}
			}

		return null;
		}
	}

if (!function_exists('array_find_key'))
	{
	/**
	 * Returns the key of the first matching element, or null.
	 *
	 * @param array<array-key, mixed> $array
	 */
	function array_find_key(array $array, callable $callback): int|string|null
		{
		foreach ($array as $key => $value)
			{
			if ($callback($value, $key))
				{
				return $key;
				}
			}

		return null;
		}
	}

if (!function_exists('array_any'))
	{
	/**
	 * True if the callback returns true for at least one element.
	 *
	 * An empty array yields false.
	 *
	 * @param array<array-key, mixed> $array
	 */
	function array_any(array $array, callable $callback): bool
		{
		foreach ($array as $key => $value)
			{
			if ($callback($value, $key))
				{
				return true;
				}
			}

		return false;
		}
	}

if (!function_exists('array_all'))
	{
	/**
	 * True if the callback returns true for every element.
	 *
	 * An empty array yields true -- vacuous truth, matching the native version.
	 *
	 * @param array<array-key, mixed> $array
	 */
	function array_all(array $array, callable $callback): bool
		{
		foreach ($array as $key => $value)
			{
			if (!$callback($value, $key))
				{
				return false;
				}
			}

		return true;
		}
	}

if (!function_exists('mb_ucfirst'))
	{
	/**
	 * Uppercases the first character, multibyte-aware.
	 *
	 * Note this is title-case on the first character only; it does not touch
	 * the remainder of the string.
	 */
	function mb_ucfirst(string $string, ?string $encoding = null): string
		{
		$encoding ??= mb_internal_encoding();

		if ($string === '')
			{
			return '';
			}

		$first = mb_substr($string, 0, 1, $encoding);
		$rest  = mb_substr($string, 1, null, $encoding);

		return mb_convert_case($first, MB_CASE_TITLE, $encoding) . $rest;
		}
	}

if (!function_exists('mb_lcfirst'))
	{
	/**
	 * Lowercases the first character, multibyte-aware.
	 */
	function mb_lcfirst(string $string, ?string $encoding = null): string
		{
		$encoding ??= mb_internal_encoding();

		if ($string === '')
			{
			return '';
			}

		$first = mb_substr($string, 0, 1, $encoding);
		$rest  = mb_substr($string, 1, null, $encoding);

		return mb_strtolower($first, $encoding) . $rest;
		}
	}

if (!function_exists('mb_trim'))
	{
	/**
	 * Multibyte trim.
	 *
	 * The native default character list is
	 * " \f\n\r\t\v\x00\u{00A0}\u{1680}\u{2000}-\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}\u{0085}\u{180E}"
	 * -- notably wider than trim(), which is why this exists at all. The
	 * character list supports ".." ranges, as the native version does.
	 */
	function mb_trim(string $string, ?string $characters = null, ?string $encoding = null): string
		{
		return _bfm_mb_trim_impl($string, $characters, $encoding, true, true);
		}
	}

if (!function_exists('mb_ltrim'))
	{
	function mb_ltrim(string $string, ?string $characters = null, ?string $encoding = null): string
		{
		return _bfm_mb_trim_impl($string, $characters, $encoding, true, false);
		}
	}

if (!function_exists('mb_rtrim'))
	{
	function mb_rtrim(string $string, ?string $characters = null, ?string $encoding = null): string
		{
		return _bfm_mb_trim_impl($string, $characters, $encoding, false, true);
		}
	}

if (!function_exists('_bfm_mb_trim_impl'))
	{
	/**
	 * Shared implementation for mb_trim / mb_ltrim / mb_rtrim.
	 *
	 * Internal. Prefixed with an underscore and the project namespace because
	 * it is not part of any PHP version and must never collide with one.
	 *
	 * @internal
	 */
	function _bfm_mb_trim_impl(
		string $string,
		?string $characters,
		?string $encoding,
		bool $left,
		bool $right
	): string
		{
		$encoding ??= mb_internal_encoding();

		if ($encoding !== 'UTF-8' && $encoding !== 'utf-8')
			{
			$string = mb_convert_encoding($string, 'UTF-8', $encoding);
			if ($characters !== null)
				{
				$characters = mb_convert_encoding($characters, 'UTF-8', $encoding);
				}
			}

		if ($characters === null)
			{
			$class = '\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{0085}\x{180E}\x{0000}';
			}
		else
			{
			$class = _bfm_mb_trim_charclass($characters);
			if ($class === '')
				{
				$result = $string;
				if ($encoding !== 'UTF-8' && $encoding !== 'utf-8')
					{
					$result = mb_convert_encoding($result, $encoding, 'UTF-8');
					}
				return $result;
				}
			}

		$pattern = '';
		if ($left)
			{
			$pattern .= '^[' . $class . ']+';
			}
		if ($left && $right)
			{
			$pattern .= '|';
			}
		if ($right)
			{
			$pattern .= '[' . $class . ']+$';
			}

		$result = preg_replace('/' . $pattern . '/u', '', $string);

		if ($result === null)
			{
			// Invalid UTF-8 -- the native version leaves such input alone
			// rather than returning an error value.
			$result = $string;
			}

		if ($encoding !== 'UTF-8' && $encoding !== 'utf-8')
			{
			$result = mb_convert_encoding($result, $encoding, 'UTF-8');
			}

		return $result;
		}
	}

if (!function_exists('_bfm_mb_trim_charclass'))
	{
	/**
	 * Converts an mb_trim() character list into a regex character class body.
	 *
	 * Supports the ".." range syntax the native function accepts, e.g. "a..z".
	 *
	 * @internal
	 */
	function _bfm_mb_trim_charclass(string $characters): string
		{
		$chars = preg_split('//u', $characters, -1, PREG_SPLIT_NO_EMPTY);

		if ($chars === false || $chars === [])
			{
			return '';
			}

		$class = '';
		$count = count($chars);

		for ($i = 0; $i < $count; $i++)
			{
			// "a..z" range form
			if ($i + 3 < $count && $chars[$i + 1] === '.' && $chars[$i + 2] === '.')
				{
				$class .= _bfm_mb_trim_quote($chars[$i]) . '-' . _bfm_mb_trim_quote($chars[$i + 3]);
				$i += 3;
				continue;
				}

			$class .= _bfm_mb_trim_quote($chars[$i]);
			}

		return $class;
		}
	}

if (!function_exists('_bfm_mb_trim_quote'))
	{
	/**
	 * Escapes one character for use inside a regex character class.
	 *
	 * @internal
	 */
	function _bfm_mb_trim_quote(string $char): string
		{
		if (in_array($char, ['\\', ']', '[', '^', '-', '/'], true))
			{
			return '\\' . $char;
			}

		$ord = mb_ord($char, 'UTF-8');

		if ($ord !== false && ($ord < 0x20 || $ord === 0x7F))
			{
			return sprintf('\x{%04X}', $ord);
			}

		return $char;
		}
	}

// -------------------------------------------------------------- PHP 8.5

if (!function_exists('array_first'))
	{
	/**
	 * Returns the first value, or null for an empty array.
	 *
	 * Does not move the internal array pointer, unlike reset().
	 *
	 * @param array<array-key, mixed> $array
	 */
	function array_first(array $array): mixed
		{
		foreach ($array as $value)
			{
			return $value;
			}

		return null;
		}
	}

if (!function_exists('array_last'))
	{
	/**
	 * Returns the last value, or null for an empty array.
	 *
	 * Does not move the internal array pointer, unlike end().
	 *
	 * @param array<array-key, mixed> $array
	 */
	function array_last(array $array): mixed
		{
		if ($array === [])
			{
			return null;
			}

		return $array[array_key_last($array)];
		}
	}
