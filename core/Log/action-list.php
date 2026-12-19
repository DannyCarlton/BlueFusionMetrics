<?php
declare(strict_types=1);

/**
 * Every action the code writes to activity_log, declared once
 * (C5-BUILDPLAN.md section 7). Data, not code: Log\Actions reads it.
 * (Named action-list.php, not actions.php: on Windows that is the same
 * file as Actions.php.)
 *
 *   action => [kind, work, security, says]
 *
 * kind      what the entry is about; decides which "see" permission a reader
 *           needs (Actions::SEE) and which Kind filter it falls under:
 *           item, discussion, comment, file, member, project, tag, folder,
 *           account (a person's own sign-in, password, contact), site
 * work      true: shown in feeds (Q7 B). false: admin, seen only on the
 *           Site log and with "Show everything" (Q7 C)
 * security  true: kept whatever "Keep the log for (days)" says (Q14 C):
 *           roles, permissions, Limits, "responsible for" links, site
 *           roles, members added or removed, lockouts and unlocks, settings,
 *           file kinds, people added or changed, Owner changes, the log's
 *           own keep-setting and prune summaries
 * says      the line, with {actor}, {thing} and a placeholder for each of
 *           the site's words ({project}, {items}, {discussion}, {comments}
 *           ...: Words::fill, M1 Part 14 step 24g), filled with the word for
 *           the line's project when it is drawn, never "a" or "an" before
 *           one (P14-Q3 A); a few actions add their own words in FeedService
 *           (moves, counts, status)
 *
 * bin/c5-selftest.php reads the code for every action written (record(),
 * recordAs(), and the raw INSERTs of the cleanup job, the installer and the
 * migrations) and fails on one this list lacks, so a new kind of change
 * cannot be left out of, or slip into, the feed unnoticed. C6 notifications
 * use the same list.
 *
 * An action in old rows that is not here (renamed since) is shown on the
 * Site log under its own name, never in a feed, and is never pruned.
 */
