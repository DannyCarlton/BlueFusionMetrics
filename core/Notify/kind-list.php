<?php
declare(strict_types=1);

/**
 * The kinds of notification, declared once (C6-BUILDPLAN.md section 5).
 * Data, not code: Notify\NotifyKinds reads it. A module adds its own in M1.
 *
 *   kinds:  kind => [name on the "Email me about" page, starting choice,
 *                    choices allowed, log actions that feed it, security]
 *
 *     starting choice  'now' (Right away), 'summary' (In my daily summary),
 *                      'off' (Don't email). The in-app list gets every
 *                      notification whatever the choice (Q8 A); the choice
 *                      is about mail only. Only a person's changes from it
 *                      are stored, so changing it here reaches everyone who
 *                      never changed it.
 *     feeds            documentation and the self-test; NotifyRules decides
 *                      who is told. '*' is every work action (the for-person
 *                      is told of each change made in their name, Q4 A).
 *                      Empty: fed by a job, not the log (due reminders), or
 *                      by SecurityNotices (Part 3)
 *     security         never in a daily summary: a warning a day late is no
 *                      warning
 *
 *   quiet:  work actions that tell nobody (Q6 A: edits to wording, moves,
 *           the bin and restores, and the rest named in C6 Part 1). They
 *           stay in the feed. The self-test fails on a work action that is
 *           in neither list, so a new action cannot be missed.
 *
 * A name may hold the site's words as placeholders ({comments}, {projects}:
 * Words::fill, M1 Part 14 step 24g), filled with the account's words when
 * shown; never "a" or "an" before one (P14-Q3 A).
 *
 * Kind names: lowercase letters, digits and "_", at most 50 characters
 * (notifications.kind, notify_prefs.kind). Never renamed once in use:
 * stored choices would be lost.
 */
return [
	'kinds' => [
		'assigned'    => ['Assigned to you, or taken off', 'now', ['now', 'summary', 'off'], ['item.assigned', 'item.created'], false],
		'mentioned'   => ['Mentioned', 'now', ['now', 'summary', 'off'], ['comment.added', 'comment.changed', 'discussion.started'], false],
		'for_you'     => ['Changes made for you', 'now', ['now', 'summary', 'off'], ['*'], false],
		'due'         => ['Due reminders', 'now', ['now', 'summary', 'off'], [], false],
		'comment'     => ['New {comments}', 'summary', ['now', 'summary', 'off'], ['comment.added'], false],
		'done'        => ['Done or reopened', 'summary', ['now', 'summary', 'off'], ['item.completed', 'item.reopened'], false],
		'due_changed' => ['Due date changed', 'summary', ['now', 'summary', 'off'], ['item.updated'], false],
		'project_new' => ['New in {projects} you follow', 'summary', ['now', 'summary', 'off'], ['discussion.started', 'file.added', 'item.created', 'item.added_several'], false],
		'new_version' => ['New versions of {files}', 'summary', ['now', 'summary', 'off'], ['file.version_added'], false],
		'members'     => ['Added to or removed from {projects}', 'summary', ['now', 'summary', 'off'], ['member.added', 'member.removed', 'member.restored'], false],
		'sec_passkey_removed' => ['Security: a passkey was removed', 'now', ['now', 'off'], [], true],
		'sec_locked_out'      => ['Security: your login name was locked', 'now', ['now', 'off'], [], true],
		'sec_logins_ended'    => ['Security: all your logins were ended', 'now', ['now', 'off'], [], true],
		// C8 (Q17 A): SecurityNotices::newBrowser(), from NewBrowserCheck.
		'sec_new_browser'     => ['Security: a sign-in from a new browser', 'now', ['now', 'off'], [], true],
		],

	'quiet' => [
		// items: wording, moves, the bin
		'item.moved', 'item.deleted', 'item.restored', 'item.purged',
		// discussions
		'discussion.changed', 'discussion.moved', 'discussion.deleted', 'discussion.restored', 'discussion.purged',
		// comments: an edit tells only the newly mentioned (comment.changed
		// feeds "Mentioned"); the bin tells nobody
		'comment.deleted', 'comment.restored', 'comment.purged',
		// files: files.added always comes with its comment's comment.added,
		// which tells everyone it should; telling again would be twice
		'files.added', 'file.moved', 'file.deleted', 'file.restored', 'file.purged',
		// members: an administrator joining is shown to the members in the
		// feed (B3); not on Q6 A's list
		'member.admin_joined',
		// the project itself: not on Q6 A's list
		'project.created', 'project.status_set', 'project.completed', 'project.reopened', 'project.archived', 'project.unarchived',
		],
	];
