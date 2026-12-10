<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use CodeBaseEngine\SheetLoader;
use CodeBaseEngine\SheetParser;
use CodeBaseEngine\SheetRegistry;
use CodeBaseEngine\SheetWalker;

use Bfm\Core\Error\Logger;

/**
 * What @plugins('point', [records]) draws: every module's {on point}, in the
 * order the modules need each other (M1 Part 4 step 9; M1-BUILDPLAN.md
 * section 5, with the corrections in M1-P4-QUESTIONS-PROPOSED.md).
 *
 * ---------------------------------------------------------------------------
 * HOW A TEMPLATE REACHES IT
 * ---------------------------------------------------------------------------
 * The template Engine holds no Deps and no database (A2's rule), so it is
 * handed one closure in core/services.php, as @csrf is, and that closure
 * calls fire() on this object. One per request (shared in the container).
 *
 *     @plugins('home.blocks')
 *     @plugins('project.after', ['project' => $projectRecord])
 *
 * ---------------------------------------------------------------------------
 * WHAT A TEMPLATE HANDS OVER, AND WHAT THE SITE FILLS ITSELF
 * ---------------------------------------------------------------------------
 * The site fills $reader and $account itself (own()). A template hands over
 * only the point's other records (project, item, person), by name, each with
 * exactly the fields SheetHostBfm::VARIABLES lists, each field a single
 * value. A record missing, one too many, a field missing or extra: a host
 * fault (the template's wiring, not the module's sheet). The point prints
 * nothing and the fault is logged (P4 correction 3).
 *
 * A POINT NAME THAT IS NOT REGISTERED IS REFUSED AT RENDER (P4-Q3 A): it
 * throws, so the page shows a template error naming the template being
 * rendered and the point. It is checked before the module list is asked, so
 * a typo is found on a site with no modules too.
 *
 * ---------------------------------------------------------------------------
 * THE ENGINE LOADS ONLY WHEN THERE IS A MODULE TO DRAW
 * ---------------------------------------------------------------------------
 * The engine's classes have no namespace, so the autoloader does not find
 * them; ENGINE below is the one require list (P4 correction 2). With no
 * modules on for the account, fire() checks the name and returns '' having
 * loaded only the SheetHost interface (SheetHostBfm implements it, and its
 * SLOTS are the point list). The list is ModuleRegistry::drawn() since M1
 * Part 5 step 11.
 *
 * ---------------------------------------------------------------------------
 * $setting, ONE MODULE AT A TIME (P-8 A)
 * ---------------------------------------------------------------------------
 * When the host registered $setting (some ready module has a setting), each
 * module is drawn with a $setting whose fields are all of them, its own
 * filled from its drawn entry and every other module's empty. So a sheet
 * that names another module's setting prints nothing, never that module's
 * value.
 *
 * ---------------------------------------------------------------------------
 * ONE HOST PER PROCESS
 * ---------------------------------------------------------------------------
 * SheetRegistry is the engine's, static and process-wide: a host registers
 * once and the lists seal at the first parse. SheetHostBfm remembers the
 * account, the reader's projects and zone for its life. So the first
 * ModulePoints in a process to draw registers the host, and ANY OTHER
 * ModulePoints IN THE SAME PROCESS DRAWS NOTHING and says why: drawing
 * through another request's host would read another account's rows. A web
 * request is a process of its own as far as PHP's statics go, so this
 * matters only to a job drawing for several accounts (Part 11's mail), which
 * must deal with it there.
 *
 * ---------------------------------------------------------------------------
 * NOTHING HERE TAKES THE PAGE DOWN
 * ---------------------------------------------------------------------------
 * Except the unregistered name, every fault - a module whose plugin.cbs does
 * not read, a query the host refused, a record of the wrong shape, an engine
 * that will not start - is logged, collected in faults(), and that addition
 * prints nothing (Q11 A). The host's debug switch is off for that reason: on,
 * the engine raises each fault as a PHP warning, which the site's error
 * handler would turn into a broken page.
 *
 * ---------------------------------------------------------------------------
 * FAULTS KEPT ON THE MODULE'S ROW (Part 6 step 15; correction 9, P6-Q4 A)
 * ---------------------------------------------------------------------------
 * Every fault that belongs to one module is also handed to ModuleFaults,
 * which counts it on the module's row for the Modules page: a fault while a
 * sheet was drawn is counted; a sheet that stopped reading (plugin.cbs, a
 * page, install.cbs) sets the module Faulty for the whole site. Faults of
 * the site's own wiring (records of the wrong shape from a template, an
 * engine that will not start) belong to no module and are only logged.
 *
 * ---------------------------------------------------------------------------
 * A MODULE'S OWN PAGES (Part 6 step 14; P-6 A, P-7 A)
 * ---------------------------------------------------------------------------
 * page() draws one file of pages/ through the same loader and host, so a
 * page and the named points on the frame around it (project.tabs in a
 * project page's header) share one engine, one account and one reader.
 * ModulePages decides which page and checks the login, the project and the
 * permission first; this only draws. A page file holds exactly one {page}
 * of the kind asked for and no {on} (pageRule()). A page that cannot be
 * read or draws nothing gives null, said in faults(); the caller shows the
 * frame with a plain notice instead. After a page draws, behaviors() holds
 * its {behavior} blocks (Part 15 step 25e), which ModulePages hands to
 * ModuleBehaviors for the page's script.
 *
 * ---------------------------------------------------------------------------
 * FORMS ON A MODULE'S PAGE (Part 9 step 18b; P9-Q1 A)
 * ---------------------------------------------------------------------------
 * The engine hands `{part form <action>}` only the page kind, so this object
 * says which module is drawing: page() keeps the module, the page's own
 * address (the form posts back to it) and anything posted, for the length
 * of its draw, and form() (the host's $form closure, handed in by start())
 * draws through ModuleForms with that module's plan and words
 * (ModuleRegistry::actions()). Outside page() there is nothing to post to, so
 * form() throws and the engine prints nothing, counting a host fault: a form
 * in a named point never appears. A `one_of` list is read here (rows()),
 * through the host's own table name and scope, so it shows only rows the
 * reader may see. A list too long to draw is a fault counted on the
 * module's row (P9-Q7 A).
 *
 * ---------------------------------------------------------------------------
 * A POST TO A MODULE'S PAGE (Part 9 step 18c)
 * ---------------------------------------------------------------------------
 * ModulePages makes the checks; three of them need the engine, so they are
 * here, each through the same host and scope as every read:
 *
 *   placed()  the action is declared in actions.cbs AND the page's own
 *             sheet places {part form <action>}: a form for "remove"
 *             cannot be posted to a page that only shows an "add" form
 *   row()     one row of a module table, if the reader may see it (the
 *             page's `row`, P9-Q5 A; a `one_of` value; a change or set
 *             form's current values)
 *   postedDrawn()  after page(): whether the form that was posted was drawn
 *             again (its action and occurrence); a placement that is not
 *             on the page is then a 404, as an action not placed is
 *   target()  (Part 10 step 19b) the table the save writes, named and
 *             scoped by the same host, so a save locks only a row a sheet
 *             of this reader could read
 *
 * A change or set form with nothing posted shows the page's row's current
 * values (ModuleForms::current, a `when` in the reader's zone).
 *
 * ---------------------------------------------------------------------------
 * COMMENTS AND FILES ON A ROW'S PAGE (Part 10b step 20c; P10b-Q5 A)
 * ---------------------------------------------------------------------------
 * `{part comments}` and `{part files}` (and in 20d `{part tags}`) are core's
 * own thread and file list for the page's row. The page functions work them
 * out before the draw (core's templates, core's checks) and hand them in as
 * page()'s $form['things'], part => markup; thing() (the host's $thing
 * closure) prints that markup where the sheet places the part. Without
 * 'things' (a named point, a page that is not a row's own) the part throws,
 * so it prints nothing and is a host fault; 'things' given as [] prints
 * nothing quietly (a drawing thrown away, as check 8's).
 */
