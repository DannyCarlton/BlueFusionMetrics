<?php
declare(strict_types=1);

/**
 * What each logged action refreshes in search (C7-BUILDPLAN.md section 5).
 * Data, not code: Search\SearchActions reads it. Every action in
 * core/Log/action-list.php is named here, and nothing else is:
 * bin/c7-selftest.php fails otherwise, so a new kind of change cannot
 * leave search behind unnoticed (the C5 and C6 method).
 *
 *   action => rule
 *
 * The entry's thing is its target_type and target_id, when that is a
 * search kind (item, discussion, comment, file, folder, project).
 *
 *   none      nothing searchable changed (tags and membership are read
 *             live at search time; assignees, order, links, settings and
 *             sign-ins are not searched)
 *   thing     the thing alone
 *   named     the thing and the comments on it (comments carry its name
 *             for display)
 *   tree      the thing and everything under or inside it, all the way
 *             down: sub-items, comments, attached files, folders and
 *             their files (the bin, done marks and moves carry down)
 *   comment   a comment, the files on it, and the thing it is on (an
 *             opening post is searched with its discussion); the comment
 *             is the target, the thing is in details 'on' and 'thing'
 *   listed    the items in details 'item_ids' ("Add several")
 *   gone      the thing, and every row of the entry's project whose thing
 *             is no longer in its table: removed for good takes what was
 *             under it, which a reader can no longer find
 *   projects  the project, every project beneath it, and everything in
 *             them (Copy project; Complete and Reopen mark items done)
 *
 * A module's own log lines are not here (they come from module.json):
 * SearchActions gives each one about a searched module row `tree` (M1 Part
 * 10b step 20b, finding 5).
 *
 * Projects removed for good need nothing: their rows go with them
 * (search_docs.project_id CASCADE). A project's bin, archive and done
 * marks are read at search time (Part 3), so those entries refresh only
 * the project's own row.
 */
