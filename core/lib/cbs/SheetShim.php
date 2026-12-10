<?php
/**
 * CodeBase Engine — the same behaviour on PHP 7.4 and PHP 8.
 *
 * CBE1 Part 2 (L830, 2026-10-26; Q7 A: the engine runs on PHP 7.4 and newer).
 * Two jobs, and nothing else belongs here:
 *
 * ---------------------------------------------------------------------------
 * 1. FOUR PHP 8 FUNCTIONS, DEFINED ONLY WHERE PHP LACKS THEM
 * ---------------------------------------------------------------------------
 * get_debug_type, array_is_list, str_contains and str_starts_with. On PHP 8
 * (8.1 for array_is_list) each function_exists() is true and nothing here is
 * defined; PHP's own runs. On 7.4 these give the same answers PHP 8 gives.
 * Every engine file that calls one requires this file first.
 *
 * IN THE NAMESPACE, NEVER GLOBAL (CBE1 Part 7, 2026-10-27). Each is defined
 * as CodeBaseEngine\str_contains and so on, and only when PHP has no global
 * one (function_exists() is handed the global name: a string is never
 * resolved against the namespace). An engine file's unqualified call to
 * str_contains() looks for CodeBaseEngine\str_contains first and falls back
 * to the global one, so on PHP 8 PHP's own answers and on 7.4 this one does.
 * A host that loads a polyfill of its own, before or after the engine, meets
 * no "cannot redeclare": the engine defines no global function. (Until Part 7
 * these were global, and a host defining one after the engine, unguarded,
 * stopped with that error.) tests/engine/3090 proves nothing global is
 * defined; 3060 proves these four on 7.4.
 *
 * No other PHP 8 function may be called in engine/. tests/engine/3060 reads
 * engine/ token by token and fails on one, since php -l on 7.4 cannot see a
 * missing function (it fails only when the line runs).
 *
 * ---------------------------------------------------------------------------
 * 2. SheetShim::number() — WHAT COUNTS AS A NUMBER
 * ---------------------------------------------------------------------------
 * PHP 8 counts "12 " and "12\r" as numeric; PHP 7.4 does not (both accept
 * leading whitespace). So an {if} compare, |number and a {load} column read
 * from a CRLF file would give different answers on the two. The engine
 * trims first and then asks, so every version agrees (engine rule 6).
 */

declare(strict_types=1);

namespace CodeBaseEngine;

if (!function_exists('get_debug_type'))
    {
    /** PHP 8.0's get_debug_type(): the type name PHP 8 uses in its own messages. */
    function get_debug_type($value): string
        {
        if ($value === null)
            {
            return 'null';
            }

        if (is_bool($value))
            {
            return 'bool';
            }

        if (is_string($value))
            {
            return 'string';
            }

        if (is_array($value))
            {
            return 'array';
            }

        if (is_int($value))
            {
            return 'int';
            }

        if (is_float($value))
            {
            return 'float';
            }

        if (is_object($value))
            {
            $class = get_class($value);

            if (strpos($class, '@') === false)
                {
                return $class;
                }

            $parent = get_parent_class($class);

            if ($parent === false)
                {
                $implements = class_implements($class);
                $parent     = is_array($implements) && $implements !== [] ? (string) key($implements) : 'class';
                }

            return $parent . '@anonymous';
            }

        $type = @get_resource_type($value);

        if (!is_string($type))
            {
            return 'unknown';
            }

        return 'resource (' . ($type === 'Unknown' ? 'closed' : $type) . ')';
        }
    }

if (!function_exists('array_is_list'))
    {
    /** PHP 8.1's array_is_list(): keys are 0, 1, 2 ... in order. */
    function array_is_list(array $array): bool
        {
        $expect = 0;

        foreach ($array as $key => $unused)
            {
            if ($key !== $expect)
                {
                return false;
                }

            ++$expect;
            }

        return true;
        }
    }

if (!function_exists('str_contains'))
    {
    /** PHP 8.0's str_contains(): an empty needle is found in every string. */
    function str_contains(string $haystack, string $needle): bool
        {
        return $needle === '' || strpos($haystack, $needle) !== false;
        }
    }

if (!function_exists('str_starts_with'))
    {
    /** PHP 8.0's str_starts_with(): every string starts with ''. */
    function str_starts_with(string $haystack, string $needle): bool
        {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
        }
    }

final class SheetShim
    {
    /**
     * The whitespace PHP 8 allows after a number: space, tab, line feed,
     * carriage return, vertical tab, form feed. Not NUL, which neither
     * version counts as whitespace in a number (trim()'s default would strip
     * it, so the set is spelled out).
     */
    private const SPACE = " \t\n\r\x0B\x0C";

    /**
     * A value as a number, the same way on every PHP version.
     *
     * An int or float comes back as it is. A string is trimmed of SPACE and
     * comes back trimmed if what is left is numeric. Anything else - null, a
     * bool, an array, an object, a string that is not a number - is null.
     *
     * Callers use what comes back, not the original: |number formats it, an
     * {if} compares it, the installer stores it. So "12\r" from a CRLF file
     * is stored as "12" on every version, never as "12\r" on one and NULL on
     * another.
     *
     * @param  mixed $value
     * @return int|float|string|null
     */
    public static function number($value)
        {
        if (is_int($value) || is_float($value))
            {
            return $value;
            }

        if (!is_string($value))
            {
            return null;
            }

        $trimmed = trim($value, self::SPACE);

        return is_numeric($trimmed) ? $trimmed : null;
        }
    }
