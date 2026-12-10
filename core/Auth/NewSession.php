<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * What SessionStore::create() returns: the cookie value and the stored login.
 *
 * $token is the only copy of the raw cookie value that ever exists on the
 * server; the database holds its SHA-256. It goes straight into the
 * Set-Cookie and is not logged, stored or passed anywhere else.
 */
final class NewSession
	{
	public function __construct(
		public readonly string $token,
		public readonly SessionRecord $record,
	)
		{
		}
	}