final class ModulePoints
	{
	/** The records the site fills itself, for every point. */
	public const OWN = ['reader', 'account'];

	/**
	 * The engine, in the order its files need each other: SheetLoader's own
	 * list, then SheetLoader. Every one is in core/lib/cbs/, copied in by
	 * devstatus/scripts/cbs-copy-in.php and never edited here. SheetHostReads
	 * (engine 1.7.0, M2 Part 1 step 1c) before SheetRegistry, so it is
	 * declared before SheetHostBfm, which implements it (that file also loads
	 * it, for callers that load only SheetHost).
	 */
	public const ENGINE = [
		'SheetError', 'SheetToken', 'SheetLexer', 'SheetExpression',
		'SheetHost', 'SheetHostReads', 'SheetRegistry', 'SheetFilterCall',
		'SheetMarkup', 'SheetParser', 'SheetQuery', 'SheetInstaller',
		'SheetWalker', 'SheetLoader',
	];

	/** A module id, as module.json gives it (SheetHostBfm::table() holds the same). */
	private const MODULE_ID = '/\A[a-z][a-z0-9]{1,11}\z/';

	/** The ModulePoints whose host the engine holds in this process. */
	private static ?self $engineOwner = null;

	private ?SheetLoader $loader = null;

	/** The host this object registered (it is the engine's owner), for rows(). */
	private ?SheetHostBfm $sheetHost = null;

	/** @var array{entry:array<string,mixed>,kind:string,where:string,url:?string,posted:array<string,mixed>,things:?array<string,string>,row:bool,project:int,may:?\Closure,seesAll:?\Closure,link:?\Closure}|null the page being drawn */
	private ?array $drawing = null;

	/** The project of the point or page being drawn, from its records, or 0 (M2 Part 7: |person, P7-Q1 A). */
	private int $drawnProject = 0;

	private bool $broken = false;

	/** Whether the last page() drew the form that was posted (step 18c). */
	private bool $postedDrawn = false;

	/** @var list<array{verb:string,fields:array<string,mixed>,line:int}> the {behavior} blocks of the page the last page() drew (Part 15 step 25e) */
	private array $behaviors = [];

	/** @var array<string,array<int,true>> action => the rows its `beside` forms sat beside on the page the last page() drew (Part 16 step 26a) */
	private array $besideDrawn = [];

	/** @var array<string,true> the row parts ({part comments}, {part files}, {part tags}) the last page() placed (M2 Part 2 step 2f) */
	private array $thingsDrawn = [];

	/** @var list<array{id:string,dir:string,version:string,settings:array<string,int|string>}>|null */
	private ?array $modules = null;

	/** @var array{reader:array<string,mixed>,account:array<string,mixed>}|null */
	private ?array $own = null;

	/** @var array<string,bool> module id => its plugin.cbs is serving */
	private array $read = [];

	/** @var list<string> */
	private array $faults = [];

	/**
	 * @param \Closure():array $drawn   the modules on for this account, in the order they
	 *                                  need each other: [['id' => 'osh', 'dir' => path,
	 *                                  'settings' => [name => value]], ...] (ModuleRegistry::drawn)
	 * @param \Closure(string, string, string):?array $tables what the site knows of one
	 *                                  module table, given the module's id, its folder and the
	 *                                  table's suffix: ['shipped' => bool, 'columns' => [name =>
	 *                                  type]], or null (ModuleRegistry::tableInfo)
	 * @param \Closure():array $records ['reader' => [id, name, zone], 'account' => [name]]
	 * @param \Closure(\Closure, \Closure):SheetHostBfm $host makes the host, given the
	 *                                  tables closure and the zone closure made here
	 * @param string           $savedDir where parsed trees are saved (outside public/)
	 * @param \Closure(string, list<mixed>):list<array<string,mixed>> $select one SELECT
	 * @param ModuleFaults|null $kept    where a module's faults are counted (Part 6 step 15);
	 *                                  null: only logged (the shape checks)
	 * @param ModuleForms|null  $forms   draws `{part form}` (Part 9 step 18b); null: no form is drawn
	 * @param (\Closure(string, string):array{plan:array,words:array})|null $actions a drawn module's
	 *                                  action plan and module.json `tables`, given its id and folder
	 *                                  (ModuleRegistry::actions)
	 * @param (\Closure(?string):array<string,string>)|null $words $words for a project of a kind (null:
	 *                                  plain, or none): Core\Words\Words::record (Part 14 step 24b);
	 *                                  null: core's words
	 * @param (\Closure():list<array{id:int,name:string,kind:?string,parent:?int}>)|null $projects the set
	 *                                  `projects` a module's site and project pages walk (M2 Part 8
	 *                                  step 8a2, P8-Q3 A; SheetHostBfm::PROJECTS_SET): the reader's
	 *                                  projects, ordered by name; null: the set is empty
	 */
	public function __construct(
		private readonly \Closure $drawn,
		private readonly \Closure $tables,
		private readonly \Closure $records,
		private readonly \Closure $host,
		private readonly string $savedDir,
		private readonly \Closure $select,
		private readonly Logger $logger,
		private readonly ?ModuleFaults $kept = null,
		private readonly ?ModuleForms $forms = null,
		private readonly ?\Closure $actions = null,
		private readonly ?\Closure $words = null,
		private readonly ?\Closure $projects = null,
	)
		{
		}

	/**
	 * The named points, in SheetHostBfm's order. Loads the SheetHost
	 * interface (SheetHostBfm implements it) and nothing else of the engine.
	 *
	 * @return list<string>
	 */
	public static function points(): array
		{
		require_once dirname(__DIR__) . '/lib/cbs/SheetHost.php';

		return array_keys(SheetHostBfm::SLOTS);
		}

	/**
	 * Every module's {on $point}, drawn. '' when no module adds to it.
	 *
	 * @param array<string,mixed> $records the point's records beyond reader and account
	 * @throws \LogicException for a point name that is not registered
	 */
	public function fire(string $point, array $records = []): string
		{
		$points = self::points();

		if (!in_array($point, $points, true))
			{
			throw new \LogicException('@plugins(\'' . $point . '\') names no point. The points are: '
				. implode(', ', $points) . ' (core/Modules/SheetHostBfm.php).');
			}

		$modules = $this->modules();

		if ($modules === [])
			{
			return '';
			}

		$fault = self::recordFault($point, $records);

		if ($fault !== null)
			{
			$this->fault('@plugins(\'' . $point . '\'): ' . $fault . ' So the point drew nothing.');

			return '';
			}

		if (!$this->start())
			{
			return '';
			}

		try
			{
			$vars = $records + $this->own() + ['words' => $this->wordsFor($records)];
			}
		catch (\Throwable $e)
			{
			$this->fault('@plugins(\'' . $point . '\'): the reader, account and words could not be worked out (' . $e->getMessage()
				. '), so the point drew nothing.');

			return '';
			}

		$hostBefore  = count(SheetWalker::hostFaults());
		$sheetBefore = count(SheetWalker::reports());
		$out         = '';

		$settingFields = SheetRegistry::variableSpec('setting')['fields'] ?? null;

		// M2 Part 7: |person names a project's members only while that project is drawn
		// (each module's draw below catches its own throw, so the reset after is reached).
		$this->drawnProject = self::projectOf($records);

		foreach ($modules as $module)
			{
			if (!$this->readPlugin($module))
				{
				continue;
				}

			$these = $vars;

			if ($settingFields !== null)
				{
				$these['setting'] = array_intersect_key($module['settings'], array_flip($settingFields))
					+ array_fill_keys($settingFields, null);
				}

			try
				{
				$out .= $this->loader->draw($module['id'], $module['id'] . '/plugin.cbs', $point, $these);
				}
			catch (\Throwable $e)
				{
				$text = $module['id'] . '/plugin.cbs: {on ' . $point . '} failed while drawing (' . get_class($e) . ': '
					. $e->getMessage() . '), so it printed nothing.';
				$this->fault($text);
				$this->keep($module, $text, false);
				}

			// Each module's own: what the host and the sheet reported while it drew.
			$this->collect($module, $hostBefore, $sheetBefore);
			}

		$this->drawnProject = 0;

		// Anything after the last module's draw (none expected) is logged.
		$this->collect(null, $hostBefore, $sheetBefore);

		return $out;
		}

	/**
	 * A module's own page: pages/$sheet of a module drawn for this account,
	 * as {page $kind}, with the kind's records beyond reader and account
	 * ($project for a project page, $at for both). The page's markup, or null
	 * when it could not be drawn (the reason is in faults() and the log).
	 *
	 * $form (Part 9 step 18b): 'url', the page's own address, which its forms
	 * post to; and 'posted', for the form that was posted (step 18c): action,
	 * occurrence, and the values, messages and error ModuleForms::draw() shows.
	 * Without a url a placed form draws nothing and is counted as a fault.
	 *
	 * 'things' (Part 10b step 20c): part => markup for {part comments} and
	 * {part files} on a row's own page (see the header).
	 *
	 * 'row' (Part 11 step 21f): true for a page with a `row` that ModulePages
	 * has seen, so a form may take $at.id from it (`with`, `matching`).
	 *
	 * @param array<string,mixed> $records
	 * @param array{url?:string,posted?:array<string,mixed>,things?:array<string,string>,row?:bool} $form
	 * @throws \LogicException for a kind that is not a module page's (the site's own wiring)
	 */
	public function page(string $module, string $sheet, string $kind, array $records, array $form = []): ?string
		{
		if ($kind !== 'site' && $kind !== 'project')
			{
			throw new \LogicException('A module page is a site or a project page, not `' . $kind . '`.');
			}

		$this->behaviors   = [];
		$this->besideDrawn = [];
		$this->thingsDrawn = [];

		// SheetHostBfm's lists are read below before the engine starts; it
		// implements the engine's SheetHost, which the autoloader cannot find.
		require_once dirname(__DIR__) . '/lib/cbs/SheetHost.php';

		$entry = null;

		foreach ($this->modules() as $m)
			{
			if ($m['id'] === $module)
				{
				$entry = $m;
				}
			}

		if ($entry === null)
			{
			$this->fault('A page of `' . $module . '` was asked for, and that module is not drawn for this account.');

			return null;
			}

		if (preg_match(ModuleManifest::PAGE_SHEET, $sheet) !== 1)
			{
			$this->fault('A page of `' . $module . '` was asked for by a name that is not a page file: `' . $sheet . '`.');

			return null;
			}

		$where  = $module . '/pages/' . $sheet;
		$wanted = array_values(array_diff(SheetHostBfm::PAGES[$kind]['variables'], self::OWN, ['today']));
		$fault  = self::wantedFault($wanted, $records);

		if ($fault !== null)
			{
			$this->fault($where . ': ' . $fault . ' So the page drew nothing.');

			return null;
			}

		if (!$this->start())
			{
			return null;
			}

		try
			{
			$vars = $records + $this->own() + ['words' => $this->wordsFor($records)];

			// M2 Part 8 step 8a2 (P8-Q5 A, Q3 A): $today and the set `projects`, on the kinds that take them.
			$sets = [];

			if (in_array('today', SheetHostBfm::PAGES[$kind]['variables'], true))
				{
				$vars['today'] = self::today((string) $vars['reader']['zone']);
				}

			if (isset(SheetHostBfm::PAGES[$kind]['sets']['projects']))
				{
				$sets['projects'] = $this->projectsSet();
				}
			}
		catch (\Throwable $e)
			{
			$this->fault($where . ': the reader, account and words could not be worked out (' . $e->getMessage() . '), so the page'
				. ' drew nothing.');

			return null;
			}

		$settingFields = SheetRegistry::variableSpec('setting')['fields'] ?? null;

		if ($settingFields !== null)
			{
			$vars['setting'] = array_intersect_key($entry['settings'], array_flip($settingFields))
				+ array_fill_keys($settingFields, null);
			}

		$file = $entry['dir'] . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . $sheet;

		if (!$this->loader->read($module, $file, $entry['dir'] . DIRECTORY_SEPARATOR . 'install.cbs', $where, self::pageRule($kind)))
			{
			$why  = (string) ($this->loader->failed()[$module][$where] ?? 'it could not be read.');
			$text = str_starts_with($why, $where) ? $why : $where . ': ' . $why;
			$this->fault($text . ' The page is not shown until it is fixed.');
			$this->keep($entry, $text, true);

			return null;
			}

		if (isset($this->loader->cacheFailed()[$module][$where]))
			{
			$this->logger->log('notice', 'Module: ' . $where . ': its parsed tree was not saved (' . $this->loader->cacheFailed()[$module][$where] . ').');
			}

		$hostBefore  = count(SheetWalker::hostFaults());
		$sheetBefore = count(SheetWalker::reports());

		$threw = false;

		$this->postedDrawn = false;
		$this->drawing     = [
			'entry'  => $entry,
			'kind'   => $kind,
			'where'  => $where,
			'url'    => is_string($form['url'] ?? null) ? $form['url'] : null,
			'posted' => is_array($form['posted'] ?? null) ? $form['posted'] : [],
			'things' => is_array($form['things'] ?? null) ? array_map('strval', $form['things']) : null,
			// Step 21f: the page has a `row`, already seen, so $at.id is a page value.
			'row'    => ($form['row'] ?? false) === true,
			// M1 Part 18: the page's project, which narrows `one_of` lists (P18-Q6
			// A), and whether the reader holds a permission (P18-Q7 A: a form whose
			// `allow` they do not hold draws nothing). 0 and null on a site page
			// and where the drawing site hands neither.
			'project' => is_int($form['project'] ?? null) ? $form['project'] : 0,
			'may'     => ($form['may'] ?? null) instanceof \Closure ? $form['may'] : null,
			// M2 Part 2 step 2b: whether the reader sees every row of a table (`for` forms). With none handed
			// in, a `for` form draws nothing.
			'seesAll' => ($form['seesAll'] ?? null) instanceof \Closure ? $form['seesAll'] : null,
			// M2 Part 3 step 3g: {part link}'s markup, worked out by ModulePages for the reader. With none
			// handed in, the part throws (a host fault: it prints nothing).
			'link'    => ($form['link'] ?? null) instanceof \Closure ? $form['link'] : null,
			// M2 Part 5 step 5b: {part quiz_check}'s markup, worked out by ModulePages for the page's quiz. With none
			// handed in, the part throws (a host fault: it prints nothing).
			'quizCheck' => ($form['quiz_check'] ?? null) instanceof \Closure ? $form['quiz_check'] : null,
			// M2 Part 6 step 6a: {part import}'s markup (the "Import questions" link, for a reader who may import). With
			// none handed in, the part throws (a host fault: it prints nothing).
			'import'  => ($form['import'] ?? null) instanceof \Closure ? $form['import'] : null,
			// M2 Part 7 step 7a: {part add_members}'s markup (the members without a row, and the button, for a reader who may
			// add them). With none handed in, the part throws (a host fault: it prints nothing).
			'addMembers' => ($form['add_members'] ?? null) instanceof \Closure ? $form['add_members'] : null,
			];

		// M2 Part 7: |person names a project's members only while that project is drawn.
		$this->drawnProject = self::projectOf($records);

		try
			{
			$html = $this->loader->page($module, $where, $kind, $vars, $sets);
			}
		catch (\Throwable $e)
			{
			$html  = null;
			$threw = true;
			$text  = $where . ': {page ' . $kind . '} failed while drawing (' . get_class($e) . ': ' . $e->getMessage() . ').';
			$this->fault($text);
			$this->keep($entry, $text, false);
			}
		finally
			{
			$this->drawing      = null;
			$this->drawnProject = 0;
			}

		$this->collect($entry, $hostBefore, $sheetBefore);

		if ($html === null && !$threw)
			{
			$this->fault($where . ' drew no {page ' . $kind . '}.');
			$this->keep($entry, $where . ' drew no {page ' . $kind . '}.', false);
			}
		elseif ($html === null)
			{
			$this->fault($where . ' drew no {page ' . $kind . '}.');
			}

		// Part 15 step 25e: the page's {behavior} blocks, for ModulePages to draw
		// for its script (ModuleBehaviors). The loader keeps the tree to itself,
		// so a page holding one is parsed a second time; one without is not.
		if ($html !== null)
			{
			$this->behaviors = $this->behaviorsOf($entry, $file, $where);
			}

		return $html;
		}

	/**
	 * The {behavior} blocks of the page the last page() drew (Part 15 step
	 * 25e), as SheetWalker::behaviors() gives them; [] when it drew none or
	 * declares none.
	 *
	 * @return list<array{verb:string,fields:array<string,mixed>,line:int}>
	 */
	public function behaviors(): array
		{
		return $this->behaviors;
		}

	/**
	 * One declared action's plan for a module drawn for this account (Part 16
	 * step 26a: what `check` hashes); null when there is none, or no actions
	 * closure was handed in.
	 *
	 * @return array<string,mixed>|null
	 */
	public function actionPlan(string $module, string $action): ?array
		{
		$entry = $this->entry($module);

		if ($entry === null || $this->actions === null)
			{
			return null;
			}

		$plan = (($this->actions)($entry['id'], $entry['dir']))['plan'][$action] ?? null;

		return is_array($plan) ? $plan : null;
		}

	/**
	 * The rows the forms for $action sat beside on the page the last page()
	 * drew (Part 16 step 26a: the questions a `check` hashes), in id order;
	 * [] when none was drawn.
	 *
	 * @return list<int>
	 */
	public function besideDrawn(string $action): array
		{
		$ids = array_keys($this->besideDrawn[$action] ?? []);
		sort($ids);

		return $ids;
		}

	/**
	 * The right choices of each of $ids (Part 16 step 26a, P15-Q12 A): rows
	 * of $table whose $match column is one of $ids and whose $flag is set,
	 * among those the reader may see (the host's own table name and scope, as
	 * a sheet reads and as a form's list is drawn). Question id => its right
	 * choices' ids, in id order; a question with none is left out. False when
	 * they could not be read (the fault said and counted). At most 500 ids.
	 *
	 * @param list<int> $ids
	 * @return array<int,list<int>>|false
	 */
	public function rightChoices(string $module, string $table, string $match, string $flag, array $ids): array|false
		{
		$ids   = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		$entry = $this->entry($module);

		if ($ids === [] || $entry === null)
			{
			return [];
			}

		if (count($ids) > 500)
			{
			throw new \LogicException('Module rows are read at most 500 at a time.');
			}

		if (!$this->start() || $this->sheetHost === null)
			{
			return false;
			}

		try
			{
			$info = $this->tableInfo($module, $table);

			if (!is_array($info) || !is_array($info['columns'] ?? null))
				{
				throw new \LogicException('install.cbs declares no table `' . $table . '`.');
				}

			foreach ([$match, $flag] as $column)
				{
				if (preg_match('/\A[a-z][a-z0-9_]*\z/', $column) !== 1 || !isset($info['columns'][$column]))
					{
					throw new \LogicException('`' . $table . '` has no column `' . $column . '`.');
					}
				}

			$name  = $this->sheetHost->table($module, $table);
			$scope = $this->sheetHost->scope($module, $table);
			$rows  = ($this->select)('SELECT `id`, `' . $match . '` AS `q` FROM `' . $name . '` WHERE `' . $match . '` IN ('
				. implode(', ', array_fill(0, count($ids), '?')) . ') AND `' . $flag . '` = 1 AND (' . $scope['sql'] . ') ORDER BY `id`',
				array_merge($ids, $scope['params']));
			}
		catch (\Throwable $e)
			{
			$text = $module . ': the right choices in `' . $table . '` could not be read (' . $e->getMessage() . ').';
			$this->fault($text);
			$this->keep($entry, $text, false);

			return false;
			}

		$out = [];

		foreach ($rows as $row)
			{
			$out[(int) $row['q']][] = (int) $row['id'];
			}

		return $out;
		}

	/**
	 * A drawn page's {behavior} blocks, read from its file. A page that drew
	 * and then cannot be read for them is a fault counted on the module's row,
	 * and its behaviors are not performed: the page works as with no script.
	 *
	 * @param array{id:string,version:string} $entry
	 * @return list<array{verb:string,fields:array<string,mixed>,line:int}>
	 */
	private function behaviorsOf(array $entry, string $file, string $where): array
		{
		try
			{
			$text = @file_get_contents($file);

			if ($text === false)
				{
				throw new \RuntimeException('it could not be read');
				}

			return ModuleBehaviors::ofSheet($text, $where);
			}
		catch (\Throwable $e)
			{
			$text = $where . ': its behaviors could not be read (' . $e->getMessage() . '), so none is performed.';
			$this->fault($text);
			$this->keep($entry, $text, false);

			return [];
			}
		}

	/**
	 * `{part form <action>}`: the host's $form closure (start() hands it in).
	 * The form's markup, drawn by ModuleForms for the module whose page is
	 * being drawn. Throws when there is no such page, no form drawer, or no
	 * such action: the engine then prints nothing and records a host fault,
	 * which collect() counts on the module's row. A field that could not be
	 * listed (more than 500) is counted here and the rest of the form drawn.
	 *
	 * A FORM BESIDE ITS ROW (Part 15 step 25d, P15-Q3 A): for an action that
	 * says `beside <column>`, the engine hands the {data} row the form sits
	 * beside (['set', 'from', 'row']). The form carries the row's id
	 * (ModuleForms::BESIDE_FIELD), and the form that was posted is this one
	 * when the action and that row are the same, whatever its occurrence: a
	 * page that orders its list by what has been answered (the no-script
	 * requeue, P15-Q9 A) moves a row between drawings, and the row, not its
	 * place, is what the post is for. So the draw-before-save check (P10-Q1 A)
	 * holds the post to a form beside that row on the page as drawn now, and a
	 * changed id finds none (404, nothing saved).
	 *
	 * @param array<string,mixed> $vars the page's values, as handed to the page
	 * @param array<string,mixed>|null $beside the {data} row the form sits beside, or null outside a walk of one
	 */
	public function form(string $at, array $vars, int $occurrence, string $action, ?array $beside = null): string
		{
		$d = $this->drawing;

		if ($d === null)
			{
			throw new \RuntimeException('{part form ' . $action . '} is drawn only on a module\'s own page.');
			}

		if ($this->forms === null || $this->actions === null)
			{
			throw new \RuntimeException('{part form ' . $action . '}: this site draws no module forms here.');
			}

		if ($at !== $d['kind'])
			{
			throw new \LogicException('{part form ' . $action . '} was placed on a `' . $at . '` page while a `' . $d['kind']
				. '` page was being drawn.');
			}

		if ($d['url'] === null)
			{
			throw new \RuntimeException('{part form ' . $action . '}: the page\'s own address was not handed over, so the form would'
				. ' post nowhere.');
			}

		$entry = $d['entry'];
		$got   = ($this->actions)($entry['id'], $entry['dir']);
		$plan  = $got['plan'][$action] ?? null;

		if (!is_array($plan))
			{
			throw new \RuntimeException('{part form ' . $action . '} names an action ' . $entry['id'] . '/actions.cbs does not declare.');
			}

		// P18-Q7 A: a form whose `allow` the reader does not hold draws nothing
		// (its post is refused, 403, either way).
		if ($d['may'] !== null && ($d['may'])((string) ($plan['allow'] ?? '')) !== true)
			{
			return '';
			}

		// M2 Part 2 step 2b (M2-Q13 A): a form making a row for another person only for someone who sees
		// every row of its table (its post is refused, 403, either way).
		if (isset($plan['words'][Verbs\ForPerson::NAME])
			&& (($d['seesAll'] ?? null) === null || ($d['seesAll'])((string) $plan['table'], (array) $got['words']) !== true))
			{
			return '';
			}

		// Part 15 step 25d: the row this form sits beside, for an action that says `beside`.
		$besideId = isset($plan['beside']) ? self::besideId($action, (array) $plan['beside'], $beside) : null;

		// Part 16 step 26a: which rows this action's forms sat beside, for `check`.
		if ($besideId !== null)
			{
			$this->besideDrawn[$action][$besideId] = true;
			}

		$posted = $d['posted'];
		$mine   = ($posted['action'] ?? null) === $action && ($besideId === null
			? (int) ($posted['occurrence'] ?? 0) === $occurrence
			: (int) ($posted['beside'] ?? 0) === $besideId) ? $posted : [];
		$module = (string) $entry['id'];

		if ($mine !== [])
			{
			$this->postedDrawn = true;
			}
		elseif (in_array($plan['kind'] ?? null, ['change', 'set'], true))
			{
			// A change or set form shows the row as it is (P9-Q5 A: the page's
			// own row, which the upload check makes the action's table).
			$rowId = $vars['at']['id'] ?? null;
			$rowId = is_string($rowId) && preg_match('/\A[1-9][0-9]{0,17}\z/', $rowId) === 1 ? (int) $rowId : $rowId;

			if (is_int($rowId) && $rowId > 0)
				{
				$row = $this->row($module, (string) $plan['table'], $rowId, array_map('strval', array_keys((array) $plan['fields'])));

				if (is_array($row))
					{
					$mine = ['values' => ModuleForms::current($plan, $row, (string) ($vars['reader']['zone'] ?? 'UTC'))];
					}
				}
			}

		// `one_of ... matching` (step 21f): each list holds only the rows whose
		// column equals this row's, worked out once for the form.
		$match = $this->matchValues($module, $plan, $vars, $besideId);

		$out = $this->forms->draw($module, $plan, (array) $got['words'], $at, $vars, $occurrence, $d['url'],
			fn (string $table, string $column, int $limit, ?string $matching = null): array => $this->rows($module, $table, $column, $limit,
				$matching === null ? null : [$matching => $match[$matching] ?? null]), $mine, $besideId);

		foreach ($out['faults'] as $text)
			{
			$text = $d['where'] . ': ' . $text;
			$this->fault($text);
			$this->keep($entry, $text, false);
			}

		return $out['html'];
		}

	/**
	 * The id of the {data} row a `beside` form sits beside (Part 15 step 25d),
	 * from the engine's sixth argument. The engine places such a form only in
	 * a walk over a set of the action's `beside` table (SheetActions::forms()),
	 * so anything else is the site's fault, and it throws: the engine prints
	 * nothing and records a host fault, so no form posts for a row it cannot
	 * name. The id is the site's own column, fetched with every row.
	 *
	 * @param array{column:string,table:string} $spec the plan's `beside`
	 * @param array<string,mixed>|null $beside the engine's sixth argument
	 */
	private static function besideId(string $action, array $spec, ?array $beside): int
		{
		if ($beside === null || !is_array($beside['row'] ?? null))
			{
			throw new \RuntimeException('{part form ' . $action . '} fills `' . ($spec['column'] ?? '') . '` from the row it sits beside,'
				. ' and it was drawn beside none.');
			}

		if (($beside['from'] ?? null) !== ($spec['table'] ?? null))
			{
			throw new \LogicException('{part form ' . $action . '} sits beside a row of `' . (string) ($beside['from'] ?? '') . '`, and it'
				. ' fills `' . ($spec['column'] ?? '') . '` with a row of `' . ($spec['table'] ?? '') . '`.');
			}

		$id = $beside['row']['id'] ?? null;
		$id = is_string($id) && preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1 ? (int) $id : $id;

		if (!is_int($id) || $id < 1)
			{
			throw new \RuntimeException('{part form ' . $action . '}: the row it sits beside came without its id.');
			}

		return $id;
		}

	/**
	 * `{part comments}`, `{part files}` (and `{part tags}`, 20d): the host's
	 * $thing closure (start() hands it in). The markup the page functions
	 * worked out for the row being drawn (page()'s $form['things']). Throws
	 * outside a row's own page, or for a part not handed in: the engine then
	 * prints nothing and records a host fault, counted on the module's row.
	 * Handed in as [] (a drawing thrown away), prints nothing.
	 *
	 * @param array<string,mixed> $vars the page's values, as handed to the page
	 */
	public function thing(string $part, string $at, array $vars): string
		{
		if ($part === SheetHostBfm::LINK_PART)
			{
			return $this->link($at);
			}

		if ($part === SheetHostBfm::QUIZ_CHECK_PART)
			{
			return $this->quizCheck($at);
			}

		if ($part === SheetHostBfm::IMPORT_PART)
			{
			return $this->import($at);
			}

		if ($part === SheetHostBfm::ADD_MEMBERS_PART)
			{
			return $this->pagePart($at, 'addMembers', SheetHostBfm::ADD_MEMBERS_PART);
			}

		$d = $this->drawing;

		if ($d === null || $d['things'] === null)
			{
			throw new \RuntimeException('{part ' . $part . '} is drawn only on a module row\'s own page.');
			}

		if ($at !== 'project' || $d['kind'] !== 'project')
			{
			throw new \LogicException('{part ' . $part . '} was placed on a `' . $at . '` page; it goes on a project page.');
			}

		// M2 Part 2 step 2f: placed for this reader, so the row's files (or its comments' files) may be sent.
		$this->thingsDrawn[$part] = true;

		if ($d['things'] === [])
			{
			return '';
			}

		if (!isset($d['things'][$part]))
			{
			throw new \RuntimeException('{part ' . $part . '}: nothing was worked out for it on this page'
				. '.');
			}

		return $d['things'][$part];
		}

	/**
	 * `{part quiz_check}` (M2 Part 5 step 5b): the writing checks for the
	 * page's quiz, from the closure ModulePages hands in (page()'s
	 * $form['quiz_check']). Project pages only; throws on a page drawn without
	 * one (the engine then prints nothing and records a host fault).
	 */
	private function quizCheck(string $at): string
		{
		return $this->pagePart($at, 'quizCheck', SheetHostBfm::QUIZ_CHECK_PART);
		}

	/**
	 * `{part import}` (M2 Part 6 step 6a): the "Import questions" link for the
	 * page's quiz, from the closure ModulePages hands in (page()'s
	 * $form['import']); '' for a reader who may not import. Project pages only;
	 * throws on a page drawn without one, as {part quiz_check}.
	 */
	private function import(string $at): string
		{
		return $this->pagePart($at, 'import', SheetHostBfm::IMPORT_PART);
		}

	/**
	 * A project page's part worked out by ModulePages for the page being drawn
	 * ({part quiz_check}, {part import}): the closure under $key in the drawing.
	 */
	private function pagePart(string $at, string $key, string $part): string
		{
		$d = $this->drawing;

		if ($d === null || ($d[$key] ?? null) === null)
			{
			throw new \RuntimeException('{part ' . $part . '} is drawn only on a module\'s own page.');
			}

		if ($at !== 'project' || $d['kind'] !== 'project')
			{
			throw new \LogicException('{part ' . $part . '} was placed on a `' . $at . '` page; it goes on a project page.');
			}

		$html = ($d[$key])();

		if (!is_string($html))
			{
			throw new \LogicException('{part ' . $part . '} gave back ' . get_debug_type($html) . ', not markup.');
			}

		return $html;
		}

	/**
	 * The rows of a module table whose $column holds one of $ids, those the
	 * reader may see (M2 Part 5 step 5b: a quiz's questions, then their
	 * choices). As rowsByIds(): the host's own table name and scope (account,
	 * bin, `names` chain, owner rule), so a row a sheet of this reader could
	 * not read is never among them. In $order, then id; at most 500 ids and
	 * 5,000 rows. False when they could not be read (the fault said and
	 * counted).
	 *
	 * @param list<int>    $ids
	 * @param list<string> $columns
	 * @return list<array<string,mixed>>|false
	 */
	public function rowsWhere(string $module, string $table, string $column, array $ids, array $columns, ?string $order = null): array|false
		{
		$ids   = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		$entry = $this->entry($module);

		if ($ids === [] || $entry === null)
			{
			return [];
			}

		if (count($ids) > 500)
			{
			throw new \LogicException('Module rows are read at most 500 at a time.');
			}

		if (!$this->start() || $this->sheetHost === null)
			{
			return false;
			}

		try
			{
			$info = $this->tableInfo($module, $table);

			if (!is_array($info) || !is_array($info['columns'] ?? null))
				{
				throw new \LogicException('install.cbs declares no table `' . $table . '`.');
				}

			$list = '`id`';

			foreach (array_values(array_unique(array_merge([$column], $columns, $order === null ? [] : [$order]))) as $c)
				{
				if (preg_match('/\A[a-z][a-z0-9_]*\z/', $c) !== 1 || !isset($info['columns'][$c]))
					{
					throw new \LogicException('`' . $table . '` has no column `' . $c . '`.');
					}

				$list .= ', `' . $c . '`';
				}

			$name  = $this->sheetHost->table($module, $table);
			$scope = $this->sheetHost->scope($module, $table);
			$rows  = ($this->select)('SELECT ' . $list . ' FROM `' . $name . '` WHERE `' . $column . '` IN ('
				. implode(', ', array_fill(0, count($ids), '?')) . ') AND (' . $scope['sql'] . ') ORDER BY '
				. ($order === null ? '' : '`' . $order . '`, ') . '`id` LIMIT 5000', array_merge($ids, $scope['params']));
			}
		catch (\Throwable $e)
			{
			$text = $module . ': rows of `' . $table . '` could not be read (' . $e->getMessage() . ').';
			$this->fault($text);
			$this->keep($entry, $text, false);

			return false;
			}

		return array_values($rows);
		}

	/**
	 * `{part link}` (M2 Part 3 step 3g, P3-Q2 A): the page's link, from the
	 * closure ModulePages hands in for the page being drawn (page()'s
	 * $form['link']), '' for a reader the page it goes to would not let in.
	 * Throws on a page drawn without one (the engine then prints nothing and
	 * records a host fault).
	 */
	private function link(string $at): string
		{
		$d = $this->drawing;

		if ($d === null || $d['link'] === null)
			{
			throw new \RuntimeException('{part link} is drawn only on a module\'s own page.');
			}

		if ($at !== $d['kind'])
			{
			throw new \LogicException('{part link} was placed on a `' . $at . '` page while a ' . $d['kind'] . ' page was drawn.');
			}

		$html = ($d['link'])();

		if (!is_string($html))
			{
			throw new \LogicException('{part link} gave back ' . get_debug_type($html) . ', not markup.');
			}

		return $html;
		}

	/**
	 * A posted action, if this page may take it (step 18c): ['plan' => the
	 * action's plan, 'words' => module.json's `tables`, 'actions' => every
	 * action of the module, 'settings' => the module's settings in use] when
	 * actions.cbs declares it and pages/$sheet places {part form $action};
	 * null when it does not (the caller answers 404). `actions` and `settings`
	 * are what the site's words on an action read (Part 12 step 22d,
	 * Verbs\VerbContext). Throws \RuntimeException, with the fault said and
	 * counted, when a sheet cannot be read or the engine will not start: the
	 * caller shows the page's notice, 500.
	 *
	 * @return array{plan:array<string,mixed>,words:array<string,mixed>,actions:array<string,array<string,mixed>>,settings:array<string,int|string>}|null
	 */
	public function placed(string $module, string $sheet, string $action): ?array
		{
		$entry = $this->entry($module);

		if ($entry === null || preg_match(ModuleManifest::PAGE_SHEET, $sheet) !== 1 || preg_match('/\A[a-z][a-z0-9_]*\z/', $action) !== 1)
			{
			return null;
			}

		if (!$this->start())
			{
			throw new \RuntimeException('The sheet engine could not start.');
			}

		if ($this->forms === null || $this->actions === null)
			{
			return null;
			}

		try
			{
			$got = ($this->actions)($module, $entry['dir']);
			}
		catch (\Throwable $e)
			{
			$text = $module . '/actions.cbs: its actions could not be worked out (' . $e->getMessage() . ')';
			$this->fault($text . ', so no form of it was taken.');
			$this->keep($entry, $text . '.', true);

			throw new \RuntimeException($text . '.');
			}

		$plan = $got['plan'][$action] ?? null;

		if (!is_array($plan))
			{
			return null;
			}

		$where = $module . '/pages/' . $sheet;
		$text  = @file_get_contents($entry['dir'] . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . $sheet);

		try
			{
			if ($text === false)
				{
				throw new \RuntimeException('it could not be read.');
				}

			$tree = SheetParser::parse($text, $where);
			}
		catch (\Throwable $e)
			{
			$why  = $e->getMessage();
			$line = str_starts_with($why, $where) ? $why : $where . ': ' . $why;
			$this->fault($line . ' The page is not shown until it is fixed.');
			$this->keep($entry, $line, true);

			throw new \RuntimeException($line);
			}

		return self::places($tree, $action)
			? ['plan' => $plan, 'words' => (array) ($got['words'] ?? []), 'actions' => (array) $got['plan'], 'settings' => (array) ($entry['settings'] ?? [])]
			: null;
		}

	/**
	 * The page values a form's `with` and `matching` read (step 21f), by the
	 * name a sheet writes: the page's own row ($at.id, only on a page with a
	 * `row`, which ModulePages has seen before drawing), its project, the
	 * reader. Null for one the page does not have. From the values the page
	 * was drawn with, never from anything posted.
	 *
	 * @param array<string,mixed> $vars the page's values, as handed to the page
	 * @return array{'$at.id':?int,'$project.id':?int,'$reader.id':?int}
	 */
	public static function pageOf(array $vars, bool $hasRow): array
		{
		$int = static fn (mixed $v): ?int => is_int($v) && $v > 0 ? $v
			: (is_string($v) && preg_match('/\A[1-9][0-9]{0,17}\z/', $v) === 1 ? (int) $v : null);

		return [
			'$at.id'      => $hasRow ? $int($vars['at']['id'] ?? null) : null,
			'$project.id' => $int($vars['project']['id'] ?? null),
			'$reader.id'  => $int($vars['reader']['id'] ?? null),
			];
		}

	/**
	 * For a form's `one_of ... matching` lists (step 21f): matching column =>
	 * the value this row has for it (ModuleActions::matchValue): the page's,
	 * for a column the action fills with `with`; the page's row's own, for a
	 * change or set that does not write it. [] when no field says `matching`.
	 *
	 * Part 15 step 25d: the column a `beside` action fills takes the row the
	 * form sits beside ($besideId), as a `with` column takes the page's.
	 *
	 * @param array<string,mixed> $plan the action's plan
	 * @param array<string,mixed> $vars the page's values
	 * @return array<string,mixed>
	 */
	private function matchValues(string $module, array $plan, array $vars, ?int $besideId = null): array
		{
		$wanted = [];

		foreach ((array) ($plan['fields'] ?? []) as $field)
			{
			$m = $field['rules']['matching'] ?? null;

			if (is_string($m) && $m !== '')
				{
				$wanted[$m] = true;
				}
			}

		if ($wanted === [])
			{
			return [];
			}

		$d    = $this->drawing;
		$page = self::pageOf($vars, $d !== null && $d['row'] === true);
		$with = ModuleActions::pageValues($plan, $page) + ModuleActions::besideValues($plan, $besideId);
		$row  = [];
		$need = array_values(array_map('strval', array_keys(array_diff_key($wanted, $with))));

		if ($need !== [] && in_array($plan['kind'] ?? null, ['change', 'set'], true) && $page['$at.id'] !== null)
			{
			$got = $this->row($module, (string) $plan['table'], $page['$at.id'], $need);
			$row = is_array($got) ? $got : [];
			}

		$out = [];

		foreach (array_keys($wanted) as $m)
			{
			$out[(string) $m] = ModuleActions::matchValue($plan, (string) $m, $with, $row);
			}

		return $out;
		}

	/**
	 * One row of a module table, if the reader may see it (step 18c): its id
	 * and $columns, by name; null when there is no such row for this reader
	 * (not there, another account's, a project or item column the reader may
	 * not see); false when it could not be read (the fault said and counted).
	 * Read through the host's own table name and scope, as a sheet reads.
	 * $columns are the table's own (install.cbs) or the site's (person_id).
	 *
	 * $match (step 21f, `one_of ... matching`): column => value the row must
	 * also have, compared by the database as a `matching` list is (rows());
	 * a null value matches nothing, so the row is null.
	 *
	 * @param list<string> $columns
	 * @param array<string,mixed>|null $match
	 * @return array<string,mixed>|null|false
	 */
	public function row(string $module, string $table, int $id, array $columns, ?array $match = null): array|null|false
		{
		$entry = $this->entry($module);

		if ($entry === null || $id < 1)
			{
			return null;
			}

		foreach ((array) $match as $value)
			{
			if ($value === null)
				{
				return null;
				}
			}

		if (!$this->start() || $this->sheetHost === null)
			{
			return false;
			}

		try
			{
			$info = $this->tableInfo($module, $table);

			if (!is_array($info) || !is_array($info['columns'] ?? null))
				{
				throw new \LogicException('install.cbs declares no table `' . $table . '`.');
				}

			$list = '`id`';

			foreach (array_values(array_unique($columns)) as $column)
				{
				if ($column === 'id')
					{
					continue;
					}

				if (preg_match('/\A[a-z][a-z0-9_]*\z/', $column) !== 1
					|| (!isset($info['columns'][$column]) && !in_array($column, SheetHostBfm::HOST_COLUMNS, true)))
					{
					throw new \LogicException('`' . $table . '` has no column `' . $column . '`.');
					}

				$list .= ', `' . $column . '`';
				}

			[$andSql, $andParams] = self::matchSql($info, $table, $match);

			$name  = $this->sheetHost->table($module, $table);
			$scope = $this->sheetHost->scope($module, $table);
			$rows  = ($this->select)('SELECT ' . $list . ' FROM `' . $name . '` WHERE `id` = ?' . $andSql . ' AND (' . $scope['sql'] . ')'
				. ' LIMIT 1', array_merge([$id], $andParams, $scope['params']));
			}
		catch (\Throwable $e)
			{
			$text = $module . ': a row of `' . $table . '` could not be read (' . $e->getMessage() . ').';
			$this->fault($text);
			$this->keep($entry, $text, false);

			return false;
			}

		$row = $rows[0] ?? null;

		return is_array($row) && (int) ($row['id'] ?? 0) === $id ? $row : null;
		}

	/**
	 * Several rows of a module table, those of $ids the reader may see (M1
	 * Part 10b step 20b: ModuleThing, for the search page's last check): id
	 * => the row's id and $columns. As row(): the host's own table name and
	 * scope, so a row a sheet of this reader could not read is never among
	 * them; false when they could not be read (the fault said and counted).
	 * At most 500 ids.
	 *
	 * @param list<int>    $ids
	 * @param list<string> $columns
	 * @return array<int,array<string,mixed>>|false
	 */
	public function rowsByIds(string $module, string $table, array $ids, array $columns): array|false
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));

		if ($ids === [] || $this->entry($module) === null)
			{
			return [];
			}

		if (count($ids) > 500)
			{
			throw new \LogicException('Module rows are read at most 500 at a time.');
			}

		$out = [];

		if (!$this->start() || $this->sheetHost === null)
			{
			return false;
			}

		$entry = $this->entry($module);

		try
			{
			$info = $this->tableInfo($module, $table);

			if (!is_array($info) || !is_array($info['columns'] ?? null))
				{
				throw new \LogicException('install.cbs declares no table `' . $table . '`.');
				}

			$list = '`id`';

			foreach (array_values(array_unique($columns)) as $column)
				{
				if ($column === 'id')
					{
					continue;
					}

				if (preg_match('/\A[a-z][a-z0-9_]*\z/', $column) !== 1
					|| (!isset($info['columns'][$column]) && !in_array($column, SheetHostBfm::HOST_COLUMNS, true)))
					{
					throw new \LogicException('`' . $table . '` has no column `' . $column . '`.');
					}

				$list .= ', `' . $column . '`';
				}

			$name  = $this->sheetHost->table($module, $table);
			$scope = $this->sheetHost->scope($module, $table);
			$rows  = ($this->select)('SELECT ' . $list . ' FROM `' . $name . '` WHERE `id` IN (' . implode(', ', array_fill(0, count($ids), '?'))
				. ') AND (' . $scope['sql'] . ')', array_merge($ids, $scope['params']));
			}
		catch (\Throwable $e)
			{
			$text = $module . ': rows of `' . $table . '` could not be read (' . $e->getMessage() . ').';
			$this->fault($text);

			if ($entry !== null)
				{
				$this->keep($entry, $text, false);
				}

			return false;
			}

		foreach ($rows as $row)
			{
			$id = (int) ($row['id'] ?? 0);

			if (in_array($id, $ids, true))
				{
				$out[$id] = $row;
				}
			}

		return $out;
		}

	/**
	 * A module table as the host reads it, for the save (Part 10 step 19b):
	 * its full name, the host's read condition, its columns and whether it is
	 * `owned`. Throws \RuntimeException, the fault said and counted, when it
	 * cannot be worked out: the caller shows the page's notice, 500, and
	 * nothing is written.
	 *
	 * @return array{name:string,scope:array{sql:string,params:list<mixed>},columns:array<string,string>,owned:bool}
	 */
	public function target(string $module, string $table): array
		{
		$entry = $this->entry($module);

		if ($entry === null)
			{
			throw new \LogicException('`' . $module . '` is not drawn for this account, so nothing of it is written.');
			}

		if (!$this->start() || $this->sheetHost === null)
			{
			throw new \RuntimeException('The sheet engine could not start.');
			}

		try
			{
			$info = $this->tableInfo($module, $table);

			if (!is_array($info) || !is_array($info['columns'] ?? null) || ($info['shipped'] ?? false) === true)
				{
				throw new \LogicException('install.cbs declares no table `' . $table . '` that people write to.');
				}

			return [
				'name'    => $this->sheetHost->table($module, $table),
				'scope'   => $this->sheetHost->scope($module, $table),
				'columns' => array_map('strval', $info['columns']),
				'owned'   => ($info['owned'] ?? false) === true,
				];
			}
		catch (\Throwable $e)
			{
			$text = $module . ': `' . $table . '` could not be written (' . $e->getMessage() . ').';
			$this->fault($text);
			$this->keep($entry, $text, false);

			throw new \RuntimeException($text);
			}
		}

	/**
	 * The module tables a project's bin can hold (Part 10 step 19d, P10-Q6 A):
	 * for every module drawn for this account (or only $only), each table
	 * with a `project` column that one of its remove actions acts on. Only
	 * such a table can have a row in a project's bin: a remove bins a row
	 * whose `project` column is filled and deletes any other at once (19b).
	 *
	 *   module, table   the module's id and the table as install.cbs names it
	 *   name            the table's full name (SheetHostBfm::table)
	 *   scope           the host's condition for the bin (binScope): binned
	 *                   rows the reader could read if they were not binned
	 *   columns, owned  as target()
	 *   project         the `project` column (at most one, P10-Q10 A)
	 *   shows           module.json's `shows` column for the table, or null
	 *   removes         each remove action on the table: its `allow` and
	 *                   `rows` (P10-Q6 A: holders of a remove action's
	 *                   `allow` restore)
	 *
	 * A module whose sheets cannot be read is left out, the fault said and
	 * counted, so the rest of the Bin page still shows; an engine that will
	 * not start leaves every module out the same way.
	 *
	 * @return list<array{module:string,table:string,name:string,scope:array{sql:string,params:list<mixed>},columns:array<string,string>,owned:bool,project:string,shows:?string,removes:list<array{allow:string,rows:?string}>}>
	 */
	public function binTables(?string $only = null): array
		{
		$out = [];

		if ($this->actions === null)
			{
			return [];
			}

		foreach ($this->modules() as $entry)
			{
			if ($only !== null && $entry['id'] !== $only)
				{
				continue;
				}

			if (!$this->start() || $this->sheetHost === null)
				{
				return [];
				}

			try
				{
				$got = ($this->actions)($entry['id'], $entry['dir']);
				}
			catch (\Throwable $e)
				{
				$text = $entry['id'] . '/actions.cbs: its actions could not be worked out (' . $e->getMessage() . ')';
				$this->fault($text . ', so its rows in the bin are not listed.');
				$this->keep($entry, $text . '.', true);

				continue;
				}

			/** @var array<string, list<array{allow:string,rows:?string}>> $removes */
			$removes = [];

			foreach ((array) ($got['plan'] ?? []) as $plan)
				{
				if (!is_array($plan) || ($plan['kind'] ?? null) !== 'remove' || !is_string($plan['table'] ?? null))
					{
					continue;
					}

				$removes[$plan['table']][] = [
					'allow' => (string) ($plan['allow'] ?? ''),
					'rows'  => is_string($plan['rows'] ?? null) ? $plan['rows'] : null,
					];
				}

			ksort($removes);

			foreach ($removes as $table => $acts)
				{
				$info = $this->tableInfo($entry['id'], (string) $table);

				if (!is_array($info) || !is_array($info['columns'] ?? null) || ($info['shipped'] ?? false) === true)
					{
					continue;
					}

				$columns = array_map('strval', $info['columns']);
				$project = array_search('project', $columns, true);

				if (!is_string($project))
					{
					continue;
					}

				$shows = $got['words'][$table]['shows'] ?? null;

				try
					{
					$out[] = [
						'module'  => $entry['id'],
						'table'   => (string) $table,
						'name'    => $this->sheetHost->table($entry['id'], (string) $table),
						'scope'   => $this->sheetHost->binScope($entry['id'], (string) $table),
						'columns' => $columns,
						'owned'   => ($info['owned'] ?? false) === true,
						'project' => $project,
						'shows'   => is_string($shows) && isset($columns[$shows]) ? $shows : null,
						'removes' => $acts,
						];
					}
				catch (\Throwable $e)
					{
					$text = $entry['id'] . ': the bin of `' . $table . '` could not be read (' . $e->getMessage() . ').';
					$this->fault($text);
					$this->keep($entry, $text, false);
					}
				}
			}

		return $out;
		}

	/**
	 * Whether the engine is started for this request, with this object's
	 * host registered (Part 10b step 20e): for a caller that needs a drawn
	 * module's action plan (ModuleRegistry::actions) on a page that draws no
	 * sheet, as ModuleThing does on the project's Bin page. False, with the
	 * fault said, when no module is drawn or the engine will not start.
	 */
	public function ready(): bool
		{
		return $this->modules() !== [] && $this->start() && $this->sheetHost !== null;
		}

	/** Whether the last page() drew the form that was posted to it (step 18c). */
	public function postedDrawn(): bool
		{
		return $this->postedDrawn;
		}

	/**
	 * Whether the last page() placed `{part <part>}` (comments, files or tags)
	 * for the reader it was drawn for (M2 Part 2 step 2f): a part inside an
	 * {if} that was false, or never reached, was not placed.
	 */
	public function thingDrawn(string $part): bool
		{
		return isset($this->thingsDrawn[$part]);
		}

	/**
	 * BlueFusionMetrics' rule for a page file, run on every read: exactly one
	 * {page} and it is of the kind the address asks for; no {on} (a page adds
	 * to no named point). ModuleCheck holds the same when a module is checked.
	 *
	 * @return \Closure(array, string): void
	 */
	public static function pageRule(string $kind): \Closure
		{
		return static function (array $tree, string $where) use ($kind): void
			{
			if (SheetWalker::pages($tree) !== [$kind] || SheetWalker::slots($tree) !== [])
				{
				throw new \RuntimeException($where . ': a page file holds exactly one {page ' . $kind . '} for this address, and'
					. ' adds to no named point.');
				}
			};
		}

	/**
	 * $reader and $account, as every point gets them. Worked out once a
	 * request. Throws when the site's own closure hands back the wrong shape.
	 *
	 * @return array{reader:array<string,mixed>,account:array<string,mixed>}
	 */
	public function own(): array
		{
		if ($this->own !== null)
			{
			return $this->own;
			}

		$got = ($this->records)();

		if (!is_array($got) || array_keys($got) !== self::OWN)
			{
			throw new \LogicException('The site\'s records closure must give exactly reader and account, in that order.');
			}

		foreach (self::OWN as $name)
			{
			$fault = self::shapeFault($name, $got[$name]);

			if ($fault !== null)
				{
				throw new \LogicException('The site\'s own ' . $fault);
				}
			}

		if (!is_string($got['reader']['zone']) || !in_array($got['reader']['zone'], \DateTimeZone::listIdentifiers(), true))
			{
			throw new \LogicException('The site\'s own `reader.zone` is not a time zone PHP knows.');
			}

		return $this->own = $got;
		}

	/**
	 * $today (M2 Part 8 step 8a2, P8-Q5 A): the reader's date in their zone
	 * and the Monday and Sunday of its week (ISO weeks: a Sunday ends the week
	 * that began the Monday before), each Y-m-d. $now is for the self-test.
	 *
	 * @return array{day:string, week_start:string, week_end:string}
	 */
	public static function today(string $zone, ?\DateTimeImmutable $now = null): array
		{
		$day = ($now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone($zone))->setTime(0, 0);
		$dow = (int) $day->format('N');

		return [
			'day'        => $day->format('Y-m-d'),
			'week_start' => $day->modify('-' . ($dow - 1) . ' days')->format('Y-m-d'),
			'week_end'   => $day->modify('+' . (7 - $dow) . ' days')->format('Y-m-d'),
			];
		}

	/** @var list<array{id:int,name:string,kind:?string,parent:?int}>|null the set `projects`, once a request */
	private ?array $projectRows = null;

	/**
	 * The set `projects` (M2 Part 8 step 8a2, P8-Q3 A), from the site's
	 * closure, held to SheetHostBfm::PROJECTS_SET's columns. Kept for the
	 * request: a request belongs to one reader.
	 *
	 * @return list<array{id:int,name:string,kind:?string,parent:?int}>
	 */
	private function projectsSet(): array
		{
		if ($this->projectRows !== null)
			{
			return $this->projectRows;
			}

		$out = [];

		foreach ($this->projects === null ? [] : (array) ($this->projects)() as $p)
			{
			$out[] = [
				'id'     => (int) $p['id'],
				'name'   => (string) $p['name'],
				'kind'   => isset($p['kind']) && $p['kind'] !== '' ? (string) $p['kind'] : null,
				'parent' => isset($p['parent']) ? (int) $p['parent'] : null,
				];
			}

		return $this->projectRows = $out;
		}

	/**
	 * $words for a draw (Part 14 step 24b, P14-Q12 A): for $records' project's
	 * kind, or the account's words where the draw has no project. Exactly
	 * SheetHostBfm::WORD_FIELDS, each a word; anything else is the site's
	 * wiring and throws, so the draw prints nothing and says why.
	 *
	 * @param array<string,mixed> $records
	 * @return array<string,string>
	 */
	private function wordsFor(array $records): array
		{
		$kind = $records['project']['kind'] ?? null;
		$kind = is_string($kind) && $kind !== '' ? $kind : null;

		if ($this->words === null)
			{
			$got = [];

			foreach (\Bfm\Core\Words\Words::CORE as $key => [$s, $p])
				{
				$got[$key]       = $s;
				$got[$key . 's'] = $p;
				}
			}
		else
			{
			$got = ($this->words)($kind);
			}

		if (!is_array($got) || array_keys($got) !== SheetHostBfm::WORD_FIELDS)
			{
			throw new \LogicException('the site\'s words must be exactly ' . implode(', ', SheetHostBfm::WORD_FIELDS) . ', in that order.');
			}

		foreach ($got as $field => $word)
			{
			if (!is_string($word) || $word === '')
				{
				throw new \LogicException('the site\'s word `' . $field . '` is not a word.');
				}
			}

		return $got;
		}

	/**
	 * This request's faults, in the order they happened. Each is in the log
	 * too.
	 *
	 * @return list<string>
	 */
	public function faults(): array
		{
		return $this->faults;
		}

	/** SELECTs run for this request's draws (the loader's own count). */
	public function queries(): int
		{
		return $this->loader?->queries() ?? 0;
		}

	/** Sheets read from text this request rather than from a saved tree. */
	public function parsed(): int
		{
		return $this->loader?->parsed() ?? 0;
		}

	/**
	 * BlueFusionMetrics' rule for a module's plugin.cbs, run by SheetLoader
	 * on every read (saved trees included): it adds to named points and
	 * draws no page. A module's pages are files of their own (P-6 A), read
	 * with their own rule in Part 6.
	 *
	 * @return \Closure(array, string): void
	 */
	public static function pluginRule(): \Closure
		{
		return static function (array $tree, string $where): void
			{
			if (SheetWalker::pages($tree) !== [])
				{
				throw new \RuntimeException($where . ': plugin.cbs adds to named points and draws no page.'
					. ' A module\'s pages are files of their own in pages/, one {page} in each.');
				}
			};
		}

	// ----------------------------------------------------------- internals

	/**
	 * One drawn module's entry, or null.
	 *
	 * @return array{id:string,dir:string,version:string,settings:array<string,int|string>}|null
	 */
	private function entry(string $module): ?array
		{
		foreach ($this->modules() as $m)
			{
			if ($m['id'] === $module)
				{
				return $m;
				}
			}

		return null;
		}

	/**
	 * Whether a page's tree places {part form $action} anywhere.
	 *
	 * @param array<mixed> $tree
	 */
	private static function places(array $tree, string $action): bool
		{
		if (($tree['kind'] ?? null) === 'part' && ($tree['name'] ?? null) === 'form' && ($tree['action'] ?? null) === $action)
			{
			return true;
			}

		foreach ($tree as $value)
			{
			if (is_array($value) && self::places($value, $action))
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * The module list, checked once a request. An entry of the wrong shape is
	 * a fault and is left out. ModuleRegistry::drawn() makes the real list.
	 *
	 * @return list<array{id:string,dir:string,settings:array<string,int|string>}>
	 */
	private function modules(): array
		{
		if ($this->modules !== null)
			{
			return $this->modules;
			}

		$this->modules = [];
		$seen          = [];

		try
			{
			$list = (array) ($this->drawn)();
			}
		catch (\Throwable $e)
			{
			$this->fault('The list of modules on for this account could not be read (' . get_class($e) . ': ' . $e->getMessage()
				. '), so no module drew anything.');

			return $this->modules;
			}

		foreach ($list as $entry)
			{
			$id       = is_array($entry) ? ($entry['id'] ?? null) : null;
			$settings = is_array($entry) ? ($entry['settings'] ?? null) : null;

			if (!is_string($id) || preg_match(self::MODULE_ID, $id) !== 1 || isset($seen[$id])
				|| !is_string($entry['dir'] ?? null) || !is_dir($entry['dir'])
				|| !is_array($settings) || !self::settingsShape($id, $settings))
				{
				$this->fault('A module in the list is not an id (lower-case letters and digits, 2 to 12), a folder that'
					. ' exists and its settings (its own names, each a single value), or is listed twice: '
					. (is_string($id) ? '`' . $id . '`' : 'an entry with no id') . '. It was left out.');

				continue;
				}

			// The version its faults are counted against (ModuleFaults); '' when
			// the list gives none (the shape checks set the list by hand).
			$version = is_string($entry['version'] ?? null) ? $entry['version'] : '';

			$seen[$id]       = true;
			$this->modules[] = ['id' => $id, 'dir' => rtrim($entry['dir'], '/\\'), 'version' => $version, 'settings' => $settings];
			}

		return $this->modules;
		}

	/**
	 * Loads the engine, registers the host (once a process) and makes this
	 * request's loader. False, with the fault said, when it cannot.
	 */
	private function start(): bool
		{
		if ($this->loader !== null)
			{
			return true;
			}

		if ($this->broken)
			{
			return false;
			}

		try
			{
			foreach (self::ENGINE as $class)
				{
				require_once dirname(__DIR__) . '/lib/cbs/' . $class . '.php';
				}

			if (self::$engineOwner === null)
				{
				$host = ($this->host)(
					fn (string $module, string $suffix): ?array => $this->tableInfo($module, $suffix),
					fn (): \DateTimeZone => new \DateTimeZone((string) $this->own()['reader']['zone']),
					// Part 9 step 18b: the form part draws through this object;
					// Part 15 step 25d: with the {data} row it sits beside.
					fn (string $at, array $vars, int $occurrence, string $action, ?array $beside = null): string
						=> $this->form($at, $vars, $occurrence, $action, $beside),
					// Part 10b step 20c: so do the comment and file parts.
					fn (string $part, string $at, array $vars): string => $this->thing($part, $at, $vars),
					// M2 Part 7 (P7-Q1 A): |person asks which project is being drawn.
					fn (): ?int => $this->drawnProject > 0 ? $this->drawnProject : null,
				);

				if (!$host instanceof SheetHostBfm)
					{
					throw new \LogicException('the host closure did not make a SheetHostBfm.');
					}

				SheetHostBfm::register($host);
				self::$engineOwner = $this;
				$this->sheetHost   = $host;
				}
			elseif (self::$engineOwner !== $this)
				{
				throw new \LogicException('the engine already holds another request\'s host in this process (its account and'
					. ' reader), and drawing through it could show that account\'s rows.');
				}

			$this->loader = new SheetLoader($this->savedDir, $this->select);

			return true;
			}
		catch (\Throwable $e)
			{
			$this->broken = true;
			$this->fault('The sheet engine could not start: ' . $e->getMessage() . ' No module drew anything.');

			return false;
			}
		}

	/**
	 * A module's plugin.cbs, read once a request. A module without one adds
	 * nothing to any point, which is not a fault (it may have pages only).
	 *
	 * @param array{id:string,dir:string,tables:array<string,array<string,mixed>>} $module
	 */
	private function readPlugin(array $module): bool
		{
		$id = $module['id'];

		if (isset($this->read[$id]))
			{
			return $this->read[$id];
			}

		$sheet = $module['dir'] . DIRECTORY_SEPARATOR . 'plugin.cbs';

		if (!is_file($sheet))
			{
			return $this->read[$id] = false;
			}

		$where = $id . '/plugin.cbs';
		$ok    = $this->loader->read($id, $sheet, $module['dir'] . DIRECTORY_SEPARATOR . 'install.cbs', $where, self::pluginRule());

		if (!$ok)
			{
			$why  = (string) ($this->loader->failed()[$id][$where] ?? 'it could not be read.');
			$text = str_starts_with($why, $where) ? $why : $where . ': ' . $why;
			$this->fault($text . ' The module adds nothing until it is fixed.');
			$this->keep($module, $text, true);
			}

		if (isset($this->loader->cacheFailed()[$id][$where]))
			{
			// Not a fault: the sheet serves, parsed on every request.
			$this->logger->log('notice', 'Module: ' . $where . ': its parsed tree was not saved (' . $this->loader->cacheFailed()[$id][$where] . ').');
			}

		return $this->read[$id] = $ok;
		}

	/**
	 * What the site knows of a module's table: what SheetHostBfm::scope()
	 * needs, from the $tables closure (the module's install.cbs). Null for a
	 * module not in the list, a table it does not declare, or an install.cbs
	 * that does not read (said as a fault); the host refuses null, so a scope
	 * that cannot be worked out never widens.
	 *
	 * @return array<string,mixed>|null
	 */
	private function tableInfo(string $module, string $suffix): ?array
		{
		foreach ($this->modules() as $entry)
			{
			if ($entry['id'] !== $module)
				{
				continue;
				}

			try
				{
				$info = ($this->tables)($module, $entry['dir'], $suffix);
				}
			catch (\Throwable $e)
				{
				$text = $module . '/install.cbs: its tables could not be worked out (' . $e->getMessage() . ')';
				$this->fault($text . ', so nothing was read from them.');
				$this->keep($entry, $text . '.', true);

				return null;
				}

			return is_array($info) ? $info : null;
			}

		return null;
		}

	/**
	 * `AND col = ?` for a `matching` condition (step 21f), checked against the
	 * table's own columns: ['', []] for none.
	 *
	 * @param array<string,mixed>      $info  tableInfo()
	 * @param array<string,mixed>|null $match
	 * @return array{0:string,1:list<mixed>}
	 */
	private static function matchSql(array $info, string $table, ?array $match): array
		{
		$sql    = '';
		$params = [];

		foreach ((array) $match as $column => $value)
			{
			$column = (string) $column;

			if (preg_match('/\A[a-z][a-z0-9_]*\z/', $column) !== 1 || !isset($info['columns'][$column]))
				{
				throw new \LogicException('`' . $table . '` has no column `' . $column . '` to match.');
				}

			if (!is_scalar($value))
				{
				throw new \LogicException('A value to match `' . $table . '.' . $column . '` is not a single value.');
				}

			$sql      .= ' AND `' . $column . '` = ?';
			$params[] = $value;
			}

		return [$sql, $params];
		}

	/**
	 * A `one_of` list: the rows of a module table the reader may see, by the
	 * table's `shows` column, at most $limit. The table name and the condition
	 * are the host's own (SheetHostBfm::table(), scope()), so the list can
	 * never hold a row a sheet could not read. A row whose shown column is
	 * empty is shown by its number.
	 *
	 * $match (step 21f, `one_of ... matching`): column => this row's value;
	 * only rows with that value are listed, and none when it is null.
	 *
	 * @param array<string,mixed>|null $match
	 * @return list<array{id:int,name:string}>
	 */
	private function rows(string $module, string $table, string $column, int $limit, ?array $match = null): array
		{
		foreach ((array) $match as $value)
			{
			if ($value === null)
				{
				return [];
				}
			}

		if ($this->sheetHost === null)
			{
			throw new \LogicException('A list was asked for before the sheet engine started.');
			}

		if ($limit < 1 || $limit > 1000)
			{
			throw new \LogicException('A list is read 1 to 1000 rows at a time.');
			}

		$info = $this->tableInfo($module, $table);

		if (($info['columns'][$column] ?? null) !== 'text' || preg_match('/\A[a-z][a-z0-9_]*\z/', $column) !== 1)
			{
			throw new \LogicException('`' . $module . '.' . $table . '` has no text column `' . $column . '` to show in a list.');
			}

		[$andSql, $andParams] = self::matchSql((array) $info, $table, $match);

		// P18-Q6 A: on a project page, a list from a table with a `project`
		// column holds only that project's rows (ModulePages::listed() holds the
		// save to the same).
		$project = (int) ($this->drawing['project'] ?? 0);
		$inProj  = $project > 0 ? array_search('project', (array) ($info['columns'] ?? []), true) : false;

		if (is_string($inProj) && preg_match('/\A[a-z][a-z0-9_]*\z/', $inProj) === 1)
			{
			$andSql      .= ' AND `' . $inProj . '` = ?';
			$andParams[]  = $project;
			}

		$name  = $this->sheetHost->table($module, $table);
		$scope = $this->sheetHost->scope($module, $table);
		$out   = [];

		foreach (($this->select)('SELECT `id`, `' . $column . '` AS `shown` FROM `' . $name . '` WHERE (' . $scope['sql'] . ')' . $andSql
			. ' ORDER BY `' . $column . '`, `id` LIMIT ' . $limit, array_merge($scope['params'], $andParams)) as $row)
			{
			$id = (int) ($row['id'] ?? 0);

			if ($id < 1)
				{
				continue;
				}

			$shown = $row['shown'] ?? null;
			$out[] = ['id' => $id, 'name' => $shown === null || $shown === '' ? '#' . $id : (string) $shown];
			}

		return $out;
		}

	/**
	 * Whether a drawn entry's settings are this module's own names, each a
	 * single value, as ModuleRegistry gives them.
	 *
	 * @param array<array-key,mixed> $settings
	 */
	private static function settingsShape(string $id, array $settings): bool
		{
		foreach ($settings as $name => $value)
			{
			if (!is_string($name) || !str_starts_with($name, $id . '_') || !(is_int($value) || is_string($value)))
				{
				return false;
				}
			}

		return true;
		}

	/**
	 * The project record's number among a draw's records (M2 Part 7, |person), or 0 for a draw with none. The
	 * records' shape was checked before the draw (recordFault(), wantedFault()).
	 *
	 * @param array<string,mixed> $records
	 */
	private static function projectOf(array $records): int
		{
		$id = is_array($records['project'] ?? null) ? ($records['project']['id'] ?? null) : null;

		if (is_int($id))
			{
			return max(0, $id);
			}

		return is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 ? (int) $id : 0;
		}

	/**
	 * Why the records a template handed to $point are wrong, or null.
	 *
	 * @param array<array-key,mixed> $records
	 */
	private static function recordFault(string $point, array $records): ?string
		{
		return self::wantedFault(array_values(array_diff(SheetHostBfm::SLOTS[$point][1], self::OWN)), $records);
		}

	/**
	 * Why $records are not exactly the records $wanted, each of its shape, or
	 * null. For a point (recordFault) and for a page kind (page()).
	 *
	 * @param list<string>           $wanted
	 * @param array<array-key,mixed> $records
	 */
	private static function wantedFault(array $wanted, array $records): ?string
		{
		foreach (array_keys($records) as $name)
			{
			if (in_array($name, self::OWN, true) || $name === 'words' || $name === 'setting')
				{
				return 'it was handed `' . $name . '`, which the site fills itself.';
				}

			if (!in_array($name, $wanted, true))
				{
				return 'it was handed `' . $name . '`, which this point does not carry ('
					. ($wanted === [] ? 'it takes nothing beyond reader and account' : 'it takes ' . implode(', ', $wanted)) . ').';
				}
			}

		foreach ($wanted as $name)
			{
			if (!array_key_exists($name, $records))
				{
				return 'it was not handed `' . $name . '`.';
				}

			$fault = self::shapeFault($name, $records[$name]);

			if ($fault !== null)
				{
				return $fault;
				}
			}

		return null;
		}

	/**
	 * Why a record is not one SheetHostBfm::VARIABLES describes, or null.
	 */
	private static function shapeFault(string $name, mixed $record): ?string
		{
		$fields = SheetHostBfm::VARIABLES[$name];

		if (!is_array($record))
			{
			return '`' . $name . '` is ' . get_debug_type($record) . ', not a record.';
			}

		$keys    = array_map('strval', array_keys($record));
		$missing = array_values(array_diff($fields, $keys));
		$extra   = array_values(array_diff($keys, $fields));

		if ($missing !== [] || $extra !== [])
			{
			return '`' . $name . '` must have exactly the fields ' . implode(', ', $fields)
				. ($missing !== [] ? '; it lacks ' . implode(', ', $missing) : '')
				. ($extra !== [] ? '; it has ' . implode(', ', $extra) . ' as well' : '') . '.';
			}

		foreach ($record as $field => $value)
			{
			if ($value !== null && !is_scalar($value))
				{
				return '`' . $name . '.' . $field . '` is ' . get_debug_type($value) . ', not a single value.';
				}
			}

		return null;
		}

	/**
	 * What the host and the sheets reported since $host and $sheet were
	 * counted: logged, and counted on $module's row when it is a module's
	 * (null: after every module had drawn, logged only). Moves both counts on.
	 *
	 * @param array{id:string,version:string}|null $module
	 */
	private function collect(?array $module, int &$host, int &$sheet): void
		{
		$hosts   = SheetWalker::hostFaults();
		$reports = SheetWalker::reports();

		foreach (array_merge(array_slice($hosts, $host), array_slice($reports, $sheet)) as $text)
			{
			$this->fault((string) $text);

			if ($module !== null)
				{
				$this->keep($module, (string) $text, false);
				}
			}

		$host  = count($hosts);
		$sheet = count($reports);
		}

	/**
	 * One fault of one module, counted on its row (ModuleFaults): $sheet when
	 * one of its sheets stopped reading, which sets it Faulty site-wide.
	 *
	 * @param array{id:string,version:string} $module
	 */
	private function keep(array $module, string $text, bool $sheet): void
		{
		if ($this->kept === null)
			{
			return;
			}

		$sheet
			? $this->kept->sheet($module['id'], $module['version'], $text)
			: $this->kept->counted($module['id'], $module['version'], $text);
		}

	/** One fault: kept for this request, and logged once. */
	private function fault(string $text): void
		{
		if (in_array($text, $this->faults, true))
			{
			return;
			}

		$this->faults[] = $text;
		$this->logger->log('warning', 'Module: ' . $text);
		}
	}
