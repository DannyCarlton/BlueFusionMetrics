# Logins

**Access** > **Logins** sets how long a login lasts, what happens after wrong passwords, and how long the links the site mails keep working. Whoever may change the site's settings (the Owner always, and Admin unless your site changed it) sees it.

## To change a setting

1. Click **Access** > **Logins**.
2. Change the numbers, or tick or untick the box. The line under each says what it does, its range and its starting value.
3. Click **Save**.

## How long a login lasts

The login form offers three lengths (see [Logging in](help:logging-in)).

- **"This session only" ends after (hours unused)**: such a login ends when the browser closes, or after this many hours unused. It also ends when a "7 days" login would (the number below), however often it is used.
- **"7 days" lasts (days)**: the fixed choice ends this many days after logging in, used or not. The login form names the number you set.
- **Offer "Stay logged in indefinitely"**: untick it to take that choice off the login form.
- **"Indefinitely" ends after (days unused)**: such a login ends after this many days unused.

A login keeps the limits it started with: lowering a number here ends no login already running.

## Wrong passwords

- **Wrong passwords before a lock**: this many wrong passwords for one login name locks it.
- **Counted over (minutes)**: older wrong passwords no longer count.
- **Locked for (minutes)**: how long the login name stays locked.

The lock is on the login name, not on a computer, so someone guessing cannot lock out everyone. A locked name can be unlocked sooner on **Locked-out users** (see [People](help:people)).

## Links sent by mail

Each link works once. A shorter life is safer if someone else reads the mailbox.

- **Password reset link works for (minutes)**: the link in a "Forgot your password" mail.
- **Reset mails per login name per day**: the most such mails one login name can be sent in 24 hours when they are asked for from one place (one home's or one phone's connection). Asked for from many places, one login name is sent at most 20 in 24 hours, or this number if it is higher, so a stranger asking for someone's login name cannot use up that person's own allowance.
- **Address confirmation link works for (hours)**: the link that confirms a new contact address.
- **"Not you? Undo" link works for (days)**: when someone's contact address is changed, the old address gets an email with a link to undo the change. This is how many days that link works.
- **Invitation link works for (days)**: the link in an invitation. **Send again** on a person's page makes a new one and stops the old.

## Good to know

- A number outside its range is refused, with the reason beside its box.
- If config.php, the site's settings {=file}, still holds login settings from an early version of the site, this page says so. The site no longer reads them, and your technical helper can delete them from the {=file} (see [config.php](help:config)).
- Each change is in the [Site log](help:site-log).
