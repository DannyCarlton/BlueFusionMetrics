<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use PDO;

/**
 * The roles and Limits every account starts with (B3-BUILDPLAN.md section 3).
 *
 * Used by migration 0004 (existing accounts), the installer (a new account)
 * and, later, whatever creates hosted accounts. All nine rows are ordinary:
 * an admin may rename, change or delete them. role_key is how an upgrade
 * finds a starting row after it has been renamed (P-4 A); it is never shown.
 *
 * Machinery for install and upgrade only. It takes a raw PDO, so it is never
 * reachable from Deps or a page. Every query names account_id itself.
 */
final class StartingRoles
	{
	public const SCOPE_SITE    = 'site';
	public const SCOPE_PROJECT = 'project';
	public const SCOPE_LIMIT   = 'limit';

	/** The Limit an Owner always has, and a new person gets by default. */
	public const FULL_LIMIT = 'full';

	/**
	 * key => [scope, name, description, permissions]. Permissions are either
	 * a list of names or one of the markers '*site' / '*project' (every
	 * registered name in that scope, core and module alike, at seeding time).
	 *
	 * @return array<string, array{0:string, 1:string, 2:string, 3:list<string>|string}>
	 */
	public static function definitions(): array
		{
		$views = [
			'project.view', 'members.view', 'item.view', 'comment.view', 'file.view', 'tag.view',
		];

		// C2 (P-2 B): a Contributor may also mark anyone's item done.
		$owns = ['item.own', 'item.done_assigned', 'item.done_any', 'comment.own', 'file.own'];

		return [
			// Site roles (several per person; they add together, P-2a C).
			'admin'       => [self::SCOPE_SITE, 'Admin', 'Runs the site: people, roles, settings, security, projects.', '*site'], // word: stored as the role's text when an account is made
			'member'      => [self::SCOPE_SITE, 'Member', 'Can start projects and look at open ones.', ['projects.create', 'projects.see_open']], // word: stored as the role's text when an account is made
			'basic'       => [self::SCOPE_SITE, 'Basic', 'No site-wide powers: works only in projects they are put in (a child, a client).', []], // word: stored as the role's text when an account is made

			// Project roles (Q5 A, Q17 A).
			'lead'        => [self::SCOPE_PROJECT, 'Lead', 'Runs the project: everything in it, including its members.', '*project'], // word: stored as the role's text when an account is made
			// C3 (Q2 B): Contributor also starts discussions.
			'contributor' => [self::SCOPE_PROJECT, 'Contributor', 'Sees everything; adds and changes their own work; manages tags.', array_merge($views, $owns, ['tag.manage', 'discussion.start'])],
			'commenter'   => [self::SCOPE_PROJECT, 'Commenter', 'Sees everything and comments; changes nothing else.', array_merge($views, ['comment.own'])], // word: stored as the role's text when an account is made
			'viewer'      => [self::SCOPE_PROJECT, 'Viewer', 'Sees everything; changes nothing.', $views],

			// Limits: the most a person may ever do in a project (P-1 A, P-2a C).
			'full'        => [self::SCOPE_LIMIT, 'Full', 'No limit beyond the project role.', '*project'], // word: stored as the role's text when an account is made
			'restricted'  => [self::SCOPE_LIMIT, 'Restricted', 'At most: see, comment, upload files, add and change their own items, mark done items assigned to them.', array_merge($views, ['item.own', 'item.done_assigned', 'comment.own', 'file.own'])], // word: stored as the role's text when an account is made
		];
		}

	/**
	 * Creates the starting rows for one account. Rows whose role_key already
	 * exists are left alone, so running it twice changes nothing.
	 *
	 * @return array<string,int> role_key => role id (existing or new)
	 */
	public static function seed(PDO $pdo, int $accountId, PermissionRegistry $registry): array
		{
		$ids = self::existingKeys($pdo, $accountId);

		$insertRole = $pdo->prepare(
			'INSERT INTO `roles` (`account_id`, `scope`, `role_key`, `name`, `description`, `position`, `created_at`)
			 VALUES (:aid, :scope, :rkey, :name, :descr, :pos, UTC_TIMESTAMP())'
		);

		$insertPerm = $pdo->prepare(
			'INSERT INTO `role_permissions` (`account_id`, `role_id`, `permission`) VALUES (:aid, :rid, :perm)'
		);

		$position = 0;

		foreach (self::definitions() as $key => [$scope, $name, $description, $perms])
			{
			$position += 10;

			if (isset($ids[$key]))
				{
				continue;
				}

			$insertRole->execute([
				'aid'   => $accountId,
				'scope' => $scope,
				'rkey'  => $key,
				'name'  => $name,
				'descr' => $description,
				'pos'   => $position,
			]);

			$roleId    = (int) $pdo->lastInsertId();
			$ids[$key] = $roleId;

			foreach (self::expand($perms, $registry) as $perm)
				{
				$insertPerm->execute(['aid' => $accountId, 'rid' => $roleId, 'perm' => $perm]);
				}
			}

		return $ids;
		}

	/**
	 * P-4 A: a permission added by a later core phase goes to the named
	 * starting rows that still exist (found by role_key, so renaming does
	 * not matter), in every account. Rows an admin created are never
	 * touched. Returns what was granted, for the migration's log entries and
	 * the upgrade notes.
	 *
	 * @param list<string> $keys starting role keys, e.g. ['admin'] or ['lead', 'full']
	 * @return list<array{account_id:int, role_id:int, role_key:string}>
	 */
	public static function grantNew(PDO $pdo, string $permission, array $keys): array
		{
		if (!PermissionRegistry::isValidName($permission) || $keys === [])
			{
			throw new \InvalidArgumentException('grantNew needs a valid permission name and at least one role key.');
			}

		$marks = implode(',', array_fill(0, count($keys), '?'));

		$find = $pdo->prepare(
			"SELECT `account_id`, `id`, `role_key` FROM `roles` WHERE `role_key` IN ({$marks})"
		);
		$find->execute(array_values($keys));

		$grant = $pdo->prepare(
			'INSERT IGNORE INTO `role_permissions` (`account_id`, `role_id`, `permission`) VALUES (:aid, :rid, :perm)'
		);

		$out = [];

		foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $row)
			{
			$grant->execute(['aid' => (int) $row['account_id'], 'rid' => (int) $row['id'], 'perm' => $permission]);

			if ($grant->rowCount() > 0)
				{
				$out[] = [
					'account_id' => (int) $row['account_id'],
					'role_id'    => (int) $row['id'],
					'role_key'   => (string) $row['role_key'],
				];
				}
			}

		return $out;
		}

	/**
	 * The permissions one starting row is created with, expanded against
	 * $registry. For the self-test and the upgrade notes.
	 *
	 * @return list<string>
	 */
	public static function permissionsOf(string $key, PermissionRegistry $registry): array
		{
		$defs = self::definitions();

		if (!isset($defs[$key]))
			{
			throw new \InvalidArgumentException("No starting role \"{$key}\".");
			}

		return self::expand($defs[$key][3], $registry);
		}

	/** @return array<string,int> role_key => id, for the starting rows that exist */
	private static function existingKeys(PDO $pdo, int $accountId): array
		{
		$stmt = $pdo->prepare(
			'SELECT `role_key`, `id` FROM `roles` WHERE `account_id` = :aid AND `role_key` IS NOT NULL'
		);
		$stmt->execute(['aid' => $accountId]);

		$out = [];

		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row)
			{
			$out[(string) $row['role_key']] = (int) $row['id'];
			}

		return $out;
		}

	/**
	 * @param list<string>|string $perms
	 * @return list<string>
	 */
	private static function expand(array|string $perms, PermissionRegistry $registry): array
		{
		if ($perms === '*site')
			{
			return $registry->names(PermissionRegistry::SITE);
			}

		if ($perms === '*project')
			{
			return $registry->names(PermissionRegistry::PROJECT);
			}

		if (is_string($perms))
			{
			throw new \LogicException("Unknown permission marker \"{$perms}\".");
			}

		foreach ($perms as $perm)
			{
			if (!$registry->has($perm))
				{
				throw new \LogicException("Starting role names an unregistered permission \"{$perm}\".");
				}
			}

		return $perms;
		}
	}
