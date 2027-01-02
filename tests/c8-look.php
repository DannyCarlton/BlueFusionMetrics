<?php
declare(strict_types=1);

/**
 * C8 self-test, M3 Part 6d: two accounts choosing their looks differently
 * (M3-BUILDPLAN.md Part 6d, Q7 A, Q8 A). In two throwaway accounts removed
 * at the end, each with its own Owner. Included by bin/c8-selftest.php,
 * which supplies $check(name, ok, detail), $throws(fn, class) and
 * $basePath.
 *
 * The Look tab's own checks are elsewhere: template-selftest (ThemeCheck,
 * the logo's setting, the accent color's refusals) and, through Apache on
 * installtest, devstatus/scripts/m3p6a-look.php, m3p6b-logo.php (the
 * logo's file checks) and m3p6c-accent.php. This one asks only what a
 * single-account install cannot: that one account's choice never reaches
 * another's pages.
 *
 * One throwaway theme, a copy of tests/themes/zqcolors named zq6d<hex>, is
 * put in themes/ and public/themes/ for the run and removed in finally
 * (with any zq6d theme a stopped run left behind).
 *
 *   LA  account A: its Owner chooses zq6d, an accent color and a logo;
 *       account B: an accent color and a logo of its own, the theme left
 *       as config.php's; each account's settings, stored files and Site
 *       log lines are its own; each Owner's Look tab and every page's
 *       stylesheets and top bar show only its own account's look; one
 *       account's logo and stylesheet addresses are 404 for the other
 *   LB  they swap: B chooses zq6d, A goes back to the default theme; each
 *       change reaches only its own account; the logos removed, their
 *       pictures gone from storage; AC every action written is declared
 *   LC  the four colors (LOOK Part 6c): refused on a theme with its menu on
 *       top; A goes to navy (the menu at the left): its accent color is kept
 *       and loaded by no page; four colors saved, logged, loaded last by A's
 *       pages and none of B's, their address 404 for B; tried ones (the
 *       sample and its stylesheet) change nothing; the one accent color
 *       refused there; back on the default theme the accent color again, the
 *       four kept; removed; someone who is no Owner, 403
 *   LD  LOOK Part 6e: on a theme with the menu at the left the tab itself is
 *       in the standard look, with none of the account's colors, and says so;
 *       on the default theme it keeps the accent color; the sample of any
 *       theme, in its own colors; the offer of the new look: to an Owner who
 *       has chosen nothing, gone after No thanks or any choice
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\Request;
use Bfm\Core\Settings\LookService;
use Bfm\Core\Settings\SiteAccent;
use Bfm\Core\Settings\SiteColors;
use Bfm\Core\Settings\SiteLogo;
use Bfm\Core\Settings\ThemeChoice;
use Bfm\Core\Settings\ThemeRefused;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/settings-look.php';
require_once $basePath . '/core/pages/account.php';

(static function () use ($check, $basePath): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo    = $boot->get(\PDO::class);
	$appUrl = (string) ($cfg['app']['url'] ?? '');

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};

	$sep   = DIRECTORY_SEPARATOR;
	$theme = 'zq6d' . bin2hex(random_bytes(3));
	$dirs  = static fn (string $name): array => [
		$basePath . $sep . 'themes' . $sep . $name,
		$basePath . $sep . 'public' . $sep . 'themes' . $sep . $name,
		];
	$rmTree = static function (string $dir) use (&$rmTree): void
		{
		if (!is_dir($dir))
			{
			return;
			}

		foreach (scandir($dir) ?: [] as $f)
			{
			if ($f === '.' || $f === '..')
				{
				continue;
				}

			$p = $dir . DIRECTORY_SEPARATOR . $f;
			is_dir($p) ? $rmTree($p) : @unlink($p);
			}

		@rmdir($dir);
		};
	$dropLeftThemes = static function () use ($basePath, $sep, $dirs, $rmTree): void
		{
		foreach (glob($basePath . $sep . 'themes' . $sep . 'zq6d*', GLOB_ONLYDIR) ?: [] as $d)
			{
			foreach ($dirs(basename($d)) as $x)
				{
				$rmTree($x);
				}
			}

		foreach (glob($basePath . $sep . 'public' . $sep . 'themes' . $sep . 'zq6d*', GLOB_ONLYDIR) ?: [] as $d)
			{
			$rmTree($d);
			}
		};

	$accountA = null;
	$accountB = null;
	$pngs     = [];

	try
		{
		$dropLeftThemes();

		// The throwaway theme: zqcolors under another name.
		$json          = json_decode((string) file_get_contents($basePath . '/tests/themes/zqcolors/theme.json'), true);
		$json['name']  = $theme;
		$json['title'] = 'Two accounts check ' . $theme;
		[$tDir, $pDir] = $dirs($theme);
		@mkdir($tDir, 0775, true);
		@mkdir($pDir . $sep . 'css', 0775, true);
		file_put_contents($tDir . $sep . 'theme.json', json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
		copy($basePath . '/tests/themes/zqcolors/public/css/colors.css', $pDir . $sep . 'css' . $sep . 'colors.css');

		$mkAccount = static function (string $name) use ($pdo): int
			{
			$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
				->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
			return (int) $pdo->lastInsertId();
			};
		$accountA = $mkAccount('The Look School A');
		$accountB = $mkAccount('The Look School B');
		$keysA    = bfm_selftest_seed($pdo, $accountA);
		$keysB    = bfm_selftest_seed($pdo, $accountB);

		$mkOwner = static function (int $account, array $keys, string $login, string $name) use ($pdo): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())'
			)->execute(['a' => $account, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Owner-pass-look-77'), 'lim' => $keys['full']]);
			return (int) $pdo->lastInsertId();
			};
		$ownerA = $mkOwner($accountA, $keysA, 'owner@look-a.local', 'Ada Owner');
		$ownerB = $mkOwner($accountB, $keysB, 'owner@look-b.local', 'Ben Owner');

		// A container a request, logged in as $uid in $account: shared
		// services (ThemeChoice, ThemeAssets, SiteAccent, SiteLogo) are read
		// once a request, so each look is asked in a fresh one.
		$as = static function (int $account, int $uid) use ($basePath, $cfg, $pdo): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($account);
			$t = new TenantContext();
			$t->bind($account);
			$sessions = new SessionStore($pdo, $t, AuthConfig::fromConfig([]));
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.9', 'c8-selftest');
			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};
		$req = static function (string $method, string $path) use ($appUrl): Request
			{
			return new Request($method, $path, [], [], ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'c8-selftest'], [], $appUrl);
			};

		// What a page of $account loads and shows: its stylesheets (in order)
		// and its top bar's logo, from Your account > Light or dark drawn for its
		// Owner (the Look tab itself is always in the standard look: LD).
		$page = static function (int $account, int $uid) use ($as, $req): array
			{
			$c = $as($account, $uid);
			$r = account_look($req('GET', '/account/look'), $c->get(Deps::class));
			preg_match_all('~<link rel="stylesheet" href="([^"]+)">~', $r->body(), $m);
			preg_match('~<img class="site-logo" src="([^"]+)"~', $r->body(), $lm);

			return ['status' => $r->status, 'styles' => $m[1], 'logo' => $lm[1] ?? null, 'body' => $r->body()];
			};
		$fresh = static function (int $account, int $uid) use ($as): array
			{
			$c = $as($account, $uid);

			return [
				'theme'  => $c->get(ThemeChoice::class)->active(),
				'stored' => $c->get(ThemeChoice::class)->stored(),
				'accent' => $c->get(SiteAccent::class)->current(),
				'aurl'   => $c->get(SiteAccent::class)->forPage(),
				'logo'   => $c->get(SiteLogo::class)->forPage(),
				];
			};
		$settings = static function (int $account) use ($q): array
			{
			$rows = $q("SELECT setting_key, setting_value FROM settings WHERE account_id = :a AND setting_key LIKE 'look.%' ORDER BY setting_key", ['a' => $account])
				->fetchAll(\PDO::FETCH_KEY_PAIR);

			return array_map('strval', $rows);
			};
		$lookLog = static function (int $account) use ($q): array
			{
			$out = [];

			foreach ($q("SELECT details FROM activity_log WHERE account_id = :a AND action = 'setting.changed' ORDER BY id", ['a' => $account])->fetchAll(\PDO::FETCH_COLUMN) as $d)
				{
				$j = json_decode((string) $d, true);

				if (is_array($j) && str_starts_with((string) ($j['setting'] ?? ''), 'look.'))
					{
					$out[] = $j['setting'] . ':' . $j['to'];
					}
				}

			return $out;
			};
		$png = static function (int $w, int $h, array $rgb) use (&$pngs): string
			{
			$img = imagecreatetruecolor($w, $h);
			imagefill($img, 0, 0, imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]));
			$p = tempnam(sys_get_temp_dir(), 'c8look');
			imagepng($img, $p);
			$pngs[] = $p;

			return $p;
			};

		// ============================================================== LA
		$lookA = $as($accountA, $ownerA)->get(LookService::class);
		$lookB = $as($accountB, $ownerB)->get(LookService::class);
		$check('LA both Owners may use the Look tab', $lookA->mayUse() && $lookB->mayUse());
		$check('LA the throwaway theme is installed for both', in_array($theme, array_column($lookA->overview()['themes'], 'name'), true)
			&& in_array($theme, array_column($lookB->overview()['themes'], 'name'), true));

		$check('LA A chooses the throwaway theme', $lookA->choose($theme) === true);
		$check('LA A: accent #8e44ad', $lookA->setAccent('#8e44ad') === true);
		$check('LA B: accent #0b6e4f', $lookB->setAccent('#0b6e4f') === true);

		$gd = function_exists('imagecreatetruecolor');
		$check('LA GD is here to make the test logos', $gd);
		$madeA = $gd ? $lookA->uploadLogo(UploadSource::local($png(300, 100, [200, 30, 30]), 'look-school-a-logo.png')) : null;
		$madeB = $gd ? $lookB->uploadLogo(UploadSource::local($png(120, 120, [30, 30, 200]), 'look-school-b-logo.png')) : null;
		$check('LA each logo kept at its own size', $madeA !== null && $madeA['width'] === 300 && $madeA['height'] === 100
			&& $madeB !== null && $madeB['width'] === 120 && $madeB['height'] === 120, json_encode([$madeA, $madeB]));

		$sA = $settings($accountA);
		$sB = $settings($accountB);
		$check('LA A\'s settings: its theme, its color, its logo', ($sA[ThemeChoice::KEY] ?? null) === $theme && ($sA[SiteAccent::KEY] ?? null) === '#8e44ad'
			&& isset($sA[SiteLogo::KEY]), json_encode($sA));
		$check('LA B\'s settings: no theme chosen, its own color and logo', !isset($sB[ThemeChoice::KEY]) && ($sB[SiteAccent::KEY] ?? null) === '#0b6e4f'
			&& isset($sB[SiteLogo::KEY]) && $sB[SiteLogo::KEY] !== $sA[SiteLogo::KEY], json_encode($sB));

		$idA = (int) explode(' ', $sA[SiteLogo::KEY] ?? '0')[0];
		$idB = (int) explode(' ', $sB[SiteLogo::KEY] ?? '0')[0];
		$check('LA each logo is a stored file of its own account', $idA > 0 && $idB > 0
			&& (int) $q('SELECT account_id FROM stored_files WHERE id = :i', ['i' => $idA])->fetchColumn() === $accountA
			&& (int) $q('SELECT account_id FROM stored_files WHERE id = :i', ['i' => $idB])->fetchColumn() === $accountB, "{$idA} {$idB}");

		$fA = $fresh($accountA, $ownerA);
		$fB = $fresh($accountB, $ownerB);
		$check('LA a new request in A: the throwaway theme, #8e44ad, A\'s logo', $fA['theme'] === $theme && $fA['stored'] === $theme
			&& $fA['accent'] === '#8e44ad' && $fA['aurl'] !== null && $fA['logo'] !== null && $fA['logo']['width'] === 300, json_encode($fA));
		$check('LA a new request in B: config.php\'s theme, #0b6e4f, B\'s logo', $fB['theme'] === $as($accountB, $ownerB)->get(ThemeChoice::class)->configured()
			&& $fB['stored'] === null && $fB['accent'] === '#0b6e4f' && $fB['logo'] !== null && $fB['logo']['width'] === 120, json_encode($fB));
		$check('LA the two accounts\' addresses differ', $fA['aurl'] !== $fB['aurl'] && $fA['logo']['src'] !== $fB['logo']['src']);

		$pA = $page($accountA, $ownerA);
		$pB = $page($accountB, $ownerB);
		$zq = '/themes/' . $theme . '/css/colors.css';
		$endsWith = static fn (array $list, string $tail): bool => $list !== [] && str_ends_with((string) end($list), $tail);
		// U1 Part 0a: a theme file's address ends in its version mark (?v=...); read it without.
		$hasTail  = static fn (array $list, string $tail): bool => array_filter($list, static fn (string $h): bool
			=> str_ends_with((string) preg_replace('~\?v=[0-9a-f]{8}\z~', '', $h), $tail)) !== [];
		$check('LA A\'s page: the theme\'s stylesheet, then A\'s accent last; A\'s logo in the top bar', $pA['status'] === 200
			&& $hasTail($pA['styles'], $zq) && $endsWith($pA['styles'], '/' . $fA['aurl'])
			&& $pA['logo'] !== null && str_ends_with($pA['logo'], '/' . $fA['logo']['src']), json_encode([$pA['styles'], $pA['logo']]));
		$check('LA A\'s page: nothing of B\'s', !str_contains($pA['body'], (string) $fB['aurl']) && !str_contains($pA['body'], $fB['logo']['src'])
			&& !str_contains($pA['body'], '#0b6e4f'));
		$check('LA B\'s page: no throwaway theme, B\'s accent last, B\'s logo', $pB['status'] === 200
			&& !$hasTail($pB['styles'], $zq) && $endsWith($pB['styles'], '/' . $fB['aurl'])
			&& $pB['logo'] !== null && str_ends_with($pB['logo'], '/' . $fB['logo']['src']), json_encode([$pB['styles'], $pB['logo']]));
		$check('LA B\'s page: nothing of A\'s', !str_contains($pB['body'], (string) $fA['aurl']) && !str_contains($pB['body'], $fA['logo']['src'])
			&& !str_contains($pB['body'], '#8e44ad'));

		$vA = substr((string) $fA['aurl'], strlen('look/accent/'));
		$vB = substr((string) $fB['aurl'], strlen('look/accent/'));
		$lA = substr($fA['logo']['src'], strlen('look/logo/'));
		$lB = substr($fB['logo']['src'], strlen('look/logo/'));
		$cA = $as($accountA, $ownerA);
		$cB = $as($accountB, $ownerB);
		$check('LA each account serves its own stylesheet and logo', $cA->get(SiteAccent::class)->file($vA) !== null && $cB->get(SiteAccent::class)->file($vB) !== null
			&& $cA->get(SiteLogo::class)->file($lA) !== null && $cB->get(SiteLogo::class)->file($lB) !== null);
		$check('LA ... and not the other\'s (404 at the other\'s addresses)', $cA->get(SiteAccent::class)->file($vB) === null && $cB->get(SiteAccent::class)->file($vA) === null
			&& $cA->get(SiteLogo::class)->file($lB) === null && $cB->get(SiteLogo::class)->file($lA) === null);
		$aCss = (string) ($cA->get(SiteAccent::class)->file($vA)['css'] ?? '');
		$check('LA A\'s stylesheet is made from A\'s color only', str_contains($aCss, '#8e44ad') && !str_contains($aCss, '#0b6e4f'));

		$logA = $lookLog($accountA);
		$logB = $lookLog($accountB);
		$check('LA the Site log: A\'s three changes in A', count($logA) === 3 && in_array(ThemeChoice::KEY . ':' . $theme, $logA, true)
			&& in_array(SiteAccent::KEY . ':#8e44ad', $logA, true), json_encode($logA));
		$check('LA the Site log: B\'s two in B, none of A\'s', count($logB) === 2 && in_array(SiteAccent::KEY . ':#0b6e4f', $logB, true)
			&& !in_array(ThemeChoice::KEY . ':' . $theme, $logB, true), json_encode($logB));

		// ============================================================== LB
		$lookA = $as($accountA, $ownerA)->get(LookService::class);
		$lookB = $as($accountB, $ownerB)->get(LookService::class);
		$check('LB B chooses the throwaway theme', $lookB->choose($theme) === true);
		$check('LB A goes back to the default theme', $lookA->choose('default') === true);
		$gA = $fresh($accountA, $ownerA);
		$gB = $fresh($accountB, $ownerB);
		$check('LB A: the default theme; its color and logo as they were', $gA['theme'] === 'default' && $gA['stored'] === 'default'
			&& $gA['accent'] === '#8e44ad' && $gA['logo']['src'] === $fA['logo']['src'], json_encode($gA));
		$check('LB B: the throwaway theme; its color and logo as they were', $gB['theme'] === $theme && $gB['stored'] === $theme
			&& $gB['accent'] === '#0b6e4f' && $gB['logo']['src'] === $fB['logo']['src'], json_encode($gB));
		$check('LB each accent address changed with its own theme only', $gA['aurl'] !== $fA['aurl'] && $gB['aurl'] !== $fB['aurl']);
		$check('LB the pages follow: the theme\'s stylesheet in B\'s, not in A\'s', $hasTail($page($accountB, $ownerB)['styles'], $zq)
			&& !$hasTail($page($accountA, $ownerA)['styles'], $zq));

		$pathA = (string) ($cA->get(SiteLogo::class)->file($lA)['path'] ?? '');
		$pathB = (string) ($cB->get(SiteLogo::class)->file($lB)['path'] ?? '');
		$check('LB A removes its logo', $as($accountA, $ownerA)->get(LookService::class)->removeLogo() === true);
		$hB = $fresh($accountB, $ownerB);
		$check('LB ... A has none, B keeps its own', $fresh($accountA, $ownerA)['logo'] === null && $hB['logo'] !== null
			&& $hB['logo']['src'] === $fB['logo']['src']);
		clearstatcache();
		$check('LB ... A\'s picture gone from storage, B\'s still there', $pathA !== '' && !is_file($pathA) && $pathB !== '' && is_file($pathB), "{$pathA} | {$pathB}");
		$removedB = $as($accountB, $ownerB)->get(LookService::class)->removeLogo();
		clearstatcache();
		$check('LB B removes its logo: its picture gone too', $removedB === true && !is_file($pathB));

		// ============================================================== LC
		$look    = static fn (int $account, int $uid): LookService => $as($account, $uid)->get(LookService::class);
		$refused = static function (callable $f, string $class): string
			{
			try
				{
				$f();

				return 'not refused';
				}
			catch (\Throwable $e)
				{
				return $e instanceof $class ? '' : get_class($e) . ': ' . $e->getMessage();
				}
			};
		$four  = ['header' => '#FFD91F', 'menu' => '236c16', 'buttons' => '#1a6fa8', 'highlight' => '#f7c8e0'];
		$kept  = '#ffd91f #236c16 #1a6fa8 #f7c8e0';
		$code  = 'ffd91f-236c16-1a6fa8-f7c8e0';
		$get   = static function (string $page, int $account, int $uid, array $route, array $query = []) use ($as, $appUrl): \Bfm\Core\Http\Response
			{
			$r = new Request('GET', '/admin/settings/look', $query, [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'c8-selftest'], [], $appUrl);

			return $page($r->withRouteParams($route), $as($account, $uid)->get(Deps::class));
			};

		$check('LC four colors on a theme with its menu on top: refused, nothing saved', $refused(static fn () => $look($accountA, $ownerA)->setColors($four), ThemeRefused::class) === ''
			&& !isset($settings($accountA)[SiteColors::KEY]));
		$check('LC A chooses navy, its menu at the left', $look($accountA, $ownerA)->choose('navy') === true);
		$n = $fresh($accountA, $ownerA);
		$check('LC ... its accent color is kept, and no page loads it', $n['accent'] === '#8e44ad' && $n['aurl'] === null);
		$check('LC ... one accent color is refused there', $refused(static fn () => $look($accountA, $ownerA)->setAccent('#0b6e4f'), ThemeRefused::class) === '' && $settings($accountA)[SiteAccent::KEY] === '#8e44ad');
		$check('LC a color that is none: refused, nothing saved', $refused(static fn () => $look($accountA, $ownerA)->setColors(['menu' => 'green'] + $four), ThemeRefused::class) === ''
			&& !isset($settings($accountA)[SiteColors::KEY]));

		$before = $lookLog($accountA);
		$try    = $get('settings_look_try', $accountA, $ownerA, ['four' => $code]);
		$own    = $get('settings_look_sample', $accountA, $ownerA, ['four' => 'own'], ['look' => 'dark']);
		$sample = $get('settings_look_sample', $accountA, $ownerA, ['four' => $code]);
		$check('LC tried: the stylesheet they make; the sample in it, and in the theme\'s own', $try->status === 200 && str_contains($try->body(), '--bfm-bar-bg: #ffd91f;')
			&& str_contains($sample->body(), '/admin/settings/look/try/' . $code) && str_contains($sample->body(), 'data-bs-theme="light"')
			&& !str_contains($own->body(), '/look/try/') && str_contains($own->body(), 'data-bs-theme="dark"') && !str_contains($sample->body(), '<script'));
		$tab = $get('settings_look', $accountA, $ownerA, [], ['colors' => $code]);
		$check('LC tried: the tab shows them as not saved yet', $tab->status === 200 && preg_match('~data-look-saved hidden~', $tab->body()) === 1 && str_contains($tab->body(), 'name="menu" value="#236c16"'));
		$check('LC tried: nothing saved, nothing logged', !isset($settings($accountA)[SiteColors::KEY]) && $lookLog($accountA) === $before);
		$check('LC tried: not four colors, 404', $refused(static fn () => $get('settings_look_try', $accountA, $ownerA, ['four' => 'own']), NotFound::class) === ''
			&& $refused(static fn () => $get('settings_look_sample', $accountA, $ownerA, ['four' => 'ffd91f']), NotFound::class) === '');

		$check('LC A saves them; the same again changes nothing', $look($accountA, $ownerA)->setColors($four) === true && $look($accountA, $ownerA)->setColors($four) === false
			&& ($settings($accountA)[SiteColors::KEY] ?? '') === $kept, json_encode($settings($accountA)));
		$check('LC ... one line in A\'s Site log, none in B\'s', array_values(array_diff($lookLog($accountA), $before)) === [SiteColors::KEY . ':' . $kept]
			&& !in_array(SiteColors::KEY . ':' . $kept, $lookLog($accountB), true), json_encode($lookLog($accountA)));
		$addr = (string) $as($accountA, $ownerA)->get(SiteColors::class)->forPage();
		$pA   = $page($accountA, $ownerA);
		$pB   = $page($accountB, $ownerB);
		$check('LC A\'s page loads them last, and no accent color; B\'s loads neither of A\'s', str_starts_with($addr, 'look/colors/') && $endsWith($pA['styles'], '/' . $addr)
			&& !str_contains(implode(' ', $pA['styles']), '/look/accent/') && !str_contains(implode(' ', $pB['styles']), '/look/colors/'), json_encode($pA['styles']));
		$v = substr($addr, strlen('look/colors/'));
		$check('LC their address: the stylesheet for A, 404 for B', str_contains($get('look_colors', $accountA, $ownerA, ['version' => $v])->body(), '--bfm-menu-bg: #236c16;')
			&& $refused(static fn () => $get('look_colors', $accountB, $ownerB, ['version' => $v]), NotFound::class) === '');

		$q('UPDATE users SET is_owner = 0 WHERE id = :i', ['i' => $ownerB]);
		$check('LC someone who is no Owner: 403 to save, remove, try or see the sample', $refused(static fn () => $look($accountB, $ownerB)->setColors($four), Forbidden::class) === ''
			&& $refused(static fn () => $look($accountB, $ownerB)->removeColors(), Forbidden::class) === ''
			&& $refused(static fn () => $get('settings_look_try', $accountB, $ownerB, ['four' => $code]), Forbidden::class) === ''
			&& $refused(static fn () => $get('settings_look_sample', $accountB, $ownerB, ['four' => 'own']), Forbidden::class) === '');
		$q('UPDATE users SET is_owner = 1 WHERE id = :i', ['i' => $ownerB]);

		$look($accountA, $ownerA)->choose('blue-fusion');
		$other = (string) $as($accountA, $ownerA)->get(SiteColors::class)->forPage();
		$check('LC another theme with its menu at the left: the same four, a new address', $settings($accountA)[SiteColors::KEY] === $kept && str_starts_with($other, 'look/colors/') && $other !== $addr);
		$look($accountA, $ownerA)->choose('default');
		$n = $fresh($accountA, $ownerA);
		$check('LC back on the default theme: the accent color again, the four kept and loaded by no page', $n['aurl'] !== null && $as($accountA, $ownerA)->get(SiteColors::class)->forPage() === null
			&& $settings($accountA)[SiteColors::KEY] === $kept);
		$check('LC removed; removing again changes nothing', $look($accountA, $ownerA)->removeColors() === true && $look($accountA, $ownerA)->removeColors() === false
			&& !isset($settings($accountA)[SiteColors::KEY]));

		// ============================================================== LD
		$sheetsOf = static function (\Bfm\Core\Http\Response $r): string
			{
			preg_match_all('~<link rel="stylesheet" href="([^"]+)">~', $r->body(), $m);

			return implode(' ', $m[1]);
			};
		$standard = 'This page is always in the standard look';
		$tab      = $get('settings_look', $accountA, $ownerA, []);
		$check('LD on the default theme the tab is as every page: the accent color, no line about it', str_contains($sheetsOf($tab), '/look/accent/') && !str_contains($tab->body(), $standard));
		$look($accountA, $ownerA)->choose('navy');
		$look($accountA, $ownerA)->setColors($four);
		$tab  = $get('settings_look', $accountA, $ownerA, []);
		$list = $sheetsOf($tab);
		$check('LD on navy, in four colors: the tab in the standard look, with neither, and it says so', $tab->status === 200 && str_contains($list, '/arrange-top.css') && !str_contains($list, '/arrange-side.css')
			&& !str_contains($list, '/themes/navy/') && !str_contains($list, '/look/') && str_contains($tab->body(), 'class="site-bar navbar') && str_contains($tab->body(), $standard), $list);
		$check('LD ... it still shows navy in use and its four colors', preg_match('~Navy\s*<span class="badge text-bg-success">In use</span>~', $tab->body()) === 1 && str_contains($tab->body(), 'data-look-colors'));
		$list = implode(' ', $page($accountA, $ownerA)['styles']);
		$check('LD ... every other page has both', str_contains($list, '/themes/navy/') && str_contains($list, '/look/colors/'), $list);
		// The login page a visitor is sent to from the tab (LOOK Part 7): no theme can keep an Owner out of it.
		$login = static function (string $return) use ($basePath, $cfg, $accountA, $appUrl): \Bfm\Core\Http\Response
			{
			require_once $basePath . '/core/pages/auth.php';
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountA);
			$c->get(SessionContext::class)->bindGuest();
			$server = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'c8-selftest'];

			return auth_login_form(new Request('GET', '/login', ['return' => $return], [], $server, [], $appUrl), $c->get(Deps::class));
			};
		$lists = array_map(static fn (string $r): string => $sheetsOf($login($r)), ['/', '/admin/settings/look', '/admin/settings/look?done=x', '/admin/settings/looking', '//x.example/admin/settings/look']);
		$plain = static fn (string $l): bool => str_contains($l, '/arrange-top.css') && !str_contains($l, '/themes/navy/') && !str_contains($l, '/look/');
		$check('LD the login page on the way to the tab: in the standard look', $plain($lists[1]) && $plain($lists[2]) && str_contains($login('/admin/settings/look')->body(), 'class="site-bar navbar'), $lists[1]);
		$check('LD ... on the way to any other page: in the site\'s own', !$plain($lists[0]) && !$plain($lists[3]) && !$plain($lists[4]) && str_contains($lists[0], '/themes/navy/'), $lists[3]);
		$s    = $get('settings_look_theme', $accountA, $ownerA, ['name' => 'blue-fusion'], ['look' => 'dark']);
		$list = $sheetsOf($s);
		$check('LD the sample of a theme not in use: its stylesheets, its own colors, dark when asked', $s->status === 200 && str_contains($list, '/themes/blue-fusion/') && !str_contains($list, '/themes/navy/')
			&& !str_contains($list, '/look/') && str_contains($s->body(), 'data-bs-theme="dark"') && str_contains($s->body(), 'arranged-side') && !str_contains($s->body(), '<script'), $list);
		$s = $get('settings_look_theme', $accountA, $ownerA, ['name' => 'openschoolhouse']);
		$check('LD ... one with its menu on top: the bar, no side menu', str_contains($s->body(), 'class="site-bar navbar') && !str_contains($s->body(), 'arranged-side') && str_contains($sheetsOf($s), '/themes/openschoolhouse/'));
		$check('LD ... a theme not on the server: 404', $refused(static fn () => $get('settings_look_theme', $accountA, $ownerA, ['name' => 'nothere']), NotFound::class) === '');

		$forget = static fn () => $q("DELETE FROM settings WHERE account_id = :a AND setting_key IN ('look.theme', 'look.offer')", ['a' => $accountB]);
		$forget();
		$before = $settings($accountA);
		$check('LD the new look is offered to an Owner who has chosen nothing, not to one who has', ($look($accountB, $ownerB)->offered()['title'] ?? null) === 'Blue Fusion' && $look($accountA, $ownerA)->offered() === null);
		$q('UPDATE users SET is_owner = 0 WHERE id = :i', ['i' => $ownerB]);
		$check('LD ... never to someone who is no Owner, who may not answer it or see a sample', $look($accountB, $ownerB)->offered() === null
			&& $refused(static fn () => $look($accountB, $ownerB)->closeOffer(), Forbidden::class) === ''
			&& $refused(static fn () => $get('settings_look_theme', $accountB, $ownerB, ['name' => 'navy']), Forbidden::class) === '');
		$q('UPDATE users SET is_owner = 1 WHERE id = :i', ['i' => $ownerB]);
		$look($accountB, $ownerB)->closeOffer();
		$check('LD No thanks: not offered again, the theme as it was, nothing in the other account', $look($accountB, $ownerB)->offered() === null && !isset($settings($accountB)[ThemeChoice::KEY]) && $settings($accountA) === $before);
		$forget();
		$look($accountB, $ownerB)->choose('navy');
		$look($accountB, $ownerB)->choose('default');
		$check('LD a theme chosen and given up for the old one: not offered again', $look($accountB, $ownerB)->offered() === null);
		}
	catch (\Throwable $e)
		{
		$check('c8-look ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		foreach (array_filter([$accountA, $accountB]) as $aid)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			$declared = require $basePath . '/core/Log/action-list.php';
			$written  = $q('SELECT DISTINCT action FROM activity_log WHERE account_id = :a', ['a' => $aid])->fetchAll(\PDO::FETCH_COLUMN);
			$check('AC (look) every action this test wrote is in the action list', array_diff($written, array_keys($declared)) === [], implode(',', array_diff($written, array_keys($declared))));

			// A logo a failed run left: its picture, then its row (purge).
			foreach ($q('SELECT storage_name FROM stored_files WHERE account_id = :a', ['a' => $aid])->fetchAll(\PDO::FETCH_COLUMN) as $name)
				{
				try
					{
					$boot->get(\Bfm\Core\Files\FileStorage::class)->delete($aid, (string) $name);
					}
				catch (\Throwable)
					{
					}
				}

			bfm_selftest_purge($pdo, $aid);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $aid]);
			}

		foreach ($dirs($theme) as $d)
			{
			$rmTree($d);
			}

		$dropLeftThemes();
		$check('LB the throwaway theme removed', !is_dir($dirs($theme)[0]) && !is_dir($dirs($theme)[1]));

		foreach ($pngs as $p)
			{
			@unlink($p);
			}
		}
	})();
