<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * One registered route: a method, a path pattern, the page function to call,
 * and a name for building URLs back.
 *
 * The "page function to call" (the handler) is stored as given and not resolved
 * here -- the kernel calls it. It is typically a string function name
 * ('home_show') or a [file, function] pair the router loader understands; this
 * class does not care which, it just carries it.
 *
 * The compiled regex and the parameter names are worked out once, at
 * construction, from the pattern.
 */
final class Route
	{
	/** @var list<string> parameter names in the order they appear in the path */
	public readonly array $paramNames;

	/** The anchored regex that matches a path and captures the parameters. */
	public readonly string $regex;

	/**
	 * Named parameter types -> the regex fragment that matches them (A1 Q15).
	 * A pattern may also give a raw regex after the colon for the odd case a
	 * named type does not cover.
	 */
	private const TYPES = [
		'int'  => '\d+',
		'slug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
		'date' => '\d{4}-\d{2}-\d{2}',
		// B2: an emailed link's secret, 32 random bytes as unpadded base64url.
		// Named, not raw: a raw fragment cannot contain "}" (see compile()).
		'token' => '[A-Za-z0-9_-]{43}',
		// C4 step 10: a no-login link's code, 32 letters and digits
		// (FileLinkService::CODE_PATTERN). No "-" or "_", which some mail
		// programs leave off the end of a link they make clickable.
		'linkcode' => '[A-Za-z0-9]{32}',
		// M1 Part 6 step 14: a module id (ModuleManifest::MODULE_ID), and the
		// rest of a module page's address: up to 5 parts of lower-case letters
		// and digits, - between. ModulePages matches it against module.json.
		'module'  => '[a-z][a-z0-9]{1,11}',
		'modpath' => '[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*){0,4}',
	];

	/**
	 * @param mixed $handler the page function (string name, or [file, fn])
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $pattern,
		public readonly mixed $handler,
		public readonly string $name,
	)
		{
		[$this->regex, $this->paramNames] = self::compile($pattern);
		}

	/**
	 * Tries to match a path. Returns the extracted parameters on a match, or
	 * null on no match.
	 *
	 * @return array<string,string>|null
	 */
	public function match(string $path): ?array
		{
		if (!preg_match($this->regex, $path, $m))
			{
			return null;
			}

		$params = [];
		foreach ($this->paramNames as $name)
			{
			$params[$name] = $m[$name] ?? '';
			}

		return $params;
		}

	/**
	 * Builds the path for this route from the given parameters. Throws if a
	 * required parameter is missing or fails its type -- a broken link should
	 * fail loudly at build time, not produce a URL that 404s later.
	 *
	 * @param array<string,string|int> $params
	 */
	public function url(array $params = []): string
		{
		$result = preg_replace_callback(
			'/\{(\w+)(?::[^}]+)?\}/',
			function (array $m) use ($params): string
				{
				$name = $m[1];
				if (!array_key_exists($name, $params))
					{
					throw new \InvalidArgumentException(
						"Route \"{$this->name}\" needs parameter \"{$name}\"."
					);
					}
				return (string) $params[$name];
				},
			$this->pattern
		);

		return $result ?? $this->pattern;
		}

	/**
	 * Compiles a path pattern into an anchored regex plus the ordered list of
	 * parameter names.
	 *
	 * `{id:int}`    -> named type from the table above
	 * `{id:\d{3}}`  -> raw regex after the colon
	 * `{slug}`      -> unconstrained, matches one path segment ([^/]+)
	 *
	 * @return array{0:string, 1:list<string>}
	 */
	private static function compile(string $pattern): array
		{
		$names = [];

		$regex = preg_replace_callback(
			'/\{(\w+)(?::([^}]+))?\}/',
			static function (array $m) use (&$names): string
				{
				$name = $m[1];
				$names[] = $name;

				$constraint = $m[2] ?? '';

				if ($constraint === '')
					{
					$frag = '[^/]+';
					}
				elseif (isset(self::TYPES[$constraint]))
					{
					$frag = self::TYPES[$constraint];
					}
				else
					{
					// Raw regex fragment given after the colon.
					$frag = $constraint;
					}

				return '(?<' . $name . '>' . $frag . ')';
				},
			self::quoteLiterals($pattern)
		);

		return ['#^' . $regex . '$#', $names];
		}

	/**
	 * Escapes regex-significant characters in the literal parts of the pattern,
	 * while leaving the {param} placeholders intact for compile() to replace.
	 *
	 * Without this, a literal "." in a path would match any character. Done by
	 * splitting on the placeholders, quoting the pieces between them, and
	 * rejoining.
	 */
	private static function quoteLiterals(string $pattern): string
		{
		$parts = preg_split(
			'/(\{\w+(?::[^}]+)?\})/',
			$pattern,
			-1,
			PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
		);

		if ($parts === false)
			{
			return $pattern;
			}

		$out = '';
		foreach ($parts as $part)
			{
			if (str_starts_with($part, '{'))
				{
				$out .= $part;                 // placeholder, leave for compile()
				}
			else
				{
				$out .= preg_quote($part, '#'); // literal, escape it
				}
			}

		return $out;
		}
	}
