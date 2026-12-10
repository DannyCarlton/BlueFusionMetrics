<?php
declare(strict_types=1);

/**
 * The activity feeds and the Site log (C5-BUILDPLAN.md sections 8 and 9).
 * All inside RequireLogin.
 *
 *   GET /projects/{id}/activity   the Activity tab (Q9 B, Q10 B)       feed_project
 *   GET /activity                 every project the person sees        feed_all
 *   GET /admin/log                the Site log (Q8 B), log.view        feed_site
 *
 * The project page's Recent activity and the home page's feed are drawn by
 * feed_recent() and feed_home(), called from projects.php.
 *
 * Every check is made by FeedService (Deps::feed()): a project the person
 * may not see answers 404; the Site log without log.view, 403. The address
 * carries the filters and the place (?before= / ?after= an entry number,
 * never a page number), so a bookmark keeps them. A value that is not of
 * its form is ignored, never printed.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\Actions;

require_once __DIR__ . '/projects.php';

// ======================================================= the Activity tab

if (!function_exists('feed_project'))
	{
	function feed_project(Request $request, Deps $deps): Response
		{
		$id   = projects_id($request);
		$p    = $deps->projects()->show($id);
		$q    = feed_query($request, $deps, false);
		$feed = $deps->feed()->project($id, $q);

		return projects_render($deps, 'feed/activity', [
			'head'    => projects_head_from($p),
			'tab'     => 'activity',
			'p'       => $p,
			'feed'    => feed_words($deps, $feed),
			'filters' => feed_filter_data($deps, $q, $deps->feed()->people($feed['scope']), false),
			'filterPath' => '/projects/' . $id . '/activity',
			'clearUrl'   => feed_url('/projects/' . $id . '/activity', array_intersect_key($q, ['only' => 1, 'all' => 1]), null, null),
			'hasSubs' => count($feed['scope']) > 1 || !empty($q['only']),
			'only'    => !empty($q['only']),
			'showAll' => $feed['showAll'],
			'mayShowAll' => $feed['mayShowAll'],
			'olderUrl' => feed_url('/projects/' . $id . '/activity', $q, 'before', $feed['older']),
			'newerUrl' => feed_url('/projects/' . $id . '/activity', $q, 'after', $feed['newer']),
			'onlyUrl'  => feed_url('/projects/' . $id . '/activity', ['only' => empty($q['only']) ? 1 : null] + $q, null, null),
			'allUrl'   => feed_url('/projects/' . $id . '/activity', ['all' => empty($q['all']) ? 1 : null] + $q, null, null),
			]);
		}
	}

// =================================================== every project's feed

if (!function_exists('feed_all'))
	{
	function feed_all(Request $request, Deps $deps): Response
		{
		$q    = feed_query($request, $deps, false);
		unset($q['only'], $q['all']);
		$feed = $deps->feed()->home($q);

		return projects_render($deps, 'feed/all', [
			'feed'     => feed_words($deps, $feed),
			'filters'  => feed_filter_data($deps, $q, $deps->feed()->people(null), false),
			'filterPath' => '/activity',
			'clearUrl'   => '/activity',
			'olderUrl' => feed_url('/activity', $q, 'before', $feed['older']),
			'newerUrl' => feed_url('/activity', $q, 'after', $feed['newer']),
			]);
		}
	}

if (!function_exists('feed_home'))
	{
	/**
	 * The home page's feed (Q9 B): the latest lines across every project the
	 * person sees, below the project tree; the full feed, with filters and
	 * paging, is /activity.
	 *
	 * @return array<string,mixed>
	 */
	function feed_home(Deps $deps): array
		{
		$feed = $deps->feed()->home(['lines' => 20]);

		return feed_words($deps, $feed) + ['moreUrl' => feed_url('/activity', [], 'before', $feed['older'])];
		}
	}

if (!function_exists('feed_recent'))
	{
	/**
	 * Recent activity on the project page (Q9 B): the latest 10 lines, same
	 * scope as the Activity tab.
	 *
	 * @return array<string,mixed>
	 */
	function feed_recent(Deps $deps, int $id): array
		{
		return feed_words($deps, $deps->feed()->project($id, ['lines' => 10]));
		}
	}

// ============================================================ Site log

if (!function_exists('feed_site'))
	{
	function feed_site(Request $request, Deps $deps): Response
		{
		$q       = feed_query($request, $deps, true);
		$feed    = $deps->feed()->site($q);
		$choices = $deps->feed()->siteChoices();

		foreach ($feed['lines'] as $n => $l)
			{
			$feed['lines'][$n]['atText'] = (string) projects_when($deps, $l['at']);
			}

		return projects_render($deps, 'admin/log', [
			'tab'         => 'log',
			'feed'        => $feed,
			'people'      => $choices['people'],
			'projects'    => $choices['projects'],
			'groups'      => $choices['groups'],
			'f'           => feed_filter_values($q),
			'olderUrl'    => feed_url('/admin/log', $q, 'before', $feed['older']),
			'newerUrl'    => feed_url('/admin/log', $q, 'after', $feed['newer']),
			]);
		}
	}

// ============================================================= helpers

