# BFM Cron

This page explains how the site does its work in the background, and how to make daily summaries and reminders arrive right on time if you need them to. Most sites need nothing from this page.

## What background work is

Some of the site's work happens behind the scenes, not while someone waits for a page: sending email, daily summaries and reminders, emptying the bin, tidying old records, and keeping search up to date. BFM Cron is the part of the site that does this work. (Cron is the old name for a timer that starts work at set times.)

## The two ways it can run

- **On its own (the usual way).** Whenever anyone opens a page, BFM Cron does whatever work is due. You set up nothing. The catch: on a quiet site, work waits until someone opens a page. A daily summary due at 7 in the morning may arrive at 9 if nobody visits the site before 9.
- **On a timer at your host.** Your host's server, the computer your website runs on, starts BFM Cron every minute, whether anyone visits or not. Choose this if summaries and reminders must arrive on time.

Either way, email someone is waiting for, such as a link to set a new password, goes out at once.

## Setting up the timer at your host

This takes about ten minutes. Do the two parts in this order, so no work is missed.

**Part 1: make the timer.**

1. Log in to your host's control panel (the page where you manage your website).
2. Your host's control panel is most likely cPanel, the most common one. On the right of its main page, under **General Information**, find **Home Directory**, for example /home/yourname. Write it down.
3. Under **Advanced**, click **Cron Jobs**.
4. Under **Add New Cron Job**, open **Common Settings** and choose **Once Per Minute**. Some hosts do not allow a job every minute: then choose **Once Per Five Minutes**, and work is at most five minutes late.
5. In **Command**, type php, a space, then your home directory, then /bfm/bin/cron.php, then a space and >/dev/null (it stops the timer from emailing you every minute; real errors are still emailed). For example:

> php /home/yourname/bfm/bin/cron.php >/dev/null

6. Click **Add New Cron Job**.

Some hosts need a different first word than php, so the timer uses the same version as your website. If you are not sure, ask your host's help desk: "What command should a cron job use to run the same PHP version as my website?" and use their answer in place of php.

**Part 2: tell the site.**

1. Open config.php, the site's settings {=file}, as [config.php](help:config) shows.
2. Find the line 'mode' => 'bfm', near the bottom, under 'cron', and change bfm to server, keeping the quotes: 'mode' => 'server',. The {=file} has another 'mode' line near the top, under 'tenancy', which says 'single': leave that one alone.
3. Click **Save Changes**.

To check, go to **Access** > **General** in the site and look under **Set on the server**: it should say server.

To go back to the usual way, change server back to bfm in config.php first. Then, on the **Cron Jobs** page under **Current Cron Jobs**, find the line ending bin/cron.php >/dev/null and click **Delete**.

## If email stops going out

Email that keeps failing is listed on **Access** > **Mail** (see [Mail](help:settings-mail)). On the usual way, remember that a site nobody opens does no background work at all: email waits until someone visits.

## For a technical helper

- config.php's **cron** part, **mode**: **bfm** (opening pages starts due work in the background) or **server** (the system scheduler runs it; pages start nothing). The installer's last page sets it too.
- The scheduler line runs bin/cron.php every minute, with the full path and the same PHP the site uses, **as the web server's user** (run as another user, it leaves {=files} under storage the site cannot write). On Linux, in that user's crontab (crontab -u www-data -e): * * * * * php /home/you/bfm/bin/cron.php. On Windows, a Task Scheduler task running php.exe with the full path of bin/cron.php, repeating every minute.
- Add the scheduler line before setting **server**, and remove it after setting **bfm**, so no minute is missed.
- By hand, from the package's {=folder} as the web server's user: php bin/cron.php. It prints the time and the mode, then a line per job that ran, **nothing due**, or **another sweep is running; nothing done**. Either mode: the database keeps two runs from overlapping and each job keeps its own timing, so a run by hand never doubles anything. It stops with an error only when it cannot reach the database.
