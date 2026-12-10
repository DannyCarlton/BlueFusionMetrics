<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * A zip would pass what a zip without Zip64 can say: 65,535 entries, or 4 GB
 * for an entry or the whole file (ZipWriter). The message says which.
 */
final class ZipTooLarge extends \RuntimeException
	{
	}
