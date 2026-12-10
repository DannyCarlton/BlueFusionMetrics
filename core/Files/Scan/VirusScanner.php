<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Scan;

/**
 * Checks an upload for viruses before anyone can download it (C4 Q9 B).
 * Optional: most shared hosts have no scanner, and then NoScanner is used.
 */
interface VirusScanner
	{
	/** False for NoScanner: versions are stored with scan_state 'none'. */
	public function enabled(): bool;

	/**
	 * @return array{state:string, found:string}
	 *   state 'clean', 'infected' (found names what), or 'unavailable'
	 *   (the scanner could not be reached; the file waits as 'pending')
	 */
	public function scan(string $path): array;
	}
