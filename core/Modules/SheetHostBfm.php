<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use CodeBaseEngine\SheetFilterCall;
use CodeBaseEngine\SheetHost;
use CodeBaseEngine\SheetHostReads;
use CodeBaseEngine\SheetRegistry;

// Engine 1.7.0 (M2 Part 1 step 1c): this class implements SheetHostReads,
// which is new. Every caller loads SheetHost.php before this file (the
// autoloader cannot find the engine), and several (ModulePoints::points(),
// the self-tests) load nothing else; loading the second interface here keeps
// all of them working unchanged. The review copy in the CodeBase Engine
// folder has no lib/cbs/ beside it: check 3040 loads the interface first.
if (!interface_exists(SheetHostReads::class, false))
	{
	require_once dirname(__DIR__) . '/lib/cbs/SheetHostReads.php';
	}

/**
 * What BlueFusionMetrics gives the sheet engine: its services and its own
 * words (M1-BUILDPLAN.md section 4, Part 3; M1-P3-QUESTIONS-PROPOSED.md).
 *
 * BLUEFUSIONMETRICS' FILE, NOT THE ENGINE'S. The engine (SheetRegistry,
 * SheetHost and the Sheet*.php files that arrive by copy-in, Part 4) names
 * nothing of ours; this is where we plug in. A copy for review sits in the
 * CodeBase Engine folder at hosts/bluefusionmetrics/core/, as phpBible's
 * does, and check 3040 there reads that copy. The list a module author reads
 * is hosts/bluefusionmetrics/vocabulary.md.
 *
 * Registered once per request, before any sheet is read (Part 4 wires it;
 * nothing calls it before then). A sheet can name nothing that is not
 * registered here or in the engine (Q10 A).
 *
 * ---------------------------------------------------------------------------
 * WHAT IS NOT HERE YET, AND WHY
 * ---------------------------------------------------------------------------
 * A word is registered in the Part that makes it work (P3 correction 5): a
 * registered word that does nothing would let a sheet load and then print
 * nothing. There is no |label filter: P14-Q12 A put $words in its place
 * (below). There is no pager part: `{data}` has no paging, and no
 * person_picker part: a form draws its own list of people (P9-Q6 A).
 *
 * ---------------------------------------------------------------------------
 * |project (M2 Part 3 step 3d, 3d-Q1 A)
 * ---------------------------------------------------------------------------
 * A project's name from its number: `{c.course|project}`. A `project` column
 * holds a number, and no sheet can read the projects table, so a page with no
 * $project (a home block, a site page) could not otherwise name one. Prints
 * nothing for an empty value and for a project the reader may not see (the
 * same list every module read is held to, Permissions::visibleProjectIds):
 * the row it came from was already held to that list, so nothing is
 * reported. A value that is not a whole number is
 * reported. The names come from $projectNames, asked once a request for every
 * project on the list (one query), never for one the reader may not see.
 *
 * ---------------------------------------------------------------------------
 * |person (M2 Part 7, P7-Q1 A)
 * ---------------------------------------------------------------------------
 * A person's name from their number: `{g.pupil|person}`. A `person` column
 * holds a number, and no sheet can read the users table. Prints the name, as
 * text, only for someone the reader may see here: the reader, someone they
 * are responsible for (a parent's child), or, on a drawing with a project
 * whose members the reader may see (members.view), anyone with a membership
 * row there, their own or from a project above, as the project's members
 * page lists them (a removed member included: the page lists them too).
 * While someone acts for another, the person acted for decides. Anyone else,
 * and an empty value, print nothing and are not reported (a row's person is
 * not a fault). A value that is not a whole number is reported.
 *
 * Which project is the drawing's comes from the $drawnProject closure
 * (ModulePoints: the project record of the point or page being drawn); the
 * names from $personNames, asked once a request for each project (none: the
 * reader and those they are responsible for only). Without $personNames,
 * |person prints nothing (the upload check's host, the self-tests' hosts).
 *
 * ---------------------------------------------------------------------------
 * $words (M1 Part 14 step 24b, P14-Q12 A)
 * ---------------------------------------------------------------------------
 * One record, on every named point and every page kind, after their own
 * variables and before $setting: the site's words for its own things
 * (WORD_FIELDS), in the heading form ("Course", "Courses"), as Core\Words\
 * Words picks them for the drawing's project ($project's kind; the account's
 * words where there is no project). The site fills it; a template never
 * hands it over. A sheet writes `{$words.projects|lower}` mid-sentence; the
 * engine's |lower lowers the whole word, so "UK office" prints "uk office"
 * there (P14-Q12 A's con, accepted). Registered always, so adding it changed
 * the seal once and every saved tree was read again.
 *
 * ---------------------------------------------------------------------------
 * EVENTS (M1 Part 11 step 21c; engine 1.3.0; P11-Q1 A)
 * ---------------------------------------------------------------------------
 * What a module's `{on <event> run <action> with ...}` may react to:
 *
 *   core's seven   `core.` and the activity log's own name (EVENTS below),
 *                  each with the values it carries
 *   a module's     every log line of every ready module (module.json `log`,
 *   own lines      osh.answer.added), each carrying person, project and row;
 *                  handed in as the $moduleLines closure
 *                  (ModuleRegistry::eventLines()), as $setting's fields are
 *
 * A value is named after the column type it fills (the engine's rule):
 * `$event.person` goes only into a `person` column, `project` into
 * `project`, `item` into `item`, and `row` (the module row its own line is
 * about) into a column of a `row` type, which here is `id`.
 *
 * The engine reads every module's lines; which of them a module may react to
 * (only its own: P11-Q1 A, never another module's) is ModuleCheck's rule at
 * upload. Installing or removing a module with log lines changes the seal,
 * so every saved tree is read again once, as with $setting.
 *
 * `id` IS THE ROW TYPE (P9-Q11 A): `one_of` stands only on an `id` column.
 *
 * ---------------------------------------------------------------------------
 * THE SITE'S WORDS IN {action} (M1 Part 12 step 22c; engine 1.4.0; CQ1 A)
 * ---------------------------------------------------------------------------
 * Rules a save must pass that a sheet cannot say (WORDS below). The engine
 * reads each word's line and its shape and hands it on in plan()'s `words`;
 * what the words name, and whether they fit, is ModuleCheck's at upload
 * (step 9d), and what they do is the save's (step 22d):
 *
 *   at_least        change, set. `at_least 30 seconds`, `at_least
 *                   osh_wait seconds`, either with `per step`: not sooner
 *                   than that after the row was made (its created_at,
 *                   P12-Q4 A). A number, or one of the module's own int
 *                   settings (P12-Q5 A); `per step` multiplies it by the
 *                   steps all_steps_seen counts on the same action
 *   all_steps_seen  change, set. `all_steps_seen question by quiz, answer
 *                   by sitting, right choice.correct`: every step (a
 *                   question row with the row's own `quiz`, made no later
 *                   than the row and not in the bin, P12-Q6 A) has an
 *                   answer row pointing at the row whose chosen value
 *                   (`choice`) is a row with its flag (`correct`) set,
 *                   judged at the save (P12-Q7 A)
 *   self_reported   add, change, set; takes nothing. Every row the action
 *                   saves is marked as the person's own report, in the
 *                   column the site adds to a table module.json marks
 *                   `self_reported` (P12-Q8 A)
 *   opens           add; takes nothing (M2 Part 2 step 2a, M2-Q8 A). After
 *                   the save the browser goes to the new row's own page
 *                   (Verbs\Opens)
 *   for             add; `for pupil`, one person field of the action (M2
 *                   Part 2 step 2b, M2-Q13 A). The new row of an owned table
 *                   belongs to the person chosen there, not the saver; only
 *                   holders of the table's "see all" may use it
 *                   (Verbs\ForPerson). Its second shape, `for pupil from
 *                   enrollment` on an add saying `beside enrollment` (M2
 *                   Part 7 step 7b, P7-Q4 A): the person is the owner of
 *                   the row the form sits beside, filled by the site
 *
 * all_steps_seen's last group has a second form (M2 Part 2 step 2d, M2-Q9 A):
 * `right <column> <value>`, a step counting as right when an answer of it
 * holds <value> in <column>, a `choices` field of the answers (`right knew
 * yes`, for hidden-answer mode, where there is no choice to pick).
 *
 * No word takes a quoted value or a `$` path (the engine's rule), so nothing
 * from the page or a person reaches one.
 *
 * ---------------------------------------------------------------------------
 * THE FORM PART (M1 Part 9, P9-Q1 A)
 * ---------------------------------------------------------------------------
 * `{part form <action>}` on a site or project page draws that action's form.
 * Registered here so every sheet is read with the same words (a page that
 * places it parses whether or not it is being drawn); the markup comes from
 * the $form closure, which ModulePoints hands in when it draws a module's own
 * page. A host made without one (checking a module, drawing a named point)
 * throws when asked, so the engine prints nothing and records a host fault:
 * a form never appears where nothing could take its post.
 *
 * A FORM BESIDE ITS ROW (M1 Part 15 step 25d; engine 1.5.0; P15-Q3 A): an
 * action saying `beside <column>` is placed inside `{each q in <set>}` over
 * a {data} set of the column's `one_of` table, and the engine hands the form
 * part the row it sits beside as a sixth argument. The $form closure gets it
 * too (ModulePoints::form): the form carries the row's id, and the save
 * fills <column> with it only if the page, drawn again for the reader,
 * places that action's form beside that same row.
 *
 * ---------------------------------------------------------------------------
 * BEHAVIOR VERBS (M1 Part 15 step 25d; engine 1.5.0; P15-Q2 A)
 * ---------------------------------------------------------------------------
 * reveal, step, requeue and post (BEHAVIORS below): the engine reads each
 * {behavior} and its fields' shapes, and SheetWalker::behaviors() hands them
 * on; ModuleCheck holds what they name to the page at upload, and the site's
 * script performs them. Registering them changed the seal once, so every
 * saved tree was read again.
 *
 * ---------------------------------------------------------------------------
 * THE THING PARTS (M1 Part 10b, P10b-Q5 A)
 * ---------------------------------------------------------------------------
 * `{part comments}`, `{part tags}` and `{part files}` place core's own
 * thread, tag boxes and file list for the page's row. Project pages only;
 * ModuleCheck holds each to the row's own page (`tables.<t>.page`) and
 * requires it there when the table takes it. Registered in step 20a so the
 * upload check can read them. The markup comes from the $thing closure
 * (step 20c: comments and files; 20d: tags), which ModulePoints hands in
 * and fills only while it draws a row's own page with core's thread, file
 * list or tag boxes already worked out for that row (ModulePages, the page
 * functions). A host made without one, or a part asked for anywhere else,
 * throws: the engine prints nothing and records a host fault, as the form
 * part does with no $form.
 *
 * M2 Part 3 step 3g (P3-Q2 A): a table may name a second page
 * (`tables.<t>.second_page`) where these parts may also go; ModuleCheck
 * holds them to either page.
 *
 * ---------------------------------------------------------------------------
 * THE LINK PART (M2 Part 3 step 3g, P3-Q2 A)
 * ---------------------------------------------------------------------------
 * `{part link}` places the page's `link` (module.json `pages[].link`: "to",
 * another page of the module, and "says", its words) as one paragraph with
 * one link, drawn only for a reader the page it goes to lets in, and as
 * nothing for anyone else. Site and project pages. Like the thing parts it
 * takes nothing after its name (the engine's parts take nothing or an
 * action), so where it goes is module.json's; ModuleCheck holds a page with
 * a `link` to placing it once, and refuses it on a page without one. The
 * markup comes through the same $thing closure, which ModulePoints answers
 * from the link ModulePages works out for the page being drawn. Registering
 * it changed the seal once, so every saved tree was read again.
 *
 * ---------------------------------------------------------------------------
 * THE QUIZ CHECK PART (M2 Part 5 step 5b, M2-Q10 A)
 * ---------------------------------------------------------------------------
 * `{part quiz_check}` places the R1-R4 writing checks (core's QuizCheck, a
 * port of SystematicTheology.us's audit-quiz.py) for the quiz the page is
 * about: the questions and choices module.json's `quiz_check` names, read
 * as the reader may read them. Project pages only. It takes nothing after
 * its name; ModuleCheck (step 9j) holds it to pages whose `row` is
 * `quiz_check`'s quiz table, once a page, and refuses it in a module that
 * says no `quiz_check`. The markup comes through the same $thing closure,
 * which ModulePoints answers from what ModulePages works out for the page.
 * Registering it changed the seal once, so every saved tree was read again.
 *
 * ---------------------------------------------------------------------------
 * THE IMPORT PART (M2 Part 6 step 6a, M2-Q11 A)
 * ---------------------------------------------------------------------------
 * `{part import}` places an "Import questions" link to core's import page for
 * the quiz the page is about (/projects/<p>/rows/<id>/<quiz table>/<row>/
 * import), drawn only for a reader holding the `allow` of both of module.json
 * `import`'s add actions in the project; '' for anyone else. Project pages
 * only, no argument. ModuleCheck (step 9k) holds it as {part quiz_check} is
 * held, and refuses it in a module that says no `import`. Through the same
 * $thing closure. Registering it changed the seal once.
 *
 * ---------------------------------------------------------------------------
 * THE ADD-MEMBERS PART (M2 Part 7 step 7a, P7-Q3 A)
 * ---------------------------------------------------------------------------
 * `{part add_members}` lists the project's members (their own row or from a
 * project above) who hold module.json `add_members`' `holding` permission
 * there and have no row of its action's table yet, and draws one button that
 * adds a row for each through that action, `for` each of them. Drawn only for
 * a reader holding the action's `allow` and the table's "see all" in the
 * project; '' for anyone else. Project pages only, no argument. ModuleCheck
 * (step 9l) holds it to once a page, refuses it in a module that says no
 * `add_members`, and holds the action to its shape. Through the same $thing
 * closure. Registering it changed the seal once.
 *
 * ---------------------------------------------------------------------------
 * $setting (M1 Part 5 step 11, P-8 A)
 * ---------------------------------------------------------------------------
 * One record whose fields are every setting of every ready module on the
 * site (ModuleRegistry::settingNames(), osh_pass_mark and the like), handed
 * in as the $settingNames closure. It is registered only when there is at
 * least one: the engine refuses a record with no fields. When registered it
 * is added to every named point and every page kind, after their own
 * variables, so any module sheet may read its own settings. ModulePoints
 * fills, for each module it draws, that module's fields and leaves every
 * other module's empty (the 4b.1 render rule prints nothing for them).
 *
 * Installing or removing a module with settings changes the fields, so the
 * seal, so every saved tree is read again once (P-8 A's con, accepted).
 *
 * ---------------------------------------------------------------------------
 * THE SERVICES TAKE CLOSURES, NOT CORE CLASSES
 * ---------------------------------------------------------------------------
 * The account, the reader's projects and zone, and what the site knows of a
 * module's tables are handed in as closures, so check 3040 can run this file
 * with stand-ins and no database of BlueFusionMetrics'. Each is asked once a
 * request and remembered: this object lives for one request (TenantContext's
 * rule: a request belongs to one account for its whole life).
 *
 * Core classes are named only inside closure and method bodies (Markdown),
 * so loading this file loads nothing else of core's (the engine's
 * SheetHostReads interface, above, when it is not loaded yet).
 *
 * ---------------------------------------------------------------------------
 * READING A NEEDED MODULE'S TABLES (engine 1.7.0, M2 Part 1 step 1c)
 * ---------------------------------------------------------------------------
 * A sheet's {data} may say `from <module>.<table>` (M2-BUILDPLAN.md section
 * 4; vocabulary.md section 19). The engine asks this host, through
 * SheetHostReads:
 *
 *   mayRead(reader, owner)  true only when the owner is in the reader's
 *                           module.json `needs` and both are drawn for this
 *                           account (on, ready, and every module they need
 *                           drawn too: ModuleRegistry::drawn()'s rules). From
 *                           the $needs closure, which answers from what the
 *                           request already read (drawnManifests()): the
 *                           engine asks before every query, so no query here.
 *                           No closure (the upload check's host until step
 *                           2c, the self-tests' hosts): false, every
 *                           qualified name refused.
 *   columnsOf(owner, table) the owner's install.cbs columns as typed, from
 *                           the same $tableInfo closure scope() reads; null
 *                           for a table the owner does not declare. The
 *                           columns the site adds are not listed: the engine
 *                           adds `id` and `created_at` itself.
 *
 * Then table() and scope() are asked with the OWNER's id, unchanged: the
 * owner's account, project and item columns, bin, and on an owned table the
 * owner rule with the owner's own "see all" (its module.json). So a reader
 * module sees exactly the rows the owner's own sheet would show the same
 * person, and never more.
 */
