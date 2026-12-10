<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Mail\Mailer;

/**
 * Notification mail for one account (C6-BUILDPLAN.md section 7): the
 * right-away mail about one thing, and the daily summary. The jobs decide
 * whom and when (NotifyMailJob, SummaryJob); this draws the lines
 * (NotifyLines, so a mail says exactly what the Notifications page says)
 * and queues the mail through B2's Mailer (rendered now, three tries).
 *
 * Every mail carries, in its footer, why it was sent, "Reply on the site"
 * (Q12 A: replies are not read; the sender is the no-reply address),
 * "Stop these emails" (StopLinks) and a link to "Email me about"; and the
 * two headers mail programs use for their own Unsubscribe button
 * (List-Unsubscribe with the stop address; List-Unsubscribe-Post, so the
 * button stops it in one POST without opening a page, RFC 8058).
 *
 * A line whose thing the person can no longer see is never mailed
 * (section 6), with two exceptions whose lines are about the person
 * themself and carry no link: being added to or removed from a project
 * (the person removed is told, decision 4), and security notices.
 *
 * Links are built from app.url, never a request's Host header.
 *
 * Machinery, per account: never on Deps.
 */
final class NotifyMail
	{
	/** Mail kinds in mail_queue (the hourly limit counts NOW). */
	public const NOW     = 'notify.now';
	public const SUMMARY = 'notify.summary';

	/** Kinds mailed even without sight of a thing (see above). */
	private const UNSEEN_OK = ['members'];

	private const TIME_FORMAT = 'M j, g:i A';

	public function __construct(
		private readonly int $accountId,
		private readonly NotifyLines $lines,
		private readonly Mailer $mailer,
		private readonly StopLinks $stop,
		private readonly NotifyKinds $kinds,
		private readonly string $siteUrl,
	)
		{
		}

	public function isSetUp(): bool
		{
		return $this->mailer->isSetUp();
		}

	/**
	 * One right-away mail about one thing (Q9 A: merged by thing).
	 *
	 * @param array{id:int, name:string, email:string, timezone:string} $person
	 * @param list<array<string,mixed>> $rows stored lines about one thing, oldest first
	 * @return array{queued:?int, used:list<int>, unseen:list<int>}
	 *         used: lines in the mail; unseen: lines left out because the
	 *         person can no longer see their thing
	 */
	public function rightAway(array $person, array $rows): array
		{
		[$drawn, $used, $unseen] = $this->draw($person['id'], $rows);

		if ($drawn === [])
			{
			return ['queued' => null, 'used' => [], 'unseen' => $unseen];
			}

		$kept   = array_values(array_filter($rows, static fn (array $r): bool => in_array($r['id'], $used, true)));
		$first  = $kept[0];
		$title  = self::title($drawn[0], $first);
		$where  = $drawn[0]['where'];
		$kind   = self::mainKind($kept);
		$single = count($drawn) === 1 && $drawn[0]['count'] === 1;

		if ($single)
			{
			$subject = NotifyLines::text($drawn[0]);
			}
		else
			{
			$comments = array_filter($kept, static fn (array $r): bool => $r['action'] === 'comment.added' && $r['kind'] !== 'mentioned');
			$subject  = count($comments) === count($kept)
				? count($kept) . ' new ' . bfm_label('comment', true, true, (int) ($first['projectId'] ?? 0)) . ' on ' . $title
				: count($kept) . ' updates on ' . $title;
			}

		if ($where !== null)
			{
			$subject .= ' (' . $where . ')';
			}

		$stopUrl = $this->stop->url($this->siteUrl, $this->accountId, $person['id'], $kind, $person['email']);

		$queued = $this->mailer->queue(self::NOW, $person['email'], 'mail/notify-now', [
			'subject'   => $subject,
			'lines'     => $this->forMail($drawn, $person['timezone']),
			'title'     => $title,
			'thingUrl'  => self::absolute($this->siteUrl, NotifyLines::href($drawn[0])),
			'where'     => $where,
			'reason'    => $this->lines->mailReason($first, self::plainTitle($drawn[0], $first)),
			'stopUrl'   => $stopUrl,
			'stopWhat'  => $this->kinds->name($kind),
			'prefsUrl'  => rtrim($this->siteUrl, '/') . '/account/notifications',
			'listUrl'   => rtrim($this->siteUrl, '/') . '/notifications',
			'name'      => $person['name'],
			], $person['name'], self::headers($stopUrl));

		return ['queued' => $queued, 'used' => $used, 'unseen' => $unseen];
		}

	/**
	 * The daily summary (Q10 A): one mail, grouped by project then thing.
	 *
	 * @param array{id:int, name:string, email:string, timezone:string} $person
	 * @param list<array<string,mixed>> $rows unread 'summary' lines, any order
	 * @return array{queued:?int, used:list<int>, unseen:list<int>}
	 */
	public function summary(array $person, array $rows): array
		{
		// Project, then thing, then time: lines about one thing sit together
		// and group as the page groups them.
		usort($rows, static fn (array $a, array $b): int =>
			[$a['projectId'] ?? 0, $a['thingType'], $a['thingId'] ?? 0, $a['id']]
			<=> [$b['projectId'] ?? 0, $b['thingType'], $b['thingId'] ?? 0, $b['id']]);

		[$drawn, $used, $unseen] = $this->draw($person['id'], $rows);

		if ($drawn === [])
			{
			return ['queued' => null, 'used' => [], 'unseen' => $unseen];
			}

		$byId     = [];
		$sections = [];

		foreach ($rows as $r)
			{
			$byId[$r['id']] = $r;
			}

		foreach ($this->forMail($drawn, $person['timezone']) as $i => $line)
			{
			$d    = $drawn[$i];
			$head = $d['where'] ?? ($byId[$d['id']]['thingType'] === 'project' ? self::plainTitle($d, $byId[$d['id']]) : null) ?? 'Other';

			$sections[$head][] = $line;
			}

		$out = [];

		foreach ($sections as $head => $lines)
			{
			$out[] = ['name' => (string) $head, 'lines' => $lines];
			}

		$n       = count($drawn);
		$stopUrl = $this->stop->url($this->siteUrl, $this->accountId, $person['id'], StopLinks::SUMMARY, $person['email']);

		$queued = $this->mailer->queue(self::SUMMARY, $person['email'], 'mail/notify-summary', [
			'subject'  => 'Your daily summary: ' . $n . ($n === 1 ? ' update' : ' updates'),
			'sections' => $out,
			'count'    => $n,
			'stopUrl'  => $stopUrl,
			'prefsUrl' => rtrim($this->siteUrl, '/') . '/account/notifications',
			'listUrl'  => rtrim($this->siteUrl, '/') . '/notifications',
			'name'     => $person['name'],
			], $person['name'], self::headers($stopUrl));

		return ['queued' => $queued, 'used' => $used, 'unseen' => $unseen];
		}

	/**
	 * The two unsubscribe headers for a stop address (RFC 2369, RFC 8058).
	 *
	 * @return array<string,string>
	 */
	public static function headers(string $stopUrl): array
		{
		return [
			'List-Unsubscribe'      => '<' . $stopUrl . '>',
			'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
			];
		}

	// ============================================================ helpers

	/**
	 * Groups and draws the rows; splits off lines whose thing the person
	 * can no longer see.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return array{0:list<array<string,mixed>>, 1:list<int>, 2:list<int>} drawn (visible only), used ids, unseen ids
	 */
	private function draw(int $userId, array $rows): array
		{
		$groups = NotificationService::group($rows);
		$all    = $this->lines->render($userId, $groups);
		$drawn  = [];
		$used   = [];
		$unseen = [];

		foreach ($all as $i => $line)
			{
			$ids  = array_map(static fn (array $r): int => (int) $r['id'], $groups[$i]);
			$kind = (string) $groups[$i][0]['kind'];
			$ok   = $line['seen'] || in_array($kind, self::UNSEEN_OK, true)
				|| ($this->kinds->has($kind) && $this->kinds->isSecurity($kind));

			if ($ok)
				{
				$drawn[] = $line;
				$used    = array_merge($used, $ids);
				}
			else
				{
				$unseen = array_merge($unseen, $ids);
				}
			}

		return [$drawn, $used, $unseen];
		}

	/**
	 * Drawn lines in the shape the mail templates print: plain sentences,
	 * full addresses, times in the person's zone.
	 *
	 * @param list<array<string,mixed>> $drawn
	 * @return list<array{text:string, parts:list<array{text:string, href:?string}>, excerpt:?string, at:string, items:list<array{text:string, href:?string, excerpt:?string, at:string}>}>
	 */
	private function forMail(array $drawn, string $timezone): array
		{
		$out = [];

		foreach ($drawn as $l)
			{
			$items = [];

			foreach ($l['children'] as $c)
				{
				$items[] = [
					'text'    => NotifyLines::text($c),
					'href'    => self::absolute($this->siteUrl, NotifyLines::href($c)),
					'excerpt' => $c['excerpt'],
					'at'      => self::localTime((string) $c['at'], $timezone),
					];
				}

			$out[] = [
				'text'    => NotifyLines::text($l),
				'parts'   => array_map(fn (array $p): array => ['text' => (string) $p['text'], 'href' => self::absolute($this->siteUrl, $p['href'])], $l['parts']),
				'excerpt' => $l['excerpt'],
				'at'      => self::localTime((string) $l['at'], $timezone),
				'items'   => $items,
				];
			}

		return $out;
		}

	/** The kind most of the lines are; the first such on a tie. */
	private static function mainKind(array $rows): string
		{
		$n = [];

		foreach ($rows as $r)
			{
			$n[$r['kind']] = ($n[$r['kind']] ?? 0) + 1;
			}

		$best = (string) $rows[0]['kind'];

		foreach ($n as $kind => $count)
			{
			if ($count > $n[$best])
				{
				$best = (string) $kind;
				}
			}

		return $best;
		}

	/** The thing as the sentence names it: “Essay”, or "your login". */
	private static function title(array $drawn, array $row): string
		{
		$t = self::plainTitle($drawn, $row);

		return $t !== null ? '“' . $t . '”' : ($row['thingType'] === 'user' ? 'your login' : 'something');
		}

	private static function plainTitle(array $drawn, array $row): ?string
		{
		foreach ($drawn['parts'] as $p)
			{
			if ($p['href'] !== null)
				{
				return trim((string) $p['text'], '“”');
				}
			}

		return $row['thingName'] !== null && $row['thingName'] !== '' ? (string) $row['thingName'] : null;
		}

	private static function absolute(string $siteUrl, ?string $href): ?string
		{
		return $href === null ? null : rtrim($siteUrl, '/') . $href;
		}

	/** A stored UTC time in the person's zone. */
	public static function localTime(string $utc, string $timezone): string
		{
		try
			{
			$zone = new \DateTimeZone($timezone);
			}
		catch (\Exception)
			{
			$zone = new \DateTimeZone('UTC');
			}

		$t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($utc, 0, 19), new \DateTimeZone('UTC'));

		return $t === false ? $utc : $t->setTimezone($zone)->format(self::TIME_FORMAT);
		}
	}
