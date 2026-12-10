<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * C4 step 10: no-login links are rate limited "the same as login
 * attempts" (C4-BUILDPLAN.md section 7). A login attempt has a login name
 * to count against; a link code has none, so the count is per network
 * address, and needs a table of its own:
 *
 *   file_link_attempts   one row per code tried that matched no link at
 *                        all. An expired or withdrawn link's code is not
 *                        a guess and is not counted. Rows older than a
 *                        day are removed as new ones are written.
 *
 * Separate from login_attempts, whose rows mean "failed password" and
 * appear on the admin's "Locked-out users" page by login name.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$schema->create('file_link_attempts', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			// '' when the address could not be read (never seen on a web
			// request; the command line has none).
			$t->string('ip_address', 45);
			$t->datetime('created_at', nullable: false);
			$t->index(['account_id', 'ip_address', 'created_at'], 'idx_file_link_attempts_ip');
			$t->index(['account_id', 'created_at'], 'idx_file_link_attempts_age');
			});
		}

	public function down(Schema $schema): void
		{
		$schema->drop('file_link_attempts');
		}
	};
