<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * C4: files and attachments. Design in C4-BUILDPLAN.md §2.
 *
 *   stored_files    one row per file on disk (random name, size, SHA-256).
 *                   No reference count: a stored file is removed when no
 *                   version points at it, found by query (§6)
 *   folders         a project's folders, inside each other to 15 levels
 *                   (F1 C); path '/12/45/' finds a subtree in one query
 *   files           one row per file a person sees; kind says where it
 *                   lives: 'project' (free-standing, Files page), 'item',
 *                   'comment', later module kinds
 *   file_versions   every upload of a file (Q3 B); the redrawn copy, the
 *                   untouched original and the thumbnail are stored files
 *   item_files      link: a file on an item
 *   comment_files   link: a file on a comment (discussion posts included)
 *   file_comments   link: a comment on a free-standing file (Q4 B)
 *   file_seen       "N new" on a free-standing file's comments
 *   file_links      no-login links (Q14 B); the code is stored as its
 *                   SHA-256 only, and gives one version (P-2 A)
 *   file_kinds      an admin's added kinds and switched-off starting kinds
 *
 * "A file belongs to exactly one thing", as comments (0008): files has
 * UNIQUE (id, kind); each link table holds kind with a CHECK naming its
 * own kind and a two-column key (file_id, kind) -> files (id, kind);
 * file_id is the link table's primary key. A 'project' file has no link
 * row; its project_id and folder_id are its place (CHECK: only a
 * 'project' file has a folder or closes its comments).
 *
 * Also held by the database (beyond the plan's §2):
 *   - files (current_version_id, id) -> file_versions (id, file_id): a
 *     file's current version is one of its own;
 *   - file_links (version_id, file_id) -> file_versions (id, file_id): a
 *     link's version belongs to the link's file;
 *   - folders.depth 1 to 15.
 *
 * Keys: RESTRICT for everything pointing at a thing or a person, so a
 * purge that misses a step fails. CASCADE only where the row means nothing
 * alone: versions with their file, link rows with their file or comment,
 * seen rows and no-login links with their file.
 *
 * The circle files -> file_versions -> files: removing a file means
 * setting current_version_id to NULL first (FilePurger, Part 3), then
 * deleting the file, which takes its versions with it.
 *
 * Needs a server that enforces CHECK (Platform::checkProblem()).
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): a new table
 * left empty is dropped and made again; one holding rows stops the run.
 */
