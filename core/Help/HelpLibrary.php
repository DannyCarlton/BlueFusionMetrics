<?php
declare(strict_types=1);

namespace Bfm\Core\Help;

use Bfm\Core\Words\Words;

/**
 * The user guide's files, read and checked (U1 Part 1b; U1-QUESTIONS-
 * PROPOSED.md, Answers: Q1 to Q13 A). Nothing in a help file is ever run:
 * each is UTF-8 text, read as Markdown when a page draws it.
 *
 * ---------------------------------------------------------------------------
 * WHERE THE FILES ARE
 * ---------------------------------------------------------------------------
 *   BlueFusionMetrics.com/help/topics.json   core's index (below)
 *   BlueFusionMetrics.com/help/<topic>.md    one file a topic
 *   modules/<id>/help/<topic>.md             a module's topics, its index in
 *                                            module.json's "help" field
 *
 * ---------------------------------------------------------------------------
 * AN INDEX
 * ---------------------------------------------------------------------------
 * Core's topics.json:
 *   groups   1 to 20 groups, in the order a reader meets them:
 *            {"name": "start", "title": "Getting started", "for": "Everyone",
 *             "needs": [], "topics": ["start", "logging-in", ...]}
 *            needs: who it is written for, as permissions, any one enough:
 *            "site:<permission>" held, or "project:<permission>" held in any
 *            project the reader sees; [] everyone. The help home shows a
 *            reader's own groups first (U1-Q8 A); every topic stays readable
 *            to everyone logged in. Each topic is in exactly one group; the
 *            group's first topic is its "start here" page (U1-Q2 A).
 *   public   topics a visitor may read (U1-Q7 A): logging in and the like.
 *   routes   route name => topic: the page's Help link (U1-Q7 A). Or a list
 *            of 2 to 5 topics (U1 Part 8a): the Help link opens the first
 *            whose group is the reader's own (HelpService::linkFor), else
 *            the first; a page that a teacher and a pupil both open.
 *   none     route names with no topic of their own (an address that draws
 *            no page, a step inside a page): their Help link opens the help
 *            home. Every GET route is in routes or none (the help check).
 * A module's "help" field: groups (as above, at most 5) and pages (a page's
 * path as module.json's pages name it, "lesson/#" => topic, or a list of
 * topics as for routes), and optionally import (the topic its Import
 * questions page opens, core's page for a module with `import`; U1
 * decisions item 7). No public topics, routes or none: a module's pages are
 * its routes.
 *
 * ---------------------------------------------------------------------------
 * A TOPIC'S FILE
 * ---------------------------------------------------------------------------
 * Its first line "# The title" (1 to 80 characters); then the body, in the
 * site's Markdown with two more link forms (Markdown::toHelpHtml): a topic,
 * [text](help:topic) or [text](help:<module>/topic), and a page of the site,
 * [text](site:/account). At most 64 KB.
 *
 * THE WORDS (U1-Q5 A): the seven words an account can rename (Words::KEYS)
 * are written as placeholders, {project} {projects} mid-sentence, {Project}
 * {Projects} at a sentence's or a label's start, filled with the reader's
 * account's words (a project's, when the Help link came from one). A word
 * meant in its ordinary sense is written {=file} ("a file on your
 * computer"), drawn as the word itself. No "a" or "an" directly before a
 * placeholder (P14-Q3 A: "an Assignment" is a guess). wordFaults() finds
 * every word written plain, outside link addresses, and every such article.
 */
