# hsrecords — Homeschool Records (M2 Part 8)

Kept beside the folder, not in it, as learn.md is beside learn/: a module folder
holds only the file kinds P-4 A allows. The folder reaches a site only by upload
through the Modules page, in tests too.

**Tests upload it under a throwaway id,** as Learning's do: m2-selftest copies
these files with the id rewritten (`hsrecords` to `zqrs`: `"hsrecords"`,
`hsrecords.`, `hsrecords_` and `/hsrecords/` in module.json and every .cbs) and
Learning, which it needs, as `zqrl`, rewriting `"learn"` (Records' `needs`) and
`learn_` (Learning's kind `learn_course`, since 0.3.0) and `learn.` (a read of
Learning's table, `from learn.result`, since 0.5.0) to match. Nothing in these
files may therefore write `hsrecords.`, `hsrecords_`, `"learn"`, `learn_` or
`learn.` where it does not mean an id (prose included).

The build spec is M2-P8-QUESTIONS-PROPOSED.md's Answers (Danny 2026-11-23, all A)
and its "Done either way"; the steps are M2-BUILDPLAN.md Part 8's re-cut list.

## 0.1.0 (M2 Part 8 step 8a, 2026-11-24): the frame

- **module.json:** id `hsrecords`, "Homeschool Records", version 0.1.0, core
  0.14.0, `needs` Learning 0.16.0 (Records reads Learning's tables, never writes
  them: M2-Q2 A).
  - Project permissions, each with suggested roles: `hsrecords.keep` "Keep
    records" (lead, full), `hsrecords.see` "See records" (lead, full),
    `hsrecords.own` "Write my own day" (contributor, full, restricted: the
    Restricted Limit would otherwise block a child's own day, as P13-Q11 found
    for Learning).
  - Kind `hsrecords_year`, "School year"/"School years": items start with one
    level, "Task"/"Tasks"; its words: member "Family member"/"Family", item
    "Task"/"Tasks" (M2-Q18 A).
  - Pages: `records` (tab "Records", School years only, `project.view`) and
    `records/year/#` (the `year` row's page, `project.view`: a child may open
    it and finds no form; the change form is drawn only for "Keep records").
  - Table word for `year`: "School year's dates".
- **install.cbs:** `year` (first_day, last_day: `day`; school_year: `project`).
- **actions.cbs:** `set_year` (add; fields first_day, last_day; `with
  school_year = $project.id`; allow `hsrecords.keep`; `once school_year`, so a
  year has one row of dates); `change_year` (change, rows any, the same allow);
  both days required. A last day before the first is not refused: no field rule
  compares two columns.
- **pages:** `records.cbs` shows "This school year runs from <first> to <last>."
  (|date format long) with a link to the year's page, or "This school year has
  no first and last day yet." and the set form; `records-year.cbs` shows the
  dates, the change form (for "Keep records") and a link back.
- **Tests:** m2-selftest part 4, section RA (tests/m2-records-frame.php).

## Step 8a2 (2026-11-24): the site's `projects` and `$today` (core, not this module)

On a module's site and project pages: the set `projects` (P8-Q3 A; every
project the reader may see, by name, with id, name, kind and parent) and the
variable `$today` (P8-Q5 A; day, week_start, week_end in the reader's zone).
SheetHostBfm (VARIABLES, PAGES, PROJECTS_SET), ModulePoints (today(), the set
from a closure core/services.php hands in), vocabulary.md sections 3 and 6.
Tried with a throwaway module first: m2-selftest part 4 section ST.

## 0.2.0 (M2 Part 8 step 8b, 2026-11-24): a day's line per child

- **install.cbs:** `student` (owned; pupil `person`, school_year `project`):
  a child's Records line in the School year (P8-Q6 A). `day` (owned; student
  `id`, pupil `person`, on `day`, hours `number`, note `text 500`, school_year
  `project`): the attendance (P8-Q1 A: days are its lines, hours its sum).
- **actions.cbs:** `enroll` (the `add_members` action: `for pupil`, `once
  school_year, pupil`, allow "Keep records"); `add_day` (a keeper's, beside a
  child's line, `for pupil from student`, `once pupil, on`); `my_day` (a
  child's own, beside their own line, `with pupil = $reader.id`, the same
  `once`, allow "Write my own day"); `change_day` (keeper, rows any),
  `change_my_day` (the child, rows own), `remove_day` (keeper). Rules: day and
  hours required, hours between 0 and 24, a note up to 500 characters.
- **module.json:** 0.2.0; `add_members` ("Add every child who keeps records
  here", holding "Write my own day": the children, not the parent); tables
  `student` and `day` with "See records" as their "see all", `day` naming its
  `student` line and shown by its pupil; pages `records/week` (tab "This
  week"), `records/days` (tab "Days"), `records/day/#` (a day's page).
- **pages:** Records lists each child's line with today's hours (or "nothing
  yet") and the day form beside it (the keeper's for a parent, the child's own
  for a child: no name to pick), then the one press. This week: this week's
  days, under each child (`where on between $today.week_start and
  $today.week_end`). Days: every day of the year, under each child. A day's
  page: change (keeper's or the child's own) and the bin.
- **Two readings for Danny:** the Days list reads oldest first: `order` takes
  a column and sorts up only, so "newest first" (P8-Q5 A's wording) cannot be
  written today. And a child added to the year later needs a press (no
  `core.member.added` reaction yet; Learning has one).
- **Tests:** section RA grows stages press, mark, kidday, week.

## 0.3.0 (M2 Part 8 step 8b2, 2026-11-24): hours on each Course

P8-Q7 A (Records' own line per child on each Course; the engine lets a form
sit only beside the module's own rows), P8-Q8 A (core: a page's `kinds` may name
a needed module's kind) and P8-Q9 A (core: `add_members` may be a list, one
entry for some kinds).

- **install.cbs:** `course_line` (owned; pupil, course `project`) and
  `course_hours` (owned; course_line `id`, pupil, on `day`, hours `number`,
  course `project`).
- **actions.cbs:** `enroll_course` (the Course's one press, `for pupil`, `once
  course, pupil`); `add_hours` (a keeper's, beside a child's hours line, `for
  pupil from course_line`); `my_hours` (a child's own, `with pupil =
  $reader.id`); both `once pupil, on, course` (one line a child a day on each
  Course: `once pupil, on` alone would stop a second Course that day);
  `change_hours`, `remove_hours` (keeper). Day required, hours 0 to 24.
- **module.json:** 0.3.0; `add_members` is now a list: the School year's
  "Add every child who keeps records here" (`kinds` hsrecords_year) and the
  Course's "Add every child who keeps hours here" (`kinds` learn_course);
  pages `hours` (tab "Hours", `kinds` learn_course) and `hours/#`.
- **pages:** Hours lists each child's line with "<n> hours in all" (a sum
  grouped by line), the days under it, and the hours form beside it; a day's
  hours page with change and bin.
- **Tests:** section RA stages hpress, hmark, hkid, htotal; section AM's six
  new refusal cases for the list form. Not tested yet: a page `kinds` naming a
  kind the needed module does not bring (ModuleCheck's fault): goes in 8e.

## 0.4.0 (M2 Part 8 step 8c, 2026-11-24): totals

- **records.cbs:** under the day forms, "This school year so far": a row per
  child with Days (the year's lines, `count rows`), Hours (`sum hours`), both
  `group student`, and Hours by course: each Course inside the year (the site
  set `projects`, `c.parent = $project.id`) where the child has an hours line,
  with that line's total (`course_hours` `sum hours group course_line`).
- **records-days.cbs:** each child's days inside the year's first and last
  day, then those outside it in a list of their own, each saying "outside this
  school year, counted in its totals" (an `{if}` compares the day with the
  year row's dates, which a `where` cannot).
- **Reading for Danny:** the totals count every day recorded in the year,
  those outside its dates too (a total's `where` cannot name the year row's
  dates); the Days tab lists those apart, and the note under the totals says
  so. A Course nested deeper than directly inside the year is not counted
  under it.
- **Tests:** section RA stages outside, totals, kidtot.

## Step 8c2 (2026-11-24): printing (core, not this module)

The default theme's app.css gains `@media print`: the site bar, the "Acting
for" banner, the project's tabs, forms, buttons, `{part add_members}`, `{part
import}`, notices and `.no-print` left out; black on white; every table cell
bordered; rows kept whole. vocabulary.md section 6 ("Printing"). RA's totals
stage checks the rules are there.

## 0.5.0 (M2 Part 8 steps 8d and 8e, 2026-11-24): the year summary and the Transcript

P8-Q2 A, Q3 A, Q4 A and Q10 A (credits per course, one "credits in all" on
the Transcript, no per-year credit total: a total's `where` cannot say "a
course inside this year").

- **module.json:** 0.5.0; a site permission `hsrecords.transcript` "See my
  transcript" (suggested for Basic and Member: a site page needs a site
  permission, and a child with the Basic role holds none); pages
  `records/summary` (tab "Year summary", School years only) and `transcript`
  (a site page, /hsrecords/transcript).
- **records-summary.cbs:** for a reader with a Records line in the year (a
  child, or a parent acting for one): Days and Hours, then a table of the
  Courses inside the year the child is on (Learning's `enrollment`, read with
  `from learn.enrollment`): hours kept on the Course (empty where none),
  final grade ("not graded yet" without one) and credits from Learning's
  `result`, read when drawn. For anyone else (a parent): each child's days and
  hours, and how to see a child's own (act for them; the Acting for page is a
  form, so the sheet links to it rather than to each child).
- **transcript.cbs:** the reader's name (`$reader.id|person`, so no "(via
  ...)" while a parent acts), then each School year the reader has a Records
  line in, by name: its dates, days and hours, and its Courses with final
  grade and credits; last, "Credits in all" over every final grade of the
  reader's. Lines that say how to print are `no-print`.
- **Tests:** section RA stages gpress, grade, summary, psum, forabe, trans,
  regrade, trans2, sibling, ola; and in accept, a copy whose Hours page names
  a kind Learning does not bring, refused at upload (8b2's open check).

## 0.6.0 (M3 Part 7b, 2026-11-30): the class names every theme styles

M3-Q11 A: the pages use the class names a module's page may use
(vocabulary.md section 20). No table, action, permission or word changed;
every class 0.5.0 wrote is kept for themes. `needs` stays Learning 0.16.0
(Records reads the same columns).

- **records.cbs, records-summary.cbs, transcript.cbs:** every table
  `class="table ..."` (was `list`) inside `<div class="table-responsive">`,
  so it scrolls inside its box on a phone as Courses are added; printed, it
  is drawn whole (app.css's print rules).
- **records-summary.cbs:** the Transcript and Acting for links are written
  from the page itself, `../../../../hsrecords/transcript` and
  `../../../../account/acting-for` (the page is
  /projects/<n>/hsrecords/records/summary); the root addresses they had
  (`/hsrecords/transcript`, `/account/acting-for`) missed a site installed
  in a folder (M3 Part 5's closing check). The test copy's rewrite of
  `/hsrecords/` still finds the first.
- **module.json 0.6.0.**
- **Tests:** RA's table pins read `class="table ..."`.

## 0.6.1 (U1 Part 0c, 2026-12-03): a line under each year's courses

M3-DECISIONS-TO-CHECK.md item 67: when no Course sits inside a school year,
the transcript drew the table's headings with no rows. The recommended fix
(one line in place of the empty table) cannot be said in a sheet: a loop
over the projects with a test inside cannot tell that it drew nothing (it
would need a filtered loop in the engine). Danny 2026-12-03: a line under
the table instead.

- **pages/transcript.cbs:** under each school year's table,
  `<p class="records-note transcript-only-inside">Only Courses inside this
  school year are listed, each once you are on its gradebook.</p>`.
- **module.json 0.6.1.**
- **Tests:** RA (tests/m2-records-frame.php): the line under each year;
  hsrecords to 0.6.1.

## 0.7.0 (U1 Part 6b, 2026-12-03): the user guide's topics

- **help/**: nine topics. For a parent (group `parent`, needs
  `project:hsrecords.keep`): records-start ("Start here: OpenSchoolhouse for a
  parent": the bundle, each child as a Basic person, acting for a child, a
  first school year, a first Course, linking to Learning's topics), school-years,
  recording-days, course-hours, week-days, year-summary, transcript, printing.
  For a child (group `child`, needs `project:hsrecords.own`): my-days.
- **module.json 0.7.0:** `help` (the two groups; a topic for each of the nine
  pages, the Transcript's too). Links to Learning's topics are allowed because
  `needs` names it. No table, action or sheet changed.
- **Tests:** RA's accept stage checks both modules' help as the help pages
  read it (13 and 9 topics, each file there, a topic for every page), and its
  refused copy (zqrb) now also carries a help file no group names and a
  help: link to no topic, both in the refusal. The copiers rewrite help/ and
  `help:hsrecords/`, `help:learn/` (learn.md 0.18.0).

## 0.7.1 (U1 Part 8a, 2026-12-04): a child's Help opens Your school days

- **module.json 0.7.1:** `help` `pages` names two topics for every page, the
  keeper's then `my-days`: the top bar's Help opens the keeper's topic for
  whoever holds `hsrecords.keep` there, and Your school days for a child
  (`hsrecords.own` only). Before, a child's Help opened the parent's topics.
  Needs core's list form (vocabulary.md section 21). No table, action or sheet
  changed.
- **Tests:** RA's mark stage checks Mia's Help link on the Records tab
  (recording-days), its kidday stage Abe's on the Records tab and Days
  (my-days). The version pins (RA, and learn.md's LL, LA, LN, LO) read 0.18.1
  and 0.7.1.

## 0.7.2 (U1 decisions item 8, 2026-12-04): no bin heading on a child's day page

- **pages/records-day.cbs:** the heading "Put it in the bin" is gone. It stood
  over the keeper's Remove form, which a child does not get, so a child saw a
  heading with nothing under it; a sheet cannot test a permission, and a form
  part draws no heading of its own. The keeper's Remove button stays under
  the change form; help/recording-days.md says so.
- **Tests:** RA's kidday stage opens Abe's own day: his change form, no bin
  heading and no Remove, and its Help (my-days). Pins read 0.18.2 and 0.7.2.

## 1.0.0 (E2 Part 1c, 2026-12-07): the first release

- **module.json 1.0.0, "core": "1.0.0"** (E2-Q6 A): nothing else changed from 0.7.2. needs learn 1.0.0 (was 0.16.0). The pin in m2-records-frame reads 1.0.0.
