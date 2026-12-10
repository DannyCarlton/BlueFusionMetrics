<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use Bfm\Core\Text\Markdown;
use PDO;

/**
 * The core's six searchable kinds (C7 Q1 A; C7-BUILDPLAN.md section 4),
 * each read straight from its own tables. SearchKinds::core() registers
 * them; SearchKinds says what a reader returns.
 *
 *   kind        title          text                   shown as   needs
 *   project     name           description            itself     -
 *   item        title          notes                  itself     item.view
 *   discussion  title          opening post           itself     comment.view
 *   comment     its thing's    body                   its thing  comment.view + the thing's
 *   file        name           none in C7 (Q2 A)      itself     file.view + where it sits
 *   folder      name           none                   itself     file.view
 *
 * An opening post is searched with its discussion and is not a comment of
 * its own here. A comment or attached file on a module's row (M1 Part 10b
 * step 20b) is read through the module kind's link tables, which
 * SearchKinds::addModule() names: shown under its row, needing what the
 * row's page needs, in the bin with the row. A comment or attached file on
 * any other kind the core does not know is left out, not guessed at.
 *
 * "In the bin" follows the place: a comment on an item in the bin is in
 * the bin; a file in a folder whose parent folder is in the bin is too.
 * Items copy their bin and done marks down to the items beneath them
 * (C2), so an item's own marks are enough.
 *
 * NOT TENANT-SCOPED as a class, but every query names the account.
 */
