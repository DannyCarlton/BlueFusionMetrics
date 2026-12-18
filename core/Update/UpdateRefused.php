<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * An update that is not taken, with why in plain words for the Owner (UPD,
 * 2026-12-18). Never holds a path, an address' answer or a key.
 */
final class UpdateRefused extends \RuntimeException
	{
	}
