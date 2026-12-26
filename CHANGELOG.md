# Changes

## 1.3.1 (December 2026)

Small fixes only. The database does not change.

**Fixed**
- Check now, on the Updates page, waits up to twenty seconds for a slow answer. While it waits, the page shows that it is
  working, and after ten seconds it says that this is taking longer than usual. Before, it could give up after six
  seconds, with no sign that it was still trying.
- On a server whose PHP lacks the curl extension, a slow answer was called a problem with trusted certificates. The page
  now says that the server took too long to answer.
- The one-file setup waits longer for a slow answer, too.

## 1.3.0 (December 2026)

Mostly for new sites: installing BlueFusionMetrics is now much shorter. A site that runs already gains little, and can
take this version at any time. The database does not change.

**New**
- The one-file setup, from https://bluefusionmetrics.com/setup: put one small file on your website and open it. It
  fetches the newest version, checks that it is the real one, puts everything in its place, deletes itself and opens
  the installer. No zip to unpack, no folders to move, no code to copy.
- https://bluefusionmetrics.com/install asks what you have (a website, nothing yet, an invitation, a server of your own)
  and shows only the steps for that. The way by hand is there too, with a picture for each step.
- The installer shows how to make the database, in the words of your own control panel where it can tell which one that
  is. The details most people never change are under More settings.
- If you stop in the middle of installing, you can go on within a day, in the same browser, without the token.

**Fixed**
- "Forbidden" on every page of a site put in by hand, where the address opens the public folder inside bfm and the host
  runs Apache as cPanel does. Such a site cannot fetch this version by itself: put it in by hand, as the Help page
  Upgrading shows.
- The installer now says so when the server does not read the site's .htaccess files. Before, installing went
  through to the end, and then every page but the first was missing.
- The installer's token could be read by others on the same server for an instant while it was being written.
- The installer's Requirements page says in plain words what each warning means, and warns about a version of PHP from
  the day its makers stop looking after it.

## 1.2.1 (December 2026)

Small fixes only. The database does not change.

**Fixed**
- Looking for updates on a Windows server whose PHP settings name no list of trusted certificates: the site now uses
  Windows' own list. Before, it said it could not make sure it was really talking to bluefusionmetrics.com.
- Looking for updates on a server with a name server (DNS) that never answers: it no longer takes too long.
- A site with either problem cannot fetch this version by itself: put it in by hand, as the Help page Upgrading shows.
- The Help page Installing left out one step: confirm your contact email, or the site cannot send you the link for a
  forgotten password. If yours says Not confirmed, click your name in the top bar, then Contact address.

## 1.2.0 (December 2026)

From this version on, the site installs new versions itself. Moving from 1.0.0 or 1.1.0 to 1.2.0 is done by hand this
once: follow the Help page Upgrading. From 1.1.0 the database does not change; from 1.0.0 it does (see 1.1.0).

**New**
- The site finds new versions by itself: once a day it asks bluefusionmetrics.com, sending nothing about the site or its
  people, and a box on the Projects page tells the Owner. It can be switched off.
- Access > Updates, for the Owner: what changed in the new version, and Install with the Owner's own password. The site
  closes for a few minutes, backs up its database and every file it replaces, puts the new version in and tries it. If
  the new version does not start, everything is put back by itself. Every release is signed, and a site takes nothing
  that is not.
- Going back to the version before, on the same page, while the backup the last update made is there. Everything added
  or changed since that update is lost, and everyone is logged out; the page says so first.
- Small fixes by themselves (off to start): a version where only the last number goes up, such as 1.2.1, installs itself
  at night, and each Owner gets an email afterwards. A bigger version always waits for the Owner.
- bin/update.php does the same from the command line, as the user that owns the site's files (never as root), and
  finishes an update that was cut off. A server where the site may not change its own files is upgraded by hand.
- The Help page Updates; Upgrading, Backups, INSTALL.md and the AI helper files say what changed.

## 1.1.0 (December 2026)

Updating from 1.0.0 changes the database: follow the Help page Upgrading (its step 4 does it). Nothing else is needed.

**New**
- A first tour of the site, on its real pages: a circle shows each button to click, and a box beside it says what to do. It
  asks what the site is for (school, home, work or your own) and fills in matching names. Anyone who may start projects
  gets the full tour; everyone else gets a short one that changes nothing. The Projects page offers it to each person until
  they take it or click No thanks, and Help has it at any time.
- Pages with nothing in them yet say what to do next: a large Start your first project button, and a plain line on each
  empty list. Someone who may not add anything is told who can.

**Changed**
- A site's home page, before logging in, is a plain welcome with a Log in button.
- The time zone list, in the installer and in Settings: clicking a zone (or pressing Enter on it) closes the list and shows
  the choice, and "Use it" always offers the browser's own zone.

**Fixed**
- Access > People > Add a person: the first Site roles tick box is beside its name again.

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
