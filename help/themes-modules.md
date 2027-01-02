# Adding a theme or a module by {=folder}

This page shows how to add a theme or a module by copying {=folders} onto your host. A theme is a different look for the whole site: its colors, letters and layout. A module is an add-on that gives the site new kinds of pages, such as lessons or school records.

Most of the time you will not need this page. A module is usually added from inside the site, by uploading its zip {=file} on **Access** > **Modules** (see [Modules](help:modules)). Copy {=folders} by hand only for a theme (it has no other way in), or for a module whose zip is too large to upload.

These steps use the **{=File} Manager** in cPanel, the most common control panel (the page where you manage your website), and the bfm {=folder} you uploaded when you installed the site.

## Adding a theme

A theme comes as two {=folders} with the same name, such as autumn. One holds a {=file} called theme.json; the other holds the theme's pictures and styles. The theme's maker says which is which.

1. In the {=File} Manager, go to your home {=folder} (the house icon at the top left). Click **Upload**, choose the theme's zip {=file}, and wait until it is done. Go back to the {=File} Manager tab and click **Reload**.
2. Click the zip {=file} once, click **Extract**, then **Extract {=Files}**, and click **Reload**. You now see a new {=folder}, such as autumn. Double-click it: inside are two more, themes and public. The first {=folder} you want is autumn inside themes: it holds theme.json. The second is autumn inside public and then themes. (If the maker packed it another way, open the {=folders} until you find these two.)
3. Copy the {=folder} that holds theme.json into bfm/themes: click it once, click **Copy**, delete the path in the box, type /bfm/themes, and click **Copy {=File}(s)**.
4. Copy the other {=folder} the same way, typing /bfm/public/themes.
5. Delete what is left in your home {=folder}: the zip {=file} and the {=folders} Extract made (click each once, then **Delete**).
6. In the site, click **Access** > **Look**. The new theme is listed with a small sample, what it is for, and who made it. If it is marked **Faulty**, it lists what is wrong and cannot be chosen; send that list to the theme's maker.
7. Click **Use this theme** (see [Look](help:look)).

**To update a theme**, copy its new {=folders} over the old ones the same way. People see the change at once.

**To remove a theme**, first choose another one on **Access** > **Look**, then delete its two {=folders}: bfm/themes/ and bfm/public/themes/, each followed by the theme's name (such as bfm/themes/autumn and bfm/public/themes/autumn). If the theme in use goes missing, the site falls back to its standard look and the Look page says so.

## Adding a module

1. In the {=File} Manager, upload the module's zip {=file} to your home {=folder} and extract it, as in steps 1 and 2 of **Adding a theme**. You get one {=folder}, named with the module's short name (such as learn), with a {=file} called module.json inside.
2. Copy that {=folder} into bfm/modules: click it once, click **Copy**, delete the path in the box, type /bfm/modules, and click **Copy {=File}(s)**. Then delete the zip {=file} and the extracted {=folder} from your home {=folder}.
3. In the site, click **Access** > **Modules**. The module is listed with what it needs next:
   - **Needs its tables**, with **Make its tables** beside it;
   - **Not yet accepted**, with **Accept it** beside it;
   - **Faulty**, with what is wrong under its name: replace the {=folder} with a good copy, then open the page again;
   - **Missing a module it needs**: add that module first.
4. Click **Make its tables** (or **Accept it**). The page that opens says the site checks the module once more and gets it ready.
5. Type **Your own current password**, then click the button below it. The list now says **Done. The module is ready.**
6. When you want people to use it, click **Switch on** on its line.

Nothing from the module shows on any page until step 5. If the site could not copy the module's pictures where they belong, the page names the {=folder} to copy by hand; send that message to a technical helper.

**To update a module this way**, copy its new {=folder} over the old one in bfm/modules. The module stops showing until it is checked again. Its line on **Access** > **Modules** says **Needs updating** (with **Update its tables**) or **Its {=files} changed since they were checked** (with **Accept the changed {=files}**). Click the link, type **Your own current password**, and click the button.

## Good to know

- Uploading a module's zip on **Access** > **Modules** shows everything it brings before anything changes. Copying the {=folder} by hand skips that page, so read the module's own notes first.
- If you remove a module with **Remove from the site**, a {=folder} you copied in by hand stays: the list says **Removed; its {=folder} is still on the server** (the server is the computer at your host where the site runs). Delete its {=folders} in the {=File} Manager (bfm/modules/ and bfm/public/modules/, each followed by the module's short name, such as bfm/modules/learn and bfm/public/modules/learn), or accept it again to bring the module back.
- A theme made for others holds only looks: theme.json, stylesheets, fonts and pictures. If you find a {=file} ending in .php, .js or .tpl in one, it holds programs, and programs can do anything on your site. Add such a theme only if you know and trust its maker.
- To make a theme of your own, read THEMES.md in the release zip.
- A bundle (a set of modules that come together) never carries a theme (see [Bundles](help:bundles)).

## For a technical helper

- A theme is two {=folders} named as the theme (lower-case letters, digits, - and _, starting with a letter): themes/name/theme.json and public/themes/name (stylesheets, scripts, picture). **Access** > **Look** runs the theme check before it may be chosen (it finds faults, not bad intent: templates and scripts in a theme are code); browsers fetch changed stylesheets at once (version marks on every address).
- A module {=folder} holds module.json; copied into modules, it is checked as an upload would be, and no page uses it until the Owner confirms. The site copies its public {=files} into public/modules; if it cannot write there, the page names the {=folder} to copy by hand (the web server's user needs write access to modules and public/modules).
