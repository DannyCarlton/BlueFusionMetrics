<?php
declare(strict_types=1);

/**
 * B2 self-test, against the real database. Step 4 sections; Part 2 (reset,
 * contact change, notices) adds its own.
 *
 *   MailQueue   queue(); queueAndSend() sent / retrying / not set up; the
 *               sweep: sends, retries 3 times over ~30 minutes (5 min, then
 *               25 min, then failed and logged), nothing early, limit,
 *               time budget, stuck 'sending' recovered (or failed on its
 *               last try), a row another sweep holds left alone, a broken
 *               stored row failed without retries
 *   Mailer      the test template through a real engine: subject from
 *               @section, $siteName / $siteUrl supplied and not overridable,
 *               HTML and automatic text copy; a theme's mail/text override
 *               (entities decoded); subject entities decoded; template
 *               name rules; missing subject; not set up; sendNow and queue
 *   Wiring      services.php builds MailConfig, MailQueue, Mailer; Deps::mail()
 *   Cron        (step 5) CronConfig; JobRegistry rules; Runner with test
 *               jobs: first run, nothing due (cheap path), per-job interval,
 *               a throwing job logged and the next still run, the lock held
 *               by another connection (null), the time budget; MailJob;
 *               CleanupJob removes expired rows of every kind and keeps
 *               fresh ones; Deps::cron()
 *   Reset       (step 7) AuthConfig's link settings; the route's token type;
 *               EmailTokens (hash only, find, expiry, single use, other
 *               account); every refusal of a reset request, none recorded;
 *               a sent request (count, token, mail with the link from
 *               app.url, masked address); asking again cancels the old
 *               link; the daily limit (refusal not counted) and clear();
 *               could-not-send and still-trying answers; GET does not use
 *               a link up; mismatch and policy refusals keep the link;
 *               expiry; completion (password, every login ended, lockout
 *               cleared, link gone, count kept, notice listing passkeys);
 *               a used link is dead; notice only to a confirmed address;
 *               a disabled user's link is dead; Deps::passwordReset()
 *   Contact     (step 8) the address rule; change with nothing confirmed
 *               (used at once, link sent) and with a confirmed address
 *               (pending; replaced; resent; changed back = canceled);
 *               every refusal (blank or wrong password, counted by the
 *               lockout; bad address; locked name; passkey-only login;
 *               mail not set up); confirm (GET does not use it up, other
 *               account, stale link, disabled user); the old address told
 *               with Undo, reset links canceled; undo (refusals keep the
 *               link, address back, password set, every login ended,
 *               lockout cleared; passkeys kept and listed, with a notice
 *               to the restored address (Q-S3 C); a later change's undo
 *               never cancels an earlier one); remove (notice + Undo only for a confirmed
 *               address); an address stored before B2; bin/set-contact.php
 *               as a real process; the real mail templates
 *   Notices     (step 9) SecurityNotices: "password changed" and "passkey
 *               added" only to a confirmed address, queued, with login,
 *               time, device, address (unknown when not an IP), links
 *               from app.url and no emailed link; nothing when mail is
 *               off; a refused stored address logged, nothing thrown;
 *               AccountService::changePassword queues it only on
 *               success (passkey-selftest covers the passkey side)
 *   Clear       (step 9, J4) the used-up list (only names at the limit,
 *               only the last 24 hours, when it frees up, last address);
 *               admins only (403 otherwise); Clear normalizes the name,
 *               removes only that name's rows, false when nothing to
 *               clear
 *
 * Works in a throwaway account created at the start and removed at the end,
 * even on failure. Times are moved in the database, never slept on.
 *
 * The sweep is cross-account by design (P-4*). So that a fake transport can
 * never mark real mail as sent, the sweep cases are refused (reported as a
 * failure) while any other account has mail waiting.
 *
 * Run:
 *   php -d opcache.enable_cli=0 bin\b2-selftest.php
 * or as a "bin" task on the dev status page. Exit 0 all pass, 1 any fail.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("b2-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AccountService;
use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\ContactMail;
use Bfm\Core\Auth\ContactOutcome;
use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\CurrentUser;
use Bfm\Core\Auth\EmailTokens;
use Bfm\Core\Auth\LoginService;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\Passkey\PasskeyStore;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Auth\PasswordResetService;
use Bfm\Core\Auth\ResetOutcome;
use Bfm\Core\Auth\ResetRequests;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\UserAgentLabel;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Cron\CronConfig;
use Bfm\Core\Cron\CronTrigger;
use Bfm\Core\Cron\Job;
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Cron\MailJob;
use Bfm\Core\Cron\Runner;
use Bfm\Core\Db\Connection;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Route;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\MailFailed;
use Bfm\Core\Mail\MailQueue;
use Bfm\Core\Mail\Message;
use Bfm\Core\Mail\MimeBuilder;
use Bfm\Core\Mail\MimeMessage;
use Bfm\Core\Mail\SendResult;
use Bfm\Core\Mail\Transport;
use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\Engine;
use Bfm\Core\Template\ThemeResolver;

date_default_timezone_set('UTC');

/** A transport that does what the test says: 'ok' or a MailFailed, in turn. */
final class B2TestTransport implements Transport
	{
	/** @var list<MimeMessage> */
	public array $sent = [];

	/** @param list<string> $script 'ok' or an error text; the last entry repeats */
	public function __construct(public array $script = ['ok'])
		{
		}

	public function send(MimeMessage $message): string
		{
		$next = count($this->script) > 1 ? array_shift($this->script) : $this->script[0];

		if ($next !== 'ok')
			{
			throw new MailFailed($next, 451);
			}

		$this->sent[] = $message;
		return 'smtp';
		}
	}

/** A job the test controls. */
final class B2TestJob implements Job
	{
	public int $runs = 0;

	public int $lastBudget = 0;

	public function __construct(
		private string $jobName,
		private int $every = 60,
		private ?string $throw = null,
		private int $sleepMs = 0
	)
		{
		}

	public function name(): string
		{
		return $this->jobName;
		}

	public function everySeconds(): int
		{
		return $this->every;
		}

	public function run(int $budgetSeconds): string
		{
		$this->runs++;
		$this->lastBudget = $budgetSeconds;

		if ($this->sleepMs > 0)
			{
			usleep($this->sleepMs * 1000);
			}

		if ($this->throw !== null)
			{
			throw new \RuntimeException($this->throw);
			}

		return "ran {$this->runs}\nwith a line break";
		}
	}

$ok   = 0;
$fail = [];

$check = static function (string $label, bool $cond, string $detail = '') use (&$ok, &$fail): void
	{
	if ($cond)
		{
		$ok++;
		return;
		}
	$fail[] = $label . ($detail !== '' ? ' -- ' . $detail : '');
	};

$report = static function () use (&$ok, &$fail): never
	{
	echo 'b2-selftest (PHP ' . PHP_VERSION . "): {$ok} passed, " . count($fail) . " failed\n";
	foreach ($fail as $f)
		{
		echo "  FAIL: {$f}\n";
		}
	exit($fail === [] ? 0 : 1);
	};

$config    = bfm_config();
$container = new Container();
((require $basePath . '/core/services.php')($config))($container);

try
	{
	$pdo = $container->get(\PDO::class);
	}
catch (\Throwable $e)
	{
	$fail[] = 'database unavailable: ' . $e->getMessage();
	$report();
	}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-b2test-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

$rmTree = static function (string $dir) use (&$rmTree): void
	{
	foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*') as $f)
		{
		is_dir((string) $f) ? $rmTree((string) $f) : @unlink((string) $f);
		}
	@rmdir($dir);
	};

$slug      = 'selftest-' . bin2hex(random_bytes(4));
$accountId = 0;

