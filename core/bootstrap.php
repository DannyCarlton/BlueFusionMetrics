<?php
declare(strict_types=1);

/**
 * Not while the site is being updated (UPD Part 4): its files and its
 * database are changing under whatever would start here. The front door
 * (public/index.php) has its own check before this one; this one is for the
 * commands in bin/, the server's cron above all. 75: try again later.
 * bin/cron.php and bin/update.php look before this, and move the update on.
 */
if (!defined('BFM_UPDATING') && is_file(dirname(__DIR__) . '/updating/run.php'))
	{
	if (PHP_SAPI !== 'cli')
		{
		http_response_code(503);
		header('Retry-After: 60');
		}

	echo "This site is being updated. Try again in a few minutes.\n";
	exit(75);
	}

/**
 * The phar reader off before anything else (M1 Part 6b step 15c; see the
 * file).
 */
require_once __DIR__ . '/no-phar.php';

/**
 * Polyfills next: core code may call post-8.1 standard library functions, and
 * an autoloaded class could reach one before anything else has run.
 */
require_once __DIR__ . '/polyfill.php';

/**
 * PSR-4 autoloader.
 *
 * Deliberately hand-rolled. No Composer, ever (decided 2026-09-16). If a
 * third-party library is ever needed, it is copied into the tree by hand.
 *
 * Core only. modules/ is never a class folder: every module is CBS (M1 Q1a C)
 * and a module folder holding a .php file is Faulty and never read (M1 Part
 * 5). The `Bfm\Module\` mapping to modules/ was removed for that reason: left
 * in, a .php copied into modules/ by FTP loaded the moment anything named
 * its class.
 */
spl_autoload_register(static function (string $class): void
	{
	$prefix = 'Bfm\\Core\\';

	if (!str_starts_with($class, $prefix))
		{
		return;
		}

	$path = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

	if (is_file($path))
		{
		require $path;
		}
	});

/**
 * The bfm_ helpers (template helpers, bfm_label). Loaded here as well as by
 * the template Engine (M1 Part 14 step 24b): bfm_label() is called from PHP
 * that runs where no template does (feeds, notifications, BFM Cron), and
 * Part 14's regardless list drops the function_exists('bfm_label') guards.
 * Every function in it is behind its own function_exists().
 */
require_once __DIR__ . '/Template/helpers.php';

/**
 * Core's version, "0.14.0" (core/version.php; M1 P5-Q7 A). Three whole
 * numbers; anything else in that file stops the site with a plain message
 * rather than letting a module's "core" comparison read nonsense.
 */
function bfm_core_version(): string
	{
	static $version = null;

	if ($version !== null)
		{
		return $version;
		}

	$v = require __DIR__ . '/version.php';

	if (!is_string($v) || preg_match('/\A(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\z/', $v) !== 1)
		{
		throw new RuntimeException('core/version.php must return a version of three whole numbers, such as "0.14.0".');
		}

	return $version = $v;
	}

/**
 * Loads config/config.php and returns it.
 *
 * @return array<string,mixed>
 */
function bfm_config(): array
	{
	static $config = null;

	if ($config !== null)
		{
		return $config;
		}

	$path = dirname(__DIR__) . '/config/config.php';

	if (!is_file($path))
		{
		throw new RuntimeException(
			'config/config.php not found. Copy config/config.sample.php to '
			. 'config/config.php and fill in your database credentials.'
		);
		}

	$config = require $path;

	return $config;
	}
