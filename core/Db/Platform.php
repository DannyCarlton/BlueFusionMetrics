<?php
declare(strict_types=1);

namespace Bfm\Core\Db;

use PDO;

/**
 * Describes the database server we are actually talking to.
 *
 * Exists because collation names are not portable. utf8mb4_0900_ai_ci is
 * MySQL 8.0+ only -- it does not exist on MySQL 5.7 or on MariaDB at any
 * version. Hardcoding it makes the installer fail on a large share of the
 * self-hosted LAMP world, which is precisely the audience for this project.
 *
 * Detect once at boot, pass the result to anything that emits DDL.
 */
final class Platform
	{
	/**
	 * Best first. The first one the server reports is used.
	 *
	 * All of these are utf8mb4 and accent-insensitive/case-insensitive, so
	 * sorting behavior stays broadly consistent across servers. general_ci is
	 * the last resort -- it is a simplistic collation, but it is present
	 * everywhere utf8mb4 is.
	 */
	private const COLLATION_PREFERENCE = [
		'utf8mb4_0900_ai_ci',     // MySQL 8.0+
		'utf8mb4_uca1400_ai_ci',  // MariaDB 10.10+ has it, but lists it as uca1400_ai_ci, so this
		                          // never matches there and unicode_520 is used (E2 decision 2 A, 12-07:
		                          // kept so for 1.0; every MariaDB site sorts the same)
		'utf8mb4_unicode_520_ci', // MySQL 5.6+, MariaDB 10.0+
		'utf8mb4_unicode_ci',     // MySQL 5.5+, MariaDB (universal)
		'utf8mb4_general_ci',     // last resort
	];

	public readonly string $collation;
	public readonly string $versionString;
	public readonly string $version;
	public readonly bool $isMariaDb;

	public function __construct(PDO $pdo)
		{
		$this->versionString = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
		$this->isMariaDb = stripos($this->versionString, 'mariadb') !== false;

		preg_match('/^(\d+\.\d+\.\d+)/', $this->versionString, $m);
		$this->version = $m[1] ?? '0.0.0';

		$available = $pdo->query("SHOW COLLATION LIKE 'utf8mb4%'")
			->fetchAll(PDO::FETCH_COLUMN, 0);

		$chosen = null;
		foreach (self::COLLATION_PREFERENCE as $candidate)
			{
			if (in_array($candidate, $available, true))
				{
				$chosen = $candidate;
				break;
				}
			}

		if ($chosen === null)
			{
			throw new \RuntimeException(sprintf(
				"This server reports no usable utf8mb4 collation.\n"
				. "  Server: %s\n"
				. "  utf8mb4 support is required. On MySQL < 5.5 or a build without "
				. "utf8mb4 this application cannot run.",
				$this->versionString,
			));
			}

		$this->collation = $chosen;
		}

	public function charset(): string
		{
		return 'utf8mb4';
		}

	/**
	 * The trailing clause on every CREATE TABLE.
	 */
	public function tableOptions(): string
		{
		return sprintf(
			'ENGINE=InnoDB DEFAULT CHARSET=%s COLLATE=%s',
			$this->charset(),
			$this->collation,
		);
		}

	/**
	 * Returns a warning string if the server is older than we are comfortable
	 * with, or is MySQL, or null if it is fine.
	 *
	 * Not fatal. The floor is set by InnoDB FULLTEXT (MySQL 5.6 / MariaDB 10.0),
	 * which the search index depends on. MySQL is warned about at any version
	 * (E2, Danny 2026-12-07: "MariaDB only"): it has never been tested here,
	 * so the install goes on with a plain warning, never a refusal.
	 */
	public function versionWarning(): ?string
		{
		return self::warningFor($this->versionString);
		}

	/**
	 * versionWarning()'s words for a server's VERSION() string, without a
	 * connection (so a test can ask about a server it does not have).
	 */
	public static function warningFor(string $versionString): ?string
		{
		$isMariaDb = stripos($versionString, 'mariadb') !== false;
		preg_match('/^(\d+\.\d+\.\d+)/', $versionString, $m);
		$version = $m[1] ?? '0.0.0';
		$floor = $isMariaDb ? '10.0.0' : '5.6.0';
		$words = [];

		if (!$isMariaDb)
			{
			$words[] = sprintf(
				'This server is MySQL (%s). MySQL has not been tested with BlueFusionMetrics; '
				. 'MariaDB 10.2.1 or newer is supported. The install goes on.',
				$versionString,
			);
			}

		if (version_compare($version, $floor, '<'))
			{
			$words[] = sprintf(
				'%s is older than the minimum supported (%s %s). InnoDB FULLTEXT is '
				. 'unavailable below this, so search will not work.',
				$versionString,
				$isMariaDb ? 'MariaDB' : 'MySQL',
				$floor,
			);
			}

		return $words === [] ? null : implode(' ', $words);
		}

	/**
	 * True when the server enforces CHECK constraints (C3). MariaDB has since
	 * 10.2.1; MySQL since 8.0.16. Older MySQL accepts CHECK in CREATE TABLE
	 * and then ignores it, which is worse than refusing it: the rule looks
	 * present and is not.
	 */
	public function enforcesCheck(): bool
		{
		return version_compare($this->version, $this->isMariaDb ? '10.2.1' : '8.0.16', '>=');
		}

	/**
	 * Why this server cannot hold the schema from migration 0008 on, or null.
	 * Fatal, unlike versionWarning(): the comment tables depend on CHECK.
	 */
	public function checkProblem(): ?string
		{
		if ($this->enforcesCheck())
			{
			return null;
			}

		return sprintf(
			'%s does not enforce CHECK constraints, which the comment tables rely on. '
			. 'BlueFusionMetrics needs MariaDB 10.2.1 or newer.',
			$this->versionString,
		);
		}

	public function describe(): string
		{
		return sprintf(
			'%s %s  (collation: %s)',
			$this->isMariaDb ? 'MariaDB' : 'MySQL',
			$this->version,
			$this->collation,
		);
		}
	}
