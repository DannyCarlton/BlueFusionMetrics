<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * Template-check rule for forms and the form secret (B1 step 7).
 *
 * Reports, per <form> in one template file:
 *
 *   - a form that submits by POST with no @csrf inside it: CsrfMiddleware
 *     refuses every such submission with 403, so the form can never work;
 *   - @csrf inside a form that submits by GET: the secret would travel in
 *     the address, and so into browser history, server logs and Referer
 *     headers;
 *   - a form that submits both ways (method="get" with a formmethod="post"
 *     button, or the reverse): one of the two is always wrong; use two forms;
 *   - a method (or formmethod) set by code, which this check cannot read;
 *   - a <form> inside another <form> (browsers ignore the inner one), or a
 *     <form> never closed in the same file.
 *
 * A form that deliberately has no secret (one that posts to another site,
 * which must never receive ours) carries a note on its <form line:
 *
 *   <form method="post" action="https://pay.example/"> {{-- no-csrf: payment provider --}}
 *
 * The note silences the "no @csrf", "set by code" and "never closed" reports
 * for that form, never the GET-leak or mixed-method ones.
 *
 * How: the check reads the COMPILED template, not the source, so comments,
 * "@@csrf" and "me@csrf.example" are already resolved by the one compiler
 * that decides what a directive is. Each PHP piece becomes one marker
 * character (keeping its line breaks, so line numbers stay those of the
 * .tpl): @csrf's call, other output, or code with no output. The HTML left
 * over is then read for <form> tags.
 */
