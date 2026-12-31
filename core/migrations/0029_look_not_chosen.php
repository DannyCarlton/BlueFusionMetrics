<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * LOOK Part 6b (LOOK-Q22 A, Danny 2026-12-31): a theme may start dark for
 * anyone who has not chosen Light or dark, so "has not chosen" and "chose
 * Same as my device" must be told apart. Until now both were NULL.
 *
 *   users.look  ENUM('light','dark','device') NULL
 *                  'device'  chose Same as my device
 *                  NULL      has not chosen: the pages start as the theme does
 *                            (theme.json's "starts"), which is the device's
 *                            own setting for every theme but Blue Fusion
 *
 * Everyone who has NULL now counts as not having chosen: nothing says which
 * of them chose it. On every theme there was until now their pages look as
 * they did.
 *
 * Re-run after a failure (DDL cannot be rolled back): stating the column again
 * changes nothing.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$schema->statement("ALTER TABLE `users` MODIFY COLUMN `look` ENUM('light','dark','device') NULL DEFAULT NULL");
		}

	public function down(Schema $schema): void
		{
		$schema->statement("UPDATE `users` SET `look` = NULL WHERE `look` = 'device'");
		$schema->statement("ALTER TABLE `users` MODIFY COLUMN `look` ENUM('light','dark') NULL DEFAULT NULL");
		}
	};
