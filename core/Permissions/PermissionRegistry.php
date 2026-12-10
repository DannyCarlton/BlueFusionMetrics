<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

/**
 * Every permission that exists, and what it is (B3-BUILDPLAN.md sections 3-4).
 *
 * "No by default" starts here: a name not registered is not a permission,
 * and Permissions::can() answers no for it. A role_permissions row naming a
 * permission nobody registers any more (a removed module) is simply never
 * matched.
 *
 * The core registers its own list from core-permissions.php. Modules
 * register theirs from module.json through registerModule() (M1 Part 6 step
 * 13): only modules drawn for the account the registry is built for, so a
 * module that is off adds nothing and its grants are matched by nobody
 * (Q4 A: kept, not deleted). A module's names start with its id and a dot
 * ("osh.grade.edit"), so two modules cannot collide, and its permissions
 * are always grouped as its own, never inside one of core's groups.
 *
 * Names are plain text: two or more lower_snake parts joined by dots. Never
 * a PHP class name (the ProjectPier lesson).
 */
final class PermissionRegistry
	{
	public const SITE    = 'site';
	public const PROJECT = 'project';

	/** Group order on the editor; unknown groups (modules) sort after these. */
	private const GROUP_ORDER = [
		'people', 'site', 'projects',
		'project', 'members', 'items', 'comments', 'files', 'tags',
	];

	/** @var array<string, array{scope:string, group:string, label:string, description:string, source:string}> */
	private array $defs = [];

	/** @var array<string, string> group key => its heading, for module groups only */
	private array $groupTitles = [];

	/** The core's permissions, from core-permissions.php. */
	public static function core(): self
		{
		$registry = new self();

		/** @var array<string, array{0:string,1:string,2:string,3:string}> $list */
		$list = require __DIR__ . '/core-permissions.php';

		foreach ($list as $name => [$scope, $group, $label, $description])
			{
			$registry->register($name, $scope, $group, $label, $description, 'core');
			}

		return $registry;
		}

	/**
	 * Adds one permission. $prefix, when given, is what the name must start
	 * with (a module's own prefix, "osh.").
	 *
	 * @throws \InvalidArgumentException on a bad name or scope, a duplicate,
	 *         or a name outside $prefix
	 */
	public function register(
		string $name,
		string $scope,
		string $group,
		string $label,
		string $description,
		string $source,
		string $prefix = '',
	): void
		{
		if (!self::isValidName($name))
			{
			throw new \InvalidArgumentException("Permission name \"{$name}\" is not of the form area.action (lower_snake parts joined by dots).");
			}

		if ($scope !== self::SITE && $scope !== self::PROJECT)
			{
			throw new \InvalidArgumentException("Permission \"{$name}\": scope must be 'site' or 'project'.");
			}

		if ($prefix !== '' && !str_starts_with($name, $prefix))
			{
			throw new \InvalidArgumentException("Permission \"{$name}\" from {$source} must start with \"{$prefix}\".");
			}

		if (isset($this->defs[$name]))
			{
			throw new \InvalidArgumentException("Permission \"{$name}\" is registered twice ({$this->defs[$name]['source']}, {$source}).");
			}

		if (trim($label) === '' || trim($group) === '')
			{
			throw new \InvalidArgumentException("Permission \"{$name}\" needs a label and a group.");
			}

		$this->defs[$name] = [
			'scope'       => $scope,
			'group'       => $group,
			'label'       => $label,
			'description' => $description,
			'source'      => $source,
		];
		}

	/**
	 * Adds one module's permissions, all or none (M1 Part 6 step 13). The
	 * group key is "module:<id>" or "module:<id>:<group>", which no core group
	 * can be, and its heading is the module's name, then ": " and the group.
	 *
	 * @param array<string, array{scope:string, group:string, label:string, description:string}> $permissions
	 *        name => entry, as ModuleManifest::read() gives them
	 * @throws \InvalidArgumentException naming the first fault; nothing is added
	 */
	public function registerModule(string $id, string $moduleName, array $permissions): void
		{
		$try = clone $this;

		foreach ($permissions as $name => $p)
			{
			$group = $p['group'] === '' ? 'module:' . $id : 'module:' . $id . ':' . $p['group'];

			$try->register((string) $name, $p['scope'], $group, $p['label'], $p['description'], 'module ' . $id, $id . '.');
			$try->groupTitles[$group] = $p['group'] === '' ? $moduleName : $moduleName . ': ' . $p['group'];
			}

		$this->defs        = $try->defs;
		$this->groupTitles = $try->groupTitles;
		}

	/**
	 * A module group's heading ("Open Schoolhouse: Quizzes"), or null for one
	 * of core's groups (the role editor names those itself).
	 */
	public function groupTitle(string $group): ?string
		{
		return $this->groupTitles[$group] ?? null;
		}

	public static function isValidName(string $name): bool
		{
		return strlen($name) <= 100
			&& preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+\z/', $name) === 1;
		}

	public function has(string $name): bool
		{
		return isset($this->defs[$name]);
		}

	/** 'site', 'project', or null when not registered. */
	public function scopeOf(string $name): ?string
		{
		return $this->defs[$name]['scope'] ?? null;
		}

	/** @return array{scope:string, group:string, label:string, description:string, source:string}|null */
	public function get(string $name): ?array
		{
		return $this->defs[$name] ?? null;
		}

	/**
	 * Every name in one scope, in registration order.
	 *
	 * @return list<string>
	 */
	public function names(string $scope): array
		{
		$out = [];

		foreach ($this->defs as $name => $def)
			{
			if ($def['scope'] === $scope)
				{
				$out[] = $name;
				}
			}

		return $out;
		}

	/**
	 * One scope, grouped for the role editor: group => list of names. Core
	 * groups first in their fixed order, then any others by name.
	 *
	 * @return array<string, list<string>>
	 */
	public function grouped(string $scope): array
		{
		$groups = [];

		foreach ($this->names($scope) as $name)
			{
			$groups[$this->defs[$name]['group']][] = $name;
			}

		$rank = array_flip(self::GROUP_ORDER);

		uksort($groups, static function (string $a, string $b) use ($rank): int
			{
			$ra = $rank[$a] ?? PHP_INT_MAX;
			$rb = $rank[$b] ?? PHP_INT_MAX;

			return $ra === $rb ? strcmp($a, $b) : $ra <=> $rb;
			});

		return $groups;
		}

	/**
	 * The "see" permissions of the project scope: what an open project shows
	 * a non-member (plan section 5, rule 7). A name counts when its last
	 * part is "view".
	 *
	 * @return list<string>
	 */
	public function viewNames(): array
		{
		return array_values(array_filter(
			$this->names(self::PROJECT),
			static fn (string $n): bool => str_ends_with($n, '.view'),
		));
		}
	}
