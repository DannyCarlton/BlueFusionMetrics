# Updates

Now and then a new version of BlueFusionMetrics comes out, with fixes and new things. The site finds out about a new version by itself, and installs it when you click one button. This page explains **Access** > **Updates**, where that happens. Only the site's Owner sees it, and not while acting for someone. (An installation set up by a technical helper to run several separate sites, called accounts, shows it only to the first account's Owner. An ordinary site has one account: you can ignore this.)

A site on version 1.0.0 or 1.1.0 cannot do this yet: it moves to the newest version by hand, once, as [Upgrading](help:upgrading) shows. From 1.2.0 on, this page does the work.

## How you hear about a new version

Once a day the site asks bluefusionmetrics.com whether there is a newer version. It sends nothing about the site or the people in it. When there is one, a box at the top of the {Projects} page says, for example, **BlueFusionMetrics 1.2.1 is ready.** Click **See what is new** to open the Updates page. Only the Owner sees the box.

To ask at once, click **Check now** on the Updates page. The answer usually comes in a second or two. After ten seconds the page says **This is taking longer than usual**, and the site goes on trying for ten more.

## What the Updates page shows

- **This site runs**: the version you have. **The newest version** beside it means nothing newer is known.
- **Last looked**: when the site last asked. If it could not ask, a yellow box says why, and when it last worked. It tries again by itself, so one such box is nothing to worry about. If it stays for days, show it to your technical helper.
- When there is a newer version: its number, the day it came out, **What changed**, and whether this site can take it. **A small update: fixes only.** means only the last number went up, such as 1.2.1 after 1.2.0.

## To install a new version

The site is closed to everyone while it runs, usually for a few minutes. Pick a time when nobody needs it.

1. Click **Access** > **Updates** (or **See what is new** on the {Projects} page).
2. Read **What changed**.
3. If a yellow box says **Someone changed these {=files} on this server.** (the server is the computer at your host where the site runs), read the list. These are the site's own {=files} that someone changed by hand. The new version replaces them, and the changed ones are kept in the backup. If you do not know who changed them or why, ask your technical helper before going on.
4. Under **Install it**, type **Your own current password** and click **Install** and the version's number.
5. A page shows each step as it runs, with a tick when it is done: **Closing the site to everyone else**, **Downloading the new version**, **Checking it and unpacking it**, **Backing up the database** (the place where the site keeps everything it stores), **Backing up the {=files} that will change**, **Putting the new {=files} in**, **Bringing the database up to date**, **Trying the new version**, and **Opening the site**. A small ring turns beside the step it is on, the time so far is counted under the list, and some steps show how far they are, such as 40%. Leave the page open until the site opens again.

When it is done, the Updates page says, for example, **Updated from 1.2.0 to 1.2.1**. Then click **Access** > **Modules**: a module that needs its own update says so, with a link beside it (see [Modules](help:modules)).

While it runs, anyone else who opens the site sees **This site is being updated**. Their page opens the site by itself when it is ready, and nothing they saved is lost. Something being sent at the very moment the site closes, such as a large upload, may need to be sent again.

If you close your page part way, the update still goes on: within a minute, any page someone opens on the site carries it on to the end.

## If the new version does not work

Before changing anything, the site backs up its database and every {=file} it will replace. If anything goes wrong on the way, or the new version does not start when it is tried, the site puts its old {=files} and database back by itself and opens again on the version it had. The Updates page then says in red that the version **could not be installed**, with the reason, and **The site is as it was**. Show the reason to your technical helper. Nothing is lost: the site was closed the whole time.

## When the site cannot take a new version

A yellow box under the new version says why. **This site cannot use it yet.** means something on the server must change first:

- **It needs PHP** (the language the site is written in) **or MariaDB** (the kind of database the site uses) **newer than your server has.** Your host can change that. Ask the help desk, for example: "Can you move my website to PHP 8.2 or newer?" (with the number the box names).
- **From an old version, upgrade by hand once.** Follow [Upgrading](help:upgrading).

