<?php
declare(strict_types=1);

/**
 * C8 self-test, Part 3 step 13: a page per person and names that link to it
 * (section 10, Q22 A), in a throwaway account removed at the end. Included
 * by bin/c8-selftest.php, which supplies $check(name, ok, detail), $throws(fn,
 * class) and $basePath.
 *
 *   PE  who may open /people/{id}: someone sharing a project (both members),
 *       a switched-off one shown as such; not someone in another project,
 *       nor one shared only through a project in the bin, nor a person who
 *       does not exist (all 404, the same answer); users.manage anyone,
 *       with a link to their People page; acting for someone, that
 *       person's projects; what the page shows (the shared projects, no
 *       login name or address)
 *   NL  name links: Markdown makes a mention a link only for an address of
 *       the right shape; CommentService links a mention the reader may
 *       open, under the site's folder, and leaves the others as they were;
 *       a feed line's person links to their page (and FeedService::
 *       linkActor leaves a line alone when there is no page to link)
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\BasePath;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\FeedService;
use Bfm\Core\People\PersonPages;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Text\Markdown;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/people.php';

(static function () use ($check, $throws, $basePath): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo    = $boot->get(\PDO::class);
	$appUrl = (string) ($cfg['app']['url'] ?? '');
	$base   = BasePath::fromAppUrl($appUrl);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
	$ins = static function (string $sql, array $p) use ($q, $pdo): int
		{
		$q($sql, $p);
		return (int) $pdo->lastInsertId();
		};

	$accountId = null;

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => 'The C8 School P', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$mkUser = static function (string $login, string $name, ?int $siteRole, bool $active = true) use ($pdo, $accountId, $keys, $q): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, 0, :act, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Owner-pass-c8-77'), 'lim' => $keys['full'], 'act' => $active ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			if ($siteRole !== null)
				{
				$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())', ['a' => $accountId, 'u' => $id, 'r' => $siteRole]);
				}

			return $id;
			};

		$admin = $mkUser('admin@c8p.local', 'Adam Admin', $keys['admin']);
		$anna  = $mkUser('anna@c8p.local', 'Anna', $keys['member']);
		$ben   = $mkUser('ben@c8p.local', 'Ben Bright', $keys['member']);
		$cara  = $mkUser('cara@c8p.local', 'Cara', $keys['member']);
		$dan   = $mkUser('dan@c8p.local', 'Dan', $keys['member']);
		$eve   = $mkUser('eve@c8p.local', 'Eve', $keys['member'], false);
		$pat   = $mkUser('pat@c8p.local', 'Pat Parent', $keys['member']);
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :c, NOW())', ['a' => $accountId, 'p' => $pat, 'c' => $anna]);

		$project = static fn (string $name): int => $ins(
			'INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
			[$accountId, $name, '', $admin]);
		$p1 = $project('English');
		$p2 = $project('Science');
		$p3 = $project('Old club');
		$q('UPDATE projects SET deleted_at = NOW() WHERE id = :p', ['p' => $p3]);

		$role = (int) ($keys['contributor'] ?? $one("SELECT id FROM roles WHERE account_id = :a AND scope = 'project' ORDER BY position LIMIT 1", ['a' => $accountId]));
		$ms   = new MembershipStore($pdo, $tenant);

		foreach ([[$p1, $anna], [$p1, $ben], [$p1, $eve], [$p2, $ben], [$p2, $cara], [$p3, $anna], [$p3, $dan]] as [$pid, $uid])
			{
			$ms->setMember($pid, $uid, $role, 'added', null);
			}

		$as = static function (int $uid, ?int $for = null) use ($basePath, $cfg, $accountId, $sessions, $q): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.9', 'c8-selftest');

			if ($for !== null)
				{
				$q('UPDATE sessions SET acting_for_user_id = :f WHERE id = :s', ['f' => $for, 's' => $new->record->id]);
				}

			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};
		$req = static fn (string $path, array $route = []): Request
			=> (new Request('GET', $path, [], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'c8-selftest'], [], $appUrl))->withRouteParams($route);

		$A   = $as($anna);
		$ppA = $A->get(PersonPages::class);
		$ppB = $as($ben)->get(PersonPages::class);
		$ppM = $as($admin)->get(PersonPages::class);
		$ppP = $as($pat, $anna)->get(PersonPages::class);

		// ============================================================== PE
		$pg = $ppA->page($ben);
		$check('PE a shared project: the page, with that project only', $pg['name'] === 'Ben Bright' && $pg['state'] === 'active'
			&& array_column($pg['projects'], 'id') === [$p1] && $pg['adminHref'] === null, json_encode($pg));
		$check('PE switched off: shown as such', $ppA->page($eve)['state'] === 'off');
		$check('PE another project only: 404', $throws(static fn () => $ppA->page($cara), NotFound::class));
		$check('PE shared only through a project in the bin: 404', $throws(static fn () => $ppA->page($dan), NotFound::class));
		$check('PE no such person: 404, the same answer', $throws(static fn () => $ppA->page(999999999), NotFound::class));
		$check('PE both projects counted where both are shared', array_column($ppB->page($cara)['projects'], 'id') === [$p2]
			&& array_column($ppB->page($anna)['projects'], 'id') === [$p1]);
		$check('PE href: an address only where the page opens', $ppA->href($ben) === '/people/' . $ben && $ppA->href($cara) === null && $ppA->href($dan) === null);
		$pm = $ppM->page($dan);
		$check('PE users.manage: anyone, no shared projects, a link to their People page', $pm['projects'] === [] && $pm['adminHref'] === '/admin/people/' . $dan);
		$check('PE acting for Anna: Anna\'s projects decide', $ppP->href($ben) === '/people/' . $ben && $ppP->href($cara) === null);

		$DA = $A->get(Deps::class);
		$r  = person_profile($req('/people/' . $ben, ['id' => (string) $ben]), $DA);
		$b  = $r->body();
		$check('PE the page: the name, the shared project as a link, nothing else about them', $r->status === 200 && str_contains($b, 'Ben Bright')
			&& str_contains($b, $base . '/projects/' . $p1) && !str_contains($b, '/projects/' . $p2 . '"') && !str_contains($b, 'ben@c8p.local'));
		$check('PE the page for someone not shared: 404', $throws(static fn () => person_profile($req('/people/' . $cara, ['id' => (string) $cara]), $DA), NotFound::class));

		// ============================================================== NL
		$look = static fn (?string $href, bool $shown = true): array => [7 => ['name' => 'Ben Bright', 'shown' => $shown, 'me' => false, 'href' => $href]];
		$src  = 'See @[Ben](u:7) now';
		$check('NL Markdown: a person\'s page address makes a link', str_contains(Markdown::toHtml($src, $look('/people/7')), '<a class="mention" href="/people/7">@Ben Bright</a>'));
		$check('NL Markdown: under the site\'s folder too', str_contains(Markdown::toHtml($src, $look('/bfm/people/7')), 'href="/bfm/people/7"'));
		$check('NL Markdown: any other address is no link', !str_contains(Markdown::toHtml($src, $look('javascript:alert(1)')), '<a ')
			&& !str_contains(Markdown::toHtml($src, $look('//evil.example/people/7')), '<a ') && !str_contains(Markdown::toHtml($src, $look('//evil/people/7')), '<a ')
			&& !str_contains(Markdown::toHtml($src, $look('/people/7?x=1')), '<a ') && !str_contains(Markdown::toHtml($src, $look('https://evil.example/people/7')), '<a '));
		$check('NL Markdown: no address, a highlight as before', str_contains(Markdown::toHtml($src, $look(null)), '<span class="mention">@Ben Bright</span>'));
		$check('NL Markdown: not shown, plain text as before', !str_contains(Markdown::toHtml($src, $look('/people/7', false)), 'mention'));

		$item = $ins('INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at) VALUES (?, ?, NULL, 1, ?, NULL, 1, ?, NOW())',
			[$accountId, $p1, 'Essay', $ben]);
		$cmt  = $ins('INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
			[$accountId, 'item', $p1, 'Ask @[Anna](u:' . $anna . ') and @[Cara](u:' . $cara . ') today', $ben]);
		$q('INSERT INTO item_comments (account_id, comment_id, kind, item_id) VALUES (?, ?, ?, ?)', [$accountId, $cmt, 'item', $item]);
		$q('INSERT INTO comment_mentions (account_id, comment_id, user_id) VALUES (?, ?, ?), (?, ?, ?)', [$accountId, $cmt, $anna, $accountId, $cmt, $cara]);

		$html = (string) ($as($ben)->get(CommentService::class)->thread('item', $item)['comments'][0]['html'] ?? '');
		$check('NL a comment: a mention the reader may open links to the page, under the site\'s folder', str_contains($html, 'href="' . $base . '/people/' . $anna . '"'), $html);
		$check('NL ...one who cannot read the thing stays plain text', str_contains($html, '@Cara') && !str_contains($html, '/people/' . $cara));

		$as($ben)->get(ActivityLog::class)->record('item.created', 'item', $item, $p1, ['assignees' => [], 'assignee_ids' => []], 'Essay');
		$feed = $as($anna)->get(FeedService::class)->home();
		$line = $feed['lines'][0] ?? null;
		$check('NL a feed line: the person links to their page', $line !== null && ($line['parts'][0] ?? null) === ['text' => 'Ben Bright', 'href' => '/people/' . $ben], json_encode($line['parts'] ?? null));
		$check('NL ...the rest of the sentence follows, and the thing still links', $line !== null && count(array_filter($line['parts'], static fn (array $p): bool => ($p['href'] ?? '') === '/projects/' . $p1 . '/items/' . $item)) === 1);
		$check('NL linkActor leaves a line alone with no page to link', FeedService::linkActor([['text' => 'Ben Bright added ', 'href' => null]], ['actor' => 'Ben Bright', 'actorHref' => null]) === [['text' => 'Ben Bright added ', 'href' => null]]
			&& FeedService::linkActor([['text' => 'A visitor did', 'href' => null]], ['actor' => 'Ben Bright', 'actorHref' => '/people/1']) === [['text' => 'A visitor did', 'href' => null]]);
		}
	catch (\Throwable $e)
		{
		$check('c8-person-page ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			$q('DELETE FROM comment_mentions WHERE account_id = :a', ['a' => $accountId]);
			$q('DELETE FROM item_comments WHERE account_id = :a', ['a' => $accountId]);
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
