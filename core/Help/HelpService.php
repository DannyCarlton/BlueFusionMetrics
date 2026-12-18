<?php
declare(strict_types=1);

namespace Bfm\Core\Help;

use Bfm\Core\Http\CurrentRoute;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Text\Markdown;
use Bfm\Core\Words\Words;

/**
 * The user guide for the person reading it (U1 Part 1; U1-QUESTIONS-
 * PROPOSED.md, Answers). Reads core's help folder and the help of each module
 * drawn for this account (HelpLibrary checks them); answers which groups are
 * the reader's own (U1-Q8 A), a topic's page with the reader's words filled
 * (U1-Q5 A) and its help: and site: links written (U1-Q6 A), a search over
 * the topics (U1-Q9 A), and the Help link for the page being drawn (U1-Q7 A).
 *
 * Who may read what: a visitor, the public topics only (logging in and the
 * like); anyone logged in, every topic of core and of the modules on for the
 * account. A module that is off has no help here. Nothing is written.
 *
 * A faulty help file or index is never shown as a fault to a reader: the
 * topic is left out (an index that cannot be read, its book) and the help
 * check (template-check, a module's upload) is where it is said.
 */
final class HelpService
	{
	/** A search at most. */
	public const QUERY_MAX = 100;

	/** The topic that holds the tour's script (T1 Part 1): core's, never a module's. */
	public const TOUR_TOPIC = 'tutorial';

	/**
	 * The marks of the full tour's invite steps (T1-Q9 A; help/tutorial.md's steps 16 to 19). Someone who may start
	 * {projects} but not manage people (a Member) has no People page to reach, so the tour leaves these steps out
	 * for them (T1 Part 4): withoutSteps().
	 */
	public const INVITE_MARKS = ['top-access', 'access-people', 'add-person', 'person-add'];

	/**
	 * The tour's switch (T1, Danny 12-15: "use the switch"). On since T1
	 * Part 5 (Danny 12-18: straight to 1.1.0). Off, the tour's files are
	 * there with nothing shown: no box on the Projects page, no tour.js, no
	 * Start the tour, /tour/steps a 404. The self-tests turn it off and on
	 * for their own checks and put it back after.
	 */
	public static bool $tourOn = true;

	/** @var array<string, array{name:string, index:array<string,mixed>, dir:string}>|null '' => core; module id => its book */
	private ?array $books = null;

	/** @var array<string, array{title:?string, body:string, faults:list<string>}> path => read topic */
	private array $read = [];

	/**
	 * @param \Closure(): ?int $reader who is logged in (null: a visitor)
	 */
	public function __construct(
		private readonly string $basePath,
		private readonly string $base,
		private readonly \Closure $reader,
		private readonly Permissions $permissions,
		private readonly ModuleRegistry $modules,
		private readonly CurrentRoute $route,
	)
		{
		}

	// ------------------------------------------------------------- the books

	/**
	 * Core's book and each drawn module's that has help, core first.
	 *
	 * @return array<string, array{name:string, index:array<string,mixed>, dir:string}>
	 */
	public function books(): array
		{
		if ($this->books !== null)
			{
			return $this->books;
			}

		$books = [];
		$dir   = $this->basePath . '/help';
		$text  = @file_get_contents($dir . '/topics.json');
		$core  = is_string($text) ? HelpLibrary::readIndex(json_decode($text), null)['index'] : null;

		if ($core !== null)
			{
			$books[''] = ['name' => 'BlueFusionMetrics', 'index' => $core, 'dir' => $dir];
			}

		if ($this->reader() !== null)
			{
			$manifests = $this->modules->drawnManifests();

			foreach ($this->modules->drawn() as $m)
				{
				$help = $manifests[$m['id']]['help'] ?? null;

				if (is_array($help))
					{
					$books[(string) $m['id']] = ['name' => (string) ($manifests[$m['id']]['name'] ?? $m['id']), 'index' => $help,
						'dir' => rtrim((string) $m['dir'], '/\\') . '/help'];
					}
				}
			}

		return $this->books = $books;
		}

	/**
	 * Every group, the reader's own first (U1-Q8 A), each with its topics
	 * (name, title, address). A visitor gets one group, the public topics.
	 *
	 * @return array{mine: list<array<string,mixed>>, others: list<array<string,mixed>>}
	 */
	public function groups(?int $projectId = null): array
		{
		$mine   = [];
		$others = [];

		if ($this->reader() === null)
			{
			$core = $this->books()[''] ?? null;
			$list = [];

			foreach ($core === null ? [] : $core['index']['public'] as $t)
				{
				$title = $this->title('', $t);

				if ($title !== null)
					{
					$list[] = ['name' => $t, 'title' => $title, 'href' => $this->href('', $t, null)];
					}
				}

			return ['mine' => $list === [] ? [] : [['book' => '', 'name' => 'public', 'title' => 'Logging in', 'for' => 'Everyone',
				'topics' => $list]], 'others' => []];
			}

		foreach ($this->books() as $book => $b)
			{
			foreach ($b['index']['groups'] as $g)
				{
				$topics = [];

				foreach ($g['topics'] as $t)
					{
					$title = $this->title((string) $book, $t, $projectId);

					if ($title !== null)
						{
						$topics[] = ['name' => $t, 'title' => $title, 'href' => $this->href((string) $book, $t, $projectId)];
						}
					}

				if ($topics === [])
					{
					continue;
					}

				$entry = ['book' => (string) $book, 'name' => $g['name'], 'title' => HelpLibrary::fill($g['title'], $this->wordFn($projectId)),
					'for' => HelpLibrary::fill($g['for'], $this->wordFn($projectId)), 'topics' => $topics];

				if ($this->holds($g['needs']))
					{
					$mine[] = $entry;
					}
				else
					{
					$others[] = $entry;
					}
				}
			}

		return ['mine' => $mine, 'others' => $others];
		}

	/**
	 * One topic's page: its title, its body drawn, its group, or null when
	 * there is no such topic for this reader (the page answers 404; a
	 * visitor asking for one that is not public is sent to log in by the page).
	 *
	 * @return array{title:string, html:string, group:array{title:string, href:string}, book:string, next:?array{title:string, href:string}, tour:bool}|null
	 */
	public function topic(string $book, string $name, ?int $projectId = null): ?array
		{
		if (!$this->mayRead($book, $name))
			{
			return null;
			}

		$t = $this->file($book, $name);

		if ($t['title'] === null)
			{
			return null;
			}

		$project = $this->project($projectId);
		$body    = HelpLibrary::fill($t['body'], $this->wordFn($project));
		$link    = fn (string $form, string $to): ?string => $this->link($form, $to, $project);
		$html    = $book === '' && $name === self::TOUR_TOPIC ? self::foldedSteps($body, $link) : Markdown::toHelpHtml($body, $link);
		$group   = null;
		$next    = null;

		foreach ($this->books()[$book]['index']['groups'] ?? [] as $g)
			{
			$at = array_search($name, $g['topics'], true);

			if ($at !== false)
				{
				$group = ['title' => HelpLibrary::fill($g['title'], $this->wordFn($project)), 'href' => $this->href($book, $g['topics'][0], $project)];
				$after = $g['topics'][$at + 1] ?? null;
				$title = $after === null ? null : $this->title($book, $after, $project);

				if ($after !== null && $title !== null && $this->mayRead($book, $after))
					{
					$next = ['title' => $title, 'href' => $this->href($book, $after, $project)];
					}

				break;
				}
			}

		return ['title' => HelpLibrary::fill($t['title'], $this->wordFn($project)), 'html' => $html,
			'group' => $group ?? ['title' => 'Help', 'href' => $this->base . '/help'], 'book' => $book, 'next' => $next,
			'tour' => $book === '' && $name === self::TOUR_TOPIC && $this->tour() !== null];
		}

	/**
	 * The tour's topic drawn with its steps folded away (T1, Danny 12-12: the
	 * written steps were a wall of words): the text before the first "##"
	 * heading as it is; under each "##" heading, the text before its first
	 * "###" step as it is, then the steps inside a closed <details> whose
	 * summary is "Read every step". Every piece is drawn by
	 * Markdown::toHelpHtml; only the <details> and <summary> tags are added.
	 *
	 * @param \Closure(string, string): ?string $link
	 */
	private static function foldedSteps(string $body, \Closure $link): string
		{
		$out  = [];
		$part = preg_split('~^(?=## )~m', $body) ?: [$body];

		foreach ($part as $i => $chunk)
			{
			$at = strpos($chunk, "\n### ");

			if ($i === 0 || $at === false)
				{
				$out[] = Markdown::toHelpHtml($chunk, $link);
				continue;
				}

			$out[] = Markdown::toHelpHtml(substr($chunk, 0, $at), $link);
			$out[] = '<details class="help-steps"><summary>Read every step</summary>';
			$out[] = Markdown::toHelpHtml(substr($chunk, $at + 1), $link);
			$out[] = '</details>';
			}

		return implode("\n", $out);
		}

	/**
	 * Whether the tour can run here (T1, Danny 12-12: no box until it can):
	 * its switch is on ($tourOn, Danny 12-15) and its script,
	 * public/themes/default/js/tour.js (T1 Part 3), is there. Until then the
	 * Projects page offers nothing, so nobody lands on the written steps
	 * expecting a tour.
	 */
	public function tourReady(): bool
		{
		return self::$tourOn && is_file(rtrim($this->basePath, '/\\') . '/public/themes/default/js/tour.js');
		}

	/**
	 * The tour, for the tour's script (T1 Part 1): the example sets and each
	 * tour's steps, every title and text with the reader's words filled and
	 * the text drawn as the help page draws it. {eg:...} is left in, for the
	 * script to fill with the chosen set's names (it is plain text, so it is
	 * escaped like the rest). Null for a visitor, or when the topic is not
	 * there or its tour lines do not read (the help check says why).
	 *
	 * @return array{examples: list<array<string,string>>, full: list<array<string,mixed>>, short: list<array<string,mixed>>}|null
	 */
	public function tour(): ?array
		{
		if ($this->reader() === null || !$this->mayRead('', self::TOUR_TOPIC))
			{
			return null;
			}

		$dir  = $this->books()['']['dir'] ?? null;
		$text = $dir === null ? false : @file_get_contents($dir . '/' . self::TOUR_TOPIC . '.md');

		if ($text === false)
			{
			return null;
			}

		$read = HelpLibrary::tour($text);

		if ($read['faults'] !== [] || $read['steps']['full'] === [])
			{
			return null;
			}

		$word = $this->wordFn(null);
		$out  = ['examples' => $read['examples'], 'full' => [], 'short' => []];

		foreach ($read['steps'] as $tour => $list)
			{
			foreach ($list as $st)
				{
				$out[$tour][] = [
					'n'     => $st['n'],
					'title' => HelpLibrary::fill($st['title'], $word),
					'html'  => Markdown::toHelpHtml(HelpLibrary::fill($st['text'], $word), fn (string $form, string $to): ?string => $this->link($form, $to, null)),
					'page'  => $st['page'],
					'on'    => $st['on'],
					'do'    => $st['do'],
					'fill'  => array_map(static fn (array $f): array => ['mark' => $f[0], 'value' => $f[1]], $st['fill']),
					'row'   => $st['row'],
					'skip'  => $st['skip'],
					];
				}
			}

		return $out;
		}

	/**
	 * One tour's steps (as tour() gives them) without those that circle one of $marks (T1 Part 4): the rest are
	 * numbered again from 1, and each skip= is moved to its target's new number, or, when the target itself was
	 * left out, to the first kept step after it (none: the skip goes). tour.js counts "Step n of all" and jumps
	 * to skip - 1, so both must follow the list it is given.
	 *
	 * @param list<array<string,mixed>> $steps
	 * @param list<string>              $marks
	 * @return list<array<string,mixed>>
	 */
	public static function withoutSteps(array $steps, array $marks): array
		{
		$newN = [];
		$kept = [];

		foreach ($steps as $st)
			{
			if ($st['on'] !== null && in_array($st['on'], $marks, true))
				{
				continue;
				}

			$newN[(int) $st['n']] = count($kept) + 1;
			$kept[]               = $st;
			}

		$oldNs = array_keys($newN);

		foreach ($kept as $k => $st)
			{
			$kept[$k]['n'] = $k + 1;

			if ($st['skip'] === null)
				{
				continue;
				}

			$to = null;

			foreach ($oldNs as $old)
				{
				if ($old >= (int) $st['skip'])
					{
					$to = $newN[$old];
					break;
					}
				}

			$kept[$k]['skip'] = $to !== null && $to > $k + 1 ? $to : null;
			}

		return $kept;
		}

	/** Whether a visitor would be sent to log in for this topic (it exists, but is not public). */
	public function needsLogin(string $book, string $name): bool
		{
		return $this->reader() === null && $book === '' && $this->inBook('', $name) && !$this->mayRead('', $name);
		}

	/**
	 * The topics whose title or text holds every word of $query (U1-Q9 A),
	 * title matches first: [title, href, group].
	 *
	 * @return list<array{title:string, href:string, group:string}>
	 */
	public function search(string $query, ?int $projectId = null): array
		{
		$query = mb_substr(trim($query), 0, self::QUERY_MAX, 'UTF-8');
		$terms = array_values(array_filter(preg_split('/\s+/u', mb_strtolower($query, 'UTF-8')) ?: [], static fn (string $w): bool => $w !== ''));

		if ($terms === [])
			{
			return [];
			}

		$project = $this->project($projectId);
		$hits    = [];
		$all     = $this->groups($project);

		foreach (array_merge($all['mine'], $all['others']) as $g)
			{
			foreach ($g['topics'] as $t)
				{
				$file  = $this->file($g['book'], $t['name']);
				$title = mb_strtolower($t['title'], 'UTF-8');
				$text  = mb_strtolower($title . ' ' . Markdown::toSearchText(HelpLibrary::fill($file['body'], $this->wordFn($project))), 'UTF-8');
				$all1  = true;
				$inT   = true;

				foreach ($terms as $w)
					{
					$all1 = $all1 && str_contains($text, $w);
					$inT  = $inT && str_contains($title, $w);
					}

				if ($all1)
					{
					$hits[] = ['title' => $t['title'], 'href' => $t['href'], 'group' => $g['title'], 'rank' => $inT ? 0 : 1];
					}
				}
			}

		usort($hits, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

		return array_map(static fn (array $h): array => ['title' => $h['title'], 'href' => $h['href'], 'group' => $h['group']], $hits);
		}

	/**
	 * The Help link for the page being drawn (U1-Q7 A): its topic, from the
	 * route that matched (core's topics.json `routes`; a module page's path
	 * in its module.json `help` `pages`), carrying the page's project; the
	 * help home when the page has no topic of its own. Where a page names
	 * several topics (U1 Part 8a: the gradebook for its teacher and its
	 * pupil), the first whose group is the reader's own, in the page's
	 * project when it has one; else the first.
	 */
	public function linkFor(): string
		{
		$name    = $this->route->name();
		$params  = $this->route->params();
		$project = isset($params['id']) && ctype_digit((string) $params['id']) ? (int) $params['id'] : null;
		$project = $project !== null && $this->reader() !== null && $this->permissions->can('project.view', $project) ? $project : null;

		if ($name !== null && str_starts_with($name, 'module.') && isset($params['module']))
			{
			$book = (string) $params['module'];
			$path = (string) preg_replace('~(?<=^|/)[0-9]+(?=/|$)~', '#', (string) ($params['path'] ?? ''));
			$idx  = $this->books()[$book]['index'] ?? null;

			// U1 decisions item 7: core's Import questions page opens the topic the module names for it.
			if ($idx !== null && $name === 'module.row.import' && is_string($idx['import'] ?? null) && $this->mayRead($book, $idx['import']))
				{
				return $this->href($book, $idx['import'], $project);
				}

			if ($idx !== null)
				{
				$topic = isset($idx['pages'][$path]) ? $this->pick($book, $idx['pages'][$path], $project)
					: ($idx['groups'][0]['topics'][0] ?? null);

				if ($topic !== null && $this->mayRead($book, $topic))
					{
					return $this->href($book, $topic, $project);
					}
				}
			}

		$mapped = $name === null ? null : ($this->books()['']['index']['routes'][$name] ?? null);
		$topic  = $mapped === null ? null : $this->pick('', $mapped, $project);

		if ($topic !== null && $this->mayRead('', $topic))
			{
			return $this->href('', $topic, $project);
			}

		return $this->base . '/help' . ($project !== null ? '?p=' . $project : '');
		}

	// ------------------------------------------------------------- inside

	private function reader(): ?int
		{
		return ($this->reader)();
		}

	/**
	 * Of a page's topics, the first whose group is the reader's own (in
	 * $project, when the page has one), else the first.
	 *
	 * @param string|list<string> $topics
	 */
	private function pick(string $book, string|array $topics, ?int $project): string
		{
		$list = HelpLibrary::topicList($topics);

		if (count($list) > 1 && $this->reader() !== null)
			{
			foreach ($list as $t)
				{
				foreach ($this->books()[$book]['index']['groups'] ?? [] as $g)
					{
					if (in_array($t, $g['topics'], true) && $this->holds($g['needs'], $project))
						{
						return $t;
						}
					}
				}
			}

		return $list[0];
		}

	/**
	 * Whether the reader holds any one of a group's needs; [] everyone. A
	 * project need is looked for in $project when given, else in any
	 * project the reader sees.
	 */
	private function holds(array $needs, ?int $project = null): bool
		{
		if ($needs === [])
			{
			return true;
			}

		foreach ($needs as $need)
			{
			if (preg_match(HelpLibrary::NEED, $need, $m) !== 1)
				{
				continue;
				}

			if ($m[1] === 'site' && $this->permissions->can($m[2]))
				{
				return true;
				}

			if ($m[1] === 'project')
				{
				foreach ($project !== null ? [$project] : $this->permissions->visibleProjectIds() as $p)
					{
					if ($this->permissions->can($m[2], (int) $p))
						{
						return true;
						}
					}
				}
			}

		return false;
		}

	private function inBook(string $book, string $name): bool
		{
		foreach ($this->books()[$book]['index']['groups'] ?? [] as $g)
			{
			if (in_array($name, $g['topics'], true))
				{
				return true;
				}
			}

		return false;
		}

	private function mayRead(string $book, string $name): bool
		{
		if (preg_match(HelpLibrary::NAME, $name) !== 1 || !$this->inBook($book, $name))
			{
			return false;
			}

		return $this->reader() !== null || ($book === '' && in_array($name, $this->books()['']['index']['public'] ?? [], true));
		}

	/** @return array{title:?string, body:string, faults:list<string>} */
	private function file(string $book, string $name): array
		{
		$dir  = $this->books()[$book]['dir'] ?? null;
		$path = $dir === null ? '' : $dir . '/' . $name . '.md';

		if (isset($this->read[$path]))
			{
			return $this->read[$path];
			}

		$text = $path === '' || !is_file($path) ? false : @file_get_contents($path);

		return $this->read[$path] = $text === false
			? ['title' => null, 'body' => '', 'faults' => ['missing']]
			: HelpLibrary::readTopic($text, $name . '.md');
		}

	private function title(string $book, string $name, ?int $projectId = null): ?string
		{
		$t = $this->file($book, $name)['title'];

		return $t === null ? null : HelpLibrary::fill($t, $this->wordFn($projectId));
		}

	private function href(string $book, string $name, ?int $projectId): string
		{
		return $this->base . '/help/' . ($book === '' ? '' : $book . '/') . $name . ($projectId !== null ? '?p=' . $projectId : '');
		}

	/** The project to word a page for: one the reader may see, else none. */
	private function project(?int $projectId): ?int
		{
		return $projectId !== null && $this->reader() !== null && $this->permissions->can('project.view', $projectId) ? $projectId : null;
		}

	/** @return \Closure(string, bool, bool): string */
	private function wordFn(?int $projectId): \Closure
		{
		return static function (string $key, bool $plural, bool $mid) use ($projectId): string
			{
			$words = Words::active();

			return $words === null
				? Words::coreWord($key, $plural, $mid)
				: $words->word($key, $plural, $mid, $projectId ?? Words::ACCOUNT);
			};
		}

	/** A help: or site: link's address, or null (shown as text). */
	private function link(string $form, string $to, ?int $projectId): ?string
		{
		if ($form === 'site')
			{
			$path = HelpLibrary::sitePath($to);

			return $path === null ? null : $this->base . $path;
			}

		$parts = explode('/', $to, 2);
		[$book, $name] = count($parts) === 2 ? [$parts[0], $parts[1]] : ['', $parts[0]];

		return isset($this->books()[$book]) && $this->mayRead($book, $name) ? $this->href($book, $name, $projectId) : null;
		}
	}
