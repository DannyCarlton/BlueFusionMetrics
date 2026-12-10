<?php
declare(strict_types=1);

/**
 * C5 self-test, sections DB, SD, SV, SM, SC, SP: tags against the real
 * database (C5-BUILDPLAN.md sections 2-5; build steps 1-4), in a throwaway
 * account removed at the end, with a storage folder of its own. Included
 * by bin/c5-selftest.php, which supplies $check(name, ok, detail),
 * $throws(fn, class) and $basePath.
 *
 * Every person is a fresh container from core/services.php, bound to the
 * account and to a login of theirs, so the wiring under test is the one
 * the site uses.
 *
 *   DB migration 0011: tables, keys, the binary name key, the log's new
 *      column and indexes, log.view given to the starting Admin
 *   SD what the database itself refuses: a tag from another project, a
 *      thing changing project with links on it; what deleting takes
 *   SV the service: who sees and who manages (Q3 A); names, case, colors,
 *      the 200 and 20 limits; putting on and taking off, one log entry per
 *      thing, "Pat, for Ben"; rename, recolor, delete with counts; an
 *      archived project; the bin hides and keeps; discussions and files
 *   SM moves (Q6 B): kept by name, made, dropped (no Manage tags there; the
 *      200 limit), the review's names and fingerprint, an item with what
 *      is beneath it and its files, a discussion and its comments' files,
 *      a free-standing file, a folder
 *   SC Copy project: the list, item and file tags, the copy's log entry
 *   SP removing for good: an item, a project
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Items\ItemRefused;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Tags\TagRefused;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Tags\TagStore;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$boot = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($boot);
	$pdo = $boot->get(\PDO::class);

	$base      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c5-tags-' . bin2hex(random_bytes(6));
	$storeRoot = $base . DIRECTORY_SEPARATOR . 'files';
	mkdir($storeRoot, 0770, true);

	$rmTree = static function (string $dir) use (&$rmTree): void
		{
		if (is_file($dir) || is_link($dir))
			{
			@unlink($dir);
			return;
			}

		if (!is_dir($dir))
			{
			return;
			}

		foreach (scandir($dir) ?: [] as $f)
			{
			if ($f !== '.' && $f !== '..')
				{
				$rmTree($dir . DIRECTORY_SEPARATOR . $f);
				}
			}

		@rmdir($dir);
		};

	/** The message $fn throws with (of $class), or '' when it does not. */
	$thrown = static function (callable $fn, string $class = \Throwable::class): string
		{
		try
			{
			$fn();
			}
		catch (\Throwable $e)
			{
			return $e instanceof $class ? ($e->getMessage() !== '' ? $e->getMessage() : get_class($e)) : '';
			}

		return '';
		};

	/** True when $fn throws a PDOException naming $needle. */
	$refusedBy = static function (callable $fn, string $needle): bool
		{
		try
			{
			$fn();
			}
		catch (\PDOException $e)
			{
			return str_contains($e->getMessage(), $needle);
			}

		return false;
		};

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$accountId = null;

	try
		{
		// ===================================================================
		// DB  Migration 0011
		// ===================================================================
		$hasTable = static fn (string $t): bool => (int) $one(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t', ['t' => $t]) === 1;
		$hasKey = static fn (string $t, string $k): bool => (int) $one(
			'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :k', ['t' => $t, 'k' => $k]) > 0;
		$keyCols = static fn (string $t, string $k): string => (string) $one(
			'SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :k',
			['t' => $t, 'k' => $k]);

		foreach (['tags', 'item_tags', 'discussion_tags', 'file_tags'] as $t)
			{
			$check("DB table {$t} exists", $hasTable($t));
			}

		foreach (['items', 'discussions', 'files'] as $t)
			{
			$check("DB {$t} has UNIQUE (id, project_id)", $keyCols($t, "uq_{$t}_id_project") === 'id,project_id');
			}

		$check('DB tags: one name per list', $keyCols('tags', 'uq_tags_name') === 'account_id,project_id,name_key');
		$check('DB name_key compares byte for byte', (string) $one(
			"SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tags' AND COLUMN_NAME = 'name_key'") === 'utf8mb4_bin');
		$check('DB item_tags primary key', $keyCols('item_tags', 'PRIMARY') === 'item_id,tag_id');
		$check('DB link index for a tag\'s things', $keyCols('file_tags', 'idx_file_tags_tag') === 'account_id,tag_id,file_id');

		$fkRules = static fn (string $t): array => $q(
			'SELECT CONSTRAINT_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :t',
			['t' => $t])->fetchAll(\PDO::FETCH_UNIQUE);
		$fk = $fkRules('item_tags');
		$check('DB link -> tag: no update, delete cascades', ($fk['fk_item_tags_tag']['DELETE_RULE'] ?? '') === 'CASCADE' && in_array($fk['fk_item_tags_tag']['UPDATE_RULE'] ?? '', ['RESTRICT', 'NO ACTION'], true), json_encode($fk));
		$check('DB link -> thing: no update, delete cascades', ($fk['fk_item_tags_thing']['DELETE_RULE'] ?? '') === 'CASCADE' && in_array($fk['fk_item_tags_thing']['UPDATE_RULE'] ?? '', ['RESTRICT', 'NO ACTION'], true));

		$check('DB activity_log.target_name', (int) $one(
			"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_log' AND COLUMN_NAME = 'target_name'") === 1);
		$check('DB the person index', $keyCols('activity_log', 'idx_activity_log_actor') === 'account_id,actor_user_id,id');
		$check('DB the project index pages by id', $keyCols('activity_log', 'idx_activity_log_project') === 'account_id,project_id,id');
		$check('DB the old project index is gone', !$hasKey('activity_log', 'idx_activity_log_account_id_project_id_created_at'));
		$check('DB the date index stays', $hasKey('activity_log', 'idx_activity_log_account_id_created_at'));

		$missing = (int) $one(
			"SELECT COUNT(*) FROM roles r WHERE r.role_key = 'admin'
			   AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission = 'log.view')");
		$check('DB every starting Admin holds log.view', $missing === 0, "{$missing} without");

		// ===================================================================
		// Setup: an account, people, and a container per person
		// ===================================================================
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c5-tags', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, \Bfm\Core\Auth\AuthConfig::fromConfig([]));

		$cfg = bfm_config();
		$cfg['files'] = ['storage' => $storeRoot, 'clamav' => ''];

		/** A logged-in person's container (acting for $for when given). */
		$as = static function (int $uid, ?int $for = null) use ($basePath, $cfg, $accountId, $sessions): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);

			$new   = $sessions->create($uid, 'browser', 'password', '192.0.2.5', 'c5-selftest');
			[$rec] = $sessions->find($new->token);

			if ($for !== null)
				{
				$sessions->setActingFor($rec->id, $uid, $for);
				}

			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};

		$tags = static fn (Container $c): TagService => $c->get(TagService::class);

		$mkUser = static function (string $login, string $name, array $siteRoles, string $limit, bool $owner = false) use ($pdo, $accountId, $keys): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys[$limit], 'o' => $owner ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			foreach ($siteRoles as $r)
				{
				$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
					->execute(['a' => $accountId, 'u' => $id, 'r' => $keys[$r]]);
				}

			return $id;
			};

		$parent = $mkUser('parent@c5.local', 'Parent', ['admin'], 'full', true);
		$pat    = $mkUser('pat@c5.local', 'Pat', ['admin'], 'full');
		$anna   = $mkUser('anna@c5.local', 'Anna', ['basic'], 'restricted');
		$ben    = $mkUser('ben@c5.local', 'Ben', ['basic'], 'full');
		$mover  = $mkUser('mover@c5.local', 'Mo', ['basic'], 'full');
		$out    = $mkUser('out@c5.local', 'Outsider', ['basic'], 'full');

		$P = $as($parent);
		$course = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']];

		$projects = $P->get(ProjectService::class);
		$science  = $projects->create(['name' => 'Science', 'levels' => $course], null);
		$history  = $projects->create(['name' => 'History', 'levels' => $course], null);
		$art      = $projects->create(['name' => 'Art', 'levels' => $course], null);

		$members = $P->get(MembershipService::class);
		$moverRole = $P->get(RoleService::class)->createRole('project', 'Mover', null, [
			'project.view', 'item.view', 'item.own', 'item.any', 'comment.view', 'comment.own', 'comment.any', 'discussion.start',
			'file.view', 'file.own', 'file.any', 'tag.view',
			]);

		foreach ([$science, $history] as $p)
			{
			$members->add($p, $pat, $keys['lead']);
			$members->add($p, $anna, $keys['contributor']);
			$members->add($p, $ben, $keys['contributor']);
			$members->add($p, $mover, $moverRole);
			}

		$items = $P->get(ItemService::class);
		$unit1 = $items->create($science, null, ['title' => 'Unit 1'])[0];
		$les1  = $items->create($science, $unit1, ['title' => 'Lesson 1'])[0];
		$unit2 = $items->create($science, null, ['title' => 'Unit 2'])[0];
		$hUnit = $items->create($history, null, ['title' => 'Romans'])[0];

		$discussions = $P->get(DiscussionService::class);
		$talk = $discussions->start($science, 'Field trip?', 'Friday works.');

		$P->get(FileStorage::class)->checkPlacement();
		$src = static function (string $name) use ($base): UploadSource
			{
			$p = $base . DIRECTORY_SEPARATOR . 'src-' . bin2hex(random_bytes(5));
			file_put_contents($p, "Some notes\n");

			return UploadSource::local($p, $name);
			};
		$files  = $P->get(FileService::class);
		$sheet  = (int) $files->addToProject($science, null, [$src('Worksheet.txt')])[0]['fileId'];
		$onItem = (int) $files->addToItem($les1, [$src('Lesson notes.txt')])[0]['fileId'];

		$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();
		$since   = static fn (int $after): array => (new ActivityLog($pdo, $tenant, null))->since($after);

		// ===================================================================
		// SD  What the database refuses
		// ===================================================================
		$T = $tags($P);
		$sUrgent = $T->create($science, 'Urgent', 'red');
		$hUrgent = $T->create($history, 'urgent', null);

		$check('SD a tag from another project cannot be attached', $refusedBy(fn () => $q(
			'INSERT INTO item_tags (account_id, tag_id, item_id, project_id, added_by_id, added_at) VALUES (:a, :t, :i, :p, :u, NOW())',
			['a' => $accountId, 't' => $hUrgent, 'i' => $unit2, 'p' => $science, 'u' => $parent]), 'fk_item_tags_tag'));
		$check('SD nor with the thing\'s project given wrongly', $refusedBy(fn () => $q(
			'INSERT INTO item_tags (account_id, tag_id, item_id, project_id, added_by_id, added_at) VALUES (:a, :t, :i, :p, :u, NOW())',
			['a' => $accountId, 't' => $hUrgent, 'i' => $unit2, 'p' => $history, 'u' => $parent]), 'fk_item_tags_thing'));

		$T->set('item', $unit2, [$sUrgent]);
		$check('SD a thing with links cannot change project', $refusedBy(fn () => $q(
			'UPDATE items SET project_id = :p WHERE id = :i', ['p' => $history, 'i' => $unit2]), 'fk_item_tags_thing'));
		$check('SD and still sits where it was', (int) $one('SELECT project_id FROM items WHERE id = :i', ['i' => $unit2]) === $science);

		// ===================================================================
		// SV  The service
		// ===================================================================
		$check('SV the list, by name', array_column($T->list($science), 'name') === ['Urgent']);
		$check('SV a project nobody showed the outsider: not found', $throws(fn () => $tags($as($out))->list($science), NotFound::class));
		$A = $tags($as($anna));
		$check('SV Anna sees the list (Restricted keeps See tags)', array_column($A->list($science), 'name') === ['Urgent']);
		$check('SV Anna may not make tags (Q3 A)', $throws(fn () => $A->create($science, 'Ready', null), Forbidden::class));
		$check('SV nor put them on her items', $throws(fn () => $A->set('item', $unit1, [$sUrgent]), Forbidden::class));
		$check('SV Ben (Contributor, Full) may', $tags($as($ben))->set('item', $unit1, [$sUrgent])['added'] === ['Urgent']);

		$msg = $thrown(fn () => $T->create($science, 'URGENT', null), TagRefused::class);
		$check('SV the same name in another case is refused, naming it', str_contains($msg, '"Urgent"'), $msg);
		$check('SV the same name in another project is fine', $hUrgent > 0);
		$resume  = $T->create($science, 'Resume', null);
		$resume2 = $T->create($science, "R\u{00E9}sum\u{00E9}", 'blue');
		$check('SV Resume and Résumé are two tags', $resume !== $resume2);
		$e = null;
		try
			{
			$T->create($science, str_repeat('x', 41), 'plaid');
			}
		catch (TagRefused $e)
			{
			}
		$check('SV a long name and an unknown color: both fields marked', $e !== null && isset($e->fields['name'], $e->fields['color']));
		$check('SV an empty name is refused', $throws(fn () => $T->create($science, " \u{200B} ", null), TagRefused::class));

		$after = $lastLog();
		$check('SV rename: false when nothing changed', $T->update($resume, 'Resume', null) === false && $lastLog() === $after);
		$check('SV rename onto another tag\'s name refused', $throws(fn () => $T->update($resume, 'urgent', null), TagRefused::class));
		$check('SV recolor', $T->update($resume, 'Resume', 'green') === true);
		$row = $since($after)[0] ?? [];
		$check('SV logged: only what changed', ($row['action'] ?? '') === 'tag.changed' && array_keys($row['details']) === ['color']
			&& $row['details']['color'] === ['from' => null, 'to' => 'green'], json_encode($row));

		// Tagging, and the log.
		$ready = $T->create($science, 'Ready', 'teal');
		$after = $lastLog();
		$res   = $T->set('item', $les1, [$ready, $sUrgent, $ready]);
		$check('SV set: added, by name', $res === ['added' => ['Ready', 'Urgent'], 'removed' => []], json_encode($res));
		$check('SV on(): the tags, by name', array_column($T->on('item', $les1), 'name') === ['Ready', 'Urgent']);
		$rows = $since($after);
		$check('SV one log entry for the thing', count($rows) === 1 && $rows[0]['action'] === 'item.tags_changed'
			&& $rows[0]['targetId'] === $les1 && $rows[0]['details']['added'] === ['Ready', 'Urgent'] && $rows[0]['details']['title'] === 'Lesson 1');
		$res = $T->set('item', $les1, [$ready]);
		$check('SV set: removed', $res === ['added' => [], 'removed' => ['Urgent']]);
		$after = $lastLog();
		$check('SV set: the same set changes nothing', $T->set('item', $les1, [$ready]) === ['added' => [], 'removed' => []] && $lastLog() === $after);
		$check('SV a tag from another project is refused', $throws(fn () => $T->set('item', $les1, [$hUrgent]), TagRefused::class));
		$check('SV an unknown tag is refused', $throws(fn () => $T->set('item', $les1, [999999999]), TagRefused::class));
		$check('SV an unknown kind: not found', $throws(fn () => $T->set('project', $science, [$ready]), NotFound::class));
		$check('SV the outsider cannot see the item: not found', $throws(fn () => $tags($as($out))->on('item', $les1), NotFound::class));
		$check('SV Anna sees the tags on it', array_column($A->on('item', $les1), 'name') === ['Ready']);

		// "Pat, for Ben": Ben's work, written by Pat. Acting for someone
		// needs a "responsible for" link (B3), checked on every request.
		(new \Bfm\Core\Permissions\UserLinkStore($pdo, $tenant))->add($pat, $ben, $parent);
		$after = $lastLog();
		$tags($as($pat, $ben))->set('item', $unit2, [$sUrgent, $ready]);
		$link = $q('SELECT added_by_id, written_by_id FROM item_tags WHERE item_id = :i AND tag_id = :t', ['i' => $unit2, 't' => $ready])->fetch(\PDO::FETCH_ASSOC);
		$check('SV acting for Ben: added by Ben, written by Pat', (int) $link['added_by_id'] === $ben && (int) $link['written_by_id'] === $pat, json_encode($link));
		$row = $since($after)[0] ?? [];
		$check('SV and the log says "Pat, for Ben"', ($row['actor'] ?? 0) === $pat && ($row['for'] ?? 0) === $ben);

		// Discussions and files.
		$check('SV a discussion carries tags', $T->set('discussion', $talk, [$ready])['added'] === ['Ready']);
		$check('SV a free-standing file does', $T->set('file', $sheet, [$sUrgent])['added'] === ['Urgent']);
		$check('SV an attached file does', $T->set('file', $onItem, [$ready])['added'] === ['Ready']);
		$check('SV the file log entry is a file\'s', ($since($lastLog() - 1)[0]['action'] ?? '') === 'file.tags_changed');

		// Limits.
		$twenty = [];

		for ($n = 1; $n <= 21; $n++)
			{
			$twenty[] = $T->create($art, sprintf('Tag %02d', $n), null);
			}

		$artItem = $items->create($art, null, ['title' => 'Mural'])[0];
		$msg     = $thrown(fn () => $T->set('item', $artItem, $twenty), TagRefused::class);
		$check('SV 21 tags on one thing refused', str_contains($msg, 'At most 20 tags on one item'), $msg);
		$check('SV 20 is fine', count($T->set('item', $artItem, array_slice($twenty, 0, 20))['added']) === 20);

		$fill = $pdo->prepare('INSERT INTO tags (account_id, project_id, name, name_key, created_by_id, created_at) VALUES (:a, :p, :n, :k, :u, NOW())');

		for ($n = 22; $n <= 200; $n++)
			{
			$fill->execute(['a' => $accountId, 'p' => $art, 'n' => "Tag {$n}", 'k' => "tag {$n}", 'u' => $parent]);
			}

		$msg = $thrown(fn () => $T->create($art, 'One more', null), TagRefused::class);
		$check('SV the 201st tag is refused', str_contains($msg, 'already has 200 tags'), $msg);

		// Delete with counts.
		$plan = $T->deletePlan($ready);
		$check('SV delete plan counts each kind', $plan['counts'] === ['item' => 2, 'discussion' => 1, 'file' => 1] && $plan['total'] === 4, json_encode($plan));
		$check('SV Anna may not see the delete plan', $throws(fn () => $A->deletePlan($ready), Forbidden::class));

		// The bin: hidden with the thing, back with it.
		$items->delete($les1);
		$check('SV a binned item: its tags answer not found', $throws(fn () => $T->on('item', $les1), NotFound::class));
		$check('SV but the link is kept', (int) $one('SELECT COUNT(*) FROM item_tags WHERE item_id = :i', ['i' => $les1]) === 1);
		$items->restore($les1);
		$check('SV restored: the tags are back', array_column($T->on('item', $les1), 'name') === ['Ready']);

		// Archived.
		$q('UPDATE projects SET archived_at = NOW() WHERE id = :p', ['p' => $history]);
		$PA = $tags($as($parent));
		$msg = $thrown(fn () => $PA->create($history, 'Late', null));
		$check('SV archived: no new tags', str_contains($msg, 'archived'), $msg);
		$msg = $thrown(fn () => $PA->set('item', $hUnit, [$hUrgent]));
		$check('SV archived: no tagging', str_contains($msg, 'archived'), $msg);
		$q('UPDATE projects SET archived_at = NULL WHERE id = :p', ['p' => $history]);

		$after = $lastLog();
		$T->delete($resume2);
		$row = $since($after)[0] ?? [];
		$check('SV delete logged with its counts', ($row['action'] ?? '') === 'tag.deleted' && ($row['details']['counts'] ?? null) === ['item' => 0, 'discussion' => 0, 'file' => 0]);

		// ===================================================================
		// SM  Moves (Q6 B)
		// ===================================================================
		// Unit 1 (Urgent) with Lesson 1 (Ready) beneath, and the file on
		// Lesson 1 (Ready). History has "urgent" already.
		$T->set('item', $unit1, [$sUrgent]);
		$IT  = $as($parent)->get(ItemService::class);
		$rev = $IT->moveReview($unit1, $history, null);
		$check('SM review: Urgent kept (case ignored), Ready made', $rev['tags'] !== null
			&& $rev['tags']['kept'] === ['Urgent'] && $rev['tags']['made'] === ['Ready'] && $rev['tags']['dropped'] === []
			&& $rev['tags']['links'] === 3 && $rev['tags']['hidden'] === false, json_encode($rev['tags']));

		// Something changes between the review and saving.
		$hReady = $T->create($history, 'READY', null);
		$check('SM a review that no longer matches is refused', $throws(fn () => $IT->move($unit1, $history, null, $rev['fingerprint']), ItemRefused::class));
		$T->delete($hReady);

		$after = $lastLog();
		$rev   = $IT->moveReview($unit1, $history, null);
		$IT->move($unit1, $history, null, $rev['fingerprint']);
		$hTags = array_column($T->list($history), 'id', 'name');
		$check('SM moved: History now has Ready', isset($hTags['Ready']) && isset($hTags['urgent']));
		$check('SM Unit 1 carries History\'s "urgent"', array_column($T->on('item', $unit1), 'id') === [$hUrgent]);
		$check('SM Lesson 1 carries History\'s Ready', array_column($T->on('item', $les1), 'id') === [$hTags['Ready']]);
		$check('SM so does the file on it', array_column($T->on('file', $onItem), 'id') === [$hTags['Ready']]);
		$check('SM every link is in the new project', (int) $one(
			'SELECT COUNT(*) FROM item_tags WHERE item_id IN (:a, :b) AND project_id = :p', ['a' => $unit1, 'b' => $les1, 'p' => $history]) === 2);
		// Ben put Urgent on Unit 1 (SV); the Parent's later set changed nothing.
		$check('SM who tagged it is kept', (int) $one('SELECT added_by_id FROM item_tags WHERE item_id = :i', ['i' => $unit1]) === $ben);
		$acts = array_column($since($after), 'action');
		$check('SM logged: the tag made, then the move', $acts === ['tag.created', 'item.moved'], json_encode($acts));
		$moved = $since($after)[1]['details'] ?? [];
		$check('SM the move\'s entry names the tags', ($moved['tags'] ?? null) === ['kept' => ['Urgent'], 'made' => ['Ready'], 'dropped' => []], json_encode($moved));
		$check('SM the made tag\'s entry names the move', (($since($after)[0]['details']['move'] ?? [])['kind'] ?? '') === 'item');

		// Someone who may not make tags in the target: dropped.
		$T->set('item', $unit2, [$sUrgent, $T->create($science, 'Graded', 'purple')]);
		$MO  = $as($mover)->get(ItemService::class);
		$rev = $MO->moveReview($unit2, $history, null);
		$check('SM without Manage tags there: kept and dropped, nothing made', $rev['tags']['kept'] === ['Urgent'] && $rev['tags']['made'] === []
			&& count($rev['tags']['dropped']) === 1 && $rev['tags']['dropped'][0]['name'] === 'Graded'
			&& str_contains($rev['tags']['dropped'][0]['reason'], 'cannot add tags there'), json_encode($rev['tags']));
		$MO->move($unit2, $history, null, $rev['fingerprint']);
		$check('SM moved: only the kept tag is on it', array_column($T->on('item', $unit2), 'name') === ['urgent']);
		$check('SM and History has no Graded', !in_array('Graded', array_column($T->list($history), 'name'), true));

		// The 200 limit in the target.
		$artFull = $items->create($science, null, ['title' => 'Unit 3'])[0];
		$T->set('item', $artFull, [$T->create($science, 'Brand new', null)]);
		$rev = $IT->moveReview($artFull, $art, null);
		$check('SM a full list drops instead of making', $rev['tags']['made'] === [] && str_contains($rev['tags']['dropped'][0]['reason'] ?? '', '200 tags'), json_encode($rev['tags']));

		// A discussion, with a file on its opening post's comment.
		$CS = $as($parent);
		$withFile = $CS->get(FileService::class)->addComment('discussion', $talk, 'See attached.', [$src('Map.txt')]);
		$mapFile  = (int) ($withFile['files'][0] ?? 0);
		$check('SM setup: a file on a comment in the discussion', $mapFile > 0, json_encode($withFile));
		$T->set('file', $mapFile, [$sUrgent]);
		$DS  = $CS->get(DiscussionService::class);
		$rev = $DS->moveReview($talk, $history);
		// History made Ready on the item move, so both are kept now.
		$check('SM discussion review: its tag and its comment file\'s', $rev['tags']['kept'] === ['Ready', 'Urgent'] && $rev['tags']['made'] === [] && $rev['tags']['links'] === 2, json_encode($rev['tags']));
		$DS->move($talk, $history, $rev['fingerprint']);
		$check('SM discussion moved with its tag', array_column($T->on('discussion', $talk), 'name') === ['Ready'] && $T->on('discussion', $talk)[0]['id'] === $hTags['Ready']);
		$check('SM and the file on its comment', array_column($T->on('file', $mapFile), 'id') === [$hUrgent]);

		// A free-standing file, and a folder.
		$FS  = $as($parent)->get(FileService::class);
		$rev = $FS->moveReview('file', $sheet, $history);
		$check('SM file review', $rev['tags']['kept'] === ['Urgent']);
		$FS->moveToProject('file', $sheet, $history, $rev['fingerprint']);
		$check('SM file moved with its tag', array_column($T->on('file', $sheet), 'id') === [$hUrgent]);

		$folder = $FS->makeFolder($science, null, 'Handouts');
		$inner  = $FS->makeFolder($science, $folder, 'Week 1');
		$deep   = (int) $FS->addToProject($science, $inner, [$src('Quiz.txt')])[0]['fileId'];
		$T->set('file', $deep, [$T->create($science, 'Quiz', 'amber')]);
		$rev = $FS->moveReview('folder', $folder, $history);
		$check('SM folder review: the file deep inside', $rev['tags']['made'] === ['Quiz'], json_encode($rev['tags']));
		$FS->moveToProject('folder', $folder, $history, $rev['fingerprint']);
		$check('SM folder moved: its file keeps Quiz, now History\'s', $T->on('file', $deep)[0]['name'] === 'Quiz'
			&& (int) $one('SELECT project_id FROM file_tags WHERE file_id = :f', ['f' => $deep]) === $history);

		// The hidden case: a mover who cannot see the old project's tags.
		$noTagView = $P->get(RoleService::class)->createRole('project', 'Mover without tags', null, [
			'project.view', 'item.view', 'item.own', 'item.any',
			]);
		$members->setRole($science, $mover, $noTagView);
		$hiddenItem = $items->create($science, null, ['title' => 'Unit 4'])[0];
		$T->set('item', $hiddenItem, [$sUrgent]);
		$rev = $as($mover)->get(ItemService::class)->moveReview($hiddenItem, $history, null);
		$check('SM names hidden from someone without See tags', $rev['tags']['hidden'] === true && $rev['tags']['kept'] === [] && $rev['tags']['links'] === 1);

		// ===================================================================
		// SC  Copy project
		// ===================================================================
		$after  = $lastLog();
		$copyId = $as($parent)->get(ProjectService::class)->copy($history, null, [
			'name' => 'History 2027', 'items' => true, 'files' => true, 'members' => false, 'subprojects' => false, 'dates' => 'keep',
			]);
		// A fresh login: an engine reads the project list once per request,
		// and the copy is a project made after $T's was read.
		$T = $tags($as($parent));
		$cList = array_column($T->list($copyId), 'color', 'name');
		$check('SC the list is copied with colors', array_keys($cList) === array_column($T->list($history), 'name') && ($cList['Quiz'] ?? '') === 'amber', json_encode($cList));
		$copiedUnit = (int) $one('SELECT id FROM items WHERE project_id = :p AND title = :t', ['p' => $copyId, 't' => 'Unit 1']);
		$check('SC a copied item keeps its tags, from the copy\'s list', array_column($T->on('item', $copiedUnit), 'name') === ['urgent']
			&& (int) $one('SELECT project_id FROM item_tags WHERE item_id = :i', ['i' => $copiedUnit]) === $copyId);
		$copiedSheet = (int) $one("SELECT id FROM files WHERE project_id = :p AND name = 'Worksheet.txt'", ['p' => $copyId]);
		$check('SC a copied file keeps its tags', $copiedSheet > 0 && array_column($T->on('file', $copiedSheet), 'name') === ['urgent']);
		$copied = array_values(array_filter($since($after), static fn (array $r): bool => $r['action'] === 'project.copied'))[0]['details'] ?? [];
		$check('SC the copy\'s entry counts tags', ($copied['tags'] ?? 0) === count($cList) && ($copied['tag_links'] ?? 0) > 0, json_encode($copied));
		$check('SC the source keeps its own', count($T->list($history)) === count($cList));

		// ===================================================================
		// SP  Removing for good
		// ===================================================================
		$links = (int) $one('SELECT COUNT(*) FROM item_tags WHERE item_id = :i', ['i' => $artItem]);
		$pdo->beginTransaction();
		(new ItemPurger($pdo))->purgeTree($accountId, $artItem);
		$pdo->commit();
		$check('SP an item removed for good takes its links', $links === 20 && (int) $one('SELECT COUNT(*) FROM item_tags WHERE item_id = :i', ['i' => $artItem]) === 0);
		$check('SP its project\'s tags stay', (int) $one('SELECT COUNT(*) FROM tags WHERE project_id = :p', ['p' => $art]) === 200);

		$pdo->beginTransaction();
		(new ProjectPurger($pdo))->purgeTree($accountId, $copyId);
		$pdo->commit();
		$check('SP a project removed for good takes its list', (int) $one('SELECT COUNT(*) FROM tags WHERE project_id = :p', ['p' => $copyId]) === 0
			&& (int) $one('SELECT COUNT(*) FROM projects WHERE id = :p', ['p' => $copyId]) === 0);

		$check('SP every link is in its tag\'s project', (int) $one(
			'SELECT COUNT(*) FROM (SELECT l.project_id lp, t.project_id tp FROM item_tags l JOIN tags t ON t.id = l.tag_id WHERE l.account_id = :a'
			. ' UNION ALL SELECT l.project_id, t.project_id FROM file_tags l JOIN tags t ON t.id = l.tag_id WHERE l.account_id = :b'
			. ' UNION ALL SELECT l.project_id, t.project_id FROM discussion_tags l JOIN tags t ON t.id = l.tag_id WHERE l.account_id = :c) x WHERE lp <> tp',
			['a' => $accountId, 'b' => $accountId, 'c' => $accountId]) === 0);

		// ===================================================================
		// W  Wiring
		// ===================================================================
		$check('W TagService is registered', $P->get(TagService::class) instanceof TagService && $P->get(TagStore::class) instanceof TagStore);
		$check('W pages get it as Deps::tags()', (new \ReflectionMethod(Deps::class, 'tags'))->getReturnType()?->getName() === TagService::class);
		$check('W the store is not on Deps', !method_exists(Deps::class, 'tagStore'));
		}
	catch (\Throwable $e)
		{
		$where = [];

		foreach ($e->getTrace() as $f)
			{
			if (isset($f['file']) && (str_contains($f['file'], 'c5-tags') || str_contains($f['file'], 'Service')))
				{
				$where[] = basename($f['file']) . ':' . $f['line'];
				}
			}

		$check('c5-tags ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()
			. ' via ' . implode(' < ', array_slice($where, 0, 6)));
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		$rmTree($base);
		}
	})();