final class CoreSearchKinds
	{
	/**
	 * Comment kind => [link table, link column, thing table, title column, thing's view].
	 * Mirrors CommentKinds::core(); readers cannot reach that registry
	 * (it holds the services' closures), so the three are named here and
	 * c7-selftest checks the two lists agree.
	 */
	public const COMMENT_PLACES = [
		'item'       => ['item_comments', 'item_id', 'items', 'title', 'item.view'],
		'discussion' => ['discussion_comments', 'discussion_id', 'discussions', 'title', 'comment.view'],
		'file'       => ['file_comments', 'file_id', 'files', 'name', 'file.view'],
		];

	/** The core's kinds, in the order registered (SearchSweep::markKinds reads it: module kinds come after these). */
	public const KINDS = ['project', 'item', 'discussion', 'comment', 'file', 'folder'];

	public static function register(SearchKinds $kinds): void
		{
		// The comment and file readers are handed the registry, for comments
		// and files on module rows (M1 Part 10b step 20b).
		$comments   = static fn (PDO $pdo, int $accountId, array $ids): array => self::comments($pdo, $accountId, $ids, $kinds);
		$files      = static fn (PDO $pdo, int $accountId, array $ids): array => self::files($pdo, $accountId, $ids, $kinds);
		$placeFiles = static fn (PDO $pdo, int $accountId, array $ids): array => self::placeFiles($pdo, $accountId, $ids, $kinds);

		$kinds->add('project', 'project', self::projects(...), self::after('projects'), null, 'projects', 'id', self::placeProjects(...));
		$kinds->add('item', 'item', self::items(...), self::after('items'), self::underItems(...), 'items', 'project_id', self::placeItems(...));
		$kinds->add('discussion', 'discussion', self::discussions(...), self::after('discussions'), self::underDiscussions(...), 'discussions', 'project_id', self::placeDiscussions(...));
		$kinds->add('comment', 'comment', $comments, self::after('comments'), self::underComments(...), 'comments', 'project_id', self::placeComments(...));
		$kinds->add('file', 'file', $files, self::after('files'), self::underFiles(...), 'files', 'project_id', $placeFiles);
		$kinds->add('folder', 'folder', self::folders(...), self::after('folders'), self::underFolders(...), 'folders', 'project_id', self::placeFolders(...));
		}

	// ---------------------------------------------- where things open (Part 3)

	/** @param list<int> $ids @return array<int, array{url:string, under:?string}> */
	public static function placeProjects(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo, 'SELECT id FROM projects WHERE account_id = ? AND id IN (%s)', $accountId, $ids) as $r)
			{
			$out[(int) $r['id']] = ['url' => '/projects/' . (int) $r['id'], 'under' => null];
			}

		return $out;
		}

	/**
	 * An item, and the item above it ("under “Unit 3”").
	 *
	 * @param list<int> $ids
	 * @return array<int, array{url:string, under:?string}>
	 */
	public static function placeItems(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo,
			'SELECT i.id, i.project_id, p.title AS parent FROM items i
			   LEFT JOIN items p ON p.id = i.parent_id AND p.account_id = i.account_id
			  WHERE i.account_id = ? AND i.id IN (%s)', $accountId, $ids) as $r)
			{
			$out[(int) $r['id']] = [
				'url'   => '/projects/' . (int) $r['project_id'] . '/items/' . (int) $r['id'],
				'under' => $r['parent'] === null ? null : 'under “' . $r['parent'] . '”',
				];
			}

		return $out;
		}

	/** @param list<int> $ids @return array<int, array{url:string, under:?string}> */
	public static function placeDiscussions(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo, 'SELECT id, project_id FROM discussions WHERE account_id = ? AND id IN (%s)', $accountId, $ids) as $r)
			{
			$out[(int) $r['id']] = ['url' => '/projects/' . (int) $r['project_id'] . '/discussions/' . (int) $r['id'], 'under' => null];
			}

		return $out;
		}

	/**
	 * A comment opens at its place in its thread (/comments/{id} redirects
	 * there). Results show comments under their thing, so no "under".
	 *
	 * @param list<int> $ids
	 * @return array<int, array{url:string, under:?string}>
	 */
	public static function placeComments(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo, 'SELECT id, project_id FROM comments WHERE account_id = ? AND id IN (%s)', $accountId, $ids) as $r)
			{
			$out[(int) $r['id']] = ['url' => '/projects/' . (int) $r['project_id'] . '/comments/' . (int) $r['id'], 'under' => null];
			}

		return $out;
		}

	/**
	 * A free-standing file opens on its own page ("in “Photos”" when it is
	 * in a folder). An attached file opens where it is attached: its item's
	 * page ("on “Essay draft”"), a module row's page ("on “Lesson 3”"), or
	 * its comment ("in a comment on “Essay draft”").
	 *
	 * @param list<int> $ids
	 * @return array<int, array{url:string, under:?string}>
	 */
	public static function placeFiles(PDO $pdo, int $accountId, array $ids, ?SearchKinds $kinds = null): array
		{
		$rows = self::rows($pdo,
			'SELECT f.id, f.kind, f.project_id, fo.name AS folder FROM files f
			   LEFT JOIN folders fo ON fo.id = f.folder_id AND fo.account_id = f.account_id
			  WHERE f.account_id = ? AND f.id IN (%s)', $accountId, $ids);

		$byKind = ['item' => [], 'comment' => []];

		foreach ($rows as $r)
			{
			if (isset($byKind[$r['kind']]))
				{
				$byKind[$r['kind']][] = (int) $r['id'];
				}
			}

		$onItem = [];

		foreach (self::rows($pdo,
			'SELECT l.file_id, i.id, i.title FROM item_files l JOIN items i ON i.id = l.item_id AND i.account_id = l.account_id
			  WHERE l.account_id = ? AND l.file_id IN (%s)', $accountId, $byKind['item']) as $r)
			{
			$onItem[(int) $r['file_id']] = $r;
			}

		$onComment = [];

		foreach (self::rows($pdo,
			'SELECT l.file_id, c.id, c.kind FROM comment_files l JOIN comments c ON c.id = l.comment_id AND c.account_id = l.account_id
			  WHERE l.account_id = ? AND l.file_id IN (%s)', $accountId, $byKind['comment']) as $r)
			{
			$onComment[(int) $r['file_id']] = $r;
			}

		$commentPlaces = self::commentPlaces($pdo, $accountId, array_values($onComment), $kinds);
		$onModule      = self::onModuleRows($pdo, $accountId, $rows, $kinds);
		$out           = [];

		foreach ($rows as $r)
			{
			$id  = (int) $r['id'];
			$pid = (int) $r['project_id'];

			if (isset($onModule[$id]))
				{
				$m        = $onModule[$id];
				$out[$id] = ['url' => $m['url'], 'under' => 'on “' . $m['title'] . '”'];
				}
			elseif ($r['kind'] === 'project')
				{
				$out[$id] = ['url' => '/projects/' . $pid . '/files/' . $id, 'under' => $r['folder'] === null ? null : 'in “' . $r['folder'] . '”'];
				}
			elseif ($r['kind'] === 'item' && isset($onItem[$id]))
				{
				$out[$id] = ['url' => '/projects/' . $pid . '/items/' . (int) $onItem[$id]['id'], 'under' => 'on “' . $onItem[$id]['title'] . '”'];
				}
			elseif ($r['kind'] === 'comment' && isset($onComment[$id]))
				{
				$cid   = (int) $onComment[$id]['id'];
				$title = $commentPlaces[$cid]['title'] ?? null;
				$out[$id] = ['url' => '/projects/' . $pid . '/comments/' . $cid, 'under' => 'in one of the ' . bfm_label('comment', true, true, (int) $pid)
					. ($title === null ? '' : ' on “' . $title . '”')];
				}
			}

		return $out;
		}

	/** @param list<int> $ids @return array<int, array{url:string, under:?string}> */
	public static function placeFolders(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo,
			'SELECT f.id, f.project_id, p.name AS parent FROM folders f
			   LEFT JOIN folders p ON p.id = f.parent_id AND p.account_id = f.account_id
			  WHERE f.account_id = ? AND f.id IN (%s)', $accountId, $ids) as $r)
			{
			$out[(int) $r['id']] = [
				'url'   => '/projects/' . (int) $r['project_id'] . '/files/folders/' . (int) $r['id'],
				'under' => $r['parent'] === null ? null : 'in “' . $r['parent'] . '”',
				];
			}

		return $out;
		}

	// ------------------------------------------------- what sits under (Part 2)

	/**
	 * An item's sub-items (one level; the sweep walks down), its comments
	 * and its attached files.
	 *
	 * @param list<int> $ids
	 * @return array<string, list<int>>
	 */
	public static function underItems(PDO $pdo, int $accountId, array $ids): array
		{
		return [
			'item'    => self::ids($pdo, 'SELECT id FROM items WHERE account_id = ? AND parent_id IN (%s)', $accountId, $ids),
			'comment' => self::ids($pdo, 'SELECT comment_id FROM item_comments WHERE account_id = ? AND item_id IN (%s)', $accountId, $ids),
			'file'    => self::ids($pdo, 'SELECT file_id FROM item_files WHERE account_id = ? AND item_id IN (%s)', $accountId, $ids),
			];
		}

	/**
	 * A discussion's comments (its opening post among them; the comment
	 * reader leaves that one out).
	 *
	 * @param list<int> $ids
	 * @return array<string, list<int>>
	 */
	public static function underDiscussions(PDO $pdo, int $accountId, array $ids): array
		{
		return ['comment' => self::ids($pdo, 'SELECT comment_id FROM discussion_comments WHERE account_id = ? AND discussion_id IN (%s)', $accountId, $ids)];
		}

	/**
	 * The files on a comment.
	 *
	 * @param list<int> $ids
	 * @return array<string, list<int>>
	 */
	public static function underComments(PDO $pdo, int $accountId, array $ids): array
		{
		return ['file' => self::ids($pdo, 'SELECT file_id FROM comment_files WHERE account_id = ? AND comment_id IN (%s)', $accountId, $ids)];
		}

	/**
	 * The comments on a free-standing file.
	 *
	 * @param list<int> $ids
	 * @return array<string, list<int>>
	 */
	public static function underFiles(PDO $pdo, int $accountId, array $ids): array
		{
		return ['comment' => self::ids($pdo, 'SELECT comment_id FROM file_comments WHERE account_id = ? AND file_id IN (%s)', $accountId, $ids)];
		}

	/**
	 * A folder's folders (one level) and the files in it.
	 *
	 * @param list<int> $ids
	 * @return array<string, list<int>>
	 */
	public static function underFolders(PDO $pdo, int $accountId, array $ids): array
		{
		return [
			'folder' => self::ids($pdo, 'SELECT id FROM folders WHERE account_id = ? AND parent_id IN (%s)', $accountId, $ids),
			'file'   => self::ids($pdo, 'SELECT id FROM files WHERE account_id = ? AND folder_id IN (%s)', $accountId, $ids),
			];
		}

	// ------------------------------------------------------------ readers

	/** @param list<int> $ids @return array<int, array<string,mixed>> */
	public static function projects(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo,
			'SELECT id, name, description, created_by_id, deleted_at, COALESCE(updated_at, created_at) AS changed
			   FROM projects WHERE account_id = ? AND id IN (%s)', $accountId, $ids) as $r)
			{
			$id = (int) $r['id'];
			$out[$id] = self::doc('project', $id, $id, [], $r['created_by_id'], (string) $r['name'], true,
				Markdown::toSearchText((string) ($r['description'] ?? '')), false, $r['deleted_at'] !== null, (string) $r['changed']);
			}

		return $out;
		}

	/** @param list<int> $ids @return array<int, array<string,mixed>> */
	public static function items(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo,
			'SELECT id, project_id, title, notes, created_by_id, completed_at, deleted_at, COALESCE(updated_at, created_at) AS changed
			   FROM items WHERE account_id = ? AND id IN (%s)', $accountId, $ids) as $r)
			{
			$id = (int) $r['id'];
			$out[$id] = self::doc('item', $id, (int) $r['project_id'], ['item.view'], $r['created_by_id'], (string) $r['title'], true,
				Markdown::toSearchText((string) ($r['notes'] ?? '')), $r['completed_at'] !== null, $r['deleted_at'] !== null, (string) $r['changed']);
			}

		return $out;
		}

	/** @param list<int> $ids @return array<int, array<string,mixed>> */
	public static function discussions(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo,
			'SELECT d.id, d.project_id, d.title, d.deleted_at, c.body, c.author_id,
			        GREATEST(COALESCE(d.updated_at, d.created_at), COALESCE(c.edited_at, c.created_at, d.created_at)) AS changed
			   FROM discussions d
			   LEFT JOIN comments c ON c.id = d.opening_comment_id AND c.account_id = d.account_id
			  WHERE d.account_id = ? AND d.id IN (%s)', $accountId, $ids) as $r)
			{
			$id = (int) $r['id'];
			$out[$id] = self::doc('discussion', $id, (int) $r['project_id'], ['comment.view'], $r['author_id'], (string) $r['title'], true,
				Markdown::toSearchText((string) ($r['body'] ?? '')), false, $r['deleted_at'] !== null, (string) $r['changed']);
			}

		return $out;
		}

	/** @param list<int> $ids @return array<int, array<string,mixed>> */
	public static function comments(PDO $pdo, int $accountId, array $ids, ?SearchKinds $kinds = null): array
		{
		$rows = self::rows($pdo,
			'SELECT c.id, c.kind, c.project_id, c.body, c.author_id, c.deleted_at,
			        COALESCE(c.edited_at, c.updated_at, c.created_at) AS changed
			   FROM comments c
			  WHERE c.account_id = ? AND c.id IN (%s)
			    AND NOT EXISTS (SELECT 1 FROM discussions d WHERE d.opening_comment_id = c.id)', $accountId, $ids);

		$places = self::commentPlaces($pdo, $accountId, $rows, $kinds);
		$out    = [];

		foreach ($rows as $r)
			{
			$id = (int) $r['id'];
			$p  = $places[$id] ?? null;

			if ($p === null)
				{
				continue;
				}

			$out[$id] = self::doc('comment', $id, (int) $r['project_id'], array_merge(['comment.view'], $p['needs']), $r['author_id'],
				$p['title'], false, Markdown::toSearchText((string) $r['body']), $p['done'],
				$r['deleted_at'] !== null || $p['inBin'], (string) $r['changed'], $p['kind'], $p['id']);
			}

		return $out;
		}

	/** @param list<int> $ids @return array<int, array<string,mixed>> */
	public static function files(PDO $pdo, int $accountId, array $ids, ?SearchKinds $kinds = null): array
		{
		$rows = self::rows($pdo,
			'SELECT id, kind, project_id, folder_id, name, author_id, deleted_at, COALESCE(updated_at, created_at) AS changed
			   FROM files WHERE account_id = ? AND id IN (%s)', $accountId, $ids);

		$binnedFolders = self::binnedFolders($pdo, $accountId, array_values(array_filter(array_map(
			static fn (array $r): ?int => $r['folder_id'] === null ? null : (int) $r['folder_id'], $rows))));

		// Attached files: their item, or their comment and its thing.
		$byKind = ['item' => [], 'comment' => []];

		foreach ($rows as $r)
			{
			if (isset($byKind[$r['kind']]))
				{
				$byKind[$r['kind']][] = (int) $r['id'];
				}
			}

		$onItem = [];

		foreach (self::rows($pdo,
			'SELECT l.file_id, i.completed_at, i.deleted_at FROM item_files l JOIN items i ON i.id = l.item_id AND i.account_id = l.account_id
			  WHERE l.account_id = ? AND l.file_id IN (%s)', $accountId, $byKind['item']) as $r)
			{
			$onItem[(int) $r['file_id']] = ['needs' => ['item.view'], 'done' => $r['completed_at'] !== null, 'inBin' => $r['deleted_at'] !== null];
			}

		$onComment  = [];
		$commentRow = [];

		foreach (self::rows($pdo,
			'SELECT l.file_id, c.id, c.kind, c.deleted_at FROM comment_files l JOIN comments c ON c.id = l.comment_id AND c.account_id = l.account_id
			  WHERE l.account_id = ? AND l.file_id IN (%s)', $accountId, $byKind['comment']) as $r)
			{
			$commentRow[(int) $r['file_id']] = $r;
			}

		$commentPlaces = self::commentPlaces($pdo, $accountId, array_values($commentRow), $kinds);
		$onModule      = self::onModuleRows($pdo, $accountId, $rows, $kinds);

		foreach ($commentRow as $fileId => $c)
			{
			$p = $commentPlaces[(int) $c['id']] ?? null;

			if ($p !== null)
				{
				$onComment[$fileId] = [
					'needs' => array_merge(['comment.view'], $p['needs']),
					'done'  => $p['done'],
					'inBin' => $c['deleted_at'] !== null || $p['inBin'],
					];
				}
			}

		$out = [];

		foreach ($rows as $r)
			{
			$id    = (int) $r['id'];
			$place = match ((string) $r['kind'])
				{
				'project' => ['needs' => [], 'done' => false, 'inBin' => $r['folder_id'] !== null && isset($binnedFolders[(int) $r['folder_id']])],
				'item'    => $onItem[$id] ?? null,
				'comment' => $onComment[$id] ?? null,
				default   => $onModule[$id] ?? null,
				};

			if ($place === null)
				{
				continue;
				}

			$out[$id] = self::doc('file', $id, (int) $r['project_id'], array_merge(['file.view'], $place['needs']), $r['author_id'],
				(string) $r['name'], true, '', $place['done'], $r['deleted_at'] !== null || $place['inBin'], (string) $r['changed']);
			}

		return $out;
		}

	/** @param list<int> $ids @return array<int, array<string,mixed>> */
	public static function folders(PDO $pdo, int $accountId, array $ids): array
		{
		$binned = self::binnedFolders($pdo, $accountId, $ids);
		$out    = [];

		foreach (self::rows($pdo,
			'SELECT id, project_id, name, author_id, COALESCE(updated_at, created_at) AS changed
			   FROM folders WHERE account_id = ? AND id IN (%s)', $accountId, $ids) as $r)
			{
			$id = (int) $r['id'];
			$out[$id] = self::doc('folder', $id, (int) $r['project_id'], ['file.view'], $r['author_id'], (string) $r['name'], true,
				'', false, isset($binned[$id]), (string) $r['changed']);
			}

		return $out;
		}

	// ------------------------------------------------------------ helpers

	/** The rebuild's "next ids" for a kind kept in one table. */
	private static function after(string $table): \Closure
		{
		return static function (PDO $pdo, int $accountId, int $afterId, int $limit) use ($table): array
			{
			$s = $pdo->prepare("SELECT id FROM `{$table}` WHERE account_id = ? AND id > ? ORDER BY id LIMIT " . max(1, min(5000, $limit)));
			$s->execute([$accountId, $afterId]);

			return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
			};
		}

	/**
	 * Where each comment sits: its thing's kind, id and title, what that
	 * thing needs, and its done and bin marks. Rows need id and kind. A
	 * comment on a module row (M1 Part 10b step 20b) through the module
	 * kind's link table: its row's `shows` (or #<id>), what the row's page
	 * needs, never done, in the bin with the row.
	 *
	 * @param list<array<string,mixed>> $comments
	 * @return array<int, array{kind:string, id:int, title:string, needs:list<string>, done:bool, inBin:bool}>
	 */
	private static function commentPlaces(PDO $pdo, int $accountId, array $comments, ?SearchKinds $kinds = null): array
		{
		$byKind   = [];
		$byModule = [];

		foreach ($comments as $c)
			{
			if (isset(self::COMMENT_PLACES[$c['kind']]))
				{
				$byKind[$c['kind']][] = (int) $c['id'];
				}
			elseif (($kinds?->moduleOf((string) $c['kind'])['comments'] ?? null) !== null)
				{
				$byModule[(string) $c['kind']][] = (int) $c['id'];
				}
			}

		$out = [];

		foreach ($byModule as $kind => $ids)
			{
			$m = $kinds->moduleOf($kind);

			foreach (self::moduleRows($pdo, $accountId, $m, (string) $m['comments'], 'comment_id', $ids) as $own => $r)
				{
				$out[$own] = ['kind' => $kind, 'id' => $r['id'], 'title' => $r['title'], 'needs' => $m['needs'], 'done' => false,
					'inBin' => $r['inBin']];
				}
			}

		foreach ($byKind as $kind => $ids)
			{
			[$link, $col, $table, $titleCol, $view] = self::COMMENT_PLACES[$kind];

			$extra = match ($kind)
				{
				'item'  => ', t.completed_at AS done_at, NULL AS folder_id',
				'file'  => ', NULL AS done_at, t.folder_id',
				default => ', NULL AS done_at, NULL AS folder_id',
				};

			$rows = self::rows($pdo,
				"SELECT l.comment_id, t.id, t.`{$titleCol}` AS title, t.deleted_at{$extra}
				   FROM `{$link}` l JOIN `{$table}` t ON t.id = l.`{$col}` AND t.account_id = l.account_id
				  WHERE l.account_id = ? AND l.comment_id IN (%s)", $accountId, $ids);

			$binned = self::binnedFolders($pdo, $accountId, array_values(array_filter(array_map(
				static fn (array $r): ?int => $r['folder_id'] === null ? null : (int) $r['folder_id'], $rows))));

			foreach ($rows as $r)
				{
				$out[(int) $r['comment_id']] = [
					'kind'  => $kind,
					'id'    => (int) $r['id'],
					'title' => (string) $r['title'],
					'needs' => [$view],
					'done'  => $r['done_at'] !== null,
					'inBin' => $r['deleted_at'] !== null || ($r['folder_id'] !== null && isset($binned[(int) $r['folder_id']])),
					];
				}
			}

		return $out;
		}

	/**
	 * Files attached to module rows (M1 Part 10b step 20b), among file rows
	 * (id, kind): file id => the row's kind, id, title, page, needs, done
	 * (never) and bin mark. Only kinds SearchKinds describes as a module's
	 * with a file link table.
	 *
	 * @param list<array<string,mixed>> $files
	 * @return array<int, array{kind:string, id:int, title:string, url:string, needs:list<string>, done:bool, inBin:bool}>
	 */
	private static function onModuleRows(PDO $pdo, int $accountId, array $files, ?SearchKinds $kinds): array
		{
		if ($kinds === null)
			{
			return [];
			}

		$byKind = [];

		foreach ($files as $f)
			{
			$kind = (string) $f['kind'];

			if (!in_array($kind, ['project', 'item', 'comment'], true) && ($kinds->moduleOf($kind)['files'] ?? null) !== null)
				{
				$byKind[$kind][] = (int) $f['id'];
				}
			}

		$out = [];

		foreach ($byKind as $kind => $ids)
			{
			$m = $kinds->moduleOf($kind);

			foreach (self::moduleRows($pdo, $accountId, $m, (string) $m['files'], 'file_id', $ids) as $own => $r)
				{
				$out[$own] = ['kind' => $kind, 'id' => $r['id'], 'title' => $r['title'], 'url' => ($m['href'])($r['projectId'], $r['id']),
					'needs' => $m['needs'], 'done' => false, 'inBin' => $r['inBin']];
				}
			}

		return $out;
		}

	/**
	 * The module rows a link table ties these comments or files to: own id
	 * => the row's id, project, title (its `shows`, or #<id>) and bin mark.
	 * A row with no project is not one (P10b-Q1 A). Names come from
	 * SearchKinds::addModule(), which checked them.
	 *
	 * @param array{table:string, title:?string} $m
	 * @param list<int> $ids
	 * @return array<int, array{id:int, projectId:int, title:string, inBin:bool}>
	 */
	private static function moduleRows(PDO $pdo, int $accountId, array $m, string $link, string $own, array $ids): array
		{
		$title = $m['title'] === null ? 'NULL' : 't.`' . $m['title'] . '`';
		$out   = [];

		foreach (self::rows($pdo,
			"SELECT l.`{$own}` AS own, t.id, l.row_id, {$title} AS title, t.deleted_at, c.project_id
			   FROM `{$link}` l JOIN `{$m['table']}` t ON t.id = l.row_id AND t.account_id = l.account_id
			   JOIN " . ($own === 'comment_id' ? 'comments' : 'files') /* word: table names */ . " c ON c.id = l.`{$own}` AND c.account_id = l.account_id
			  WHERE l.account_id = ? AND l.`{$own}` IN (%s)", $accountId, $ids) as $r)
			{
			$id = (int) $r['id'];

			$out[(int) $r['own']] = [
				'id'        => $id,
				'projectId' => (int) $r['project_id'],
				'title'     => $r['title'] === null || (string) $r['title'] === '' ? '#' . $id : (string) $r['title'],
				'inBin'     => $r['deleted_at'] !== null,
				];
			}

		return $out;
		}

	/**
	 * Of these folders, the ones in the bin, themselves or through a folder
	 * above them (a folder's path lists the folders above it and itself:
	 * '/12/45/').
	 *
	 * @param list<int> $ids
	 * @return array<int,true>
	 */
	private static function binnedFolders(PDO $pdo, int $accountId, array $ids): array
		{
		$out = [];

		foreach (self::rows($pdo,
			"SELECT f.id FROM folders f
			  WHERE f.account_id = ? AND f.id IN (%s)
			    AND (f.deleted_at IS NOT NULL OR EXISTS (
			          SELECT 1 FROM folders a
			           WHERE a.account_id = f.account_id AND a.project_id = f.project_id AND a.deleted_at IS NOT NULL
			             AND f.path LIKE CONCAT('%%/', a.id, '/%%')))", $accountId, array_values(array_unique($ids))) as $r)
			{
			$out[(int) $r['id']] = true;
			}

		return $out;
		}

	/**
	 * The first column of rows(), as numbers.
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 */
	private static function ids(PDO $pdo, string $sql, int $accountId, array $ids): array
		{
		return array_map(static fn (array $r): int => (int) reset($r), self::rows($pdo, $sql, $accountId, $ids));
		}

	/**
	 * Runs $sql with the account and an IN list of ids (%s in $sql). No
	 * ids: no rows, no query.
	 *
	 * @param list<int> $ids
	 * @return list<array<string,mixed>>
	 */
	private static function rows(PDO $pdo, string $sql, int $accountId, array $ids): array
		{
		$ids = array_values(array_unique(array_map('intval', $ids)));

		if ($ids === [])
			{
			return [];
			}

		$s = $pdo->prepare(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))));
		$s->execute(array_merge([$accountId], $ids));

		return $s->fetchAll(PDO::FETCH_ASSOC);
		}

	/**
	 * @param list<string> $needs
	 * @return array<string,mixed>
	 */
	private static function doc(
		string $kind,
		int $id,
		int $projectId,
		array $needs,
		mixed $authorId,
		string $title,
		bool $titleWords,
		string $text,
		bool $done,
		bool $inBin,
		string $changedAt,
		?string $groupKind = null,
		?int $groupId = null,
	): array
		{
		return [
			'groupKind'  => $groupKind ?? $kind,
			'groupId'    => $groupId ?? $id,
			'projectId'  => $projectId,
			'needs'      => $needs,
			'authorId'   => $authorId === null ? null : (int) $authorId,
			'title'      => $title,
			'titleWords' => $titleWords,
			'text'       => $text,
			'done'       => $done,
			'inBin'      => $inBin,
			'changedAt'  => $changedAt,
			];
		}
	}
