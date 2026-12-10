# config.php

This page explains config.php, the site's settings {=file}, and how to change it safely if you ever need to. Most people never open it: the installer writes it for you, and nearly every setting is changed inside the site, under **Access** in the top bar (see [Settings](help:settings)).

## What it is

config.php is a small text {=file} that holds the few things the site must know before it can start: how to reach its database (where everything the site stores is kept, with its password), the site's web address, how it sends email, and a few safety settings. To see what it holds without opening it, go to **Access** > **General** and look under **Set on the server** (the server is the computer at your host where the site runs).

It lives in the config {=folder}, inside the bfm {=folder} you uploaded when you installed the site. Nobody can open it through the web: that {=folder} is never shown to visitors.

## When you might change it

- **The site moves to a new web address.** Change the address in it (below), so the links in the site's email point to the right place.
- **Your email settings change**, for example when you change email providers. See [Sending mail](help:mail-setup).
- **A module stops every page from opening.** A module is an add-on that gives the site new pages. You can switch all modules off for a moment here (below) and then fix the module from inside the site.

## How to change it safely

1. Log in to your host's control panel (the page where you manage your website) and open the **{=File} Manager**.
2. Open the bfm {=folder} (the one you uploaded when you installed the site), then the config {=folder} inside it.
3. **Make a spare copy first.** Click config.php once and click **Copy**. In the box that opens, delete the path that is there, type /bfm/config/config.php.old, and click **Copy {=File}(s)**. If anything goes wrong, you can put this copy back.
4. Click config.php once, then click **Edit**. If a small box opens asking about the text's encoding, click **Edit** in it. The {=file} opens as text.
5. To find the line you want, press Ctrl+F (Command+F on a Mac) and type its name with its quotes, for example 'url'. Change only the value you came to change. A word or an address sits between single quotes, like 'this'; a number, and the words true and false, have no quotes. Each setting's line ends with a comma. Keep every quote and comma exactly as it was.
6. Click **Save Changes**. The next page the site opens uses the new value.

If the site now shows an error on every page, something was mistyped. Delete config.php, and rename config.php.old back to config.php. The site works as before.

## The settings you might change

- **The web address.** First make the new address in the control panel, on the **Domains** page (where web addresses are made), with bfm/public as its document root (the {=folder} the address opens), as in step 2 of [Installing](help:install), and wait for its padlock. Then find the line that starts with 'url' (it is under 'app', near the top). Put the new address between the quotes, starting with https://, for example 'https://school.ourfamily.com'.
- **Switching modules off for a moment.** Find 'load' (it is under 'modules') and change true to false, with no quotes. Every module stops drawing anything, but nothing is deleted. Log in, go to **Access** > **Modules**, and switch off or fix the module that broke (see [Modules](help:modules)). Then change false back to true.

Everything else in the {=file} is for a technical helper (below).

## Keep it private

config.php holds the database password and a secret code the site signs its emails with. Never send it to anyone, paste it into a chat, or share a screenshot of it. If someone helping you needs to see it, they should look at it on the host themselves.

## For a technical helper

config/config.php is written by the installer while it runs; once it has locked itself, only a person changes the {=file}. config/config.sample.php beside it explains every setting with its starting value. config is outside public and its .htaccess refuses every request. Copy before editing; the next request reads it (unless opcache is set never to revalidate, then restart PHP). **Access** > **General** lists it under **Set on the server** (see [Settings](help:settings)).

- **db**: **host**, **port**, **database**, **username**, **password**. Changing them points the site at another database; nothing is copied there.
- **tenancy**: leave **mode** as **single**.
- **app**:
  - **url**: the site's address, used in links in mail.
  - **theme**: the theme used until the Owner chooses one on **Access** > **Look**, whose choice wins (see [Look](help:look)).
  - **error_pages**: **themed** draws error pages with the theme; **plain** always uses the built-in page (useful while a theme is being repaired).
  - **debug**: **false** on any server other people can reach. Even when true, error details show only to a browser on the server itself.
  - **install_id**: names this site's login cookies, so two sites on one server never share them. 8 to 32 lower-case letters and digits; not a secret. Changing it logs everyone out once.
  - **secret_key**: signs the **Stop these emails** links in notification mail; 64 hexadecimal digits; a secret. Changing it breaks every stop link already sent. To make one: php -r "echo bin2hex(random_bytes(32));".
  - **extra_origins**: development only; empty on a real site.
- **mail**: see [Sending mail](help:mail-setup). **cron**: see [BFM Cron](help:cron).
- **{=files}**:
  - **storage**: where uploads are kept, storage/{=files} in the package from the start; a relative path is inside the package. Never inside public: the site refuses to start. Moving it means moving the {=files}, then running php bin/file-check.php.
  - **clamav**: virus checking by ClamAV's clamd. Empty: none. Otherwise host:port (127.0.0.1:3310) or a socket path. Each upload waits for its check before anyone can download it; **Access** > **{Files}** shows how many wait.
- **modules**: **load** **true**; **false** stops every module drawing anything, for every account, deleting nothing. **Access** > **Modules** still opens and says so.
- **An old auth block**: login lengths and lockouts moved to **Access** > **Logins** (see [Logins](help:settings-logins)). The site no longer reads an **auth** part; **Access** > **General** lists it as old login settings and the error log says so once a day. Delete it.
- config.php holds the database password and the secret key: keep it out of any shared copy, and in backups only where they are as safe as the server (see [Backups](help:backups)).
