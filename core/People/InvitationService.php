<?php
declare(strict_types=1);

namespace Bfm\Core\People;

use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\EmailTokens;
use Bfm\Core\Auth\LoginOutcome;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;

/**
 * The invitation link's page (C8-BUILDPLAN.md section 5, Q1 A, Q2 A), public:
 * the link is the proof. Reached through Deps::invitations().
 *
 *   check()   GET /invite/{token}: whether the link is live, and for whom.
 *             Changes nothing (mail scanners open links).
 *   accept()  POST: the password (PasswordPolicy, typed twice). Then, in one
 *             transaction: the link used up (one request wins), the password
 *             stored, the invitation over, the contact address confirmed
 *             when it is still the one the link went to (the link proves the
 *             mailbox), any other invitation link deleted, user.joined
 *             logged as the person. Then a "This session only" login.
 *             Part 3 (Q17 A): the browser is recorded (a first login, so
 *             never a new-browser warning) and its cookie set.
 *
 * A live link needs: the right shape, its hash in this account, not expired,
 * its person active, still invited, with no password and details not
 * removed. Anything else gets the one dead-link answer: nothing tells an
 * expired link from a wrong one.
 *
 * Safe on Deps: it takes a link secret and a password and acts only on the
 * person that live link belongs to; no hash, token or address comes back.
 */
final class InvitationService
	{
	public function __construct(
		private readonly EmailTokens $tokens,
		private readonly PeopleStore $people,
		private readonly CredentialStore $users,
		private readonly SessionStore $sessions,
		private readonly LoginThrottle $throttle,
		private readonly PasswordPolicy $policy,
		private readonly string $siteHost,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly ?\Bfm\Core\Auth\NewBrowserCheck $browsers = null,
	)
		{
		}

	public static function deadMessage(): string
		{
		return 'This invitation no longer works. Ask whoever invited you to send it again.';
		}

	/** For the form's hint text. */
	public function passwordMinimum(): int
		{
		return PasswordPolicy::MINIMUM_LENGTH;
		}

	/**
	 * @return array{name:string, loginName:string}|null null: dead
	 */
	public function check(string $token): ?array
		{
		$live = $this->live($token);

		return $live === null ? null : ['name' => $live[1]['name'], 'loginName' => $live[1]['login']];
		}

	/**
	 * @return array{dead:bool, errors:list<string>, login:?LoginOutcome}
	 */
	public function accept(string $token, string $new, string $confirm, Request $request): array
		{
		$live = $this->live($token);

		if ($live === null)
			{
			return ['dead' => true, 'errors' => [], 'login' => null];
			}

		[$row, $p] = $live;

		$errors = $this->policy->validate($new, [
			'login'   => $p['login'],
			'name'    => $p['name'],
			'contact' => (string) $p['contact'],
			'host'    => $this->siteHost,
			]);

		if ($new !== $confirm)
			{
			$errors[] = 'The two passwords do not match.';
			}

		if ($errors !== [])
			{
			return ['dead' => false, 'errors' => $errors, 'login' => null];
			}

		// Used up before anything changes: of two requests with the same
		// link, only the one whose delete matched goes on.
		if (!$this->tokens->consume($row['id']))
			{
			return ['dead' => true, 'errors' => [], 'login' => null];
			}

		$hash      = PasswordHasher::hash($new);
		$confirmed = $row['address'] !== null && $p['contact'] === $row['address'];

		$this->transaction->run(function () use ($p, $hash, $confirmed, $row): void
			{
			$this->users->setPassword($p['id'], $hash);

			if ($confirmed)
				{
				$this->users->replaceContact($p['id'], (string) $row['address'], true);
				}

			$this->tokens->deleteForUser($p['id'], 'invite');
			$this->throttle->clear($p['login']);
			$this->log->recordAs($p['id'], 'user.joined', 'user', $p['id'], null, ['contact_confirmed' => $confirmed]);
			});

		$session = $this->sessions->create($p['id'], 'browser', 'password', $request->clientIp(), $request->header('User-Agent'));
		$this->users->recordLogin($p['id']);

		return ['dead' => false, 'errors' => [], 'login' => LoginOutcome::succeeded($session)->withBrowser($this->browsers?->atLogin($p['id'], $request, 'password'))];
		}

	/**
	 * @return array{0: array{id:int, userId:int, address:?string, expiresUnix:int}, 1: array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int, contact:?string, invited:bool, removed:bool, hasPassword:bool}}|null
	 */
	private function live(string $token): ?array
		{
		$row = $this->tokens->find($token, 'invite');

		if ($row === null)
			{
			return null;
			}

		$p = $this->people->find($row['userId']);

		if ($p === null || !$p['active'] || !$p['invited'] || $p['hasPassword'] || $p['removed'])
			{
			return null;
			}

		return [$row, $p];
		}
	}
