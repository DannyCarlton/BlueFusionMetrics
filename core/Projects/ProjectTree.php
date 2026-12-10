<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

/**
 * Questions about the project tree from ProjectStore::tree(), answered in
 * memory (C1-BUILDPLAN.md sections 5 and 11). No database; static only,
 * so the permission check, the service and the tests share one answer.
 *
 * A broken tree (a parent loop, a parent that does not exist) never loops:
 * every walk stops at a project it has seen, and a missing parent counts
 * as the top.
 *
 * $tree: array<int, array{id:int, parentId:?int, ...}> as tree() returns.
 */
final class ProjectTree
	{
	/**
	 * The project and those above it, nearest first.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @return list<int>
	 */
	public static function upward(array $tree, int $id): array
		{
		$out  = [];
		$seen = [];
		$at   = $id;

		while ($at !== null && isset($tree[$at]) && !isset($seen[$at]))
			{
			$seen[$at] = true;
			$out[]     = $at;
			$at        = $tree[$at]['parentId'];
			}

		return $out;
		}

	/**
	 * Every project beneath $id (not $id itself), parents before children.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @return list<int>
	 */
	public static function beneath(array $tree, int $id): array
		{
		$children = self::children($tree);
		$out      = [];
		$seen     = [$id => true];
		$queue    = $children[$id] ?? [];

		while ($queue !== [])
			{
			$next = array_shift($queue);

			if (isset($seen[$next]))
				{
				continue;
				}

			$seen[$next] = true;
			$out[]       = $next;

			foreach ($children[$next] ?? [] as $c)
				{
				$queue[] = $c;
				}
			}

		return $out;
		}

	/**
	 * $id and everything beneath it, deepest first: the order the database
	 * accepts deletes in (the parent key is RESTRICT).
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @return list<int>
	 */
	public static function deepestFirst(array $tree, int $id): array
		{
		$all = array_merge([$id], self::beneath($tree, $id));
		$len = [];

		foreach ($all as $p)
			{
			$len[$p] = count(self::upward($tree, $p));
			}

		usort($all, static fn (int $a, int $b): int => $len[$b] <=> $len[$a] ?: $b <=> $a);

		return $all;
		}

	/**
	 * The nearest project at or above $id whose $field is set (archivedAt,
	 * deletedAt), or null. "Archived" and "in the bin" are inherited from
	 * above (plan section 5), so this is what decides them.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 */
	public static function firstWith(array $tree, int $id, string $field): ?int
		{
		foreach (self::upward($tree, $id) as $p)
			{
			if (($tree[$p][$field] ?? null) !== null)
				{
				return $p;
				}
			}

		return null;
		}

	/**
	 * True when $candidate is $id or anywhere beneath it (a move there would
	 * make a loop).
	 *
	 * @param array<int, array<string,mixed>> $tree
	 */
	public static function isSelfOrBeneath(array $tree, int $id, int $candidate): bool
		{
		return in_array($id, self::upward($tree, $candidate), true);
		}

	/**
	 * "Year 2026 › Math" for $id: names from the top down.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 */
	public static function path(array $tree, int $id, string $sep = ' › '): string
		{
		$names = [];

		foreach (array_reverse(self::upward($tree, $id)) as $p)
			{
			$names[] = (string) $tree[$p]['name'];
			}

		return implode($sep, $names);
		}

	/**
	 * parent id (0 = top) => child ids, in the tree's own order.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @return array<int, list<int>>
	 */
	public static function children(array $tree): array
		{
		$out = [];

		foreach ($tree as $id => $p)
			{
			$parent = ($p['parentId'] !== null && isset($tree[$p['parentId']])) ? $p['parentId'] : 0;
			$out[$parent][] = $id;
			}

		return $out;
		}
	}
