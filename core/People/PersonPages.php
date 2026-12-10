<?php
declare(strict_types=1);

namespace Bfm\Core\People;

use Bfm\Core\Http\NotFound;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\ProjectTree;

/**
 * A small page per person (C8-BUILDPLAN.md section 10, Q22 A): /people/{id}.
 * Reached through Deps::personPages().
 *
 *   page()     the person's name (with "(switched off)", or "Former member
 *              {id}" after Remove personal details) and the projects the
 *              reader and they both belong to, each a link. Nothing else:
 *              no login name, no contact address, no last login.
 *   mayOpen()  whether the reader may open someone's page:
 *                - users.manage: anyone on this site;
 *                - else: someone who is a member of a project the reader
 *                  is a member of too (state 'member' for both, the
 *                  project not in the bin, and the reader may see it).
 *              Anyone else gets 404 from page(), the same answer as for a
 *              person who does not exist.
 *   href()     '/people/{id}' when mayOpen(), else null: what makes a name
 *              a link (mentions in comments, names in activity lines).
 *
 * "The reader" is the person whose project rights apply (the one acted
 * for, under B3's link); users.manage is the logged-in person's own, as
 * every site permission is. Worked out once per request, from the
 * permission engine's memory.
 */
final class PersonPages
	{
	/** @var array<int,true>|null user id => openable (not counting users.manage) */
	private ?array $openable = null;

	/** @var list<int>|null projects the reader is a member of and may see */
	private ?array $mine = null;

	private ?bool $manage = null;

	/** @var list<array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int}>|null */
	private ?array $everyone = null;

	public function __construct(
		private readonly Permissions $guard,
		private readonly PermissionEngine $engine,
		private readonly UserAccessStore $access,
	)
		{
		}

	public function mayOpen(int $userId): bool
		{
		if ($this->guard->actorId() === null)
			{
			return false;
			}

		if ($this->manage())
			{
			return $this->person($userId) !== null;
			}

		return isset($this->openable()[$userId]);
		}

	public function href(int $userId): ?string
		{
		return $this->mayOpen($userId) ? '/people/' . $userId : null;
		}

	/**
	 * @return array{id:int, name:string, state:string, projects:list<array{id:int, name:string}>, adminHref:?string}
	 *         state: 'active', 'off', 'removed'
	 */
	public function page(int $userId): array
		{
		$p = $this->person($userId);

		if ($p === null || !$this->mayOpen($userId))
			{
			throw new NotFound();
			}

		$tree     = $this->engine->projects();
		$projects = [];

		foreach ($this->mine() as $pid)
			{
			if ($this->isMember($userId, $pid))
				{
				$projects[] = ['id' => $pid, 'name' => (string) ($tree[$pid]['name'] ?? '')];
				}
			}

		usort($projects, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

		return [
			'id'        => $userId,
			'name'      => $p['name'],
			'state'     => $p['removed'] ? 'removed' : ($p['active'] ? 'active' : 'off'),
			'projects'  => $projects,
			'adminHref' => $this->manage() ? '/admin/people/' . $userId : null,
			];
		}

	// ============================================================ the rule

	private function manage(): bool
		{
		return $this->manage ??= $this->guard->can('users.manage');
		}

	/** @return array<int,true> */
	private function openable(): array
		{
		if ($this->openable !== null)
			{
			return $this->openable;
			}

		$this->openable = [];
		$mine           = $this->mine();

		if ($mine === [])
			{
			return $this->openable;
			}

		foreach ($this->everyone() as $x)
			{
			foreach ($mine as $pid)
				{
				if ($this->isMember((int) $x['id'], $pid))
					{
					$this->openable[(int) $x['id']] = true;
					break;
					}
				}
			}

		return $this->openable;
		}

	/** @return list<int> */
	private function mine(): array
		{
		if ($this->mine !== null)
			{
			return $this->mine;
			}

		$me   = $this->guard->projectSubjectId();
		$tree = $this->engine->projects();
		$out  = [];

		if ($me !== null)
			{
			foreach ($this->guard->visibleProjectIds() as $pid)
				{
				if (isset($tree[$pid]) && ProjectTree::firstWith($tree, $pid, 'deletedAt') === null && $this->isMember($me, $pid))
					{
					$out[] = $pid;
					}
				}
			}

		return $this->mine = $out;
		}

	/** @return list<array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int}> */
	private function everyone(): array
		{
		return $this->everyone ??= $this->access->everyone();
		}

	private function isMember(int $userId, int $projectId): bool
		{
		$m = $this->engine->membership($userId, $projectId);

		return $m !== null && $m['row']['state'] === 'member';
		}

	/** @return array{name:string, active:bool, removed:bool}|null */
	private function person(int $userId): ?array
		{
		foreach ($this->everyone() as $x)
			{
			if ((int) $x['id'] === $userId)
				{
				// Remove personal details leaves a login name no one can type.
				return [
					'name'    => (string) $x['name'],
					'active'  => $x['active'],
					'removed' => $x['login'] === PeopleStore::removedLogin($userId),
					];
				}
			}

		return null;
		}
	}
