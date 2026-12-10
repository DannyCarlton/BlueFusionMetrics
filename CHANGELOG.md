# Changes

## 1.0.0 (December 2026)

The first release. Everything below is new.

**The site**
- Projects inside projects, each with its own members and their roles; archived projects; a bin for anything removed, with
  restore and a date when it goes for good.
- Items in up to three levels, with due dates, people responsible, notes, and "done"; several added at once; moved and
  copied between projects.
- Comments on items, discussions, files and module rows, with earlier versions kept; @mentions; discussions.
- Files and folders, each file keeping every version; the upload checks (the file's real kind, pictures redrawn, their
  location removed); links to share one file with someone who has no login.
- Tags, notifications (on the site and by mail, now or as a summary), each project's activity, and search.
- People: invitations, logins with a password or a passkey, password reset, changing one's own email with an undo, notices
  when a login's security changes, and acting for someone else.
- Roles and permissions: starting roles, roles of the site's own, limits, and a page saying why a person can or cannot do
  something.
- The site's words: an account can call its projects courses, its items tasks, and so on, and every page follows.
- The look: light, dark or the device's own; a theme, a logo and an accent color chosen on the Look tab; pages that work on a
  phone; printing.
- Help on every page, for each kind of reader.

**Modules**
- A module adds tables, pages and forms without changing the site's core, written in the CodeBase Engine's sheets, and is
  checked when it is uploaded. A bundle adds several modules, a look and starting content in one upload.
- Learning 1.0.0: courses, units and lessons, lessons that open in order, mastery quizzes and practice, importing questions
  (JSON, CSV, Moodle GIFT and XML), graded work and a gradebook.
- Homeschool Records 1.0.0: school years, each child's days and hours by course, totals, a year summary and a transcript.
- OpenSchoolhouse 1.0.0: Learning, Homeschool Records, their look and a sample course in one bundle (extras/).

**Running the server**
- An installer in the browser; the database's character set and sort order chosen for you.
- Command-line tools for database changes, BFM Cron, passwords, people, roles, the bins, file checks, search and a check of
  a theme's or module's templates.
- bin/projectpier-import.php: brings a ProjectPier 0.8.6 to 0.9.0-dev site across, with a trial run and a report first.

**Tested on:** PHP 8.1 and 8.5; MariaDB 10.11; Apache on Windows and on Linux with PHP-FPM. **Not tested:** MySQL; a public
server's mail, uploads from a phone, and passkeys on a real https address.
