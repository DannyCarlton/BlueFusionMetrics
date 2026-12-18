<?php
declare(strict_types=1);

/**
 * The user guide's pages (U1 Part 1c; U1-QUESTIONS-PROPOSED.md, Answers):
 *
 *   GET /help                     the help home: the reader's own groups
 *                                 first, then every other topic (Q8 A); with
 *                                 ?q= a search of the topics (Q9 A)
 *   GET /help/{topic}             one of core's topics
 *   GET /help/{module}/{topic}    one of a module's (only while it is on)
 *   GET /tour/steps               the tour's steps and example names, as JSON
 *                                 for tour.js (T1 Part 3); logged in only
 *
 * Outside the login: a visitor reads the public topics (logging in, a
 * forgotten password, passkeys, an invitation, Q7 A); asking for any other
 * topic sends them to log in. ?p=<project> words a page for that project
 * (Q5 A), when the reader may see it. Help\HelpService decides everything;
 * these only draw.
 */

use Bfm\Core\Deps;
use Bfm\Core\Help\HelpService;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

if (!function_exists('help_index'))
	{
	function help_index(Request $request, Deps $deps): Response
		{
		$help    = $deps->help();
		$project = help_project($request);
		$q       = trim((string) ($request->query('q') ?? ''));
		$q       = mb_substr($q, 0, \Bfm\Core\Help\HelpService::QUERY_MAX, 'UTF-8');

		return Response::html($deps->view()->render('help/index', [
			'groups'  => $help->groups($project),
			'typed'   => $q,
			'results' => $q === '' ? null : $help->search($q, $project),
			'project' => $project,
			'visitor' => !$deps->isLoggedIn(),
			]));
		}
	}

if (!function_exists('help_topic'))
	{
	function help_topic(Request $request, Deps $deps): Response
		{
		return help_topic_page($request, $deps, '', (string) $request->route('topic'));
		}
	}

if (!function_exists('help_module_topic'))
	{
	function help_module_topic(Request $request, Deps $deps): Response
		{
		return help_topic_page($request, $deps, (string) $request->route('module'), (string) $request->route('topic'));
		}
	}

if (!function_exists('help_topic_page'))
	{
	function help_topic_page(Request $request, Deps $deps, string $book, string $name): Response
		{
		$help = $deps->help();

		if ($help->needsLogin($book, $name))
			{
			return Response::redirect('/login');
			}

		$project = help_project($request);
		$topic   = $help->topic($book, $name, $project);

		if ($topic === null)
			{
			throw new NotFound();
			}

		return Response::html($deps->view()->render('help/topic', ['t' => $topic, 'visitor' => !$deps->isLoggedIn()]));
		}
	}

if (!function_exists('help_project'))
	{
	/** ?p=<project>, a number or null; whether the reader may see it is HelpService's to ask. */
	function help_project(Request $request): ?int
		{
		$p = (string) ($request->query('p') ?? '');

		return preg_match('/\A[1-9][0-9]{0,18}\z/', $p) === 1 ? (int) $p : null;
		}
	}

if (!function_exists('help_tour_steps'))
	{
	/**
	 * The tour for tour.js (T1 Part 3): HelpService::tour() (the example
	 * sets and both tours' steps, words filled, text drawn), plus which tour
	 * this person takes (the full one when they may start projects, T1-Q10
	 * and Q14 A) and the question asked after "My own". 404 while acting for
	 * someone (the tour would make things as them), while the tour's switch is
 * off (HelpService::$tourOn), or when the tour's topic
	 * does not read (the help check says why).
	 */
	function help_tour_steps(Request $request, Deps $deps): Response
		{
		$tour = $deps->actingFor()->current() === null && $deps->help()->tourReady() ? $deps->help()->tour() : null;

		if ($tour === null)
			{
			return Response::json(['ok' => false], 404);
			}

		// T1 Part 4: someone who may start projects but not manage people (a Member) takes the full tour without
		// its invite steps (HelpService::INVITE_MARKS): there is no People page for them to reach.
		if (!$deps->permissions()->can('users.manage'))
			{
			$tour['full'] = HelpService::withoutSteps($tour['full'], HelpService::INVITE_MARKS);
			}

		return Response::json(['ok' => true,
			'which'   => $deps->permissions()->can('projects.create') ? 'full' : 'short',
			'askName' => 'What will you call your first ' . bfm_label('project', false, true) . '?',
			] + $tour);
		}
	}
