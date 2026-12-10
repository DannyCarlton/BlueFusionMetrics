<?php
declare(strict_types=1);

namespace Bfm\Core\Log;

/**
 * The list of actions (core/Log/action-list.php), read once (C5-BUILDPLAN.md
 * section 7). FeedService asks it what an entry is; LogRetention (Part 4)
 * asks which actions may be removed; C6 notifications will ask which
 * changes are work.
 *
 * MODULES' LINES (M1 Part 10 step 19a, P10-Q3 A). A module declares its log
 * lines in module.json (`log`); they join this list through addModule(),
 * the add path, never by editing action-list.php. Each is:
 *
 *   kind      'module' (the Kind filter of a feed never offers it; the Site
 *             log groups it under the module's id, the part before the dot)
 *   work      the line's own `feed` (step 19d, P10-Q5 A): a line that asks
 *             to be in feeds is work, any other is the Site log's only.
 *             FeedService holds a module line to its own rule, never to
 *             Actions::SEE: shown only for a module on for the account, in
 *             a project the reader may see, to a reader holding the line's
 *             `see` there (module()). The upload check refuses `feed` on a
 *             line about an owned table, or one with no `project` column.
 *             No module line reaches a notification yet (NotifyRules skips
 *             the kind; Part 10b)
 *   security  false, always: the account's "keep the log" setting removes
 *             module lines as it removes core's work lines
 *   says      "{actor} " and the module's own words
 *
 * and module() gives the module, whether the line asks to be in feeds, and
 * its `see` (FeedService's rule for module lines).
 *
 * The module lines come from a closure handed in (services.php: every ready
 * module's, site-wide, since the log outlives a module being off for one
 * account), asked the first time a name is not core's or a whole list is
 * wanted. A lookup of one of core's own actions never asks it, so a page
 * that only reads core's lines never reads module.json. A closure that
 * throws (no database) leaves no module lines, once: their entries show on
 * the Site log under their own names, are never in a feed, and are never
 * pruned (the rule for any action not on the list).
 *
 * Machinery: holds no data about anyone. Pages never need it.
 */
