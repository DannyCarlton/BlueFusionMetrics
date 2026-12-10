<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Db\TenantContext;
use PDO;

/**
 * The few rows --import writes where a store's own create() cannot take
 * what the import needs (E1-BUILDPLAN.md's rules): the same columns the
 * store writes, never one it does not know.
 *
 *   person()   as PeopleStore::createInvited(), but a contact address may
 *              be empty (Q4 A: no email, or a second user sharing one) and
 *              no invitation is issued (the invitation not sent)
 *   project()  as ProjectStore::create(), with ProjectPier's made date and
 *              maker, and its done date and who (completed_* as complete()
 *              writes them; completed_with_id the project itself)
 *   origin()   the settings row naming where a project or person came from
 *              (SettingsStore::set()'s columns; SiteFacts::KEY_*)
 *   itemDone() an item ProjectPier marked done, with its date and who:
 *              ItemStore::complete()'s columns, which take the time now;
 *              each item is its own click (completed_with_id itself), so a
 *              reopen here reopens that item alone (E1 Part 4)
 *   comment()  as CommentStore::insert(), with ProjectPier's made date
 *              (insert() takes the time now); written_by_id empty, as for
 *              a comment typed by its author. The caller links it with
 *              CommentStore::link() in the same transaction
 *   discussion() as DiscussionStore::create(), with ProjectPier's made date,
 *              its last activity and, when its comments were off, closed
 *              (E1 Part 5)
 *   tag()      as TagStore::create(), with the date the name was first used
 *              (E1 Part 5; the links by TagStore::addLink(), which takes a
 *              date)
 *   folder()   as FolderStore::create(), with a made date (create() takes
 *              the time now) and the parent's path handed in (E1 Part 6)
 *   file()     as FileStore::insert() (a free-standing file, in the Files
 *              area), with ProjectPier's made date and, when its comments
 *              were off, closed (comments_closed_* as CommentStore::
 *              setClosed() writes them)
 *   version()  as FileVersionStore::add(), with the revision's date
 *   currentVersion() as FileStore::setCurrentVersion(), without marking
 *              the file changed now (updated_at stays empty)
 *
 * Everything else goes through the stores (levels, statuses, members, site
 * roles, items with their made date by ItemStore::insertCopy(), assignees,
 * comment links, the log). Inside the caller's transaction; bound to one
 * account.
 */
