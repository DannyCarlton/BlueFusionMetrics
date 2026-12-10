<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * Compiles a .tpl template into plain PHP (A2 Q6-Q10).
 *
 * The syntax, for themes and modules (plugins use CBS, never this):
 *
 *   {{ expr }}          escaped output; expr is any PHP expression (Q8)
 *   {!! expr !!}        raw output -- template-check requires a stated reason
 *   {{-- note --}}      comment, never sent to the browser
 *   @{{ ... }}          literal "{{ ... }}"
 *   @@                  literal "@"
 *   @if @elseif @else @endif, @unless @endunless, @isset @endisset,
 *   @foreach @endforeach, @forelse @empty @endforelse          (Q9)
 *   @extends @section @endsection @show @yield @parent        (Q10)
 *   @include @plugins
 *   @csrf       hidden form-secret field for a POST form        (B1 step 5)
 *   @csrfmeta   <meta name="csrf-token"> when a secret exists  (B1 step 5)
 *   @icon('name')  an icon beside words (M3 Part 5d): a quoted name must be
 *               one of Icons::NAMES, checked here; any other expression is
 *               checked when the page is drawn
 *
 * How it stays out of PHP's way: PHP's own tokenizer splits the template, and
 * only the plain-HTML pieces (T_INLINE_HTML) are transformed. Anything inside
 * <?php ... ?> is copied untouched, so "{{" or "@" in PHP code is never misread.
 *
 * Lines stay aligned: every replacement keeps the newlines of what it
 * replaced, so line N of the compiled file is line N of the .tpl. An error in
 * compiled code therefore reports the right template line.
 *
 * Directives are a closed list. "@anything" not in it is plain text, and an @
 * preceded by a letter, digit, "_" or "." is never a directive -- so email
 * addresses in text are left alone.
 */
