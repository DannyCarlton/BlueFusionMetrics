<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * The icons a template may put beside words (M3 Part 5d, Q13 A).
 *
 * Bootstrap Icons 1.13.2 (MIT, vendor/bootstrap-icons/LICENSE), stored as one
 * sprite in the default theme's public folder: only the icons named here,
 * each a <symbol> with the icon's own name as its id. The sprite is written by
 * devstatus/scripts/m3p5d-icons.php, which fetches each icon once and checks it
 * against a recorded hash; adding an icon means adding it there and here.
 *
 * How a template uses one: @icon('bell') prints
 *   <svg class="bi" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="...#bell"></use></svg>
 * always beside words (never alone: template-check rule 15), hidden from
 * screen readers, drawn in the text's own color (app.css: fill currentColor),
 * so a theme's colors and Light or Dark need nothing for it. A quoted name is
 * checked when the template compiles; a name from an expression
 * (bfm_thing_icon()) when the page is drawn.
 */
final class Icons
	{
	/** Where the sprite is, under the default theme's public folder (ThemeAssets::coreAssets). */
	public const SPRITE = 'vendor/bootstrap-icons/bootstrap-icons.svg';

	/** Bootstrap Icons' version the sprite was made from. */
	public const VERSION = '1.13.2';

	/**
	 * Every stored icon, with where it is used (so one meaning keeps one
	 * picture across the site).
	 */
	public const NAMES = [
		'activity'               => 'a project\'s Activity tab; a feed line of any other kind',
		'archive'                => 'Archive',
		'arrow-counterclockwise' => 'Restore, Undo, Reopen',
		'arrow-repeat'           => 'Updates (Access); Check now',
		'bell'                   => 'Notifications; Email me about; Follow',
		'bell-slash'             => 'Stop following',
		'box-arrow-right'        => 'Log out',
		'chat-left'              => 'a comment (feed and notification lines)',
		'chat-left-text'         => 'a discussion (lines); New discussion',
		'check-lg'               => 'Save',
		'check2-square'          => 'an item (lines); Mark done',
		'circle-half'            => 'Light or dark',
		'copy'                   => 'Copy, Make the copy',
		'file-earmark'           => 'a file (lines); the Files settings',
		'files'                  => 'File kinds',
		'fingerprint'            => 'Passkeys',
		'folder'                 => 'a folder (its row, in the "side" arrangement)',
		'folder-symlink'         => 'Move',
		'fonts'                  => 'Words',
		'gear'                   => 'Setup; the General settings',
		'house'                  => 'a project\'s Overview tab',
		'journal-text'           => 'Site log',
		'kanban'                 => 'Projects (the top bar, All projects, a project\'s lines)',
		'key'                    => 'Password',
		'laptop'                 => 'Logins',
		'lock'                   => 'Locked-out users',
		'envelope'               => 'Contact address; Mail',
		'palette'                => 'Look (Access); Use this theme; Save the accent color',
		'pencil'                 => 'Details; Rename; Edit; Change…',
		'people'                 => 'People; Members (lines too)',
		'person-badge'           => 'Act for someone',
		'person-circle'          => 'the account link in the top bar',
		'person-gear'            => 'Roles and Limits',
		'plus-lg'                => 'Add, New',
		'puzzle'                 => 'Modules; a module\'s tab',
		'question-circle'        => 'Who can do what, What I can do',
		'search'                 => 'Search',
		'shield-lock'            => 'Access',
		'sliders'                => 'Module settings',
		'tags'                   => 'Tags (tab, lines)',
		'trash'                  => 'Move to the bin, Delete',
		'upload'                 => 'Upload',
		'x-octagon'              => 'Delete for good',
		];

	public static function has(string $name): bool
		{
		return isset(self::NAMES[$name]);
		}

	/**
	 * The markup for one icon. $sprite is the sprite's address; an unknown
	 * name is a fault in the template, not something to draw.
	 */
	public static function svg(string $sprite, string $name): string
		{
		if (!self::has($name))
			{
			throw new TemplateError('Unknown icon "' . $name . '": the stored icons are listed in core/Template/Icons.php.');
			}

		return '<svg class="bi" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="'
			. bfm_e($sprite . '#' . $name) . '"></use></svg>';
		}

	/**
	 * The icon for a line about a thing: a feed or notification line. $action
	 * is the log's action ("item.created", "comment.added"); $thing the thing's
	 * type (notifications), used when the action's first word names no kind
	 * ("item.added_several" is an item's, though its thing is the project). A
	 * comment is a comment whatever it is on; anything else (a module's own
	 * lines) is "activity".
	 */
	public static function forThing(string $action, string $thing = ''): string
		{
		$word = strstr($action, '.', true);
		$word = $word === false ? $action : $word;

		if ($word === 'comment')
			{
			return 'chat-left';
			}

		$map = [
			'item'       => 'check2-square',
			'file'       => 'file-earmark',
			'discussion' => 'chat-left-text',
			'project'    => 'kanban',
			'tag'        => 'tags',
			'member'     => 'people',
			];

		return $map[$word] ?? $map[$thing] ?? 'activity';
		}
	}
