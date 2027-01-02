<?php
declare(strict_types=1);

/**
 * Template helper functions (A2). Plain functions, loaded by Engine.php, so
 * they exist before any compiled template runs. Global namespace with a bfm_
 * prefix so templates can call them without "use" lines.
 *
 * The rule these follow: a helper returns a plain value, and the template's
 * {{ }} escapes it. So href="{{ bfm_url($link) }}" is escaped exactly once.
 */

if (!function_exists('bfm_e'))
	{
	/**
	 * Escape for HTML text and attribute values. What {{ }} compiles to.
	 *
	 * null prints nothing; scalars print as themselves; an object prints only
	 * if it has __toString(). An array or other object throws: a template that
	 * prints an array has a bug, and showing the word "Array" would hide it.
	 */
	function bfm_e(mixed $value): string
		{
		if ($value === null)
			{
			return '';
			}

		if (is_bool($value))
			{
			return $value ? '1' : '';
			}

		if (is_int($value) || is_float($value))
			{
			return (string) $value;
			}

		if (is_string($value))
			{
			return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
			}

		if (is_object($value) && method_exists($value, '__toString'))
			{
			return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
			}

		throw new \Bfm\Core\Template\TemplateError(
			'A template tried to print a value of type ' . get_debug_type($value) . '; only text and numbers can be printed.'
		);
		}
	}

if (!function_exists('bfm_attr'))
	{
	/**
	 * Same escaping as bfm_e(), named for use inside plain <?php ?> blocks
	 * that build attribute values. In {{ }} there is no need for it.
	 */
	function bfm_attr(mixed $value): string
		{
		return bfm_e($value);
		}
	}

if (!function_exists('bfm_url'))
	{
	/**
	 * A URL that is safe to put in href or src. Returns the URL unchanged when
	 * it is relative or uses http, https, mailto or tel; returns "#" otherwise.
	 * Escaping still happens in {{ }}.
	 *
	 * Browsers ignore spaces, tabs and line breaks inside a scheme, so
	 * "java\tscript:" still runs script. The scheme check therefore removes
	 * those (and any control character) before it looks.
	 */
	function bfm_url(?string $url): string
		{
		if ($url === null || $url === '')
			{
			return '';
			}

		$probe = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $url) ?? '');
		$colon = strpos($probe, ':');

		if ($colon === false)
			{
			return $url;
			}

		// A colon after the first /, ? or # is part of a path or query, not a scheme.
		$first = strcspn($probe, '/?#');
		if ($first < $colon)
			{
			return $url;
			}

		$scheme = substr($probe, 0, $colon);

		return in_array($scheme, ['http', 'https', 'mailto', 'tel'], true) ? $url : '#';
		}
	}

