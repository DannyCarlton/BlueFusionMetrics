<?php
declare(strict_types=1);

/**
 * The home page -- the first real page function, and the pattern every page
 * follows.
 *
 * A page is a plain function: (Request, Deps) -> Response. No class, no base
 * controller. It reads what it needs from the Request, gets machinery from the
 * Deps box (never a raw database handle -- Deps has no method for one), and
 * returns a Response. The kernel loads this file and calls the function.
 *
 * This one replaces the boot smoke-test that used to live in public/index.php.
 * It proves the whole real path end to end: config, container, connection,
 * platform detection, tenant binding, routing, middleware, response, and (from
 * A2) the template engine. The HTML lives in core/templates/home.tpl (the
 * default theme's, M3 Part 2); a page function builds no HTML.
 *
 * Namespaced into a function under Bfm\Core\pages would complicate the router's
 * plain-name handlers, so page functions live in the global namespace with a
 * clear, unique prefix. This one is home_show().
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

if (!function_exists('home_show'))
	{
	function home_show(Request $request, Deps $deps): Response
		{
		// C1 Q10 C: after login the home page is the person's project tree,
		// the same page as /projects. A visitor still gets the public home
		// (B1 P-1 B).
		if ($deps->isLoggedIn())
			{
			// "/" is outside RequireLogin's group, so its must-change rule is
			// asked here too (E2 security review 6c, R-P9).
			if ($deps->user()?->mustChangePassword === true)
				{
				return Response::redirect(\Bfm\Core\Auth\RequireLogin::PASSWORD_PATH . '?first=1');
				}

			require_once __DIR__ . '/projects.php';

			return projects_index($request, $deps);
			}

		// A page reaches machinery only through Deps. It can log, know its
		// account and render templates; it cannot touch the raw connection.
		return Response::html($deps->view()->render('home', [
			'account' => $deps->accountId(),
		]));
		}
	}
