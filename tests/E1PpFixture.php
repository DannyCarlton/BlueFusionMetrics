<?php
declare(strict_types=1);

/**
 * E1 Part 1 (E1-BUILDPLAN.md, Q14 A): a made-up ProjectPier database for the
 * importer's tests. Tests only; never shipped (the release gate refuses tests/).
 *
 * The tables are written here from ProjectPier 0.8.6 / 0.9.0-dev's installer
 * schema and the plugins' install SQL (Files, Tags, Tickets, Time, Wiki,
 * Links, Reminders, Form): 28 core tables and 14 plugin tables, the column
 * names, types and defaults as ProjectPier made them, MyISAM. Only the schema
 * was read; no ProjectPier code is used (AGPL).
 *
 * Two variants, the same content in each:
 *   'pp_'  utf8 tables, files on disk ("fs" storage: an upload folder)
 *   'old_' latin1 tables holding UTF-8 bytes, as many old installs did,
 *          files in the database ("mysql" storage: file_repo pieces)
 *
 * Every fault an old database holds that the importer must deal with is
 * named in faults(); bin/e1-selftest.php section PF checks each is really in
 * the database, so later sections can rely on the list.
 *
 * Where ProjectPier's "fs" storage puts a file is not in the copy here (its
 * FileRepository backend is missing): files are written both nested
 * (upload/<first 3>/<next 3>/<id>) and, for one file, flat (upload/<id>), so
 * the importer must find a file by its name wherever it is.
 */
