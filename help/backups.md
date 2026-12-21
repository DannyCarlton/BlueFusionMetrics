# Backups

This page shows how to keep a backup, a saved copy of everything in the site, so you can get it all back if something goes wrong: a mistake, a broken upgrade, or a problem at your host. The site makes a backup by itself only just before it installs a new version (see [Updates](help:updates)), and keeps it on the same server, the computer at your host where the site runs, so it is lost with it. Your own backups are still worth setting up before anyone starts relying on the site.

## What a backup must hold

The site keeps its things in two places, and a backup needs both, saved at about the same time:

- **The database**, the set of tables where the site keeps people, {projects}, {items}, settings and everything else typed into it.
- **The bfm {=folder}** on your host, which holds every uploaded {=file}, config.php, the site's settings {=file}, and any modules (add-ons) or themes (looks) added to it.

## First, ask your host

Many hosts already keep copies of your whole hosting space every day. Ask your host's help desk: "Do you keep daily backups of my {=files} and databases, for how many days, and how do I restore one?" Even if they do, keep your own copy now and then (below): a host's backup is no help if you lose the hosting account itself.

## Making a backup yourself (cPanel)

These steps use cPanel, the most common control panel (the page where you manage your website).

1. Log in to the control panel. Under **{=Files}**, click **Backup**.
2. Under **Download a MySQL Database Backup** (MySQL is the family of databases yours belongs to), click the name of the site's database: the one you made when installing, such as yourname_bfm. Your browser saves a {=file} ending in .sql.gz.
3. Under **Download a Home Directory Backup**, click **Home Directory**. Your browser saves a larger {=file} ending in .tar.gz, holding everything in your hosting space, the bfm {=folder} included. It may take a few minutes.
4. Keep both {=files} together, in a {=folder} named with today's date, such as backup 2026-12-08.
5. Keep a second copy away from your computer: on a USB stick, or in an online storage service you trust.

**How often:** every week for a family's site, every day for a busy one. Keep the last few, not just the newest.

The backup holds every password the site keeps and every {=file} people uploaded. Keep it as safe as you would keep the site itself.

## Getting a backup back

Restoring replaces what is on the site now with the copy, so anything done since the backup is lost. If you can, ask a technical helper or your host's help desk to do it with you.

1. Under **{=Files}**, click **Backup**.
2. Under **Restore a MySQL Database Backup**, click **Choose {=File}**, pick the .sql.gz {=file} from the backup, and click **Upload**. This replaces the whole of the site's database with the copy.
3. Put back the bfm {=folder}: under **Restore a Home Directory Backup**, choose the .tar.gz {=file} and click **Upload**. Careful: this puts back your whole hosting space as it was on the day of the backup, including any other website (such as a blog) and the email kept in your mailboxes there. Anything changed in them since that day is lost. If you only need the site, ask a technical helper or your host's help desk to put back just the bfm {=folder}.
4. Open the site and log in. Look through a few pages and {=files} you know well.

Everyone's logins work as before, and the links in email already sent keep working.

## For a technical helper

- Back up both, close together (the database's rows name the uploaded {=files}): the database, every table, and the package's {=folder}.
- The database: mysqldump --single-transaction --no-tablespaces -u bfm -p bluefusionmetrics > bfm-backup.sql (the user and database from config.php). Every table is InnoDB, so --single-transaction gives a consistent copy while the site is in use. A control panel backup or phpMyAdmin's Export does the same.
- The package: config/config.php (the database details and the two keys the site must keep; see [config.php](help:config)); storage (uploads in storage/{=files} unless config.php keeps them elsewhere, and backups of removed modules in storage/modules-removed; storage/cache can be left out); modules and public/modules; any theme added by hand in themes and public/themes.
- Restore: the package back (or the same version unpacked and those {=folders} copied in); an empty database loaded with mysql -u bfm -p bluefusionmetrics < bfm-backup.sql; config.php's **db** part naming it. Then, from the package's {=folder}: php bin/file-check.php (changes nothing; reports an uploaded {=file} missing, changed, or on disk with no row; ends **Everything agrees.**) and php bin/migrate.php --status (no **PENDING**; if one, the package is newer than the database: php bin/migrate.php, see [Upgrading](help:upgrading)).
- With the same config.php, logins and the **Stop these emails** links already sent keep working.
- storage/updates holds the backups the updater made before each of its last two updates (each a db {=folder} of numbered .sql.gz {=files}, plain SQL, and the {=files} it replaced; see [Updates](help:updates)). They can be left out of your own backups.
- **Download its data** on **Access** > **Modules** saves one module's rows as CSV {=files} for reading elsewhere; it cannot be loaded back, so it is not a backup.
