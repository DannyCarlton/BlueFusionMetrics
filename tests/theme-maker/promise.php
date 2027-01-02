<?php
declare(strict_types=1);

/**
 * What people who make themes may count on (LOOK Part 7, LOOK-Q15 A, Danny
 * 2026-12-29): these names stay the same through every 1.x version, and a
 * new setting always has a standard value, so a theme made once goes on
 * working.
 *
 * NEVER TAKE A LINE OUT OF IT OR RENAME ONE BEFORE 2.0. tests/theme-maker.php
 * (run by bin/template-selftest.php) fails when a name here is no longer the
 * site's, and when one that was promised in 1.4.0 is missing here. A new name
 * may be added at the end of its group; the promise then covers it too.
 *
 * tests/theme-maker/build.php writes the tables of THEMES.md and the names the
 * preview page shows from this file.
 *
 *   fields    theme.json's lines
 *   settings  the color, size and lettering settings of tokens.css, with what
 *             each is for; --side-line and --side-line-color are
 *             arrange-side.css's
 *   parts     class names of page parts a theme may style
 *   modules   taken from core/Template/ModuleClasses::NAMES, promised to
 *             modules already
 */
return [
	'fields' => [
		'name'        => 'the theme\'s short name, the same as its two folders: a small letter first, then small letters, digits, - and _, at most 50',
		'title'       => 'the name people see on Access > Look, at most 80 characters',
		'version'     => 'this theme\'s own version, three whole numbers: "1.0.0"',
		'description' => 'one or two sentences about it, at most 500 characters',
		'author'      => 'who made it',
		'licence'     => 'what others may do with it: "Apache-2.0", "MIT", "All rights reserved"; with a font in it, both: "MIT; the font OFL-1.1"',
		'needs'       => 'the oldest BlueFusionMetrics it works on. Leave the number the starter theme has, which is the version you made it with',
		'styles'      => 'its stylesheets, in the order they load, as paths inside its folder in public/themes',
		'dark'        => 'true if it has colors for Dark, false if it has only light ones',
		'arrangement' => '"side" for the menu at the left, "top" for the menu along the top; "top" if left out',
		'starts'      => 'may be left out. How it looks for anyone who has not chosen Light or Dark: "light", "dark", or "device" (as their device is set)',
		'picture'     => 'may be left out. A PNG, JPEG or WebP of a page, 560 by 350, for Access > Look. Without one the site draws the theme itself. If you name one that is not there, the theme is faulty',
		'colors'      => 'may be left out, "side" only. The four colors the theme was drawn in, where an Owner\'s own four start from: {"header": "#123456", "menu": "#123456", "buttons": "#123456", "highlight": "#123456"}',
		'follows'     => 'may be left out, "side" only. Which of those four each color setting of your own goes with, without --bfm-: {"buttons": ["own-glow"]}. One you do not name keeps your color whatever the Owner chooses',
		'paper'       => 'may be left out, "side" only. Which of those four tints the page, and how strongly, from above 0 to 1: {"menu": 0.3}',
		'scripts'     => 'not for themes you give to others: a script is code',
		],

	'settings' => [
		'The page' => [
			'--bfm-bg'            => 'the page behind the boxes',
			'--bfm-surface'       => 'the boxes',
			'--bfm-surface-sunk'  => 'heading bars, and what lies a little deeper than a box',
			'--bfm-inverse'       => 'behind a film shown on a page: dark in Light, light in Dark',
			'--bfm-ink'           => 'the words',
			'--bfm-ink-muted'     => 'quieter words: dates, who, how many',
			'--bfm-ink-inverse'   => 'words on --bfm-inverse (nothing uses it yet)',
			'--bfm-line'          => 'thin lines between rows and round boxes',
			'--bfm-line-strong'   => 'lines round fields and quieter buttons',
			'--bfm-line-inverse'  => 'a faint edge on --bfm-inverse (nothing uses it yet)',
			],
		'Buttons and links' => [
			'--bfm-accent'        => 'the main button, the line under the open tab',
			'--bfm-accent-ink'    => 'words on --bfm-accent',
			'--bfm-link'          => 'links',
			'--bfm-link-hover'    => 'a link under the pointer',
			'--bfm-focus'         => 'the line round what the Tab key has reached',
			],
		'Good, watch, problem, information' => [
			'--bfm-ok'            => 'on track, done',
			'--bfm-ok-ink'        => 'words on --bfm-ok',
			'--bfm-ok-soft'       => 'a pale box of it',
			'--bfm-warn'          => 'at risk',
			'--bfm-warn-ink'      => 'words on --bfm-warn',
			'--bfm-warn-soft'     => 'a pale box of it',
			'--bfm-bad'           => 'overdue, late, delete, a fault',
			'--bfm-bad-ink'       => 'words on --bfm-bad',
			'--bfm-bad-soft'      => 'a pale box of it',
			'--bfm-info'          => 'information',
			'--bfm-info-ink'      => 'words on --bfm-info',
			'--bfm-info-soft'     => 'a pale box of it',
			'--bfm-note-bg'       => 'the note box',
			'--bfm-note-line'     => 'the line round it',
			'--bfm-note-ink'      => 'words in it',
			],
		'The header' => [
			'--bfm-bar-bg'         => 'the header (the bar along the top, in "top")',
			'--bfm-bar-ink'        => 'the site\'s name in it',
			'--bfm-bar-link'       => 'its links',
			'--bfm-bar-link-hover' => 'a link in it under the pointer',
			'--bfm-bar-line'       => 'the line under it, in "top"',
			'--bfm-bar-muted'      => 'quieter words in it, and the line round its buttons',
			'--bfm-logo-bg'        => 'the patch behind the site\'s logo, in "side": keep it light, since most logos are drawn for white',
			],
		'The menu at the left ("side" only)' => [
			'--bfm-menu-bg'         => 'the menu',
			'--bfm-menu-ink'        => 'the line you are on',
			'--bfm-menu-link'       => 'its other lines',
			'--bfm-menu-link-hover' => 'a line under the pointer',
			'--bfm-menu-muted'      => 'quieter words in it',
			'--bfm-menu-line'       => 'thin lines in it',
			'--bfm-menu-here'       => 'behind the line you are on',
			'--bfm-mark'            => 'the mark beside the line you are on',
			'--bfm-count-bg'        => 'the count of unread notifications',
			'--bfm-count-ink'       => 'the number in it',
			],
		'The colors a project may have' => [
			'--bfm-project-red'    => 'red', '--bfm-project-orange' => 'orange', '--bfm-project-amber' => 'amber',
			'--bfm-project-yellow' => 'yellow', '--bfm-project-lime' => 'lime', '--bfm-project-green' => 'green',
			'--bfm-project-teal'   => 'teal', '--bfm-project-cyan' => 'cyan', '--bfm-project-blue' => 'blue',
			'--bfm-project-indigo' => 'indigo', '--bfm-project-purple' => 'purple', '--bfm-project-gray' => 'gray',
			],
		'Shadows' => [
			'--bfm-shadow-1' => 'under a box',
			'--bfm-shadow-2' => 'under a list that opens',
			'--bfm-shadow-3' => 'under what lies over the page',
			],
		'Letters' => [
			'--bfm-font'      => 'the words of every page',
			'--bfm-font-head' => 'titles, menu and buttons, in "side"',
			'--bfm-font-mono' => 'code',
			'--bfm-text-xs'   => 'the smallest words (nothing uses it yet)', '--bfm-text-sm' => 'small words', '--bfm-text-base' => 'ordinary words', '--bfm-text-lg' => 'larger words',
			'--bfm-h1'        => 'a page\'s title', '--bfm-h2' => 'a heading', '--bfm-h3' => 'a smaller heading',
			'--bfm-line-height' => 'the height of a line of text', '--bfm-line-height-tight' => 'the same in titles',
			],
		'Shapes and sizes' => [
			'--bfm-radius-sm' => 'rounded corners of small things', '--bfm-radius' => 'of buttons and fields', '--bfm-radius-lg' => 'of boxes',
			'--side-line'       => 'how thick the line round a box is, in "side"',
			'--side-line-color' => 'its color, in "side": one of the color settings, in var( )',
			'--bfm-box-pad'     => 'the space inside a box',
			'--bfm-head-bar-height' => 'how high a heading bar is', '--bfm-head-bar-size' => 'its letters',
			'--bfm-side-bar-height' => 'the same in the narrow column', '--bfm-side-bar-size' => 'its letters there',
			'--bfm-frame-width'  => 'the widest the page gets', '--bfm-menu-width' => 'the menu\'s width, in "side"', '--bfm-side-width' => 'the narrow column\'s width',
			'--bfm-page-width'   => 'the longest a line of text or a form runs', '--bfm-column-width' => 'the login box\'s width',
			'--bfm-space-1' => 'the smallest space between things', '--bfm-space-2' => 'a small one', '--bfm-space-3' => 'a middling one', '--bfm-space-4' => 'an ordinary one', '--bfm-space-6' => 'a wide one',
			'--bfm-focus-width'  => 'how thick the line round what the Tab key has reached is',
			'--bfm-duration-fast' => 'how long a quick change takes', '--bfm-duration' => 'how long a slower one takes', '--bfm-ease' => 'how it runs',
			],
		],

	'parts' => [
		'The header' => [
			'site-bar'       => 'the whole header',
			'site-name'      => 'the site\'s name in it, with the logo if there is one',
			'site-logo'      => 'the logo',
			'site-search'    => 'the search box',
			'site-menu'      => 'on a phone, what the Menu button opens',
			'site-user'      => 'the links at its right, in "top"',
			'side-user'      => 'the links at its right, in "side"',
			'menu-switch'    => 'the button Hide menu, in "side"',
			'notify-count'   => 'the count of unread notifications',
			],
		'The menu at the left ("side" only)' => [
			'side-menu'      => 'the whole menu',
			'side-find'      => 'the box Find projects at its top',
			'side-part'      => 'one of its two parts, Work and Site',
			'side-item'      => 'a line of it, with the list it folds out; the line itself is .side-item > a',
			'side-on'        => 'on the side-item you are in, its list included; the line itself is .side-on > a',
			'side-icon'      => 'a line\'s icon',
			'side-count'     => 'the number at a line\'s end',
			'side-fold'      => 'a list a line folds out',
			'side-sub'       => 'that list; the project or page you are on in it is .side-sub a[aria-current]',
			'side-foot'      => 'the foot of the menu',
			'side-next'      => 'what is due next, in the foot',
			'side-me'        => 'the person, in the foot',
			'side-initials'  => 'the round mark with the person\'s initials',
			],
		'The page and its title' => [
			'arranged-side'  => 'on the body element when the menu is at the left',
			'site-page'      => 'everything beside the menu, in "side"; it ends where the page\'s content ends',
			'boot'           => 'the page itself (on the main element)',
			'boxes'          => 'on main too when the page is made of several boxes. Without it the whole page is one box, and main is that box',
			'auth'           => 'on main when it is a login page',
			'page-title'     => 'a page\'s title and what stands beside it, in "side"',
			'project-head'   => 'the same on a project\'s pages',
			'title-tile'     => 'the round tile with an icon before the title',
			'title-number'   => 'a number beside the title (3 due this week)',
			'title-number-late' => 'the one that says overdue',
			'nav-underline'  => 'the tabs under the title',
			'nav-link'       => 'one tab; the open one is .nav-link.active',
			],
		'Boxes' => [
			'box'            => 'one box of a page',
			'page-main'      => 'the wide column',
			'page-side'      => 'the narrow column',
			'items-head'     => 'the heading bar over a list of items, with its links. Most heading bars are a plain h2: see "Rules that work as they stand"',
			'button-row'     => 'a row of buttons',
			],
		'Lists' => [
			'ptree'          => 'the list of projects',
			'items'          => 'the list of items',
			'due-list'       => 'Due for you',
			'discussion-list' => 'the list of discussions',
			'file-list'      => 'the list of files',
			'folder-list'    => 'the list of folders',
			'comment-list'   => 'the comments',
			'feed'           => 'recent activity',
			'feed-line'      => 'one line of it',
			'tick'           => 'the box that marks an item done',
			'pcolor'         => 'a project\'s color',
			'pmeta'          => 'quieter words in a line (who, how many)',
			'pmeta-overdue'  => 'a date that has passed',
			'row-late'       => 'the label Overdue',
			'tone'           => 'a status label; with tone-good, tone-watch, tone-problem or tone-paused',
			'tag-badge'      => 'a tag',
			],
		'Forms' => [
			'form-label'     => 'the words over a field',
			'form-control'   => 'a field to write in',
			'form-select'    => 'a list to choose from',
			'form-check-input' => 'a box to tick, or a round button',
			'form-text'      => 'the small words under a field',
			'btn-danger'     => 'a button that deletes',
			],
		],
	];
