<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * A module step the Modules page refuses (M1 Part 5 step 12), with every
 * reason in plain words: an author fixes them all in one go. The first is
 * the message; $faults holds them all.
 */
final class ModuleRefused extends \RuntimeException
	{
	/** @param list<string> $faults */
	public function __construct(public readonly array $faults, public readonly ?string $field = null)
		{
		parent::__construct($faults[0] ?? 'Refused.');
		}

	public static function one(string $why, ?string $field = null): self
		{
		return new self([$why], $field);
		}
	}
