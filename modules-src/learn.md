# learn — Learning (M2 Parts 3, 4, 6, 7)

Kept beside the folder, not in it: a module folder holds only the file kinds
P-4 A allows, and .md is not one. The folder is laid out as the module's zip
holds it and reaches a site only by upload through the Modules page, in tests
too (M2-BUILDPLAN.md section 2). Whether modules-src/ ships in the release, as
ready-to-upload modules, is E2's to say.

**Tests upload it under a throwaway id.** The self-tests run against the dev
database, which a real Learning upload may also use. So m2-selftest copies
these files with the id rewritten (`learn` to `zqln`: `"learn"`, `learn.` and
`learn_` in module.json and every .cbs) and uploads that copy, never the real
id; clearing a crashed run's leftovers can then never touch a real install.
Nothing in these files may therefore write `learn.` or `learn_` where it does
not mean the id (prose included). Since step 3d the tests also rewrite
`/learn/` (the home block's link to a course's tab), so an address may name
the module only as `/learn/`.

## What it holds so far (Part 3 step 3a, 2026-11-14)

- **module.json:** id `learn`, version 0.1.0, core 0.14.0.
  - Setting `learn_seconds` (int 0 to 600, default 2): seconds a question a
    sitting must last before Finish (M2-Q7 A; read by `at_least` in Part 4).
  - Project permissions, each with suggested roles (Q12 A, done either way):
    `learn.take` "Take courses" (contributor, full, restricted: P13-Q11 found
    the Restricted Limit would otherwise block a child's quiz),
    `learn.teach` "Teach" (lead, full), `learn.see_all` "See every pupil's
    work" (lead, full).
  - Kind `learn_course`, "Course"/"Courses": items start with one level,
    "Assignment"/"Assignments" (Q3 A: assignments stay core items); its word
    for member is "Student"/"Students" (Q18 A). No account-wide word.
  - Tables: `unit` and `lesson` with their labels; `done` is owned, with
    `learn.see_all` as its "see all". **Not yet, by the upload check's own
    rules:** field labels (refused while no action writes the field: unit's
    and lesson's came with 3b's actions, done's come with 3c's) and
    `lesson`'s search, comments, tags and files (Q4 A; refused without the row's page, `tables.lesson.page`:
    they come with lesson/# in 3c, when "Update its tables" adds the
    comments columns).
- **install.cbs:**
  - `unit`: title, position, course.
  - `lesson`: title, body (note), position, unit (id), opens_after (id: the
    lesson it opens after, Q6 A), course.
  - `done`: owned; lesson, pupil, course. `pupil` repeats the owner because a
    sheet cannot read `person_id`; Part 3's "I've finished this lesson" fills
    it with `with pupil = $reader.id`, so a page can ask
    `where pupil = $reader.id`.

## Part 3 step 3b, the teacher's pages (2026-11-14)

Danny ~08:55, A: two tabs. A sheet cannot test a permission, and a unit's
or lesson's change form can only sit on that row's own page, so one list
shared with pupils would show them Change links that answer 403.

- **module.json `pages`, all project pages for Courses only (`kinds`),
  permission `learn.teach`:**
  - `teach`, the tab "Teach": units by position, each unit's lessons by
    position under it, "(opens after <lesson>)" on a locked lesson, a Change
    link on each unit, a link on each lesson; the add forms for a unit and a
    lesson.
  - `teach/unit/#` (row `unit`): the unit's lessons and its change form.
  - `teach/lesson/#` (row `lesson`): everything, whatever the lock: its
    unit, the lesson it opens after, its text as Markdown, its change form.
    Comments, tags and files cannot be placed here: those parts go only on
    `tables.lesson.page`, which will be the pupil's `lesson/#` (3c).