final class FormCheck
	{
	/** Marker for the @csrf field. */
	private const CSRF = "\x02";

	/** Marker for any other output (a value the check cannot know). */
	private const OUTPUT = "\x01";

	/** Marker for code with no output (@if and friends). */
	private const CODE = "\x03";

	/**
	 * @param string $source   the .tpl source (for the no-csrf note)
	 * @param string $compiled its compiled PHP (Compiler::compile())
	 * @return list<string>    "line N: problem"
	 */
	public static function problems(string $source, string $compiled): array
		{
		$html        = self::stripHtmlComments(self::shadow($compiled));
		$sourceLines = explode("\n", $source);
		$problems    = [];

		if (preg_match_all('~<(/?)form\b~i', $html, $tags, PREG_OFFSET_CAPTURE) === false)
			{
			return [];
			}

		$open = null;   // the form being read: [line, method, formmethods, note, bodyStart]

		foreach ($tags[0] as $i => [$text, $pos])
			{
			$isClose = $tags[1][$i][0] === '/';
			$line    = 1 + substr_count($html, "\n", 0, $pos);

			if ($isClose)
				{
				if ($open !== null)
					{
					$body     = substr($html, $open['bodyStart'], $pos - $open['bodyStart']);
					$problems = array_merge($problems, self::judge($open, $body));
					$open     = null;
					}
				// A stray </form> is harmless; its opening tag, if in another
				// file, is reported there as never closed.
				continue;
				}

			$end = self::tagEnd($html, $pos + strlen($text));

			if ($open !== null)
				{
				$problems[] = "line {$line}: <form inside the <form opened at line {$open['line']}; browsers ignore the inner one";
				continue;
				}

			$attrs = substr($html, $pos + strlen($text), ($end ?? strlen($html)) - $pos - strlen($text));

			$open = [
				'line'      => $line,
				'method'    => self::method($attrs),
				'note'      => self::hasNote($sourceLines[$line - 1] ?? ''),
				'bodyStart' => $end === null ? strlen($html) : $end + 1,
				];
			}

		if ($open !== null && !$open['note'])
			{
			$problems[] = "line {$open['line']}: <form is never closed with </form> in this file, so its @csrf cannot be checked";
			}

		return $problems;
		}

	/**
	 * Problems for one complete form.
	 *
	 * @param array{line:int, method:string, note:bool, bodyStart:int} $form
	 * @return list<string>
	 */
	private static function judge(array $form, string $body): array
		{
		$line    = $form['line'];
		$hasCsrf = str_contains($body, self::CSRF);
		$methods = [$form['method']];

		foreach (self::formMethods($body) as $m)
			{
			$methods[] = $m;
			}

		if (in_array('code', $methods, true))
			{
			return $form['note'] ? [] : ["line {$line}: the form's method (or a button's formmethod) is set by code; "
				. 'write it as plain text so the check can tell whether the form needs @csrf'];
			}

		// method="dialog" closes a <dialog>; it sends nothing to the server.
		$posts = in_array('post', $methods, true);
		$gets  = in_array('get', $methods, true);

		if ($posts && $gets)
			{
			return ["line {$line}: the form submits by both GET and POST (method plus a button's formmethod); "
				. 'the form secret would be sent in the address on GET, or missing on POST. Use two forms'];
			}

		if ($posts && !$hasCsrf)
			{
			return $form['note'] ? [] : ["line {$line}: POST form without @csrf; every submission would be refused (403)"];
			}

		if ($gets && $hasCsrf)
			{
			return ["line {$line}: @csrf inside a GET form; the form secret would appear in the address, "
				. 'browser history, server logs and Referer headers. Remove @csrf or make the form POST'];
			}

		return [];
		}

	/**
	 * The template's output with every PHP piece replaced by one marker plus
	 * that piece's line breaks.
	 */
	private static function shadow(string $compiled): string
		{
		$out     = '';
		$inPhp   = false;
		$echoes  = false;
		$csrf    = false;
		$breaks  = 0;
		$prevSig = null;

		$flush = static function () use (&$out, &$echoes, &$csrf, &$breaks): void
			{
			$out   .= ($csrf ? self::CSRF : ($echoes ? self::OUTPUT : self::CODE)) . str_repeat("\n", $breaks);
			$echoes = false;
			$csrf   = false;
			$breaks = 0;
			};

		foreach (token_get_all($compiled) as $token)
			{
			$id   = is_array($token) ? $token[0] : null;
			$text = is_array($token) ? $token[1] : $token;

			if (!$inPhp)
				{
				if ($id === T_INLINE_HTML)
					{
					$out .= $text;
					continue;
					}
				// T_OPEN_TAG or T_OPEN_TAG_WITH_ECHO
				$inPhp   = true;
				$echoes  = $id === T_OPEN_TAG_WITH_ECHO;
				$breaks  = substr_count($text, "\n");
				$prevSig = null;
				continue;
				}

			$breaks += substr_count($text, "\n");

			if ($id === T_CLOSE_TAG)
				{
				$flush();
				$inPhp = false;
				continue;
				}

			if ($id === T_ECHO || $id === T_PRINT)
				{
				$echoes = true;
				}
			elseif ($id === T_STRING && $text === 'csrfField' && $prevSig === T_OBJECT_OPERATOR)
				{
				$csrf = true;
				}

			if ($id !== T_WHITESPACE && $id !== T_COMMENT && $id !== T_DOC_COMMENT)
				{
				$prevSig = $id;
				}
			}

		if ($inPhp)
			{
			$flush();
			}

		return $out;
		}

	/**
	 * <!-- ... --> removed, its line breaks kept.
	 */
	private static function stripHtmlComments(string $html): string
		{
		return (string) preg_replace_callback(
			'~<!--.*?(?:-->|\z)~s',
			static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
			$html,
		);
		}

	/**
	 * Offset of the ">" closing a tag whose attributes start at $from, with
	 * quoted values skipped. Null when the tag never ends.
	 */
	private static function tagEnd(string $html, int $from): ?int
		{
		$len   = strlen($html);
		$quote = null;

		for ($i = $from; $i < $len; $i++)
			{
			$c = $html[$i];

			if ($quote !== null)
				{
				if ($c === $quote)
					{
					$quote = null;
					}
				continue;
				}

			if ($c === '"' || $c === "'")
				{
				$quote = $c;
				}
			elseif ($c === '>')
				{
				return $i;
				}
			}

		return null;
		}

	/**
	 * Every attribute in a tag's attribute text, as [lowercased name, value].
	 * A value is null when the attribute has none.
	 *
	 * @return list<array{0:string, 1:?string}>
	 */
	private static function attributes(string $attrs): array
		{
		$out = [];

		preg_match_all(
			'~([^\s"\'>/=\x01\x02\x03]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?~',
			$attrs,
			$m,
			PREG_SET_ORDER,
		);

		foreach ($m as $a)
			{
			$value = null;
			foreach ([2, 3, 4] as $g)
				{
				if (isset($a[$g]) && $a[$g] !== '')
					{
					$value = $a[$g];
					}
				}
			// method="" is a value, just an empty one.
			if ($value === null && preg_match('~=\s*(""|\'\')~', $a[0]) === 1)
				{
				$value = '';
				}

			$out[] = [strtolower($a[1]), $value];
			}

		return $out;
		}

	/**
	 * What a method attribute value means: 'post', 'get', 'dialog' or 'code'.
	 * A missing or unknown value is 'get', as in browsers.
	 */
	private static function kind(?string $value): string
		{
		if ($value === null)
			{
			return 'get';
			}

		if (strpbrk($value, self::OUTPUT . self::CODE . self::CSRF) !== false)
			{
			return 'code';
			}

		$v = strtolower(trim($value));

		return in_array($v, ['post', 'dialog'], true) ? $v : 'get';
		}

	/**
	 * The <form> tag's own method. Code standing where attributes go
	 * ({!! $attrs !!}) with no plain method counts as 'code'.
	 */
	private static function method(string $attrs): string
		{
		foreach (self::attributes($attrs) as [$name, $value])
			{
			if ($name === 'method')
				{
				return self::kind($value);
				}
			}

		// Markers outside quoted values: attributes written by code.
		$unquoted = (string) preg_replace('~"[^"]*"|\'[^\']*\'~', '', $attrs);
		if (strpbrk($unquoted, self::OUTPUT) !== false)
			{
			return 'code';
			}

		return 'get';
		}

	/**
	 * formmethod values on the buttons and inputs inside a form.
	 *
	 * @return list<string> kinds, as kind() returns them
	 */
	private static function formMethods(string $body): array
		{
		$out = [];

		if (preg_match_all('~<(?:button|input)\b~i', $body, $m, PREG_OFFSET_CAPTURE) === false)
			{
			return [];
			}

		foreach ($m[0] as [$text, $pos])
			{
			$start = $pos + strlen($text);
			$end   = self::tagEnd($body, $start) ?? strlen($body);

			foreach (self::attributes(substr($body, $start, $end - $start)) as [$name, $value])
				{
				if ($name === 'formmethod')
					{
					$out[] = self::kind($value);
					}
				}
			}

		return $out;
		}

	/**
	 * {{-- no-csrf: reason --}} on the line, with a reason (the comment's own
	 * closing "--}}" is not a reason).
	 */
	private static function hasNote(string $line): bool
		{
		return preg_match('~\{\{--\s*no-csrf:\s*(?!--\}\})\S~', $line) === 1;
		}
	}
