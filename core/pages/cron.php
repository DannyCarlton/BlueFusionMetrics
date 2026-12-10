<?php
declare(strict_types=1);

/**
 * BFM Cron's trigger address (B2 plan section 5, P-2*, P-4*).
 *
 * GET /cron/run: public, no form secret. It runs only work that is already
 * due, never anything for the visitor who called it, and it takes no input,
 * so there is nothing for a caller to choose or forge. The answer is always
 * an empty 204. The layout's cron.js calls it without cookies.
 *
 * In 'server' mode (the server's cron runs bin/cron.php) this is a 404.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

function cron_run(Request $request, Deps $deps): Response
	{
	$cron = $deps->cron();

	if (!$cron->pagesTrigger())
		{
		throw new NotFound();
		}

	// A tab closed mid-sweep must not stop a message half sent.
	ignore_user_abort(true);
	@set_time_limit(60);

	$cron->runDue();

	return Response::noContent();
	}