return new class
	{
	/** New tables, children first (the order they are dropped in). */
	private const TABLES = [
		'file_kinds', 'file_links', 'file_seen', 'file_comments',
		'comment_files', 'item_files', 'file_versions', 'files', 'folders',
		'stored_files',
	];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		$problem = $schema->platform()->checkProblem();

		if ($problem !== null)
			{
			throw new \RuntimeException($problem);
			}

		// ------------------------------------------- re-run after a failure
		foreach (self::TABLES as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("Table {$table} already exists and holds {$n} row(s); migration 0009 will not replace it.");
				}
			}

		if ($this->foreignKeyExists($pdo, 'files', 'fk_files_current_version'))
			{
			// files -> file_versions must go before file_versions can.
			$schema->statement('ALTER TABLE `files` DROP FOREIGN KEY `fk_files_current_version`');
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		// ------------------------------------------------- stored_files
		$schema->create('stored_files', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('storage_name', 32);
			$t->bigint('size');
			$t->binary('sha256', 32);
			$t->datetime('created_at', nullable: false);

			$t->unique(['storage_name']);
			// Q10 B: the account's total is read from this index alone.
			$t->index(['account_id', 'size'], 'idx_stored_files_total');
			});

		// ------------------------------------------------------- folders
		$schema->create('folders', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('project_id');
			$t->bigint('parent_id', nullable: true);
			$t->generated('parent_key', 'BIGINT UNSIGNED', 'IFNULL(`parent_id`, 0)');
			$t->string('name', 100);
			$t->string('path', 400);
			$t->tinyint('depth');
			$t->bigint('author_id');
			$t->datetime('deleted_at');
			$t->bigint('deleted_by_id', nullable: true);
			$t->timestamps();

			$t->unique(['account_id', 'project_id', 'parent_key', 'name'], 'uq_folders_name');
			$t->index(['account_id', 'project_id', 'path'], 'idx_folders_path');
			$t->index(['project_id']);
			$t->index(['parent_id']);

			$t->foreign('project_id', 'projects', onDelete: 'RESTRICT');
			$t->foreign('parent_id', 'folders', onDelete: 'RESTRICT');
			$t->foreign('author_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('deleted_by_id', 'users', onDelete: 'SET NULL');
			$t->check('chk_folders_depth', '`depth` BETWEEN 1 AND 15');
			});

		// --------------------------------------------------------- files
		$schema->create('files', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('kind', 40);
			$t->bigint('project_id');
			$t->bigint('folder_id', nullable: true);
			$t->string('name', 255);
			$t->bigint('current_version_id', nullable: true);
			$t->bigint('author_id');
			$t->bigint('written_by_id', nullable: true);
			$t->datetime('comments_closed_at');
			$t->bigint('comments_closed_by_id', nullable: true);
			$t->datetime('deleted_at');
			$t->bigint('deleted_by_id', nullable: true);
			$t->timestamps();

			$t->unique(['id', 'kind']);
			$t->index(['account_id', 'project_id', 'folder_id', 'deleted_at', 'name'], 'idx_files_list');
			$t->index(['account_id', 'author_id']);
			$t->index(['project_id']);
			$t->index(['folder_id']);
			$t->index(['current_version_id', 'id'], 'idx_files_current_version');

			$t->foreign('project_id', 'projects', onDelete: 'RESTRICT');
			$t->foreign('folder_id', 'folders', onDelete: 'RESTRICT');
			$t->foreign('author_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('written_by_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('comments_closed_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('deleted_by_id', 'users', onDelete: 'SET NULL');
			$t->check('chk_files_folder', "`kind` = 'project' OR `folder_id` IS NULL");
			$t->check('chk_files_closing', "`kind` = 'project' OR `comments_closed_at` IS NULL");
			});

		// ------------------------------------------------- file_versions
		$schema->create('file_versions', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('file_id');
			$t->int('number');
			$t->bigint('stored_file_id');
			$t->bigint('original_stored_file_id', nullable: true);
			$t->bigint('thumb_stored_file_id', nullable: true);
			$t->string('uploaded_name', 255);
			$t->string('ending', 20);
			$t->string('content_type', 100);
			$t->int('width', nullable: true);
			$t->int('height', nullable: true);
			$t->bool('location_found');
			$t->enum('scan_state', ['none', 'pending', 'clean'], 'none');
			$t->bigint('uploaded_by_id');
			$t->bigint('written_by_id', nullable: true);
			$t->datetime('created_at', nullable: false);

			$t->unique(['file_id', 'number']);
			$t->unique(['id', 'file_id']);
			$t->index(['account_id', 'scan_state'], 'idx_file_versions_scan');
			$t->index(['stored_file_id']);
			$t->index(['original_stored_file_id']);
			$t->index(['thumb_stored_file_id']);

			$t->foreign('file_id', 'files', onDelete: 'CASCADE');
			$t->foreign('stored_file_id', 'stored_files', onDelete: 'RESTRICT');
			$t->foreign('original_stored_file_id', 'stored_files', onDelete: 'RESTRICT');
			$t->foreign('thumb_stored_file_id', 'stored_files', onDelete: 'RESTRICT');
			$t->foreign('uploaded_by_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('written_by_id', 'users', onDelete: 'RESTRICT');
			$t->check('chk_file_versions_number', '`number` >= 1');
			});

		// files -> file_versions, now that both exist. Two columns, so the
		// current version must be one of this file's own.
		$schema->statement(
			'ALTER TABLE `files` ADD CONSTRAINT `fk_files_current_version`
			   FOREIGN KEY (`current_version_id`, `id`) REFERENCES `file_versions` (`id`, `file_id`) ON DELETE RESTRICT'
		);

		// ---------------------------------------------- link tables (D4)
		foreach ([
			'item_files'    => ['item_id', 'items', 'item'],
			'comment_files' => ['comment_id', 'comments', 'comment'],
			] as $table => [$col, $ref, $kind])
			{
			$schema->create($table, function (Blueprint $t) use ($table, $col, $ref, $kind): void
				{
				$t->tenant();
				$t->bigint('file_id');
				$t->string('kind', 40);
				$t->bigint($col);

				$t->primary(['file_id']);
				$t->index(['account_id', $col, 'file_id']);
				$t->index(['file_id', 'kind']);
				$t->index([$col]);

				$t->foreignMany(['file_id', 'kind'], 'files', ['id', 'kind'], 'CASCADE', "fk_{$table}_file");
				$t->foreign($col, $ref, onDelete: 'RESTRICT');
				$t->check("chk_{$table}_kind", "`kind` = '{$kind}'");
				});
			}

		// ------------------------------------ comments on free-standing files
		$schema->create('file_comments', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('comment_id');
			$t->string('kind', 40);
			$t->bigint('file_id');

			$t->primary(['comment_id']);
			$t->index(['account_id', 'file_id', 'comment_id']);
			$t->index(['comment_id', 'kind']);
			$t->index(['file_id']);

			$t->foreignMany(['comment_id', 'kind'], 'comments', ['id', 'kind'], 'CASCADE', 'fk_file_comments_comment');
			$t->foreign('file_id', 'files', onDelete: 'RESTRICT');
			$t->check('chk_file_comments_kind', "`kind` = 'file'");
			});

		$schema->create('file_seen', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('user_id');
			$t->bigint('file_id');
			$t->datetime('seen_at', nullable: false);

			$t->primary(['user_id', 'file_id']);
			$t->index(['account_id', 'user_id']);
			$t->index(['file_id']);

			$t->foreign('file_id', 'files', onDelete: 'CASCADE');
			$t->foreign('user_id', 'users', onDelete: 'RESTRICT');
			});

		// ---------------------------------------------- no-login links
		$schema->create('file_links', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('file_id');
			$t->bigint('version_id');
			$t->binary('code_hash', 32);
			$t->bigint('created_by_id');
			$t->datetime('created_at', nullable: false);
			$t->datetime('expires_at', nullable: false);
			$t->datetime('withdrawn_at');
			$t->bigint('withdrawn_by_id', nullable: true);
			$t->int('use_count', default: 0);
			$t->datetime('last_used_at');

			$t->unique(['code_hash']);
			$t->index(['account_id', 'file_id']);
			$t->index(['file_id']);
			$t->index(['version_id', 'file_id']);

			$t->foreign('file_id', 'files', onDelete: 'CASCADE');
			$t->foreignMany(['version_id', 'file_id'], 'file_versions', ['id', 'file_id'], 'CASCADE', 'fk_file_links_version');
			$t->foreign('created_by_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('withdrawn_by_id', 'users', onDelete: 'SET NULL');
			});

		// ------------------------------------------------- added kinds
		// kind_key: an ending ('exe', lower case) or a warning case the
		// content check finds ('case:office-macros', 'case:rtf-objects').
		$schema->create('file_kinds', function (Blueprint $t): void
			{
			$t->tenant();
			$t->string('kind_key', 40);
			$t->enum('state', ['added', 'off']);
			$t->bigint('changed_by_id');
			$t->datetime('changed_at', nullable: false);

			$t->primary(['account_id', 'kind_key']);

			$t->foreign('changed_by_id', 'users', onDelete: 'RESTRICT');
			});
		}

	/**
	 * Back to 0008's shape. Refuses while any file or folder exists.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		foreach (['stored_files', 'files', 'folders'] as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("{$table} holds {$n} row(s); rolling back 0009 would lose them.");
				}
			}

		if ($this->foreignKeyExists($pdo, 'files', 'fk_files_current_version'))
			{
			$schema->statement('ALTER TABLE `files` DROP FOREIGN KEY `fk_files_current_version`');
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}
		}

	/** Rows in $table; 0 when the table does not exist. */
	private function rowsIn(\PDO $pdo, string $table): int
		{
		$exists = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
		);
		$exists->execute(['t' => $table]);

		if ((int) $exists->fetchColumn() === 0)
			{
			return 0;
			}

		return (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
		}

	private function foreignKeyExists(\PDO $pdo, string $table, string $name): bool
		{
		$stmt = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
			  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = :n'
		);
		$stmt->execute(['t' => $table, 'n' => $name]);

		return (int) $stmt->fetchColumn() > 0;
		}
	};