final class Compiler
	{
	/** Bump when compiled output changes shape, so every cached file is rebuilt. */
	public const VERSION = '4';

	/**
	 * Directive name => [takes arguments?, kind].
	 * kind: 'open' starts a block, 'mid' continues one, 'close' ends one, 'line' stands alone.
	 */
	private const DIRECTIVES = [
		'if'          => [true,  'open'],
		'elseif'      => [true,  'mid'],
		'else'        => [false, 'mid'],
		'endif'       => [false, 'close'],
		'unless'      => [true,  'open'],
		'endunless'   => [false, 'close'],
		'isset'       => [true,  'open'],
		'endisset'    => [false, 'close'],
		'foreach'     => [true,  'open'],
		'endforeach'  => [false, 'close'],
		'forelse'     => [true,  'open'],
		'empty'       => [false, 'mid'],
		'endforelse'  => [false, 'close'],
		'extends'     => [true,  'line'],
		'section'     => [true,  'open'],
		'endsection'  => [false, 'close'],
		'show'        => [false, 'close'],
		'yield'       => [true,  'line'],
		'parent'      => [false, 'line'],
		'include'     => [true,  'line'],
		'plugins'     => [true,  'line'],
		'csrf'        => [false, 'line'],
		'csrfmeta'    => [false, 'line'],
		'icon'        => [true,  'line'],
	];

	/** Which opener each closer or middle directive belongs to. */
	private const BELONGS_TO = [
		'elseif'     => ['if', 'unless', 'isset'],
		'else'       => ['if', 'unless', 'isset'],
		'endif'      => ['if'],
		'endunless'  => ['unless'],
		'endisset'   => ['isset'],
		'endforeach' => ['foreach'],
		'empty'      => ['forelse'],
		'endforelse' => ['forelse'],
		'endsection' => ['section'],
		'show'       => ['section'],
	];

	/**
	 * Each directive's name and whether it takes arguments, for checks that
	 * read a template without compiling it (WordCheck, template-check rule 10),
	 * so the list is never copied.
	 *
	 * @return array<string,bool>
	 */
	public static function directiveNames(): array
		{
		return array_map(static fn (array $d): bool => $d[0], self::DIRECTIVES);
		}

	private string $file = '';

	/** @var list<array{name:string, line:int, id:int}> */
	private array $stack = [];

	private int $forelseCounter = 0;

	/**
	 * @param string $source the .tpl contents
	 * @param string $file   its path, for error messages only
	 */
	public function compile(string $source, string $file = ''): string
		{
		$this->file           = $file;
		$this->stack          = [];
		$this->forelseCounter = 0;

		// PHP's tokenizer decides what is template text and what is PHP code.
		$tokens = token_get_all($source);
		$out    = '';

		foreach ($tokens as $token)
			{
			if (is_array($token) && $token[0] === T_INLINE_HTML)
				{
				$out .= $this->compileText($token[1], $token[2]);
				}
			else
				{
				$out .= is_array($token) ? $token[1] : $token;
				}
			}

		if ($this->stack !== [])
			{
			$open = end($this->stack);
			$hint = '';

			// The usual cause: "text@endif" -- an @ right after a letter or
			// digit is text (so email addresses survive), exactly as in Blade.
			if (preg_match('/[A-Za-z0-9_.]@(end[a-z]+|show)\b/', $source) === 1)
				{
				$hint = ' (an @ directly after a letter, digit, "_" or "." is plain text, as in an email '
					. 'address; put a space or line break before the closing directive)';
				}

			throw $this->error('@' . $open['name'] . ' is never closed' . $hint, $open['line']);
			}

		return $out;
		}

	/**
	 * Transforms one piece of plain template text. $line is the line it starts on.
	 */
	private function compileText(string $text, int $line): string
		{
		$out = '';
		$len = strlen($text);
		$i   = 0;

		while ($i < $len)
			{
			$c = $text[$i];

			if ($c === '{' && $i + 1 < $len && $text[$i + 1] === '{')
				{
				// {{-- comment --}}
				if (substr($text, $i, 4) === '{{--')
					{
					$end = strpos($text, '--}}', $i + 4);
					if ($end === false)
						{
						throw $this->error('{{-- comment is never closed with --}}', $this->lineAt($text, $line, $i));
						}
					$inside = substr($text, $i, $end + 4 - $i);
					$out   .= $this->silent(substr_count($inside, "\n"));
					$i      = $end + 4;
					continue;
					}

				// {{ expression }}
				$end = $this->findClose($text, $i + 2, '}}');
				if ($end === null)
					{
					throw $this->error('{{ is never closed with }}', $this->lineAt($text, $line, $i));
					}
				$expr = substr($text, $i + 2, $end - $i - 2);
				if (trim($expr) === '')
					{
					throw $this->error('empty {{ }}', $this->lineAt($text, $line, $i));
					}
				$i    = $end + 2;
				$out .= $this->echoTag('bfm_e(' . $expr . ')', $text, $i);
				continue;
				}

			if ($c === '{' && substr($text, $i, 3) === '{!!')
				{
				$end = $this->findClose($text, $i + 3, '!!}');
				if ($end === null)
					{
					throw $this->error('{!! is never closed with !!}', $this->lineAt($text, $line, $i));
					}
				$expr = substr($text, $i + 3, $end - $i - 3);
				if (trim($expr) === '')
					{
					throw $this->error('empty {!! !!}', $this->lineAt($text, $line, $i));
					}
				$i    = $end + 3;
				$out .= $this->echoTag('(' . $expr . ')', $text, $i);
				continue;
				}

			if ($c === '@')
				{
				// @{{ literal braces }}  and  @@ literal at-sign
				if (substr($text, $i, 3) === '@{{')
					{
					$out .= '{{';
					$i   += 3;
					continue;
					}
				if (substr($text, $i, 2) === '@@')
					{
					$out .= '@';
					$i   += 2;
					continue;
					}

				$compiled = $this->tryDirective($text, $i, $line);
				if ($compiled !== null)
					{
					[$php, $i] = $compiled;
					$out      .= $php;
					continue;
					}
				}

			$out .= $c;
			$i++;
			}

		return $out;
		}

	/**
	 * An output tag. PHP swallows one line break straight after "?>" ("\n"
	 * or "\r\n"), which would glue the next line of output onto this one; so
	 * when the tag ends a line, the line break is echoed from inside the tag
	 * instead. The source line break stays in the file, keeping lines aligned.
	 * Used by {{ }}, {!! !!}, @csrf and @csrfmeta.
	 */
	private function echoTag(string $phpExpr, string $text, int $after): string
		{
		$newline = '';

		if (substr($text, $after, 2) === "\r\n")
			{
			$newline = ', "\r\n"';
			}
		elseif (substr($text, $after, 1) === "\n")
			{
			$newline = ', "\n"';
			}

		return '<?php echo ' . $phpExpr . $newline . '; ?>';
		}

	/**
	 * A comment that outputs nothing but keeps its line breaks in the file.
	 */
	private function silent(int $newlines): string
		{
		return $newlines === 0 ? '' : '<?php /*' . str_repeat("\n", $newlines) . '*/ ?>';
		}

	/**
	 * If text at $i is a known directive, compile it.
	 *
	 * @return array{0:string, 1:int}|null [php, new position] or null for plain text
	 */
	private function tryDirective(string $text, int $i, int $baseLine): ?array
		{
		// An @ inside a word ("me@example.com") is never a directive.
		if ($i > 0 && preg_match('/[A-Za-z0-9_.]/', $text[$i - 1]) === 1)
			{
			return null;
			}

		if (preg_match('/\G@([a-z]+)/', $text, $m, 0, $i) !== 1)
			{
			return null;
			}

		$name = $m[1];
		if (!isset(self::DIRECTIVES[$name]))
			{
			return null;
			}

		$line = $this->lineAt($text, $baseLine, $i);
		$pos  = $i + strlen($m[0]);
		$args = null;

		[$takesArgs] = self::DIRECTIVES[$name];

		if ($takesArgs)
			{
			// Spaces or tabs may separate the name from "(" -- not a line break.
			$p = $pos;
			while ($p < strlen($text) && ($text[$p] === ' ' || $text[$p] === "\t"))
				{
				$p++;
				}
			if ($p >= strlen($text) || $text[$p] !== '(')
				{
				throw $this->error('@' . $name . ' needs its arguments in parentheses', $line);
				}
			$close = $this->findClose($text, $p + 1, ')', true);
			if ($close === null)
				{
				throw $this->error('@' . $name . '( is never closed with )', $line);
				}
			$args = substr($text, $p + 1, $close - $p - 1);
			if (trim($args) === '')
				{
				throw $this->error('@' . $name . '() needs arguments', $line);
				}
			$pos = $close + 1;
			}

		// Directives that print a whole tag keep the line break after them,
		// like {{ }}. (Block directives such as @if deliberately let PHP eat
		// it, so a line holding only @if leaves no blank line in the output.)
		if ($name === 'csrf')
			{
			return [$this->echoTag('$__env->csrfField()', $text, $pos), $pos];
			}
		if ($name === 'csrfmeta')
			{
			return [$this->echoTag('$__env->csrfMeta()', $text, $pos), $pos];
			}
		if ($name === 'icon')
			{
			return [$this->echoTag('$__env->icon(' . $this->iconArg((string) $args, $line) . ')', $text, $pos), $pos];
			}

		return [$this->directive($name, $args, $line), $pos];
		}

	private function directive(string $name, ?string $args, int $line): string
		{
		$a = (string) $args;

		switch ($name)
			{
			case 'if':
				$this->push('if', $line);
				return '<?php if (' . $a . '): ?>';

			case 'elseif':
				$this->expectOpen('elseif', $line);
				return '<?php elseif (' . $a . '): ?>';

			case 'else':
				$this->expectOpen('else', $line);
				return '<?php else: ?>';

			case 'endif':
			case 'endunless':
			case 'endisset':
				$this->pop($name, $line);
				return '<?php endif; ?>';

			case 'unless':
				$this->push('unless', $line);
				return '<?php if (!(' . $a . ')): ?>';

			case 'isset':
				$this->push('isset', $line);
				return '<?php if (isset(' . $a . ')): ?>';

			case 'foreach':
				$this->push('foreach', $line);
				return '<?php foreach (' . $a . '): ?>';

			case 'endforeach':
				$this->pop('endforeach', $line);
				return '<?php endforeach; ?>';

			case 'forelse':
				$id = ++$this->forelseCounter;
				$this->push('forelse', $line, $id);
				return '<?php $__empty' . $id . ' = true; foreach (' . $a . '): $__empty' . $id . ' = false; ?>';

			case 'empty':
				$open = $this->expectOpen('empty', $line);
				return '<?php endforeach; if ($__empty' . $open['id'] . '): ?>';

			case 'endforelse':
				$this->pop('endforelse', $line);
				return '<?php endif; ?>';

			case 'extends':
				return '<?php $__env->extend(' . $a . '); ?>';

			case 'section':
				// Two arguments is the short form: @section('title', $text), no end tag.
				if (count($this->splitArgs($a)) >= 2)
					{
					return '<?php $__env->sectionValue(' . $a . '); ?>';
					}
				$this->push('section', $line);
				return '<?php $__env->startSection(' . $a . '); ?>';

			case 'endsection':
				$this->pop('endsection', $line);
				return '<?php $__env->stopSection(); ?>';

			case 'show':
				$this->pop('show', $line);
				return '<?php echo $__env->stopSection(true); ?>';

			case 'yield':
				return '<?php echo $__env->yieldSection(' . $a . '); ?>';

			case 'parent':
				return '<?php echo $__env->parentPlaceholder(); ?>';

			case 'include':
				return '<?php echo $__env->includeTemplate(get_defined_vars(), ' . $a . '); ?>';

			case 'plugins':
				return '<?php echo $__env->plugins(' . $a . '); ?>';

			// csrf and csrfmeta are compiled in tryDirective(), which can see
			// the line break after them.
			}

		// Unreachable: tryDirective only passes names from DIRECTIVES.
		throw $this->error('unknown directive @' . $name, $line);
		}

	/**
	 * @icon's argument: one quoted name, checked against the stored icons
	 * now, so template-check and every compile report a typo; or an
	 * expression (bfm_thing_icon(...)), which Engine::icon() checks.
	 */
	private function iconArg(string $args, int $line): string
		{
		$a = trim($args);

		if (preg_match('/\A([\'"])([^\'"]*)\1\z/', $a, $m) === 1)
			{
			if (!Icons::has($m[2]))
				{
				throw $this->error('@icon: no stored icon "' . $m[2] . '" (core/Template/Icons.php lists them)', $line);
				}
			return "'" . $m[2] . "'";
			}

		if (count($this->splitArgs($a)) !== 1)
			{
			throw $this->error('@icon takes one icon name', $line);
			}

		return $a;
		}

	private function push(string $name, int $line, int $id = 0): void
		{
		$this->stack[] = ['name' => $name, 'line' => $line, 'id' => $id];
		}

	/**
	 * @return array{name:string, line:int, id:int}
	 */
	private function expectOpen(string $name, int $line): array
		{
		$open = end($this->stack);

		if ($open === false || !in_array($open['name'], self::BELONGS_TO[$name], true))
			{
			throw $this->error('@' . $name . ' outside @' . implode(' / @', self::BELONGS_TO[$name]), $line);
			}

		return $open;
		}

	private function pop(string $name, int $line): void
		{
		$this->expectOpen($name, $line);
		array_pop($this->stack);
		}

	/**
	 * Position of $close at or after $from, skipping anything inside PHP
	 * string literals. With $parens, nested ( ) are balanced too. Null if absent.
	 */
	private function findClose(string $text, int $from, string $close, bool $parens = false): ?int
		{
		$len   = strlen($text);
		$quote = null;
		$depth = 0;

		for ($i = $from; $i < $len; $i++)
			{
			$c = $text[$i];

			if ($quote !== null)
				{
				if ($c === '\\')
					{
					$i++;
					}
				elseif ($c === $quote)
					{
					$quote = null;
					}
				continue;
				}

			if ($c === '"' || $c === "'")
				{
				$quote = $c;
				continue;
				}

			if ($parens)
				{
				if ($c === '(')
					{
					$depth++;
					continue;
					}
				if ($c === ')')
					{
					if ($depth === 0)
						{
						return $i;
						}
					$depth--;
					}
				continue;
				}

			if (substr_compare($text, $close, $i, strlen($close)) === 0)
				{
				return $i;
				}
			}

		return null;
		}

	/**
	 * Splits an argument list on its top-level commas (not inside strings,
	 * brackets or parentheses). Used only to count arguments.
	 *
	 * @return list<string>
	 */
	private function splitArgs(string $args): array
		{
		$parts = [];
		$buf   = '';
		$depth = 0;
		$quote = null;
		$len   = strlen($args);

		for ($i = 0; $i < $len; $i++)
			{
			$c = $args[$i];

			if ($quote !== null)
				{
				$buf .= $c;
				if ($c === '\\' && $i + 1 < $len)
					{
					$buf .= $args[++$i];
					}
				elseif ($c === $quote)
					{
					$quote = null;
					}
				continue;
				}

			if ($c === '"' || $c === "'")
				{
				$quote = $c;
				}
			elseif ($c === '(' || $c === '[' || $c === '{')
				{
				$depth++;
				}
			elseif ($c === ')' || $c === ']' || $c === '}')
				{
				$depth--;
				}
			elseif ($c === ',' && $depth === 0)
				{
				$parts[] = $buf;
				$buf     = '';
				continue;
				}

			$buf .= $c;
			}

		if (trim($buf) !== '')
			{
			$parts[] = $buf;
			}

		return $parts;
		}

	private function lineAt(string $text, int $baseLine, int $offset): int
		{
		return $baseLine + substr_count($text, "\n", 0, $offset);
		}

	private function error(string $what, int $line): TemplateError
		{
		return new TemplateError(
			'Template syntax error in ' . ($this->file !== '' ? $this->file : '(string)') . ' line ' . $line . ': ' . $what . '.',
			$this->file,
			$line,
		);
		}
	}
