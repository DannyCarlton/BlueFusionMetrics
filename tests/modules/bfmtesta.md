# bfmtesta — the test module that uses everything (M1 Part 18 step 28b)

Kept beside the folder, not in it: a module folder holds only the file kinds
P-4 A allows, and .md is not one. Never shipped: Stage E2's release gate must
refuse every path under tests/ (P18-Q2 A). Used by m1-selftest section BH
(tests/m1-test-modules.php), by m1-pages-check (28c) and by the browser check
(29a). bfmtest0 stays as it is for section PD (P18-Q1 A).

What it holds, so that one module proves the whole system at once:

- **module.json:** a setting (`bfmtesta_greeting`, default `Hello <there>`
  so escaping shows); three project permissions and one site permission, each
  suggesting roles; a kind `bfmtesta_course` with its own word for member;
  six pages (a site page, five project pages: one with a tab, one with a row
  and `after_remove`, one per behavior page); five tables; nine log lines (one
  with a feed); one notify kind.
- **install.cbs:** `note` (takes search, comments, tags and files),
  `question`, `choice` (the right-answer flag for `check`), `answer` (owned,
  with "see all"), `attempt` (filled by the reaction, emptied by the clean-up).
- **actions.cbs:** an action of each kind on `note` (add, change, set,
  remove); adds for questions and choices; `report` and `pick`, each a form
  beside its question (`pick` lists only that question's choices, `matching`);
  `start_attempt`, run by the reaction `{on core.member.added}`; a
  `{cleanup attempt older 30 days}`.
- **plugin.cbs:** something at each of the eight named points, a `{data}` with
  `load project`, `$setting`, `$words`.
- **pages/:** `board` (site), `notes` (list and the add form, its tab), `note/#`
  (the row: change, set, remove forms, comments, tags, files), `setup`
  (questions and choices), `drill` (reveal, step, requeue, post), `quiz/#`
  (step, post, check).
- **mail/note.cbs:** a mail page (checked at upload; nothing sends module mail
  yet).

The address of every page starts /bfmtesta (site) or /projects/<n>/bfmtesta
(project).
