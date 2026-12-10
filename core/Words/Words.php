<?php
declare(strict_types=1);

namespace Bfm\Core\Words;

use Bfm\Core\Db\TenantContext;

/**
 * The words the site prints for its own things (M1 Part 14 step 24b;
 * M1-P14-QUESTIONS-PROPOSED.md, Answers: P14-Q1, Q2, Q4, Q7, Q12 A).
 *
 * Machinery: never on Deps. bfm_label() asks it (through active(), since a
 * template helper is a plain function); WordsService (the Words tab) reads
 * and writes through it; ModulePoints asks record() for a sheet's $words.
 *
 * ---------------------------------------------------------------------------
 * THE SEVEN WORDS (P14-Q1 A)
 * ---------------------------------------------------------------------------
 * project, item, member, discussion, file, folder, comment, each a singular
 * and a plural. "Item" is an item at any level; a project's level names
 * ("Milestone") are not words here: they are per project and used where an
 * item's level is known.
 *
 * ---------------------------------------------------------------------------
 * HOW A WORD IS WRITTEN (P14-Q2 A)
 * ---------------------------------------------------------------------------
 * Stored as a heading writes it ("Course", "Task list"); the plural is always
 * stored, never made by adding "s". The mid-sentence form (mid()) lowers the
 * first letter only, and only when the second is already a lower-case
 * letter: "Task list" gives "task list"; "UK office", "PDF" and "X" stay.
 *
 * ---------------------------------------------------------------------------
 * WHICH WORD APPLIES (P14-Q4 A)
 * ---------------------------------------------------------------------------
 * For a project of a kind that is on for this account (ModuleKinds::on()):
 *
 *   1. the account's word for that kind        account_words, kind = the kind
 *   2. the module's word for that kind         "project": the kind's label and
 *                                              plural (P13-Q1 A); the rest:
 *                                              the kind's `words` (P14-Q5 A,
 *                                              ModuleKinds' entries, step 24c)
 *   3. the account's own word                  account_words, kind = ''
 *   4. core's                                  CORE below
 *
 * A plain project, a project whose module is off, and no project at all
 * start at 3. A word asked for without a project uses the page's project
 * when the page is about one (setPage(), called by ProjectService::head()),
 * so a template that forgets to pass one still gets its own project's word.
 * A line about some other project (a feed line, a notification, a search
 * result, a row of the Projects page) passes that project.
 *
 * ---------------------------------------------------------------------------
 * ONCE A REQUEST (P14-Q7 A)
 * ---------------------------------------------------------------------------
 * The whole account's rows, every kind at once, on the first word asked for,
 * kept by account id: BFM Cron moves between accounts in one process, and a
 * word asked for after the move reads the new account's. A project's kind,
 * when only its id is given, is one query per id not yet seen (prime() reads
 * many at once). A request belongs to one account (TenantContext), so the
 * page's project is kept by account too and never leaks into the next.
 *
 * Words are never stored in the log, notifications or the search index
 * (Part 14's regardless list, 2): those keep keys and ids, and are worded
 * when read.
 */
