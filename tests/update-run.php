<?php
declare(strict_types=1);

/**
 * update-selftest's UR: UpdateStarter and UpdateRun (UPD Part 4) on a
 * made-up site of a few files in the temporary folder, with e1-selftest's
 * test database, claude_bfm_pptest (emptied before and after), and a
 * made-up web. The new version's own steps are stand-ins here; the real ones
 * are tried on a whole site (devstatus/scripts/upd4-real.php). Shares the
 * caller's $check, $keys, $one, $sign and $good.
 */

use Bfm\Core\Files\ZipWriter;
use Bfm\Core\Update\ShippedFiles;
use Bfm\Core\Update\UpdateFile;
use Bfm\Core\Update\UpdateFiles;
use Bfm\Core\Update\UpdateRefused;
use Bfm\Core\Update\UpdateRun;
use Bfm\Core\Update\UpdateScreen;
use Bfm\Core\Update\UpdateStarter;
use Bfm\Core\Update\WebReader;

(static function () use ($check, $basePath, $keys, $one, $sign, $good): void
	{
	$cfg  = (array) (bfm_config()['db'] ?? []);
	$name = 'claude_bfm_pptest';
	$open = static fn (): \PDO => new \PDO('mysql:host=' . ($cfg['host'] ?? '127.0.0.1') . ';port=' . (int) ($cfg['port'] ?? 3306) . ';dbname=' . $name . ';charset=utf8mb4',
		(string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]);

	try
		{
		$db = $open();
		}
	catch (\PDOException $e)
		{
		$check("the test database {$name} can be reached (the site's database account needs ALL on it)", false, $e->getMessage());

		return;
		}

	$fill = static function () use ($db): void
		{
		$db->exec('SET foreign_key_checks = 0');

		foreach ($db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $x)
			{
			$db->exec("DROP TABLE `{$x}`");
			}

		$db->exec('CREATE TABLE settings (id INT PRIMARY KEY, v VARCHAR(20)) ENGINE=InnoDB');
		$db->exec("INSERT INTO settings VALUES (1, 'old'), (2, 'old')");
		$db->exec('CREATE TABLE sessions (id INT PRIMARY KEY) ENGINE=InnoDB');        // Part 8c Q2: going back ends every login
		$db->exec('INSERT INTO sessions VALUES (1)');
		};
	$data = static fn (): array => [$db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN), $db->query('SELECT * FROM settings ORDER BY id')->fetchAll(\PDO::FETCH_NUM)];

	$root = sys_get_temp_dir() . '/bfm-run-' . bin2hex(random_bytes(6));
	mkdir($root, 0700);

	// The engine's own files are part of both versions, so the copy in updating/engine/ is the real one.
	$engine = [];

	foreach (array_merge(UpdateStarter::ENGINE, ['Update/engine']) as $c)
		{
		$engine["core/{$c}.php"] = (string) file_get_contents($basePath . "/core/{$c}.php");
		}

	$old = $engine + [
		'README.md' => "one\n", 'core/version.php' => "<?php return '1.2.0';\n", 'core/bootstrap.php' => "<?php // old\n", 'core/same.php' => "<?php // the same\n",
		'core/gone/a.php' => "<?php // dropped\n", 'core/Auth/x.php' => "<?php // old x\n", 'public/index.php' => "<?php // old door\n", 'public/install.php' => "<?php // old installer\n",
		'public/themes/default/a.css' => 'old', 'extras/bundle-1.zip' => 'old bundle',
		];
	$next = array_diff_key($old, ['core/gone/a.php' => 1, 'extras/bundle-1.zip' => 1]);
	$next = ['README.md' => "two\n", 'core/version.php' => "<?php return '1.2.1';\n", 'core/bootstrap.php' => "<?php // new\n", 'core/Auth/x.php' => "<?php // new x\n",
		'public/index.php' => "<?php // new door\n", 'public/install.php' => "<?php // new installer\n", 'public/themes/default/a.css' => 'new',
		'core/fresh/deep/b.php' => "<?php // added\n", 'extras/bundle-2.zip' => 'new bundle'] + $next;
	$next['core/Update/OurTables.php'] = str_replace("'accounts',", "'accounts', 'newer_things',", $next['core/Update/OurTables.php']);

	$lay = static function (string $dir, array $files): void
		{
		foreach ($files as $rel => $text)
			{
			if (!is_dir(dirname("{$dir}/{$rel}")))
				{
				mkdir(dirname("{$dir}/{$rel}"), 0755, true);
				}

			file_put_contents("{$dir}/{$rel}", $text);
			}
		};
	$zip = static function (array $files, ?string $list = null, string $top = 'bluefusionmetrics-1.2.1/') use ($root, $lay): string
		{
		$tree = $root . '/tree';
		UpdateFiles::clear($tree);
		$lay($tree, $files);
		$files[ShippedFiles::PATH] = $list ?? ShippedFiles::make($tree, '1.2.1');
		$path = $root . '/made.zip';
		$fh   = fopen($path, 'wb');
		$z    = new ZipWriter($fh);
		$z->addString('bluefusionmetrics-1.2.1/', '');

		foreach ($files as $rel => $text)
			{
			$z->addString($top . $rel, $text);
			}

		$z->finish();
		fclose($fh);

		return (string) file_get_contents($path);
		};
	$web = new class implements WebReader
		{
		public string $gives = '';
		public ?string $fails = null;
		public int $asked = 0;

		public function read(string $address, int $maxBytes, int $seconds): string
			{
			return '';
			}

		public function save(string $address, string $path, int $maxBytes, int $seconds): void
			{
			$this->asked++;

			if ($this->fails !== null)
				{
				throw new UpdateRefused($this->fails);
				}

			file_put_contents($path, $this->gives);
			}
		};
	$notice = static fn (string $bytes): UpdateFile => UpdateFile::read($sign(['zip' => ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)] + $good['zip']] + $good, $one), $keys);

	// A fresh 1.2.0 with what an Owner has: settings, uploads, a theme of their own, a file changed by hand, the installer removed.
	$mine = ['config/config.php' => '<?php return [];', 'storage/files/1/a.bin' => 'an upload', 'themes/mine/theme.json' => '{}', 'modules/m/module.json' => '{}', 'core/gone/note.txt' => 'mine'];
	$site = static function () use ($root, $lay, $old, $mine, $fill): string
		{
		static $n = 0;
		$dir = $root . '/site' . ++$n;
		$lay($dir, $old);
		file_put_contents($dir . '/' . ShippedFiles::PATH, ShippedFiles::make($dir, '1.2.0'));
		$lay($dir, $mine);
		file_put_contents($dir . '/core/Auth/x.php', "<?php // changed by hand\n");
		unlink($dir . '/public/install.php');
		$fill();

		return $dir;
		};
	$tree = static function (string $dir): array
		{
		$out = [];

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
			{
			$rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));

			if ($f->isFile() && !str_starts_with($rel, 'storage/updates/') && !str_starts_with($rel, 'updating/'))
				{
				$out[$rel] = (string) file_get_contents($f->getPathname());
				}
			}

		ksort($out);

		return $out;
		};
	$migrate = static function (string $dir) use ($open): void
		{
		$p = $open();
		$p->exec("UPDATE settings SET v = 'new'");
		$p->exec('CREATE TABLE newer_things (id INT PRIMARY KEY) ENGINE=InnoDB');
		$p->exec('CREATE TABLE not_ours (id INT PRIMARY KEY) ENGINE=InnoDB');
		};
	$fine = static function (string $dir): void
		{
		if (!str_contains((string) file_get_contents($dir . '/core/version.php'), '1.2.1'))
			{
			throw new \LogicException('the trial ran on the old version');
			}
		};
	$run = static fn (string $dir, ?\Closure $m = null, ?\Closure $t = null): UpdateRun => new UpdateRun($dir, $web, $open, $m ?? $migrate, $t ?? $fine, static function (): void
		{
		});
	/** Steps until done, each in an object of its own; returns the last journal and how many. */
	$go = static function (string $dir, int $seconds = 15, ?\Closure $m = null, ?\Closure $t = null) use ($run): array
		{
		for ($n = 1; $n < 500; $n++)
			{
			$j = $run($dir, $m, $t)->step($seconds);

			if ($j !== null && $j['phase'] === 'done')
				{
				return [$j, $n];
				}
			}

		return [$j, $n];
		};
	$last = static fn (string $dir): array => (array) json_decode((string) file_get_contents($dir . '/storage/updates/last.json'), true);

	try
		{
		$bytes      = $zip($next);
		$web->gives = $bytes;
		$new        = $notice($bytes);

		// --- may it start
		$dir = $site();
		$s   = new UpdateStarter($dir);
		$check('a copy as released: it can', $s->whyNot() === [], implode(' ', $s->whyNot()));
		$check('it says which file was changed by hand', $s->changedByHand() === ['core/Auth/x.php']);
		$check('trying leaves nothing behind', array_filter(array_keys($tree($dir)), static fn (string $f): bool => str_contains($f, 'bfm-part')) === []);
		$check('no room', str_contains(implode(' ', $s->whyNot(1 << 50)), 'not enough room'));
		mkdir($dir . '/.git');
		$check('a copy from Git: Git updates it', count($s->whyNot()) === 1 && str_contains($s->whyNot()[0], 'Git'));
		rmdir($dir . '/.git');
		rename($dir . '/core/files.json', $dir . '/away');
		$check('a copy without its list: by hand', str_contains(implode(' ', $s->whyNot()), 'by hand'));
		rename($dir . '/away', $dir . '/core/files.json');

		if (PHP_OS_FAMILY !== 'Windows' && function_exists('posix_geteuid') && posix_geteuid() !== 0)
			{
			chmod($dir . '/core/Auth', 0555);
			$check('a part it may not write in is named', str_contains(implode(' ', $s->whyNot()), 'core/Auth'));
			chmod($dir . '/core/Auth', 0755);
			}

		// --- done
		$before = $tree($dir);
		$token  = $s->start($new, '1.2.0');
		$check('started: the site is closed, the copy is whole, nothing else changed', is_file($dir . '/updating/run.php') && $tree($dir) === $before
			&& array_map(static fn (string $c): bool => is_file($dir . "/updating/engine/{$c}.php"), UpdateStarter::ENGINE) === array_fill(0, count(UpdateStarter::ENGINE), true));
		$check('only a hash of the token is kept', !str_contains((string) file_get_contents($dir . '/updating/journal.json'), $token) && UpdateRun::journal($dir)['token'] === hash('sha256', $token));
		$said = '';

		try
			{
			$s->start($new, '1.2.0');
			}
		catch (UpdateRefused $e)
			{
			$said = $e->getMessage();
			}

		$check('not twice at once', str_contains($said, 'running already'));
		[$j, $n] = $go($dir);
		$now     = $tree($dir);
		$want    = $next + $mine;
		unset($want['public/install.php']);        // the Owner had removed it
		$want[ShippedFiles::PATH] = $now[ShippedFiles::PATH] ?? '';
		ksort($want);
		$odd = array_keys(array_filter($want + $now, static fn ($v, $k): bool => ($want[$k] ?? null) !== ($now[$k] ?? null), ARRAY_FILTER_USE_BOTH));
		$check('done: every file the new version\'s; the Owner\'s own kept; the removed installer still away', $j['phase'] === 'done' && $odd === [], implode(', ', $odd));
		$check('its list of files is the new one', ShippedFiles::ofSite($dir)?->version === '1.2.1');
		$check('the new version\'s step on the database ran', $data()[1] === [[1, 'new'], [2, 'new']]);
		$check('in four requests: the new version\'s two steps each had their own', $n === 4, (string) $n);
		$check('the site is open and the copy gone', !is_dir($dir . '/updating'));
		$l = $last($dir);
		$check('what happened is kept for the Updates page', $l['ok'] === true && $l['from'] === '1.2.0' && $l['to'] === '1.2.1' && $l['problem'] === null);
		$b = $dir . '/storage/updates/' . $l['backup'];
		$check('the backup holds the file changed by hand, and the database', file_get_contents($b . '/files/core/Auth/x.php') === "<?php // changed by hand\n" && is_file($b . '/db/backup.json'));

		// --- each step cut to one thing a request
		$dir = $site();
		(new UpdateStarter($dir))->start($new, '1.2.0');
		[$j, $n] = $go($dir, 0);
		$slow    = $tree($dir);
		$check('one thing a request: the same in the end', $j['phase'] === 'done' && $slow === $now && $n > 40, "{$n} requests");

		// --- the page of whoever began it always has something that moves (Danny 12-22: "It looks like it's stuck")
		$dir   = $site();
		(new UpdateStarter($dir))->start($new, '1.2.0');
		$parts = [];
		$bad   = [];

		for ($n = 0; $n < 400 && ($j = $run($dir)->step(0)) !== null && $j['phase'] !== 'done'; $n++)
			{
			foreach (UpdateScreen::steps($j) as [$label, $how, $part])
				{
				if ($part === null)
					{
					continue;
					}

				if ($how !== 'now' || $part < 0 || $part > 99 || $part < max($parts[$j['phase']] ?? [0]))
					{
					$bad[] = "{$label} {$how} {$part}";
					}

				$parts[$j['phase']][] = $part;
				}
			}

		$check('a step that can be counted says how far it is, never back and never 100: unpacking, the backup, the files', $bad === []
			&& array_diff(['unpack', 'keep', 'swap'], array_keys($parts)) === [] && count(array_unique($parts['unpack'])) > 3, json_encode([$bad, $parts]));

		// --- a failure before anything changed
		foreach ([
			'the zip cannot be had'                 => [null, 'No way out.', 'No way out.'],
			'another zip than the signed one'       => [$bytes . 'x', null, 'not the new version as its maker signed it'],
			] as $what => [$gives, $fails, $part])
			{
			$dir    = $site();
			$before = $tree($dir);
			(new UpdateStarter($dir))->start($new, '1.2.0');
			$web->gives = $gives ?? $bytes;
			$web->fails = $fails;
			[$j]        = $go($dir);
			$web->fails = null;
			$web->gives = $bytes;
			$check("{$what}: the site opens as it was", $j['phase'] === 'done' && $tree($dir) === $before && str_contains((string) $last($dir)['problem'], $part) && $last($dir)['ok'] === false && $last($dir)['backup'] === null
				&& glob($dir . '/storage/updates/*', GLOB_ONLYDIR) === [], (string) $last($dir)['problem']);
			}

		foreach ([
			'a file that is not in its list'        => [static fn (): string => $zip($next + ['core/extra.php' => '<?php'], ShippedFiles::make((static function () use ($root, $lay, $next): string
				{
				UpdateFiles::clear($root . '/t2');
				$lay($root . '/t2', $next);

				return $root . '/t2';
				})(), '1.2.1')), 'not in its list'],
			'a list for another version'            => [static fn (): string => $zip($next, str_replace('"1.2.1"', '"1.2.9"', ShippedFiles::make($root . '/t2', '1.2.1'))), 'is for 1.2.9'],
			'a file missing from it'                => [static fn (): string => $zip(array_diff_key($next, ['README.md' => 1]), ShippedFiles::make($root . '/t2', '1.2.1')), 'every file in its list'],
			'a file not as listed'                  => [static fn (): string => $zip(['README.md' => 'three'] + $next, ShippedFiles::make($root . '/t2', '1.2.1')), 'not the one in its list'],
			'something outside its place'           => [static fn (): string => $zip($next, null, 'elsewhere/'), 'list of files'],
			'PHP this server cannot read'           => [static fn (): string => $zip(['core/Auth/x.php' => "<?php\nfunction ( {"] + $next), 'cannot read a file of the new version: x.php, line 2'],
			'no front door'                         => [static fn (): string => $zip(array_diff_key($next, ['public/index.php' => 1])), 'has no public/index.php'],
			] as $what => [$make, $part])
			{
			$dir    = $site();
			$before = $tree($dir);
			$bad    = $make();
			$web->gives = $bad;
			(new UpdateStarter($dir))->start($notice($bad), '1.2.0');
			[$j]        = $go($dir);
			$web->gives = $bytes;
			$check("signed, but with {$what}: refused, the site opens as it was", $j['phase'] === 'done' && $tree($dir) === $before && str_contains((string) $last($dir)['problem'], $part), (string) $last($dir)['problem']);
			}

		// --- a failure after: everything goes back
		$boom = static function (string $dir): void
			{
			throw new \RuntimeException("It broke in {$dir}/core/x.php");
			};
		$half = static function (string $dir) use ($migrate): void
			{
			$migrate($dir);
			throw new \RuntimeException('It broke half way.');
			};

		foreach (['the database step half way' => [$half, null, 'half way'], 'the trial' => [null, $boom, 'It broke in /core/x.php']] as $what => [$m, $t, $part])
			{
			foreach ([15, 0] as $seconds)
				{
				$dir    = $site();
				$before = $tree($dir);
				$was    = $data();
				(new UpdateStarter($dir))->start($new, '1.2.0');
				[$j, $n] = $go($dir, $seconds, $m, $t);
				$is      = $data();
				$kept    = in_array('not_ours', $is[0], true);
				$is[0]   = array_values(array_diff($is[0], ['not_ours']));
				$after   = $tree($dir);
				$odd     = array_keys(array_filter($before + $after, static fn ($v, $k): bool => ($before[$k] ?? null) !== ($after[$k] ?? null), ARRAY_FILTER_USE_BOTH));
				$check("{$what} fails" . ($seconds === 0 ? ', one thing a request' : '') . ': every file and the database as they were', $j['phase'] === 'done' && $odd === [] && $is === $was && $kept && !is_dir($dir . '/core/fresh'),
					implode(', ', $odd) . ' ' . json_encode($is));
				$check('… with the reason, and the backup kept', str_contains((string) $last($dir)['problem'], $part) && !str_contains((string) $last($dir)['problem'], $root) && is_dir($dir . '/storage/updates/' . $last($dir)['backup']), (string) $last($dir)['problem']);
				}
			}

		// --- a step that dies without a word: the journal stands at the try
		$dir    = $site();
		$before = $tree($dir);
		(new UpdateStarter($dir))->start($new, '1.2.0');
		$die = static function (string $phase) use ($dir): void
			{
			$p = $dir . '/updating/journal.json';
			$x = json_decode((string) file_get_contents($p), true);
			$x['tries'] = $phase === 'migrate' || $phase === 'trial' ? 1 : 5;
			file_put_contents($p, json_encode($x));
			};

		for ($n = 0; ($j = $run($dir)->step(0)) !== null && $j['phase'] !== 'trial' && $n < 300; $n++)
			{
			}

		$die('trial');
		[$j] = $go($dir);
		$check('the new version dies in its trial without a word: back as it was', $j['phase'] === 'done' && $tree($dir) === $before && $data()[1] === [[1, 'old'], [2, 'old']] && str_contains((string) $last($dir)['problem'], 'while it was being tried'), (string) $last($dir)['problem']);

		// --- the way back meets a fault, and gets over it
		$dir    = $site();
		$before = $tree($dir);
		(new UpdateStarter($dir))->start($new, '1.2.0');

		for ($n = 0; ($j = $run($dir, null, $boom)->step(0)) !== null && $j['phase'] !== 'backfiles' && $n < 300; $n++)
			{
			}

		$b = glob($dir . '/storage/updates/*/files/README.md')[0];
		rename($b, $b . '.away');

		// A go may move on a few files and clear the message, so any of the twelve may hold it.
		for ($n = 0, $said = ''; $n < 12; $n++)
			{
			$j    = $run($dir)->step(15);
			$said = (string) ($j['trouble'] ?? '') ?: $said;
			}

		$check('a file of the backup away for a while: it stays closed, says so, and does not give up', $j['phase'] === 'backfiles' && $said !== '' && is_file($dir . '/updating/run.php'), json_encode($j));
		rename($b . '.away', $b);
		[$j] = $go($dir);
		$check('and once it is there again, goes back to the end', $j['phase'] === 'done' && $tree($dir) === $before);

		// --- through the real front door, in a process of its own, as a web server would
		$dir = $site();
		copy($basePath . '/public/index.php', $dir . '/public/index.php');
		copy($basePath . '/core/bootstrap.php', $dir . '/core/bootstrap.php');
		file_put_contents($dir . '/config/config.php', '<?php return ' . var_export(['db' => ['database' => $name] + $cfg], true) . ';');
		$token = (new UpdateStarter($dir))->start($new, '1.2.0');
		$door  = static function (array $get, array $cookie) use ($dir): string
			{
			$p = proc_open([PHP_BINARY, '-r', '$_GET = ' . var_export($get, true) . '; $_COOKIE = ' . var_export($cookie, true) . '; $_SERVER["REQUEST_URI"] = "/x"; require ' . var_export($dir . '/public/index.php', true) . ';'],
				[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
			fclose($pipes[0]);
			$out = (string) stream_get_contents($pipes[1]);
			proc_close($p);

			return $out;
			};
		$out = $door([], []);
		$check('the front door, to a visitor: being updated, and nothing about how far', str_contains($out, '<h1>This site is being updated</h1>') && !str_contains($out, '1.2.1'), substr($out, 0, 300));
		$out = $door(['updating' => 'step'], []);
		$check('a visitor cannot push it on while it moves', $out === '{"open":false}' && UpdateRun::journal($dir)['phase'] === 'wait', substr($out, 0, 300));
		$out = $door([], [UpdateScreen::COOKIE => 'x' . substr($token, 1)]);
		$check('a wrong token is a visitor', str_contains($out, 'This site is being updated'));
		$out = $door([], [UpdateScreen::COOKIE => $token]);
		$check('to whoever began it: the steps', str_contains($out, 'Updating to BlueFusionMetrics 1.2.1') && substr_count($out, '<li ') === count(UpdateRun::STEPS), substr($out, 0, 300));
		$check('and a clock that runs, which a visitor\'s page has not', str_contains($out, 'id="clock" data-so-far="') && !str_contains($door([], []), 'id="clock"'));
		file_put_contents($dir . '/updating/update.zip', substr($bytes, 0, -1));        // no web in this process: it is refused, and the site opens
		$x = json_decode((string) file_get_contents($dir . '/updating/journal.json'), true);
		$x['zip']['address'] = 'https://example.net/x.zip';
		file_put_contents($dir . '/updating/journal.json', json_encode($x));
		$first = $out = json_decode($door(['updating' => 'step'], [UpdateScreen::COOKIE => $token]), true);
		$check('its requests are short, so the page moves: the first ends when the site is closed to everyone else', ($first['open'] ?? null) === false && ($first['steps'][1][1] ?? '') === 'now', json_encode($first));

		for ($n = 0; $n < 5 && ($out['open'] ?? null) === false; $n++)
			{
			$out = json_decode($door(['updating' => 'step'], [UpdateScreen::COOKIE => $token]), true);
			}

		$check('its step through the front door: JSON; nowhere to download from, so the site opens', ($out['open'] ?? null) === true && str_contains((string) ($out['problem'] ?? ''), 'somewhere it should not') && !is_dir($dir . '/updating'), json_encode($out));
		(new UpdateStarter($dir))->start($new, '1.2.0');
		$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($dir . '/core/bootstrap.php', true) . '; echo "ran";') . ' 2>&1');
		$check('a command (the server\'s cron) does not start meanwhile', str_contains($out, 'being updated') && !str_contains($out, 'ran'), $out);
		UpdateFiles::clear($dir . '/updating');

		// --- one the nightly job began (Part 6): nobody's page moves it on, so any request may, and the server's cron
		$dir = $site();
		copy($basePath . '/public/index.php', $dir . '/public/index.php');
		copy($basePath . '/core/bootstrap.php', $dir . '/core/bootstrap.php');
		$lay($dir, ['config/config.php' => '<?php return ' . var_export(['db' => ['database' => $name] + $cfg], true) . ';', 'bin/cron.php' => (string) file_get_contents($basePath . '/bin/cron.php')]);
		$door = static function (array $get, string $uri = '/x') use ($dir): string
			{
			$p = proc_open([PHP_BINARY, '-r', '$_GET = ' . var_export($get, true) . '; $_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . '; require ' . var_export($dir . '/public/index.php', true) . ';'],
				[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
			fclose($pipes[0]);
			$out = (string) stream_get_contents($pipes[1]);
			proc_close($p);

			return $out;
			};
		$cron = static function () use ($dir): string
			{
			return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/bin/cron.php') . ' 2>&1');
			};
		$phase = static fn (): ?string => UpdateRun::journal($dir)['phase'] ?? null;

		(new UpdateStarter($dir))->start($new, '1.2.0');
		$out = $cron();
		$check('the server\'s cron, one an Owner began a moment ago: leaves it to them', str_contains($out, 'whoever began it is moving it on') && $phase() === 'wait', $out);
		$out = $door([], '/cron/run');
		$check('nor does a page\'s call to BFM Cron move it: an empty answer (204), no page', $out === '' && $phase() === 'wait', $out);
		$x = json_decode((string) file_get_contents($dir . '/updating/journal.json'), true);
		$x['last'] -= 60;
		$x['zip']['address'] = 'https://example.net/x.zip';        // refused at once: no web here
		file_put_contents($dir . '/updating/journal.json', json_encode($x));
		$out = $cron();
		clearstatcache();
		$check('a minute without movement (a closed browser): the server\'s cron goes on with it, here to the end', str_contains($out, 'being updated to 1.2.1: done, the site is open') && !is_dir($dir . '/updating')
			&& str_contains((string) $last($dir)['problem'], 'somewhere it should not') && $last($dir)['auto'] === false, $out);

		// This time the new version's front door is a real one too, so a request still reaches the updater after the swap.
		$real   = $zip(['public/index.php' => (string) file_get_contents($basePath . '/public/index.php')] + $next);
		$before = $tree($dir);
		(new UpdateStarter($dir))->start($notice($real), '1.2.0', true);
		file_put_contents($dir . '/updating/update.zip', $real);        // no web in these processes
		$out = $door(['updating' => 'step']);
		$o   = json_decode($out, true);
		$check('begun by the nightly job: a visitor\'s waiting page moves it on at once, and is told to ask again soon', ($o['open'] ?? null) === false && ($o['more'] ?? null) === true && $phase() !== 'wait' && !isset($o['steps']), $out);
		$at  = $phase();
		$out = $door([], '/bfm/cron/run');
		$check('a page left open moves it on through its call to BFM Cron, and gets the empty answer as always', $out === '' && $phase() !== $at, $out . ' ' . $at . ' ' . $phase());

		for ($n = 0; $n < 40 && is_file($dir . '/updating/run.php'); $n++)
			{
			$said = $cron();
			clearstatcache();
			}

		// The new version's two steps run the real migrator and front door, which this made-up site has not got: it goes back, as it must.
		$check('the server\'s cron takes it to the end, a step a minute, each in a process of its own', !is_dir($dir . '/updating') && $n >= 1 && str_contains($said, 'done, the site is open'), "{$n}: {$said}");
		$check('… and what is kept says the nightly job began it, for the mail to the Owners', $last($dir)['auto'] === true && $last($dir)['to'] === '1.2.1' && $tree($dir) === $before, json_encode($last($dir)));

		// --- bin/update.php, going on with an update begun elsewhere: its own two steps are real there, and this made-up site has no migrator
		$dir = $site();
		$lay($dir, ['config/config.php' => '<?php return ' . var_export(['db' => ['database' => $name] + $cfg], true) . ';', 'bin/update.php' => (string) file_get_contents($basePath . '/bin/update.php')]);
		copy($basePath . '/core/bootstrap.php', $dir . '/core/bootstrap.php');
		$cli = static function (string $args) use ($dir): array
			{
			exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/bin/update.php') . " {$args} 2>&1", $out, $code);

			return [$code, implode("\n", $out)];
			};
		[$code, $out] = $cli('--continue');
		$check('bin/update.php --continue with nothing under way: says so', $code === 0 && str_contains($out, 'No update is under way'), $out);
		[$code] = $cli('--what');
		$check('an unknown option: usage', $code === 2);
		$before = $tree($dir);
		(new UpdateStarter($dir))->start($new, '1.2.0');
		file_put_contents($dir . '/updating/update.zip', $bytes);
		[$code, $out] = $cli('');
		$check('an update under way: it says how to go on', $code === 1 && str_contains($out, '--continue') && is_file($dir . '/updating/run.php'), $out);
		[$code, $out] = $cli('--continue');
		$check('--continue goes to the end: here the new version cannot be set up, so everything is put back, and it says so', $code === 1 && str_contains($out, '1.2.1 was not installed') && $tree($dir) === $before && $data()[1] === [[1, 'old'], [2, 'old']], $out);

		// --- putting a kept backup back (Part 5)
		$dir    = $site();
		$lay($dir, ['config/config.php' => '<?php return ' . var_export(['db' => ['database' => $name] + $cfg], true) . ';']);
		$s      = new UpdateStarter($dir);
		$before = $tree($dir);
		$was    = $data();
		$check('nothing to go back to at first', $s->wayBack('1.2.0') === null);
		$s->start($new, '1.2.0');
		$go($dir);
		$b = $s->wayBack('1.2.1');
		$check('after an update: the backup it made', $b !== null && $b['from'] === '1.2.0' && abs($b['when'] - time()) < 100 && $s->wayBack('1.2.0') === null, json_encode($b));
		$db->exec("INSERT INTO settings VALUES (3, 'since')");
		$db->exec('DROP TABLE not_ours');
		file_put_contents($dir . '/storage/files/1/b.bin', 'uploaded since');

		foreach (['a damaged file' => ['files/README.md', 'missing a file, or holds a damaged one: README.md'], 'a damaged part of the database' => ['db/0001-rows.sql.gz', 'missing or damaged']] as $what => [$f, $part])
			{
			$p    = $dir . '/storage/updates/' . $b['name'] . '/' . $f;
			$keep = (string) file_get_contents($p);
			file_put_contents($p, $keep . 'x');
			$mid  = $tree($dir);
			$s->back('1.2.1');
			[$j]  = $go($dir);
			$check("{$what} in it: refused, the site opens as it was", $j['phase'] === 'done' && $tree($dir) === $mid && count($data()[1]) === 3 && str_contains((string) $last($dir)['problem'], $part) && $last($dir)['undo'] === true && !$last($dir)['ok'], (string) $last($dir)['problem']);
			file_put_contents($p, $keep);
			}

		$token = $s->back('1.2.1');
		$words = implode(' ', array_column(UpdateScreen::steps(UpdateRun::journal($dir)), 1));
		$check('its steps: five, the first now', $words === 'now later later later later', $words);
		// By the copy the site itself would run, in a program of its own: the running version's list of tables counts.
		file_put_contents($dir . '.php', "<?php\n\$r = require \$argv[1];\n\$j = \$r->step(0);\necho \$j['phase'] ?? 'none';\n");

		for ($n = 0, $out = []; $n < 60 && end($out) !== 'done'; $n++)
			{
			$out = [];
			exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '.php') . ' ' . escapeshellarg($dir . '/updating/run.php') . ' 2>&1', $out);
			}

		@unlink($dir . '.php');
		$j     = ['phase' => end($out)];
		$after = $tree($dir);
		unset($after['storage/files/1/b.bin']);
		$odd   = array_keys(array_filter($before + $after, static fn ($v, $k): bool => ($before[$k] ?? null) !== ($after[$k] ?? null), ARRAY_FILTER_USE_BOTH));
		$check('gone back, one thing a request: every file and the database as before the update', $j['phase'] === 'done' && $n > 4 && $odd === [] && $data() === [array_values(array_diff($was[0], ['not_ours'])), $was[1]] && $last($dir)['ok'] && $last($dir)['undo'] && $last($dir)['to'] === '1.2.0', implode(', ', $odd) . json_encode($data()));
		$made = glob($dir . '/storage/updates/*-1.2.1-to-1.2.0-*/db/backup.json');
		$check('going back ends every login (Part 8c Q2)', (int) $db->query('SELECT COUNT(*) FROM sessions')->fetchColumn() === 0);
		$check('what the database held just before is kept too', count($made) === 1 && str_contains(implode('', array_map(static fn (string $f): string => (string) gzdecode((string) file_get_contents($f)), glob(dirname($made[0]) . '/*-rows.sql.gz') ?: [])), "'since'"));
		$check('and there is nothing to go back to again', $s->wayBack('1.2.0') === null);

		// --- two at once
		$dir = $site();
		(new UpdateStarter($dir))->start($new, '1.2.0');
		$h = fopen($dir . '/updating/lock', 'c');
		flock($h, LOCK_EX);
		$check('a second request while one is at it does nothing', $run($dir)->step(15) === null && UpdateRun::journal($dir)['phase'] === 'wait');
		fclose($h);

		// --- three updates: two backups stay
		$go($dir);

		foreach (['1.2.2', '1.2.3'] as $k => $v)
			{
			$list = ShippedFiles::make($root . '/t2', '1.2.1');
			$p    = $dir . '/storage/updates/2020010' . ($k + 1) . '-000000-1.0.0-to-1.0.1-00000000000' . $k;
			mkdir($p . '/db', 0700, true);
			file_put_contents($p . '/db/backup.json', '{}');
			}

		mkdir($dir . '/storage/updates/something-else');
		file_put_contents($dir . '/core/files.json', str_replace('"1.2.1"', '"1.2.0"', (string) file_get_contents($dir . '/core/files.json')));
		(new UpdateStarter($dir))->start($new, '1.2.0');
		$go($dir);
		$left = array_map('basename', glob($dir . '/storage/updates/*', GLOB_ONLYDIR));
		$check('the last two backups stay, older ones go, and nothing else is touched', count($left) === 3 && in_array('something-else', $left, true) && !preg_grep('/\A2020/', $left), implode(', ', $left));

		// --- Part 8c: what the reviewers found
		$journal = static fn (string $dir): array => (array) UpdateRun::journal($dir);
		$until   = static function (string $dir, string $phase) use ($run, $journal): void
			{
			for ($i = 0; $i < 300 && ($journal($dir)['phase'] ?? '') !== $phase; $i++)
				{
				$run($dir)->step(0);
				}
			};

		// The plan beside the backup, changed while the update runs: not followed; the site stays closed until it is as it was.
		$dir    = $site();
		$before = $tree($dir);
		(new UpdateStarter($dir))->start($new, '1.2.0');
		$until($dir, 'swap');
		$plan = $dir . '/storage/updates/' . $journal($dir)['backup'] . '/plan.json';
		$keep = (string) file_get_contents($plan);
		file_put_contents($plan, str_replace('"replaced": {', '"replaced": {"../outside.php": "' . str_repeat('a', 64) . '",', $keep));

		for ($i = 0; $i < 3; $i++)
			{
			$run($dir)->step(15);
			}

		$j = $journal($dir);
		$check('the plan changed while it runs: not followed, the site kept closed, and said why', $j['phase'] === 'backfiles' && str_contains((string) $j['trouble'], 'plan was changed')
			&& !is_file($root . '/outside.php') && is_file($dir . '/updating/run.php'), json_encode([$j['phase'], $j['trouble']]));
		// Changed with the journal's record of it too (whoever could do that could do anything): a place it may not change is still refused.
		$bent = str_replace('"replaced": {', '"replaced": {"../outside.php": "' . str_repeat('a', 64) . '",', $keep);
		file_put_contents($plan, $bent);
		$jj = $journal($dir);
		$jj['plan'] = hash('sha256', $bent);
		file_put_contents($dir . '/updating/journal.json', json_encode($jj));
		$run($dir)->step(15);
		$check('… and a plan naming a place outside the site is refused for that alone', str_contains((string) $journal($dir)['trouble'], 'may not change') && !is_file($root . '/outside.php'), (string) $journal($dir)['trouble']);
		file_put_contents($plan, $keep);
		$jj['plan'] = hash('sha256', $keep);
		file_put_contents($dir . '/updating/journal.json', json_encode($jj));
		[$j] = $go($dir);
		$check('put as it was: it goes back to the end, the site as before', $j['phase'] === 'done' && $tree($dir) === $before);

		// A file the site never shipped, where the new version puts one (a theme the Owner added): stops before anything changes.
		$dir        = $site();
		$before     = $tree($dir);
		$theirs     = $zip($next + ['themes/mine/theme.json' => '{"shipped": true}']);
		$web->gives = $theirs;
		(new UpdateStarter($dir))->start($notice($theirs), '1.2.0');
		[$j]        = $go($dir);
		$web->gives = $bytes;
		$check('a file of the Owner\'s where the new version puts one: not replaced; named; nothing changed', $j['phase'] === 'done' && $tree($dir) === $before
			&& str_contains((string) $last($dir)['problem'], 'themes/mine/theme.json') && $last($dir)['backup'] === null, (string) $last($dir)['problem']);

		// A file renamed by letter case only: there afterwards, on a host that ignores case too (finding 7).
		$dir   = $site();
		$cased = $next;
		$cased['core/Same.php'] = $cased['core/same.php'];
		unset($cased['core/same.php']);
		$cbytes     = $zip($cased);
		$web->gives = $cbytes;
		(new UpdateStarter($dir))->start($notice($cbytes), '1.2.0');
		[$j]        = $go($dir);
		$web->gives = $bytes;
		$check('a file renamed by letter case only is there afterwards, as the new version has it', $j['phase'] === 'done' && $last($dir)['ok']
			&& (string) @file_get_contents($dir . '/core/Same.php') === "<?php // the same\n", (string) $last($dir)['problem']);

		// Two starts at once (finding 11).
		$dir = $site();
		mkdir($dir . '/storage/updates', 0755, true);
		$h = fopen($dir . '/storage/updates/start.lock', 'c');
		flock($h, LOCK_EX);
		$said = '';

		try
			{
			(new UpdateStarter($dir))->start($new, '1.2.0');
			}
		catch (UpdateRefused $e)
			{
			$said = $e->getMessage();
			}

		fclose($h);
		$check('a start while another is being made: refused, and nothing made', str_contains($said, 'being started already') && !is_dir($dir . '/updating'), $said);
		(new UpdateStarter($dir))->start($new, '1.2.0');
		rename($dir . '/updating/engine', $dir . '/engine-away');
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/updating/run.php') . ' 2>&1', $out, $code);
		$check('a folder updating without its engine: closed, plainly (exit 75), not an error on every page', $code === 75 && str_contains(implode(' ', $out), 'Delete the folder updating'), $code . ' ' . implode(' ', $out));
		rename($dir . '/engine-away', $dir . '/updating/engine');
		[$j] = $go($dir);
		$check('and with it back, it goes on to the end', $j['phase'] === 'done' && $last($dir)['ok']);

		// A link planted where the backup is written is not written through (finding 1).
		if (PHP_OS_FAMILY !== 'Windows')
			{
			$dir = $site();
			file_put_contents($root . '/outside.txt', 'outside');
			(new UpdateStarter($dir))->start($new, '1.2.0');
			$b = $dir . '/storage/updates/' . $journal($dir)['backup'] . '/files/core';
			mkdir($b, 0755, true);
			symlink($root . '/outside.txt', $b . '/bootstrap.php.bfm-part');
			[$j] = $go($dir);
			$check('a link planted in the backup is not written through', $j['phase'] === 'done' && $last($dir)['ok'] && file_get_contents($root . '/outside.txt') === 'outside'
				&& !is_link($b . '/bootstrap.php') && file_get_contents($b . '/bootstrap.php') === "<?php // old\n", (string) $last($dir)['problem']);
			}

		// --- what a page shows
		$words = static fn (array $j): string => implode(' ', array_map(static fn (array $x): string => $x[1][0], UpdateScreen::steps($j)));
		$base  = ['phase' => 'keep', 'problem' => null, 'stopped' => null, 'swapped' => false, 'migrated' => false];
		$check('the steps: done, now, later', $words($base) === 'd d d d n l l l l', $words($base));
		$check('failed at the trial: the way back, with both parts', $words(['phase' => 'backdata', 'problem' => 'x', 'stopped' => 'trial', 'swapped' => true, 'migrated' => true] + $base) === 'd d d d d d d f d n l',
			$words(['phase' => 'backdata', 'problem' => 'x', 'stopped' => 'trial', 'swapped' => true, 'migrated' => true] + $base));
		$check('failed at the download: only the opening', $words(['phase' => 'finish', 'problem' => 'x', 'stopped' => 'download'] + $base) === 'd f n', $words(['phase' => 'finish', 'problem' => 'x', 'stopped' => 'download'] + $base));
		}
	catch (\Throwable $e)
		{
		$check('update-run ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		$db->exec('SET foreign_key_checks = 0');

		foreach ($db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $x)
			{
			$db->exec("DROP TABLE `{$x}`");
			}

		UpdateFiles::clear($root);
		}
	})();
