<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * A module's module.json, read and checked without reading any sheet
 * (M1-BUILDPLAN.md section 5; M1 Part 5 step 11, with P5-Q1, P5-Q4 and
 * P5-Q7 A).
 *
 * Pure: it is handed the file's text and the folder's name and gives back
 * the checked contents and every fault it found, in plain words for the
 * module's author. It opens no file and asks no database. ModuleFolder
 * checks the folder around it; ModuleRegistry decides what the site does
 * with the answer.
 *
 * ---------------------------------------------------------------------------
 * WHAT module.json HOLDS (format as of core 0.14.0)
 * ---------------------------------------------------------------------------
 *
 *     {
 *         "id":       "osh",
 *         "name":     "Open Schoolhouse",
 *         "version":  "1.4.2",
 *         "core":     "0.14.0",
 *         "needs":    {"abc": "1.0.0"},
 *         "settings": [
 *             {"name": "osh_pass_mark", "type": "int", "label": "Pass mark (%)",
 *              "help": "...", "default": 80, "min": 0, "max": 100},
 *             {"name": "osh_hints", "type": "bool", "label": "Show hints", "default": true},
 *             {"name": "osh_order", "type": "choice", "label": "Question order",
 *              "choices": ["as written", "shuffled"], "default": "as written"},
 *             {"name": "osh_motto", "type": "text", "label": "Motto", "max": 200, "default": ""}
 *         ],
 *         "permissions": [
 *             {"name": "osh.quiz.take", "scope": "project", "group": "Quizzes",
 *              "label": "Take quizzes", "description": "Answer the project's quizzes."},
 *             {"name": "osh.grades.see_all", "scope": "site",
 *              "label": "See every grade", "description": "..."}
 *         ]
 *     }
 *
 *   id        2 to 12 lower-case letters and digits, starting with a letter;
 *             the same as the module's folder name
 *   name      what the Modules page calls it, 1 to 80 characters
 *   version   three whole numbers, 1.4.2 (P5-Q4 A: an upload must be newer)
 *   core      the oldest BlueFusionMetrics it runs on, three numbers (P5-Q7 A)
 *   needs     optional: module id => the oldest version of it this one runs
 *             with (D6). At most 20; never itself
 *   settings  optional: at most 50. Each name is the id, _ and lower-case
 *             letters, digits and _ (osh_pass_mark), at most 64 in all: a
 *             sheet reads it as $setting.osh_pass_mark (P-8 A)
 *   permissions  optional (Part 6 step 13): at most 50. Each:
 *             name         the id, a dot, then lower_snake words joined by dots
 *                          (osh.quiz.take), at most 100 in all
 *             scope        site or project
 *             label        1 to 100 characters: the role editor's tick box
 *             description  1 to 300 characters: the line under it
 *             group        optional, 1 to 60 characters: a heading under the
 *                          module's name on the role editor ("Open
 *                          Schoolhouse: Quizzes"); without it the module's
 *                          name alone. Never one of core's groups: a module's
 *                          permissions are always listed as its own
 *             roles        optional (Part 13 step 23e, P13-Q10 A, Q11 A): the
 *                          starting roles it suggests, by their hidden keys,
 *                          1 to 6 of them, each once. A site permission:
 *                          admin, member, basic. A project permission: lead,
 *                          contributor, commenter, viewer, and the Limits
 *                          full and restricted. Keys, not names, so a role
 *                          renamed on Roles and Limits still matches
 *             A module's permissions go to no role (B3 Q15 C): someone ticks
 *             them on Roles and Limits, or an Owner adds what `roles`
 *             suggests with "Add suggested roles" on the Modules page, after
 *             a review (ModuleSuggestedRoles). A project permission ending
 *             in .view is a "see" permission, as core's are: an open project
 *             shows it to people with "See open projects", within their
 *             Limit.
 *   pages     optional (Part 6 step 14; P-6 A, P-7 A, P6-Q3 A): at most 50,
 *             the module's own pages. Each:
 *             path         where it is, after the module's own address:
 *                          lower-case words joined by / (each a letter,
 *                          then letters and digits, - between), at most 4,
 *                          optionally ending in /# for the page's one
 *                          number, which the sheet reads as $at.id. "" is
 *                          the module's own address, "#" a number right
 *                          after it. The first word may not be `do` (kept
 *                          for declared actions, Part 9)
 *             sheet        its file in pages/ (quiz.cbs), which holds one
 *                          {page site} or {page project} (ModuleCheck)
 *             kind         site: /<id>/<path> (/osh/quiz/40)
 *                          project: /projects/<number>/<id>/<path>, drawn
 *                          inside the project's own header and tabs
 *             permission   what opening it needs, with a login (P6-Q3 A):
 *                          one of this module's own permissions, or one of
 *                          BlueFusionMetrics' own, of the page's kind's
 *                          scope (a site page a site permission, a project
 *                          page a project permission)
 *             title        1 to 100 characters: the page's title (the
 *                          browser tab), and the heading when it cannot be
 *                          drawn
 *             row          optional (Part 9, P9-Q5 A), only on a path ending
 *                          in #: the table of this module whose row the
 *                          number is ("note" for notes/#). The page then
 *                          answers 404 when that row is not one the reader
 *                          may see, and a change, set or remove form may be
 *                          placed only on a page whose row is the action's
 *                          table (ModuleCheck)
 *             after_remove (Part 10, P10-Q2 A) where the browser goes after
 *                          a row is removed: the path of another page of
 *                          this module, of the same kind, with no number
 *                          ("notes"). Required on a page that places a
 *                          remove form, refused on one that does not
 *                          (ModuleCheck)
 *             kinds        optional (Part 13 step 23c, P13-Q5 A), only on a
 *                          project page: 1 to 10 of this module's own
 *                          `kinds` (["osh_course"]). The page then opens
 *                          only on projects of those kinds and answers 404
 *                          on any other. Left out, it opens on every project
 *             tab          optional (Part 13 step 23c, P13-Q5 A), only on a
 *                          project page whose path has no number: 1 to 30
 *                          characters, the words on a tab drawn after core's
 *                          tabs on every project the page opens on, for
 *                          readers who hold its permission there, in
 *                          module.json's order. Two tabs that could show on
 *                          one project never share their words
 *             link         optional (M2 Part 3 step 3g, P3-Q2 A): {"to": the
 *                          path of another page of this module, of the same
 *                          kind; "says": 1 to 120 characters, the link's
 *                          words}. `{part link}`, placed once on the page,
 *                          draws it only for a reader that page lets in (its
 *                          kinds, its permission, its row), and nothing for
 *                          anyone else. A `to` ending in # takes this page's
 *                          own number, so it goes only from a page with a
 *                          `row`, to a page of the same row (ModuleCheck)
 *             No two pages of one kind share a path. Nothing is public: no
 *             page opens without a login and its permission.
 *   tables    optional (Part 9, P9-Q2 A and P9-Q3 A): words for people about
 *             the module's tables, by table name. Each:
 *             shows        the `text` column a person sees for a row: the
 *                          name in a list a `one_of` draws (sorted by it) and
 *                          on the remove confirm page. Required for every
 *                          table a `one_of` names or a remove acts on
 *             fields       column => {"label": 1 to 100 characters, "help":
 *                          optional, 1 to 300}: what a form calls the box.
 *                          Required for every column an action writes, and
 *                          refused for a column no action writes (a typo)
 *             see_all      optional (Part 10, P10-Q7 A), only on a table
 *                          marked `owned`: one of this module's own
 *                          permissions, whose holders see every row, not
 *                          only their own and those of people they are
 *                          responsible for. A project permission when the
 *                          table has a `project` column (held in the row's
 *                          project), a site permission when it has none.
 *                          Left out, nobody sees another person's rows but
 *                          the people responsible for that person
 *             page         (Part 10b step 20a, P10b-Q4 A) the path of the
 *                          row's own page: one of this module's `pages`,
 *                          ending in #, whose `row` is this table
 *                          ("lesson/#"). Every link to a row goes there
 *                          (search results, notifications, a comment's
 *                          link, a tag's list, a file's "attached to").
 *                          Required on a table that takes search, comments,
 *                          tags, files or notifications; refused on one
 *                          that takes none (ModuleCheck)
 *             second_page  optional (M2 Part 3 step 3g, P3-Q2 A), only with
 *                          `page`: the path of another page of this module,
 *                          ending in #, whose `row` is this table too
 *                          ("teach/lesson/#"), where the row's comments, tags
 *                          and files may also be placed. It need not place
 *                          any; wherever a part is held to the row's page
 *                          (step 2f's rule, ModuleThing::partShown), either
 *                          page drawing it for the reader is enough. Links
 *                          to the row still go to `page`; the row's own
 *                          address sends a reader to the second page only
 *                          when `page` shows them none of the parts and the
 *                          second page shows one (ModulePages::partsPath)
 *             names        optional (M2 Part 3 step 3i, P3-Q4 A): {"<column>":
 *                          "<table>"}, at most 10: an `id` column of this
 *                          table naming a row of another of this module's
 *                          own tables. While that row is in the bin (or
 *                          gone), this table's row is hidden from every
 *                          read, as a row whose item is in the bin is, and
 *                          it shows again when that row is restored
 *                          (SheetHostBfm::condition). The rest (the column,
 *                          the table, no loop) is ModuleCheck's
 *             search       (P10b-Q3 A) the table's rows are found by search:
 *                          a list of its `text` and `note` columns searched
 *                          besides `shows`, which is always the result's
 *                          title; [] for the title alone. At most 20
 *             comments     true: its rows take comments (C3's thread, on
 *                          the row's page by {part comments})
 *             tags         true: its rows take tags ({part tags})
 *             files        true: its rows take files ({part files})
 *                          A table taking search, comments, tags or files has
 *                          a `project` column and is not `owned` (P10b-Q1 A,
 *                          Q2 A); the rest is ModuleCheck's
 *             self_reported  (Part 12 step 22c, P12-Q8 A) true: the site adds
 *                          a `self_reported` column (0 or 1) that only it
 *                          fills, marking a row saved by an action declared
 *                          `self_reported`, or a finish resting on such a
 *                          row (P12-Q9 A). Which tables may say it is
 *                          ModuleCheck's; taken back by an update, refused
 *                          (ModuleTables)
 *             label        (Part 14 step 24c, P14-Q11 A) what the site calls
 *             plural       one row and several ("Answer", "Answers"): the why
 *                          page, the Bin page, search results, tag and file
 *                          lists, "Tags on this ...". Each 1 to 50 characters,
 *                          written as a heading writes it, no < > { } (the
 *                          Words tab's rule, Words::refusal); both or neither.
 *                          Required on a table with a `page`, `search`,
 *                          `comments`, `tags`, `files` or `see_all`: one
 *                          that people meet by name. Left out elsewhere, the
 *                          site uses the row page's title, then the table's
 *                          name with a capital (tableWord()). Not changeable
 *                          on the Words tab in M1
 *             What needs install.cbs and actions.cbs (the table and column
 *             exist, a written column has its label) is ModuleCheck's.
 *   log       optional (Part 10, P10-Q3 A and P10-Q5 A): at most 100, the
 *             lines the site's log may record for this module. Every
 *             action names one (ModuleCheck), so no change a module makes
 *             goes unrecorded. Each:
 *             name   the id, a dot, then lower_snake words joined by dots
 *                    (osh.note.added), at most 100 in all
 *             says   1 to 150 characters: what the log says after the
 *                    person's name ("added the note {thing}"); {thing},
 *                    at most once, is the row's name (its table's `shows`).
 *                    Besides it (M2 Part 2 step 2e, M2-Q21 A) only the
 *                    site's words: {project}, {projects}, {item}, {items},
 *                    {member}, {members}, {discussion}, {discussions},
 *                    {file}, {files}, {folder}, {folders}, {comment},
 *                    {comments} (Words::PLACEHOLDER), each filled when
 *                    the line is drawn with the mid-sentence word for the
 *                    line's own project (Words::fill; the account's own
 *                    word for a row with no project). No other { or }, and
 *                    no "a" or "an" right before a word (P14-Q3 A: the
 *                    word may start with another sound)
 *             feed   optional, true or false (false): whether the line also
 *                    shows in activity feeds, for rows with a project, to
 *                    readers who hold `see` in that project. Never for an
 *                    action on an `owned` table (ModuleCheck)
 *             see    required with "feed": true, refused without it: a
 *                    project permission, this module's own or one of
 *                    BlueFusionMetrics'
 *             The site's log keeps every line whatever `feed` says; the
 *             account's "keep the log" setting removes them as it does
 *             core's work lines (never a security entry).
 *   notify    optional (Part 10b step 20a, P10b-Q8 A): at most 10, the
 *             module's own kinds on a person's "Email me about" page.
 *             Each:
 *             name   the id, _ and lower-case letters, digits and _
 *                    (osh_finished), at most 50 in all; never one of core's
 *                    kinds
 *             label  1 to 100 characters: the words on "Email me about"
 *                    and in mail. It may hold the site's words as `says`
 *                    does (M2 Part 2 step 2e), filled with the account's
 *                    own words, since a kind is about every project a
 *                    person is in (NotifyKinds::name); never {thing}
 *             start  the starting choice: now (right away), summary (in
 *                    the daily summary) or off (no email)
 *             lines  1 to 20 of this module's `log` lines that feed it; a
 *                    line feeds at most one kind
 *             who    1 to 5 of: followers (whoever added the row, commented
 *                    on it, was mentioned on it, or pressed Follow on its
 *                    page), project (people following the row's project),
 *                    owner (the row's person), responsible (the people
 *                    responsible for the row's person), see_all (holders of
 *                    the table's `see_all`). owner, responsible and see_all
 *                    only for `owned` tables; followers and project only for
 *                    tables with a `project` column (ModuleCheck)
 *             Never the person who did it; each person told must be able
 *             to see the row.
 *   kinds     optional (Part 13 step 23b, P13-Q1 A): at most 10, the kinds
 *             of project this module brings (a Course). Each:
 *             name    the id, _ and lower-case words joined by _
 *                     (osh_course), at most 40 in all: what projects.kind
 *                     holds and a sheet reads as $project.kind. Two modules
 *                     never share one, since each starts with its own id
 *             label   1 to 50 characters: one of them ("Course"): the
 *                     button "New Course", the Projects page's rows and the
 *                     project's header. Part 14 takes it as the kind's word
 *                     for "project"
 *             plural  1 to 50 characters: several ("Courses"), the Projects
 *                     page's Kind filter
 *             levels  1 to 4 level names, top first, each {"name": ...,
 *                     "plural": ...}, 1 to 50 characters each (C1's rule;
 *                     a missing plural is the name and s): what a new
 *                     project of the kind starts with
 *             words   optional (Part 14 step 24c, P14-Q5 A): the kind's own
 *                     word for any of the site's words but "project" (whose
 *                     word is `label` and `plural`), by key:
 *                     {"member": {"singular": "Student", "plural": "Students"}}.
 *                     Keys: item, member, discussion, file, folder, comment
 *                     (Words::KEYS). Each word 1 to 50 characters, written
 *                     as a heading writes it, no < > { } or control
 *                     characters; the plural always given, never made by
 *                     adding s. A key left out uses the account's word. An
 *                     account's Words tab may change any of them, and the
 *                     label and plural, for its own projects (P14-Q6 A)
 *             No two kinds of a module share a name or a label. A kind
 *             lists no tabs (`tabs` is refused: a page says which kinds it
 *             opens on, P13-Q5 A).
 *
 * Setting types and what each takes beside name, type, label (1 to 100
 * characters) and help (optional, at most 500):
 *
 *   int     min, max, default: whole numbers, min <= default <= max, each
 *           within plus or minus 1,000,000,000
 *   bool    default: true or false (a sheet reads 1 or 0, as core's on/off
 *           settings are stored)
 *   choice  choices: 1 to 50 different texts of 1 to 100 characters;
 *           default: one of them
 *   text    max: 1 to 1000 characters; default: text no longer than that
 *
 * ---------------------------------------------------------------------------
 * A FIELD IS READ IN THE PART THAT MAKES IT WORK
 * ---------------------------------------------------------------------------
 * Section 5 names more fields: log actions, notification, search,
 * comment, tag and file kinds, project kinds, pages and words. Each starts
 * to do something in a later Part (6, 10, 10b, 13, 14); `permissions` has
 * been read since Part 6 step 13, `pages` since step 14, `notify` since
 * Part 10b step 20a, `kinds` since Part 13 step 23b. Section 5's
 * top-level `search`, `comments`, `tags` and `files` became keys of a
 * table's entry (P10b-Q3 A), so at the top level they are refused with
 * "put it under tables"; its top-level `words` became a kind's `words`
 * and a table's `label` and `plural` (P14-Q5 A, Q11 A), refused at the top
 * level with where to put them (WORDS_MOVED). Until a field is read, a module.json
 * that holds it is refused, by name, rather than accepted and ignored: a
 * module whose pages were silently dropped would install and then answer
 * nothing. The same rule as SheetHostBfm's words (P3
 * correction 5). Each of those Parts adds its field here and its check.
 *
 * NO "prefix" FIELD (decided while building step 11). Section 5 listed one,
 * "id plus _". A field that can hold only one right value is a field that
 * can only be wrong, and the names it would govern do not share one form:
 * settings are osh_pass_mark (a sheet's field name allows no dot) and
 * permissions will be osh.quiz.take (PermissionRegistry's form). The site
 * works the prefix out from the id.
 *
 * WHAT IS NOT CHECKED HERE: whether the id is a word core already uses
 * (P5-Q1 A; ModuleRegistry::reservedIds(), read from core's own lists),
 * whether the modules it needs are there and on (ModuleRegistry), and
 * whether core is new enough (coreFault(), since the answer is about the
 * site, not the file).
 */
final class ModuleManifest
	{
	/** Core's notification kinds, read once (a module's kind may not take one's name). */
	private static ?\Bfm\Core\Notify\NotifyKinds $coreKinds = null;

	/** A module id. ModulePoints and SheetHostBfm hold the same pattern. */
	public const MODULE_ID = '/\A[a-z][a-z0-9]{1,11}\z/';

	/** Three whole numbers, no leading zeros, each at most 9999: fits modules.version (20). */
	public const VERSION = '/\A(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\z/';

	/** P5-Q3 A: a .cbs or module.json at most 256 KB. ModuleFolder holds the same. */
	public const MAX_BYTES = 262144;

	/** The fields read today. */
	public const FIELDS = ['id', 'name', 'version', 'core', 'needs', 'settings', 'permissions', 'pages', 'tables', 'log', 'notify', 'kinds',
		'quiz_check', 'import', 'add_members', 'reactions', 'help'];

	/**
	 * `reactions` (U1 Part 0b; M3-DECISIONS-TO-CHECK.md item 3 (b), Danny
	 * 2026-12-03): which kinds of project a reaction runs for. An object, an
	 * event as actions.cbs's {on} names it => {"kinds": [1 to 10 kind names]}:
	 * this module's kinds or a needed module's. The reaction then runs only for
	 * a log entry about a project of one of those kinds and is passed over
	 * quietly for any other (ModuleReactionJob). An event not named runs for
	 * every project, as before. ModuleCheck checks that each named event has
	 * an {on} in actions.cbs. Read, it is event => list of kinds.
	 *
	 * An entry may also hold "unheld": "skip" (U1 decisions item 10): when the
	 * event's person does not hold the action's permission there, the
	 * reaction is passed over quietly (no refusal, nothing counted as a
	 * fault), as for a project of another kind. Without it such a person's
	 * entry is refused and counted, as before. Read into `reactions_quiet`,
	 * the events that say so.
	 */
	private const REACTIONS_MAX = 50;

	/** An event's name as {on} writes it: core.member.added, osh.quiz.finished. */
	private const EVENT_NAME = '/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*){1,3}\z/';

	/**
	 * `add_members` (M2 Part 7 step 7a, P7-Q3 A): what `{part add_members}`
	 * adds, an object of three keys:
	 *   action   the add action each new row is saved through, `for` the member
	 *            it is for (its shape is ModuleCheck's, step 9l)
	 *   holding  one of this module's own project permissions: the members
	 *            listed are those holding it in the project
	 *   says     the button's words, 1 to 120 characters
	 * Since M2 Part 8 step 8b2 (P8-Q9 A) it may also be a list of 1 to 5 such
	 * objects, each with `kinds` too (1 to 10 project kinds: this module's or
	 * a needed module's): the entry `{part add_members}` draws on a project of
	 * that kind. At most one entry has no `kinds` (it serves every other
	 * project), and no kind is in two entries. Read, it is always a list:
	 * addMembersFor() picks a project's entry.
	 */
	private const ADD_MEMBERS_KEYS = ['action', 'holding', 'says'];

	/** At most this many `add_members` entries (P8-Q9 A). */
	private const ADD_MEMBERS_MAX = 5;

	/**
	 * The `add_members` entry for a project of $kind (as ModuleKinds::on()
	 * sees it; null for a plain project): the entry naming the kind, else the
	 * one with no `kinds`, else null (M2 Part 8 step 8b2, P8-Q9 A).
	 *
	 * @param array<string,mixed> $manifest a read manifest
	 * @return array{action:string,holding:string,says:string,kinds:list<string>}|null
	 */
	public static function addMembersFor(array $manifest, ?string $kind): ?array
		{
		$fallback = null;

		foreach ((array) ($manifest['add_members'] ?? []) as $entry)
			{
			if (!is_array($entry))
				{
				continue;
				}

			$kinds = (array) ($entry['kinds'] ?? []);

			if ($kinds === [])
				{
				$fallback ??= $entry;
				}
			elseif ($kind !== null && in_array($kind, $kinds, true))
				{
				return $entry;
				}
			}

		return $fallback;
		}

	/**
	 * `import` (M2 Part 6 step 6a, M2-Q11 A, P6-Q1 to Q5 A): the two add
	 * actions core's "Import questions" page saves a file's questions through,
	 * as a teacher's posts would be saved:
	 *   questions  the add action on `quiz_check` `questions` `table`, run as if
	 *              posted from the quiz's own page (its row fills `of`)
	 *   choices    the add action on `quiz_check` `choices` `table`, run as if
	 *              posted beside each new question (`beside` its `of`)
	 * The tables and columns are `quiz_check`'s, so module.json needs that too.
	 * Whether each action is the right kind, on the right table, filling exactly
	 * the right columns, is ModuleCheck's (step 9k), which reads actions.cbs.
	 */
	private const IMPORT_KEYS = ['questions', 'choices'];

	/**
	 * `quiz_check` (M2 Part 5 step 5b): where `{part quiz_check}` finds a quiz's
	 * questions and choices. An object of three keys:
	 *   quiz       the table of quizzes: the `row` of every page placing the part
	 *   questions  {"table", "of", "text", "order"}: the questions' table, its
	 *              column naming the quiz, the question's words, and (optional)
	 *              the column they are listed by
	 *   choices    {"table", "of", "text", "right"}: the choices' table, its
	 *              column naming the question, the choice's words, and the
	 *              yes/no column marking the right one
	 * Each `of` must be the table's `names` entry for the table above it, so a
	 * question or choice whose quiz is in the bin is hidden as everywhere else.
	 * The column types are ModuleCheck's (step 9j), which reads install.cbs.
	 */
	private const QUIZ_CHECK_KEYS = ['quiz', 'questions', 'choices'];
	private const QUIZ_CHECK_PARTS = [
		'questions' => ['required' => ['table', 'of', 'text'], 'optional' => ['order']],
		'choices'   => ['required' => ['table', 'of', 'text', 'right'], 'optional' => []],
	];

	/** Fields section 5 names that a later Part reads; refused by name until then. None since Part 14 step 24c. */
	public const LATER = [];

	/** Section 5's top-level `words`, said per kind and per table since Part 14 step 24c (P14-Q5 A, Q11 A). */
	public const WORDS_MOVED = '`words` is said where the words belong: a kind\'s under `kinds` (its `words`, P14-Q5 A), a table\'s under'
		. ' `tables` (its `label` and `plural`). A module has no words of its own beside those.';

	/** Section 5's top-level fields that became keys of a `tables` entry (P10b-Q3 A). */
	public const UNDER_TABLES = ['search', 'comments', 'tags', 'files'];

	public const MAX_NEEDS       = 20;
	public const MAX_SETTINGS    = 50;
	public const MAX_CHOICES     = 50;
	public const MAX_PERMISSIONS = 50;
	public const MAX_PAGES       = 50;
	public const MAX_TABLES      = 50;
	public const MAX_LABELS      = 100;
	public const MAX_LOG         = 100;
	public const MAX_NOTIFY      = 10;
	public const MAX_KINDS       = 10;
	public const MAX_SEARCH      = 20;

	/** A table's `names`: at most this many columns (M2 Part 3 step 3i). */
	public const MAX_NAMES = 10;
	public const MAX_LINES       = 20;

	/** Who a module's notification kind may tell (P10b-Q8 A), in this order. */
	public const NOTIFY_WHO = ['followers', 'project', 'owner', 'responsible', 'see_all'];

	/** A notification kind's starting choice: NotifyKinds' own words. */
	public const NOTIFY_START = ['now', 'summary', 'off'];

	/** A log line's name: core's own form (ActivityLog), the module's id first. */
	public const LOG_NAME = '/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/';

	/** A table or column name as a sheet writes it (SheetHostBfm::NAME), at most 60. */
	public const NAME = '/\A[a-z][a-z0-9_]{0,59}\z/';

	/** What a permission entry takes. */
	private const PERMISSION_KEYS = ['name', 'scope', 'group', 'label', 'description', 'roles'];

	/** What a page entry takes, all of it required, and what it may take besides. */
	private const PAGE_KEYS = ['path', 'sheet', 'kind', 'permission', 'title'];
	private const PAGE_OPTIONAL = ['row', 'after_remove', 'kinds', 'tab', 'link'];

	/** A page's `link`: the words, at most this many characters (M2 Part 3 step 3g). */
	public const LINK_MAX = 120;

	/** A page's tab: at most this many characters (Part 13 step 23c). */
	public const TAB_MAX = 30;

	/** What a `tables` entry takes, and one of its labels. */
	private const TABLE_KEYS = ['shows', 'fields', 'see_all', 'page', 'second_page', 'search', 'comments', 'tags', 'files', 'self_reported', 'label',
		'plural', 'names'];
	private const LABEL_KEYS = ['label', 'help'];

	/** What a `log` entry takes. */
	private const LOG_KEYS = ['name', 'says', 'feed', 'see'];

	/** What a `notify` entry takes, all of it required. */
	private const NOTIFY_KEYS = ['name', 'label', 'start', 'lines', 'who'];

	/** A project kind's keys (P13-Q1 A); KIND_LATER are refused by name with the Part that reads them. */
	private const KIND_KEYS  = ['name', 'label', 'plural', 'levels', 'words'];
	private const KIND_LATER = [
		'tabs'  => 'a kind lists no tabs: each project page in `pages` says the kinds it opens on and its tab (P13-Q5 A)',
		];

	/** A word's keys, in a kind's `words` (P14-Q5 A): the Words tab's two boxes. */
	private const WORD_KEYS = ['singular', 'plural'];

	/** A project kind's name: the module id, then lower-case words joined by _ (osh_course). ProjectService holds the same rule. */
	public const KIND_NAME = '/\A[a-z][a-z0-9]{1,11}(?:_[a-z][a-z0-9]*)+\z/';

	/** projects.kind's width (migration 0016). */
	public const KIND_MAX = 40;

	/** Level names: ProjectLevelStore::MAX_DEPTH levels, each at most 50 characters (C1). */
	public const LEVEL_MAX = 50;

	/**
	 * A page's path: "", "#", or 1 to 4 words and an optional /# (see the
	 * header). A word starts with a letter, so it can never be read as the
	 * page's number.
	 */
	public const PAGE_PATH = '~\A(?:#|[a-z][a-z0-9]*(?:-[a-z0-9]+)*(?:/[a-z][a-z0-9]*(?:-[a-z0-9]+)*){0,3}(?:/#)?)?\z~';

	/** A page's sheet: a file name in pages/. */
	public const PAGE_SHEET = '~\A[a-z0-9][a-z0-9_-]{0,59}\.cbs\z~';

	/** The largest whole number an int setting may hold, either way. */
	public const INT_LIMIT = 1000000000;

	/** What each setting type takes beside name, type, label and help. */
	private const SETTING_KEYS = [
		'int'    => ['min', 'max', 'default'],
		'bool'   => ['default'],
		'choice' => ['choices', 'default'],
		'text'   => ['max', 'default'],
	];

	/**
	 * module.json's text, checked.
	 *
	 * `manifest` is null when anything is wrong; `faults` lists every fault
	 * found, each a sentence naming the field, so an author fixes them all
	 * in one go.
	 *
	 * @return array{manifest:?array{id:string,name:string,version:string,core:string,needs:array<string,string>,settings:array<string,array<string,mixed>>,permissions:array<string,array{scope:string,group:string,label:string,description:string,roles:list<string>}>},faults:list<string>}
	 */
	public static function read(string $text, string $folder): array
		{
		$faults = [];

		if (strlen($text) > self::MAX_BYTES)
			{
			return self::refused('module.json is ' . number_format(strlen($text)) . ' bytes; it may be at most 256 KB.');
			}

		if (!mb_check_encoding($text, 'UTF-8'))
			{
			return self::refused('module.json is not UTF-8 text.');
			}

		if (str_starts_with($text, "\u{FEFF}"))
			{
			$text = substr($text, 3);
			}

		try
			{
			$data = json_decode($text, false, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
			}
		catch (\JsonException $e)
			{
			return self::refused('module.json is not valid JSON (' . $e->getMessage() . ').');
			}

		if (!$data instanceof \stdClass)
			{
			return self::refused('module.json must be one object, { ... }, with the module\'s fields.');
			}

		$data = get_object_vars($data);

		foreach (array_keys($data) as $key)
			{
			$key = (string) $key;

			if (in_array($key, self::FIELDS, true))
				{
				continue;
				}

			if ($key === 'prefix')
				{
				$faults[] = '`prefix` is not a field: the site works it out from the id (the id and _, or the id and . for permissions).';
				}
			elseif (in_array($key, self::UNDER_TABLES, true))
				{
				$faults[] = '`' . $key . '` is said per table: put it under tables, as "tables": {"lesson": {"' . $key . '": '
					. ($key === 'search' ? '["body"]' : 'true') . '}}.';
				}
			elseif ($key === 'words')
				{
				$faults[] = self::WORDS_MOVED;
				}
			elseif (in_array($key, self::LATER, true))
				{
				$faults[] = '`' . $key . '` is not something this version of BlueFusionMetrics reads yet, so a module cannot rely on it. Remove it.';
				}
			else
				{
				$faults[] = '`' . self::shown($key) . '` is not a module.json field. The fields are: ' . implode(', ', self::FIELDS) . '.';
				}
			}

		// ---------------------------------------------------------------- id
		$id = $data['id'] ?? null;

		if (!is_string($id) || preg_match(self::MODULE_ID, $id) !== 1)
			{
			$faults[] = '`id` must be 2 to 12 lower-case letters and digits, starting with a letter (osh).';
			$id       = null;
			}
		elseif ($id !== $folder)
			{
			$faults[] = '`id` is `' . $id . '`, and the module\'s folder is named `' . self::shown($folder) . '`. They must be the same.';
			}

		// -------------------------------------------------------------- name
		$name = $data['name'] ?? null;

		if (!self::isText($name, 1, 80))
			{
			$faults[] = '`name` must be text of 1 to 80 characters, with no line breaks or other control characters,'
				. ' and no spaces at either end.';
			}

		// ---------------------------------------------------- version, core
		foreach (['version' => 'this module\'s version', 'core' => 'the oldest BlueFusionMetrics it runs on'] as $field => $what)
			{
			$value = $data[$field] ?? null;

			if (!is_string($value) || preg_match(self::VERSION, $value) !== 1)
				{
				$faults[] = '`' . $field . '` must be ' . $what . ', as three whole numbers: "1.4.2".';
				}
			}

		// ------------------------------------------------------------- needs
		$needs = [];

		if (array_key_exists('needs', $data))
			{
			$raw = $data['needs'];

			if (!$raw instanceof \stdClass)
				{
				$faults[] = '`needs` must be an object of module id => oldest version: {"abc": "1.0.0"}.';
				}
			else
				{
				$raw = get_object_vars($raw);

				if (count($raw) > self::MAX_NEEDS)
					{
					$faults[] = '`needs` names ' . count($raw) . ' modules; at most ' . self::MAX_NEEDS . '.';
					}

				foreach ($raw as $other => $version)
					{
					$other = (string) $other;

					if (preg_match(self::MODULE_ID, $other) !== 1)
						{
						$faults[] = '`needs` names `' . self::shown($other) . '`, which is not a module id.';
						continue;
						}

					if ($other === $id)
						{
						$faults[] = '`needs` names this module itself.';
						continue;
						}

					if (!is_string($version) || preg_match(self::VERSION, $version) !== 1)
						{
						$faults[] = '`needs` gives `' . $other . '` a version that is not three whole numbers.';
						continue;
						}

					$needs[$other] = $version;
					}

				ksort($needs, SORT_STRING);
				}
			}

		// ---------------------------------------------------------- settings
		$settings = [];

		if (array_key_exists('settings', $data))
			{
			$raw = $data['settings'];

			if (!is_array($raw))
				{
				$faults[] = '`settings` must be a list, [ {...}, {...} ].';
				}
			elseif (count($raw) > self::MAX_SETTINGS)
				{
				$faults[] = '`settings` has ' . count($raw) . ' entries; at most ' . self::MAX_SETTINGS . '.';
				}
			else
				{
				foreach ($raw as $n => $entry)
					{
					$checked = self::setting($entry, $n + 1, $id);

					if (is_string($checked))
						{
						$faults[] = $checked;
						continue;
						}

					if (isset($settings[$checked['name']]))
						{
						$faults[] = '`settings` names `' . $checked['name'] . '` twice.';
						continue;
						}

					$settings[$checked['name']] = $checked;
					unset($settings[$checked['name']]['name']);
					}
				}
			}

		// ------------------------------------------------------- permissions
		$permissions = [];

		if (array_key_exists('permissions', $data))
			{
			$raw = $data['permissions'];

			if (!is_array($raw))
				{
				$faults[] = '`permissions` must be a list, [ {...}, {...} ].';
				}
			elseif (count($raw) > self::MAX_PERMISSIONS)
				{
				$faults[] = '`permissions` has ' . count($raw) . ' entries; at most ' . self::MAX_PERMISSIONS . '.';
				}
			else
				{
				foreach ($raw as $n => $entry)
					{
					$checked = self::permission($entry, $n + 1, $id);

					if (is_string($checked))
						{
						$faults[] = $checked;
						continue;
						}

					if (isset($permissions[$checked['name']]))
						{
						$faults[] = '`permissions` names `' . $checked['name'] . '` twice.';
						continue;
						}

					$permissions[$checked['name']] = $checked;
					unset($permissions[$checked['name']]['name']);
					}
				}
			}

		// ------------------------------------------------------------- pages
		$pages = [];

		if (array_key_exists('pages', $data))
			{
			$raw = $data['pages'];

			if (!is_array($raw))
				{
				$faults[] = '`pages` must be a list, [ {...}, {...} ].';
				}
			elseif (count($raw) > self::MAX_PAGES)
				{
				$faults[] = '`pages` has ' . count($raw) . ' entries; at most ' . self::MAX_PAGES . '.';
				}
			else
				{
				$seen = [];

				foreach ($raw as $n => $entry)
					{
					$checked = self::page($entry, $n + 1, $id, $permissions, array_keys($needs));

					if (is_string($checked))
						{
						$faults[] = $checked;
						continue;
						}

					$key = $checked['kind'] . ' ' . $checked['path'];

					if (isset($seen[$key]))
						{
						$faults[] = '`pages` names the ' . $checked['kind'] . ' page `' . $checked['path'] . '` twice.';
						continue;
						}

					$seen[$key] = true;
					$pages[]    = $checked;
					}
				}
			}

		// ------------------------------------------------------------ tables
		$tables = [];

		if (array_key_exists('tables', $data))
			{
			$raw = $data['tables'];

			if (!$raw instanceof \stdClass)
				{
				$faults[] = '`tables` must be an object of table name => {"shows": ..., "fields": {...}}.';
				}
			else
				{
				$raw = get_object_vars($raw);

				if (count($raw) > self::MAX_TABLES)
					{
					$faults[] = '`tables` names ' . count($raw) . ' tables; at most ' . self::MAX_TABLES . '.';
					}
				else
					{
					foreach ($raw as $table => $entry)
						{
						$checked = self::table((string) $table, $entry, $id, $permissions);

						if (is_string($checked))
							{
							$faults[] = $checked;
							continue;
							}

						$tables[(string) $table] = $checked;
						}
					}
				}
			}

		// --------------------------------------------------------------- log
		$log = [];

		if (array_key_exists('log', $data))
			{
			$raw = $data['log'];

			if (!is_array($raw))
				{
				$faults[] = '`log` must be a list, [ {...}, {...} ].';
				}
			elseif (count($raw) > self::MAX_LOG)
				{
				$faults[] = '`log` has ' . count($raw) . ' entries; at most ' . self::MAX_LOG . '.';
				}
			else
				{
				foreach ($raw as $n => $entry)
					{
					$checked = self::logLine($entry, $n + 1, $id, $permissions);

					if (is_string($checked))
						{
						$faults[] = $checked;
						continue;
						}

					if (isset($log[$checked['name']]))
						{
						$faults[] = '`log` names `' . $checked['name'] . '` twice.';
						continue;
						}

					$log[$checked['name']] = $checked;
					unset($log[$checked['name']]['name']);
					}
				}
			}

		// -------------------------------------------- quiz_check (M2 Part 5 step 5b)
		$quizCheck = null;

		if (array_key_exists('quiz_check', $data))
			{
			$checked = self::quizCheck($data['quiz_check'], $tables);

			if (is_string($checked))
				{
				$faults[] = $checked;
				}
			else
				{
				$quizCheck = $checked;
				}
			}

		// ---------------------------------------- add_members (M2 Part 7 step 7a)
		$addMembers = null;

		if (array_key_exists('add_members', $data))
			{
			$raw     = $data['add_members'];
			$entries = is_array($raw) ? $raw : [$raw];
			$list    = [];

			if (is_array($raw) && ($raw === [] || count($raw) > self::ADD_MEMBERS_MAX || !array_is_list($raw)))
				{
				$faults[] = '`add_members` as a list holds 1 to ' . self::ADD_MEMBERS_MAX . ' objects, each with `kinds`.';
				$entries  = [];
				}

			foreach ($entries as $n => $entry)
				{
				$checked = self::addMembers($entry, $permissions, is_array($raw) ? $n + 1 : null, $id, array_keys($needs));

				if (is_string($checked))
					{
					$faults[] = $checked;
					continue;
					}

				$list[] = $checked;
				}

			// One entry for each kind of project (P8-Q9 A).
			$seenKinds = [];
			$open      = 0;

			foreach ($list as $entry)
				{
				$open += $entry['kinds'] === [] ? 1 : 0;

				foreach ($entry['kinds'] as $k)
					{
					if (isset($seenKinds[$k]))
						{
						$faults[] = '`add_members` names the kind `' . $k . '` in two entries; a project shows one button.';
						}

					$seenKinds[$k] = true;
					}
				}

			if ($open > 1)
				{
				$faults[] = '`add_members` has ' . $open . ' entries with no `kinds`; at most one serves every project its others do not name.';
				}

			$addMembers = $list;
			}

		// ------------------------------------------- reactions (U1 Part 0b)
		$reactionKinds = [];
		$reactionQuiet = [];

		if (array_key_exists('reactions', $data))
			{
			$raw = $data['reactions'];

			if (!$raw instanceof \stdClass || get_object_vars($raw) === [] || count(get_object_vars($raw)) > self::REACTIONS_MAX)
				{
				$faults[] = '`reactions` is an object of 1 to ' . self::REACTIONS_MAX . ' entries, each an event as {on} names it'
					. ' with the kinds of project it runs for: {"core.member.added": {"kinds": ["<a kind of project>"]}}.';
				}
			else
				{
				foreach (get_object_vars($raw) as $event => $entry)
					{
					$event = (string) $event;
					$at    = '`reactions` `' . self::shown($event) . '`';

					if (preg_match(self::EVENT_NAME, $event) !== 1)
						{
						$faults[] = '`reactions`: `' . self::shown($event) . '` is not an event name, as {on} writes it (core.member.added).';
						continue;
						}

					$vars = $entry instanceof \stdClass ? get_object_vars($entry) : null;

					$keys = $vars === null ? [] : array_keys($vars);
					sort($keys);

					if ($vars === null || !in_array($keys, [['kinds'], ['kinds', 'unheld']], true) || !is_array($vars['kinds']) || $vars['kinds'] === []
						|| !array_is_list($vars['kinds']) || count($vars['kinds']) > self::MAX_KINDS
						|| (array_key_exists('unheld', $vars) && $vars['unheld'] !== 'skip'))
						{
						$faults[] = $at . ' takes `kinds`, a list of 1 to ' . self::MAX_KINDS . ' kind names, and optionally "unheld": "skip":'
							. ' {"kinds": ["<a kind of project>"], "unheld": "skip"}.';
						continue;
						}

					if (array_key_exists('unheld', $vars))
						{
						$reactionQuiet[] = $event;
						}

					$list = [];

					foreach ($vars['kinds'] as $one)
						{
						if (!is_string($one) || strlen($one) > self::KIND_MAX || preg_match(self::KIND_NAME, $one) !== 1 || in_array($one, $list, true))
							{
							$faults[] = $at . ': `kinds` lists different kind names, a module\'s id, _ and lower-case words (osh_course).';
							continue 2;
							}

						if ($id !== null && !str_starts_with($one, $id . '_')
							&& !in_array(substr($one, 0, (int) strpos($one, '_')), array_map('strval', array_keys($needs)), true))
							{
							$faults[] = $at . ': `kinds` names `' . $one . '`, a kind of a module this one does not need.';
							continue 2;
							}

						$list[] = $one;
						}

					$reactionKinds[$event] = $list;
					}
				}
			}

		// ----------------------------------------------- help (U1 Part 1e)
		// The module's user guide: its groups and the topic of each page (Help\HelpLibrary::readIndex);
		// its files in help/ are checked by ModuleCheck.
		$help = null;

		if (array_key_exists('help', $data))
			{
			$read = \Bfm\Core\Help\HelpLibrary::readIndex($data['help'], (string) $id);

			if ($read['index'] === null)
				{
				array_push($faults, ...$read['faults']);
				}
			else
				{
				$help = $read['index'];

				foreach (array_keys($help['pages']) as $path)
					{
					if (!in_array($path, array_map(static fn (array $p): string => (string) $p['path'], $pages), true))
						{
						$faults[] = '`help` `pages` names `' . self::shown($path) . '`, which is not one of this module\'s `pages`.';
						}
					}
				}
			}

		// ---------------------------------------------- import (M2 Part 6 step 6a)
		$import = null;

		if (array_key_exists('import', $data))
			{
			$checked = self::import($data['import'], array_key_exists('quiz_check', $data));

			if (is_string($checked))
				{
				$faults[] = $checked;
				}
			else
				{
				$import = $checked;
				}
			}

		// ------------------------------------------------------------ notify
		$notify = [];

		if (array_key_exists('notify', $data))
			{
			$raw = $data['notify'];

			if (!is_array($raw))
				{
				$faults[] = '`notify` must be a list, [ {...}, {...} ].';
				}
			elseif (count($raw) > self::MAX_NOTIFY)
				{
				$faults[] = '`notify` has ' . count($raw) . ' entries; at most ' . self::MAX_NOTIFY . '.';
				}
			else
				{
				$fed = [];

				foreach ($raw as $n => $entry)
					{
					$checked = self::notifyKind($entry, $n + 1, $id, $log);

					if (is_string($checked))
						{
						$faults[] = $checked;
						continue;
						}

					if (isset($notify[$checked['name']]))
						{
						$faults[] = '`notify` names `' . $checked['name'] . '` twice.';
						continue;
						}

					foreach ($checked['lines'] as $line)
						{
						if (isset($fed[$line]))
							{
							$faults[] = '`notify` `' . $checked['name'] . '` and `' . $fed[$line] . '` are both fed by `' . $line . '`.'
								. ' A line feeds at most one kind: a person is told once about each change.';
							continue 2;
							}

						$fed[$line] = $checked['name'];
						}

					$notify[$checked['name']] = $checked;
					unset($notify[$checked['name']]['name']);
					}
				}
			}

		// ------------------------------------------------------------- kinds
		$kinds       = [];
		$kindsBefore = count($faults);

		if (array_key_exists('kinds', $data))
			{
			$raw = $data['kinds'];

			if (!is_array($raw))
				{
				$faults[] = '`kinds` must be a list, [ {...}, {...} ].';
				}
			elseif (count($raw) > self::MAX_KINDS)
				{
				$faults[] = '`kinds` has ' . count($raw) . ' entries; at most ' . self::MAX_KINDS . '.';
				}
			else
				{
				$labels = [];

				foreach ($raw as $n => $entry)
					{
					$checked = self::kind($entry, $n + 1, $id);

					if (is_string($checked))
						{
						$faults[] = $checked;
						continue;
						}

					if (isset($kinds[$checked['name']]))
						{
						$faults[] = '`kinds` names `' . $checked['name'] . '` twice.';
						continue;
						}

					$folded = mb_strtolower($checked['label']);

					if (isset($labels[$folded]))
						{
						$faults[] = '`kinds` `' . $labels[$folded] . '` and `' . $checked['name'] . '` are both called "' . $checked['label']
							. '". Two kinds of one module would show two buttons with the same words.';
						continue;
						}

					$labels[$folded]          = $checked['name'];
					$kinds[$checked['name']] = $checked;
					unset($kinds[$checked['name']]['name']);
					}
				}
			}

		// ------------------------------------- pages against kinds (step 23c)
		// Checked only when `kinds` itself read cleanly: a kind it refused is
		// said once, not again for every page naming it.
		if (count($faults) === $kindsBefore)
			{
			array_push($faults, ...self::pageKindFaults($pages, $kinds, $id));

			// U1 Part 0b: a reaction's own kinds the same way.
			foreach ($reactionKinds as $event => $list)
				{
				foreach ($list as $k)
					{
					if ($id !== null && str_starts_with($k, $id . '_') && !isset($kinds[$k]))
						{
						$faults[] = '`reactions` `' . $event . '`: `kinds` names `' . $k . '`, which is not in this module\'s `kinds`.'
							. ' It has: ' . ($kinds === [] ? 'none' : implode(', ', array_keys($kinds))) . '.';
						}
					}
				}

			// M2 Part 8 step 8b2 (P8-Q9 A): an `add_members` entry's own kinds are this module's (a needed module's are ModuleCheck's).
			foreach ((array) $addMembers as $n => $entry)
				{
				foreach ($entry['kinds'] as $k)
					{
					if ($id !== null && str_starts_with($k, $id . '_') && !isset($kinds[$k]))
						{
						$faults[] = '`add_members` entry ' . ($n + 1) . ': `kinds` names `' . $k . '`, which is not in this module\'s `kinds`.'
							. ' It has: ' . ($kinds === [] ? 'none' : implode(', ', array_keys($kinds))) . '.';
						}
					}
				}
			}

		if ($faults !== [])
			{
			return ['manifest' => null, 'faults' => $faults];
			}

		return [
			'manifest' => [
				'id'          => (string) $id,
				'name'        => (string) $name,
				'version'     => (string) $data['version'],
				'core'        => (string) $data['core'],
				'needs'       => $needs,
				'settings'    => $settings,
				'permissions' => $permissions,
				'pages'       => $pages,
				'tables'      => $tables,
				'log'         => $log,
				'notify'      => $notify,
				'kinds'       => $kinds,
				'quiz_check'  => $quizCheck,
				'import'      => $import,
				'add_members' => $addMembers,
				'reactions'   => $reactionKinds,
				'reactions_quiet' => $reactionQuiet,
				'help'        => $help,
				],
			'faults'   => [],
			];
		}

	/**
	 * A page's address with its number shown as {number}, for the review page:
	 * /osh/quiz/{number}, /projects/{number}/osh/grades.
	 *
	 * @param array{path:string,kind:string} $page one entry of manifest['pages']
	 */
	public static function pageAddress(string $id, array $page): string
		{
		$path = str_replace('#', '{number}', $page['path']);
		$tail = '/' . $id . ($path === '' ? '' : '/' . $path);

		return $page['kind'] === 'project' ? '/projects/{number}' . $tail : $tail;
		}

	/**
	 * Why this site's core is too old for the module, or null.
	 *
	 * @param array{core:string} $manifest
	 */
	public static function coreFault(array $manifest, string $coreVersion): ?string
		{
		if (self::compare($manifest['core'], $coreVersion) <= 0)
			{
			return null;
			}

		return 'It needs BlueFusionMetrics ' . $manifest['core'] . ' or later; this site is ' . $coreVersion . '.';
		}

	/**
	 * Two versions in three numbers: -1, 0 or 1. Compared number by number,
	 * so 1.10.0 is newer than 1.9.0.
	 */
	public static function compare(string $a, string $b): int
		{
		$x = array_map('intval', explode('.', $a));
		$y = array_map('intval', explode('.', $b));

		return $x <=> $y;
		}

	/**
	 * A setting's default as a sheet reads it. A bool reads 1 or 0. The value
	 * in use is the account's stored one when it passes check() (Part 6 step
	 * 13, ModuleRegistry::drawn()); this is used otherwise.
	 *
	 * @param array<string,mixed> $setting one entry of manifest['settings']
	 */
	public static function value(array $setting): int|string
		{
		return match ($setting['type'])
			{
			'bool'  => $setting['default'] ? 1 : 0,
			'int'   => (int) $setting['default'],
			default => (string) $setting['default'],
			};
		}

	/**
	 * What a typed or stored value stands for under the setting's rule, as a
	 * sheet reads it, or null when it breaks the rule (Part 6 step 13, P6-Q2
	 * A). The same check for the settings page and for a stored row, so a
	 * hand-edited row can never reach a sheet.
	 *
	 *   int     a whole number, from min to max (spaces at either end ignored)
	 *   bool    "1" or "0" exactly
	 *   choice  exactly one of the choices
	 *   text    UTF-8, line breaks kept as \n, no other control character but
	 *           tab, spaces and line breaks at either end removed, at most
	 *           max characters
	 *
	 * @param array<string,mixed> $setting one entry of manifest['settings']
	 */
	public static function check(array $setting, string $raw): int|string|null
		{
		switch ($setting['type'])
			{
			case 'bool':
				return $raw === '1' ? 1 : ($raw === '0' ? 0 : null);

			case 'int':
				$raw = trim($raw);

				if (preg_match('/\A-?[0-9]{1,10}\z/', $raw) !== 1)
					{
					return null;
					}

				$n = (int) $raw;

				return $n < $setting['min'] || $n > $setting['max'] ? null : $n;

			case 'choice':
				return in_array($raw, $setting['choices'], true) ? $raw : null;

			default: // text
				if (!mb_check_encoding($raw, 'UTF-8'))
					{
					return null;
					}

				$raw = trim(str_replace(["\r\n", "\r"], "\n", $raw));

				if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $raw) === 1 || mb_strlen($raw) > $setting['max'])
					{
					return null;
					}

				return $raw;
			}
		}

	/**
	 * A checked value as the settings table holds it: a bool "1" or "0", an
	 * int its digits, a choice or text as it is.
	 */
	public static function stored(int|string $value): string
		{
		return (string) $value;
		}

	/**
	 * What a setting may hold, in words, for a refusal on the settings page.
	 *
	 * @param array<string,mixed> $setting one entry of manifest['settings']
	 */
	public static function ruleText(array $setting): string
		{
		$label = (string) $setting['label'];

		return match ($setting['type'])
			{
			'bool'   => $label . ': on or off.',
			'int'    => $label . ': a whole number from ' . number_format((int) $setting['min']) . ' to '
				. number_format((int) $setting['max']) . '.',
			'choice' => $label . ': one of the choices listed.',
			default  => $label . ': text of at most ' . (int) $setting['max'] . ' characters, with no control characters.',
			};
		}

	// ----------------------------------------------------------- internals

	/**
	 * One entry of `settings`, checked: the entry with its keys, or a fault.
	 *
	 * @return array<string,mixed>|string
	 */
	private static function setting(mixed $entry, int $n, ?string $id): array|string
		{
		$at = '`settings` entry ' . $n;

		if (!$entry instanceof \stdClass)
			{
			return $at . ' must be an object, {"name": ..., "type": ..., ...}.';
			}

		$entry = get_object_vars($entry);
		$name  = $entry['name'] ?? null;

		if (!is_string($name) || preg_match('/\A[a-z][a-z0-9]{1,11}_[a-z0-9_]+\z/', $name) !== 1 || strlen($name) > 64)
			{
			return $at . ' must have a `name` of the module\'s id, _, and lower-case letters, digits and _ (osh_pass_mark),'
				. ' at most 64 in all.';
			}

		$at = '`settings` `' . $name . '`';

		if ($id !== null && !str_starts_with($name, $id . '_'))
			{
			return $at . ' must start with this module\'s id and _ (' . $id . '_).';
			}

		$type = $entry['type'] ?? null;

		if (!is_string($type) || !isset(self::SETTING_KEYS[$type]))
			{
			return $at . ' must have a `type` of ' . implode(', ', array_keys(self::SETTING_KEYS)) . '.';
			}

		$allowed = array_merge(['name', 'type', 'label', 'help'], self::SETTING_KEYS[$type]);
		$extra   = array_diff(array_map('strval', array_keys($entry)), $allowed);

		if ($extra !== [])
			{
			return $at . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . ', which a ' . $type . ' setting does not take.'
				. ' It takes: ' . implode(', ', $allowed) . '.';
			}

		foreach (self::SETTING_KEYS[$type] as $key)
			{
			if (!array_key_exists($key, $entry))
				{
				return $at . ' is a ' . $type . ' setting and needs `' . $key . '`.';
				}
			}

		if (!self::isText($entry['label'] ?? null, 1, 100))
			{
			return $at . ' needs a `label` of 1 to 100 characters (what the settings page shows).';
			}

		if (array_key_exists('help', $entry) && !self::isText($entry['help'], 1, 500))
			{
			return $at . ': `help` must be 1 to 500 characters.';
			}

		$out = ['name' => $name, 'type' => $type, 'label' => $entry['label'], 'help' => (string) ($entry['help'] ?? '')];

		switch ($type)
			{
			case 'int':
				foreach (['min', 'max', 'default'] as $key)
					{
					if (!is_int($entry[$key]) || abs($entry[$key]) > self::INT_LIMIT)
						{
						return $at . ': `' . $key . '` must be a whole number from -1,000,000,000 to 1,000,000,000.';
						}
					}

				if ($entry['min'] > $entry['max'] || $entry['default'] < $entry['min'] || $entry['default'] > $entry['max'])
					{
					return $at . ': `default` must be from `min` to `max`, and `min` no more than `max`.';
					}

				return $out + ['min' => $entry['min'], 'max' => $entry['max'], 'default' => $entry['default']];

			case 'bool':
				if (!is_bool($entry['default']))
					{
					return $at . ': `default` must be true or false.';
					}

				return $out + ['default' => $entry['default']];

			case 'choice':
				$choices = $entry['choices'];

				if (!is_array($choices) || $choices === [] || count($choices) > self::MAX_CHOICES)
					{
					return $at . ': `choices` must be a list of 1 to ' . self::MAX_CHOICES . ' texts.';
					}

				foreach ($choices as $choice)
					{
					if (!self::isText($choice, 1, 100))
						{
						return $at . ': each of `choices` must be text of 1 to 100 characters.';
						}
					}

				if (count(array_unique($choices)) !== count($choices))
					{
					return $at . ': `choices` names one choice twice.';
					}

				if (!in_array($entry['default'], $choices, true))
					{
					return $at . ': `default` must be one of `choices`.';
					}

				return $out + ['choices' => array_values($choices), 'default' => $entry['default']];

			default: // text
				if (!is_int($entry['max']) || $entry['max'] < 1 || $entry['max'] > 1000)
					{
					return $at . ': `max` must be a whole number from 1 to 1000 (characters).';
					}

				if (!is_string($entry['default']) || mb_strlen($entry['default']) > $entry['max']
					|| preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $entry['default']) === 1)
					{
					return $at . ': `default` must be text no longer than `max`, with no control characters.';
					}

				return $out + ['max' => $entry['max'], 'default' => $entry['default']];
			}
		}

	/**
	 * One entry of `permissions`, checked: the entry with its keys, or a fault.
	 * $id is null when the module's id itself is faulty (the prefix is then
	 * not checked; the id's own fault is reported).
	 *
	 * @return array{name:string,scope:string,group:string,label:string,description:string,roles:list<string>}|string
	 */
	private static function permission(mixed $entry, int $n, ?string $id): array|string
		{
		$at = '`permissions` entry ' . $n;

		if (!$entry instanceof \stdClass)
			{
			return $at . ' must be an object, {"name": ..., "scope": ..., "label": ..., "description": ...}.';
			}

		$entry = get_object_vars($entry);
		$name  = $entry['name'] ?? null;

		if (!is_string($name) || !\Bfm\Core\Permissions\PermissionRegistry::isValidName($name))
			{
			return $at . ' must have a `name` of the module\'s id, a dot, and lower-case words joined by dots'
				. ' (osh.quiz.take), at most 100 in all.';
			}

		$at = '`permissions` `' . $name . '`';

		if ($id !== null && !str_starts_with($name, $id . '.'))
			{
			return $at . ' must start with this module\'s id and a dot (' . $id . '.).';
			}

		$extra = array_diff(array_map('strval', array_keys($entry)), self::PERMISSION_KEYS);

		if ($extra !== [])
			{
			return $at . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . ', which a permission does not take.'
				. ' It takes: ' . implode(', ', self::PERMISSION_KEYS) . '.';
			}

		$scope = $entry['scope'] ?? null;

		if ($scope !== 'site' && $scope !== 'project')
			{
			return $at . ' needs a `scope` of site (anywhere on the site) or project (in a project, through the person\'s'
				. ' project role).';
			}

		if (!self::isText($entry['label'] ?? null, 1, 100))
			{
			return $at . ' needs a `label` of 1 to 100 characters (the role editor\'s tick box).';
			}

		if (!self::isText($entry['description'] ?? null, 1, 300))
			{
			return $at . ' needs a `description` of 1 to 300 characters (the line under the tick box).';
			}

		if (array_key_exists('group', $entry) && !self::isText($entry['group'], 1, 60))
			{
			return $at . ': `group` must be 1 to 60 characters.';
			}

		$roles = [];

		if (array_key_exists('roles', $entry))
			{
			$roles = self::suggestedRoles($entry['roles'], $scope, $at);

			if (is_string($roles))
				{
				return $roles;
				}
			}

		return [
			'name'        => $name,
			'scope'       => $scope,
			'group'       => (string) ($entry['group'] ?? ''),
			'label'       => $entry['label'],
			'description' => $entry['description'],
			'roles'       => $roles,
			];
		}

	/**
	 * A permission's `roles` (Part 13 step 23e, P13-Q10 A, Q11 A): the keys,
	 * in the order Roles and Limits lists them, or a fault.
	 *
	 * @return list<string>|string
	 */
	private static function suggestedRoles(mixed $raw, string $scope, string $at): array|string
		{
		$keys  = ModuleSuggestedRoles::keysFor($scope);
		$takes = $scope === 'site'
			? 'A site permission may suggest the site roles admin, member and basic.'
			: 'A project permission may suggest the project roles lead, contributor, commenter and viewer, and the Limits full and'
				. ' restricted.';

		if (!is_array($raw) || $raw === [] || !array_is_list($raw))
			{
			return $at . ': `roles` must be a list of the starting roles it suggests, by their keys, or left out. ' . $takes;
			}

		$seen = [];

		foreach ($raw as $key)
			{
			if (!is_string($key))
				{
				return $at . ': `roles` must list keys as text. ' . $takes;
				}

			if (isset($seen[$key]))
				{
				return $at . ': `roles` names `' . $key . '` twice.';
				}

			if (!in_array($key, $keys, true))
				{
				$why = match (true)
					{
					in_array($key, ModuleSuggestedRoles::SITE, true)    => ' `' . $key . '` is a site role, and this is a project permission.',
					in_array($key, ModuleSuggestedRoles::PROJECT, true) => ' `' . $key . '` is a project role, and this is a site permission.',
					in_array($key, ModuleSuggestedRoles::LIMITS, true)  => ' `' . $key . '` is a Limit, and a Limit holds only project'
						. ' permissions.',
					default => ' `' . self::shown($key) . '` is not the key of a starting role. Keys never change when a role is renamed, so a'
						. ' module names roles by key, not by name.',
					};

				return $at . ': `roles`:' . $why . ' ' . $takes;
				}

			$seen[$key] = true;
			}

		return array_values(array_filter($keys, static fn (string $k): bool => isset($seen[$k])));
		}

	/**
	 * One entry of `pages`, checked: the entry, or a fault. $permissions are
	 * this module's own, already checked; $id is null when the id itself is
	 * faulty (its own fault is reported, and own permissions are not looked
	 * for). $needs are the ids this module's `needs` names: a page's `kinds`
	 * may name their kinds too (M2 Part 8 step 8b2, P8-Q8 A; whether that
	 * module brings the kind is ModuleCheck's, which reads it).
	 *
	 * @param array<string,array{scope:string}> $permissions
	 * @param list<string|int>                  $needs
	 * @return array{path:string,sheet:string,kind:string,permission:string,title:string,row:?string,after_remove:?string,kinds:list<string>,tab:?string,link:?array{to:string,says:string}}|string
	 */
	private static function page(mixed $entry, int $n, ?string $id, array $permissions, array $needs = []): array|string
		{
		$at = '`pages` entry ' . $n;

		if (!$entry instanceof \stdClass)
			{
			return $at . ' must be an object, {"path": ..., "sheet": ..., "kind": ..., "permission": ..., "title": ...}.';
			}

		$entry = get_object_vars($entry);
		$takes = array_merge(self::PAGE_KEYS, self::PAGE_OPTIONAL);
		$extra = array_diff(array_map('strval', array_keys($entry)), $takes);

		if ($extra !== [])
			{
			return $at . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . ', which a page does not take.'
				. ' It takes: ' . implode(', ', $takes) . '.';
			}

		$path = $entry['path'] ?? null;

		if (!is_string($path) || strlen($path) > 100 || preg_match(self::PAGE_PATH, $path) !== 1)
			{
			return $at . ' needs a `path` of up to 4 lower-case words joined by / (each starting with a letter, - between'
				. ' parts), optionally ending in /# for the page\'s number: "quiz/#". "" is the module\'s own address.';
			}

		$at = '`pages` `' . ($path === '' ? '(the module\'s own address)' : $path) . '`';

		// P9-Q1 A: a form posts to its own page, so `do` is not needed for
		// actions; it stays refused, since freeing a word later breaks nothing
		// and reserving one later would.
		if ($path === 'do' || str_starts_with($path, 'do/'))
			{
			return $at . ': a path may not start with `do`, which the site keeps for itself.';
			}

		$row = null;

		if (array_key_exists('row', $entry))
			{
			$row = $entry['row'];

			if (!is_string($row) || preg_match(self::NAME, $row) !== 1)
				{
				return $at . ': `row` must name one of the module\'s tables (lower-case letters, digits and _, starting with a'
					. ' letter).';
				}

			if ($path !== '#' && !str_ends_with($path, '/#'))
				{
				return $at . ' says `row`, and its path has no number: `row` names the table whose row the page\'s number is.'
					. ' End the path in /# ("' . ($path === '' ? '#' : $path . '/#') . '").';
				}
			}

		// P10-Q2 A: where a remove sends the browser. Whether the page places a
		// remove form, and whether the path is one of the module's pages, is
		// ModuleCheck's (it reads the sheets).
		$afterRemove = null;

		if (array_key_exists('after_remove', $entry))
			{
			$afterRemove = $entry['after_remove'];

			if (!is_string($afterRemove) || strlen($afterRemove) > 100 || preg_match(self::PAGE_PATH, $afterRemove) !== 1
				|| str_contains($afterRemove, '#'))
				{
				return $at . ': `after_remove` must be the path of another page of this module with no number ("notes"; "" for'
					. ' the module\'s own address): the row it was on is gone, so there is no number to go back to.';
				}
			}

		$sheet = $entry['sheet'] ?? null;

		if (!is_string($sheet) || preg_match(self::PAGE_SHEET, $sheet) !== 1)
			{
			return $at . ' needs a `sheet`: the name of its file in pages/, lower-case, ending in .cbs (quiz.cbs).';
			}

		$kind = $entry['kind'] ?? null;

		if ($kind !== 'site' && $kind !== 'project')
			{
			return $at . ' needs a `kind` of site (its own address) or project (inside a project, under its header).';
			}

		if (!self::isText($entry['title'] ?? null, 1, 100))
			{
			return $at . ' needs a `title` of 1 to 100 characters.';
			}

		$permission = $entry['permission'] ?? null;

		if (!is_string($permission) || !\Bfm\Core\Permissions\PermissionRegistry::isValidName($permission))
			{
			return $at . ' needs a `permission`: every module page needs one (P6-Q3 A), named as permissions are'
				. ' (osh.quiz.take).';
			}

		$scope = $kind === 'site' ? 'a site' : 'a project';

		if ($id !== null && str_starts_with($permission, $id . '.'))
			{
			if (!isset($permissions[$permission]))
				{
				return $at . ' needs `' . $permission . '`, which is not in this module\'s `permissions`.';
				}

			if ($permissions[$permission]['scope'] !== $kind)
				{
				return $at . ' is ' . $scope . ' page, so its permission must be ' . $scope . ' permission; `' . $permission
					. '` is not.';
				}
			}
		else
			{
			$core = \Bfm\Core\Permissions\PermissionRegistry::core();

			if (!$core->has($permission))
				{
				return $at . ' needs `' . $permission . '`, which is neither one of this module\'s own permissions nor one of'
					. ' BlueFusionMetrics\' own.';
				}

			if ($core->scopeOf($permission) !== $kind)
				{
				return $at . ' is ' . $scope . ' page, so its permission must be ' . $scope . ' permission; `' . $permission
					. '` is not.';
				}
			}

		// Part 13 step 23c (P13-Q5 A): which projects it opens on, and its tab.
		// Whether each kind is this module's is pageKindFaults()'s, once `kinds`
		// is read.
		$pageKinds = [];

		if (array_key_exists('kinds', $entry))
			{
			$raw = $entry['kinds'];

			if ($kind !== 'project')
				{
				return $at . ' says `kinds`, and it is a site page. Only a project page opens on some kinds of project.';
				}

			if (!is_array($raw) || $raw === [] || count($raw) > self::MAX_KINDS)
				{
				return $at . ': `kinds` must be a list of 1 to ' . self::MAX_KINDS . ' of this module\'s kinds (["osh_course"]). Leave it'
					. ' out for a page that opens on every project.';
				}

			foreach ($raw as $k)
				{
				if (!is_string($k) || strlen($k) > self::KIND_MAX || preg_match(self::KIND_NAME, $k) !== 1)
					{
					return $at . ': `kinds` must list kind names, the module\'s id, _ and lower-case words (osh_course).';
					}

				if ($id !== null && !str_starts_with($k, $id . '_') && !in_array(substr($k, 0, (int) strpos($k, '_')), array_map('strval', $needs), true))
					{
					return $at . ': `kinds` names `' . $k . '`, another module\'s kind, of a module this one does not need. A page opens'
						. ' only on its own module\'s kinds and those of a module its `needs` names.';
					}

				if (in_array($k, $pageKinds, true))
					{
					return $at . ': `kinds` names `' . $k . '` twice.';
					}

				$pageKinds[] = $k;
				}
			}

		$tab = null;

		if (array_key_exists('tab', $entry))
			{
			if ($kind !== 'project')
				{
				return $at . ' says `tab`, and it is a site page. Only a project page is drawn as a tab, after the project\'s own.';
				}

			if (str_contains($path, '#'))
				{
				return $at . ' says `tab`, and its path has a number. A tab opens the same page each time, so it is a page with no'
					. ' number.';
				}

			if (!self::isText($entry['tab'], 1, self::TAB_MAX))
				{
				return $at . ': `tab` must be 1 to ' . self::TAB_MAX . ' characters, the words on the tab ("Grades").';
				}

			$tab = $entry['tab'];
			}

		// M2 Part 3 step 3g (P3-Q2 A): a link drawn only for readers its page lets in. Whether
		// `to` is a page of this module, of the same row, and {part link} is placed is ModuleCheck's.
		$link = null;

		if (array_key_exists('link', $entry))
			{
			$raw  = $entry['link'];
			$keys = $raw instanceof \stdClass ? array_map('strval', array_keys(get_object_vars($raw))) : [];
			sort($keys);

			if (!$raw instanceof \stdClass || $keys !== ['says', 'to'] || !is_string($raw->to) || strlen($raw->to) > 100
				|| preg_match(self::PAGE_PATH, $raw->to) !== 1 || !self::isText($raw->says, 1, self::LINK_MAX))
				{
				return $at . ': `link` must be {"to": the path of another page of this module, "says": the link\'s words, 1 to '
					. self::LINK_MAX . ' characters}, and nothing else.';
				}

			if ($raw->to === $path)
				{
				return $at . ': `link` goes to the page itself. A link goes to another page of this module.';
				}

			if (str_contains($raw->to, '#') && $row === null)
				{
				return $at . ': `link` goes to `' . $raw->to . '`, a page with a number, and this page has no `row`. The link takes'
					. ' this page\'s own number, so it goes only from a page with a `row`.';
				}

			$link = ['to' => $raw->to, 'says' => $raw->says];
			}

		return ['path' => $path, 'sheet' => $sheet, 'kind' => $kind, 'permission' => $permission, 'title' => $entry['title'],
			'row' => $row, 'after_remove' => $afterRemove, 'kinds' => $pageKinds, 'tab' => $tab, 'link' => $link];
		}

	/**
	 * What `pages` says against `kinds` (Part 13 step 23c, P13-Q5 A): each
	 * kind a page names is one of this module's, and two tabs that could show
	 * on one project (their kinds overlap, or either names none) do not share
	 * their words, compared without case.
	 *
	 * @param list<array<string,mixed>>  $pages checked entries
	 * @param array<string,mixed>        $kinds this module's kinds, by name
	 * @param string|null                $id    this module's id (null: faulty, said already)
	 * @return list<string>
	 */
	private static function pageKindFaults(array $pages, array $kinds, ?string $id = null): array
		{
		$faults = [];
		$name   = static fn (array $p): string => '`pages` `' . ($p['path'] === '' ? '(the module\'s own address)' : $p['path']) . '`';

		foreach ($pages as $p)
			{
			foreach ($p['kinds'] as $k)
				{
				// A needed module's kind (page() let it through, P8-Q8 A) is ModuleCheck's to find in that module.
				if ($id !== null && !str_starts_with($k, $id . '_'))
					{
					continue;
					}

				if (!isset($kinds[$k]))
					{
					$faults[] = $name($p) . ': `kinds` names `' . $k . '`, which is not in this module\'s `kinds`. It has: '
						. ($kinds === [] ? 'none' : implode(', ', array_keys($kinds))) . '.';
					}
				}
			}

		$tabs = array_values(array_filter($pages, static fn (array $p): bool => $p['tab'] !== null));

		foreach ($tabs as $i => $a)
			{
			foreach (array_slice($tabs, $i + 1) as $b)
				{
				if (mb_strtolower($a['tab']) !== mb_strtolower($b['tab']))
					{
					continue;
					}

				if ($a['kinds'] === [] || $b['kinds'] === [] || array_intersect($a['kinds'], $b['kinds']) !== [])
					{
					$faults[] = $name($a) . ' and ' . $name($b) . ' both have the tab "' . $a['tab'] . '" and can open on the same'
						. ' project. Two tabs with the same words cannot be told apart.';
					}
				}
			}

		return $faults;
		}

	/**
	 * One entry of `tables`, checked: the entry, or a fault. Whether the table
	 * and its columns exist, which columns need a label, and whether `see_all`
	 * suits the table (owned; its scope by the table's project column) is
	 * ModuleCheck's: it has install.cbs and actions.cbs. $permissions are this
	 * module's own, already checked; $id null when the id itself is faulty.
	 *
	 * @param array<string,array{scope:string}> $permissions
	 * @return array{shows:?string,fields:array<string,array{label:string,help:string}>,see_all:?string,page:?string,search:?list<string>,comments:bool,tags:bool,files:bool,self_reported:bool,label:?string,plural:?string}|string
	 */
	private static function table(string $name, mixed $entry, ?string $id, array $permissions): array|string
		{
		if (preg_match(self::NAME, $name) !== 1)
			{
			return '`tables` names `' . self::shown($name) . '`, which is not a table name (lower-case letters, digits and _,'
				. ' starting with a letter).';
			}

		$at = '`tables` `' . $name . '`';

		if (!$entry instanceof \stdClass)
			{
			return $at . ' must be an object, {"shows": ..., "fields": {...}}.';
			}

		$entry = get_object_vars($entry);
		$extra = array_diff(array_map('strval', array_keys($entry)), self::TABLE_KEYS);

		if ($extra !== [])
			{
			return $at . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . ', which a table entry does not take.'
				. ' It takes: ' . implode(', ', self::TABLE_KEYS) . '.';
			}

		if ($entry === [])
			{
			return $at . ' says nothing. Give at least one of ' . implode(', ', self::TABLE_KEYS) . ', or leave the table out.';
			}

		$shows = null;

		if (array_key_exists('shows', $entry))
			{
			$shows = $entry['shows'];

			if (!is_string($shows) || preg_match(self::NAME, $shows) !== 1)
				{
				return $at . ': `shows` must name one of the table\'s columns.';
				}
			}

		$fields = [];

		if (array_key_exists('fields', $entry))
			{
			$raw = $entry['fields'];

			if (!$raw instanceof \stdClass || get_object_vars($raw) === [])
				{
				return $at . ': `fields` must be an object of column => {"label": ..., "help": ...}, with at least one column.';
				}

			$raw = get_object_vars($raw);

			if (count($raw) > self::MAX_LABELS)
				{
				return $at . ': `fields` names ' . count($raw) . ' columns; at most ' . self::MAX_LABELS . '.';
				}

			foreach ($raw as $column => $label)
				{
				$column = (string) $column;

				if (preg_match(self::NAME, $column) !== 1)
					{
					return $at . ': `fields` names `' . self::shown($column) . '`, which is not a column name.';
					}

				$where = $at . ' `' . $column . '`';

				if (!$label instanceof \stdClass)
					{
					return $where . ' must be an object, {"label": ..., "help": ...}.';
					}

				$label = get_object_vars($label);
				$extra = array_diff(array_map('strval', array_keys($label)), self::LABEL_KEYS);

				if ($extra !== [])
					{
					return $where . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . ', which a field does not take.'
						. ' It takes: label, help.';
					}

				if (!self::isText($label['label'] ?? null, 1, 100))
					{
					return $where . ' needs a `label` of 1 to 100 characters (what the form calls the box).';
					}

				if (array_key_exists('help', $label) && !self::isText($label['help'], 1, 300))
					{
					return $where . ': `help` must be 1 to 300 characters.';
					}

				$fields[$column] = ['label' => $label['label'], 'help' => (string) ($label['help'] ?? '')];
				}
			}

		// P10-Q7 A: one of the module's own permissions.
		$seeAll = null;

		if (array_key_exists('see_all', $entry))
			{
			$seeAll = $entry['see_all'];

			if (!is_string($seeAll) || !\Bfm\Core\Permissions\PermissionRegistry::isValidName($seeAll))
				{
				return $at . ': `see_all` must name one of this module\'s permissions (osh.answer.see_all).';
				}

			if ($id !== null && (!str_starts_with($seeAll, $id . '.') || !isset($permissions[$seeAll])))
				{
				return $at . ': `see_all` names `' . $seeAll . '`, which is not in this module\'s `permissions`. Who sees every'
					. ' row of a module\'s table is the module\'s own permission, given to the roles that should.';
				}
			}

		// Part 10b step 20a (P10b-Q3 A, Q4 A): the row's own page, and what
		// its rows take. Whether these suit the table is ModuleCheck's.
		$page = null;

		if (array_key_exists('page', $entry))
			{
			$page = $entry['page'];

			if (!is_string($page) || strlen($page) > 100 || preg_match(self::PAGE_PATH, $page) !== 1 || !str_ends_with($page, '#'))
				{
				return $at . ': `page` must be the path of the row\'s own page, one of this module\'s `pages`, ending in # ("lesson/#").';
				}
			}

		// M2 Part 3 step 3g (P3-Q2 A): a second page where the row's comments, tags and files may
		// also go. Whether it is one of the module's pages, of this row, is ModuleCheck's.
		$secondPage = null;

		if (array_key_exists('second_page', $entry))
			{
			$secondPage = $entry['second_page'];

			if (!is_string($secondPage) || strlen($secondPage) > 100 || preg_match(self::PAGE_PATH, $secondPage) !== 1
				|| !str_ends_with($secondPage, '#'))
				{
				return $at . ': `second_page` must be the path of another page of this module, ending in # ("teach/lesson/#"), where'
					. ' the row\'s comments, tags and files may also go.';
				}

			if ($page === null)
				{
				return $at . ' says `second_page` and no `page`. The row\'s own page comes first: say `page`, then the second'
					. ' page where its comments, tags and files may also go.';
				}

			if ($secondPage === $page)
				{
				return $at . ' names `' . $page . '` as both `page` and `second_page`. The second page is another page of the'
					. ' row; leave it out if there is none.';
				}
			}

		// M2 Part 3 step 3i (P3-Q4 A): columns naming a row of another of the module's tables. Whether
		// the column and the table exist, and that no chain loops, is ModuleCheck's.
		$names = [];

		if (array_key_exists('names', $entry))
			{
			$raw = $entry['names'];

			if (!$raw instanceof \stdClass || get_object_vars($raw) === [] || count(get_object_vars($raw)) > self::MAX_NAMES)
				{
				return $at . ': `names` must be an object of 1 to ' . self::MAX_NAMES . ' columns, each naming the table whose row it'
					. ' holds ({"lesson": "lesson"}).';
				}

			foreach (get_object_vars($raw) as $column => $target)
				{
				$column = (string) $column;

				if (preg_match(self::NAME, $column) !== 1)
					{
					return $at . ': `names` names `' . self::shown($column) . '`, which is not a column name.';
					}

				if (!is_string($target) || preg_match(self::NAME, $target) !== 1)
					{
					return $at . ': `names` `' . $column . '` must be the name of one of this module\'s tables, the one whose row the'
						. ' column holds.';
					}

				$names[$column] = $target;
				}
			}

		$search = null;

		if (array_key_exists('search', $entry))
			{
			$raw = $entry['search'];

			if (!is_array($raw) || count($raw) > self::MAX_SEARCH)
				{
				return $at . ': `search` must be a list of at most ' . self::MAX_SEARCH . ' of the table\'s `text` and `note` columns,'
					. ' searched besides `shows` ([] for the row\'s title alone).';
				}

			$search = [];

			foreach ($raw as $column)
				{
				if (!is_string($column) || preg_match(self::NAME, $column) !== 1)
					{
					return $at . ': `search` must list column names (the table\'s `text` and `note` columns).';
					}

				if (in_array($column, $search, true))
					{
					return $at . ': `search` names `' . $column . '` twice.';
					}

				$search[] = $column;
				}
			}

		$takes = [];

		foreach (['comments', 'tags', 'files', 'self_reported'] as $use)
			{
			$takes[$use] = array_key_exists($use, $entry) ? $entry[$use] : false;

			if (!is_bool($takes[$use]))
				{
				return $at . ': `' . $use . '` must be true or false.';
				}
			}

		// Part 14 step 24c (P14-Q11 A): what the site calls one row and several.
		$named = [];

		foreach (['label' => 'one row ("Answer")', 'plural' => 'several ("Answers")'] as $key => $what)
			{
			if (!array_key_exists($key, $entry))
				{
				continue;
				}

			$why = self::wordFault($entry[$key]);

			if ($why !== null)
				{
				return $at . ': `' . $key . '` is what the site calls ' . $what . ': ' . $why;
				}

			$named[$key] = (string) $entry[$key];
			}

		if (count($named) === 1)
			{
			return $at . ' has `' . array_key_first($named) . '` and not `' . (isset($named['label']) ? 'plural' : 'label') . '`. Give both:'
				. ' the plural is never made by adding "s".';
			}

		$met = array_keys(array_filter([
			'page'     => $page !== null,
			'search'   => $search !== null,
			'comments' => $takes['comments'],
			'tags'     => $takes['tags'],
			'files'    => $takes['files'],
			'see_all'  => $seeAll !== null,
			]));

		if ($named === [] && $met !== [])
			{
			return $at . ' needs `label` and `plural`, what the site calls one row and several ("Answer", "Answers"): it has `'
				. implode('`, `', $met) . '`, so people meet its rows by name, on the Bin page, in search results and on the why'
				. ' page.';
			}

		return ['shows' => $shows, 'fields' => $fields, 'see_all' => $seeAll, 'page' => $page, 'search' => $search] + $takes
			+ ['label' => $named['label'] ?? null, 'plural' => $named['plural'] ?? null, 'second_page' => $secondPage, 'names' => $names];
		}

	/**
	 * What the site calls a module's table (P14-Q11 A): its `label`, or with
	 * $plural its `plural`; else the title of its row page (`tables.<t>.page`,
	 * else a page whose `row` is the table); else its name with _ as a space
	 * and a capital ("Grade entry"). The fallbacks have no plural of their own
	 * and are never given an "s" (P14-Q2 A), so they read the same either way.
	 * Heading form; Words::mid() for the middle of a sentence. A manifest
	 * cached before step 24c has no `label` and falls back.
	 *
	 * @param array<string,mixed> $manifest a checked manifest
	 */
	public static function tableWord(array $manifest, string $table, bool $plural = false): string
		{
		return self::tableWordOf($manifest, $table, $plural);
		}

	/**
	 * The links down a chain of `names` from $table (M2 Part 4 step 4b, P4-Q5
	 * A): each of the module's own tables with a column naming $table, then
	 * each table naming one of those, and on, nearest first. A table reached
	 * by two columns is listed once for each. A loop of `names` is refused at
	 * upload (ModuleCheck); here it simply ends, as each link is listed once.
	 * A clean-up removes the rows down this chain with the rows it removes.
	 *
	 * @param array<string,mixed> $tables a checked manifest's `tables`
	 * @return list<array{table:string,column:string,names:string}> names: the table the column names
	 */
	public static function namedBy(array $tables, string $table): array
		{
		$links = [];
		$seen  = [];
		$todo  = [$table];

		while ($todo !== [])
			{
			$target = array_shift($todo);

			foreach ($tables as $t => $entry)
				{
				foreach ((array) (is_array($entry) ? ($entry['names'] ?? []) : []) as $column => $named)
					{
					$key = $t . '.' . $column;

					if ($named !== $target || (string) $t === $table || isset($seen[$key]))
						{
						continue;
						}

					$seen[$key] = true;
					$links[]    = ['table' => (string) $t, 'column' => (string) $column, 'names' => (string) $target];
					$todo[]     = (string) $t;
					}
				}
			}

		return $links;
		}

	private static function tableWordOf(array $manifest, string $table, bool $plural): string
		{
		$t    = (array) ($manifest['tables'][$table] ?? []);
		$word = $t[$plural ? 'plural' : 'label'] ?? null;

		if (is_string($word) && $word !== '')
			{
			return $word;
			}

		$path  = is_string($t['page'] ?? null) ? (string) $t['page'] : null;
		$pages = array_values(array_filter((array) ($manifest['pages'] ?? []), 'is_array'));

		foreach ([static fn (array $p): bool => $path !== null && ($p['path'] ?? null) === $path,
			static fn (array $p): bool => ($p['row'] ?? null) === $table] as $match)
			{
			foreach ($pages as $p)
				{
				if ($match($p) && is_string($p['title'] ?? null) && $p['title'] !== '')
					{
					return (string) $p['title'];
					}
				}
			}

		return ucfirst(str_replace('_', ' ', $table));
		}

	/**
	 * Why a word from module.json cannot be one (a kind's `words`, a table's
	 * `label` and `plural`), or null: text of 1 to 50 characters, no spaces at
	 * either end, and the Words tab's own rule (Words::refusal: no < > { } and
	 * no control or format character), so a module's word and an account's
	 * obey one rule.
	 */
	private static function wordFault(mixed $value): ?string
		{
		if (!is_string($value) || $value === '' || trim($value) !== $value)
			{
			return 'Use text of 1 to ' . \Bfm\Core\Words\Words::MAX . ' characters, with no spaces at either end.';
			}

		return \Bfm\Core\Words\Words::refusal($value);
		}

	/**
	 * One entry of `notify`, checked: the entry, or a fault (P10b-Q8 A).
	 * $log is this module's `log`, already checked; $id null when the id
	 * itself is faulty. Who each kind may tell, against the tables its lines
	 * come from, is ModuleCheck's.
	 *
	 * @param array<string,mixed> $log
	 * @return array{name:string,label:string,start:string,lines:list<string>,who:list<string>}|string
	 */
	private static function notifyKind(mixed $entry, int $n, ?string $id, array $log): array|string
		{
		$at = '`notify` entry ' . $n;

		if (!$entry instanceof \stdClass)
			{
			return $at . ' must be an object, {"name": ..., "label": ..., "start": ..., "lines": [...], "who": [...]}.';
			}

		$entry = get_object_vars($entry);
		$name  = $entry['name'] ?? null;

		if (!is_string($name) || strlen($name) > 50 || preg_match('/\A[a-z][a-z0-9]{1,11}_[a-z0-9_]+\z/', $name) !== 1)
			{
			return $at . ' must have a `name` of the module\'s id, _, and lower-case letters, digits and _ (osh_finished), at most'
				. ' 50 in all.';
			}

		$at = '`notify` `' . $name . '`';

		if ($id !== null && !str_starts_with($name, $id . '_'))
			{
			return $at . ' must start with this module\'s id and _ (' . $id . '_).';
			}

		if ((self::$coreKinds ??= new \Bfm\Core\Notify\NotifyKinds())->has($name))
			{
			return $at . ' is one of BlueFusionMetrics\' own kinds of notification. Give it another name.';
			}

		$extra = array_diff(array_map('strval', array_keys($entry)), self::NOTIFY_KEYS);

		if ($extra !== [])
			{
			return $at . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . ', which a notification kind does not'
				. ' take. It takes: ' . implode(', ', self::NOTIFY_KEYS) . '.';
			}

		if (!self::isText($entry['label'] ?? null, 1, 100))
			{
			return $at . ' needs a `label` of 1 to 100 characters: the words a person ticks on "Email me about".';
			}

		// M2 Part 2 step 2e (M2-Q21 A): the site's words, filled with the account's own (NotifyKinds::name).
		$fault = self::bracesFault((string) $entry['label'], false);

		if ($fault !== null)
			{
			return $at . ': `label` ' . $fault;
			}

		$start = $entry['start'] ?? null;

		if (!is_string($start) || !in_array($start, self::NOTIFY_START, true))
			{
			return $at . ' needs `start`, the starting choice: now (right away), summary (in the daily summary) or off (no'
				. ' email). Each person can change it.';
			}

		$lines = $entry['lines'] ?? null;

		if (!is_array($lines) || $lines === [] || count($lines) > self::MAX_LINES)
			{
			return $at . ' needs `lines`: a list of 1 to ' . self::MAX_LINES . ' of this module\'s `log` lines that feed it.';
			}

		$seen = [];

		foreach ($lines as $line)
			{
			if (!is_string($line) || !isset($log[$line]))
				{
				return $at . ': `lines` names `' . (is_string($line) ? self::shown($line) : get_debug_type($line)) . '`, which is not'
					. ' one of this module\'s `log` lines.' . ($log === [] ? ' It has none.' : ' It has: ' . implode(', ', array_keys($log))
					. '.');
				}

			if (isset($seen[$line]))
				{
				return $at . ': `lines` names `' . $line . '` twice.';
				}

			$seen[$line] = true;
			}

		$who = $entry['who'] ?? null;

		if (!is_array($who) || $who === [])
			{
			return $at . ' needs `who`: a list of whom it tells, from ' . implode(', ', self::NOTIFY_WHO) . '.';
			}

		$picked = [];

		foreach ($who as $word)
			{
			if (!is_string($word) || !in_array($word, self::NOTIFY_WHO, true))
				{
				return $at . ': `who` names `' . (is_string($word) ? self::shown($word) : get_debug_type($word)) . '`. It may name: '
					. implode(', ', self::NOTIFY_WHO) . '.';
				}

			if (isset($picked[$word]))
				{
				return $at . ': `who` names `' . $word . '` twice.';
				}

			$picked[$word] = true;
			}

		return ['name' => $name, 'label' => $entry['label'], 'start' => $start, 'lines' => array_keys($seen),
			'who' => array_values(array_intersect(self::NOTIFY_WHO, array_keys($picked)))];
		}

	/**
	 * One entry of `kinds`, checked: the entry, or a fault (P13-Q1 A). $id
	 * null when the id itself is faulty.
	 *
	 * @return array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,words:array<string,array{0:string,1:string}>}|string
	 */
	private static function kind(mixed $entry, int $n, ?string $id): array|string
		{
		$at = '`kinds` entry ' . $n;

		if (!$entry instanceof \stdClass)
			{
			return $at . ' must be an object, {"name": ..., "label": ..., "plural": ..., "levels": [...]}.';
			}

		$entry = get_object_vars($entry);
		$name  = $entry['name'] ?? null;

		if (!is_string($name) || strlen($name) > self::KIND_MAX || preg_match(self::KIND_NAME, $name) !== 1)
			{
			return $at . ' must have a `name` of the module\'s id, _, and lower-case words joined by _ (osh_course), at most '
				. self::KIND_MAX . ' in all.';
			}

		$at = '`kinds` `' . $name . '`';

		if ($id !== null && !str_starts_with($name, $id . '_'))
			{
			return $at . ' must start with this module\'s id and _ (' . $id . '_).';
			}

		foreach (array_map('strval', array_keys($entry)) as $key)
			{
			if (isset(self::KIND_LATER[$key]))
				{
				return $at . ' has `' . $key . '`, which this version of BlueFusionMetrics does not read: ' . self::KIND_LATER[$key] . '.';
				}

			if (!in_array($key, self::KIND_KEYS, true))
				{
				return $at . ' has `' . self::shown($key) . '`, which a kind does not take. It takes: ' . implode(', ', self::KIND_KEYS) . '.';
				}
			}

		foreach (['label' => 'one of them, as the button "New ..." says it ("Course")', 'plural' => 'several of them ("Courses")']
			as $key => $what)
			{
			if (!self::isText($entry[$key] ?? null, 1, self::LEVEL_MAX))
				{
				return $at . ' needs `' . $key . '`: ' . $what . ', 1 to ' . self::LEVEL_MAX . ' characters.';
				}
			}

		$raw = $entry['levels'] ?? null;
		$max = \Bfm\Core\Projects\ProjectLevelStore::MAX_DEPTH;

		if (!is_array($raw) || $raw === [] || count($raw) > $max)
			{
			return $at . ' needs `levels`: 1 to ' . $max . ' level names, top first, each {"name": "Unit", "plural": "Units"}.';
			}

		$levels = [];

		foreach (array_values($raw) as $i => $level)
			{
			$where = $at . ' `levels` entry ' . ($i + 1);

			if (!$level instanceof \stdClass)
				{
				return $where . ' must be an object, {"name": "Unit", "plural": "Units"}.';
				}

			$level = get_object_vars($level);
			$extra = array_diff(array_map('strval', array_keys($level)), ['name', 'plural']);

			if ($extra !== [])
				{
				return $where . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . '; a level takes only `name` and `plural`.';
				}

			if (!self::isText($level['name'] ?? null, 1, self::LEVEL_MAX))
				{
				return $where . ' needs a `name` of 1 to ' . self::LEVEL_MAX . ' characters.';
				}

			if (array_key_exists('plural', $level) && !self::isText($level['plural'], 1, self::LEVEL_MAX))
				{
				return $where . ': `plural` must be 1 to ' . self::LEVEL_MAX . ' characters, or left out (then it is the name and s).';
				}

			$plural = (string) ($level['plural'] ?? $level['name'] . 's');

			if (mb_strlen($plural) > self::LEVEL_MAX)
				{
				return $where . ': its name and s is longer than ' . self::LEVEL_MAX . ' characters; give `plural`.';
				}

			$levels[] = ['name' => (string) $level['name'], 'plural' => $plural];
			}

		$words = [];

		if (array_key_exists('words', $entry))
			{
			$words = self::kindWords($entry['words'], $at);

			if (is_string($words))
				{
				return $words;
				}
			}

		return ['name' => $name, 'label' => (string) $entry['label'], 'plural' => (string) $entry['plural'], 'levels' => $levels,
			'words' => $words];
		}

	/**
	 * A kind's `words` (Part 14 step 24c, P14-Q5 A): key => [singular, plural]
	 * in Words::KEYS' order, or a fault naming the key. Refused by name: a
	 * key that is not one of the site's words, "project" (the kind's `label`
	 * and `plural`), a missing singular or plural, a word over 50 characters
	 * or holding < > { } or a control character.
	 *
	 * @return array<string,array{0:string,1:string}>|string
	 */
	private static function kindWords(mixed $raw, string $at): array|string
		{
		$others = array_values(array_diff(\Bfm\Core\Words\Words::KEYS, ['project']));
		$shape  = '{"member": {"singular": "Student", "plural": "Students"}}';

		if (!$raw instanceof \stdClass)
			{
			return $at . ': `words` must be an object of word => its singular and plural, ' . $shape . '.';
			}

		$raw = get_object_vars($raw);

		if ($raw === [])
			{
			return $at . ': `words` names no word. Leave it out to use the account\'s words.';
			}

		$got = [];

		foreach ($raw as $key => $word)
			{
			$key = (string) $key;

			if ($key === 'project')
				{
				return $at . ': `words` names `project`. A kind\'s word for "project" is its own `label` and `plural`.';
				}

			if (!in_array($key, $others, true))
				{
				return $at . ': `words` names `' . self::shown($key) . '`, which is not one of the site\'s words. It may name: '
					. implode(', ', $others) . '.';
				}

			$where = $at . ' `words` `' . $key . '`';

			if (!$word instanceof \stdClass)
				{
				return $where . ' must be an object, {"singular": ..., "plural": ...}.';
				}

			$word  = get_object_vars($word);
			$extra = array_diff(array_map('strval', array_keys($word)), self::WORD_KEYS);

			if ($extra !== [])
				{
				return $where . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . '; a word takes only `singular` and'
					. ' `plural`.';
				}

			foreach (self::WORD_KEYS as $box)
				{
				if (!array_key_exists($box, $word))
					{
					return $where . ' needs `' . $box . '`' . ($box === 'plural' ? ': the plural is never made by adding "s".' : '.');
					}

				$why = self::wordFault($word[$box]);

				if ($why !== null)
					{
					return $where . ': `' . $box . '`: ' . $why;
					}
				}

			$got[$key] = [(string) $word['singular'], (string) $word['plural']];
			}

		$out = [];

		foreach ($others as $key)
			{
			if (isset($got[$key]))
				{
				$out[$key] = $got[$key];
				}
			}

		return $out;
		}

	/**
	 * One entry of `log`, checked: the entry, or a fault (P10-Q3 A, P10-Q5 A).
	 * $permissions are this module's own, already checked; $id null when the
	 * id itself is faulty.
	 *
	 * @param array<string,array{scope:string}> $permissions
	 * @return array{name:string,says:string,feed:bool,see:?string}|string
	 */
	private static function logLine(mixed $entry, int $n, ?string $id, array $permissions): array|string
		{
		$at = '`log` entry ' . $n;

		if (!$entry instanceof \stdClass)
			{
			return $at . ' must be an object, {"name": ..., "says": ...}.';
			}

		$entry = get_object_vars($entry);
		$name  = $entry['name'] ?? null;

		if (!is_string($name) || strlen($name) > 100 || preg_match(self::LOG_NAME, $name) !== 1)
			{
			return $at . ' must have a `name` of the module\'s id, a dot, and lower-case words joined by dots (osh.note.added),'
				. ' at most 100 in all.';
			}

		$at = '`log` `' . $name . '`';

		if ($id !== null && !str_starts_with($name, $id . '.'))
			{
			return $at . ' must start with this module\'s id and a dot (' . $id . '.).';
			}

		$extra = array_diff(array_map('strval', array_keys($entry)), self::LOG_KEYS);

		if ($extra !== [])
			{
			return $at . ' has ' . implode(', ', array_map(self::shown(...), $extra)) . ', which a log line does not take.'
				. ' It takes: ' . implode(', ', self::LOG_KEYS) . '.';
			}

		$says = $entry['says'] ?? null;

		if (!self::isText($says, 1, 150))
			{
			return $at . ' needs `says`: 1 to 150 characters, what the log says after the person\'s name ("added the note'
				. ' {thing}").';
			}

		$fault = self::bracesFault($says, true);

		if ($fault !== null)
			{
			return $at . ': `says` ' . $fault;
			}

		$feed = $entry['feed'] ?? false;

		if (!is_bool($feed))
			{
			return $at . ': `feed` must be true or false.';
			}

		$see = $entry['see'] ?? null;

		if (!$feed)
			{
			if (array_key_exists('see', $entry))
				{
				return $at . ' says `see` without `"feed": true`. `see` decides who is shown the line in a feed; a line that is'
					. ' not in feeds needs none.';
				}

			return ['name' => $name, 'says' => $says, 'feed' => false, 'see' => null];
			}

		if (!is_string($see) || !\Bfm\Core\Permissions\PermissionRegistry::isValidName($see))
			{
			return $at . ' is shown in feeds, so it needs `see`: the project permission a reader must hold in the row\'s'
				. ' project to be shown it.';
			}

		if ($id !== null && str_starts_with($see, $id . '.'))
			{
			if (!isset($permissions[$see]))
				{
				return $at . ': `see` names `' . $see . '`, which is not in this module\'s `permissions`.';
				}

			$scope = $permissions[$see]['scope'];
			}
		else
			{
			$scope = \Bfm\Core\Permissions\PermissionRegistry::core()->scopeOf($see);

			if ($scope === null)
				{
				return $at . ': `see` names `' . $see . '`, which is neither one of this module\'s own permissions nor one of'
					. ' BlueFusionMetrics\' own.';
				}
			}

		if ($scope !== 'project')
			{
			return $at . ': `see` must be a project permission (feeds show a project\'s work), and `' . $see . '` is a site'
				. ' permission.';
			}

		return ['name' => $name, 'says' => $says, 'feed' => true, 'see' => $see];
		}

	/**
	 * What is wrong with the braces in a log line's `says` ($thing true) or a
	 * notification kind's `label` (false), or null (M2 Part 2 step 2e,
	 * M2-Q21 A): {thing} at most once and only in `says`; besides it only the
	 * site's word placeholders (Words::PLACEHOLDER), which Words::fill()
	 * replaces when the line is drawn; and no "a" or "an" right before one,
	 * since the word may start with another sound in some account (P14-Q3 A,
	 * core's own rule for its lines). The answer follows the field's name.
	 */
	private static function bracesFault(string $text, bool $thing): ?string
		{
		$words = [];

		foreach (\Bfm\Core\Words\Words::KEYS as $key)
			{
			$words[] = '{' . $key . '}';
			$words[] = '{' . $key . 's}';
			}

		$list = implode(', ', $words);
		$bare = (string) preg_replace(\Bfm\Core\Words\Words::PLACEHOLDER, '', $text);

		if ($thing)
			{
			if (substr_count($text, '{thing}') > 1 || str_contains(str_replace('{thing}', '', $bare), '{')
				|| str_contains(str_replace('{thing}', '', $bare), '}'))
				{
				return 'may hold {thing} (the row\'s name) once, the site\'s words (' . $list . '), and no other { or }.';
				}
			}
		elseif (str_contains($text, '{thing}'))
			{
			return 'holds {thing}. A kind of notification is about many rows, so its words name none of them; it may hold the site\'s'
				. ' words (' . $list . ') and no other { or }.';
			}
		elseif (str_contains($bare, '{') || str_contains($bare, '}'))
			{
			return 'may hold the site\'s words (' . $list . '), and no other { or }.';
			}

		if (preg_match('~(?<![\p{L}\p{N}])(an?)\s+(\{(?:' . implode('|', \Bfm\Core\Words\Words::KEYS) . ')s?\})~iu', $text, $m) === 1)
			{
			return 'puts "' . $m[1] . '" right before ' . $m[2] . '. An account may call it something starting with another sound'
				. ' ("an assignment", "a course"), so write around it: "the ' . $m[2] . '", "one of the ' . rtrim($m[2], 's}') . 's}".';
			}

		return null;
		}

	/** Text of $min to $max characters, no control characters, no spaces at either end. */
	private static function isText(mixed $value, int $min, int $max): bool
		{
		if (!is_string($value))
			{
			return false;
			}

		$length = mb_strlen($value);

		return $length >= $min && $length <= $max && trim($value) === $value
			&& preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $value) !== 1;
		}

	/**
	 * module.json's `quiz_check` (see QUIZ_CHECK_KEYS), checked for its shape
	 * and against `tables`' `names`: the entry, or the fault in plain words.
	 *
	 * @param array<string,array<string,mixed>> $tables `tables` as read
	 * @return array{quiz:string,questions:array{table:string,of:string,text:string,order:?string},choices:array{table:string,of:string,text:string,right:string}}|string
	 */
	private static function quizCheck(mixed $raw, array $tables): array|string
		{
		$shape = '{"quiz": "<table>", "questions": {"table": ..., "of": ..., "text": ..., "order": ...}, "choices": {"table": ...,'
			. ' "of": ..., "text": ..., "right": ...}}';

		if (!$raw instanceof \stdClass)
			{
			return '`quiz_check` must be an object, ' . $shape . '.';
			}

		$raw   = get_object_vars($raw);
		$extra = array_diff(array_map('strval', array_keys($raw)), self::QUIZ_CHECK_KEYS);

		if ($extra !== [] || count($raw) !== count(self::QUIZ_CHECK_KEYS))
			{
			return '`quiz_check` takes exactly ' . implode(', ', self::QUIZ_CHECK_KEYS) . ': ' . $shape . '.';
			}

		if (!is_string($raw['quiz']) || preg_match(self::NAME, $raw['quiz']) !== 1)
			{
			return '`quiz_check` `quiz` must name a table of this module, as install.cbs names it.';
			}

		$out = ['quiz' => $raw['quiz']];

		foreach (self::QUIZ_CHECK_PARTS as $key => $spec)
			{
			$at = '`quiz_check` `' . $key . '`';

			if (!$raw[$key] instanceof \stdClass)
				{
				return $at . ' must be an object, {"' . implode('": ..., "', array_merge($spec['required'], $spec['optional'])) . '": ...}.';
				}

			$entry   = get_object_vars($raw[$key]);
			$extra   = array_diff(array_map('strval', array_keys($entry)), array_merge($spec['required'], $spec['optional']));
			$missing = array_diff($spec['required'], array_map('strval', array_keys($entry)));

			if ($extra !== [] || $missing !== [])
				{
				return $at . ' takes ' . implode(', ', $spec['required']) . ($spec['optional'] === [] ? '' : ', and may take '
					. implode(', ', $spec['optional'])) . ($extra === [] ? '' : '; it has ' . implode(', ', array_map(self::shown(...), $extra)))
					. ($missing === [] ? '' : '; it lacks ' . implode(', ', $missing)) . '.';
				}

			foreach ($entry as $k => $value)
				{
				if (!is_string($value) || preg_match(self::NAME, $value) !== 1)
					{
					return $at . ' `' . $k . '` must name a ' . ($k === 'table' ? 'table' : 'column') . ', as install.cbs names it.';
					}
				}

			$out[$key] = $entry + array_fill_keys($spec['optional'], null);
			}

		$quiz      = $out['quiz'];
		$questions = $out['questions']['table'];
		$choices   = $out['choices']['table'];

		if (count(array_unique([$quiz, $questions, $choices])) !== 3)
			{
			return '`quiz_check` names `' . $quiz . '`, `' . $questions . '` and `' . $choices . '`: three different tables, one for quizzes,'
				. ' one for their questions and one for the questions\' choices.';
			}

		foreach ([[$questions, $out['questions']['of'], $quiz], [$choices, $out['choices']['of'], $questions]] as [$table, $of, $above])
			{
			if ((($tables[$table]['names'] ?? [])[$of] ?? null) !== $above)
				{
				return '`quiz_check` reads `' . $table . '` by its column `' . $of . '`, so module.json\'s `tables` `' . $table . '` must say'
					. ' "names": {"' . $of . '": "' . $above . '"}: a ' . $table . ' whose ' . $above . ' is in the bin is then hidden from the'
					. ' check as everywhere else.';
				}
			}

		return $out;
		}

	/**
	 * module.json's `import` (see IMPORT_KEYS), checked for its shape: the
	 * entry, or the fault in plain words. $hasQuizCheck: module.json says
	 * `quiz_check` (whose own faults are its own).
	 *
	 * @return array{questions:string,choices:string}|string
	 */
	private static function import(mixed $raw, bool $hasQuizCheck): array|string
		{
		$shape = '{"questions": "<the add action for a question>", "choices": "<the add action for a choice>"}';

		if (!$raw instanceof \stdClass)
			{
			return '`import` must be an object, ' . $shape . '.';
			}

		$raw   = get_object_vars($raw);
		$extra = array_diff(array_map('strval', array_keys($raw)), self::IMPORT_KEYS);

		if ($extra !== [] || count($raw) !== count(self::IMPORT_KEYS))
			{
			return '`import` takes exactly ' . implode(' and ', self::IMPORT_KEYS) . ': ' . $shape . '.';
			}

		foreach (self::IMPORT_KEYS as $key)
			{
			if (!is_string($raw[$key]) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $raw[$key]) !== 1)
				{
				return '`import` `' . $key . '` must name an action, as actions.cbs names it.';
				}
			}

		if ($raw['questions'] === $raw['choices'])
			{
			return '`import` names `' . $raw['questions'] . '` twice: one action adds a question, another adds a choice.';
			}

		if (!$hasQuizCheck)
			{
			return '`import` brings questions into the tables `quiz_check` names, so module.json needs `quiz_check` too.';
			}

		return ['questions' => $raw['questions'], 'choices' => $raw['choices']];
		}

	/**
	 * module.json's `add_members` (see ADD_MEMBERS_KEYS), checked for its
	 * shape: the entry, or the fault in plain words. $permissions: this
	 * module's own, as read above (a fault among them is its own).
	 *
	 * @param list<array<string,mixed>>|array<string,array<string,mixed>> $permissions
	 * @param int|null     $n     the entry's place in a list (P8-Q9 A), or null for the one object
	 * @param list<string|int> $needs the ids `needs` names (a kind of theirs may be named)
	 * @return array{action:string,holding:string,says:string,kinds:list<string>}|string
	 */
	private static function addMembers(mixed $raw, array $permissions, ?int $n = null, ?string $id = null, array $needs = []): array|string
		{
		$shape = '{"action": "<the add action each row is saved through>", "holding": "<a project permission of this module>",'
			. ' "says": "<the button\'s words>"' . ($n === null ? '' : ', "kinds": ["<a kind of project>"]') . '}';
		$what  = $n === null ? '`add_members`' : '`add_members` entry ' . $n;

		if (!$raw instanceof \stdClass)
			{
			return $what . ' must be an object, ' . $shape . '.';
			}

		$raw   = get_object_vars($raw);
		$kinds = [];

		if (array_key_exists('kinds', $raw))
			{
			$k = $raw['kinds'];
			unset($raw['kinds']);

			if ($n === null || !is_array($k) || $k === [] || count($k) > self::MAX_KINDS)
				{
				return $what . ': `kinds` is for a list of entries, 1 to ' . self::MAX_KINDS . ' kind names each: ' . $shape . '.';
				}

			foreach ($k as $one)
				{
				if (!is_string($one) || strlen($one) > self::KIND_MAX || preg_match(self::KIND_NAME, $one) !== 1 || in_array($one, $kinds, true))
					{
					return $what . ': `kinds` lists different kind names, a module\'s id, _ and lower-case words (osh_course).';
					}

				if ($id !== null && !str_starts_with($one, $id . '_')
					&& !in_array(substr($one, 0, (int) strpos($one, '_')), array_map('strval', $needs), true))
					{
					return $what . ': `kinds` names `' . $one . '`, a kind of a module this one does not need.';
					}

				$kinds[] = $one;
				}
			}

		$keys = array_map('strval', array_keys($raw));
		sort($keys);

		if ($keys !== self::ADD_MEMBERS_KEYS)
			{
			return $what . ' takes exactly ' . implode(', ', self::ADD_MEMBERS_KEYS) . ($n === null ? '' : ' and `kinds`') . ': ' . $shape . '.';
			}

		if (!is_string($raw['action']) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $raw['action']) !== 1)
			{
			return '`add_members` `action` must name an action, as actions.cbs names it.';
			}

		if (!self::isText($raw['says'], 1, self::LINK_MAX))
			{
			return '`add_members` `says` is the button\'s words: 1 to ' . self::LINK_MAX . ' characters.';
			}

		$scope = null;

		foreach ($permissions as $key => $p)
			{
			$name = is_array($p) && is_string($p['name'] ?? null) ? $p['name'] : (is_string($key) ? $key : null);

			if ($name !== null && $name === $raw['holding'])
				{
				$scope = is_array($p) ? ($p['scope'] ?? null) : null;
				break;
				}
			}

		if (!is_string($raw['holding']) || $scope === null)
			{
			return '`add_members` `holding` must be one of this module\'s own `permissions`: the members listed are those holding it.';
			}

		if ($scope !== 'project')
			{
			return '`add_members` `holding` is `' . $raw['holding'] . '`, a ' . $scope . ' permission. The part lists a project\'s members'
				. ' holding it there, so it must be a project permission.';
			}

		return ['action' => $raw['action'], 'holding' => $raw['holding'], 'says' => $raw['says'], 'kinds' => $kinds];
		}

	/** A name from the file, safe to put in a message: at most 40 characters, control characters shown as ?. */
	private static function shown(string $text): string
		{
		$text = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $text);

		return mb_strlen($text) > 40 ? mb_substr($text, 0, 40) . '...' : $text;
		}

	/** @return array{manifest:null,faults:list<string>} */
	private static function refused(string $fault): array
		{
		return ['manifest' => null, 'faults' => [$fault]];
		}
	}
