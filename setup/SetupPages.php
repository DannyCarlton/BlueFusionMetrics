<?php
declare(strict_types=1);

namespace Bfm\Setup;

use Bfm\Core\Update\HttpsReader;
use Bfm\Core\Update\ReleaseKeys;
use Bfm\Core\Update\UpdateRefused;

/** The setup's pages, in plain words: what it asks, what it is doing, what went wrong. bfm_page() and bfm_e() are the first half's. */
final class SetupPages
	{
	private const COOKIE = 'bfm_setup';

	private SetupRun $run;
	private string $site;
	private bool $https;
	private string $token = '';

	private function __construct(private readonly string $file, string $work, string $host)
		{
		$this->https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
			|| (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
		$this->site  = ($this->https ? 'https://' : 'http://') . $host . rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
		$this->run   = new SetupRun($file, $work, new HttpsReader(), ReleaseKeys::fromPems(\Bfm\Setup\release_keys()), $this->ask(...), \Bfm\Setup\made_from());
		}

	public static function answer(string $file, string $work, string $host): void
		{
		(new self($file, $work, $host))->page();
		}

	/** This website asked for one of its own paths, by nobody in particular. @return array{0:int,1:string} 0: no answer */
	private function ask(string $path): array
		{
		$url = $this->site . $path;

		if (function_exists('curl_init'))
			{
			$c = curl_init($url);
			curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_NOSIGNAL => true,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'BlueFusionMetrics']);

			foreach (HttpsReader::forThisServer() as $o => $v)
				{
				@curl_setopt($c, $o, $v);
				}

			$b = curl_exec($c);

			return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), is_string($b) ? substr($b, 0, 200000) : ''];
			}

		$in = @fopen($url, 'rb', false, stream_context_create(['http' => ['timeout' => 12, 'ignore_errors' => true, 'follow_location' => 0, 'user_agent' => 'BlueFusionMetrics']]));

		if ($in === false)
			{
			return [0, ''];
			}

		$b = (string) stream_get_contents($in, 200000);
		$h = (string) (stream_get_meta_data($in)['wrapper_data'][0] ?? '');

		return [preg_match('~\AHTTP/\S+ (\d{3})~', $h, $m) === 1 ? (int) $m[1] : 0, $b];
		}

	private function page(): void
		{
		$this->token = is_string($_COOKIE[self::COOKIE] ?? null) ? $_COOKIE[self::COOKIE] : '';
		$do = $_SERVER['REQUEST_METHOD'] === 'POST' && is_string($_POST['do'] ?? null) ? $_POST['do'] : '';

		if (!$this->run->isClaimed())
			{
			if (time() - (int) @filectime($this->file) > 86400)
				{
				// its name may have been seen by now, in a listing or a log
				\bfm_page('This file has been here too long', '<p>The setup has to be started within a day after you upload it, so that nobody else can find it and start it first.</p><p>Please delete <b>' . \bfm_e(basename($this->file)) . '</b> from your website. Then download the setup once more from <a href="https://bluefusionmetrics.com/setup">bluefusionmetrics.com/setup</a>, upload it, and open it right away.</p>', '', 403);

				return;
				}

			$do === 'start' ? $this->start() : $this->first();

			return;
			}

		if ($this->run->get('phase') === 'lost')
			{
			\bfm_page('The setup has lost its notes', '<p>It no longer knows how far it was, or who started it, so it stops here.</p>' . $this->beginAgain(), '', 403);

			return;
			}

		if (!$this->run->isMine($this->token))
			{
			\bfm_page('This setup was started in another browser', '<p>Only the browser that pressed <b>Start</b> can go on with it.</p><p><b>Was that you?</b> Go back to that browser.</p>'
				. '<p><b>Was it not you, or can you not find it?</b></p>' . $this->beginAgain(), '', 403);

			return;
			}

		if ($do !== '' && !(is_string($_POST['form'] ?? null) && hash_equals($this->form(), $_POST['form'])))
			{
			$do = '';
			}

		if ($do !== '' && !$this->run->lock())
			{
			$this->waiting('It is still busy with the step before.');

			return;
			}

		try
			{
			switch ($do)
				{
				case 'where':
					if ($this->run->get('phase') === 'where')
						{
						$this->run->choose((string) ($_POST['way'] ?? ''), strtolower(trim((string) ($_POST['name'] ?? ''))));
						}

					break;

				case 'go':
					$max = (int) ini_get('max_execution_time');
					$this->run->go(microtime(true) + ($max > 0 ? min(6, $max / 3) : 6));
					break;

				case 'works':
				case 'worksnot':
					$this->run->seen($do === 'works');
					break;

				case 'finish':
					if ($this->run->get('phase') === 'done' && !$this->run->isInstalled())
						{
						$this->finish();

						return;
						}

					break;

				case 'stop':
					$gone = $this->run->stop();
					$rest = $this->run->remains();
					\bfm_page('Stopped', ($rest === null ? '<p>Everything the setup made is gone again, and your website is as it was.</p>' : '<p class="box mind">Your website is as it was. A part of the folder <b>' . \bfm_e($rest) . '</b>, beside your website\'s folder, could not be deleted. Please delete that folder in your host\'s File Manager.</p>') . ($gone ? '<p>This file has deleted itself.</p>' : $this->left())
						. '<p>To try again, download the setup from <a href="https://bluefusionmetrics.com/setup">bluefusionmetrics.com/setup</a>.</p>');

					return;
				}
			}
		catch (UpdateRefused $e)
			{
			$this->refused($e->getMessage());

			return;
			}

		if ($this->run->get('phase') === 'gone' || ($this->run->get('phase') === 'done' && $this->run->isInstalled()))
			{
			$gone = $this->run->leave();
			\bfm_page('This setup is finished', '<p>' . ($gone ? 'It has deleted itself. There is nothing more to do here.' : 'There is nothing more to do here.') . '</p>' . ($gone ? '' : $this->left()));

			return;
			}

		match ($this->run->get('phase'))
			{
			'start'  => $this->tryAndAsk(),
			'where'  => $this->where(),
			'look'   => $this->look(),
			'done'   => $this->done(),
			default  => $this->run->get('problem') !== null ? $this->refused((string) $this->run->get('problem')) : $this->waiting(),
			};
		}

	// ------------------------------------------------------------- forms

	private function form(): string
		{
		return substr(hash('sha256', 'form ' . $this->token), 0, 40);
		}

	private function fields(string $do): string
		{
		return '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="form" value="' . $this->form() . '">';
		}

	private function button(string $do, string $words, string $class = ''): string
		{
		return '<form method="post">' . $this->fields($do) . '<button type="submit"' . ($class === '' ? '' : ' class="' . $class . '"') . '>' . $words . '</button></form>';
		}

	// ------------------------------------------------------------- pages

	/** For someone who cannot go on with this setup: what to delete, so that nobody else can go on with it either. */
	private function beginAgain(): string
		{
		$made  = $this->run->get('made');
		$list  = '<li>the file <b>' . \bfm_e(basename($this->file)) . '</b> in your website\'s folder</li>';
		$links = array_map(static fn (string $l): string => '<b>' . \bfm_e($l) . '</b>', $made['links']);
		$list .= $links === [] ? '' : '<li>in the same folder: ' . implode(', ', $links) . '</li>';
		$home  = $made['home'] === true ? (string) $this->run->get('home') : '';
		$list .= $home === '' ? '' : '<li>the folder <b>' . \bfm_e(basename($home)) . '</b>, ' . (basename(dirname($home)) === 'private' ? 'in the folder private beside your website\'s folder' : 'beside your website\'s folder, not in it') . '</li>';
		$maybe = $this->run->get('phase') === 'lost' ? '<p>Look also for a folder called <b>bfm</b> beside your website\'s folder. If you had not used the site yet, delete it too.</p>' : '';

		return '<p>Please delete, in your host\'s File Manager:</p><ul>' . $list . '</ul>' . $maybe . ($home === '' ? '' : '<p>Delete all of it, or whoever started it could still go on. (Is it a site you use already? Then delete only the file.)</p>')
			. '<p>Then download the setup once more from <a href="https://bluefusionmetrics.com/setup">bluefusionmetrics.com/setup</a>, upload it, and open it right away. It has a new name that nobody else knows.</p>';
		}

	private function first(): void
		{
		$safe = $this->https ? '' : '<p class="box mind"><b>This page was opened without https.</b> Later you type passwords here. If your website has a safe address, open <a href="' . \bfm_e('https' . substr($this->site, 4) . basename($this->file)) . '">this page there</a> instead.</p>';
		\bfm_page('Set up BlueFusionMetrics here', $safe . '<p>Your host has what it needs. The setup now does this, in about a minute:</p><ol><li>It asks you one thing: where on your website it goes.</li><li>It downloads the newest version and checks that it is the real one.</li><li>It puts everything in place. Nothing you have on your website is changed.</li></ol>'
			. '<p>After that you make a database and answer a few questions.</p><form method="post"><input type="hidden" name="do" value="start"><button type="submit">Start</button></form>');
		}

	private function start(): void
		{
		if (!$this->run->lock())
			{
			\bfm_page('It is busy', '<p>The setup is busy, or this host does not let it keep track of who uses it. Wait a minute, then load this page again.</p>', '', 503);

			return;
			}

		if ($this->run->isClaimed())
			{
			$this->page();

			return;
			}

		try
			{
			$this->token = $this->run->claim();
			}
		catch (UpdateRefused $e)
			{
			\bfm_page('It could not start', '<p class="box bad" role="alert">' . \bfm_e($e->getMessage()) . '</p><p>Make some room in your hosting, then load this page again. Nothing on your website was changed.</p>', '', 503);

			return;
			}

		// Lax, not Strict: the button on bluefusionmetrics.com/setup leads here too, and must not find a stranger. Every step
		// is a post with a code of its own, and with a post from another site no such cookie comes along.
		setcookie(self::COOKIE, $this->token, ['expires' => 0, 'path' => (string) ($_SERVER['SCRIPT_NAME'] ?? '/'), 'secure' => $this->https, 'httponly' => true, 'samesite' => 'Lax']);

		// the cookie first, on its own: the trial takes a while, and an answer lost meanwhile would leave the owner outside
		header('Location: ' . rawurlencode(basename($this->file)), true, 303);
		}

	private function tryAndAsk(): void
		{
		if (!$this->run->lock())
			{
			$this->waiting('It is still busy with the step before.');

			return;
			}

		try
			{
			$this->run->get('phase') !== 'start' || $this->run->tryLink();
			}
		catch (UpdateRefused $e)
			{
			$this->refused($e->getMessage());

			return;
			}

		$this->where();
		}

	private function where(string $wrong = ''): void
		{
		$say = ($wrong === '' ? '' : '<p class="box bad" role="alert">' . \bfm_e($wrong) . '</p>')
			. ($this->run->isOtherUser() ? '<p class="box mind">On this server PHP does not run under your own name. On a server of your own that is fine. On hosting you share with others, their programs might be able to read this site\'s passwords: ask your host whether PHP can run as your own user (suEXEC or PHP-FPM).</p>' : '');

		if ($this->run->get('link') === 'no')
			{
			\bfm_page('Your site needs an address of its own', $say . '<p>Most hosts let BlueFusionMetrics live in a folder of your website. Yours does not. It still works, with an address such as <b>school.yourfamily.com</b>.</p><p>The setup puts everything on your host now. Then it shows you the one step you do yourself.</p>'
				. '<form method="post">' . $this->fields('where') . '<input type="hidden" name="way" value="address"><button type="submit">Go on</button></form>' . $this->button('stop', 'Stop', 'quiet'));

			return;
			}

		$name  = strtolower(trim((string) ($_POST['name'] ?? '')));
		$at    = '<p class="at">Your site\'s address: <b>' . \bfm_e($this->site) . '<span id="shown">' . \bfm_e($name === '' ? 'school' : $name) . '</span>/</b></p>';
		$alone = $this->run->isAlone();
		$box   = '<label for="name">Name in the address</label><p><input type="text" id="name" name="name" value="' . \bfm_e($name === '' ? 'school' : $name) . '" maxlength="40" autocomplete="off" autocapitalize="none" spellcheck="false"></p>' . $at;

		$form = $alone
			? '<p class="pick"><label class="pick"><input type="radio" name="way" value="here" checked> Right here: <b>' . \bfm_e($this->site) . '</b></label><label class="pick"><input type="radio" name="way" value="folder"> In a folder of it, by this name:</label></p>' . $box
			: '<input type="hidden" name="way" value="folder"><p>It gets a folder of its own on your website. Give it a short name, such as school, home or office.</p>' . $box;

		\bfm_page('Where should it go?', $say . '<form method="post">' . $this->fields('where') . $form . '<button type="submit">Go on</button></form>' . $this->button('stop', 'Stop', 'quiet'),
			"var n=document.getElementById('name'),s=document.getElementById('shown');n.addEventListener('input',function(){s.textContent=n.value.trim().toLowerCase()||'...';var r=document.querySelector('input[value=folder][type=radio]');if(r)r.checked=true});");
		}

	private function waiting(string $also = ''): void
		{
		[$pc, $words] = $this->run->progress();
		\bfm_page('Setting it up', '<div class="bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pc . '"><i class="w' . (int) (round($pc / 5) * 5) . '"></i></div><p role="status">' . \bfm_e($words) . ' ...' . ($also === '' ? '' : ' ' . \bfm_e($also)) . '</p><p>This page goes on by itself. Leave it open.</p>'
			. '<form method="post" id="on">' . $this->fields('go') . '<noscript><button type="submit">Go on</button></noscript></form>',
			"setTimeout(function(){document.getElementById('on').submit()}," . ($also === '' ? 150 : 2000) . ');');
		}

	private function refused(string $why): void
		{
		if ($this->run->get('phase') === 'where')
			{
			$this->where($why);

			return;
			}

		$bad = '<p class="box bad" role="alert">' . \bfm_e($why) . '</p>';

		if ($this->run->hasBegun())
			{
			\bfm_page('The site stays', $bad . '<p>The setup itself is not needed any more.</p>' . $this->button('finish', 'Delete the setup, keep the site'));

			return;
			}

		\bfm_page('It could not go on', $bad . ($this->run->get('made')['links'] === [] ? '<p>Nothing on your website was changed.</p>' : '') . $this->button('go', 'Try again') . $this->button('stop', 'Stop, and take away what the setup made', 'quiet'));
		}

	private function installer(): string
		{
		return $this->site . $this->installerFromHere();
		}

	/** Without the website's address: the browser then keeps to the https it came by, whatever this server knows of it. */
	private function installerFromHere(): string
		{
		$name = (string) $this->run->get('name');

		return ($name === '' ? '' : $name . '/') . 'install.php';
		}

	private function look(): void
		{
		\bfm_page('Please look for yourself', '<p>Everything is in place, but your host does not let the setup check its own work. Would you do it?</p><ol><li>Click <a href="' . \bfm_e($this->installer()) . '" target="_blank" rel="noopener">this link</a>. It opens in a new tab.</li><li>Do you see a page called <b>Requirements</b>?</li><li>Come back to this tab and click what you saw.</li></ol>'
			. $this->button('works', 'Yes, I see Requirements') . $this->button('worksnot', 'No, something else', 'quiet'));
		}

	private function left(): string
		{
		return '<p class="box mind">Your host did not let the setup delete its own file. Please delete <b>' . \bfm_e(basename($this->file)) . '</b> from your website.</p>';
		}

	/** The way in: the installer's token, sent by a button. */
	private function handover(string $to, string $fields = ''): string
		{
		return '<form method="post"' . ($to === '' ? '' : ' action="' . \bfm_e($to) . '"') . '>' . $fields . '<input type="hidden" name="action" value="handover"><input type="hidden" name="token" value="' . \bfm_e($this->run->code()) . '"><button type="submit">Go on</button></form>';
		}

	private function done(): void
		{
		try
			{
			$this->run->code();
			}
		catch (UpdateRefused $e)
			{
			\bfm_page('One more thing', '<p class="box bad" role="alert">' . \bfm_e($e->getMessage()) . '</p><p>The site itself is in place. Make some room in your hosting, then load this page again.</p>', '', 503);

			return;
			}

		$this->last();
		}

	/** This page can be loaded again as often as need be: the setup goes only when its button is pressed. */
	private function last(): void
		{
		$own  = $this->run->get('way') === 'address';
		$home = basename((string) $this->run->get('home'));
		$home = (basename(dirname((string) $this->run->get('home'))) === 'private' ? 'private/' : '') . $home;
		$at   = '<p class="box good">BlueFusionMetrics is on your website, at <b>' . \bfm_e(substr($this->installer(), 0, -11)) . '</b>.</p>';

		if ($this->run->handsOver())
			{
			\bfm_page('It is in place', $at . '<p>Two things are left: an empty database, which you make in your host\'s control panel, and a login of your own. The next pages show you how.</p>'
				. '<p>Go on in this browser: it is the only one that gets in without a code. The setup then deletes itself.</p>' . $this->handover('', $this->fields('finish')));

			return;
			}

		$key  = '<p>The installer asks for a <b>token</b>. This is it:</p><p class="box say" id="code">' . \bfm_e($this->run->code()) . '</p><p><button type="button" class="quiet" id="copy" hidden>Copy the token</button></p>';
		$copy = "var b=document.getElementById('copy'),c=document.getElementById('code');b.hidden=false;b.onclick=function(){var r=document.createRange(),s=getSelection(),ok=false;r.selectNodeContents(c);s.removeAllRanges();s.addRange(r);try{ok=document.execCommand('copy')}catch(e){}b.textContent=ok?'Copied':'Press Ctrl+C'};";
		$end  = '<p>Have you put the token somewhere safe? Then you do not need this page any more:</p>' . $this->button('finish', 'Done: delete the setup', 'quiet');

		if ($own)
			{
			\bfm_page('One step for you', '<p class="box good">BlueFusionMetrics is on your host, in the folder <b>' . \bfm_e($home) . '</b>.</p><p>Now give it an address:</p><ol><li>In your host\'s control panel, click <b>Domains</b>, then <b>Create A New Domain</b>.</li><li>Type the address you want, such as <b>school.yourfamily.com</b>.</li><li>Untick <b>Share document root</b> if it is there. In <b>Document Root</b> type <b>' . \bfm_e($home) . '/public</b>.</li><li>Click <b>Submit</b>, and wait until the address opens with https://. That can take an hour.</li></ol><p><a href="https://bluefusionmetrics.com/install/by-hand/#part2" target="_blank" rel="noopener">See these steps with pictures</a>.</p>'
				. '<p>No such page? Send your host\'s help desk this:</p><p class="box say">Please make the address school.yourfamily.com, with HTTPS, and set its document root to the folder ' . \bfm_e($home) . '/public in my home folder.</p><p>Then open the new address: the installer starts by itself, and shows you how to make the database.</p>' . $key . $end, $copy);

			return;
			}

		\bfm_page('It is in place', $at . $key . '<p>Next, make a database in your host\'s control panel, and write down its name, its user and the password. Then:</p><p><a class="go" href="' . \bfm_e($this->installer()) . '" target="_blank" rel="noopener">Open the installer</a></p>' . $end, $copy);
		}

	/** The last button: the setup goes, and the browser is sent on with what it just posted (307), the token among it. */
	private function finish(): void
		{
		$by   = $this->run->handsOver() && isset($_POST['token']);
		$to   = $this->installerFromHere();
		$form = $by ? $this->handover($to) : '';
		$gone = $this->run->leave();

		if ($by && $gone)
			{
			header('Location: ' . $to, true, 307);

			return;
			}

		\bfm_page($gone ? 'The setup is gone' : 'One file is left', ($gone ? '<p>It has deleted itself. You can close this page.</p>' : $this->left()) . $form);
		}
	}
