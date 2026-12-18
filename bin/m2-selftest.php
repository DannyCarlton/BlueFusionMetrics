<?php
declare(strict_types=1);

/**
 * M2 self-test (M2-BUILDPLAN.md, Part 2 step 2h and every Part after): the
 * learning modules and the site rules they need. Split in parts from the
 * start (the status page's runners stop a task at 300 seconds; m1-selftest
 * reached that before it was split, M1 Part 18 step 28d). Each section runs in
 * a process of its own and prints its last line "<CODE> <passed> <failed>".
 *
 *   part 1   Part 2, the site rules for M2 (SW to NL; NB to FF run as part 5
 *            since 12-18: the whole list reached the cap on 8.5)
 *     SW  (steps 2a, 2b, 2d) the site's words `opens`, `for <person column>`
 *         and all_steps_seen's `right <column> <value>`, at upload and on
 *         real pages (tests/m2-site-words.php; check names start OP, FR, RV)
 *     SR  (steps 2e, 2f) the site's words in a module's `says` and `notify`
 *         labels, and a row's files sent only while its page draws them, at
 *         upload and through the real services (tests/m2-site-rules.php;
 *         check names start PH, LF)
 *     SK  (step 2g, P-1 A) a project of one module's kind inside a project
 *         of another's: the "New <kind> inside it" buttons, the form and its
 *         post, through the real page functions (tests/m2-sub-kinds.php)
 *     RD  (step 2c, and Part 1's "Done when") a module reading a table of a
 *         module it needs: checked at upload (the review's reads, a module
 *         not needing the owner refused by file and line, an owner update
 *         taking a read column refused naming the reader's file and line, a
 *         bundle), and drawn for an Owner, a "see all" holder, a parent, a
 *         pupil and an outsider exactly as the owner's own page; the owner
 *         off stops the read (tests/m2-reads.php)
 *     PJ  (Part 3 step 3d, 3d-Q1 A) the site's filter |project, a project's
 *         name from its number, with throwaway modules: refused with an
 *         argument or option at upload; on the logged-in home page, a name
 *         only for a project the reader may see, escaped; a parent acting for
 *         a child sees the child's (tests/m2-project-filter.php)
 *     PN  (Part 7, P7-Q1 A) the site's filter |person, a person's name from
 *         their number, with throwaway modules: refused with an argument or
 *         option at upload; on a home block, the reader's own name and those
 *         they are responsible for; on a project's point, every member of the
 *         project too (own row, from a project above, removed), never someone
 *         of another project or account; escaped; a parent acting for a child
 *         sees the child's (tests/m2-person-filter.php)
 *     SP  (Part 3 step 3g, P3-Q2 A) a table's second page, where its rows'
 *         comments, tags and files may also go, and `{part link}`, a link
 *         drawn only for readers its page lets in, with throwaway modules: at
 *         upload (each refusal by its words) and through the real page
 *         functions as a teacher and a pupil (tests/m2-second-page.php;
 *         check names start SQ, LK)
 *     NL  (Part 3 step 3h, P3-Q3 A) the site's word `no_loop` in a {field},
 *         with a throwaway module: refused at upload off an `id` column
 *         `one_of` its own table; a change leading back to its row refused
 *         naming the loop, a chain without one saved, an add never held
 *         (tests/m2-no-loop.php)
 *     NB  (Part 3 step 3i, P3-Q4 A) module.json `tables.<t>.names`, a column
 *         naming a row of another of the module's tables, with a throwaway
 *         module: each refusal at upload, a loop included; a topic put in
 *         the bin through the real post hides its marks and, down the chain,
 *         their notes; restored, they count again; a row naming a row that
 *         is gone is hidden (tests/m2-names.php)
 *     CN  (Part 4 step 4b, P4-Q5 A) a clean-up also removes the module's
 *         own rows that name a row it removes, down the chain, with a
 *         throwaway module (tests/m2-cleanup-names.php)
 *     RN  (Part 4 step 4c, P4-Q2 A) a reaction to a module's own line runs
 *         right after the save that wrote it, in the same request, with a
 *         throwaway module: a form post and a background post, a line no
 *         reaction hears, a save inside an open transaction left to the
 *         sweep and caught up by the next save, a refusal
 *         (tests/m2-react-now.php)
 *     RR  (Part 4 step 4c, 4c-Q1 A, engine 1.8.0) a reaction fills a column
 *         from a column of its line's row, `$event.row.<column>`, with a
 *         throwaway module: accepted, and a text column refused at upload;
 *         the step names the attempt's topic in the same request, an empty
 *         topic left empty, a topic or the row itself in the bin refused
 *         by the sweep (tests/m2-react-row.php)
 *     QC  (Part 5 step 5b, P5-Q1 to Q3 A) the R1-R4 writing checks,
 *         `{part quiz_check}` and module.json's `quiz_check`, with a throwaway
 *         module: accepted, and four refusals at upload; a quiz's page with
 *         the Python's figures, a binned question left out, a question with
 *         two right choices and one whose right choice is binned listed
 *         apart, the under-10 and English lines, a title's markup escaped
 *         (tests/m2-quiz-check.php)
 *     ON  (Part 7 step 7a, P7-Q5 A) the site's word `once <columns>` on an
 *         add, with a throwaway module: each refusal at upload and the review
 *         line; a second row with the same values refused (422) whoever's
 *         and in the bin or not; a reaction it stops skipped quietly; two
 *         saves at once judged one after the other (tests/m2-once.php)
 *     AM  (Part 7 step 7a, P7-Q3 A) the site part `{part add_members}` and
 *         module.json's `add_members`, with a throwaway module: each refusal
 *         at upload and the review line; a pupil shown nothing and refused
 *         (403); a teacher shown the members holding the permission (one
 *         through the project above) with no row, and those in the bin apart;
 *         one press adding a row for each, theirs, with its log line "for"
 *         each; a second press 404; a member joining later added alone
 *         (tests/m2-add-members.php)
 *     FF  (Part 7 step 7b, P7-Q4 A) `for <person column> from <beside
 *         column>`, with a throwaway module: each refusal at upload and the
 *         review line; a form beside each line and no person list; the mark
 *         the owner's of the line beside (a crafted f_pupil ignored), its
 *         log line "for" them; `once` again 422; beside another course's
 *         line, a missing row or none 404; a pupil shown no form, 403
 *         (tests/m2-for-from.php)
 *   part 2   Part 3 and Part 4's quiz setup, the Learning module (LA to LG)
 *     LA  (step 3a) Learning's frame: modules-src/learn/ uploaded under the
 *         throwaway id zqln, its kind, words and tables
 *         (tests/m2-learn-frame.php)
 *     LB  (step 3b) the teacher's pages: the Teach tab (units, lessons, the
 *         add forms), a unit's and a lesson's teacher page (the change
 *         forms), as a teacher, a pupil and the Owner's Site log
 *         (tests/m2-learn-teach.php)
 *     LC  (step 3c) the pupil's pages: the Lessons tab, a lesson's page
 *         (its text, files, tags and comments; "I've finished this lesson";
 *         the lock, held at every address of the row), as a pupil before and
 *         after finishing, a teacher, an outsider and the Owner's Site log
 *         (tests/m2-learn-lesson.php)
 *     LD  (step 3d) progress, "lessons done of lessons, %", on the Lessons tab
 *         and in the home block, as a pupil before and after finishing, a
 *         classmate, a parent alone and acting for the pupil, and a teacher
 *         (tests/m2-learn-progress.php)
 *     LE  (step 3e) the three setups as people, each an account of its own:
 *         a family (a parent and three children), a course site (a teacher
 *         and 30 learners) and a co-op of 25 (parents teaching, children in
 *         two courses each): each reader's own progress and never another's,
 *         a parent's view by acting for a child, and a locked lesson refused
 *         by post and at every address of its comment and file, and kept out
 *         of search, the Activity tab and notifications
 *         (tests/m2-learn-setups.php)
 *     LF  (step 3i, P3-Q4 A, 3i-Q1 A) lessons and units in the bin: a unit
 *         holding lessons draws no bin form and refuses a crafted post; an
 *         empty unit and a lesson binned through their Teach pages; a pupil's
 *         progress without the binned lesson's mark and back after restore;
 *         a lesson opening after a binned one open, and locked again after
 *         restore (tests/m2-learn-bin.php)
 *     LG  (step 4a, P4-Q3 A, P4-Q6 A) a lesson's quiz set up on the Teach
 *         tab: one quiz a lesson, its questions and their choices, each
 *         added, changed and binned; a lesson with a quiz has no "I've
 *         finished this lesson" (tests/m2-learn-quiz.php)
 *     LL  (Part 7 step 7a, P7-Q1 A, Q3 A, Q5 A, Q6 A, Q10 A) who is on a
 *         course's gradebook, through the real pages: a teacher's one press
 *         (a School year's child included, the leads not), `join` through
 *         the sweep for someone added to the course and refused for a lead,
 *         a pupil seeing only her own line and refused a classmate's by
 *         address, a line taken off (the confirm naming its pupil) and
 *         restored from the Bin page (tests/m2-learn-gradebook.php)
 *     LM  (Part 7 step 7b, P7-Q4 A, Q5 A, Q8 A, Q9 A, Q10 A) graded work,
 *         marks and final grades through the real pages
 *         (tests/m2-learn-marks.php)
 *     LN  (Part 7 step 7c, P7-Q2 A, Q7 A, Q11 A, Q12 A) the gradebook's two
 *         grids, drawn as tables from two-column sets: lessons in unit order,
 *         finished, practice finished or not yet, lessons done of lessons;
 *         each mark or "not yet marked", points of points possible; a pupil
 *         sees only her own row (tests/m2-learn-grid.php)
 *   part 3   Part 4 on, the Learning module's quizzes (LH on; split from
 *            part 2 on 11-18, when part 2 took 246 s on 8.5)
 *     LH  (step 4b, P4-Q1 A, Q4 A, Q5 A) starting a quiz, both kinds, and
 *         clearing unfinished ones after 30 days (tests/m2-learn-start.php)
 *     LI  (step 4c, P4-Q4 A) the checked quiz on quiz/<sitting>: one
 *         question at a time, each answer saved to the sitting, Finish by
 *         all_steps_seen and at_least, closed once the lesson is finished
 *         (tests/m2-learn-quiz-take.php)
 *     LJ  (step 4d, P4-Q1 A, Q4 A) practice with the answers hidden on
 *         drill/<practice>: reveal, step, requeue on "no" and post; each
 *         answer marked self-reported; Finish by all_steps_seen with `right
 *         knew yes`, self-reported, writing no finished-lesson row; open
 *         before and after the lesson is finished (tests/m2-learn-drill.php)
 *     LK  (step 4e) both quiz modes end to end as a pupil through the real
 *         pages: Start, every answer, Finish and the lesson's mark in the same
 *         request, the next lesson open, a second checked sitting refused, a
 *         copied sitting number, practice to its self-reported finish, and the
 *         mark in the Site log (tests/m2-learn-e2e.php)
 *     LQ  (Part 5 step 5c) the writing checks on two of SystematicTheology.us's
 *         real quiz files (p3s3c5, R3 over; p4s1c4, R4 at exactly 30%),
 *         each entered through the Teach pages question by question and
 *         choice by choice, and its quiz page's `{part quiz_check}` held to
 *         the figures audit-quiz.py gives for the same file, run by the test
 *         (tests/m2-learn-quiz-real.php; needs Python 3 and L830's paths)
 *     IP  (Part 6 step 6a, M2-Q11 A) module.json's `import`, `{part import}`
 *         and core's "Import questions" page, with a throwaway module:
 *         accepted, and five refusals at upload; the link on the quiz's page
 *         and the page itself for a holder of both add actions' `allow`, 403
 *         for a holder of one, 404 for an outsider, another table, another
 *         project's quiz; and Learning's own declaration
 *         (tests/m2-import-page.php)
 *     IR  (Part 6 step 6b, P6-Q1 to Q5 A) core's four question readers on
 *         a sample of each format: your quiz JSON (and all 71 of your
 *         files), a CSV question list (comma, semicolon, tab; formula cells
 *         kept as text), a QuizJS pair list (drawn wrong choices; QuizJS's
 *         StateCapitals.csv), Moodle GIFT and Moodle XML (each other kind
 *         refused by line, pictures, part marks, feedback counted,
 *         categories; a DOCTYPE and an undeclared entity refused); the
 *         encodings, the size and question limits, Learning's lengths
 *         (tests/m2-import-read.php; no database)
 *     IL  (Part 6 step 6d) importing into Learning's own quiz through the
 *         page: one of your real quiz files (p3s3c7, choices over 200
 *         characters) character for character, and its writing checks the
 *         review's; a Moodle XML bank written for the test, a category into
 *         each of two lessons' quizzes, nothing refused saved; CSV cells
 *         starting = + - @ and markup kept and drawn as text; a UTF-16
 *         DOCTYPE and an XInclude through the page; 143 questions in two
 *         categories; a save failing on a choice leaving nothing; a pupil's
 *         quiz page with the imported questions (tests/m2-learn-import.php;
 *         needs L830's path to SystematicTheology.us)
 *     LO  (Part 7 step 7d) the gradebook as setup 3 and setup 1 use it, each
 *         an account of its own: a co-op class of 25 put on the gradebook by
 *         one press (leads, the Owner and a pupil of another course not
 *         listed), a joining pupil pressed in before the sweep and `join`
 *         skipped by `once`; 50 marks through each graded work's one page
 *         and 25 final grades, each the pupil's, doubles refused; both grids
 *         read back for all 25; a pupil's own row only, a classmate refused
 *         by page and by address; a parent acting for one child; a pupil who
 *         leaves still listed by name (core's "left" row, step 7e, P7-Q13
 *         A) and under "Left" on the members page, two taken off and one
 *         restored; a family's School year, its three children put on a
 *         Course inside it by one press (tests/m2-learn-class.php)
 *
 *   part 4   Part 8, Homeschool Records (a part of its own: part 3 had about
 *            135 s left under the cap on 8.5 after LO)
 *     ST  (Part 8 step 8a2, P8-Q3 A, Q5 A) the set `projects` and `$today`
 *         on a module's pages, with a throwaway module: a {data projects}
 *         refused at upload; the set as a parent and a child see it (by name,
 *         kinds, parents only where seen), a walk inside a walk; $today and a
 *         `where ... between $today.week_start and $today.week_end`
 *         (tests/m2-site-sets.php)
 *     RA  (Part 8 step 8a) Records' frame, modules-src/hsrecords as zqrs with
 *         Learning as zqrl: both accepted and on, the kind "School year";
 *         the Records tab's dates set once (a second set 404), shown, changed
 *         on the year's page; a child sees them with no form, a crafted set
 *         or change refused; the tab 404 on a plain project and for someone
 *         in no project (tests/m2-records-frame.php)
 *     BC  (Part 9 steps 9a to 9d, P9-Q1 to Q7 A) a bundle's starting content,
 *         the real OpenSchoolhouse bundle with Learning as zqbl and Records
 *         as zqbs: refused at the review by line, by row, past 700 rows;
 *         applied, then the sample Course made in its own request (every
 *         row, log line and record); applied again (nothing doubled), renamed,
 *         in the bin, purged (unticked, then made again); one project of two
 *         refused on save, nothing of it kept; not an Owner, 404
 *         (tests/m2-bundle-content.php)
 *     CK  (Part 10 step 10b) the Modules list's kept check and a module
 *         reading a needed module's tables, both folders copied in: the
 *         reader not offered Accept while the needed one is not accepted, its
 *         check kept and used while nothing changes; once the needed one is
 *         accepted and on, the kept check is not used and the reader is
 *         offered "Accept it" (tests/m2-check-cache.php)
 *
 *   php bin\m2-selftest.php              every part
 *   php bin\m2-selftest.php --part=1     part 1 only
 *   php bin\m2-selftest.php --part=2     part 2 only
 *   php bin\m2-selftest.php --part=3     part 3 only
 *   php bin\m2-selftest.php --part=4     part 4 only
 *   php bin\m2-selftest.php --part=5     part 5 only
 *
 * Together the parts run exactly the sections the whole run does. A section
 * goes in the part whose run time leaves room under 300 seconds.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("m2-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
$started  = microtime(true);
$pass     = 0;
$fail     = 0;
$part     = 0;

foreach (array_slice($argv, 1) as $arg)
	{
	if (preg_match('/\A--part=([12345])\z/', $arg, $pm) === 1)
		{
		$part = (int) $pm[1];
		}
	else
		{
		echo "usage: m2-selftest.php [--part=1|2|3|4|5]\n";
		exit(2);
		}
	}

/** part => [section code => test file] */
$parts = [
	1 => ['SW' => 'm2-site-words', 'SR' => 'm2-site-rules', 'SK' => 'm2-sub-kinds', 'RD' => 'm2-reads', 'PJ' => 'm2-project-filter',
		'PN' => 'm2-person-filter', 'SP' => 'm2-second-page', 'NL' => 'm2-no-loop'],
	2 => ['LA' => 'm2-learn-frame', 'LB' => 'm2-learn-teach', 'LC' => 'm2-learn-lesson', 'LD' => 'm2-learn-progress', 'LE' => 'm2-learn-setups',
		'LF' => 'm2-learn-bin', 'LG' => 'm2-learn-quiz', 'LL' => 'm2-learn-gradebook',
		'LM' => 'm2-learn-marks', 'LN' => 'm2-learn-grid'],
	3 => ['LH' => 'm2-learn-start', 'LI' => 'm2-learn-quiz-take', 'LJ' => 'm2-learn-drill', 'LK' => 'm2-learn-e2e', 'LQ' => 'm2-learn-quiz-real',
		'IP' => 'm2-import-page', 'IR' => 'm2-import-read', 'IL' => 'm2-learn-import', 'LO' => 'm2-learn-class'],
	4 => ['ST' => 'm2-site-sets', 'RA' => 'm2-records-frame', 'BC' => 'm2-bundle-content', 'CK' => 'm2-check-cache'],
	5 => ['NB' => 'm2-names', 'CN' => 'm2-cleanup-names', 'RN' => 'm2-react-now', 'RR' => 'm2-react-row', 'QC' => 'm2-quiz-check',
		'ON' => 'm2-once', 'AM' => 'm2-add-members', 'FF' => 'm2-for-from'],
	];

