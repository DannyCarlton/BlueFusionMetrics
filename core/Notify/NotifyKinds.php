<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

/**
 * The kinds of notification (core/Notify/kind-list.php), read once
 * (C6-BUILDPLAN.md section 5): each kind's name, starting choice, the
 * choices it allows, what feeds it, and whether it is a security kind.
 * Also the list of work actions that tell nobody.
 *
 * delivery() is the one rule for "how does this person get this kind by
 * mail": their stored choice when it is one the kind allows, else the
 * starting choice. A security kind never goes into a summary.
 *
 * MODULES' KINDS (M1 Part 10b step 20d, P10b-Q8 A). A module declares its
 * own kinds in module.json (`notify`); they join this list through
 * addModule(), the add path, never by editing kind-list.php. Each is a kind
 * named `<id>_words`, with its words, its starting choice, every choice
 * (now, summary, off), the module's log lines that feed it, never security;
 * module() gives its module and `who` (NotifyRules: who is told). They come
 * from a closure handed in (services.php: every ready module's, site-wide,
 * since BFM Cron makes notifications for every account), asked the first
 * time a name is not core's or the whole list is wanted. A closure that
 * throws leaves no module kinds, once (Actions' rule). Pages that list
 * kinds keep only those of modules on for the account (onlyFor()).
 *
 * Machinery: holds no data about anyone. The "Email me about" page (Part
 * 2) reads names and choices from it.
 */
