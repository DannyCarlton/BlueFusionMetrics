<?php
/**
 * BlueFusionMetrics: the one-file setup.
 *
 * Upload this one file into your website's folder and open it in a browser. It looks whether your host has what
 * BlueFusionMetrics needs, downloads the newest release, checks its maker's signature, puts it in place and opens the
 * installer. When it is done it deletes itself.
 *
 * It never writes over anything that is there, and it reads nothing of your website. The private part of the site goes
 * beside the web folder, where no browser can reach it; one link makes the public part appear in your website.
 *
 * Made by @@MADE@@ from BlueFusionMetrics' own source: https://github.com/DannyCarlton/BlueFusionMetrics (folder setup).
 * Copyright 2026 Danny Carlton. Apache License 2.0.
 *
 * This first half is written so that old PHP can run it too, to say that it is old. The second half, after
 * __halt_compiler(), is read by PHP 8.1 and newer only.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

if (PHP_SAPI === 'cli')
	{
	exit("Upload this file into your website's folder and open it in a browser.\n");
	}

define('BFM_SETUP_NEEDS_PHP', '@@PHPMIN@@');

$bfmNonce = bin2hex(function_exists('random_bytes') ? random_bytes(16) : openssl_random_pseudo_bytes(16));
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-" . $bfmNonce . "'; script-src 'nonce-" . $bfmNonce . "'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function bfm_e($text)
	{
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
	}

/** One page. $body is HTML; $script runs at its end. */
function bfm_page($title, $body, $script = '', $status = 200)
	{
	global $bfmNonce;
	http_response_code($status);
	echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>', bfm_e($title), ' - BlueFusionMetrics setup</title><style nonce="', $bfmNonce, '">
*{box-sizing:border-box}html{color-scheme:light}body{margin:0;background:#e9eef6;color:#161d27;font:18px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
header{background:#1558c4;color:#fff;padding:14px 20px;font-weight:700}header div,main{max-width:760px;margin:0 auto}main{background:#fff;border:1px solid #ccd6e4;border-radius:10px;padding:28px 34px 32px;margin-top:26px;margin-bottom:40px}
h1{font-size:30px;line-height:1.2;margin:0 0 14px;text-wrap:balance}h2{font-size:21px;line-height:1.3;margin:26px 0 8px}p{margin:0 0 14px}a{color:#0f479f}ul,ol{margin:0 0 16px;padding-left:26px}li{margin:5px 0}
.ok,.no,.warn{list-style:none;position:relative;padding-left:34px}.checks{padding:0}.checks li::before{position:absolute;left:2px;font-weight:700}.ok::before{content:"\2713";color:#1c7a34}.no::before{content:"\2715";color:#b3261e}.warn::before{content:"!";color:#9a5200;left:8px}
.box{border-radius:8px;padding:12px 16px;margin:0 0 16px}.bad{background:#fdeceb;border:1px solid #e5a39e}.mind{background:#fff6cf;border:1px solid #e3c85a}.good{background:#e4f5e7;border:1px solid #9fd3aa}.say{background:#eef4fd;border:1px solid #b4cdf0;white-space:pre-line;overflow-wrap:anywhere}
label{display:block;font-weight:600;margin:0 0 6px}input[type=text]{font:inherit;width:100%;max-width:340px;padding:9px 12px;border:1px solid #7d8b9c;border-radius:6px}.at{color:#4a5665;overflow-wrap:anywhere}.pick{font-weight:400;margin:0 0 10px}
button,.go{display:inline-block;font:600 18px system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;padding:11px 24px;border:2px solid #1558c4;border-radius:7px;background:#1558c4;color:#fff;cursor:pointer;text-decoration:none;margin:4px 8px 4px 0}button:hover,.go:hover{background:#0f479f}.quiet{background:#fff;color:#0f479f}.quiet:hover{background:#eef4fd}
:focus-visible{outline:3px solid #e8590c;outline-offset:2px}.bar{height:26px;border-radius:7px;background:#dbe4f0;overflow:hidden;margin:0 0 10px}.bar i{display:block;height:100%;background:#1558c4 linear-gradient(115deg,#ffffff40 25%,#0000 25% 50%,#ffffff40 50% 75%,#0000 75%) 0 0/44px 44px;animation:m 1.1s linear infinite}@keyframes m{to{background-position:44px 0}}
',
		// the bar in steps of five: the page allows no style written on an element
		implode('', array_map('bfm_width', range(0, 20))), '
@media(prefers-reduced-motion:reduce){.bar i{animation-duration:6s}}@media(max-width:640px){main{padding:22px 18px;border-radius:0;border-width:1px 0;margin-top:0}h1{font-size:26px}}
</style></head><body><header><div>BlueFusionMetrics setup</div></header><main><h1>', bfm_e($title), '</h1>', $body, '</main>',
		$script === '' ? '' : '<script nonce="' . $bfmNonce . '">' . $script . '</script>', '</body></html>';
	}

function bfm_width($n)
	{
	return '.w' . ($n * 5) . '{width:' . max(3, $n * 5) . '%}';
	}

/** @return array what this PHP lacks, each [what, the words for the host] */
function bfm_lacks()
	{
	$out = array();

	if (version_compare(PHP_VERSION, BFM_SETUP_NEEDS_PHP, '<'))
		{
		$out[] = array('PHP ' . BFM_SETUP_NEEDS_PHP . ' or newer. This address runs on PHP ' . PHP_VERSION . '.', 'switch this address to PHP 8.3 or newer');
		}

	foreach (array(@@EXTENSIONS@@) as $x)
		{
		if (!extension_loaded($x))
			{
			$out[] = array('the PHP extension ' . $x, 'switch on the PHP extension ' . $x);
			}
		}

	if (!function_exists('curl_init') && !(filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN) && in_array('ssl', stream_get_transports(), true)))
		{
		$out[] = array('a way for PHP to open other web addresses', 'let PHP open other web addresses (its curl extension)');
		}

	return $out;
	}

$bfmHost = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';

if (preg_match('/\A[A-Za-z0-9.-]{1,253}(:\d{1,5})?\z/', $bfmHost) !== 1)
	{
	bfm_page('This address cannot be used', '<p>Open this file by your website\'s own address.</p>', '', 400);
	exit;
	}

$bfmLacks = bfm_lacks();

if ($bfmLacks !== array())
	{
	$bfmList = $bfmAsk = '';

	foreach ($bfmLacks as $bfmOne)
		{
		$bfmList .= '<li class="no">' . bfm_e($bfmOne[0]) . '</li>';
		$bfmAsk  .= "\n- " . $bfmOne[1];
		}

	bfm_page('Your host has to change something first', '<p>BlueFusionMetrics cannot run here yet. It needs:</p><ul class="checks">' . $bfmList . '</ul><p>Your web host (the company that keeps your website) can put this right. Send its help desk this:</p><p class="box say">'
		. bfm_e('I am setting up a website called BlueFusionMetrics at ' . $bfmHost . ". Could you please do this for that address?" . $bfmAsk) . '</p><p>When they say it is done, load this page again. Nothing has been changed on your website.</p>');
	exit;
	}

// ---- everything it needs is here: the second half, read as it is written below

$bfmCode = substr((string) file_get_contents(__FILE__), __COMPILER_HALT_OFFSET__);
$bfmAt   = strpos($bfmCode, '<' . '?php');

if ($bfmAt === false)
	{
	bfm_page('This file did not arrive whole', '<p>Part of the setup file is missing. Delete it from your website, download it once more from bluefusionmetrics.com, and upload it again.</p>');
	exit;
	}

/** The second half, kept as a file of its own outside the web folder while the setup runs, never run from a string. */
function bfm_second_half($code, $folder)
	{
	$path = $folder . '/setup-code.php';

	if (!is_file($path) || hash_file('sha256', $path) !== hash('sha256', $code))
		{
		// in one go, so that a request beside this one never reads half of it
		$part = $path . '.' . getmypid();

		if (@file_put_contents($part, $code) !== strlen($code) || !@rename($part, $path))
			{
			@unlink($part);
			return null;
			}

		// should this folder be reachable by some address after all
		@file_put_contents($folder . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
		}

	return $path;
	}

$bfmWork = null;

foreach (bfm_places(__DIR__, isset($_SERVER['DOCUMENT_ROOT']) ? (string) $_SERVER['DOCUMENT_ROOT'] : '') as $bfmPlace)
	{
	$bfmTry = $bfmPlace . '/bfm-setup-work-' . substr(hash('sha256', __FILE__), 0, 12);

	if (is_dir($bfmTry) && !is_link($bfmTry) && is_writable($bfmTry))
		{
		$bfmWork = $bfmTry;
		break;
		}
	}

if ($bfmWork === null)
	{
	foreach (bfm_places(__DIR__, isset($_SERVER['DOCUMENT_ROOT']) ? (string) $_SERVER['DOCUMENT_ROOT'] : '') as $bfmPlace)
		{
		$bfmTry = $bfmPlace . '/bfm-setup-work-' . substr(hash('sha256', __FILE__), 0, 12);

		// is_dir: another request may have made it a moment ago
		if (@mkdir($bfmTry, 0700) || (is_dir($bfmTry) && !is_link($bfmTry) && is_writable($bfmTry)))
			{
			$bfmWork = $bfmTry;
			break;
			}
		}
	}

if ($bfmWork === null)
	{
	bfm_page('This has to be set up by hand here', '<p>Your host does not let a website keep files outside its web folder. BlueFusionMetrics holds passwords and private files, so this setup does not put them inside it.</p>'
		. '<p>It can still be set up on your host, by hand. The steps are at <a href="https://bluefusionmetrics.com/install/by-hand/">bluefusionmetrics.com/install/by-hand</a>.</p><p>Nothing has been changed on your website. You can delete this file from it.</p>');
	exit;
	}

$bfmPath = bfm_second_half(substr($bfmCode, $bfmAt), $bfmWork);

if ($bfmPath === null)
	{
	bfm_page('There is no room on your website', '<p>The setup could not write a small file. The space your host gives you may be full. Make some room, then load this page again.</p>');
	exit;
	}

require $bfmPath;
\Bfm\Setup\SetupPages::answer(__FILE__, $bfmWork, $bfmHost);
exit;

/**
 * Where the private part may go: folders beside the web folder, best first, never one a browser may reach. A website
 * can sit in a folder of another one's web folder (public_html/school.example.com), so the outermost folder that is by
 * its name a web folder counts, not only this address's own.
 *
 * Hestia lets PHP write only in public_html and in a folder called private beside it, made for exactly this: so each
 * place is also asked for its private folder, which is no web folder on any panel that makes one.
 */
function bfm_places($here, $root)
	{
	$here  = bfm_plain(realpath($here) ? realpath($here) : $here);
	$root  = $root !== '' && realpath($root) ? bfm_plain(realpath($root)) : $here;

	if ($here !== $root && strpos($here . '/', $root . '/') !== 0)
		{
		$root = $here;        // an address like example.com/~name: the server's own root says nothing about this folder
		}

	$parts = explode('/', $here);
	$out   = array();
	$web   = array('public_html', 'htdocs', 'httpdocs', 'wwwroot', 'www', 'html');
	$sure  = array('public_html', 'htdocs', 'httpdocs', 'wwwroot', 'html');

	foreach ($parts as $i => $p)
		{
		if ($i > 0 && in_array(strtolower($p), $web, true))
			{
			$out[] = implode('/', array_slice($parts, 0, $i));
			}
		}

	$out[] = dirname($root);
	$good  = array();

	$all = array();

	foreach (array_unique($out) as $o)
		{
		// it may itself be shown at another address, and is then no place for anything private
		if (bfm_is_website($o))
			{
			continue;
			}

		$all[] = $o;
		$all[] = $o . '/private';
		}

	foreach ($all as $o)
		{
		$inside = array_intersect(array_map('strtolower', explode('/', $o)), $sure) !== array();

		if (!$inside && strlen($o) > 3 && strpos($o . '/', $root . '/') !== 0 && @is_dir($o) && @is_writable($o))
			{
			$good[] = $o;
			}
		}

	return $good;
	}

/** Does this folder look like a website of its own, and not like the folder an account or a site keeps its web folder in? */
function bfm_is_website($folder)
	{
	foreach (array('public_html', 'httpdocs', 'htdocs', 'wwwroot') as $f)
		{
		if (@is_dir($folder . '/' . $f))
			{
			return false;
			}
		}

	// called example.com, with no web folder in it: it is one
	if (strpos(basename($folder), '.') > 0 && !@is_dir($folder . '/html') && !@is_dir($folder . '/www'))
		{
		return true;
		}

	foreach (array('index.php', 'index.html', 'index.htm', 'wp-config.php') as $f)
		{
		if (@file_exists($folder . '/' . $f))
			{
			return true;
			}
		}

	// some hosts keep an .htaccess in an account's home folder: these beside it say that it is one
	return @file_exists($folder . '/.htaccess') && !@file_exists($folder . '/.bashrc') && !@file_exists($folder . '/.profile') && !@is_dir($folder . '/.ssh');
	}

function bfm_plain($path)
	{
	return rtrim(str_replace('\\', '/', $path), '/');
	}

__halt_compiler();
