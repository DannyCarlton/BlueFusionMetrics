<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;

/**
 * "May the person making this request do this, here?" (B3-BUILDPLAN.md
 * section 5). What pages get, via Deps::permissions().
 *
 *   can('item.any', $projectId)       yes or no
 *   require('item.any', $projectId)   403 unless yes
 *   visibleProjectIds()               projects this person may see
 *
 * Every page asks through here. No page or service checks is_owner, a role
 * name or a role_key itself. The server always decides: hiding a button
 * is a courtesy, never the check.
 *
 * Acting for someone (P-3 A, plan section 7): while the switch is on,
 * project permissions are asked about the person acted for, and only them;
 * site permissions are always asked about the person logged in. Acting for
 * someone therefore never reaches users.manage, roles.manage, Owner, and
 * so on.
 *
 * Safe to hand to pages: it answers only about the logged-in person (and
 * whom they act for), and returns booleans and project ids. Asking about
 * anyone else goes through services that check roles.manage first.
 *
 * A visitor (not logged in) has no permissions: every answer is no.
 */
final class Permissions
	{
	public function __construct(
		private readonly PermissionEngine $engine,
		private readonly SessionContext $session,
	)
		{
		}

	public function can(string $permission, ?int $projectId = null): bool
		{
		$who = $this->subjectFor($permission);

		return $who !== null && $this->engine->allows($who, $permission, $projectId);
		}

	/**
	 * @throws Forbidden (403) unless can() says yes
	 */
	public function require(string $permission, ?int $projectId = null): void
		{
		if (!$this->can($permission, $projectId))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	/**
	 * For project pages and services (C1, stated item): a project the person
	 * may not see answers "not found", never "forbidden", so guessing
	 * addresses tells a client nothing. Forbidden (403) only when they can
	 * see the project but lack $permission.
	 *
	 * @throws NotFound (404) unless the person may see the project
	 * @throws Forbidden (403) unless they may also do $permission
	 */
	public function requireProject(string $permission, int $projectId): void
		{
		if ($permission === 'project.delete' && $this->can('project.delete', $projectId))
			{
			// In the bin, nothing can be seen but this one can be restored.
			return;
			}

		if (!$this->can('project.view', $projectId))
			{
			throw new NotFound();
			}

		if ($permission !== 'project.view' && !$this->can($permission, $projectId))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	/** The person logged in (never whom they act for), or null for a visitor. */
	public function actorId(): ?int
		{
		return $this->actor();
		}

	/** The person whose project rights apply now: the acted-for person, or the one logged in. */
	public function projectSubjectId(): ?int
		{
		return $this->projectSubject();
		}

	/**
	 * Projects the person may see; while acting for someone, the projects
	 * that person may see.
	 *
	 * @return list<int>
	 */
	public function visibleProjectIds(): array
		{
		$who = $this->projectSubject();

		return $who === null ? [] : $this->engine->visibleProjectIds($who);
		}

	/** The person being acted for, or null when the switch is off. */
	public function actingFor(): ?int
		{
		if (!$this->session->isResolved() || $this->session->user() === null)
			{
			return null;
			}

		return $this->session->record()?->actingForUserId;
		}

	/**
	 * Who a permission is asked about: the logged-in person for site
	 * permissions; the acted-for person, if any, for project permissions.
	 * Unknown names fall through to the engine, which answers no.
	 */
	private function subjectFor(string $permission): ?int
		{
		if ($this->engine->registry()->scopeOf($permission) === PermissionRegistry::PROJECT)
			{
			return $this->projectSubject();
			}

		return $this->actor();
		}

	private function actor(): ?int
		{
		if (!$this->session->isResolved())
			{
			return null;
			}

		return $this->session->user()?->id;
		}

	private function projectSubject(): ?int
		{
		return $this->actingFor() ?? $this->actor();
		}
	}
