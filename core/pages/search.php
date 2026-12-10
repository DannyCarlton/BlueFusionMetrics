<?php
declare(strict_types=1);

/**
 * The search page (C7-BUILDPLAN.md section 8). Inside RequireLogin.
 *
 *   GET /search   the box again with what was typed, the filters, the
 *                 count, the results, paging              search_page
 *
 * Everything is in the address (GET), so a search can be bookmarked:
 *   q        what was typed (SearchQuery reads it)
 *   kind     project | item | discussion | comment | file
 *   project  a project id; its sub-projects are searched too unless
 *   only=1   "This project only"
 *   person   a user id (who wrote or added it, P-5 A)
 *   tag      a tag name
 *   done=hide   Hide done (P-4 A)
 *   sort=new    Newest first
 *   page     1-25
 * A value not of its form is ignored, never printed. A project the person
 * may not see answers 404 (SearchService), as every project page does.
 *
 * Every check is made by SearchService (Deps::search()); the Person
 * filter's choices come from FeedService::people(), the same people the
 * feed offers. Nothing of a search is kept; the response is no-store
 * (Response::html), and Referrer-Policy keeps the address from other sites.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Search\SearchService;
use Bfm\Core\Tags\TagName;
use Bfm\Core\Words\Words;

require_once __DIR__ . '/projects.php';

if (!function_exists('search_page'))
	{
	function search_page(Request $request, Deps $deps): Response
		{
		$q = search_query($request);
		$r = $deps->search()->search($q);

		foreach ($r['results'] as $n => $res)
			{
			// M1 Part 14 step 24g: worded for the result's own project (24e reading 1).
			$r['results'][$n]['kindLabel'] = search_kind_label($res['kind'], $res['noun'], false, $res['projectId']);

			foreach ($res['comments'] as $c => $com)
				{
				$r['results'][$n]['comments'][$c]['atText'] = (string) projects_when($deps, $com['at']);
				}
			}

		$f      = $r['filters'];
		$scope  = $r['scope'];
		$kinds  = [];

		foreach (SearchService::KIND_FILTERS as $key => $_)
			{
			$kinds[] = ['key' => $key, 'label' => search_kind_label($key, $key, true)];
			}

		// Tag choices: the one in use is shown chosen, even when it is not
		// among them (a tag in a project being left out by Hide done).
		$tags   = [];
		$tagKey = $f['tag'] === null ? null : TagName::key(TagName::clean($f['tag']));
		$found  = false;

		foreach ($r['tags'] as $name)
			{
			$on     = $tagKey !== null && TagName::key(TagName::clean($name)) === $tagKey;
			$found  = $found || $on;
			$tags[] = ['name' => $name, 'selected' => $on];
			}

		if ($tagKey !== null && !$found)
			{
			array_unshift($tags, ['name' => $f['tag'], 'selected' => true]);
			}

		$pages = [];

		for ($p = 1; $p <= $r['pages']; $p++)
			{
			$pages[] = ['n' => $p, 'url' => search_url($q, ['page' => $p]), 'current' => $p === $r['page']];
			}

		return projects_render($deps, 'search/index', [
			'r'          => $r,
			'typed'      => $r['typed'],
			'kinds'      => $kinds,
			'people'     => $deps->feed()->people($scope['projectIds']),
			'tags'       => $tags,
			'f'          => $f,
			'scope'      => $scope,
			'allUrl'     => $scope['project'] === null ? null : search_url($q, ['project' => null, 'only' => null, 'page' => null]),
			'onlyUrl'    => $scope['project'] === null || !$scope['hasSubs'] && !$f['only'] ? null : search_url($q, ['only' => $f['only'] ? null : 1, 'page' => null]),
			'newestUrl'  => search_url($q, ['sort' => $f['newest'] ? null : 'new', 'page' => null]),
			'clearUrl'   => search_url(['q' => $q['q'] ?? '', 'project' => $q['project'] ?? null, 'only' => $q['only'] ?? null], []),
			'active'     => $f['kind'] !== null || $f['person'] !== null || $f['tag'] !== null || $f['hideDone'],
			'pages'      => $pages,
			'prevUrl'    => $r['page'] > 1 ? search_url($q, ['page' => $r['page'] - 1]) : null,
			'nextUrl'    => $r['hasNext'] ? search_url($q, ['page' => $r['page'] + 1]) : null,
			]);
		}
	}

if (!function_exists('search_query'))
	{
	/**
	 * The search and its filters from the address, each checked for its
	 * form; anything else is dropped.
	 *
	 * @return array<string,mixed>
	 */
	function search_query(Request $request): array
		{
		$q   = [];
		$str = static function (string $name) use ($request): string
			{
			$v = $request->query($name);

			return is_string($v) ? $v : '';
			};
		$int = static function (string $name) use ($str): ?int
			{
			return preg_match('/\A[1-9]\d{0,17}\z/', $str($name)) === 1 ? (int) $str($name) : null;
			};

		$typed = $str('q');

		if ($typed !== '')
			{
			$q['q'] = mb_substr(mb_scrub($typed, 'UTF-8'), 0, 500, 'UTF-8');
			}

		if (array_key_exists($str('kind'), SearchService::KIND_FILTERS))
			{
			$q['kind'] = $str('kind');
			}

		foreach (['project', 'person'] as $k)
			{
			if ($int($k) !== null)
				{
				$q[$k] = $int($k);
				}
			}

		if (isset($q['project']) && $str('only') === '1')
			{
			$q['only'] = 1;
			}

		$tag = $str('tag');

		if ($tag !== '' && mb_strlen($tag, 'UTF-8') <= 120)
			{
			$q['tag'] = $tag;
			}

		if ($str('done') === 'hide')
			{
			$q['hideDone'] = true;
			}

		if ($str('sort') === 'new')
			{
			$q['newest'] = true;
			}

		$page = $int('page');

		if ($page !== null && $page <= SearchService::MAX_PAGES)
			{
			$q['page'] = $page;
			}

		return $q;
		}
	}

