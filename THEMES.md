# Making a theme

A theme changes how every page of a BlueFusionMetrics site looks: its colors, its letters, the shapes of its boxes and buttons. The site's Owner chooses it on **Access > Look**.

To change the colors you need no more than a text editor and a browser. To change shapes as well, it helps to know a little CSS. You do not need a website, a server or a database.

A theme holds four kinds of files: one short description (theme.json), stylesheets, fonts and pictures. It holds no programs, so it can change how a page looks and nothing else. It cannot read anything on the site, and it cannot add anything to a page.

- [Your first theme](#your-first-theme)
- [What is in the folder](#what-is-in-the-folder)
- [Colors](#colors)
- [Shapes](#shapes)
- [Letters](#letters)
- [Going further](#going-further)
- [What a theme must leave alone](#what-a-theme-must-leave-alone)
- [Giving your theme to others](#giving-your-theme-to-others)
- [What stays the same](#what-stays-the-same)
- [Every line of theme.json](#every-line-of-themejson)
- [Every setting](#every-setting)
- [Every part you may style](#every-part-you-may-style)

## Your first theme

1. Download the newest BlueFusionMetrics zip from https://bluefusionmetrics.com/download and unzip it. Look in its folder **extras/theme-maker**. It holds the starter theme, **my-theme**, and the preview page, **preview.html**. Keep the rest of the zip's folder too: its stylesheets help once you change shapes.
2. Copy the folder **my-theme** to a place of your own, such as your Documents folder. What you make from it is yours, under any license you like. You may delete the file STARTER-LICENSE.txt in your copy, which says so.
3. Choose a short name for your theme: small letters, digits and dashes, beginning with a letter, such as **autumn**. In your copy, rename these three folders to it:
   - my-theme (the outer folder)
   - themes/my-theme, inside it
   - public/themes/my-theme, inside it
4. Open **themes/autumn/theme.json** in a text editor (Notepad, TextEdit in plain text mode, or any code editor). Change **"name"** to your short name, exactly as the folders are named. Change **"title"** to the name people will see, such as "Autumn". Put your own name after **"author"**, and a sentence about the theme after **"description"**. Save the file.
5. Open **preview.html** in a browser: double-click it. It shows a made-up site in the starter theme.
6. Click **Choose your theme's folder** and choose your outer folder, autumn. The browser may ask whether the page may read it, or call it "uploading": nothing leaves your computer.
7. The page now shows your theme. The box above it says **The site would accept this theme**, or lists what is wrong. Under **Please look at** it lists what a site would accept and a reader might not.
8. Open **public/themes/autumn/css/colors.css**. Find the line `--bfm-accent`, change its color, and save. Do the same in the two dark blocks further down.
9. Look at the preview page. In Chrome and Edge it draws your theme again each time you save. In Firefox and Safari, choose the folder again.
10. Click through the eight pages, in Light and Dark, on **Computer**, **Tablet** and **Phone**. When you like it, click **Check every page as it is drawn**.

## What is in the folder

    autumn/
        themes/autumn/theme.json              what the theme is called and how it is set up
        public/themes/autumn/css/colors.css   its colors
        public/themes/autumn/css/look.css     its shapes and letters

The theme is the two inner folders, both named autumn. The folders around them, themes and public/themes, are there because that is where the two go on a site. Add fonts and pictures inside public/themes/autumn, in folders of your own naming. The files that theme.json names have small letters, digits, dashes, underscores and dots, and no spaces. A license file may keep its own name.

Your stylesheets load after the site's own, so you write only what you change. Everything you leave out stays as in the standard look.

## Colors

Every color on a page is a **setting**: a name such as `--bfm-accent`, with a color after it. You change the setting, and everything drawn in that color changes with it. [Every setting](#every-setting) says what each one is for.

**Each color is written three times,** because people choose Light, Dark, or "as my device is set":

1. in `:root { ... }`, for Light;
2. in `:root[data-bs-theme="dark"] { ... }`, for people who chose Dark;
3. in `:root:not([data-bs-theme="light"]) { ... }` inside `@media (prefers-color-scheme: dark) { ... }`, for people whose device is dark.

The second and the third must hold the same colors. When they differ, the preview page shows a button, **Copy the third block**: click it, and paste over the whole last block of colors.css. (The notes between the colors are not copied.)

**How a color is written:** `#rgb` or `#rrggbb`, or `#rrggbbaa` for one you can see through. Names (`red`), `rgb(...)`, `var(...)` and `color-mix(...)` are refused in a setting, because the site could not check them.

**Words must be readable.** The site compares each color of words with each background it is used on. Words need a contrast of 4.5 to 1. Five things that are not words need 3 to 1: the main button's color, the line round what the Tab key has reached, the mark on the menu, project colors, and icons of your own on the menu. Lines are not checked. A theme below these figures is refused, and the message names both settings and gives the figure:

    --bfm-link #7fb5a0 on --bfm-surface #ffffff (light) is 2.32 to 1; it needs 4.5 to 1.

To mend it, make one of the two darker or the other lighter. One pale color often gives several messages, one for each background it lies on.

**Write no color anywhere else.** Outside those three blocks, a color is always a setting: `border-color: var(--bfm-line)`, never `border-color: #ccc`. That way the same rule is right in Light and in Dark. (Rules inside `@media print` may write colors.)

If you want no dark colors at all, say `"dark": false` in theme.json and leave both dark blocks out. People who use Dark then see your shapes in the standard look's dark colors.

## Shapes

Corners, sizes and spaces are settings too, and they are written once, in `:root` in look.css: `--bfm-radius-lg` rounds the boxes, `--bfm-h1` is the size of a page's title. Try those before you write any rule.

**Write every size with its unit:** `0px`, never `0`. The site does sums with sizes, and a sum with a bare 0 in it fails.

For anything else, write a rule for a **part** of the page. [Every part you may style](#every-part-you-may-style) lists them. To find the name of something, tick **Show the names of parts under the pointer** on the preview page and point at it.

**Rules that work as they stand.** Some parts are drawn by exact rules of the site's own, and a shorter rule of yours, such as `.box { ... }`, then does nothing. These selectors (the words before the `{`) are exact enough. The starter's look.css uses two of them.

| To style | Write |
|---|---|
| the line round every box | no rule: `--side-line` and `--side-line-color`, in `:root` ("side") |
| the corners of every box | no rule: `--bfm-radius-lg`, in `:root` |
| the shadow of every box | `.boxes .box, .boxes .page-side > form, main.boot:not(.boxes)` |
| the background of a box | `.boxes .box, .boxes .page-side > form, main.boot:not(.boxes)` |
| heading bars, on pages of several boxes | `main.boxes.boot .box > :is(h2, .items-head):first-child` |
| heading bars, on pages of one box | `main.boot > h2:not(.visually-hidden), main.boot > section > h2:first-child:not(.visually-hidden), main.boot .items-head` |
| the line of the menu you are on | `.side-on > a, .side-on > a:hover` |
| the project or page you are on, in a list the menu folds out | `.side-sub a[aria-current]` |
| the colored line under the header ("side") | `.arranged-side .site-bar::after` |
| the open tab | `.nav-underline .nav-link.active` |
| every label | `.tone, .badge, .row-late, main.boot .people-state .badge` |
| the main button | `.btn-primary, .btn-primary:hover` |
| the page behind everything ("side") | `.arranged-side` |

    @media screen {
      .boxes .box,
      .boxes .page-side > form,
      main.boot:not(.boxes) {
        box-shadow: 0 4px 0 var(--bfm-line);
      }
    }

- **Put rules inside `@media screen { ... }`.** A printed page then stays plain black on white.
- **On a page of one box, the title lies inside the box's own element** (main), at its top, on a flat band in the color `--bfm-bg`. So give main no border: one at its top would stand over the title. Use the two settings in the table. If you draw a gradient behind the page, keep it flat in `--bfm-bg` for the first 14rem, or the band shows.
- **If a rule still does nothing,** the site's own rule for that part is more exact than yours. Open the site's stylesheets in the zip, find the part, and copy its selector. They are in public/themes/default/css: app.css has the parts themselves, arrange-side.css and arrange-top.css where they sit.
- **Put a pattern on `::before` or `::after`,** not on a part that has words in it. Words on a pattern are hard to read, and the preview page cannot always tell a strip beside them from a background behind them.
- **Three widths matter.** From 992 pixels the menu stands at the left. Below that, it is a panel that the **Menu** button opens: click it on the preview page, in Tablet and Phone, and look. Rules for the standing menu alone go inside `@media (min-width: 992px) { ... }`. Below 768 pixels the two columns become one. Nothing may be wider than the window at 360.
- **Buttons and labels are Bootstrap 5.3's.** Their size and corners are easiest to change through Bootstrap's own settings on the part, such as `.btn { --bs-btn-border-radius: 999px; }`.

**Where the menu is** is your choice, in theme.json: `"arrangement": "side"` puts it down the left, `"arrangement": "top"` along the top. The two are drawn from different parts: those marked "side" or "top" in the lists below are only in that one. A theme has one of the two, so you style only that one.

## Letters

A page loads nothing from another address, so a font from Google Fonts or the like cannot be linked. Put its file in your theme:

1. Get the font as .woff2 files, and make sure its license lets you pass it on. Most fonts under the SIL Open Font License do. https://fontsource.org has many such fonts as .woff2 files with their license; Google Fonts gives most people .ttf files, which are larger and work too (write `format("truetype")`).
2. Put the files in public/themes/autumn/fonts, with the font's license file beside them. Take the weights 500 and 600 if there are two to choose: the site uses both. Files marked "latin" hold English and the languages of western Europe; "latin-ext" holds the letters of Polish, Czech, Turkish and the like.
3. In look.css, name the font and use it. The starter's look.css has these lines ready, in a comment:

       @font-face {
         font-family: "My Font";
         font-weight: 600;
         font-display: swap;
         src: url("../fonts/my-font-600.woff2") format("woff2");
       }

       :root {
         --bfm-font-head: "My Font", system-ui, sans-serif;
       }

   Write one `@font-face` for each file.

`--bfm-font-head` is used for titles, the menu and buttons when the menu is at the left (weights 500 and 600). `--bfm-font` is used for all other words. Keep `system-ui, sans-serif` at the end: a letter your font lacks then comes from the reader's own device.

## Going further

**Shades that run from one color to another.** A gradient needs a second color, and that is a setting as well. Name it after the background it goes with, ending in -2 to -9: `--bfm-surface-2` is the other end of `--bfm-surface`. Like every color, write it in all three blocks of colors.css. The site then checks words on both ends.

    @media screen {
      .boxes .box,
      .boxes .page-side > form,
      main.boot:not(.boxes) {
        background: linear-gradient(var(--bfm-surface), var(--bfm-surface-2));
      }
    }

**Colors of your own,** for anything the settings do not have, begin `--bfm-own-`: `--bfm-own-ribbon`. Like every color, they go in all three blocks.
- If words stand on it, name their color too, `--bfm-own-ribbon-ink`, and the site checks the two together. `-muted`, `-link` and `-bad` work the same way, beside an `-ink`.
- If it is a mark or an icon drawn on the menu, begin its name `--bfm-own-menu-`, and it is checked there.

**How it starts.** `"starts": "dark"` in theme.json shows the theme dark to everyone who has not chosen Light or Dark. Left out, it follows each person's device.

**When the Owner chooses colors.** With the menu at the left, an Owner may choose four colors of their own: header, menu, buttons and highlight. The site works out every setting from them. Your shapes stay, and your colors give way. Three lines of theme.json help it along, and all three may be left out:

    "colors": {"header": "#17352b", "menu": "#17352b", "buttons": "#1c6b4b", "highlight": "#f2b134"},
    "follows": {"buttons": ["own-ribbon"], "highlight": ["own-menu-star"]},
    "paper": {"header": 0.07}

- `"colors"`: the four your theme was drawn in, where the Owner's choice starts from.
- `"follows"`: which of the four each `--bfm-own-` color goes with, written without `--bfm-`. When the Owner changes that one, yours changes with it, as much lighter or darker as it was. One you do not name keeps your color, whatever the Owner chooses.
- `"paper"`: which of the four tints the page behind the boxes, and how strongly. 0.07 is a breath of it, 0.4 is plainly that color.

The preview page cannot show an Owner's four colors. Only a site can, on Access > Look.

With the menu along the top, an Owner may choose one accent color instead.

**A picture for Access > Look.** On the preview page choose **Light** and **Computer**, and take a screenshot of the page shown. Crop it to a shape of 8 by 5 from the top left corner, make it 560 by 350 pixels, and save it as PNG, JPEG or WebP in public/themes/autumn. Then name it in theme.json: `"picture": "picture.png"`. Without one, the site shows a small live page in your theme, which is good too.

**If you have a site,** copy the two inner folders onto it: themes/autumn into the site's themes folder, and public/themes/autumn into its public/themes folder. Then open **Access > Look**. To see every page of the site in it, choose it there.

## What a theme must leave alone

A stylesheet can hide or move anything, so these are up to you:

- **Hide nothing people need:** the menu, the login form, buttons, a message that something went wrong, or the band that says you are acting for someone else.
- **Keep the line round whatever the Tab key has reached.** People who cannot use a mouse find their way by it. Change its color with `--bfm-focus`, and never write `outline: none`. `clip-path` and `overflow: hidden` can cut it off: take them away again for `:focus-visible`.
- **Say nothing by color alone,** and take no words away from a label.
- **Put no words into a page** with `content: "..."`. A site may be in another language, and may call its projects something else.
- **Keep to your own folder.** A font, picture or stylesheet from another address does not load.

If a theme goes wrong on a site, its Owner can always get back: Access > Look, and the login page on the way to it, are drawn in the standard look whatever theme is in use. The address is the site's own, with /admin/settings/look after it.

## Giving your theme to others

1. On the preview page, read **Please look at**. When there is nothing to look at, it is not shown. Then click **Check every page as it is drawn** once more.
2. Set `"version"` in theme.json. When you change the theme later, make it higher: 1.0.1, 1.1.0.
3. Say in `"licence"` what others may do with it, in place of "Your license". The choice is yours: the starter theme asks nothing of you. (The line is spelled "licence".) If it has a font in it, name both: `"MIT; the font OFL-1.1"`. Put the license's text in the outer folder, as a file named LICENSE, and a copy in public/themes/autumn, since only the two inner folders go onto a site. https://choosealicense.com has the texts.
4. Zip the outer folder, autumn. Zip the folder itself, not the files in it, and keep both inner folders named exactly as in theme.json.
5. Beside the zip, give people these lines:

       Unzip it. Copy the folder themes/autumn into your site's themes folder,
       and public/themes/autumn into your site's public/themes folder.
       Then click Access > Look, and Use this theme.
       Click by click: Help, "Adding a theme or a module by folder".

Use no name, logo or picture that belongs to someone else.

## What stays the same

Through every version 1.x of BlueFusionMetrics:

- the names of the settings, of the lines of theme.json and of the parts listed below stay as they are;
- a setting that is new in a later version always has a standard value, so a theme that does not know it goes on working.

Names that are not listed here, which you will find in the site's stylesheets, may change in any version. So may the order of things inside a part, and the standard values. Look at your theme on the preview page of each new version: it is made from that version's own pages.

A theme may hold page templates and scripts as well, for someone who runs their own site and copies them onto the server. Those are code. They are not covered here, and nothing about them is promised.

## Every line of theme.json

<!-- table: fields -->

| Line | What it says |
|---|---|
| `name` | the theme's short name, the same as its two folders: a small letter first, then small letters, digits, - and _, at most 50 |
| `title` | the name people see on Access > Look, at most 80 characters |
| `version` | this theme's own version, three whole numbers: "1.0.0" |
| `description` | one or two sentences about it, at most 500 characters |
| `author` | who made it |
| `licence` | what others may do with it: "Apache-2.0", "MIT", "All rights reserved"; with a font in it, both: "MIT; the font OFL-1.1" |
| `needs` | the oldest BlueFusionMetrics it works on. Leave the number the starter theme has, which is the version you made it with |
| `styles` | its stylesheets, in the order they load, as paths inside its folder in public/themes |
| `dark` | true if it has colors for Dark, false if it has only light ones |
| `arrangement` | "side" for the menu at the left, "top" for the menu along the top; "top" if left out |
| `starts` | may be left out. How it looks for anyone who has not chosen Light or Dark: "light", "dark", or "device" (as their device is set) |
| `picture` | may be left out. A PNG, JPEG or WebP of a page, 560 by 350, for Access > Look. Without one the site draws the theme itself. If you name one that is not there, the theme is faulty |
| `colors` | may be left out, "side" only. The four colors the theme was drawn in, where an Owner's own four start from: {"header": "#123456", "menu": "#123456", "buttons": "#123456", "highlight": "#123456"} |
| `follows` | may be left out, "side" only. Which of those four each color setting of your own goes with, without --bfm-: {"buttons": ["own-glow"]}. One you do not name keeps your color whatever the Owner chooses |
| `paper` | may be left out, "side" only. Which of those four tints the page, and how strongly, from above 0 to 1: {"menu": 0.3} |
| `scripts` | not for themes you give to others: a script is code |

<!-- end -->

## Every setting

"Light" and "Dark" are the standard look's colors, which your theme has until it sets its own.

<!-- table: settings -->

**The page**

| Setting | What it is for | Light | Dark |
|---|---|---|---|
| `--bfm-bg` | the page behind the boxes | `#ebf0f7` | `#0e131a` |
| `--bfm-surface` | the boxes | `#ffffff` | `#161d27` |
| `--bfm-surface-sunk` | heading bars, and what lies a little deeper than a box | `#f0f4fa` | `#1d2531` |
| `--bfm-inverse` | behind a film shown on a page: dark in Light, light in Dark | `#14284a` | `#e9eff7` |
| `--bfm-ink` | the words | `#17202b` | `#e5ebf3` |
| `--bfm-ink-muted` | quieter words: dates, who, how many | `#526175` | `#9babbf` |
| `--bfm-ink-inverse` | words on --bfm-inverse (nothing uses it yet) | `#f3f6fb` | `#161d27` |
| `--bfm-line` | thin lines between rows and round boxes | `#d6dfeb` | `#263142` |
| `--bfm-line-strong` | lines round fields and quieter buttons | `#b6c4d7` | `#374459` |
| `--bfm-line-inverse` | a faint edge on --bfm-inverse (nothing uses it yet) | `#ffffff14` | `#0000001f` |

**Buttons and links**

| Setting | What it is for | Light | Dark |
|---|---|---|---|
| `--bfm-accent` | the main button, the line under the open tab | `#1557c2` | `#5a9bff` |
| `--bfm-accent-ink` | words on --bfm-accent | `#ffffff` | `#09101b` |
| `--bfm-link` | links | `#1557c2` | `#82b4ff` |
| `--bfm-link-hover` | a link under the pointer | `#0d3d8c` | `#b0cfff` |
| `--bfm-focus` | the line round what the Tab key has reached | `#1557c2` | `#82b4ff` |

**Good, watch, problem, information**

| Setting | What it is for | Light | Dark |
|---|---|---|---|
| `--bfm-ok` | on track, done | `#1d7834` | `#5cc96e` |
| `--bfm-ok-ink` | words on --bfm-ok | `#ffffff` | `#09101b` |
| `--bfm-ok-soft` | a pale box of it | `#e4f3e7` | `#15291c` |
| `--bfm-warn` | at risk | `#ad5100` | `#ffa35c` |
| `--bfm-warn-ink` | words on --bfm-warn | `#ffffff` | `#09101b` |
| `--bfm-warn-soft` | a pale box of it | `#fcede0` | `#32240f` |
| `--bfm-bad` | overdue, late, delete, a fault | `#c42b29` | `#ff7577` |
| `--bfm-bad-ink` | words on --bfm-bad | `#ffffff` | `#09101b` |
| `--bfm-bad-soft` | a pale box of it | `#fbeaea` | `#381a1c` |
| `--bfm-info` | information | `#1d62bd` | `#6aa6f5` |
| `--bfm-info-ink` | words on --bfm-info | `#ffffff` | `#09101b` |
| `--bfm-info-soft` | a pale box of it | `#e5eefa` | `#16243a` |
| `--bfm-note-bg` | the note box | `#fff8e1` | `#2f2814` |
| `--bfm-note-line` | the line round it | `#efdca2` | `#4a4020` |
| `--bfm-note-ink` | words in it | `#674f00` | `#e8c25a` |

**The header**

| Setting | What it is for | Light | Dark |
|---|---|---|---|
| `--bfm-bar-bg` | the header (the bar along the top, in "top") | `#1557c2` | `#123068` |
| `--bfm-bar-ink` | the site's name in it | `#ffffff` | `#ffffff` |
| `--bfm-bar-link` | its links | `#e2ebfb` | `#c3d7fa` |
| `--bfm-bar-link-hover` | a link in it under the pointer | `#ffffff` | `#ffffff` |
| `--bfm-bar-line` | the line under it, in "top" | `#1557c2` | `#123068` |
| `--bfm-bar-muted` | quieter words in it, and the line round its buttons | `#d0def7` | `#b2c6ea` |
| `--bfm-logo-bg` | the patch behind the site's logo, in "side": keep it light, since most logos are drawn for white | `#ffffff` | `#ffffff` |

**The menu at the left ("side" only)**

| Setting | What it is for | Light | Dark |
|---|---|---|---|
| `--bfm-menu-bg` | the menu | `#14284a` | `#0a1322` |
| `--bfm-menu-ink` | the line you are on | `#ffffff` | `#ffffff` |
| `--bfm-menu-link` | its other lines | `#d3dff2` | `#ccd9ee` |
| `--bfm-menu-link-hover` | a line under the pointer | `#ffffff` | `#ffffff` |
| `--bfm-menu-muted` | quieter words in it | `#a3b6d4` | `#93a5c1` |
| `--bfm-menu-line` | thin lines in it | `#2a416a` | `#223049` |
| `--bfm-menu-here` | behind the line you are on | `#234074` | `#1a2a45` |
| `--bfm-mark` | the mark beside the line you are on | `#ff9326` | `#ff9a33` |
| `--bfm-count-bg` | the count of unread notifications | `#ff9326` | `#ff9a33` |
| `--bfm-count-ink` | the number in it | `#1d1000` | `#1d1000` |

**The colors a project may have**

| Setting | What it is for | Light | Dark |
|---|---|---|---|
| `--bfm-project-red` | red | `#d32f2f` | `#f26b6b` |
| `--bfm-project-orange` | orange | `#e65100` | `#ff8a3d` |
| `--bfm-project-amber` | amber | `#b26a00` | `#f0a92e` |
| `--bfm-project-yellow` | yellow | `#8f7a00` | `#e8d23a` |
| `--bfm-project-lime` | lime | `#5b8c00` | `#a3d94a` |
| `--bfm-project-green` | green | `#2e7d32` | `#5cc46a` |
| `--bfm-project-teal` | teal | `#00796b` | `#3cc1b0` |
| `--bfm-project-cyan` | cyan | `#0083a3` | `#4fc8e8` |
| `--bfm-project-blue` | blue | `#1e63c4` | `#6aa2f2` |
| `--bfm-project-indigo` | indigo | `#3f4fb3` | `#8c96f0` |
| `--bfm-project-purple` | purple | `#7b3fb0` | `#c08af0` |
| `--bfm-project-gray` | gray | `#6b7280` | `#9aa4b0` |

**Shadows**

| Setting | What it is for | Standard |
|---|---|---|
| `--bfm-shadow-1` | under a box | `0 1px 2px #1018281a` |
| `--bfm-shadow-2` | under a list that opens | `0 1px 2px #1018281a, 0 6px 16px -4px #1018282e` |
| `--bfm-shadow-3` | under what lies over the page | `0 1px 3px #1018281f, 0 12px 28px -6px #10182838` |

**Letters**

| Setting | What it is for | Standard |
|---|---|---|
| `--bfm-font` | the words of every page | `system-ui, -apple-system, "Segoe UI", Roboto, sans-serif` |
| `--bfm-font-head` | titles, menu and buttons, in "side" | `"Poppins", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif` |
| `--bfm-font-mono` | code | `ui-monospace, "Cascadia Mono", "Segoe UI Mono", Menlo, monospace` |
| `--bfm-text-xs` | the smallest words (nothing uses it yet) | `0.75rem` |
| `--bfm-text-sm` | small words | `0.8125rem` |
| `--bfm-text-base` | ordinary words | `1rem` |
| `--bfm-text-lg` | larger words | `1.125rem` |
| `--bfm-h1` | a page's title | `1.4rem`; in "side" `1.75rem` |
| `--bfm-h2` | a heading | `1.2rem`; in "side" `1.1875rem` |
| `--bfm-h3` | a smaller heading | `1.05rem` |
| `--bfm-line-height` | the height of a line of text | `1.55` |
| `--bfm-line-height-tight` | the same in titles | `1.25` |

**Shapes and sizes**

| Setting | What it is for | Standard |
|---|---|---|
| `--bfm-radius-sm` | rounded corners of small things | `4px` |
| `--bfm-radius` | of buttons and fields | `6px` |
| `--bfm-radius-lg` | of boxes | `10px` |
| `--side-line` | how thick the line round a box is, in "side" | `1px` |
| `--side-line-color` | its color, in "side": one of the color settings, in var( ) | `var(--bfm-line)` |
| `--bfm-box-pad` | the space inside a box | `1.5rem`; in "side" `1.25rem` |
| `--bfm-head-bar-height` | how high a heading bar is | `3.0625rem`; in "side" `2.875rem` |
| `--bfm-head-bar-size` | its letters | `1.375rem`; in "side" `1.0625rem` |
| `--bfm-side-bar-height` | the same in the narrow column | `1.9375rem`; in "side" `2.25rem` |
| `--bfm-side-bar-size` | its letters there | `0.9375rem` |
| `--bfm-frame-width` | the widest the page gets | `73.125rem`; in "side" `100rem` |
| `--bfm-menu-width` | the menu's width, in "side" | `17.5rem` |
| `--bfm-side-width` | the narrow column's width | `19.5rem` |
| `--bfm-page-width` | the longest a line of text or a form runs | `44rem` |
| `--bfm-column-width` | the login box's width | `24rem` |
| `--bfm-space-1` | the smallest space between things | `0.25rem` |
| `--bfm-space-2` | a small one | `0.5rem` |
| `--bfm-space-3` | a middling one | `0.75rem` |
| `--bfm-space-4` | an ordinary one | `1rem` |
| `--bfm-space-6` | a wide one | `1.5rem` |
| `--bfm-focus-width` | how thick the line round what the Tab key has reached is | `2px` |
| `--bfm-duration-fast` | how long a quick change takes | `110ms` |
| `--bfm-duration` | how long a slower one takes | `180ms` |
| `--bfm-ease` | how it runs | `cubic-bezier(0.2, 0, 0.2, 1)` |

<!-- end -->

## Every part you may style

In a stylesheet, each name has a dot before it: `.box`.

<!-- table: parts -->

**The header**

| Class | What it is |
|---|---|
| `.site-bar` | the whole header |
| `.site-name` | the site's name in it, with the logo if there is one |
| `.site-logo` | the logo |
| `.site-search` | the search box |
| `.site-menu` | on a phone, what the Menu button opens |
| `.site-user` | the links at its right, in "top" |
| `.side-user` | the links at its right, in "side" |
| `.menu-switch` | the button Hide menu, in "side" |
| `.notify-count` | the count of unread notifications |

**The menu at the left ("side" only)**

| Class | What it is |
|---|---|
| `.side-menu` | the whole menu |
| `.side-find` | the box Find projects at its top |
| `.side-part` | one of its two parts, Work and Site |
| `.side-item` | a line of it, with the list it folds out; the line itself is .side-item > a |
| `.side-on` | on the side-item you are in, its list included; the line itself is .side-on > a |
| `.side-icon` | a line's icon |
| `.side-count` | the number at a line's end |
| `.side-fold` | a list a line folds out |
| `.side-sub` | that list; the project or page you are on in it is .side-sub a[aria-current] |
| `.side-foot` | the foot of the menu |
| `.side-next` | what is due next, in the foot |
| `.side-me` | the person, in the foot |
| `.side-initials` | the round mark with the person's initials |

**The page and its title**

| Class | What it is |
|---|---|
| `.arranged-side` | on the body element when the menu is at the left |
| `.site-page` | everything beside the menu, in "side"; it ends where the page's content ends |
| `.boot` | the page itself (on the main element) |
| `.boxes` | on main too when the page is made of several boxes. Without it the whole page is one box, and main is that box |
| `.auth` | on main when it is a login page |
| `.page-title` | a page's title and what stands beside it, in "side" |
| `.project-head` | the same on a project's pages |
| `.title-tile` | the round tile with an icon before the title |
| `.title-number` | a number beside the title (3 due this week) |
| `.title-number-late` | the one that says overdue |
| `.nav-underline` | the tabs under the title |
| `.nav-link` | one tab; the open one is .nav-link.active |

**Boxes**

| Class | What it is |
|---|---|
| `.box` | one box of a page |
| `.page-main` | the wide column |
| `.page-side` | the narrow column |
| `.items-head` | the heading bar over a list of items, with its links. Most heading bars are a plain h2: see "Rules that work as they stand" |
| `.button-row` | a row of buttons |

**Lists**

| Class | What it is |
|---|---|
| `.ptree` | the list of projects |
| `.items` | the list of items |
| `.due-list` | Due for you |
| `.discussion-list` | the list of discussions |
| `.file-list` | the list of files |
| `.folder-list` | the list of folders |
| `.comment-list` | the comments |
| `.feed` | recent activity |
| `.feed-line` | one line of it |
| `.tick` | the box that marks an item done |
| `.pcolor` | a project's color |
| `.pmeta` | quieter words in a line (who, how many) |
| `.pmeta-overdue` | a date that has passed |
| `.row-late` | the label Overdue |
| `.tone` | a status label; with tone-good, tone-watch, tone-problem or tone-paused |
| `.tag-badge` | a tag |

**Forms**

| Class | What it is |
|---|---|
| `.form-label` | the words over a field |
| `.form-control` | a field to write in |
| `.form-select` | a list to choose from |
| `.form-check-input` | a box to tick, or a round button |
| `.form-text` | the small words under a field |
| `.btn-danger` | a button that deletes |

<!-- end -->

**What modules use as well**

Modules add pages of their own, such as lessons and school records, and bring no colors. They use these parts, which the site draws from your settings:

<!-- table: modules -->

| Class | What it is |
|---|---|
| `.table` | a table: on its box, a line under each row, column headings in the quieter text color |
| `.table-responsive` | a div around a table, which then scrolls sideways inside its box when it is wider than the screen |
| `.text-end` | text set to the right (numbers in a table column) |
| `.text-nowrap` | text kept on one line |
| `.card` | a box on the page, its edge in the settings' line color (a quiz's question) |
| `.card-body` | the inside of a card, with the box's inner space |
| `.alert` | a notice box; with one of the four tones below |
| `.alert-info` | a notice that informs |
| `.alert-success` | a notice that something is done |
| `.alert-warning` | a notice that asks for care (the note box's colors) |
| `.alert-danger` | a notice of a problem |
| `.badge` | a small pill beside words (a state: finished, not yet); with one of the five tones below |
| `.text-bg-secondary` | a quiet badge (not yet, none) |
| `.text-bg-success` | a good badge (finished, passed) |
| `.text-bg-warning` | a badge that asks for care (due soon) |
| `.text-bg-danger` | a badge for a problem (overdue) |
| `.text-bg-info` | a badge that informs |
| `.btn` | a link drawn as a button; with btn-primary or btn-secondary |
| `.btn-primary` | the page's main button (one a page) |
| `.btn-secondary` | any other button |
| `.btn-sm` | a smaller button (beside a line: Change) |
| `.text-muted` | text in the quieter color (a line saying what a page is for) |
| `.small` | smaller text |
| `.list-unstyled` | a list with no bullets or numbers and no indent (a list of boxes) |
| `.visually-hidden` | words for screen readers only (a column heading over a column of links) |
| `.note` | the note box, in the settings' note colors: a remark the reader should not miss |
| `.no-print` | left out when the page is printed (a "how to print" line) |

<!-- end -->