**This site cannot install it by itself.** means the site could run it, but cannot put it in itself. The box says why; the commonest reasons:

- **The site may not change its own {=files} on this server.** Some technical helpers set a server up that way on purpose, because it is safer. Then your technical helper installs each new version: the box names the command they use.
- **There is not enough room on the server.** Ask your host for more space, or delete {=files} you no longer need, then look again.
- **The new version cannot be downloaded.** Your host blocks the site from opening other web addresses. Ask them to allow it, or upgrade by hand.

In every case, [Upgrading](help:upgrading) shows how to move to the new version by hand instead.

## Going back to the version before

If a new version works but does not suit you (something you rely on is gone, or works differently), the site can go back to the version it ran before. This is possible only from the newest update, and only while the backup that update made is still there. The Updates page then has a part headed **Going back to** and the old version's number.

**Careful:** going back puts the database back as it was just before the update. **Everything added or changed on the site since then is lost**, on every page and for everyone. **Everyone is logged out**, you too, so that a login ended since the update, or a person removed since, cannot come back with it. Each person logs in again afterwards.

1. Click **Access** > **Updates**.
2. Under **Going back to**, read the warning.
3. Type **Your own current password** and click **Go back to** and the version's number.
4. A page shows each step, as when installing. Leave it open until the site opens again.

The Updates page then says, for example, **Went back from 1.2.1 to 1.2.0**. What the database held just before going back is kept on the server, so a technical helper can find something in it later; no page in the site can bring it back.

If a module was updated after that update, it keeps its newer version, which may not work with the older database. The Modules page then leaves it switched off and says why (see [Modules](help:modules)).

## Small fixes by themselves

Under **Looking for updates**, tick **Install small fixes by themselves** and click **Save**. It is off to start.

- Only a small fix installs by itself: a version where only the last number goes up, such as 1.2.1 after 1.2.0. A bigger version, such as 1.3.0, always waits for you.
- Only at night, between 1 and 5 in the morning by the site's time zone (set on **Access** > **General**; see [Settings](help:settings)).
- It works as clicking **Install** does: a backup first, the site closed for a few minutes, and everything put back if the new version does not work.
- Afterwards, each Owner with a confirmed email address gets an email saying whether it worked, and why not if it did not.
- It does not install by itself, and emails the Owners once instead, when this site's PHP or MariaDB cannot run it, when the site cannot change its own {=files}, or when someone changed some of them by hand (you should see that list first). Install it from the Updates page then.
- A version that could not be installed here, or one the site went back from, is never tried again by itself: it waits for you.
- It works only while **Look for a new version once a day** is ticked.

At night, nobody is on the site to carry the update along. If your site uses the timer at your host (see [BFM Cron](help:cron)), it runs straight through. If it does not, an update that starts at night finishes when the first person opens the site in the morning: they see **This site is being updated** for a few minutes.

## Switching it off

Untick **Look for a new version once a day** and click **Save**. The site then never asks, and nothing installs by itself; you hear of new versions only from bluefusionmetrics.com. Ticking it again starts the daily look again.

## How the site knows a new version is real

Each version is signed by the maker of BlueFusionMetrics with a secret key only he holds, much as a letter is sealed. The site checks the seal, and refuses anything without it, even from the place where the versions are kept. It downloads only from bluefusionmetrics.com and GitHub, the website where the versions are kept, over secure connections.

## If the site seems stuck

If the site has said **This site is being updated** for more than half an hour, open any page of the site and wait two minutes: an open page carries the update along. If it still says so, ask your technical helper, and show them the part of this page for a technical helper.

## Good to know

- The site keeps the backups of its last two updates on the server, in its storage {=folder}. They are not a replacement for your own backups (see [Backups](help:backups)): they are on the same server, and are lost with it.
- Modules, such as Learning and Homeschool Records, are not updated on this page: see [Modules](help:modules).
- An update never touches config.php, the site's settings {=file}, or anything people uploaded, the modules, or a look added to the site.
- The [Site log](help:site-log) has a line when an update begins, naming who began it (**The nightly update** for a small fix at night). Going back leaves no line, because the log goes back too.

