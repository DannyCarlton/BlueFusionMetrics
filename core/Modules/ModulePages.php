<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Modules\Import\ImportRecords;
use Bfm\Core\Modules\Import\ImportRefused;
use Bfm\Core\Modules\Verbs\ForPerson;
use Bfm\Core\Modules\Verbs\Opens;
use Bfm\Core\Modules\Verbs\SelfReported;
use Bfm\Core\Modules\Verbs\VerbContext;
use Bfm\Core\Modules\Verbs\VerbRefused;
use Bfm\Core\Modules\Verbs\VerbRun;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Projects\ProjectService;

/**
 * A module's own pages (M1-BUILDPLAN.md section 6; M1 Part 6 step 14, with
 * P-6 A, P-7 A, P6-Q3 A and P6 corrections 6 to 8), and what their forms
 * post (M1 Part 9 step 18c, P9-Q1 A) and how it is saved (M1 Part 10 step
 * 19b, P10-Q1 A, P10-Q2 A). What the module page functions get, through
 * Deps::modulePages(). Every check is made here; ModuleSave writes.
 *
 * ---------------------------------------------------------------------------
 * HOW AN ADDRESS REACHES A PAGE (correction 6)
 * ---------------------------------------------------------------------------
 * The route table is built before the account is known, so it cannot list
 * each module's pages. core/routes.php registers four fallback addresses,
 * tried only when no core address matches (any method), and index.php lets
 * them match only for a module drawn for this account (Router::fallback,
 * acceptFallback). So an unknown word still answers 404 to everyone, a
 * module that is off answers 404, and no module address can hide a core one.
 *
 *   /<id>                         site page, path ""
 *   /<id>/<path>                  site page
 *   /projects/<n>/<id>            project page, path ""
 *   /projects/<n>/<id>/<path>     project page
 *
 * The same four take a POST (Router::fallbackPost, step 18c): a module's form
 * posts to the page that drew it. All eight are inside RequireLogin: no
 * module page opens without a login (P6-Q3 A). A post's request secret is
 * checked by CsrfMiddleware before any route is matched.
 *
 * ---------------------------------------------------------------------------
 * WHAT IS CHECKED ON A PAGE, IN ORDER
 * ---------------------------------------------------------------------------
 *   project page  the project is one the reader may see (ProjectService::
 *                 head, project.view), else 404 as core's project pages
 *                 answer (correction 8)
 *   both          the module is drawn for this account, and module.json's
 *                 `pages` has an entry of this kind whose path matches,
 *                 words exactly and # a whole number with no leading zero
 *                 (P-7 A: read by the sheet as $at.id), else 404
 *   project page  the page opens on this project's kind (Part 13 step 23c,
 *                 P13-Q5 A: no `kinds`, every project; else the project's
 *                 kind, as ProjectService::head gives it, is one of them;
 *                 ModuleKinds::opensOn), else 404, as a page module.json
 *                 does not name
 *   both          the reader holds the entry's permission: a site permission
 *                 for a site page, a project permission in this project for
 *                 a project page, else 403 (the page exists and the reader
 *                 may know it; as core answers a permission it lacks)
 *                 a page that declares a `row` (P9-Q5 A): its number is a
 *                 row of that table the reader may see (the host's own
 *                 scope, as every read), else 404
 *
 * Then ModulePoints::page() draws it, with the page's own address for the
 * forms it places to post back to (Part 9 step 18b, P9-Q1 A): $base and the
 * address that matched, which match() has already held to the entry's words
 * and a whole number. Reading a page writes nothing and logs nothing, as
 * core's pages.
 *
 * A page whose sheet declares a {behavior} this site performs (Part 15 step
 * 25e) comes back with 'behaviors', the JSON its script reads
 * (ModuleBehaviors::config()), and its markup drawn to work without the
 * script (ModuleBehaviors::hide()); module-page.tpl wraps the content, draws
 * the JSON after it and loads behaviors.js. Null for any other page.
 *
 * ---------------------------------------------------------------------------
 * WHAT IS CHECKED ON A POST, IN ORDER (the "regardless" list)
 * ---------------------------------------------------------------------------
 *   1. the module is on for the account, and the page is in its module.json
 *      (404); on a project page the project is seen first (404), and the page
 *      opens on its kind (404; Part 13 step 23c)
 *   2. the page's permission (403)
 *   3. the action is declared AND placed on this page (404): _action names
 *      it, _occurrence is a whole number; ModulePoints::placed()
 *   4. the reader holds the action's `allow`, in the project on a project
 *      page (403)
 *  4b. an action saying `for <person column>` (M2 Part 2 step 2b, M2-Q13 A):
 *      the reader holds the table's "see all" where the row will be (its
 *      project, on a table with a `project` column; else site-wide), 403
 *      otherwise, before any field is read. The form is not drawn for such a
 *      reader either (seesAll(), handed to ModulePoints as 'seesAll')
 *   5. the page's `row` is one the reader may see (404); a change, set or
 *      remove form always acts on it (the upload check makes the page's row
 *      the action's table); for `rows own` it is the reader's (403). On an
 *      `owned` table "may see" is OwnerRule's (Part 10 step 19c): the
 *      reader's own rows, those of people they are responsible for, every
 *      row with the table's "see all". So `rows any` there reaches exactly
 *      those (P10-Q8 A), and `rows own` only the reader's own
 *  5b. a form beside its row (Part 15 step 25d, P15-Q3 A): for an action
 *      that says `beside <column>`, _beside is a whole number and a row of
 *      the column's `one_of` table the reader may see (404); it fills
 *      <column>, never anything else posted, and check 8 holds it to a form
 *      of that action beside that same row on the page as drawn now
 *   6. remove: without _confirm, the confirm page drawn by the site
 *      (P9-Q10 A), once check 8 passes, saying where the row goes (its
 *      project's bin for the account's bin days, or removed at once when its
 *      `project` column is empty or it has none; P10-Q6 A, step 19d); with
 *      it, check 8, then the save
 *   7. every field, all at once (ModuleActions): refused, the page drawn
 *      again with every message, 422 (check 8 on that drawing); passed,
 *      check 8, then the save. With them (Part 11 step 21f): the action's
 *      `with` columns, filled from the page itself (its row, seen in 5; its
 *      project, seen in 1; the reader; P9-Q4 A), never from the form; and
 *      each `one_of ... matching` field, held to the rows whose column
 *      equals this row's (P9-Q8 A), with the same message as a choice not
 *      on the list. A form's list shows only those rows (ModulePoints)
 *   8. the posted placement (action and occurrence; for a `beside` action,
 *      action and row, Part 15 step 25d) is drawn on the page as
 *      the reader sees it now, else 404 and nothing saved (P10-Q1 A): an
 *      occurrence that is not on the page is not a form of it, and a form a
 *      sheet hides with {if} cannot be posted. For a save the page is drawn
 *      once more and the drawing thrown away (one draw a post, never on a
 *      page view); the confirm page is held to the same check
 *
 * THE SAVE (Part 10 step 19b): ModuleSave writes the row and its log line in
 * one step and the browser is sent on (303), so a reload does not save
 * twice (P9-Q1 A). An add saying `opens` (M2 Part 2 step 2a, M2-Q8 A) goes to
 * the new row's own page (Verbs\Opens::page) with "Saved.", and the answer
 * carries 'opens', that page's address, for a background post's JSON.
 * Otherwise add, change and set go back to the same page with
 * "Saved." (or "Nothing had changed.", core's word, when a change or set
 * changed nothing); remove goes to the page the page entry names in
 * `after_remove` with "Removed." (P10-Q2 A). The notice travels as ?done=,
 * as core's pages carry theirs (notice()).
 *
 * A step that needs a sheet which cannot be read shows the page's notice,
 * 500, as a GET does; the reason is in the log and on the module's row.
 *
 * THE SAME POST, SENT IN THE BACKGROUND (Part 15 step 25f, P15-Q10 A):
 * behaviors.js sends a form for a `post` action with "Accept:
 * application/json", and the page function answers JSON instead of a page
 * (module_post_answer). Nothing here changes for it: every check above, in
 * the same order, and the same save. So post() also says what a page would
 * show: 'messages' on a 422 (the form's own message, then each field's, in
 * field order; or the site's words' reasons, one each) and 'done' on a save
 * (the key of NOTICES). A 404 or 403 is thrown as for a page, and answered
 * as the site answers those.
 *
 * ---------------------------------------------------------------------------
 * A ROW'S OWN PAGE: ITS COMMENTS, FILES AND TAGS (Part 10b steps 20c, 20d;
 * P10b-Q5 A)
 * ---------------------------------------------------------------------------
 * On the page `tables.<t>.page` names for a table that takes comments,
 * files or tags, the sheet places {part comments}, {part files} and {part
 * tags}; a table with a follows table also gets the Follow button, drawn by
 * the frame (step 20d). project() and
 * post() take a $things closure from the page function: given the row's
 * kind (`<id>_<table>`), its number, its project and the parts its table
 * takes, it gives back each part's markup, core's own thread and Files
 * section worked out by core's services for the reader. The markup is
 * handed to the draw (ModulePoints::page, 'things'). A row the reader may
 * not open as a module thing (no project, the page's permission not held in
 * the row's project; ModuleThing::see) shows neither part. thing() is the
 * row as those services see it, for the page functions of
 * /projects/<p>/rows/<id>/<table>/<row>/... (core/pages/module-rows.php).
 *
 * Machinery for the page functions: no database handle comes back, only
 * the page's markup, its title, the module's name, the project header and
 * the status to send.
 */
