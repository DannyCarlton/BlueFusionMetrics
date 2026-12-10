<?php
declare(strict_types=1);

namespace Bfm\Core\Db;

/**
 * Thrown when the database is unreachable or rejects the login.
 *
 * Carries a message safe to print. Never chains the underlying PDOException --
 * see Connection::pdo() for why.
 */
final class ConnectionFailed extends \RuntimeException
	{
	}