if (!function_exists('search_url'))
	{
	/**
	 * /search with these values (from search_query()), changed by $set
	 * (null removes one). Without the install's folder: templates add it.
	 *
	 * @param array<string,mixed> $q
	 * @param array<string,mixed> $set
	 */
	function search_url(array $q, array $set): string
		{
		$fields = [
			'q'       => $q['q'] ?? null,
			'kind'    => $q['kind'] ?? null,
			'project' => $q['project'] ?? null,
			'only'    => !empty($q['only']) ? 1 : null,
			'person'  => $q['person'] ?? null,
			'tag'     => $q['tag'] ?? null,
			'done'    => !empty($q['hideDone']) ? 'hide' : null,
			'sort'    => !empty($q['newest']) ? 'new' : null,
			'page'    => isset($q['page']) && $q['page'] > 1 ? $q['page'] : null,
			];

		foreach ($set as $k => $v)
			{
			$fields[$k] = $v;
			}

		if (($fields['project'] ?? null) === null)
			{
			$fields['only'] = null;
			}

		if (($fields['page'] ?? null) === 1)
			{
			$fields['page'] = null;
			}

		$keep = array_filter($fields, static fn (mixed $v): bool => $v !== null && $v !== '');

		return '/search' . ($keep === [] ? '' : '?' . http_build_query($keep, '', '&', PHP_QUERY_RFC3986));
		}
	}

if (!function_exists('search_kind_label'))
	{
	/**
	 * A result's kind ("Item", "Folder", a module row's word), or the Kind
	 * filter's choice ("Items", "Files and folders"), in the site's words
	 * (M1 Part 14 step 24g): for $project's kind when given (a result's own
	 * project), else the page's or the account's. A module row's noun is its
	 * table's word (ModuleManifest::tableWord), shown as it is.
	 *
	 * @param int|array<string,mixed>|null $project
	 */
	function search_kind_label(string $kind, string $noun, bool $plural = false, int|array|null $project = null): string
		{
		if ($kind === 'file' && $plural)
			{
			return bfm_label('file', true, false, $project) . ' and ' . bfm_label('folder', true, true, $project);
			}

		$key = in_array($noun, Words::KEYS, true) ? $noun : (in_array($kind, Words::KEYS, true) ? $kind : null);

		return $key !== null ? bfm_label($key, $plural, false, $project) : ucfirst(str_replace('_', ' ', $noun));
		}
	}
