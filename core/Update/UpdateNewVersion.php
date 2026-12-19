<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * The two steps that run the new version's own code (UPD Parts 4 and 5):
 * bringing the database up to date, and trying the site. Each runs in a
 * request of its own, in which no other class of core's has been loaded but
 * the updater's copy; whatever the new version does wrong ends that request,
 * and the next one sees the step unfinished and goes back (UpdateRun).
 */
final class UpdateNewVersion
	{
	/** What bin/migrate.php does. */
	public static function migrate(string $base): void
		{
		require_once $base . '/core/bootstrap.php';

		$db  = (array) (bfm_config()['db'] ?? []);
		$pdo = (new \Bfm\Core\Db\Connection(
			host:     (string) $db['host'],
			database: (string) $db['database'],
			username: (string) $db['username'],
			password: (string) $db['password'],
			port:     (int) ($db['port'] ?? 3306),
			))->pdo();
		(new \Bfm\Core\Db\Migrator($pdo, new \Bfm\Core\Db\Platform($pdo)))->run('core', $base . '/core/migrations');
		}

	/**
	 * Asks the site's own front door for the login page, as a visitor would,
	 * and throws unless the login form comes back. Not over the web: many
	 * hosts do not let a site open its own address.
	 */
	public static function trial(string $base): void
		{
		$config = require $base . '/config/config.php';
		$url    = (array) parse_url((string) ($config['app']['url'] ?? ''));
		$folder = rtrim((string) ($url['path'] ?? ''), '/');

		$_GET     = $_POST = $_COOKIE = $_FILES = $_REQUEST = [];
		$_SERVER  = [
			'REQUEST_METHOD'  => 'GET',
			'REQUEST_URI'     => $folder . '/login',
			'QUERY_STRING'    => '',
			'SCRIPT_NAME'     => $folder . '/index.php',
			'SCRIPT_FILENAME' => $base . '/public/index.php',
			'PHP_SELF'        => $folder . '/index.php',
			'SERVER_PROTOCOL' => 'HTTP/1.1',
			'HTTP_HOST'       => ($url['host'] ?? 'localhost') . (isset($url['port']) ? ':' . $url['port'] : ''),
			'SERVER_NAME'     => (string) ($url['host'] ?? 'localhost'),
			'SERVER_PORT'     => (string) ($url['port'] ?? (($url['scheme'] ?? '') === 'https' ? 443 : 80)),
			'HTTPS'           => ($url['scheme'] ?? '') === 'https' ? 'on' : 'off',
			'REMOTE_ADDR'     => '127.0.0.1',
			'HTTP_USER_AGENT' => 'BlueFusionMetrics update',
			'HTTP_ACCEPT'     => 'text/html',
			'REQUEST_TIME'    => time(),
			'REQUEST_TIME_FLOAT' => microtime(true),
			];

		$level = ob_get_level();
		ob_start();

		try
			{
			(static function (string $door): void
				{
				require $door;
				})($base . '/public/index.php');
			$page = '';

			while (ob_get_level() > $level)
				{
				$page = ob_get_clean() . $page;
				}
			}
		finally
			{
			while (ob_get_level() > $level)
				{
				ob_end_clean();
				}

			$status = http_response_code();

			if (!headers_sent())
				{
				header_remove();
				http_response_code(200);
				}
			}

		if (!str_contains($page, 'id="login-form"') || ($status !== false && $status !== true && $status !== 200))
			{
			throw new UpdateRefused('The new version did not show its login page' . (is_int($status) && $status !== 200 ? " (it answered {$status})" : '') . '.');
			}
		}
	}
