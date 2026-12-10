<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use Bfm\Core\Db\TenantRepository;

/**
 * The account's mail as the Mail tab shows it (C8 Q20 A, plan section 9):
 * what was sent, what is waiting, what failed, for the days CleanupJob
 * keeps a row (MAIL_KEPT_DAYS, P-2 A), and "Send again" for a failed one.
 *
 * Reads and one change, all scoped to the bound account. Never returns a
 * message's text: only whether it is still kept (a sent mail's is emptied
 * at the next hourly cleanup; a failed one's is kept so it can go again).
 *
 * Machinery: SiteAdminService holds it after settings.manage is checked;
 * never on Deps.
 */
final class MailLog extends TenantRepository
	{
	private const COLUMNS = 'id, kind, to_address, to_name, subject, state, attempts, last_error,'
		. ' UNIX_TIMESTAMP(created_at) AS created, UNIX_TIMESTAMP(sent_at) AS sent,'
		. " (body_html <> '' OR body_text <> '') AS has_text";

	protected function table(): string
		{
		return 'mail_queue';
		}

	/**
	 * Every failed mail, newest first, up to $limit.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function failed(int $limit): array
		{
		$rows = $this->scoped(
			'SELECT ' . self::COLUMNS . " FROM {T} WHERE {SCOPE} AND state = 'failed' ORDER BY id DESC LIMIT " . max(1, min(500, $limit)),
		)->fetchAll();

		return array_map(self::row(...), $rows);
		}

	/**
	 * Everything else (waiting, sending, sent), newest first, one page.
	 *
	 * @return array{rows: list<array<string,mixed>>, total:int}
	 */
	public function others(int $offset, int $limit): array
		{
		$total = (int) $this->scoped("SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND state <> 'failed'")->fetchColumn();
		$rows  = $this->scoped(
			'SELECT ' . self::COLUMNS . " FROM {T} WHERE {SCOPE} AND state <> 'failed' ORDER BY id DESC"
			. ' LIMIT ' . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
		)->fetchAll();

		return ['rows' => array_map(self::row(...), $rows), 'total' => $total];
		}

	/** @return array<string,int> state => count */
	public function counts(): array
		{
		$out = ['waiting' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0];

		foreach ($this->scoped('SELECT state, COUNT(*) AS n FROM {T} WHERE {SCOPE} GROUP BY state')->fetchAll() as $r)
			{
			$out[(string) $r['state']] = (int) $r['n'];
			}

		return $out;
		}

	/** @return array<string,mixed>|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT ' . self::COLUMNS . ' FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::row($r);
		}

	/**
	 * "Send again": a failed mail whose text is still kept goes back in the
	 * queue with its tries reset, due now. False when it is not (any longer)
	 * a failed mail with its text, so two clicks queue it once.
	 */
	public function resend(int $id): bool
		{
		return $this->scoped(
			"UPDATE {T} SET state = 'waiting', attempts = 0, last_error = NULL, next_attempt_at = NOW()"
			. " WHERE {SCOPE} AND id = :id AND state = 'failed' AND (body_html <> '' OR body_text <> '')",
			['id' => $id],
		)->rowCount() === 1;
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	private static function row(array $r): array
		{
		return [
			'id'       => (int) $r['id'],
			'kind'     => (string) $r['kind'],
			'to'       => (string) $r['to_address'],
			'toName'   => $r['to_name'] === null ? '' : (string) $r['to_name'],
			'subject'  => (string) $r['subject'],
			'state'    => (string) $r['state'],
			'attempts' => (int) $r['attempts'],
			'error'    => $r['last_error'] === null ? null : MailFailed::safe((string) $r['last_error']),
			'created'  => (int) $r['created'],
			'sent'     => $r['sent'] === null ? null : (int) $r['sent'],
			'hasText'  => (bool) $r['has_text'],
			];
		}
	}
