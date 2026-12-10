<?php
declare(strict_types=1);

/**
 * The core's permissions (B3-BUILDPLAN.md section 3, Q10 C: coarse).
 *
 * Data, not code: PermissionRegistry::core() reads this list. Names are the
 * text stored in role_permissions and asked for by can(); never a class name.
 * Labels and descriptions are what the role editor and the "why" page show,
 * and pass through the terminology rule ("project" can read "School Year").
 *
 * "own" = you created it. "own" and "any" include deleting.
 *
 * C2 (Q7 C): the nine milestone / task list / task permissions became the
 * five item permissions below (migration 0007 converted every row).
 * Being assigned an item gives no editing; item.done_assigned lets you
 * mark it done or reopen it.
 *
 * Adding a permission here in a later phase needs a migration that gives it
 * to the starting roles that still exist (P-4 A): StartingRoles::grantNew().
 *
 * name => [scope, group, label, description]
 */
return [
	// ------------------------------------------------------------ site-wide
	'users.manage'       => ['site', 'people', 'Manage people', 'Add, change and deactivate people; set who is responsible for whom.'],
	'roles.manage'       => ['site', 'people', 'Manage roles', 'Edit roles and Limits, give them out, and see anyone\'s "why" page.'],
	'settings.manage'    => ['site', 'site', 'Manage site settings', 'Change the site\'s settings; delete ' . bfm_label('project', true, true, 0) . ' in the bin for good.'],
	'security.manage'    => ['site', 'site', 'Manage security', 'See locked-out logins and unlock them; clear used-up reset requests.'],
	'projects.create'    => ['site', 'projects', 'Create ' . bfm_label('project', true, true, 0), 'Start new top-level ' . bfm_label('project', true, true, 0) . '.'],
	'projects.join_any'  => ['site', 'projects', 'Join any ' . bfm_label('project', false, true, 0), 'Add yourself to any ' . bfm_label('project', false, true, 0) . '. Its ' . bfm_label('member', true, true, 0) . ' are shown that you joined.'],
	'projects.see_open'  => ['site', 'projects', 'See open ' . bfm_label('project', true, true, 0), 'Look at ' . bfm_label('project', true, true, 0) . ' marked open without joining them.'],
	// C5 (Q8 B, Q7 C): given to the starting Admin by migration 0011 (P-4 A).
	'log.view'           => ['site', 'site', 'See the site log', 'Read the site log, and see administrative entries in any ' . bfm_label('project', false, true, 0) . '\'s activity ("Show everything").'],

	// ---------------------------------------------------------- per project
	'project.view'       => ['project', 'project', 'See the ' . bfm_label('project', false, true, 0), 'See the ' . bfm_label('project', false, true, 0) . ', its details and its sub-' . bfm_label('project', true, true, 0) . '.'],
	'project.edit'       => ['project', 'project', 'Change the ' . bfm_label('project', false, true, 0), 'Change the ' . bfm_label('project', false, true, 0) . '\'s details, status, setup and visibility; add sub-' . bfm_label('project', true, true, 0) . '; complete, reopen, archive and unarchive it.'],
	// C1 (Q7 B): split from project.edit so a Lead can be trusted with the
	// first without the second. Given to Lead and the Full Limit by
	// migration 0006 (P-4 A).
	'project.delete'     => ['project', 'project', 'Delete or move the ' . bfm_label('project', false, true, 0), 'Move the ' . bfm_label('project', false, true, 0) . ' to the bin, restore it, or move it under another ' . bfm_label('project', false, true, 0) . '.'],

	'members.view'       => ['project', 'members', 'See ' . bfm_label('member', true, true, 0), 'See who belongs to the ' . bfm_label('project', false, true, 0) . '.'],
	'members.manage'     => ['project', 'members', 'Manage ' . bfm_label('member', true, true, 0), 'Add and remove ' . bfm_label('member', true, true, 0) . ' and change their ' . bfm_label('project', false, true, 0) . ' roles.'],

	'item.view'          => ['project', 'items', 'See ' . bfm_label('item', true, true, 0), 'See the ' . bfm_label('project', false, true, 0) . '\'s ' . bfm_label('item', true, true, 0) . ', their notes, dates and assignees.'],
	'item.own'           => ['project', 'items', 'Add ' . bfm_label('item', true, true, 0) . ' and change your own', 'Add ' . bfm_label('item', true, true, 0) . '; change, assign, move, reorder or delete the ' . bfm_label('item', true, true, 0) . ' you made.'],
	'item.any'           => ['project', 'items', 'Change any ' . bfm_label('item', false, true, 0), 'Change, assign, move, reorder or delete any ' . bfm_label('item', false, true, 0) . ' in the ' . bfm_label('project', false, true, 0) . '; also mark any ' . bfm_label('item', false, true, 0) . ' done.'],
	'item.done_assigned' => ['project', 'items', 'Mark done ' . bfm_label('item', true, true, 0) . ' assigned to you', 'Mark done or reopen ' . bfm_label('item', true, true, 0) . ' assigned to you. No other changes.'],
	'item.done_any'      => ['project', 'items', 'Mark any ' . bfm_label('item', false, true, 0) . ' done', 'Mark done or reopen any ' . bfm_label('item', false, true, 0) . ' in the ' . bfm_label('project', false, true, 0) . '. No other changes.'],

	'comment.view'       => ['project', 'comments', 'See ' . bfm_label('comment', true, true, 0), 'Read ' . bfm_label('comment', true, true, 0) . ' in the ' . bfm_label('project', false, true, 0) . '.'],
	'comment.own'        => ['project', 'comments', 'Comment', 'Write ' . bfm_label('comment', true, true, 0) . '; change or delete your own.'], // word: the label "Comment" is the verb
	'comment.any'        => ['project', 'comments', 'Change any ' . bfm_label('comment', false, true, 0), 'Change or delete anyone\'s ' . bfm_label('comment', true, true, 0) . ' in the ' . bfm_label('project', false, true, 0) . '; change, close, delete or move any ' . bfm_label('discussion', false, true, 0) . '.'],
	// C3 (Q2 B): split from comment.own so a teacher can post announcements
	// that students reply to without starting threads of their own. Given to
	// Lead, Contributor and the Full Limit by migration 0008 (P-2 B: not the
	// Restricted Limit).
	'discussion.start'   => ['project', 'comments', 'Start ' . bfm_label('discussion', true, true, 0), 'Start ' . bfm_label('discussion', true, true, 0) . '; change, close, move within the ' . bfm_label('project', false, true, 0) . ' or delete your own.'],

	'file.view'          => ['project', 'files', 'See ' . bfm_label('file', true, true, 0), 'See and download the ' . bfm_label('project', false, true, 0) . '\'s ' . bfm_label('file', true, true, 0) . '.'],
	'file.own'           => ['project', 'files', 'Upload ' . bfm_label('file', true, true, 0), 'Upload ' . bfm_label('file', true, true, 0) . '; replace or delete your own.'],
	'file.any'           => ['project', 'files', 'Change any ' . bfm_label('file', false, true, 0), 'Replace or delete any ' . bfm_label('file', false, true, 0) . ' in the ' . bfm_label('project', false, true, 0) . '.'],

	// C5 (Q1 B, Q3 A): tags on items, discussions and files. One permission
	// manages the list and puts tags on things; there is no "tag your own".
	'tag.view'           => ['project', 'tags', 'See tags', 'See the tags on the ' . bfm_label('project', false, true, 0) . '\'s ' . bfm_label('item', true, true, 0) . ', ' . bfm_label('discussion', true, true, 0) . ' and ' . bfm_label('file', true, true, 0) . '.'],
	'tag.manage'         => ['project', 'tags', 'Manage tags', 'Make, rename, recolor and delete the ' . bfm_label('project', false, true, 0) . '\'s tags; put them on or take them off anything you can see.'],
];
