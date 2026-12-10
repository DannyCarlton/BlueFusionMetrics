<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * B2: mail, password reset, contact-address change, BFM Cron.
 *
 * A new migration rather than an edit to 0001 (B2 H11 B): L830's logins and
 * passkeys stay as they are. Design in B2-BUILDPLAN.md section 2.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		// A requested new contact address, waiting for its confirmation link
		// (B2 I4 step 2). The confirmed address stays in use until then.
		//
		// Raw SQL through the escape hatch: Blueprint builds CREATE TABLE only.
		// This adds one nullable column, the same type as contact_email; no
		// convention (engine, charset, tenant column) is involved.
		$schema->statement(
			'ALTER TABLE `users` ADD COLUMN `pending_contact_email` VARCHAR(190) NULL AFTER `contact_email`'
		);

		// The secret in every emailed link. Only the SHA-256 of the secret is
		// stored; the secret itself exists only in the mail.
		$schema->create('email_tokens', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('user_id');
			$t->enum('purpose', ['reset', 'contact_confirm', 'contact_undo']);
			$t->string('token_hash', 64);
			// confirm: the address being confirmed. undo: the old address to restore.
			$t->string('address', 190, nullable: true);
			$t->datetime('expires_at', nullable: false);
			$t->datetime('created_at', nullable: false);
			$t->unique(['token_hash']);
			$t->index(['account_id', 'user_id', 'purpose']);
			$t->index(['expires_at']);
			$t->foreign('user_id', 'users');
			});

		// Reset requests, for the per-name daily limit (H5a, J4). Separate from
		// login_attempts, whose rows mean "failed password" and drive the lockout.
		$schema->create('reset_requests', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('login_name', 190);
			$t->string('ip_address', 45, nullable: true);   // for the record, not counted
			$t->datetime('created_at', nullable: false);
			$t->index(['account_id', 'login_name', 'created_at']);
			});

		// Every outgoing message. Rendered when queued; kept 7 days (P-3).
		// 'state', not 'status': status is on Blueprint's reserved-word list.
		$schema->create('mail_queue', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('kind', 50);
			$t->string('to_address', 190);
			$t->string('subject', 255);
			$t->text('body_html');
			$t->text('body_text');
			$t->enum('state', ['waiting', 'sending', 'sent', 'failed'], default: 'waiting');
			$t->int('attempts');                                   // 3 at most (H3b)
			$t->datetime('next_attempt_at', nullable: false);
			$t->string('last_error', 255, nullable: true);         // safe text only
			$t->string('transport', 10, nullable: true);           // smtp, mail, file
			$t->datetime('created_at', nullable: false);
			$t->datetime('sent_at');
			// The runner's query spans accounts (P-4), so it needs its own index.
			$t->index(['state', 'next_attempt_at']);
			$t->index(['created_at']);                             // 7-day cleanup
			});

		// BFM Cron's memory: one row per job, one set per install (global).
		$schema->create('cron_jobs', function (Blueprint $t): void
			{
			$t->isGlobal();
			$t->string('name', 50);
			$t->datetime('last_started_at');
			$t->datetime('last_finished_at');
			$t->string('last_result', 255, nullable: true);
			$t->primary(['name']);
			});
		}

	public function down(Schema $schema): void
		{
		$schema->drop('cron_jobs');
		$schema->drop('mail_queue');
		$schema->drop('reset_requests');
		$schema->drop('email_tokens');
		$schema->statement('ALTER TABLE `users` DROP COLUMN `pending_contact_email`');
		}
	};
