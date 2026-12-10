<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

/**
 * A theme the Look tab will not choose (M3 Part 6a, Q7 A): not installed,
 * or failing a check (core/Template/ThemeCheck). The message for the top of
 * the page and each fault, as the template check words it. Nothing was
 * saved. A missing permission is not this: that is a 403 (Forbidden).
 * Also an accent color that cannot be read (M3 Part 6c), its reasons in
 * AccentStyle's plain words.
 */
final class ThemeRefused extends \RuntimeException
	{
	/**
	 * @param list<string> $faults each reason, one sentence
	 */
	public function __construct(string $message, public readonly array $faults = [])
		{
		parent::__construct($message);
		}
	}
