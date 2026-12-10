<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Modules\Import\ImportRefused;
use Bfm\Core\Modules\Import\ReadQuestions;
use Bfm\Core\Projects\ProjectRefused;
use Bfm\Core\Projects\ProjectService;
use PDO;

/**
 * A bundle's starting content made for one account (M2 Part 9 step 9b;
 * M2-Q19 A, P9-Q2 A, Q3 A, Q7 A): what BundleContent has read and checked.
 *
 *   lines()  the review page's line for each content file: the project it
 *            makes and its counts, and whether this bundle made it here
 *            before (bundle_content, migration 0025):
 *              new      never made: a tick box, ticked at first
 *              made     made, and its project is still here (renamed or
 *                       not): no tick box, "made before"
 *              binned   made, and its project is in the bin: no tick box,
 *                       "in the bin: restore it there"
 *              purged   made, and its project purged since: a tick box,
 *                       unticked at first (P9-Q3 A)
 *   make()   one project and its rows, all or nothing, as the Owner applying
 *            the bundle (P9-Q2 A): ProjectService::create (the creator is
 *            its Lead), then each row in order through ModulePages::
 *            contentSave() (an add row) or importSave() (a questions row),
 *            each with its own log line (P9-Q7 A), then its bundle_content
 *            row. A refusal leaves nothing of the project, and says its
 *            file, row and why (BundleContentRefused).
 *
 * Machinery: holds the PDO, so it is never on Deps; ModuleAdminService calls
 * it under the site's module lock.
 */