final class Writer
	{
	public function __construct(
		private readonly PDO $pdo,
		private readonly TenantContext $tenant,
		)
		{
		}

	public function loginTaken(string $login): bool
		{
		$st = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE account_id = :a AND login_name = :l');
		$st->execute(['a' => $this->tenant->accountId(), 'l' => $login]);

		return (int) $st->fetchColumn() > 0;
		}

	/** An invited person with no password and no invitation link yet. */
	public function person(string $login, string $name, ?string $contact, int $limitId): int
		{
		$st = $this->pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_active, must_change_password, invited_at, created_at)'
			. ' VALUES (:a, :l, :n, NULL, :c, :lim, 1, 0, NOW(), NOW())'
		);
		$st->execute(['a' => $this->tenant->accountId(), 'l' => $login, 'n' => $name, 'c' => $contact, 'lim' => $limitId]);

		return (int) $this->pdo->lastInsertId();
		}

	/**
	 * @param array{name:string, parent:?int, description:?string, priority:int, created_at:string, created_by:?int, done_at:?string, done_by:?int} $p
	 */
	public function project(array $p): int
		{
		$st = $this->pdo->prepare(
			"INSERT INTO projects (account_id, parent_id, kind, name, description, priority, visibility, completed_at, completed_by_id, created_by_id, created_at)"
			. " VALUES (:a, :parent, NULL, :name, :d, :pri, 'members', :done, :doneby, :by, :at)"
		);
		$st->execute(['a' => $this->tenant->accountId(), 'parent' => $p['parent'], 'name' => $p['name'], 'd' => $p['description'], 'pri' => $p['priority'],
			'done' => $p['done_at'], 'doneby' => $p['done_at'] === null ? null : $p['done_by'], 'by' => $p['created_by'], 'at' => $p['created_at']]);
		$id = (int) $this->pdo->lastInsertId();

		if ($p['done_at'] !== null)
			{
			$this->pdo->prepare('UPDATE projects SET completed_with_id = id WHERE account_id = :a AND id = :id')
				->execute(['a' => $this->tenant->accountId(), 'id' => $id]);
			}

		return $id;
		}

	public function itemDone(int $itemId, string $at, ?int $by): void
		{
		$st = $this->pdo->prepare('UPDATE items SET completed_at = :at, completed_by_id = :by, completed_with_id = id, completed_with_project_id = NULL'
			. ' WHERE account_id = :a AND id = :id AND completed_at IS NULL');
		$st->execute(['a' => $this->tenant->accountId(), 'id' => $itemId, 'at' => $at, 'by' => $by]);

		if ($st->rowCount() !== 1)
			{
			throw new \RuntimeException('item ' . $itemId . ' could not be marked done');
			}
		}

	/**
	 * A discussion, as DiscussionStore::create() with ProjectPier's made
	 * date and its last activity (create() takes the time now for both);
	 * closed (comments_closed_* as CommentStore::setClosed() writes them)
	 * when ProjectPier had its comments turned off. Its opening post is set
	 * next by CommentStore::setOpening(), in the same transaction.
	 */
	public function discussion(int $projectId, string $title, string $at, string $lastActivity, ?string $closedAt, ?int $closedBy): int
		{
		$this->pdo->prepare('INSERT INTO discussions (account_id, project_id, title, last_activity_at, comments_closed_at, comments_closed_by_id, created_at)'
			. ' VALUES (:a, :p, :t, :last, :closed, :closedby, :at)')
			->execute(['a' => $this->tenant->accountId(), 'p' => $projectId, 't' => $title, 'last' => $lastActivity, 'closed' => $closedAt,
				'closedby' => $closedAt === null ? null : $closedBy, 'at' => $at]);

		return (int) $this->pdo->lastInsertId();
		}

	/**
	 * A tag, as TagStore::create() with the date the name was first used in
	 * ProjectPier (create() takes the time now). No color (ProjectPier had none).
	 */
	public function tag(int $projectId, string $name, string $key, int $by, string $at): int
		{
		$this->pdo->prepare('INSERT INTO tags (account_id, project_id, name, name_key, color, created_by_id, created_at)'
			. ' VALUES (:a, :p, :n, :k, NULL, :by, :at)')
			->execute(['a' => $this->tenant->accountId(), 'p' => $projectId, 'n' => $name, 'k' => $key, 'by' => $by, 'at' => $at]);

		return (int) $this->pdo->lastInsertId();
		}

	/** A folder at $depth under the folder whose path is $parentPath ('/' at the top). */
	public function folder(int $projectId, ?int $parentId, string $parentPath, int $depth, string $name, int $authorId, string $at): int
		{
		$this->pdo->prepare('INSERT INTO folders (account_id, project_id, parent_id, name, path, depth, author_id, created_at)'
			. ' VALUES (:a, :p, :parent, :n, :path, :d, :by, :at)')
			->execute(['a' => $this->tenant->accountId(), 'p' => $projectId, 'parent' => $parentId, 'n' => $name, 'path' => $parentPath, 'd' => $depth,
				'by' => $authorId, 'at' => $at]);
		$id = (int) $this->pdo->lastInsertId();

		$this->pdo->prepare('UPDATE folders SET path = :path WHERE account_id = :a AND id = :id')
			->execute(['a' => $this->tenant->accountId(), 'id' => $id, 'path' => $parentPath . $id . '/']);

		return $id;
		}

	/** A free-standing file with no version yet; version() and currentVersion() follow in the same transaction. */
	public function file(int $projectId, ?int $folderId, string $name, int $authorId, string $at, ?string $closedAt, ?int $closedBy): int
		{
		$this->pdo->prepare("INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, written_by_id, comments_closed_at, comments_closed_by_id, created_at)"
			. " VALUES (:a, 'project', :p, :f, :n, :by, NULL, :closed, :closedby, :at)")
			->execute(['a' => $this->tenant->accountId(), 'p' => $projectId, 'f' => $folderId, 'n' => $name, 'by' => $authorId, 'at' => $at,
				'closed' => $closedAt, 'closedby' => $closedAt === null ? null : $closedBy]);

		return (int) $this->pdo->lastInsertId();
		}

	/**
	 * @param array{main:int, original:?int, thumb:?int} $stored
	 */
	public function version(int $fileId, int $number, array $stored, \Bfm\Core\Files\CheckedUpload $c, int $uploadedBy, string $at): int
		{
		$this->pdo->prepare('INSERT INTO file_versions (account_id, file_id, number, stored_file_id, original_stored_file_id, thumb_stored_file_id, uploaded_name, ending,'
			. ' content_type, width, height, location_found, scan_state, uploaded_by_id, written_by_id, created_at)'
			. ' VALUES (:a, :f, :n, :main, :orig, :thumb, :name, :ending, :type, :w, :h, :loc, :scan, :by, NULL, :at)')
			->execute(['a' => $this->tenant->accountId(), 'f' => $fileId, 'n' => $number, 'main' => $stored['main'], 'orig' => $stored['original'],
				'thumb' => $stored['thumb'], 'name' => $c->name, 'ending' => $c->kind->ending, 'type' => $c->type, 'w' => $c->width, 'h' => $c->height,
				'loc' => $c->locationFound ? 1 : 0, 'scan' => $c->scanState, 'by' => $uploadedBy, 'at' => $at]);

		return (int) $this->pdo->lastInsertId();
		}

	public function currentVersion(int $fileId, int $versionId): void
		{
		$st = $this->pdo->prepare('UPDATE files SET current_version_id = :v WHERE account_id = :a AND id = :id');
		$st->execute(['a' => $this->tenant->accountId(), 'id' => $fileId, 'v' => $versionId]);

		if ($st->rowCount() !== 1)
			{
			throw new \RuntimeException('file ' . $fileId . ' could not take its current version');
			}
		}

	public function comment(string $kind, int $projectId, string $body, int $authorId, string $at): int
		{
		$this->pdo->prepare('INSERT INTO comments (account_id, kind, project_id, body, author_id, written_by_id, created_at)'
			. ' VALUES (:a, :k, :p, :b, :au, NULL, :at)')
			->execute(['a' => $this->tenant->accountId(), 'k' => $kind, 'p' => $projectId, 'b' => $body, 'au' => $authorId, 'at' => $at]);

		return (int) $this->pdo->lastInsertId();
		}

	/**
	 * @param array{database:string, prefix:string} $identity
	 */
	public function origin(string $keyPrefix, int $siteId, array $identity, int $ppId, string $planKey, int $by): void
		{
		$this->pdo->prepare(
			'INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at) VALUES (:a, :k, :v, :by, NOW())'
			. ' ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_id = VALUES(updated_by_id), updated_at = VALUES(updated_at)'
		)->execute(['a' => $this->tenant->accountId(), 'k' => $keyPrefix . $siteId, 'by' => $by, 'v' => json_encode([
			'database' => $identity['database'], 'prefix' => $identity['prefix'], 'pp' => $ppId, 'key' => $planKey, 'at' => gmdate('Y-m-d H:i:s'),
			], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
		}

	/**
	 * Earlier imports' settings rows of this database whose project or
	 * person is gone (removed for good, or their details removed): cleared
	 * when an import of it starts again, so the rows never pile up.
	 *
	 * @param list<int> $projectsHere @param list<int> $peopleHere what SiteFacts found still here
	 */
	public function clearGone(array $identity, array $projectsHere, array $peopleHere): int
		{
		$n  = 0;
		$st = $this->pdo->prepare('SELECT setting_key, setting_value FROM settings WHERE account_id = :a AND (setting_key LIKE :p OR setting_key LIKE :u)');
		$st->execute(['a' => $this->tenant->accountId(), 'p' => SiteFacts::KEY_PROJECT . '%', 'u' => SiteFacts::KEY_PERSON . '%']);
		$del = $this->pdo->prepare('DELETE FROM settings WHERE account_id = :a AND setting_key = :k');

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$key  = (string) $r['setting_key'];
			$v    = json_decode((string) $r['setting_value'], true);
			$proj = str_starts_with($key, SiteFacts::KEY_PROJECT);
			$id   = (int) substr($key, strlen($proj ? SiteFacts::KEY_PROJECT : SiteFacts::KEY_PERSON));

			if (!is_array($v) || !SiteFacts::sameSource(['database' => (string) ($v['database'] ?? ''), 'prefix' => (string) ($v['prefix'] ?? '')], $identity))
				{
				continue;
				}

			if (!in_array($id, $proj ? $projectsHere : $peopleHere, true))
				{
				$del->execute(['a' => $this->tenant->accountId(), 'k' => $key]);
				$n++;
				}
			}

		return $n;
		}
	}
