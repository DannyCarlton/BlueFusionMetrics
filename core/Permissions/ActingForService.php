<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Projects\MembershipStore;

/**
 * Acting for someone (Q2 C, Q19a A, P-3 A; B3-BUILDPLAN.md section 7), via
 * Deps::actingFor().
 *
 *   choices()             the people I am responsible for (the menu)
 *   current()             whom I am acting for now, or null
 *   start($userId)        switch on; refused unless I am linked to them,
 *                         they are active, not an Owner, and not me
 *   stop()                switch off
 *   noteProject($id)      call when a project page is opened: if I am not
 *                         a member there myself, it is recorded (once per
 *                         stretch of acting) so members can see it
 *
 * While on, Permissions asks project permissions about the other person
 * only, and site permissions about me only. The state lives with the
 * login (sessions.acting_for_user_id) and SessionStore::find() re-checks
 * the link on every request, so removing it switches this off at once.
 *
 * Safe on Deps: it changes only the logged-in person's own login, only
 * toward someone they are linked to, and every change is logged.
 */
final class ActingForService
	{
	public function __construct(
		private readonly SessionContext $session,
		private readonly SessionStore $sessions,
		private readonly UserLinkStore $links,
		private readonly UserAccessStore $access,
		private readonly PermissionEngine $engine,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	/**
	 * The active, non-Owner people I may act for.
	 *
	 * @return list<array{id:int, name:string, login:string}>
	 */
	public function choices(): array
		{
		$me     = $this->me();
		$mine   = array_flip($this->links->responsibleFor($me));
		$out    = [];

		foreach ($this->access->everyone() as $person)
			{
			if (isset($mine[$person['id']]) && $person['active'] && !$person['owner'] && $person['id'] !== $me)
				{
				$out[] = ['id' => $person['id'], 'name' => $person['name'], 'login' => $person['login']];
				}
			}

		return $out;
		}

	/** @return array{id:int, name:string, login:string}|null */
	public function current(): ?array
		{
		$for = $this->session->record()?->actingForUserId;

		if ($for === null)
			{
			return null;
			}

		foreach ($this->access->everyone() as $person)
			{
			if ($person['id'] === $for)
				{
				return ['id' => $person['id'], 'name' => $person['name'], 'login' => $person['login']];
				}
			}

		return null;
		}

	/**
	 * Switches acting-for on. Takes effect from the next request (the rest
	 * of this one keeps the state it began with; the page redirects).
	 *
	 * @return string|null null when done, else the reason it was refused
	 */
	public function start(int $forUserId): ?string
		{
		$me = $this->me();

		if ($forUserId === $me)
			{
			return 'You cannot act for yourself.';
			}

		if (!$this->links->exists($me, $forUserId))
			{
			return 'You are not responsible for that person.';
			}

		$facts = $this->access->facts($forUserId);

		if ($facts === null || !$facts['active'])
			{
			return 'That person is not active.';
			}

		if ($facts['owner'])
			{
			return 'Nobody can act for an Owner.';
			}

		$this->transaction->run(function () use ($me, $forUserId): void
			{
			$this->sessions->setActingFor($this->sessionId(), $me, $forUserId);
			$this->log->record('acting_for.start', 'user', $forUserId);
			});

		return null;
		}

	/** @return bool false when it was not on */
	public function stop(): bool
		{
		$for = $this->session->record()?->actingForUserId;

		if ($for === null)
			{
			return false;
			}

		$this->transaction->run(function () use ($for): void
			{
			$this->sessions->setActingFor($this->sessionId(), $this->me(), null);
			$this->log->record('acting_for.stop', 'user', $for);
			});

		return true;
		}

	/**
	 * Records that I opened a project while acting for someone, when I am
	 * not a member there myself (Q19a A: shown to its members like an admin
	 * join). Once per project per stretch of acting.
	 *
	 * @return bool true when an entry was written now
	 */
	public function noteProject(int $projectId): bool
		{
		$for = $this->session->record()?->actingForUserId;

		if ($for === null)
			{
			return false;
			}

		$me         = $this->me();
		$membership = $this->engine->membership($me, $projectId);

		if ($membership !== null && $membership['row']['state'] === 'member')
			{
			return false;
			}

		$since = $this->log->latestIdOf('acting_for.start', $me);

		if ($this->log->existsSince($since, 'acting_for.entered_project', $me, $for, $projectId))
			{
			return false;
			}

		$this->log->record('acting_for.entered_project', 'project', $projectId, $projectId);

		return true;
		}

	private function me(): int
		{
		$user = $this->session->user();

		if ($user === null)
			{
			throw new \LogicException('Acting for someone needs a logged-in user: is the route inside RequireLogin?');
			}

		return $user->id;
		}

	private function sessionId(): int
		{
		$record = $this->session->record();

		if ($record === null)
			{
			throw new \LogicException('Acting for someone needs a logged-in user: is the route inside RequireLogin?');
			}

		return $record->id;
		}
	}