final class BundleContentWriter
	{
	/**
	 * @param \Closure(): ProjectService $projects
	 * @param \Closure(): ModulePages    $pages
	 * @param \Closure(): ?int           $user who is applying
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly TenantContext $tenant,
		private readonly Transaction $transaction,
		private readonly \Closure $projects,
		private readonly \Closure $pages,
		private readonly \Closure $user,
	)
		{
		}

	/**
	 * The review's lines, one per content file, in bundle.json's order.
	 *
	 * @param list<array<string,mixed>> $contents BundleContent::read()'s `content`, each
	 * @param array<string,string>      $kinds    kind name => its label ("Course")
	 * @return list<array<string,mixed>>
	 */
	public function lines(string $bundle, array $contents, array $kinds): array
		{
		$made = $this->made($bundle);
		$out  = [];

		foreach ($contents as $c)
			{
			$file  = (string) $c['file'];
			$row   = $made[$file] ?? null;
			$state = match (true)
				{
				$row === null              => 'new',
				$row['project'] === null   => 'purged',
				$row['binned']             => 'binned',
				default                    => 'made',
				};

			$out[] = [
				'key'      => 'content:' . $file,
				'type'     => 'content',
				'file'     => $file,
				'project'  => (string) $c['project']['name'],
				'kind'     => $c['project']['kind'] !== null ? ($kinds[(string) $c['project']['kind']] ?? (string) $c['project']['kind']) : null,
				'counts'   => (array) $c['counts'],
				'total'    => (int) $c['total'],
				'state'    => $state,
				'now'      => $row['now'] ?? null,
				'tick'     => in_array($state, ['new', 'purged'], true),
				'ticked'   => $state === 'new',
				];
			}

		return $out;
		}

	/**
	 * Make one content file's project and rows (see the header).
	 *
	 * @param array<string,mixed> $content BundleContent::read()'s `content`
	 * @return array{id:int,name:string,rows:int}
	 * @throws BundleContentRefused nothing of the project was made
	 */
	public function make(string $bundle, array $content): array
		{
		$file  = (string) $content['file'];
		$name  = (string) $content['project']['name'];
		$where = 'content/' . $file;

		try
			{
			return $this->transaction->run(function () use ($bundle, $content, $file, $name, &$where): array
				{
				$input = ['name' => $name, 'description' => (string) $content['project']['description'], 'visibility' => 'members',
					'tag_preset' => 'none'];

				if ($content['project']['kind'] !== null)
					{
					$input['kind'] = (string) $content['project']['kind'];
					}

				if ($content['project']['levels'] !== null)
					{
					$input['levels'] = $content['project']['levels'];
					}

				$projectId = ($this->projects)()->create($input, null);
				$pages     = ($this->pages)();
				$ids       = [];
				$rows      = 0;

				foreach ($content['rows'] as $i => $row)
					{
					$where = 'content/' . $file . ', row ' . (int) $row['n'] . ($row['name'] !== null ? ' (' . $row['name'] . ')' : '');
					$atId  = $row['at'] !== null ? ($ids[(int) $row['at']] ?? null) : null;

					if ($row['at'] !== null && $atId === null)
						{
						throw new \LogicException($where . ': its `at` row was not made.');
						}

					if (isset($row['questions']))
						{
						$read = ReadQuestions::fromArray((array) $row['read']);
						$done = $pages->importSave($projectId, (string) $row['module'], (string) $row['table'], (int) $atId, $read->questions, [
							'sha256'     => hash('sha256', (string) json_encode($row['read'])),
							'name'       => (string) $row['questions'],
							'refused'    => 0,
							'skipped'    => count($read->skipped),
							'categories' => [],
							]);
						$rows += (int) $done['questions'] + (int) $done['choices'];
						continue;
						}

					$posted = (array) $row['fields'];

					foreach ((array) $row['refs'] as $column => $index)
						{
						$posted[(string) $column] = (string) $ids[(int) $index];
						}

					$ids[$i] = $pages->contentSave($projectId, (string) $row['module'], (string) $row['action'], $posted, $atId);
					$rows++;
					}

				$where = 'content/' . $file;
				$this->remember($bundle, $file, $name, $projectId);

				return ['id' => $projectId, 'name' => $name, 'rows' => $rows];
				});
			}
		catch (ImportRefused | ProjectRefused $e)
			{
			$why = $e->getMessage();

			if ($e instanceof ProjectRefused && $e->fields !== [])
				{
				$why = rtrim($why, '.') . ': ' . implode(' ', array_values($e->fields));
				}

			throw new BundleContentRefused($where . ': ' . rtrim($why, ' ') . ' Nothing of ' . $name . ' was made.');
			}
		catch (Forbidden | NotFound)
			{
			throw new BundleContentRefused($where . ': you may not do this there (a page or permission it needs is not yours). Nothing of '
				. $name . ' was made.');
			}
		}

	/**
	 * What this bundle made here before, by content file: the project (null
	 * once purged), its name now, and whether it is in the bin.
	 *
	 * @return array<string,array{project:?int,now:?string,binned:bool}>
	 */
	private function made(string $bundle): array
		{
		$s = $this->pdo->prepare('SELECT bc.file_name, bc.project_id, p.name, p.deleted_at FROM bundle_content bc'
			. ' LEFT JOIN projects p ON p.id = bc.project_id AND p.account_id = bc.account_id'
			. ' WHERE bc.account_id = :a AND bc.bundle_name = :b ORDER BY bc.id');
		$s->execute(['a' => $this->tenant->accountId(), 'b' => $bundle]);
		$out = [];

		foreach ($s->fetchAll(PDO::FETCH_NUM) as [$file, $project, $now, $deleted])
			{
			$out[(string) $file] = [
				'project' => $project !== null && $now !== null ? (int) $project : null,
				'now'     => $now !== null ? (string) $now : null,
				'binned'  => $deleted !== null,
				];
			}

		return $out;
		}

	/** The bundle_content row for this file, made anew (a purged project's row is replaced). */
	private function remember(string $bundle, string $file, string $name, int $projectId): void
		{
		$account = $this->tenant->accountId();
		$this->pdo->prepare('DELETE FROM bundle_content WHERE account_id = :a AND bundle_name = :b AND file_name = :f')
			->execute(['a' => $account, 'b' => $bundle, 'f' => $file]);
		$this->pdo->prepare('INSERT INTO bundle_content (account_id, bundle_name, file_name, project_name, project_id, user_id, made_at)'
			. ' VALUES (:a, :b, :f, :n, :p, :u, UTC_TIMESTAMP())')
			->execute(['a' => $account, 'b' => $bundle, 'f' => $file, 'n' => mb_substr($name, 0, 255), 'p' => $projectId,
				'u' => ($this->user)()]);
		}
	}
