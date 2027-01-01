# openschoolhouse — the OpenSchoolhouse bundle (M2 Part 9)

Kept beside the folder, as learn.md and hsrecords.md are. The folder holds the
bundle's own files: bundle.json and content/. The modules it carries are
modules-src/learn/ and modules-src/hsrecords/, put in its zip by
devstatus/scripts/osh-bundle.php (devstatus/tmp/openschoolhouse-<version>.zip),
as each module's own zip would hold them. An Owner uploads that zip under
"Apply a bundle" on the Modules page.

The build spec is M2-P9-QUESTIONS-PROPOSED.md's Answers (Danny 2026-11-25
07:55, all A) and its "Done either way"; the steps are M2-BUILDPLAN.md Part 9.

## 1.1.0 (LOOK Part 6d, 2027-01-01)

- `theme` is osh-storybook, "OpenSchoolhouse: Storybook", the first of the six
  styles that come with 1.4.0 (LOOK-Q24 A, Q26 B). The red theme,
  openschoolhouse, stays installed, and a site that uses it keeps it: where an
  Owner has chosen a theme, the line is offered unticked (M3 Part 8b). On a
  site older than 1.4.0 the page says the theme is not there. Nothing else
  changed.

## 1.0.0 (M2 Part 9 step 9c, 2026-11-25)

- **bundle.json:** name "OpenSchoolhouse", version 1.0.0, `theme`
  openschoolhouse (the review page says this site does not use it: M2-Q20 A,
  the theme is M3's), `roles` true (the grants both modules suggest), `content`
  one file. No `settings` and no `words`: Learning's one setting is at the
  default Danny chose, Records has none, and both kinds' words are in the
  modules (M2-Q18 A); restating them would undo a family's own words on a
  second apply.
- **content/getting-started.json:** the Course "Getting started with
  OpenSchoolhouse" (P9-Q5 A: at the top level, not in a School year; P9-Q6 A:
  how a course works, written by Claude): one unit "How a course works";
  three lessons (Lessons and their locks; Quizzes, checked and practice, which
  opens after the first; The gradebook and final grades); a quiz "Using
  OpenSchoolhouse" on the third lesson; graded work "Plan your first course",
  out of 10. 56 rows in all.
- **content/getting-started-quiz.json:** its 10 questions, in Danny's quiz
  JSON (the importer's format), four choices each, one right.

**The lesson texts describe the site as built on 2026-11-25** (quizzes one
question at a time, Finish only once every answer is right and the time has
passed, practice self-reported, the gradebook grid, final grades and credits,
Records' year summary and transcript). A change to those pages may need a
change here and a new bundle version.

**Tests upload it under throwaway ids** (tests/m2-bundle-content.php, section
BC of m2-selftest part 4): Learning as `zqbl`, Records as `zqbs`, with
hsrecords.md's rewrite applied to the content files too (`learn.add_unit`
becomes `zqbl.add_unit`, `learn_course` becomes `zqbl_course`). So nothing
in content/ may write `learn.`, `learn_`, `hsrecords.` or `hsrecords_` where
it does not mean an id.
