<?php
declare(strict_types=1);

/**
 * C8 self-test, Part 3 step 12: the Mail and Search tabs (section 9, Q20 A,
 * Q21 A, P-2 A), in a throwaway account removed at the end. Included by
 * bin/c8-selftest.php, which supplies $check(name, ok, detail), $throws(fn,
 * class) and $basePath.
 *
 * Mail rows are made by hand: failed ones, a sent one, and a waiting one due
 * tomorrow, all to .invalid addresses, so the cross-account sweep can never
 * deliver one; one put back by Send again is moved to tomorrow straight away.
 *
 *   MT  the Mail tab: settings.manage (a Member 403 on every call); failed
 *       first, newest first, then the rest; counts; kinds in plain words;
 *       the error's safe text; whether the text is kept; Send again (back
 *       in the queue, tries reset, logged with no address; twice is once;
 *       a failed mail whose text is gone, a sent one: refused; another
 *       account's or no such mail: 404); the page and its button
 *   ST  the Search tab: settings.manage; the state; Rebuild marks the list
 *       for the background build (building from the start), logged; the
 *       page
 *   AC  every action written is declared
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\MailQueue;
use Bfm\Core\Mail\Message;
use Bfm\Core\Settings\SiteAdminService;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/settings-mail.php';

(static function () use ($check, $throws, $basePath): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo    = $boot->get(\PDO::class);
	$logger = $boot->get(\Bfm\Core\Error\Logger::class);
	$appUrl = (string) ($cfg['app']['url'] ?? '');

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$accountId = null;
	$otherId   = null;

	try
		{
		$mkAccount = static function (string $name) use ($pdo): int
			{
			$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
				->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
			return (int) $pdo->lastInsertId();
			};
		$accountId = $mkAccount('The C8 School T');
		$otherId   = $mkAccount('The C8 Other T');
		$keys      = bfm_selftest_seed($pdo, $accountId);
		bfm_selftest_seed($pdo, $otherId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$mkUser = static function (string $login, string $name, bool $owner, ?int $siteRole) use ($pdo, $accountId, $keys, $q): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Owner-pass-c8-77'), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			if ($siteRole !== null)
				{
				$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())', ['a' => $accountId, 'u' => $id, 'r' => $siteRole]);
				}

			return $id;
			};
		$owner = $mkUser('owner@c8t.local', 'Olive Owner', true, null);
		$mel   = $mkUser('mel@c8t.local', 'Mel Member', false, $keys['member']);

		$as = static function (int $uid) use ($basePath, $cfg, $accountId, $sessions): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.9', 'c8-selftest');
			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};
		$req = static function (string $method, string $path, array $route = [], array $query = []) use ($appUrl): Request
			{
			return (new Request($method, $path, $query, [], ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'c8-selftest'], [], $appUrl))->withRouteParams($route);
			};

		$O  = $as($owner);
		$M  = $as($mel);
		$sO = $O->get(SiteAdminService::class);
		$sM = $M->get(SiteAdminService::class);
		$DO = $O->get(Deps::class);

		// ============================================================== MT
		$check('MT a Member: 403 on every call', $throws(static fn () => $sM->mailPage(1), Forbidden::class)
			&& $throws(static fn () => $sM->resend(1), Forbidden::class)
			&& $throws(static fn () => $sM->searchView(), Forbidden::class)
			&& $throws(static fn () => $sM->rebuild(), Forbidden::class));
		$check('MT a Member: the page 403', $throws(static fn () => settings_mail($req('GET', '/admin/settings/mail'), $M->get(Deps::class)), Forbidden::class));

		$fileCfg = MailConfig::fromConfig(['app' => $cfg['app'] ?? [], 'mail' => ['transport' => 'file']]);
		$rawQ    = new MailQueue($pdo, $tenant, null, $fileCfg->builder(), $logger);
		$mk      = static function (string $kind, string $to, string $state, ?string $error = null, bool $text = true) use ($rawQ, $q): int
			{
			$id = $rawQ->queue(new Message($kind, $to, 'Subject for ' . $kind, '<p>Hi</p>', 'Hi', 'Pat'));
			// Due tomorrow at the soonest: the sweep never takes it.
			$q("UPDATE mail_queue SET state = :s, attempts = :n, last_error = :e, next_attempt_at = NOW() + INTERVAL 1 DAY,"
				. " sent_at = CASE WHEN :s2 = 'sent' THEN NOW() ELSE NULL END,"
				. " body_html = CASE WHEN :t = 1 THEN body_html ELSE '' END, body_text = CASE WHEN :t2 = 1 THEN body_text ELSE '' END WHERE id = :id",
				['s' => $state, 's2' => $state, 'n' => $state === 'waiting' ? 0 : ($state === 'sent' ? 1 : 3), 'e' => $error, 't' => $text ? 1 : 0, 't2' => $text ? 1 : 0, 'id' => $id]);
			return $id;
			};
		$fOld  = $mk('reset', 'pat@mail.invalid', 'failed', "Server said:\x07 no\nsuch user");
		$fGone = $mk('notify.now', 'pat@mail.invalid', 'failed', 'refused', false);
		$sent  = $mk('invite', 'pat@mail.invalid', 'sent');
		$wait  = $mk('notice.password_changed', 'pat@mail.invalid', 'waiting');
		$fNew  = $mk('notify.summary', 'pat@mail.invalid', 'failed', 'timed out');

		$p = $sO->mailPage(1);
		$check('MT failed first, newest first', array_column($p['failed'], 'id') === [$fNew, $fGone, $fOld], json_encode(array_column($p['failed'], 'id')));
		$check('MT then the rest, newest first', array_column($p['rows'], 'id') === [$wait, $sent] && $p['total'] === 2 && $p['pages'] === 1);
		$check('MT counts by state', $p['counts']['failed'] === 3 && $p['counts']['sent'] === 1 && $p['counts']['waiting'] === 1, json_encode($p['counts']));
		$check('MT kept 30 days (P-2 A)', $p['keptDays'] === 30);
		$byId = [];

		foreach (array_merge($p['failed'], $p['rows']) as $r)
			{
			$byId[$r['id']] = $r;
			}

		$check('MT kinds in plain words', $byId[$fOld]['kindWords'] === 'Password reset' && $byId[$fGone]['kindWords'] === 'Notification'
			&& $byId[$fNew]['kindWords'] === 'Daily summary' && $byId[$sent]['kindWords'] === 'Invitation' && $byId[$wait]['kindWords'] === 'Security notice');
		$check('MT the error: control characters gone', $byId[$fOld]['error'] === 'Server said: no such user', (string) $byId[$fOld]['error']);
		$check('MT whether the text is kept', $byId[$fOld]['hasText'] && !$byId[$fGone]['hasText']);
		$check('MT the page 2 asked for when there is one page: page 1, failed shown', $sO->mailPage(9)['page'] === 1 && $sO->mailPage(9)['failed'] !== []);

		$before = (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a', ['a' => $accountId]);
		$check('MT Send again: true', $sO->resend($fOld) === true);
		$row = $q('SELECT state, attempts, last_error, TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) AS due FROM mail_queue WHERE id = :id', ['id' => $fOld])->fetch(\PDO::FETCH_ASSOC);
		$q('UPDATE mail_queue SET next_attempt_at = NOW() + INTERVAL 1 DAY WHERE id = :id', ['id' => $fOld]);
		$check('MT ...back in the queue, tries reset, due now', $row['state'] === 'waiting' && (int) $row['attempts'] === 0 && $row['last_error'] === null && (int) $row['due'] <= 1, json_encode($row));
		$log = $q('SELECT action, target_type, target_id, details FROM activity_log WHERE account_id = :a AND id > :b', ['a' => $accountId, 'b' => $before])->fetchAll(\PDO::FETCH_ASSOC);
		$check('MT ...logged mail.resent, the kind and no address', count($log) === 1 && $log[0]['action'] === 'mail.resent' && (int) $log[0]['target_id'] === $fOld
			&& str_contains((string) $log[0]['details'], '"reset"') && !str_contains((string) $log[0]['details'], '@'), json_encode($log));
		$check('MT Send again twice: the second does nothing', $sO->resend($fOld) === false);
		$check('MT a failed mail whose text is gone: refused', $sO->resend($fGone) === false
			&& $one('SELECT state FROM mail_queue WHERE id = :id', ['id' => $fGone]) === 'failed');
		$check('MT a sent mail: refused', $sO->resend($sent) === false);
		$check('MT no such mail: 404', $throws(static fn () => $sO->resend(999999999), NotFound::class));

		$q("INSERT INTO mail_queue (account_id, kind, to_address, subject, body_html, body_text, state, attempts, next_attempt_at, created_at)"
			. " VALUES (:a, 'reset', 'x@mail.invalid', 'Other', '<p>x</p>', 'x', 'failed', 3, NOW() + INTERVAL 1 DAY, NOW())", ['a' => $otherId]);
		$foreign = (int) $pdo->lastInsertId();
		$check('MT another account\'s mail: 404, untouched', $throws(static fn () => $sO->resend($foreign), NotFound::class)
			&& $one('SELECT state FROM mail_queue WHERE id = :id', ['id' => $foreign]) === 'failed');

		$r = settings_mail($req('GET', '/admin/settings/mail'), $DO);
		$b = $r->body();
		$check('MT the page: the tab, the failed list, Send again only where the text is kept', $r->status === 200
			&& preg_match('~aria-current=page>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?Mail~', $b) === 1 && str_contains($b, '/admin/settings/mail/' . $fNew . '/resend')
			&& !str_contains($b, '/admin/settings/mail/' . $fGone . '/resend') && str_contains($b, 'Text no longer kept') && str_contains($b, 'Daily summary'));
		$r = settings_mail_resend($req('POST', '/admin/settings/mail/' . $fNew . '/resend', ['id' => (string) $fNew]), $DO);
		$q('UPDATE mail_queue SET next_attempt_at = NOW() + INTERVAL 1 DAY WHERE id = :id', ['id' => $fNew]);
		$check('MT the button: back to the tab with the notice', in_array($r->status, [302, 303], true) && str_contains((string) $r->header('Location'), 'done=resent'));
		$r = settings_mail($req('GET', '/admin/settings/mail', [], ['done' => 'resent']), $DO);
		$check('MT ...the notice shown', str_contains($r->body(), 'Put back in the queue'));

		// ============================================================== ST
		$v = $sO->searchView();
		$check('ST the state is one of the four, with words', in_array($v['state'], ['never', 'building', 'old', 'ready'], true) && $v['words'] !== '' && $v['unread'] >= 0 && $v['docs'] >= 0, json_encode($v));

		$before = (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a', ['a' => $accountId]);
		$check('ST Rebuild: true', $sO->rebuild() === true);
		$st = $q('SELECT building, build_kind, build_after_id FROM search_state WHERE account_id = :a', ['a' => $accountId])->fetch(\PDO::FETCH_ASSOC);
		$check('ST ...the list is being built from the start', $st !== false && $st['building'] === 'yes' && $st['build_kind'] === null && (int) $st['build_after_id'] === 0, json_encode($st));
		$check('ST ...the tab says so', $sO->searchView()['state'] === 'building');
		$check('ST ...logged search.rebuild_asked', $one('SELECT action FROM activity_log WHERE account_id = :a AND id > :b', ['a' => $accountId, 'b' => $before]) === 'search.rebuild_asked');

		$r = settings_search($req('GET', '/admin/settings/search'), $DO);
		$check('ST the page: the tab, the state, the button', $r->status === 200 && preg_match('~aria-current=page>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?Search~', $r->body()) === 1
			&& str_contains($r->body(), '/admin/settings/search/rebuild') && str_contains($r->body(), 'search-reindex.php'));
		$r = settings_search_rebuild($req('POST', '/admin/settings/search/rebuild'), $DO);
		$check('ST the button: back to the tab', in_array($r->status, [302, 303], true) && preg_match('/done=(rebuild|busy)/', (string) $r->header('Location')) === 1);
		}
	catch (\Throwable $e)
		{
		$check('c8-tabs ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		foreach (array_filter([$accountId, $otherId]) as $aid)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			if ($aid === $accountId)
				{
				$declared = require $basePath . '/core/Log/action-list.php';
				$written  = $q('SELECT DISTINCT action FROM activity_log WHERE account_id = :a', ['a' => $aid])->fetchAll(\PDO::FETCH_COLUMN);
				$check('AC (tabs) every action this test wrote is in the action list', array_diff($written, array_keys($declared)) === [], implode(',', array_diff($written, array_keys($declared))));
				}

			bfm_selftest_purge($pdo, $aid);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $aid]);
			}
		}
	})();
