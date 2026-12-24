# Upgrading

Since version 1.2.0 the site installs a new version itself, when its Owner clicks one button: see [Updates](help:updates). This page shows how to do it by hand, which is needed only to move a site on 1.0.0 or 1.1.0 to the newest version (once), or when the Updates page says the site cannot install a version by itself.

This page shows how to move the site to a new version of BlueFusionMetrics by hand. Nothing you made in the site is lost: you copy your own {=files} into the new version, and the site then updates its database (where everything the site stores is kept) without emptying it. Plan on about 45 minutes, at a quiet time.

Modules, the add-ons that give the site extra pages, are updated separately, inside the site (see [Modules](help:modules)).

## Before you start

1. **Get the new version and read its notes.** The versions are on GitHub's page https://github.com/DannyCarlton/BlueFusionMetrics/releases (the newest is at the top). Each says what changed, and has the zip and a second {=file} of the same name ending .sha256, its fingerprint: a technical helper can check that the zip is the one published (see the last part of this page). The notes are also in the {=file} CHANGELOG.md inside the zip. To read CHANGELOG.md, double-click the zip on your computer to open it, then open the {=folder} inside and double-click CHANGELOG.md. If it says a step is needed beyond this page, ask a technical helper.
2. **Make a backup**, a saved copy of the database and of the bfm {=folder}, as [Backups](help:backups) shows. You need both to go back if something goes wrong.
3. **Pick a quiet time.** For a few minutes in the middle, the site may show an error.
4. **Make sure no update is running.** If the site says **This site is being updated**, or the bfm {=folder} holds a {=folder} named updating, wait until the site opens again (see [Updates](help:updates)). Do not start while it is there.

## Step 1: Unpack the new version beside the old one

These steps use cPanel, the most common control panel (the page where you manage your website).

1. In the control panel, open the **{=File} Manager** and go to your home {=folder}, where the bfm {=folder} is. If it opens inside public_html instead, click the house icon at the top left.
2. Click **Upload**, choose the new zip {=file}, and wait until it is done. Back in the {=File} Manager, click **Reload**.
3. Select the new zip {=file}, click **Extract**, then **Extract {=Files}**, then **Close** and **Reload**. A new {=folder} appears, such as bluefusionmetrics-1.2.1. Rename it to bfm-new (select it, click **Rename**).

## Step 2: Copy your own {=files} into the new version

The bfm {=folder} holds a few things that are yours: the settings {=file}, everything people uploaded, and any modules. Copy each into bfm-new, replacing what is there. To copy, select it, click **Copy**, and type the place it should go.

1. In bfm/config, copy config.php (the settings {=file}) and installed.lock to /bfm-new/config.
2. In bfm, copy the storage {=folder} to /bfm-new. If it asks, let it replace the empty storage {=folder} there.
3. If you have added modules: in bfm/modules, copy each {=folder} that is not already in bfm-new/modules to /bfm-new/modules; then in bfm/public/modules, copy each {=folder} that is not already in bfm-new/public/modules to /bfm-new/public/modules.
4. If someone added a theme by hand (a look for the site), copy its {=folders} from bfm/themes and bfm/public/themes the same way.
5. In bfm-new/public, delete install.php.

## Step 3: Swap the old and new versions

1. Rename bfm to bfm-old.
2. Rename bfm-new to bfm.

Your site's address now opens the new version. From here until step 4 is done, pages may show an error.

## Step 4: Update the database

The new version may need changes in the database. You start them once, using the **Cron Jobs** page (a timer your host offers):

1. Go back to the control panel's main page (the browser tab you started from). Under **Advanced**, click **Cron Jobs**. At the top, under **Cron Email**, check that the address is yours: the timer's report is sent there.
2. Under **Add New Cron Job**, choose **Once Per Minute** in **Common Settings**. In **Command**, type php, a space, your home directory (shown on the right of the control panel's main page, under **General Information**), and /bfm/bin/migrate.php. For example:

> php /home/yourname/bfm/bin/migrate.php

3. Click **Add New Cron Job**. Wait two minutes, then look in your email for the report. It should end with **Done.** or say **Nothing to migrate.** (both mean the database is up to date).
4. Back on **Cron Jobs**, find that line under **Current Cron Jobs** and click **Delete**. (It is harmless if it ran more than once.)

The report's php: line names the version of PHP, the language the site is written in, that the timer used. A host can run a different version on the timer than on your site. If the report shows an error about PHP, or names a version older than 8.1, delete the cron job and ask the help desk: "My cron job runs php /home/yourname/bfm/bin/migrate.php. What should I write instead of php so it uses the same PHP version as my site?"

If the report shows anything else, such as an error, do not delete bfm-old. Follow **Going back** below, so your site works again on the old version, and send the report to your technical helper, or to your host's help desk if you have no helper. Try the upgrade again once they say what to change.

## Step 5: Check the site

1. Open the site and log in.
2. Click **Access** > **Modules**. A module that needs its own update says so, with a link beside it (such as **Update its tables**). Click it and confirm with your password. Until then that module shows nothing.
3. If the new version's notes say the search list must be rebuilt, click **Access** > **Search**, then **Rebuild the search list** (see [Search settings](help:settings-search)).
4. Look through a few pages you use every day.

Keep bfm-old and your backup for a few weeks. When you are sure all is well, delete bfm-old.

## Going back

If the site moved to the new version by itself, on **Access** > **Updates**, go back there instead: see [Updates](help:updates). The steps below are for a version put in by hand.

Database changes cannot be undone, so going back needs the backup. Rename bfm to bfm-new and bfm-old to bfm, then put back the database from the backup you made before you started: on [Backups](help:backups), do only the step that restores the database, not the home directory one. Anything done in the site since the backup is lost.

## For a technical helper

- Read the new version's README.md and INSTALL.md: requirements (PHP, MariaDB) may have changed.
- Unpack beside the old package; copy config/config.php, config/installed.lock, storage (unless config.php keeps uploads elsewhere), each module's {=folder} in modules and public/modules, and any theme added by hand in themes and public/themes. Delete public/install.php. Swap by renaming, so the web server's settings need no change. Where PHP's opcache never revalidates, restart PHP after the swap.
- From the package's {=folder}, as the web server's user: php bin/migrate.php. It names the database server and PHP, lists each change (**migrated** and its name) and ends **Done.** with the count, or **Nothing to migrate.** A failing change stops it with the reason; fix it and run it again. Then php bin/migrate.php --status: no line may say **PENDING**.
- If the version's notes ask for it, rebuild the search list: php bin/search-reindex.php (or see [Search settings](help:settings-search)).
- Check the zip before unpacking: its SHA-256 (sha256sum on Linux, Get-FileHash in Windows PowerShell, shasum -a 256 on a Mac) must be the hexadecimal in the .sha256 {=file} published beside it on GitHub's releases page. Get both from there, never from a copy someone sends.
- From 1.2.0 on, the site can do all of this itself (see [Updates](help:updates)); where one user owns the package and the site runs as that user, php bin/update.php --install does it from the package's {=folder}, as that user (never as root). An upgrade by hand stays possible: copy everything above, but never a {=folder} named updating (an update under way; finish it first with php bin/update.php --continue). storage/updates holds the updater's own backups and may come along with storage.
- The web installer does not upgrade: once installed, it stays locked. Migrations go one way only; going back is the old package and the database backup.
