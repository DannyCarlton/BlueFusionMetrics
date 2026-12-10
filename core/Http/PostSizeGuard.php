<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

use Bfm\Core\Files\FileLimits;

/**
 * Says "too large" when a form post is larger than PHP's post_max_size
 * (C4 §4 step 1).
 *
 * PHP throws such a post away whole before any page code runs: every
 * field, the form secret included, arrives empty. Without this, the next
 * middleware would refuse it as a forged form ("This form has expired"),
 * which is not what happened. So it runs before CsrfMiddleware, and only
 * answers when the request said it was larger than the limit and arrived
 * with no fields at all. Anything else passes untouched.
 *
 * Global middleware (core/middleware.php).
 */
final class PostSizeGuard implements Middleware
	{
	public function __construct(private readonly ?int $postMaxBytes = null)
		{
		}

	public function process(Request $request, callable $next): Response
		{
		$limit = $this->postMaxBytes ?? FileLimits::postMaxBytes();

		if ($request->isPost() && $limit > 0 && $request->contentLength() > $limit && !$request->hasPostFields())
			{
			throw new PayloadTooLarge('The file is larger than this server accepts (limit ' . FileLimits::words(FileLimits::phpMaxBytes() ?: $limit) . ').');
			}

		return $next($request);
		}
	}