return [
	// ------------------------------------------------------------- items
	'item.created'          => 'thing',
	'item.added_several'    => 'listed',
	'item.updated'          => 'named',
	'item.assigned'         => 'none',
	'item.completed'        => 'tree',
	'item.reopened'         => 'tree',
	'item.moved'            => 'tree',
	'item.deleted'          => 'tree',
	'item.restored'         => 'tree',
	'item.purged'           => 'gone',
	'item.reordered'        => 'none',
	'item.tags_changed'     => 'none',

	// ------------------------------------------------------- discussions
	'discussion.started'    => 'thing',
	'discussion.changed'    => 'named',
	'discussion.moved'      => 'tree',
	'discussion.deleted'    => 'tree',
	'discussion.restored'   => 'tree',
	'discussion.purged'     => 'gone',
	'discussion.tags_changed' => 'none',

	// ---------------------------------------------------------- comments
	'comment.added'         => 'comment',
	'comment.changed'       => 'comment',
	'comment.deleted'       => 'comment',
	'comment.restored'      => 'comment',
	'comment.purged'        => 'gone',
	'comment.version_removed' => 'none',
	'comments.closed'       => 'none',
	'comments.reopened'     => 'none',

	// ------------------------------------------------------------- files
	'file.added'            => 'thing',
	'files.added'           => 'comment',
	'file.version_added'    => 'thing',
	'file.moved'            => 'tree',
	'file.deleted'          => 'tree',
	'file.restored'         => 'tree',
	'file.purged'           => 'gone',
	'file.renamed'          => 'named',
	'file.version_removed'  => 'thing',
	'file.link_made'        => 'none',
	'file.link_withdrawn'   => 'none',
	'file.link_used'        => 'none',
	'file.infected'         => 'gone',
	'file.swept'            => 'none',
	'file.tags_changed'     => 'none',
	'folder.added'          => 'thing',
	'folder.renamed'        => 'thing',
	'folder.moved'          => 'tree',
	'folder.deleted'        => 'tree',
	'folder.restored'       => 'tree',
	'folder.purged'         => 'gone',

	// -------------------------------------------------------------- tags
	'tag.created'           => 'none',
	'tag.changed'           => 'none',
	'tag.deleted'           => 'none',

	// ----------------------------------------------------------- members
	'member.added'          => 'none',
	'member.removed'        => 'none',
	'member.restored'       => 'none',
	'member.admin_joined'   => 'none',
	'member.role_changed'   => 'none',
	'member.limit_lifted'   => 'none',
	'member.limit_restored' => 'none',
	'member.lookup_failed'  => 'none',

	// ----------------------------------------------------------- project
	'project.created'       => 'thing',
	'project.status_set'    => 'none',
	'project.completed'     => 'projects',
	'project.reopened'      => 'projects',
	'project.archived'      => 'thing',
	'project.unarchived'    => 'thing',
	'project.updated'       => 'thing',
	'project.setup_changed' => 'none',
	'project.visibility_changed' => 'none',
	'project.deleted'       => 'thing',
	'project.restored'      => 'thing',
	'project.purged'        => 'none',
	'project.moved'         => 'none',
	'project.copied'        => 'projects',
	'project.imported'      => 'projects',
	'acting_for.entered_project' => 'none',
	'project.setup_filled'  => 'none',
	// M1 Part 13 step 23b: a project's kind set or cleared. The kind is not
	// searched (its words are not either: Part 14's regardless list, 3).
	'project.kind_changed'  => 'none',

	// -------------------------------------------------- people and roles
	'user.created'          => 'none',
	'user.changed'          => 'none',
	'user.switched_off'     => 'none',
	'user.switched_on'      => 'none',
	'user.invited'          => 'none',
	'user.invite_resent'    => 'none',
	'user.joined'           => 'none',
	'user.password_set'     => 'none',
	'user.reset_sent'       => 'none',
	'user.logins_ended'     => 'none',
	'user.contact_set'      => 'none',
	'user_link.copies_set'  => 'none',
	'user.details_removed'  => 'none',
	'role.created'          => 'none',
	'role.updated'          => 'none',
	'role.deleted'          => 'none',
	'role.holder_moved'     => 'none',
	'role.permission_granted' => 'none',
	'roles.seeded'          => 'none',
	'role.permissions_converted' => 'none',
	'user.converted'        => 'none',
	'site_role.given'       => 'none',
	'site_role.taken'       => 'none',
	'limit.set'             => 'none',
	'owner.set'             => 'none',
	'owner.unset'           => 'none',
	'user_link.added'       => 'none',
	'user_link.removed'     => 'none',
	'acting_for.start'      => 'none',
	'acting_for.stop'       => 'none',

	// ----------------------------------------------- sign-in and account
	'login.ended'           => 'none',
	'login.ended_others'    => 'none',
	'password.changed'      => 'none',
	'password.set'          => 'none',
	'password.reset'        => 'none',
	'password.reset_requested' => 'none',
	'contact.set'           => 'none',
	'contact.changed'       => 'none',
	'contact.change_requested' => 'none',
	'contact.change_canceled' => 'none',
	'contact.confirmed'     => 'none',
	'contact.removed'       => 'none',
	'contact.undone'        => 'none',
	'passkey.added'         => 'none',
	'passkey.renamed'       => 'none',
	'passkey.removed'       => 'none',
	'notify.prefs_changed'  => 'none',
	'look.changed'          => 'none',
	'lockout.cleared'       => 'none',
	'reset_requests.cleared' => 'none',

	// -------------------------------------------------------------- site
	'setting.changed'       => 'none',
	'file_kinds.switched'   => 'none',
	'file_kind.added'       => 'none',
	'file_kind.removed'     => 'none',
	'log.pruned'            => 'none',
	'mail.resent'           => 'none',
	'search.rebuild_asked'  => 'none',
	// M1 Part 5 step 12: the Modules page. Module rows are not searched
	// until Part 10b.
	'module.added'          => 'none',
	'module.updated'        => 'none',
	'module.accepted'       => 'none',
	'module.switched_on'    => 'none',
	'module.switched_off'   => 'none',
	// M1 Part 10 step 19d: a module row out of a project's bin, or removed
	// for good. Part 10b step 20b: the row and what is on it come back (the
	// bin carries down to its comments and files), or go, with everything of
	// the project's whose thing is gone. A row of a table that is not
	// searched names no search kind, so these find nothing to do.
	'module.row_restored'   => 'tree',
	'module.row_purged'     => 'gone',
	// M1 Part 11 step 21d: a refused reaction saved nothing; a clean-up
	// removes its rows' search entries itself, in the same step as the rows
	// (ModuleCleanupJob), since its one line names no row.
	'module.reaction_refused' => 'none',
	'module.cleaned_up'     => 'none',
	'site.update_begun'     => 'none',
	// M1 Part 17 step 27b: a download changes nothing.
	'module.data_downloaded' => 'none',
	// Step 27c: "Delete its data" removes its rows' search entries itself, in
	// the same steps as the rows (ModuleDataDeleter); its one line names no row.
	'module.data_deleted'   => 'none',
	// Step 27d: removal is refused while any row is left, and removes any
	// leftover entries of its kinds itself (ModuleRemover); its line names no row.
	'module.removed'        => 'none',
	// Step 27d2: a restore holds no rows (its tables come back empty) and marks
	// its searched kinds itself, as an update does; a backup's download and
	// delete touch no row.
	'module.restored'       => 'none',
	'module.backup_downloaded' => 'none',
	'module.backup_deleted' => 'none',
	// Step 27e: each module a bundle adds or updates marks its searched kinds
	// itself, as an upload does; its starting content comes in a later step
	// with lines of its own (M2 Part 9, below).
	'module.bundle_applied' => 'none',
	// M2 Part 6 step 6c: each question and choice an import adds has its own
	// module line, which marks it as a page's save does; this one names the quiz.
	'module.questions_imported' => 'none',
	// M2 Part 9 step 9b: the project made has its own project.created line, and
	// each row its own module line, which mark them as a page's save does; this
	// one names the bundle.
	'module.bundle_content_made' => 'none',
];
