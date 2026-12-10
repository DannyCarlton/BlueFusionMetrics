<?php
declare(strict_types=1);

/**
 * Shared by the self-tests that make throwaway accounts (auth, passkey, b2,
 * b3). Since B3 an account owns roles, Limits and log rows, so:
 *
 *   bfm_selftest_seed($pdo, $accountId)
 *       gives a new throwaway account its starting roles and Limits
 *       (StartingRoles::seed) and returns role_key => id. Every user a test
 *       creates must have a Limit (users.limit_id, NOT NULL from 0005):
 *       use $roles['full'] unless the test is about something else.
 *
 *   bfm_selftest_purge($pdo, $accountId)
 *       deletes everything B3 added for that account, then its users, then
 *       its roles, in the order the foreign keys need. Call it just before
 *       the test deletes the accounts row. Refuses any account whose slug
 *       does not start with "selftest-", so a real account can never be
 *       emptied by mistake.
 *
 * Test support only; never loaded by the application.
 */

use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\StartingRoles;

if (!function_exists('bfm_selftest_seed'))
	{
	/** @return array<string,int> */
	function bfm_selftest_seed(PDO $pdo, int $accountId): array
		{
		return StartingRoles::seed($pdo, $accountId, PermissionRegistry::core());
		}
	}

if (!function_exists('bfm_selftest_purge'))
	{
	function bfm_selftest_purge(PDO $pdo, int $accountId): void
		{
		$slug = $pdo->prepare('SELECT slug FROM accounts WHERE id = :a');
		$slug->execute(['a' => $accountId]);
		$slug = (string) $slug->fetchColumn();

		if (!str_starts_with($slug, 'selftest-'))
			{
			throw new LogicException("Refusing to purge account {$accountId} (slug \"{$slug}\"): not a selftest account.");
			}

		// C6: the account's log goes first, so the notify job (BFM Cron may
		// run it while a test runs) has nothing more to read; then what it
		// made. Follows and notifications would also go with their people
		// (CASCADE), but they name the account, which they would hold back.
		// The cursor goes with the account.
		$pdo->prepare('DELETE FROM activity_log WHERE account_id = :a')->execute(['a' => $accountId]);

		// M1 (0016): modules turned on for the account, and their cursors
		// (which would go with account_modules anyway, CASCADE). Both name the
		// account (RESTRICT).
		// M1 Part 14 (0020): the account's words.
		// M2 Part 6 step 6c (0023): its question imports (they name the account, RESTRICT).
		// M2 Part 9 step 9b (0025): what bundles made there (they name the account and its projects).
		foreach (['module_cursors', 'account_modules', 'account_words', 'question_imports', 'bundle_content'] as $table)
			{
			$pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}

		foreach ([
			'notifications', 'notify_prefs', 'item_due_notices',
			'item_follows', 'discussion_follows', 'file_follows', 'project_follows',
			] as $table)
			{
			$pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}

		// C5: tags point at projects and users (RESTRICT); deleting them
		// takes every link row with them (CASCADE). First, so no thing below
		// is held by a link.
		$pdo->prepare('DELETE FROM tags WHERE account_id = :a')->execute(['a' => $accountId]);

		// C4: files point at projects, folders, items, comments and users
		// (RESTRICT), and comment_files at comments, so they go before C3's
		// rows. A file's current version is released first (files ->
		// file_versions -> files is a circle); deleting files then takes
		// versions, link rows, seen rows and no-login links with them.
		// file_comments rows go first: they hold files in place. Folders go
		// deepest first; stored_files once no version points at them. The
		// files on disk are the test's own to remove.
		$pdo->prepare('UPDATE files SET current_version_id = NULL WHERE account_id = :a')->execute(['a' => $accountId]);

		foreach (['file_comments', 'files'] as $table)
			{
			$pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}

		$pdo->prepare('DELETE FROM folders WHERE account_id = :a ORDER BY depth DESC')->execute(['a' => $accountId]);

		// file_link_attempts (0010): wrong no-login link codes, per address.
		foreach (['stored_files', 'file_kinds', 'file_link_attempts'] as $table)
			{
			$pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}

		// C3: comments and discussions point at projects, items and users
		// (all RESTRICT). Opening posts are released, then every comment
		// goes (link, mention and version rows with it), then discussions.
		$pdo->prepare('UPDATE discussions SET opening_comment_id = NULL WHERE account_id = :a')->execute(['a' => $accountId]);

		foreach (['item_seen', 'discussion_seen', 'comments', 'discussions'] as $table)
			{
			$pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}

		// C1: links from projects back into projects and their labels go
		// first, so no delete below has to change a projects row (as
		// ProjectPurger does).
		$pdo->prepare('UPDATE projects SET status_id = NULL, completed_with_id = NULL WHERE account_id = :a')
			->execute(['a' => $accountId]);

		// C2: items point at each other (parent, "done with", "binned
		// with"). Clear the links, then deepest level first.
		$pdo->prepare('UPDATE items SET completed_with_id = NULL, deleted_with_id = NULL WHERE account_id = :a')
			->execute(['a' => $accountId]);
		$pdo->prepare('DELETE FROM item_assignees WHERE account_id = :a')->execute(['a' => $accountId]);

		for ($level = 4; $level >= 1; $level--)
			{
			$pdo->prepare('DELETE FROM items WHERE account_id = :a AND level = :l')->execute(['a' => $accountId, 'l' => $level]);
			}

		// C6 Part 3: notification mail the test queued holds the account
		// back (mail_queue's key to accounts has no CASCADE).
		foreach ([
			'activity_log', 'user_links', 'user_site_roles', 'project_users',
			'project_visits', 'project_statuses', 'project_levels', 'settings',
			'mail_queue',
			] as $table)
			{
			$pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}

		// Sub-projects before their parents.
		do
			{
			$stmt = $pdo->prepare(
				'DELETE p FROM projects p LEFT JOIN projects c ON c.parent_id = p.id AND c.account_id = p.account_id'
				. ' WHERE p.account_id = :a AND c.id IS NULL'
			);
			$stmt->execute(['a' => $accountId]);
			}
		while ($stmt->rowCount() > 0);

		// C8: the new-browser record and resend marks would go with their
		// people (CASCADE), but they name the account too; gone first.
		// C8 Part 2 sends reset links and types wrong passwords from the
		// People pages: those per-name rows hold the account back too.
		foreach (['known_browsers', 'resend_marks', 'reset_requests', 'login_attempts'] as $table)
			{
			$pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}

		// Users' own rows (sessions, passkeys, links in mail) go with them.
		$pdo->prepare('DELETE FROM users WHERE account_id = :a')->execute(['a' => $accountId]);
		$pdo->prepare('DELETE FROM role_permissions WHERE account_id = :a')->execute(['a' => $accountId]);
		$pdo->prepare('DELETE FROM roles WHERE account_id = :a')->execute(['a' => $accountId]);
		}
	}