try
	{
	$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
		->execute(['n' => 'b2-selftest', 's' => $slug]);
	$accountId = (int) $pdo->lastInsertId();

	// B3: the account's starting roles and Limits; every user needs a Limit.
	require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
	$roleIds = bfm_selftest_seed($pdo, $accountId);

	$tenant = new TenantContext();
	$tenant->bind($accountId);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};

	$row = static fn (int $id): array
		=> (array) $q('SELECT *, TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) AS due_in FROM mail_queue WHERE id = :id', ['id' => $id])->fetch(\PDO::FETCH_ASSOC);

	/** Makes a row due now (the database clock moved, not the test). */
	$makeDue = static fn (int $id) => $q('UPDATE mail_queue SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE id = :id', ['id' => $id]);

	$othersDue = static fn (): int
		=> (int) $q("SELECT COUNT(*) FROM mail_queue WHERE account_id <> :a AND state IN ('waiting', 'sending')", ['a' => $accountId])->fetchColumn();

	$logDir  = $tmp . DIRECTORY_SEPARATOR . 'logs';
	$logger  = new Logger($logDir);
	$logText = static fn (): string => implode('', array_map('file_get_contents', (array) glob($logDir . DIRECTORY_SEPARATOR . '*.log')));

	$builder = new MimeBuilder('noreply@example.com', 'B2 Selftest');
	$msg     = static fn (string $to = 'j@example.com'): Message => new Message('test', $to, 'Queue test', '<p>Hi</p>', 'Hi');

	// =======================================================================
	// MailQueue: queue()
	// =======================================================================
	$okT   = new B2TestTransport(['ok']);
	$queue = new MailQueue($pdo, $tenant, $okT, $builder, $logger);

	$id1 = $queue->queue($msg());
	$r   = $row($id1);
	$check('queue: row stored waiting, 0 attempts, due now', ($r['state'] ?? '') === 'waiting' && (int) $r['attempts'] === 0 && abs((int) $r['due_in']) <= 2, json_encode($r));
	$check('queue: in this account', (int) ($r['account_id'] ?? 0) === $accountId);
	$check('queue: bodies, subject, kind, address stored', $r['body_html'] === '<p>Hi</p>' && $r['body_text'] === 'Hi' && $r['subject'] === 'Queue test' && $r['kind'] === 'test' && $r['to_address'] === 'j@example.com');
	$check('queue: nothing sent yet', $okT->sent === [] && $r['sent_at'] === null && $r['transport'] === null);

	// =======================================================================
	// MailQueue: queueAndSend()
	// =======================================================================
	$res = $queue->queueAndSend($msg('now@example.com'));
	$r   = $row($res->queueId);
	$check('queueAndSend: sent at once', $res->state === SendResult::SENT && $res->transport === 'smtp' && $res->isSent());
	$check('queueAndSend: row sent, 1 attempt, sent_at, transport', ($r['state'] ?? '') === 'sent' && (int) $r['attempts'] === 1 && $r['sent_at'] !== null && $r['transport'] === 'smtp' && $r['last_error'] === null, json_encode($r));
	$check('queueAndSend: transport got the built message', count($okT->sent) === 1 && $okT->sent[0]->envelopeTo === 'now@example.com' && $okT->sent[0]->header('Subject') === 'Queue test');

	$badT  = new B2TestTransport(['server said no']);
	$badQ  = new MailQueue($pdo, $tenant, $badT, $builder, $logger);
	$res   = $badQ->queueAndSend($msg());
	$r     = $row($res->queueId);
	$check('queueAndSend failing: retrying, reason kept', $res->state === SendResult::RETRYING && $res->error === 'server said no');
	$check('queueAndSend failing: row waiting, try 2 in 5 minutes', ($r['state'] ?? '') === 'waiting' && (int) $r['attempts'] === 1 && (int) $r['due_in'] >= 295 && (int) $r['due_in'] <= 300, json_encode($r));
	$check('queueAndSend failing: warning logged', str_contains($logText(), 'Mail: try failed; will retry.'));
	$q('DELETE FROM mail_queue WHERE id = :id', ['id' => $res->queueId]);

	$noQ = new MailQueue($pdo, $tenant, null, $builder, $logger);
	$res = $noQ->queueAndSend($msg());
	$r   = $row($res->queueId);
	$check('queueAndSend, no transport: failed at once, not retried', $res->state === SendResult::FAILED && ($r['state'] ?? '') === 'failed' && str_contains((string) $res->error, 'not set up'));

	// =======================================================================
	// MailQueue: the sweep (cross-account, P-4*)
	// =======================================================================
	$others = $othersDue();
	$check('sweep: no other account has mail waiting (else the sweep cases are skipped)', $others === 0, (string) $others);

	if ($others === 0)
		{
		// $id1 is still waiting from the first case.
		$tried = $queue->sendDue(10);
		$r     = $row($id1);
		$check('sweep: sends the waiting message', $tried === 1 && ($r['state'] ?? '') === 'sent' && (int) $r['attempts'] === 1, "tried {$tried} " . json_encode($r));
		$check('sweep: nothing left to do', $queue->sendDue(10) === 0);

		// -- retries: 3 tries over about 30 minutes
		$failT = new B2TestTransport(['refused']);
		$failQ = new MailQueue($pdo, $tenant, $failT, $builder, $logger);
		$idR   = $failQ->queue($msg());

		$failQ->sendDue(10);
		$r = $row($idR);
		$check('retry: try 1 fails -> waiting, try 2 due in 5 minutes', ($r['state'] ?? '') === 'waiting' && (int) $r['attempts'] === 1 && (int) $r['due_in'] >= 295 && (int) $r['due_in'] <= 300 && $r['last_error'] === 'refused', json_encode($r));
		$check('retry: not tried again early', $failQ->sendDue(10) === 0 && (int) $row($idR)['attempts'] === 1);

		$makeDue($idR);
		$failQ->sendDue(10);
		$r = $row($idR);
		$check('retry: try 2 fails -> waiting, try 3 due in 25 minutes', ($r['state'] ?? '') === 'waiting' && (int) $r['attempts'] === 2 && (int) $r['due_in'] >= 1495 && (int) $r['due_in'] <= 1500, json_encode($r));

		$makeDue($idR);
		$failQ->sendDue(10);
		$r = $row($idR);
		$check('retry: try 3 fails -> failed for good', ($r['state'] ?? '') === 'failed' && (int) $r['attempts'] === 3 && $r['last_error'] === 'refused', json_encode($r));
		$check('retry: giving up logged as an error', str_contains($logText(), '"level":"error"') && str_contains($logText(), 'Mail: gave up.'));
		$makeDue($idR);
		$check('retry: a failed message is never tried again', $failQ->sendDue(10) === 0);

		// -- a retry that works
		$flakyT = new B2TestTransport(['busy', 'ok']);
		$flakyQ = new MailQueue($pdo, $tenant, $flakyT, $builder, $logger);
		$idF    = $flakyQ->queue($msg());
		$flakyQ->sendDue(10);
		$makeDue($idF);
		$flakyQ->sendDue(10);
		$r = $row($idF);
		$check('retry: second try succeeds -> sent, error cleared', ($r['state'] ?? '') === 'sent' && (int) $r['attempts'] === 2 && $r['last_error'] === null, json_encode($r));

		// -- limit and time budget
		$ids = [$queue->queue($msg()), $queue->queue($msg()), $queue->queue($msg())];
		$check('sweep: limit respected', $queue->sendDue(2) === 2);
		$check('sweep: the rest next time', $queue->sendDue(2) === 1);

		$idB = $queue->queue($msg());
		$check('sweep: an exhausted time budget sends nothing', $queue->sendDue(10, 0.000001) === 0 && ($row($idB)['state'] ?? '') === 'waiting');
		$queue->sendDue(10);

		// -- stuck rows
		$idS = $queue->queue($msg());
		$q("UPDATE mail_queue SET state = 'sending', attempts = 1, next_attempt_at = NOW() - INTERVAL 11 MINUTE WHERE id = :id", ['id' => $idS]);
		$idL = $queue->queue($msg());
		$q("UPDATE mail_queue SET state = 'sending', attempts = 3, next_attempt_at = NOW() - INTERVAL 11 MINUTE WHERE id = :id", ['id' => $idL]);
		$idH = $queue->queue($msg());
		$q("UPDATE mail_queue SET state = 'sending', attempts = 1, next_attempt_at = NOW() - INTERVAL 5 MINUTE WHERE id = :id", ['id' => $idH]);

		$recovered = $queue->recoverStuck();
		$check('stuck: two rows over 10 minutes recovered', $recovered === 2, (string) $recovered);
		$check('stuck: back to waiting, reason recorded', ($row($idS)['state'] ?? '') === 'waiting' && str_contains((string) $row($idS)['last_error'], 'interrupted'));
		$check('stuck: on its last try -> failed', ($row($idL)['state'] ?? '') === 'failed');
		$check('stuck: a row another sweep holds (5 minutes) left alone', ($row($idH)['state'] ?? '') === 'sending');

		$before = count($okT->sent);
		$queue->sendDue(10);
		$check('stuck: recovered row sent by the next sweep', ($row($idS)['state'] ?? '') === 'sent' && (int) $row($idS)['attempts'] === 2);
		$check('stuck: held row still not touched', ($row($idH)['state'] ?? '') === 'sending' && count($okT->sent) === $before + 1);
		$q('DELETE FROM mail_queue WHERE id = :id', ['id' => $idH]);

		// -- a stored row that can no longer make a message
		$idX = $queue->queue($msg());
		$q("UPDATE mail_queue SET to_address = 'broken' WHERE id = :id", ['id' => $idX]);
		$queue->sendDue(10);
		$r = $row($idX);
		$check('broken row: failed at once, no retries', ($r['state'] ?? '') === 'failed' && (int) $r['attempts'] === 1 && str_contains((string) $r['last_error'], 'unusable'), json_encode($r));
		}

	// =======================================================================
	// Mailer
	// =======================================================================
	// A throwaway site folder: the real mail templates, plus a text override
	// and two test-only templates, through a real ThemeResolver and Engine.
	// M3 Part 2: in core/templates, the default theme's one copy.
	$site = $tmp . DIRECTORY_SEPARATOR . 'site';
	foreach (['core/templates/mail/text'] as $d)
		{
		@mkdir($site . '/' . $d, 0700, true);
		}
	copy($basePath . '/core/templates/mail/layout.tpl', $site . '/core/templates/mail/layout.tpl');
	copy($basePath . '/core/templates/mail/test.tpl', $site . '/core/templates/mail/test.tpl');
	file_put_contents($site . '/core/templates/mail/nosubject.tpl', "@extends('mail/layout')\n@section('content')\n<p>x</p>\n@endsection\n");
	file_put_contents($site . '/core/templates/mail/amp.tpl', "@extends('mail/layout')\n@section('subject', 'Tom & Jerry <3')\n@section('content')\n<p>Hello {{ \$who }}</p>\n@endsection\n");
	file_put_contents($site . '/core/templates/mail/text/amp.tpl', "Hello {{ \$who }} & friends <plain>\n{{ \$siteUrl }}\n");

	$engine = new Engine(new ThemeResolver($site, 'default'), new Compiler(), $site . '/cache');
	$mCfg   = MailConfig::fromConfig(['app' => ['url' => 'http://site.example/'], 'mail' => ['transport' => 'file', 'from_name' => 'Selftest Site']]);
	$mailT  = new B2TestTransport(['ok']);
	$mQueue = new MailQueue($pdo, $tenant, $mailT, $builder, $logger);
	$mailer = new Mailer($engine, $mQueue, $mCfg, 'http://site.example/');

	$m = $mailer->compose('test', 'j@example.com', 'mail/test', ['siteName' => 'Evil', 'siteUrl' => 'http://evil.example']);
	$check('Mailer: subject from @section, with $siteName', $m->subject === 'Test message from Selftest Site', $m->subject);
	$check('Mailer: $siteName and $siteUrl cannot be replaced by data', !str_contains($m->html, 'Evil') && !str_contains($m->html, 'evil.example'));
	$check('Mailer: siteUrl from app.url, trailing slash removed', str_contains($m->html, 'href="http://site.example"'));
	$check('Mailer: HTML copy is the layout with the content', str_contains($m->html, 'It works') && str_contains($m->html, 'style="') && str_contains($m->html, 'Send a test message'));
	$check('Mailer: automatic text copy', str_contains($m->text, 'It works') && str_contains($m->text, 'Selftest Site') && str_contains($m->text, 'http://site.example') && !str_contains($m->text, '<'), json_encode($m->text));
	$check('Mailer: kind and address kept', $m->kind === 'test' && $m->toAddress === 'j@example.com');

	$a = $mailer->compose('test', 'j@example.com', 'mail/amp', ['who' => 'A&B']);
	$check('Mailer: subject entities decoded and tags removed', $a->subject === 'Tom & Jerry <3', $a->subject);
	$check('Mailer: theme text copy used instead of the automatic one', str_starts_with($a->text, 'Hello A&B & friends <plain>'), json_encode($a->text));
	$check('Mailer: text copy gets $siteUrl too', str_contains($a->text, 'http://site.example'));

	$logic = static function (callable $fn): string
		{
		try
			{
			$fn();
			return '(no exception)';
			}
		catch (\LogicException $e)
			{
			return $e->getMessage();
			}
		};
	$check('Mailer: template without a subject refused', str_contains($logic(static fn () => $mailer->compose('test', 'j@example.com', 'mail/nosubject')), 'sets no subject'));
	foreach (['home', 'mail/layout', 'mail/text/amp', 'layout'] as $bad)
		{
		$check("Mailer: \"{$bad}\" is not a mail template", str_contains($logic(static fn () => $mailer->compose('test', 'j@example.com', $bad)), 'Mail template names'));
		}
	try
		{
		$mailer->compose('test', "j@example.com\r\nBcc: x@evil.test", 'mail/test');
		$check('Mailer: header injection in the address refused', false);
		}
	catch (\InvalidArgumentException)
		{
		$check('Mailer: header injection in the address refused', true);
		}

	$res = $mailer->sendNow('test', 'send@example.com', 'mail/test');
	$check('Mailer sendNow: sent', $res->isSent() && count($mailT->sent) === 1 && $mailT->sent[0]->envelopeTo === 'send@example.com', json_encode($res));
	$check('Mailer sendNow: row sent in this account', ($row($res->queueId)['state'] ?? '') === 'sent' && (int) $row($res->queueId)['account_id'] === $accountId);

	$qid = $mailer->queue('notice.test', 'later@example.com', 'mail/test');
	$check('Mailer queue: row waiting, kind kept', $qid !== null && ($row($qid)['state'] ?? '') === 'waiting' && $row($qid)['kind'] === 'notice.test');

	$offCfg = MailConfig::fromConfig(['mail' => ['transport' => 'none']]);
	$off    = new Mailer($engine, $mQueue, $offCfg, 'http://site.example');
	$count  = static fn (): int => (int) $q('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a', ['a' => $accountId])->fetchColumn();
	$before = $count();
	$res    = $off->sendNow('test', 'j@example.com', 'mail/test');
	$check('Mailer not set up: isSetUp false', !$off->isSetUp());
	$check('Mailer not set up: sendNow fails with the reason, queues nothing', $res->state === SendResult::FAILED && str_contains((string) $res->error, 'not set up') && $count() === $before);
	$check('Mailer not set up: queue returns null, queues nothing', $off->queue('test', 'j@example.com', 'mail/test') === null && $count() === $before);

	// =======================================================================
	// Cron (step 5)
	// =======================================================================
	$cc = CronConfig::fromConfig([]);
	$check('CronConfig: default bfm, pages trigger', $cc->mode === 'bfm' && $cc->pagesTrigger());
	$check('CronConfig: server mode, pages do not trigger', !CronConfig::fromConfig(['cron' => ['mode' => 'server']])->pagesTrigger());
	foreach (['bad mode' => ['cron' => ['mode' => 'often']], 'not an array' => ['cron' => 'bfm']] as $label => $c2)
		{
		try
			{
			CronConfig::fromConfig($c2);
			$check("CronConfig: {$label} refused", false);
			}
		catch (\RuntimeException)
			{
			$check("CronConfig: {$label} refused", true);
			}
		}

	$regRefuses = static function (Job ...$jobs): bool
		{
		try
			{
			$r = new JobRegistry();
			foreach ($jobs as $j)
				{
				$r->add($j);
				}
			return false;
			}
		catch (\LogicException)
			{
			return true;
			}
		};
	$check('JobRegistry: bad name refused', $regRefuses(new B2TestJob('Bad Name')));
	$check('JobRegistry: duplicate refused', $regRefuses(new B2TestJob('selftest_dup'), new B2TestJob('selftest_dup')));
	$check('JobRegistry: more often than a minute refused', $regRefuses(new B2TestJob('selftest_fast', 30)));

	// Test jobs have their own names; their cron_jobs rows are removed at the end.
	$testJobs = ['selftest_a', 'selftest_b', 'selftest_boom', 'selftest_slow', 'selftest_late'];
	$clearJobs = static function () use ($pdo, $testJobs): void
		{
		$in = implode(',', array_map(static fn ($n) => $pdo->quote($n), $testJobs));
		$pdo->exec("DELETE FROM cron_jobs WHERE name IN ({$in})");
		};
	$clearJobs();

	$jobA  = new B2TestJob('selftest_a', 60);
	$jobB  = new B2TestJob('selftest_b', 3600);
	$reg   = new JobRegistry();
	$reg->add($jobA);
	$reg->add($jobB);
	$runner = new Runner($pdo, $reg, $logger);

	$check('Runner: never-run jobs are due', $runner->dueJobs() === ['selftest_a', 'selftest_b']);
	$res = $runner->runDue();
	$check('Runner: first sweep runs both', $res !== null && array_keys($res) === ['selftest_a', 'selftest_b'] && $jobA->runs === 1 && $jobB->runs === 1, json_encode($res));
	$check('Runner: result is one line', ($res['selftest_a'] ?? '') === 'ran 1 with a line break', json_encode($res));
	$cj = $q("SELECT *, TIMESTAMPDIFF(SECOND, last_started_at, NOW()) AS age FROM cron_jobs WHERE name = 'selftest_a'")->fetch(\PDO::FETCH_ASSOC);
	$check('Runner: start, finish and result recorded', $cj !== false && abs((int) $cj['age']) <= 2 && $cj['last_finished_at'] !== null && $cj['last_result'] === 'ran 1 with a line break', json_encode($cj));
	$check('Runner: job told its budget (up to 10 s)', $jobA->lastBudget >= 9 && $jobA->lastBudget <= 10, (string) $jobA->lastBudget);

	$check('Runner: straight after, nothing due', $runner->dueJobs() === [] && $runner->runDue() === [] && $jobA->runs === 1);

	$q("UPDATE cron_jobs SET last_started_at = NOW() - INTERVAL 61 SECOND WHERE name IN ('selftest_a', 'selftest_b')");
	$res = $runner->runDue();
	$check('Runner: each job keeps its own interval (a after 61 s, b not)', $res !== null && array_keys($res) === ['selftest_a'] && $jobA->runs === 2 && $jobB->runs === 1, json_encode($res));

	// A job that throws: logged, recorded, and the next job still runs.
	$boom  = new B2TestJob('selftest_boom', 60, 'kaboom');
	$after = new B2TestJob('selftest_late', 60);
	$reg2  = new JobRegistry();
	$reg2->add($boom);
	$reg2->add($after);
	$res = (new Runner($pdo, $reg2, $logger))->runDue();
	$check('Runner: a throwing job is recorded as failed with a log reference', str_starts_with((string) ($res['selftest_boom'] ?? ''), 'failed (RuntimeException, log ref '), json_encode($res));
	$check('Runner: the next job still runs', $after->runs === 1);
	$check('Runner: the failure is in the log', str_contains($logText(), 'Cron job \"selftest_boom\" failed.') || str_contains($logText(), 'selftest_boom'));

	// The lock, held by another database connection.
	$q("UPDATE cron_jobs SET last_started_at = NOW() - INTERVAL 61 SECOND WHERE name = 'selftest_a'");
	$other = (new Connection(
		host: (string) $config['db']['host'],
		database: (string) $config['db']['database'],
		username: (string) $config['db']['username'],
		password: (string) $config['db']['password'],
		port: (int) $config['db']['port'],
	))->pdo();
	$held = (int) $other->query("SELECT GET_LOCK(CONCAT('bfm_cron_', LEFT(SHA1(DATABASE()), 24)), 0)")->fetchColumn();
	$check('lock: another connection can take it', $held === 1);
	$check('lock: a sweep that finds it taken does nothing and says so (null)', $runner->runDue() === null && $jobA->runs === 2);
	$other->query("SELECT RELEASE_LOCK(CONCAT('bfm_cron_', LEFT(SHA1(DATABASE()), 24)))");
	$check('lock: once released, the sweep runs', is_array($runner->runDue()) && $jobA->runs === 3);
	$other = null;

	// Budget: a 1-second budget used up by the first job stops the second.
	$slow = new B2TestJob('selftest_slow', 60, null, 1100);
	$late = new B2TestJob('selftest_late', 60);
	$q("DELETE FROM cron_jobs WHERE name = 'selftest_late'");
	$reg3 = new JobRegistry();
	$reg3->add($slow);
	$reg3->add($late);
	$res = (new Runner($pdo, $reg3, $logger, 1))->runDue();
	$check('Runner: time budget stops further jobs', $slow->runs === 1 && $late->runs === 0 && array_keys((array) $res) === ['selftest_slow'], json_encode($res));
	$clearJobs();

	// MailJob: the real queue's sweep, as a job.
	if ($othersDue() === 0)
		{
		$mjQueue = new MailQueue($pdo, $tenant, new B2TestTransport(['ok']), $builder, $logger);
		$mj      = new MailJob($mjQueue);
		$q("UPDATE mail_queue SET state = 'failed' WHERE account_id = :a AND state = 'waiting'", ['a' => $accountId]);
		$check('MailJob: nothing due', $mj->run(5) === 'nothing due');
		$mjQueue->queue($msg());
		$check('MailJob: sends what is due', $mj->run(5) === 'tried 1');
		$check('MailJob: name and interval', $mj->name() === 'mail' && $mj->everySeconds() === 60);
		}

	// CleanupJob: old rows of every kind go, fresh ones stay.
	$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, limit_id, created_at) VALUES (:a, :l, :d, :lim, NOW())')
		->execute(['a' => $accountId, 'l' => 'cleanup@selftest.local', 'd' => 'Cleanup', 'lim' => $roleIds['full']]);
	$uid = (int) $pdo->lastInsertId();

	$hex = static fn (): string => bin2hex(random_bytes(32));
	$ins = static function (string $table, array $data) use ($pdo, $accountId): void
		{
		$data['account_id'] = $accountId;
		$cols = array_keys($data);
		$vals = array_map(static fn ($v) => is_string($v) && str_starts_with($v, '@') ? substr($v, 1) : $pdo->quote((string) $v), array_values($data));
		$pdo->exec('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')');
		};

	// '@...' is raw SQL (a time expression); everything else is quoted.
	$sessionRow = static fn (string $seen): array => ['user_id' => $uid, 'token_hash' => $hex(), 'csrf_secret' => $hex(), 'length_kind' => 'browser', 'last_seen_at' => $seen, 'created_at' => '@NOW()'];
	$ins('sessions', $sessionRow('@NOW() - INTERVAL 9 HOUR'));
	$ins('sessions', $sessionRow('@NOW()'));
	$ins('passkey_challenges', ['challenge_hash' => $hex(), 'purpose' => 'login', 'expires_at' => '@NOW() - INTERVAL 1 MINUTE', 'created_at' => '@NOW()']);
	$ins('passkey_challenges', ['challenge_hash' => $hex(), 'purpose' => 'login', 'expires_at' => '@NOW() + INTERVAL 5 MINUTE', 'created_at' => '@NOW()']);
	$ins('email_tokens', ['user_id' => $uid, 'purpose' => 'reset', 'token_hash' => $hex(), 'expires_at' => '@NOW() - INTERVAL 1 MINUTE', 'created_at' => '@NOW()']);
	$ins('email_tokens', ['user_id' => $uid, 'purpose' => 'reset', 'token_hash' => $hex(), 'expires_at' => '@NOW() + INTERVAL 1 HOUR', 'created_at' => '@NOW()']);
	$ins('reset_requests', ['login_name' => 'x@selftest.local', 'created_at' => '@NOW() - INTERVAL 25 HOUR']);
	$ins('reset_requests', ['login_name' => 'x@selftest.local', 'created_at' => '@NOW() - INTERVAL 23 HOUR']);
	$ins('login_attempts', ['login_name' => 'x@selftest.local', 'created_at' => '@NOW() - INTERVAL 3 DAY']);
	$ins('login_attempts', ['login_name' => 'x@selftest.local', 'created_at' => '@NOW() - INTERVAL 1 HOUR']);
	// C8: kept 2 days whatever any account's settings say (1,440 + 1,440 minutes).
	$ins('login_attempts', ['login_name' => 'y@selftest.local', 'created_at' => '@NOW() - INTERVAL 47 HOUR']);
	// C8 P-2 A: rows kept 30 days (B2 kept 7); a sent mail's text emptied,
	// a failed one's kept for "Send again", a waiting one's untouched.
	$oldMail = $queue->queue($msg());
	$q('UPDATE mail_queue SET created_at = NOW() - INTERVAL 31 DAY WHERE id = :id', ['id' => $oldMail]);
	$newMail = $queue->queue($msg());
	$q('UPDATE mail_queue SET created_at = NOW() - INTERVAL 29 DAY WHERE id = :id', ['id' => $newMail]);
	$sentMail = $queue->queue($msg());
	$q("UPDATE mail_queue SET state = 'sent', attempts = 1, sent_at = NOW() WHERE id = :id", ['id' => $sentMail]);
	$failMail = $queue->queue($msg());
	$q("UPDATE mail_queue SET state = 'failed', attempts = 3, last_error = 'refused' WHERE id = :id", ['id' => $failMail]);
	$bodies = static fn (int $id): array => (array) $q('SELECT body_html, body_text FROM mail_queue WHERE id = :id', ['id' => $id])->fetch(\PDO::FETCH_ASSOC);

	$countIn = static fn (string $table): int => (int) $q("SELECT COUNT(*) FROM {$table} WHERE account_id = :a", ['a' => $accountId])->fetchColumn();
	$mailBefore = $countIn('mail_queue');

	$cleanup = new CleanupJob($pdo, new ProjectPurger($pdo), new \Bfm\Core\Items\ItemPurger($pdo));
	$out     = $cleanup->run(10);
	$check('CleanupJob: result line', str_starts_with($out, 'removed: sessions '), $out);
	$check('CleanupJob: expired login gone, fresh kept', $countIn('sessions') === 1);
	$check('CleanupJob: expired passkey challenge gone, live kept', $countIn('passkey_challenges') === 1);
	$check('CleanupJob: expired email token gone, live kept', $countIn('email_tokens') === 1);
	$check('CleanupJob: reset request over 24 h gone, 23 h kept', $countIn('reset_requests') === 1);
	$check('CleanupJob: login attempt over 2 days gone; 1 hour and 47 hours kept', $countIn('login_attempts') === 2);
	$check('CleanupJob: mail over 30 days gone, 29 days kept', $countIn('mail_queue') === $mailBefore - 1
		&& (int) $q('SELECT COUNT(*) FROM mail_queue WHERE id = :id', ['id' => $oldMail])->fetchColumn() === 0
		&& (int) $q('SELECT COUNT(*) FROM mail_queue WHERE id = :id', ['id' => $newMail])->fetchColumn() === 1);
	$check('CleanupJob: a sent mail\'s text emptied, the row kept', $bodies($sentMail) === ['body_html' => '', 'body_text' => ''], json_encode($bodies($sentMail)));
	$check('CleanupJob: a failed mail keeps its text (Send again)', $bodies($failMail) === ['body_html' => '<p>Hi</p>', 'body_text' => 'Hi'], json_encode($bodies($failMail)));
	$check('CleanupJob: a waiting mail keeps its text', $bodies($newMail) === ['body_html' => '<p>Hi</p>', 'body_text' => 'Hi']);
	$check('CleanupJob: kept 30 days', CleanupJob::MAIL_KEPT_DAYS === 30);
	$check('CleanupJob: name and interval', $cleanup->name() === 'cleanup' && $cleanup->everySeconds() === 3600);
	$check('CleanupJob: attempts kept as long as the longest lock the Logins tab allows', CleanupJob::ATTEMPTS_KEPT_MINUTES >= \Bfm\Core\Settings\Settings::DEFINITIONS['auth.lockout_window_min'][2] + \Bfm\Core\Settings\Settings::DEFINITIONS['auth.lockout_minutes'][2]);

	// =======================================================================
	// Password reset (step 7)
	// =======================================================================

	// -- settings
	$auth = AuthConfig::fromConfig([]);
	$check('AuthConfig: link defaults 60 min / 24 h / 7 days / 5 a day',
		$auth->resetLinkMinutes === 60 && $auth->contactConfirmHours === 24 && $auth->contactUndoDays === 7 && $auth->resetRequestsPerDay === 5);
	foreach (['reset_link_minutes' => 0, 'contact_confirm_hours' => 24 * 15, 'contact_undo_days' => '7', 'reset_requests_per_day' => -1] as $key => $bad)
		{
		try
			{
			AuthConfig::fromConfig(['auth' => [$key => $bad]]);
			$check("AuthConfig: bad {$key} refused", false);
			}
		catch (\RuntimeException $e)
			{
			$check("AuthConfig: bad {$key} refused, named", str_contains($e->getMessage(), $key), $e->getMessage());
			}
		}

	// -- the route's token type
	$tokRoute = new Route('GET', '/password/reset/{token:token}', 'x', 'x');
	$good43   = str_repeat('aZ09_-', 7) . 'a';
	$check('route: 43 base64url characters match', ($tokRoute->match('/password/reset/' . $good43)['token'] ?? '') === $good43);
	foreach (['42 characters' => substr($good43, 1), '44 characters' => $good43 . 'a', 'a plus sign' => substr($good43, 1) . '+', 'padding' => substr($good43, 1) . '='] as $label => $bad)
		{
		$check("route: {$label} refused", $tokRoute->match('/password/reset/' . $bad) === null);
		}

	// -- users: one of each kind the request checks for
	$addUser = static function (string $login, ?string $contact, bool $verified, bool $active = true, bool $password = true) use ($pdo, $accountId, $roleIds): int
		{
		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, contact_email, contact_verified_at, password_hash, is_active, limit_id, created_at)'
			. ' VALUES (:a, :l, :d, :c, ' . ($verified ? 'NOW()' : 'NULL') . ', :h, :act, :lim, NOW())'
		)->execute([
			'lim' => $roleIds['full'],
			'a'   => $accountId,
			'l'   => $login,
			'd'   => 'Reset Tester',
			'c'   => $contact,
			'h'   => $password ? PasswordHasher::hash('Old-pass-9x!q') : null,
			'act' => $active ? 1 : 0,
		]);
		return (int) $pdo->lastInsertId();
		};

	$uA = $addUser('reset-a@selftest.local', 'jane@example.com', true);
	$addUser('reset-b@selftest.local', null, false);
	$addUser('reset-c@selftest.local', 'c@example.com', false);
	$uD = $addUser('reset-d@selftest.local', 'd@example.com', true, false);
	$addUser('reset-e@selftest.local', 'e@example.com', true, true, false);

	$pdo->prepare('INSERT INTO passkeys (account_id, user_id, credential_id, public_key, algorithm, sign_count, label, created_at)'
		. ' VALUES (:a, :u, :c, :k, -7, 0, :l, NOW())')
		->execute(['a' => $accountId, 'u' => $uA, 'c' => bin2hex(random_bytes(16)), 'k' => 'x', 'l' => 'Test <Laptop>']);

	// -- the service, on the real templates, sending through a test transport
	$rEngine  = new Engine(new ThemeResolver($basePath, 'default'), new Compiler(), $tmp . DIRECTORY_SEPARATOR . 'reset-cache');
	$rCfg     = MailConfig::fromConfig(['app' => ['url' => 'http://site.example/sub'], 'mail' => ['transport' => 'file', 'from_name' => 'Selftest Site']]);
	$rT       = new B2TestTransport(['ok']);
	$rQueue   = new MailQueue($pdo, $tenant, $rT, $builder, $logger);
	$makeReset = static function (MailQueue $mq, ?MailConfig $cfg = null) use ($pdo, $tenant, $auth, $rEngine, $rCfg, $logger): PasswordResetService
		{
		return new PasswordResetService(
			new CredentialStore($pdo, $tenant),
			new EmailTokens($pdo, $tenant),
			new ResetRequests($pdo, $tenant),
			new SessionStore($pdo, $tenant, $auth),
			new LoginThrottle($pdo, $tenant, $auth),
			new PasskeyStore($pdo, $tenant),
			new Mailer($rEngine, $mq, $cfg ?? $rCfg, 'http://site.example/sub/'),
			$auth,
			new PasswordPolicy(),
			$logger,
			'site.example',
			new ActivityLog($pdo, $tenant, null),   // B3: the reset pages log as 'visitor' or the link's owner
			new Transaction($pdo),
		);
		};
	$reset    = $makeReset($rQueue);
	$tokens   = new EmailTokens($pdo, $tenant);
	$requests = new ResetRequests($pdo, $tenant);
	$post     = new Request(method: 'POST', path: '/password/reset', query: [], post: [], server: ['REMOTE_ADDR' => '192.0.2.7'], cookies: [], appUrl: 'http://site.example/sub');

	$cnt = static fn (string $sql, array $p = []): int => (int) $q($sql, $p + ['a' => $accountId])->fetchColumn();
	$resetRows = static fn (): int => $cnt('SELECT COUNT(*) FROM reset_requests WHERE account_id = :a');
	$tokenRows = static fn (int $uid): int => $cnt("SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'reset'", ['u' => $uid]);
	$q('DELETE FROM reset_requests WHERE account_id = :a', ['a' => $accountId]);
	$q('DELETE FROM email_tokens WHERE account_id = :a', ['a' => $accountId]);

	// -- refusals: nothing recorded, nothing sent
	$off = $makeReset($rQueue, MailConfig::fromConfig(['mail' => ['transport' => 'none']]));
	$o   = $off->request('reset-a@selftest.local', $post);
	$check('request: mail not set up -> refused, says so', !$off->isAvailable() && $o->is(ResetOutcome::REFUSED) && str_contains($o->message(), 'not set up'), $o->message());

	$refusals = [
		'blank name'                   => ['', 'Enter your login name'],
		'not a login-name shape'       => ['no spaces allowed@x', 'Enter your login name'],
		'unknown name (Q5 B)'          => ['nobody@selftest.local', 'No login with that name.'],
		'disabled user'                => ['reset-d@selftest.local', 'This account is disabled.'],
		'no contact address'           => ['reset-b@selftest.local', 'no confirmed contact address'],
		'unconfirmed contact address'  => ['reset-c@selftest.local', 'no confirmed contact address'],
		'no password (Q-P1 pending)'   => ['reset-e@selftest.local', 'no password to reset'],
	];
	foreach ($refusals as $label => [$name, $words])
		{
		$o = $reset->request($name, $post);
		$check("request refused: {$label}", $o->is(ResetOutcome::REFUSED) && str_contains($o->message(), $words), $o->message());
		}
	$check('request refusals: nothing recorded, no link made, nothing sent',
		$resetRows() === 0 && $cnt('SELECT COUNT(*) FROM email_tokens WHERE account_id = :a') === 0 && $rT->sent === []);

	// -- a request that sends
	$o = $reset->request('  Reset-A@SELFTEST.local ', $post);
	$check('request: sent, no part of the address shown (finding 12), lifetime in words',
		$o->is(ResetOutcome::DONE) && $o->message() === 'A reset link has been sent to the contact address for this login. It works for 1 hour.', $o->message());
	$rr = $q('SELECT login_name, ip_address FROM reset_requests WHERE account_id = :a', ['a' => $accountId])->fetch(\PDO::FETCH_ASSOC);
	$check('request: recorded under the normalized name, with the address', $resetRows() === 1 && ($rr['login_name'] ?? '') === 'reset-a@selftest.local' && ($rr['ip_address'] ?? '') === '192.0.2.7', json_encode($rr));

	$tk = $q("SELECT token_hash, TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS life FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'reset'", ['a' => $accountId, 'u' => $uA])->fetch(\PDO::FETCH_ASSOC);
	$check('request: one link, living 1 hour (database clock)', $tokenRows($uA) === 1 && (int) ($tk['life'] ?? 0) >= 3595 && (int) ($tk['life'] ?? 0) <= 3600, json_encode($tk));

	$sentMail = $rT->sent[0] ?? null;
	$mailRow  = $q("SELECT * FROM mail_queue WHERE account_id = :a AND kind = 'reset' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetch(\PDO::FETCH_ASSOC);
	$html     = (string) ($mailRow['body_html'] ?? '');
	$text     = (string) ($mailRow['body_text'] ?? '');
	$check('request: mail sent now to the contact address, with the display name', $sentMail !== null && $sentMail->envelopeTo === 'jane@example.com' && ($mailRow['state'] ?? '') === 'sent');
	$check('request: subject from the template', ($mailRow['subject'] ?? '') === 'Reset your password on Selftest Site', (string) ($mailRow['subject'] ?? ''));
	$check('request: link built from app.url, folder included',
		preg_match('~href="http://site\.example/sub/password/reset/([A-Za-z0-9_-]{43})"~', $html, $lm) === 1, substr($html, 0, 300));
	$token1 = $lm[1] ?? '';
	$check('request: only the hash is stored', $token1 !== '' && hash('sha256', $token1) === ($tk['token_hash'] ?? '') && $cnt('SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND token_hash = :t', ['t' => $token1]) === 0);
	$check('request: text copy carries the link', str_contains($text, 'http://site.example/sub/password/reset/' . $token1), $text);
	$check('request: mail names the login and the lifetime', str_contains($html, 'reset-a@selftest.local') && str_contains($html, '1 hour'));

	// -- asking again cancels the old link
	$reset->request('reset-a@selftest.local', $post);
	preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $q("SELECT body_html FROM mail_queue WHERE account_id = :a AND kind = 'reset' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetchColumn(), $lm2);
	$token2 = $lm2[1] ?? '';
	$check('again: a new link, the old one gone', $token2 !== '' && $token2 !== $token1 && $tokenRows($uA) === 1 && $reset->checkLink($token1) === null && $reset->checkLink($token2) !== null);
	$check('again: counted', $resetRows() === 2);

	// -- the daily limit (H5a)
	for ($i = 0; $i < 3; $i++)
		{
		$reset->request('reset-a@selftest.local', $post);
		}
	$o = $reset->request('reset-a@selftest.local', $post);
	$check('limit: the 6th request in 24 hours refused', $o->is(ResetOutcome::REFUSED) && str_contains($o->message(), 'Too many reset requests'), $o->message());
	$check('limit: the refusal is not counted, no mail', $resetRows() === 5 && count($rT->sent) === 5);
	$q('UPDATE reset_requests SET created_at = NOW() - INTERVAL 25 HOUR WHERE account_id = :a ORDER BY id LIMIT 1', ['a' => $accountId]);
	$check('limit: a request older than 24 hours no longer counts', $requests->countToday('reset-a@selftest.local') === 4);
	$check('limit: clear() gives a full allowance', $requests->clear('reset-a@selftest.local') === 5 && $requests->countToday('reset-a@selftest.local') === 0);

	// -- E2 6d finding 12: per name AND requester; 20 from everyone together
	$fromIp = static fn (string $ip): Request => new Request(method: 'POST', path: '/password/reset', query: [], post: [], server: ['REMOTE_ADDR' => $ip], cookies: [], appUrl: 'http://site.example/sub');
	for ($i = 0; $i < 5; $i++)
		{
		$reset->request('reset-a@selftest.local', $fromIp('198.51.100.9'));
		}
	$check('limit (12): a stranger\'s five use up only the stranger\'s allowance',
		$reset->request('reset-a@selftest.local', $fromIp('198.51.100.9'))->is(ResetOutcome::REFUSED)
		&& $reset->request('reset-a@selftest.local', $post)->is(ResetOutcome::DONE) && $resetRows() === 6, (string) $resetRows());
	$requests->clear('reset-a@selftest.local');
	for ($i = 0; $i < 5; $i++)
		{
		$requests->record('reset-a@selftest.local', '2001:db8:7:7::' . dechex($i + 1));
		}
	$check('limit (12): IPv6 addresses in one /64 count as one requester',
		$reset->request('reset-a@selftest.local', $fromIp('2001:db8:7:7:ffff::42'))->is(ResetOutcome::REFUSED)
		&& $reset->request('reset-a@selftest.local', $fromIp('2001:db8:7:8::1'))->is(ResetOutcome::DONE));
	$check('limit (12): an IPv4 address written as IPv6 is the same requester',
		ResetRequests::requester('::ffff:192.0.2.7') === '192.0.2.7' && ResetRequests::requester(null) === '' && ResetRequests::requester('not an address') === '');
	$requests->clear('reset-a@selftest.local');
	for ($i = 0; $i < 20; $i++)
		{
		$requests->record('reset-a@selftest.local', '203.0.113.' . ($i + 1));
		}
	$o = $reset->request('reset-a@selftest.local', $fromIp('203.0.113.200'));
	$check('limit (12): the 21st from all requesters together refused, a new requester too',
		$o->is(ResetOutcome::REFUSED) && str_contains($o->message(), 'Too many reset requests') && $resetRows() === 20, $o->message());
	$check('limit (12): the cap is 20, or the per-requester setting if higher',
		ResetRequests::allLimit(5) === 20 && ResetRequests::allLimit(30) === 30);
	$check('limit (12): the admin\'s list shows a name at the cap', array_column($requests->usedUp(5), 'name') === ['reset-a@selftest.local']);
	$requests->clear('reset-a@selftest.local');
	$requests->record('reset-a@selftest.local', '203.0.113.1');
	$requests->record('reset-a@selftest.local', '203.0.113.2');
	$check('limit (12): two requesters under their limits: not on the list', $requests->usedUp(2) === []);
	$requests->clear('reset-a@selftest.local');

	// -- could not send now / at all
	$retryReset = $makeReset(new MailQueue($pdo, $tenant, new B2TestTransport(['busy']), $builder, $logger));
	$o = $retryReset->request('reset-a@selftest.local', $post);
	$check('request: send failed now -> done, still trying for 30 minutes', $o->is(ResetOutcome::DONE) && str_contains($o->message(), "We'll keep trying for 30 minutes") && str_contains($o->message(), 'the contact address for this login') && !str_contains($o->message(), 'example.com'), $o->message());
	$noneReset = $makeReset(new MailQueue($pdo, $tenant, null, $builder, $logger));
	$o = $noneReset->request('reset-a@selftest.local', $post);
	$check('request: send failed for good -> done, says it could not be sent', $o->is(ResetOutcome::DONE) && str_contains($o->message(), 'could not be sent'), $o->message());
	$requests->clear('reset-a@selftest.local');

	// -- a live link
	$reset->request('reset-a@selftest.local', $post);
	preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $q("SELECT body_html FROM mail_queue WHERE account_id = :a AND kind = 'reset' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetchColumn(), $lm3);
	$live = $lm3[1] ?? '';
	$check('link: checkLink names the login', ($reset->checkLink($live)['loginName'] ?? '') === 'reset-a@selftest.local');
	$check('link: looking at it twice does not use it up (GET)', $reset->checkLink($live) !== null && $tokenRows($uA) === 1);
	$check('link: a wrong-shaped or unknown secret is dead', $reset->checkLink('short') === null && $reset->checkLink(str_repeat('A', 43)) === null);

	$other = new TenantContext();
	$other->bind($accountId + 1000000);
	$check('link: not found from another account', (new EmailTokens($pdo, $other))->find($live, 'reset') === null);
	$check('link: not found for another purpose', $tokens->find($live, 'contact_confirm') === null);

	$o = $reset->complete($live, 'Brand-new-pass-7!', 'Brand-new-pass-8!');
	$check('complete: typed differently -> refused, link kept', $o->is(ResetOutcome::REJECTED) && in_array('The two new passwords do not match.', $o->messages, true) && $reset->checkLink($live) !== null, json_encode($o->messages));
	$o = $reset->complete($live, 'short', 'short');
	$check('complete: policy refusal -> refused, link kept', $o->is(ResetOutcome::REJECTED) && str_contains($o->message(), 'at least 8') && $reset->checkLink($live) !== null, json_encode($o->messages));
	$o = $reset->complete($live, 'reset-a-selftest-x', 'reset-a-selftest-x');
	$check('complete: password built from the login name refused', $o->is(ResetOutcome::REJECTED), json_encode($o->messages));

	// -- expiry, on the database clock
	$q("UPDATE email_tokens SET expires_at = NOW() - INTERVAL 1 SECOND WHERE account_id = :a AND user_id = :u AND purpose = 'reset'", ['a' => $accountId, 'u' => $uA]);
	$check('expiry: an expired link is dead to GET and POST', $reset->checkLink($live) === null && $reset->complete($live, 'Brand-new-pass-7!', 'Brand-new-pass-7!')->is(ResetOutcome::DEAD_LINK));
	$check('expiry: the password did not change', PasswordHasher::verify('Old-pass-9x!q', (new CredentialStore($pdo, $tenant))->hashFor($uA)));

	// -- completion
	$reset->request('reset-a@selftest.local', $post);
	preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $q("SELECT body_html FROM mail_queue WHERE account_id = :a AND kind = 'reset' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetchColumn(), $lm4);
	$live = $lm4[1] ?? '';

	$store = new SessionStore($pdo, $tenant, $auth);
	$store->create($uA, 'browser', 'password', '192.0.2.1', 'UA one');
	$store->create($uA, 'fixed', 'passkey', '192.0.2.2', 'UA two');
	$throttle = new LoginThrottle($pdo, $tenant, $auth);
	$throttle->recordFailure('reset-a@selftest.local', '192.0.2.3');
	$throttle->recordFailure('reset-a@selftest.local', '192.0.2.3');
	$countBefore  = $resetRows();
	$noticeBefore = $cnt("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notice.password_reset'");

	// E2 6d finding 13: a contact change someone asked for with the old password, its link unclicked.
	$q("UPDATE users SET pending_contact_email = 'thief@elsewhere.example' WHERE account_id = :a AND id = :u", ['a' => $accountId, 'u' => $uA]);
	$f13Link = (new EmailTokens($pdo, $tenant))->issue($uA, 'contact_confirm', 'thief@elsewhere.example', 3600);
	$o = $reset->complete($live, 'Brand-new-pass-7!', 'Brand-new-pass-7!');
	// Measured at once: the password checks below are slow by design
	// (Argon2id) and would move the clock past any tight window.
	$changedAge = $cnt('SELECT ABS(TIMESTAMPDIFF(SECOND, password_changed_at, NOW())) FROM users WHERE account_id = :a AND id = :u', ['u' => $uA]);
	$check('complete: done, with the H6a B words', $o->is(ResetOutcome::COMPLETED) && $o->message() === 'Your password has been changed. Log in with it now.', json_encode($o->messages));
	$check('complete: the new password works, the old one does not',
		PasswordHasher::verify('Brand-new-pass-7!', (new CredentialStore($pdo, $tenant))->hashFor($uA))
		&& !PasswordHasher::verify('Old-pass-9x!q', (new CredentialStore($pdo, $tenant))->hashFor($uA)));
	$check('complete: password_changed_at stamped now', $changedAge <= 2, (string) $changedAge);
	$check('complete: every login of the user ended (Q6a A)', $cnt('SELECT COUNT(*) FROM sessions WHERE account_id = :a AND user_id = :u', ['u' => $uA]) === 0);
	$check('complete: lockout failures cleared (Q6)', $cnt("SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = 'reset-a@selftest.local'") === 0);
	$check('complete: the link is gone', $tokenRows($uA) === 0);
	$check('complete: the reset-request count is left as is', $resetRows() === $countBefore);
	$check('complete: used link is dead', $reset->checkLink($live) === null && $reset->complete($live, 'Another-pass-5!', 'Another-pass-5!')->is(ResetOutcome::DEAD_LINK));

	$notice = $q("SELECT * FROM mail_queue WHERE account_id = :a AND kind = 'notice.password_reset' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetch(\PDO::FETCH_ASSOC);
	$check('notice: queued (not sent now) to the confirmed address', $cnt("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notice.password_reset'") === $noticeBefore + 1
		&& ($notice['state'] ?? '') === 'waiting' && ($notice['to_address'] ?? '') === 'jane@example.com', json_encode($notice));
	$check('notice: subject', ($notice['subject'] ?? '') === 'Your password on Selftest Site was reset', (string) ($notice['subject'] ?? ''));
	$check('notice: lists the passkey by name (escaped) with its date (H6b A)',
		str_contains((string) ($notice['body_html'] ?? ''), 'Test &lt;Laptop&gt;') && str_contains((string) ($notice['body_text'] ?? ''), 'Test <Laptop>')
		&& str_contains((string) ($notice['body_text'] ?? ''), 'added ' . gmdate('M j, Y')), (string) ($notice['body_text'] ?? ''));
	$check('notice: links to the passkeys page under app.url', str_contains((string) ($notice['body_html'] ?? ''), 'href="http://site.example/sub/account/passkeys"'));
	$check('notice: no reset link in it', !str_contains((string) ($notice['body_html'] ?? ''), '/password/reset/'));
	$check('complete: a waiting contact change is canceled and its link dead (finding 13)',
		$cnt('SELECT COUNT(*) FROM users WHERE account_id = :a AND id = :u AND pending_contact_email IS NULL', ['u' => $uA]) === 1
		&& (new EmailTokens($pdo, $tenant))->find($f13Link, 'contact_confirm') === null);
	$f13Log = $q("SELECT actor_user_id, target_id, details FROM activity_log WHERE account_id = :a AND action = 'contact.change_canceled' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetch(\PDO::FETCH_ASSOC);
	$check('complete: ...logged as the person, by password.reset',
		(int) ($f13Log['actor_user_id'] ?? 0) === $uA && (int) ($f13Log['target_id'] ?? 0) === $uA && (json_decode((string) ($f13Log['details'] ?? ''), true)['by'] ?? '') === 'password.reset', json_encode($f13Log));
	$check('notice: says the waiting change was canceled, its address partly hidden',
		str_contains((string) ($notice['body_text'] ?? ''), 'was waiting for its confirmation link. The reset canceled it')
		&& str_contains((string) ($notice['body_text'] ?? ''), 't•••@elsewhere.example')
		&& !str_contains((string) ($notice['body_html'] ?? ''), 'thief@'), (string) ($notice['body_text'] ?? ''));

	// -- no notice to an unconfirmed address; a disabled user's link is dead
	$requests->clear('reset-a@selftest.local');
	$reset->request('reset-a@selftest.local', $post);
	preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $q("SELECT body_html FROM mail_queue WHERE account_id = :a AND kind = 'reset' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetchColumn(), $lm5);
	$live = $lm5[1] ?? '';
	$q('UPDATE users SET contact_verified_at = NULL WHERE account_id = :a AND id = :u', ['a' => $accountId, 'u' => $uA]);
	$noticeBefore = $cnt("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notice.password_reset'");
	$o = $reset->complete($live, 'Third-pass-word-4!', 'Third-pass-word-4!');
	$check('notice: none when the address is no longer confirmed', $o->is(ResetOutcome::COMPLETED) && $cnt("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notice.password_reset'") === $noticeBefore);

	$q('UPDATE users SET contact_verified_at = NOW() WHERE account_id = :a AND id = :u', ['a' => $accountId, 'u' => $uA]);
	$reset->request('reset-a@selftest.local', $post);
	preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $q("SELECT body_html FROM mail_queue WHERE account_id = :a AND kind = 'reset' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetchColumn(), $lm6);
	$live = $lm6[1] ?? '';
	$q('UPDATE users SET is_active = 0 WHERE account_id = :a AND id = :u', ['a' => $accountId, 'u' => $uA]);
	$check('disabled after the request: link dead to GET and POST', $reset->checkLink($live) === null && $reset->complete($live, 'Fourth-pass-word-3!', 'Fourth-pass-word-3!')->is(ResetOutcome::DEAD_LINK));

	// -- single use at the store: only one of two consumers wins
	$tid = $tokens->find($tokens->issue($uA, 'contact_undo', 'old@example.com', 60), 'contact_undo')['id'] ?? 0;
	$check('EmailTokens: consume wins once, then loses', $tid > 0 && $tokens->consume($tid) === true && $tokens->consume($tid) === false);
	try
		{
		$tokens->issue($uA, 'bogus', null, 60);
		$check('EmailTokens: unknown purpose refused', false);
		}
	catch (\InvalidArgumentException)
		{
		$check('EmailTokens: unknown purpose refused', true);
		}

	// -- small helpers
	$check('maskAddress', PasswordResetService::maskAddress('jane@example.com') === 'j•••@example.com' && PasswordResetService::maskAddress('é@x.example') === 'é•••@x.example' && PasswordResetService::maskAddress('broken') === '•••');
	$check('duration', PasswordResetService::duration(60) === '1 hour' && PasswordResetService::duration(120) === '2 hours' && PasswordResetService::duration(90) === '90 minutes' && PasswordResetService::duration(1) === '1 minute');

	// =======================================================================
	// Contact address (step 8)
	// =======================================================================

	// -- the address rule: the account page's plus the mailer's
	$check('contact rule: a plain address passes', ContactService::addressProblem('ok@example.com') === null);
	foreach ([
		'not an address' => 'not-an-email',
		'too long'       => str_repeat('a', 180) . '@example.org',
		'a line break'   => "x@example.com\r\nBcc: y@example.com",
		'a quoted part'  => '"a b"@example.com',
	] as $label => $bad)
		{
		$check("contact rule: {$label} refused", ContactService::addressProblem($bad) !== null);
		}

	// -- users: none, unconfirmed, confirmed, passkey-only, unconfirmed for removal
	$q('DELETE FROM email_tokens WHERE account_id = :a', ['a' => $accountId]);
	$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);
	$cN  = $addUser('contact-n@selftest.local', null, false);
	$cU  = $addUser('contact-u@selftest.local', 'u-old@example.com', false);
	$cC  = $addUser('contact-c@selftest.local', 'c-old@example.com', true);
	$cK  = $addUser('contact-k@selftest.local', 'k@example.com', true, true, false);
	$cR  = $addUser('contact-r@selftest.local', 'r@example.com', false);
	$cPw = 'Old-pass-9x!q';

	$cT     = new B2TestTransport(['ok']);
	$cQueue = new MailQueue($pdo, $tenant, $cT, $builder, $logger);
	$cStore = new SessionStore($pdo, $tenant, $auth);

	/** A ContactService for a logged-in user ($uid), or a visitor (null). */
	$makeContact = static function (?int $uid, ?MailConfig $cfg = null) use ($pdo, $tenant, $auth, $rEngine, $rCfg, $logger, $cQueue, $cStore, $q): ContactService
		{
		$ctx = new SessionContext();

		if ($uid === null)
			{
			$ctx->bindGuest();
			}
		else
			{
			$u = $q('SELECT login_name, display_name FROM users WHERE id = :id', ['id' => $uid])->fetch(\PDO::FETCH_ASSOC);
			$ctx->bind(
				$cStore->create($uid, 'browser', 'password', '192.0.2.9', 'contact test')->record,
				new CurrentUser($uid, (string) $u['login_name'], (string) $u['display_name'], false, null),
			);
			}

		$tk     = new EmailTokens($pdo, $tenant);
		$mailer = new Mailer($rEngine, $cQueue, $cfg ?? $rCfg, 'http://site.example/sub/');

		return new ContactService(
			new CredentialStore($pdo, $tenant),
			$tk,
			new ContactMail($tk, $mailer, $auth, $logger),
			$cStore,
			new LoginThrottle($pdo, $tenant, $auth),
			$ctx,
			new PasswordPolicy(),
			'site.example',
			new PasskeyStore($pdo, $tenant),
			new ActivityLog($pdo, $tenant, $ctx),
			new Transaction($pdo),
		);
		};

	$cState   = static fn (int $uid): array => (array) (new CredentialStore($pdo, $tenant))->contactState($uid);
	$lastMail = static fn (string $kind): array
		=> (array) ($q('SELECT * FROM mail_queue WHERE account_id = :a AND kind = :k ORDER BY id DESC LIMIT 1', ['a' => $accountId, 'k' => $kind])->fetch(\PDO::FETCH_ASSOC) ?: []);
	$linkIn   = static fn (array $m, string $path): string
		=> preg_match('~http://site\.example/sub/' . $path . '/([A-Za-z0-9_-]{43})~', (string) ($m['body_html'] ?? ''), $mm) === 1 ? $mm[1] : '';
	$tok      = static fn (int $uid, string $purpose): int
		=> $cnt('SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = :p', ['u' => $uid, 'p' => $purpose]);
	$fails    = static fn (string $name): int
		=> $cnt('SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = :n', ['n' => $name]);
	$changed  = static fn (): int => $cnt("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'contact_changed'");
	$hashOf   = static fn (int $uid): ?string => (new CredentialStore($pdo, $tenant))->hashFor($uid);
	$cReq     = new Request(method: 'POST', path: '/account/contact', query: [], post: [], server: ['REMOTE_ADDR' => '192.0.2.8'], cookies: [], appUrl: 'http://site.example/sub');
	$pub      = $makeContact(null);

	// -- nothing confirmed yet: refusals, then a change used at once
	$svcN = $makeContact($cN);
	$o = $svcN->change('n-new@example.com', '', $cReq);
	$check('change: blank password refused', $o->is(ContactOutcome::REFUSED) && $o->message() === 'Enter your current password.', $o->message());
	$o = $svcN->change('not-an-email', $cPw, $cReq);
	$check('change: bad address refused before the password is looked at', $o->is(ContactOutcome::REFUSED) && str_contains($o->message(), 'not a valid email address') && $fails('contact-n@selftest.local') === 0, $o->message());
	$o = $svcN->change('', $cPw, $cReq);
	$check('change: blank address refused, pointing at Remove', $o->is(ContactOutcome::REFUSED) && str_contains($o->message(), 'Remove the contact address'), $o->message());
	$o = $svcN->change('n-new@example.com', 'wrong password', $cReq);
	$check('change: wrong password refused and counted (login lockout)', $o->is(ContactOutcome::REFUSED) && $o->message() === 'Your current password is wrong.' && $fails('contact-n@selftest.local') === 1, $o->message());
	$check('change refusals: nothing stored, nothing sent', $cState($cN)['email'] === null && $cT->sent === []);

	$o = $svcN->change('  n-new@example.com ', $cPw, $cReq);
	$s = $cState($cN);
	$check('change, nothing confirmed yet: used at once, unconfirmed', $o->is(ContactOutcome::DONE) && $o->code === 'sent' && $s['email'] === 'n-new@example.com' && !$s['verified'] && $s['pending'] === null, json_encode([$o->code, $s]));
	$check('change: the right password clears the failures', $fails('contact-n@selftest.local') === 0);
	$m     = $lastMail('contact_confirm');
	$confN = $linkIn($m, 'contact/confirm');
	$check('change: confirmation sent now to the new address', ($m['state'] ?? '') === 'sent' && ($m['to_address'] ?? '') === 'n-new@example.com' && count($cT->sent) === 1);
	$check('change: subject from the template', ($m['subject'] ?? '') === 'Confirm your contact address on Selftest Site', (string) ($m['subject'] ?? ''));
	$check('change: link built from app.url (folder included), in the text copy too', $confN !== '' && str_contains((string) ($m['body_text'] ?? ''), 'http://site.example/sub/contact/confirm/' . $confN));
	$check('change: one link, holding the address, living 24 hours',
		$tok($cN, 'contact_confirm') === 1
		&& $cnt("SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'contact_confirm' AND address = 'n-new@example.com' AND TIMESTAMPDIFF(SECOND, NOW(), expires_at) BETWEEN 86390 AND 86400", ['u' => $cN]) === 1);
	$check('change: only the hash is stored', $confN !== '' && $cnt('SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND token_hash = :h', ['h' => hash('sha256', $confN)]) === 1);
	$check('notice: "sent" names the waiting address partly hidden, and the lifetime',
		$svcN->notice('sent') === 'A confirmation link has been sent to n•••@example.com. It works for 24 hours.', (string) $svcN->notice('sent'));
	$check('notice: an unknown code shows nothing', $svcN->notice('bogus') === null && $svcN->notice(null) === null);

	// -- confirming: public, the link is the proof
	$link = $pub->checkConfirm($confN);
	$check('confirm GET: names the address and the login', ($link['address'] ?? '') === 'n-new@example.com' && ($link['loginName'] ?? '') === 'contact-n@selftest.local', json_encode($link));
	$check('confirm GET twice: not used up', $pub->checkConfirm($confN) !== null && $tok($cN, 'contact_confirm') === 1);
	$check('confirm: another account cannot find the link', (new EmailTokens($pdo, $other))->find($confN, 'contact_confirm') === null);
	$check('confirm: the link is not a reset or undo link', $tokens->find($confN, 'reset') === null && $pub->checkUndo($confN) === null);
	$o = $pub->confirm($confN);
	$s = $cState($cN);
	$check('confirm: done, confirmed now', $o->is(ContactOutcome::DONE) && $o->code === 'confirmed' && $s['email'] === 'n-new@example.com' && $s['verified'], json_encode($s));
	$check('confirm: nothing confirmed before, so no change notice', $changed() === 0);
	$check('notice: "sent" shows nothing once nothing is waiting (a reload of ?done=sent)', $svcN->notice('sent') === null);
	$check('confirm: the used link is dead', $pub->checkConfirm($confN) === null && $pub->confirm($confN)->is(ContactOutcome::DEAD_LINK) && $tok($cN, 'contact_confirm') === 0);
	$o = $svcN->change('n-new@example.com', $cPw, $cReq);
	$check('change to the confirmed address itself: unchanged', $o->is(ContactOutcome::DONE) && $o->code === 'unchanged');

	// -- a confirmed address: the new one waits
	$svcC     = $makeContact($cC);
	$resetTok = $tokens->issue($cC, 'reset', null, 3600);
	$o      = $svcC->change('c-new@example.com', $cPw, $cReq);
	$s      = $cState($cC);
	$confC1 = $linkIn($lastMail('contact_confirm'), 'contact/confirm');
	$check('change, confirmed address: the new one waits, the old one stays confirmed',
		$o->code === 'sent' && $s['email'] === 'c-old@example.com' && $s['verified'] && $s['pending'] === 'c-new@example.com', json_encode($s));
	$check('change: the link went to the NEW address', ($lastMail('contact_confirm')['to_address'] ?? '') === 'c-new@example.com');
	$check('waitingAddress: the pending one', $svcC->waitingAddress() === 'c-new@example.com');
	$check('state: pending shown, mail on', ($svcC->state()['pending'] ?? '') === 'c-new@example.com' && $svcC->state()['mailOn'] === true);

	$svcC->change('c-new2@example.com', $cPw, $cReq);
	$confC2 = $linkIn($lastMail('contact_confirm'), 'contact/confirm');
	$check('change again: pending replaced, the earlier link dead',
		$cState($cC)['pending'] === 'c-new2@example.com' && $pub->checkConfirm($confC1) === null && $pub->checkConfirm($confC2) !== null);

	$o      = $svcC->change('c-new2@example.com', $cPw, $cReq);
	$confC3 = $linkIn($lastMail('contact_confirm'), 'contact/confirm');
	$check('change to the pending address: its link sent again, the previous one dead',
		$o->code === 'sent' && $confC3 !== $confC2 && $pub->checkConfirm($confC2) === null && $pub->checkConfirm($confC3) !== null);

	$o = $svcC->change('c-old@example.com', $cPw, $cReq);
	$check('change back to the confirmed address: the change is canceled',
		$o->code === 'canceled' && $cState($cC)['pending'] === null && $cState($cC)['verified'] && $pub->checkConfirm($confC3) === null);

	$svcC->change('c-new3@example.com', $cPw, $cReq);
	$o      = $svcC->resend();
	$confC4 = $linkIn($lastMail('contact_confirm'), 'contact/confirm');
	$check('resend: a new link to the pending address, one live link', $o->code === 'sent' && ($lastMail('contact_confirm')['to_address'] ?? '') === 'c-new3@example.com' && $tok($cC, 'contact_confirm') === 1);
	$o = $svcC->cancel();
	$check('cancel: pending dropped, its link dead', $o->code === 'canceled' && $cState($cC)['pending'] === null && $pub->checkConfirm($confC4) === null);
	$o = $svcC->resend();
	$check('resend with nothing waiting: refused', $o->is(ContactOutcome::REFUSED) && str_contains($o->message(), 'No address is waiting'), $o->message());

	$q("UPDATE users SET pending_contact_email = 'c-new5@example.com' WHERE account_id = :a AND id = :u", ['a' => $accountId, 'u' => $cC]);
	$staleLink = $tokens->issue($cC, 'contact_confirm', 'c-elsewhere@example.com', 600);
	$check('confirm: a link for an address that is no longer waiting is dead', $pub->checkConfirm($staleLink) === null && $pub->confirm($staleLink)->is(ContactOutcome::DEAD_LINK) && $cState($cC)['email'] === 'c-old@example.com');
	$svcC->cancel();

	// -- a confirmed change: the old address is told, with Undo
	$svcC->change('c-new4@example.com', $cPw, $cReq);
	$confC5        = $linkIn($lastMail('contact_confirm'), 'contact/confirm');
	$changedBefore = $changed();
	$o = $pub->confirm($confC5);
	$s = $cState($cC);
	$check('confirm a change: the new address in use, confirmed, nothing pending',
		$o->code === 'confirmed' && $s['email'] === 'c-new4@example.com' && $s['verified'] && $s['pending'] === null, json_encode($s));
	$check('confirm a change: reset links to the old address canceled', $tok($cC, 'reset') === 0 && $tokens->find($resetTok, 'reset') === null);
	$ch    = $lastMail('contact_changed');
	$undo1 = $linkIn($ch, 'contact/undo');
	$check('change notice: queued (not sent now) to the OLD address',
		$changed() === $changedBefore + 1 && ($ch['state'] ?? '') === 'waiting' && ($ch['to_address'] ?? '') === 'c-old@example.com', (string) ($ch['to_address'] ?? ''));
	$check('change notice: subject', ($ch['subject'] ?? '') === 'Your contact address on Selftest Site was changed', (string) ($ch['subject'] ?? ''));
	$check('change notice: the new address partly hidden, never in full',
		str_contains((string) ($ch['body_html'] ?? ''), 'c•••@example.com') && !str_contains((string) ($ch['body_html'] ?? '') . ($ch['body_text'] ?? ''), 'c-new4@example.com'));
	$check('change notice: an undo link from app.url, holding the old address, living 7 days',
		$undo1 !== '' && str_contains((string) ($ch['body_html'] ?? ''), '7 days')
		&& $cnt("SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'contact_undo' AND address = 'c-old@example.com' AND TIMESTAMPDIFF(SECOND, NOW(), expires_at) BETWEEN 604790 AND 604800", ['u' => $cC]) === 1);

	// -- undo
	$check('undo GET: names the address to put back, twice (not used up)', ($pub->checkUndo($undo1)['address'] ?? '') === 'c-old@example.com' && $pub->checkUndo($undo1) !== null);
	$cStore->create($cC, 'fixed', 'passkey', '192.0.2.4', 'another device');
	$cThrottle = new LoginThrottle($pdo, $tenant, $auth);
	$cThrottle->recordFailure('contact-c@selftest.local', '192.0.2.5');
	$o = $pub->undo($undo1, 'Undo-new-pass-7!', 'Undo-new-pass-8!');
	$check('undo: typed differently -> refused, link kept', $o->is(ContactOutcome::REJECTED) && in_array('The two new passwords do not match.', $o->messages, true) && $pub->checkUndo($undo1) !== null, json_encode($o->messages));
	$o = $pub->undo($undo1, 'short', 'short');
	$check('undo: policy refusal -> refused, nothing changed', $o->is(ContactOutcome::REJECTED) && $cState($cC)['email'] === 'c-new4@example.com' && PasswordHasher::verify($cPw, $hashOf($cC)));
	$pdo->prepare('INSERT INTO passkeys (account_id, user_id, credential_id, public_key, algorithm, sign_count, label, created_at)'
		. ' VALUES (:a, :u, :c, :k, -7, 0, :l, NOW())')
		->execute(['a' => $accountId, 'u' => $cC, 'c' => bin2hex(random_bytes(16)), 'k' => 'x', 'l' => 'Their <Phone>']);
	$undoneBefore = $cnt("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notice.contact_undone'");
	$o = $pub->undo($undo1, 'Undo-new-pass-7!', 'Undo-new-pass-7!');
	$s = $cState($cC);
	$check('undo (Q-S3 C): the passkey is kept, and listed for the page with its date',
		$cnt('SELECT COUNT(*) FROM passkeys WHERE account_id = :a AND user_id = :u', ['u' => $cC]) === 1
		&& $o->passkeys === [['label' => 'Their <Phone>', 'added' => gmdate('M j, Y')]], json_encode($o->passkeys));
	$un = $lastMail('notice.contact_undone');
	$check('undo notice: queued to the restored address', $cnt("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notice.contact_undone'") === $undoneBefore + 1
		&& ($un['to_address'] ?? '') === 'c-old@example.com' && ($un['state'] ?? '') === 'waiting', (string) ($un['to_address'] ?? ''));
	$check('undo notice: subject', ($un['subject'] ?? '') === 'The change to your contact address on Selftest Site was undone', (string) ($un['subject'] ?? ''));
	$check('undo notice: the passkey by name (escaped), the warning, the passkeys page under app.url',
		str_contains((string) ($un['body_html'] ?? ''), 'Their &lt;Phone&gt;') && str_contains((string) ($un['body_html'] ?? ''), 'Undo does not remove them')
		&& str_contains((string) ($un['body_html'] ?? ''), 'href="http://site.example/sub/account/passkeys"'));
	$check('undo notice: no emailed link in it', !str_contains((string) ($un['body_html'] ?? ''), '/contact/') && !str_contains((string) ($un['body_html'] ?? ''), '/password/reset/'));
	$check('undo: done, the old address back and confirmed, nothing pending',
		$o->is(ContactOutcome::DONE) && $o->code === 'undone' && $s['email'] === 'c-old@example.com' && $s['verified'] && $s['pending'] === null, json_encode($s));
	$check('undo: the new password set, the old one gone', PasswordHasher::verify('Undo-new-pass-7!', $hashOf($cC)) && !PasswordHasher::verify($cPw, $hashOf($cC)));
	$check('undo: every login of the user ended', $cnt('SELECT COUNT(*) FROM sessions WHERE account_id = :a AND user_id = :u', ['u' => $cC]) === 0);
	$check('undo: lockout failures cleared', $fails('contact-c@selftest.local') === 0);
	$check('undo: the used link is dead', $pub->checkUndo($undo1) === null && $pub->undo($undo1, 'Another-pass-9!', 'Another-pass-9!')->is(ContactOutcome::DEAD_LINK));
	$cPwC = 'Undo-new-pass-7!';

	// -- two changes, two undo links: a later one never cancels an earlier one
	$svcC2 = $makeContact($cC);
	$svcC2->change('evil1@example.com', $cPwC, $cReq);
	$pub->confirm($linkIn($lastMail('contact_confirm'), 'contact/confirm'));
	$undoA = $linkIn($lastMail('contact_changed'), 'contact/undo');   // mailed to c-old; puts c-old back
	$svcC2->change('evil2@example.com', $cPwC, $cReq);
	$pub->confirm($linkIn($lastMail('contact_confirm'), 'contact/confirm'));
	$undoB = $linkIn($lastMail('contact_changed'), 'contact/undo');   // mailed to evil1; puts evil1 back
	$check('two changes: two live undo links', $undoA !== '' && $undoB !== '' && $undoA !== $undoB && $pub->checkUndo($undoA) !== null && $pub->checkUndo($undoB) !== null);
	$pub->undo($undoB, 'Evil-pass-word-1!', 'Evil-pass-word-1!');
	$check('undo the later change first: the earlier undo link still works',
		$cState($cC)['email'] === 'evil1@example.com' && ($pub->checkUndo($undoA)['address'] ?? '') === 'c-old@example.com');
	$o = $pub->undo($undoA, 'Owner-back-pass-2!', 'Owner-back-pass-2!');
	$check('then the earlier one: the owner\'s address is back', $o->code === 'undone' && $cState($cC)['email'] === 'c-old@example.com' && $cState($cC)['verified']);

	$svcC3 = $makeContact($cC);
	$svcC3->change('evil3@example.com', 'Owner-back-pass-2!', $cReq);
	$pub->confirm($linkIn($lastMail('contact_confirm'), 'contact/confirm'));
	$undoC = $linkIn($lastMail('contact_changed'), 'contact/undo');
	$svcC3->change('evil4@example.com', 'Owner-back-pass-2!', $cReq);
	$pub->confirm($linkIn($lastMail('contact_confirm'), 'contact/confirm'));
	$undoD = $linkIn($lastMail('contact_changed'), 'contact/undo');
	$pub->undo($undoC, 'Owner-again-pass-3!', 'Owner-again-pass-3!');
	$check('undo the earlier change: the later change\'s undo link is dead',
		$cState($cC)['email'] === 'c-old@example.com' && $undoD !== '' && $pub->checkUndo($undoD) === null);
	$cPwC = 'Owner-again-pass-3!';

	// -- remove
	$svcC4 = $makeContact($cC);
	$tokens->issue($cC, 'reset', null, 3600);
	$o = $svcC4->remove('wrong password', $cReq);
	$check('remove: wrong password refused, nothing changed', $o->is(ContactOutcome::REFUSED) && $cState($cC)['email'] === 'c-old@example.com');
	$o  = $svcC4->remove($cPwC, $cReq);
	$s  = $cState($cC);
	$rm = $lastMail('contact_changed');
	$check('remove: the address gone', $o->code === 'cleared' && $s['email'] === null && !$s['verified'] && $s['pending'] === null, json_encode($s));
	$check('remove a confirmed address: the old address told, with Undo',
		($rm['to_address'] ?? '') === 'c-old@example.com' && ($rm['subject'] ?? '') === 'Your contact address on Selftest Site was removed' && $linkIn($rm, 'contact/undo') !== '', (string) ($rm['subject'] ?? ''));
	$check('remove: reset links canceled', $tok($cC, 'reset') === 0);
	$o = $pub->undo($linkIn($rm, 'contact/undo'), 'Put-back-pass-4!', 'Put-back-pass-4!');
	$check('undo a removal: the address back, confirmed', $o->code === 'undone' && $cState($cC)['email'] === 'c-old@example.com' && $cState($cC)['verified']);
	$cPwC = 'Put-back-pass-4!';

	$svcR          = $makeContact($cR);
	$changedBefore = $changed();
	$o = $svcR->remove($cPw, $cReq);
	$check('remove an unconfirmed address: gone, nobody told', $o->code === 'cleared' && $cState($cR)['email'] === null && $changed() === $changedBefore);

	// -- an address stored before B2 (unconfirmed, in use)
	$svcU = $makeContact($cU);
	$check('waitingAddress: an unconfirmed address in use', $svcU->waitingAddress() === 'u-old@example.com');
	$o = $svcU->change('u-old@example.com', $cPw, $cReq);
	$check('change to the unconfirmed address in use: its link sent', $o->code === 'sent' && ($lastMail('contact_confirm')['to_address'] ?? '') === 'u-old@example.com');
	$o     = $svcU->resend();
	$confU = $linkIn($lastMail('contact_confirm'), 'contact/confirm');
	$check('resend ("Send confirmation link"): to the unconfirmed address in use, one live link', $o->code === 'sent' && $tok($cU, 'contact_confirm') === 1);
	$changedBefore = $changed();
	$o = $pub->confirm($confU);
	$check('confirm it: confirmed, no change notice', $o->code === 'confirmed' && $cState($cU)['verified'] && $cState($cU)['email'] === 'u-old@example.com' && $changed() === $changedBefore);

	// -- mail not set up
	$offMail    = MailConfig::fromConfig(['mail' => ['transport' => 'none']]);
	$offR       = $makeContact($cR, $offMail);
	$rowsBefore = $cnt('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a');
	$o = $offR->change('r2@example.com', $cPw, $cReq);
	$check('mail not set up: with nothing confirmed, the address is saved unconfirmed',
		$o->code === 'saved' && $cState($cR)['email'] === 'r2@example.com' && !$cState($cR)['verified'] && $tok($cR, 'contact_confirm') === 0, $o->code . ' ' . $o->message());
	$check('mail not set up: the page is told', $offR->state()['mailOn'] === false);
	$offC = $makeContact($cC, $offMail);
	$o = $offC->change('c-other@example.com', $cPwC, $cReq);
	$check('mail not set up: a confirmed address cannot be changed',
		$o->is(ContactOutcome::REFUSED) && str_contains($o->message(), 'needs email') && $cState($cC)['email'] === 'c-old@example.com' && $cState($cC)['pending'] === null, $o->message());
	$o = $offR->resend();
	$check('mail not set up: resend refused, says so', $o->is(ContactOutcome::REFUSED) && str_contains($o->message(), 'not set up'), $o->message());
	$check('mail not set up: nothing queued', $cnt('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a') === $rowsBefore);

	// -- a passkey-only login; a locked name; a disabled user
	$svcK = $makeContact($cK);
	$o = $svcK->change('k2@example.com', 'anything at all', $cReq);
	$check('passkey-only login: refused, not counted as a guess', $o->is(ContactOutcome::REFUSED) && str_contains($o->message(), 'this login has none') && $fails('contact-k@selftest.local') === 0, $o->message());

	for ($i = 0; $i < 5; $i++)
		{
		$cThrottle->recordFailure('contact-n@selftest.local', '192.0.2.6');
		}
	$o = $svcN->change('n-other@example.com', $cPw, $cReq);
	$check('locked login name: change refused with the lockout message', $o->is(ContactOutcome::REFUSED) && str_contains($o->message(), 'Too many failed attempts') && $cState($cN)['email'] === 'n-new@example.com', $o->message());
	$o = $svcN->remove($cPw, $cReq);
	$check('locked login name: remove refused too', $o->is(ContactOutcome::REFUSED) && $cState($cN)['email'] === 'n-new@example.com');
	$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);

	$svcN->change('n-dis@example.com', $cPw, $cReq);
	$confD = $linkIn($lastMail('contact_confirm'), 'contact/confirm');
	$q('UPDATE users SET is_active = 0 WHERE account_id = :a AND id = :u', ['a' => $accountId, 'u' => $cN]);
	$check('disabled user: the confirm link is dead', $confD !== '' && $pub->checkConfirm($confD) === null && $pub->confirm($confD)->is(ContactOutcome::DEAD_LINK));
	$undoX = $tokens->issue($cN, 'contact_undo', 'n-new@example.com', 600);
	$check('disabled user: an undo link is dead', $pub->checkUndo($undoX) === null && $pub->undo($undoX, 'Whatever-pass-6!', 'Whatever-pass-6!')->is(ContactOutcome::DEAD_LINK));
	$q('UPDATE users SET is_active = 1 WHERE account_id = :a AND id = :u', ['a' => $accountId, 'u' => $cN]);

	// -- bin/set-contact.php, as a real process
	$cli = static function (array $args) use ($basePath): array
		{
		$proc = proc_open(
			[PHP_BINARY, '-d', 'opcache.enable_cli=0', $basePath . '/bin/set-contact.php', ...$args],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);

		if (!is_resource($proc))
			{
			return [-1, '', 'proc_open failed'];
			}

		fclose($pipes[0]);
		$out = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		fclose($pipes[2]);

		return [proc_close($proc), $out, $err];
		};

	$acct   = '--account=' . $slug;
	$nLogin = 'contact-n@selftest.local';
	$before = $cState($cN);

	[$code, , $err] = $cli([$nLogin, 'x@example.com', $acct]);
	$check('set-contact: an address without a flag (exit 2)', $code === 2 && str_contains($err, 'exactly one'), $code . ' ' . $err);
	[$code] = $cli([$nLogin, 'x@example.com', '--confirmed', '--send-confirmation', $acct]);
	$check('set-contact: both flags (exit 2)', $code === 2);
	[$code] = $cli([$nLogin, '--clear', '--confirmed', $acct]);
	$check('set-contact: --clear with a flag (exit 2)', $code === 2);
	[$code, , $err] = $cli([$nLogin, 'not-an-email', '--confirmed', $acct]);
	$check('set-contact: bad address (exit 1)', $code === 1 && str_contains($err, 'not a valid email address'), $code . ' ' . $err);
	[$code, , $err] = $cli(['ghost@selftest.local', 'g@example.com', '--confirmed', $acct]);
	$check('set-contact: unknown user (exit 1)', $code === 1 && str_contains($err, 'No user has the login name'), $code . ' ' . $err);
	[$code] = $cli([$nLogin, 'g@example.com', '--confirmed', '--account=no-such-slug-' . bin2hex(random_bytes(3))]);
	$check('set-contact: unknown account (exit 2)', $code === 2);
	$check('set-contact: refusals changed nothing', $cState($cN) === $before);

	$tokens->issue($cN, 'contact_undo', 'n-new@example.com', 600);
	$tokens->issue($cN, 'reset', null, 600);
	$changedBefore = $changed();
	[$code, $out, $err] = $cli(['  ' . strtoupper($nLogin) . ' ', 'Admin-Set@example.com', '--confirmed', $acct]);
	$s = $cState($cN);
	// C8 step 14: the tool goes through PeopleService, which stores an
	// address as the People pages do (lower case).
	$check('set-contact --confirmed: stored confirmed, pending dropped (exit 0)',
		$code === 0 && str_contains($out, 'set to admin-set@example.com, confirmed') && $s['email'] === 'admin-set@example.com' && $s['verified'] && $s['pending'] === null, $code . ' ' . $out . $err);
	$check('set-contact: every emailed link of the user canceled', $tok($cN, 'contact_confirm') + $tok($cN, 'contact_undo') + $tok($cN, 'reset') === 0);
	$check('set-contact: no change notice to the old address', $changed() === $changedBefore);

	[$code, $out] = $cli([$nLogin, '--clear', $acct]);
	$check('set-contact --clear: removed (exit 0)', $code === 0 && str_contains($out, 'removed') && $cState($cN)['email'] === null, $code . ' ' . $out);

	[$code, $out, $err] = $cli([$nLogin, 'admin-send@selftest.local', '--send-confirmation', $acct]);
	$s = $cState($cN);
	if ($code === 1 && str_contains($err, 'Mail is not set up'))
		{
		$check('set-contact --send-confirmation: refused when mail is not set up, nothing changed', $s['email'] === null);
		}
	else
		{
		$check('set-contact --send-confirmation: stored unconfirmed, link made (exit 0)',
			$code === 0 && $s['email'] === 'admin-send@selftest.local' && !$s['verified'] && str_contains($out, 'not confirmed yet')
			&& (str_contains($out, 'Confirmation link sent') || str_contains($out, 'could not be sent')), $code . ' ' . $out . $err);
		}

	// =======================================================================
	// Notices (step 9)
	// =======================================================================
	$nT      = new B2TestTransport(['ok']);
	$nQueue  = new MailQueue($pdo, $tenant, $nT, $builder, $logger);
	$notices = new SecurityNotices(new CredentialStore($pdo, $tenant), new Mailer($rEngine, $nQueue, $rCfg, 'http://site.example/sub/'), $logger);
	$nRows   = static fn (string $kind): int => $cnt('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = :k', ['k' => $kind]);
	$nUA     = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';
	$nDevice = htmlspecialchars(UserAgentLabel::describe($nUA), ENT_QUOTES, 'UTF-8');
	$nC      = $addUser('notice-c@selftest.local', 'nc@example.com', true);
	$nU      = $addUser('notice-u@selftest.local', 'nu@example.com', false);
	$nN      = $addUser('notice-n@selftest.local', null, false);
	$nB      = $addUser('notice-b@selftest.local', 'nb@example.com', true);
	$nA      = $addUser('notice-admin@selftest.local', 'na@example.com', true);
	$noEmailedLink = static fn (string $html): bool
		=> preg_match('~/(password/reset|contact/confirm|contact/undo)/[A-Za-z0-9_-]{43}~', $html) !== 1;

	// -- password changed
	$notices->passwordChanged($nC, '203.0.113.9', $nUA);
	$pc     = $lastMail('notice.password_changed');
	$pcHtml = (string) ($pc['body_html'] ?? '');
	$check('notice password changed: queued (not sent now) to the confirmed address',
		$nRows('notice.password_changed') === 1 && ($pc['state'] ?? '') === 'waiting' && ($pc['to_address'] ?? '') === 'nc@example.com' && $nT->sent === [],
		(string) ($pc['to_address'] ?? ''));
	$check('notice password changed: subject', ($pc['subject'] ?? '') === 'Your password on Selftest Site was changed', (string) ($pc['subject'] ?? ''));
	$check('notice password changed: login, time with zone, device, address',
		str_contains($pcHtml, 'notice-c@selftest.local') && preg_match('~[A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} (AM|PM) [A-Za-z0-9+:-]+~', $pcHtml) === 1
		&& str_contains($pcHtml, $nDevice) && str_contains($pcHtml, '203.0.113.9'), $pcHtml);
	$check('notice password changed: the reset page under app.url, no emailed link',
		str_contains($pcHtml, 'href="http://site.example/sub/password/reset"') && $noEmailedLink($pcHtml));
	$check('notice password changed: a text copy', str_contains((string) ($pc['body_text'] ?? ''), 'http://site.example/sub/password/reset'));

	$notices->passwordChanged($nU, '203.0.113.9', $nUA);
	$notices->passwordChanged($nN, '203.0.113.9', $nUA);
	$check('notice password changed: none to an unconfirmed address or none at all', $nRows('notice.password_changed') === 1);

	$notices->passwordChanged($nC, 'not an address', null);
	$check('notice: an address that is not an IP reads "unknown"', str_contains((string) ($lastMail('notice.password_changed')['body_html'] ?? ''), 'unknown'));

	$off = new SecurityNotices(new CredentialStore($pdo, $tenant), new Mailer($rEngine, $nQueue, MailConfig::fromConfig(['mail' => ['transport' => 'none']]), 'http://site.example/sub/'), $logger);
	$before = $cnt('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a');
	$off->passwordChanged($nC, '203.0.113.9', $nUA);
	$off->passkeyAdded($nC, 'Key', '203.0.113.9', $nUA);
	$check('notices: nothing queued when mail is not set up', $cnt('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a') === $before);

	$q("UPDATE users SET contact_email = 'nb@example.com\r\nBcc: x@example.com' WHERE id = :u", ['u' => $nB]);
	$before = $cnt('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a');
	$threw  = null;
	try
		{
		$notices->passwordChanged($nB, '203.0.113.9', $nUA);
		$notices->passkeyAdded($nB, 'Key', '203.0.113.9', $nUA);
		}
	catch (\Throwable $e)
		{
		$threw = $e;
		}
	$check('notices: a stored address the mailer refuses: nothing thrown, nothing queued',
		$threw === null && $cnt('SELECT COUNT(*) FROM mail_queue WHERE account_id = :a') === $before, $threw === null ? '' : $threw->getMessage());

	// -- passkey added
	$notices->passkeyAdded($nC, 'Their <Key>', '198.51.100.7', $nUA);
	$pa     = $lastMail('notice.passkey_added');
	$paHtml = (string) ($pa['body_html'] ?? '');
	$check('notice passkey added: queued to the confirmed address, subject',
		($pa['state'] ?? '') === 'waiting' && ($pa['to_address'] ?? '') === 'nc@example.com'
		&& ($pa['subject'] ?? '') === 'A passkey was added to your login on Selftest Site', (string) ($pa['subject'] ?? ''));
	$check('notice passkey added: the name escaped, login, device, address',
		str_contains($paHtml, 'Their &lt;Key&gt;') && !str_contains($paHtml, 'Their <Key>') && str_contains($paHtml, 'notice-c@selftest.local')
		&& str_contains($paHtml, $nDevice) && str_contains($paHtml, '198.51.100.7'));
	$check('notice passkey added: reset and passkeys pages under app.url, no emailed link',
		str_contains($paHtml, 'href="http://site.example/sub/password/reset"') && str_contains($paHtml, 'href="http://site.example/sub/account/passkeys"')
		&& $noEmailedLink($paHtml));
	$before = $nRows('notice.passkey_added');
	$notices->passkeyAdded($nU, 'Key', '198.51.100.7', $nUA);
	$check('notice passkey added: none to an unconfirmed address', $nRows('notice.passkey_added') === $before);

	// -- AccountService::changePassword sends it, only on success
	// B3: "admin" now means holding the Admin site role (security.manage),
	// decided by the real permission check, not a flag on CurrentUser.
	$makeAccount = static function (int $uid, bool $admin) use ($pdo, $tenant, $auth, $cStore, $q, $notices, $roleIds, $logger): AccountService
		{
		if ($admin)
			{
			$q('INSERT IGNORE INTO user_site_roles (account_id, user_id, role_id, created_at) SELECT account_id, id, :rid, NOW() FROM users WHERE id = :id',
				['rid' => $roleIds['admin'], 'id' => $uid]);
			}

		$u   = $q('SELECT login_name, display_name FROM users WHERE id = :id', ['id' => $uid])->fetch(\PDO::FETCH_ASSOC);
		$ctx = new SessionContext();
		$ctx->bind(
			$cStore->create($uid, 'browser', 'password', '192.0.2.9', 'account test')->record,
			new CurrentUser($uid, (string) $u['login_name'], (string) $u['display_name'], false, null),
		);
		$permissions = new Permissions(
			new PermissionEngine(
				PermissionRegistry::core(),
				new RoleStore($pdo, $tenant),
				new UserAccessStore($pdo, $tenant),
				new ProjectStore($pdo, $tenant),
				new MembershipStore($pdo, $tenant),
				$logger,
			),
			$ctx,
		);
		$users    = new CredentialStore($pdo, $tenant);
		$throttle = new LoginThrottle($pdo, $tenant, $auth);

		return new AccountService(
			$users,
			$cStore,
			$throttle,
			$ctx,
			new LoginService($users, $throttle, $cStore, $ctx, $auth),
			$auth,
			new PasswordPolicy(),
			'site.example',
			new ResetRequests($pdo, $tenant),
			$notices,
			$permissions,
			new ActivityLog($pdo, $tenant, $ctx),
			new Transaction($pdo),
			new EmailTokens($pdo, $tenant),
		);
		};

	$acctC = $makeAccount($nC, false);
	$pwReq = new Request(method: 'POST', path: '/account/password', query: [], post: [], server: ['REMOTE_ADDR' => '192.0.2.31', 'HTTP_USER_AGENT' => $nUA], cookies: [], appUrl: 'http://site.example/sub');
	$before = $nRows('notice.password_changed');
	$o = $acctC->changePassword('wrong password', 'New-pass-word-5!', 'New-pass-word-5!', $pwReq);
	$check('change password refused: no notice', !$o->ok && $nRows('notice.password_changed') === $before);
	$o = $acctC->changePassword('Old-pass-9x!q', 'New-pass-word-5!', 'New-pass-word-6!', $pwReq);
	$check('change password, typed differently: no notice', !$o->ok && $nRows('notice.password_changed') === $before);
	// E2 6b finding 5: a reset link still out is ended by the change.
	$nResetLink = (new EmailTokens($pdo, $tenant))->issue($nC, 'reset', null, 3600);
	// E2 6d finding 13: and a waiting contact change with it.
	$q("UPDATE users SET pending_contact_email = 'own-thief@elsewhere.example' WHERE account_id = :a AND id = :u", ['a' => $accountId, 'u' => $nC]);
	$o = $acctC->changePassword('Old-pass-9x!q', 'New-pass-word-5!', 'New-pass-word-5!', $pwReq);
	$check('change password: a reset link sent before it no longer works',
		$o->ok && (new EmailTokens($pdo, $tenant))->find($nResetLink, 'reset') === null);
	$check('change password: a waiting contact change ends too (finding 13)',
		$o->ok && $cnt('SELECT COUNT(*) FROM users WHERE account_id = :a AND id = :u AND pending_contact_email IS NULL', ['u' => $nC]) === 1
		&& $cnt("SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND target_id = :u AND action = 'contact.change_canceled'", ['u' => $nC]) === 1);
	$check('change password: done, one notice naming this browser\'s address',
		$o->ok && $nRows('notice.password_changed') === $before + 1
		&& str_contains((string) ($lastMail('notice.password_changed')['body_html'] ?? ''), '192.0.2.31'));

	// =======================================================================
	// Admin Clear for reset requests (step 9, J4)
	// =======================================================================
	$q('DELETE FROM reset_requests WHERE account_id = :a', ['a' => $accountId]);
	$rq = new ResetRequests($pdo, $tenant);
	for ($i = 0; $i < 5; $i++)
		{
		$rq->record('notice-c@selftest.local', '192.0.2.44');   // one requester (finding 12)
		}
	$rq->record('notice-u@selftest.local', '192.0.2.50');
	$rq->record('notice-u@selftest.local', '192.0.2.50');
	$q("INSERT INTO reset_requests (account_id, login_name, ip_address, created_at) VALUES (:a, 'notice-u@selftest.local', NULL, NOW() - INTERVAL 25 HOUR)", ['a' => $accountId]);
	// The oldest of the five is 20 hours old: the name frees up in 4 hours.
	$oldest = (int) $q("SELECT MIN(id) FROM reset_requests WHERE account_id = :a AND login_name = 'notice-c@selftest.local'", ['a' => $accountId])->fetchColumn();
	$q('UPDATE reset_requests SET created_at = NOW() - INTERVAL 20 HOUR WHERE id = :id', ['id' => $oldest]);

	$admin = $makeAccount($nA, true);
	$list  = $admin->resetRequestsUsedUp();
	$row0  = $list[0] ?? [];
	$check('used up: only the name at the limit (old rows not counted)', count($list) === 1 && ($row0['name'] ?? '') === 'notice-c@selftest.local' && ($row0['requests'] ?? 0) === 5, json_encode($list));
	$check('used up: frees up in about 4 hours', (($row0['hours'] ?? 0) * 60 + ($row0['minutes'] ?? 0)) >= 239 && (($row0['hours'] ?? 0) * 60 + ($row0['minutes'] ?? 0)) <= 240, json_encode($row0));
	$check('used up: the last request\'s address', ($row0['lastIp'] ?? '') === '192.0.2.44', json_encode($row0));
	$check('used up: the limit for the page', $admin->resetRequestsPerDay() === 5);

	$lower = new ResetRequests($pdo, $tenant);
	$two   = $lower->usedUp(2);
	$check('used up at a lower limit: both names; frees when enough age out',
		array_column($two, 'name') === ['notice-c@selftest.local', 'notice-u@selftest.local']
		&& $two[0]['freesInSeconds'] > 86000 && $two[1]['freesInSeconds'] > 86000, json_encode($two));

	$acctU = $makeAccount($nU, false);
	foreach (['list' => static fn () => $acctU->resetRequestsUsedUp(), 'clear' => static fn () => $acctU->clearResetRequests('notice-c@selftest.local')] as $label => $call)
		{
		try
			{
			$call();
			$check("not an admin: {$label} refused", false);
			}
		catch (Forbidden)
			{
			$check("not an admin: {$label} refused (403)", true);
			}
		}
	$check('not an admin: nothing cleared', $rq->countToday('notice-c@selftest.local') === 5);

	$check('clear: the name normalized, its rows gone', $admin->clearResetRequests('  NOTICE-C@selftest.local ') && $rq->countToday('notice-c@selftest.local') === 0);
	$check('clear: other names untouched', $rq->countToday('notice-u@selftest.local') === 2);
	$check('clear: the list is empty now', $admin->resetRequestsUsedUp() === []);
	$check('clear again, or a blank name: false', !$admin->clearResetRequests('notice-c@selftest.local') && !$admin->clearResetRequests('   '));

	// =======================================================================
	// Wiring
	// =======================================================================
	$check('services: CronTrigger built; Deps::cron() is it', $container->get(Deps::class)->cron() === $container->get(CronTrigger::class));
	// C6: the notify job runs first, then (Part 3) due reminders, right-away
	// mail and the daily summary, so mail made in a sweep is sent in it.
	// C7: the search sweep after mail, before the hourly cleanup.
	// M1 Part 5 step 12: module uploads nobody confirmed, last.
	// M1 Part 11 step 21d: modules' reactions after mail, before the search
	// sweep; their clean-ups after the hourly cleanup.
	// M2 Part 6 step 6c: question files read for an import and never confirmed, after those.
	$check('services: JobRegistry has notify, notify.due, notify.mail, notify.summary, mail, modules.reactions, search, cleanup,'
		. ' modules.cleanups, modules.incoming, modules.imports, then updates (UPD Part 2)',
		array_map(static fn (Job $j) => $j->name(), $container->get(JobRegistry::class)->all())
		=== ['notify', 'notify.due', 'notify.mail', 'notify.summary', 'mail', 'modules.reactions', 'search', 'cleanup', 'modules.cleanups',
		'modules.incoming', 'modules.imports', 'updates']);
	$check('services: MailConfig from config.php', $container->get(MailConfig::class) instanceof MailConfig);
	$check('services: MailQueue built', $container->get(MailQueue::class) instanceof MailQueue);
	$check('services: Mailer built', $container->get(Mailer::class) instanceof Mailer);
	$check('Deps::mail() is the Mailer', $container->get(Deps::class)->mail() === $container->get(Mailer::class));
	$check('Deps::passwordReset() is the PasswordResetService', $container->get(Deps::class)->passwordReset() === $container->get(PasswordResetService::class));
	$check('services: ContactMail built', $container->get(ContactMail::class) instanceof ContactMail);
	$check('Deps::contact() is the ContactService', $container->get(Deps::class)->contact() === $container->get(ContactService::class));
	$check('services: SecurityNotices built', $container->get(SecurityNotices::class) instanceof SecurityNotices);
	$check('services: AccountService built (with ResetRequests and SecurityNotices)', $container->get(AccountService::class) instanceof AccountService);

	// The real templates through the real engine and config.php's settings.
	$real = $container->get(Mailer::class)->compose('test', 'j@example.com', 'mail/test');
	$check('real templates: subject and both copies', str_starts_with($real->subject, 'Test message from ') && str_contains($real->html, 'It works') && str_contains($real->text, 'It works'), $real->subject);
	$fakeTok = str_repeat('A', 43);
	$rc = $container->get(Mailer::class)->compose('contact_confirm', 'j@example.com', 'mail/contact-confirm',
		['displayName' => 'J', 'loginName' => 'j@x.local', 'address' => 'j@example.com', 'token' => $fakeTok, 'validFor' => '24 hours']);
	$check('real templates: contact-confirm', str_starts_with($rc->subject, 'Confirm your contact address on ') && str_contains($rc->html, '/contact/confirm/' . $fakeTok) && str_contains($rc->text, '/contact/confirm/' . $fakeTok), $rc->subject);
	$rx = $container->get(Mailer::class)->compose('contact_changed', 'j@example.com', 'mail/contact-changed',
		['displayName' => 'J', 'loginName' => 'j@x.local', 'newAddress' => null, 'token' => $fakeTok, 'validFor' => '7 days']);
	$ru = $container->get(Mailer::class)->compose('notice.contact_undone', 'j@example.com', 'mail/notice-contact-undone',
		['displayName' => 'J', 'loginName' => 'j@x.local', 'passkeys' => []]);
	$check('real templates: notice-contact-undone, no passkeys', str_ends_with($ru->subject, ' was undone') && str_contains($ru->html, 'Your login has no passkeys.') && !str_contains($ru->html, 'Check your passkeys'), $ru->subject);
	$rp = $container->get(Mailer::class)->compose('notice.password_changed', 'j@example.com', 'mail/notice-password-changed',
		['displayName' => 'J', 'loginName' => 'j@x.local', 'when' => 'Sep 25, 2026 3:00 PM UTC', 'device' => 'Firefox on Linux', 'address' => '192.0.2.1']);
	$check('real templates: notice-password-changed', str_ends_with($rp->subject, ' was changed') && str_contains($rp->html, '/password/reset"') && str_contains($rp->text, 'Firefox on Linux'), $rp->subject);
	$rk = $container->get(Mailer::class)->compose('notice.passkey_added', 'j@example.com', 'mail/notice-passkey-added',
		['displayName' => 'J', 'loginName' => 'j@x.local', 'label' => 'Phone', 'when' => 'Sep 25, 2026 3:00 PM UTC', 'device' => 'Firefox on Linux', 'address' => '192.0.2.1']);
	$check('real templates: notice-passkey-added', str_starts_with($rk->subject, 'A passkey was added') && str_contains($rk->html, '/account/passkeys"') && str_contains($rk->text, 'Phone'), $rk->subject);
	$check('real templates: contact-changed, removed wording', str_ends_with($rx->subject, ' was removed') && str_contains($rx->html, '/contact/undo/' . $fakeTok) && str_contains($rx->html, 'it was removed'), $rx->subject);
	}
catch (\Throwable $e)
	{
	$fail[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}
finally
	{
	if ($accountId > 0)
		{
		foreach (['sessions', 'passkey_challenges', 'passkeys', 'email_tokens', 'reset_requests', 'login_attempts', 'mail_queue', 'users'] as $t)
			{
			$pdo->prepare("DELETE FROM {$t} WHERE account_id = :a")->execute(['a' => $accountId]);
			}
		$pdo->exec("DELETE FROM cron_jobs WHERE name LIKE 'selftest\\_%'");
		require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
		bfm_selftest_purge($pdo, $accountId);
		$pdo->prepare("DELETE FROM accounts WHERE id = :a AND slug LIKE 'selftest-%'")->execute(['a' => $accountId]);
		$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
		$check('cleanup: no throwaway accounts left', $left === 0);
		}
	$rmTree($tmp);
	}

$report();