final class Actions
	{
	/** What a reader must hold in an entry's project to see an entry of each kind. */
	public const SEE = [
		'item'       => 'item.view',
		'discussion' => 'comment.view',
		'comment'    => 'comment.view',
		'file'       => 'file.view',
		'folder'     => 'file.view',
		'member'     => 'members.view',
		'project'    => 'project.view',
		'tag'        => 'tag.view',
		];

	/** The Kind filter's choices (Q11 B): filter value => [label, kinds]. */
	public const FILTERS = [
		'items'       => ['Items', ['item']],
		'discussions' => ['Discussions and comments', ['discussion', 'comment']],
		'files'       => ['Files', ['file', 'folder']],
		'members'     => ['Members', ['member']],
		'project'     => ['The project itself', ['project']],
		];

	/** The kind every module line has. */
	public const MODULE_KIND = 'module';

	/** @var array<string, array{0:string, 1:bool, 2:bool, 3:string}> */
	private array $list;

	/** @var array<string, array{module:string, feed:bool, see:?string}> module lines, by action */
	private array $modules = [];

	private bool $loaded;

	/**
	 * @param array<string, array{0:string, 1:bool, 2:bool, 3:string}>|null $list null: core/Log/action-list.php
	 * @param (\Closure(self):void)|null $moduleLines calls addModule() for each module line (see the header)
	 */
	public function __construct(?array $list = null, private readonly ?\Closure $moduleLines = null)
		{
		$this->list   = $list ?? require __DIR__ . '/action-list.php';
		$this->loaded = $moduleLines === null;

		foreach ($this->list as $action => $row)
			{
			if (!is_array($row) || count($row) !== 4 || !is_string($row[0]) || !is_bool($row[1]) || !is_bool($row[2]) || !is_string($row[3]))
				{
				throw new \LogicException("action-list.php: \"{$action}\" is not [kind, work, security, says].");
				}
			}
		}

	/**
	 * One module's log line (the add path). $says is the module's words after
	 * the person's name; $see the project permission a feed reader needs
	 * (null when the line is not for feeds).
	 *
	 * @throws \InvalidArgumentException a name that is not the module's, one already
	 *         on the list, or words that are not one plain line
	 */
	public function addModule(string $module, string $action, string $says, bool $feed, ?string $see): void
		{
		if (preg_match('/\A[a-z][a-z0-9]{1,11}\z/', $module) !== 1)
			{
			throw new \InvalidArgumentException("Log line \"{$action}\": \"{$module}\" is not a module id.");
			}

		if (!str_starts_with($action, $module . '.') || strlen($action) > 100
			|| preg_match('/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/', $action) !== 1)
			{
			throw new \InvalidArgumentException("Log line \"{$action}\" from module {$module} must start with \"{$module}.\" and be of the form thing.verb.");
			}

		if (isset($this->list[$action]))
			{
			throw new \InvalidArgumentException("Log line \"{$action}\" is on the list twice.");
			}

		if ($says === '' || preg_match('/[\x00-\x1F\x7F]/', $says) === 1 || mb_strlen($says, 'UTF-8') > 150)
			{
			throw new \InvalidArgumentException("Log line \"{$action}\": its words must be one line of 1 to 150 characters.");
			}

		if ($feed !== ($see !== null))
			{
			throw new \InvalidArgumentException("Log line \"{$action}\": a line in feeds names its \"see\" permission, and only such a line does.");
			}

		$this->list[$action]    = [self::MODULE_KIND, $feed, false, '{actor} ' . $says];
		$this->modules[$action] = ['module' => $module, 'feed' => $feed, 'see' => $see];
		}

	public function known(string $action): bool
		{
		return $this->row($action) !== null;
		}

	public function kind(string $action): ?string
		{
		return $this->row($action)[0] ?? null;
		}

	/** Shown in feeds (Q7 B). An unknown action never is. */
	public function isWork(string $action): bool
		{
		return $this->row($action)[1] ?? false;
		}

	/** Kept whatever the keep-setting says (Q14 C). An unknown action counts as kept. */
	public function isSecurity(string $action): bool
		{
		return $this->row($action)[2] ?? true;
		}

	public function says(string $action): ?string
		{
		return $this->row($action)[3] ?? null;
		}

	/**
	 * A module line's module, feed wish and `see` (FeedService), or null for one
	 * of core's lines and for an unknown one.
	 *
	 * @return array{module:string, feed:bool, see:?string}|null
	 */
	public function module(string $action): ?array
		{
		$this->row($action);

		return $this->modules[$action] ?? null;
		}

	/** @return list<string> */
	public function all(): array
		{
		$this->load();

		return array_keys($this->list);
		}

	/** @return list<string> */
	public function work(): array
		{
		$this->load();

		return array_keys(array_filter($this->list, static fn (array $r): bool => $r[1]));
		}

	/**
	 * The actions LogRetention may remove: every declared one that is not a
	 * security entry. Named one by one, so an action not on the list is
	 * never removed by mistake.
	 *
	 * @return list<string>
	 */
	public function removable(): array
		{
		$this->load();

		return array_keys(array_filter($this->list, static fn (array $r): bool => !$r[2]));
		}

	/** @return list<string> the actions of these kinds */
	public function ofKinds(array $kinds): array
		{
		$this->load();

		return array_keys(array_filter($this->list, static fn (array $r): bool => in_array($r[0], $kinds, true)));
		}

	/**
	 * Work actions whose target is a person, named by their current name
	 * rather than a recorded one (people are deactivated, never removed).
	 */
	public function namesPerson(string $action): bool
		{
		return ($this->row($action)[0] ?? '') === 'member';
		}

	// ----------------------------------------------------------- internals

	/** @return array{0:string, 1:bool, 2:bool, 3:string}|null */
	private function row(string $action): ?array
		{
		if (!isset($this->list[$action]))
			{
			$this->load();
			}

		return $this->list[$action] ?? null;
		}

	/** The module lines, asked once (see the header). */
	private function load(): void
		{
		if ($this->loaded)
			{
			return;
			}

		$this->loaded = true;

		try
			{
			($this->moduleLines)($this);
			}
		catch (\Throwable)
			{
			// No database, or a module.json that no longer reads: no module
			// lines this request, never half of them.
			foreach (array_keys($this->modules) as $action)
				{
				unset($this->list[$action]);
				}

			$this->modules = [];
			}
		}
	}