foreach ($parts as $n => $sections)
	{
	if ($part !== 0 && $part !== $n)
		{
		continue;
		}

	foreach ($sections as $section => $file)
		{
		$out  = [];
		$code = 0;
		$t0   = microtime(true);
		exec('"' . PHP_BINARY . '" ' . escapeshellarg($basePath . '/tests/' . $file . '.php') . ' 2>&1', $out, $code);

		$last = (string) end($out);

		if (preg_match('/\A' . $section . ' (\d+) (\d+)\z/', $last, $m) !== 1)
			{
			$fail++;
			echo '  FAIL  ' . $section . ' ran (tests/' . $file . '.php)  (exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)) . ")\n";

			continue;
			}

		foreach (array_slice($out, 0, -1) as $line)
			{
			echo $line . "\n";
			}

		$pass += (int) $m[1];
		$fail += (int) $m[2];
		echo '  ' . $section . ': ' . $m[1] . ' passed, ' . $m[2] . ' failed, ' . round(microtime(true) - $t0, 1) . " s\n";
		}
	}

$secs = round(microtime(true) - $started, 1);
echo 'm2-selftest' . ($part > 0 ? ' part ' . $part : '') . ' (PHP ' . PHP_VERSION . "): {$pass} passed, {$fail} failed, {$secs} s\n";
exit($fail === 0 ? 0 : 1);
