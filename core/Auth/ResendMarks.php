<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\TenantRepository;

/**
 * "N an hour" limits on mail a person can ask for again (C8, the
 * regardless list: "Resend the confirmation link" for a contact address,
 * 3 an hour per person; B2 noted it had none). Table resend_marks
 * (migration 0015): one row per resend, by person and kind.
 *
 * Kept general so another "N an hour" limit reuses it: a kind is a short
 * name ('contact_confirm'). CleanupJob deletes rows older than a day.
 * Every time is the database's clock.
 *
 * Machinery: ContactService holds it; never on Deps.
 */
final class ResendMarks extends TenantRepository
	{
	/** "Resend the confirmation link": this many an hour per person. */
	public const CONTACT_CONFIRM_PER_HOUR = 3;

	protected function table(): string
		{
		return 'resend_marks';
		}

	/** How many times $userId asked for $kind in the last hour. */
	public function lastHour(int $userId, string $kind): int
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND user_id = :u AND kind = :k AND created_at > NOW() - INTERVAL 1 HOUR',
			['u' => $userId, 'k' => $kind],
		)->fetchColumn();
		}

	/** Minutes until the oldest of the last hour's marks is an hour old (at least 1). */
	public function minutesUntilFree(int $userId, string $kind): int
		{
		$s = $this->scoped(
			'SELECT TIMESTAMPDIFF(SECOND, NOW(), MIN(created_at) + INTERVAL 1 HOUR) FROM {T}'
			. ' WHERE {SCOPE} AND user_id = :u AND kind = :k AND created_at > NOW() - INTERVAL 1 HOUR',
			['u' => $userId, 'k' => $kind],
		)->fetchColumn();

		return max(1, (int) ceil(((int) $s) / 60));
		}

	public function record(int $userId, string $kind): void
		{
		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

		$this->insertScoped(['user_id' => $userId, 'kind' => mb_substr($kind, 0, 30, 'UTF-8'), 'created_at' => $now]);
		}
	}
