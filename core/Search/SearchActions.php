<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

/**
 * What each logged action refreshes in search (core/Search/search-actions.php,
 * C7-BUILDPLAN.md section 5), and what one log entry asks for under it.
 *
 * work() turns one entry into a Work list; SearchSweep merges a batch's
 * lists and carries them out, so a thing named by ten entries in a batch is
 * refreshed once.
 *
 * A MODULE'S OWN LINES (M1 Part 10b step 20b, finding 5). A module's log
 * lines come from its module.json, so they cannot be on the list. A line
 * the list does not name, whose thing is a module kind of search (its
 * target_type, `<id>_<table>`, already the search kind) and whose name
 * starts with that module's id, refreshes the row and everything on it
 * (`tree`): an add, change or set writes the row (a change of its `shows`
 * renames the comments on it, as `named` does for items), and a remove bins
 * it (the bin carries down to its comments and files) or removes it at once
 * (refreshing finds it gone and removes its entry). So the kind of action
 * that wrote a line need not be known, and nothing new is recorded. Any
 * other line not on the list refreshes nothing, as before.
 *
 * Machinery: holds no data about anyone. Pages never need it.
 */
final class SearchActions
	{
	public const RULES = ['none', 'thing', 'named', 'tree', 'comment', 'listed', 'gone', 'projects'];

	/** "Add several" makes at most 200 items (ItemService::SEVERAL_MAX); a few more are allowed for. */
	private const LISTED_MAX = 500;

	/** @var array<string,string> */
	private array $list;

	/** @param array<string,string>|null $list null: core/Search/search-actions.php */
	public function __construct(?array $list = null)
		{
		$this->list = $list ?? require __DIR__ . '/search-actions.php';

		foreach ($this->list as $action => $rule)
			{
			if (!is_string($action) || !is_string($rule) || !in_array($rule, self::RULES, true))
				{
				throw new \LogicException('search-actions.php: "' . (string) $action . '" has no known rule.');
				}
			}
		}

	/** @return list<string> */
	public function all(): array
		{
		return array_keys($this->list);
		}

	/** The rule for an action; an action not on the list refreshes nothing. */
	public function rule(string $action): string
		{
		return $this->list[$action] ?? 'none';
		}

	/**
	 * What one entry asks to be refreshed:
	 *   thing     kind => ids: refresh these
	 *   named     kind => ids: these and the comments on them
	 *   tree      kind => ids: these and everything under them
	 *   gone      project ids: remove rows of things no longer there
	 *   projects  project ids: these, the projects beneath, everything in them
	 * Only search kinds the registry knows; only ids above 0. An entry whose
	 * details are not as the rule needs asks for nothing (the self-test
	 * holds the services to the shapes).
	 *
	 * @param array{action:string, targetType:string, targetId:?int, projectId:?int, details:array<string,mixed>} $e
	 * @return array{thing:array<string,list<int>>, named:array<string,list<int>>, tree:array<string,list<int>>, gone:list<int>, projects:list<int>}
	 */
	public function work(array $e, SearchKinds $kinds): array
		{
		$w    = self::emptyWork();
		$rule = $this->rule($e['action']);
		$type = $e['targetType'];
		$id   = $e['targetId'];
		$d    = $e['details'];
		$mine = $id !== null && $id > 0 && $kinds->has($type);

		// A module's own line (see the header).
		if (!isset($this->list[$e['action']]) && $mine)
			{
			$module = $kinds->moduleOf($type)['module'] ?? null;

			if ($module !== null && str_starts_with($e['action'], $module . '.'))
				{
				$rule = 'tree';
				}
			}

		switch ($rule)
			{
			case 'thing':
			case 'named':
			case 'tree':
				if ($mine)
					{
					$w[$rule][$type][] = $id;
					}
				break;

			case 'comment':
				if ($mine && $type === 'comment')
					{
					$w['tree']['comment'][] = $id;
					$on    = $d['on'] ?? null;
					$thing = self::id($d['thing'] ?? null);

					if (is_string($on) && $kinds->has($on) && $thing !== null)
						{
						$w['thing'][$on][] = $thing;
						}
					}
				break;

			case 'listed':
				if ($kinds->has('item') && is_array($d['item_ids'] ?? null))
					{
					foreach (array_slice($d['item_ids'], 0, self::LISTED_MAX) as $x)
						{
						$x = self::id($x);

						if ($x !== null)
							{
							$w['thing']['item'][] = $x;
							}
						}
					}
				break;

			case 'gone':
				if ($mine)
					{
					$w['thing'][$type][] = $id;
					}

				if ($e['projectId'] !== null && $e['projectId'] > 0)
					{
					$w['gone'][] = $e['projectId'];
					}
				break;

			case 'projects':
				if ($type === 'project' && $id !== null && $id > 0)
					{
					$w['projects'][] = $id;
					}
				break;
			}

		return self::merge(self::emptyWork(), $w);
		}

	/**
	 * @return array{thing:array<string,list<int>>, named:array<string,list<int>>, tree:array<string,list<int>>, gone:list<int>, projects:list<int>}
	 */
	public static function emptyWork(): array
		{
		return ['thing' => [], 'named' => [], 'tree' => [], 'gone' => [], 'projects' => []];
		}

	/**
	 * Adds $b to $a, each id once.
	 *
	 * @param array{thing:array<string,list<int>>, named:array<string,list<int>>, tree:array<string,list<int>>, gone:list<int>, projects:list<int>} $a
	 * @param array{thing:array<string,list<int>>, named:array<string,list<int>>, tree:array<string,list<int>>, gone:list<int>, projects:list<int>} $b
	 * @return array{thing:array<string,list<int>>, named:array<string,list<int>>, tree:array<string,list<int>>, gone:list<int>, projects:list<int>}
	 */
	public static function merge(array $a, array $b): array
		{
		foreach (['thing', 'named', 'tree'] as $k)
			{
			foreach ($b[$k] as $kind => $ids)
				{
				$a[$k][$kind] = array_values(array_unique(array_merge($a[$k][$kind] ?? [], $ids)));
				}
			}

		foreach (['gone', 'projects'] as $k)
			{
			$a[$k] = array_values(array_unique(array_merge($a[$k], $b[$k])));
			}

		return $a;
		}

	/** Whether a Work list is empty. */
	public static function isEmpty(array $w): bool
		{
		return $w['thing'] === [] && $w['named'] === [] && $w['tree'] === [] && $w['gone'] === [] && $w['projects'] === [];
		}

	private static function id(mixed $v): ?int
		{
		if (is_int($v))
			{
			return $v > 0 ? $v : null;
			}

		return is_string($v) && preg_match('/\A[1-9][0-9]{0,18}\z/', $v) === 1 ? (int) $v : null;
		}
	}
