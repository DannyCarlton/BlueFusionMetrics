<?php
declare(strict_types=1);

/**
 * Copy to config.php and edit. config.php is gitignored.
 */
return [
	'db' => [
		'host'     => '127.0.0.1',
		'port'     => 3306,
		'database' => 'bluefusionmetrics',
		'username' => 'bfm',
		'password' => '',
	],

	// Single-tenant installs leave this as 'single' and always resolve account 1.
	// 'subdomain' resolves the account from the host name (OpenSchoolhouse.org).
	'tenancy' => [
		'mode' => 'single',
	],

	'app' => [
		'url'   => 'http://localhost',
		// The theme used until the Owner chooses one on Access > Look (that
		// choice wins; M3 Part 6a). A folder under themes/ holding a theme.json (M3 Part 1),
		// its files in public/themes/<name>/. Templates missing from it fall
		// back to themes/default, then core/templates (decision D8); its
		// stylesheets load after the default theme's. A faulty theme.json is
		// logged and the default theme's styles are used alone. A new site
		// starts with 'blue-fusion' (1.4.0); 'default' is the look before it.
		'theme' => 'blue-fusion',
		// 'themed': error pages use the theme's errors/error.tpl, falling back
		// to the built-in page if that template fails. 'plain': always the
		// built-in page (fewest moving parts, e.g. while repairing a theme).
		'error_pages' => 'themed',
		// Leave off on any server other people can reach. Even when on, details
		// are only shown to requests from the server itself (127.0.0.1 / ::1).
		'debug' => false,
		// REQUIRED. Names this installation's login cookies (bfm_session_<id>,
		// bfm_guest_<id>), so several installations on one host name never
		// share them. 8 to 32 lower-case letters and digits; the installer makes
		// a random one. Not a secret. Changing it logs everyone out once.
		'install_id' => 'change0me0please',
		// REQUIRED from C6. Signs the "Stop these emails" links in notification
		// mail. 64 lower-case hex digits; the installer makes a random one
		// (php -r "echo bin2hex(random_bytes(32));" makes one by hand). A
		// SECRET: never share it. Changing it breaks the stop links already sent.
		'secret_key' => '',
		// DEV ONLY. Extra origins whose form posts and passkeys are accepted,
		// e.g. 'http://localhost:8085'. Leave empty on any real site: every
		// origin listed here is trusted as if it were this site.
		'extra_origins' => [],
	],

	// Login lengths and lockouts are no longer set here: since C8 they are
	// the account's settings, on Access > Logins. An 'auth' block left in
	// config.php is not read (Access > General and the error log say so);
	// delete it.

	// Outgoing mail: password reset links, address confirmations, security
	// notices. The installer's mail step writes this block. Every line is
	// optional; the defaults are shown.
	'mail' => [
		// 'none'  mail not set up: the reset and confirmation pages say so
		// 'mail'  PHP's mail() only: no setup, but often lands in spam
		// 'smtp'  a real mailbox's server first; mail() if that fails
		// 'file'  save each message under storage/mail/ (testing; sends nothing)
		'transport' => 'none',
		'from'      => 'noreply@example.com',
		'from_name' => 'BlueFusionMetrics',
		'smtp' => [
			'host'        => '',       // host name or IP only: no 'ssl://', no port
			'port'        => 587,      // 587 for 'tls', 465 for 'ssl'
			// 'tls'  plain connection made encrypted with STARTTLS (port 587)
			// 'ssl'  encrypted from the start (port 465)
			// SMTP is encrypted only: 'none' is refused for any mail server
			// not on this machine (a local test catcher such as Mailpit).
			'encryption'  => 'tls',
			'username'    => '',
			'password'    => '',
			'timeout'     => 15,       // seconds to wait for each server reply, 1-120
			// The server's certificate is always checked. If checking fails on a
			// good server, this host lacks a certificate list: name one here,
			// e.g. cacert.pem from https://curl.se/docs/caextract.html
			'cafile'      => '',
			// LAST RESORT. false stops checking the certificate: anyone able to
			// sit between this site and the mail server can then read the mail
			// and collect the password above. Every mail error will say so.
			'verify_peer' => true,
		],
	],

	// How scheduled work (sending queued mail, notifications, daily summaries,
	// due reminders, hourly cleanup) runs.
	//   'bfm'    BFM Cron: open pages trigger it in the background. Nothing to
	//            set up; the default. On a quiet site work waits for the next
	//            visit: a 7 AM daily summary or due reminder can arrive at 9
	//            if nobody opens a page before then. For them on time, use
	//            'server' (C6 P-1 A).
	//   'server' the server's own cron runs, every minute:
	//              * * * * * php /path/to/BlueFusionMetrics.com/bin/cron.php
	//            Pages then trigger nothing.
	// Mail someone is waiting for (a reset link) is sent at once either way.
	'cron' => [
		'mode' => 'bfm',
	],

	// Uploaded files (C4). Every line is optional; the defaults are shown.
	'files' => [
		// Where uploaded files are kept. A relative path is inside this
		// package's folder. It must NOT be inside public/: the site refuses
		// to start if it is, checked by real path (links followed).
		'storage' => 'storage/files',
		// Virus checking with ClamAV's clamd. Empty: no checking. Otherwise
		// 'host:port' (e.g. '127.0.0.1:3310') or a socket path
		// (e.g. '/var/run/clamav/clamd.ctl').
		'clamav' => '',
	],

	// Modules (M1). Optional; the default is shown.
	//   true   modules switched on for an account draw as usual
	//   false  NO module draws anything, for any account: what they add to
	//          pages disappears and their pages answer "not found". Nothing
	//          is deleted. For a module fault that breaks every page; the
	//          Access > Modules page still opens, says so, and lets an Owner
	//          fix or switch off the module. Set it back to true afterwards.
	'modules' => [
		'load' => true,
	],
];