final class E1PpFixture
	{
	/** Plugin tables (the rest are core). */
	public const PLUGIN_TABLES = [
		'project_file_revisions', 'project_files', 'project_folders', 'project_times', 'reminders',
		'wiki_pages', 'wiki_revisions', 'project_links', 'project_categories', 'project_tickets',
		'project_ticket_changes', 'project_ticket_subscriptions', 'project_forms', 'tags',
		];

	/** A 2x2 PNG that GD reads (E1 Part 6: the site redraws it as any uploaded picture). */
	private const PNG = "\x89\x50\x4e\x47\x0d\x0a\x1a\x0a\x00\x00\x00\x0d\x49\x48\x44\x52\x00\x00\x00\x02\x00\x00\x00\x02\x08\x02\x00\x00\x00\xfd\xd4\x9a\x73\x00\x00\x00\x09\x70\x48\x59\x73\x00\x00\x0e\xc4\x00\x00\x0e\xc4\x01"
		. "\x95\x2b\x0e\x1b\x00\x00\x00\x16\x49\x44\x41\x54\x08\xd7\x63\x94\xab\x38\xc1\xc0\xc0\xc0\xc4\xc0\xc0\xc0\xc0\xc0\x00\x00\x0f\xe8\x01\x62\x10\x54\xcd\xcd\x00\x00\x00\x00\x49\x45\x4e\x44\xae\x42\x60\x82";

	/**
	 * Every table: name => column definitions, then keys. Written from the
	 * installer's schema.php and the plugins' init.php files.
	 */
	public static function tables(): array
		{
		$dt   = "datetime NOT NULL default '0000-00-00 00:00:00'";
		$by   = 'int(10) unsigned default NULL';
		$auto = 'int(10) unsigned NOT NULL auto_increment';

		return [
			'administration_tools' => ["`id` {$auto}", "`name` varchar(50) NOT NULL default ''", "`controller` varchar(50) NOT NULL default ''",
				"`action` varchar(50) NOT NULL default ''", "`order` tinyint(3) unsigned NOT NULL default '0'", 'PRIMARY KEY (`id`)'],
			'application_logs' => ["`id` {$auto}", "`taken_by_id` {$by}", "`project_id` int(10) unsigned NOT NULL default '0'",
				"`rel_object_id` int(10) NOT NULL default '0'", '`object_name` text', "`rel_object_manager` varchar(50) NOT NULL default ''",
				"`created_on` {$dt}", "`created_by_id` {$by}", "`action` enum('upload','open','close','delete','edit','add') default NULL",
				"`is_private` tinyint(1) unsigned NOT NULL default '0'", "`is_silent` tinyint(1) unsigned NOT NULL default '0'",
				'PRIMARY KEY (`id`)', 'KEY `created_on` (`created_on`)', 'KEY `project_id` (`project_id`)'],
			'attached_files' => ["`rel_object_manager` varchar(50) NOT NULL default ''", "`rel_object_id` int(10) unsigned NOT NULL default '0'",
				"`file_id` int(10) unsigned NOT NULL default '0'", "`created_on` {$dt}", "`created_by_id` {$by}",
				'PRIMARY KEY (`rel_object_manager`,`rel_object_id`,`file_id`)'],
			'comments' => ["`id` {$auto}", "`rel_object_id` int(10) unsigned NOT NULL default '0'", "`rel_object_manager` varchar(50) NOT NULL default ''",
				'`text` text', "`is_private` tinyint(1) unsigned NOT NULL default '0'", "`is_anonymous` tinyint(1) unsigned NOT NULL default '0'",
				'`author_name` varchar(50) default NULL', '`author_email` varchar(100) default NULL', "`author_homepage` varchar(100) NOT NULL default ''",
				"`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}", "`updated_by_id` {$by}",
				'PRIMARY KEY (`id`)', 'KEY `object_id` (`rel_object_id`,`rel_object_manager`)', 'KEY `created_on` (`created_on`)'],
			'companies' => ["`id` {$auto}", '`client_of_id` int(10) unsigned default NULL', '`name` varchar(50) default NULL', '`description` text',
				'`email` varchar(100) default NULL', '`homepage` varchar(100) default NULL', '`address` varchar(100) default NULL',
				'`address2` varchar(100) default NULL', '`city` varchar(50) default NULL', '`state` varchar(50) default NULL',
				'`zipcode` varchar(50) default NULL', '`country` varchar(50) default NULL', '`phone_number` varchar(50) default NULL',
				'`fax_number` varchar(50) default NULL', '`logo_file` varchar(50) default NULL', "`is_favorite` tinyint(1) unsigned NOT NULL default 0",
				"`timezone` float(4,2) NOT NULL default '0.0'", "`hide_welcome_info` tinyint(1) unsigned NOT NULL default '0'",
				"`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}", "`updated_by_id` {$by}",
				'PRIMARY KEY (`id`)', 'KEY `client_of_id` (`client_of_id`)'],
			'config_categories' => ["`id` {$auto}", "`name` varchar(50) NOT NULL default ''", "`is_system` tinyint(1) unsigned NOT NULL default '0'",
				"`category_order` tinyint(3) unsigned NOT NULL default '0'", 'PRIMARY KEY (`id`)', 'UNIQUE KEY `name` (`name`)'],
			'config_options' => ["`id` {$auto}", "`category_name` varchar(50) NOT NULL default ''", "`name` varchar(50) NOT NULL default ''", '`value` text',
				"`config_handler_class` varchar(50) NOT NULL default ''", "`is_system` tinyint(1) unsigned NOT NULL default '0'",
				"`option_order` tinyint(3) unsigned NOT NULL default '0'", '`dev_comment` varchar(255) default NULL',
				'PRIMARY KEY (`id`)', 'UNIQUE KEY `name` (`name`)'],
			'contacts' => ["`id` {$auto}", "`company_id` int(10) unsigned NOT NULL default 0", "`user_id` int(10) unsigned NOT NULL default 0",
				'`email` varchar(255) default NULL', "`display_name` varchar(50) NOT NULL default ''", "`first_name` varchar(50) NOT NULL default ''",
				"`middle_name` varchar(50) NOT NULL default ''", "`last_name` varchar(50) NOT NULL default ''", '`title` varchar(50) default NULL',
				'`avatar_file` varchar(50) default NULL', "`use_gravatar` tinyint(1) unsigned NOT NULL default 0",
				"`is_favorite` tinyint(1) unsigned NOT NULL default 0", "`timezone` float(4,2) NOT NULL default '0.0'",
				'`office_number` varchar(50) default NULL', '`fax_number` varchar(50) default NULL', '`mobile_number` varchar(50) default NULL',
				'`home_number` varchar(50) default NULL', "`license_plate` varchar(50) NOT NULL default ''",
				"`food_preferences` varchar(50) NOT NULL default ''", "`department_details` varchar(50) NOT NULL default ''",
				"`location_details` varchar(50) NOT NULL default ''", "`language_preferences` varchar(50) NOT NULL default ''",
				"`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}", "`updated_by_id` {$by}",
				'PRIMARY KEY (`id`)', 'KEY `email` (`email`)', 'KEY `company_id` (`company_id`)'],
			'contact_im_values' => ["`contact_id` int(10) unsigned NOT NULL default 0", "`im_type_id` int(10) unsigned NOT NULL default 0",
				'`im_value` varchar(255) default NULL', "`is_default` tinyint(1) unsigned NOT NULL default 0", 'PRIMARY KEY (`contact_id`,`im_type_id`)'],
			'file_repo' => ["`id` varchar(50) NOT NULL default ''", "`seq` int(10) unsigned NOT NULL default '0'", '`content` longblob NOT NULL',
				"`order` int(10) unsigned NOT NULL default '0'", 'PRIMARY KEY (`id`,`seq`)', 'KEY `order` (`order`)'],
			'file_repo_attributes' => ["`id` varchar(50) NOT NULL default ''", "`attribute` varchar(50) NOT NULL default ''", '`value` text NOT NULL',
				'PRIMARY KEY (`id`,`attribute`)'],
			'file_types' => ["`id` {$auto}", "`extension` varchar(10) NOT NULL default ''", "`icon` varchar(50) NOT NULL default ''",
				"`is_searchable` tinyint(1) unsigned NOT NULL default '0'", "`is_image` tinyint(1) unsigned NOT NULL default '0'",
				'PRIMARY KEY (`id`)', 'UNIQUE KEY `extension` (`extension`)'],
			'im_types' => ["`id` {$auto}", "`name` varchar(50) NOT NULL default ''", "`icon` varchar(50) NOT NULL default ''", 'PRIMARY KEY (`id`)'],
			'message_subscriptions' => ["`message_id` int(10) unsigned NOT NULL default '0'", "`user_id` int(10) unsigned NOT NULL default '0'",
				'PRIMARY KEY (`message_id`,`user_id`)'],
			'page_attachments' => ["`id` {$auto}", '`rel_object_id` int(10) unsigned NULL', '`rel_object_manager` varchar(50) NULL',
				'`project_id` int(10) unsigned NOT NULL', "`page_name` varchar(50) NOT NULL default ''", '`text` text NOT NULL',
				"`order` tinyint(3) NOT NULL default '0'", "`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}", "`updated_by_id` {$by}",
				'PRIMARY KEY (`id`)'],
			'permissions' => ["`id` {$auto}", '`source` varchar(50) NOT NULL', '`permission` varchar(100) NOT NULL', 'PRIMARY KEY (`id`)'],
			'plugins' => ['`plugin_id` int(10) unsigned NOT NULL auto_increment', '`name` varchar(100) NOT NULL',
				"`installed` tinyint(1) unsigned NOT NULL default '0'", 'PRIMARY KEY (`plugin_id`)'],
			'project_companies' => ["`project_id` int(10) unsigned NOT NULL default '0'", "`company_id` int(10) unsigned NOT NULL default '0'",
				'PRIMARY KEY (`project_id`,`company_id`)'],
			'project_messages' => ["`id` {$auto}", "`milestone_id` int(10) unsigned NOT NULL default '0'", '`project_id` int(10) unsigned default NULL',
				'`title` varchar(100) default NULL', '`text` text', '`additional_text` text', "`is_important` tinyint(1) unsigned NOT NULL default '0'",
				"`is_private` tinyint(1) unsigned NOT NULL default '0'", "`comments_enabled` tinyint(1) unsigned NOT NULL default '0'",
				"`anonymous_comments_enabled` tinyint(1) unsigned NOT NULL default '0'", "`created_on` {$dt}", "`created_by_id` {$by}",
				"`updated_on` {$dt}", "`updated_by_id` {$by}", 'PRIMARY KEY (`id`)', 'KEY `project_id` (`project_id`)'],
			'project_milestones' => ["`id` {$auto}", '`project_id` int(10) unsigned default NULL', '`name` varchar(100) default NULL', '`description` text',
				"`due_date` {$dt}", "`goal` int(3) unsigned NOT NULL default '0'", "`assigned_to_company_id` int(10) NOT NULL default '0'",
				"`assigned_to_user_id` int(10) unsigned NOT NULL default '0'", "`is_private` tinyint(1) unsigned NOT NULL default '0'",
				"`completed_on` {$dt}", "`completed_by_id` {$by}", "`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}",
				"`updated_by_id` {$by}", 'PRIMARY KEY (`id`)', 'KEY `project_id` (`project_id`)'],
			'project_task_lists' => ["`id` {$auto}", "`milestone_id` int(10) unsigned NOT NULL default '0'", '`project_id` int(10) unsigned default NULL',
				'`name` varchar(100) default NULL', "`priority` int(3) unsigned NOT NULL default '0'", '`description` text', "`start_date` {$dt}",
				"`due_date` {$dt}", "`score` int(3) unsigned NOT NULL default '0'", "`is_private` tinyint(1) unsigned NOT NULL default '0'",
				"`completed_on` {$dt}", "`completed_by_id` {$by}", '`created_on` datetime default NULL', "`created_by_id` int(10) unsigned NOT NULL default '0'",
				'`updated_on` datetime default NULL', "`updated_by_id` int(10) unsigned NOT NULL default '0'", "`order` tinyint(3) unsigned NOT NULL default '0'",
				'PRIMARY KEY (`id`)', 'KEY `milestone_id` (`milestone_id`)', 'KEY `project_id` (`project_id`)'],
			'project_tasks' => ["`id` {$auto}", '`task_list_id` int(10) unsigned default NULL', '`text` text', "`start_date` {$dt}", "`due_date` {$dt}",
				'`assigned_to_company_id` int(10) unsigned default NULL', '`assigned_to_user_id` int(10) unsigned default NULL', "`completed_on` {$dt}",
				"`completed_by_id` {$by}", "`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}", "`updated_by_id` {$by}",
				"`order` int(10) unsigned NOT NULL default '0'", 'PRIMARY KEY (`id`)', 'KEY `task_list_id` (`task_list_id`)'],
			'project_users' => ["`project_id` int(10) unsigned NOT NULL default '0'", "`user_id` int(10) unsigned NOT NULL default '0'",
				"`note` text", "`role_id` int(10) unsigned NOT NULL default '0'", "`created_on` {$dt}", "`created_by_id` {$by}",
				'PRIMARY KEY (`project_id`,`user_id`)'],
			'projects' => ["`id` {$auto}", '`name` varchar(50) default NULL', "`parent_id` int(10) unsigned NOT NULL default 0",
				"`priority` int(3) unsigned NOT NULL default '0'", '`description` text', "`show_description_in_overview` tinyint(1) unsigned NOT NULL default '0'",
				'`logo_file` varchar(44) default NULL', "`completed_on` {$dt}", '`completed_by_id` int(11) default NULL', "`created_on` {$dt}",
				"`created_by_id` {$by}", "`updated_on` {$dt}", "`updated_by_id` {$by}", 'PRIMARY KEY (`id`)'],
			'searchable_objects' => ["`rel_object_manager` varchar(50) NOT NULL default ''", "`rel_object_id` int(10) unsigned NOT NULL default '0'",
				"`column_name` varchar(50) NOT NULL default ''", '`content` text NOT NULL', "`project_id` int(10) unsigned NOT NULL default '0'",
				"`is_private` tinyint(1) unsigned NOT NULL default '0'", 'PRIMARY KEY (`rel_object_manager`,`rel_object_id`,`column_name`)',
				'FULLTEXT KEY `content` (`content`)'],
			'user_im_values' => ["`user_id` int(10) unsigned NOT NULL default '0'", "`im_type_id` tinyint(3) unsigned NOT NULL default '0'",
				"`value` varchar(50) NOT NULL default ''", "`is_default` tinyint(1) unsigned NOT NULL default '0'", 'PRIMARY KEY (`user_id`,`im_type_id`)'],
			'project_user_permissions' => ['`user_id` int(10) unsigned NOT NULL', '`project_id` int(10) unsigned NOT NULL',
				'`permission_id` int(10) unsigned NOT NULL', 'PRIMARY KEY (`user_id`,`project_id`,`permission_id`)'],
			'users' => ["`id` {$auto}", "`username` varchar(50) NOT NULL default ''", '`email` varchar(100) default NULL', "`token` varchar(50) NOT NULL default ''",
				"`salt` varchar(50) NOT NULL default ''", "`twister` varchar(10) NOT NULL default ''", "`locale` varchar(50) NOT NULL default ''",
				"`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}", "`updated_by_id` {$by}", "`last_login` {$dt}",
				"`last_visit` {$dt}", "`last_activity` {$dt}", '`is_admin` tinyint(1) unsigned default NULL',
				"`auto_assign` tinyint(1) unsigned NOT NULL default '0'", "`use_LDAP` tinyint(1) unsigned NOT NULL default '0'",
				'PRIMARY KEY (`id`)', 'UNIQUE KEY `username` (`username`)', 'KEY `email` (`email`)'],

			// ---- plugins
			'project_file_revisions' => ["`id` {$auto}", "`file_id` int(10) unsigned NOT NULL default '0'", "`file_type_id` smallint(5) unsigned NOT NULL default '0'",
				"`repository_id` varchar(40) NOT NULL default ''", "`filename` varchar(100) NOT NULL default ''", '`thumb_filename` varchar(44) default NULL',
				"`revision_number` int(10) unsigned NOT NULL default '0'", '`comment` text', "`type_string` varchar(140) NOT NULL default ''",
				"`filesize` int(10) unsigned NOT NULL default '0'", "`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}",
				"`updated_by_id` {$by}", 'PRIMARY KEY (`id`)', 'KEY `file_id` (`file_id`)'],
			'project_files' => ["`id` {$auto}", "`project_id` int(10) unsigned NOT NULL default '0'", "`folder_id` smallint(5) unsigned NOT NULL default '0'",
				"`filename` varchar(100) NOT NULL default ''", '`description` text', "`is_private` tinyint(1) unsigned NOT NULL default '0'",
				"`is_important` tinyint(1) unsigned NOT NULL default '0'", "`is_locked` tinyint(1) unsigned NOT NULL default '0'",
				"`is_visible` tinyint(1) unsigned NOT NULL default '0'", "`expiration_time` {$dt}", "`comments_enabled` tinyint(1) unsigned NOT NULL default '0'",
				"`anonymous_comments_enabled` tinyint(1) unsigned NOT NULL default '0'", "`created_on` {$dt}", "`created_by_id` int(10) unsigned default '0'",
				"`updated_on` {$dt}", "`updated_by_id` int(10) unsigned default '0'", 'PRIMARY KEY (`id`)', 'KEY `project_id` (`project_id`)'],
			'project_folders' => ["`id` {$auto}", "`project_id` int(10) unsigned NOT NULL default '0'", "`name` varchar(50) NOT NULL default ''",
				"`parent_id` int(10) unsigned NOT NULL default '0'", 'PRIMARY KEY (`id`)'],
			'project_times' => ["`id` {$auto}", '`project_id` int(10) unsigned default NULL', '`task_list_id` int(11) default NULL', '`task_id` int(11) default NULL',
				'`name` varchar(100) default NULL', '`description` text default NULL', "`done_date` {$dt}", "`hours` float(4,2) NOT NULL default '0.00'",
				"`is_billable` tinyint(1) unsigned NOT NULL default '1'", "`assigned_to_company_id` smallint(10) NOT NULL default '0'",
				"`assigned_to_user_id` int(10) unsigned NOT NULL default '0'", "`is_private` tinyint(1) unsigned NOT NULL default '0'",
				"`is_closed` tinyint(1) unsigned NOT NULL default '0'", "`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}",
				"`updated_by_id` {$by}", 'PRIMARY KEY (`id`)'],
			'reminders' => ["`user_id` int(10) unsigned NOT NULL default '0'", '`reminders_enabled` boolean',
				"`summarized_by` enum('all','project','milestone','task list','task') NOT NULL", "`days_in_future` int unsigned NOT NULL default '0'",
				'`include_everyone` boolean', "`reminder_days` set('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday')",
				'`reports_enabled` boolean', '`reports_summarized_by` boolean', '`reports_include` boolean', '`reports_activity` boolean',
				"`report_day` enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday')", 'PRIMARY KEY (`user_id`)'],
			'wiki_pages' => ["`id` {$auto}", '`parent_id` int(10) unsigned NOT NULL default 0', '`revision` int(10) unsigned default NULL',
				'`project_id` int(10) unsigned default NULL', "`project_sidebar` tinyint(1) unsigned default '0'", "`project_index` tinyint(1) unsigned default '0'",
				"`publish` tinyint(1) unsigned default '0'", "`locked` tinyint(1) default '0'", '`locked_by_id` int(10) unsigned default NULL',
				"`locked_on` datetime default '0000-00-00 00:00:00'", 'PRIMARY KEY (`id`)'],
			'wiki_revisions' => ["`id` {$auto}", '`project_id` int(10) unsigned default NULL', '`page_id` int(10) unsigned default NULL',
				'`revision` tinyint(3) unsigned default NULL', '`name` varchar(50) NOT NULL', '`content` text NOT NULL', '`created_on` datetime default NULL',
				"`created_by_id` {$by}", '`log_message` varchar(255) default NULL', 'PRIMARY KEY (`id`)'],
			'project_links' => ["`id` {$auto}", "`project_id` int(10) unsigned NOT NULL default '0'", '`folder_id` int(10) NOT NULL default 0',
				"`title` varchar(50) NOT NULL default ''", '`url` text', "`description` text", "`logo_file` varchar(50) default ''", "`created_on` {$dt}",
				"`created_by_id` {$by}", 'PRIMARY KEY (`id`)'],
			'project_categories' => ["`id` {$auto}", "`project_id` int(10) unsigned NOT NULL default '0'", "`name` varchar(50) NOT NULL default ''",
				'`description` varchar(255) default NULL', 'PRIMARY KEY (`id`)'],
			'project_tickets' => ["`id` {$auto}", "`project_id` int(10) unsigned NOT NULL default '0'", '`milestone_id` int(10) unsigned NOT NULL default 0',
				'`category_id` int(10) unsigned default NULL', '`assigned_to_company_id` int(10) unsigned default NULL',
				'`assigned_to_user_id` int(10) unsigned default NULL', "`summary` varchar(255) NOT NULL default ''",
				"`type` enum('defect','enhancement','feature request') NOT NULL default 'defect'", '`description` text',
				"`priority` enum('critical','major','minor','trivial') NOT NULL default 'major'",
				"`state` enum('opened','confirmed','not reproducable','test and confirm','fixed','closed','none') NOT NULL default 'opened'",
				"`is_private` tinyint(1) NOT NULL default '0'", "`due_date` {$dt}", "`closed_on` {$dt}", '`closed_by_id` int(10) default NULL',
				"`created_on` {$dt}", "`created_by_id` {$by}", "`updated_on` {$dt}", '`updated_by_id` int(10) default NULL',
				"`updated` enum('settings','comment','attachment','open','closed') default NULL", 'PRIMARY KEY (`id`)'],
			'project_ticket_changes' => ["`id` {$auto}", "`ticket_id` int(10) unsigned NOT NULL default '0'",
				"`type` enum('milestone','status','priority','assigned to','summary','category','type','private','comment','attachment') default NULL",
				"`from_data` varchar(255) NOT NULL default ''", "`to_data` varchar(255) NOT NULL default ''", "`created_on` {$dt}",
				'`created_by_id` int(10) default NULL', 'PRIMARY KEY (`id`)'],
			'project_ticket_subscriptions' => ["`ticket_id` int(10) unsigned NOT NULL default '0'", "`user_id` int(10) unsigned NOT NULL default '0'",
				'PRIMARY KEY (`ticket_id`,`user_id`)'],
			'project_forms' => ["`id` {$auto}", "`project_id` int(10) unsigned NOT NULL default '0'", "`name` varchar(50) NOT NULL default ''",
				'`description` text NOT NULL', '`success_message` text NOT NULL', "`action` enum('add_comment','add_task') NOT NULL default 'add_comment'",
				"`in_object_id` int(10) unsigned NOT NULL default '0'", '`created_on` datetime default NULL', "`created_by_id` int(10) unsigned NOT NULL default '0'",
				"`updated_on` {$dt}", "`updated_by_id` int(10) unsigned NOT NULL default '0'", "`is_visible` tinyint(1) unsigned NOT NULL default '0'",
				"`is_enabled` tinyint(1) unsigned NOT NULL default '0'", "`order` tinyint(3) NOT NULL default '0'", 'PRIMARY KEY (`id`)'],
			'tags' => ["`id` {$auto}", "`project_id` int(10) unsigned NOT NULL default '0'", "`tag` varchar(50) NOT NULL default ''",
				"`rel_object_id` int(10) unsigned NOT NULL default '0'", "`rel_object_manager` varchar(50) NOT NULL default ''",
				'`created_on` datetime default NULL', "`created_by_id` int(10) unsigned NOT NULL default '0'", "`is_private` tinyint(1) NOT NULL default '0'",
				'PRIMARY KEY (`id`)'],
			];
		}

	/** The variants: prefix => [charset of the tables, storage]. */
	public static function variants(): array
		{
		return ['pp_' => ['charset' => 'utf8', 'storage' => 'fs'], 'old_' => ['charset' => 'latin1', 'storage' => 'mysql']];
		}

	/**
	 * Every fault in the made-up database: key => [what it is, the variants
	 * holding it]. Section PF checks each one is there.
	 */
	public static function faults(): array
		{
		$both = ['pp_', 'old_'];

		return [
			'zero_dates'          => ['dates of 0000-00-00 (a milestone\'s due date, a task\'s dates, a comment\'s made date)', $both],
			'orphan_task'         => ['task 90 in task list 999, which does not exist', $both],
			'orphan_comment'      => ['comment 90 on message 404, which does not exist', $both],
			'unknown_manager'     => ['comment 91 on a "ProjectPolls" and an attachment on a "Widgets": managers from no installed plugin', $both],
			'orphan_membership'   => ['project_users rows for project 77 (no such project) and for user 99 (no such user)', $both],
			'user_no_email'       => ['user 4 has no email', $both],
			'shared_email'        => ['users 5 and 6 share one email, in different letter cases', $both],
			'login_taken'         => ['user 7 logs in as "anna" (the tests make a site person named anna first)', $both],
			'long_title'          => ['task 30\'s text is 294 characters long', $both],
			'anonymous_comment'   => ['comment 4 is anonymous (Visitor Vera, with an email and homepage)', $both],
			'private_milestone'   => ['milestone 3 is private, with a task list (4) and a task under it', $both],
			'private_list_open'   => ['task list 5 is private, with no milestone', $both],
			'private_message'     => ['message 3 is private, with a comment', $both],
			'private_comment_open' => ['comment 5 is private, on message 1, which is not', $both],
			'private_file_open'   => ['file 4 is private, in a folder that is not', $both],
			'private_ticket'      => ['ticket 3 is private', $both],
			'deep_folders'        => ['folders nested 17 deep (the site allows 15), file 3 in the deepest', $both],
			'file_no_revision'    => ['file 5 has no revision', $both],
			'missing_file_content' => ['file 6\'s revision has no content (no file on disk; no file_repo rows)', $both],
			'repo_pieces_order'   => ['file 1\'s first revision is in 4 file_repo pieces (seq 0 to 3), inserted out of order', ['old_']],
			'flat_upload'         => ['file 2\'s content is at the top of the upload folder, not nested', ['pp_']],
			'refused_kind'        => ['file 7 is script.php, a kind this site never takes', $both],
			'other_kind_revision' => ['file 8 (Home.txt) has a second revision (10) holding a PNG picture', $both],
			'same_name_file'      => ['file 9 "Spec.txt" is beside file 1 "spec.txt" in folder 1 (one name, letter case aside), its comments off', $both],
			'same_name_folder'    => ['folder 31 "DOCS" is beside folder 1 "Docs" at the top of project 1', $both],
			'wiki_folder_name'    => ['folder 32 "wiki" is at the top of project 3, which has a wiki page (3)', $both],
			'same_name_wiki_page' => ['wiki page 4 "home" is beside page 1 "Home" in project 1 (one name, letter case aside)', $both],
			'empty_wiki_page'     => ['wiki page 5\'s one revision (6) is empty', $both],
			'unsafe_link'         => ['link 3\'s address is javascript:alert(1)', $both],
			'ticket_gone_milestone' => ['ticket 4, in project 4 (no milestones), names milestone 77, which does not exist', $both],
			'orphan_ticket_change' => ['ticket change 3 is on ticket 99, which does not exist', $both],
			'latin1_tables'       => ['every table is latin1 holding UTF-8 bytes (read it as latin1 or the text is garbled)', ['old_']],
			'bad_utf8'            => ['comment 8\'s text has a byte sequence that is not UTF-8', ['old_']],
			'no_milestones'       => ['project 4 has task lists but no milestones', $both],
			'list_without_milestone' => ['task list 3 in project 1 has no milestone', $both],
			'due_before_start'    => ['task 3 is due (2010-02-01) before it starts (2010-03-01)', $both],
			'long_notes'          => ['milestone 4\'s description is 22,100 characters (the site holds 20,000)', $both],
			'windows_newlines'    => ['task list 1\'s description and comment 6 break lines with CR LF', $both],
			'assignee_not_member' => ['task 9 in project 4 is for user 3, who is not a member of project 4', $both],
			'message_author_gone' => ['message 5 in project 4 has no title and no text, its comments off, and was written by user 99, who does not exist', $both],
			'tag_twice'           => ['tag 7, "IMPORTANT", is on message 1, which ProjectPier also marked important', $both],
			'many_tags'           => ['message 2 carries 22 tags (tags 8 to 29, "label 01" to "label 22"); the site allows 20 on one thing', $both],
			];
		}

	/** Drops every fixture table with this prefix. */
	public static function drop(PDO $pdo, string $prefix): void
		{
		self::checkPrefix($prefix);

		foreach (array_keys(self::tables()) as $t)
			{
			$pdo->exec('DROP TABLE IF EXISTS `' . $prefix . $t . '`');
			}
		}

	/**
	 * Builds one variant: drops and makes its tables, fills them, and on "fs"
	 * writes the files under $uploadDir (made empty first). Returns the counts
	 * of rows in each table.
	 */
	public static function build(PDO $pdo, string $prefix, ?string $uploadDir = null): array
		{
		self::checkPrefix($prefix);
		$v = self::variants()[$prefix];

		if ($v['storage'] === 'fs' && ($uploadDir === null || $uploadDir === ''))
			{
			throw new InvalidArgumentException('The fs variant needs an upload folder.');
			}

		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("SET SESSION sql_mode = ''");
		self::drop($pdo, $prefix);

		foreach (self::tables() as $t => $cols)
			{
			$pdo->exec('CREATE TABLE `' . $prefix . $t . "` (\n  " . implode(",\n  ", $cols) . "\n) ENGINE=MyISAM DEFAULT CHARSET=" . $v['charset']);
			}

		// latin1 tables get UTF-8 bytes as they are, the way PHP's mysql_* with
		// its latin1 default wrote them; utf8 tables get them as utf8.
		$pdo->exec($v['charset'] === 'latin1' ? 'SET NAMES latin1' : 'SET NAMES utf8');

		$files = [];
		self::fill(self::inserter($pdo, $prefix), $prefix, $files);
		self::storeFiles($pdo, $prefix, $v['storage'], $uploadDir, $files);
		$pdo->exec('SET NAMES utf8mb4');

		$counts = [];

		foreach (array_keys(self::tables()) as $t)
			{
			$counts[$t] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $prefix . $t . '`')->fetchColumn();
			}

		return $counts;
		}

	/** The file contents the fixture stores: repository id => bytes (null: none stored). */
	public static function fileContents(): array
		{
		$out = [];

		foreach (self::revisions() as $r)
			{
			$out[$r['repository_id']] = $r['bytes'];
			}

		return $out;
		}

	/** The wiki revisions' text: revision id => content (Part 7: each becomes a Markdown file's version, byte for byte). */
	public static function wikiContents(): array
		{
		return [1 => 'Welcome to the wiki.', 2 => "Welcome to the wiki.\n\nSee [[How we work]].", 3 => 'Small steps.', 4 => "Kept for the record.\n",
			5 => 'A second home page, its name in other letters.', 6 => ''];
		}

	// ----------------------------------------------------------------- inside

	private static function checkPrefix(string $prefix): void
		{
		if (!array_key_exists($prefix, self::variants()))
			{
			throw new InvalidArgumentException('Unknown fixture prefix: ' . $prefix);
			}
		}

	private static function inserter(PDO $pdo, string $prefix): Closure
		{
		return static function (string $table, array $row) use ($pdo, $prefix): void
			{
			$cols = array_keys($row);
			$sql  = 'INSERT INTO `' . $prefix . $table . '` (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
			$st   = $pdo->prepare($sql);
			$i    = 1;

			foreach ($row as $val)
				{
				$st->bindValue($i++, $val, $val === null ? PDO::PARAM_NULL : (is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR));
				}

			$st->execute();
			};
		}

	/** Each revision: id, file, number, repository id, name, type, bytes (null = content missing). */
	private static function revisions(): array
		{
		$spec1 = "Site spec, first draft.\nPages: home, about, contact.\n";
		$spec2 = "Site spec, second draft.\nPages: home, about, contact, blog.\nCaf\u{00E9} menu page added.\n";

		return [
			['id' => 1, 'file_id' => 1, 'n' => 1, 'repository_id' => sha1('rev1'), 'filename' => 'spec.txt', 'type' => 'text/plain', 'bytes' => $spec1, 'on' => '2010-02-01 10:00:00', 'by' => 2],
			['id' => 2, 'file_id' => 1, 'n' => 2, 'repository_id' => sha1('rev2'), 'filename' => 'spec.txt', 'type' => 'text/plain', 'bytes' => $spec2, 'on' => '2010-02-08 11:30:00', 'by' => 1],
			['id' => 3, 'file_id' => 2, 'n' => 1, 'repository_id' => sha1('rev3'), 'filename' => 'logo.png', 'type' => 'image/png', 'bytes' => self::PNG, 'on' => '2010-02-02 09:00:00', 'by' => 3],
			['id' => 4, 'file_id' => 3, 'n' => 1, 'repository_id' => sha1('rev4'), 'filename' => 'deep.txt', 'type' => 'text/plain', 'bytes' => "At the bottom of the folders.\n", 'on' => '2010-02-03 09:00:00', 'by' => 2],
			['id' => 5, 'file_id' => 4, 'n' => 1, 'repository_id' => sha1('rev5'), 'filename' => 'salaries.csv', 'type' => 'text/csv', 'bytes' => "name,amount\nOlive,100\n", 'on' => '2010-02-04 09:00:00', 'by' => 1],
			['id' => 6, 'file_id' => 6, 'n' => 1, 'repository_id' => sha1('rev6'), 'filename' => 'missing.txt', 'type' => 'text/plain', 'bytes' => null, 'on' => '2010-02-05 09:00:00', 'by' => 2],
			['id' => 7, 'file_id' => 7, 'n' => 1, 'repository_id' => sha1('rev7'), 'filename' => 'script.php', 'type' => 'application/x-php', 'bytes' => "<?php echo 'hi';\n", 'on' => '2010-02-06 09:00:00', 'by' => 3],
			['id' => 8, 'file_id' => 8, 'n' => 1, 'repository_id' => sha1('rev8'), 'filename' => 'Home.txt', 'type' => 'text/plain', 'bytes' => "Old archive notes.\n", 'on' => '2009-03-06 09:00:00', 'by' => 5],
			['id' => 9, 'file_id' => 9, 'n' => 1, 'repository_id' => sha1('rev9'), 'filename' => 'Spec.txt', 'type' => 'text/plain', 'bytes' => "Another spec, its name in other letters.\n", 'on' => '2010-02-07 09:00:00', 'by' => 3],
			['id' => 10, 'file_id' => 8, 'n' => 2, 'repository_id' => sha1('rev10'), 'filename' => 'Home.txt', 'type' => 'image/png', 'bytes' => self::PNG, 'on' => '2009-03-07 09:00:00', 'by' => 5],
			];
		}

	private static function storeFiles(PDO $pdo, string $prefix, string $storage, ?string $uploadDir, array $files): void
		{
		if ($storage === 'fs')
			{
			self::emptyDir((string) $uploadDir);

			foreach (self::revisions() as $r)
				{
				if ($r['bytes'] === null)
					{
					continue;
					}

				$id  = $r['repository_id'];
				$dir = $r['file_id'] === 2 ? $uploadDir : $uploadDir . '/' . substr($id, 0, 3) . '/' . substr($id, 3, 3);

				if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir))
					{
					throw new RuntimeException('Could not make ' . $dir);
					}

				if (file_put_contents($dir . '/' . $id, $r['bytes']) !== strlen($r['bytes']))
					{
					throw new RuntimeException('Could not write ' . $dir . '/' . $id);
					}
				}

			$pdo->prepare('INSERT INTO `' . $prefix . "config_options` (category_name, name, value, config_handler_class) VALUES ('general', 'file_storage_adapter', 'fs', 'FileStorageConfigHandler')")->execute();
			return;
			}

		$ins = self::inserter($pdo, $prefix);

		foreach (self::revisions() as $r)
			{
			if ($r['bytes'] === null)
				{
				continue;
				}

			$id     = $r['repository_id'];
			$pieces = $r['file_id'] === 1 && $r['n'] === 1 ? str_split($r['bytes'], (int) ceil(strlen($r['bytes']) / 4)) : [$r['bytes']];
			$order  = array_keys($pieces);

			if (count($pieces) > 1)
				{
				$order = [2, 0, 3, 1];
				}

			foreach ($order as $seq)
				{
				$st = $pdo->prepare('INSERT INTO `' . $prefix . 'file_repo` (`id`, `seq`, `content`, `order`) VALUES (?, ?, ?, ?)');
				$st->bindValue(1, $id);
				$st->bindValue(2, $seq, PDO::PARAM_INT);
				$st->bindValue(3, $pieces[$seq], PDO::PARAM_LOB);
				$st->bindValue(4, $seq, PDO::PARAM_INT);
				$st->execute();
				}

			$ins('file_repo_attributes', ['id' => $id, 'attribute' => 'name', 'value' => $r['filename']]);
			$ins('file_repo_attributes', ['id' => $id, 'attribute' => 'type', 'value' => $r['type']]);
			}

		$ins('config_options', ['category_name' => 'general', 'name' => 'file_storage_adapter', 'value' => 'mysql', 'config_handler_class' => 'FileStorageConfigHandler']);
		}

	private static function emptyDir(string $dir): void
		{
		if (is_dir($dir))
			{
			$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

			foreach ($it as $f)
				{
				$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
				}

			return;
			}

		if (!mkdir($dir, 0775, true) && !is_dir($dir))
			{
			throw new RuntimeException('Could not make ' . $dir);
			}
		}

	/** The content, the same in both variants. */
	private static function fill(Closure $ins, string $prefix, array &$files): void
		{
		$z = '0000-00-00 00:00:00';

		// ---------------------------------------------------------- site
		foreach ([[1, 'files', 'manage'], [2, 'files', 'upload'], [3, 'milestones', 'manage'], [4, 'messages', 'manage'], [5, 'tasks', 'manage'],
			[8, 'tickets', 'manage'], [9, 'projects', 'manage'], [11, 'times', 'manage'], [14, 'messages', 'access'], [15, 'tasks', 'access'],
			[16, 'files', 'access'], [17, 'forms', 'access'], [18, 'wiki', 'access'], [19, 'wiki', 'manage'], [20, 'projects', 'access'],
			[21, 'contacts', 'access'], [22, 'contacts', 'manage'], [23, 'search', 'access'], [24, 'tags', 'access'], [25, 'reports', 'access']] as [$id, $s, $p])
			{
			$ins('permissions', ['id' => $id, 'source' => $s, 'permission' => $p]);
			}

		foreach (['files', 'tags', 'tickets', 'time', 'wiki', 'links', 'reminders', 'form'] as $i => $name)
			{
			$ins('plugins', ['plugin_id' => $i + 1, 'name' => $name, 'installed' => 1]);
			}

		$ins('config_categories', ['id' => 1, 'name' => 'general', 'is_system' => 0, 'category_order' => 1]);
		$ins('config_options', ['category_name' => 'general', 'name' => 'site_name', 'value' => 'Carlton Web projects', 'config_handler_class' => 'StringConfigHandler']);
		$ins('file_types', ['id' => 1, 'extension' => 'txt', 'icon' => 'doc.png', 'is_searchable' => 1]);
		$ins('file_types', ['id' => 2, 'extension' => 'png', 'icon' => 'image.png', 'is_image' => 1]);
		$ins('im_types', ['id' => 1, 'name' => 'Jabber', 'icon' => 'jabber.gif']);

		// ---------------------------------------------------- companies
		$ins('companies', ['id' => 1, 'client_of_id' => 0, 'name' => 'Carlton Web', 'email' => 'office@pp.example', 'timezone' => -6, 'created_on' => '2009-01-01 08:00:00', 'created_by_id' => 1]);
		$ins('companies', ['id' => 2, 'client_of_id' => 1, 'name' => 'Acme Homeschool', 'city' => 'Tulsa', 'phone_number' => '918-555-0100', 'created_on' => '2009-02-01 08:00:00', 'created_by_id' => 1]);
		$ins('companies', ['id' => 3, 'client_of_id' => 1, 'name' => "Caf\u{00E9} M\u{00FC}ller GmbH", 'country' => 'DE', 'timezone' => 1, 'created_on' => '2009-03-01 08:00:00', 'created_by_id' => 1]);

		// -------------------------------------------------------- people
		$people = [
			// id, login, email, admin, company, display, first, last, timezone
			[1, 'danny', 'danny@pp.example', 1, 1, 'Danny Admin', 'Danny', 'Admin', -6.0],
			[2, 'olive', 'olive@pp.example', 0, 1, 'Olive Owner-Staff', 'Olive', 'Staff', -6.0],
			[3, 'carl', 'carl@pp.example', 0, 2, 'Carl Client', 'Carl', 'Client', 0.0],
			[4, 'nomail', '', 0, 2, 'No Mail Nate', 'Nate', 'Nomail', 5.5],
			[5, 'twin1', 'twin@pp.example', 0, 3, "J\u{00FC}rgen Twin", "J\u{00FC}rgen", 'Twin', 1.0],
			[6, 'twin2', 'TWIN@pp.example', 0, 3, 'Second Twin', 'Second', 'Twin', 1.0],
			[7, 'anna', 'anna.pp@pp.example', 0, 1, 'Anna from ProjectPier', 'Anna', 'Pier', -6.0],
			];

		foreach ($people as [$id, $login, $email, $admin, $co, $display, $first, $last, $tz])
			{
			$ins('users', ['id' => $id, 'username' => $login, 'email' => $email, 'token' => sha1('t' . $id), 'salt' => substr(sha1('s' . $id), 0, 13),
				'twister' => '7531902468', 'locale' => 'en_us', 'created_on' => '2009-01-0' . min(9, $id) . ' 08:00:00', 'created_by_id' => 1,
				'last_login' => $id === 4 ? $z : '2012-01-10 12:00:00', 'last_visit' => $z, 'last_activity' => $z, 'is_admin' => $admin]);
			$ins('contacts', ['id' => $id, 'company_id' => $co, 'user_id' => $id, 'email' => $email, 'display_name' => $display, 'first_name' => $first,
				'last_name' => $last, 'timezone' => $tz, 'created_on' => '2009-01-01 08:00:00', 'created_by_id' => 1]);
			}

		// A contact with no login (an address-book entry only).
		$ins('contacts', ['id' => 8, 'company_id' => 2, 'user_id' => 0, 'email' => 'pat@acme.example', 'display_name' => 'Pat Parent', 'first_name' => 'Pat', 'last_name' => 'Parent']);
		$ins('user_im_values', ['user_id' => 1, 'im_type_id' => 1, 'value' => 'danny@jabber.example', 'is_default' => 1]);

		// ------------------------------------------------------ projects
		$ins('projects', ['id' => 1, 'name' => 'Website Redesign', 'parent_id' => 0, 'priority' => 2, 'description' => 'The new site for Acme.',
			'show_description_in_overview' => 1, 'completed_on' => $z, 'created_on' => '2010-01-04 09:00:00', 'created_by_id' => 1, 'updated_on' => '2010-03-01 09:00:00', 'updated_by_id' => 2]);
		$ins('projects', ['id' => 2, 'name' => 'Website Redesign: Phase 2', 'parent_id' => 1, 'priority' => 0, 'description' => '', 'completed_on' => $z,
			'created_on' => '2010-06-01 09:00:00', 'created_by_id' => 2, 'updated_on' => $z]);
		$ins('projects', ['id' => 3, 'name' => 'Old Archive', 'parent_id' => 0, 'priority' => 0, 'description' => 'Finished long ago.',
			'completed_on' => '2009-12-31 17:00:00', 'completed_by_id' => 1, 'created_on' => '2009-03-01 09:00:00', 'created_by_id' => 1, 'updated_on' => $z]);
		$ins('projects', ['id' => 4, 'name' => 'Quick Lists', 'parent_id' => 0, 'priority' => 1, 'description' => null, 'completed_on' => $z,
			'created_on' => '2011-05-05 09:00:00', 'created_by_id' => 2, 'updated_on' => $z]);

		foreach ([[1, 1], [1, 2], [3, 1]] as [$p, $c])
			{
			$ins('project_companies', ['project_id' => $p, 'company_id' => $c]);
			}

		// project => [user => permission ids]
		$members = [
			1 => [1 => [1, 2, 3, 4, 5, 8, 9, 11, 19], 2 => [3, 4, 5, 14, 15, 16], 3 => [2, 14, 15, 16], 7 => [14, 15, 16, 20]],
			2 => [1 => [3, 4, 5, 9], 2 => [3, 4, 5]],
			3 => [1 => [9], 4 => [], 5 => [1, 16], 6 => [14], 99 => [14]],
			4 => [1 => [5], 2 => [5, 15]],
			77 => [2 => [14]],
			];

		foreach ($members as $p => $users)
			{
			foreach ($users as $u => $perms)
				{
				$ins('project_users', ['project_id' => $p, 'user_id' => $u, 'note' => '', 'role_id' => 0, 'created_on' => '2010-01-05 09:00:00', 'created_by_id' => 1]);

				foreach ($perms as $perm)
					{
					$ins('project_user_permissions', ['user_id' => $u, 'project_id' => $p, 'permission_id' => $perm]);
					}
				}
			}

		// ---------------------------------------------------- milestones
		$ins('project_milestones', ['id' => 1, 'project_id' => 1, 'name' => 'Launch', 'description' => 'The new site goes live.', 'due_date' => '2010-05-01 00:00:00',
			'goal' => 80, 'assigned_to_company_id' => 1, 'assigned_to_user_id' => 2, 'is_private' => 0, 'completed_on' => '2010-05-02 15:00:00', 'completed_by_id' => 2,
			'created_on' => '2010-01-05 09:00:00', 'created_by_id' => 1, 'updated_on' => $z]);
		$ins('project_milestones', ['id' => 2, 'project_id' => 1, 'name' => 'Content freeze', 'description' => '', 'due_date' => $z, 'goal' => 0,
			'assigned_to_user_id' => 0, 'is_private' => 0, 'completed_on' => $z, 'created_on' => '2010-01-06 09:00:00', 'created_by_id' => 2, 'updated_on' => $z]);
		$ins('project_milestones', ['id' => 3, 'project_id' => 1, 'name' => 'Budget review', 'description' => 'Owner company only.', 'due_date' => '2010-04-01 00:00:00',
			'is_private' => 1, 'completed_on' => $z, 'created_on' => '2010-01-07 09:00:00', 'created_by_id' => 1, 'updated_on' => $z]);
		$ins('project_milestones', ['id' => 4, 'project_id' => 2, 'name' => 'Phase 2 start', 'description' => str_repeat('Phase two notes. ', 1300),
			'due_date' => '2010-07-01 00:00:00', 'completed_on' => $z,
			'created_on' => '2010-06-01 10:00:00', 'created_by_id' => 2, 'updated_on' => $z]);

		// ---------------------------------------------------- task lists
		$lists = [
			// id, project, milestone, name, private, priority, score, order, completed
			[1, 1, 1, 'Design', 0, 2, 5, 1, '2010-04-20 10:00:00'],
			[2, 1, 2, 'Build', 0, 1, 0, 2, null],
			[3, 1, 0, 'Loose ends', 0, 0, 0, 3, null],
			[4, 1, 3, 'Salaries', 0, 0, 0, 4, null],
			[5, 1, 0, 'Private list', 1, 0, 0, 5, null],
			[6, 4, 0, 'Groceries', 0, 0, 0, 1, null],
			[7, 4, 0, 'Chores', 0, 0, 0, 2, null],
			[8, 2, 4, 'Phase 2 tasks', 0, 0, 0, 1, null],
			[9, 3, 0, 'Archive list', 0, 0, 0, 1, '2009-12-30 10:00:00'],
			];

		foreach ($lists as [$id, $p, $m, $name, $priv, $prio, $score, $order, $done])
			{
			$ins('project_task_lists', ['id' => $id, 'milestone_id' => $m, 'project_id' => $p, 'name' => $name, 'priority' => $prio, 'description' => $id === 1 ? "Look and feel.\r\nColours too." : '',
				'start_date' => $id === 1 ? '2010-01-10 00:00:00' : $z, 'due_date' => $id === 1 ? '2010-04-15 00:00:00' : $z, 'score' => $score, 'is_private' => $priv,
				'completed_on' => $done ?? $z, 'completed_by_id' => $done !== null ? 2 : null, 'created_on' => '2010-01-08 09:00:00', 'created_by_id' => 2,
				'updated_on' => null, 'updated_by_id' => 0, 'order' => $order]);
			}

		// --------------------------------------------------------- tasks
		$tasks = [
			// id, list, text, assigned user, completed on, completed by, order, due
			[1, 1, 'Wireframes', 2, '2010-02-01 16:00:00', 2, 1, '2010-01-31 00:00:00'],
			[2, 1, 'Pick colours', 3, null, null, 2, '2010-02-15 00:00:00'],
			[3, 2, 'Build the templates', 2, null, null, 1, '2010-02-01 00:00:00'],
			[4, 3, 'Fix the favicon', null, null, null, 1, $z],
			[5, 4, 'Agree the rates', 1, null, null, 1, $z],
			[6, 5, 'Private task', 1, null, null, 1, $z],
			[7, 6, 'Milk', null, null, null, 1, $z],
			[8, 6, 'Bread', null, '2011-05-06 08:00:00', 2, 2, $z],
			[9, 7, 'Sweep', 3, null, null, 1, $z],
			[10, 8, 'Plan phase 2', 2, null, null, 1, $z],
			[11, 9, 'Box the papers', 5, '2009-12-29 10:00:00', 5, 1, $z],
			[30, 2, str_repeat('Long task text that goes on. ', 10) . 'End.', null, null, null, 2, $z],
			[90, 999, 'Orphan task', null, null, null, 1, $z],
			];

		foreach ($tasks as [$id, $list, $text, $who, $done, $doneBy, $order, $due])
			{
			$ins('project_tasks', ['id' => $id, 'task_list_id' => $list, 'text' => $text, 'start_date' => $id === 3 ? '2010-03-01 00:00:00' : $z, 'due_date' => $due,
				'assigned_to_company_id' => $who !== null ? 1 : null, 'assigned_to_user_id' => $who, 'completed_on' => $done ?? $z, 'completed_by_id' => $doneBy,
				'created_on' => $id === 4 ? $z : '2010-01-09 09:00:00', 'created_by_id' => 2, 'updated_on' => $z, 'order' => $order]);
			}

		// ------------------------------------------------------ messages
		$ins('project_messages', ['id' => 1, 'milestone_id' => 1, 'project_id' => 1, 'title' => 'Kickoff', 'text' => "Welcome to the project.\n\nFirst meeting Monday.",
			'additional_text' => 'Agenda: scope, budget, dates.', 'is_important' => 1, 'is_private' => 0, 'comments_enabled' => 1, 'anonymous_comments_enabled' => 1,
			'created_on' => '2010-01-05 10:00:00', 'created_by_id' => 1, 'updated_on' => $z]);
		$ins('project_messages', ['id' => 2, 'milestone_id' => 0, 'project_id' => 1, 'title' => 'Closed thread', 'text' => 'No more comments here.',
			'additional_text' => '', 'is_important' => 0, 'is_private' => 0, 'comments_enabled' => 0, 'created_on' => '2010-01-06 10:00:00', 'created_by_id' => 2, 'updated_on' => $z]);
		$ins('project_messages', ['id' => 3, 'milestone_id' => 0, 'project_id' => 1, 'title' => 'Salary talk', 'text' => 'Owner company only.',
			'additional_text' => null, 'is_important' => 0, 'is_private' => 1, 'comments_enabled' => 1, 'created_on' => '2010-01-07 10:00:00', 'created_by_id' => 1, 'updated_on' => $z]);
		$ins('project_messages', ['id' => 4, 'milestone_id' => 0, 'project_id' => 3, 'title' => "Archiv f\u{00FC}r J\u{00FC}rgen", 'text' => "Gr\u{00FC}\u{00DF}e aus dem Archiv.",
			'is_important' => 0, 'is_private' => 0, 'comments_enabled' => 1, 'created_on' => '2009-04-01 10:00:00', 'created_by_id' => 5, 'updated_on' => $z]);
		$ins('project_messages', ['id' => 5, 'milestone_id' => 0, 'project_id' => 4, 'title' => '  ', 'text' => '', 'additional_text' => '',
			'is_important' => 0, 'is_private' => 0, 'comments_enabled' => 0, 'created_on' => '2011-05-10 10:00:00', 'created_by_id' => 99, 'updated_on' => $z]);

		foreach ([[1, 2], [1, 3], [3, 1]] as [$m, $u])
			{
			$ins('message_subscriptions', ['message_id' => $m, 'user_id' => $u]);
			}

		// ------------------------------------------------------ comments
		$comments = [
			// id, manager, object, text, private, anonymous, author name, email, homepage, made on, by
			[1, 'ProjectMessages', 1, 'Monday works for me.', 0, 0, null, null, '', '2010-01-05 11:00:00', 2],
			[2, 'ProjectMessages', 1, 'Can we start at ten?', 0, 0, null, null, '', '2010-01-05 12:00:00', 3],
			[3, 'ProjectTasks', 1, 'First pass attached.', 0, 0, null, null, '', '2010-01-20 12:00:00', 2],
			[4, 'ProjectMessages', 1, 'Lovely project!', 0, 1, 'Visitor Vera', 'vera@visitor.example', 'http://vera.example', '2010-01-06 12:00:00', null],
			[5, 'ProjectMessages', 1, 'Between us: the budget is tight.', 1, 0, null, null, '', '2010-01-06 13:00:00', 1],
			[6, 'ProjectMilestones', 1, "Launch went well.\r\nThanks, all.", 0, 0, null, null, '', '2010-05-02 16:00:00', 2],
			[7, 'ProjectTaskLists', 1, 'Design list done.', 0, 0, null, null, '', $z, 2],
			[8, 'ProjectMessages', 4, "Bad bytes: \xC3( end.", 0, 0, null, null, '', '2009-04-02 10:00:00', 5],
			[9, 'ProjectMessages', 3, 'Agreed.', 0, 0, null, null, '', '2010-01-07 11:00:00', 2],
			[10, 'ProjectTickets', 1, 'Fixed in the new build.', 0, 0, null, null, '', '2010-03-02 10:00:00', 2],
			[11, 'ProjectFiles', 1, 'Second draft is better.', 0, 0, null, null, '', '2010-02-09 10:00:00', 3],
			[90, 'ProjectMessages', 404, 'On a message that is gone.', 0, 0, null, null, '', '2010-01-10 10:00:00', 2],
			[91, 'ProjectPolls', 5, 'On a poll from a plugin no longer here.', 0, 0, null, null, '', '2010-01-11 10:00:00', 2],
			];

		foreach ($comments as [$id, $man, $obj, $text, $priv, $anon, $an, $ae, $ah, $on, $by])
			{
			if ($id === 8 && $prefix !== 'old_')
				{
				$text = 'Bad bytes only in the old variant.';
				}

			$ins('comments', ['id' => $id, 'rel_object_id' => $obj, 'rel_object_manager' => $man, 'text' => $text, 'is_private' => $priv, 'is_anonymous' => $anon,
				'author_name' => $an, 'author_email' => $ae, 'author_homepage' => $ah, 'created_on' => $on, 'created_by_id' => $by,
				'updated_on' => $z]);
			}

		// --------------------------------------------------------- files
		$ins('project_folders', ['id' => 1, 'project_id' => 1, 'name' => 'Docs', 'parent_id' => 0]);
		$parent = 0;

		for ($d = 1; $d <= 17; $d++)
			{
			$ins('project_folders', ['id' => 1 + $d, 'project_id' => 1, 'name' => 'Level ' . $d, 'parent_id' => $parent]);
			$parent = 1 + $d;
			}

		$ins('project_folders', ['id' => 30, 'project_id' => 3, 'name' => 'Archive', 'parent_id' => 0]);
		$ins('project_folders', ['id' => 31, 'project_id' => 1, 'name' => 'DOCS', 'parent_id' => 0]);
		$ins('project_folders', ['id' => 32, 'project_id' => 3, 'name' => 'wiki', 'parent_id' => 0]);

		$fileRows = [
			// id, project, folder, name, private, important, comments on
			[1, 1, 1, 'spec.txt', 0, 1, 1],
			[2, 1, 0, 'logo.png', 0, 0, 1],
			[3, 1, 18, 'deep.txt', 0, 0, 0],
			[4, 1, 1, 'salaries.csv', 1, 0, 0],
			[5, 1, 1, 'norev.txt', 0, 0, 0],
			[6, 1, 1, 'missing.txt', 0, 0, 0],
			[7, 1, 1, 'script.php', 0, 0, 0],
			[8, 3, 30, 'Home.txt', 0, 0, 0],
			[9, 1, 1, 'Spec.txt', 0, 0, 0],
			];

		foreach ($fileRows as [$id, $p, $folder, $name, $priv, $imp, $com])
			{
			$ins('project_files', ['id' => $id, 'project_id' => $p, 'folder_id' => $folder, 'filename' => $name, 'description' => $id === 1 ? 'The site spec.' : '',
				'is_private' => $priv, 'is_important' => $imp, 'is_visible' => 1, 'expiration_time' => $z, 'comments_enabled' => $com,
				'created_on' => '2010-02-01 09:00:00', 'created_by_id' => 2, 'updated_on' => $z]);
			}

		foreach (self::revisions() as $r)
			{
			$ins('project_file_revisions', ['id' => $r['id'], 'file_id' => $r['file_id'], 'file_type_id' => str_ends_with($r['filename'], '.png') ? 2 : 1,
				'repository_id' => $r['repository_id'], 'filename' => $r['filename'], 'revision_number' => $r['n'], 'comment' => $r['n'] === 2 ? 'Second draft' : '',
				'type_string' => $r['type'], 'filesize' => $r['bytes'] === null ? 1234 : strlen($r['bytes']), 'created_on' => $r['on'], 'created_by_id' => $r['by'],
				'updated_on' => $z]);
			$files[] = $r['repository_id'];
			}

		$ins('attached_files', ['rel_object_manager' => 'ProjectMessages', 'rel_object_id' => 1, 'file_id' => 1, 'created_on' => '2010-02-01 09:00:00', 'created_by_id' => 2]);
		$ins('attached_files', ['rel_object_manager' => 'ProjectTasks', 'rel_object_id' => 1, 'file_id' => 2, 'created_on' => '2010-02-02 09:00:00', 'created_by_id' => 3]);
		$ins('attached_files', ['rel_object_manager' => 'Widgets', 'rel_object_id' => 1, 'file_id' => 1, 'created_on' => '2010-02-03 09:00:00', 'created_by_id' => 2]);

		// ---------------------------------------------------------- tags
		foreach ([[1, 1, 'urgent', 1, 'ProjectMessages', 0], [2, 1, 'design', 1, 'ProjectTasks', 0], [3, 1, 'docs', 1, 'ProjectFiles', 0],
			[4, 1, 'Design', 2, 'ProjectTasks', 0], [5, 1, 'money', 3, 'ProjectMilestones', 1], [6, 1, 'ghost', 555, 'ProjectTasks', 0]] as [$id, $p, $tag, $obj, $man, $priv])
			{
			$ins('tags', ['id' => $id, 'project_id' => $p, 'tag' => $tag, 'rel_object_id' => $obj, 'rel_object_manager' => $man,
				'created_on' => '2010-02-10 09:00:00', 'created_by_id' => 2, 'is_private' => $priv]);
			}

		$ins('tags', ['id' => 7, 'project_id' => 1, 'tag' => 'IMPORTANT', 'rel_object_id' => 1, 'rel_object_manager' => 'ProjectMessages',
			'created_on' => '2010-02-10 10:00:00', 'created_by_id' => 3, 'is_private' => 0]);
		$ins('tags', ['id' => 30, 'project_id' => 1, 'tag' => 'login', 'rel_object_id' => 1, 'rel_object_manager' => 'ProjectTickets',
			'created_on' => '2010-03-01 10:00:00', 'created_by_id' => 2, 'is_private' => 0]);

		for ($n = 1; $n <= 22; $n++)
			{
			$ins('tags', ['id' => 7 + $n, 'project_id' => 1, 'tag' => sprintf('label %02d', $n), 'rel_object_id' => 2, 'rel_object_manager' => 'ProjectMessages',
				'created_on' => sprintf('2010-02-11 09:%02d:00', $n), 'created_by_id' => 3, 'is_private' => 0]);
			}

		// ------------------------------------------------------- tickets
		$ins('project_categories', ['id' => 1, 'project_id' => 1, 'name' => 'Bugs', 'description' => 'Things that are broken']);
		$tickets = [
			// id, summary, type, priority, state, private, closed on, assigned
			[1, 'Login broken', 'defect', 'critical', 'fixed', 0, '2010-03-02 10:00:00', 2],
			[2, 'Add a search box', 'feature request', 'minor', 'opened', 0, null, null],
			[3, 'Owner-only ticket', 'enhancement', 'trivial', 'confirmed', 1, null, 1],
			[4, 'Shelf is loose', 'defect', 'minor', 'opened', 0, null, null],
			];

		foreach ($tickets as [$id, $sum, $type, $prio, $state, $priv, $closed, $who])
			{
			// Ticket 4 is in project 4 (no milestones) and names milestone 77, which is not there.
			$ins('project_tickets', ['id' => $id, 'project_id' => $id === 4 ? 4 : 1, 'milestone_id' => [1 => 1, 4 => 77][$id] ?? 0, 'category_id' => $id === 1 ? 1 : null,
				'assigned_to_company_id' => $who !== null ? 1 : null, 'assigned_to_user_id' => $who, 'summary' => $sum, 'type' => $type,
				'description' => 'Ticket ' . $id . ' details.', 'priority' => $prio, 'state' => $state, 'is_private' => $priv, 'due_date' => $z,
				'closed_on' => $closed ?? $z, 'closed_by_id' => $closed !== null ? 2 : null, 'created_on' => $id === 4 ? '2011-05-06 09:00:00' : '2010-03-01 09:00:00',
				'created_by_id' => $id === 4 ? 2 : 3,
				'updated_on' => $z, 'updated' => $closed !== null ? 'closed' : null]);
			}

		$ins('project_ticket_changes', ['id' => 1, 'ticket_id' => 1, 'type' => 'priority', 'from_data' => 'major', 'to_data' => 'critical', 'created_on' => '2010-03-01 12:00:00', 'created_by_id' => 2]);
		$ins('project_ticket_changes', ['id' => 2, 'ticket_id' => 1, 'type' => 'status', 'from_data' => 'opened', 'to_data' => 'fixed', 'created_on' => '2010-03-02 10:00:00', 'created_by_id' => 2]);
		$ins('project_ticket_changes', ['id' => 3, 'ticket_id' => 99, 'type' => 'status', 'from_data' => 'opened', 'to_data' => 'closed', 'created_on' => '2010-03-03 10:00:00', 'created_by_id' => 2]);
		$ins('project_ticket_subscriptions', ['ticket_id' => 1, 'user_id' => 3]);

		// ---------------------------------------------------------- wiki
		$wiki = self::wikiContents();
		$ins('wiki_pages', ['id' => 1, 'parent_id' => 0, 'revision' => 2, 'project_id' => 1, 'project_index' => 1, 'publish' => 1, 'locked' => 0, 'locked_on' => $z]);
		$ins('wiki_pages', ['id' => 2, 'parent_id' => 1, 'revision' => 1, 'project_id' => 1, 'publish' => 1, 'locked' => 0, 'locked_on' => $z]);
		$ins('wiki_revisions', ['id' => 1, 'project_id' => 1, 'page_id' => 1, 'revision' => 1, 'name' => 'Home', 'content' => $wiki[1], 'created_on' => '2010-02-11 09:00:00', 'created_by_id' => 2, 'log_message' => 'First']);
		$ins('wiki_revisions', ['id' => 2, 'project_id' => 1, 'page_id' => 1, 'revision' => 2, 'name' => 'Home', 'content' => $wiki[2], 'created_on' => '2010-02-12 09:00:00', 'created_by_id' => 1, 'log_message' => 'Link added']);
		$ins('wiki_revisions', ['id' => 3, 'project_id' => 1, 'page_id' => 2, 'revision' => 1, 'name' => 'How we work', 'content' => $wiki[3], 'created_on' => '2010-02-12 10:00:00', 'created_by_id' => 2, 'log_message' => null]);
		// Page 3 in project 3, beside its folder "wiki"; page 4 "home" beside "Home"; page 5 empty.
		$ins('wiki_pages', ['id' => 3, 'parent_id' => 0, 'revision' => 1, 'project_id' => 3, 'publish' => 1, 'locked' => 0, 'locked_on' => $z]);
		$ins('wiki_pages', ['id' => 4, 'parent_id' => 0, 'revision' => 1, 'project_id' => 1, 'publish' => 1, 'locked' => 0, 'locked_on' => $z]);
		$ins('wiki_pages', ['id' => 5, 'parent_id' => 0, 'revision' => 1, 'project_id' => 1, 'publish' => 1, 'locked' => 0, 'locked_on' => $z]);
		$ins('wiki_revisions', ['id' => 4, 'project_id' => 3, 'page_id' => 3, 'revision' => 1, 'name' => 'Archive notes', 'content' => $wiki[4], 'created_on' => '2009-05-01 09:00:00', 'created_by_id' => 5, 'log_message' => null]);
		$ins('wiki_revisions', ['id' => 5, 'project_id' => 1, 'page_id' => 4, 'revision' => 1, 'name' => 'home', 'content' => $wiki[5], 'created_on' => '2010-02-13 09:00:00', 'created_by_id' => 3, 'log_message' => null]);
		$ins('wiki_revisions', ['id' => 6, 'project_id' => 1, 'page_id' => 5, 'revision' => 1, 'name' => 'Empty page', 'content' => $wiki[6], 'created_on' => '2010-02-13 10:00:00', 'created_by_id' => 2, 'log_message' => null]);

		// ----------------------------------------------- links, time, other
		$ins('project_links', ['id' => 1, 'project_id' => 1, 'folder_id' => 0, 'title' => 'Staging site', 'url' => 'http://staging.acme.example/', 'description' => 'Where we test.', 'logo_file' => '', 'created_on' => '2010-02-13 09:00:00', 'created_by_id' => 2]);
		$ins('project_links', ['id' => 2, 'project_id' => 1, 'folder_id' => 0, 'title' => 'Style guide', 'url' => 'http://acme.example/style', 'description' => '', 'logo_file' => '', 'created_on' => '2010-02-14 09:00:00', 'created_by_id' => 3]);
		$ins('project_links', ['id' => 3, 'project_id' => 1, 'folder_id' => 0, 'title' => 'Click me', 'url' => 'javascript:alert(1)', 'description' => '', 'logo_file' => '', 'created_on' => '2010-02-15 09:00:00', 'created_by_id' => 2]);
		$ins('project_times', ['id' => 1, 'project_id' => 1, 'task_list_id' => 1, 'task_id' => 1, 'name' => 'Wireframes', 'description' => '', 'done_date' => '2010-02-01 00:00:00', 'hours' => 3.5, 'is_billable' => 1, 'assigned_to_user_id' => 2, 'created_on' => '2010-02-01 17:00:00', 'created_by_id' => 2, 'updated_on' => $z]);
		$ins('project_times', ['id' => 2, 'project_id' => 1, 'task_list_id' => 0, 'task_id' => 0, 'name' => 'Budget meeting', 'description' => '', 'done_date' => '2010-02-02 00:00:00', 'hours' => 1.0, 'is_billable' => 0, 'assigned_to_user_id' => 1, 'is_private' => 1, 'created_on' => '2010-02-02 17:00:00', 'created_by_id' => 1, 'updated_on' => $z]);
		$ins('reminders', ['user_id' => 1, 'reminders_enabled' => 1, 'summarized_by' => 'project', 'days_in_future' => 3, 'include_everyone' => 0, 'reminder_days' => 'Monday,Thursday', 'reports_enabled' => 0, 'report_day' => 'Friday']);
		$ins('project_forms', ['id' => 1, 'project_id' => 1, 'name' => 'Feedback', 'description' => 'Tell us what you think.', 'success_message' => 'Thanks!', 'action' => 'add_comment', 'in_object_id' => 1, 'created_on' => '2010-02-15 09:00:00', 'created_by_id' => 1, 'updated_on' => $z, 'is_visible' => 1, 'is_enabled' => 1]);
		$ins('page_attachments', ['id' => 1, 'rel_object_id' => 1, 'rel_object_manager' => 'ProjectMessages', 'project_id' => 1, 'page_name' => 'overview', 'text' => 'Pinned to the overview.', 'order' => 1, 'created_on' => '2010-02-16 09:00:00', 'created_by_id' => 1, 'updated_on' => $z]);
		$ins('searchable_objects', ['rel_object_manager' => 'ProjectMessages', 'rel_object_id' => 1, 'column_name' => 'title', 'content' => 'Kickoff', 'project_id' => 1, 'is_private' => 0]);

		$log = [
			[1, 1, 1, 'Kickoff', 'ProjectMessages', '2010-01-05 10:00:00', 1, 'add', 0],
			[2, 1, 1, 'Wireframes', 'ProjectTasks', '2010-02-01 16:00:00', 2, 'close', 0],
			[3, 1, 3, 'Salary talk', 'ProjectMessages', '2010-01-07 10:00:00', 1, 'add', 1],
			[4, 3, 1, 'Old Archive', 'Projects', '2009-12-31 17:00:00', 1, 'close', 0],
			[5, 1, 1, 'spec.txt', 'ProjectFiles', $z, 2, 'upload', 0],
			];

		foreach ($log as [$id, $p, $obj, $name, $man, $on, $by, $act, $priv])
			{
			$ins('application_logs', ['id' => $id, 'taken_by_id' => $by, 'project_id' => $p, 'rel_object_id' => $obj, 'object_name' => $name,
				'rel_object_manager' => $man, 'created_on' => $on, 'created_by_id' => $by, 'action' => $act, 'is_private' => $priv, 'is_silent' => 0]);
			}
		}
	}
