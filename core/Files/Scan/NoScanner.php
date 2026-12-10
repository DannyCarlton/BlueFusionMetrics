<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Scan;

/** No scanner set up (config files.clamav empty): nothing is checked. */
final class NoScanner implements VirusScanner
	{
	public function enabled(): bool
		{
		return false;
		}

	public function scan(string $path): array
		{
		return ['state' => 'clean', 'found' => ''];
		}
	}
