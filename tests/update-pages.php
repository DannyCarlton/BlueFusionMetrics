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
use Bfm\Core\Update\UpdateService;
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

	$web = new class implements WebReader
		{
		public string $gives = '';
		public ?string $fails = null;

		public function read(string $address, int $maxBytes, int $seconds): string
			{
			return $this->fails === null ? $this->gives : throw new UpdateRefused($this->fails);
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
		$as = static function (int $uid, ?bool $may, string $version = '1.2.0') use ($basePath, $cfg, $accountId, $sessions, $web, $folder, $keys): Deps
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
					$c->get(Settings::class), $c->get(SettingsStore::class), $c->get(ActivityLog::class), $c->get(Transaction::class)));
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
		$b = $page($O, 'looked');
		$check('the newer one: its number, day, what changed as HTML, a small update', str_contains($b, 'BlueFusionMetrics 1.2.1 is ready') && str_contains($b, 'Released Jan 4, 2027')
			&& str_contains($b, '<strong>Fixed</strong>') && str_contains($b, 'A small update') && str_contains($b, 'there is a newer version'));
		$check('this site can run it: the way to the Upgrading help', str_contains($b, '/help/upgrading') && !str_contains($b, 'cannot use it yet'));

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

		foreach (['notice.json', 'check.json', '.htaccess'] as $f)
			{
			@unlink($folder . '/' . $f);
			}

		@rmdir($folder);
		}
	})();
