<?php
declare(strict_types=1);

namespace Bfm\Core\Text;

/**
 * A small Markdown set, turned into HTML by our own code (C1 Q2 B; also C2
 * items and C3 comments). C1-BUILDPLAN.md section 4.
 *
 * Supported, exactly:
 *   paragraphs (a blank line between them); line breaks kept inside one
 *   **bold** and __bold__; *italic* and _italic_
 *   # to ### headings, shown as h3 to h5 (never outranking the page);
 *     in a help file h2 to h4 (toHelpHtml(), U1 Part 1a)
 *   - or * or + bulleted lists, 1. or 1) numbered lists, two levels
 *   > quotes
 *   [text](address) links; bare http:// and https:// addresses
 *   @[Name](u:42) mentions (C3 Q12 B), only when the caller passes a
 *     lookup of people; without one the syntax is plain text, as before
 *
 * Everything else is shown exactly as typed, including any HTML.
 *
 * Mentions: the stored name is ignored when person 42 is in the lookup;
 * their current name is shown, as <span class="mention"> (plus
 * "mention-me" for the person reading) when they can still see the
 * thing, as plain "@Name" when they cannot. A number not in the lookup
 * shows the stored name as plain text. C8 (Q22 A): when the lookup gives
 * the person's page ('href', a /people/{id} address the reader may open),
 * the highlighted mention is a link to it instead of a span.
 *
 * Why it is safe:
 *   - every piece of typed text is escaped; every tag in the output is
 *     written here, never copied from the input;
 *   - a link's address must be http:, https: or mailto:, checked after
 *     entities are decoded and control characters and spaces removed
 *     ("jav&#x61;script:", "java\tscript:" are shown as text);
 *   - every link carries rel="nofollow noopener noreferrer ugc";
 *   - the work is one pass over the lines and one pass over each line's
 *     pieces. No pattern here can backtrack without limit, so a long or
 *     hostile text cannot hang a page.
 *
 * The source is what gets stored; the HTML is made each time it is shown,
 * so a fix here applies to everything already written.
 */