final class SheetHostBfm implements SheetHost, SheetHostReads
	{
	/**
	 * Column types: name => [the column underneath, the registry's facts].
	 *
	 * BIGINT UNSIGNED for every reference (P3 correction 1): core ids are
	 * BIGINT UNSIGNED, and MySQL and MariaDB refuse a foreign key between
	 * columns of different sizes. `refers` is read by Part 5's table builder,
	 * which adds the foreign key, ON DELETE CASCADE (P-3 A). `id` points at a
	 * row of the module's own tables, so it has no `refers`.
	 *
	 * `number` marks what Part 7's summary words may sum or average. An id is
	 * a number underneath and not a quantity, so the four references are not.
	 * `row` (engine 1.3.0, P9-Q11 A) marks `id` as a row of the module's own
	 * tables: `one_of` stands on it, and a reaction's `$event.row` fills it.
	 */
	public const TYPES = [
		'id'      => ['BIGINT UNSIGNED', ['row' => true]],
		'project' => ['BIGINT UNSIGNED', ['refers' => 'projects']],
		'item'    => ['BIGINT UNSIGNED', ['refers' => 'items']],
		'person'  => ['BIGINT UNSIGNED', ['refers' => 'users']],
		'when'    => ['DATETIME', []],
		'day'     => ['DATE', []],
		'text'    => ['VARCHAR(%d)', ['length' => 1000]],
		'note'    => ['MEDIUMTEXT', []],
		'count'   => ['INT UNSIGNED', ['number' => true]],
		'number'  => ['DECIMAL(12,4)', ['number' => true]],
		'flag'    => ['TINYINT(1)', []],
	];

	/**
	 * Columns the site adds to every module table, which a sheet may read and
	 * never declare (Part 5 refuses one in install.cbs). person_id only on a
	 * table declared owned; deleted_at and deleted_by_id, the bin's, on every
	 * one (Part 10 step 19a, ModuleTables); added_by_id on every one, and the
	 * comment-closing columns on a table that takes comments (Part 10b step
	 * 20a); self_reported on a table module.json marks so (Part 12 step 22c).
	 */
	public const HOST_COLUMNS = ['id', 'account_id', 'created_at', 'updated_at', 'person_id', 'deleted_at', 'deleted_by_id', 'added_by_id',
		'comments_closed_at', 'comments_closed_by_id', 'self_reported'];

	/**
	 * The site's own columns a {data} may name (engine 1.6.0, P15-Q14 A):
	 * name => the column type the site builds it as (ModuleTables: the row's
	 * id, BIGINT UNSIGNED, and the moment it was made, DATETIME in UTC). A
	 * {data} may order, filter, key, group and count by them; nothing in a
	 * sheet writes them (the engine refuses each at its line: a {table}
	 * column, a key, `fields`, `with`, `beside`, `matching`). Every other
	 * column in HOST_COLUMNS stays unreadable in a {data}: a bin's, an
	 * owner's or a closing column is the site's business, never a sheet's
	 * condition. Registered after the types, which they name; adding them
	 * changed the seal once (words()['columns']).
	 */
	public const SITE_COLUMNS = ['id' => 'id', 'created_at' => 'when'];

	/** The parts that place core's things for the page's row (P10b-Q5 A), in this order. */
	public const THING_PARTS = ['comments', 'tags', 'files'];

	/** The part that places a page's `link` (M2 Part 3 step 3g, P3-Q2 A). */
	public const LINK_PART = 'link';

	/** The part that places the R1-R4 writing checks for the page's quiz (M2 Part 5 step 5b). QuizCheck::NAME holds the same. */
	public const QUIZ_CHECK_PART = 'quiz_check';

	/** The part that places the "Import questions" link for the page's quiz (M2 Part 6 step 6a). */
	public const IMPORT_PART = 'import';

	/** The part that adds a row for every member holding a permission who has none (M2 Part 7 step 7a, P7-Q3 A). */
	public const ADD_MEMBERS_PART = 'add_members';

	/**
	 * Core's events (M1-BUILDPLAN.md section 4, as vocabulary.md section 9
	 * names them: `core.` and the activity log's own action) => the values
	 * each carries, in the order BFM Cron hands them over (Part 11 step 21d).
	 * `person` is the person the event is about (the member added or removed)
	 * or, where there is none, the person who did it; a reaction runs as that
	 * person (P11-Q2 A). A file may be on no item, so core.file.added carries
	 * none.
	 */
	public const EVENTS = [
		'core.member.added'       => ['person', 'project'],
		'core.member.removed'     => ['person', 'project'],
		'core.project.archived'   => ['person', 'project'],
		'core.project.unarchived' => ['person', 'project'],
		'core.item.created'       => ['person', 'project', 'item'],
		'core.item.completed'     => ['person', 'project', 'item'],
		'core.file.added'         => ['person', 'project'],
	];

	/** What a module's own log line carries as an event: whose work, its project, and the module row it is about. */
	public const LINE_VALUES = ['person', 'project', 'row'];

	/**
	 * A module log line's name (ModuleManifest::LOG_NAME, written out here so
	 * this file loads nothing of core's): the module's id, a dot, more words.
	 */
	private const LINE = '/\A[a-z][a-z0-9]{1,11}(\.[a-z][a-z0-9_]*)+\z/';

	/**
	 * The site's words in {action} (M1 Part 12 step 22c; see the header):
	 * name => SheetRegistry::word()'s spec. The kinds are the regardless
	 * list's: at_least and all_steps_seen measure a row that already exists
	 * (P12-Q4 A), and nothing marks a row it removes. And one in {field}
	 * (M2 Part 3 step 3h, P3-Q3 A): no_loop, on an `id` column `one_of` its
	 * own table, refuses a save whose value names the row itself or leads
	 * back to it by following the same column (ModulePages::loops()).
	 */
	public const WORDS = [
		'at_least'       => ['on' => 'action', 'kinds' => ['change', 'set'], 'takes' => 'words'],
		'all_steps_seen' => ['on' => 'action', 'kinds' => ['change', 'set'], 'takes' => 'words'],
		'self_reported'  => ['on' => 'action', 'kinds' => ['add', 'change', 'set'], 'takes' => null],
		// M2 Part 2 steps 2a and 2b (M2-Q8 A, M2-Q13 A): registering them changes the seal once.
		'opens'          => ['on' => 'action', 'kinds' => ['add'], 'takes' => null],
		'for'            => ['on' => 'action', 'kinds' => ['add'], 'takes' => 'words'],
		// M2 Part 7 step 7a (P7-Q5 A): an add refused when a row already holds the same values; changes the seal once.
		'once'           => ['on' => 'action', 'kinds' => ['add'], 'takes' => 'words'],
		// M2 Part 3 step 3h (P3-Q3 A): a field naming another row of its own table may not lead back to the row.
		'no_loop'        => ['on' => 'field', 'takes' => null],
	];

	/**
	 * The site's behavior verbs (M1 Part 15 step 25d; engine 1.5.0; P15-Q2 A):
	 * name => SheetRegistry::behavior()'s spec. What each does is the site's
	 * script (public/themes/default/js/behaviors.js, step 25e; post 25f); what
	 * each field may name is ModuleCheck's at upload (step 9e). A `class` field
	 * is one class name the page's own markup writes, never a selector
	 * (P15-Q4 A); an action field names an action the page places.
	 *
	 *   reveal   content held back and the control that shows it, paired
	 *            inside the same `within` element (P15-Q7 A)
	 *   step     one `items` element at a time; `progress` shows "3 of 12";
	 *            `done` is held back until the last item (P15-Q8 A)
	 *   requeue  an item whose form for `action` is accepted with `field`
	 *            holding one of `values` goes to the end (P15-Q9 A)
	 *   post     an item's form for `action` is sent in the background
	 *            (P15-Q10 A)
	 *   check    an item's answer for `action` is compared in the browser with
	 *            a keyed hash of each right choice, a `flag` column named by
	 *            `right <table>.<flag>` (M1 Part 16 step 26a, P15-Q12 A): right,
	 *            the item leaves; wrong, the right choice is marked and the
	 *            item goes to the end. The answer is still sent by `post`, and
	 *            the server still judges (ModuleCheckKeys)
	 *
	 * The engine's own choice, tip and dismiss are refused at upload (P15-Q6 A).
	 */
	public const BEHAVIORS = [
		'reveal'  => ['fields' => [
			'content' => ['kind' => 'class', 'required' => true],
			'control' => ['kind' => 'class', 'required' => true],
			'within'  => ['kind' => 'class', 'required' => true],
		]],
		'step'    => ['fields' => [
			'items'    => ['kind' => 'class', 'required' => true],
			'progress' => ['kind' => 'class'],
			'done'     => ['kind' => 'class'],
		]],
		'requeue' => ['fields' => [
			'items'  => ['kind' => 'class', 'required' => true],
			'action' => ['kind' => 'name', 'required' => true],
			'field'  => ['kind' => 'name', 'required' => true],
			'values' => ['kind' => 'strings', 'required' => true],
		]],
		'post'    => ['fields' => [
			'action' => ['kind' => 'name', 'required' => true],
		]],
		'check'   => ['fields' => [
			'items'  => ['kind' => 'class', 'required' => true],
			'action' => ['kind' => 'name', 'required' => true],
			'right'  => ['kind' => 'dotted', 'required' => true],
		]],
	];

	/** The class an item's own "next" control carries for `step` (P15-Q8 A): fixed, not a field. */
	public const STEP_NEXT = 'next';

	/** The page values an action's `with` may take (P9-Q4 A): the page's own row, its project, the reader. */
	public const WITH = ['$at.id', '$project.id', '$reader.id'];

	/** The column type each page value fills (ModuleCheck holds `with` to it). */
	public const WITH_TYPES = ['$at.id' => 'id', '$project.id' => 'project', '$reader.id' => 'person'];

	/** A setting name (ModuleManifest): the module id, _, and more. */
	private const SETTING = '/\A[a-z][a-z0-9]{1,11}_[a-z0-9_]+\z/';

	/**
	 * Variables. Every one is a record: a sheet reads only the fields named
	 * here (4b.1), whatever else a page hands over. $setting is not here:
	 * its fields are the site's modules' (see the header).
	 *
	 *   $reader   the person the page is drawn for; zone is theirs, else the
	 *             account's (UserAccessStore::timezone)
	 *   $item     items have levels, not kinds (P3 correction 3); level is
	 *             the level's name in that project; at most one of due_on
	 *             (a day) and due_at (a moment, UTC) is set (ItemDates)
	 *   $person   the person a person.* point is about
	 *   $at       a module page's own number from its address (P-7 A)
	 *   $event    the entry a mail page is about. A reaction's `$event.<value>`
	 *             is not this variable: it names a value of the event (EVENTS,
	 *             LINE_VALUES), checked by the engine at upload
	 *   $today    (M2 Part 8 step 8a2, P8-Q5 A) on a module's site and project
	 *             pages: the reader's own date in their zone, and the Monday
	 *             and Sunday of its week, each Y-m-d, so a `where` can say
	 *             `on between $today.week_start and $today.week_end`.
	 *             Worked out by ModulePoints from $reader's zone
	 */
	public const VARIABLES = [
		'reader'  => ['id', 'name', 'zone'],
		'account' => ['name'],
		'project' => ['id', 'name', 'kind', 'archived'],
		'item'    => ['id', 'title', 'level', 'due_on', 'due_at', 'done'],
		'person'  => ['id', 'name'],
		'at'      => ['id'],
		'event'   => ['person', 'project', 'item'],
		'today'   => ['day', 'week_start', 'week_end'],
	];

	/**
	 * $words' fields (see the header): each of the site's seven words, singular
	 * then plural (Core\Words\Words::KEYS, written out here so this file loads
	 * nothing of core's). Not in VARIABLES: the site fills it, as $setting.
	 */
	public const WORD_FIELDS = ['project', 'projects', 'item', 'items', 'member', 'members', 'discussion', 'discussions',
		'file', 'files', 'folder', 'folders', 'comment', 'comments'];

	/**
	 * Named points (Q6 A): name => [markup category, variables in the order
	 * @plugins hands them over]. Part 6 makes themes/default fire each.
	 */
	public const SLOTS = [
		'home.blocks'     => ['flow', ['reader', 'account']],
		'project.tabs'    => ['phrasing', ['reader', 'account', 'project']],
		'project.sidebar' => ['flow', ['reader', 'account', 'project']],
		'project.after'   => ['flow', ['reader', 'account', 'project']],
		'item.after'      => ['flow', ['reader', 'account', 'project', 'item']],
		'item.sidebar'    => ['flow', ['reader', 'account', 'project', 'item']],
		'person.details'  => ['flow', ['reader', 'account', 'person']],
		'account.tabs'    => ['phrasing', ['reader', 'account']],
	];

	/** Load scopes: `load project` promises the set depends on $project alone (P2-Q2 A). */
	public const SCOPES = [
		'project' => ['project'],
	];

	/**
	 * Page kinds for a module's own pages (P-6 A: one sheet file each). The
	 * theme's layout.tpl draws the frame; a page draws its <article>.
	 * `mail` is an email's body, so flow.
	 *
	 * The set `projects` (M2 Part 8 step 8a2, P8-Q3 A), on site and project
	 * pages: every project the reader may see, ordered by name, each with
	 * id, name, kind (empty for a plain project and for one whose kind's
	 * module is off here, as $project.kind) and parent (its parent's id only
	 * when the reader may see the parent, else empty). Supplied by
	 * ModulePoints; read only by walking it (the engine's rule for a kind's
	 * sets), so a sheet walks the School years and, inside, the Courses whose
	 * parent is each.
	 */
	public const PROJECTS_SET = ['id', 'name', 'kind', 'parent'];

	public const PAGES = [
		'site'    => ['variables' => ['reader', 'account', 'at', 'today'], 'sets' => ['projects' => self::PROJECTS_SET], 'markup' => 'page',
			'parts' => ['form' => 'page', 'link' => 'page']],
		'project' => ['variables' => ['reader', 'account', 'project', 'at', 'today'], 'sets' => ['projects' => self::PROJECTS_SET],
			'markup' => 'page', 'parts' => ['form' => 'page',
			'comments' => 'page', 'tags' => 'page', 'files' => 'page', 'link' => 'page', 'quiz_check' => 'page', 'import' => 'page',
			'add_members' => 'page']],
		'mail'    => ['variables' => ['reader', 'account', 'event'], 'markup' => 'flow'],
	];

	/**
	 * |date's formats: name => [for a day, for a moment]. Core's own: a day
	 * as projects_day() prints it, a moment as people_time(), the long day
	 * as the copy page's anchor. null: that format cannot print that value.
	 */
	public const DATE_FORMATS = [
		'short' => ['M j, Y', 'M j, Y g:i A'],
		'long'  => ['l, M j, Y', 'l, M j, Y g:i A'],
		'time'  => [null, 'g:i A'],
		'day'   => ['M j, Y', 'M j, Y'],
	];

	/** A module id (module.json): lower letters and digits, 2 to 12. */
	private const MODULE_ID = '/\A[a-z][a-z0-9]{1,11}\z/';

	/** A table suffix or column name as a sheet writes it. */
	private const NAME = '/\A[a-z][a-z0-9_]*\z/';

	/** How many tables a chain of `names` may lead through before a read refuses (M2 Part 3 step 3i). */
	private const NAMES_DEPTH = 5;

	private ?int $account = null;

	/** @var list<int>|null */
	private ?array $projects = null;

	/** @var list<int>|null */
	private ?array $itemProjects = null;

	private ?\DateTimeZone $readerZone = null;

	/** @var list<string>|null */
	private ?array $settings = null;

	/** @var list<string>|null */
	private ?array $lines = null;

	/** @var array<string,array{people:list<int>,all:bool,projects:list<int>}> owned tables' facts, by see_all and scope */
	private array $owners = [];

	/** @var array<int,string>|null the visible projects' names, by number (|project) */
	private ?array $projectNameList = null;

	/** @var array<int,array<int,string>> the names |person may print, by the drawing's project (0: none), then person */
	private array $personNameLists = [];

	/**
	 * @param \Closure():int                 $accountId      TenantContext::accountId()
	 * @param \Closure():list<int>           $projectIds     projects the reader may see (Permissions::visibleProjectIds)
	 * @param \Closure():list<int>           $itemProjectIds of those, the ones whose items the reader may see (item.view)
	 * @param \Closure(string,string):?array $tableInfo      what the site knows of a module table, or null for none:
	 *                                                       ['shipped' => bool, 'columns' => [name => type]]
	 * @param \Closure():\DateTimeZone       $zone           the reader's zone
	 * @param (\Closure():list<string>)|null  $settingNames   the fields of $setting (ModuleRegistry::settingNames);
	 *                                                       null or none: no $setting
	 * @param (\Closure(string,array,int,string,?array):string)|null $form draws `{part form <action>}`: where it is
	 *                                                       placed, the page's values, the occurrence, the
	 *                                                       action's name, the {data} row it sits beside or
	 *                                                       null (ModuleForms); null: no form drawn
	 * @param (\Closure(?string,bool):array)|null $ownerFacts whose rows of an `owned` table the reader sees,
	 *                                                       given its see_all and whether it has a `project`
	 *                                                       column (OwnerRule::facts, Part 10 step 19c); null:
	 *                                                       an owned table is never read
	 * @param (\Closure(string,string,array):string)|null $thing draws `{part comments}`, `{part files}` (and in
	 *                                                       20d `{part tags}`): the part, where it is placed,
	 *                                                       the page's values (ModulePoints::thing, Part 10b
	 *                                                       step 20c); null: none is drawn
	 * @param (\Closure():list<string>)|null $moduleLines   every module log line a reaction may name
	 *                                                       (ModuleRegistry::eventLines, Part 11 step 21c);
	 *                                                       null: core's events only
	 * @param (\Closure(string):?list<string>)|null $needs  the modules a module needs (its module.json
	 *                                                       `needs`), or null when that module is not drawn
	 *                                                       for this account (ModuleRegistry::
	 *                                                       drawnManifests, M2 Part 1 step 1c); null: no
	 *                                                       module reads another's tables
	 * @param (\Closure(list<int>):array<int,string>)|null $projectNames the names of these projects of the
	 *                                                       account, by number (M2 Part 3 step 3d); null:
	 *                                                       |project prints nothing
	 * @param (\Closure(?int):array<int,string>)|null $personNames the names of the people the reader may
	 *                                                       see on a drawing in this project (null: none),
	 *                                                       by number (M2 Part 7, P7-Q1 A); null: |person
	 *                                                       prints nothing
	 * @param (\Closure():?int)|null $drawnProject      the project of the point or page being drawn, or
	 *                                                       null (ModulePoints); null: no project
	 */
	public function __construct(
		private readonly \Closure $accountId,
		private readonly \Closure $projectIds,
		private readonly \Closure $itemProjectIds,
		private readonly \Closure $tableInfo,
		private readonly \Closure $zone,
		private readonly bool $debug = false,
		private readonly ?\Closure $settingNames = null,
		private readonly ?\Closure $form = null,
		private readonly ?\Closure $ownerFacts = null,
		private readonly ?\Closure $thing = null,
		private readonly ?\Closure $moduleLines = null,
		private readonly ?\Closure $needs = null,
		private readonly ?\Closure $projectNames = null,
		private readonly ?\Closure $personNames = null,
		private readonly ?\Closure $drawnProject = null,
	)
		{
		}

	/**
	 * The host and every word, handed to the engine. Once, before any sheet
	 * is read. The order is the order a fault lists them in.
	 */
	public static function register(self $host): void
		{
		// Asked first, so a bad name stops the boot before anything is registered.
		$settings = $host->settingNames();
		$lines    = $host->moduleLines();
		$extra    = $settings === [] ? ['words'] : ['words', 'setting'];

		SheetRegistry::host($host);

		SheetRegistry::filter('date', [
			'options' => ['format' => array_keys(self::DATE_FORMATS)],
		], static function (mixed $value, mixed $arg, array $options, SheetFilterCall $call) use ($host): string {
			return $host->date($value, (string) ($options['format'] ?? 'short'));
		});

		SheetRegistry::filter('markdown', [], static function (mixed $value, mixed $arg, array $options, SheetFilterCall $call): string {
			return self::markdown($value, $call);
		}, 'markup');

		// M2 Part 3 step 3d (3d-Q1 A): a project's name from its number.
		SheetRegistry::filter('project', [], static function (mixed $value, mixed $arg, array $options, SheetFilterCall $call) use ($host): string {
			return $host->projectName($value);
		});

		// M2 Part 7 (P7-Q1 A): a person's name from their number.
		SheetRegistry::filter('person', [], static function (mixed $value, mixed $arg, array $options, SheetFilterCall $call) use ($host): string {
			return $host->personName($value);
		});

		foreach (self::VARIABLES as $name => $fields)
			{
			SheetRegistry::variable($name, ['scalar' => false, 'fields' => $fields]);
			}

		SheetRegistry::variable('words', ['scalar' => false, 'fields' => self::WORD_FIELDS]);

		if ($settings !== [])
			{
			SheetRegistry::variable('setting', ['scalar' => false, 'fields' => $settings]);
			}

		foreach (self::SLOTS as $slot => [$category, $variables])
			{
			SheetRegistry::slot($slot, $category, array_merge($variables, $extra));
			}

		// After the slots: the engine refuses an event named as a slot (Part 11).
		foreach (self::EVENTS as $event => $values)
			{
			SheetRegistry::event($event, $values);
			}

		foreach ($lines as $line)
			{
			SheetRegistry::event($line, self::LINE_VALUES);
			}

		foreach (self::TYPES as $type => [$sql, $spec])
			{
			SheetRegistry::type($type, $sql, $spec);
			}

		// Engine 1.6.0: after the types, which the engine holds them to.
		foreach (self::SITE_COLUMNS as $column => $type)
			{
			SheetRegistry::siteColumn($column, $type);
			}

		foreach (self::SCOPES as $scope => $variables)
			{
			SheetRegistry::scope($scope, $variables);
			}

		foreach (self::WORDS as $word => $spec)
			{
			SheetRegistry::word($word, $spec);
			}

		foreach (self::BEHAVIORS as $verb => $spec)
			{
			SheetRegistry::behavior($verb, $spec);
			}

		// Parts before the page kinds that place them (SheetRegistry::part()).
		// Engine 1.5.0: a sixth argument, the {data} row the form sits beside
		// (['set', 'from', 'row']), or null outside a walk of one (P15-Q3 A).
		SheetRegistry::part('form', static function (string $at, ?array $row, array $vars, int $occurrence, string $action = '',
			?array $beside = null) use ($host): string {
			return $host->form($at, $vars, $occurrence, $action, $beside);
		}, ['takes' => 'action']);

		foreach (self::THING_PARTS as $part)
			{
			SheetRegistry::part($part, static function (string $at, ?array $row, array $vars, int $occurrence) use ($host, $part): string {
				return $host->thing($part, $at, $vars);
			});
			}

		// M2 Part 3 step 3g: the page's link, through the same closure (see the header).
		SheetRegistry::part(self::LINK_PART, static function (string $at, ?array $row, array $vars, int $occurrence) use ($host): string {
			return $host->thing(self::LINK_PART, $at, $vars);
		});

		// M2 Part 5 step 5b: the writing checks for the page's quiz, through the same closure (see the header).
		SheetRegistry::part(self::QUIZ_CHECK_PART, static function (string $at, ?array $row, array $vars, int $occurrence) use ($host): string {
			return $host->thing(self::QUIZ_CHECK_PART, $at, $vars);
		});

		// M2 Part 6 step 6a: the "Import questions" link for the page's quiz, through the same closure (see the header).
		SheetRegistry::part(self::IMPORT_PART, static function (string $at, ?array $row, array $vars, int $occurrence) use ($host): string {
			return $host->thing(self::IMPORT_PART, $at, $vars);
		});

		// M2 Part 7 step 7a: the members without a row and one button, through the same closure (see the header).
		SheetRegistry::part(self::ADD_MEMBERS_PART, static function (string $at, ?array $row, array $vars, int $occurrence) use ($host): string {
			return $host->thing(self::ADD_MEMBERS_PART, $at, $vars);
		});

		foreach (self::PAGES as $kind => $spec)
			{
			SheetRegistry::page($kind, ['variables' => array_merge($spec['variables'], $extra)] + $spec);
			}
		}

	/**
	 * `{part form <action>}`: the form's markup, from the closure the drawing
	 * site handed in. Without one it throws, and the engine prints nothing and
	 * records a host fault (see the header).
	 *
	 * @param array<string,mixed> $vars the page's values as handed to the page
	 * @param array<string,mixed>|null $beside the {data} row the form sits beside (engine 1.5.0), or null
	 */
	public function form(string $at, array $vars, int $occurrence, string $action, ?array $beside = null): string
		{
		if ($this->form === null)
			{
			throw new \RuntimeException('{part form ' . $action . '} is drawn only on a module\'s own page; nothing here can draw it.');
			}

		$html = ($this->form)($at, $vars, $occurrence, $action, $beside);

		if (!is_string($html))
			{
			throw new \LogicException('The form for `' . $action . '` gave back ' . get_debug_type($html) . ', not markup.');
			}

		return $html;
		}

	/**
	 * `{part comments}`, `{part files}`, `{part tags}`: core's markup for the
	 * page's row, from the closure the drawing site handed in (Part 10b step
	 * 20c); and `{part link}`, the page's link (M2 Part 3 step 3g). Without one it throws, and the engine prints nothing and records a
	 * host fault (see the header).
	 *
	 * @param array<string,mixed> $vars the page's values as handed to the page
	 */
	public function thing(string $part, string $at, array $vars): string
		{
		if ($this->thing === null)
			{
			throw new \RuntimeException('{part ' . $part . '} is drawn only on a module'
				. (in_array($part, [self::LINK_PART, self::QUIZ_CHECK_PART, self::IMPORT_PART, self::ADD_MEMBERS_PART], true) ? '\'s' : ' row\'s')
				. ' own page; nothing here can draw it.');
			}

		$html = ($this->thing)($part, $at, $vars);

		if (!is_string($html))
			{
			throw new \LogicException('{part ' . $part . '} gave back ' . get_debug_type($html) . ', not markup.');
			}

		return $html;
		}

	/**
	 * The fields of $setting, sorted, asked once. [] when the site's modules
	 * have no settings. A name that is not a setting name is a fault in the
	 * site's wiring (the reader allows none), so it throws.
	 *
	 * @return list<string>
	 */
	public function settingNames(): array
		{
		if ($this->settings !== null)
			{
			return $this->settings;
			}

		$names = $this->settingNames === null ? [] : ($this->settingNames)();

		if (!is_array($names) || !array_is_list($names))
			{
			throw new \LogicException('The setting names must be a list.');
			}

		foreach ($names as $name)
			{
			if (!is_string($name) || preg_match(self::SETTING, $name) !== 1 || strlen($name) > 64)
				{
				throw new \LogicException('`' . (is_string($name) ? $name : get_debug_type($name)) . '` is not a setting name'
					. ' (a module id, _, then lower-case letters, digits and _; at most 64).');
				}
			}

		$names = array_values(array_unique($names));
		sort($names, SORT_STRING);

		return $this->settings = $names;
		}

	/**
	 * The module log lines registered as events, sorted, asked once. [] when
	 * the site's modules have none, or no closure was handed in. A name that
	 * is not a module log line, one of core's (`core.`), or a named point's
	 * name is a fault in the site's wiring (ModuleManifest and ModuleCheck
	 * refuse each), so it throws.
	 *
	 * @return list<string>
	 */
	public function moduleLines(): array
		{
		if ($this->lines !== null)
			{
			return $this->lines;
			}

		$names = $this->moduleLines === null ? [] : ($this->moduleLines)();

		if (!is_array($names) || !array_is_list($names))
			{
			throw new \LogicException('The module log lines must be a list.');
			}

		foreach ($names as $name)
			{
			if (!is_string($name) || preg_match(self::LINE, $name) !== 1 || strlen($name) > 100 || str_starts_with($name, 'core.')
				|| isset(self::SLOTS[$name]) || isset(self::EVENTS[$name]))
				{
				throw new \LogicException('`' . (is_string($name) ? $name : get_debug_type($name)) . '` is not a module log line'
					. ' (a module id, a dot, then lower-case words joined by dots; at most 100; not a named point).');
				}
			}

		$names = array_values(array_unique($names));
		sort($names, SORT_STRING);

		return $this->lines = $names;
		}

	// ---------------------------------------------------------- services

	public function debug(): bool
		{
		return $this->debug;
		}

	/**
	 * A module table: m_, its id, _ and the sheet's suffix, `osh` and
	 * `answer` giving `m_osh_answer` (P5-Q1 A: no core table starts m_,
	 * and Blueprint refuses one that would, so a module's sheet can never
	 * name a core table). At most 64 characters, so 62 after the m_.
	 * Anything else is a host fault and the query does not run.
	 */
	public function table(string $plugin, string $suffix): string
		{
		if (preg_match(self::MODULE_ID, $plugin) !== 1)
			{
			throw new \LogicException('`' . $plugin . '` is not a module id (lower-case letters and digits, 2 to 12, starting with a letter).');
			}

		if (preg_match(self::NAME, $suffix) !== 1)
			{
			throw new \LogicException('`' . $suffix . '` is not a table name (lower-case letters, digits and _, starting with a letter).');
			}

		$table = 'm_' . $plugin . '_' . $suffix;

		if (strlen($table) > 64)
			{
			throw new \LogicException('`' . $table . '` is longer than the 64 characters a table name may have.');
			}

		return $table;
		}

	/**
	 * What every query on a module table must meet (P3-Q1 A):
	 *
	 *   the account                  `account_id` = ?
	 *   not in the bin               `deleted_at` IS NULL (Part 10 step 19b,
	 *                                P10-Q6 A: a binned row is hidden from
	 *                                every read; the Bin page reads its own)
	 *   each `project` column        empty, or a project the reader may see
	 *   each `item` column           empty, or an item out of the bin in a
	 *                                project whose items the reader may see
	 *   each column the table's      empty, or a row of the table it names,
	 *   module.json `names`          in this account and out of the bin, and
	 *                                (by that table's own `names`) every row
	 *                                that row names too (M2 Part 3 step 3i,
	 *                                P3-Q4 A: a finished mark of a lesson in
	 *                                the bin is hidden, and back on restore)
	 *
	 * A reader who may see none: the column must be empty. A `shipped` table
	 * (the module's own reference data, P-2 A) holds no account's rows, so
	 * '1 = 1', said on purpose. A table the site does not know is a host
	 * fault: a scope that cannot be worked out refuses, never widens.
	 *
	 *   an `owned` table             (Part 10 step 19c, OwnerRule) the reader's
	 *                                own rows and those of the people they are
	 *                                responsible for, `person_id` IN (...); or
	 *                                nothing more, for a holder of the table's
	 *                                site "see all"; or, for a table with a
	 *                                `project` column, also every row in the
	 *                                projects where they hold its project "see
	 *                                all". Nobody (a visitor): 0 = 1
	 *
	 * Every read of a module table comes through here (a sheet's {data}, a
	 * `one_of` list, a page's `row`, the save's locked read), so the owner rule
	 * holds for all of them, and a change reaches only a row its reader may
	 * see (P10-Q8 A). The facts come from the $ownerFacts closure, asked once
	 * a request per kind of table; without one, or with facts of the wrong
	 * shape, an owned table refuses.
	 *
	 * @return array{sql:string,params:list<int>}
	 */
	public function scope(string $plugin, string $suffix): array
		{
		return $this->condition($plugin, $suffix, false);
		}

	/**
	 * The read condition for a project's Bin page (M1 Part 10 step 19d,
	 * P10-Q6 A): every part of scope()'s, except that the row is in the bin
	 * (`deleted_at` IS NOT NULL) instead of out of it. So a binned row is
	 * listed, restored or deleted for good only by a reader who could read it
	 * were it not in the bin: the account, the `project` and `item` columns,
	 * and on an owned table OwnerRule's rows. A `shipped` table has no bin:
	 * '0 = 1'. Never asked by a sheet; no sheet reads the bin.
	 *
	 * @return array{sql:string,params:list<int>}
	 */
	public function binScope(string $plugin, string $suffix): array
		{
		return $this->condition($plugin, $suffix, true);
		}

	/**
	 * May a sheet of module $reader read module $owner's tables (engine
	 * 1.7.0, SheetHostReads; see the header)? Only when $owner is in
	 * $reader's `needs` and both are drawn for this account. Asked at parse,
	 * on every read of a saved tree and before every query, so it reads
	 * nothing new: the $needs closure answers from the request's drawn list.
	 * An id that is not a module id, a closure that throws or answers in the
	 * wrong shape: false (a refusal never widens).
	 */
	public function mayRead(string $reader, string $owner): bool
		{
		if ($this->needs === null || $reader === $owner
			|| preg_match(self::MODULE_ID, $reader) !== 1 || preg_match(self::MODULE_ID, $owner) !== 1)
			{
			return false;
			}

		try
			{
			$needs = ($this->needs)($reader);
			$drawn = ($this->needs)($owner);
			}
		catch (\Throwable)
			{
			return false;
			}

		return is_array($needs) && is_array($drawn) && in_array($owner, $needs, true);
		}

	/**
	 * Module $owner's table $table as a sheet may read it (engine 1.7.0,
	 * SheetHostReads): its install.cbs columns, name => type, as typed there.
	 * Null when the owner is not drawn for this account or declares no such
	 * table. The engine adds the site's own columns (`id`, `created_at`).
	 *
	 * @return array<string,string>|null
	 */
	public function columnsOf(string $owner, string $table): ?array
		{
		if (preg_match(self::MODULE_ID, $owner) !== 1 || preg_match(self::NAME, $table) !== 1)
			{
			return null;
			}

		$info = ($this->tableInfo)($owner, $table);

		if (!is_array($info) || !is_array($info['columns'] ?? null) || $info['columns'] === [])
			{
			return null;
			}

		$columns = [];

		foreach ($info['columns'] as $column => $type)
			{
			if (!is_string($column) || !is_string($type))
				{
				return null;
				}

			$columns[$column] = $type;
			}

		return $columns;
		}

	/**
	 * scope() and binScope(): the same condition, out of the bin or in it.
	 *
	 * @return array{sql:string,params:list<int>}
	 */
	private function condition(string $plugin, string $suffix, bool $binned): array
		{
		$table = $this->table($plugin, $suffix);
		$info  = ($this->tableInfo)($plugin, $suffix);

		if (!is_array($info) || !is_array($info['columns'] ?? null))
			{
			throw new \LogicException('This site has no table `' . $table . '`, so nothing was read from it.');
			}

		if (($info['shipped'] ?? false) === true)
			{
			return ['sql' => $binned ? '0 = 1' : '1 = 1', 'params' => []];
			}

		$sql    = ['`account_id` = ?', $binned ? '`deleted_at` IS NOT NULL' : '`deleted_at` IS NULL'];
		$params = [$this->account()];

		[$place, $placeParams] = $this->placeConditions($table, $info);
		array_push($sql, ...$place);
		array_push($params, ...$placeParams);

		// M2 Part 3 step 3i (P3-Q4 A): a row whose named row is in the bin, or gone, is hidden.
		foreach ($this->namesOf($table, $info) as $column => $target)
			{
			[$live, $liveParams] = $this->liveIds($plugin, $target, 1);
			$sql[] = '(`' . $column . '` IS NULL OR `' . $column . '` IN (' . $live . '))';
			array_push($params, ...$liveParams);
			}

		if (($info['owned'] ?? false) === true)
			{
			[$own, $ownParams] = $this->owned($table, $info);

			if ($own !== null)
				{
				$sql[] = $own;
				array_push($params, ...$ownParams);
				}
			}

		return ['sql' => implode(' AND ', $sql), 'params' => $params];
		}

	/**
	 * A table's own `project` and `item` columns, limited to the projects the
	 * reader may see: the conditions and their values. condition() adds them
	 * for the table read, and liveIds() for every table a `names` chain passes
	 * through (E2 security review 6c, R-U1): a row naming another project's
	 * row is never read or changed from a project the reader is in.
	 *
	 * @param array<string,mixed> $info
	 * @return array{0:list<string>,1:list<int>}
	 */
	private function placeConditions(string $table, array $info): array
		{
		$out       = [];
		$outParams = [];

		foreach ($info['columns'] as $column => $type)
			{
			if ($type !== 'project' && $type !== 'item')
				{
				continue;
				}

			if (!is_string($column) || preg_match(self::NAME, $column) !== 1)
				{
				throw new \LogicException('`' . $table . '` has a column named `' . $column . '`, which is not a column name.');
				}

			$ids = $type === 'project' ? $this->projects() : $this->itemProjects();

			if ($ids === [])
				{
				$out[] = '`' . $column . '` IS NULL';
				continue;
				}

			$marks = implode(', ', array_fill(0, count($ids), '?'));

			if ($type === 'project')
				{
				$out[] = '(`' . $column . '` IS NULL OR `' . $column . '` IN (' . $marks . '))';
				array_push($outParams, ...$ids);
				continue;
				}

			$out[] = '(`' . $column . '` IS NULL OR `' . $column . '` IN (SELECT `id` FROM `items` WHERE `account_id` = ?'
				. ' AND `deleted_at` IS NULL AND `project_id` IN (' . $marks . ')))';
			$outParams[] = $this->account();
			array_push($outParams, ...$ids);
			}

		return [$out, $outParams];
		}

	/**
	 * A table's `names` as the site knows them (ModuleRegistry::tableInfo):
	 * column => the module's table whose row it holds. Anything that is not
	 * a column and a table name is a host fault: refused, never skipped (a
	 * condition left out would widen the read).
	 *
	 * @param array<string,mixed> $info
	 * @return array<string,string>
	 */
	private function namesOf(string $table, array $info): array
		{
		$names = $info['names'] ?? [];

		if (!is_array($names))
			{
			throw new \LogicException('`' . $table . '` has `names` the site cannot read, so nothing was read from it.');
			}

		$out = [];

		foreach ($names as $column => $target)
			{
			if (!is_string($column) || preg_match(self::NAME, $column) !== 1 || !is_string($target) || preg_match(self::NAME, $target) !== 1
				|| !isset($info['columns'][$column]))
				{
				throw new \LogicException('`' . $table . '` says a column names another table\'s row, and the site cannot read which, so'
					. ' nothing was read from it.');
				}

			$out[$column] = $target;
			}

		return $out;
		}

	/**
	 * The rows of module table $suffix that a row naming one may point at
	 * (M2 Part 3 step 3i): this account's, out of the bin, and, by the
	 * table's own `names`, pointing only at such rows in turn. A subquery
	 * for condition(); its columns are the inner table's. A loop is refused
	 * at upload (ModuleCheck step 9i); past NAMES_DEPTH tables this refuses
	 * rather than read on.
	 *
	 * @return array{0:string,1:list<int>}
	 */
	private function liveIds(string $plugin, string $suffix, int $depth): array
		{
		if ($depth > self::NAMES_DEPTH)
			{
			throw new \LogicException('`names` lead through more than ' . self::NAMES_DEPTH . ' tables of `' . $plugin . '`, so nothing was'
				. ' read (a loop is refused at upload).');
			}

		$table = $this->table($plugin, $suffix);
		$info  = ($this->tableInfo)($plugin, $suffix);

		if (!is_array($info) || !is_array($info['columns'] ?? null))
			{
			throw new \LogicException('A column names a row of `' . $table . '`, a table this site does not have, so nothing was read.');
			}

		$sql    = 'SELECT `id` FROM `' . $table . '` WHERE `account_id` = ? AND `deleted_at` IS NULL';
		$params = [$this->account()];

		[$place, $placeParams] = $this->placeConditions($table, $info);

		foreach ($place as $condition)
			{
			$sql .= ' AND ' . $condition;
			}

		array_push($params, ...$placeParams);

		foreach ($this->namesOf($table, $info) as $column => $target)
			{
			[$live, $liveParams] = $this->liveIds($plugin, $target, $depth + 1);
			$sql .= ' AND (`' . $column . '` IS NULL OR `' . $column . '` IN (' . $live . '))';
			array_push($params, ...$liveParams);
			}

		return [$sql, $params];
		}

	/**
	 * The owner rule's part of an owned table's read condition (see scope()):
	 * the SQL and its values, or [null, []] when the reader sees every row.
	 *
	 * @param array<string,mixed> $info what the site knows of the table
	 * @return array{0:?string,1:list<int>}
	 */
	private function owned(string $table, array $info): array
		{
		if ($this->ownerFacts === null)
			{
			throw new \LogicException('`' . $table . '` holds rows that each belong to one person, and this site was not told whose'
				. ' rows the reader sees, so nothing was read from it.');
			}

		$project = null;

		foreach ($info['columns'] as $column => $type)
			{
			if ($type !== 'project')
				{
				continue;
				}

			if ($project !== null)
				{
				throw new \LogicException('`' . $table . '` has more than one `project` column, so it is not clear where "see all" is'
					. ' held (refused at upload).');
				}

			$project = (string) $column;
			}

		$seeAll = $info['see_all'] ?? null;

		if ($seeAll !== null && (!is_string($seeAll) || preg_match('/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/', $seeAll) !== 1))
			{
			throw new \LogicException('`' . $table . '` names a "see all" that is not a permission name.');
			}

		$key   = ($seeAll ?? '') . '|' . ($project === null ? 's' : 'p');
		$facts = $this->owners[$key] ??= self::ownerFacts(($this->ownerFacts)($seeAll, $project !== null));

		if ($facts['all'])
			{
			return [null, []];
			}

		$parts  = [];
		$params = [];

		if ($facts['people'] !== [])
			{
			$parts[] = '`person_id` IN (' . implode(', ', array_fill(0, count($facts['people']), '?')) . ')';
			array_push($params, ...$facts['people']);
			}

		if ($project !== null && $facts['projects'] !== [])
			{
			$parts[] = '`' . $project . '` IN (' . implode(', ', array_fill(0, count($facts['projects']), '?')) . ')';
			array_push($params, ...$facts['projects']);
			}

		if ($parts === [])
			{
			return ['0 = 1', []];
			}

		return [count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')', $params];
		}

	/**
	 * The owner rule's facts, checked as OwnerRule::checked() does, here so
	 * this file loads nothing of core's (see the header).
	 *
	 * @return array{people:list<int>,all:bool,projects:list<int>}
	 */
	private static function ownerFacts(mixed $facts): array
		{
		if (!is_array($facts) || array_keys($facts) !== ['people', 'all', 'projects'] || !is_bool($facts['all']))
			{
			throw new \LogicException('Whose rows the reader sees came back as something other than people, all and projects.');
			}

		foreach (['people', 'projects'] as $list)
			{
			if (!is_array($facts[$list]) || !array_is_list($facts[$list]))
				{
				throw new \LogicException('Whose rows the reader sees: `' . $list . '` is not a list.');
				}

			foreach ($facts[$list] as $id)
				{
				if (!is_int($id) || $id < 1)
					{
					throw new \LogicException('Whose rows the reader sees: `' . $list . '` holds something other than an id.');
					}
				}
			}

		return $facts;
		}

	/**
	 * The address to print, or null to print nothing (P3-Q2 A).
	 *
	 *   href   this site; or http or https to any site; or mailto. That is
	 *          what core's Markdown links to, so a note reads the same in a
	 *          module as in a comment.
	 *   src    this site only. The site's policy loads images only from
	 *          itself (img-src 'self'), so another site's would never show.
	 *
	 * The engine refuses javascript: and data: before asking. Refused here as
	 * well: any space or control character, and a backslash (browsers read
	 * `/\other.example` as `//other.example`); an address starting `//`; a
	 * web address with no host, or with a name and password before the host
	 * (`https://ours.example@other.example` goes to other.example).
	 */
	public function address(string $url, string $attribute): ?string
		{
		if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1 || str_starts_with($url, '//'))
			{
			return null;
			}

		// A number reference left undecoded (written without its ';', as
		// `&#47&#47host` or `https&#58//host`): a browser reads it as the
		// character, so this check would judge another address than the one
		// drawn. Refused (E2 security review 6c, R-U5).
		if (str_contains($url, '&#'))
			{
			return null;
			}

		$colon = strpos($url, ':');
		$first = strcspn($url, '/?#');

		// No scheme: a colon after the first /, ? or # is part of the path.
		if ($colon === false || $first < $colon)
			{
			return $url;
			}

		if ($attribute !== 'href')
			{
			return null;
			}

		$scheme = strtolower(substr($url, 0, $colon));

		if ($scheme === 'mailto')
			{
			return strlen($url) > 7 ? $url : null;
			}

		if ($scheme !== 'http' && $scheme !== 'https')
			{
			return null;
			}

		$parts = parse_url($url);

		if (!is_array($parts) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])
			|| !str_starts_with(substr($url, $colon), '://'))
			{
			return null;
			}

		return $url;
		}

	// ----------------------------------------------------------- filters

	/**
	 * `|date`, `|date format long`: a day (DATE, zone-free) or a moment
	 * (DATETIME, UTC, shown in the reader's zone). Nothing set prints
	 * nothing. A value that is neither, or a format the value cannot give
	 * (the time of a day), is refused: the walker prints nothing and says
	 * why.
	 */
	public function date(mixed $value, string $format): string
		{
		if ($value === null || $value === '')
			{
			return '';
			}

		$text  = (string) $value;
		$forms = self::DATE_FORMATS[$format] ?? null;

		if ($forms === null)
			{
			throw new \RuntimeException('|date has no format `' . $format . '`.');
			}

		$utc = new \DateTimeZone('UTC');

		if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $text) === 1)
			{
			$day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, $utc);

			if ($day === false || $day->format('Y-m-d') !== $text)
				{
				throw new \RuntimeException('|date could not read `' . $text . '` as a day, so nothing was printed.');
				}

			if ($forms[0] === null)
				{
				throw new \RuntimeException('|date format ' . $format . ' needs a time of day, and `' . $text . '` is a day with none.');
				}

			return $day->format($forms[0]);
			}

		if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $text) === 1)
			{
			$moment = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $text, $utc);

			if ($moment === false || $moment->format('Y-m-d H:i:s') !== $text)
				{
				throw new \RuntimeException('|date could not read `' . $text . '` as a moment, so nothing was printed.');
				}

			return $moment->setTimezone($this->readerZone())->format($forms[1]);
			}

		throw new \RuntimeException('|date reads a day (2026-10-22) or a moment (2026-10-22 14:30:00), not `' . $text . '`.');
		}

	/**
	 * `|project`: the name of the project whose number the value is, when the
	 * reader may see it; nothing for an empty value or a project not on the
	 * reader's list (not reported: a row read from a module table was held to
	 * the same list). A value that is not a whole number is refused, so the
	 * walker prints nothing and says why.
	 */
	public function projectName(mixed $value): string
		{
		if ($value === null || $value === '')
			{
			return '';
			}

		$text = trim((string) $value);

		if (preg_match('/\A[1-9][0-9]{0,18}\z/', $text) !== 1)
			{
			throw new \RuntimeException('|project reads a project\'s number (12), not `' . substr($text, 0, 40) . '`.');
			}

		if ($this->projectNameList === null)
			{
			$ids  = $this->projects();
			$got  = ($this->projectNames === null || $ids === []) ? [] : ($this->projectNames)($ids);
			$keep = [];

			// Only names for the projects asked about: a name for any other is dropped here, whatever came back.
			foreach ($ids as $id)
				{
				if (isset($got[$id]))
					{
					$keep[$id] = (string) $got[$id];
					}
				}

			$this->projectNameList = $keep;
			}

		return $this->projectNameList[(int) $text] ?? '';
		}

	/**
	 * `|person`: the name of the person whose number the value is, when the
	 * reader may see them on this drawing (see the header); nothing for an
	 * empty value or anyone else (not reported). A value that is not a whole
	 * number is refused, so the walker prints nothing and says why. The names
	 * are asked once a request for each drawing's project; an answer that is
	 * not a list of names by number is a host fault, and prints nothing.
	 */
	public function personName(mixed $value): string
		{
		if ($value === null || $value === '')
			{
			return '';
			}

		$text = trim((string) $value);

		if (preg_match('/\A[1-9][0-9]{0,18}\z/', $text) !== 1)
			{
			throw new \RuntimeException('|person reads a person\'s number (12), not `' . substr($text, 0, 40) . '`.');
			}

		if ($this->personNames === null)
			{
			return '';
			}

		$project = $this->drawnProject === null ? null : ($this->drawnProject)();
		$project = is_int($project) && $project > 0 ? $project : null;
		$key     = $project ?? 0;

		if (!isset($this->personNameLists[$key]))
			{
			$got = ($this->personNames)($project);

			if (!is_array($got))
				{
				throw new \LogicException('The names |person may print came back as ' . get_debug_type($got) . ', not a list by number.');
				}

			$keep = [];

			foreach ($got as $id => $name)
				{
				if (!is_int($id) || $id < 1 || !is_string($name))
					{
					throw new \LogicException('The names |person may print hold something other than a name by a person\'s number.');
					}

				$keep[$id] = $name;
				}

			$this->personNameLists[$key] = $keep;
			}

		return $this->personNameLists[$key][(int) $text] ?? '';
		}

	/**
	 * `|markdown`: core's own Markdown, as descriptions and comments use it.
	 * Mentions show as plain text (no people lookup). Registered as markup,
	 * so the walker holds the result to the point's allowlist, and every link
	 * goes through address().
	 *
	 * It reads the stored source, never markup: after |sanitize there is
	 * nothing left for it to do except escape the tags into visible text.
	 */
	private static function markdown(mixed $value, SheetFilterCall $call): string
		{
		if ($call->markup())
			{
			throw new \RuntimeException('|markdown reads plain text, and this value is already markup. Use one or the other.');
			}

		if ($value === null || $value === '')
			{
			return '';
			}

		return \Bfm\Core\Text\Markdown::toHtml((string) $value);
		}

	// ------------------------------------------------------ once a request

	private function account(): int
		{
		return $this->account ??= ($this->accountId)();
		}

	/** @return list<int> */
	private function projects(): array
		{
		return $this->projects ??= array_values(array_map('intval', ($this->projectIds)()));
		}

	/** @return list<int> */
	private function itemProjects(): array
		{
		return $this->itemProjects ??= array_values(array_map('intval', ($this->itemProjectIds)()));
		}

	private function readerZone(): \DateTimeZone
		{
		return $this->readerZone ??= ($this->zone)();
		}
	}
