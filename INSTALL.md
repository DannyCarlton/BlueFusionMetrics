# Installing BlueFusionMetrics

The short version, for someone who knows servers. Each step is explained in the guide, in the help folder; the topics are listed at the end. What the server needs is in [README.md](README.md).

## The quick way

On shared hosting, or any Apache where PHP may write beside the web folder and follow a symbolic link, the one-file setup does steps 1 and 2 below: https://bluefusionmetrics.com/setup. Upload it into the web folder and open it. It takes the newest release only with its maker's signature, puts it beside the web folder, links its public folder into the site and opens the installer; then it deletes itself. Its source is the folder setup in the repository. It needs AllowOverride All and Options FollowSymLinks or SymLinksIfOwnerMatch on the web folder; where the server refuses either, it says so and leaves one step, the document root.

On a server you run yourself, the steps by hand give you the most say over who owns the files:

## 1. Put the files in place

Copy the package to the server, in a folder of its own, by FTP, the host's file manager or a shell:

```
/home/you/bfm
```

Let the web server's user write to four folders in it: config and storage always, and modules and public/modules so modules can be added on the Modules page. On Linux, for example (the user is www-data on Debian and Ubuntu, apache on Red Hat):

```
chown -R www-data /home/you/bfm/config /home/you/bfm/storage /home/you/bfm/modules /home/you/bfm/public/modules
```

On Windows this usually needs nothing.

On Linux, run the command-line tools in bin, and the cron line if you use one, as that same user (sudo -u www-data php bin/cron.php, say), with the same PHP the site uses: run as root, they leave files in storage the site cannot write. bin/update.php refuses root altogether (step 6).

## 2. Point Apache at public

The web root is the public folder, never the package's own folder. A site of its own:

```
<VirtualHost *:443>
    ServerName pm.example.com
    DocumentRoot /home/you/bfm/public
    <Directory /home/you/bfm/public>
        AllowOverride All
        Require all granted
    </Directory>
    # SSLEngine on, and your certificate's lines
</VirtualHost>
```

Or a site at an address inside another site (example.com/pm):

```
Alias /pm /home/you/bfm/public
<Directory /home/you/bfm/public>
    AllowOverride All
    Require all granted
</Directory>
```

mod_rewrite must be on. Serve the site over https: passkeys work only on an https address.

## 3. Make the database

An empty database and a user with every right on it (here from the database's command line; a host's control panel or phpMyAdmin does the same):

```
CREATE DATABASE bluefusionmetrics;
CREATE USER 'bfm'@'localhost' IDENTIFIED BY 'a long password';
GRANT ALL PRIVILEGES ON bluefusionmetrics.* TO 'bfm'@'localhost';
```

The installer makes the tables, with the best character set the server offers.

## 4. Run the installer

Open the site's address in a browser. It goes to the installer:

1. **Requirements**: put right anything marked with a cross, then reload. A ! says what it means.
2. **Confirm you control this server**: open storage/install-token.txt on the server and paste its value. (The one-file setup hands it over itself.)
3. **Database**: the name, user and password from step 3. Host (localhost), Port and Site address are under More settings.
4. **Create tables**.
5. **Administrator**: the site's name and time zone, and your own login. You become the site's Owner.
6. **Mail and scheduled work**: how the site sends mail, and how its background work runs. Mail can be skipped and set up later.
7. **Installed**: the installer locks itself.

If the installer cannot write config/config.php, it shows the text to put there by hand.

## 5. Afterwards

- Delete public/install.php.
- Set up backups of the database and the package's folder.
- Log in, and add people on Access > People.

## 6. New versions

From 1.2.0 the site finds new versions and installs them itself, from Access > Updates ([help/updates.md](help/updates.md)): signed, backed up first, put back if the new version does not start. For that the web server's user must be able to write the whole package. Set up as in step 1, it cannot, and the Updates page says so: then each new version goes in by hand ([help/upgrading.md](help/upgrading.md)), as a site on 1.0.0 or 1.1.0 moves to the newest version once.

Nothing of the updater runs as root, not even with sudo: run as root, it would run PHP the web server's user may change (config/config.php, the pages it draws in storage), and a break-in as that user would become root. Where one user owns the whole package and the web server runs as that user, bin/update.php does from the command line what the Updates page does, run as that user: php bin/update.php says what there is; --install installs it; --back goes back to the version before; --continue carries on an update that was cut off.

## The guide's topics for the server

| Topic | File |
|---|---|
| Start here: putting the site on the web (needs, order, command-line tools) | [help/install-start.md](help/install-start.md) |
| Installing (every installer page) | [help/install.md](help/install.md) |
| config.php (every setting) | [help/config.md](help/config.md) |
| BFM Cron (background work; the server's own scheduler) | [help/cron.md](help/cron.md) |
| Sending mail (SMTP, testing, certificates) | [help/mail-setup.md](help/mail-setup.md) |
| Updates (new versions installed by the site, going back, bin/update.php) | [help/updates.md](help/updates.md) |
| Upgrading by hand | [help/upgrading.md](help/upgrading.md) |
| Backups (and restoring) | [help/backups.md](help/backups.md) |
| Adding a theme or a module by folder | [help/themes-modules.md](help/themes-modules.md) |
| Importing from ProjectPier (the trial run, the import, its report) | [help/import-projectpier.md](help/import-projectpier.md) |

These files are written for the site's own help pages (Help in the top bar, at /help on a running site): a word in braces is filled there with the site's own word, and a help: link opens another topic.
