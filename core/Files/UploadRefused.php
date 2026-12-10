<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * An upload was not accepted (C4 §4). getMessage() is written for the
 * person uploading, in plain words, and is shown on the form; it never
 * holds a path or anything from the server.
 */
final class UploadRefused extends \RuntimeException
	{
	public function __construct(
		string $message,
		/** For the log, never shown: what a virus scanner found, say. */
		public readonly string $detail = '',
	)
		{
		parent::__construct($message);
		}
	}
