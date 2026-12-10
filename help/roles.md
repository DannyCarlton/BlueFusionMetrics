# Roles and limits

**Access** > **Roles and Limits** lists the three kinds of role and lets whoever may manage roles (the Owner always, and Admin unless your site changed it) add, change and delete them.

- **Site roles** say what a person may do across the site. A person may hold several; their rights add together.
- **{Project} roles** say what each {member} may do inside one {project}. They are given when someone is added to it.
- **Limits** say the most a person may ever do inside any {project}, whatever {project} role they are given. Each person has exactly one.

Each line shows the role's name and description, how many **Permissions** it holds, how many people it is **Held by**, and **Edit** and **Delete**.

## The roles the site starts with

- Site roles: **Admin** runs the site (people, roles, settings, security, {projects}); **{=Member}** can start {projects} and look at open ones; **Basic** has no site-wide powers and works only in {projects} it is put in (a child, a client).
- {Project} roles: **Lead**, **Contributor**, **Commenter** and **Viewer** (see [{Members}, roles and Limits](help:members)).
- Limits: **Full** adds no limit beyond the {project} role; **Restricted** allows at most seeing, writing {comments}, uploading {files}, adding and changing one's own {items}, and marking done the {items} assigned to them.

The Owner needs no role: an Owner passes every site-wide check, and no Limit applies.

## To add a role

1. Click **Access** > **Roles and Limits**.
2. Under the list the new one belongs in, click **Add a site role** (under Site roles), **New {project} role** (under {Project} roles) or **Add a Limit** (under Limits).
3. Type its **Name**, and a **Description** if you like.
4. Tick each permission it should hold. They are in groups, each with a line saying what it allows. A module's permissions are in a group named after the module.
5. Click **Add**.

## To change a role

1. Click the role's name, or **Edit** on its line.
2. Change its name, description or ticks.
3. Click **Review changes**. The next page lists what saving will do: each permission added and removed.
4. Click **Save**, or **Back to editing**.

The change applies to everyone who holds the role, from their next page.

## To delete a role

1. Click **Delete** on its line.
2. If nobody holds it, click **Delete**. If anyone does, the page lists them: choose another role of the same kind in **Move them to**, then click **Move them and delete**.

Each move is in the [Site log](help:site-log). Deleting cannot be undone.

## Giving roles to people

- Site roles and the Limit: when adding someone on [People](help:people), or later on [Who can do what](help:access).
- {Project} roles: on each {project}'s {Members} tab (see [{Members}, roles and Limits](help:members)).

## Roles and modules

When you add a module, the easy way to let people use it is **Add suggested roles** on its line on the [Modules](help:modules) page: the page that opens lists which roles will get which of its permissions, and **Add them** does it. Nothing is taken away.

Until then, a module's permissions are in no role, so nobody can use what they allow. The Modules page says how many of each module's permissions are in no role yet. A module that suggests no roles needs its permissions ticked by hand, on each role that should have them (see "To change a role" above).

On **Roles and Limits**, a role may be marked as holding permissions **from modules switched off** (they allow nothing until the module is on again) or **no longer provided** (a module that was removed); both are kept as they are. A permission a module added since the role was last saved is marked **new, given to nobody yet**.

## Good to know

- Managing roles needs a site role that allows it. Only an Owner can make or remove an Owner (see [People](help:people)).
- A Limit lifted for someone inside one {project} is shown on [Who can do what](help:access).
