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
 *
 * ---------------------------------------------------------------------------
 * THE TOUR (T1 Part 1; T1-QUESTIONS-PROPOSED.md)
 * ---------------------------------------------------------------------------
 * One topic (help/tutorial.md) is also the script of the interactive tour, so
 * the tour and its written steps never disagree (T1-Q7 A). Two kinds of line,
 * each a whole line, never drawn on the help page (withoutTour()):
 *
 *   @tour example id=school label="School" top="School year" inside="Math"
 *         level="Lesson" levels="Lessons" item1=... item2=... item3=...
 *         comment="..."
 *       one set of names the tour fills in (T1-Q6 A). Every key, once. At
 *       most one set may leave top empty: the tour asks for that name
 *       ("My own"). The first set's names are what the help page shows.
 *
 *   @tour step tour=full page=projects on=new-project do=click
 *         [fill=<mark>:<name>;<mark>:<name>] [row=item1] [skip=20]
 *       one stop, placed under its "### N. Title" heading; the step's text
 *       is what follows the line, up to the next heading.
 *         tour   full (whoever may start projects) or short (T1-Q14 A)
 *         page   the route the step happens on, or any
 *         on     the data-tour mark of what is circled (not with ask, finish)
 *         do     ask (the first question), click (the person clicks it),
 *                next (the tour's Next button), finish (Keep it / Move it
 *                to the bin, or the short tour's end)
 *         fill   marks to fill, each with a set's name or +<days> (a day
 *                that many days from today, 0 to 366)
 *         row    which list line the mark is on: item1, item2, item3 (by
 *                the set's names) or first
 *         skip   the step Skip goes to: a later one in the same tour
 *
 * In the text, {eg:top} and the like stand for the set's names: the help
 * page shows the first set's, the tour the chosen set's. tour() reads and
 * checks it all; tourFaults() is what the help check reports.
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

	/** A tour line (T1 Part 1): "@tour example ..." or "@tour step ...", the whole line. */
	public const TOUR_LINE = '~\A@tour(?:[ \t]+(\S+)(.*))?\z~';

	/** A set's name in a step's text: {eg:top}. */
	public const EG = '~\{eg:([a-z0-9]+)\}~';

	/** A data-tour mark's name, as templates write it. */
	public const TOUR_MARK = '/\A[a-z][a-z0-9-]{0,39}\z/';

	/** An example set's keys, in the order the tour shows them; id and label are not names. */
	public const TOUR_EXAMPLE_KEYS = ['id', 'label', 'top', 'inside', 'level', 'levels', 'item1', 'item2', 'item3', 'comment'];

	/** The keys a step may have. */
	private const TOUR_STEP_KEYS = ['tour', 'page', 'on', 'do', 'fill', 'row', 'skip'];

	/** Example sets at most; steps in one tour at most. */
	public const TOUR_EXAMPLES = 6;
	public const TOUR_STEPS    = 40;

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

		return ['title' => trim($m[1]), 'body' => trim(self::withoutTour(implode("\n", $lines))), 'faults' => []];
		}

	/**
	 * A topic's text as the help page draws it and the checks read it (T1
	 * Part 1): each tour line made empty (so line numbers stay the file's),
	 * each {eg:...} the first example set's name. Text with no tour lines
	 * comes back as it was.
	 */
	public static function withoutTour(string $text): string
		{
		if (!str_contains($text, '@tour') && !str_contains($text, '{eg:'))
			{
			return $text;
			}

		$first = self::tour($text)['examples'][0] ?? [];
		$lines = explode("\n", $text);

		foreach ($lines as $i => $line)
			{
			if (preg_match(self::TOUR_LINE, rtrim($line)) === 1)
				{
				$lines[$i] = '';
				}
			}

		return (string) preg_replace_callback(self::EG, static fn (array $m): string => (string) ($first[$m[1]] ?? $m[0]), implode("\n", $lines));
		}

	/**
	 * The tour a topic's text holds (T1 Part 1; see the header): its example
	 * sets, its steps by tour, and every fault, each as "line N: ...". $routes:
	 * the GET route names a step's page may be, or null not to check them.
	 *
	 * @param list<string>|null $routes
	 * @return array{examples: list<array<string,string>>,
	 *               steps: array{full: list<array{n:int, title:string, text:string, page:string, on:?string, do:string,
	 *                      fill: list<array{0:string, 1:string}>, row:?string, skip:?int, line:int}>, short: list<array>},
	 *               faults: list<string>}
	 */
	public static function tour(string $text, ?array $routes = null): array
		{
		$lines    = explode("\n", self::lines($text));
		$examples = [];
		$steps    = ['full' => [], 'short' => []];
		$faults   = [];
		$heading  = null;   // the last "### N. Title" not yet given a step: [n, title, line]
		$refused  = false;  // a step line was refused: its number is missing, so numbering is not judged
		$open     = null;   // [tour, index] of the step whose text is being read

		foreach ($lines as $i => $raw)
			{
			$line = rtrim($raw);
			$at   = 'line ' . ($i + 1) . ': ';

			if (preg_match('~\A#{1,6} ~', $line) === 1)
				{
				$open    = null;
				$heading = preg_match('~\A### (\d{1,3})\. (\S.*)\z~', $line, $h) === 1 ? [(int) $h[1], trim($h[2]), $i + 1] : null;
				continue;
				}

			if (preg_match(self::TOUR_LINE, $line, $m) !== 1)
				{
				if ($open !== null)
					{
					$steps[$open[0]][$open[1]]['text'] .= $raw . "\n";
					}
				elseif (trim($line) !== '')
					{
					$heading = null;
					}

				continue;
				}

			$open  = null;
			$kind  = $m[1] ?? '';
			$attrs = self::tourAttrs($m[2] ?? '');

			if ($attrs === null)
				{
				$faults[] = $at . 'a tour line is "@tour example" or "@tour step", then key=value pairs, a value with spaces in double quotes.';
				continue;
				}

			if ($kind === 'example')
				{
				$keys = array_keys($attrs);
				$want = self::TOUR_EXAMPLE_KEYS;
				sort($keys);
				sort($want);

				if ($keys !== $want)
					{
					$faults[] = $at . 'an example set has exactly ' . implode(', ', self::TOUR_EXAMPLE_KEYS) . '.';
					continue;
					}

				if (preg_match('/\A[a-z][a-z0-9]{0,19}\z/', $attrs['id']) !== 1)
					{
					$faults[] = $at . 'an example set\'s id is 1 to 20 lowercase letters and digits, a letter first.';
					}

				foreach ($examples as $e)
					{
					if ($e['id'] === $attrs['id'])
						{
						$faults[] = $at . 'the example set "' . self::shown($attrs['id']) . '" is there twice.';
						}
					}

				foreach (self::TOUR_EXAMPLE_KEYS as $k)
					{
					$v   = $attrs[$k];
					$max = in_array($k, ['level', 'levels', 'label'], true) ? 50 : 150;

					if (($v === '' && $k !== 'top') || mb_strlen($v, 'UTF-8') > $max)
						{
						$faults[] = $at . 'the example set\'s ' . $k . ' is 1 to ' . $max . ' characters' . ($k === 'top' ? ', or empty to ask' : '') . '.';
						}

					if (!in_array($k, ['id'], true) && HelpLibrary::wordFaults($v) !== [])
						{
						$faults[] = $at . 'the example set\'s ' . $k . ' "' . self::shown($v) . '" holds a word the site may rename: choose another.';
						}
					}

				$examples[] = $attrs;
				continue;
				}

			if ($kind !== 'step')
				{
				$faults[] = $at . 'a tour line is "@tour example" or "@tour step".';
				continue;
				}

			$step = self::tourStep($attrs, $routes, $at, $faults);

			if ($heading === null)
				{
				$faults[] = $at . 'a step goes right under its "### N. Title" heading.';
				continue;
				}

			if ($step === null)
				{
				$refused = true;
				$heading = null;
				continue;
				}

			$step['n']     = $heading[0];
			$step['title'] = $heading[1];
			$step['text']  = '';
			$step['line']  = $i + 1;
			$tour          = $step['tour'];
			unset($step['tour']);
			$steps[$tour][] = $step;
			$open           = [$tour, count($steps[$tour]) - 1];
			$heading        = null;
			}

		// ----------------------------------------------------- the whole tour
		$empty = array_filter($examples, static fn (array $e): bool => $e['top'] === '');

		if (count($examples) > self::TOUR_EXAMPLES)
			{
			$faults[] = 'at most ' . self::TOUR_EXAMPLES . ' example sets.';
			}

		if (count($empty) > 1)
			{
			$faults[] = 'only one example set may leave top empty (the one that asks).';
			}

		if ($examples !== [] && $examples[0]['top'] === '')
			{
			$faults[] = 'the first example set names its top: the help page shows its names.';
			}

		$names = array_values(array_diff(self::TOUR_EXAMPLE_KEYS, ['id', 'label']));

		foreach ($steps as $tour => $list)
			{
			if ($list === [])
				{
				continue;
				}

			if (count($list) > self::TOUR_STEPS)
				{
				$faults[] = 'the ' . $tour . ' tour has ' . count($list) . ' steps; at most ' . self::TOUR_STEPS . '.';
				}

			foreach ($list as $k => $st)
				{
				$at = 'line ' . $st['line'] . ': ';

				if (!$refused && $st['n'] !== $k + 1)
					{
					$faults[] = $at . 'the ' . $tour . ' tour\'s step ' . ($k + 1) . ' is headed ' . $st['n'] . ': number them 1, 2, 3 in order.';
					}

				if (trim($st['text']) === '')
					{
					$faults[] = $at . 'the step says nothing: write what to do under its line.';
					}

				if ($st['do'] === 'ask' && ($tour !== 'full' || $k !== 0))
					{
					$faults[] = $at . 'do=ask is the full tour\'s first step only.';
					}

				if ($st['do'] === 'finish' && $k !== count($list) - 1)
					{
					$faults[] = $at . 'do=finish is a tour\'s last step only.';
					}

				if ($st['skip'] !== null && ($st['skip'] <= $st['n'] || $st['skip'] > count($list)))
					{
					$faults[] = $at . 'skip=' . $st['skip'] . ' is not a later step of the ' . $tour . ' tour.';
					}

				foreach ($st['fill'] as [$mark, $what])
					{
					if (!str_starts_with($what, '+') && !in_array($what, $names, true))
						{
						$faults[] = $at . 'fill names "' . self::shown($what) . '": a set\'s name (' . implode(', ', $names) . ') or +<days>.';
						}
					}

				if ($st['row'] !== null && $st['row'] !== 'first' && !in_array($st['row'], ['item1', 'item2', 'item3'], true))
					{
					$faults[] = $at . 'row is item1, item2, item3 or first.';
					}

				if (preg_match_all(self::EG, $st['text'], $eg) > 0)
					{
					foreach ($eg[1] as $key)
						{
						if (!in_array($key, $names, true))
							{
							$faults[] = $at . '{eg:' . self::shown($key) . '} is not a set\'s name (' . implode(', ', $names) . ').';
							}
						}
					}

				$steps[$tour][$k]['text'] = trim($st['text']);
				}

			if (end($list)['do'] !== 'finish')
				{
				$faults[] = 'the ' . $tour . ' tour ends with a do=finish step.';
				}
			}

		if ($steps['full'] !== [] && $examples === [])
			{
			$faults[] = 'the full tour needs at least one example set.';
			}

		if ($steps['full'] !== [] && $steps['full'][0]['do'] !== 'ask')
			{
			$faults[] = 'the full tour begins with do=ask, the one question (T1-Q6 A).';
			}

		if ($examples === [] && preg_match(self::EG, implode("\n", $lines)) === 1)
			{
			$faults[] = '{eg:...} needs an "@tour example" line.';
			}

		return ['examples' => $examples, 'steps' => $steps, 'faults' => $faults];
		}

	/** The faults of a topic's tour lines, for the help check; [] for a topic with none. @param list<string>|null $routes @return list<string> */
	public static function tourFaults(string $text, ?array $routes = null): array
		{
		return !str_contains($text, '@tour') && !str_contains($text, '{eg:') ? [] : self::tour($text, $routes)['faults'];
		}

	/**
	 * A step line's keys checked, or null. Faults go to $faults.
	 *
	 * @param array<string,string> $a
	 * @param list<string>|null $routes
	 * @param list<string> $faults
	 * @return array{tour:string, page:string, on:?string, do:string, fill:list<array{0:string,1:string}>, row:?string, skip:?int}|null
	 */
	private static function tourStep(array $a, ?array $routes, string $at, array &$faults): ?array
		{
		$bad = array_diff(array_keys($a), self::TOUR_STEP_KEYS);

		if ($bad !== [])
			{
			$faults[] = $at . 'a step takes ' . implode(', ', self::TOUR_STEP_KEYS) . '; not ' . implode(', ', array_map(self::shown(...), $bad)) . '.';
			return null;
			}

		$n = count($faults);

		foreach (['tour', 'page', 'do'] as $k)
			{
			if (!isset($a[$k]))
				{
				$faults[] = $at . 'a step needs ' . $k . '=.';
				}
			}

		if (count($faults) > $n)
			{
			return null;
			}

		if (!in_array($a['tour'], ['full', 'short'], true))
			{
			$faults[] = $at . 'tour is full or short.';
			}

		if (!in_array($a['do'], ['ask', 'click', 'next', 'finish'], true))
			{
			$faults[] = $at . 'do is ask, click, next or finish.';
			return null;
			}

		if ($a['page'] !== 'any' && $routes !== null && !in_array($a['page'], $routes, true))
			{
			$faults[] = $at . 'page=' . self::shown($a['page']) . ' is no page of the site (a GET route\'s name, or any).';
			}

		$needsMark = in_array($a['do'], ['click', 'next'], true);

		if ($needsMark && (!isset($a['on']) || preg_match(self::TOUR_MARK, $a['on']) !== 1))
			{
			$faults[] = $at . 'do=' . $a['do'] . ' needs on=, the data-tour mark of what is circled.';
			}

		if (!$needsMark && isset($a['on']))
			{
			$faults[] = $at . 'do=' . self::shown($a['do']) . ' circles nothing: no on=.';
			}

		$fill = [];

		foreach (isset($a['fill']) ? explode(';', $a['fill']) : [] as $pair)
			{
			if (preg_match('/\A([a-z][a-z0-9-]{0,39}):([a-z0-9]{1,20}|\+[0-9]{1,3})\z/', $pair, $f) !== 1 || (str_starts_with($f[2], '+') && (int) substr($f[2], 1) > 366))
				{
				$faults[] = $at . 'fill is mark:name pairs split by ";" (project-name:top, item-due:+7).';
				continue;
				}

			$fill[] = [$f[1], $f[2]];
			}

		$skip = null;

		if (isset($a['skip']))
			{
			if (preg_match('/\A[1-9][0-9]{0,2}\z/', $a['skip']) !== 1)
				{
				$faults[] = $at . 'skip is a step\'s number.';
				}
			else
				{
				$skip = (int) $a['skip'];
				}
			}

		if (count($faults) > $n)
			{
			return null;
			}

		return ['tour' => $a['tour'], 'page' => $a['page'], 'on' => $a['on'] ?? null, 'do' => $a['do'], 'fill' => $fill,
			'row' => $a['row'] ?? null, 'skip' => $skip];
		}

	/**
	 * A tour line's key=value pairs: a value is plain (no spaces or quotes)
	 * or in double quotes (no double quote inside). Null when it does not
	 * read that way, or a key is there twice.
	 *
	 * @return array<string,string>|null
	 */
	public static function tourAttrs(string $rest): ?array
		{
		$out  = [];
		$rest = trim($rest);

		while ($rest !== '')
			{
			if (preg_match('/\A([a-z][a-z0-9]{0,19})=(?:"([^"\n]*)"|([^\s"]+))(?:\s+|\z)/', $rest, $m) !== 1)
				{
				return null;
				}

			if (isset($out[$m[1]]))
				{
				return null;
				}

			$out[$m[1]] = isset($m[3]) && $m[3] !== '' ? $m[3] : $m[2];
			$rest       = (string) substr($rest, strlen($m[0]));
			}

		return $out;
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
