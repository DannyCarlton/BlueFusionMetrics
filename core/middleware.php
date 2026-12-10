<?php
declare(strict_types=1);

/**
 * The global middleware list, outermost first. Every routed request passes
 * through all of these, in this order, before its route's own group
 * middleware (RequireLogin, for example).
 *
 * One list, read by public/index.php and by bin/http-selftest.php and
 * bin/auth-selftest.php. It used to be written out in index.php and copied
 * into the self-test "to keep in sync", which is how the A1 wiring bugs got
 * past the tests.
 *
 * Order matters:
 *   SecurityHeaders    outermost, so every response it wraps gets the headers
 *   PostSizeGuard      a post too large for PHP arrives with every field empty;
 *                      says so (413) before CsrfMiddleware calls it a forged
 *                      form (C4 §4 step 1)
 *   SessionMiddleware  decides who is logged in
 *   CsrfMiddleware     needs to know that, to pick the form secret
 *
 * Each id must be registered in core/services.php; http-selftest checks it.
 *
 * @return list<string>
 */

use Bfm\Core\Auth\CsrfMiddleware;
use Bfm\Core\Auth\SessionMiddleware;
use Bfm\Core\Http\PostSizeGuard;
use Bfm\Core\Http\SecurityHeaders;

return [
	SecurityHeaders::class,
	PostSizeGuard::class,
	SessionMiddleware::class,
	CsrfMiddleware::class,
];
