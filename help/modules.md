# Modules

A module adds to the site: pages, kinds of {project}, permissions, settings (Learning and Homeschool Records are modules). **Access** > **Modules** adds and updates modules, switches each on or off for this site, and looks after the data each keeps. Only the site's Owner sees it, and not while acting for someone. (An installation set up by a technical helper to run several separate sites, called accounts, shows it only to the first account's Owner. An ordinary site has one account: you can ignore this.)

A module adds to the site only while it is on. Switching one off hides everything it adds and deletes nothing.

A module keeps what people make with it in tables of its own in the site's database: each table holds one kind of thing (lessons, say), one row for each.

Learning and Homeschool Records come together, with their look and a sample course, in the OpenSchoolhouse bundle: its zip is in the extras {=folder} of the BlueFusionMetrics download, the same zip the site came in. Open that zip on your computer and copy the bundle's zip out of its extras {=folder}, or ask whoever installed the site for it (see [Bundles](help:bundles)).

## The list

Each line gives the **Module** (its name and short id), its **Version**, its **State**, and whether it is **On for this site**. Under the name, a line may say:

- what is wrong with it, or which other module it needs;
- how many of its permissions are in no role yet, with a link to **Roles and Limits**: until a role holds them, nobody can use what they allow (see [Roles and limits](help:roles));
- that it suggests permissions for the starting roles, with **Add suggested roles**: the page that opens lists what adding them will do, and **Add them** does it;
- how many faults it met while drawing pages or running its reactions (things it does by itself when something happens on the site, such as adding a new pupil to a gradebook), and the latest; **Clear** empties the count once you have dealt with it.

**Ready** is the state of a module that can be switched on. Any other state has a link beside it that puts it right, such as **Accept it**, **Make its tables** or **Update its tables**: the page that opens says what will happen, and asks for **Your own current password**.

**Its {=folder} is not there** is the one state with no link: the module's {=files} are missing from your host, most often because a bundle stopped part way. Uploading the same version again is refused (an upload must be newer), and applying the bundle again leaves it as it is. Your technical helper copies the module's {=folder} back into the modules {=folder} on your host, from the module's zip or from the modules {=folder} inside the bundle's zip. The line then says **Its {=files} changed since they were checked**: click **Accept the changed {=files}**, type **Your own current password**, and click **Accept the changed {=files}**. The module is **Ready** again, with everything it held.

## To add or update a module

1. Click **Access** > **Modules**.
2. Under **Add or update a module**, choose the module's zip in **Module zip**.
3. Click **Upload and check**.
4. Read the next page. It says what the module brings: its version, the version of this site it needs, other modules it needs, its pages, mail and actions, its tables, settings and permissions. Nothing on the site has changed yet.
5. Type **Your own current password**, then click **Add the module** (or **Update the module**).

A new module is added switched off. An update must have a higher version number than the copy on the site; the old copy keeps working until the new one is ready. To give up instead, click **Delete this upload**.

A module copied by hand into the modules {=folder} on your host shows in the list as **Not yet accepted**: click **Accept it** and confirm with your password (see [Adding a theme or a module by {=folder}](help:themes-modules)).

## To switch a module on or off

Click **Switch on** or **Switch off** on its line. Switching off keeps everything it holds; switching on again brings it all back.

## To change a module's settings

1. Click **Access** > **Module settings**. Only modules that are on and have settings are listed.
2. Change the values: the line under each says what it does.
3. Click **Save**.

A module that is switched off keeps its values.

## To download a module's data

1. Click **Download its data** on its line.
2. The page lists its tables and what they hold. Type **Your own current password**.
3. Click **Download its data**.

The download is one zip: a {=file} in CSV form (which any spreadsheet program opens) for each kind of thing the module keeps, with every row, the bin's included, the {comments} and {files} on them, its settings, and a README.txt. It holds rows that only their owner sees on the site, so the Site log records it.

## To delete a module's data

This removes everything the module holds for this account, for good. The module itself stays, switched off, and can be switched on again with nothing in it.

1. Switch the module off. **Delete its data** then shows on its line, beside **Download its data**.
2. Download its data first (above). The delete is allowed only within an hour of that download, without logging out in between, so you always have a fresh copy.
3. Click **Delete its data**, and read what goes: each table's rows, the {comments} and {files} on them, and what happens to its lines in the Site log.
4. Type the module's name and **Your own current password**.
5. Click **Delete its data**.

On a large site your host may stop the work part way: the page then says so, and **Finish deleting** carries on.

## To remove a module from the site

This takes the module off the whole site, for every account on it, and drops its tables. It cannot be removed while any account has it on, while its tables hold any rows (delete its data first), while any {project} is of one of its kinds, or while another module needs it; the page lists whatever is still in the way.

1. Click **Remove from the site** on its line, and read what goes.
2. Type **Your own current password**.
3. Click **Remove from the site**.

A backup is kept first: its {=files} and every account's settings, role grants and words for its kinds, but no rows.

## Removed modules

Each removed module's backup is listed under **Removed modules**, with **Restore**, **Download** and **Delete**. Each asks for **Your own current password**:

- **Restore the module** adds it back through the same checks as an upload, with its settings, role grants and words. It comes back switched off.
- **Download the backup** gives a zip of it, so you can keep a copy on your own computer.
- **Delete the backup** deletes it for good; the module stays as it is.

## Good to know

- **Additions nobody can see** lists modules that add to places this site's theme does not have; a theme made for them, or a newer version of the module, fixes it.
- If modules have been switched off in config.php, the site's settings {=file} (see [config.php](help:config)), the page says so at the top, and no module page opens until it is switched back. Switch them back as that page shows, or ask your technical helper.
- Several modules at once: see [Bundles](help:bundles). Every change here is in the [Site log](help:site-log).