return [
	// ------------------------------------------------------------- items
	'item.created'          => ['item', true, false, '{actor} added {thing}'],
	'item.added_several'    => ['item', true, false, '{actor} added several {items}'],
	'item.updated'          => ['item', true, false, '{actor} changed {thing}'],
	'item.assigned'         => ['item', true, false, '{actor} changed who is assigned to {thing}'],
	'item.completed'        => ['item', true, false, '{actor} marked {thing} done'],
	'item.reopened'         => ['item', true, false, '{actor} reopened {thing}'],
	'item.moved'            => ['item', true, false, '{actor} moved {thing}'],
	'item.deleted'          => ['item', true, false, '{actor} moved {thing} to the bin'],
	'item.restored'         => ['item', true, false, '{actor} restored {thing} from the bin'],
	'item.purged'           => ['item', true, false, '{actor} removed {thing} for good'],
	'item.reordered'        => ['item', false, false, '{actor} changed the order of {items}'],
	'item.tags_changed'     => ['tag', false, false, '{actor} changed the tags on {thing}'],

	// ------------------------------------------------------- discussions
	'discussion.started'    => ['discussion', true, false, '{actor} started the {discussion} {thing}'],
	'discussion.changed'    => ['discussion', true, false, '{actor} renamed the {discussion} {thing}'],
	'discussion.moved'      => ['discussion', true, false, '{actor} moved the {discussion} {thing}'],
	'discussion.deleted'    => ['discussion', true, false, '{actor} moved the {discussion} {thing} to the bin'],
	'discussion.restored'   => ['discussion', true, false, '{actor} restored the {discussion} {thing} from the bin'],
	'discussion.purged'     => ['discussion', true, false, '{actor} removed the {discussion} {thing} for good'],
	'discussion.tags_changed' => ['tag', false, false, '{actor} changed the tags on {thing}'],

	// ---------------------------------------------------------- comments
	'comment.added'         => ['comment', true, false, '{actor} commented on {thing}'],
	'comment.changed'       => ['comment', true, false, '{actor} changed one of the {comments} on {thing}'],
	'comment.deleted'       => ['comment', true, false, '{actor} moved one of the {comments} on {thing} to the bin'],
	'comment.restored'      => ['comment', true, false, '{actor} restored one of the {comments} on {thing}'],
	'comment.purged'        => ['comment', true, false, '{actor} removed one of the {comments} on {thing} for good'],
	'comment.version_removed' => ['comment', false, false, '{actor} removed an earlier version of one of the {comments} on {thing}'],
	'comments.closed'       => ['comment', false, false, '{actor} closed {comments} on {thing}'],
	'comments.reopened'     => ['comment', false, false, '{actor} opened {comments} on {thing}'],

	// ------------------------------------------------------------- files
	'file.added'            => ['file', true, false, '{actor} uploaded {thing}'],
	'files.added'           => ['file', true, false, '{actor} commented on {thing}, adding {files}'],
	'file.version_added'    => ['file', true, false, '{actor} uploaded a new version of {thing}'],
	'file.moved'            => ['file', true, false, '{actor} moved {thing}'],
	'file.deleted'          => ['file', true, false, '{actor} moved {thing} to the bin'],
	'file.restored'         => ['file', true, false, '{actor} restored {thing} from the bin'],
	'file.purged'           => ['file', true, false, '{actor} removed {thing} for good'],
	'file.renamed'          => ['file', false, false, '{actor} renamed {thing}'],
	'file.version_removed'  => ['file', false, false, '{actor} removed a version of {thing}'],
	'file.link_made'        => ['file', false, false, '{actor} made a no-login link to {thing}'],
	'file.link_withdrawn'   => ['file', false, false, '{actor} withdrew a no-login link to {thing}'],
	'file.link_used'        => ['file', false, false, 'A no-login link to {thing} was opened'],
	'file.infected'         => ['file', false, true, 'A version of {thing} was found infected and removed'],
	'file.swept'            => ['site', false, false, 'A stored file with no record was removed'], // word: a file on disk with no row, not the site's thing
	'file.tags_changed'     => ['tag', false, false, '{actor} changed the tags on {thing}'],
	'folder.added'          => ['folder', false, false, '{actor} made the {folder} {thing}'],
	'folder.renamed'        => ['folder', false, false, '{actor} renamed the {folder} {thing}'],
	'folder.moved'          => ['folder', false, false, '{actor} moved the {folder} {thing}'],
	'folder.deleted'        => ['folder', false, false, '{actor} moved the {folder} {thing} to the bin'],
	'folder.restored'       => ['folder', false, false, '{actor} restored the {folder} {thing}'],
	'folder.purged'         => ['folder', false, false, '{actor} removed the {folder} {thing} for good'],

	// -------------------------------------------------------------- tags
	'tag.created'           => ['tag', false, false, '{actor} made the tag {thing}'],
	'tag.changed'           => ['tag', false, false, '{actor} changed the tag {thing}'],
	'tag.deleted'           => ['tag', false, false, '{actor} deleted the tag {thing}'],

	// ----------------------------------------------------------- members
	'member.added'          => ['member', true, true, '{actor} added {thing} to the {members}'],
	'member.removed'        => ['member', true, true, '{actor} removed {thing} from the {members}'],
	'member.restored'       => ['member', true, true, '{actor} added {thing} back to the {members}'],
	'member.admin_joined'   => ['member', true, true, '{actor} joined as an administrator'],
	'member.role_changed'   => ['member', false, true, '{actor} changed the role of {thing}'],
	'member.limit_lifted'   => ['member', false, true, '{actor} lifted the Limit of {thing} here'],
	'member.limit_restored' => ['member', false, true, '{actor} put back the Limit of {thing} here'],
	'member.lookup_failed'  => ['member', false, false, '{actor} typed a login name that matched nobody'],

	// ----------------------------------------------------------- project
	'project.created'       => ['project', true, false, '{actor} created the {project} {thing}'],
	'project.status_set'    => ['project', true, false, '{actor} set the status of {thing}'],
	'project.completed'     => ['project', true, false, '{actor} marked {thing} done'],
	'project.reopened'      => ['project', true, false, '{actor} reopened {thing}'],
	'project.archived'      => ['project', true, false, '{actor} archived {thing}'],
	'project.unarchived'    => ['project', true, false, '{actor} unarchived {thing}'],
	'project.updated'       => ['project', false, false, '{actor} changed the details of {thing}'],
	'project.setup_changed' => ['project', false, false, '{actor} changed the level names or status labels of {thing}'],
	'project.visibility_changed' => ['project', false, true, '{actor} changed who can see {thing}'],
	'project.deleted'       => ['project', false, false, '{actor} moved {thing} to the bin'],
	'project.restored'      => ['project', false, false, '{actor} restored {thing} from the bin'],
	'project.purged'        => ['project', false, false, '{actor} removed {thing} for good'],
	'project.moved'         => ['project', false, false, '{actor} moved {thing}'],
	'project.copied'        => ['project', false, false, '{actor} made {thing} as a copy'],
	// E1 Part 3: one line per project the ProjectPier import made (Q10 A), the
	// account's first Owner as the actor (Q3 A). Not work: no feed line and
	// no notification for an import (nothing is sent).
	'project.imported'      => ['project', false, false, '{actor} imported {thing} from ProjectPier'],
	'acting_for.entered_project' => ['project', false, false, '{actor} opened {thing} while acting for someone'],
	'project.setup_filled'  => ['project', false, false, '{actor} gave {thing} its starting level names and status labels'],
	// M1 Part 13 step 23b (P13-Q3 A): a project made a module's kind (a
	// Course) or a plain one again; from, to and any level names in the
	// details. Not work, as setup_changed.
	'project.kind_changed'  => ['project', false, false, '{actor} changed what kind of {project} {thing} is'],

	// -------------------------------------------------- people and roles
	'user.created'          => ['site', false, true, '{actor} added a person'],
	// C8 (People core, Part 1). Each a security entry: never pruned.
	'user.changed'          => ['site', false, true, '{actor} changed the name or login name of {thing}'],
	'user.switched_off'     => ['site', false, true, '{actor} switched off {thing}'],
	'user.switched_on'      => ['site', false, true, '{actor} switched {thing} back on'],
	// C8 Part 2: invitations and the People pages' login help.
	'user.invited'          => ['site', false, true, '{actor} invited {thing}'],
	'user.invite_resent'    => ['site', false, true, '{actor} sent {thing} a new invitation'],
	'user.joined'           => ['account', false, true, '{actor} joined by their invitation'],
	'user.password_set'     => ['site', false, true, '{actor} set a password for {thing}'],
	'user.reset_sent'       => ['site', false, true, '{actor} sent {thing} a password reset link'],
	'user.logins_ended'     => ['site', false, true, '{actor} ended every login of {thing}'],
	'user.contact_set'      => ['site', false, true, '{actor} changed the contact address of {thing}'],
	'user_link.copies_set'  => ['site', false, true, '{actor} changed whether someone gets copies of another person\'s notifications'],
	// C8 Part 3: Remove personal details (section 7). Names no one.
	'user.details_removed'  => ['site', false, true, '{actor} removed the personal details of {thing}'],
	'role.created'          => ['site', false, true, '{actor} made a role'],
	'role.updated'          => ['site', false, true, '{actor} changed a role'],
	'role.deleted'          => ['site', false, true, '{actor} deleted a role'],
	'role.holder_moved'     => ['site', false, true, '{actor} moved someone to another role'],
	'role.permission_granted' => ['site', false, true, '{actor} gave a role a new permission'],
	'roles.seeded'          => ['site', false, true, '{actor} set up the starting roles'],
	'role.permissions_converted' => ['site', false, true, '{actor} converted a role\'s permissions to the new ones'],
	'user.converted'        => ['site', false, true, '{actor} converted a person to roles and Limits'],
	'site_role.given'       => ['site', false, true, '{actor} gave someone a site role'],
	'site_role.taken'       => ['site', false, true, '{actor} took a site role from someone'],
	'limit.set'             => ['site', false, true, '{actor} changed someone\'s Limit'],
	'owner.set'             => ['site', false, true, '{actor} made someone an Owner'],
	'owner.unset'           => ['site', false, true, '{actor} took Owner from someone'],
	'user_link.added'       => ['site', false, true, '{actor} made someone responsible for another person'],
	'user_link.removed'     => ['site', false, true, '{actor} ended someone\'s responsibility for another person'],
	'acting_for.start'      => ['site', false, true, '{actor} started acting for someone'],
	'acting_for.stop'       => ['site', false, true, '{actor} stopped acting for someone'],

	// ----------------------------------------------- sign-in and account
	'login.ended'           => ['account', false, false, '{actor} ended one of their logins'],
	'login.ended_others'    => ['account', false, false, '{actor} ended their other logins'],
	'password.changed'      => ['account', false, true, '{actor} changed their password'],
	'password.set'          => ['account', false, true, '{actor} set a password'],
	'password.reset'        => ['account', false, true, '{actor} reset their password by email'],
	'password.reset_requested' => ['account', false, true, 'A password reset was asked for'],
	'contact.set'           => ['account', false, true, '{actor} set a contact address'],
	'contact.changed'       => ['account', false, true, '{actor} changed their contact address'],
	'contact.change_requested' => ['account', false, true, '{actor} asked to change their contact address'],
	'contact.change_canceled' => ['account', false, true, '{actor} canceled a contact address change'],
	'contact.confirmed'     => ['account', false, true, '{actor} confirmed their contact address'],
	'contact.removed'       => ['account', false, true, '{actor} removed their contact address'],
	'contact.undone'        => ['account', false, true, '{actor} undid a contact address change'],
	'passkey.added'         => ['account', false, true, '{actor} added a passkey'],
	'passkey.renamed'       => ['account', false, true, '{actor} renamed a passkey'],
	'passkey.removed'       => ['account', false, true, '{actor} removed a passkey'],
	// C6: the "Email me about" page (section 6), for oneself or, acting for
	// someone, for them (Q16 A). Not work: Site log only.
	'notify.prefs_changed'  => ['account', false, false, '{actor} changed which notifications are emailed'],
	// M3 Part 3 step 3d (Q4 A): Light, Dark or Same as my device, always
	// one's own. Not work: Site log only.
	'look.changed'          => ['account', false, false, '{actor} changed whether pages are drawn light or dark'],
	'lockout.cleared'       => ['site', false, true, '{actor} unlocked a login name'],
	'reset_requests.cleared' => ['site', false, true, '{actor} cleared a login name\'s reset requests'],

	// -------------------------------------------------------------- site
	'setting.changed'       => ['site', false, true, '{actor} changed a site setting'],
	'file_kinds.switched'   => ['site', false, true, '{actor} switched the list of allowed file kinds'], // word: a kind of computer file (24f reading 4)
	'file_kind.added'       => ['site', false, true, '{actor} allowed a file kind'], // word: a kind of computer file (24f reading 4)
	'file_kind.removed'     => ['site', false, true, '{actor} stopped allowing a file kind'], // word: a kind of computer file (24f reading 4)
	// UPD Part 4: written before the backup, so it stays when the update is undone.
	'site.update_begun'     => ['site', false, true, '{actor} began updating the site to version {thing}'],
	'log.pruned'            => ['site', false, true, 'Old log entries were removed'],
	// C8 Part 3: the Mail and Search tabs (section 9).
	'mail.resent'           => ['site', false, true, '{actor} sent a failed mail again'],
	'search.rebuild_asked'  => ['site', false, true, '{actor} asked for the search list to be rebuilt'],
	// M1 Part 5 step 12: the Modules page. Site-wide, Owners only; the
	// module's id, version and table steps are in the details.
	'module.added'          => ['site', false, true, '{actor} added the module {thing}'],
	'module.updated'        => ['site', false, true, '{actor} updated the module {thing}'],
	'module.accepted'       => ['site', false, true, '{actor} accepted the files of the module {thing}'], // word: the module's files on the server
	'module.switched_on'    => ['site', false, true, '{actor} switched the module {thing} on'],
	'module.switched_off'   => ['site', false, true, '{actor} switched the module {thing} off'],
	// M1 Part 10 step 19d (P10-Q6 A): a module row taken out of its
	// project's bin, or removed from it for good (now, or by the cleanup job
	// when its days are up). The kind of thing is the row's <id>_<table>.
	// Site log only: a module's lines reach feeds only where module.json says
	// so (P10-Q5 A), and these are core's, not the module's. Not security:
	// the keep-setting removes them as core's work lines.
	'module.row_restored'   => ['site', false, false, '{actor} restored {thing} from the bin'],
	'module.row_purged'     => ['site', false, false, '{actor} removed {thing} for good'],
	// M1 Part 11 step 21d: a reaction BFM Cron could not save (P11-Q4 A,
	// skipped and never tried again; the event, the action and the reason in
	// the details), and one line per table per clean-up run with the count
	// (P11-Q7 A). The actor is the module's label ('module osh'); the thing
	// is the module. Site log only; not security.
	'module.reaction_refused' => ['site', false, false, 'A reaction of the module {thing} was refused'],
	'module.cleaned_up'     => ['site', false, false, '{actor} removed old rows of the module {thing}'],
	// M1 Part 17 step 27b (P17-Q4 A, Q5 A): an Owner downloaded everything a
	// module holds for the account (rows, comments, files and bytes in the
	// details). Security: a copy of everyone's data left the site, so it is
	// kept whatever the keep-setting says.
	'module.data_downloaded' => ['site', false, true, '{actor} downloaded the data of the module {thing}'],
	// M1 Part 17 step 27c (P17-Q1 A to Q3 A, Q7 A): an Owner deleted everything
	// a module held for the account (counts per table, comments and files,
	// search entries, notifications, log lines blanked, settings, projects made
	// plain in the details). Security: data left the site for good.
	'module.data_deleted'   => ['site', false, true, '{actor} deleted the data of the module {thing}'],
	// M1 Part 17 step 27d (P17-Q3 A, Q8 A): an Owner removed a module from the
	// whole site (its tables dropped, its settings and role grants in every
	// account, whether the site deleted its folder or left it, in the
	// details). Security: a site-wide change that cannot be undone.
	'module.removed'        => ['site', false, true, '{actor} removed the module {thing} from the site'],
	// M1 Part 17 step 27d2 (P17-Q13 A, Q14 A): the backup removal keeps,
	// restored (what was put back and skipped in the details), downloaded or
	// deleted. Security: site-wide changes, and a copy of the module's files
	// and every account's settings leaving the site.
	'module.restored'       => ['site', false, true, '{actor} restored the module {thing} from its backup'],
	'module.backup_downloaded' => ['site', false, true, '{actor} downloaded the backup of the module {thing}'],
	'module.backup_deleted' => ['site', false, true, '{actor} deleted the backup of the module {thing}'],
	// M1 Part 17 step 27e (P17-Q12 A): a bundle applied (what it added, updated,
	// switched on and changed, and how many lines were left unticked, in the
	// details; each change has its own line too). Security: modules added to
	// the site and settings and roles changed in one step.
	'module.bundle_applied' => ['site', false, true, '{actor} applied the bundle {thing}'],
	// M2 Part 6 step 6c (M2-Q11 A, P6 "Done either way"): questions imported
	// from a file into a module's quiz. The thing is the quiz (<id>_<table>,
	// its number, its project, its title); the file's name, the counts, the
	// categories taken and the positions given are in the details. Each
	// question and choice has its own module line too. Site log only, as
	// core's other lines about module rows; not security.
	'module.questions_imported' => ['site', false, false, '{actor} imported questions from a file into {thing}'], // word: a computer file
	// M2 Part 9 step 9b (M2-Q19 A, P9-Q7 A): a bundle's starting content made,
	// the step after its apply. The thing is the bundle (by name); the
	// {projects} made, their rows and how many were refused are in the
	// details. Each project and row has its own line too. Not security: the
	// apply's own line is.
	'module.bundle_content_made' => ['site', false, false, '{actor} made the starting content of the bundle {thing}'],
];
