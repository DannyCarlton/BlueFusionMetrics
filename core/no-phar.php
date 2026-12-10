<?php
declare(strict_types=1);

/**
 * PHP's phar reader, off (M1 Part 6b step 15c; CBE1-Q-P8 A; CodeBase Engine
 * host guide section 5.2, rule 7).
 *
 * A phar is a PHP archive, and PHP will run code from one opened through the
 * phar:// stream. One can pose as a picture or a font, and hidden inside
 * compressed data it carries no marker the module checks can find. Nothing
 * in BlueFusionMetrics reads a phar (scanned 2026-10-28: every file in the
 * package and installtest, devstatus/scripts/m1p6b-pharscan.php), so the
 * stream is taken away before anything else runs. No fault anywhere can then
 * hand a module's file to PHP as an archive.
 *
 * Required first by core/bootstrap.php (every web request and every bin/
 * script that loads core) and by the bin/ scripts that run without core
 * (compat-check, compat-selftest, markdown-selftest, search-fold-table,
 * template-check, template-selftest), so it loads nothing and needs nothing.
 * bin/m1-selftest.php's PH section proves it.
 */

if (in_array('phar', stream_get_wrappers(), true))
	{
	stream_wrapper_unregister('phar');
	}