final class Words
	{
	/** P14-Q1 A's seven, in the Words tab's order. */
	public const KEYS = ['project', 'item', 'member', 'discussion', 'file', 'folder', 'comment'];

	/** Core's words: key => [singular, plural], as a heading writes them. */
	public const CORE = [
		'project'    => ['Project', 'Projects'],
		'item'       => ['Item', 'Items'],
		'member'     => ['Member', 'Members'],
		'discussion' => ['Discussion', 'Discussions'],
		'file'       => ['File', 'Files'],
		'folder'     => ['Folder', 'Folders'],
		'comment'    => ['Comment', 'Comments'],
	];

	/** The longest word, in characters (P14-Q7 A; account_words.singular and plural are VARCHAR(50)). */
	public const MAX = 50;

	/** A word placeholder in a sentence pattern (fill(); template-check's rule 10 reads past it). */
	public const PLACEHOLDER = '~\{(project|item|member|discussion|file|folder|comment)(s?)\}~';

	/**
	 * As word()'s $project: the account's own word, never a kind's, whatever
	 * the page's project (step 24f; 24e reading 2). A "Plain project" line on a
	 * Course's page, and a permission's label, ask with it.
	 */
	public const ACCOUNT = 0;

	private static ?self $active = null;

	/** @var array<int, array<string, array<string, array{0:string,1:string}>>> account => kind ('' the account's own) => key => [s, p] */
	private array $rows = [];

	/** @var array<int, array<int, ?string>> account => project id => kind (null: plain, or not this account's) */
	private array $kinds = [];

	/** @var array<int, array{id:int, kind:?string}> account => the page's project */
	private array $page = [];

	/**
	 * @param \Closure():\PDO   $db       the connection, asked for only when a query runs
	 * @param \Closure():array  $kindsOn  ModuleKinds::on(): kind name => its entry (label, plural, and from
	 *                                    step 24c `words`); [] when no module is drawn
	 */
	public function __construct(
		private readonly \Closure $db,
		private readonly TenantContext $tenant,
		private readonly \Closure $kindsOn,
	)
		{
		}

	// ------------------------------------------------------------ the helper

	/** The instance bfm_label() asks; set when the container builds it. */
	public static function activate(?self $words): void
		{
		self::$active = $words;
		}

	public static function active(): ?self
		{
		return self::$active;
		}

	/**
	 * Core's word, for a caller with no account (the installer, a template
	 * drawn with no container), in the form asked for.
	 */
	public static function coreWord(string $key, bool $plural = false, bool $mid = false): string
		{
		$w = self::CORE[self::key($key)][$plural ? 1 : 0];

		return $mid ? self::mid($w) : $w;
		}

	/**
	 * A sentence pattern with its word placeholders filled (M1 Part 14 step
	 * 24g): {project}, {projects}, {item}, {items} ... for each of the seven,
	 * replaced by the mid-sentence word for $project (as word()'s $project;
	 * a site line with no project passes self::ACCOUNT). The patterns of the
	 * log's lines (action-list.php) and of the notification kinds
	 * (kind-list.php) are stored this way and filled when drawn, so a line
	 * written last month reads in today's words. A brace that is not one of
	 * the fourteen is left as it is. Never put "a" or "an" directly before a
	 * placeholder (P14-Q3 A).
	 *
	 * @param int|array<string,mixed>|null $project
	 */
	public static function fill(string $pattern, int|array|null $project = null): string
		{
		if (!str_contains($pattern, '{'))
			{
			return $pattern;
			}

		$words = self::active();

		return (string) preg_replace_callback(
			self::PLACEHOLDER,
			static fn (array $m): string => $words === null
				? self::coreWord($m[1], $m[2] === 's', true)
				: $words->word($m[1], $m[2] === 's', true, $project),
			$pattern,
			);
		}

	// ---------------------------------------------------------------- words

	/**
	 * One word, in the form asked for, by P14-Q4 A's order (see the header).
	 *
	 * @param int|array<string,mixed>|null $project a project id; or a project's row or head (its `kind` is used
	 *                                              when present, else its `id`); null: the page's project, if any;
	 *                                              self::ACCOUNT (0): the account's own word
	 */
	public function word(string $key, bool $plural = false, bool $mid = false, int|array|null $project = null): string
		{
		$key = self::key($key);

		if (!$this->tenant->isBound())
			{
			return self::coreWord($key, $plural, $mid);
			}

		$w = $this->pair($key, $this->kindFor($project))[$plural ? 1 : 0];

		return $mid ? self::mid($w) : $w;
		}

	/**
	 * Every word for a project of $kind (null: a plain project, or none), in
	 * the heading form: a sheet's $words (P14-Q12 A). Field names are the key
	 * and its plural ("project", "projects").
	 *
	 * @return array<string,string>
	 */
	public function record(?string $kind): array
		{
		$out = [];

		foreach (self::KEYS as $key)
			{
			[$s, $p] = $this->tenant->isBound() ? $this->pair($key, $this->onKind($kind)) : self::CORE[$key];

			$out[$key]       = $s;
			$out[$key . 's'] = $p;
			}

		return $out;
		}

	/**
	 * The record for a project (see word()'s $project), or for the page's.
	 *
	 * @param int|array<string,mixed>|null $project
	 * @return array<string,string>
	 */
	public function recordFor(int|array|null $project): array
		{
		return $this->record($this->tenant->isBound() ? $this->kindFor($project) : null);
		}

	/**
	 * Each kind on for this account, for the Words tab's kind sections
	 * (P14-Q6 A), in ModuleKinds::on()'s order: its module's name and, for
	 * each of the seven, the account's stored pair for the kind (null: none),
	 * the module's pair ("project": the kind's label and plural; the rest its
	 * `words`, null where it gives none), and the pair that applies when
	 * nothing is stored (the module's, else the account's own, else core's).
	 * A kind whose module is off has no section, and its rows are kept.
	 *
	 * @return array<string, array{kind:string, label:string, moduleName:string,
	 *     words:array<string, array{stored:?array{0:string,1:string}, module:?array{0:string,1:string}, applies:array{0:string,1:string}}>}>
	 */
	public function kindWords(): array
		{
		if (!$this->tenant->isBound())
			{
			return [];
			}

		$rows = $this->rows();
		$out  = [];

		foreach (($this->kindsOn)() as $kind => $entry)
			{
			if (!is_array($entry))
				{
				continue;
				}

			$kind  = (string) $kind;
			$words = [];

			foreach (self::KEYS as $key)
				{
				$module = $key === 'project'
					? [(string) $entry['label'], (string) $entry['plural']]
					: (is_array($w = $entry['words'][$key] ?? null) && isset($w[0], $w[1]) ? [(string) $w[0], (string) $w[1]] : null);

				$words[$key] = [
					'stored'  => $rows[$kind][$key] ?? null,
					'module'  => $module,
					'applies' => $module ?? $rows[''][$key] ?? self::CORE[$key],
					];
				}

			$out[$kind] = [
				'kind'       => $kind,
				'label'      => (string) $entry['label'],
				'moduleName' => (string) ($entry['moduleName'] ?? ''),
				'words'      => $words,
				];
			}

		return $out;
		}

	/**
	 * The account's own words (kind ''), for the Words tab: key => the
	 * stored pair or null (core's word applies), and core's beside it.
	 *
	 * @return array<string, array{stored:?array{0:string,1:string}, core:array{0:string,1:string}}>
	 */
	public function accountWords(): array
		{
		$rows = $this->rows()[''] ?? [];
		$out  = [];

		foreach (self::KEYS as $key)
			{
			$out[$key] = ['stored' => $rows[$key] ?? null, 'core' => self::CORE[$key]];
			}

		return $out;
		}

	// -------------------------------------------------------- the page's project

	/**
	 * The project this page is about (ProjectService::head()). Words asked
	 * for with no project use its kind. A kind that is not on reads as plain.
	 */
	public function setPage(int $projectId, ?string $kind): void
		{
		$account = $this->tenant->accountId();
		$kind    = $kind === '' ? null : $kind;

		$this->page[$account]              = ['id' => $projectId, 'kind' => $kind];
		$this->kinds[$account][$projectId] = $kind;
		}

	/** The page's project id, or null (for tests and fault messages). */
	public function pageProject(): ?int
		{
		return $this->tenant->isBound() ? ($this->page[$this->tenant->accountId()]['id'] ?? null) : null;
		}

	/** No page project (a test drawing several pages in one process). */
	public function clearPage(): void
		{
		if ($this->tenant->isBound())
			{
			unset($this->page[$this->tenant->accountId()]);
			}
		}

	/**
	 * Reads the kinds of many projects at once (a feed, a notification list,
	 * search results), so word() asks no query for each.
	 *
	 * @param list<int> $projectIds
	 */
	public function prime(array $projectIds): void
		{
		if (!$this->tenant->isBound())
			{
			return;
			}

		$account = $this->tenant->accountId();
		$want    = [];

		foreach ($projectIds as $id)
			{
			$id = (int) $id;

			if ($id > 0 && !array_key_exists($id, $this->kinds[$account] ?? []))
				{
				$want[$id] = $id;
				}
			}

		if ($want === [])
			{
			return;
			}

		foreach (array_chunk(array_values($want), 500) as $chunk)
			{
			$s = ($this->db)()->prepare(
				'SELECT id, kind FROM projects WHERE account_id = ? AND id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')'
			);
			$s->execute(array_merge([$account], $chunk));

			foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$kind = $r['kind'] === null || $r['kind'] === '' ? null : (string) $r['kind'];
				$this->kinds[$account][(int) $r['id']] = $kind;
				unset($want[(int) $r['id']]);
				}
			}

		// Not this account's, or gone: plain, and never asked again this request.
		foreach ($want as $id)
			{
			$this->kinds[$account][$id] = null;
			}
		}

	/** Forgets this account's words (after the Words tab saves). */
	public function forget(): void
		{
		if ($this->tenant->isBound())
			{
			unset($this->rows[$this->tenant->accountId()]);
			}
		}

	// ---------------------------------------------------------------- rules

	/**
	 * The mid-sentence form (P14-Q2 A): the first letter lowered only when
	 * the second is already a lower-case letter.
	 */
	public static function mid(string $word): string
		{
		if (mb_strlen($word, 'UTF-8') < 2)
			{
			return $word;
			}

		$second = mb_substr($word, 1, 1, 'UTF-8');

		if (preg_match('/\A\p{Ll}\z/u', $second) !== 1)
			{
			return $word;
			}

		return mb_strtolower(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($word, 1, null, 'UTF-8');
		}

	/**
	 * Why a typed word cannot be stored, or null when it can (P14-Q7 A): 1
	 * to 50 characters, none of < > { } and no control character. $word is
	 * already trimmed; '' is the caller's case (empty means core's word).
	 */
	public static function refusal(string $word): ?string
		{
		if (preg_match('//u', $word) !== 1)
			{
			return 'Use ordinary text: this was not readable as text.';
			}

		if (preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $word) === 1)
			{
			return 'Use one line of ordinary text, with no tabs or line breaks.';
			}

		if (preg_match('/[<>{}]/', $word) === 1)
			{
			return 'Use no < > { or } in a word.';
			}

		if (mb_strlen($word, 'UTF-8') > self::MAX)
			{
			return 'At most ' . self::MAX . ' characters.';
			}

		return null;
		}

	/** A key, checked: one of the seven, or a fault in the caller. */
	public static function key(string $key): string
		{
		if (!isset(self::CORE[$key]))
			{
			throw new \InvalidArgumentException('"' . $key . '" is not one of the site\'s words (' . implode(', ', self::KEYS) . ').');
			}

		return $key;
		}

	// ------------------------------------------------------------ internals

	/**
	 * A key's pair for a kind that is on (or null), by the order in the
	 * header.
	 *
	 * @return array{0:string,1:string}
	 */
	private function pair(string $key, ?string $kind): array
		{
		$rows = $this->rows();

		if ($kind !== null)
			{
			if (isset($rows[$kind][$key]))
				{
				return $rows[$kind][$key];
				}

			$entry = ($this->kindsOn)()[$kind] ?? null;

			if (is_array($entry))
				{
				if ($key === 'project')
					{
					return [(string) $entry['label'], (string) $entry['plural']];
					}

				$w = $entry['words'][$key] ?? null;

				if (is_array($w) && isset($w[0], $w[1]))
					{
					return [(string) $w[0], (string) $w[1]];
					}
				}
			}

		return $rows[''][$key] ?? self::CORE[$key];
		}

	/**
	 * The kind that decides for $project (see word()): null for a plain
	 * project, one whose kind is not on here, or none at all.
	 *
	 * @param int|array<string,mixed>|null $project
	 */
	private function kindFor(int|array|null $project): ?string
		{
		$account = $this->tenant->accountId();

		if ($project === null)
			{
			return $this->onKind($this->page[$account]['kind'] ?? null);
			}

		if (is_array($project))
			{
			if (array_key_exists('kind', $project))
				{
				return $this->onKind(is_string($project['kind']) ? $project['kind'] : null);
				}

			$project = (int) ($project['id'] ?? 0);
			}

		if ($project < 1)
			{
			return null;   // self::ACCOUNT, or no project: the account's own word
			}

		if (!array_key_exists($project, $this->kinds[$account] ?? []))
			{
			$this->prime([$project]);
			}

		return $this->onKind($this->kinds[$account][$project] ?? null);
		}

	/** $kind when it is on for this account, else null (P13-Q6 A: an off kind reads as plain). */
	private function onKind(?string $kind): ?string
		{
		if ($kind === null || $kind === '')
			{
			return null;
			}

		return isset(($this->kindsOn)()[$kind]) ? $kind : null;
		}

	/**
	 * The account's rows, read once (see the header).
	 *
	 * @return array<string, array<string, array{0:string,1:string}>>
	 */
	private function rows(): array
		{
		$account = $this->tenant->accountId();

		if (isset($this->rows[$account]))
			{
			return $this->rows[$account];
			}

		$s = ($this->db)()->prepare('SELECT kind, word_key, singular, plural FROM account_words WHERE account_id = ?');
		$s->execute([$account]);

		$rows = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$rows[(string) $r['kind']][(string) $r['word_key']] = [(string) $r['singular'], (string) $r['plural']];
			}

		return $this->rows[$account] = $rows;
		}
	}
