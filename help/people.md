# People

The People page lists everyone who has a login on this site. Whoever may manage people (the Owner always, and Admin unless your site changed it) adds people there, changes their details, sets their passwords, switches them off and on, and says who is responsible for whom.

## To find someone

1. Click **Access** > **People**.
2. Type part of a name or login name in **Name or login name**, if you like.
3. Choose in **Show**: **Everyone**, **Active**, **Invited, not yet joined**, **Switched off** or **Details removed**; and in **Site role**, one role or **Any**.
4. Click **Show**.

Each line gives the person's name (with **Owner** beside an Owner) and login name, their **Contact address** and whether it is confirmed, their **Site roles**, their **Limit**, their **Last login** and their **State**. Click a name to open that person's page.

## To add a person

1. Click **Access** > **People** > **Add a person**.
2. Type their **Name**.
3. Type their **Contact address**: where invitations, reset links and notices go. Leave it empty for someone with no mail (a young child, say).
4. Check the **Login name**: what they type to log in. It starts as the contact address; change it if you like. It looks like an email address but need not be a real mailbox.
5. Under **How they log in**, choose one:
   - **Send them an invitation**: they choose their own password from a link sent to their contact address. This needs mail set up on the site: **Access** > **Mail** says whether it is (see [Mail](help:settings-mail)).
   - **Type a starting password**: type it in **Starting password**. Leave **Ask them to choose their own password when they first log in** ticked, or untick it for a child whose parent keeps the password.
6. If you may manage roles, tick their **Site roles** and choose their **Limit** (the most they may ever do inside any {project}). Otherwise they start with the site role {=Member} and the Limit Full. Unless your site changed the roles: for a child, Basic and Restricted are usual; for an adult who will start {projects} of their own, {=Member} and Full. See [Roles and limits](help:roles).
7. Under **Add to {projects}**, tick each {project} they should be in and choose their role there, if you like. You can add them later on each {project}'s {Members} tab.
8. Click **Add**.

## A person's page

Click a name on the People page. The page has five parts: **Details**, **Logging in** (with **Their logins** and **Their passkeys**, which are logins by fingerprint or face, inside it), **Roles and access**, **Responsible for** and **Email choices**.

### To change a name or login name

1. Under **Details**, change **Name** or **Login name**.
2. Click **Save name and login name**.

Changing someone's login name changes what they type to log in: tell them.

### To change a contact address

1. Under **Details**, click **Change** beside the contact address.
2. Type it in **New address**.
3. Under **How it is checked**, choose **Send a confirmation link** (the normal way; it needs mail set up), or **Mark it confirmed** and tick **I have checked this address belongs to them**.
4. Click **Save the address**.

**Remove the address** on the same page takes it away; reset links cannot reach them without one.

### To send an invitation again

For someone invited who has not joined yet, click **Send again** under **Logging in**. A new link is sent and the old one stops working.

### To set a password, or send a reset link

1. Under **Logging in**, click **Set a password**.
2. Type it in **New password**.
3. Leave **Ask them to choose their own password when they next log in** ticked, or untick it to keep knowing the password (a young child's, say).
4. Click **Set the password**.

Every login of theirs ends at once. If the site can email them (they have a contact address and mail is set up), they get an email saying their password was changed.

**Send a reset link**, beside **Set a password**, is the other way: it emails them a link to choose a password themselves. It works only when they have a confirmed contact address.

### To end their logins, or remove a passkey

Under **Logging in**, in **Their logins**, click **End all logins** to log them out everywhere. Under **Their passkeys** (their logins by fingerprint or face), click **Remove** on the line of a passkey.

### To switch someone off, or on again

Under **Details**, click **Switch off**. Every login of theirs ends at once and their mail stops. Nothing of theirs is deleted. **Switch on** undoes it.

### To remove someone's personal details

This is for someone who has left for good and asked to be forgotten. It cannot be undone.

1. Switch them off first.
2. Under **Details**, click **Remove personal details** (it shows once they are switched off).
3. Read **What goes** and **What stays**: their work stays, under "Former {=member}" and a number.
4. Type their name in the box, then click **Remove personal details**.

### To make someone an Owner

Only an Owner sees this. An Owner can do everything on the site, so only make someone an Owner whom you would hand the whole site.

1. Under **Roles and access**, click **Make Owner** beside **Owner**.
2. Type **Your own current password**.
3. Click **Make Owner**.

**Remove as Owner** works the same way. They keep their site roles and Limit.

### Who is responsible for whom

Someone responsible for another person (a parent for a child, say) may [act for them](help:acting-for), set their password and end their logins, and may get copies of their notifications.

Under **Responsible for**, the page has two lists, each with its own box: whom this person is responsible for, and who is responsible for this person. Each box's name holds the person's name.

1. To make Sam (the person whose page this is) responsible for a child, choose the child in **Make Sam responsible for**. To make someone responsible for Sam, choose them in **Make responsible for Sam**.
2. Click **Add** under that box.

On each line, **Send copies** or **Stop copies** turns the copies of notifications on or off, and **Remove** ends the link. Nobody can be responsible for an Owner, or for someone whose site role lets them do something across the site that their own does not (someone who may only start {projects} cannot be made responsible for an Admin, say).

### Email choices

This part shows whether mail can reach them, and their choice for each kind of mail. Only they, or someone acting for them, can change these, on **Email me about** (see [Notifications and following](help:notifications)).

## Locked-out users

After too many wrong passwords, a login name is locked for a while. Someone who may manage the site's security (the Owner always, and Admin unless your site changed it) can unlock it.

1. Click your name in the top bar, then **Locked-out users**.
2. Click **Unlock** on the line of the login name.

The same page lists login names that have asked for all the password-reset links they may have in a day; **Clear** gives one its full allowance again. The numbers are set on [Logins](help:settings-logins).

## Good to know

- Only an Owner can change an Owner.
- Nobody can change the login, password, contact address or passkeys of someone whose site role lets them do something across the site that their own does not: someone who may manage people but not roles cannot change an Admin, say. The page says which thing it is.
- On your own line you cannot change your login name or switch yourself off: your own password, contact address, logins and passkeys are on [Your account](help:your-account).
- Every change here is in the [Site log](help:site-log).
