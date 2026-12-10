<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Permissions\StartingRoles;

/**
 * A module's suggested roles (M1 Part 13 step 23e; M1-P13-QUESTIONS-PROPOSED.md,
 * P13-Q10 A, Q11 A, Q12 A).
 *
 * A permission in module.json may carry `roles`: the starting roles of its
 * own scope it suggests, by their hidden keys, so a rename on Roles and
 * Limits never breaks a suggestion (Q10 A):
 *
 *   site permission     admin, member, basic
 *   project permission  lead, contributor, commenter, viewer, and the
 *                       Limits full and restricted (Q11 A)
 *
 * Nothing is granted by the module. An Owner presses "Add suggested roles"
 * on the Modules page, reads the review page (every grant not yet present,
 * and every suggestion skipped because this account no longer has that
 * starting row), and confirms; RoleService::addGrants() adds them in one
 * transaction, logged as the role editor logs a change. It never removes a
 * grant, and the button shows only while something suggested is missing
 * (Q12 A).
 *
 * plan() is pure: it is handed module.json's permissions and the account's
 * roles (RoleStore::all()'s shape) and says what confirming would add. The
 * Modules page and the review page ask it the same question, so the count
 * beside the button and the review never disagree. rolesFor() reads the
 * roles for the Modules page, which has a connection but no RoleService.
 *
 * THE FULL LIMIT (found while building 23e; P13-Q13 A, Danny 2026-11-04).
 * Full is a list like any Limit: a module's project permission is not in it
 * until someone adds it, so a project role alone lets no one but an Owner
 * use it. So plan() also offers the Full row every project permission the
 * module suggests to a project role and not to Full, marked `implied`, and
 * the review page shows those as a line of their own ("Full lets through
 * what a project role gives"). Applied only on the same one confirm.
 * Offered only while at least one of the permission's suggested project
 * roles still exists here: if every one was deleted (all skipped), Full
 * alone would let no suggested role through, so nothing is implied.
 *
 * Machinery: never on Deps.
 */
