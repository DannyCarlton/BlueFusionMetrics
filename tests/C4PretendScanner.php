<?php
declare(strict_types=1);

use Bfm\Core\Files\Scan\VirusScanner;

/**
 * Answers the way ClamAV does, for tests (C4 F8 B): a file holding MARK is
 * "infected", anything else is clean, and a scanner made "down" is
 * unavailable. Tests only; the real ClamAV scanner arrives in Part 3
 * (step 14).
 *
 * MARK, not the standard EICAR test string: Windows Defender on L830
 * would remove a test file holding EICAR before the test could read it.
 */
final class C4PretendScanner implements VirusScanner
	{
	public const MARK = 'BFM-PRETEND-VIRUS-TEST-FILE';

	/** @var list<string> */
	public array $scanned = [];

	public function __construct(private bool $down = false)
		{
		}

	public function setDown(bool $down): void
		{
		$this->down = $down;
		}

	public function enabled(): bool
		{
		return true;
		}

	public function scan(string $path): array
		{
		$this->scanned[] = $path;

		if ($this->down)
			{
			return ['state' => 'unavailable', 'found' => ''];
			}

		$h = fopen($path, 'rb');

		if ($h === false)
			{
			return ['state' => 'unavailable', 'found' => ''];
			}

		$tail = '';

		while (!feof($h))
			{
			$chunk = $tail . (string) fread($h, 1048576);

			if (str_contains($chunk, self::MARK))
				{
				fclose($h);
				return ['state' => 'infected', 'found' => 'Bfm-Pretend-Signature'];
				}

			$tail = substr($chunk, -strlen(self::MARK));
			}

		fclose($h);

		return ['state' => 'clean', 'found' => ''];
		}
	}
