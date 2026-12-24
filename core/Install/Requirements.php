<?php
declare(strict_types=1);

namespace Bfm\Core\Install;

/**
 * Pre-flight environment checks.
 *
 * Run before anything touches the database. The point is to fail with a list of
 * specific, fixable problems rather than a fatal error halfway through creating
 * tables.
 */
final class Requirements
	{
	/**
	 * The oldest PHP this code actually runs on.
	 *
	 * Set by language features in use, not by preference. Currently 8.1 because
	 * of readonly promoted properties and first-class callable syntax. Raise it
	 * only when something in the codebase genuinely needs a newer version.
	 */
	public const PHP_HARD_MINIMUM = '8.1.0';

	/**
	 * branch => the last day PHP's makers fix its security faults.
	 *
	 * Running one past its day is not a technical failure -- it is an unpatched
	 * interpreter. Warned about, not blocked: a self-hoster on shared hosting
	 * may have no way to change it today, and refusing to install helps nobody.
	 * The warning starts by itself on the day after.
	 *
	 * Keep in step with https://www.php.net/supported-versions.php
	 */
	private const SECURITY_SUPPORT_ENDS = [
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
		'8.5' => '2029-12-31',
	];

	/**
	 * @return list<array{label:string, ok:bool, detail:string, fatal:bool}>
	 */
	public static function check(string $basePath): array
		{
		$results = [];

		$results[] = self::phpVersion();

		// Surfaced because a mismatch between the CLI and web-server PHP is a
		// common and confusing setup problem -- migrations run on one build, the
		// site runs on another, and behavior differs between them.
		$results[] = [
			'label'  => 'PHP SAPI',
			'ok'     => true,
			'detail' => PHP_SAPI . '. For a technical helper: php -v on the command line should name the same version as above.',
			'fatal'  => false,
		];

		// tokenizer: the template compiler (A2) splits templates with PHP's own
		// tokenizer. Usually built in, but some shared hosts switch it off.
		// openssl: passkey signatures (ES256/RS256) are checked with
		// openssl_verify() (B1). Required since 2026-09-22.
		// sodium: optional; without it Ed25519 passkeys are refused.
		// intl: not needed since 12-10 (E2 decisions 7 A): tag and file names
		// are composed by core/Text/Nfc.php's own table without it, and the
		// ProjectPier importer asks the database how it compares names.
		// dom: the plain-text copy of every mail is made from its HTML with
		// PHP's DOM parser (B2, HtmlToText). On by default; some hosts split
		// it into a separate package (php-xml). Required since 2026-09-24.
		// fileinfo: an upload's kind is judged by its content (C4 Q7 B).
		// zlib: entries inside ZIP-based files (docx, xlsx, epub...) are read
		// with gzinflate, with an output cap (C4). Both required since
		// 2026-10-08. gd: below, with the picture kinds it must handle.
		foreach (['pdo_mysql' => true, 'mbstring' => true, 'json' => true, 'tokenizer' => true, 'openssl' => true, 'dom' => true, 'fileinfo' => true, 'zlib' => true, 'sodium' => false] as $ext => $fatal)
			{
			$results[] = [
				'label'  => "Extension: {$ext}",
				'ok'     => extension_loaded($ext),
				'detail' => extension_loaded($ext) ? 'loaded' : ($fatal
					? "not loaded. Ask your host's help desk to switch on the PHP extension {$ext}."
					: 'not loaded. You can leave it so: only a few of the newest security keys need it.'),
				'fatal'  => $fatal,
			];
			}

		$results[] = self::gd();

		$results[] = [
			'label'  => 'Random source',
			'ok'     => function_exists('random_bytes'),
			'detail' => function_exists('random_bytes') ? 'random_bytes available' : 'missing',
			'fatal'  => true,
		];

		// Argon2id is preferred. bcrypt is an acceptable fallback, so this is a
		// warning rather than a blocker.
		$argon = defined('PASSWORD_ARGON2ID');
		$results[] = [
			'label'  => 'Password hashing',
			'ok'     => $argon,
			'detail' => $argon ? 'Argon2id available' : 'Argon2id is not here, so bcrypt is used, which is safe too. You can leave it so.',
			'fatal'  => false,
		];

		// modules and public/modules: not fatal (a site may never add a module),
		// but without them the Modules page cannot add one or apply a bundle
		// (E2 Part 4: found on Linux, 12-07, following INSTALL.md as it was).
		foreach (['config' => true, 'storage' => true, 'modules' => false, 'public/modules' => false] as $dir => $fatal)
			{
			$path = $basePath . '/' . $dir;
			$writable = is_dir($path) && is_writable($path);
			$results[] = [
				'label'  => "Writable: /{$dir}",
				'ok'     => $writable,
				'detail' => $writable
					? 'writable'
					: (is_dir($path)
						? ($fatal ? 'not writable by the web server' : 'not writable by the web server: needed only to add modules on the Modules page')
						: 'directory missing'),
				'fatal'  => $fatal,
			];
			}

		return $results;
		}

	/**
	 * @return array{label:string, ok:bool, detail:string, fatal:bool}
	 */
	private static function phpVersion(): array
		{
		$current = PHP_VERSION;

		if (version_compare($current, self::PHP_HARD_MINIMUM, '<'))
			{
			return [
				'label'  => 'PHP version',
				'ok'     => false,
				'detail' => $current . ' — this code cannot run below PHP '
							. self::PHP_HARD_MINIMUM,
				'fatal'  => true,
			];
			}

		$ended = self::supportEnded(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, gmdate('Y-m-d'));

		if ($ended !== null)
			{
			return [
				'label'  => 'PHP version',
				'ok'     => false,
				'detail' => $current . '. The site runs on it, but its makers stopped fixing its security faults on ' . $ended['on']
					. ". Ask your host's help desk to switch this address to PHP " . $ended['use'] . ' or newer. That can wait until after the installation.',
				'fatal'  => false,
			];
			}

		return [
			'label'  => 'PHP version',
			'ok'     => true,
			'detail' => $current,
			'fatal'  => false,
		];
		}

	/** @return array{on:string, use:string}|null null while the branch is still looked after, or is not in the list */
	public static function supportEnded(string $branch, string $today): ?array
		{
		$on = self::SECURITY_SUPPORT_ENDS[$branch] ?? null;

		if ($on === null || $today <= $on)
			{
			return null;
			}

		foreach (self::SECURITY_SUPPORT_ENDS as $use => $until)
			{
			if ($today <= $until)
				{
				return ['on' => $on, 'use' => (string) $use];
				}
			}

		return ['on' => $on, 'use' => (string) array_key_last(self::SECURITY_SUPPORT_ENDS)];
		}

	/**
	 * GD (C4 Q8 C): every uploaded picture is redrawn into a fresh file of
	 * the same kind, which takes reading and writing JPEG, PNG, GIF and WebP.
	 * Required since 2026-10-08.
	 *
	 * @return array{label:string, ok:bool, detail:string, fatal:bool}
	 */
	private static function gd(): array
		{
		if (!extension_loaded('gd') || !function_exists('gd_info'))
			{
			return ['label' => 'Extension: gd', 'ok' => false, 'detail' => 'not loaded', 'fatal' => true];
			}

		$info = gd_info();
		$missing = [];

		foreach ([
			'JPEG'        => 'JPEG Support',
			'PNG'         => 'PNG Support',
			'GIF reading' => 'GIF Read Support',
			'GIF writing' => 'GIF Create Support',
			'WebP'        => 'WebP Support',
			] as $label => $key)
			{
			if (empty($info[$key]))
				{
				$missing[] = $label;
				}
			}

		return [
			'label'  => 'Extension: gd',
			'ok'     => $missing === [],
			'detail' => $missing === []
				? 'loaded, with JPEG, PNG, GIF and WebP'
				: 'loaded, but without ' . implode(', ', $missing) . ' (uploaded pictures cannot be redrawn)',
			'fatal'  => true,
			];
		}

	/**
	 * @param list<array{ok:bool, fatal:bool}> $results
	 */
	public static function passed(array $results): bool
		{
		foreach ($results as $r)
			{
			if ($r['fatal'] && !$r['ok'])
				{
				return false;
				}
			}
		return true;
		}

	/**
	 * True when nothing is fatal but something is worth reading.
	 *
	 * @param list<array{ok:bool, fatal:bool}> $results
	 */
	public static function hasWarnings(array $results): bool
		{
		foreach ($results as $r)
			{
			if (!$r['fatal'] && !$r['ok'])
				{
				return true;
				}
			}
		return false;
		}
	}