final class ModuleSuggestedRoles
	{
	/** Starting keys a site permission may suggest. */
	public const SITE = ['admin', 'member', 'basic'];

	/** Starting keys of project roles a project permission may suggest. */
	public const PROJECT = ['lead', 'contributor', 'commenter', 'viewer'];

	/** Starting Limits a project permission may suggest (Q11 A). */
	public const LIMITS = ['full', 'restricted'];

	/**
	 * The keys a permission of $scope may suggest, in the order roles are
	 * listed on Roles and Limits.
	 *
	 * @return list<string>
	 */
	public static function keysFor(string $scope): array
		{
		return $scope === 'site' ? self::SITE : array_merge(self::PROJECT, self::LIMITS);
		}

	/** What a starting row is called before any rename ("Contributor"). */
	public static function startingName(string $key): string
		{
		return (string) (StartingRoles::definitions()[$key][1] ?? $key);
		}

	/** site, project or limit: the scope of a starting key's row. */
	public static function scopeOf(string $key): string
		{
		return (string) (StartingRoles::definitions()[$key][0] ?? '');
		}

	/**
	 * A suggestion in words, by the starting names, for the upload's review
	 * ("Lead, Contributor, Full Limit").
	 *
	 * @param list<string> $keys
	 * @return list<string>
	 */
	public static function words(array $keys): array
		{
		return array_map(static fn (string $k): string => self::startingName($k) . (in_array($k, self::LIMITS, true) ? ' Limit' : ''),
			$keys);
		}

	/**
	 * What confirming would add, for one module.
	 *
	 *   groups   per role or Limit that would gain something, in the roles'
	 *            order: roleId, name (its current name), scope, key, perms
	 *            (name, label, and implied: true for a Full grant the site
	 *            adds and the module did not suggest; module.json's order)
	 *   skipped  per suggested key whose row this account has deleted, in
	 *            keysFor()'s order: key, name (its starting name), scope,
	 *            perms (labels)
	 *   count    grants in groups
	 *   hash     what the review was drawn from, so a confirm that finds the
	 *            roles changed since shows the review again
	 *
	 * A permission $registered says no to (its module not working here) is
	 * left out: RoleService would refuse it.
	 *
	 * @param array<string,array{scope:string,label:string,roles?:list<string>}> $permissions module.json's, by name
	 * @param array<int,array{id:int,scope:string,key:?string,name:string,permissions:list<string>}> $roles
	 * @param (callable(string):bool)|null $registered
	 * @return array{groups:list<array{roleId:int,name:string,scope:string,key:string,perms:list<array{name:string,label:string,implied:bool}>}>,skipped:list<array{key:string,name:string,scope:string,perms:list<string>}>,count:int,hash:string}
	 */
	public static function plan(array $permissions, array $roles, ?callable $registered = null): array
		{
		$byKey = [];

		foreach ($roles as $role)
			{
			if ($role['key'] !== null)
				{
				$byKey[$role['key']] = $role;
				}
			}

		$wanted  = [];
		$skipped = [];
		$full    = $byKey['full'] ?? null;

		if ($full !== null && $full['scope'] !== 'limit')
			{
			$full = null;
			}

		foreach ($permissions as $name => $p)
			{
			$name = (string) $name;
			$keys = $p['roles'] ?? [];

			if ($keys === [] || ($registered !== null && !$registered($name)))
				{
				continue;
				}

			$roleHere = false;

			foreach ($keys as $key)
				{
				$row = $byKey[$key] ?? null;

				if ($row === null || $row['scope'] !== self::scopeOf($key))
					{
					$skipped[$key][] = (string) $p['label'];
					continue;
					}

				if ($row['scope'] === 'project')
					{
					$roleHere = true;
					}

				if (!in_array($name, $row['permissions'], true))
					{
					$wanted[$row['id']][] = ['name' => $name, 'label' => (string) $p['label'], 'implied' => false];
					}
				}

			// P13-Q13 A: Full lets through what a project role gives.
			if ($p['scope'] === 'project' && $roleHere && !in_array('full', $keys, true)
				&& $full !== null && !in_array($name, $full['permissions'], true))
				{
				$wanted[$full['id']][] = ['name' => $name, 'label' => (string) $p['label'], 'implied' => true];
				}
			}

		$groups = [];
		$pairs  = [];

		foreach ($roles as $role)
			{
			if (!isset($wanted[$role['id']]))
				{
				continue;
				}

			$groups[] = ['roleId' => $role['id'], 'name' => $role['name'], 'scope' => $role['scope'], 'key' => (string) $role['key'],
				'perms' => $wanted[$role['id']]];

			foreach ($wanted[$role['id']] as $perm)
				{
				$pairs[] = $role['id'] . ' ' . $perm['name'];
				}
			}

		$out = [];

		foreach (array_merge(self::SITE, self::PROJECT, self::LIMITS) as $key)
			{
			if (isset($skipped[$key]))
				{
				$out[] = ['key' => $key, 'name' => self::startingName($key), 'scope' => self::scopeOf($key), 'perms' => $skipped[$key]];
				}
			}

		sort($pairs, SORT_STRING);

		return ['groups' => $groups, 'skipped' => $out, 'count' => count($pairs), 'hash' => sha1(implode("\n", $pairs))];
		}

	/**
	 * The grants plan() would add, as role id => permission names, for
	 * RoleService::addGrants().
	 *
	 * @param array{groups:list<array{roleId:int,perms:list<array{name:string}>}>} $plan
	 * @return array<int,list<string>>
	 */
	public static function grants(array $plan): array
		{
		$out = [];

		foreach ($plan['groups'] as $g)
			{
			$out[$g['roleId']] = array_column($g['perms'], 'name');
			}

		return $out;
		}

	/**
	 * An account's roles and Limits as plan() takes them (RoleStore::all()'s
	 * shape, without description and position), in editor order. Two queries.
	 *
	 * @return array<int,array{id:int,scope:string,key:?string,name:string,permissions:list<string>}>
	 */
	public static function rolesFor(\PDO $pdo, int $accountId): array
		{
		$s = $pdo->prepare('SELECT `id`, `scope`, `role_key`, `name` FROM `roles` WHERE `account_id` = :a'
			. " ORDER BY FIELD(`scope`, 'site', 'project', 'limit'), `position`, `id`");
		$s->execute(['a' => $accountId]);

		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$out[(int) $r['id']] = ['id' => (int) $r['id'], 'scope' => (string) $r['scope'],
				'key' => $r['role_key'] === null ? null : (string) $r['role_key'], 'name' => (string) $r['name'], 'permissions' => []];
			}

		$s = $pdo->prepare('SELECT p.`role_id`, p.`permission` FROM `role_permissions` p'
			. ' JOIN `roles` r ON r.`id` = p.`role_id` AND r.`account_id` = p.`account_id` WHERE p.`account_id` = :a');
		$s->execute(['a' => $accountId]);

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $p)
			{
			if (isset($out[(int) $p['role_id']]))
				{
				$out[(int) $p['role_id']]['permissions'][] = (string) $p['permission'];
				}
			}

		return $out;
		}
	}
