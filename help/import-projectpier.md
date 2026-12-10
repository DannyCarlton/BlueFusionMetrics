# Importing from ProjectPier

This page is only for you if your group used ProjectPier before, an older program for running {projects} on a website. BlueFusionMetrics can bring that work across: the people, the {projects}, the tasks and milestones, the messages and {comments}, and the uploaded {=files}. Nothing in ProjectPier is changed or deleted.

## What you will need

The import is not done from a page in the site. It is run by a technical helper on your host (someone who is used to typing commands on a web server, the computer at your host where the site runs). Give them this page; everything they need is in its last part. What you do:

1. **Make a backup** of this site first (see [Backups](help:backups)). The import adds a lot, and cannot be undone in one step.
2. **Tell your helper your own ProjectPier login name**, if you used ProjectPier yourself. The import then treats that ProjectPier user as you: you join each of their {projects}, and everything they wrote shows in your name.
3. **Read the trial report with your helper.** The import runs a trial first, which changes nothing and writes a report of what would come across and what would be left out. Look at it together before the real import.

## What comes across

- **People.** Each ProjectPier user becomes a person here. Someone whose email address matches a person already on the site is matched to them. ProjectPier's passwords cannot be carried over, so the new people have no password yet, and no email is sent to them.
- **{=Projects}**, with the same people in each, and each person's role (what they may do) worked out from what they could do in ProjectPier.
- **Milestones, task lists and tasks** become {items}, three levels deep, with their dates, who each is for, and whether it is done.
- **Messages** become {discussions}, with their {comments}.
- **{=Files}**, with every earlier version. A {=file} this site would not accept is left out and listed in the report.
- **Tags**, and the tickets, wiki pages and links some ProjectPier sites had added.

Some things have no place here, and are listed in the report instead: companies and contacts, time records, reminders, and ProjectPier's own activity record. ProjectPier's private marks are not kept: something marked private there is imported like everything else, and the report lists it. If a client was among the {members} of any {project}, ask your helper to show you that list (the {=file} private.csv in the trial report) before the import.

Nothing is sent during the import: no email, no notifications.

## Afterwards

1. **Look through the imported {projects}.** You are one of the {members} only of {projects} your own ProjectPier user was in. To open any of the others, go to **Access** > **All {projects}** and join it (see [Every {project}](help:every-project)).
2. **Let people in.** On **Access** > **People**, each person the import made says **Invited, not yet joined**. When you are ready, open each person's page and, under **Logging in**, click **Send again** to email them an invitation. That needs email set up (see [Sending mail](help:mail-setup)) and an email address for the person; for someone with no address, set a password for them on the same page instead (see [People](help:people)).
3. **Ask your helper to delete the reports** once you are done with them. They hold names, email addresses and private text.

## For a technical helper

A site moving from ProjectPier can bring its work across: its people, {=projects}, milestones, task lists and tasks, messages, {=comments}, {=files} and their revisions, tags, and the tickets, wiki pages and links of ProjectPier's plugins. The importer is a tool on the server's command line, php bin/projectpier-import.php. It reads ProjectPier's database directly and never changes it.

It runs in two steps. **--check** is a trial run: it reads everything, writes nothing to the site, and writes a report of what an import would make, what it would leave out, and why. **--import** does it, into one account, acting as that account's first Owner.

### Before you start

- **ProjectPier 0.8.6 to 0.9.0-dev**, on MySQL or MariaDB. An older version is refused, with the reason.
- **A database user that can read ProjectPier's database.** The importer has its own connection to it, so the database may be on another server this one can reach. A user that may only read (SELECT) is safest; the importer needs nothing more.
- **ProjectPier's table prefix**, as its config.php gives it (often pp_ or pp088_).
- **Where ProjectPier kept its {=files}.** If it kept them in its database, nothing more is needed. If it kept them on disk, copy its upload {=folder} to this server; the importer reads the copy.
- **The account to import into**, already made, with its first Owner. On a site with several accounts, name it with **--account=** and its number or short name.
- **The Owner's own ProjectPier login**, if the Owner was one of ProjectPier's users. Give it with **--me=** (below), so the import treats that user as the Owner.
- **A backup of this site** (see [Backups](help:backups)). The import adds to the site and cannot be undone in one step.

Run the tool from the package's {=folder}, with the same PHP the site uses.

### The settings {=file}

The importer can take each setting on the command line (**--host=**, **--port=**, **--database=**, **--user=**, **--password=**, **--prefix=**, **--upload=**), but a password typed on a command line can be seen by others on the server. Put them in a small text {=file} instead, one setting a line, outside the package's {=folder}, readable only by you:

> host = 127.0.0.1
> port = 3306
> database = projectpier
> user = pp_reader
> password = the reader's password
> prefix = pp_
> upload = /home/you/projectpier-upload

Leave out upload when ProjectPier kept its {=files} in the database. Put the password in double quotes if it holds anything but letters and digits. A setting given on the command line wins over the same setting in the {=file}.

### To run the trial

> php bin/projectpier-import.php --check --settings=/home/you/pp.ini

It prints a short summary (what would be made, how many people would be matched or made, what is left out, and which ProjectPier user is the Owner) and where its report is. It ends **STOPS THE IMPORT:** and a reason when something must be put right first.

### The Owner, in ProjectPier

The import acts as the account's first Owner. If the Owner used ProjectPier under a login of their own, add **--me=** and that login to both steps:

> php bin/projectpier-import.php --check --me=danny --settings=/home/you/pp.ini