final class ModulePages
	{
	/** After a save, by ?done= (P10-Q2 A; "same" is core's word for a change that changed nothing). */
	public const NOTICES = [
		'saved'   => 'Saved.',
		'same'    => 'Nothing had changed.',
		'removed' => 'Removed.',
		];

	/** The form's own message above the field messages, on a 422. */
	public const REFUSED = 'Nothing was saved. Check the fields marked below.';

	/** An action name, as the plan holds it. */
	private const NAME = '/\A[a-z][a-z0-9_]*\z/';

	/**
	 * {part add_members}'s name (SheetHostBfm::ADD_MEMBERS_PART, written out:
	 * reading that class before the engine is started fails, and a press may be
	 * the first thing a request does).
	 */
	private const ADD_MEMBERS = 'add_members';

	/** An occurrence: which placement of the form part, from 1. */
	private const OCCURRENCE = '/\A[1-9][0-9]{0,4}\z/';

	/**
	 * @param string $base the install's folder, '' at a host's root (BasePath::fromAppUrl)
	 */
	public function __construct(
		private readonly ModuleRegistry $registry,
		private readonly ModulePoints $points,
		private readonly Permissions $permissions,
		private readonly ProjectService $projects,
		private readonly string $base = '',
		private readonly ?ModuleActions $actions = null,
		private readonly ?ModuleForms $forms = null,
		private readonly ?ModuleSave $save = null,
		private readonly ?ModuleThing $things = null,
		// Part 16 step 26a: the sitting's key for `check`, given the module, the
		// page's path in module.json, its row and the reader (ModuleCheckKeys::key
		// for this account); null on a site without a secret key.
		private readonly ?\Closure $checkKey = null,
		// M2 Part 4 step 4c (P4-Q2 A): given the module and the log line a save
		// just wrote, runs the module's reaction to that line in this request
		// (ModuleReactionJob::runNow, services.php 'modules.reactNow'); never
		// throws. Null: reactions wait for the sweep, as before.
		private readonly ?\Closure $reactNow = null,
		// M2 Part 6 step 6c: core's record of each question import and its
		// Site-log line (importSave, importBefore). Null: no import is saved.
		private readonly ?ImportRecords $imports = null,
		// M2 Part 7 step 7a (P7-Q3 A): given a project and a permission, the
		// people {part add_members} may list there: members (their own row or
		// from a project above) holding it, each of whom a `person` field there
		// offers, by name ([{id, name}]). Null: the part throws (a host fault).
		private readonly ?\Closure $members = null,
		// M2 Part 7 (P7-Q10 A): given a person and the page's project (null on a
		// site page), their name when the reader may be shown it there
		// (PersonNames::name), for the remove confirm page of a table whose
		// `shows` is a `person` column. Null: such a row is named #<id>.
		private readonly ?\Closure $personNames = null,
	)
		{
		}

	/** Whether the page just drawn drew {part add_members}'s button (M2 Part 7 step 7a): its post's check 8. */
	private bool $membersDrawn = false;

	/** A refusal {part add_members} shows above its list when the page is drawn again after a press (422). */
	private ?string $membersError = null;

	/**
	 * One module row as core's comments, files and tags see it (Part 10b
	 * steps 20c, 20d): ModuleThing::see() (kind, id, projectId, title,
	 * closedAt, url) and path, the row page's path within the module with its
	 * number (for project()), and follows (its table has a follows table:
	 * the page shows the Follow button, step 20d).
	 *
	 * @return array{kind:string, id:int, projectId:int, title:string, closedAt:?string, url:string, path:string, follows:bool}
	 * @throws NotFound a row the reader may not open, or a table that is no module thing
	 * @throws \RuntimeException the module's sheets or table cannot be read
	 */
	public function thing(string $module, string $table, int $rowId): array
		{
		if ($this->things === null)
			{
			throw new \LogicException('ModulePages was built without ModuleThing, so it knows no module row.');
			}

		$kind = $module . '_' . $table;
		$f    = $this->things->facts($kind);

		if ($f === null)
			{
			throw new NotFound();
			}

		return $this->things->see($kind, $rowId) + ['path' => str_replace('#', (string) $rowId, $f['page']), 'follows' => $f['follows']];
		}

	/**
	 * Whether the row's own page, drawn now for the reader, places `{part
	 * $part}` (M2 Part 2 step 2f, M2-Q6 A), or, since M2 Part 3 step 3g
	 * (P3-Q2 A), its table's second page (`tables.<t>.second_page`) does. A
	 * file on a module row ('files') or on a comment on one ('comments') is
	 * sent only then, so a page that hides the part with {if} (a lesson not
	 * yet open) hides the files too, not only their list: the same "drawn
	 * again" rule a form's post is held to (check 8). Every check a GET of
	 * the page makes is made first, in its order; anything that would not
	 * draw the page (404, 403, a sheet that cannot be read) is false for that
	 * page. The drawing is thrown away and nothing is worked out for its
	 * parts ([] prints them as nothing, quietly), so no comment is marked
	 * seen and no notification read. The second page is drawn only when the
	 * row's own page does not place the part.
	 */
	public function partDrawn(string $module, string $table, int $rowId, string $part): bool
		{
		if (!in_array($part, SheetHostBfm::THING_PARTS, true))
			{
			throw new \InvalidArgumentException('A row\'s page places {part comments}, {part files} or {part tags}, not `' . $part . '`.'); // word: for developers
			}

		foreach ($this->rowPages($module, $table) as $path)
			{
			if (in_array($part, $this->partsOn($module, $table, $rowId, $path), true))
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * Where the row's own address sends a reader (M2 Part 3 step 3g, P3-Q2
	 * A): the path of the row's own page with its number, unless its table
	 * has a second page and the row's own page, drawn now for the reader,
	 * places none of the row's parts while the second page places one (a
	 * teacher on a lesson locked for her, who reads its comments on the
	 * Teach page). Every other link to the row still goes to its own page.
	 *
	 * @throws NotFound a row the reader may not open, or a table that is no module thing
	 */
	public function partsPath(string $module, string $table, int $rowId): string
		{
		$own   = $this->thing($module, $table, $rowId)['path'];
		$pages = $this->rowPages($module, $table);

		if (count($pages) < 2 || $this->partsOn($module, $table, $rowId, $pages[0]) !== []
			|| $this->partsOn($module, $table, $rowId, $pages[1]) === [])
			{
			return $own;
			}

		return str_replace('#', (string) $rowId, $pages[1]);
		}

	/**
	 * The pages a row's parts may be placed on: its table's `page`, then its
	 * `second_page` when it has one (step 3g). [] for a table that is no
	 * module thing here.
	 *
	 * @return list<string>
	 */
	private function rowPages(string $module, string $table): array
		{
		$t = $this->registry->drawnManifests()[$module]['tables'][$table] ?? null;

		if (!is_array($t) || !is_string($t['page'] ?? null))
			{
			return [];
			}

		return is_string($t['second_page'] ?? null) ? [$t['page'], $t['second_page']] : [$t['page']];
		}

	/**
	 * The row's parts ({part comments}, {part files}, {part tags}) the page
	 * at $pagePath (with #), drawn now for the reader, places; [] when the
	 * page would not be drawn for them (see partDrawn()).
	 *
	 * @return list<string>
	 */
	private function partsOn(string $module, string $table, int $rowId, string $pagePath): array
		{
		$path = str_replace('#', (string) $rowId, $pagePath);

		try
			{
			$r    = $this->thing($module, $table, $rowId);
			$head = $this->projects->head($r['projectId']);

			[$manifest, $page, $at] = $this->find($module, 'project', $path);

			if (($page['row'] ?? null) !== $table || !ModuleKinds::opensOn($page, $head['kind'] ?? null)
				|| !$this->permissions->can($page['permission'], $r['projectId']) || !$this->rowSeen($module, $page, $at, $r['projectId']))
				{
				return [];
				}
			}
		catch (NotFound | Forbidden | \RuntimeException)
			{
			return [];
			}

		$out = $this->draw('project', $r['projectId'], $module, $path, $manifest, $page, $at, $head, [], 200, []);

		if ($out['html'] === null)
			{
			return [];
			}

		return array_values(array_filter(SheetHostBfm::THING_PARTS, fn (string $part): bool => $this->points->thingDrawn($part)));
		}

	/**
	 * Of these rows of a module kind, those the reader may open, with their
	 * project, title and page (ModuleThing::shown; step 20d, a tag's pages).
	 * [] for a kind not drawn here, or one whose table cannot be read (its
	 * fault is said and counted by ModulePoints).
	 *
	 * @param list<int> $ids
	 * @return array<int, array{projectId:int, title:string, url:string}>
	 */
	public function shown(string $kind, array $ids): array
		{
		if ($this->things === null || $ids === [])
			{
			return [];
			}

		try
			{
			return $this->things->shown($kind, $ids);
			}
		catch (\RuntimeException)
			{
			return [];
			}
		}

	/**
	 * E2 6d (finding 23): whether the row's own page, drawn now for the
	 * reader, places `{part $part}` (ModuleThing::partShown): a tag's pages
	 * list a row only while its page shows its tags. False with no module
	 * machinery, or when the module cannot be read.
	 */
	public function partShown(string $kind, int $id, string $part): bool
		{
		if ($this->things === null)
			{
			return false;
			}

		try
			{
			return $this->things->partShown($kind, $id, $part);
			}
		catch (\RuntimeException)
			{
			return false;
			}
		}

	/**
	 * A module kind's words for lists (ModuleThing::label): the module's
	 * name and the row page's title. Null for a kind not drawn here.
	 *
	 * @return array{module:string, noun:string}|null
	 */
	public function label(string $kind): ?array
		{
		return $this->things?->label($kind);
		}

	/**
	 * What a page that could not be drawn says (module-page.tpl prints the
	 * same words), for the JSON answer to a background post (step 25f).
	 */
	public static function unshown(string $moduleName): string
		{
		return 'This page of ' . $moduleName . ' could not be shown. The reason is in the site\'s log for its Owners.';
		}

	/** The notice a page shows for ?done= after a save (NOTICES), or null. */
	public static function notice(?string $done): ?string
		{
		return $done !== null && isset(self::NOTICES[$done]) ? self::NOTICES[$done] : null;
		}

	/**
	 * A site page: /<id>/<path>.
	 *
	 * @return array{module:string, name:string, title:string, html:?string, head:null, status:int}
	 * @throws NotFound|Forbidden
	 */
	public function site(string $module, string $path): array
		{
		[$manifest, $page, $at] = $this->find($module, 'site', $path);

		if (!$this->permissions->can($page['permission']))
			{
			throw new Forbidden();
			}

		if (!$this->rowSeen($module, $page, $at))
			{
			return $this->frame($module, $manifest, $page, null);
			}

		return $this->draw('site', 0, $module, $path, $manifest, $page, $at, null);
		}

	/**
	 * A project page: /projects/<n>/<id>/<path>, drawn inside the project's
	 * header and tabs. $things: a row's own page's comments and files (see
	 * the header).
	 *
	 * @param (\Closure(string, int, int, list<string>):array<string,string>)|null $things
	 * @return array{module:string, name:string, title:string, html:?string, head:array<string,mixed>, status:int}
	 * @throws NotFound|Forbidden
	 */
	public function project(int $projectId, string $module, string $path, ?\Closure $things = null): array
		{
		// 404 for a project the reader may not see, before anything about the
		// module is looked at (correction 8).
		$head = $this->projects->head($projectId);

		[$manifest, $page, $at] = $this->find($module, 'project', $path);

		// Part 13 step 23c (P13-Q5 A): a page naming kinds opens only on those.
		if (!ModuleKinds::opensOn($page, $head['kind'] ?? null))
			{
			throw new NotFound();
			}

		if (!$this->permissions->can($page['permission'], $projectId))
			{
			throw new Forbidden();
			}

		if (!$this->rowSeen($module, $page, $at, $projectId))
			{
			return $this->frame($module, $manifest, $page, $head);
			}

		return $this->draw('project', $projectId, $module, $path, $manifest, $page, $at, $head, [], 200,
			$this->parts($module, $manifest, $page, $at, $things));
		}

	/**
	 * A form posted to a module's page (step 18c): the checks in the header's
	 * order, then the save and a 'redirect' (step 19b), the page drawn again
	 * with the messages, or the remove confirm page.
	 *
	 * @param string   $kind       site or project
	 * @param int      $projectId  the project in the address; 0 on a site page
	 * @param string   $action     _action as posted
	 * @param string   $occurrence _occurrence as posted
	 * @param bool     $confirm    _confirm=1 was posted (the remove confirm page's button)
	 * @param \Closure(string):?string $input one posted value by name; asked only for the action's input names
	 * @param (\Closure(string, int, int, list<string>):array<string,string>)|null $things a row's own page's
	 *        comments and files, for the page drawn again with messages (see the header)
	 * @return array{module:string, name:string, title:string, html:?string, head:?array<string,mixed>, status:int, redirect?:string,
	 *         done?:string, messages?:list<string>}
	 * @throws NotFound|Forbidden
	 */
	public function post(string $kind, int $projectId, string $module, string $path, string $action, string $occurrence, bool $confirm,
		\Closure $input, ?\Closure $things = null): array
		{
		if ($kind !== 'site' && $kind !== 'project')
			{
			throw new \LogicException('A module page is a site or a project page, not `' . $kind . '`.');
			}

		if ($this->actions === null || $this->forms === null || $this->save === null)
			{
			throw new \LogicException('ModulePages was built without ModuleActions, ModuleForms and ModuleSave, so it takes no post.');
			}

		// 1. The project (404 first, as a GET), the module and the page (404).
		$head = $kind === 'project' ? $this->projects->head($projectId) : null;

		[$manifest, $page, $at] = $this->find($module, $kind, $path);

		// Part 13 step 23c: a project page opens only on its kinds (404).
		if ($kind === 'project' && !ModuleKinds::opensOn($page, $head['kind'] ?? null))
			{
			throw new NotFound();
			}

		// 2. The page's permission (403).
		if (!$this->can($page['permission'], $kind, $projectId))
			{
			throw new Forbidden();
			}

		// 2b. M2 Part 7 step 7a (P7-Q3 A): {part add_members}'s own button, which posts no action.
		if ($action === '' && $input(ModuleForms::PART_FIELD) === self::ADD_MEMBERS)
			{
			return $this->addMembersPost($kind, $projectId, $module, $path, $manifest, $page, $at, $head, $things);
			}

		// 3. The action, declared and placed on this page (404).
		if (preg_match(self::NAME, $action) !== 1 || preg_match(self::OCCURRENCE, $occurrence) !== 1)
			{
			throw new NotFound();
			}

		$occ = (int) $occurrence;

		try
			{
			$got = $this->points->placed($module, $page['sheet'], $action);
			}
		catch (\RuntimeException)
			{
			return $this->frame($module, $manifest, $page, $head);
			}

		if ($got === null)
			{
			throw new NotFound();
			}

		$plan = $got['plan'];
		$verb = (string) ($plan['kind'] ?? '');

		// 4. The action's own permission, in the project on a project page (403).
		if (!$this->can((string) ($plan['allow'] ?? ''), $kind, $projectId))
			{
			throw new Forbidden();
			}

		// 4b. M2 Part 2 step 2b: a row made for another person, only by someone who sees every row (403).
		if (ForPerson::column($plan) !== null)
			{
			try
				{
				$sees = $this->seesAll($module, (string) $plan['table'], (array) $got['words'], $kind, $projectId);
				}
			catch (\RuntimeException)
				{
				return $this->frame($module, $manifest, $page, $head);
				}

			if (!$sees)
				{
				throw new Forbidden();
				}
			}

		// 5. The page's row: seen by the reader (404); the reader's for rows own (403).
		$row     = null;
		$acts    = in_array($verb, ['change', 'set', 'remove'], true);
		$shows   = $got['words'][(string) $plan['table']]['shows'] ?? null;
		$columns = [];

		if ($acts && ($page['row'] ?? null) !== $plan['table'])
			{
			// The upload check places these only on a page whose row is the
			// action's table; anything else is not this page's form.
			throw new NotFound();
			}

		// A remove's confirm page says where the row goes (P10-Q6 A, step
		// 19d): its project's bin when its `project` column is filled. On a
		// project page the page's row must also be that project's (M1 Part 18
		// step 28b): otherwise a person allowed to change rows here could
		// change, set or remove a row of another project they may only see.
		$projectColumn = null;

		if ($verb === 'remove' || ($kind === 'project' && ($page['row'] ?? null) !== null))
			{
			try
				{
				$found = array_search('project', $this->points->target($module, (string) ($page['row'] ?? $plan['table']))['columns'], true);
				}
			catch (\RuntimeException)
				{
				return $this->frame($module, $manifest, $page, $head);
				}

			$projectColumn = is_string($found) ? $found : null;
			}

		if (($page['row'] ?? null) !== null)
			{
			if ($verb === 'remove' && is_string($shows) && $shows !== '')
				{
				$columns[] = $shows;
				}

			if ($projectColumn !== null)
				{
				$columns[] = $projectColumn;
				}

			if (($plan['rows'] ?? null) === 'own')
				{
				$columns[] = 'person_id';
				}

			// Step 21f: a change or set narrows a `matching` list by the row's
			// own value of a column it does not write.
			if ($acts)
				{
				foreach ((array) ($plan['fields'] ?? []) as $field)
					{
					$m = $field['rules']['matching'] ?? null;

					if (is_string($m) && $m !== '' && !isset($plan['fields'][$m]) && !isset($plan['with'][$m]))
						{
						$columns[] = $m;
						}
					}
				}

			$row = $this->points->row($module, (string) $page['row'], (int) $at, $columns);

			if ($row === false)
				{
				return $this->frame($module, $manifest, $page, $head);
				}

			if ($row === null || ($kind === 'project' && $projectColumn !== null && (int) ($row[$projectColumn] ?? 0) !== $projectId))
				{
				throw new NotFound();
				}

			if (($plan['rows'] ?? null) === 'own' && (int) ($row['person_id'] ?? 0) !== $this->readerId())
				{
				throw new Forbidden();
				}
			}

		// 5b. A form beside its row (Part 15 step 25d, P15-Q3 A): the row it
		// carried is one the reader may see (404), and check 8 holds the post to
		// a form of this action beside that row on the page as drawn now.
		$besideId = null;
		// M2 Part 7 step 7b (P7-Q4 A): `for <person column> from <beside column>`, the owner of the row beside.
		$forFrom  = [];
		$fromCol  = ForPerson::from($plan);

		if (isset($plan['beside']))
			{
			$sent = $input(ModuleForms::BESIDE_FIELD);

			if (!is_string($sent) || preg_match('/\A[1-9][0-9]{0,17}\z/', $sent) !== 1)
				{
				throw new NotFound();
				}

			$besideId = (int) $sent;
			$seen     = $this->points->row($module, (string) $plan['beside']['table'], $besideId, $fromCol === null ? [] : ['person_id']);

			if ($seen === false)
				{
				return $this->frame($module, $manifest, $page, $head);
				}

			if ($seen === null)
				{
				throw new NotFound();
				}

			if ($fromCol !== null)
				{
				$owner = (int) ($seen['person_id'] ?? 0);

				if ($owner < 1)
					{
					throw new \LogicException('`for ... from ' . $fromCol . '` sits beside a row of `' . (string) $plan['beside']['table']
						. '` with no owner (an owned table is refused at upload otherwise).');
					}

				$forFrom[(string) ForPerson::column($plan)] = $owner;
				}
			}
		elseif ($fromCol !== null)
			{
			throw new \LogicException('`for ... from ' . $fromCol . '` on an action that says no `beside` (refused at upload).');
			}

		// 6. Remove: the confirm page, then the removal; each only for a form
		// the page draws now (8).
		if ($verb === 'remove')
			{
			$shown = $this->shownNow($kind, $projectId, $module, $path, $manifest, $page, $at, $head, $action, $occ);

			if ($shown !== null)
				{
				return $shown;
				}

			if (!$confirm)
				{
				$name = is_string($shows) && isset($row[$shows]) && (string) $row[$shows] !== '' ? (string) $row[$shows] : '#' . (int) $at;

				// M2 Part 7 (P7-Q10 A): a `person` column names the row by that person's name, when the reader may be shown it.
				if (is_string($shows) && $this->showsPerson($module, (string) $plan['table'], $shows))
					{
					$person = (int) ($row[$shows] ?? 0);
					$named  = $person > 0 && $this->personNames !== null
						? ($this->personNames)($person, $kind === 'project' ? $projectId : null) : null;
					$name   = is_string($named) && $named !== '' ? $named : '#' . (int) $at;
					}

				$bin  = $projectColumn !== null && (int) ($row[$projectColumn] ?? 0) > 0 ? $this->projects->binDays() : null;

				return [
					'module' => $module,
					'name'   => (string) $manifest['name'],
					'title'  => 'Remove: ' . (string) $page['title'],
					'html'   => $this->forms->confirm($module, $plan, $kind, $occ, $this->address($kind, $projectId, $module, $path), $name,
						$bin),
					'head'   => $head,
					'status' => 200,
					];
				}

			$after = $page['after_remove'] ?? null;

			if (!is_string($after) || $after === '')
				{
				throw new \LogicException('The page `' . $page['path'] . '` places a remove form and names no `after_remove` (refused at upload).');
				}

			return $this->write($kind, $projectId, $module, $after, $manifest, $page, $head, $plan, $shows, (int) $at, []);
			}

		// 7. Every field, all at once; the `with` columns from the page (step
		// 21f, P9-Q4 A: its row, seen in 5; its project, seen in 1; the reader),
		// never from the form; then `matching` (P9-Q8 A) against those values.
		$checked = $this->actions->check($plan, (array) $got['words'], $kind, $kind === 'project' ? $projectId : null, $this->readerZone(),
			$input, fn (string $table, int $id): bool => $this->listed($module, $table, $id, $kind, $projectId),
			$kind === 'project' ? fn (int $chosen): bool => $this->can((string) ($plan['allow'] ?? ''), 'project', $chosen) : null);

		$reader   = $this->readerId();
		$fromPage = ModuleActions::pageValues($plan, [
			'$at.id'      => ($page['row'] ?? null) !== null && is_array($row) ? (int) $at : null,
			'$project.id' => $kind === 'project' ? $projectId : null,
			'$reader.id'  => $reader > 0 ? $reader : null,
			]) + ModuleActions::besideValues($plan, $besideId) + $forFrom;
		$values   = $checked['values'] + $fromPage;
		$errors   = $checked['errors'] + ModuleActions::matching($plan, (array) $got['words'], $values, is_array($row) ? $row : [],
			$checked['errors'], fn (string $table, int $id, string $column, mixed $value): bool
				=> $this->listed($module, $table, $id, $kind, $projectId, [$column => $value]));

		// M2 Part 3 step 3h (P3-Q3 A): a `no_loop` field may not lead back to the row it is saved on.
		if ($acts && $at !== null)
			{
			$errors += $this->loops($module, $plan, (array) $got['words'], $values, (int) $at, $errors);
			}

		if ($errors !== [])
			{
			return ['messages' => array_merge([self::REFUSED], array_values($errors))]
				+ $this->again($kind, $projectId, $module, $path, $manifest, $page, $at, $head, ['action' => $action, 'occurrence' => $occ,
				'beside' => $besideId, 'values' => $checked['shown'], 'errors' => $errors, 'error' => self::REFUSED], 422,
				$kind === 'project' ? $this->parts($module, $manifest, $page, $at, $things) : null);
			}

		// 8. The form is on the page as the reader sees it now (beside the same
		// row, for a `beside` action); then the save.
		$shown = $this->shownNow($kind, $projectId, $module, $path, $manifest, $page, $at, $head, $action, $occ, $besideId);

		if ($shown !== null)
			{
			return $shown;
			}

		// 9. The site's words on the action (Part 12 step 22d), judged inside
		// the save with the row locked; a refusal draws the form again with
		// the reasons, nothing written.
		try
			{
			return $this->write($kind, $projectId, $module, $path, $manifest, $page, $head, $plan, $shows, $acts ? (int) $at : null,
				$values, $got);
			}
		catch (VerbRefused $e)
			{
			// M2 Part 7 step 7a (P7-Q5 A): `once` names its columns by their labels in module.json.
			$reasons = $e instanceof Verbs\OnceTaken
				? [Verbs\Once::reason(Verbs\Once::labels((array) ($manifest['tables'] ?? []), $e->table, $e->columns))]
				: array_values(array_map('strval', $e->reasons));

			return ['messages' => $reasons]
				+ $this->again($kind, $projectId, $module, $path, $manifest, $page, $at, $head, ['action' => $action, 'occurrence' => $occ,
				'beside' => $besideId, 'values' => $checked['shown'], 'errors' => [], 'error' => implode(' ', $reasons)], 422,
				$kind === 'project' ? $this->parts($module, $manifest, $page, $at, $things) : null);
			}
		}

	/**
	 * The entry of `pages` an address names, and its number: [entry, number
	 * or null], or null. Words must be equal; # takes a whole number of 1 to
	 * 18 digits with no leading zero, so one page has one address.
	 *
	 * @param list<array{path:string,sheet:string,kind:string,permission:string,title:string,row?:?string}> $pages
	 * @return array{0:array{path:string,sheet:string,kind:string,permission:string,title:string,row?:?string},1:?int}|null
	 */
	public static function match(array $pages, string $kind, string $path): ?array
		{
		$got = $path === '' ? [] : explode('/', $path);

		foreach ($pages as $page)
			{
			if ($page['kind'] !== $kind)
				{
				continue;
				}

			$want = $page['path'] === '' ? [] : explode('/', $page['path']);

			if (count($want) !== count($got))
				{
				continue;
				}

			$at = null;
			$ok = true;

			foreach ($want as $n => $word)
				{
				if ($word === '#')
					{
					if (preg_match('/\A[1-9][0-9]{0,17}\z/', $got[$n]) !== 1)
						{
						$ok = false;
						break;
						}

					$at = (int) $got[$n];
					}
				elseif ($word !== $got[$n])
					{
					$ok = false;
					break;
					}
				}

			if ($ok)
				{
				return [$page, $at];
				}
			}

		return null;
		}

	// ----------------------------------------------------------- internals

	/**
	 * The module drawn for this account and its page for this address.
	 *
	 * @return array{0:array<string,mixed>,1:array{path:string,sheet:string,kind:string,permission:string,title:string,row?:?string},2:?int}
	 * @throws NotFound
	 */
	private function find(string $module, string $kind, string $path): array
		{
		$manifest = $this->registry->drawnManifests()[$module] ?? null;

		if ($manifest === null)
			{
			throw new NotFound();
			}

		$found = self::match($manifest['pages'] ?? [], $kind, $path);

		if ($found === null)
			{
			throw new NotFound();
			}

		return [$manifest, $found[0], $found[1]];
		}

	/**
	 * Whether a `one_of` value names a row the form's list could hold: one the
	 * reader may see (and, with $match, whose column equals it); on a project
	 * page, of a table with a `project` column, that project's (M1 Part 18,
	 * P18-Q6 A), as ModulePoints::rows() draws the list.
	 *
	 * @param array<string,mixed>|null $match
	 */
	private function listed(string $module, string $table, int $id, string $kind, int $projectId, ?array $match = null): bool
		{
		$column = null;

		if ($kind === 'project')
			{
			try
				{
				$found = array_search('project', $this->points->target($module, $table)['columns'], true);
				}
			catch (\RuntimeException)
				{
				return false;
				}

			$column = is_string($found) ? $found : null;
			}

		$row = $this->points->row($module, $table, $id, $column === null ? [] : [$column], $match);

		return is_array($row) && ($column === null || (int) ($row[$column] ?? 0) === $projectId);
		}

	/**
	 * A page with a `row`: whether its number is a row the reader may see.
	 * True for a page without one. False when the row could not be read (the
	 * caller shows the notice, 500). On a project page ($projectId > 0) a row
	 * whose table has a `project` column must be that project's (M1 Part 18
	 * step 28b), as module_row_require() holds the row's own address to it.
	 *
	 * @param array<string,mixed> $page
	 * @throws NotFound for a row the reader may not see (P9-Q5 A), or of another project
	 */
	private function rowSeen(string $module, array $page, ?int $at, int $projectId = 0): bool
		{
		$table = $page['row'] ?? null;

		if ($table === null)
			{
			return true;
			}

		$column = null;

		if ($projectId > 0)
			{
			try
				{
				$found = array_search('project', $this->points->target($module, (string) $table)['columns'], true);
				}
			catch (\RuntimeException)
				{
				return false;
				}

			$column = is_string($found) ? $found : null;
			}

		$row = $at === null ? null : $this->points->row($module, (string) $table, $at, $column === null ? [] : [$column]);

		if ($row === false)
			{
			return false;
			}

		if ($row === null || ($column !== null && (int) ($row[$column] ?? 0) !== $projectId))
			{
			throw new NotFound();
			}

		return true;
		}

	/**
	 * The page drawn, with what was posted handed to its form.
	 *
	 * @param array<string,mixed>      $manifest
	 * @param array<string,mixed>      $page
	 * @param array<string,mixed>|null $head
	 * @param array<string,mixed>      $posted
	 * @param array<string,string>|null $things a row's own page's parts, worked out (parts()); null: none handed
	 * @return array{module:string, name:string, title:string, html:?string, head:?array<string,mixed>, status:int}
	 */
	private function draw(string $kind, int $projectId, string $module, string $path, array $manifest, array $page, ?int $at,
		?array $head, array $posted = [], int $status = 200, ?array $things = null): array
		{
		$records = ['at' => ['id' => $at]];

		if ($kind === 'project')
			{
			// The one place the `project` record is built (the templates use it too).
			require_once dirname(__DIR__) . '/Template/helpers.php';

			$records = ['project' => bfm_point_project((array) $head)] + $records;
			}

		// Step 21f: a page with a `row` is drawn only once its row is seen
		// (rowSeen(), or check 5 on a post), so its forms may take $at.id.
		// M1 Part 18 (P18-Q6 A, Q7 A): the page's project narrows its `one_of`
		// lists, and a form whose `allow` the reader does not hold draws nothing.
		$form = ['url' => $this->address($kind, $projectId, $module, $path), 'row' => ($page['row'] ?? null) !== null,
			'project' => $kind === 'project' ? $projectId : 0,
			'may' => fn (string $permission): bool => $permission !== '' && $this->can($permission, $kind, $projectId),
			// M2 Part 2 step 2b: a `for` form only for a reader who sees every row of its table.
			'seesAll' => fn (string $table, array $words): bool => $this->seesAll($module, $table, $words, $kind, $projectId)];

		if ($posted !== [])
			{
			$form['posted'] = $posted;
			}

		if ($things !== null)
			{
			$form['things'] = $things;
			}

		// M2 Part 3 step 3g (P3-Q2 A): {part link}, the page's `link`, for a reader the page it goes to lets in.
		$form['link'] = fn (): string => $this->link($kind, $projectId, $module, $page, $at, $head);

		// M2 Part 5 step 5b: {part quiz_check}, the writing checks for the page's quiz, worked out only if the page places it.
		$form['quiz_check'] = fn (): string => $this->quizCheck($module, $manifest, $page, $at);

		// M2 Part 6 step 6a: {part import}, the "Import questions" link, for a reader who may import into the page's quiz.
		$form['import'] = fn (): string => $this->importLink($kind, $projectId, $module, $manifest, $page, $at);

		// M2 Part 7 step 7a (P7-Q3 A): {part add_members}, the members without a row and one button, for a reader who may add them.
		$this->membersDrawn  = false;
		$form['add_members'] = fn (): string => $this->addMembersPart($kind, $projectId, $module, $manifest, (string) $form['url'],
			is_string($head['kind'] ?? null) ? $head['kind'] : null);

		$html = $this->points->page($module, $page['sheet'], $kind, $records, $form);

		// Part 15 step 25e: the page's behaviors as its script reads them, and the
		// page drawn to work without it (ModuleBehaviors).
		$behaviors = null;
		$config    = $html === null ? null : ModuleBehaviors::config($this->points->behaviors(), $this->checkData($module, $page, $at));

		if ($config !== null)
			{
			try
				{
				$behaviors = ModuleBehaviors::json($config);
				$html      = ModuleBehaviors::hide((string) $html, ModuleBehaviors::hiddenWithoutScript($config));
				}
			catch (\JsonException)
				{
				$behaviors = null;
				}
			}

		return [
			'module'    => $module,
			'name'      => (string) $manifest['name'],
			'title'     => (string) $page['title'],
			'html'      => $html,
			'head'      => $head,
			'status'    => $html === null ? 500 : $status,
			'mark'      => $html === null ? null : $this->mark($module, $manifest, $page, $at),
			'tabKey'    => self::tabKey($module, $page),
			'behaviors' => $behaviors,
			];
		}

	/**
	 * `{part quiz_check}` (M2 Part 5 step 5b, P5-Q1 to Q3 A): the R1-R4
	 * writing checks for the quiz this page is about. The questions naming it
	 * (module.json's `quiz_check` `questions`), in their `order`, then their
	 * choices, each read as the reader may read it (ModulePoints::rowsWhere:
	 * the host's scope, the bin and `names` chain), checked by core's
	 * QuizCheck and drawn by it. ModuleCheck step 9j holds the part to pages
	 * whose `row` is the quiz table, so anything else here is the site's own
	 * fault and throws (a host fault: the part prints nothing). Rows that
	 * cannot be read throw the same way, the fault already counted.
	 *
	 * @param array<string,mixed> $manifest
	 * @param array<string,mixed> $page
	 */
	private function quizCheck(string $module, array $manifest, array $page, ?int $at): string
		{
		$spec = $manifest['quiz_check'] ?? null;

		if (!is_array($spec) || $at === null || ($page['row'] ?? null) !== $spec['quiz'])
			{
			throw new \LogicException('{part quiz_check} is drawn only on a page about one row of module.json\'s `quiz_check` `quiz`.');
			}

		return Verbs\QuizCheck::html(Verbs\QuizCheck::check($this->quizRows($module, $spec, $at)));
		}

	/**
	 * A quiz's questions in their `order`, each with its choices, as the
	 * reader may read them (`{part quiz_check}`; M2 Part 6 step 6c, the
	 * review's block for the whole quiz after an import): what
	 * Verbs\QuizCheck::check() takes. Rows that cannot be read throw a
	 * \RuntimeException.
	 *
	 * @param array<string,mixed> $spec module.json's `quiz_check`
	 * @return list<array{title:string,choices:list<array{text:string,correct:bool}>}>
	 */
	private function quizRows(string $module, array $spec, int $at): array
		{
		$q    = $spec['questions'];
		$c    = $spec['choices'];
		$rows = $this->points->rowsWhere($module, $q['table'], $q['of'], [$at], [$q['text']], $q['order']);

		if ($rows === false)
			{
			throw new \RuntimeException('The quiz\'s questions could not be read.');
			}

		$questions = [];

		foreach ($rows as $row)
			{
			$questions[(int) $row['id']] = ['title' => (string) ($row[$q['text']] ?? ''), 'choices' => []];
			}

		foreach (array_chunk(array_keys($questions), 500) as $ids)
			{
			$choices = $this->points->rowsWhere($module, $c['table'], $c['of'], $ids, [$c['text'], $c['right']]);

			if ($choices === false)
				{
				throw new \RuntimeException('The quiz\'s choices could not be read.');
				}

			foreach ($choices as $row)
				{
				$of = (int) ($row[$c['of']] ?? 0);

				if (isset($questions[$of]))
					{
					$questions[$of]['choices'][] = ['text' => (string) ($row[$c['text']] ?? ''), 'correct' => (int) ($row[$c['right']] ?? 0) === 1];
					}
				}
			}

		return array_values($questions);
		}

	/**
	 * `{part import}` (M2 Part 6 step 6a, M2-Q11 A): a link to core's "Import
	 * questions" page for the quiz this page is about, for a reader holding the
	 * `allow` of both of module.json `import`'s add actions in the project; ''
	 * for anyone else, so nobody meets a link that answers 403. ModuleCheck
	 * step 9k holds the part to pages whose `row` is `quiz_check`'s quiz table
	 * in a module saying `import`, so anything else here throws (a host fault).
	 *
	 * @param array<string,mixed> $manifest
	 * @param array<string,mixed> $page
	 */
	private function importLink(string $kind, int $projectId, string $module, array $manifest, array $page, ?int $at): string
		{
		$spec = $manifest['import'] ?? null;
		$qc   = $manifest['quiz_check'] ?? null;

		if (!is_array($spec) || !is_array($qc) || $at === null || $kind !== 'project' || ($page['row'] ?? null) !== $qc['quiz'])
			{
			throw new \LogicException('{part import} is drawn only on a project page about one row of module.json\'s `quiz_check` `quiz`,'
				. ' in a module that says `import`.');
			}

		if (!$this->mayImport($module, $spec, $projectId))
			{
			return '';
			}

		return '<p class="module-import"><a href="' . htmlspecialchars($this->base . self::importPath($projectId, $module, $qc['quiz'], $at),
			ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">Import questions</a> <span class="import-note">from a file: your quiz JSON, a CSV, Moodle GIFT'
			. ' or Moodle XML.</span></p>';
		}

	/**
	 * Whether the reader holds, in the project, the `allow` of both of
	 * module.json `import`'s add actions (M2 Part 6 step 6a): the import's own
	 * permission, the same as adding each question and choice by hand.
	 *
	 * @param array{questions:string,choices:string} $spec
	 */
	private function mayImport(string $module, array $spec, int $projectId): bool
		{
		foreach (['questions', 'choices'] as $key)
			{
			$plan = $this->points->actionPlan($module, (string) $spec[$key]);

			if ($plan === null || !$this->can((string) ($plan['allow'] ?? ''), 'project', $projectId))
				{
				return false;
				}
			}

		return true;
		}

	/**
	 * `{part add_members}` (M2 Part 7 step 7a, P7-Q3 A): the members of the
	 * project holding module.json `add_members`' `holding` who have no row of
	 * its action's table there yet, by name, and one button adding a row for
	 * each (addMembersPost()); and those whose row is in the bin. '' for a
	 * reader not holding the action's `allow` and the table's "see all" here.
	 * ModuleCheck step 9l holds the part to project pages of a module saying
	 * `add_members`, so anything else here throws (a host fault).
	 *
	 * @param array<string,mixed> $manifest
	 */
	private function addMembersPart(string $kind, int $projectId, string $module, array $manifest, string $url, ?string $projectKind = null): string
		{
		// M2 Part 8 step 8b2 (P8-Q9 A): the entry for this project's kind. A page on a project no entry serves draws nothing.
		if (is_array($manifest['add_members'] ?? null) && $manifest['add_members'] !== [] && $kind === 'project')
			{
			$spec = ModuleManifest::addMembersFor($manifest, $projectKind);

			if ($spec === null)
				{
				return '';
				}
			}
		else
			{
			$spec = null;
			}

		if (!is_array($spec) || $kind !== 'project' || $projectId < 1 || $this->forms === null)
			{
			throw new \LogicException('{part add_members} is drawn only on a project page of a module that says `add_members`.');
			}

		$state = $this->membersState($module, $manifest, $spec, $projectId);

		if ($state === null)
			{
			return '';
			}

		$e     = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$names = static fn (array $people): string => implode(', ', array_map(static fn (array $p): string => $e((string) $p['name']), $people));
		$label = "\u{201C}" . $e($state['label']) . "\u{201D}";
		$html  = '<div class="module-add-members">';

		if ($this->membersError !== null)
			{
			$html .= '<div class="alert alert-danger" role="alert"><p>' . $e($this->membersError) . '</p></div>';
			}

		if ($state['missing'] === [])
			{
			$html .= '<p class="add-members-none">Everyone holding ' . $label . ' here is listed.</p>';
			}
		else
			{
			$html .= '<p class="add-members-list">Not listed yet, each holding ' . $label . ' here (' . count($state['missing']) . '): '
				. $names($state['missing']) . '.</p>' . $this->forms->partForm($url, self::ADD_MEMBERS, (string) $spec['says']);
			$this->membersDrawn = true;
			}

		if ($state['binned'] !== [])
			{
			$html .= '<p class="add-members-bin">Listed, but in the bin (' . count($state['binned']) . '): ' . $names($state['binned'])
				. '. Restore them from the Bin page to list them again.</p>';
			}

		return $html . '</div>';
		}

	/**
	 * Who {part add_members} lists (M2 Part 7 step 7a): null for a reader who
	 * may not add them (the action's `allow` and the table's "see all" in the
	 * project); otherwise the action's plan and table, its person column, the
	 * permission's label, the members holding it who have no row there
	 * (`missing`) and those whose every row there is in the bin (`binned`),
	 * each [{id, name}] by name. A row anyone holds counts, in the bin or not
	 * and whoever's: `once`'s own rule (the action names both columns, step
	 * 9l). Throws \RuntimeException when the module's sheets cannot be read.
	 *
	 * @param array<string,mixed>                          $manifest
	 * @param array{action:string,holding:string,says:string} $spec
	 * @return array{plan:array<string,mixed>, target:array<string,mixed>, person:string, project:string, label:string,
	 *         missing:list<array{id:int,name:string}>, binned:list<array{id:int,name:string}>}|null
	 */
	private function membersState(string $module, array $manifest, array $spec, int $projectId): ?array
		{
		if ($this->members === null || $this->save === null)
			{
			throw new \LogicException('ModulePages was built without the members list or ModuleSave, so it draws no {part add_members}.');
			}

		$plan = $this->points->actionPlan($module, (string) $spec['action']);

		if ($plan === null)
			{
			throw new \RuntimeException('The module\'s actions could not be read.');
			}

		$table = (string) $plan['table'];

		if (!$this->can((string) ($plan['allow'] ?? ''), 'project', $projectId)
			|| !$this->seesAll($module, $table, (array) ($manifest['tables'] ?? []), 'project', $projectId))
			{
			return null;
			}

		$person  = ForPerson::column($plan);
		$target  = $this->points->target($module, $table);
		$found   = array_search('project', $target['columns'], true);
		$project = is_string($found) ? $found : null;

		if ($person === null || $project === null)
			{
			throw new \LogicException('`add_members` names `' . $spec['action'] . '`, which is not of the shape step 9l accepts.');
			}

		// module.json's permissions as ModuleManifest reads them: by name.
		$named = $manifest['permissions'][(string) $spec['holding']]['label'] ?? null;
		$label = is_string($named) && $named !== '' ? $named : (string) $spec['holding'];

		$held    = $this->save->heldBy($target, $person, [$project => $projectId]);
		$missing = [];
		$binned  = [];

		foreach (($this->members)($projectId, (string) $spec['holding']) as $p)
			{
			$p = ['id' => (int) $p['id'], 'name' => (string) $p['name']];

			if (!isset($held[$p['id']]))
				{
				$missing[] = $p;
				}
			elseif ($held[$p['id']] === false)
				{
				$binned[] = $p;
				}
			}

		return ['plan' => $plan, 'target' => $target, 'person' => $person, 'project' => $project, 'label' => $label, 'missing' => $missing,
			'binned' => $binned];
		}

	/**
	 * {part add_members}'s button pressed (M2 Part 7 step 7a, P7-Q3 A), after
	 * post()'s checks 1 and 2 (the project, the module, the page and its
	 * permission). Then:
	 *
	 *   - a project page of a module saying `add_members` (404)
	 *   - the action's `allow` and its table's "see all" in the project (403)
	 *   - a page with a `row`: its row seen (as a page load)
	 *   - the page drawn now as the reader sees it, drawing the button (404)
	 *   - for each member listed as the page was drawn, the action's fields as
	 *     its `for` form would post them (the member chosen in its person
	 *     field: ModuleActions::check, the person list included), its `with`
	 *     from this page, saved by ModuleSave as the reader, each its own step
	 *     with its own log line ("... for <member>"); a member `once` finds a
	 *     row for meanwhile is passed over
	 *   - the module's reaction to the action's line, as after a page's save
	 *
	 * All saved (or passed over): back to the page, "Saved.". A member a field
	 * rule refuses: the page drawn again (422), the part saying who was not
	 * added and why; the others stay saved.
	 *
	 * @param array<string,mixed>      $manifest
	 * @param array<string,mixed>      $page
	 * @param array<string,mixed>|null $head
	 * @return array<string,mixed>
	 * @throws NotFound|Forbidden
	 */
	private function addMembersPost(string $kind, int $projectId, string $module, string $path, array $manifest, array $page, ?int $at,
		?array $head, ?\Closure $things): array
		{
		// M2 Part 8 step 8b2 (P8-Q9 A): the entry for this project's kind; none, 404.
		$spec = ModuleManifest::addMembersFor($manifest, is_string($head['kind'] ?? null) ? $head['kind'] : null);

		if ($kind !== 'project' || !is_array($spec) || $this->actions === null || $this->save === null)
			{
			throw new NotFound();
			}

		try
			{
			// The engine started, as importPage() starts it: no form part has been looked up yet.
			$plan = $this->points->ready() ? $this->points->actionPlan($module, (string) $spec['action']) : null;

			if ($plan === null)
				{
				return $this->frame($module, $manifest, $page, $head);
				}

			if (!$this->can((string) ($plan['allow'] ?? ''), 'project', $projectId)
				|| !$this->seesAll($module, (string) $plan['table'], (array) ($manifest['tables'] ?? []), 'project', $projectId))
				{
				throw new Forbidden();
				}

			if (!$this->rowSeen($module, $page, $at, $projectId))
				{
				return $this->frame($module, $manifest, $page, $head);
				}

			// Check 8: the button is on the page as the reader sees it now.
			$out = $this->draw('project', $projectId, $module, $path, $manifest, $page, $at, $head, [], 200, []);

			if ($out['html'] === null)
				{
				return $this->frame($module, $manifest, $page, $head);
				}

			if (!$this->membersDrawn)
				{
				throw new NotFound();
				}

			$state = $this->membersState($module, $manifest, $spec, $projectId);
			}
		catch (NotFound | Forbidden $e)
			{
			throw $e;
			}
		catch (\RuntimeException)
			{
			return $this->frame($module, $manifest, $page, $head);
			}

		if ($state === null)
			{
			throw new Forbidden();
			}

		$words  = (array) ($manifest['tables'] ?? []);
		$shows  = $words[(string) $plan['table']]['shows'] ?? null;
		$reader = $this->readerId();
		$actor  = $this->permissions->actorId();
		$zone   = $this->readerZone();
		$input  = ModuleForms::FIELD_PREFIX . $state['person'];
		$added  = 0;
		$failed = [];

		foreach ($state['missing'] as $p)
			{
			$id      = (string) $p['id'];
			$checked = $this->actions->check($plan, $words, 'project', $projectId, $zone,
				static fn (string $name): ?string => $name === $input ? $id : null,
				fn (string $t, int $row): bool => $this->listed($module, $t, $row, 'project', $projectId));

			if ($checked['errors'] !== [])
				{
				$failed[] = $p['name'] . ' (' . implode(' ', array_values(array_map('strval', $checked['errors']))) . ')';
				continue;
				}

			$values = $checked['values'] + ModuleActions::pageValues($plan, ['$at.id' => null, '$project.id' => $projectId,
				'$reader.id' => $reader > 0 ? $reader : null]);

			try
				{
				$this->save->save($module, $plan, $state['target'], is_string($shows) ? $shows : null, null, $values, $reader, $actor, null);
				$added++;
				}
			catch (Verbs\OnceTaken)
				{
				// Given a row meanwhile (a reaction, another press): nothing to add.
				}
			}

		if ($added > 0 && $this->reactNow !== null && is_string($plan['log'] ?? null))
			{
			($this->reactNow)($module, (string) $plan['log']);
			}

		if ($failed === [])
			{
			return [
				'module'   => $module,
				'name'     => (string) $manifest['name'],
				'title'    => (string) $page['title'],
				'html'     => null,
				'head'     => $head,
				'status'   => 303,
				'redirect' => $this->path('project', $projectId, $module, $path) . '?done=saved',
				'done'     => 'saved',
				];
			}

		$why                = 'Not added: ' . implode('; ', $failed) . '.' . ($added > 0 ? ' The others were added.' : '');
		$this->membersError = $why;

		try
			{
			return ['messages' => [$why]] + $this->draw('project', $projectId, $module, $path, $manifest, $page, $at, $head, [], 422,
				$this->parts($module, $manifest, $page, $at, $things));
			}
		finally
			{
			$this->membersError = null;
			}
		}

	/** Core's import page for one quiz row (M2 Part 6 step 6a), without the install's folder: under the row's own address. */
	public static function importPath(int $projectId, string $module, string $table, int $rowId): string
		{
		return '/projects/' . $projectId . '/rows/' . $module . '/' . $table . '/' . $rowId . '/import';
		}

	/**
	 * Core's "Import questions" page for one quiz (M2 Part 6 step 6a, M2-Q11
	 * A): what core/pages/module-import.php draws. Every check, in this order:
	 *
	 *   1. the project the reader may see (404, as every project page)
	 *   2. the module drawn for this account and saying `import`, and the
	 *      address's table its quiz table (`quiz_check` `quiz`) (404)
	 *   3. a project page of the module about that table opening on this
	 *      project's kind (the quiz's own page, which links here) (404)
	 *   4. the quiz: a row the reader may see, of this project (404)
	 *   5. that page's permission, and the `allow` of both of `import`'s add
	 *      actions in the project (403)
	 *
	 * Gives the quiz's number and title (its `shows` column), how many
	 * questions it holds now, the quiz page's address to go back to and this
	 * page's own, and (step 6b) the lengths in characters the two add actions
	 * allow a question's and a choice's text (the column's size and the
	 * field's `length`, as ModuleActions checks them), so the reader refuses
	 * by line what the save would. Rows that cannot be read throw a
	 * \RuntimeException (the page shows the module's notice, 500).
	 *
	 * @return array{module:string, name:string, title:string, head:array<string,mixed>, quiz:array{id:int,title:string}, questions:int,
	 *         back:string, action:string, project:int, lengths:array{question:array{0:int,1:int}, choice:array{0:int,1:int}}}
	 * @throws NotFound|Forbidden
	 */
	public function importPage(int $projectId, string $module, string $table, int $quizId): array
		{
		$head = $this->projects->head($projectId);

		$manifest = $this->registry->drawnManifests()[$module] ?? null;
		$spec     = is_array($manifest) ? ($manifest['import'] ?? null) : null;
		$qc       = is_array($manifest) ? ($manifest['quiz_check'] ?? null) : null;

		if (!is_array($spec) || !is_array($qc) || $table !== $qc['quiz'] || $quizId < 1)
			{
			throw new NotFound();
			}

		$quizPage = null;

		foreach ((array) $manifest['pages'] as $p)
			{
			if ($p['kind'] === 'project' && ($p['row'] ?? null) === $qc['quiz'] && ModuleKinds::opensOn($p, $head['kind'] ?? null))
				{
				$quizPage = $p;
				break;
				}
			}

		if ($quizPage === null)
			{
			throw new NotFound();
			}

		if (!$this->points->ready())
			{
			throw new \RuntimeException('The module\'s sheets could not be read.');
			}

		$shows   = $manifest['tables'][$qc['quiz']]['shows'] ?? null;
		$found   = array_search('project', $this->points->target($module, $qc['quiz'])['columns'], true);
		$project = is_string($found) ? $found : null;
		$row     = $this->points->row($module, $qc['quiz'], $quizId, array_values(array_filter([is_string($shows) ? $shows : null, $project])));

		if ($row === false)
			{
			throw new \RuntimeException('The quiz could not be read.');
			}

		if ($row === null || ($project !== null && (int) ($row[$project] ?? 0) !== $projectId))
			{
			throw new NotFound();
			}

		if (!$this->can((string) $quizPage['permission'], 'project', $projectId) || !$this->mayImport($module, $spec, $projectId))
			{
			throw new Forbidden();
			}

		$q    = $qc['questions'];
		$held = $this->points->rowsWhere($module, $q['table'], $q['of'], [$quizId], [$q['text']]);

		if ($held === false)
			{
			throw new \RuntimeException('The quiz\'s questions could not be read.');
			}

		$lengths = [];

		foreach (['question' => ['questions', $qc['questions']['text']], 'choice' => ['choices', $qc['choices']['text']]] as $what => [$key, $column])
			{
			$plan  = $this->points->actionPlan($module, (string) $spec[$key]);
			$field = is_array($plan) ? ($plan['fields'][$column] ?? null) : null;
			$size  = is_array($field) ? (int) ($field['length'] ?? 0) : 0;
			$rule  = is_array($field) ? ($field['rules']['length'] ?? null) : null;
			$lengths[$what] = [is_array($rule) ? (int) $rule[0] : 0,
				min($size > 0 ? $size : PHP_INT_MAX, is_array($rule) ? (int) $rule[1] : PHP_INT_MAX)];
			}

		return [
			'module'    => $module,
			'name'      => (string) $manifest['name'],
			'title'     => 'Import questions',
			'head'      => $head,
			'quiz'      => ['id' => $quizId, 'title' => is_string($shows) ? (string) ($row[$shows] ?? '') : ''],
			'questions' => count($held),
			'back'      => $this->address('project', $projectId, $module, str_replace('#', (string) $quizId, (string) $quizPage['path'])),
			'action'    => $this->base . self::importPath($projectId, $module, $qc['quiz'], $quizId),
			'project'   => $projectId,
			'lengths'   => $lengths,
			];
		}

	/**
	 * The quiz's questions with their choices, as the reader may read them
	 * (M2 Part 6 step 6c: the review's second block of writing checks, for
	 * the whole quiz as it would be after the import). Only after
	 * importPage() has let the reader in.
	 *
	 * @return list<array{title:string,choices:list<array{text:string,correct:bool}>}>
	 */
	public function quizQuestions(string $module, int $quizId): array
		{
		$manifest = $this->registry->drawnManifests()[$module] ?? null;
		$spec     = is_array($manifest) ? ($manifest['quiz_check'] ?? null) : null;

		if (!is_array($spec))
			{
			throw new \LogicException('`' . $module . '` says no `quiz_check`, so it has no quiz to read.');
			}

		return $this->quizRows($module, $spec, $quizId);
		}

	/**
	 * One row of a bundle's starting content (M2 Part 9 step 9b, M2-Q19 A):
	 * $action of $module, a plain add, saved in $projectId as a form of it
	 * posted on that project's page would be:
	 *
	 *   - the action's `allow` for the reader there (the Owner applying the
	 *     bundle, Lead of the project just made), else ImportRefused
	 *   - every field rule (ModuleActions::check; a `one_of` through the
	 *     reader's own scope in this project, as a form's list), then
	 *     `matching`
	 *   - its `with` from the page: $project.id, $reader.id, and $at.id, the
	 *     earlier row the content names ($atId)
	 *   - saved by ModuleSave with its own log line (P9-Q7 A)
	 *
	 * Inside the caller's step (BundleContentWriter: one project all or
	 * nothing, P9-Q2 A), so a refusal leaves nothing of that project. The
	 * module's reactions to the lines run on the minute job, not at once.
	 * BundleContent refuses at the review what this throws \LogicException
	 * for (not an add, `beside`, a verb, `for`).
	 *
	 * @param array<string,string> $posted column => the value as a form would post it
	 * @return int the new row's number
	 * @throws ImportRefused the permission or a field refused, in plain words; nothing of the row was written
	 */
	public function contentSave(int $projectId, string $module, string $action, array $posted, ?int $atId): int
		{
		if ($this->actions === null || $this->save === null)
			{
			throw new \LogicException('ModulePages was built without ModuleActions and ModuleSave, so it saves no starting content.');
			}

		// Nothing is drawn in the request that makes content, so the engine is started here (as for the Bin page).
		$plan = $this->points->ready() ? $this->points->actionPlan($module, $action) : null;

		if ($plan === null || ($plan['kind'] ?? null) !== 'add' || isset($plan['beside']) || VerbRun::says($plan)
			|| ForPerson::column($plan) !== null)
			{
			throw new \LogicException('`' . $module . '.' . $action . '` is not a plain add of a module on here (BundleContent refuses it).');
			}

		$allow = (string) ($plan['allow'] ?? '');

		if (!$this->can($allow, 'project', $projectId))
			{
			throw new ImportRefused('You do not hold `' . $allow . '` there, which `' . $module . '.' . $action . '` needs.');
			}

		$manifest = (array) ($this->registry->drawnManifests()[$module] ?? []);
		$words    = (array) ($manifest['tables'] ?? []);
		$table    = (string) $plan['table'];
		$target   = $this->points->target($module, $table);
		$shows    = $words[$table]['shows'] ?? null;
		$reader   = $this->readerId();
		$page     = ['$project.id' => $projectId, '$reader.id' => $reader > 0 ? $reader : null];

		if ($atId !== null)
			{
			$page['$at.id'] = $atId;
			}

		$in = [];

		foreach ($posted as $column => $value)
			{
			$in[ModuleForms::FIELD_PREFIX . $column] = (string) $value;
			}

		$checked = $this->actions->check($plan, $words, 'project', $projectId, $this->readerZone(),
			static fn (string $name): ?string => $in[$name] ?? null,
			fn (string $t, int $id): bool => $this->listed($module, $t, $id, 'project', $projectId));
		$values  = $checked['values'] + ModuleActions::pageValues($plan, $page);
		$errors  = $checked['errors'] + ModuleActions::matching($plan, $words, $values, [], $checked['errors'],
			fn (string $t, int $id, string $column, mixed $value): bool => $this->listed($module, $t, $id, 'project', $projectId,
			[$column => $value]));

		if ($errors !== [])
			{
			throw new ImportRefused(implode(' ', array_values($errors)));
			}

		$this->save->save($module, $plan, $target, is_string($shows) ? $shows : null, null, $values, $reader, $this->permissions->actorId(),
			null);
		$id = $this->save->addedId();

		if ($id === null || $id < 1)
			{
			throw new \LogicException('`' . $module . '.' . $action . '` added no row.');
			}

		return $id;
		}

	/**
	 * The latest import of the same file into this quiz (M2 Part 6 step 6c,
	 * "imported before"): who, when, the counts and the categories taken; or
	 * null. Only after importPage() has let the reader in.
	 *
	 * @return array{at:string, who:string, questions:int, choices:int, refused:int, skipped:int, categories:list<string>, name:string}|null
	 */
	public function importBefore(string $module, int $quizId, string $sha256): ?array
		{
		return $this->imports?->last($module, $quizId, $sha256);
		}

	/**
	 * The confirm of "Import questions" (M2 Part 6 step 6c; P6-Q5 A and the
	 * "Done either way" of M2-P6-QUESTIONS-PROPOSED.md). Every check of
	 * importPage() first, in its order (404, 403). Then, in one step, all or
	 * nothing (ModuleSave::together):
	 *
	 *   - each question through module.json `import`'s question action, as if
	 *     posted from the quiz's own page: its text and its position as the
	 *     form's fields, every field rule applying (ModuleActions::check, then
	 *     `matching`), the action's `with` values from that page ($at.id the
	 *     quiz, $project.id, $reader.id), saved by ModuleSave with its own log
	 *     line; `opens` is not followed
	 *   - each of its choices through the choice action, as if posted beside
	 *     the new question (`beside`: the new question's number), its text and
	 *     right mark as the fields, with its own log line
	 *   - core's record (question_imports) and one Site-log line,
	 *     module.questions_imported, naming the file, the quiz and the counts
	 *     (ImportRecords::add)
	 *
	 * New questions are numbered after the quiz's highest position, by one, in
	 * the order given; refused if that would pass the position field's
	 * `between` (Learning: 1000). A question a rule refuses refuses the whole
	 * import: nothing is written, and ImportRefused says which question and
	 * why. After the commit, the module's reactions to the two lines run as
	 * after a page's save.
	 *
	 * @param list<array{where:string, text:string, choices:list<array{text:string,right:bool}>}> $questions in the order they come in
	 * @param array{sha256:string, name:string, refused:int, skipped:int, categories:list<string>} $file
	 * @return array{questions:int, choices:int, first:int, last:int}
	 * @throws NotFound|Forbidden as importPage()
	 * @throws ImportRefused      a question or choice a rule refuses, or positions past the limit; nothing was written
	 */
	public function importSave(int $projectId, string $module, string $table, int $quizId, array $questions, array $file): array
		{
		if ($this->actions === null || $this->save === null || $this->imports === null)
			{
			throw new \LogicException('ModulePages was built without ModuleActions, ModuleSave and ImportRecords, so it saves no import.');
			}

		$imp      = $this->importPage($projectId, $module, $table, $quizId);
		$manifest = (array) $this->registry->drawnManifests()[$module];
		$spec     = (array) $manifest['import'];
		$qc       = (array) $manifest['quiz_check'];
		$words    = (array) ($manifest['tables'] ?? []);

		if ($questions === [])
			{
			throw new ImportRefused('No question was chosen to come in, so nothing was saved.');
			}

		$qPlan = $this->points->actionPlan($module, (string) $spec['questions']);
		$cPlan = $this->points->actionPlan($module, (string) $spec['choices']);

		if ($qPlan === null || $cPlan === null)
			{
			throw new \RuntimeException('The module\'s actions could not be read.');
			}

		foreach ([$qPlan, $cPlan] as $plan)
			{
			if (($plan['kind'] ?? null) !== 'add' || VerbRun::says($plan) || ForPerson::column($plan) !== null)
				{
				throw new \LogicException('`import` names `' . ($plan['name'] ?? '') . '`, which is not a plain add (refused at upload, step 9k).');
				}
			}

		$qText  = (string) $qc['questions']['text'];
		$qOrder = (string) $qc['questions']['order'];
		$cText  = (string) $qc['choices']['text'];
		$cRight = (string) $qc['choices']['right'];

		// After the quiz's highest position, numbered on by one.
		$held = $this->points->rowsWhere($module, (string) $qc['questions']['table'], (string) $qc['questions']['of'], [$quizId], [$qOrder]);

		if ($held === false)
			{
			throw new \RuntimeException('The quiz\'s questions could not be read.');
			}

		$top = 0;

		foreach ($held as $row)
			{
			$top = max($top, (int) ($row[$qOrder] ?? 0));
			}

		$between = $qPlan['fields'][$qOrder]['rules']['between'] ?? null;
		$most    = is_array($between) && isset($between[1]) ? (int) $between[1] : 1000;
		$first   = $top + 1;
		$last    = $top + count($questions);

		if ($last > $most)
			{
			throw new ImportRefused('The quiz\'s questions are numbered up to ' . $top . '; ' . count($questions) . ' more would be numbered past '
				. number_format($most) . ', the highest position a question can have. Nothing was saved. Import fewer questions, or number the'
				. ' quiz\'s questions lower first.');
			}

		$qTarget = $this->points->target($module, (string) $qPlan['table']);
		$cTarget = $this->points->target($module, (string) $cPlan['table']);
		$qShows  = $words[(string) $qPlan['table']]['shows'] ?? null;
		$cShows  = $words[(string) $cPlan['table']]['shows'] ?? null;
		$reader  = $this->readerId();
		$actor   = $this->permissions->actorId();
		$zone    = $this->readerZone();
		$page    = ['$at.id' => $quizId, '$project.id' => $projectId, '$reader.id' => $reader > 0 ? $reader : null];
		$f       = ModuleForms::FIELD_PREFIX;

		// One action's fields as a form of it would post them, checked as post() checks them.
		$valuesOf = function (array $plan, array $posted, ?int $beside, string $where) use ($module, $projectId, $words, $zone, $page): array
			{
			$checked = $this->actions->check($plan, $words, 'project', $projectId, $zone,
				static fn (string $name): ?string => $posted[$name] ?? null,
				fn (string $t, int $id): bool => $this->listed($module, $t, $id, 'project', $projectId));
			$values  = $checked['values'] + ModuleActions::pageValues($plan, $page) + ModuleActions::besideValues($plan, $beside);
			$errors  = $checked['errors'] + ModuleActions::matching($plan, $words, $values, [], $checked['errors'],
				fn (string $t, int $id, string $column, mixed $value): bool => $this->listed($module, $t, $id, 'project', $projectId,
				[$column => $value]));

			if ($errors !== [])
				{
				throw new ImportRefused(ucfirst($where) . ': ' . implode(' ', array_values($errors)) . ' Nothing was saved.');
				}

			return $values;
			};

		$done = $this->save->together(function () use ($module, $questions, $file, $imp, $qc, $qPlan, $cPlan, $qTarget, $cTarget, $qShows,
			$cShows, $reader, $actor, $f, $qText, $qOrder, $cText, $cRight, $first, $last, $valuesOf, $quizId, $projectId): array
			{
			$choices = 0;
			$at      = $first;

			foreach ($questions as $q)
				{
				$where  = (string) ($q['where'] ?? 'a question');
				$values = $valuesOf($qPlan, [$f . $qText => (string) $q['text'], $f . $qOrder => (string) $at], null, $where);
				$this->save->save($module, $qPlan, $qTarget, is_string($qShows) ? $qShows : null, null, $values, $reader, $actor, null);
				$id = $this->save->addedId();

				if ($id === null || $id < 1)
					{
					throw new \LogicException('The question action `' . ($qPlan['name'] ?? '') . '` added no row.');
					}

				foreach (array_values((array) $q['choices']) as $n => $c)
					{
					$values = $valuesOf($cPlan, [$f . $cText => (string) $c['text'], $f . $cRight => !empty($c['right']) ? '1' : ''], $id,
						$where . ', choice ' . ($n + 1));
					$this->save->save($module, $cPlan, $cTarget, is_string($cShows) ? $cShows : null, null, $values, $reader, $actor, null);
					$choices++;
					}

				$at++;
				}

			$this->imports->add([
				'module'     => $module,
				'quiz'       => $quizId,
				'kind'       => $module . '_' . (string) $qc['quiz'],
				'project'    => $projectId,
				'title'      => (string) $imp['quiz']['title'],
				'sha256'     => (string) $file['sha256'],
				'name'       => (string) $file['name'],
				'user'       => $reader > 0 ? $reader : null,
				'questions'  => count($questions),
				'choices'    => $choices,
				'refused'    => (int) $file['refused'],
				'skipped'    => (int) $file['skipped'],
				'categories' => array_values(array_map('strval', (array) $file['categories'])),
				'first'      => $first,
				'last'       => $last,
				]);

			return ['questions' => count($questions), 'choices' => $choices, 'first' => $first, 'last' => $last];
			});

		// As after a page's save: the module's reactions to the lines just written, after the commit.
		if ($this->reactNow !== null)
			{
			foreach (array_unique(array_filter([$qPlan['log'] ?? null, $cPlan['log'] ?? null], 'is_string')) as $line)
				{
				($this->reactNow)($module, $line);
				}
			}

		return $done;
		}

	/**
	 * The site's word `no_loop` on a field (M2 Part 3 step 3h, P3-Q3 A): for
	 * each field of a change or set that says it, the value, followed through
	 * the same column row by row, must not come back to the row being saved
	 * (a lesson set to open after itself, or after a lesson that opens after
	 * it). column => the message, for each that would; [] when none. A field
	 * already refused is not followed. The rows are read as the reader reads
	 * them (ModulePoints::row: the reader's scope, not in the bin), so the
	 * chain stops at a row the reader may not see or that is gone, and at a
	 * loop that does not pass through this row (one made before, which this
	 * save neither makes nor mends). At most 500 rows are followed.
	 *
	 * @param array<string,mixed>  $plan
	 * @param array<string,mixed>  $words  module.json's `tables`
	 * @param array<string,mixed>  $values the checked values
	 * @param array<string,string> $errors the messages so far
	 * @return array<string,string>
	 */
	private function loops(string $module, array $plan, array $words, array $values, int $rowId, array $errors): array
		{
		$table = (string) $plan['table'];
		$shows = $words[$table]['shows'] ?? null;
		$out   = [];

		foreach ((array) ($plan['fields'] ?? []) as $column => $field)
			{
			$column = (string) $column;

			if (!isset($field['rules']['words']['no_loop']) || isset($errors[$column]))
				{
				continue;
				}

			$next = $values[$column] ?? null;
			$next = is_int($next) || (is_string($next) && preg_match('/\A[1-9][0-9]{0,17}\z/', $next) === 1) ? (int) $next : 0;
			$path = [$rowId];
			$seen = [$rowId => true];

			for ($i = 0; $next > 0 && $i < 500; $i++)
				{
				$path[] = $next;

				if ($next === $rowId)
					{
					$label = (string) ($words[$table]['fields'][$column]['label'] ?? ucfirst(str_replace('_', ' ', $column)));
					$names = [];

					foreach ($path as $id)
						{
						$names[] = $this->rowName($module, $table, $id, is_string($shows) ? $shows : null,
							$id === $rowId && is_string($shows) && is_string($values[$shows] ?? null) ? (string) $values[$shows] : null);
						}

					$out[$column] = $label . ' would make a loop: ' . implode(', ', $names) . '.';

					break;
					}

				if (isset($seen[$next]))
					{
					break;
					}

				$seen[$next] = true;
				$row         = $this->points->row($module, $table, $next, [$column]);

				if (!is_array($row))
					{
					break;
					}

				$v    = $row[$column] ?? null;
				$next = is_int($v) || (is_string($v) && preg_match('/\A[1-9][0-9]{0,17}\z/', $v) === 1) ? (int) $v : 0;
				}
			}

		return $out;
		}

	/** Whether the table's `shows` column is a `person` column (M2 Part 7, P7-Q10 A); false when it cannot be read. */
	private function showsPerson(string $module, string $table, string $shows): bool
		{
		try
			{
			return ($this->points->target($module, $table)['columns'][$shows] ?? null) === 'person';
			}
		catch (\RuntimeException)
			{
			return false;
			}
		}

	/** A row's name for a message: its `shows` value ($given when the save is changing it), else "number <id>". */
	private function rowName(string $module, string $table, int $id, ?string $shows, ?string $given): string
		{
		if ($given !== null && $given !== '')
			{
			return $given;
			}

		$row = $shows === null ? null : $this->points->row($module, $table, $id, [$shows]);

		return is_array($row) && is_scalar($row[$shows] ?? null) && (string) $row[$shows] !== '' ? (string) $row[$shows] : 'number ' . $id;
		}

	/**
	 * `{part link}` (M2 Part 3 step 3g, P3-Q2 A): the page's `link` as a
	 * paragraph with one link, when the page it goes to would be drawn for
	 * the reader (its kinds, its permission here, its row seen: the checks a
	 * GET of it makes before drawing); '' otherwise, so a pupil never meets a
	 * link that answers 403. A `to` ending in # takes this page's number.
	 * Nothing is drawn to decide it.
	 *
	 * @param array<string,mixed>      $page
	 * @param array<string,mixed>|null $head
	 */
	private function link(string $kind, int $projectId, string $module, array $page, ?int $at, ?array $head): string
		{
		$link = $page['link'] ?? null;

		if (!is_array($link) || !is_string($link['to'] ?? null) || !is_string($link['says'] ?? null))
			{
			return '';
			}

		$to = $link['to'];

		if (str_contains($to, '#'))
			{
			if ($at === null)
				{
				return '';
				}

			$to = str_replace('#', (string) $at, $to);
			}

		try
			{
			[, $target, $targetAt] = $this->find($module, $kind, $to);

			if (($kind === 'project' && !ModuleKinds::opensOn($target, $head['kind'] ?? null)) || !$this->can($target['permission'], $kind, $projectId)
				|| !$this->rowSeen($module, $target, $targetAt, $kind === 'project' ? $projectId : 0))
				{
				return '';
				}
			}
		catch (NotFound | Forbidden | \RuntimeException)
			{
			return '';
			}

		return '<p class="module-link"><a href="' . htmlspecialchars($this->address($kind, $projectId, $module, $to), ENT_QUOTES | ENT_HTML5, 'UTF-8')
			. '">' . htmlspecialchars($link['says'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</a></p>';
		}

	/**
	 * The page's own tab in the project's header, current while it is shown
	 * (Part 13 step 23c): <module>/<path>, as ProjectService::head() keys its
	 * tabs. Null for a page with no `tab`.
	 *
	 * @param array<string,mixed> $page
	 */
	private static function tabKey(string $module, array $page): ?string
		{
		return is_string($page['tab'] ?? null) && $page['kind'] === 'project' ? $module . '/' . $page['path'] : null;
		}

	/**
	 * "self-reported" for a page whose `row` is a row of a table module.json
	 * marks "self_reported": true and whose mark is set (Part 12 step 22d,
	 * P12-Q8 A): the frame prints it above the sheet, so no module can leave
	 * it out. Null on any other page, and when the row cannot be read (the
	 * page's own check has seen it already).
	 *
	 * @param array<string,mixed> $manifest
	 * @param array<string,mixed> $page
	 */
	private function mark(string $module, array $manifest, array $page, ?int $at): ?string
		{
		$table = $page['row'] ?? null;

		if (!is_string($table) || $at === null || ($manifest['tables'][$table]['self_reported'] ?? false) !== true)
			{
			return null;
			}

		$row = $this->points->row($module, $table, $at, [SelfReported::COLUMN]);

		return is_array($row) && (int) ($row[SelfReported::COLUMN] ?? 0) === 1 ? SelfReported::WORD : null;
		}

	/**
	 * The page drawn again after a post. 404 when the form that was posted
	 * (its action and occurrence) is not among those drawn: no such
	 * placement is on this page.
	 *
	 * @param array<string,mixed>      $manifest
	 * @param array<string,mixed>      $page
	 * @param array<string,mixed>|null $head
	 * @param array<string,mixed>      $posted
	 * @return array{module:string, name:string, title:string, html:?string, head:?array<string,mixed>, status:int}
	 * @throws NotFound
	 */
	private function again(string $kind, int $projectId, string $module, string $path, array $manifest, array $page, ?int $at, ?array $head,
		array $posted, int $status, ?array $things = null): array
		{
		$out = $this->draw($kind, $projectId, $module, $path, $manifest, $page, $at, $head, $posted, $status, $things);

		if ($out['html'] !== null && !$this->points->postedDrawn())
			{
			throw new NotFound();
			}

		return $out;
		}

	/**
	 * Check 8 before a save or a confirm page (P10-Q1 A): the page drawn as
	 * the reader sees it now, the drawing thrown away. Null when the posted
	 * form is on it; the frame with the page's notice (500) when the page
	 * could not be drawn.
	 *
	 * @param array<string,mixed>      $manifest
	 * @param array<string,mixed>      $page
	 * @param array<string,mixed>|null $head
	 * @return array{module:string, name:string, title:string, html:null, head:?array<string,mixed>, status:int}|null
	 * @throws NotFound when the posted placement is not drawn
	 */
	private function shownNow(string $kind, int $projectId, string $module, string $path, array $manifest, array $page, ?int $at,
		?array $head, string $action, int $occurrence, ?int $beside = null): ?array
		{
		// The drawing is thrown away, so a row page's comments and files are
		// not worked out for it: [] prints them as nothing, quietly.
		$out = $this->draw($kind, $projectId, $module, $path, $manifest, $page, $at, $head, ['action' => $action, 'occurrence' => $occurrence,
			'beside' => $beside], 200, $kind === 'project' ? [] : null);

		if ($out['html'] === null)
			{
			return $this->frame($module, $manifest, $page, $head);
			}

		if (!$this->points->postedDrawn())
			{
			throw new NotFound();
			}

		return null;
		}

	/**
	 * A row's own page's comments, files and tags (Part 10b steps 20c, 20d):
	 * part => markup from $things for each of comments, files and tags the
	 * page's table takes, when this page is the one `tables.<t>.page` names
	 * for its `row`, or its `second_page` (M2 Part 3 step 3g). Null for any
	 * other page (a part there is a host fault,
	 * as it is refused at upload). A row the reader may not open as a module
	 * thing (no project, the page's permission not held in its project) gives
	 * each part as nothing; a module whose table cannot be read gives nothing
	 * too (its fault is said and counted by ModulePoints).
	 *
	 * Step 20d: when the table has a follows table (ModuleThing facts
	 * 'follows'), $things is also asked for 'follow' (the Follow button the
	 * frame draws; no sheet part), even on a table that takes no part.
	 *
	 * @param array<string,mixed> $manifest
	 * @param array<string,mixed> $page
	 * @param (\Closure(string, int, int, list<string>):array<string,string>)|null $things
	 * @return array<string,string>|null
	 */
	private function parts(string $module, array $manifest, array $page, ?int $at, ?\Closure $things): ?array
		{
		$table = $page['row'] ?? null;
		$t     = is_string($table) ? ($manifest['tables'][$table] ?? null) : null;

		// M2 Part 3 step 3g (P3-Q2 A): the table's second page takes them too.
		if (!is_array($t) || $at === null || (($t['page'] ?? null) !== $page['path'] && ($t['second_page'] ?? null) !== $page['path']))
			{
			return null;
			}

		$takes   = array_values(array_filter(['comments', 'files', 'tags'], static fn (string $use): bool => ($t[$use] ?? false) === true));
		$follows = $this->things !== null && ($this->things->facts($module . '_' . $table)['follows'] ?? false) === true;

		if ($takes === [] && !$follows)
			{
			return null;
			}

		$blank = array_fill_keys($takes, '');

		if ($things === null || $this->things === null)
			{
			return $blank;
			}

		try
			{
			$row = $this->things->see($module . '_' . $table, $at);
			}
		catch (NotFound | \RuntimeException)
			{
			return $blank;
			}

		$got = $things($module . '_' . $table, $at, $row['projectId'], $follows ? array_merge($takes, ['follow']) : $takes);
		$out = [];

		foreach ($takes as $use)
			{
			$out[$use] = is_string($got[$use] ?? null) ? $got[$use] : '';
			}

		return $out;
		}

	/**
	 * The save (ModuleSave) and where the browser goes next: $to is the path
	 * of the page to go to (the same page, or `after_remove`), without the
	 * install's folder (Kernel adds it, Q-S2 A).
	 *
	 * @param array<string,mixed>      $manifest
	 * @param array<string,mixed>      $page
	 * @param array<string,mixed>|null $head
	 * @param array<string,mixed>      $plan
	 * @param array<string,mixed>      $values
	 * @param array<string,mixed>|null $got    ModulePoints::placed()'s answer, for the site's words (Part 12 step 22d); null for a remove
	 * @return array{module:string, name:string, title:string, html:null, head:?array<string,mixed>, status:int, redirect?:string, done?:string}
	 * @throws NotFound|Forbidden the row is gone, or no longer the reader's, since the checks
	 * @throws VerbRefused        the action's site words refuse the save; nothing was written
	 */
	private function write(string $kind, int $projectId, string $module, string $to, array $manifest, array $page, ?array $head, array $plan,
		mixed $shows, ?int $rowId, array $values, ?array $got = null): array
		{
		try
			{
			$target = $this->points->target($module, (string) $plan['table']);
			$verbs  = $got === null ? null : VerbContext::for($plan, (array) ($got['actions'] ?? []), (array) ($got['settings'] ?? []),
				(array) ($got['words'] ?? []), fn (string $table): array => $this->points->target($module, $table));
			}
		catch (\RuntimeException)
			{
			return $this->frame($module, $manifest, $page, $head);
			}

		$done = $this->save->save($module, $plan, $target, is_string($shows) ? $shows : null, $rowId, $values, $this->readerId(),
			$this->permissions->actorId(), $verbs);

		// M2 Part 4 step 4c (P4-Q2 A): a reaction to the line just written runs now,
		// after the save's commit. "same" wrote no line.
		if ($this->reactNow !== null && $done !== 'same' && is_string($plan['log'] ?? null))
			{
			($this->reactNow)($module, (string) $plan['log']);
			}

		// M2 Part 2 step 2a: `opens`, the new row's own page.
		$opens = null;
		$added = $this->save->addedId();

		if (Opens::says($plan) && ($plan['kind'] ?? null) === 'add' && $added !== null)
			{
			[$rowPage, ] = Opens::page((array) ($manifest['pages'] ?? []), (array) ($manifest['tables'] ?? []), (string) $plan['table']);

			if ($rowPage === null || ($rowPage['kind'] ?? null) !== $kind)
				{
				throw new \LogicException('The action `' . ($plan['name'] ?? '') . '` says `opens` and there is no page of this kind to open'
					. ' (refused at upload).');
				}

			$to    = Opens::path($rowPage, $added);
			$opens = $this->address($kind, $projectId, $module, $to);
			}

		return [
			'module'   => $module,
			'name'     => (string) $manifest['name'],
			'title'    => (string) $page['title'],
			'html'     => null,
			'head'     => $head,
			'status'   => 303,
			'redirect' => $this->path($kind, $projectId, $module, $to) . '?done=' . $done,
			'done'     => $done,
			] + ($opens === null ? [] : ['opens' => $opens]);
		}

	/**
	 * Whether the reader holds the "see all" of a module table where a row of
	 * it would be (M2 Part 2 step 2b): in the page's project when the table has
	 * a `project` column (never on a site page), else site-wide. False when the
	 * table says no `see_all`.
	 *
	 * @param array<string,mixed> $words module.json's `tables`
	 * @throws \RuntimeException the table could not be worked out (the caller shows the page's notice)
	 */
	public function seesAll(string $module, string $table, array $words, string $kind, int $projectId): bool
		{
		$seeAll = $words[$table]['see_all'] ?? null;

		if (!is_string($seeAll) || $seeAll === '')
			{
			return false;
			}

		if (in_array('project', $this->points->target($module, $table)['columns'], true))
			{
			return $kind === 'project' && $projectId > 0 && $this->permissions->can($seeAll, $projectId);
			}

		return $this->permissions->can($seeAll);
		}

	/**
	 * The frame with the page's notice: a sheet the post or the row check
	 * needed could not be read (the reason is in the log).
	 *
	 * @param array<string,mixed>      $manifest
	 * @param array<string,mixed>      $page
	 * @param array<string,mixed>|null $head
	 * @return array{module:string, name:string, title:string, html:null, head:?array<string,mixed>, status:int}
	 */
	private function frame(string $module, array $manifest, array $page, ?array $head): array
		{
		return [
			'module' => $module,
			'name'   => (string) $manifest['name'],
			'title'  => (string) $page['title'],
			'html'   => null,
			'head'   => $head,
			'status' => 500,
			'tabKey' => self::tabKey($module, $page),
			];
		}

	/** The page's own address: $base and the address that matched. */
	private function address(string $kind, int $projectId, string $module, string $path): string
		{
		return $this->base . $this->path($kind, $projectId, $module, $path);
		}

	/** A page's path within the site, without the install's folder (a redirect's: Kernel adds the folder). */
	private function path(string $kind, int $projectId, string $module, string $path): string
		{
		$tail = '/' . $module . ($path === '' ? '' : '/' . $path);

		return $kind === 'project' ? '/projects/' . $projectId . $tail : $tail;
		}

	/** A permission, in the project on a project page. */
	private function can(string $permission, string $kind, int $projectId): bool
		{
		if ($permission === '')
			{
			return false;
			}

		return $kind === 'project' ? $this->permissions->can($permission, $projectId) : $this->permissions->can($permission);
		}

	/**
	 * What `{behavior check}` draws for the page just drawn (Part 16 step 26a,
	 * P15-Q12 A; ModuleBehaviors' header): the sitting's key, the input name
	 * the answer form sends, and for each question a form of the check's
	 * action sat beside, the hashes of its right choices the reader may see.
	 * [] when the page has no check, no row of its own, no reader, or the
	 * site has no secret key, and when the choices cannot be read (the fault
	 * is counted): the answers are then judged by the server alone.
	 *
	 * @param array<string,mixed> $page
	 * @return array{key?:string,input?:string,right?:array<string,list<string>>}
	 */
	private function checkData(string $module, array $page, ?int $at): array
		{
		$spec = null;

		foreach ($this->points->behaviors() as $b)
			{
			if (($b['verb'] ?? null) === 'check')
				{
				$spec = (array) ($b['fields'] ?? []);
				break;
				}
			}

		$reader = $this->readerId();

		if ($spec === null || $at === null || $at < 1 || $reader < 1 || $this->checkKey === null)
			{
			return [];
			}

		$action = (string) ($spec['action'] ?? '');
		$plan   = $this->points->actionPlan($module, $action);

		if ($plan === null || count((array) ($plan['fields'] ?? [])) !== 1 || !isset($plan['beside']['column']))
			{
			return [];
			}

		$column = (string) array_key_first((array) $plan['fields']);
		$rules  = (array) ($plan['fields'][$column]['rules'] ?? []);
		$target = $rules['one_of'] ?? null;
		$match  = $rules['matching'] ?? null;
		$right  = explode('.', (string) ($spec['right'] ?? ''));

		if (!is_string($target) || $match !== $plan['beside']['column'] || count($right) !== 2 || $right[0] !== $target)
			{
			return [];
			}

		$key = ($this->checkKey)($module, (string) ($page['path'] ?? ''), $at, $reader);

		if (!is_string($key))
			{
			return [];
			}

		// At most 500 questions are hashed; past that, the rest are judged by the server.
		$questions = array_slice($this->points->besideDrawn($action), 0, 500);
		$choices   = $this->points->rightChoices($module, $target, $match, $right[1], $questions);

		if ($choices === false)
			{
			return [];
			}

		return ['key' => $key, 'input' => ModuleForms::FIELD_PREFIX . $column, 'right' => ModuleCheckKeys::hashes($key, $questions, $choices)];
		}

	/** The reader's id as the sheets see it ($reader.id); 0 for nobody. */
	private function readerId(): int
		{
		return (int) ($this->points->own()['reader']['id'] ?? 0);
		}

	/** The reader's time zone, as every `when` is shown and read in. */
	private function readerZone(): string
		{
		return (string) ($this->points->own()['reader']['zone'] ?? 'UTC');
		}
	}