final class Markdown
	{
	/** Longest description accepted (the service refuses longer). */
	public const MAX_LENGTH = 20000;

	private const REL = 'nofollow noopener noreferrer ugc';

	/**
	 * A link "[text](address)" or a bare http(s) address. Each repeated
	 * part excludes its own end character and has an upper bound, so a
	 * failed match costs at most one bounded scan.
	 */
	private const LINK_OR_URL = '~\[([^\[\]\n]{1,500})\]\(([^()\s]{1,2000})\)|(?<![\w/@.])https?://[^\s<>"\'\[\]]{1,2000}~i';

	/**
	 * The same, with a mention first (groups: 1 name, 2 number, 3 link
	 * text, 4 address). Bounded the same way.
	 */
	private const MENTION_LINK_OR_URL = '~@\[([^\[\]\n]{1,200})\]\(u:([0-9]{1,19})\)|\[([^\[\]\n]{1,500})\]\(([^()\s]{1,2000})\)|(?<![\w/@.])https?://[^\s<>"\'\[\]]{1,2000}~i';

	/** A stored mention, for toPlain(). */
	private const MENTION = '/@\[([^\[\]\n]{1,200})\]\(u:[0-9]{1,19}\)/u';

	/** @var array<int, array{name:string, shown:bool, me:bool, href?:?string}>|null person number => how to show them; null: mentions are plain text */
	private ?array $people = null;

	/** @var list<string> */
	private array $html = [];

	/** @var list<string> lines of the open paragraph */
	private array $para = [];

	/** @var list<string>|null lines of the open quote */
	private ?array $quote = null;

	/** @var list<string> tags of the open lists, outermost first ('ul' or 'ol') */
	private array $lists = [];

	/**
	 * Help files only (U1 Part 1a, U1-Q6 A): where a help: or site: link
	 * leads, or null when it leads nowhere the reader can go (shown as text).
	 * Null for every other text, where such links are plain text as before.
	 *
	 * @var (\Closure(string, string): ?string)|null
	 */
	private ?\Closure $helpLink = null;

	/** The heading level "#" draws: 3 for stored text (C1), 2 in a help page under its title. */
	private int $headingBase = 3;

	/**
	 * @param array<int, array{name:string, shown:bool, me:bool, href?:?string}>|null $people
	 *        who mentions point at (CommentService builds it); null for text
	 *        that has no mentions (item notes, project descriptions)
	 */
	public static function toHtml(string $source, ?array $people = null): string
		{
		$r         = new self();
		$r->people = $people;

		foreach (explode("\n", self::clean($source)) as $line)
			{
			$r->line($line);
			}

		$r->closeAll();

		return implode("\n", $r->html);
		}

	/**
	 * A help file's body (U1 Part 1a, U1-Q6 A): the same Markdown, safety
	 * rules unchanged, plus two link forms, [text](help:topic) and
	 * [text](site:/address). $link gets the form ('help' or 'site') and what
	 * follows the colon, and gives the address to write, or null to show the
	 * link as text. Its addresses are the site's own, so they carry no rel.
	 * "#" draws h2 here (the page's title is the h1), "##" h3, "###" h4.
	 *
	 * @param \Closure(string, string): ?string $link
	 */
	public static function toHelpHtml(string $source, \Closure $link): string
		{
		$r              = new self();
		$r->helpLink    = $link;
		$r->headingBase = 2;

		foreach (explode("\n", self::clean($source)) as $line)
			{
			$r->line($line);
			}

		$r->closeAll();

		return implode("\n", $r->html);
		}

	/** Plain text for a one-line preview: markers dropped, no markup at all. */
	public static function toPlain(string $source, int $max = 200): string
		{
		$lines = [];

		// Block markers only where they mean something: at a line's start.
		foreach (explode("\n", self::clean($source)) as $line)
			{
			$line    = preg_replace(self::MENTION, '@$1', $line) ?? $line;
			$lines[] = preg_replace('/^\s{0,3}(?:#{1,3}|>|[-*+]|\d{1,9}[.)])\s+/', '', $line) ?? '';
			}

		$text = str_replace(['**', '__'], '', implode(' ', $lines));
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

		return mb_strlen($text, 'UTF-8') > $max ? rtrim(mb_substr($text, 0, $max - 1, 'UTF-8')) . '…' : $text;
		}

	/**
	 * The text as it reads on the page, for search (C7 section 3): rendered
	 * as toHtml() renders it, then only the text kept. So formatting
	 * symbols are gone, a link's text is kept and its address is not, and
	 * a mention is "@Name" under the name stored with it. Blocks and line
	 * breaks become spaces; the result is one line.
	 *
	 * (toPlain() above is the one-line preview, which keeps link markup.)
	 */
	public static function toSearchText(string $source): string
		{
		$src  = preg_replace(self::MENTION, '@$1', self::clean($source)) ?? '';
		$html = self::toHtml($src);

		// Every tag is one this class wrote; a block's end or a line break
		// separates words.
		$html = preg_replace('~<(?:br|/p|/li|/h[3-5]|/blockquote|/ul|/ol)\b[^>]*>~i', ' ', $html) ?? '';
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
		}

	// ------------------------------------------------------------- blocks

	private function line(string $line): void
		{
		if (trim($line) === '')
			{
			$this->closeAll();
			return;
			}

		if (preg_match('/^ {0,3}(#{1,3})[ \t]+(.*)$/', $line, $m) === 1)
			{
			$text = rtrim($m[2], " \t#");

			if ($text !== '')
				{
				$this->closeAll();
				$level        = strlen($m[1]) + $this->headingBase - 1;
				$this->html[] = "<h{$level}>" . $this->inline($text) . "</h{$level}>";
				return;
				}
			}

		if (preg_match('/^ {0,3}>[ ]?(.*)$/', $line, $m) === 1)
			{
			if ($this->quote === null)
				{
				$this->closeAll();
				$this->quote = [];
				}

			$this->quote[] = $m[1];
			return;
			}

		if (preg_match('/^([ \t]*)([-*+]|(\d{1,9})[.)])[ \t]+(.*)$/', $line, $m) === 1)
			{
			$indent = strlen(str_replace("\t", '    ', $m[1]));
			$level  = ($indent >= 2 && $this->lists !== []) ? 2 : 1;
			$tag    = $m[3] !== '' ? 'ol' : 'ul';
			$start  = $m[3] !== '' ? (int) $m[3] : 1;

			$this->closeParagraph();
			$this->closeQuote();
			$this->listItem($level, $tag, $start, $m[4]);
			return;
			}

		// Anything else continues what is open: a list item, a quote, or a
		// paragraph.
		if ($this->lists !== [])
			{
			$this->html[] = '<br>' . $this->inline(trim($line));
			return;
			}

		if ($this->quote !== null)
			{
			$this->quote[] = $line;
			return;
			}

		$this->para[] = $line;
		}

	private function listItem(int $level, string $tag, int $start, string $content): void
		{
		while (count($this->lists) > $level)
			{
			$this->closeList();
			}

		if (count($this->lists) === $level && $this->lists[$level - 1] !== $tag)
			{
			$this->closeList();
			}

		if (count($this->lists) === $level)
			{
			$this->html[] = '</li>';
			}
		else
			{
			$this->lists[] = $tag;
			$this->html[]  = $tag === 'ol' && $start !== 1 ? '<ol start="' . $start . '">' : "<{$tag}>";
			}

		$this->html[] = '<li>' . $this->inline($content);
		}

	private function closeList(): void
		{
		$tag          = array_pop($this->lists);
		$this->html[] = "</li></{$tag}>";
		}

	private function closeParagraph(): void
		{
		if ($this->para === [])
			{
			return;
			}

		$this->html[] = '<p>' . implode("<br>\n", array_map($this->inline(...), $this->para)) . '</p>';
		$this->para   = [];
		}

	private function closeQuote(): void
		{
		if ($this->quote === null)
			{
			return;
			}

		$paras = [];
		$open  = [];

		foreach ($this->quote as $l)
			{
			if (trim($l) === '')
				{
				if ($open !== [])
					{
					$paras[] = $open;
					$open    = [];
					}

				continue;
				}

			$open[] = $l;
			}

		if ($open !== [])
			{
			$paras[] = $open;
			}

		$inner = '';

		foreach ($paras as $p)
			{
			$inner .= '<p>' . implode("<br>\n", array_map($this->inline(...), $p)) . '</p>';
			}

		if ($inner !== '')
			{
			$this->html[] = '<blockquote>' . $inner . '</blockquote>';
			}

		$this->quote = null;
		}

	private function closeAll(): void
		{
		$this->closeParagraph();
		$this->closeQuote();

		while ($this->lists !== [])
			{
			$this->closeList();
			}
		}

	// ------------------------------------------------------------- inline

	private function inline(string $raw): string
		{
		$out      = '';
		$pos      = 0;
		$mentions = $this->people !== null;
		$text     = $mentions ? 3 : 1;
		$address  = $text + 1;

		if (preg_match_all($mentions ? self::MENTION_LINK_OR_URL : self::LINK_OR_URL, $raw, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0)
			{
			foreach ($all as $m)
				{
				[$whole, $at] = $m[0];

				$out .= self::emphasis(substr($raw, $pos, $at - $pos));
				$pos  = $at + strlen($whole);

				if ($mentions && isset($m[2]) && $m[2][1] >= 0)
					{
					$out .= $this->mention($m[1][0], $m[2][0]);

					continue;
					}

				if (isset($m[$address]) && $m[$address][1] >= 0)
					{
					// U1 Part 1a: a help file's own links, to a topic or a page of the site.
					if ($this->helpLink !== null && preg_match('~\A(help|site):(.{1,500})\z~', $m[$address][0], $hm) === 1)
						{
						$to   = ($this->helpLink)($hm[1], $hm[2]);
						$out .= $to === null
							? self::emphasis($m[$text][0])
							: '<a href="' . self::e($to) . '">' . self::emphasis($m[$text][0]) . '</a>';

						continue;
						}

					$url  = self::safeUrl($m[$address][0]);
					$out .= $url === null
						? self::e($whole)
						: '<a href="' . self::e($url) . '" rel="' . self::REL . '">' . self::e($m[$text][0]) . '</a>';

					continue;
					}

				// A bare address: punctuation at its end belongs to the
				// sentence ("see https://example.com.").
				$addr = rtrim($whole, '.,;:!?)\'');
				$tail = substr($whole, strlen($addr));
				$url  = self::safeUrl($addr);

				$out .= $url === null
					? self::e($whole)
					: '<a href="' . self::e($url) . '" rel="' . self::REL . '">' . self::e($addr) . '</a>' . self::e($tail);
				}
			}

		return $out . self::emphasis(substr($raw, $pos));
		}

	/**
	 * One mention: the person's current name when the lookup has them
	 * (highlighted only while they can still see the thing), else the name
	 * as it was stored, as plain text. Escaped either way.
	 */
	private function mention(string $stored, string $number): string
		{
		$p = ctype_digit($number) && strlen($number) <= 18 ? ($this->people[(int) $number] ?? null) : null;

		if ($p === null)
			{
			return self::e('@' . $stored);
			}

		if (!$p['shown'])
			{
			return self::e('@' . $p['name']);
			}

		$class = 'mention' . ($p['me'] ? ' mention-me' : '');
		$href  = $p['href'] ?? null;

		// C8 (Q22 A): a link to the person's page when the reader may open
		// it. The address is the caller's (/people/{id} under the site's
		// folder), checked here as any link is: a path inside the site only.
		// Every folder part must be non-empty, so "//host/people/7" (another
		// site, to a browser) can never pass.
		if (is_string($href) && preg_match('~\A(?:/[A-Za-z0-9_-]+)*/people/[0-9]{1,19}\z~', $href) === 1)
			{
			return '<a class="' . $class . '" href="' . self::e($href) . '">' . self::e('@' . $p['name']) . '</a>';
			}

		return '<span class="' . $class . '">' . self::e('@' . $p['name']) . '</span>';
		}

	/**
	 * Bold and italic by pairing markers, one pass. A marker run of one is
	 * italic, two is bold, longer is text. Each kind keeps its own list of
	 * open markers; closing one drops any other kind opened after it (left
	 * as text), so tags always nest, and each open marker is dropped at most
	 * once.
	 */
	private static function emphasis(string $raw): string
		{
		if ($raw === '')
			{
			return '';
			}

		$parts = preg_split('/(\*+|_+)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$raw];
		$tags  = [];       // part index => tag text
		$open  = [];       // kind => list of part indexes
		$n     = count($parts);

		for ($i = 1; $i < $n; $i += 2)
			{
			$run = $parts[$i];
			$len = strlen($run);

			if ($len > 2)
				{
				continue;
				}

			$char = $run[0];
			$prev = $parts[$i - 1] !== '' ? substr($parts[$i - 1], -1) : ($i >= 2 ? substr($parts[$i - 2], -1) : '');
			$next = $parts[$i + 1] !== '' ? $parts[$i + 1][0] : ($i + 2 < $n ? $parts[$i + 2][0] : '');

			$canOpen  = $next !== '' && !self::isSpace($next);
			$canClose = $prev !== '' && !self::isSpace($prev);

			// snake_case_words are not italic.
			if ($char === '_')
				{
				$canOpen  = $canOpen && !self::isWordChar($prev);
				$canClose = $canClose && !self::isWordChar($next);
				}

			$kind = $char . $len;

			if ($canClose && !empty($open[$kind]))
				{
				$opener = array_pop($open[$kind]);
				$tag    = $len === 2 ? 'strong' : 'em';

				$tags[$opener] = "<{$tag}>";
				$tags[$i]      = "</{$tag}>";

				foreach ($open as $k => $list)
					{
					while ($list !== [] && end($list) > $opener)
						{
						array_pop($list);
						}

					$open[$k] = $list;
					}

				continue;
				}

			if ($canOpen)
				{
				$open[$kind][] = $i;
				}
			}

		$out = '';

		foreach ($parts as $i => $part)
			{
			$out .= $tags[$i] ?? self::e($part);
			}

		return $out;
		}

	// ------------------------------------------------------------ helpers

	/**
	 * The address to use, or null when it is not one we allow. Entities are
	 * decoded and control characters and spaces removed first, as a browser
	 * would, so a disguised scheme cannot pass.
	 */
	private static function safeUrl(string $typed): ?string
		{
		$url = html_entity_decode($typed, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$url = preg_replace('/[\x00-\x20\x7F]+/', '', $url) ?? '';

		if (preg_match('~^(?:https?://[^/\s]|mailto:[^@\s/]+@[^@\s/]+$)~i', $url) !== 1)
			{
			return null;
			}

		return $url;
		}

	private static function clean(string $source): string
		{
		$text = mb_scrub($source, 'UTF-8');
		$text = str_replace(["\r\n", "\r"], "\n", $text);

		// Control characters other than tab and line feed are dropped.
		return preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text) ?? '';
		}

	private static function isSpace(string $c): bool
		{
		return $c === ' ' || $c === "\t" || $c === "\n";
		}

	/** Letters and digits, and any byte of a non-ASCII character. */
	private static function isWordChar(string $c): bool
		{
		return $c !== '' && (ctype_alnum($c) || ord($c) >= 0x80);
		}

	private static function e(string $s): string
		{
		return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
		}
	}
