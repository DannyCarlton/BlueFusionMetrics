<?php
declare(strict_types=1);

namespace Bfm\Core\Db\Schema;

/**
 * Thrown when a migration breaks a schema convention.
 *
 * This is deliberately fatal. A migration that violates a convention does not
 * get applied with a warning -- it stops the migration run.
 */
final class SchemaViolation extends \RuntimeException
	{
	}
