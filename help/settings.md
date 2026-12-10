# Settings

**Access** > **General** holds the site's name and time zone, how long the bin keeps things, and how long the Site log is kept. Whoever may change the site's settings (the Owner always, and Admin unless your site changed it) sees it; the other settings tabs are listed at the end of this topic.

## To change the site's name or time zone

1. Click **Access** > **General**.
2. Under **The site**, type the **Site name** (1 to 100 characters). It is shown in the top bar of every page.
3. Choose the **Site time zone**. Typing part of a place's name, or an offset such as +05:30, in the box above the list narrows the list.
4. Click **Save**.

Dates and times are shown in the site's time zone to everyone who has not chosen their own; changing it moves their times at once.

## The bin and the log

- **Days in the bin**: how long something deleted stays in the bin before it is removed for good, 1 to 365 (see [The bin](help:bin)).
- **Keep the log for (days)**: entries in the [Site log](help:site-log) older than this are removed once a day. 0 keeps everything. Security entries (roles, permissions, lockouts, settings, people) are always kept.

Change the number, then click **Save**. Lowering the days the log is kept first says how many entries that removes, and from when to when, before anything is saved: click **Remove them and save** to go ahead, or **Cancel**. Removed entries cannot be brought back.

## Set on the server

Some settings live on your host's server (the computer where the site runs), in config.php, the site's settings {=file}. The list under **Set on the server** shows them: the database, the mail server, the sender name and address of mail, the site's web address, whether the secret key is set, how scheduled work runs, and how error pages are drawn. Each line names its place in config.php. The list is only for reading: these settings are not changed on this page. To change one, see [config.php](help:config), or ask your technical helper.

## The other settings tabs

- [Look](help:look): the theme, the logo and the accent color (the Owner only).
- [Logins](help:settings-logins): how long a login lasts, wrong passwords, and links sent by mail.
- [{Files} and kinds of {files}](help:settings-files): the **{Files}** and **{=File} kinds** tabs.
- [Mail](help:settings-mail): the mail the site sent.
- [Search settings](help:settings-search): the search list.
- [Words](help:settings-words): the site's own words.
- **Module settings**, under **Records and modules**: the settings of each module that is switched on (see [Modules](help:modules)).

## Good to know

- Each change is in the Site log.
- A number outside its range is refused, with the reason beside its box.