if (!function_exists('bfm_json'))
	{
	/**
	 * Data for a data-* attribute: data-config="{{ bfm_json($settings) }}".
	 * The HEX flags leave no < > & ' " inside strings; {{ }} then escapes the
	 * structural quotes for the attribute.
	 */
	function bfm_json(mixed $value): string
		{
		return json_encode(
			$value,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
		}
	}

if (!function_exists('bfm_access_tab'))
	{
	/**
	 * An Access page's name and icon from its $tab, as the Access menu shows
	 * them (admin/groups.tpl): for the Menu button there and for the page's
	 * title in the "side" arrangement (LOOK Part 3).
	 *
	 * @return array{icon:string, words:string}
	 */
	function bfm_access_tab(string $tab, bool $canRoles): array
		{
		$tabs = [
			'people'          => ['people', 'People'],
			'roles'           => ['person-gear', 'Roles and Limits'],
			'access'          => ['question-circle', $canRoles ? 'Who can do what' : 'What I can do'],
			'projects'        => ['kanban', 'All ' . bfm_label('project', true, true)],
			'settings'        => ['gear', 'General'],
			'look'            => ['palette', 'Look'],
			'logins'          => ['laptop', 'Logins'],
			'files'           => ['file-earmark', bfm_label('file', true)],
			'file-kinds'      => ['files', 'File kinds'], // word: kinds of computer file
			'mail'            => ['envelope', 'Mail'],
			'search'          => ['search', 'Search'],
			'words'           => ['fonts', 'Words'],
			'module-settings' => ['sliders', 'Module settings'],
			'modules'         => ['puzzle', 'Modules'],
			'updates'         => ['arrow-repeat', 'Updates'],
			'log'             => ['journal-text', 'Site log'],
			];
		[$icon, $words] = $tabs[$tab] ?? ['shield-lock', 'Access'];

		return ['icon' => $icon, 'words' => $words];
		}
	}

if (!function_exists('bfm_access_count'))
	{
	/**
	 * How many Access pages the person's menu lists (LOOK Part 6a): one for
	 * each link admin/groups.tpl draws from the same answers. A page added
	 * there is added here; template-selftest counts the links.
	 */
	function bfm_access_count(bool $people, bool $roles, bool $settings, bool $look, bool $modules, bool $moduleSettings, bool $updates, bool $log): int
		{
		// Who can do what (or What I can do) and All {projects} are everyone's; settings.manage opens seven pages.
		return 2 + (int) $people + (int) $roles + 7 * (int) $settings + (int) $look
			+ (int) $modules + (int) $moduleSettings + (int) $updates + (int) $log;
		}
	}

if (!function_exists('bfm_due_soon'))
	{
	/**
	 * When the side menu's "Next due" is (LOOK Part 6a), in the viewer's day
	 * and time: "today", "tomorrow, 3:00 PM", "Sat Jan 9"; the year only when
	 * it is not this one.
	 *
	 * @param array{day:string, time:?string, moment:int, overdue:bool} $due ItemDates::view()'s answer
	 * @param string $today the viewer's day
	 */
	function bfm_due_soon(array $due, string $today): string
		{
		$utc  = new \DateTimeZone('UTC');
		$day  = new \DateTimeImmutable($due['day'], $utc);
		$now  = new \DateTimeImmutable($today, $utc);
		$text = match ($due['day'])
			{
			$today                                 => 'today',
			$now->modify('+1 day')->format('Y-m-d') => 'tomorrow',
			default                                => $day->format($day->format('Y') === $now->format('Y') ? 'D M j' : 'D M j, Y'),
			};

		return $due['time'] === null ? $text : $text . ', ' . (new \DateTimeImmutable($due['time'], $utc))->format('g:i A');
		}
	}

if (!function_exists('bfm_initials'))
	{
	/**
	 * A person's initials for the round mark beside their name (LOOK Part
	 * 6a): the first letter or figure of the first word and of the last, in
	 * capitals. '' for a name with neither.
	 */
	function bfm_initials(string $name): string
		{
		preg_match_all('/(?<![\p{L}\p{N}\p{M}\'\x{2019}])[\p{L}\p{N}]\p{M}*/u', $name, $m);
		$first = $m[0] ?? [];

		return mb_strtoupper(match (count($first))
			{
			0       => '',
			1       => $first[0],
			default => $first[0] . $first[count($first) - 1],
			}, 'UTF-8');
		}
	}

if (!function_exists('bfm_split_title'))
	{
	/**
	 * A module's site page begins with its own <h1> (module-page.tpl). In the
	 * "side" arrangement a page's title stands above its box, so it is taken
	 * off here and drawn by title.tpl (LOOK Part 6e).
	 *
	 * @return array{words:string, rest:string}|null the title as plain words and the markup after it; null: it does not begin with one
	 */
	function bfm_split_title(?string $html): ?array
		{
		if ($html === null || preg_match('~\A\s*<h1(?:\s[^>]*)?>(.*?)</h1>~s', $html, $m) !== 1)
			{
			return null;
			}

		$words = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

		return $words === '' ? null : ['words' => $words, 'rest' => substr($html, strlen($m[0]))];
		}
	}

if (!function_exists('bfm_title_numbers'))
	{
	/**
	 * The numbers beside a title (LOOK Part 5), as title-numbers.tpl draws
	 * them: a 0 is left out, and each leads to its list. On a project's pages
	 * that is its item list, only those shown; on the Projects page, a heading
	 * of "Due for you".
	 *
	 * @param array{overdue:int, week:int, done:int, total:int}|null $n null: none to show
	 * @param ?string $project the project's address, or null on the Projects page
	 * @param string  $week    the Projects page's heading for "due this week"
	 * @return list<array{words:string, href:string, late:bool}>
	 */
	function bfm_title_numbers(?array $n, ?string $project, string $week = ''): array
		{
		$out = [];

		if (($n['overdue'] ?? 0) > 0)
			{
			$out[] = ['words' => $n['overdue'] . ' overdue', 'href' => $project === null ? '#due-overdue' : $project . '?due=overdue&sort=due#items', 'late' => true];
			}

		if (($n['week'] ?? 0) > 0)
			{
			$out[] = ['words' => $n['week'] . ' due this week', 'href' => $project === null ? $week : $project . '?due=week&sort=due#items', 'late' => false];
			}

		if (($n['done'] ?? 0) > 0)
			{
			$out[] = ['words' => $n['done'] . ' of ' . $n['total'] . ' done', 'href' => $project . '?finished=1#items', 'late' => false];
			}

		return $out;
		}
	}

// ---------------------------------------------------------------------------
// The records a named point carries (M1 Part 6 step 14). @plugins hands a
// point exactly the fields core/Modules/SheetHostBfm.php's VARIABLES lists,
// each a single value; ModulePoints refuses anything else, so these build
// them from what a page already has. Yes/no fields are 1 or 0, as module
// settings are.
// ---------------------------------------------------------------------------

if (!function_exists('bfm_point_project'))
	{
	/**
	 * `project` from a project page's $head (ProjectService::head() or
	 * projects_head_from()): id, name, kind (a module's project kind, or
	 * null), archived (itself or with a project above).
	 *
	 * @param array<string,mixed> $head
	 * @return array{id:int, name:string, kind:?string, archived:int}
	 */
	function bfm_point_project(array $head): array
		{
		return [
			'id'       => (int) $head['id'],
			'name'     => (string) $head['name'],
			'kind'     => isset($head['kind']) ? (string) $head['kind'] : null,
			'archived' => !empty($head['archived']) ? 1 : 0,
			];
		}
	}

if (!function_exists('bfm_point_item'))
	{
	/**
	 * `item` from ItemService::show(): its level by the project's name for
	 * it, and its due date as stored: due_on a day (no time, no zone) or
	 * due_at a moment in UTC, never both (ItemDates).
	 *
	 * @param array<string,mixed> $i
	 * @return array{id:int, title:string, level:string, due_on:?string, due_at:?string, done:int}
	 */
	function bfm_point_item(array $i): array
		{
		$due = is_array($i['due'] ?? null) ? $i['due'] : null;

		return [
			'id'     => (int) $i['id'],
			'title'  => (string) $i['title'],
			'level'  => (string) ($i['levelName'] ?? ''),
			'due_on' => $due !== null && $due['time'] === null ? (string) $due['day'] : null,
			'due_at' => $due !== null && $due['time'] !== null ? gmdate('Y-m-d H:i:s', (int) $due['moment']) : null,
			'done'   => ($i['completedAt'] ?? null) !== null ? 1 : 0,
			];
		}
	}

if (!function_exists('bfm_point_person'))
	{
	/**
	 * `person` for person.details: the id and name the person's page shows,
	 * nothing else about them.
	 *
	 * @param array<string,mixed> $person
	 * @return array{id:int, name:string}
	 */
	function bfm_point_person(array $person): array
		{
		return ['id' => (int) $person['id'], 'name' => (string) $person['name']];
		}
	}

if (!function_exists('bfm_label'))
	{
	/**
	 * The word the site prints for one of its own things (M1 Part 14 step
	 * 24b; P14-Q1, Q2, Q4 A): project, item, member, discussion, file,
	 * folder or comment.
	 *
	 *   bfm_label('project')                    Project   (a heading)
	 *   bfm_label('project', true)              Projects
	 *   bfm_label('project', true, true)        projects  (mid-sentence)
	 *   bfm_label('item', false, true, $row)    the word for $row's project
	 *   bfm_label('project', false, true, 0)    the account's own word, never a kind's
	 *
	 * $project: a project id, or a project's row or head (its `kind`, else its
	 * `id`). Without one, the page's project when the page is about one
	 * (ProjectService::head()), else the account's word. 0
	 * (Words::ACCOUNT) asks for the account's own word whatever the page:
	 * a "Plain project" choice on a Course's page, a permission's label
	 * (M1 Part 14 step 24f; 24e reading 2). Never add "s" to the
	 * result, and never put "a" or "an" directly before it (P14-Q3 A).
	 *
	 * Core\Words\Words decides; with none built (the installer, a test with
	 * no container) it is core's word. An unknown key throws: it is a fault
	 * in the template, not something to print.
	 *
	 * @param int|array<string,mixed>|null $project
	 */
	function bfm_label(string $key, bool $plural = false, bool $mid = false, int|array|null $project = null): string
		{
		$words = \Bfm\Core\Words\Words::active();

		return $words === null
			? \Bfm\Core\Words\Words::coreWord($key, $plural, $mid)
			: $words->word($key, $plural, $mid, $project);
		}
	}

if (!function_exists('bfm_mid'))
	{
	/**
	 * The mid-sentence form of a stored name that is not one of the seven
	 * words: a project's level name ("Task list"), a kind's label (M1 Part 14
	 * step 24e; P14-Q2 A). Lowers the first letter only, and only when the
	 * second is already lower case, so "UK office" stays. Use it where a
	 * template would have called strtolower(); as with bfm_label(), never put
	 * "a" or "an" directly before it (P14-Q3 A).
	 */
	function bfm_mid(string $word): string
		{
		return \Bfm\Core\Words\Words::mid($word);
		}
	}

if (!function_exists('bfm_asset'))
	{
	/**
	 * The address of one of core's own files in the default theme's public
	 * folder, with its version mark (U1 Part 0a; M3 decision 1):
	 * <script src="{{ bfm_asset($base, 'js/files.js') }}" defer>. See ThemeAssets::asset().
	 */
	function bfm_asset(string $base, string $path): string
		{
		return \Bfm\Core\Template\ThemeAssets::asset($base, $path);
		}
	}

if (!function_exists('bfm_thing_icon'))
	{
	/**
	 * The icon for a feed or notification line (M3 Part 5d): @icon(bfm_thing_icon($l['action'])).
	 * See Icons::forThing().
	 */
	function bfm_thing_icon(string $action, string $thing = ''): string
		{
		return \Bfm\Core\Template\Icons::forThing($action, $thing);
		}
	}
