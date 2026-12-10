<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

/**
 * The ProjectPier database cannot be read (E1 Part 2): no connection, no
 * tables with the prefix given, a version this reader does not know, a
 * column it needs missing, an "fs" site without its upload folder. The
 * message is plain and complete; bin/projectpier-import.php prints it.
 */
final class SourceRefused extends \RuntimeException
	{
	}
