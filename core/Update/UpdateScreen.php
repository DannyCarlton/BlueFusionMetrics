<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * What the site answers while it is being updated (UPD Part 4). Called by
 * public/index.php before anything else of the site is loaded.
 *
 *   anyone                 503 and "This site is being updated"
 *   who began it           (the cookie COOKIE) the steps as they run
 *   ?updating=step         goes on with the update and answers JSON
 *   .../cron/run           BFM Cron's call from a page left open (cron.js):
 *                          goes on with it too, and answers 204 as always
 *
 * The page of whoever began it asks for step after step. When that page is
 * gone (closed, or the connection lost), the waiting pages of everyone else
 * do: once nothing has moved for STALE seconds, any of them goes on. An
 * update the nightly job began (UPD Part 6; the journal's `auto`) has no such
 * page, so any of them goes on at once, and so does the server's cron
 * (bin/cron.php, by the same rule). Nothing is decided by that: what is to be
 * done was settled, by an Owner with a password or by the Owner's switch for
 * small fixes, when the update began.
 */
final class UpdateScreen
	{
	public const COOKIE = 'bfm_updating';
	private const STALE = 45;

	/** Seconds a request of whoever began it works: short, so the page they watch moves (Danny 12-22: "It looks like it's stuck"). */
	private const TURN = 4;

	private const LABELS = [
		'wait'      => 'Closing the site to everyone else',
		'download'  => 'Downloading the new version',
		'unpack'    => 'Checking it and unpacking it',
		'database'  => 'Backing up the database',
		'keep'      => 'Backing up the files that will change',
		'swap'      => 'Putting the new files in',
		'migrate'   => 'Bringing the database up to date',
		'trial'     => 'Trying the new version',
		'backfiles' => 'Putting the old files back',
		'backdata'  => 'Putting the database back',
		'finish'    => 'Opening the site',
		];

	public static function answer(UpdateRun $run, string $base): void
		{
		ignore_user_abort(true);
		@set_time_limit(0);

		$j      = UpdateRun::journal($base);
		$token  = $_COOKIE[self::COOKIE] ?? null;
		$driver = $j !== null && is_string($token) && hash_equals((string) $j['token'], hash('sha256', $token));

		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		header('Referrer-Policy: same-origin');

		if (($_GET['updating'] ?? null) === 'step')
			{
			self::step($run, $j, $driver);

			return;
			}

		// At night it is often the only request there is (Part 6). No cookies come with it, so never the driver's.
		if (str_ends_with((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/cron/run'))
			{
			if (self::mayGoOn($j))
				{
				try
					{
					$run->step();
					}
				catch (\Throwable)
					{
					// The journal says what went wrong; the next request tries again.
					}
				}

			if (!headers_sent())
				{
				header_remove('Content-Type');
				http_response_code(204);
				}

			return;
			}

		$nonce = base64_encode(random_bytes(16));
		header('Content-Type: text/html; charset=utf-8');
		header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
		header('X-Frame-Options: DENY');
		header('Retry-After: 60');
		http_response_code(503);
		echo self::page($j, $driver, $nonce);
		}

	/**
	 * Whether someone other than whoever began it may move it on now: one the
	 * nightly job began, or one nothing has moved for STALE seconds.
	 */
	public static function mayGoOn(?array $j): bool
		{
		return $j !== null && (($j['auto'] ?? false) === true || time() - (int) $j['last'] >= self::STALE);
		}

	private static function step(UpdateRun $run, ?array $j, bool $driver): void
		{
		header('Content-Type: application/json; charset=utf-8');

		if (!$driver && !self::mayGoOn($j))
			{
			echo '{"open":false}';

			return;
			}

		try
			{
			$now = $driver ? $run->step(self::TURN) : $run->step();
			}
		catch (\Throwable $e)
			{
			$now = null;
			$say = $e instanceof UpdateRefused ? $e->getMessage() : 'An error stopped this step.';
			}

		// The trial makes a whole page in this request, headers and all.
		if (!headers_sent())
			{
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: no-store');
			http_response_code(200);
			}

		$out = ['open' => ($now['phase'] ?? null) === 'done'];

		if (!$driver)
			{
			// It moved: ask again soon, as whoever began it would.
			$out['more'] = $now !== null && !$out['open'];
			}
		else
			{
			$out += ['busy' => $now === null, 'trouble' => $say ?? $now['trouble'] ?? null, 'problem' => $now['problem'] ?? null, 'steps' => $now === null ? null : self::steps($now)];
			}

		echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		}

	/** @return list<array{0:string,1:string,2:?int}> label, how it stands (done, now, failed, later), and for the one now, the hundredths done where they can be counted */
	public static function steps(array $j): array
		{
		$phase = $j['phase'];
		$order = ($j['undo'] ?? null) === null ? UpdateRun::STEPS : UpdateRun::UNDO;

		if ($j['problem'] !== null)
			{
			// As far as it got, then the way back.
			$order = array_merge(array_slice($order, 0, (int) array_search($j['stopped'] ?? 'finish', $order, true) + 1),
				($j['swapped'] ?? false) ? (($j['migrated'] ?? false) ? UpdateRun::BACK : ['backfiles']) : [], ['finish']);
			$order = array_values(array_unique($order));
			}

		$out  = [];
		$seen = false;

		foreach ($order as $p)
			{
			$how = $phase === 'done' ? 'done' : ($p === $phase ? 'now' : ($seen ? 'later' : 'done'));
			$how = $j['problem'] !== null && $p === ($j['stopped'] ?? null) ? 'failed' : $how;
			$seen = $seen || $p === $phase;
			$out[] = [self::LABELS[$p], $how, $how === 'now' && is_int($j['part'] ?? null) ? $j['part'] : null];
			}

		return $out;
		}

	private static function page(?array $j, bool $driver, string $nonce): string
		{
		$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		$head = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
			. '<title>' . ($driver ? 'Updating' : 'Being updated') . '</title><style nonce="' . $nonce . '">'
			. ':root{color-scheme:light dark}body{margin:0;font:1rem/1.6 system-ui,sans-serif;background:#eef1f7;color:#1b2433}main{max-width:36rem;margin:12vh auto;padding:1.75rem 2rem;background:#fff;border:1px solid #d5dcea;border-radius:.4rem}'
			. 'h1{font-size:1.4rem;margin:0 0 .75rem}p{margin:.5rem 0}ol{list-style:none;margin:1rem 0;padding:0}li{padding:.3rem 0 .3rem 1.9rem;position:relative;color:#5a6477}li::before{position:absolute;left:.2rem;content:"\25CB"}'
			. 'li[data-how=done]{color:#1b2433}li[data-how=done]::before{content:"\2713";color:#1a7a3a}li[data-how=now]{color:#1b2433;font-weight:600}li[data-how=now]::before{content:"\25B6";color:#1556c0}li[data-how=failed]{color:#a11d1d;font-weight:600}li[data-how=failed]::before{content:"\2715"}'
			// The turning ring only while the script runs: without it nothing would be going on.
			. '.on li[data-how=now]::before{content:"";left:.1rem;top:.62rem;width:.75rem;height:.75rem;border:.17rem solid #1556c0;border-top-color:transparent;border-radius:50%;animation:turn 1s linear infinite}'
			. '@keyframes turn{to{transform:rotate(360deg)}}.part{font-weight:400;font-variant-numeric:tabular-nums}#clock{color:#5a6477;font-variant-numeric:tabular-nums}'
			. '@media(prefers-reduced-motion:reduce){.on li[data-how=now]::before{animation:none}}'
			. '.note{border-left:.25rem solid #c98a00;padding:.4rem .8rem;background:#fff8e6}[hidden]{display:none}'
			. '@media(max-width:40rem){main{margin:1rem;padding:1.25rem}}@media(prefers-color-scheme:dark){body{background:#10151f;color:#e6eaf2}main{background:#1a2130;border-color:#33405a}li{color:#a3aec2}li[data-how=done],li[data-how=now]{color:#e6eaf2}li[data-how=failed]{color:#ff9b9b}li[data-how=done]::before{color:#6fd08c}li[data-how=now]::before{color:#8ab4ff}.on li[data-how=now]::before{border-color:#8ab4ff;border-top-color:transparent}#clock{color:#a3aec2}.note{background:#2c2612}}'
			. '</style></head><body><main>';

		if (!$driver || $j === null)
			{
			return $head . '<h1>This site is being updated</h1><p>It will be back in a few minutes. This page opens the site by itself when it is ready. Nothing you saved is lost.</p>'
				. '<noscript><p>Open this page again in a few minutes.</p></noscript></main><script nonce="' . $nonce . '">'
				. self::script(false) . '</script></body></html>';
			}

		$list = '';

		foreach (self::steps($j) as [$label, $how, $part])
			{
			$list .= '<li data-how="' . $h($how) . '">' . $h($label) . '<span class="part" aria-hidden="true">' . ($part === null ? '' : ": {$part}%") . '</span></li>';
			}

		return $head . '<h1 id="title">' . (($j['undo'] ?? null) === null ? 'Updating to BlueFusionMetrics ' . $h((string) $j['to']) : 'Going back to BlueFusionMetrics ' . $h((string) $j['to'])) . '</h1>'
			. '<p>Please leave this page open. It takes a few minutes; the site is closed to everyone else until it is done.</p>'
			. '<ol id="steps" aria-live="polite">' . $list . '</ol>'
			. '<p id="clock" data-so-far="' . max(0, time() - (int) ($j['begun'] ?? time())) . '" hidden></p>'
			. '<p class="note" id="problem"' . ($j['problem'] === null ? ' hidden' : '') . '>' . $h((string) $j['problem']) . '</p>'
			. '<p class="note" id="trouble" hidden></p>'
			. '<noscript><p><a href="?updating=step">Go on with the next step</a>, then come back to this page, until the site opens.</p></noscript>'
			. '</main><script nonce="' . $nonce . '">' . self::script(true) . '</script></body></html>';
		}

	private static function script(bool $driver): string
		{
		if (!$driver)
			{
			return '(function(){function ask(){fetch("?updating=step",{cache:"no-store",credentials:"same-origin"}).then(function(r){return r.json().catch(function(){return{open:true}})})'
				. '.then(function(s){if(s.open!==false){location.reload();return}setTimeout(ask,s.more?1000:15000)}).catch(function(){setTimeout(ask,15000)})}setTimeout(ask,3000)})();';
			}

		return <<<'JS'
(function () {
	var list = document.getElementById('steps'), problem = document.getElementById('problem'), trouble = document.getElementById('trouble'), missed = 0;
	// The clock: moves every second, so a long step does not look like a stuck one; and says so when an answer is long in coming.
	var clock = document.getElementById('clock'), began = Date.now() - 1000 * Number(clock.getAttribute('data-so-far')), asked = Date.now();
	document.documentElement.className = 'on';
	function count(n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); }
	function tick() {
		var s = Math.max(0, Math.floor((Date.now() - began) / 1000)), m = Math.floor(s / 60);
		clock.textContent = (Date.now() - asked > 60000 ? 'This step is taking longer than usual. Please keep this page open. ' : 'Working. ')
			+ (m ? count(m, 'minute') + ' ' : '') + count(s % 60, 'second') + ' so far.';
	}
	clock.hidden = false;
	tick();
	setInterval(tick, 1000);
	function show(steps) {
		var li = list.children, same = li.length === steps.length;
		steps.forEach(function (x, i) { same = same && li[i].firstChild.data === x[0]; });
		if (!same) { list.textContent = ''; }
		steps.forEach(function (x, i) {
			var now = li[i], part = x[2] === null ? '' : ': ' + x[2] + '%';
			if (!now) {
				now = document.createElement('li');
				now.appendChild(document.createTextNode(x[0]));
				now.appendChild(document.createElement('span')).className = 'part';
				now.lastChild.setAttribute('aria-hidden', 'true');
				list.appendChild(now);
			}
			if (now.getAttribute('data-how') !== x[1]) { now.setAttribute('data-how', x[1]); }
			if (now.lastChild.textContent !== part) { now.lastChild.textContent = part; }
		});
	}
	function say(box, text) { box.hidden = !text; box.textContent = text || ''; }
	function later(seconds) { setTimeout(go, seconds * 1000); }
	function go() {
		asked = Date.now();
		fetch('?updating=step', {cache: 'no-store', credentials: 'same-origin'}).then(function (r) {
			return r.text().then(function (text) {
				var s = null;
				try { s = JSON.parse(text); } catch (e) { s = null; }
				// Not ours: the step died part way (the next one sees to it), or the site is open again.
				if (s === null || typeof s.open === 'undefined') {
					if (++missed > 3 && r.status < 500) { location.reload(); return; }
					later(2);
					return;
				}
				missed = 0;
				if (s.steps) { show(s.steps); }
				if (s.problem) { say(problem, s.problem + ' The site opens again as it was before.'); }
				say(trouble, s.trouble ? s.trouble + ' Trying again.' : '');
				if (s.open) { location.reload(); return; }
				later(s.trouble ? 5 : (s.busy ? 2 : 0.2));
			});
		}).catch(function () { say(trouble, 'The site did not answer. Trying again.'); later(3); });
	}
	go();
})();
JS;
		}
	}