That ProjectPier user is then the Owner here: the Owner joins each {project} they were in, with their role, everything they wrote is in the Owner's name, and no second person is made for them. Give the same --me to --import; an import with a different one, or none, is refused. A login no ProjectPier user has stops the import, and the message lists the logins there are.

Without --me, a ProjectPier user is the Owner only when their email address is the Owner's here.

The report is a {=folder}, storage/imports/projectpier- followed by the time (in UTC), holding:

- **report.md**: whether the import can go ahead, what needs a look, what would be made, and every ProjectPier table read;
- a CSV {=file} for each list, opening in any spreadsheet: people.csv (each ProjectPier user, matched or to be made), roles.csv (each membership and the role it would get), made.csv, left-out.csv (with why), orphans.csv (rows pointing at something not there), dates.csv, private.csv, text.csv, shortened.csv, refused.csv, and the things that are not imported (below);
- **refused**: a {=folder} holding the content of each {=file} version this site's upload checks would refuse;
- **check.json**: the record the import looks for.

Read report.md, and the CSVs it points to under **Needs a look**. Put right in ProjectPier, or here, whatever you want different, and run --check again: each run writes a new report.

### To import

> php bin/projectpier-import.php --import --me=danny --settings=/home/you/pp.ini

It refuses, and writes nothing, unless:

- a --check of the same database and prefix, for the same account, with the same --me (or none), ran within the last day, and nothing in it stopped the import;
- ProjectPier's database has not changed since that check;
- this site's people have not changed in a way that alters the plan;
- no {projects} from an earlier import of the same database and prefix are still in the account (in the bin too).

It makes the people first, all together. Then it makes one {project} at a time, with everything in it; if anything in one {project} fails, that whole {project} is undone and named, and the run goes on with the next. At the end it builds the account's search list again, so everything imported can be searched for at once.

It prints a summary: the people made and matched, the {projects} made (and any not made, with why), the {items}, {discussions}, {comments}, tags, {folders}, {files} and versions made, and the search list. The same summary opens import.md, in a {=folder} beside the report whose name ends -import, with made.csv (everything made, with its number here) and not-made.csv.

### What comes across

- **People**: the ProjectPier user named with --me is you. Someone whose email address matches a person already in the account joins as they are. Everyone else is made as an invited person, with a login name built from their ProjectPier user name and this site's address, and no password; no invitation is sent. A ProjectPier administrator gets the site role **Admin**; everyone else **{=Member}**. ProjectPier's passwords cannot be carried over.
- **{=Projects}**: ProjectPier's {=projects} become {projects} here, with their dates, and done if they were completed. One inside another stays inside it. A name holding :: is a path: Fiction::Sci Fi::The Talisman becomes The Talisman inside Sci Fi inside Fiction, the {projects} above it made once, with no {members} of their own.
- **{=Members}**: each {project} gets exactly its ProjectPier {=members}, each with a role from their ProjectPier permissions: managing milestones, tasks, messages or the {=project} gives Lead; any other managing, or uploading, Contributor; any other permission Commenter; none Viewer. Here, any {project} inside another takes in the {members} above it, so anyone above who was not in it in ProjectPier is kept out of it.
- **Milestones, task lists and tasks**: three levels of {items}, with their dates, who each is for, and done with its date. Task lists with no milestone go under one more {item}, named Without a milestone.
- **Messages**: {discussions}, the message as the opening post.
- **{=Comments}**: on the {items}, {discussions} and {files} they were on, oldest first, with their writer and date. An anonymous {=comment} is written in the Owner's name, starting with the name its writer gave.
- **{=Files}**: in their {=folders}, each revision a version, with who uploaded it and when. Each is checked as an upload to this site is; a version the site refuses is left out and kept in the report's refused {=folder}. Where a {=file} was attached to a message or task, a line at the end of the {discussion} or {item} links to it.
- **Tags**: on the {items}, {discussions} and {files} they were on. ProjectPier's Important mark becomes the tag Important.
- **Tickets** (plugin): {items} under one {item} named Tickets in each {project} that had any, with their type, priority, state and category in the notes; each change one {comment}.
- **Wiki pages** (plugin): Markdown {=files} in a {=folder} named Wiki, each revision a version.
- **Links** (plugin): one {discussion} named Links in each {project} that had any, one {comment} for each link.

ProjectPier's private marks are not kept: what was marked private is imported like the rest, and private.csv lists it. Check that list before the import if a client is among the {members}.

Nothing is sent: no mail, no notifications, and nobody follows anything. The Site log gets one line for each {project} imported and each person made, in the Owner's name.

### Only in the report

These have no place in this site, so they are written to the check's report and not imported: companies (companies.csv), contacts (contacts.csv), ProjectPier's own activity log (log.csv), time records (time.csv), reminders, forms, subscriptions, text pinned to {=project} pages, and people's chat addresses.

### If some {projects} were not made

The summary and import.md name each, with why, and the tool ends with a fault. Put the cause right. Then the Owner, inside the site, puts the {projects} that were made into the bin and empties it (see [Deleting, and deleting for good](help:delete)); after that, run --check and --import again. People made the first time are found again, not made twice.

If the summary says **SEARCH NOT BUILT**, everything was imported but cannot be searched for yet: run **php bin/search-reindex.php** with the **--account=** it names.

### Limits

- One import of each ProjectPier database into an account. Changes made in ProjectPier after the import are not carried across later.
- There is no page for the import in the site: it needs the server's command line.
- ProjectPier versions before 0.8.6 are not read.
- A second ProjectPier database imported into the same account finds the people already here by email address only: anyone with no address there is made again.
