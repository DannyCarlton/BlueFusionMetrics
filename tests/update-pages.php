<?php
declare(strict_types=1);

/**
 * update-selftest's UP: Access > Updates and the Projects page's box (UPD
 * Part 2), in a throwaway account removed at the end. Shares the caller's
 * $check, $sign, $good, $one and $keys.
 *
 * The throwaway account is not the site's first, so the real service must
 * refuse its Owner; the rest is asked of a service told that she may, with a
 * made-up web reader and a folder of its own.
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsStore;
use Bfm\Core\Update\UpdateChecker;
use Bfm\Core\Update\UpdateRefused;
use Bfm\Core\Update\ShippedFiles;
use Bfm\Core\Update\UpdateFiles;
use Bfm\Core\Update\UpdateRun;
use Bfm\Core\Update\UpdateScreen;
use Bfm\Core\Update\UpdateService;
use Bfm\Core\Update\UpdateStarter;
use Bfm\Core\Update\UpdateStore;
use Bfm\Core\Update\WebReader;

require_once __DIR__ . '/throwaway-accounts.php';
require_once $basePath . '/core/Template/helpers.php';
require_once $basePath . '/core/pages/updates.php';
require_once $basePath . '/core/pages/projects.php';
require_once $basePath . '/core/pages/admin.php';

(static function () use ($check, $basePath, $sign, $good, $one, $keys): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo       = $boot->get(\PDO::class);
	$appUrl    = (string) ($cfg['app']['url'] ?? '');
	$folder    = sys_get_temp_dir() . '/bfm-updates-' . bin2hex(random_bytes(6));
	$accountId = null;

	// A site of three files for the updater to judge: never this copy.
	$site = sys_get_temp_dir() . '/bfm-updsite-' . bin2hex(random_bytes(6));

	foreach (array_merge(array_map(static fn (string $c): string => "core/{$c}.php", array_merge(UpdateStarter::ENGINE, ['Update/engine'])), ['core/bootstrap.php', 'public/index.php']) as $f)
		{
		UpdateFiles::folder(dirname($site . '/' . $f));
		copy($basePath . '/' . $f, $site . '/' . $f);
		}

	file_put_contents($site . '/' . ShippedFiles::PATH, ShippedFiles::make($site, '1.2.0'));

	$web = new class implements WebReader
		{
		public string $gives = '';
		public ?string $fails = null;

		public function read(string $address, int $maxBytes, int $seconds): string
			{
			return $this->fails === null ? $this->gives : throw new UpdateRefused($this->fails);
			}

		public function save(string $address, string $path, int $maxBytes, int $seconds): void
			{
			}
		};

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => 'The Update School', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$accountId = (int) $pdo->lastInsertId();
		$seed      = bfm_selftest_seed($pdo, $accountId);
		$tenant    = new TenantContext();
		$tenant->bind($accountId);
		$sessions  = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$mkUser = static function (string $login, string $name, bool $owner) use ($pdo, $accountId, $seed): int
			{
			$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')
				->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Owner-pass-upd-77'), 'lim' => $seed['full'], 'o' => $owner ? 1 : 0]);

			return (int) $pdo->lastInsertId();
			};

		// $may: null for the site's own service; true or false for one told so.
		$as = static function (int $uid, ?bool $may, string $version = '1.2.0') use ($basePath, $cfg, $accountId, $sessions, $web, $folder, $site, $keys): Deps
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.9', 'update-selftest');
			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			if ($may !== null)
				{
				$c->shared(UpdateService::class, static fn (Container $c): UpdateService => new UpdateService(
					static fn (): bool => $may, new UpdateChecker($web, new UpdateStore($folder), $keys, $version),
					static fn (): Platform => $c->get(Platform::class), $c->get(Permissions::class), $c->get(UserAccessStore::class),
					$c->get(Settings::class), $c->get(SettingsStore::class), $c->get(ActivityLog::class), $c->get(Transaction::class),
					new UpdateStarter($site), new UpdateStore($folder), $c->get(SessionContext::class), $c->get(\Bfm\Core\Auth\LoginThrottle::class), $c->get(\Bfm\Core\Auth\CredentialStore::class), static fn (): int => 0));
				}

			return $c->get(Deps::class);
			};
		$req = static fn (string $method, string $path, array $query = [], array $post = []): Request => new Request($method, $path, $query, $post,
			['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'update-selftest'], [], $appUrl);
		$not = static function (\Closure $do): bool
			{
			try
				{
				$do();
				}
			catch (NotFound)
				{
				return true;
				}

			return false;
			};

		$owner = $mkUser('owner@upd.local', 'Olive Owner', true);
		$mel   = $mkUser('mel@upd.local', 'Mel Member', false);

		foreach (['the Owner of another account' => $as($owner, null), 'a member' => $as($mel, null)] as $who => $d)
			{
			$check("{$who}: 404 on the page, Check now and the switch", $not(static fn () => updates_index($req('GET', '/admin/updates'), $d))
				&& $not(static fn () => updates_check($req('POST', '/admin/updates/check'), $d))
				&& $not(static fn () => updates_switch($req('POST', '/admin/updates/switch'), $d)));
			$check("{$who}: no box on the Projects page", $d->updates()->offer() === null);
			}

		$O    = $as($owner, true);
		$raw  = 0;
		$page = static function (Deps $d, string $done = '') use ($req, &$raw): string
			{
			$b    = updates_index($req('GET', '/admin/updates', $done === '' ? [] : ['done' => $done]), $d)->body();
			$raw += preg_match('/@(?:if|endif|else|foreach)\b|\{\{/', $b);

			return $b;
			};
		$b    = $page($O);
		$check('never looked: "Not yet", the switch on, nothing offered', str_contains($b, 'Not yet') && preg_match('/id="updates-check"[^>]*checked/', $b) === 1
			&& !str_contains($b, 'is ready') && !str_contains($b, 'The newest version'));

		$web->gives = $sign($good, $one);
		$r = updates_check($req('POST', '/admin/updates/check'), $O);
		$check('Check now: back to the page with its message', $r->status === 303 && str_ends_with((string) $r->header('Location'), '/admin/updates?done=looked'), (string) $r->header('Location'));
		$r = updates_check(new Request('POST', '/admin/updates/check', [], [], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'update-selftest',
			'HTTP_ACCEPT' => 'application/json'], [], $appUrl), $O);
		$check('Check now by the page\'s script: told where to go', $r->status === 200 && json_decode($r->body(), true) === ['ok' => true, 'redirect' => '/admin/updates?done=looked'], $r->body());
		$b = $page($O, 'looked');
		$check('Check now says it is looking, and when that is slow', str_contains($b, 'data-send-form data-sending="Looking for a new version..."') && str_contains($b, 'data-sending-slow="This is taking longer than usual.')
			&& str_contains($b, 'js/form-send.js') && str_contains($b, 'data-send-error hidden'));
		$check('the newer one: its number, day, what changed as HTML, a small update', str_contains($b, 'BlueFusionMetrics 1.2.1 is ready') && str_contains($b, 'Released Jan 4, 2027')
			&& str_contains($b, '<strong>Fixed</strong>') && str_contains($b, 'A small update') && str_contains($b, 'there is a newer version'));
		$check('this site can install it: the form, with a password', str_contains($b, 'Install 1.2.1') && str_contains($b, 'name="current_password"') && !str_contains($b, 'cannot use it yet') && !str_contains($b, 'cannot install it by itself'));

		$home = static fn (Deps $d): string => projects_index($req('GET', '/projects'), $d)->body();
		$check('the Projects page shows the box, with its link', str_contains($home($O), 'BlueFusionMetrics 1.2.1 is ready.') && str_contains($home($O), '/admin/updates'));
		$check('not to someone who may not update', !str_contains($home($as($mel, false)), 'is ready.'));
		$check('nor once the site is on it', !str_contains($home($as($owner, true, '1.2.1')), 'is ready.') && str_contains($page($as($owner, true, '1.2.1')), 'The newest version'));

		$web->gives = $sign(['php' => ['min' => '9.0', 'below' => '9.9'], 'notes' => "<script>alert(1)</script> [x](javascript:alert(1))"] + $good, $one);
		updates_check($req('POST', '/admin/updates/check'), $O);
		$b = $page($O);
		$check('one this PHP cannot run: says so, no way to it', str_contains($b, 'cannot use it yet') && str_contains($b, 'needs PHP 9.0') && !str_contains($b, '>Upgrading</a>'));
		$check('what is typed in the notes stays text', !str_contains($b, '<script>alert') && !str_contains($b, 'href="javascript:'));

		$web->fails = 'The server was <asleep>.';
		$r = updates_check($req('POST', '/admin/updates/check'), $O);
		$b = $page($O);
		$check('a look that fails: the page says why, and when it last worked', str_ends_with((string) $r->header('Location'), '/admin/updates')
			&& str_contains($b, 'The server was &lt;asleep&gt;.') && str_contains($b, 'The last time it worked was'));

		$check('switched off: saved', str_ends_with((string) updates_switch($req('POST', '/admin/updates/switch'), $O)->header('Location'), 'done=off'));
		$off = $as($owner, true);
		$check('then no box, and the box on the page is not ticked', $off->updates()->offer() === null && preg_match('/id="updates-check"[^>]*checked/', $page($off)) !== 1);
		$check('switched off twice: nothing changed', str_ends_with((string) updates_switch($req('POST', '/admin/updates/switch'), $off)->header('Location'), 'done=same'));
		$check('and on again', str_ends_with((string) updates_switch($req('POST', '/admin/updates/switch', [], ['check' => '1']), $off)->header('Location'), 'done=on') && $off->updates()->offer() === '1.2.1');
		$log = $pdo->prepare("SELECT details FROM activity_log WHERE account_id = :a AND action = 'setting.changed' ORDER BY id");
		$log->execute(['a' => $accountId]);
		$check('each change is in the log', array_map(static fn (string $d): array => json_decode($d, true), $log->fetchAll(\PDO::FETCH_COLUMN))
			== [['setting' => 'updates.check', 'from' => 1, 'to' => 0], ['setting' => 'updates.check', 'from' => 0, 'to' => 1]]);
		// --- small fixes by themselves (UPD Part 6)
		$check('small fixes by themselves: off to start', preg_match('/id="updates-auto"[^>]*checked/', $page($O)) !== 1 && $O->updates()->page()['auto'] === false);
		$check('switched on: saved, and said', str_ends_with((string) updates_switch($req('POST', '/admin/updates/switch', [], ['check' => '1', 'auto' => '1']), $O)->header('Location'), 'done=auto-on')
			&& str_contains($b = $page($as($owner, true), 'auto-on'), 'Small fixes are installed by themselves at night') && preg_match('/id="updates-auto"[^>]*checked/', $b) === 1 && !str_contains($b, 'This works only while'));
		$check('looking switched off, the other left on: the page says it waits on looking',
			str_ends_with((string) updates_switch($req('POST', '/admin/updates/switch', [], ['auto' => '1']), $O)->header('Location'), 'done=off')
			&& str_contains($page($as($owner, true)), 'This works only while the site looks for a new version once a day.'));
		$check('both changed back at once: "Saved."', str_ends_with((string) updates_switch($req('POST', '/admin/updates/switch', [], ['check' => '1']), $O)->header('Location'), 'done=saved')
			&& str_contains($page($as($owner, true), 'saved'), '>Saved.<'));
		$log = $pdo->prepare("SELECT details FROM activity_log WHERE account_id = :a AND action = 'setting.changed' ORDER BY id");
		$log->execute(['a' => $accountId]);
		$check('each change in the log, the one setting each', array_slice(array_map(static fn (string $d): array => json_decode($d, true), $log->fetchAll(\PDO::FETCH_COLUMN)), 2)
			== [['setting' => 'updates.auto', 'from' => 0, 'to' => 1], ['setting' => 'updates.check', 'from' => 1, 'to' => 0], ['setting' => 'updates.check', 'from' => 0, 'to' => 1],
				['setting' => 'updates.auto', 'from' => 1, 'to' => 0]]);
		$check('the General tab does not repeat it either', !in_array('updates.auto', array_column(admin_general_settings($O), 'key'), true));

		// Who is mailed, and what (UpdateAuto): each active Owner with a confirmed address.
		$pdo->prepare('UPDATE users SET contact_email = login_name, contact_verified_at = NOW() WHERE account_id = :a')->execute(['a' => $accountId]);
		$mkUser('owen@upd.local', 'Owen Unconfirmed', true);
		$gone = $mkUser('otto@upd.local', 'Otto Gone', true);
		$pdo->prepare('UPDATE users SET contact_email = login_name, contact_verified_at = NOW(), is_active = 0 WHERE id = :u')->execute(['u' => $gone]);
		$check('the Owners told: active, with a confirmed address; no member', \Bfm\Core\Update\UpdateAuto::owners($pdo, $accountId) === [['name' => 'Olive Owner', 'address' => 'owner@upd.local']]);
		$composer = new \Bfm\Core\Mail\MailComposer($boot->get(\Bfm\Core\Template\Engine::class), 'The Update School', 'http://bfm.example.test');
		$base     = ['displayName' => 'Olive Owner', 'updatesUrl' => 'http://bfm.example.test/admin/updates', 'from' => '1.2.0', 'to' => '1.2.1', 'when' => 'Jan 5, 2027 2:04 AM CST'];
		$m = $composer->compose('notice.update', 'owner@upd.local', 'mail/update-done', $base + ['ok' => true, 'problem' => null]);
		$check('the mail when it worked: what, when, and the way back', $m->subject === 'The Update School was updated to BlueFusionMetrics 1.2.1' && str_contains($m->text, 'installed BlueFusionMetrics 1.2.1 by itself')
			&& str_contains($m->text, 'Jan 5, 2027 2:04 AM CST') && str_contains($m->html, 'href="http://bfm.example.test/admin/updates"') && str_contains($m->text, 'back to 1.2.0'), $m->text);
		$m = $composer->compose('notice.update', 'owner@upd.local', 'mail/update-done', $base + ['ok' => false, 'problem' => 'It <broke>.']);
		$check('the mail when it did not: why, as it was, not tried again', $m->subject === 'BlueFusionMetrics 1.2.1 could not be installed on The Update School' && str_contains($m->html, 'It &lt;broke&gt;.')
			&& str_contains($m->text, 'put back as it was, on 1.2.0') && str_contains($m->text, 'will not try 1.2.1 again by itself'), $m->text);
		$m = $composer->compose('notice.update', 'owner@upd.local', 'mail/update-waiting', $base + ['reasons' => ['It needs PHP 8.1 or newer.', 'Another <reason>.']]);
		$check('the mail when it could not install by itself: each reason, once', $m->subject === 'BlueFusionMetrics 1.2.1 is ready for The Update School' && str_contains($m->html, '<li style="margin:0 0 4px 0;">It needs PHP 8.1 or newer.</li>')
			&& str_contains($m->html, 'Another &lt;reason&gt;.') && str_contains($m->text, 'not get this email again for 1.2.1'), $m->text);

		// --- Install (UPD Part 4)
		$web->fails = null;
		$web->gives = $sign($good, $one);
		updates_check($req('POST', '/admin/updates/check'), $O);
		rename($site . '/core/files.json', $site . '/away');
		$check('a copy that cannot replace its own files: says why, the help, and no form', str_contains($b = $page($O), 'cannot install it by itself') && str_contains($b, 'no list of its own files') && !str_contains($b, 'name="current_password"'));
		rename($site . '/away', $site . '/core/files.json');
		file_put_contents($site . '/core/bootstrap.php', "\n", FILE_APPEND);
		$check('a file changed by hand is named', str_contains($page($O), '<li>core/bootstrap.php</li>'));
		$ask = static fn (Deps $d, array $post): \Bfm\Core\Http\Response => updates_install($req('POST', '/admin/updates/install', [], $post), $d);
		$check('Install: 404 to a member', $not(static fn () => $ask($as($mel, null), ['version' => '1.2.1', 'current_password' => 'Owner-pass-upd-77'])));
		$r = $ask($O, ['version' => '1.2.1', 'current_password' => 'wrong one']);
		$check('a wrong password: 422, said, the box marked, the site open', $r->status === 422 && str_contains($r->body(), 'Your current password is wrong.') && str_contains($r->body(), 'aria-invalid') && !is_dir($site . '/updating'));
		$r = $ask($O, ['version' => '1.2.0', 'current_password' => 'Owner-pass-upd-77']);
		$check('another version than the one offered: refused', $r->status === 422 && str_contains($r->body(), 'not the newest version any more') && !is_dir($site . '/updating'));
		$r = $ask($O, ['version' => '1.2.1', 'current_password' => 'Owner-pass-upd-77']);
		$k = $r->cookie(UpdateScreen::COOKIE);
		$check('the right one: the site is closed, and only this browser gets the token', $r->status === 303 && is_file($site . '/updating/run.php') && $k !== null && $k['httponly'] && $k['samesite'] === 'Strict'
			&& hash('sha256', (string) $k['value']) === (UpdateRun::journal($site)['token'] ?? ''));
		$log = $pdo->prepare("SELECT target_name FROM activity_log WHERE account_id = :a AND action = 'site.update_begun'");
		$log->execute(['a' => $accountId]);
		$check('one line in the Site log', $log->fetchAll(\PDO::FETCH_COLUMN) === ['1.2.1']);

		foreach ([[true, false, 'Updated from 1.2.0 to 1.2.1 on'], [false, false, '1.2.1 could not be installed.'], [true, true, 'Updated from 1.2.0 to 1.2.1 by itself, at night, on'],
			[false, true, 'It is not tried again by itself.']] as [$ok, $auto, $part])
			{
			file_put_contents($folder . '/last.json', json_encode(['from' => '1.2.0', 'to' => '1.2.1', 'ok' => $ok, 'auto' => $auto, 'problem' => $ok ? null : 'It <broke>.', 'ended' => time() - 60, 'backup' => 'x']));
			$b = $page($O);
			$check('afterwards: "' . $part . '"', str_contains($b, $part) && ($ok || str_contains($b, 'It &lt;broke&gt;.')) && ($auto || !str_contains($b, 'by itself')));
			}

		// --- going back (UPD Part 5)
		UpdateFiles::clear($site . '/updating');
		$O2 = $as($owner, true, '1.2.1');
		$check('no backup: nothing about going back', !str_contains($page($O2), 'Going back to'));
		$b = $site . '/storage/updates/20261219-150000-1.2.0-to-1.2.1-0123456789ab';
		mkdir($b . '/db', 0700, true);
		file_put_contents($b . '/plan.json', '{"replaced":[],"removed":[],"added":[]}');
		file_put_contents($b . '/db/backup.json', json_encode(['format' => 1, 'id' => 'x', 'tables' => [], 'files' => [], 'finished' => '2026-12-19T15:00:00Z']));
		$check('a backup: going back, with what is lost, and a password', str_contains($p = $page($O2), 'Go back to 1.2.0') && str_contains($p, 'Dec 19, 2026 9:00 AM') && str_contains($p, 'Everything added or changed since then is lost') && str_contains($p, 'id="back-password"'));
		$check('not on the version before', !str_contains($page($O), 'Go back to'));
		$undo = static fn (Deps $d, array $post): \Bfm\Core\Http\Response => updates_back($req('POST', '/admin/updates/back', [], $post), $d);
		$check('going back: 404 to a member', $not(static fn () => $undo($as($mel, null), ['version' => '1.2.0', 'current_password' => 'Owner-pass-upd-77'])));
		$r = $undo($O2, ['version' => '1.2.0', 'current_password' => 'wrong']);
		$check('a wrong password: 422, said once, beside this form', $r->status === 422 && substr_count($r->body(), 'Your current password is wrong.') === 1 && !is_dir($site . '/updating'));
		$r = $undo($O2, ['version' => '1.1.0', 'current_password' => 'Owner-pass-upd-77']);
		$check('another version than the backup\'s: refused', $r->status === 422 && str_contains($r->body(), 'not there any more') && !is_dir($site . '/updating'));
		$r = $undo($O2, ['version' => '1.2.0', 'current_password' => 'Owner-pass-upd-77']);
		$check('the right one: the site is closed, to go back', $r->status === 303 && (UpdateRun::journal($site)['undo'] ?? null) === basename($b) && UpdateRun::journal($site)['to'] === '1.2.0');

		$check('no page above printed a template word', $raw === 0);
		$check('the General tab does not repeat it', !in_array('updates.check', array_column(admin_general_settings($O), 'key'), true));
		}
	catch (\Throwable $e)
		{
		$check('update-pages ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		UpdateFiles::clear($site);

		foreach (['notice.json', 'check.json', 'last.json', '.htaccess'] as $f)
			{
			@unlink($folder . '/' . $f);
			}

		@rmdir($folder);
		}
	})();
