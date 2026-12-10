<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Db\TenantRepository;

/**
 * project_levels: the names of the 4 levels beneath each project (Q12 B,
 * LMS L5a-2 A; C1-BUILDPLAN.md section 6). C1 stores and edits them; C2
 * builds items on them. Unused levels are the deepest ones: names are
 * always depth 1, 2, ... with no gap.
 *
 * Storage only. Machinery: never on Deps.
 */
final class ProjectLevelStore extends TenantRepository
	{
	public const MAX_DEPTH = 4;

	protected function table(): string
		{
		return 'project_levels';
		}

	/** @return list<array{depth:int, name:string, plural:string}> */
	public function forProject(int $projectId): array
		{
		return array_map(
			static fn (array $r): array => [
				'depth'  => (int) $r['depth'],
				'name'   => (string) $r['name'],
				'plural' => (string) $r['name_plural'],
				],
			$this->scoped(
				'SELECT depth, name, name_plural FROM {T} WHERE {SCOPE} AND project_id = :pid ORDER BY depth',
				['pid' => $projectId],
			)->fetchAll()
		);
		}

	/**
	 * Makes a project's level names exactly $levels (depth 1 first). The
	 * caller has checked them (1-4, each 1-50 characters).
	 *
	 * @param list<array{name:string, plural:string}> $levels
	 */
	public function replace(int $projectId, array $levels): void
		{
		if (count($levels) > self::MAX_DEPTH)
			{
			throw new \LogicException('At most ' . self::MAX_DEPTH . ' levels.');
			}

		$this->scoped('DELETE FROM {T} WHERE {SCOPE} AND project_id = :pid', ['pid' => $projectId]);

		foreach (array_values($levels) as $i => $l)
			{
			$this->insertScoped([
				'project_id'  => $projectId,
				'depth'       => $i + 1,
				'name'        => $l['name'],
				'name_plural' => $l['plural'],
				]);
			}
		}

	/** A new project's level names, copied from its parent. */
	public function copy(int $fromProjectId, int $toProjectId): void
		{
		$this->replace($toProjectId, array_map(
			static fn (array $l): array => ['name' => $l['name'], 'plural' => $l['plural']],
			$this->forProject($fromProjectId),
		));
		}
	}
