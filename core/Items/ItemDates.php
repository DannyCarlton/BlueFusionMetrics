<?php
declare(strict_types=1);

namespace Bfm\Core\Items;

/**
 * Due days and due moments (C2-BUILDPLAN.md section 6; Q4 B). No database;
 * static only, so the service, the pages and the tests share one answer.
 *
 *   due_on   a day with no time, zone-free (as projects). For sorting and
 *            "overdue" it counts as the END of that day in the viewer's zone.
 *   due_at   a moment, stored in UTC, shown in the viewer's zone.
 *
 * At most one of the two is set; the service refuses both.
 */
final class ItemDates
	{
	/**
	 * What a form's due day and optional time become, in the editor's zone.
	 * Null day = no due date. Throws ItemRefused on a bad day or time.
	 *
	 * @return array{due_on:?string, due_at:?string}
	 */
	public static function fromForm(?string $day, ?string $time, \DateTimeZone $zone): array
		{
		$day  = trim((string) $day);
		$time = trim((string) $time);

		if ($day === '')
			{
			if ($time !== '')
				{
				throw new ItemRefused('A due time needs a due date.', ['due_on' => 'Give the day as well as the time.']);
				}

			return ['due_on' => null, 'due_at' => null];
			}

		if (!self::isDay($day))
			{
			throw new ItemRefused('Due date: use a real date (year-month-day).', ['due_on' => 'Use a real date (year-month-day).']);
			}

		if ($time === '')
			{
			return ['due_on' => $day, 'due_at' => null];
			}

		if (preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $time) !== 1)
			{
			throw new ItemRefused('Due time: use hours and minutes (14:30).', ['due_time' => 'Use hours and minutes, like 14:30.']);
			}

		$local = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$day} {$time}", $zone);

		if ($local === false)
			{
			throw new ItemRefused('That due date and time do not exist.', ['due_time' => 'That time does not exist on that day.']);
			}

		return ['due_on' => null, 'due_at' => $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
		}

	/**
	 * The day a due date falls on for someone in $zone: due_on itself, or
	 * due_at's day there. For "due before start" and grouping.
	 */
	public static function dueDay(?string $dueOn, ?string $dueAt, \DateTimeZone $zone): ?string
		{
		if ($dueOn !== null)
			{
			return $dueOn;
			}

		return $dueAt === null ? null : self::utc($dueAt)->setTimezone($zone)->format('Y-m-d');
		}

	/**
	 * The moment it is due, as a UTC timestamp, for sorting and "overdue":
	 * due_at itself, or the end of due_on in $zone. Null when undated.
	 */
	public static function dueMoment(?string $dueOn, ?string $dueAt, \DateTimeZone $zone): ?int
		{
		if ($dueAt !== null)
			{
			return self::utc($dueAt)->getTimestamp();
			}

		if ($dueOn === null)
			{
			return null;
			}

		$end = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$dueOn} 23:59:59", $zone);

		return $end === false ? null : $end->getTimestamp();
		}

	/**
	 * What a page shows, in the viewer's zone.
	 *
	 * @return array{day:string, time:?string, moment:int, overdue:bool}|null
	 */
	public static function view(?string $dueOn, ?string $dueAt, \DateTimeZone $zone, int $now): ?array
		{
		$moment = self::dueMoment($dueOn, $dueAt, $zone);

		if ($moment === null)
			{
			return null;
			}

		return [
			'day'     => (string) self::dueDay($dueOn, $dueAt, $zone),
			'time'    => $dueAt === null ? null : self::utc($dueAt)->setTimezone($zone)->format('H:i'),
			'moment'  => $moment,
			'overdue' => $moment < $now,
			];
		}

	/**
	 * Which of the four times a due date falls in: 'overdue', 'today', 'week'
	 * (the seven days after today) or 'later'. One answer for "Due for you",
	 * the numbers beside a title and the item list those numbers open
	 * (LOOK Part 5), so a number is always the length of its list.
	 *
	 * @param array{day:string, time:?string, moment:int, overdue:bool} $due view()'s answer
	 * @param string $today the viewer's day
	 */
	public static function when(array $due, string $today): string
		{
		return match (true)
			{
			$due['overdue']                       => 'overdue',
			$due['day'] <= $today                 => 'today',
			$due['day'] <= self::weekEnd($today) => 'week',
			default                               => 'later',
			};
		}

	/** The last of the seven days after $today. */
	public static function weekEnd(string $today): string
		{
		return (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))->modify('+7 days')->format('Y-m-d');
		}

	/** The day it is for someone in $zone. */
	public static function today(\DateTimeZone $zone, int $now): string
		{
		return (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
		}

	public static function isDay(string $v): bool
		{
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, new \DateTimeZone('UTC'));

		return $d !== false && $d->format('Y-m-d') === $v;
		}

	private static function utc(string $v): \DateTimeImmutable
		{
		return new \DateTimeImmutable($v, new \DateTimeZone('UTC'));
		}
	}
