<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Files\Scan\VirusScanner;
use PDO;

/**
 * Versions stored while the virus scanner was down (scan_state 'pending':
 * nobody can download them) are asked about again by the hourly cleanup
 * job (C4-BUILDPLAN.md sections 4 step 11 and 6; build step 14).
 *
 *   clean      scan_state becomes 'clean'; the file can be downloaded.
 *   infected   that version is removed for good (rows now, bytes after the
 *              commit). If it was the version people get, the newest
 *              remaining one takes its place; if it was the only one, the
 *              file goes, with its comments (FilePurger's order). One
 *              log row each ('file.infected', by "cleanup job"), in the
 *              same transaction as the removal.
 *   down       the run stops; the rest wait for the next hour.
 *
 * The file people get and, for pictures, the untouched original are both
 * scanned; a thumbnail is drawn from the first, so it is not.
 *
 * NOT TENANT-SCOPED (P-4*, as the purgers): the job works across every
 * account, account by account, so each query uses the (account_id,
 * scan_state) index; every query names the account. Takes no input.
 * With no scanner set up (NoScanner), nothing is asked and pending
 * versions stay pending: they were never checked, and turning the
 * scanner off is not a reason to let them out. Machinery: never on Deps.
 */
final class PendingScans
	{
	/** Versions asked about per run, at most. */
	public const PER_RUN = 50;

	public function __construct(
		private readonly PDO $pdo,
		private readonly FileStorage $storage,
		private readonly VirusScanner $scanner,
		private readonly FilePurger $purger,
	)
		{
		}

	/**
	 * @return array{clean:int, infected:list<array{accountId:int, fileId:int, projectId:int, name:string, number:int, found:string, fileRemoved:bool}>, down:bool}
	 */
	public function run(int $limit = self::PER_RUN, ?int $onlyAccount = null): array
		{
		$out = ['clean' => 0, 'infected' => [], 'down' => false];

		if (!$this->scanner->enabled())
			{
			return $out;
			}

		$left = max(1, $limit);

		// $onlyAccount: the self-test's throwaway account, so a test run never
		// asks about another account's files.
		$accounts = $onlyAccount !== null ? [$onlyAccount] : $this->pdo->query('SELECT id FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

		foreach ($accounts as $aid)
			{
			$aid  = (int) $aid;
			$stmt = $this->pdo->prepare(
				'SELECT v.id, v.file_id, v.number, f.project_id, f.name, s.storage_name, o.storage_name AS original_name'
				. ' FROM file_versions v'
				. ' JOIN files f ON f.id = v.file_id AND f.account_id = v.account_id'
				. ' JOIN stored_files s ON s.id = v.stored_file_id AND s.account_id = v.account_id'
				. ' LEFT JOIN stored_files o ON o.id = v.original_stored_file_id AND o.account_id = v.account_id'
				. " WHERE v.account_id = :aid AND v.scan_state = 'pending' ORDER BY v.id LIMIT " . $left
			);
			$stmt->execute(['aid' => $aid]);

			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v)
				{
				$verdict = $this->ask($aid, (string) $v['storage_name'], $v['original_name'] === null ? null : (string) $v['original_name']);

				if ($verdict['state'] === 'unavailable')
					{
					$out['down'] = true;

					return $out;
					}

				if ($verdict['state'] === 'clean')
					{
					$this->pdo->prepare("UPDATE file_versions SET scan_state = 'clean' WHERE account_id = :aid AND id = :id AND scan_state = 'pending'")
						->execute(['aid' => $aid, 'id' => (int) $v['id']]);
					$out['clean']++;
					}
				else
					{
					$hit = [
						'accountId'   => $aid,
						'fileId'      => (int) $v['file_id'],
						'projectId'   => (int) $v['project_id'],
						'name'        => (string) $v['name'],
						'number'      => (int) $v['number'],
						'found'       => $verdict['found'],
						'fileRemoved' => false,
						];

					$hit['fileRemoved'] = $this->remove($hit, (int) $v['id']);
					$out['infected'][]  = $hit;
					}

				if (--$left <= 0)
					{
					return $out;
					}
				}
			}

		return $out;
		}

	/**
	 * The copy people get, then the original: the first that is not clean
	 * decides.
	 *
	 * @return array{state:string, found:string}
	 */
	private function ask(int $accountId, string $name, ?string $original): array
		{
		foreach (array_filter([$name, $original]) as $n)
			{
			$path = $this->storage->path($accountId, $n);

			if (!is_file($path))
				{
				// Its bytes are gone (the sweep, a purge in between): nothing to let out.
				continue;
				}

			$r = $this->scanner->scan($path);

			if ($r['state'] !== 'clean')
				{
				return $r;
				}
			}

		return ['state' => 'clean', 'found' => ''];
		}

	/**
	 * Removes the infected version and writes its log row, in one
	 * transaction; bytes after the commit. True when the whole file went
	 * (it had no other version).
	 *
	 * @param array{accountId:int, fileId:int, projectId:int, name:string, number:int, found:string, fileRemoved:bool} $hit
	 */
	private function remove(array $hit, int $versionId): bool
		{
		$accountId = $hit['accountId'];
		$fileId    = $hit['fileId'];

		$this->pdo->beginTransaction();

		try
			{
			$stmt = $this->pdo->prepare(
				'SELECT id FROM file_versions WHERE account_id = :aid AND file_id = :f AND id <> :v ORDER BY number DESC LIMIT 1 FOR UPDATE'
			);
			$stmt->execute(['aid' => $accountId, 'f' => $fileId, 'v' => $versionId]);
			$other = $stmt->fetchColumn();

			if ($other === false)
				{
				$this->purger->purgeFiles($accountId, [$fileId]);
				}
			else
				{
				// If it was the version people get, the newest other one is now.
				$this->pdo->prepare('UPDATE files SET current_version_id = :o, updated_at = NOW() WHERE account_id = :aid AND id = :f AND current_version_id = :v')
					->execute(['o' => (int) $other, 'aid' => $accountId, 'f' => $fileId, 'v' => $versionId]);
				$this->purger->purgeVersion($accountId, $versionId);
				}

			$this->pdo->prepare(
				"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
				 VALUES (:aid, 'cleanup job', 'file.infected', 'file', :id, :pid, :details, NOW())"
			)->execute([
				'aid'     => $accountId,
				'id'      => $fileId,
				'pid'     => $hit['projectId'],
				'details' => json_encode([
					'name'    => $hit['name'],
					'version' => $hit['number'],
					'found'   => $hit['found'],
					'removed' => $other === false ? 'the file (it had no other version)' : 'that version',
					'how'     => 'found by the virus scanner on a later try',
					], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
				]);

			$this->pdo->commit();
			}
		catch (\Throwable $e)
			{
			$this->pdo->rollBack();

			throw $e;
			}

		$this->purger->flush();

		return $other === false;
		}
	}
