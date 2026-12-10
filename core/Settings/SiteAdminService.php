<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Mail\MailLog;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Search\SearchSweep;
use Bfm\Core\Search\SearchWords;

/**
 * The Mail and Search tabs in the Access area (C8-BUILDPLAN.md section 9,
 * Q20 A, Q21 A, P-2 A). settings.manage, checked against the person making
 * the request before anything is read or changed (403).
 *
 *   mailPage()    the account's mail for the days a row is kept (30, P-2 A):
 *                 every failed one first, then the rest newest first, 50 a
 *                 page; when, to whom, what kind in plain words, subject,
 *                 state, tries, the error (MailFailed's safe text)
 *   resend()      "Send again": a failed mail whose text is still kept goes
 *                 back in the queue, tries reset; logged mail.resent (kind
 *                 and number only: no address, no subject)
 *   searchView()  whether the search list is ready, being built (and how
 *                 far), on older word rules, or never built; what the sweep
 *                 has not read yet; how many pieces it holds
 *   rebuild()     marks the account for a rebuild exactly as
 *                 bin/search-reindex.php --account does (SearchSweep::
 *                 startOver()), and the every-minute build does the work,
 *                 never this request; logged search.rebuild_asked
 *
 * Mail settings themselves stay in config.php (the General tab's "Set on
 * the server" list).
 */
final class SiteAdminService
	{
	public const PAGE_SIZE = 50;

	/** Failed mail is listed in full up to this many (all fit in 30 days on any site that reads its mail). */
	public const FAILED_MAX = 200;

	/** How long Rebuild waits for the search lock: a moment, never the tool's 30 seconds. */
	public const LOCK_WAIT = 2;

	public function __construct(
		private readonly Permissions $guard,
		private readonly MailLog $mail,
		private readonly Mailer $mailer,
		private readonly SearchSweep $sweep,
		private readonly TenantContext $tenant,
		private readonly UserAccessStore $access,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	// =============================================================== mail

	/**
	 * @return array{failed: list<array<string,mixed>>, rows: list<array<string,mixed>>, total:int, page:int, pages:int,
	 *               counts: array<string,int>, keptDays:int, mailOn:bool, zone:string}
	 */
	public function mailPage(int $page): array
		{
		$this->guard->require('settings.manage');

		$others = $this->mail->others(0, 1);
		$pages  = max(1, (int) ceil($others['total'] / self::PAGE_SIZE));
		$page   = max(1, min($pages, $page));
		$others = $this->mail->others(($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
		$words  = static fn (array $r): array => $r + ['kindWords' => self::kindWords($r['kind']), 'stateWords' => self::stateWords($r['state'])];

		return [
			'failed'   => $page === 1 ? array_map($words, $this->mail->failed(self::FAILED_MAX)) : [],
			'rows'     => array_map($words, $others['rows']),
			'total'    => $others['total'],
			'page'     => $page,
			'pages'    => $pages,
			'counts'   => $this->mail->counts(),
			'keptDays' => CleanupJob::MAIL_KEPT_DAYS,
			'mailOn'   => $this->mailer->isSetUp(),
			'zone'     => $this->viewerZone(),
			];
		}

	/**
	 * "Send again" (Q20 A). True when it went back in the queue; false when
	 * it is no longer a failed mail with its text kept (sent again already,
	 * or its row is going). No such mail in this account: 404.
	 */
	public function resend(int $id): bool
		{
		$this->guard->require('settings.manage');

		$row = $this->mail->find($id) ?? throw new NotFound();

		if ($row['state'] !== 'failed' || !$row['hasText'])
			{
			return false;
			}

		return $this->transaction->run(function () use ($row): bool
			{
			if (!$this->mail->resend($row['id']))
				{
				return false;
				}

			$this->log->record('mail.resent', 'mail', $row['id'], null, ['kind' => $row['kind'], 'tries_before' => $row['attempts']]);

			return true;
			});
		}

	/** A mail's kind in plain words (Q20 A). */
	public static function kindWords(string $kind): string
		{
		return match (true)
			{
			$kind === 'reset'                                    => 'Password reset',
			$kind === 'invite'                                   => 'Invitation',
			$kind === 'contact_confirm'                          => 'Confirm a contact address',
			$kind === 'contact_changed', $kind === 'contact_changed_admin' => 'Contact address changed',
			$kind === 'test'                                     => 'Test message',
			$kind === 'notify.security', str_starts_with($kind, 'notice.') => 'Security notice',
			str_contains($kind, 'summary')                       => 'Daily summary',
			str_starts_with($kind, 'notify')                     => 'Notification',
			default                                              => $kind,
			};
		}

	public static function stateWords(string $state): string
		{
		return match ($state)
			{
			'waiting' => 'Waiting',
			'sending' => 'Sending',
			'sent'    => 'Sent',
			'failed'  => 'Failed',
			default   => $state,
			};
		}

	// ============================================================= search

	/**
	 * @return array{state:string, words:string, buildKind:?string, unread:int, docs:int}
	 *         state: 'never', 'building', 'old' (older word rules), 'ready'
	 */
	public function searchView(): array
		{
		$this->guard->require('settings.manage');

		$aid = $this->tenant->accountId();
		$s   = $this->sweep->state($aid);
		$c   = $this->sweep->counts($aid);

		$state = match (true)
			{
			$s === null                              => 'never',
			$s['building'] === 'yes'                 => 'building',
			(int) $s['rules'] !== SearchWords::RULES => 'old',
			default                                  => 'ready',
			};

		return [
			'state'     => $state,
			'words'     => match ($state)
				{
				'never'    => 'Not built yet. The background build makes it within a few minutes.',
				'building' => 'Being built by the background build.',
				'old'      => 'Built with older word rules; the background build is replacing it.',
				default    => 'Up to date.',
				},
			'buildKind' => $s !== null && $s['building'] === 'yes' ? ($s['build_kind'] === null ? 'the start' : (string) $s['build_kind']) : null,
			'unread'    => $c['unread'],
			'docs'      => $c['docs'],
			];
		}

	/**
	 * Rebuild (Q21 A): false when the search lock was busy for LOCK_WAIT
	 * seconds (the sweep is working on this account; try again in a
	 * minute).
	 */
	public function rebuild(): bool
		{
		$this->guard->require('settings.manage');

		$aid = $this->tenant->accountId();

		if (!$this->sweep->startOver($aid, self::LOCK_WAIT))
			{
			return false;
			}

		$this->log->record('search.rebuild_asked', 'site', null, null, []);

		return true;
		}

	private function viewerZone(): string
		{
		$me = $this->guard->actorId();

		return $me === null ? 'UTC' : $this->access->timezone($me);
		}
	}