final class NotifyKinds
	{
	public const NOW     = 'now';
	public const SUMMARY = 'summary';
	public const OFF     = 'off';

	/** @var array<string, array{0:string, 1:string, 2:list<string>, 3:list<string>, 4:bool}> */
	private array $kinds;

	/** @var list<string> */
	private array $quiet;

	/** @var array<string, array{module:string, who:list<string>, lines:list<string>}> module kinds, by name */
	private array $modules = [];

	/** @var array<string,string> a module line => the module kind it feeds */
	private array $fed = [];

	private bool $loaded;

	/**
	 * @param array{kinds:array<string, array{0:string, 1:string, 2:list<string>, 3:list<string>, 4:bool}>, quiet:list<string>}|null $list
	 *        null: core/Notify/kind-list.php
	 */
	public function __construct(?array $list = null, private readonly ?\Closure $moduleKinds = null)
		{
		$this->loaded = $moduleKinds === null;

		$list ??= require __DIR__ . '/kind-list.php';

		if (!is_array($list['kinds'] ?? null) || !is_array($list['quiet'] ?? null))
			{
			throw new \LogicException('kind-list.php: needs "kinds" and "quiet".');
			}

		$choices = [self::NOW, self::SUMMARY, self::OFF];

		foreach ($list['kinds'] as $kind => $row)
			{
			if (!is_string($kind) || preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $kind) !== 1)
				{
				throw new \LogicException("kind-list.php: \"{$kind}\" is not a kind name (lowercase, digits, _; at most 50).");
				}

			if (!is_array($row) || count($row) !== 5 || !is_string($row[0]) || !is_string($row[1]) || !is_array($row[2])
				|| !is_array($row[3]) || !is_bool($row[4]))
				{
				throw new \LogicException("kind-list.php: \"{$kind}\" is not [name, starting, choices, feeds, security].");
				}

			if ($row[2] === [] || array_diff($row[2], $choices) !== [] || !in_array($row[1], $row[2], true))
				{
				throw new \LogicException("kind-list.php: \"{$kind}\": the choices must be some of now, summary, off, and include the starting one.");
				}

			if ($row[4] && in_array(self::SUMMARY, $row[2], true))
				{
				throw new \LogicException("kind-list.php: \"{$kind}\" is a security kind and may not go into a summary.");
				}
			}

		$this->kinds = $list['kinds'];
		$this->quiet = array_values($list['quiet']);
		}

	/**
	 * One module's kind (the add path; see the header). $lines are the
	 * module's log lines that feed it; $who whom it tells.
	 *
	 * @param list<string> $lines
	 * @param list<string> $who
	 * @throws \InvalidArgumentException a name that is not the module's or is
	 *         already on the list, or a field ModuleManifest would refuse
	 */
	public function addModule(string $module, string $kind, string $label, string $start, array $lines, array $who): void
		{
		if (preg_match('/\A[a-z][a-z0-9]{1,11}\z/', $module) !== 1 || !str_starts_with($kind, $module . '_') || strlen($kind) > 50
			|| preg_match('/\A[a-z][a-z0-9_]*\z/', $kind) !== 1)
			{
			throw new \InvalidArgumentException("Notification kind \"{$kind}\" from module {$module} must be the module's id, _ and lower_snake words, at most 50.");
			}

		if (isset($this->kinds[$kind]))
			{
			throw new \InvalidArgumentException("Notification kind \"{$kind}\" is on the list twice.");
			}

		if ($label === '' || mb_strlen($label, 'UTF-8') > 100 || preg_match('/[\x00-\x1F\x7F]/', $label) === 1)
			{
			throw new \InvalidArgumentException("Notification kind \"{$kind}\": its words must be one line of 1 to 100 characters.");
			}

		if (!in_array($start, [self::NOW, self::SUMMARY, self::OFF], true))
			{
			throw new \InvalidArgumentException("Notification kind \"{$kind}\": the starting choice is now, summary or off.");
			}

		$lines = array_values(array_unique(array_map('strval', $lines)));
		$who   = array_values(array_unique(array_map('strval', $who)));

		foreach ($lines as $line)
			{
			if (!str_starts_with($line, $module . '.') || isset($this->fed[$line]))
				{
				throw new \InvalidArgumentException("Notification kind \"{$kind}\": \"{$line}\" is not a line of {$module}'s of its own.");
				}
			}

		if ($who === [] || array_diff($who, ['followers', 'project', 'owner', 'responsible', 'see_all']) !== [])
			{
			throw new \InvalidArgumentException("Notification kind \"{$kind}\": `who` is some of followers, project, owner, responsible, see_all."); // word: for module authors (keys)
			}

		$this->kinds[$kind]   = [$label, $start, [self::NOW, self::SUMMARY, self::OFF], $lines, false];
		$this->modules[$kind] = ['module' => $module, 'who' => $who, 'lines' => $lines];

		foreach ($lines as $line)
			{
			$this->fed[$line] = $kind;
			}
		}

	public function has(string $kind): bool
		{
		if (!isset($this->kinds[$kind]))
			{
			$this->load();
			}

		return isset($this->kinds[$kind]);
		}

	/** @return list<string> every kind, in page order: core's, then the modules' */
	public function all(): array
		{
		$this->load();

		return array_keys($this->kinds);
		}

	/**
	 * Of all(), the kinds a person in an account sees: core's, and those of
	 * the modules on for it ($moduleIds). A module kind whose module is off
	 * is hidden, never removed: its stored choices wait for On.
	 *
	 * @param list<string> $moduleIds
	 * @return list<string>
	 */
	public function onlyFor(array $moduleIds): array
		{
		$on = array_flip($moduleIds);

		return array_values(array_filter($this->all(), fn (string $k): bool => !isset($this->modules[$k]) || isset($on[$this->modules[$k]['module']])));
		}

	/**
	 * A module kind's module and whom it tells; null for one of core's kinds
	 * and for an unknown name.
	 *
	 * @return array{module:string, who:list<string>, lines:list<string>}|null
	 */
	public function module(string $kind): ?array
		{
		$this->has($kind);

		return $this->modules[$kind] ?? null;
		}

	/** The module kind a module's log line feeds (a line feeds at most one), or null. */
	public function fedBy(string $action): ?string
		{
		$this->load();

		return $this->fed[$action] ?? null;
		}

	/**
	 * The kind's name on "Email me about" and in mail, its placeholders
	 * ({comments}, {projects}) filled with the account's words (M1 Part 14
	 * step 24g; kind-list.php): a kind is about every project the person is in.
	 */
	public function name(string $kind): string
		{
		return \Bfm\Core\Words\Words::fill($this->row($kind)[0], \Bfm\Core\Words\Words::ACCOUNT);
		}

	public function starting(string $kind): string
		{
		return $this->row($kind)[1];
		}

	/** @return list<string> */
	public function choices(string $kind): array
		{
		return $this->row($kind)[2];
		}

	/** @return list<string> */
	public function feeds(string $kind): array
		{
		return $this->row($kind)[3];
		}

	public function isSecurity(string $kind): bool
		{
		return $this->row($kind)[4];
		}

	/** @return list<string> work actions that tell nobody */
	public function quiet(): array
		{
		return $this->quiet;
		}

	/**
	 * How this kind reaches the person by mail: $stored (their notify_prefs
	 * row, or null) when the kind allows it, else the starting choice.
	 */
	public function delivery(string $kind, ?string $stored): string
		{
		$row = $this->row($kind);

		return $stored !== null && in_array($stored, $row[2], true) ? $stored : $row[1];
		}

	/** @return array{0:string, 1:string, 2:list<string>, 3:list<string>, 4:bool} */
	private function row(string $kind): array
		{
		if (!isset($this->kinds[$kind]))
			{
			$this->load();
			}

		return $this->kinds[$kind] ?? throw new \LogicException("No notification kind \"{$kind}\".");
		}

	/** The module kinds, asked once (see the header). */
	private function load(): void
		{
		if ($this->loaded)
			{
			return;
			}

		$this->loaded = true;

		try
			{
			($this->moduleKinds)($this);
			}
		catch (\Throwable)
			{
			// No database, or a module.json that no longer reads: no module
			// kinds this request, never half of them.
			foreach (array_keys($this->modules) as $kind)
				{
				unset($this->kinds[$kind]);
				}

			$this->modules = [];
			$this->fed     = [];
			}
		}
	}
