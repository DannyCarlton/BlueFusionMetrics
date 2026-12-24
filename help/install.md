# Installing

This page walks you through putting BlueFusionMetrics on your web host (the company that keeps your website on the internet), one step at a time. When you finish, the site is running at its own web address and you can log in as its Owner, the person in charge of the site. Plan on about an hour.

**There is a quicker way.** At https://bluefusionmetrics.com/setup you get one small {=file} that does steps 1 and 2 for you and opens the installer. This page is the way by hand, for a host where the setup cannot do it, or if you would rather do every step yourself. [Start here: putting the site on the web](help:install-start) has both ways. The way by hand is also at https://bluefusionmetrics.com/install/by-hand, with a picture for each step.

The steps below use **cPanel**, the control panel (the page where you manage your website) that most web hosts give you. If your host's control panel looks different, each step says what to ask your host's help desk.

## Step 1: Copy the site onto your host

1. Log in to your host's control panel.
2. Under **{=Files}**, click **{=File} Manager**. A new browser tab opens, showing the {=folders} on your host. You want your home {=folder}, the top {=folder} of your hosting space: in it, public_html is one {=folder} among others (such as etc, mail and tmp). The {=File} Manager often opens inside public_html instead (the box at the top says /public_html, and you see your existing website's {=files}). If so, click the house icon at the top left, or the line / (/home/yourname) at the top of the list on the left. Stay in the home {=folder}.
3. Click **Upload** at the top. Choose the BlueFusionMetrics zip {=file} from your computer (its name looks like bluefusionmetrics-1.3.0.zip). Wait until the bar says it is done, then go back to the {=File} Manager tab.
4. Click **Reload**. Click the zip {=file} once to select it, then click **Extract** at the top. The box that opens asks where the {=files} go. The small house in it stands for your home {=folder}, so leave the space after the house empty (some hosts show /home/yourname there: that is the same place). If it says public_html, delete that. Click **Extract {=Files}**. A list of what was unpacked opens: click **Close**, then **Reload**. A new {=folder} appears, named like the zip without .zip (for example bluefusionmetrics-1.3.0).
5. Give that {=folder} a short name that never changes: click it once, click **Rename**, type bfm, and click **Rename {=File}**. These pages call it the bfm {=folder} from now on. (When a new version comes out, the short name lets you swap it in without changing anything else; see [Upgrading](help:upgrading).)
6. You may now delete the zip {=file}: select it and click **Delete**.

Do not put the {=folder} inside public_html. The site keeps private things in it (passwords, uploaded {=files}), and only one {=folder} inside it, named public, should be open to the web. Step 2 does that.

If your host has no {=File} Manager, ask the help desk: "How do I upload a zip {=file} to my home {=folder} and extract it?"

## Step 2: Give the site its web address

Every website opens one {=folder} when someone visits its address. For BlueFusionMetrics that must be the public {=folder} inside the bfm {=folder}. The easiest way is a new address of its own, such as school.yourfamily.com.

1. A domain is a website's address. In the control panel, under **Domains**, click **Domains**. (On older cPanel it is called **Subdomains**.)
2. Click **Create A New Domain**. In **Domain**, type the new address, for example school.yourfamily.com. A subdomain, an address that ends with your own website's address like this one, costs nothing extra.
3. The document root is the {=folder} an address opens. If there is a tick box called **Share document root**, untick it. cPanel may already have typed a {=folder} name into **Document Root**: delete all of it, then type bfm/public.
4. Click **Submit**.

Your host now needs a few minutes to make the address safe. A safe address starts with https:// and shows a padlock in the browser; it means everything typed on the site, passwords included, is scrambled on its way across the internet. Most hosts do this for you within an hour. To check, in the control panel under **Security**, click **SSL/TLS Certificates** (a certificate is what makes an address safe), then click **Status** at the top of that page. On older cPanel, click **SSL/TLS Status** instead. It lists your safe addresses: your new address should have a green padlock. If it still has none after an hour, click **Run AutoSSL** if you see that button, or ask the help desk: "Please turn on HTTPS for my new subdomain."

While you wait, go on with step 3. Do not start step 4 until the new address has its padlock.

If your host's control panel has no **Domains** page, ask the help desk: "Please make a subdomain whose document root is the public {=folder} inside the {=folder} I uploaded."

## Step 3: Make an empty database

The site keeps everything it stores (people, {projects}, {items}, settings) in a database, a set of tables kept by your host. You make an empty one, and the site fills it.

1. In the control panel, under **Databases**, click **Database Wizard**. (On older cPanel it is called **MySQL® Database Wizard**. Not **MySQL® Databases**: that page does the same things one at a time.)
2. **Step 1: Create A Database.** Type a short name, such as bfm. cPanel adds your cPanel user name in front, so the full name becomes something like yourname_bfm. Click **Next Step**.
3. **Step 2: Create Database Users.** Type a user name, such as bfm (it also gets your cPanel user name in front). Click **Password Generator**. Copy the password it shows into a note you keep safe (never into a chat or an email): the installer asks for it in step 5. Tick **I have copied this password in a safe place**, click **Use Password**, then **Create User**.
4. **Step 3: Add User to the Database.** Tick **ALL PRIVILEGES** at the top. Click **Make Changes** under the list, not **Next Step** (unless that is the only button there).
5. Write down the three things you will need, exactly as cPanel shows them: the full database name (like yourname_bfm), the full user name (like yourname_bfm), and that password.

If your host has no **Database Wizard**, ask the help desk: "Please make an empty MariaDB database and a user with all privileges on it, and tell me the database name, user name and host."

## Step 4: Open the installer

If you want email working from the first day, have your host's mail settings ready (see [Sending mail](help:mail-setup)): the installer asks for them on its last page.

In your web browser, go to the new address from step 2, for example https://school.yourfamily.com. A site that is not installed yet opens the installer, a few pages that ask you questions and set up the site.

## Step 5: The installer, page by page

1. **Requirements** checks that your host has what the site needs. A tick means fine. A ! means it works but there is something to read. A cross must be fixed before you go on: copy the line with the cross into a message to your host's help desk, then reload the page once they say it is done. When there is no cross, click **Continue**. The **PHP SAPI** line is a note for a technical helper: leave it. A ! beside **PHP version** means the site runs, but that version of PHP, the language the site is written in, no longer gets safety fixes: ask your host for PHP 8.3 or newer for the new address only. Each ! line says what it means. A ! beside **sodium** can be left.
2. **Confirm you control this server** proves you are the person setting up the site, and not a stranger who found the page first. It names a {=file}, install-token.txt, in the storage {=folder} inside the bfm {=folder}. In the {=File} Manager, open that {=folder}, click the {=file} once, and click **View**. You will see one long line of letters and numbers. Select just that line by dragging over it, copy it, paste it into the box called **Token** (the installer's word for that code), and click **Confirm**. Never send it to anyone. If the page says the token does not match, clear the box and copy the line again, nothing more and nothing less.
3. **Database**: fill in what you wrote down in step 3: the full **Database name**, the full **User name** and the **Password**. The steps at the top of the page are the same ones as in step 3, so you can skip them. Leave **More settings** closed: what is in it (where the database is, and the site's web address) is right on nearly every host. Open it only if your host's help desk gave you another **Host** name, or if people will use another web address than the one you see now (**Site address**). Click **Test connection and continue**. If it does not connect, the red box says in plain words what to look at. Its last line is for a technical helper.
4. **Create tables** shows what it made in the database. Click **Continue**.
5. **Administrator** sets up the site and your own login.
   - **Account name** is the site's name, shown in the top bar, for example Carlton Family School.
   - **Time zone**: start typing your city or state in the box above the list, then pick yours.
   - **Your name**, as people on the site will see it.
   - **Login name**: the name you will log in with. It must look like an email address, but no mail is sent to it, so you can make one up, such as mom@ourschool.home.
   - **Contact email (optional)**: your real email address. If you ever forget your password, the link to set a new one goes here, so it is worth filling in.
   - **Password**, twice: at least 8 characters. It may not be a common password or be made from your name or login name.
   - Click **Create and continue**.
6. **Mail and scheduled work** sets up the email the site sends. Leave **Certificate checking** (a safety check on the mail server) and **Scheduled work** as they are.
   - If you have your host's mail settings ready, fill in **Sender** and **Add SMTP details** (SMTP: the way mail apps send email) as [Sending mail](help:mail-setup) says, type your own email address under **Test**, and click **Send a test message**. When the test arrives, click **Save and finish**.
   - If you do not have them yet, click **Skip: set up mail later**. Until mail is set up, nobody can reset a forgotten password by email.
7. **Installed** means the site is ready, and the installer has locked itself so nobody can run it again. Click **Go to the site**, and log in with the login name and password from page 5.

You are now the site's Owner. Next, look through **Access** in the top bar (see [Start here: running the site](help:site-start)), then add the people who will use the site (see [People](help:people)).

## Step 6: Tidy up

1. In the {=File} Manager, open the bfm {=folder}, then the public {=folder} inside it, click install.php once, and click **Delete**. The installer is locked already, but a {=file} that is gone cannot be opened by anyone.
2. Confirm your contact email. Until you do, the site cannot send you the link for a forgotten password. Log in to your site, click your name in the top bar, then **Contact address**, then **Send confirmation link**. Open the email it sends you and click **Confirm this address**, there and on the page that opens. If you skipped mail in the installer, do this after you set it up (see [Sending mail](help:mail-setup)).
3. Set up [Backups](help:backups) before anyone starts relying on the site.

## If something goes wrong

- **The installer's first page says that this web server does not read the .htaccess {=file}** (a small {=file} of settings that comes with the site). Your host has to allow it. Send its help desk the sentence in the red box, then load the page again.
- **The installer shows the text of config.php, the site's settings {=file}, and asks you to make that {=file} yourself.** Some hosts do not let the site write its own settings {=file}. In the {=File} Manager, open the bfm {=folder}, then the config {=folder} inside it. Click **+ {=File}** at the top, name it config.php and click **Create New {=File}**. Click the new {=file} once and click **Edit**. If a small box opens asking about the text's encoding, click **Edit** in it. Paste the whole text the installer showed, and click **Save Changes**. Go back to the installer and carry on; at the end the button says **Finish installation**.
- **You stopped part way, or closed the browser.** Open the site's address again, in the same browser: for a day, it goes on without asking for the code. In another browser, or later, you will be asked to paste the code from install-token.txt again. On **Database**, the settings you already gave are offered with **Use this configuration**; what was made before is kept.
- **A page shows an error you do not understand.** Copy the message, word for word, into an email to your host's help desk, or give it to the person helping you.

## For a technical helper

- Put the package's {=files} outside the web root (/home/you/bfm, say), by FTP, the host's {=file} manager or a shell, and point the site's document root at its public {=folder}: in Apache, the site's DocumentRoot, or an Alias for a site at an address such as example.com/pm. Allow .htaccess {=files} there (AllowOverride All): the one in public sends every page address to the site and adds safety headers. Never point the address at the package's own {=folder}: its .htaccess refuses everything there but public, so nothing private shows, but the site's address is then wrong.
- The web server's user must be able to write to config and storage, and to modules and public/modules if modules will be added on the Modules page. The installer writes config/config.php; uploads, logs and mail go under storage. On Linux, give those {=folders} to the web server's user (INSTALL.md has the chown line); on most cPanel hosts PHP runs as the account's own user and nothing is needed. The installer's first page says if any cannot be written.
- The database: empty, with a user holding every right on it. The installer makes tables, not the database. A host of localhost with no socket {=file} fails; 127.0.0.1 uses TCP.
- Serve the site over https only: passkeys work only on an https address, and passwords cross the network at every login. The site sends no Strict-Transport-Security (HSTS) header and does not send http visitors on to https: set both in the host's control panel or the web server, once the https address works.
- The largest upload is the smaller of PHP's upload_max_filesize and post_max_size and the site's own setting on **Access** > **{Files}**, which says when the server's limit is the lower one.
- The Requirements page's **PHP SAPI** line is a reminder: PHP on the command line, which runs the tools in bin, should report the same version.
- The installer never removes a table, and runs again only after config/installed.lock is deleted. Delete it only to install again. It makes one account, the site's own; a server holding several accounts is not covered by this guide.
