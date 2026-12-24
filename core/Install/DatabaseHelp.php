<?php
declare(strict_types=1);

namespace Bfm\Core\Install;

use Bfm\Core\Db\ConnectionFailed;

/**
 * The installer's Database step for someone who has never made a database (1.3.0): which control panel this host has,
 * the steps for it, and what a failed connection means in plain words.
 *
 * It looks at folder names only, to open the right steps first. A wrong or missing guess costs nothing: the steps for
 * every panel are on the page.
 */
final class DatabaseHelp
	{
	public const PANELS = ['cpanel' => 'cPanel', 'plesk' => 'Plesk', 'directadmin' => 'DirectAdmin', 'hestia' => 'Hestia', 'phpmyadmin' => 'phpMyAdmin, on a computer or server of your own'];

	/**
	 * @param (\Closure(string):bool)|null $isDir tests only
	 * @return array{panel:?string, account:?string} account: the name the panel puts in front with a _, when it does
	 */
	public static function host(string $basePath, ?\Closure $isDir = null): array
		{
		$isDir ??= static fn (string $p): bool => @is_dir($p);
		$parts   = explode('/', rtrim(str_replace('\\', '/', $basePath), '/'));

		if (str_starts_with(implode('/', $parts) . '/', '/var/www/vhosts/'))
			{
			return ['panel' => 'plesk', 'account' => null];
			}

		// Hestia keeps PHP to the site's own folders, so its marks cannot be looked for: the path says it
		if (preg_match('~\A/home/([A-Za-z0-9_.-]{1,64})/web/[^/]+/(?:private|public_html)/~', implode('/', $parts) . '/', $m) === 1)
			{
			return ['panel' => 'hestia', 'account' => $m[1]];
			}

		// the account's own folder: the nearest one above this package that the panel has left its mark in
		for ($i = count($parts) - 1; $i > 1; $i--)
			{
			$home = implode('/', array_slice($parts, 0, $i));
			$is   = match (true)
				{
				$isDir($home . '/.cpanel')                                                  => 'cpanel',
				$isDir($home . '/domains') && $isDir('/usr/local/directadmin')              => 'directadmin',
				$isDir($home . '/web') && $isDir('/usr/local/hestia')                       => 'hestia',
				default                                                                     => null,
				};

			if ($is !== null)
				{
				$name = $parts[$i - 1];

				return ['panel' => $is, 'account' => preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $name) === 1 ? $name : null];
				}
			}

		// DirectAdmin's way of keeping sites, but other panels keep them so too: only the name is sure
		return ['panel' => null, 'account' => preg_match('~\A/home/([A-Za-z0-9_.-]{1,64})/domains/~', implode('/', $parts) . '/', $m) === 1 ? $m[1] : null];
		}

	/**
	 * Connects with what was typed; when that fails, with the account's name in front of the database and the user, which
	 * many panels put there without saying it loudly. The host is never changed: on a shared one, whatever listens at
	 * 127.0.0.1 may be another customer's, and it would be handed the password.
	 *
	 * @param array{host:string,port:int,database:string,username:string,password:string} $db
	 * @param \Closure(array{host:string,port:int,database:string,username:string,password:string}):mixed $connect
	 * @return array{host:string,port:int,database:string,username:string,password:string} what worked
	 * @throws ConnectionFailed the first refusal, which is about what was typed
	 */
	public static function connect(array $db, string $basePath, \Closure $connect, ?\Closure $isDir = null): array
		{
		try
			{
			$connect($db);

			return $db;
			}
		catch (ConnectionFailed $first)
			{
			$here = self::host($basePath, $isDir);
			$full = $db;

			foreach ($here['account'] === null ? [] : ['database', 'username'] as $k)
				{
				if (!str_starts_with(strtolower($full[$k]), strtolower($here['account'] . '_')))
					{
					$full[$k] = $here['account'] . '_' . $full[$k];
					}
				}

			// only a refusal of the names is worth a second try
			if ($full === $db || preg_match('/Access denied|Unknown database/', $first->getMessage()) !== 1)
				{
				throw $first;
				}

			try
				{
				$connect($full);

				return $full;
				}
			catch (ConnectionFailed)
				{
				throw $first;
				}
			}
		}

	/**
	 * What a refusal means and what to do, then the server's own words for whoever helps.
	 *
	 * @param array{host:string,port:int,database:string,username:string,password:string} $db
	 */
	public static function plain(string $message, array $db): string
		{
		$plain = match (true)
			{
			// 1044, before 1045: the login is good, the database is not this user's (or is not there: the server does not say which)
			str_contains($message, 'to database')
				=> "The user name and password are right, but this user cannot open a database called {$db['database']}. Either the database has another name (type it whole, exactly as your control panel shows it), or the user was not added to it with all privileges.",
			str_contains($message, 'Access denied')
				=> "The user name and the password do not belong together. Type the user name whole, exactly as your control panel shows it, and copy the password again. If you no longer have the password, give the user a new one in your control panel.",
			str_contains($message, 'Unknown database')
				=> "There is no database called {$db['database']}. Type its name whole, exactly as your control panel shows it.",
			str_contains($message, 'getaddrinfo')
				=> "There is no database server called {$db['host']}. Under More settings, set Host to localhost, or to the name your host gave you.",
			str_contains($message, 'No such file or directory') && strtolower($db['host']) === 'localhost'
				=> "The database is not at localhost on this host. Ask your host's help desk for the host name of its database server, and type it under More settings, at Host. (On a server of your own, 127.0.0.1 may be right.)",
			default
				=> "The database server at {$db['host']} did not answer. Under More settings, set Host to what your host's help desk or control panel says. Most hosts use localhost.",
			};

		$said = preg_match('/Driver said: ([^\n]+)/', $message, $m) === 1 ? $m[1] : trim(strtok($message, "\n") ?: '');

		return $plain . "\nFor a technical helper: " . $said;
		}

	/**
	 * How to make the database, a list for each control panel; this host's own first, the others folded away under one line.
	 *
	 * @param array{panel:?string, account:?string} $here
	 * @param bool $open false once a database has been typed in: the form is what matters then
	 */
	public static function steps(array $here, bool $open = true): string
		{
		$e     = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$known = $here['panel'];
		$name  = $here['account'];
		$as    = $name !== null ? '<strong>' . $e($name) . '_bfm</strong>' : 'something like <strong>yourname_bfm</strong>';
		$copy  = 'Copy the password into a note you keep safe';
		$back  = '<li>Come back to this page, and type the database name, the user name and the password below.</li>';

		$lists = [
			'cpanel' => '<li>Open cPanel in another browser tab. Under <strong>Databases</strong>, click <strong>Database Wizard</strong>. (Older cPanel calls it <strong>MySQL Database Wizard</strong>.)</li>'
				. "<li>Type a short name, such as bfm, and click <strong>Next Step</strong>. cPanel puts your account's name in front, so its whole name is {$as}.</li>"
				. "<li>Type a user name, such as bfm. It gets the same front part. Click <strong>Password Generator</strong>. {$copy}, tick <strong>I have copied this password in a safe place</strong>, and click <strong>Use Password</strong>. Then click <strong>Create User</strong>.</li>"
				. '<li>Tick <strong>ALL PRIVILEGES</strong>, and click <strong>Make Changes</strong> under the list. (Not <strong>Next Step</strong>, unless it is the only button there.)</li>'
				. '<li><a href="https://bluefusionmetrics.com/install/by-hand/#part3" target="_blank" rel="noopener">See these steps with pictures</a>, if you like.</li>',
			'plesk' => '<li>Open Plesk in another browser tab. Click <strong>Databases</strong>, then <strong>Add Database</strong>.</li>'
				. '<li>In <strong>Database name</strong>, type a short name, such as bfm. If Plesk has put something in front already, leave it: it is part of the name.</li>'
				. "<li>Tick <strong>Create a database user</strong> if it is not ticked. Type a user name, such as bfm, and a new password twice, or let Plesk make one. {$copy}.</li>"
				. '<li>Click <strong>OK</strong>.</li>',
			'directadmin' => '<li>Open DirectAdmin in another browser tab. Under <strong>Account Manager</strong>, click <strong>Databases</strong> (some hosts: <strong>MySQL Management</strong>), then <strong>Create New Database</strong> if you see that button.</li>'
				. "<li>Type a short name, such as bfm. DirectAdmin puts your account's name in front, so its whole name is {$as}.</li>"
				. "<li>If it asks for a user name and a password, use bfm again and a new password. If it does not ask, it makes both itself and shows them. {$copy}.</li>"
				. '<li>Click <strong>Create Database</strong>.</li>',
			'hestia' => '<li>Open Hestia in another browser tab. Click <strong>DB</strong>, then <strong>Add Database</strong>.</li>'
				. "<li>In <strong>Database</strong>, type a short name, such as bfm. Hestia puts your account's name in front, so its whole name is {$as}. Do the same for <strong>Username</strong>.</li>"
				. "<li>Make a password with the small button beside <strong>Password</strong>. {$copy}.</li>"
				. '<li>Click <strong>Save</strong>.</li>',
			'phpmyadmin' => '<li>Open phpMyAdmin in another browser tab, as its administrator (often root). Click <strong>User accounts</strong>, then <strong>Add user account</strong>.</li>'
				. "<li>In <strong>User name</strong>, type bfm. For <strong>Host name</strong>, choose <strong>Local</strong>. Click <strong>Generate</strong> to make a password. {$copy}.</li>"
				. '<li>Tick <strong>Create database with same name and grant all privileges</strong>. Tick nothing under <strong>Global privileges</strong>.</li>'
				. '<li>Click <strong>Go</strong>, at the bottom. The database and the user are both called bfm.</li>',
			];

		$one = static fn (string $panel, string $also = '', bool $open = false): string => '<details class="block"' . ($open ? ' open' : '') . '><summary>' . $e(self::PANELS[$panel]) . $also . '</summary><ol>' . $lists[$panel] . $back . '</ol></details>';
		$out = '<h2>First, make an empty database</h2><p>The site keeps everything it stores in a database. You make an empty one in your host\'s control panel, and the site fills it. Leave this page open while you do.</p>'
			. ($known === null ? '<p>Click the line that names your control panel:</p>' : $one($known, ' (your host has this one)', $open));
		$others = '';

		foreach (array_keys($lists) as $panel)
			{
			$others .= $panel === $known ? '' : $one($panel);
			}

		$others .= '<details class="block"><summary>None of these, or you cannot find it</summary><p>Send your host\'s help desk this:</p>'
			. '<p class="say">Please make an empty MariaDB database, and a user with all privileges on it. I need to know the name of the database, the name of the user, its password, and the host name of the database server.</p></details>';

		return $out . ($known === null ? $others : '<details class="block"><summary>My control panel looks different</summary>' . $others . '</details>');
		}
	}