- **actions.cbs:** `add_unit`, `change_unit` (title, position),
  `add_lesson`, `change_lesson` (title, body, position, unit, opens_after);
  the course from the page (`with course = $project.id`) on the adds only;
  all `allow learn.teach`. Rules: titles 2 to 200 characters, positions 0
  to 1000, a lesson's unit required and `one_of unit`, `opens_after`
  optional and `one_of lesson` (each list only this course's rows).
- **module.json `tables` fields** (labels and help) for every column the
  actions write, and four `log` lines: unit added and changed, lesson
  added and changed (Site log only, no feed).
- **Tests:** m2-selftest part 2 section LB (tests/m2-learn-teach.php).

## Part 3 step 3c, the pupil's pages (2026-11-16)

- **module.json 0.2.0:** two more project pages for Courses only, permission
  `project.view` (everyone in the course, teachers included, Danny's two-tabs
  answer of 11-14), listed before Teach so the tab "Lessons" comes first:
  - `lessons`, the tab "Lessons": units by position, each unit's lessons by
    position, each linked to its page; "(finished)" after a lesson the
    reader has finished; "(opens after <lesson>)" on a lesson still locked
    for the reader.
  - `lesson/#` (row `lesson`), the lesson's own page (`tables.lesson.page`):
    its title and unit always; while open for the reader, its text as
    Markdown, "I've finished this lesson" (or "You have finished this
    lesson."), its files, tags and comments; while locked, only "Opens after
    <lesson>", linked. A line under it links to the lesson on the Teach tab
    (a sheet cannot test a permission, so the line is there for everyone;
    a pupil following it gets 403; since step 3g drawn for teachers only).
  - Open means: no `opens_after`, or the reader has a `done` row for that
    lesson (`{data mine from done where pupil = $reader.id ...}`).
- **`lesson` takes comments, tags and files, and search on its title only**
  (`"search": []`): the text is not searched, so a locked lesson's text never
  shows in search results. Taking comments adds the site's
  `comments_closed_at` and `comments_closed_by_id` to `lesson`.
- **`done` gains `finished` (flag)**, the one field of the new action
  `finish` (add; `with lesson = $at.id`, `pupil = $reader.id`, `course =
  $project.id`; `allow learn.take`; log `learn.lesson.finished`, "finished a
  lesson in the {project}", Site log only). One flag field makes it a
  one-press form: one button reading "I've finished this lesson". `{field
  done.finished required}`, so a post without the button's value is refused.
- **The lock holds at every address.** The page hides the form and the three
  parts in an `{if}`, so: a finish posted for a locked lesson is 404 (the
  form is not drawn), and since this step core's row addresses for comments
  (add, read, people, close, open), files (add) and tags (set) answer 404
  unless the row's page, drawn now for the reader, places that part
  (core/pages/module-rows.php, module_row_require(); 2f's rule for files,
  held for each). A finished lesson draws no button, so finishing twice is
  404 too.
- `teach/lesson/#` links to the pupil's page ("This lesson as pupils see
  it"), where its comments, tags and files are.
- **Tests:** m2-selftest part 2 section LC (tests/m2-learn-lesson.php);
  section LA brought up to 0.2.0 and the new columns.

## Part 3 step 3d, progress (2026-11-16)

- **module.json 0.3.0** (nothing else in it changed).
- **The Lessons tab** opens with "<n> of <m> lessons done, <p>%" for the
  reader (`{data total from lesson ... count rows}` and `{data progress from
  done where pupil = $reader.id ... count rows}`, `|percent_of` then
  `|rounded 0`), or "No lessons yet." for a course with none.
- **plugin.cbs (new), the home block** (`{on home.blocks}`, drawn on the
  home page after login since this step): one line per course the reader is
  in that has lessons, "<course>: <n> of <m> lessons done, <p>%", the
  course named with the site's new `|project` filter (3d-Q1 A) and linked
  to its Lessons tab; nothing when there is no such course. Both counts are
  `group course` summaries.
- **A parent sees a child's** by acting for them: `$reader` is then the
  child, on the tab and in the block. Not acting, a parent sees his own.
- **Tests:** m2-selftest part 2 section LD (tests/m2-learn-progress.php);
  |project itself is part 1's section PJ (tests/m2-project-filter.php).

## Part 3 step 3e, the three setups (2026-11-17)

- No change to the module. m2-selftest part 2 section LE
  (tests/m2-learn-setups.php) runs it in three accounts of its own: a family
  (a parent and three children), a course site (a teacher and 30 learners)
  and a co-op of 25 (parents teaching, children in two courses each).
- It found a locked lesson's comment and file still shown outside its page:
  the file's own page, the comment's versions page, search, the course's
  Activity and a named reader's notifications. Those checks print OPEN until
  M2-P3-QUESTIONS-PROPOSED.md's Q1 is built (LE_LOCK_ELSEWHERE).

## Part 3 step 3f, the lock everywhere else (2026-11-17)

- No change to the module. Core holds a module row's comments and files to
  its page in search, feeds, notifications, the Files tab and their own
  pages (P3-Q1 A); LE's OPEN checks are ordinary checks now.

## Part 3 step 3g, the teacher's lesson page and the Teach link (2026-11-17)

- **module.json 0.4.0.** `tables.lesson.second_page` is `teach/lesson/#`
  (P3-Q2 A, the site's new second page): the Teach tab's lesson page now
  places `{part files}`, `{part tags}` and `{part comments}` after its change
  form, whatever the lock, so a teacher who does not take courses reads and
  answers a locked lesson's questions there. The row's own address sends
  her there when the pupil's page shows her none of them.
- **The pupil's page's link to the Teach tab** is the page's `link`
  (`{"to": "teach/lesson/#", "says": "This lesson on the Teach tab, whatever
  its lock"}`), placed by `{part link}` under "All lessons": drawn only for
  readers the Teach page lets in, so pupils no longer meet a link that
  answers 403. The old line and its "Teaching this course?" are gone.
- `teach/lesson/#`'s link to the pupil's page no longer says "with its
  comments, tags and files".
- **Tests:** m2-selftest part 1 section SP (tests/m2-second-page.php) tries
  both rules with a throwaway module first; LC and LE brought up (a teacher
  on a locked lesson's Teach page, the link only for teachers); LA to 0.4.0.

## Part 3 step 3h, no lesson that can never open; new lessons in Activity (2026-11-17)

- **module.json 0.5.0.** `learn.unit.added` and `learn.lesson.added` say
  `"feed": true, "see": "project.view"` (P3-Q5 A): "added the lesson <title>
  to the course" shows in the course's Activity for everyone in it; changes
  to a unit or lesson stay in the Site log only.
- **actions.cbs:** `{field lesson.opens_after}` says `no_loop` (P3-Q3 A, the
  site's new field word): a lesson set to open after itself, or after a
  lesson that (through the chain) opens after it, is refused at the field,
  "Opens after would make a loop: Adding, Counting, Adding." An add cannot
  make a loop, so it is never held.
- **Tests:** m2-selftest part 1 section NL (tests/m2-no-loop.php) tries the
  word with a throwaway module first; LB brought up (both loops refused, the
  pupil's Activity); LA to 0.5.0.

## Part 3 step 3i, lessons and units in the bin (2026-11-17)

- **module.json 0.6.0** (P3-Q4 A): `tables.done.names` `{"lesson": "lesson"}`
  and `tables.lesson.names` `{"unit": "unit"}`, the site's new rule: a
  finished mark is hidden from every read while its lesson is in the bin,
  and a lesson while its unit is (so a lesson restored into a binned unit
  stays out of the count until the unit is restored too); both come back on
  restore. `teach/unit/#` and `teach/lesson/#` say `"after_remove":
  "teach"`. Two log lines, Site log only: `learn.unit.removed` "put the
  unit <title> in the bin", `learn.lesson.removed` likewise.
- **actions.cbs:** `remove_unit` and `remove_lesson` (kind remove, allow
  learn.teach, rows any).
- **Pages:** the Teach lesson page ends with "Put this lesson in the bin"
  (its marks hidden, back on restore); the Teach unit page draws its bin
  form only while it holds no lesson, and otherwise lists them with "Move
  each to another unit, or put it in the bin, before this unit can go", so
  a crafted post is refused by the drawn-again check (404).
- **A lesson opening after a binned one opens** (Danny's 3i-Q1 A, 11-17):
  lesson.cbs and lessons.cbs treat an "Opens after" lesson that cannot be
  read as no lock; teach.cbs and teach-lesson.cbs say "opens after a lesson
  in the bin, so open to pupils now". Restoring the lesson brings the lock
  back.
- **Tests:** m2-selftest part 1 section NB (tests/m2-names.php) tries
  `names` with a throwaway module first; part 2 section LF
  (tests/m2-learn-bin.php); LA to 0.6.0.

## Part 4 step 4a, setting up a quiz (2026-11-18)

Danny's P4 answers, all A (M2-P4-QUESTIONS-PROPOSED.md): one quiz a lesson
(Q3), one form per row (Q6).

- **install.cbs:** `quiz` (lesson id, title text 200, course), `question`
  (quiz id, title text 500, position, course), `choice` (question id, text
  text 200, correct flag, course). None owned; none takes comments, tags or
  files.
- **module.json 0.7.0:** `tables.quiz.names` `{"lesson": "lesson"}`,
  `question` names `quiz`, `choice` names `question`, so a binned lesson
  hides its quiz, and a binned quiz its questions and their choices (a
  choice is four links from a unit: choice, question, quiz, lesson, unit).
  Three Teach pages, `learn.teach`, Courses only, `after_remove` teach:
  `teach/quiz/#`, `teach/question/#`, `teach/choice/#`. Nine log lines,
  Site log only but `learn.quiz.added` ("added the quiz <title> to the
  course"), which shows in the course's Activity.
- **actions.cbs:** add, change and remove for each (allow learn.teach, rows
  any). `add_quiz` fills `lesson` from the Teach lesson page and `opens` the
  new quiz; `add_question` fills `quiz` from the quiz's page and opens the
  new question; `add_choice` fills `question` from the question's page and
  comes back to it, for the next choice. Rules: a quiz title 2 to 200
  characters, a question 2 to 500, a position 0 to 1000, a choice 1 to 200.
  Exactly one right choice is not a field rule (a rule sees one row): the
  quiz's page shows each question's counts, and Part 5's check says so.
- **Pages:**
  - `teach/lesson/#` has a Quiz section first among its forms: the quiz,
    linked, or "No quiz yet" and "Add a quiz". The form is drawn only while
    the lesson has no quiz, so a crafted second add is 404 (the drawn-again
    check, P4-Q3 A). Its change form is now the second form, its bin form
    the third, while it has no quiz.
  - `teach/quiz/#`: its lesson, its questions by position with "(<n>
    choices, <m> right)" (two `group question` summaries), the add, change
    and bin forms.
  - `teach/question/#`: its quiz, its choices with "(right answer)" and a
    Change link each, the add, change and bin forms.
  - `teach/choice/#`: its question, the change and bin forms.
  - `teach` marks a lesson with a quiz "(quiz: <title>)", linked.
  - `lesson/#` (pupils): a lesson with a quiz shows "This lesson is finished
    by its quiz, <title>." in place of "I've finished this lesson", so a
    crafted finish is 404. Start comes with 4b.
- **Tests:** m2-selftest part 2 section LG (tests/m2-learn-quiz.php); LA
  to 0.7.0 and the new tables; LB and LF post the lesson's change and bin
  forms at their new places.

## 0.8.0 — M2 Part 4 step 4b (2026-11-18): starting a quiz, both kinds

- **install.cbs:** `sitting` and `drill` (owned; quiz, lesson, pupil,
  course, finished), `answer` (owned; sitting, question, choice, course),
  `drill_answer` (owned; drill, question, knew, course).
- **module.json:** each "see all" learn.see_all; `names`: sitting and drill
  name quiz, answer names sitting, drill_answer names drill (so a clean-up
  takes the answers with their sitting, P4-Q5 A); drill and drill_answer
  "self_reported": true (P4-Q1 A); pages `quiz/#` (row sitting) and `drill/#`
  (row drill); three Site log lines.
- **actions.cbs:** `start_quiz` and `start_drill` (the quiz from a button,
  `one_of quiz matching lesson`; lesson, pupil and course from the page;
  `opens`), start_drill `self_reported`; `answer_drill` (placed by 4d; it is
  what marks drill_answer); clean-ups of unfinished sittings and drills
  after 30 days.
- **Pages:** `lesson/#` draws the quiz's Start only until the lesson has a
  finished mark (P4-Q4 A), and the practice Start whenever the lesson is
  open; each with links to the pupil's unfinished ones. `quiz/#` and
  `drill/#` show the quiz and its lesson; 4c and 4d draw the questions.
- **Tests:** m2-selftest part 2 section LH (tests/m2-learn-start.php); LA to
  0.8.0. The clean-up rule itself: part 1 section CN.

## 0.9.0 — M2 Part 4 step 4c (2026-11-18): the checked quiz

- **actions.cbs:** `answer_quiz` (add an `answer`, one field `choice`,
  `beside question`, `with sitting = $at.id`, course from the page; `{field
  answer.choice required one_of choice matching question}`, so each
  question's form lists only its own choices, one button each);
  `finish_quiz` (set `finished` on the reader's own sitting, `rows own`;
  `all_steps_seen question by quiz, answer by sitting, right
  choice.correct` and `at_least learn_seconds seconds per step`).
  `add_choice` now sits `beside question` on the question's Teach page
  (it was `with question = $at.id`): all_steps_seen needs the choice's
  question written `one_of question`, and a `{field}` cannot stand on a
  column only a page value writes. The site counts a `beside` column as
  written `one_of` its table since this step.
- **module.json 0.9.0:** field labels `sitting.finished` "Finish the quiz"
  and `answer.choice` "Your answer"; two Site log lines,
  `learn.quiz.answered` and `learn.quiz.finished`.
- **quiz/#:** for the pupil whose open sitting it is, this quiz's
  questions by position, each a card with its answer form beside it;
  `{behavior step}` (progress "count", the Finish form held in "finish"),
  `{behavior post}` and `{behavior check}` on `answer_quiz` (the site's
  M1 Part 16 check: choices shuffled, a wrong one marked and sent to the
  end). Once the lesson has a finished mark the sitting is closed: no
  question and no Finish (P4-Q4 A), so crafted posts are 404. A finished
  sitting says so; a "see all" holder sees "Started, not finished yet."; a
  quiz with no questions says "This quiz has no questions yet." and draws
  no Finish.
- **teach/question/#:** "Add a choice" is drawn inside `{each q in
  this}`, beside the question.
- **Not yet:** the lesson's finished mark from a finished sitting (P4-Q2
  A's reaction). It needs `with lesson = $event.row.lesson`, which the
  engine refuses today; Danny's 4c-Q1 decides how.
- **Tests:** m2-selftest part 2 section LI (tests/m2-learn-quiz-take.php);
  LG posts its choices beside their question; LA to 0.9.0. The
  same-request reaction itself: part 1 section RN.

## 0.10.0 (M2 Part 4 step 4d, 2026-11-18): practice with the answers hidden

- **actions.cbs:** `answer_drill` now sits `beside question` (fields
  `knew` only; `drill_answer.question` keeps `one_of question`, no longer
  `required`, as `answer.question`), still `self_reported`; new
  `finish_drill` (set `finished` on the practice, `rows own`,
  `self_reported`, `all_steps_seen question by quiz, drill_answer by
  drill, right knew yes`, log `learn.drill.finished`); `{field
  drill.finished required}`. No `at_least`: practice is not timed.
- **module.json 0.10.0:** label `drill.finished` "Finish the practice";
  the `drill_answer.question` label removed (no form writes the column
  now, and the upload refuses a label on such a column); log line
  `learn.drill.finished`.
- **drill/#:** for the pupil whose open practice it is, this quiz's
  questions by position, each a card holding its right choice's text in
  `answer`, a "Show the answer" control and the yes/no form beside it;
  `{behavior reveal}`, `{behavior step}` (progress "count", Finish held
  in "finish"), `{behavior requeue}` on `answer_drill` with `knew` "no",
  `{behavior post}`. Open before and after the lesson is finished (P4-Q4
  A). A finished practice says so; a "see all" holder sees "Started, not
  finished yet."; a quiz with no questions draws no Finish.
- **lesson/#:** "You have finished a practice of this quiz
  (self-reported)." once a practice of hers is finished; no `done` row is
  ever written by practice, so no lock opens.
- **Tests:** m2-selftest part 2 section LJ (tests/m2-learn-drill.php); LA
  to 0.10.0.

## 0.11.0 (2026-11-19, M2 Part 4 step 4c's lesson mark, 4c-Q1 A, engine 1.8.0)

- **actions.cbs:** new `mark_done` (add on `done`, fields `lesson`,
  `pupil`, `course`, `allow learn.take`, log `learn.lesson.finished`),
  placed on no page, run only by the reaction; `{field done.lesson one_of
  lesson}`; the reaction `{on learn.quiz.finished run mark_done with
  lesson = $event.row.lesson with pupil = $event.person with course =
  $event.project}`. `$event.row` is the finished sitting (`finish_quiz` is
  the one action logging `learn.quiz.finished`), so `lesson` is the
  sitting's lesson. It runs right after Finish, in the same request, so
  the next lesson is open when the page answers. `done.finished` is left
  as no (it is the one-press button's own field); pages count a `done`
  row whatever it holds.
- **module.json 0.11.0:** labels `done.lesson`, `done.pupil`,
  `done.course` (a reaction's refusal names its fields by label).
- **Tests:** LI checks the mark and the next lesson open (stages
  reordered: `soon` first, `next` new, the hand-made mark gone);
  m2-selftest part 3 section LK (tests/m2-learn-e2e.php), both modes end
  to end.

## 0.12.0 (2026-11-19, M2 Part 5 step 5b, the R1-R4 writing checks, P5-Q1 to Q3 A)

- **module.json 0.12.0:** `quiz_check`: the quiz table `quiz`; questions
  in `question` by `quiz`, their words `title`, listed by `position`;
  choices in `choice` by `question`, their words `text`, the right one
  marked in `correct`. Both `of` columns are already the tables' `names`.
- **pages/teach-quiz.cbs:** `{part quiz_check}` under the list of
  questions: core's port of audit-quiz.py (R1 to R4 with their limits, the
  tied and length warnings, average words), worked out each time the page
  is drawn. A question without exactly one right choice, or with fewer than
  two, is listed apart and left out of the rates; under 10 checkable
  questions a line says a single tell moves a rate a lot; a line says the
  checks are for English. Warnings only: nothing stops a quiz being taken.
- **Tests:** the part and `quiz_check` with a throwaway module first,
  m2-selftest part 1 section QC (tests/m2-quiz-check.php); LA to 0.12.0.

## 0.13.0 (2026-11-20, M2 Part 6, P6-Q2 A: a choice holds 500 characters)

- **install.cbs:** `choice.text` `text 500` (was 200), as a question's
  title. 42 of SystematicTheology.us's 1,426 questions have a choice over
  200 (the longest 267). The engine only adds columns on an update, never
  widens one, so this had to come before any site keeps Learning: checked
  first, no `m_learn_` table and no `learn` modules row on the dev site or
  installtest (devstatus/scripts/m2p6-learn-tables.php).
- **actions.cbs:** `{field choice.text}` length 1 to 500.
- **module.json `import` (M2 Part 6 step 6a, M2-Q11 A):** `add_question`
  for each question and `add_choice` for each of its choices, so core's
  "Import questions" page saves a file's questions as a teacher's posts
  would be (every field rule and log line; `opens` passed over). The
  tables and columns are `quiz_check`'s.
- **pages/teach-quiz.cbs:** `{part import}` under the writing checks: an
  "Import questions" link to core's page for this quiz
  (/projects/<p>/rows/learn/quiz/<n>/import), drawn only for a holder of
  `learn.teach` (both actions' `allow`).
- **Tests:** LA to 0.13.0; m2-selftest parts 2 and 3 on 8.1 and 8.5; the
  import page with a throwaway module first, m2-selftest part 1 section IP
  (tests/m2-import-page.php), and Learning's link and page in it.

## 0.14.0 (2026-11-21, M2 Part 7 step 7a, P7-Q3 A, Q5 A, Q6 A): who is on a course's gradebook

Written 11-21 ~09:07 and held in
C:\home\bluefusionmetrics\devstatus\tmp\learn-0.14.0-draft\ until the site had
`|person` (P7-Q1 A), which both pages use to print each pupil's name. Copied
in 11-21 ~10:17 by devstatus/scripts/m2p7p-learn-copy.php, once `|person`
was built (m2-selftest part 1 section PN); 0.13.0's three changed files are
kept in devstatus/tmp/learn-0.13.0-backup/.

- **install.cbs:** `enrollment` (owned; pupil, course): a pupil's line in a
  course's gradebook. `pupil` repeats the owner, as `done.pupil` does.
- **actions.cbs:**
  - `enroll` (add; field `pupil`, `with course = $project.id`, `allow
    learn.teach`, `for pupil`, `once course, pupil`, log
    `learn.enrollment.added`): the action `{part add_members}` saves each
    line through, the line the pupil's own. Placed on no page as a form.
  - `join` (add; fields `pupil`, `course`, `allow learn.take`, `once
    course, pupil`, log `learn.enrollment.joined`), run only by the
    reaction `{on core.member.added run join with pupil = $event.person
    with course = $event.project}`: someone added to the course itself gets a
    line about a minute later, as themselves; a Lead or teacher without
    "Take courses" is refused (counted on the Modules page, P7-Q3 A's con);
    a line already there (a teacher's press first) is skipped quietly.
  - `take_off` (remove, `rows any`, `allow learn.teach`, log
    `learn.enrollment.removed`): "Take off the gradebook" (P7-Q6 A), the
    line to the course's bin, restored from its Bin page. In 7b the marks and
    final grade name the line, so they go with it.
  - `{field enrollment.pupil required}` (`for` needs it).
- **module.json 0.14.0:** `tables.enrollment` ("Gradebook line", see all
  `learn.see_all`, labels Pupil and Course; `shows` `pupil`, so the "Put this
  in the bin?" page and the Bin page name a line by its pupil, P7-Q10 A: the
  upload refused the line with no `shows`, since `take_off` removes it); `add_members` (`enroll`,
  holding `learn.take`, says "Add everyone who can take this course");
  pages `gradebook` (the tab "Gradebook", `project.view`) and
  `gradebook/line/#` (row `enrollment`, `project.view`, after_remove
  `gradebook`); three Site log lines.
- **pages/gradebook.cbs:** the lines by when they were added, each the
  pupil's name linked to the line's page; "Nobody is on this gradebook yet.";
  `{part add_members}` (teachers only: the members holding "Take courses",
  own or from a School year above, with no line, and the button; lines in
  the bin listed apart). A pupil sees only their own line (the owner rule).
- **pages/gradebook-line.cbs:** the pupil's name, a link back, and the
  `take_off` form (drawn only for a holder of `learn.teach`).
- The site part itself was tried first with a throwaway module: m2-selftest
  part 1 section AM (tests/m2-add-members.php); `|person` likewise, section PN
  (tests/m2-person-filter.php).
- **Tests:** LA to 0.14.0 (the `enrollment` table); the gradebook through
  the real pages, m2-selftest part 2 section LL (tests/m2-learn-gradebook.php);
  m2-selftest parts 2 and 3 on 8.1 and 8.5.

## 0.15.0 (M2 Part 7 step 7b, 2026-11-21): graded work, marks, final grades

P7-Q4 A, Q5 A, Q7 A, Q8 A, Q9 A, Q10 A.

- **install.cbs:** `work` (title, out_of `number`, position, item `item`,
  course); `mark` (owned; enrollment, work, pupil, points `number`, comment
  `note`, course); `result` (owned; enrollment, pupil, grade `text 20`,
  credits `number`, course).
- **actions.cbs:** `add_work` (opens its page), `change_work`, `remove_work`
  (learn.teach); `add_mark` (fields points and comment; `with work = $at.id`;
  `beside enrollment`, `for pupil from enrollment`, `once enrollment, work`),
  `change_mark`, `remove_mark`; `add_result` (fields grade and credits;
  `beside enrollment`, `for pupil from enrollment`, `once enrollment`),
  `change_result`, `remove_result`. Each mark and final grade is the pupil's
  own row: the pupil and the people responsible for them see it, a classmate
  never does. A mark above "out of" is allowed (extra credit).
- **module.json 0.15.0:** `tables` work (shows title), mark and result (shows
  pupil, P7-Q10 A; see all learn.see_all; `names` enrollment, and a mark also
  its work, so taking a pupil off the gradebook or putting a piece of work in
  the bin hides their marks); pages `teach/work/#`, `teach/mark/#` and
  `teach/result/#` (learn.teach); nine Site log lines.
- **pages:** the Teach tab lists the graded work and adds it; a graded
  work's page lists every line with its mark (and a Change link) or a mark
  form beside it; a mark's and a final grade's own pages change it or put it
  in the bin; the Gradebook tab shows each line's final grade, or a teacher's
  form beside it, and the course's graded work (with a link to its
  Assignment, Q9 A); a line's page lists the pupil's marks ("not yet
  marked"), the final grade, and, for someone looking at another person's
  line, links to the mark's and grade's pages. Numbers print `|rounded 4`.
- **Tests:** `for ... from` with a throwaway module, m2-selftest part 1
  section FF (tests/m2-for-from.php); LA to 0.15.0; the real pages,
  m2-selftest part 2 section LM (tests/m2-learn-marks.php).

## 0.16.0 (M2 Part 7 step 7c, 2026-11-23): the gradebook's grids

P7-Q2 A, Q7 A, Q11 A, Q12 A; engine 1.9.0 (two-column sets) and 1.10.0 (a
table in a page kind registered `page`).

- **pages/gradebook.cbs:** two tables (`class="list"`, the site's table look)
  above the final grades. Lessons: a column per lesson, units in their order
  and lessons by position inside each (as the Lessons tab lists them); each
  cell finished, practice finished (self-reported) or not yet, one read of
  `done_by[pupil, lesson]` or `practised_by[pupil, lesson]`; a last column
  "lessons done of lessons, %" (a summary grouped by pupil over the course's
  lesson count, as the Lessons tab counts). Graded work: a column per piece in
  position order, its "out of" and its Assignment's link (Q9 A); each cell
  `marked[line, work].points` or "not yet marked"; a last column "points of
  points possible, %", every graded work counting (Q7 A), its heading saying
  unmarked work counts as 0. Each pupil's name links to their line's page. A
  pupil sees only her own row (the owner rule on every set). Twelve queries
  whatever the class size. The final grades and their forms are as in 0.15.0,
  under their own heading; the graded-work list above the grids is gone (the
  work grid's heading carries it).
- **module.json 0.16.0.** No table, action or permission changed.
- **Tests:** m2-selftest part 2 section LN (tests/m2-learn-grid.php); LA to
  0.16.0.

## 0.17.0 (M3 Part 7b, 2026-11-30): the class names every theme styles

M3-Q11 A: the pages use the class names a module's page may use
(vocabulary.md section 20), so they look right in every theme. No table,
action, permission or word changed; every class 0.16.0 wrote is kept for
themes.

- **pages/gradebook.cbs:** both grids `class="table gradebook-grid ..."`
  (was `list`) inside `<div class="table-responsive">`: a class wider than
  a phone (the two grids ran to 820 pixels at 360, M3 4e) scrolls inside its
  box. Each lesson cell a badge: finished `text-bg-success`, practice
  finished `text-bg-info`, not yet `text-bg-secondary`; "not yet marked"
  likewise.
- **pages/quiz.cbs, drill.cbs:** each question `<li class="card">` holds a
  `<div class="card-body">` (Bootstrap's card has no inner space: the text
  touched its left edge, M3 4e); the list `list-unstyled`. The behaviors'
  `card` is unchanged.
- **pages/gradebook-line.cbs:** "not yet marked" a `text-bg-secondary`
  badge.
- **plugin.cbs:** the Projects home's "Your lessons" links
  `./projects/<n>/learn/lessons` (was `/projects/...`, which missed a site
  installed in a folder; home.blocks is drawn only on the home page and the
  Projects home, both at the site's top).
- **module.json 0.17.0.**
- **Tests:** the grids' pins read `class="table gradebook-grid ..."`; LA
  and the frame to 0.17.0.

## 0.17.1 (U1 Part 0b, 2026-12-03): `join` only on a Course

M3-DECISIONS-TO-CHECK.md item 3 (b), Danny 2026-12-03: the `{on
core.member.added} run join` reaction made a gradebook line for a
Contributor joining any project (a plain project, a School year: kept, drawn
nowhere, counted in the data download), and an Owner without "Take courses"
joining one showed as a refused reaction on the Modules page.

- **module.json:** `"reactions": {"core.member.added": {"kinds":
  ["learn_course"]}}` (the site's new field: a reaction runs only for an
  entry about a project of a named kind, and is passed over quietly for any
  other). Nothing in the sheets changed.
- **module.json 0.17.1.**
- **Tests:** LO (tests/m2-learn-class.php): Kid 25 also joins Garden club, a
  plain project; the sweep skips `join` there, no line, no refusal. LA and the
  frame to 0.17.1.

## 0.18.0 (U1 Part 6a, 2026-12-03): the user guide's topics

U1-BUILDPLAN.md Part 6 (Q10 A, Q11 A); the help machinery is U1 Part 1
(core/Help/, ModuleCheck::helpFaults).

- **help/**: thirteen topics. For a teacher (group `teach`, needs
  `project:learn.teach`): teach-start, units-lessons, lesson-locks, quizzes,
  import-questions, gradebook, graded-work, final-grades. For a pupil (group
  `pupil`, needs `project:learn.take`, written for a reader of about 8):
  pupil-start, lessons, quiz, practice, my-gradebook.
- **module.json 0.18.0:** `help` (the two groups; `pages` names a topic for
  every one of the fifteen pages). No table, action or sheet changed.
- **Words:** a topic opened from a Course's page fills {project} with
  "course" (and {Members} with "Students"), so no sentence says "a kind of
  {project}"; a Course's own button is written as it reads ("New Course
  inside it").
- **The test copies rewrite help/ too:** every copier now rewrites .md files
  as it does .json and .cbs, and `help:learn/` to `help:<test id>/`. So help
  prose may not write `learn.`, `learn_`, `/learn/` or `"learn"` either
  (devstatus/scripts/u1-modwordcheck.py lists any).
- **Checked:** u1-modwordcheck.py (the upload's help check, before upload);
  the bundle uploaded to installtest with both modules' help; every click path
  followed there as Danny (a teacher) and acting for Pip 10c (a pupil).

## 0.18.1 (U1 Part 8a, 2026-12-04): the gradebook's Help for its pupil

- **module.json 0.18.1:** `help` `pages` names two topics for `gradebook` and
  `gradebook/line/#`, `["gradebook", "my-gradebook"]`: the top bar's Help
  opens the teacher's topic for whoever holds `learn.teach` in the Course, and
  the pupil's own (Your gradebook line) for a pupil. Before, a pupil's Help
  opened the teacher's topic. Needs core's list form (HelpLibrary, HelpService;
  vocabulary.md section 21). No table, action or sheet changed.
- **Tests:** LL's lines stage checks Tess's Help link (gradebook), its pupil
  stage Ann's on the gradebook and her line (my-gradebook).

## 0.18.2 (U1 decisions items 7 and 10, 2026-12-04)

- **module.json 0.18.2:** `help` `import`, `"import-questions"`: core's Import
  questions page's Help opens Importing questions. `reactions`
  `core.member.added` gains `"unheld": "skip"`: a member added to a Course
  who does not hold `learn.take` (its Lead, say) is passed over quietly, with
  no refusal in the Site log and no fault counted on the Modules page (the
  bundle's sample course had shown "1 fault" at once).
- **Tests:** IL's quizzes stage checks the import page's Help (import-questions);
  LL's join stage: Dan ran, Lee skipped, no module.reaction_refused line;
  m1 AT's upload cases for `"unheld"`.

## Still to come

- Part 7: the gradebook's tests (7d).

## 1.0.0 (E2 Part 1c, 2026-12-07): the first release

- **module.json 1.0.0, "core": "1.0.0"** (E2-Q6 A): nothing else changed from 0.18.2. The pins in m2-learn-class, -frame, -grid and m2-records-frame read 1.0.0.
