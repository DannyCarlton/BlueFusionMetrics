<?php
declare(strict_types=1);

/**
 * C8 self-test, Part 3 step 14: the command-line tools on PeopleService and
 * the resend limit, in a throwaway account removed at the end. Included by
 * bin/c8-selftest.php, which supplies $check(name, ok, detail), $throws(fn,
 * class) and $basePath.
 *
 * The tools run as real processes (--account=<the throwaway slug>). Every
 * address is under .invalid, so no mail can reach anyone.
 *
 *   TL  bin/add-user.php: the starting Member and Full, --role=none, logged
 *       as user.created by the tool, how "typed"; a taken name refused.
 *       bin/set-password.php: logged as user.password_set by the tool, the
 *       logins ended; refused for a person whose details were removed.
 *       bin/set-contact.php: --confirmed tells the old confirmed address
 *       without Undo and cancels a live Undo link (decision 31); with a
 *       confirmed address, --send-confirmation waits until the link is
 *       clicked; --clear removes it; each logged as user.contact_set
 *   RL  "Resend the confirmation link": 3 an hour per person, the 4th
 *       refused with how long to wait; the marks are per person
 *   AC  every action written is declared
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\ContactOutcome;
use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\EmailTokens;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\ResendMarks;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo = $boot->get(\PDO::class);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$accountId = null;
	$slug      = 'selftest-' . bin2hex(random_bytes(4));

	$cli = static function (string $tool, array $args, string $stdin = '') use ($basePath, $slug): array
		{
		$proc = proc_open(
			[PHP_BINARY, '-d', 'opcache.enable_cli=0', $basePath . '/bin/' . $tool, ...$args, '--account=' . $slug],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);

		if (!is_resource($proc))
			{
			return [-1, '', 'proc_open failed'];
			}

		fwrite($pipes[0], $stdin);
		fclose($pipes[0]);
		$out = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		fclose($pipes[2]);

		return [proc_close($proc), $out, $err];
		};

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => 'The C8 School L', 's' => $slug, 'z' => 'America/Chicago']);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$owner = (static function () use ($pdo, $accountId, $keys): int
			{
			$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())')
				->execute(['a' => $accountId, 'l' => 'owner@c8l.local', 'd' => 'Olive Owner', 'h' => PasswordHasher::hash('Owner-pass-c8-77'), 'lim' => $keys['full']]);
			return (int) $pdo->lastInsertId();
			})();

		$userBy  = static fn (string $login): array => (array) $q('SELECT * FROM users WHERE account_id = :a AND login_name = :l', ['a' => $accountId, 'l' => $login])->fetch(\PDO::FETCH_ASSOC);
		$roles   = static fn (int $uid): array => array_map('intval', $q('SELECT role_id FROM user_site_roles WHERE account_id = :a AND user_id = :u ORDER BY role_id', ['a' => $accountId, 'u' => $uid])->fetchAll(\PDO::FETCH_COLUMN));
		$lastLog = static fn (int $uid): array => (array) $q("SELECT action, actor_label, details FROM activity_log WHERE account_id = :a AND target_type = 'user' AND target_id = :u ORDER BY id DESC LIMIT 1", ['a' => $accountId, 'u' => $uid])->fetch(\PDO::FETCH_ASSOC);

		// ============================================================== TL
		[$code, $out, $err] = $cli('add-user.php', ['mia@c8l.local', '--name=Mia Maker'], "Bright-Kettle-4471q\n");
		$mia = $userBy('mia@c8l.local');
		$check('TL add-user: made (exit 0), the starting Member and Full', $code === 0 && str_contains($out, 'Made mia@c8l.local') && $mia !== []
			&& $roles((int) $mia['id']) === [$keys['member']] && (int) $mia['limit_id'] === $keys['full'], $code . ' ' . $out . $err);
		$l = $lastLog((int) ($mia['id'] ?? 0));
		$check('TL add-user: logged user.created by the tool, how typed (PeopleService)', ($l['action'] ?? '') === 'user.created'
			&& ($l['actor_label'] ?? '') === 'bin/add-user.php' && (json_decode((string) ($l['details'] ?? ''), true)['how'] ?? '') === 'typed', json_encode($l));
		[$code, $out] = $cli('add-user.php', ['nia@c8l.local', '--name=Nia None', '--role=none'], "Bright-Kettle-4471q\n");
		$nia = $userBy('nia@c8l.local');
		$check('TL add-user --role=none: no site role', $code === 0 && $nia !== [] && $roles((int) $nia['id']) === [], $code . ' ' . $out);
		[$code, , $err] = $cli('add-user.php', ['mia@c8l.local', '--name=Again'], "Bright-Kettle-4471q\n");
		$check('TL add-user: a taken name refused (exit 1)', $code === 1 && str_contains($err, 'already exists'), $code . ' ' . $err);

		$sessions->create((int) $mia['id'], 'browser', 'password', '192.0.2.9', 'c8-selftest');
		[$code, $out, $err] = $cli('set-password.php', ['mia@c8l.local'], "Copper-Lantern-5518k\n");
		$l = $lastLog((int) $mia['id']);
		$check('TL set-password: set (exit 0), logins ended', $code === 0 && str_contains($out, 'Password set for mia@c8l.local. 1 login ended'), $code . ' ' . $out . $err);
		$check('TL set-password: logged user.password_set by the tool (PeopleService)', ($l['action'] ?? '') === 'user.password_set'
			&& ($l['actor_label'] ?? '') === 'bin/set-password.php' && (json_decode((string) ($l['details'] ?? ''), true)['by'] ?? '') === 'tool', json_encode($l));
		$check('TL set-password: the password works', PasswordHasher::verify('Copper-Lantern-5518k', (string) $one('SELECT password_hash FROM users WHERE id = :u', ['u' => $mia['id']])));

		$q("UPDATE users SET is_active = 0, details_removed_at = NOW() WHERE id = :u", ['u' => $nia['id']]);
		[$code, , $err] = $cli('set-password.php', ['nia@c8l.local'], "Copper-Lantern-5518k\n");
		$check('TL set-password: refused for a person whose details were removed (exit 1)', $code === 1 && str_contains($err, 'removed'), $code . ' ' . $err);

		// set-contact: an old confirmed address, a live Undo link from an earlier change.
		$q("UPDATE users SET contact_email = 'mia.old@mail.invalid', contact_verified_at = NOW() WHERE id = :u", ['u' => $mia['id']]);
		$tokens = new EmailTokens($pdo, $tenant);
		$tokens->issue((int) $mia['id'], 'contact_undo', 'mia.older@mail.invalid', 3600);
		$noticeBefore = (int) $one("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'contact_changed_admin' AND to_address = 'mia.old@mail.invalid'", ['a' => $accountId]);
		[$code, $out, $err] = $cli('set-contact.php', ['mia@c8l.local', 'Mia.New@mail.invalid', '--confirmed']);
		$s = $q('SELECT contact_email, contact_verified_at, pending_contact_email FROM users WHERE id = :u', ['u' => $mia['id']])->fetch(\PDO::FETCH_ASSOC);
		$check('TL set-contact --confirmed: used at once, confirmed (exit 0)', $code === 0 && $s['contact_email'] === 'mia.new@mail.invalid' && $s['contact_verified_at'] !== null
			&& str_contains($out, 'set to mia.new@mail.invalid, confirmed'), $code . ' ' . $out . $err);
		$check('TL set-contact --confirmed: a live Undo link canceled (decision 31)', (int) $one("SELECT COUNT(*) FROM email_tokens WHERE user_id = :u AND purpose = 'contact_undo'", ['u' => $mia['id']]) === 0);
		$check('TL set-contact --confirmed: the old confirmed address told, without Undo (decision 13 A)',
			(int) $one("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'contact_changed_admin' AND to_address = 'mia.old@mail.invalid'", ['a' => $accountId]) === $noticeBefore + 1
			&& !str_contains((string) $one("SELECT body_html FROM mail_queue WHERE account_id = :a AND kind = 'contact_changed_admin' ORDER BY id DESC LIMIT 1", ['a' => $accountId]), '/contact/undo/'));
		$l = $lastLog((int) $mia['id']);
		$check('TL set-contact: logged user.contact_set by the tool', ($l['action'] ?? '') === 'user.contact_set' && ($l['actor_label'] ?? '') === 'bin/set-contact.php', json_encode($l));

		[$code, $out, $err] = $cli('set-contact.php', ['mia@c8l.local', 'mia.next@mail.invalid', '--send-confirmation']);
		$s = $q('SELECT contact_email, contact_verified_at, pending_contact_email FROM users WHERE id = :u', ['u' => $mia['id']])->fetch(\PDO::FETCH_ASSOC);

		if ($code === 1 && str_contains($err, 'Mail is not set up'))
			{
			$check('TL set-contact --send-confirmation: refused without mail, nothing changed', $s['contact_email'] === 'mia.new@mail.invalid' && $s['pending_contact_email'] === null);
			}
		else
			{
			$check('TL set-contact --send-confirmation with a confirmed address: waits, the old one keeps working (exit 0)',
				$code === 0 && $s['contact_email'] === 'mia.new@mail.invalid' && $s['contact_verified_at'] !== null && $s['pending_contact_email'] === 'mia.next@mail.invalid'
				&& str_contains($out, 'is waiting, not confirmed yet'), $code . ' ' . $out . $err);
			}

		[$code, $out] = $cli('set-contact.php', ['mia@c8l.local', '--clear']);
		$check('TL set-contact --clear: removed (exit 0)', $code === 0 && str_contains($out, 'removed') && $one('SELECT contact_email FROM users WHERE id = :u', ['u' => $mia['id']]) === null, $code . ' ' . $out);
		$q("DELETE FROM mail_queue WHERE account_id = :a AND state IN ('waiting', 'sending')", ['a' => $accountId]);

		// ============================================================== RL
		$q("UPDATE users SET contact_email = 'mia.r@mail.invalid', contact_verified_at = NULL, pending_contact_email = NULL WHERE id = :u", ['u' => $mia['id']]);
		$c = new Container();
		((require $basePath . '/core/services.php')($cfg))($c);
		$c->get(TenantContext::class)->bind($accountId);
		$new = $sessions->create((int) $mia['id'], 'browser', 'password', '192.0.2.9', 'c8-selftest');
		[$rec, $user] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $user);

		// The confirmation mail goes to a file (storage/mail), never through
		// the site's mail server: four sends through a failing server took
		// minutes on L830.
		$logger  = $c->get(\Bfm\Core\Error\Logger::class);
		$fileCfg = \Bfm\Core\Mail\MailConfig::fromConfig(['app' => $cfg['app'] ?? [], 'mail' => ['transport' => 'file']]);
		$mailer  = new \Bfm\Core\Mail\Mailer($c->get(\Bfm\Core\Template\Engine::class),
			new \Bfm\Core\Mail\MailQueue($pdo, $c->get(TenantContext::class), $fileCfg->makeTransport($basePath . '/storage', $logger), $fileCfg->builder(), $logger),
			$fileCfg, (string) ($cfg['app']['url'] ?? ''));
		$cs = new ContactService(
			$c->get(\Bfm\Core\Auth\CredentialStore::class),
			$c->get(EmailTokens::class),
			new \Bfm\Core\Auth\ContactMail($c->get(EmailTokens::class), $mailer, $c->get(AuthConfig::class), $logger),
			$c->get(SessionStore::class),
			$c->get(\Bfm\Core\Auth\LoginThrottle::class),
			$c->get(SessionContext::class),
			new \Bfm\Core\Auth\PasswordPolicy(),
			'c8l.local',
			$c->get(\Bfm\Core\Auth\Passkey\PasskeyStore::class),
			$c->get(\Bfm\Core\Log\ActivityLog::class),
			$c->get(\Bfm\Core\Db\Transaction::class),
			new ResendMarks($pdo, $c->get(TenantContext::class)),
			);
		$mailDir    = $basePath . '/storage/mail';
		$mailBefore = is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [];

		if (!$cs->state()['mailOn'])
			{
			$check('RL mail is not set up here: resend refused for that reason first', $cs->resend()->message() !== '');
			}
		else
			{
			$codes = [];

			for ($i = 0; $i < 3; $i++)
				{
				$codes[] = $cs->resend()->is(ContactOutcome::REFUSED);
				}

			$q("UPDATE mail_queue SET state = 'failed' WHERE account_id = :a AND state IN ('waiting', 'sending')", ['a' => $accountId]);
			$check('RL three resends an hour go', !in_array(true, $codes, true) && (int) $one("SELECT COUNT(*) FROM resend_marks WHERE user_id = :u AND kind = 'contact_confirm'", ['u' => $mia['id']]) === 3, json_encode($codes));
			$o = $cs->resend();
			$check('RL the fourth is refused, with how long to wait', $o->is(ContactOutcome::REFUSED) && str_contains($o->message(), '3 times an hour') && str_contains($o->message(), 'minute'), $o->message());
			$q("UPDATE resend_marks SET created_at = NOW() - INTERVAL 61 MINUTE WHERE user_id = :u ORDER BY created_at LIMIT 1", ['u' => $mia['id']]);
			$check('RL once the oldest is an hour old, one more goes', !$cs->resend()->is(ContactOutcome::REFUSED));
			$q("UPDATE mail_queue SET state = 'failed' WHERE account_id = :a AND state IN ('waiting', 'sending')", ['a' => $accountId]);
			$check('RL the marks are per person', (new ResendMarks($pdo, $tenant))->lastHour($owner, 'contact_confirm') === 0);
			}

		foreach (array_diff(is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [], $mailBefore) as $f)
			{
			@unlink($f);
			}
		}
	catch (\Throwable $e)
		{
		$check('c8-tools ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			$declared = require $basePath . '/core/Log/action-list.php';
			$written  = $q('SELECT DISTINCT action FROM activity_log WHERE account_id = :a', ['a' => $accountId])->fetchAll(\PDO::FETCH_COLUMN);
			$check('AC (tools) every action this test wrote is in the action list', array_diff($written, array_keys($declared)) === [], implode(',', array_diff($written, array_keys($declared))));

			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
