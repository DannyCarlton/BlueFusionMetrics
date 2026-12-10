<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\TenantRepository;
use Bfm\Core\Log\ActivityLog;
use PDO;

/**
 * Core's record of each question import (M2 Part 6 step 6c; migration 0023,
 * question_imports), and the import's own Site-log line.
 *
 *   last()  the latest import of the same file (by SHA-256) into the same
 *           quiz of the same module in this account, with who and when, the
 *           counts and the categories taken: the review asks before the same
 *           file comes in again, naming them ("Done either way")
 *   add()   one row and one line, module.questions_imported, called inside
 *           the import's own step (ModulePages::importSave), so a failed
 *           import leaves neither. The line's thing is the quiz
 *           (`<module>_<quiz table>`, its number, its project, its title),
 *           and its details name the file and the counts, so the Site log says
 *           where the questions' and choices' own lines came from.
 *
 * Machinery: holds the PDO, so it is never on Deps.
 */
final class ImportRecords extends TenantRepository
	{
	public const ACTION = 'module.questions_imported';

	public function __construct(PDO $pdo, TenantContext $tenant, private readonly ActivityLog $log)
		{
		parent::__construct($pdo, $tenant);
		}

	protected function table(): string
		{
		return 'question_imports';
		}

	/**
	 * The latest import of this file into this quiz, or null.
	 *
	 * @return array{at:string, who:string, questions:int, choices:int, refused:int, skipped:int, categories:list<string>, name:string}|null
	 */
	public function last(string $module, int $quizId, string $sha256): ?array
		{
		$row = $this->scoped(
			'SELECT {T}.imported_at, {T}.question_count, {T}.choice_count, {T}.refused_count, {T}.skipped_count, {T}.categories,'
			. ' {T}.file_name, u.display_name FROM {T} LEFT JOIN users u ON u.id = {T}.user_id AND u.account_id = {T}.account_id'
			. ' WHERE {SCOPE} AND {T}.module_id = :m AND {T}.quiz_id = :q AND {T}.file_sha256 = :h ORDER BY {T}.id DESC LIMIT 1',
			['m' => $module, 'q' => $quizId, 'h' => $sha256],
		)->fetch(PDO::FETCH_ASSOC);

		if (!is_array($row))
			{
			return null;
			}

		$cats = json_decode((string) $row['categories'], true);

		return [
			'at'         => (string) $row['imported_at'],
			'who'        => is_string($row['display_name'] ?? null) && $row['display_name'] !== '' ? (string) $row['display_name'] : 'someone no longer here',
			'questions'  => (int) $row['question_count'],
			'choices'    => (int) $row['choice_count'],
			'refused'    => (int) $row['refused_count'],
			'skipped'    => (int) $row['skipped_count'],
			'categories' => is_array($cats) ? array_values(array_map('strval', $cats)) : [],
			'name'       => (string) $row['file_name'],
			];
		}

	/**
	 * Records one import and writes its Site-log line. Inside the import's
	 * own transaction.
	 *
	 * @param array{module:string, quiz:int, kind:string, project:?int, title:string, sha256:string, name:string, user:?int,
	 *              questions:int, choices:int, refused:int, skipped:int, categories:list<string>, first:int, last:int} $r
	 */
	public function add(array $r): int
		{
		if (!$this->pdo->inTransaction())
			{
			throw new \LogicException('An import is recorded only inside the step that saves its questions.');
			}

		$id = $this->insertScoped([
			'module_id'      => $r['module'],
			'quiz_id'        => $r['quiz'],
			'file_sha256'    => $r['sha256'],
			'file_name'      => mb_substr($r['name'], 0, 255, 'UTF-8'),
			'user_id'        => $r['user'] !== null && $r['user'] > 0 ? $r['user'] : null,
			'imported_at'    => gmdate('Y-m-d H:i:s'),
			'question_count' => $r['questions'],
			'choice_count'   => $r['choices'],
			'refused_count'  => $r['refused'],
			'skipped_count'  => $r['skipped'],
			'categories'     => json_encode(array_values($r['categories']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
			]);

		// The action written out, as bin/c5-selftest.php reads every record() call for its action.
		$this->log->record('module.questions_imported', $r['kind'], $r['quiz'], $r['project'], [
			'module'     => $r['module'],
			'file'       => mb_substr($r['name'], 0, 250, 'UTF-8'),
			'questions'  => $r['questions'],
			'choices'    => $r['choices'],
			'refused'    => $r['refused'],
			'skipped'    => $r['skipped'],
			'categories' => array_map(static fn (string $c): string => mb_substr($c, 0, 250, 'UTF-8'), array_values($r['categories'])),
			'positions'  => $r['first'] . '-' . $r['last'],
			], $r['title'] !== '' ? $r['title'] : '#' . $r['quiz']);

		return $id;
		}
	}
