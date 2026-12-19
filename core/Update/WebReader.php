<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/** Reads one address on the web for the updater (UPD Part 2). A test gives its own. */
interface WebReader
	{
	/**
	 * What is at $address, at most $maxBytes of it, within about $seconds.
	 *
	 * @throws UpdateRefused when it cannot be had, with why in plain words
	 */
	public function read(string $address, int $maxBytes, int $seconds): string;

	/**
	 * The same, written to a file as it comes; nothing is left there when it
	 * fails (UPD Part 4).
	 *
	 * @throws UpdateRefused
	 */
	public function save(string $address, string $path, int $maxBytes, int $seconds): void;
	}