## For a technical helper

- **Where it looks:** https://bluefusionmetrics.com/download/update/ answers 302 to the newest GitHub release's update.json. The notice is signed (RSA 3072, SHA-256) over the line "bluefusionmetrics update 1" and the text; core/Update/release-keys.php holds the two public keys (an everyday one and a spare). A notice is refused unless signed by one of them, naming a newer version, and pointing at BlueFusionMetrics's own GitHub release of that version; the site keeps the highest version it has seen, so an older notice never hides a newer one; the zip's SHA-256 and size are checked against it. The "updates" job runs hourly in the site's background work and looks when the last look is a day old (six hours after a failed one). Requests go over https only, certificates checked, only to bluefusionmetrics.com, github.com and GitHub's download servers (the zip itself only from GitHub), naming itself BlueFusionMetrics and sending nothing else; by curl when PHP has it (on Windows with Windows' own list of trusted certificates as well as any php.ini names), else PHP's own streams (allow_url_fopen).
- **What it needs:** the web server's user able to write every {=file} the package ships (core/{=files}.json lists them, with their SHA-256), as on shared hosting where the site runs as the account's user. A server set up as INSTALL.md says, the package owned by another user, cannot, and is upgraded by hand ([Upgrading](help:upgrading)). Nothing of the updater runs as root: bin/update.php refuses it, and so does an update's step under a cron run as root, since root would run PHP the web server's user may change. Where one user owns the package and the site runs as that user, from the package's {=folder}, as that user and with the PHP the site uses, php bin/update.php says what there is; --install installs it (you type its number); --back goes back (the same, and everyone is logged out); --continue carries on an update that was begun. A Git working {=folder} is refused (Git updates it), and so is a copy without core/{=files}.json (1.0.0 and 1.1.0: [Upgrading](help:upgrading) once). Room: about nine times the zip, plus the database, plus 20 MB.
- **How it runs:** the steps are wait, download, unpack, database, keep, swap, migrate, trial, finish; after a failure, backfiles, backdata, finish. updating/ beside core holds run.php, a copy of the updater's own classes, journal.json (the step reached), update.zip and new/. While updating/run.php exists the site is closed: public/index.php looks for it before anything else (503 to everyone but whoever began it), and core/bootstrap.php refuses every command (exit 75) except what bin/cron.php's first lines and bin/update.php do. Each step can be done twice; a step cut off is tried again with less time, and five tries at one place fail the update, which then puts everything back. The trial loads the new public/index.php in the same process and asks it for /login: it must load, reach the database and draw the page.
- **Stuck:** php bin/update.php --continue carries an update to its end, new or old. Deleting the {=folder} updating opens the site as it stands: do that only if --continue cannot, and first read updating/journal.json; from the swap step on, put the backup's {=files} back first (below).
- **The backups:** storage/updates/<UTC time>-<from>-to-<to>-<hex>/, the last two kept: db/ (backup.json, 0000-tables.sql.gz with DROP and CREATE, then NNNN-rows.sql.gz of about 2 MB of SQL each; read them in by number with the mysql client or phpMyAdmin; only the site's own tables, core's and m_<module>_, are dropped), {=files}/ (each replaced {=file}, at its own path) and plan.json. Every part is checked against its SHA-256 before going back. storage/updates/last.json says how the last one ended; auto.json what the nightly job has told the Owners.
- **Never touched:** config/config.php, storage (but storage/updates), modules, public/modules, themes the package does not ship. A shipped {=file} removed on purpose (public/install.php, extras) stays removed. A shipped {=file} changed by hand is listed on the page, replaced, and kept in the backup.
- **The switches** are the first account's settings updates.check (on to start) and updates.auto (off to start); each change is in the Site log.
- **At night:** bin/cron.php's first lines, before core/bootstrap.php, move a nightly update on a step a minute; so does a page's BFM Cron call (/cron/run, answered 204) and anyone's waiting page. An update an Owner began in a browser is moved on by those after 45 seconds without movement.
