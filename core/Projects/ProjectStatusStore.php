<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Db\TenantRepository;

/**
 * project_statuses: each project's own status labels, each with a tone
 * (P-1, P-1a A; C1-BUILDPLAN.md sections 2 and 6).
 *
 * Labels are never shared between projects, so deleting one affects only
 * the project it belongs to; the projects.status_id key is SET NULL, so a
 * project using a deleted label is left with no status.
 *
 * Storage only. Machinery: never on Deps.
 */
final class ProjectStatusStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'project_statuses';
		}

	/**
	 * One project's labels, in order.
	 *
	 * @return list<array{id:int, label:string, tone:string, position:int}>
	 */
	public function forProject(int $projectId): array
		{
		return array_map(
			self::shape(...),
			$this->scoped(
				'SELECT id, label, tone, position FROM {T} WHERE {SCOPE} AND project_id = :pid ORDER BY position, id',
				['pid' => $projectId],
			)->fetchAll()
		);
		}

	/**
	 * Every label in the account, by id (lists show many projects' statuses).
	 *
	 * @return array<int, array{id:int, projectId:int, label:string, tone:string, position:int}>
	 */
	public function all(): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT id, project_id, label, tone, position FROM {T} WHERE {SCOPE}'
		)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = self::shape($r) + ['projectId' => (int) $r['project_id']];
			}

		return $out;
		}

	/**
	 * Makes a project's labels exactly $rows, in that order. A row with an
	 * id of this project's keeps it (so a renamed label keeps the projects
	 * that use it); a row without one is new; labels not in $rows are
	 * deleted. The caller has checked the labels (unique, 1-50, tone known).
	 *
	 * @param list<array{id:?int, label:string, tone:string}> $rows
	 * @return array{added:list<string>, renamed:list<array{0:string,1:string}>, removed:list<string>}
	 */
	public function replace(int $projectId, array $rows): array
		{
		$current = [];

		foreach ($this->forProject($projectId) as $s)
			{
			$current[$s['id']] = $s;
			}

		$keep    = [];
		$changes = ['added' => [], 'renamed' => [], 'removed' => []];

		foreach ($rows as $r)
			{
			if ($r['id'] !== null && isset($current[$r['id']]))
				{
				$keep[$r['id']] = true;
				}
			}

		// Deleted first, then renamed through a temporary label, so swapping
		// two labels' names never hits the (project, label) unique key.
		foreach ($current as $id => $s)
			{
			if (!isset($keep[$id]))
				{
				$this->scoped('DELETE FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id]);
				$changes['removed'][] = $s['label'];
				}
			}

		foreach (array_keys($keep) as $id)
			{
			$this->scoped(
				'UPDATE {T} SET label = :tmp WHERE {SCOPE} AND id = :id',
				['tmp' => "\x01" . $id, 'id' => $id],
			);
			}

		$position = 0;

		foreach ($rows as $r)
			{
			$position += 10;

			if ($r['id'] !== null && isset($keep[$r['id']]))
				{
				$this->scoped(
					'UPDATE {T} SET label = :label, tone = :tone, position = :pos, updated_at = NOW() WHERE {SCOPE} AND id = :id',
					['label' => $r['label'], 'tone' => $r['tone'], 'pos' => $position, 'id' => $r['id']],
				);

				if ($current[$r['id']]['label'] !== $r['label'])
					{
					$changes['renamed'][] = [$current[$r['id']]['label'], $r['label']];
					}

				continue;
				}

			$this->insertScoped([
				'project_id' => $projectId,
				'label'      => $r['label'],
				'tone'       => $r['tone'],
				'position'   => $position,
				'created_at' => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
				]);

			$changes['added'][] = $r['label'];
			}

		return $changes;
		}

	/** A new project's labels, copied from its parent (a copy, never a link). */
	public function copy(int $fromProjectId, int $toProjectId): void
		{
		$rows = array_map(
			static fn (array $s): array => ['id' => null, 'label' => $s['label'], 'tone' => $s['tone']],
			$this->forProject($fromProjectId),
		);

		$this->replace($toProjectId, $rows);
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array{id:int, label:string, tone:string, position:int}
	 */
	private static function shape(array $r): array
		{
		return [
			'id'       => (int) $r['id'],
			'label'    => (string) $r['label'],
			'tone'     => (string) $r['tone'],
			'position' => (int) $r['position'],
			];
		}
	}
