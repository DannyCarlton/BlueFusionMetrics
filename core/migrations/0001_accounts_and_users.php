<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * Accounts, users, sessions, login attempts, passkeys.
 *
 * `accounts` is the tenant root. A self-hosted single-user install has exactly
 * one row here; the hosted OpenSchoolhouse deployment has one per family.
 *
 * Edited in place for B1 (2026-09-22, decision G3c A). Allowed only because
 * this migration has never run outside L830. Once any other install exists,
 * changes go in a new migration.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$schema->create('accounts', function (Blueprint $t): void
			{
			$t->isGlobal();               // the tenant root cannot be tenant-scoped
			$t->id();
			$t->string('name', 100);
			$t->string('slug', 100);
			$t->string('timezone', 64, default: 'UTC');   // IANA name, not a float offset
			$t->string('locale', 12, default: 'en_US');
			$t->bool('is_active', true);
			$t->timestamps();
			$t->unique(['slug']);
			});

		$schema->create('users', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();

			// Email-shaped, stored lowercased, need not be a real mailbox (G3a A).
			// Mail goes to contact_email, never here.
			$t->string('login_name', 190);
			$t->string('display_name', 100);
			$t->string('password_hash', 255, nullable: true);  // password_hash(), Argon2id
			$t->string('contact_email', 190, nullable: true);
			$t->datetime('contact_verified_at');               // null = not confirmed (B2 sends the link)
			$t->bool('is_admin', false);                       // "main user" (P-8a A)
			$t->bool('is_active', true);
			$t->string('timezone', 64, nullable: true);        // null = inherit account
			$t->string('locale', 12, nullable: true);
			$t->datetime('last_login_at');
			$t->datetime('password_changed_at');
			$t->timestamps();

			// Unique per account, not globally -- the same person can hold
			// logins on two OpenSchoolhouse tenants with one name.
			$t->unique(['account_id', 'login_name']);
			});

		$schema->create('sessions', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('user_id');
			$t->string('token_hash', 64);      // SHA-256 of the cookie value, never the value
			$t->string('csrf_secret', 64);     // per-session form secret (Q6 A); not a login credential
			$t->enum('length_kind', ['browser', 'fixed', 'idle']);
			$t->enum('login_method', ['password', 'passkey'], default: 'password');
			$t->string('ip_address', 45, nullable: true);
			$t->string('user_agent', 255, nullable: true);
			$t->datetime('last_seen_at', nullable: false);     // drives idle expiry
			$t->datetime('expires_at');                        // hard limit; null for 'browser' and 'idle'
			$t->timestamps();
			$t->unique(['token_hash']);
			$t->index(['account_id', 'user_id']);              // active-logins list
			$t->index(['expires_at']);
			$t->foreign('user_id', 'users');
			});

		// Failed password logins only. Lockout counts per login name (P-8b C);
		// ip_address is kept for the record, not for counting.
		$schema->create('login_attempts', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('login_name', 190);
			$t->string('ip_address', 45, nullable: true);
			$t->datetime('created_at', nullable: false);
			$t->index(['account_id', 'login_name', 'created_at']);
			});

		// B1 Part 2. Created now so the dev database is reset once, not twice.
		$schema->create('passkeys', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('user_id');
			// base64url. WebAuthn allows IDs up to 1023 bytes (1364 chars);
			// registration refuses anything longer than this column. Real
			// authenticators use 16-64 bytes.
			$t->string('credential_id', 255);
			$t->text('public_key', nullable: false, size: 'TEXT');  // PEM, or raw Ed25519 base64url
			$t->int('algorithm', unsigned: false);                  // COSE: -7 ES256, -257 RS256, -8 EdDSA
			$t->int('sign_count');
			$t->string('label', 100);
			$t->datetime('last_used_at');
			$t->timestamps();
			$t->unique(['credential_id']);
			$t->index(['account_id', 'user_id']);
			$t->foreign('user_id', 'users');
			});

		// A table, not the session: a passkey login starts before any session
		// exists. One use each; deleted when used or expired.
		$schema->create('passkey_challenges', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('challenge_hash', 64);
			$t->enum('purpose', ['register', 'login']);
			$t->bigint('user_id', nullable: true);             // null for a login challenge
			$t->datetime('expires_at', nullable: false);
			$t->datetime('created_at', nullable: false);
			$t->unique(['challenge_hash']);
			$t->index(['expires_at']);
			$t->foreign('user_id', 'users');
			});
		}

	public function down(Schema $schema): void
		{
		$schema->drop('passkey_challenges');
		$schema->drop('passkeys');
		$schema->drop('login_attempts');
		$schema->drop('sessions');
		$schema->drop('users');
		$schema->drop('accounts');
		}
	};
