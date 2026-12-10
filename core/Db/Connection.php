<?php
declare(strict_types=1);

namespace Bfm\Core\Db;

use PDO;
use PDOException;

/**
 * PDO connection factory.
 *
 * ERRMODE_EXCEPTION and EMULATE_PREPARES=false are deliberate: real server-side
 * prepared statements, and failures that throw rather than returning false to be
 * silently ignored.
 */
final class Connection
	{
	private ?PDO $pdo = null;

	public function __construct(
		private readonly string $host,
		private readonly string $database,
		private readonly string $username,
		private readonly string $password,
		private readonly int $port = 3306,
	)
		{
		}

	public function pdo(): PDO
		{
		if ($this->pdo instanceof PDO)
			{
			return $this->pdo;
			}

		$dsn = sprintf(
			'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
			$this->host,
			$this->port,
			$this->database,
		);

		try
			{
			$this->pdo = new PDO($dsn, $this->username, $this->password, [
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_EMULATE_PREPARES   => false,
				PDO::ATTR_STRINGIFY_FETCHES  => false,
			]);

			// Store and compute everything in UTC (project decision, 2026-09-16),
			// so NOW() and any server-side time function are UTC regardless of
			// the server's own time zone. L830's was Europe/Berlin; without this
			// line every timestamp the database generated would be two hours off.
			// Display converts to the account's zone; storage never does.
			$this->pdo->exec("SET time_zone = '+00:00'");
			}
		catch (PDOException $e)
			{
			// Do NOT pass $e as `previous`.
			//
			// PDO::__construct receives the password as an argument, and PHP puts
			// constructor arguments into the exception's stack trace unless
			// zend.exception_ignore_args=1. Anything that renders the exception
			// chain -- an uncaught fatal, a log line, a debug error page -- then
			// prints a fragment of the password with it.
			//
			// Breaking the chain here is the only defense that does not depend on
			// an ini setting being right on someone else's server.
			throw new ConnectionFailed($this->explain($e->getMessage()));
			}

		return $this->pdo;
		}

	/**
	 * Turns a driver message into something actionable, without echoing credentials.
	 */
	private function explain(string $driverMessage): string
		{
		// Belt and braces: if the password ever does appear in a driver message,
		// it does not survive this method.
		if ($this->password !== '')
			{
			$driverMessage = str_replace($this->password, '[redacted]', $driverMessage);
			}

		$where = sprintf('%s:%d, database "%s"', $this->host, $this->port, $this->database);

		$hint = match (true)
			{
			str_contains($driverMessage, 'getaddrinfo')
				=> "The host name could not be resolved. Check the `host` value in config/config.php for a typo.",
			str_contains($driverMessage, 'Access denied')
				=> "The database server rejected the credentials. Check `username` and `password`, and that the user may connect from this host.",
			// E2 Part 4 (a Linux trial, 12-07): with host localhost, PHP looks for
			// the server's socket file where it was built to; a PHP built by hand,
			// or another than the server's own, looks in the wrong place.
			str_contains($driverMessage, 'No such file or directory') && strtolower($this->host) === 'localhost'
				=> "With host localhost, PHP connects through a socket file and did not find it. Try the host 127.0.0.1, which connects over the network instead.",
			str_contains($driverMessage, 'Unknown database')
				=> "The server is reachable but that database does not exist. Create it first:\n"
				   . "    CREATE DATABASE `{$this->database}` CHARACTER SET utf8mb4;\n"
				   . "  (No COLLATE clause on purpose: collation names differ between MySQL and\n"
				   . "  MariaDB, and every table sets its own collation anyway.)",
			str_contains($driverMessage, 'No connection could be made'),
			str_contains($driverMessage, "Can't connect")
				=> "Nothing is listening there. Is the database server running, and is the port right?",
			default => null,
			};

		$message = "Could not connect to the database server at {$where}.\n  Driver said: {$driverMessage}";

		return $hint !== null ? $message . "\n  {$hint}" : $message;
		}
	}
