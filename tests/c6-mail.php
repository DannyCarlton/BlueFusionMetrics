<?php
declare(strict_types=1);

/**
 * C6 self-test, sections MH, ML, MN, MS, MD, MX, MP: Part 3's mail
 * (C6-BUILDPLAN.md sections 7-9; build steps 8-11), against the real
 * database in a throwaway account removed at the end. Included by
 * bin/c6-selftest.php, which supplies $check(name, ok, detail),
 * $throws(fn, class) and $basePath.
 *
 * Mail is queued, never sent, here: the checks read mail_queue.
 *
 * The people:
 *   Owner   makes the projects
 *   Pat     Lead of English; does the changes
 *   Anna    Contributor in English; confirmed address; America/Chicago
 *   Ben     Contributor in English; no address
 *   Dad     Contributor in English; confirmed address; responsible for
 *           Anna with copies on
 *
 *   MH the two unsubscribe headers: only those, stored, rebuilt, in the bytes
 *   ML stop links: signed, refused when anything differs
 *   MN right-away mail: the wait, one mail per thing, merged, read and
 *      unseen dropped, late to the summary (security excepted), the
 *      hourly limit, a choice changed since, nobody to mail
 *   MS the daily summary: the hour in the person's zone, once a day, lines
 *      after the hour wait, read ones left out, nothing on an empty day
 *   MD due reminders: when (pure), once per date, again for a new date,
 *      none when done, copies
 *   MX security notices: line and mail, the choice, a lockout once, an
 *      unknown name, set-password's notice
 *   MP the stop page: view, stop, already, undo, the summary's link,
 *      refused links, logged as the person
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Container;
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\Message;
use Bfm\Core\Mail\MimeBuilder;
use Bfm\Core\Notify\DueJob;
use Bfm\Core\Notify\NotificationService;
use Bfm\Core\Notify\NotifyMail;
use Bfm\Core\Notify\NotifyMailJob;
use Bfm\Core\Notify\StopLinks;
use Bfm\Core\Notify\SummaryJob;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	// ======================================================= MH, ML (no DB)
	$m = new Message('notify.now', 'a@example.com', 'Hi', '', 'Text', '', NotifyMail::headers('https://site.example/mail/stop?u=1&k=comment&s=x'));
	$check('MH a message carries the two unsubscribe headers', $m->headers['List-Unsubscribe'] === '<https://site.example/mail/stop?u=1&k=comment&s=x>'
		&& $m->headers['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click');
	$check('MH no other extra header is accepted (Bcc)', $throws(static fn () => new Message('x', 'a@example.com', 'Hi', '', 'T', '', ['Bcc' => 'b@example.com']), \InvalidArgumentException::class));
	$check('MH a header value with a line break is refused', $throws(static fn () => new Message('x', 'a@example.com', 'Hi', '', 'T', '', ['List-Unsubscribe' => "<a>\r\nBcc: b@example.com"]), \InvalidArgumentException::class));
	$built = (new MimeBuilder('noreply@site.example', 'Site'))->build($m);
	$check('MH the bytes hold both headers, unfolded', str_contains($built->toBytes(), "List-Unsubscribe: <https://site.example/mail/stop?u=1&k=comment&s=x>\r\n")
		&& $built->header('List-Unsubscribe-Post') === 'List-Unsubscribe=One-Click');
	$check('MH a message without them has none', (new MimeBuilder('noreply@site.example'))->build(new Message('x', 'a@example.com', 'Hi', '', 'T'))->header('List-Unsubscribe') === null);

	$stop = new StopLinks(str_repeat('ab', 32));
	$sig  = $stop->sign(5, 7, 'comment', 'Anna@Example.com');
	$check('ML a signature is 43 base64url characters', preg_match('/\A[A-Za-z0-9_-]{43}\z/', $sig) === 1);
	$check('ML it verifies (address case does not matter)', $stop->verify(5, 7, 'comment', 'anna@example.com', $sig));
	$check('ML another person, kind, account or address: refused',
		!$stop->verify(5, 8, 'comment', 'anna@example.com', $sig) && !$stop->verify(5, 7, 'done', 'anna@example.com', $sig)
		&& !$stop->verify(6, 7, 'comment', 'anna@example.com', $sig) && !$stop->verify(5, 7, 'comment', 'new@example.com', $sig));
	$check('ML another secret: refused', !(new StopLinks(str_repeat('cd', 32)))->verify(5, 7, 'comment', 'anna@example.com', $sig));
	$check('ML a malformed signature: refused', !$stop->verify(5, 7, 'comment', 'anna@example.com', 'short') && !$stop->verify(5, 7, 'comment', 'anna@example.com', $sig . 'x'));
	$check('ML the address is app.url\'s, with u, k, s', str_starts_with($stop->url('https://site.example/pm/', 5, 7, 'comment', 'anna@example.com'), 'https://site.example/pm/mail/stop?u=7&k=comment&s='));
	$check('ML a site without a usable secret key is refused', $throws(static fn () => new StopLinks('short'), \LogicException::class));
	$check('MP the address is shortened on the page', NotificationService::maskAddress('anna@example.com') === 'a…@example.com');

	// ===================================================== MD which() (pure)
	$utc = new \DateTimeZone('UTC');
	$chi = new \DateTimeZone('America/Chicago');
	$at  = static fn (string $s): \DateTimeImmutable => new \DateTimeImmutable($s, $utc);
	// 2026-10-19 13:00 UTC = 08:00 in Chicago (CDT, UTC-5)
	$check('MD due tomorrow, at the hour: "tomorrow"', DueJob::which('2026-10-20', null, $at('2026-10-19 13:00:00'), $chi, 7) === 'tomorrow');
	$check('MD due tomorrow, before the hour: nothing yet', DueJob::which('2026-10-20', null, $at('2026-10-19 11:00:00'), $chi, 7) === null);
	$check('MD due today: nothing', DueJob::which('2026-10-19', null, $at('2026-10-19 13:00:00'), $chi, 7) === null);
	$check('MD the day after, at the hour: "overdue"', DueJob::which('2026-10-18', null, $at('2026-10-19 13:00:00'), $chi, 7) === 'overdue');
	$check('MD the day after, before the hour: nothing yet', DueJob::which('2026-10-18', null, $at('2026-10-19 11:00:00'), $chi, 7) === null);
	$check('MD two days after, any hour: "overdue"', DueJob::which('2026-10-17', null, $at('2026-10-19 06:00:00'), $chi, 7) === 'overdue');
	$check('MD more than 3 days after: nothing (no old backlog)', DueJob::which('2026-10-15', null, $at('2026-10-19 13:00:00'), $chi, 7) === null);
	// 2026-10-21 03:00 UTC is 22:00 on Oct 20 in Chicago: due on the 20th there.
	$check('MD a due time is due on its day in the person\'s zone', DueJob::which(null, '2026-10-21 03:00:00', $at('2026-10-19 13:00:00'), $chi, 7) === 'tomorrow'
		&& DueJob::which(null, '2026-10-21 03:00:00', $at('2026-10-19 13:00:00'), $utc, 7) === null);
	$check('MD across the clock change (Nov 1): still one day', DueJob::which('2026-11-02', null, $at('2026-11-01 14:00:00'), $chi, 7) === 'tomorrow');

	// ============================================================ the DB
	$boot = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($boot);
	$pdo = $boot->get(\PDO::class);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	if (!$boot->get(Mailer::class)->isSetUp())
		{
		$check('MN mail is set up on this site (the rest needs it)', false, 'transport is none');
		return;
		}

	$accountId = null;

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c6-mail', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant   = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, \Bfm\Core\Auth\AuthConfig::fromConfig([]));
		$cfg      = bfm_config();

		$as = static function (int $uid) use ($basePath, $cfg, $accountId, $sessions): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$new          = $sessions->create($uid, 'browser', 'password', '192.0.2.7', 'c6-selftest');
			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};

		$mkUser = static function (string $login, string $name, ?string $email, ?string $tz) use ($pdo, $accountId, $keys): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at,'
				. ' contact_email, contact_verified_at, timezone)'
				. ' VALUES (:a, :l, :d, :h, :lim, 0, 1, NOW(), :e, ' . ($email === null ? 'NULL' : 'NOW()') . ', :tz)'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full'], 'e' => $email, 'tz' => $tz]);
			$id = (int) $pdo->lastInsertId();
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $accountId, 'u' => $id, 'r' => $keys['basic']]);

			return $id;
			};

		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => 'owner@c6m.local', 'd' => 'Owner', 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
		$owner = (int) $pdo->lastInsertId();
		$pat   = $mkUser('pat@c6m.local', 'Pat', null, null);
		$anna  = $mkUser('anna@c6m.local', 'Anna', 'anna@c6m.example', 'America/Chicago');
		$ben   = $mkUser('ben@c6m.local', 'Ben', null, null);
		$dad   = $mkUser('dad@c6m.local', 'Dad', 'dad@c6m.example', 'America/Chicago');

		$O       = $as($owner);
		$course  = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']];
		$english = $O->get(ProjectService::class)->create(['name' => 'English', 'levels' => $course], null);
		$members = $O->get(MembershipService::class);
		$members->add($english, $pat, $keys['lead']);

		foreach ([$anna, $ben, $dad] as $u)
			{
			$members->add($english, $u, $keys['contributor']);
			}

		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (:a, :u, :f, NULL, NOW(), 1)',
			['a' => $accountId, 'u' => $dad, 'f' => $anna]);

		$jobs = [];

		foreach ($boot->get(JobRegistry::class)->all() as $j)
			{
			$jobs[$j->name()] = $j;
			}

		$check('MN the jobs run in order: notify, due, right-away, summary, then the mail sender',
			array_slice(array_keys($jobs), 0, 5) === ['notify', 'notify.due', 'notify.mail', 'notify.summary', 'mail'], implode(',', array_keys($jobs)));

		/** @var NotifyMailJob $mailJob */
		$mailJob = $jobs['notify.mail'];
		/** @var SummaryJob $summaryJob */
		$summaryJob = $jobs['notify.summary'];
		/** @var DueJob $dueJob */
		$dueJob = $jobs['notify.due'];

		$acct = static fn () => ($boot->get('notify.accountFor'))($accountId);
		$run  = static fn (): array => $jobs['notify']->runAccount($accountId);
		$run();

		$lines = static fn (int $uid): array => $q(
			'SELECT id, kind, mail_state, read_at, why FROM notifications WHERE account_id = :a AND user_id = :u ORDER BY id',
			['a' => $accountId, 'u' => $uid],
		)->fetchAll();
		$mails = static fn (string $to, string $kind = 'notify.now'): array => $q(
			'SELECT id, subject, headers, body_text, body_html FROM mail_queue WHERE account_id = :a AND to_address = :t AND kind = :k ORDER BY id',
			['a' => $accountId, 't' => $to, 'k' => $kind],
		)->fetchAll();
		$last = static function (int $uid) use ($lines): string
			{
			$all = $lines($uid);

			return $all === [] ? '' : (string) $all[count($all) - 1]['mail_state'];
			};
		$due = static function (int $uid, string $ago = '1 MINUTE') use ($q, $accountId): void
			{
			$q("UPDATE notifications SET mail_due_at = NOW() - INTERVAL {$ago} WHERE account_id = :a AND user_id = :u AND mail_state = 'waiting'",
				['a' => $accountId, 'u' => $uid]);
			};
		$pref = static function (int $uid, string $kind, ?string $d) use ($q, $accountId): void
			{
			$q('DELETE FROM notify_prefs WHERE account_id = :a AND user_id = :u AND kind = :k', ['a' => $accountId, 'u' => $uid, 'k' => $kind]);

			if ($d !== null)
				{
				$q('INSERT INTO notify_prefs (account_id, user_id, kind, delivery, updated_at) VALUES (:a, :u, :k, :d, NOW())',
					['a' => $accountId, 'u' => $uid, 'k' => $kind, 'd' => $d]);
				}
			};

		$I = $as($pat)->get(ItemService::class);
		$C = $as($ben)->get(CommentService::class);

		// ================================================================ MN
		$essay = $I->create($english, null, ['title' => 'Essay'], [$anna])[0];
		$run();

		$l = $lines($anna);
		$check('MN a right-away line waits 10 minutes', count($l) === 1 && $l[0]['mail_state'] === 'waiting'
			&& (int) $one('SELECT TIMESTAMPDIFF(MINUTE, created_at, mail_due_at) FROM notifications WHERE id = :i', ['i' => $l[0]['id']]) === 10);

		$r = $mailJob->person($acct(), $anna);
		$check('MN before the 10 minutes: nothing sent', $r['mails'] === 0 && $mails('anna@c6m.example') === []);

		$due($anna);
		$r = $mailJob->person($acct(), $anna);
		$m = $mails('anna@c6m.example');
		$check('MN when due: one mail, the line marked sent', $r['mails'] === 1 && count($m) === 1 && $lines($anna)[0]['mail_state'] === 'sent');
		$check('MN its subject is the line\'s sentence and the project', ($m[0]['subject'] ?? '') === 'Pat added “Essay” and assigned you (English)', (string) ($m[0]['subject'] ?? ''));
		$h = json_decode((string) ($m[0]['headers'] ?? ''), true);
		$check('MN it carries the stop address in List-Unsubscribe, with One-Click',
			is_array($h) && str_contains((string) ($h['List-Unsubscribe'] ?? ''), '/mail/stop?u=' . $anna . '&k=assigned&s=') && ($h['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click');
		$text = (string) ($m[0]['body_text'] ?? '');
		$check('MN the mail links to the item, says why, "reply on the site", "Stop these emails"',
			str_contains($text, '/projects/' . $english . '/items/' . $essay) && str_contains($text, 'You are assigned to “Essay”.')
			&& str_contains($text, 'reply on the site') && str_contains($text, 'Stop these emails'), substr($text, 0, 600));
		$check('MN Dad gets a copy line (copies on), naming Anna', (static function () use ($lines, $dad): bool
			{
			foreach ($lines($dad) as $x)
				{
				if ($x['why'] === 'copy')
					{
					return true;
					}
				}

			return false;
			})());

		// merge: three comments, one mail
		$pref($anna, 'comment', 'now');
		$C->add('item', $essay, 'First.');
		$C->add('item', $essay, 'Second.');
		$C->add('item', $essay, 'Third.');
		$run();
		$due($anna);
		$r = $mailJob->person($acct(), $anna);
		$m = $mails('anna@c6m.example');
		$check('MN three comments on one thing: one mail', $r['mails'] === 1 && count($m) === 2, json_encode($r));
		$check('MN its subject: "3 new comments on “Essay” (English)"', ($m[1]['subject'] ?? '') === '3 new comments on “Essay” (English)', (string) ($m[1]['subject'] ?? ''));
		$check('MN the mail holds each comment\'s words', str_contains((string) ($m[1]['body_text'] ?? ''), 'Third.') && str_contains((string) ($m[1]['body_text'] ?? ''), 'First.'));
		$check('MN Q-B: it says why, not "involved": You are assigned to “Essay”.', str_contains((string) ($m[1]['body_text'] ?? ''), 'You are assigned to “Essay”.')
			&& !str_contains((string) ($m[1]['body_text'] ?? ''), 'involved'), substr((string) ($m[1]['body_text'] ?? ''), -500));
		$whyList = array_column($as($anna)->get(NotificationService::class)->page()['lines'], 'why');
		$check('MN Q-B: the list says "you’re assigned" for those comments', in_array('you’re assigned', $whyList, true) && !in_array('involved', $whyList, true), implode(', ', $whyList));
		$check('MQ the queue keeps the name with the address (0013, Q-A)', $one('SELECT to_name FROM mail_queue WHERE id = :i', ['i' => $m[0]['id']]) === 'Anna'
			&& $one('SELECT to_name FROM mail_queue WHERE id = :i', ['i' => $m[1]['id']]) === 'Anna');

		// read: dropped
		$C->add('item', $essay, 'Fourth.');
		$run();
		$q('UPDATE notifications SET read_at = NOW() WHERE account_id = :a AND user_id = :u AND read_at IS NULL', ['a' => $accountId, 'u' => $anna]);
		$due($anna);
		$r = $mailJob->person($acct(), $anna);
		$check('MN a line already read: no mail, marked skipped', $r['mails'] === 0 && $last($anna) === 'skipped' && count($mails('anna@c6m.example')) === 2);

		// unseen: the item in the bin
		$C->add('item', $essay, 'Fifth.');
		$run();
		$q('UPDATE items SET deleted_at = NOW() WHERE id = :i', ['i' => $essay]);
		$due($anna);
		$r = $mailJob->person($acct(), $anna);
		$check('MN a line whose thing is gone from sight: no mail, skipped', $r['mails'] === 0 && $last($anna) === 'skipped' && count($mails('anna@c6m.example')) === 2);
		$q('UPDATE items SET deleted_at = NULL WHERE id = :i', ['i' => $essay]);

		// a choice changed since the line was made
		$C->add('item', $essay, 'Sixth.');
		$run();
		$pref($anna, 'comment', 'off');
		$due($anna);
		$mailJob->person($acct(), $anna);
		$check('MN changed to Don\'t email since: dropped', $last($anna) === 'skipped');
		$pref($anna, 'comment', 'now');
		$C->add('item', $essay, 'Seventh.');
		$run();
		$pref($anna, 'comment', 'summary');
		$due($anna);
		$mailJob->person($acct(), $anna);
		$check('MN changed to the daily summary since: moved there', $last($anna) === 'summary');
		$pref($anna, 'comment', 'now');

		// late: to the summary, security excepted
		$C->add('item', $essay, 'Eighth.');
		$run();
		$q("INSERT INTO notifications (account_id, user_id, log_id, action, kind, why, thing_type, thing_id, details, created_at, mail_state, mail_due_at)
			VALUES (:a, :u, NULL, 'security.notice', 'sec_locked_out', 'for_you', 'user', :u2, '{}', NOW() - INTERVAL 3 HOUR, 'waiting', NOW() - INTERVAL 2 HOUR)",
			['a' => $accountId, 'u' => $anna, 'u2' => $anna]);
		$secId = (int) $pdo->lastInsertId();
		$due($anna, '2 HOUR');
		$moved = $mailJob->moveLate();
		$states = array_column($lines($anna), 'mail_state', 'id');
		$check('MN over an hour late: into the summary, not mailed', $moved >= 1 && $states[max(array_diff(array_keys($states), [$secId]))] === 'summary');
		$check('MN a late security notice still goes right away', ($states[$secId] ?? '') === 'waiting');
		$mailJob->person($acct(), $anna);
		$check('MN ... and is mailed', $one('SELECT mail_state FROM notifications WHERE id = :i', ['i' => $secId]) === 'sent');

		// the hourly limit
		$before = count($mails('anna@c6m.example'));

		for ($i = 0; $i < NotifyMailJob::HOURLY_LIMIT; $i++)
			{
			$q("INSERT INTO mail_queue (account_id, kind, to_address, subject, body_html, body_text, state, attempts, next_attempt_at, created_at)
				VALUES (:a, 'notify.now', 'anna@c6m.example', 'filler', '', 'filler', 'sent', 1, NOW(), NOW())", ['a' => $accountId]);
			}

		$C->add('item', $essay, 'Ninth.');
		$run();
		$due($anna);
		$r = $mailJob->person($acct(), $anna);
		$check('MN after 30 mails in an hour: the rest go to the summary', $r['mails'] === 0 && $r['held'] >= 1 && $last($anna) === 'summary');
		$q("DELETE FROM mail_queue WHERE account_id = :a AND subject = 'filler'", ['a' => $accountId]);

		// nobody to mail: Ben has no address
		$story = $I->create($english, null, ['title' => 'Story'], [$ben])[0];
		$run();
		$due($ben);
		$r = $mailJob->person($acct(), $ben);
		$check('MN no confirmed address: dropped, the line stays in the list', $r['mails'] === 0 && $lines($ben) !== [] && $last($ben) === 'skipped');

		$check('MN run() across accounts says what it did', is_string($mailJob->run(5)));

		// ================================================================ MS
		$q("UPDATE notifications SET mail_state = 'summarized' WHERE account_id = :a AND user_id = :u AND mail_state = 'summary'", ['a' => $accountId, 'u' => $anna]);
		$pref($anna, 'comment', 'summary');
		$C->add('item', $essay, 'For the summary.');
		$C->add('item', $story, 'Not Anna\'s.');
		$run();

		$tomorrow = (new \DateTimeImmutable((string) $one('SELECT NOW()'), $utc))->modify('+1 day');
		// Chicago clock times, turned into UTC: fixed UTC hours were only right
		// while Chicago is on daylight time (found 2026-10-30, when "the next
		// day" fell on Nov 1, the day it ends: 12:30 UTC was 6:30 AM CST).
		$chiZone  = new \DateTimeZone('America/Chicago');
		$early    = (new \DateTimeImmutable($tomorrow->format('Y-m-d') . ' 06:00:00', $chiZone))->setTimezone($utc); // 6 AM in Chicago
		$late     = (new \DateTimeImmutable($tomorrow->format('Y-m-d') . ' 07:30:00', $chiZone))->setTimezone($utc); // 7:30 AM in Chicago

		$check('MS before the summary hour in the person\'s zone: not yet', $summaryJob->person($acct(), $anna, $early) === 'not yet');
		$res = $summaryJob->person($acct(), $anna, $late);
		$s   = $mails('anna@c6m.example', 'notify.summary');
		$check('MS at the hour: one summary', $res === 'sent' && count($s) === 1, $res);
		$check('MS its subject counts the updates', str_starts_with((string) ($s[0]['subject'] ?? ''), 'Your daily summary: '), (string) ($s[0]['subject'] ?? ''));
		$check('MS grouped under the project, with the comment', str_contains((string) ($s[0]['body_text'] ?? ''), 'English') && str_contains((string) ($s[0]['body_text'] ?? ''), 'For the summary.'));
		$hs = json_decode((string) ($s[0]['headers'] ?? ''), true);
		$check('MS its stop link stops the summary', is_array($hs) && str_contains((string) ($hs['List-Unsubscribe'] ?? ''), '&k=summary&'));
		$check('MS the lines are summarized; last_summary_on set', (int) $one("SELECT COUNT(*) FROM notifications WHERE account_id = :a AND user_id = :u AND mail_state = 'summary'", ['a' => $accountId, 'u' => $anna]) === 0
			&& $one('SELECT last_summary_on FROM users WHERE id = :u', ['u' => $anna]) === $tomorrow->format('Y-m-d'));

		$C->add('item', $essay, 'Later the same day.');
		$run();
		$check('MS once a day: a second try the same day is not yet', $summaryJob->person($acct(), $anna, $late->modify('+3 hours')) === 'not yet');
		$next = $late->setTimezone($chiZone)->modify('+1 day')->setTimezone($utc); // 7:30 AM the next day, whatever the offset
		$q('UPDATE notifications SET read_at = NOW() WHERE account_id = :a AND user_id = :u AND read_at IS NULL', ['a' => $accountId, 'u' => $anna]);
		$res = $summaryJob->person($acct(), $anna, $next);
		$check('MS the next day, everything already read: no mail, lines covered', $res === 'empty' && count($mails('anna@c6m.example', 'notify.summary')) === 1, $res);

		// lines made after today's hour wait for tomorrow's
		$C->add('item', $essay, 'After the hour.');
		$run();
		$now  = new \DateTimeImmutable((string) $one('SELECT NOW()'), $utc);
		$zone = $now->setTimezone($chi);
		$q('UPDATE users SET last_summary_on = NULL, summary_hour = :h WHERE id = :u', ['h' => max(0, (int) $zone->format('G') - 1), 'u' => $anna]);
		$res = (int) $zone->format('G') >= 1 ? $summaryJob->person($acct(), $anna, $now) : 'not yet';
		$check('MS a line made after today\'s hour waits for tomorrow', $res === 'not yet', $res);
		$q('UPDATE users SET summary_hour = 7 WHERE id = :u', ['u' => $anna]);

		// ================================================================ MD
		$q('UPDATE items SET due_on = :d WHERE id = :i', ['d' => $tomorrow->setTimezone($chi)->format('Y-m-d'), 'i' => $essay]);
		$at8  = (new \DateTimeImmutable((string) $one('SELECT NOW()'), $utc))->setTimezone($chi)->setTime(8, 0)->setTimezone($utc);
		$made = $dueJob->runAccount($acct(), $at8);
		$dl   = $q("SELECT user_id, why, mail_state, details FROM notifications WHERE account_id = :a AND kind = 'due' ORDER BY id", ['a' => $accountId])->fetchAll();
		$check('MD due tomorrow: Anna is reminded, right away', $made === 1 && ($dl[0]['user_id'] ?? 0) == $anna && ($dl[0]['mail_state'] ?? '') === 'waiting'
			&& str_contains((string) ($dl[0]['details'] ?? ''), '"tomorrow"'), json_encode($dl));
		$check('MD Dad gets a copy', count($dl) === 2 && ($dl[1]['user_id'] ?? 0) == $dad && ($dl[1]['why'] ?? '') === 'copy');
		$check('MD once per due date', $dueJob->runAccount($acct(), $at8->modify('+30 minutes')) === 0);
		$q('UPDATE items SET due_on = DATE_ADD(due_on, INTERVAL 0 DAY) WHERE id = :i', ['i' => $essay]);
		$q('UPDATE item_due_notices SET due_value = :v WHERE item_id = :i', ['v' => '2000-01-01', 'i' => $essay]);
		$check('MD a changed due date: reminded again', $dueJob->runAccount($acct(), $at8->modify('+45 minutes')) === 1);
		$q('UPDATE items SET completed_at = NOW() WHERE id = :i', ['i' => $essay]);
		$q('DELETE FROM item_due_notices WHERE item_id = :i', ['i' => $essay]);
		$check('MD done before its reminder: none', $dueJob->runAccount($acct(), $at8->modify('+1 hour')) === 0);
		$q('UPDATE items SET completed_at = NULL WHERE id = :i', ['i' => $essay]);

		$NA = $as($anna)->get(NotificationService::class);
		$pageText = implode(' | ', array_map(static fn (array $x): string => implode('', array_column($x['parts'], 'text')), $NA->page()['lines']));
		$check('MD the list says "“Essay” is due tomorrow"', str_contains($pageText, '“Essay” is due tomorrow'), $pageText);

		// ================================================================ MX
		$A        = $as($anna);
		$notices  = $A->get(SecurityNotices::class);
		$secBefore = count($mails('anna@c6m.example', 'notify.security'));
		$notices->passkeyRemoved($anna, 'Phone <key>', '203.0.113.9', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0');
		$sm = $mails('anna@c6m.example', 'notify.security');
		$check('MX passkey removed: a mail with the stop headers', count($sm) === $secBefore + 1 && str_contains((string) (end($sm)['headers'] ?? ''), 'k=sec_passkey_removed'));
		$check('MX the name is escaped in the mail', str_contains((string) (end($sm)['body_html'] ?? ''), 'Phone &lt;key&gt;'));
		$check('MX ... and a line in the list, marked sent', (int) $one("SELECT COUNT(*) FROM notifications WHERE account_id = :a AND user_id = :u AND kind = 'sec_passkey_removed' AND mail_state = 'sent'",
			['a' => $accountId, 'u' => $anna]) === 1);
		$pageText = implode(' | ', array_map(static fn (array $x): string => implode('', array_column($x['parts'], 'text')) . ' [' . $x['why'] . ']', $NA->page()['lines']));
		$check('MX the list says it, as security', str_contains($pageText, 'The passkey “Phone <key>” was removed from your login [security]'), $pageText);

		$pref($anna, 'sec_passkey_removed', 'off');
		$notices->passkeyRemoved($anna, 'Tablet', null, null);
		$check('MX Don\'t email: the line, no mail', count($mails('anna@c6m.example', 'notify.security')) === $secBefore + 1
			&& (int) $one("SELECT COUNT(*) FROM notifications WHERE account_id = :a AND user_id = :u AND kind = 'sec_passkey_removed' AND mail_state = 'none'", ['a' => $accountId, 'u' => $anna]) === 1);
		$pref($anna, 'sec_passkey_removed', null);

		$notices->lockedOut('nobody@c6m.local', '203.0.113.9', 15);
		$check('MX a lockout on a name nobody has: nothing', (int) $one("SELECT COUNT(*) FROM notifications WHERE account_id = :a AND kind = 'sec_locked_out' AND log_id IS NULL AND created_at > NOW() - INTERVAL 1 MINUTE", ['a' => $accountId]) === 0);

		$throttle = $A->get(\Bfm\Core\Auth\LoginThrottle::class);
		$lockBefore = (int) $one("SELECT COUNT(*) FROM notifications WHERE account_id = :a AND user_id = :u AND kind = 'sec_locked_out'", ['a' => $accountId, 'u' => $anna]);

		// As the login page: a failure is recorded only while not locked.
		for ($i = 0; $i < 30 && $throttle->lockedForSeconds('anna@c6m.local') === 0; $i++)
			{
			$throttle->recordFailure('anna@c6m.local', '203.0.113.9');
			}

		$lockAfter = (int) $one("SELECT COUNT(*) FROM notifications WHERE account_id = :a AND user_id = :u AND kind = 'sec_locked_out'", ['a' => $accountId, 'u' => $anna]);
		$check('MX the failure that sets a lock tells the person once', $lockAfter === $lockBefore + 1, "{$lockBefore} -> {$lockAfter}");
		$throttle->clear('anna@c6m.local');

		$notices->loginsEnded($anna, 2, false, '203.0.113.9', null);
		$notices->loginsEnded($anna, 0, false, null, null);
		$check('MX logins ended: told once, and nothing when none ended',
			(int) $one("SELECT COUNT(*) FROM notifications WHERE account_id = :a AND user_id = :u AND kind = 'sec_logins_ended'", ['a' => $accountId, 'u' => $anna]) === 1);

		$notices->passwordSetByAdmin($anna, 3);
		$ps = $mails('anna@c6m.example', 'notice.password_set');
		$check('MX set-password\'s notice: always sent, names an administrator, no stop link',
			count($ps) === 1 && str_contains((string) $ps[0]['body_text'], 'administrator') && ($ps[0]['headers'] ?? null) === null);

		// ================================================================ MP
		$key     = (string) (bfm_config()['app']['secret_key'] ?? '');
		$links   = new StopLinks($key);
		$sigA    = $links->sign($accountId, $anna, 'assigned', 'anna@c6m.example');
		$N       = $as($ben)->get(NotificationService::class); // whoever opens it

		$v = $N->stopView($anna, 'assigned', $sigA);
		$check('MP the page asks, naming the kind and a shortened address', $v !== null && $v['what'] === 'Assigned to you, or taken off' && $v['address'] === 'a…@c6m.example' && !$v['already']);
		$check('MP opening changes nothing', $one("SELECT delivery FROM notify_prefs WHERE user_id = :u AND kind = 'assigned'", ['u' => $anna]) === false);

		$logBefore = (int) $one("SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a", ['a' => $accountId]);
		$done      = $N->stop($anna, 'assigned', $sigA);
		$check('MP stop: set to Don\'t email', $done !== null && $done['was'] === ['assigned' => 'now'] && $one("SELECT delivery FROM notify_prefs WHERE user_id = :u AND kind = 'assigned'", ['u' => $anna]) === 'off');
		$logged = $q("SELECT actor_user_id, for_user_id, details FROM activity_log WHERE account_id = :a AND id > :b AND action = 'notify.prefs_changed'", ['a' => $accountId, 'b' => $logBefore])->fetchAll();
		$check('MP logged as Anna, "stop link"', count($logged) === 1 && (int) $logged[0]['actor_user_id'] === $anna && $logged[0]['for_user_id'] === null && str_contains((string) $logged[0]['details'], 'stop link'));
		$check('MP opened again: already stopped', ($N->stopView($anna, 'assigned', $sigA)['already'] ?? false) === true);
		$check('MP undo puts it back', $N->undoStop($anna, 'assigned', $sigA, ['assigned' => 'now'])
			&& $one("SELECT delivery FROM notify_prefs WHERE user_id = :u AND kind = 'assigned'", ['u' => $anna]) === false);
		$check('MP undo cannot reach a kind the link does not name', $N->undoStop($anna, 'assigned', $sigA, ['done' => 'off'])
			&& $one("SELECT delivery FROM notify_prefs WHERE user_id = :u AND kind = 'done'", ['u' => $anna]) === false);

		$check('MP a wrong signature, person or kind: the link does not work',
			$N->stopView($anna, 'assigned', str_repeat('A', 43)) === null && $N->stopView($dad, 'assigned', $sigA) === null
			&& $N->stopView($anna, 'done', $sigA) === null && $N->stop($anna, 'nothing', $sigA) === null);

		$sigS = $links->sign($accountId, $anna, 'summary', 'anna@c6m.example');
		$done = $N->stop($anna, 'summary', $sigS);
		$check('MP the summary\'s link stops every kind in the summary', $done !== null && isset($done['was']['done'], $done['was']['comment'])
			&& !isset($done['was']['assigned']) && $one("SELECT delivery FROM notify_prefs WHERE user_id = :u AND kind = 'done'", ['u' => $anna]) === 'off');
		$N->undoStop($anna, 'summary', $sigS, $done['was'] ?? []);

		$q("UPDATE users SET contact_email = 'anna2@c6m.example' WHERE id = :u", ['u' => $anna]);
		$check('MP after the address changes, the old link does not work', $N->stopView($anna, 'assigned', $sigA) === null);
		$q("UPDATE users SET contact_email = 'anna@c6m.example' WHERE id = :u", ['u' => $anna]);

		$check('MP the one POST the form check lets through is /mail/stop', \Bfm\Core\Auth\CsrfMiddleware::UNCHECKED_POST === '/mail/stop');
		}
	catch (\Throwable $e)
		{
		$check('c6-mail ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()
			. ' via ' . implode(' < ', array_slice(array_map(static fn (array $f): string => basename($f['file'] ?? '?') . ':' . ($f['line'] ?? '?'), $e->getTrace()), 0, 4)));
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			// The mail this test queued (never sent: the sweep may already
			// have sent some to Mailpit, which is harmless).
			$pdo->prepare('DELETE FROM mail_queue WHERE account_id = :a')->execute(['a' => $accountId]);
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
