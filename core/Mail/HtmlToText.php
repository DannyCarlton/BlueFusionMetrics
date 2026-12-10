<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * The automatic plain-text copy of an HTML message (decision J3 C). A theme's
 * mail/text/<name> template replaces it when present.
 *
 *   <h1>Title</h1>        Title          <ul><li>One</li>   - One
 *                         =====          <ol><li>One</li>   1. One
 *   <h2>Sub</h2>          Sub            (nested lists indent under the item)
 *                         ---
 *   <a href="https://x/y">Reset</a>     Reset (https://x/y)
 *   <blockquote>          "> " in front of every line
 *   <pre>                 spacing kept
 *   <img alt="Logo">      Logo
 *   table cells           one per line (mail layouts use tables for layout,
 *                         so side-by-side cells are rarely data)
 *
 * Links: only http, https and mailto addresses are shown; a link whose text
 * already is its address is not repeated. head, style, script, title and
 * similar content is dropped. Lines are not wrapped: quoted-printable keeps
 * the bytes within line limits, and wrapping would break long links.
 *
 * Uses PHP's DOM extension (required by the installer since B2).
 */
final class HtmlToText
	{
	/** Dropped with everything inside. */
	private const SKIP = [
		'head', 'title', 'style', 'script', 'template', 'noscript',
		'iframe', 'object', 'embed', 'svg', 'canvas', 'select',
	];

	/** Start on a new line. */
	private const LINE = [
		'div', 'tr', 'td', 'th', 'dt', 'dd', 'address', 'figure', 'figcaption',
		'caption', 'center', 'form', 'nav', 'main', 'aside', 'fieldset', 'legend',
	];

	/** Separated from what is around them by a blank line. */
	private const PARAGRAPH = [
		'p', 'table', 'section', 'article', 'header', 'footer', 'dl',
	];

	private string $out = '';

	/** Line breaks owed before the next text: 0, 1 (new line) or 2 (blank line). */
	private int $break = 0;

	private bool $lineStart = true;

	/** True when the last thing written is a blank line. */
	private bool $blank = false;

	/** Just wrote a list marker: the item's first text goes on the same line. */
	private bool $afterMarker = false;

	/** @var list<string> "> " for quotes, spaces for list-item continuation */
	private array $prefix = [];

	/** @var list<array{ordered:bool, next:int}> */
	private array $lists = [];

	private int $pre = 0;

	private bool $preFresh = false;

	public static function convert(string $html): string
		{
		return (new self())->run($html);
		}

	private function run(string $html): string
		{
		if (!mb_check_encoding($html, 'UTF-8'))
			{
			$html = (string) mb_convert_encoding($html, 'UTF-8', 'UTF-8');
			}

		if (trim($html) === '')
			{
			return '';
			}

		// libxml's HTML parser guesses the character set from the document,
		// and older versions guess Latin-1. Turning every non-ASCII character
		// into a numeric reference first makes the input pure ASCII, so the
		// guess cannot matter.
		$html = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');

		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors(true);

		try
			{
			$loaded = $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NODEFDTD);
			}
		finally
			{
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
			}

		if (!$loaded || $doc->documentElement === null)
			{
			return '';
			}

		$this->walk($doc->documentElement);

		$text = str_replace(["\u{00A0}", "\u{00AD}", "\u{200B}", "\u{FEFF}"], [' ', '', '', ''], $this->out);
		$text = (string) preg_replace('/[ \t]+$/m', '', $text);
		$text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

		return trim($text, "\n");
		}

	private function walk(DOMNode $node): void
		{
		if ($node instanceof DOMText)
			{
			$this->text($node->data);
			return;
			}

		if (!$node instanceof DOMElement)
			{
			return;
			}

		$tag = strtolower($node->tagName);

		if (in_array($tag, self::SKIP, true))
			{
			return;
			}

		switch ($tag)
			{
			case 'br':
				$this->lineBreak();
				return;

			case 'hr':
				$this->requestBreak(2);
				$this->write(str_repeat('-', 40));
				$this->requestBreak(2);
				return;

			case 'img':
				$alt = trim($node->getAttribute('alt'));
				if ($alt !== '')
					{
					$this->text($alt);
					}
				return;

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$this->heading($node, $tag);
				return;

			case 'a':
				$this->link($node);
				return;

			case 'ul':
			case 'ol':
				$this->listBlock($node, $tag === 'ol');
				return;

			case 'li':
				$this->listItem($node);
				return;

			case 'blockquote':
				$this->requestBreak(2);
				$this->prefix[] = '> ';
				$this->children($node);
				array_pop($this->prefix);
				$this->requestBreak(2);
				return;

			case 'pre':
				$this->requestBreak(2);
				$this->pre++;
				$this->preFresh = true;
				$this->children($node);
				$this->pre--;
				$this->preFresh = false;
				$this->requestBreak(2);
				return;
			}

		if (in_array($tag, self::PARAGRAPH, true))
			{
			$this->requestBreak(2);
			$this->children($node);
			$this->requestBreak(2);
			return;
			}

		if (in_array($tag, self::LINE, true))
			{
			$this->requestBreak(1);
			$this->children($node);
			$this->requestBreak(1);
			return;
			}

		$this->children($node);
		}

	private function children(DOMNode $node): void
		{
		foreach ($node->childNodes as $child)
			{
			$this->walk($child);
			}
		}

	private function heading(DOMElement $node, string $tag): void
		{
		$this->requestBreak(2);
		$this->children($node);

		if (!$this->lineStart && ($tag === 'h1' || $tag === 'h2'))
			{
			$lastBreak = strrpos($this->out, "\n");
			$line      = $lastBreak === false ? $this->out : substr($this->out, $lastBreak + 1);
			$prefix    = implode('', $this->prefix);

			if ($prefix !== '' && str_starts_with($line, $prefix))
				{
				$line = substr($line, strlen($prefix));
				}

			$width = mb_strwidth(rtrim($line), 'UTF-8');

			if ($width > 0)
				{
				$this->out .= "\n" . $prefix . str_repeat($tag === 'h1' ? '=' : '-', $width);
				}
			}

		$this->requestBreak(2);
		}

	private function link(DOMElement $node): void
		{
		$href  = trim($node->getAttribute('href'));
		$start = strlen($this->out);

		$this->children($node);

		if (preg_match('~\A(?:https?://|mailto:)~i', $href) !== 1)
			{
			return;
			}

		$shown = $href;

		if (stripos($href, 'mailto:') === 0)
			{
			$shown = rawurldecode((string) strtok(substr($href, 7), '?'));
			}

		$visible = trim(preg_replace('/\s+/u', ' ', substr($this->out, $start)) ?? '');

		if ($visible === '')
			{
			$this->text($shown);
			return;
			}

		if (strcasecmp(rtrim($visible, '/'), rtrim($shown, '/')) !== 0)
			{
			$this->text(' (' . $shown . ')');
			}
		}

	private function listBlock(DOMElement $node, bool $ordered): void
		{
		$break = $this->lists === [] ? 2 : 1;
		$start = $ordered && is_numeric($node->getAttribute('start')) ? (int) $node->getAttribute('start') : 1;

		$this->requestBreak($break);
		$this->lists[] = ['ordered' => $ordered, 'next' => $start];
		$this->children($node);
		array_pop($this->lists);
		$this->requestBreak($break);
		}

	private function listItem(DOMElement $node): void
		{
		$marker = '- ';
		$depth  = count($this->lists);

		if ($depth > 0 && $this->lists[$depth - 1]['ordered'])
			{
			$marker = $this->lists[$depth - 1]['next'] . '. ';
			$this->lists[$depth - 1]['next']++;
			}

		$this->requestBreak(1);
		$this->write($marker);
		$this->afterMarker = true;

		$this->prefix[] = str_repeat(' ', strlen($marker));
		$this->children($node);
		array_pop($this->prefix);

		$this->afterMarker = false;
		$this->requestBreak(1);
		}

	private function requestBreak(int $n): void
		{
		if ($this->afterMarker)
			{
			return;
			}

		$this->break = max($this->break, $n);
		}

	private function lineBreak(): void
		{
		$this->flushBreak();
		$this->afterMarker = false;

		if ($this->out === '')
			{
			return;
			}

		if ($this->lineStart)
			{
			$this->out  .= rtrim(implode('', $this->prefix)) . "\n";
			$this->blank = true;
			return;
			}

		$this->out      .= "\n";
		$this->lineStart = true;
		}

	private function flushBreak(): void
		{
		if ($this->break === 0 || $this->out === '')
			{
			$this->break = 0;
			return;
			}

		if (!$this->lineStart)
			{
			$this->out      .= "\n";
			$this->lineStart = true;
			}

		if ($this->break === 2 && !$this->blank)
			{
			$this->out  .= rtrim(implode('', $this->prefix)) . "\n";
			$this->blank = true;
			}

		$this->break = 0;
		}

	/** Text from the document: whitespace collapsed unless inside <pre>. */
	private function text(string $s): void
		{
		if ($this->pre > 0)
			{
			if ($this->preFresh && str_starts_with($s, "\n"))
				{
				$s = substr($s, 1);
				}

			$this->preFresh = false;
			$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $s));

			foreach ($lines as $i => $line)
				{
				if ($i > 0)
					{
					$this->out      .= "\n";
					$this->lineStart = true;
					}

				if ($line !== '')
					{
					$this->write($line);
					}
				}

			return;
			}

		$s = (string) preg_replace('/[ \t\r\n\f]+/', ' ', $s);

		if ($s === '')
			{
			return;
			}

		if ($s === ' ' && ($this->lineStart || $this->break > 0 || str_ends_with($this->out, ' ')))
			{
			return;
			}

		$this->flushBreak();

		if ($this->lineStart || str_ends_with($this->out, ' '))
			{
			$s = ltrim($s, ' ');

			if ($s === '')
				{
				return;
				}
			}

		$this->write($s);
		}

	/** Writes text as is, putting the line prefix first at the start of a line. */
	private function write(string $s): void
		{
		$this->flushBreak();

		if ($this->lineStart)
			{
			$this->out      .= implode('', $this->prefix);
			$this->lineStart = false;
			}

		$this->out        .= $s;
		$this->blank       = false;
		$this->afterMarker = $this->afterMarker && trim($s) === '';
		}
	}