final class HelpLibrary
	{
	/** A topic's or a group's name. */
	public const NAME = '/\A[a-z][a-z0-9-]{0,39}\z/';

	/** A permission a group is written for. */
	public const NEED = '/\A(site|project):([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)\z/';

	/** A help file at most. */
	public const MAX_BYTES = 65536;

	/** Topics in core's index, or in one module's, at most. */
	public const MAX_TOPICS = 150;

	/** Groups in core's index; a module's has at most MODULE_GROUPS. */
	public const MAX_GROUPS    = 20;
	public const MODULE_GROUPS = 5;

	/** Topics one page may name (routes, pages), at most. */
	public const PAGE_TOPICS = 5;

	/** A title at most. */
	public const TITLE_MAX = 80;

	/**
	 * The technical words (E2 Part 4b-3, 12-08): name => pattern. A reader with no web experience would not know them,
	 * so outside a "## For a technical helper" section the first use of each on a page is explained in its sentence
	 * (termFaults()). devstatus/scripts/u1-wordcheck.py holds the same list: change both together.
	 */
	public const TERMS = [
		'server' => '(?:web )?servers?',
		'web host' => 'web hosts?|hosting company',
		'control panel' => 'control panels?',
		'cPanel' => 'cPanel',
		'PHP' => 'PHP',
		'database' => 'databases?',
		'MariaDB' => 'MariaDB',
		'MySQL' => 'MySQL',
		'phpMyAdmin' => 'phpMyAdmin',
		'cron' => '(?<!BFM )cron(?: jobs?)?',
		'.htaccess' => '\\.htaccess',
		'FTP' => 'S?FTP',
		'shell' => 'shell',
		'command line' => 'command[- ]line',
		'terminal' => 'terminal',
		'SSH' => 'SSH',
		'passkey' => 'passkeys?',
		'SMTP' => 'SMTP',
		'Apache' => 'Apache',
		'URL' => 'URLs?',
		'cache' => 'cache[ds]?',
		'token' => 'tokens?',
		'domain' => '(?:sub)?domains?',
		'DNS' => 'DNS',
		'HTTPS' => 'HTTPS?',
		'SSL' => 'SSL|TLS',
		'certificate' => 'certificates?',
		'port' => 'ports?',
		'config.php' => 'config\\.php',
		'migration' => 'migrations?|migrate',
		'Markdown' => 'Markdown',
		'CSV' => 'CSV',
		'JSON' => 'JSON',
		'UTF-8' => 'UTF-8',
		'API' => 'APIs?',
		'localhost' => 'localhost',
		'root' => 'root',
		'permissions (files)' => 'chmod|chown|file permissions',
		'upload limit' => 'upload_max_filesize|post_max_size',
		'JavaScript' => 'JavaScript',
		'PIN' => 'PIN',
		'IMAP' => 'IMAP',
		'two-factor' => 'two-factor|2FA',
		];

	/** The TERMS matched with their letters' case (the rest ignore it). */
	public const TERMS_CASED = ['PHP', 'SSH', 'FTP', 'DNS', 'CSV', 'JSON', 'API', 'URL', 'SMTP', 'IMAP', 'HTTPS', 'SSL', 'cPanel', 'PIN'];

	/** What may follow a technical word's first use to explain it: "(", ":", ", a", " is a", " means" (two words may stand between). */
	public const TERM_MARK = '~\A\S*?(?:\*\*)?(?:\s+\S+){0,2}?(?:\s*\(|\s*:|,\s+(?:a|an|the|which|where|that|so|for example)\b|\s+(?:is|are)\s+(?:a|an|the|where|what|how|when|your|one)\b|\s+means\b)~';

	/** The keys of a group. */
	private const GROUP_KEYS = ['for', 'name', 'needs', 'title', 'topics'];

	/** A placeholder: {project}, {Projects}; {=file} the ordinary word. */
	public const PLACEHOLDER = '~\{(=?)(project|item|member|discussion|file|folder|comment|Project|Item|Member|Discussion|File|Folder|Comment)(s?)\}~';

	/**
	 * Core's or a module's index, checked. $module: null for core's
	 * topics.json, else the module's id (its "help" field).
	 *
	 * @return array{index: ?array{groups: list<array{name:string,title:string,for:string,needs:list<string>,topics:list<string>}>,
	 *               public: list<string>, routes: array<string,string|list<string>>, none: list<string>,
	 *               pages: array<string,string|list<string>>},
	 *               faults: list<string>}
	 */
	public static function readIndex(mixed $data, ?string $module): array
		{
		$where  = $module === null ? 'help/topics.json' : $module . '/module.json `help`';
		$faults = [];
		$vars   = $data instanceof \stdClass ? get_object_vars($data) : (is_array($data) && !array_is_list($data) ? $data : null);

		if ($vars === null)
			{
			return ['index' => null, 'faults' => [$where . ' must be an object: {"groups": [...]' . ($module === null
				? ', "public": [...], "routes": {...}, "none": [...]}' : ', "pages": {...}}')]];
			}

		$want = $module === null ? ['groups', 'none', 'public', 'routes'] : ['groups', 'pages'];
		$keys = array_map('strval', array_keys($vars));
		sort($keys);

		// A module's optional `import` (U1 decisions item 7): the topic its
		// Import questions page (core's, module.row.import) opens.
		if ($module !== null && in_array('import', $keys, true))
			{
			$keys = array_values(array_diff($keys, ['import']));
			}

		if ($keys !== $want)
			{
			return ['index' => null, 'faults' => [$where . ' takes exactly ' . implode(', ', $want) . '; it has '
				. ($keys === [] ? 'nothing' : implode(', ', array_map(self::shown(...), $keys))) . '.']];
			}

		// ------------------------------------------------------------ groups
		$groups = [];
		$seen   = [];
		$raw    = self::listOf($vars['groups']);
		$most   = $module === null ? self::MAX_GROUPS : self::MODULE_GROUPS;

		if ($raw === null || $raw === [] || count($raw) > $most)
			{
			$faults[] = $where . ': `groups` is a list of 1 to ' . $most . ' groups.';
			$raw      = [];
			}

		foreach ($raw as $n => $g)
			{
			$at = $where . ' group ' . ($n + 1);
			$gv = $g instanceof \stdClass ? get_object_vars($g) : (is_array($g) && !array_is_list($g) ? $g : null);

			if ($gv === null)
				{
				$faults[] = $at . ' must be an object: {"name", "title", "for", "needs", "topics"}.';
				continue;
				}

			$gk = array_map('strval', array_keys($gv));
			sort($gk);

			if ($gk !== self::GROUP_KEYS)
				{
				$faults[] = $at . ' takes exactly name, title, for, needs and topics.';
				continue;
				}

			if (!is_string($gv['name']) || preg_match(self::NAME, $gv['name']) !== 1)
				{
				$faults[] = $at . ': `name` is lower-case letters, digits and -, starting with a letter, at most 40.';
				continue;
				}

			$at .= ' (' . $gv['name'] . ')';

			foreach (['title' => 1, 'for' => 1] as $k => $min)
				{
				if (!is_string($gv[$k]) || mb_strlen(trim($gv[$k]), 'UTF-8') < $min || mb_strlen($gv[$k], 'UTF-8') > self::TITLE_MAX)
					{
					$faults[] = $at . ': `' . $k . '` is 1 to ' . self::TITLE_MAX . ' characters.';
					continue 2;
					}
				}

			$needs = self::listOf($gv['needs']);

			if ($needs === null || count($needs) > 10)
				{
				$faults[] = $at . ': `needs` is a list of at most 10 permissions, "site:<name>" or "project:<name>" ([] for everyone).';
				continue;
				}

			foreach ($needs as $need)
				{
				if (!is_string($need) || preg_match(self::NEED, $need) !== 1)
					{
					$faults[] = $at . ': `needs` holds "' . self::shown(is_string($need) ? $need : '?') . '"; each is "site:<permission>" or'
						. ' "project:<permission>".';
					continue 2;
					}
				}

			$topics = self::listOf($gv['topics']);

			if ($topics === null || $topics === [])
				{
				$faults[] = $at . ': `topics` is a list of 1 or more topic names, its "start here" topic first.';
				continue;
				}

			foreach ($topics as $t)
				{
				if (!is_string($t) || preg_match(self::NAME, $t) !== 1)
					{
					$faults[] = $at . ': `topics` holds a name that is not a topic\'s (lower-case letters, digits and -).';
					continue 2;
					}

				if (isset($seen[$t]))
					{
					$faults[] = $at . ': the topic `' . $t . '` is already in the group `' . $seen[$t] . '`; a topic is in one group.';
					continue 2;
					}

				$seen[$t] = $gv['name'];
				}

			if (in_array($gv['name'], array_column($groups, 'name'), true))
				{
				$faults[] = $at . ': two groups are named `' . $gv['name'] . '`.';
				continue;
				}

			$groups[] = ['name' => $gv['name'], 'title' => trim($gv['title']), 'for' => trim($gv['for']),
				'needs' => array_values(array_map('strval', $needs)), 'topics' => array_values(array_map('strval', $topics))];
			}

		if (count($seen) > self::MAX_TOPICS)
			{
			$faults[] = $where . ' names ' . count($seen) . ' topics; at most ' . self::MAX_TOPICS . '.';
			}

		$index = ['groups' => $groups, 'public' => [], 'routes' => [], 'none' => [], 'pages' => [], 'import' => null];

		// ------------------------------------------ public, routes, none, pages
		if ($module === null)
			{
			$public = self::listOf($vars['public']);
			$none   = self::listOf($vars['none']);
			$routes = self::mapOf($vars['routes']);

			foreach ((array) $public as $t)
				{
				if (!is_string($t) || !isset($seen[$t]))
					{
					$faults[] = $where . ': `public` names `' . self::shown(is_string($t) ? $t : '?') . '`, which is in no group.';
					continue;
					}

				$index['public'][] = $t;
				}

			foreach ((array) $routes as $route => $t)
				{
				$t = self::topicsOf($t, $seen);

				if (preg_match('/\A[a-z][a-z0-9_.]{0,79}\z/', (string) $route) !== 1 || $t === null)
					{
					$faults[] = $where . ': `routes` maps `' . self::shown((string) $route) . '` to a topic in no group'
						. ' (or a list of 2 to ' . self::PAGE_TOPICS . ' such topics, each once).';
					continue;
					}

				$index['routes'][(string) $route] = $t;
				}

			foreach ((array) $none as $route)
				{
				if (!is_string($route) || preg_match('/\A[a-z][a-z0-9_.]{0,79}\z/', $route) !== 1 || isset($index['routes'][$route]))
					{
					$faults[] = $where . ': `none` holds `' . self::shown(is_string($route) ? $route : '?') . '`, not a route name, or one'
						. ' `routes` already maps.';
					continue;
					}

				$index['none'][] = $route;
				}

			if ($public === null || $none === null || $routes === null)
				{
				$faults[] = $where . ': `public` and `none` are lists; `routes` an object of route name => topic.';
				}
			}
		else
			{
			$pages = self::mapOf($vars['pages']);

			if ($pages === null)
				{
				$faults[] = $where . ': `pages` is an object of a page\'s path (as `pages` names it) => topic.';
				}

			foreach ((array) $pages as $path => $t)
				{
				$t = self::topicsOf($t, $seen);

				if ($t === null)
					{
					$faults[] = $where . ': `pages` maps `' . self::shown((string) $path) . '` to a topic in no group'
						. ' (or a list of 2 to ' . self::PAGE_TOPICS . ' such topics, each once).';
					continue;
					}

				$index['pages'][(string) $path] = $t;
				}

			if (array_key_exists('import', $vars))
				{
				if (!is_string($vars['import']) || !isset($seen[$vars['import']]))
					{
					$faults[] = $where . ': `import` names a topic in no group (the topic its Import questions page opens).';
					}
				else
					{
					$index['import'] = $vars['import'];
					}
				}
			}

		return ['index' => $faults === [] ? $index : null, 'faults' => $faults];
		}

	/**
	 * A topic's file: its title and body, or why not. $where names the file
	 * in a fault.
	 *
	 * @return array{title: ?string, body: string, faults: list<string>}
	 */
	public static function readTopic(string $text, string $where): array
		{
		if (strlen($text) > self::MAX_BYTES)
			{
			return ['title' => null, 'body' => '', 'faults' => [$where . ' is ' . strlen($text) . ' bytes; at most ' . self::MAX_BYTES . '.']];
			}

		if (str_contains($text, "\0") || !mb_check_encoding($text, 'UTF-8'))
			{
			return ['title' => null, 'body' => '', 'faults' => [$where . ' is not UTF-8 text.']];
			}

		$text  = str_replace(["\r\n", "\r"], "\n", (string) preg_replace('/\A\xEF\xBB\xBF/', '', $text));
		$lines = explode("\n", $text);
		$first = trim((string) array_shift($lines));

		if (preg_match('/\A# (.+)\z/u', $first, $m) !== 1 || mb_strlen(trim($m[1]), 'UTF-8') > self::TITLE_MAX)
			{
			return ['title' => null, 'body' => '', 'faults' => [$where . ': its first line is "# " and the title, at most ' . self::TITLE_MAX
				. ' characters.']];
			}

		return ['title' => trim($m[1]), 'body' => trim(implode("\n", $lines)), 'faults' => []];
		}

	/** A file's text as the checks read it: no byte-order mark, LF line ends (so line numbers are the file's). */
	public static function lines(string $text): string
		{
		return str_replace(["\r\n", "\r"], "\n", (string) preg_replace('/\A\xEF\xBB\xBF/', '', $text));
		}

	/**
	 * Where the seven words are written plain, and "a" or "an" sits before a
	 * placeholder (U1-Q5 A; see the header): each as "line N: ...". Link
	 * addresses are skipped; a link's words are not.
	 *
	 * @return list<string>
	 */
	public static function wordFaults(string $text): array
		{
		$faults = [];
		$words  = implode('|', array_merge(Words::KEYS, array_map(static fn (string $k): string => $k . 's', Words::KEYS)));

		foreach (explode("\n", $text) as $i => $line)
			{
			// Link addresses are not words; placeholders are the words done right.
			$clean = (string) preg_replace('~\]\((?:help|site):[^()\s]*\)|\]\([^()\s]*\)~', '](x)', $line);
			$bare  = (string) preg_replace(self::PLACEHOLDER, ' ', $clean);

			if (preg_match_all('~(?<![\w{=-])(' . $words . ')(?![\w-])~i', $bare, $m) > 0)
				{
				$faults[] = 'line ' . ($i + 1) . ': "' . implode('", "', array_unique($m[1])) . '" written plain; write the placeholder'
					. ' ({project}, {Project}) or, for the ordinary word, {=file}.';
				}

			if (preg_match('~\b(a|an)\s+\{(?!=)~i', $clean) === 1)
				{
				$faults[] = 'line ' . ($i + 1) . ': "a" or "an" before a placeholder: the word may be renamed to one that takes the other.';
				}
			}

		return $faults;
		}

	/**
	 * The technical words used before they are explained (E2 Part 4b-3; Danny 12-07: the guide is for a
	 * homeschool mother with a high school diploma). Outside a "## For a technical helper" section (a ###
	 * heading inside it keeps it), the first use of each of TERMS on the page must be in a sentence that
	 * explains it: the word followed by TERM_MARK, or after "called". Later uses are free. Headings, text
	 * in double quotes (a question to send a help desk word for word), link addresses and a short bold
	 * label opening a list item (six words at most) are not read. Core's help only (HelpCheck::core): a
	 * module's upload is not held to it. Each as "line N: ...".
	 *
	 * @return list<string>
	 */
	public static function termFaults(string $text): array
		{
		$faults = [];
		$seen   = [];
		$tech   = false;

		foreach (explode("\n", $text) as $i => $line)
			{
			if (str_starts_with($line, '#'))
				{
				if (preg_match('~\A#{1,2} ~', $line) === 1)
					{
					$tech = str_starts_with($line, '## ') && str_starts_with(strtolower(trim(substr($line, 3))), 'for a technical helper');
					}

				continue;
				}

			if ($tech || trim($line) === '')
				{
				continue;
				}

			$body = (string) preg_replace('~\]\([^()\s]*\)~', ']', $line);
			$body = (string) preg_replace_callback(self::PLACEHOLDER, static fn (array $m): string => $m[2], $body);
			$body = (string) preg_replace('~"[^"\n]*"|\x{201C}[^\x{201D}\n]*\x{201D}~u', '""', $body);

			foreach ((array) preg_split('~(?:(?<=[.!?]\*\*)|(?<=[.!?]))\s+(?=[A-Z*\[])~', $body) as $s)
				{
				$s = (string) $s;

				if (preg_match('~\A\s*(?:[-*]|\d+\.)?\s*\*\*[^*]+\*\*\s*\z~', $s) === 1 && count((array) preg_split('~\s+~', trim($s))) <= 6)
					{
					continue;
					}

				foreach (self::TERMS as $name => $pattern)
					{
					if (isset($seen[$name]))
						{
						continue;
						}

					$flags = in_array($name, self::TERMS_CASED, true) ? '' : 'i';

					if (preg_match('~(?<![\w./-])(?:' . $pattern . ')(?![\w-]|\.\w|/\w)~' . $flags, $s, $m, PREG_OFFSET_CAPTURE) !== 1)
						{
						continue;
						}

					$seen[$name] = true;
					$after       = substr($s, $m[0][1] + strlen($m[0][0]));
					$before      = substr($s, 0, $m[0][1]);

					if (preg_match(self::TERM_MARK, $after) === 1 || preg_match('~called\s+(?:\*\*)?\z~i', $before) === 1)
						{
						continue;
						}

					$faults[] = 'line ' . ($i + 1) . ': "' . $m[0][0] . '" is a technical word used before it is explained: explain it in'
						. ' the sentence that first uses it on the page (the word, then "(", ":", ", a ..." or "is a ..."), or move it'
						. ' under "## For a technical helper".';
					}
				}
			}

		return $faults;
		}

	/**
	 * The help: and site: links in a body, each [form, target, line].
	 *
	 * @return list<array{0:string, 1:string, 2:int}>
	 */
	public static function links(string $text): array
		{
		$out = [];

		foreach (explode("\n", $text) as $i => $line)
			{
			if (preg_match_all('~\]\((help|site):([^()\s]{1,500})\)~', $line, $m, PREG_SET_ORDER) > 0)
				{
				foreach ($m as $one)
					{
					$out[] = [$one[1], $one[2], $i + 1];
					}
				}
			}

		return $out;
		}

	/** A site: link's address: a path from the site's root, nothing that could leave it. */
	public static function sitePath(string $target): ?string
		{
		return preg_match('~\A/(?:[a-z0-9_-]+(?:/[a-z0-9_-]+)*)?\z~', $target) === 1 ? $target : null;
		}

	/**
	 * The placeholders filled: $word(key, plural, mid) gives a word; {=file}
	 * is the word itself.
	 *
	 * @param \Closure(string, bool, bool): string $word
	 */
	public static function fill(string $text, \Closure $word): string
		{
		return (string) preg_replace_callback(self::PLACEHOLDER, static function (array $m) use ($word): string
			{
			if ($m[1] === '=')
				{
				return $m[2] . $m[3];
				}

			return $word(strtolower($m[2]), $m[3] === 's', ctype_lower($m[2][0]));
			}, $text);
		}

	/** @return list<mixed>|null */
	/**
	 * A page's topic as routes and pages hold it: a topic in a group, or a
	 * list of 2 to PAGE_TOPICS of them, each once (U1 Part 8a). Null when
	 * it is neither. A list stays a list; one topic stays a string.
	 *
	 * @param array<string,mixed> $seen the topics of the groups
	 * @return string|list<string>|null
	 */
	private static function topicsOf(mixed $v, array $seen): string|array|null
		{
		if (is_string($v))
			{
			return isset($seen[$v]) ? $v : null;
			}

		if (!is_array($v) || !array_is_list($v) || count($v) < 2 || count($v) > self::PAGE_TOPICS)
			{
			return null;
			}

		foreach ($v as $t)
			{
			if (!is_string($t) || !isset($seen[$t]))
				{
				return null;
				}
			}

		return count(array_unique($v)) === count($v) ? $v : null;
		}

	/**
	 * Every topic a routes or pages entry names, as a list.
	 *
	 * @param string|list<string> $v
	 * @return list<string>
	 */
	public static function topicList(string|array $v): array
		{
		return is_string($v) ? [$v] : array_values($v);
		}

	private static function listOf(mixed $v): ?array
		{
		return is_array($v) && array_is_list($v) ? $v : null;
		}

	/** @return array<string,mixed>|null */
	private static function mapOf(mixed $v): ?array
		{
		if ($v instanceof \stdClass)
			{
			return get_object_vars($v);
			}

		return is_array($v) && ($v === [] || !array_is_list($v)) ? $v : null;
		}

	/** A name from a file, safe in a message. */
	private static function shown(string $s): string
		{
		$s = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $s);

		return mb_strlen($s, 'UTF-8') > 40 ? mb_substr($s, 0, 39, 'UTF-8') . '…' : $s;
		}
	}
