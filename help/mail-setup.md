# Sending mail

This page shows how to let the site send email. The site sends email for links to set a new password, invitations to new people, safety notices, and the reminders and summaries people choose to get. Until email is set up, none of these go out.

## What you need

The site sends its email through a real mailbox, the same way your phone's mail app does. The easiest is a mailbox at your own website's address, made in your host's control panel (the page where you manage your website), for example noreply@yourfamily.com. "noreply" tells people that answers to this address are not read.

**Make the mailbox (cPanel, the most common control panel):**

1. Log in to your host's control panel. Under **Email**, click **Email Accounts**, then **+ Create**. If it asks which website address the mailbox is for, choose your main one.
2. In **Username**, type noreply. Choose **Set password now** and click **Generate**. Copy the password into a note you keep safe: you need it in a moment. Click **+ Create**.
3. In the list, find the new mailbox and click **Connect Devices**.
4. Under **Mail Client Manual Settings**, look at **Secure SSL/TLS Settings (Recommended)**. Write down the **Outgoing Server** (something like mail.yourfamily.com) and its **SMTP Port** (usually 465).

If you use a different email provider, search its help pages for "SMTP settings": you need the same three things, the outgoing server's name, its port number, and whether it uses SSL or STARTTLS (two ways of keeping the mail private on its way).

## Filling it in during the install

On the installer's last page, **Mail and scheduled work**:

1. **From address**: the mailbox you made, for example noreply@yourfamily.com. **From name**: the name people see on the email, such as Carlton Family School.
2. Click **Add SMTP details (recommended)** to open it. (SMTP is the name for the way mail apps send email.)
3. **SMTP server**: the outgoing server, for example mail.yourfamily.com. Type the name only.
4. **Encryption**: if your port is 465, choose **Encrypted from the start (usually port 465)**; if it is 587, choose **STARTTLS (usually port 587)**. Then type the number in **Port**.
5. **User name**: the mailbox's full address. **Password**: the mailbox's password.
6. Under **Test**, type your own email address in **Send a test message to**, and click **Send a test message**. The page says whether it worked. If it did, check your inbox (and your spam {=folder}). The first messages from a new mailbox often land in spam: mark it **Not spam**, and if later ones do too, ask your host's help desk: "Mail from my noreply mailbox lands in spam. Could you check that SPF, DKIM and DMARC are set up for my domain?"
7. Leave **Certificate checking** (a safety check on the mail server) and **Scheduled work** as they are, and click **Save and finish**.

If the test fails, the page says why. The most common causes are a typing mistake in the password, or the wrong port and encryption pair. Check them, and try again.

## Setting it up later

If you skipped email during the install, you add the same details to config.php, the site's settings {=file}. Open it as [config.php](help:config) shows, and find the part that starts with 'mail' => [. Change these lines, keeping every quote and comma:

1. 'transport' => 'none', becomes 'transport' => 'smtp',
2. 'from' => 'noreply@example.com', gets your mailbox's address between the quotes.
3. 'from_name' => 'BlueFusionMetrics', gets the name people should see.
4. A little lower, under 'smtp' => [: put the outgoing server between the quotes after 'host'. Change 'port' to your port number (no quotes). Change 'encryption' to 'ssl' if your port is 465, or leave 'tls' if it is 587. Put the mailbox's address between the quotes after 'username', and its password between the quotes after 'password'. If the password holds a single quote (') or a backslash (\), first give the mailbox a new password without them, on **Email Accounts**: those two characters break config.php when typed by hand.

Click **Save Changes**, then check it works (below).

## Checking that email works

Send yourself something. Click your name in the top bar, then **Contact address**.

- If there is no address there yet, type yours in **Contact address**, type your password in **Current password**, and click **Save**. Then look in your inbox for the confirmation link.
- If your address says **Not confirmed**, click **Send confirmation link** and look in your inbox.
- If it is already confirmed, log out and use **Forgot your password?** on the login page (see [A forgotten password](help:forgotten-password)).

To see what the site has sent, and anything that failed and why, go to **Access** > **Mail** (see [Mail](help:settings-mail)). The site tries each email 3 times over about half an hour before it gives up.

## Keep it private

The mailbox's password is kept in config.php. Never send config.php to anyone or paste it into a chat.

## For a technical helper

- config.php's **mail** part: **transport** is **none** (nothing sent; the reset and confirmation pages say so), **mail** (PHP's mail(): no setup, often lands in spam, some hosts switch it off), **smtp** (mail() is tried if SMTP fails) or **{=file}** (each message saved under storage/mail; nothing sent; for trying the site out). **from** and **from_name**: the sender.
- **smtp**: **host** (name only, no ssl:// and no port); **encryption** **tls** with 587 (STARTTLS) or **ssl** with 465; **none** is refused except for a mail server on the same machine; **username** and **password** (empty for a server with no login); **timeout** 1 to 120 seconds (15).
- The installer's test uses the page's settings before anything is saved and tries SMTP alone, so a fault shows there.
- The server's certificate is always checked. If the check fails on a server known to be right, the host lacks a CA list: put cacert.pem (curl.se/docs/caextract.html) on the server and give its full path in **cafile** (**Certificate list {=file}** under **Certificate checking** in the installer). **verify_peer** **false** (**Do not check the certificate**) is the last resort: anyone between the site and the mail server can read every message and collect the mailbox's password, and every mail error says that checking is off.
- Queued mail is sent by [BFM Cron](help:cron); mail someone is waiting for is sent at once. Each mail is tried 3 times over about half an hour.
