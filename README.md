# BlueFusionMetrics

BlueFusionMetrics is a website you put on your own web hosting to keep a group's work in one place: what needs doing, who is doing it and by when, with the conversations and files that go with it. A family can run its homeschool on it, a team its projects, a club its plans.

**Download:** https://bluefusionmetrics.com/download (the same releases are on the GitHub repository's Releases page).

**Not technical?** Start with [Start here: putting the site on the web](help/install-start.md). For most people the setup at https://bluefusionmetrics.com/setup does it: one small file, uploaded to a website and opened in a browser. The guide also has the way by hand, one click at a time, and marks the few steps to hand to a technical helper. To have a chat assistant (ChatGPT, Claude, Gemini) walk you through it, give it extras/ai-help/SETUP-HELPER.md from the release zip (install-start's "Getting help from an AI assistant" says, click by click, how to find it and attach it); a technical helper's AI tool takes extras/ai-help/AGENTS.md. The rest of this page is for that helper.

BlueFusionMetrics is open-source project management you run on your own server: projects with items, sub-items and due dates, comments, discussions, files and folders, tags, notifications, activity and search, for a team, a family or a school. It replaces the abandoned ProjectPier, and works more like Basecamp.

Modules add to the site without changing its core: Learning (courses, lessons, quizzes and a gradebook) and Homeschool Records (school years, days, hours and a transcript), which together make OpenSchoolhouse. The OpenSchoolhouse bundle, in the release zip's extras folder, adds both with their look and a sample course in one upload. In this version modules work only in a site's first account (a site holding several accounts cannot yet give each its own). Themes change its look, and anyone may make one: [THEMES.md](THEMES.md) shows how, with a starter theme (free to use under any license) and a preview page that needs no website.

Licence: Apache License 2.0 ([LICENSE](LICENSE)), copyright 2026 Danny Carlton; the starter theme alone (extras/theme-maker/my-theme) may be used under any license ([its note](extras/theme-maker/my-theme/STARTER-LICENSE.txt)). The parts it carries under other licences are listed in [THIRD-PARTY.md](THIRD-PARTY.md); the changes in each release are in [CHANGELOG.md](CHANGELOG.md).

## What it needs

- PHP 8.1 to 8.5, with pdo_mysql, mbstring, json, tokenizer, openssl, dom, fileinfo, zlib and gd (JPEG, PNG, GIF and WebP); sodium optional
- MariaDB 10.2.1 or newer (MySQL has not been tested)
- Apache with mod_rewrite, reading .htaccess files

No Composer, no build step: the package runs as it is.

## Installing

See [INSTALL.md](INSTALL.md).

## New versions

From 1.2.0 a site finds new versions by itself and installs one when its Owner clicks **Install** on Access > Updates: each release is signed, the site backs up its database and the files it replaces first, and puts everything back if the new version does not start. Small fixes can install themselves at night (off to start). Where the site may not replace its own files (INSTALL.md's server), a new version goes in by hand; nothing of the updater runs as root. A site on 1.0.0 or 1.1.0 moves to the newest version by hand once. See [help/updates.md](help/updates.md) and, by hand, [help/upgrading.md](help/upgrading.md).

## The guide

The user guide is in the [help](help/) folder, one Markdown file a topic. Inside a running site it is at /help, opened by the **Help** link in the top bar of every page, with each reader's own groups first.

The files are written for those pages: a word in braces, such as {project}, is filled there with the site's own word (a site can rename its projects "courses", say), and a link starting help: opens another topic. Read here, take them as they stand.

| Group | For | Starts at |
|---|---|---|
| Getting started | everyone | [help/start.md](help/start.md) |
| Working in projects | everyone in a project | [help/project-start.md](help/project-start.md) |
| Running projects | whoever leads a project | [help/lead-start.md](help/lead-start.md) |
| Running the site | an Owner or Admin | [help/site-start.md](help/site-start.md) |
| Installing and running the server | whoever runs the server | [help/install-start.md](help/install-start.md) |

Each module carries its own help, in the help folder inside the module (here, modules-src/learn/help and modules-src/hsrecords/help).

## The package

| Folder | Holds |
|---|---|
| public | the web root: the only folder the web server serves |
| config | config.php (written by the installer) and config.sample.php, which explains every setting |
| storage | uploads, logs, caches, the updater's backups (storage/updates), and mail saved instead of sent while trying the site out; must be writable by the web server |
| bin | command-line tools: database changes, BFM Cron, passwords, checks |
| core | the site itself |
| help | the user guide |
| themes | each theme's description (its stylesheets are in public/themes) |
| modules | modules added to this site (written by the site, or copied in by hand) |
| extras | the AI helper files (ai-help); what people who make themes need (theme-maker: a starter theme and the preview page, see [THEMES.md](THEMES.md)); in the release zip, also the OpenSchoolhouse bundle's zip, uploaded on the Modules page |

## Working on the code

The GitHub repository holds the package and what the release zip leaves out:

| In the repository only | Holds |
|---|---|
| bin/*-selftest.php | the self-tests, one a part of the site |
| tests | the self-tests' sections and made-up data; repo-check.php (no development file is committed), tenant-scope-check.php (every query on an account's tables names its account) and ci-setup.php; theme-maker/build.php writes the theme makers' preview page and the tables of THEMES.md (run it with --write after a change to the standard look, or template-selftest fails) |
| modules-src | the sources of Learning, Homeschool Records and the OpenSchoolhouse bundle |
| .github/workflows/ci.yml | the checks GitHub runs on every push, with PHP 8.1 and 8.5 on MariaDB 10.11 |

To run the self-tests yourself: a fresh clone, an empty MariaDB database and a user who may make databases, then

    BFM_DB_PASSWORD=<that user's password> php tests/ci-setup.php --user=<user> --database=<empty database>
    php bin/c1-selftest.php

and so on for each file in bin/ ending -selftest.php (m1 with --part=1 and 2, m2 with --part=1 to 5, e1 with --part=1 to 3, update with --part=1 and 2). ci-setup.php makes a test site in the clone: never run it in a folder holding a real site (it refuses one with a config.php).
