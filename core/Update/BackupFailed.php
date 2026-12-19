<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * A database backup that could not be written or read back, with why in
 * plain words (UPD Part 3). Nothing has been lost: a backup that fails stops
 * the update, and a restore that fails can be started again where it was.
 */
final class BackupFailed extends \RuntimeException
	{
	}
