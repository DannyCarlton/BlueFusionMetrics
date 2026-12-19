<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * Which tables in the database are this site's (UPD Part 3).
 *
 * On shared hosting one database often holds another program's tables too,
 * and BlueFusionMetrics gives its own no prefix. Putting a backup back drops
 * tables, so it may touch only the ones named here: core's, by name, and the
 * modules', which all begin m_<module>_.
 *
 * A migration that makes a table adds its name; one that drops a table keeps
 * it here (an older backup may hold it). update-selftest fails while a table
 * is missing.
 */
final class OurTables
	{
	public const CORE = [
		'account_modules', 'account_words', 'accounts', 'activity_log', 'bundle_content', 'comment_files', 'comment_mentions',
		'comment_versions', 'comments', 'cron_jobs', 'discussion_comments', 'discussion_follows', 'discussion_seen',
		'discussion_tags', 'discussions', 'email_tokens', 'file_comments', 'file_follows', 'file_kinds', 'file_link_attempts',
		'file_links', 'file_seen', 'file_tags', 'file_versions', 'files', 'folders', 'item_assignees', 'item_comments',
		'item_due_notices', 'item_files', 'item_follows', 'item_seen', 'item_tags', 'items', 'known_browsers',
		'login_attempts', 'mail_queue', 'migrations', 'module_cursors', 'module_data_downloads', 'modules', 'notifications',
		'notify_cursor', 'notify_prefs', 'passkey_challenges', 'passkeys', 'project_follows', 'project_levels',
		'project_statuses', 'project_users', 'project_visits', 'projects', 'question_imports', 'resend_marks',
		'reset_requests', 'role_permissions', 'roles', 'search_docs', 'search_state', 'search_words', 'sessions', 'settings',
		'stored_files', 'tags', 'user_links', 'user_site_roles', 'users',
		];

	/** The restore's own bookkeeping: never in a backup. */
	public const PROGRESS = 'bfm_update_restore';

	public static function isOurs(string $table): bool
		{
		return in_array($table, self::CORE, true) || preg_match('/\Am_[a-z][a-z0-9]{1,11}_[a-z0-9_]+\z/', $table) === 1;
		}

	/** @return list<string> the tables of this database that are ours, by name */
	public static function in(\PDO $pdo): array
		{
		$all = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")
			->fetchAll(\PDO::FETCH_COLUMN);

		return array_values(array_filter(array_map('strval', $all), self::isOurs(...)));
		}
	}