if (!function_exists('feed_query'))
	{
	/**
	 * The filters and place from the address, each checked for its form:
	 * entry numbers and ids are digits, dates are YYYY-MM-DD in the person's
	 * time zone (turned into UTC here), a kind is one of the fixed set.
	 *
	 * @return array<string,mixed>
	 */
	function feed_query(Request $request, Deps $deps, bool $site): array
		{
		$q   = [];
		$int = static function (string $name) use ($request): ?int
			{
			$v = (string) ($request->query($name) ?? '');

			return preg_match('/\A\d{1,18}\z/', $v) === 1 ? (int) $v : null;
			};

		foreach (['before', 'after', 'person'] as $k)
			{
			$v = $int($k);

			if ($v !== null)
				{
				$q[$k] = $v;
				}
			}

		if ($site && $int('project') !== null)
			{
			$q['project'] = $int('project');
			}

		$kind = (string) ($request->query('kind') ?? '');

		if ($site ? preg_match('/\A[a-z][a-z0-9_]{0,40}\z/', $kind) === 1 : isset(Actions::FILTERS[$kind]))
			{
			$q['kind'] = $kind;
			}

		$zone = new \DateTimeZone($deps->user()?->timezone ?: 'UTC');

		foreach (['from' => 'fromUtc', 'to' => 'toUtc'] as $field => $key)
			{
			$v = (string) ($request->query($field) ?? '');
			$d = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $v) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v, $zone) : false;

			if ($d !== false && $d->format('Y-m-d') === $v)
				{
				// "To" includes the whole day: up to the next midnight.
				$at       = $field === 'to' ? $d->modify('+1 day') : $d;
				$q[$field] = $v;
				$q[$key]  = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
				}
			}

		if (!$site)
			{
			if ($request->query('only') === '1')
				{
				$q['only'] = 1;
				}

			if ($request->query('all') === '1')
				{
				$q['all'] = 1;
				}
			}

		return $q;
		}
	}

if (!function_exists('feed_url'))
	{
	/**
	 * An address that keeps the filters and sets the place. Null when there
	 * is no such page ($set given, $value null).
	 *
	 * @param array<string,mixed> $q
	 */
	function feed_url(string $path, array $q, ?string $set, ?int $value): ?string
		{
		if ($set !== null && $value === null)
			{
			return null;
			}

		$keep = [];

		foreach (['person', 'kind', 'project', 'from', 'to', 'only', 'all'] as $k)
			{
			if (isset($q[$k]) && $q[$k] !== null && $q[$k] !== '')
				{
				$keep[$k] = $q[$k];
				}
			}

		if ($set !== null)
			{
			$keep[$set] = $value;
			}

		return $path . ($keep === [] ? '' : '?' . http_build_query($keep));
		}
	}

if (!function_exists('feed_words'))
	{
	/**
	 * Times in the person's zone, for every line and every line in a group.
	 *
	 * @param array<string,mixed> $feed
	 * @return array<string,mixed>
	 */
	function feed_words(Deps $deps, array $feed): array
		{
		foreach ($feed['lines'] as $n => $l)
			{
			$feed['lines'][$n]['atText'] = (string) projects_when($deps, $l['at']);

			foreach ($l['children'] as $c => $child)
				{
				$feed['lines'][$n]['children'][$c]['atText'] = (string) projects_when($deps, $child['at']);
				}
			}

		return $feed;
		}
	}

if (!function_exists('feed_filter_values'))
	{
	/**
	 * What the filter form shows as chosen.
	 *
	 * @param array<string,mixed> $q
	 * @return array{person:?int, kind:?string, project:?int, from:string, to:string}
	 */
	function feed_filter_values(array $q): array
		{
		return [
			'person'  => $q['person'] ?? null,
			'kind'    => $q['kind'] ?? null,
			'project' => $q['project'] ?? null,
			'from'    => (string) ($q['from'] ?? ''),
			'to'      => (string) ($q['to'] ?? ''),
			];
		}
	}

if (!function_exists('feed_filter_data'))
	{
	/**
	 * The feed filter form (Q11 B): Person, Kind, From, To, as GET fields.
	 *
	 * @param array<string,mixed> $q
	 * @param list<array{id:int, name:string}> $people
	 * @return array<string,mixed>
	 */
	function feed_filter_data(Deps $deps, array $q, array $people, bool $site): array
		{
		$kinds = [];

		foreach (Actions::FILTERS as $key => [$label])
			{
			// M1 Part 14 step 24g: Actions::FILTERS' labels are core's words; these are the page's.
			$kinds[] = ['key' => $key, 'label' => match ($key)
				{
				'project'     => 'The ' . bfm_label('project', false, true) . ' itself',
				'items'       => bfm_label('item', true),
				'discussions' => bfm_label('discussion', true) . ' and ' . bfm_label('comment', true, true),
				'files'       => bfm_label('file', true),
				'members'     => bfm_label('member', true),
				default       => $label,
				}];
			}

		return [
			'people'  => $people,
			'kinds'   => $kinds,
			'f'       => feed_filter_values($q),
			'hidden'  => array_filter(['only' => $q['only'] ?? null, 'all' => $q['all'] ?? null]),
			'active'  => isset($q['person']) || isset($q['kind']) || isset($q['from']) || isset($q['to']),
			];
		}
	}
