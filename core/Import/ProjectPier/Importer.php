<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Comments\CommentStore;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Files\FolderStore;
use Bfm\Core\Items\AssigneeStore;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\ProjectStatusStore;
use Bfm\Core\Projects\Presets;
use Bfm\Core\Tags\TagName;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Tags\TagStore;
use PDO;

/**
 * Carries out a Plan (E1 Part 3 onward; E1-BUILDPLAN.md's rules), acting as
 * the account's first Owner (Q3 A). The plan is the one --check reported;
 * bin/projectpier-import.php has already compared it with the check.
 *
 *   people     first, in one transaction of their own (Q4 A): those matched
 *              by email join as they are; the rest are made invited, with
 *              no password and no invitation sent, Admin or Member, the Full
 *              Limit, each with a settings row naming where they came from
 *   projects   then one transaction a project, parents first: the project
 *              (dates, who made it, done), its level names and the starting
 *              status labels, its members with their roles and the parent's
 *              members kept out who were not in it in ProjectPier (Planner::
 *              keptOut), its settings row (Q13 A), one log line. Then the row
 *              checks on what was written; any failure rolls that project
 *              back, is named, and the run goes on. A project whose parent
 *              failed is not made (it would land at the top).
 *   items      inside the project's transaction (Part 4, Q6 A): milestones,
 *              task lists and tasks (and "Without a milestone") as items,
 *              parents first, each with ProjectPier's made date and maker,
 *              start and due days, who it is for, done with its date and
 *              who; siblings in ProjectPier's order (milestones by due day,
 *              lists and tasks by their order). Then the comments on them,
 *              oldest first (Q9 A for anonymous ones), and the row checks:
 *              strict levels on every row, each item and comment as planned.
 *   messages   then, in the same transaction (Part 5, Q7 A): each message a
 *              discussion with its made date, its opening post by its writer
 *              (the additional text and the milestone line in it), its
 *              comments oldest first, last activity at the newest of them,
 *              closed when ProjectPier had its comments off; the row checks
 *   files      first after the members (Part 6, Q11 A), so the lines that
 *              link an attached file can be written with the items and
 *              discussions: folders parents first (past 15 deep, the rest of
 *              the path in the name: Planner), then each file with every
 *              revision a version in order, each checked as an upload is and
 *              stored as one (FileMaker), with ProjectPier's dates and who
 *              uploaded it; comments on files; the row checks, the stored
 *              bytes' SHA-256 against ProjectPier's. A project that rolls
 *              back has the files moved in for it deleted (FileMaker::undo)
 *   items, messages  as above; a thing a file was attached to in
 *              ProjectPier ends with a line linking to the file (Q11 A,
 *              attachLines())
 *   tags       last (Part 5): each tag made once per name in the project,
 *              put on the things made so far (items, discussions and files;
 *              tickets add theirs in Part 7, so makeTags() is called once,
 *              after every thing of the project), with who put it on and
 *              when; the row checks
 *
 *   plugins    inside the same transaction (Part 7, Q12 A): tickets as
 *              items under one level-1 "Tickets" item (after "Without a
 *              milestone"), with their comments and each change as a
 *              comment, closed ones done; the wiki as a "Wiki" folder of
 *              Markdown files, each revision a version, made and checked
 *              with the files; links as one "Links" discussion, a comment
 *              a link, made and checked with the discussions; tags on
 *              tickets. The rest (time, reminders, forms, subscriptions,
 *              the log, companies, contacts) is only in the report
 *
 * Nothing is sent: no mail, no notification (the log lines are not work: no feed
 * and no "Added to {projects}"), no follows.
 */
final class Importer
	{
	/** @var array<string, int> person ref => site user id */
	private array $people = [];

	/** @var array<string, int> project key => site project id */
	private array $projects = [];

	/** @var array<string, string> project key => why it was not made */
	private array $failed = [];

	/** @var array<string, int> thing key => site id (items "item:<id>", comments "comment:<id>"), for projects made */
	private array $things = [];

	/** @var array<string, int> the same for the project being made, kept only if its transaction commits */
	private array $pending = [];

	/** @var array<string, array<string, array<string, array<string, mixed>>>> project key => its things by group (items, comments, discussions, dcomments, tags, taggings, folders, files, versions, fcomments) */
	private array $contents = [];

	/** @var array<string, array<string, array<string, mixed>>> thing key => the attachment lines it ends with (Q11 A), by plan key */
	private array $attached = [];

	/** @var array<string, int> file key => its id here, for the project being made (attachLines()) */
	private array $fileIds = [];

	/** @var array<string, string> folder key => its path of names, for the project being made */
	private array $folderPath = [];

	private readonly FileMaker $files;

	/** The site id of the project being made (attachLines()). */
	private int $currentProject = 0;

	private readonly Transaction $tx;
	private readonly Writer $writer;
	private readonly ActivityLog $log;
	private readonly int $owner;

	public function __construct(
		private readonly PDO $pdo,
		private readonly TenantContext $tenant,
		private readonly Plan $plan,
		private readonly SiteFacts $site,
		private readonly Source $src,
		?FileMaker $files = null,
		)
		{
		if ($tenant->accountId() !== $site->account['id'])
			{
			throw new \LogicException('The import is bound to another account.');
			}

		$this->tx     = new Transaction($pdo);
		$this->writer = new Writer($pdo, $tenant);
		$this->log    = new ActivityLog($pdo, $tenant, null);
		$this->owner  = $site->owner['id'];
		$this->files  = $files ?? FileMaker::open($pdo, $tenant);

		foreach ($plan->things as $key => $t)
			{
			if ($t['kind'] === 'item' && self::isItem($key))
				{
				$this->contents[$t['project']]['items'][$key] = $t;
				}
			elseif ($t['kind'] === 'comment' && $t['parent'] !== null && self::isItem($t['parent']))
				{
				// On milestones, task lists, tasks and tickets; a ticket's
				// changes too (Q12 A: each change a comment).
				$this->contents[$t['project']]['comments'][$key] = $t;
				}
			elseif ($t['kind'] === 'discussion' && self::isDiscussion($key))
				{
				$this->contents[$t['project']]['discussions'][$key] = $t;
				}
			elseif ($t['kind'] === 'comment' && $t['parent'] !== null && self::isDiscussion($t['parent']))
				{
				$this->contents[$t['project']]['dcomments'][$key] = $t;
				}
			elseif ($t['kind'] === 'tag')
				{
				$this->contents[$t['project']]['tags'][$key] = $t;
				}
			elseif ($t['kind'] === 'tagging')
				{
				$this->contents[$t['project']]['taggings'][$key] = $t;
				}
			elseif ($t['kind'] === 'folder' || $t['kind'] === 'file' || $t['kind'] === 'version')
				{
				// ProjectPier's files (Part 6) and the wiki's folder, pages
				// and revisions (Part 7: each page a Markdown file, each
				// revision a version), made and checked together.
				$this->contents[$t['project']][$t['kind'] . 's'][$key] = $t;
				}
			elseif ($t['kind'] === 'comment' && $t['parent'] !== null && str_starts_with($t['parent'], 'file:'))
				{
				$this->contents[$t['project']]['fcomments'][$key] = $t;
				}
			elseif ($t['kind'] === 'attachment')
				{
				$this->attached[(string) $t['parent']][$key] = $t;
				}
			}
		}

	/** Milestones, task lists, tasks and "Without a milestone" (Part 4); "Tickets" and its tickets (Part 7). */
	private static function isItem(string $key): bool
		{
		foreach (['milestone:', 'nomilestone:', 'tasklist:', 'task:', 'tickets:', 'ticket:'] as $start)
			{
			if (str_starts_with($key, $start))
				{
				return true;
				}
			}

		return false;
		}

	/** Messages (Part 5) and a project's one "Links" discussion (Part 7). */
	private static function isDiscussion(string $key): bool
		{
		return str_starts_with($key, 'message:') || str_starts_with($key, 'links:');
		}

	/**
	 * @return array{people: array<string, int>, projects: array<string, int>, things: array<string, int>, failed: array<string, string>, made_people: int, cleared: int}
	 * @throws \Throwable when the people could not be made (nothing at all is then written)
	 */
	public function run(): array
		{
		if ($this->plan->stops !== [])
			{
			throw new \LogicException('A plan with stops is never carried out.');
			}

		// The acting Owner writes what has no other writer (Q9 A).
		$this->people['user:' . $this->owner] = $this->owner;

		[$made, $cleared] = $this->makePeople();

		foreach ($this->plan->projects as $key => $p)
			{
			if ($p['parent'] !== null && !isset($this->projects[$p['parent']]))
				{
				$this->failed[$key] = 'not made: the project above it, ' . $this->plan->projects[$p['parent']]['name'] . ', was not made';
				continue;
				}

			$this->pending    = [];
			$this->fileIds    = [];
			$this->folderPath = [];

			try
				{
				$this->projects[$key] = $this->tx->run(fn (): int => $this->makeProject($key, $p));
				$this->things        += $this->pending;
				$this->files->kept();
				}
			catch (\Throwable $e)
				{
				// Rolled back: the files moved in for it go too (FileMaker).
				$this->files->undo();
				$this->failed[$key] = 'not made: ' . $e->getMessage();
				}
			}

		$this->pending = [];

		return ['people' => $this->people, 'projects' => $this->projects, 'things' => $this->things, 'failed' => $this->failed, 'made_people' => $made, 'cleared' => $cleared];
		}

	// ---------------------------------------------------------------- people

	/** @return array{0:int, 1:int} people made, old settings rows cleared */
	private function makePeople(): array
		{
		$roles = $this->site->roles;
		$users = new UserAccessStore($this->pdo, $this->tenant);
		$id    = $this->src->identity();

		return $this->tx->run(function () use ($roles, $users, $id): array
			{
			$cleared = $this->writer->clearGone($id, array_keys($this->site->imported['projects']), array_keys($this->site->imported['people']));
			$made    = 0;

			foreach ($this->plan->people as $ppId => $p)
				{
				if ($p['action'] === 'join')
					{
					$this->people[$p['ref']] = (int) $p['site_id'];
					continue;
					}

				if ($this->writer->loginTaken($p['login']))
					{
					throw new \RuntimeException('Someone here took the login name ' . $p['login'] . ' after the check. Run --check again.');
					}

				$uid  = $this->writer->person($p['login'], $p['name'], $p['contact'], $roles['full']['id']);
				$role = $roles[$p['site_role']];
				$users->addSiteRole($uid, $role['id']);
				$this->writer->origin(SiteFacts::KEY_PERSON, $uid, $id, (int) $ppId, 'person:' . $ppId, $this->owner);
				$this->log->recordAs($this->owner, 'user.created', 'user', $uid, null, [
					'login'      => $p['login'],
					'site_roles' => [$role['name']],
					'limit'      => $roles['full']['name'],
					'how'        => 'import',
					'contact'    => $p['contact'] !== null,
					'from'       => 'ProjectPier user ' . $ppId . ' (' . $p['pp_login'] . ')',
					], $p['name']);
				$this->people[$p['ref']] = $uid;
				$made++;
				}

			return [$made, $cleared];
			});
		}

	// -------------------------------------------------------------- projects

	/** @param array<string, mixed> $p */
	private function makeProject(string $key, array $p): int
		{
		$roles = $this->site->roles;
		$id    = $this->writer->project([
			'name'        => $p['name'],
			'parent'      => $p['parent'] === null ? null : $this->projects[$p['parent']],
			'description' => $p['description'] === '' ? null : $p['description'],
			'priority'    => 2,
			'created_at'  => $p['created_on'],
			'created_by'  => $this->person($p['created_by']),
			'done_at'     => $p['done_on'],
			'done_by'     => $this->person($p['done_by']),
			]);

		(new ProjectLevelStore($this->pdo, $this->tenant))->replace($id, self::levels($p['levels']));
		(new ProjectStatusStore($this->pdo, $this->tenant))->replace($id, array_map(static fn (array $s): array => ['id' => null] + $s,
			(array) Presets::statuses(Presets::DEFAULT_STATUSES)));

		$members = new MembershipStore($this->pdo, $this->tenant);

		foreach ($p['members'] as $ref => $role)
			{
			$members->setMember($id, $this->mustPerson($ref), $roles[$role]['id'], 'added', $this->owner);
			}

		foreach ($p['kept_out'] ?? [] as $ref)
			{
			$members->setRemoved($id, $this->mustPerson($ref), $this->owner);
			}

		$this->writer->origin(SiteFacts::KEY_PROJECT, $id, $this->src->identity(), (int) ($p['pp_id'] ?? 0), $key, $this->owner);

		$this->checkProject($key, $p, $id);
		$this->currentProject = $id;

		// Files first (Part 6): the items and discussions they were attached
		// to link to them.
		$folders   = $this->contents[$key]['folders'] ?? [];
		$fileRows  = $this->contents[$key]['files'] ?? [];
		$versions  = $this->contents[$key]['versions'] ?? [];
		$fcomments = $this->contents[$key]['fcomments'] ?? [];
		$filed     = $this->makeFiles($id, $folders, $fileRows, $versions, $fcomments);
		$this->checkFiles($key, $id, $folders, $fileRows, $versions, $fcomments, $filed);

		$items    = $this->contents[$key]['items'] ?? [];
		$comments = $this->contents[$key]['comments'] ?? [];
		$made     = $this->makeItems($id, $items);
		$said     = $this->makeComments($id, $comments, $made);
		$this->checkItems($key, $p, $id, $items, $made, $comments, $said);

		$talks = $this->contents[$key]['discussions'] ?? [];
		$posts = $this->contents[$key]['dcomments'] ?? [];
		$talk  = $this->makeDiscussions($id, $talks, $posts);
		$this->checkDiscussions($key, $id, $talks, $posts, $talk);

		// Tags last, on every thing of the project made so far.
		$tags     = $this->contents[$key]['tags'] ?? [];
		$taggings = $this->contents[$key]['taggings'] ?? [];
		$tagged   = $this->makeTags($id, $tags, $taggings, $made + $talk['discussions'] + $filed['files']);
		$this->checkTags($key, $id, $tags, $taggings, $tagged, $made + $talk['discussions'] + $filed['files']);

		$this->log->recordAs($this->owner, 'project.imported', 'project', $id, $id, [
			'from'     => $this->src->identity()['database'] . ', prefix ' . $this->src->identity()['prefix'],
			'pp'       => $p['pp_id'],
			'group'    => !empty($p['group']),
			'members'  => count($p['members']),
			'kept_out' => count($p['kept_out'] ?? []),
			'items'       => count($made),
			'comments'    => count($said) + count($talk['comments']) + count($filed['comments']),
			'discussions' => count($talk['discussions']),
			'folders'     => count($filed['folders']),
			'files'       => count($filed['files']),
			'versions'    => count($filed['versions']),
			'tickets'     => count(array_filter(array_keys($made), static fn (string $k): bool => str_starts_with($k, 'ticket:'))),
			'wiki_pages'  => count(array_filter(array_keys($filed['files']), static fn (string $k): bool => str_starts_with($k, 'wikipage:'))),
			'links'       => count(array_filter(array_keys($talk['comments']), static fn (string $k): bool => str_starts_with($k, 'link:'))),
			'tags'        => count($tagged['tags']),
			'tagged'      => count($tagged['taggings']),
			], $p['name']);

		$lines = [];

		foreach (array_merge(array_keys($made), array_keys($talk['discussions'])) as $k)
			{
			foreach (array_keys($this->attached[$k] ?? []) as $ak)
				{
				$lines[$ak] = $made[$k] ?? $talk['discussions'][$k];
				}
			}

		foreach ([$made, $said, $talk['discussions'], $talk['comments'], $filed['folders'], $filed['files'], $filed['versions'], $filed['comments'], $lines,
			$tagged['tags'], $tagged['taggings']] as $group)
			{
			foreach ($group as $k => $sid)
				{
				$this->pending[$k] = $sid;
				}
			}

		return $id;
		}

	/**
	 * The row checks (E1-BUILDPLAN.md's rules): what was written is what the
	 * plan says, read back from the tables. A failure fails the project.
	 *
	 * @param array<string, mixed> $p
	 */
	private function checkProject(string $key, array $p, int $id): void
		{
		$a  = $this->tenant->accountId();
		$st = $this->pdo->prepare('SELECT parent_id, name, visibility, kind, completed_at FROM projects WHERE account_id = :a AND id = :id');
		$st->execute(['a' => $a, 'id' => $id]);
		$row    = $st->fetch(PDO::FETCH_ASSOC);
		$parent = $p['parent'] === null ? null : $this->projects[$p['parent']];
		$fault  = [];

		if ($row === false || ($row['parent_id'] === null ? null : (int) $row['parent_id']) !== $parent || (string) $row['name'] !== $p['name']
			|| $row['visibility'] !== 'members' || $row['kind'] !== null || ($row['completed_at'] === null) !== ($p['done_on'] === null))
			{
			$fault[] = 'the project row';
			}

		$st = $this->pdo->prepare('SELECT name FROM project_levels WHERE account_id = :a AND project_id = :id ORDER BY depth');
		$st->execute(['a' => $a, 'id' => $id]);

		if ($st->fetchAll(PDO::FETCH_COLUMN) !== $p['levels'])
			{
			$fault[] = 'the level names';
			}

		$st = $this->pdo->prepare('SELECT COUNT(*) FROM project_statuses WHERE account_id = :a AND project_id = :id');
		$st->execute(['a' => $a, 'id' => $id]);

		if ((int) $st->fetchColumn() < 1)
			{
			$fault[] = 'the status labels';
			}

		// Each person's own row here, as the plan says, and no one else's.
		$want = [];

		foreach ($p['members'] as $ref => $role)
			{
			$want[$this->mustPerson($ref)] = 'member ' . $this->site->roles[$role]['id'];
			}

		foreach ($p['kept_out'] ?? [] as $ref)
			{
			$want[$this->mustPerson($ref)] = 'removed';
			}

		$st = $this->pdo->prepare('SELECT pu.user_id, pu.state, pu.role_id, r.scope, u.account_id AS ua FROM project_users pu'
			. ' LEFT JOIN roles r ON r.id = pu.role_id LEFT JOIN users u ON u.id = pu.user_id WHERE pu.account_id = :a AND pu.project_id = :id');
		$st->execute(['a' => $a, 'id' => $id]);
		$have = [];

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$have[(int) $r['user_id']] = $r['state'] === 'member' ? 'member ' . $r['role_id'] : (string) $r['state'];

			if ((int) $r['ua'] !== $a || ($r['state'] === 'member' && $r['scope'] !== 'project'))
				{
				$fault[] = 'a member from another account, or with a role that is not a project role';
				}
			}

		ksort($want);
		ksort($have);

		if ($want !== $have)
			{
			$fault[] = 'the members';
			}

		// Who is in it once the projects above are counted (the first row
		// walking up decides): exactly its ProjectPier members.
		$inIt = array_values(array_unique(array_map(fn (string $ref): int => $this->mustPerson($ref), array_keys($p['members']))));
		sort($inIt);

		if ($this->effectiveMembers($id) !== $inIt)
			{
			$fault[] = 'who is in it, counting the projects above';
			}

		$st = $this->pdo->prepare('SELECT COUNT(*) FROM settings WHERE account_id = :a AND setting_key = :k');
		$st->execute(['a' => $a, 'k' => SiteFacts::KEY_PROJECT . $id]);

		if ((int) $st->fetchColumn() !== 1)
			{
			$fault[] = 'the record of where it came from';
			}

		if ($fault !== [])
			{
			throw new \RuntimeException('the check after writing ' . $key . ' found ' . implode(', ', array_unique($fault)) . ' not as planned');
			}
		}

	/**
	 * Members of a project as MembershipStore's rule reads them: for each
	 * person with a row here or above, the nearest row decides; 'member'
	 * counts. Sorted ids.
	 *
	 * @return list<int>
	 */
	private function effectiveMembers(int $id): array
		{
		$a     = $this->tenant->accountId();
		$chain = [];
		$at    = $id;
		$st    = $this->pdo->prepare('SELECT parent_id FROM projects WHERE account_id = :a AND id = :id');

		while ($at !== null && !in_array($at, $chain, true))
			{
			$chain[] = $at;
			$st->execute(['a' => $a, 'id' => $at]);
			$parent = $st->fetchColumn();
			$at     = $parent === false || $parent === null ? null : (int) $parent;
			}

		$rows = $this->pdo->prepare('SELECT project_id, user_id, state FROM project_users WHERE account_id = :a AND project_id IN ('
			. implode(',', array_map('intval', $chain)) . ')');
		$rows->execute(['a' => $a]);
		$by = [];

		foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$by[(int) $r['user_id']][(int) $r['project_id']] = (string) $r['state'];
			}

		$out = [];

		foreach ($by as $uid => $states)
			{
			foreach ($chain as $pid)
				{
				if (isset($states[$pid]) && $states[$pid] !== 'left')
					{
					if ($states[$pid] === 'member')
						{
						$out[] = $uid;
						}

					break;
					}
				}
			}

		sort($out);

		return $out;
		}

	// ----------------------------------------------------------------- files

	/**
	 * The project's folders (parents first), files with every version in
	 * order, and the comments on its files (Q11 A). Each version is checked
	 * again as an upload (the plan judged it the same way: a refusal now
	 * means something changed since, and fails the project) and stored as
	 * one; the rows carry ProjectPier's dates and people. A file whose
	 * comments were off is closed at its last activity, by the Owner (as a
	 * message: ProjectPier keeps no time or person for it).
	 *
	 * @param array<string, array<string, mixed>> $folders
	 * @param array<string, array<string, mixed>> $files
	 * @param array<string, array<string, mixed>> $versions
	 * @param array<string, array<string, mixed>> $comments
	 * @return array{folders: array<string, int>, files: array<string, int>, versions: array<string, int>, comments: array<string, int>, sha: array<string, string>, closed: array<string, ?string>}
	 */
	private function makeFiles(int $projectId, array $folders, array $files, array $versions, array $comments): array
		{
		$out   = ['folders' => [], 'files' => [], 'versions' => [], 'comments' => [], 'sha' => [], 'closed' => []];
		$paths = [];

		uasort($folders, static fn (array $a, array $b): int => [(int) $a['depth'], self::ppId($a['key'])] <=> [(int) $b['depth'], self::ppId($b['key'])]);

		foreach ($folders as $k => $f)
			{
			$parent = $f['parent'] === null ? null : ($out['folders'][$f['parent']] ?? throw new \RuntimeException('the folder above ' . $k . ' (' . $f['parent'] . ') was not made'));
			$fid    = $this->writer->folder($projectId, $parent, $f['parent'] === null ? '/' : $paths[$f['parent']], $f['parent'] === null ? 1 : (int) $folders[$f['parent']]['depth'] + 1,
				(string) $f['title'], $this->mustPerson((string) $f['created_by']), (string) $f['created_on']);
			$paths[$k]              = ($f['parent'] === null ? '/' : $paths[$f['parent']]) . $fid . '/';
			$out['folders'][$k]     = $fid;
			$this->folderPath[$k]   = ($f['parent'] === null ? '' : $this->folderPath[$f['parent']] . ' / ') . $f['title'];
			}

		$of = [];

		foreach ($versions as $vk => $v)
			{
			$of[(string) $v['parent']][$vk] = $v;
			}

		$on = [];

		foreach ($comments as $ck => $c)
			{
			$on[(string) $c['parent']][$ck] = $c;
			}

		uksort($files, static fn (string $a, string $b): int => self::ppId($a) <=> self::ppId($b));

		foreach ($files as $k => $f)
			{
			$list = $of[$k] ?? [];
			uasort($list, static fn (array $a, array $b): int => (int) $a['number'] <=> (int) $b['number']);

			if ($list === [])
				{
				throw new \RuntimeException('the file ' . $k . ' has no version in the plan');
				}

			$folder = $f['parent'] === null ? null : ($out['folders'][$f['parent']] ?? throw new \RuntimeException('the folder of ' . $k . ' was not made'));
			$closed = !empty($f['closed']) ? self::lastActivity($f, ($on[$k] ?? []) + $list) : null;
			$fid    = $this->writer->file($projectId, $folder, (string) $f['title'], $this->mustPerson((string) $f['created_by']), (string) $f['created_on'], $closed, $this->owner);
			$last   = 0;

			foreach ($list as $vk => $v)
				{
				try
					{
					[$checked, $sha] = $this->files->check($this->src, (string) $v['repository'], (string) $v['uploaded']);
					}
				catch (\Bfm\Core\Files\UploadRefused $e)
					{
					throw new \RuntimeException('this site refused ' . $f['title'] . ' (version ' . $v['number'] . ') at the import: ' . $e->getMessage() . ' Run --check again.');
					}

				$stored = $this->files->store($checked);
				$last   = $this->writer->version($fid, (int) $v['number'], $stored, $checked, $this->mustPerson((string) $v['created_by']), (string) $v['created_on']);
				$out['versions'][$vk] = $last;
				$out['sha'][$vk]      = $sha;
				}

			$this->writer->currentVersion($fid, $last);
			$out['files'][$k]  = $fid;
			$out['closed'][$k] = $closed;
			$this->fileIds[$k] = $fid;
			}

		$this->files->checkTotal();

		// Comments on files, oldest first, each linked to its file.
		$link = new CommentStore($this->pdo, $this->tenant);

		uasort($comments, static fn (array $a, array $b): int => [$a['created_on'], self::ppId($a['key'])] <=> [$b['created_on'], self::ppId($b['key'])]);

		foreach ($comments as $ck => $c)
			{
			$file = $out['files'][$c['parent']] ?? throw new \RuntimeException('the file for ' . $ck . ' (' . $c['parent'] . ') was not made');
			$cid  = $this->writer->comment('file', $projectId, (string) $c['body'], $this->mustPerson((string) $c['created_by']), (string) $c['created_on']);
			$link->link('file_comments', 'file_id', $cid, 'file', $file);
			$out['comments'][$ck] = $cid;
			}

		return $out;
		}

	/**
	 * The row checks for files, read back: every folder of the project is a
	 * planned one in its place (its parent here, its depth one below, 15 at
	 * most, its path), with its name, maker and date; every file is a planned
	 * free-standing one in its folder, with its name, maker, date, closed
	 * mark and its last version current; every version in order with its
	 * uploader, date and name, its stored bytes' SHA-256 ProjectPier's own
	 * (the original's beside a redrawn picture) and the bytes on disk; no
	 * two files of one name in a place; every file comment on its own file
	 * here. A failure fails the project.
	 *
	 * @param array<string, array<string, mixed>> $folders
	 * @param array<string, array<string, mixed>> $files
	 * @param array<string, array<string, mixed>> $versions
	 * @param array<string, array<string, mixed>> $comments
	 * @param array{folders: array<string, int>, files: array<string, int>, versions: array<string, int>, comments: array<string, int>, sha: array<string, string>, closed: array<string, ?string>} $filed
	 */
	private function checkFiles(string $key, int $id, array $folders, array $files, array $versions, array $comments, array $filed): void
		{
		$a     = $this->tenant->accountId();
		$fault = [];

		$st = $this->pdo->prepare('SELECT id, parent_id, name, path, depth, author_id, created_at, updated_at, deleted_at FROM folders WHERE account_id = :a AND project_id = :id');
		$st->execute(['a' => $a, 'id' => $id]);
		$rows  = [];
		$keyOf = array_flip($filed['folders']);

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$rows[(int) $r['id']] = $r;
			}

		if (count($rows) !== count($folders) || count($filed['folders']) !== count($folders))
			{
			$fault[] = 'the number of folders';
			}

		foreach ($rows as $fid => $r)
			{
			$k = $keyOf[$fid] ?? null;
			$f = $k === null ? null : $folders[$k];
			$parent = $r['parent_id'] === null ? null : (int) $r['parent_id'];
			$above  = $parent === null ? null : ($rows[$parent] ?? null);

			if ($f === null || $parent !== ($f['parent'] === null ? null : ($filed['folders'][$f['parent']] ?? -1)) || ($parent !== null && $above === null)
				|| (int) $r['depth'] !== ($above === null ? 1 : (int) $above['depth'] + 1) || (int) $r['depth'] > FolderStore::MAX_DEPTH
				|| (string) $r['path'] !== ($above === null ? '/' : (string) $above['path']) . $fid . '/' || (string) $r['name'] !== (string) $f['title']
				|| (int) $r['author_id'] !== $this->mustPerson((string) $f['created_by']) || (string) $r['created_at'] !== (string) $f['created_on']
				|| $r['updated_at'] !== null || $r['deleted_at'] !== null)
				{
				$fault[] = 'a folder as planned';
				}
			}

		$st = $this->pdo->prepare('SELECT id, kind, folder_id, name, current_version_id, author_id, written_by_id, comments_closed_at, comments_closed_by_id, created_at, updated_at, deleted_at'
			. ' FROM files WHERE account_id = :a AND project_id = :id');
		$st->execute(['a' => $a, 'id' => $id]);
		$keyOf = array_flip($filed['files']);
		$seen  = 0;

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$seen++;
			$k = $keyOf[(int) $r['id']] ?? null;
			$f = $k === null ? null : $files[$k];

			if ($f === null || $r['kind'] !== 'project' || ($r['folder_id'] === null ? null : (int) $r['folder_id']) !== ($f['parent'] === null ? null : ($filed['folders'][$f['parent']] ?? -1))
				|| (string) $r['name'] !== (string) $f['title'] || (int) $r['author_id'] !== $this->mustPerson((string) $f['created_by']) || $r['written_by_id'] !== null
				|| (string) $r['created_at'] !== (string) $f['created_on'] || $r['updated_at'] !== null || $r['deleted_at'] !== null
				|| $r['comments_closed_at'] !== $filed['closed'][$k] || ($r['comments_closed_by_id'] === null ? null : (int) $r['comments_closed_by_id']) !== ($filed['closed'][$k] === null ? null : $this->owner))
				{
				$fault[] = 'a file as planned';
				}
			}

		if ($seen !== count($files) || count($filed['files']) !== count($files))
			{
			$fault[] = 'the number of files';
			}

		$st = $this->pdo->prepare('SELECT COUNT(*) FROM (SELECT folder_id, name FROM files WHERE account_id = :a AND project_id = :id AND kind = \'project\' AND deleted_at IS NULL'
			. ' GROUP BY folder_id, name HAVING COUNT(*) > 1) x');
		$st->execute(['a' => $a, 'id' => $id]);

		if ((int) $st->fetchColumn() !== 0)
			{
			$fault[] = 'two files of one name in one place';
			}

		// Versions, in order, with their bytes.
		$latest = [];

		foreach ($versions as $vk => $v)
			{
			if (!isset($latest[$v['parent']]) || (int) $v['number'] > (int) $versions[$latest[$v['parent']]]['number'])
				{
				$latest[$v['parent']] = $vk;
				}
			}

		if ($filed['files'] !== [])
			{
			$st = $this->pdo->prepare('SELECT v.id, v.file_id, v.number, v.uploaded_name, v.uploaded_by_id, v.written_by_id, v.created_at, f.current_version_id,'
				. ' m.storage_name AS m_name, m.size AS m_size, m.sha256 AS m_sha, o.storage_name AS o_name, o.size AS o_size, o.sha256 AS o_sha'
				. ' FROM file_versions v JOIN files f ON f.id = v.file_id JOIN stored_files m ON m.id = v.stored_file_id LEFT JOIN stored_files o ON o.id = v.original_stored_file_id'
				. ' WHERE v.account_id = :a AND v.file_id IN (' . implode(',', array_map('intval', $filed['files'])) . ')');
			$st->execute(['a' => $a]);
			$keyOf = array_flip($filed['versions']);
			$seen  = 0;
			$disk  = $this->files->storage();

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$seen++;
				$k = $keyOf[(int) $r['id']] ?? null;
				$v = $k === null ? null : $versions[$k];

				if ($v === null || (int) $r['file_id'] !== ($filed['files'][$v['parent']] ?? -1) || (int) $r['number'] !== (int) $v['number']
					|| (string) $r['uploaded_name'] !== (string) $v['uploaded'] || (int) $r['uploaded_by_id'] !== $this->mustPerson((string) $v['created_by'])
					|| $r['written_by_id'] !== null || (string) $r['created_at'] !== (string) $v['created_on']
					|| ($latest[$v['parent']] === $k) !== ((int) $r['current_version_id'] === (int) $r['id']))
					{
					$fault[] = 'a file version as planned';
					continue;
					}

				// ProjectPier's bytes: the stored copy's, or the original's beside a redrawn picture.
				[$name, $size, $sha] = $r['o_name'] !== null ? [$r['o_name'], $r['o_size'], $r['o_sha']] : [$r['m_name'], $r['m_size'], $r['m_sha']];

				if ((string) $sha !== $filed['sha'][$k] || (int) $size !== (int) $v['bytes'] || !is_file($disk->path($a, (string) $name))
					|| filesize($disk->path($a, (string) $name)) !== (int) $size || !is_file($disk->path($a, (string) $r['m_name'])))
					{
					$fault[] = 'a file version\'s bytes';
					}
				}

			if ($seen !== count($versions) || count($filed['versions']) !== count($versions))
				{
				$fault[] = 'the number of file versions';
				}
			}

		// Comments on files: each on its own file here.
		$st = $this->pdo->prepare('SELECT c.id, c.body, c.author_id, c.written_by_id, c.created_at, c.edited_at, c.deleted_at, fc.file_id, f.project_id AS f_project'
			. ' FROM comments c LEFT JOIN file_comments fc ON fc.comment_id = c.id AND fc.account_id = c.account_id LEFT JOIN files f ON f.id = fc.file_id'
			. ' WHERE c.account_id = :a AND c.project_id = :id AND c.kind = \'file\'');
		$st->execute(['a' => $a, 'id' => $id]);
		$byId = array_flip($filed['comments']);
		$seen = 0;

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$seen++;
			$k = $byId[(int) $r['id']] ?? null;
			$c = $k === null ? null : $comments[$k];

			if ($c === null || $r['file_id'] === null || (int) $r['file_id'] !== ($filed['files'][$c['parent']] ?? -1) || (int) $r['f_project'] !== $id
				|| (int) $r['author_id'] !== $this->mustPerson((string) $c['created_by']) || $r['written_by_id'] !== null || $r['edited_at'] !== null || $r['deleted_at'] !== null
				|| (string) $r['created_at'] !== (string) $c['created_on'] || (string) $r['body'] !== (string) $c['body'])
				{
				$fault[] = 'a file comment as planned';
				}
			}

		if ($seen !== count($comments) || count($filed['comments']) !== count($comments))
			{
			$fault[] = 'the number of file comments';
			}

		if ($fault !== [])
			{
			throw new \RuntimeException('the check after writing the files of ' . $key . ' found ' . implode(', ', array_unique($fault)) . ' not as planned');
			}
		}

	/**
	 * An item's notes as written here: ProjectPier's, then a line for each
	 * file attached to it (Q11 A). Null when there are none.
	 *
	 * @param array<string, mixed> $t
	 */
	private function notes(string $key, array $t): ?string
		{
		$notes = trim((string) ($t['notes'] ?? '')) === '' ? '' : (string) $t['notes'];
		$lines = $this->attachLines($key);

		if ($notes === '' && $lines !== '')
			{
			return ltrim($lines, "\n");
			}

		return $notes . $lines === '' ? null : $notes . $lines;
		}

	/**
	 * Q11 A: the closing lines for a thing a file was attached to in
	 * ProjectPier, "Attached in ProjectPier:" and a line a file, each a link
	 * to the file's page here (the site's address from config.php; without
	 * one, the file's name alone) and the folder it is in. Each line stays
	 * within Planner::ATTACH_ROOM, which the plan kept free in the text.
	 * '' when nothing was attached; else begins with a blank line.
	 */
	private function attachLines(string $thingKey): string
		{
		$list = $this->attached[$thingKey] ?? [];

		if ($list === [])
			{
			return '';
			}

		uasort($list, static fn (array $a, array $b): int => [strtolower((string) $a['title']), self::ppId((string) $a['file'])] <=> [strtolower((string) $b['title']), self::ppId((string) $b['file'])]);

		$url  = $this->files->appUrl();
		$out  = ["\n\nAttached in ProjectPier:\n"];

		foreach ($list as $at)
			{
			$fileKey = (string) $at['file'];
			$fid     = $this->fileIds[$fileKey] ?? throw new \RuntimeException('the file attached as ' . $at['key'] . ' (' . $fileKey . ') was not made');
			$file    = $this->plan->things[$fileKey];
			$name    = str_replace(['[', ']', "\n"], ['(', ')', ' '], (string) $file['title']);
			$where   = $file['parent'] === null ? '' : (string) ($this->folderPath[$file['parent']] ?? '');
			$where   = mb_strlen($where, 'UTF-8') > 150 ? '... ' . mb_substr($where, -146, null, 'UTF-8') : $where;
			$href    = $url !== '' && strlen($url) <= 150 ? $url . '/projects/' . $this->currentProject . '/files/' . $fid : '';
			$out[]   = '- ' . ($href === '' ? $name : '[' . $name . '](' . $href . ')') . ($where === '' ? '' : ', in ' . $where);
			}

		return implode("\n", $out);
		}

	// ----------------------------------------------------------------- items

	/**
	 * The project's milestones, task lists and tasks, parents first. ItemStore::
	 * insertCopy() takes every column with the made date; a done one is then
	 * marked by the Writer (its date and who); who it is for by AssigneeStore
	 * (assigned by the Owner, on the item's made date: ProjectPier keeps no
	 * time of assigning).
	 *
	 * @param array<string, array<string, mixed>> $items plan key => item
	 * @return array<string, int> plan key => item id
	 */
	private function makeItems(int $projectId, array $items): array
		{
		$store    = new ItemStore($this->pdo, $this->tenant);
		$assign   = new AssigneeStore($this->pdo, $this->tenant);
		$position = self::positions($items);
		$made     = [];

		uksort($items, static fn (string $a, string $b): int => [$items[$a]['level'], $position[$a]] <=> [$items[$b]['level'], $position[$b]]);

		foreach ($items as $k => $t)
			{
			if ($t['parent'] !== null && !isset($made[$t['parent']]))
				{
				throw new \RuntimeException('the item above ' . $k . ' (' . $t['parent'] . ') was not made');
				}

			$id = $store->insertCopy([
				'project_id'    => $projectId,
				'parent_id'     => $t['parent'] === null ? null : $made[$t['parent']],
				'level'         => (int) $t['level'],
				'title'         => (string) $t['title'],
				'notes'         => $this->notes($k, $t),
				'start_on'      => self::day($t['start'] ?? null),
				'due_on'        => self::day($t['due'] ?? null),
				'due_at'        => null,
				'priority'      => 2,
				'position'      => $position[$k],
				'created_by_id' => $this->person($t['created_by'] ?? null),
				], (string) $t['created_on']);

			if (($t['done_on'] ?? null) !== null)
				{
				$this->writer->itemDone($id, (string) $t['done_on'], $this->person($t['done_by'] ?? null));
				}

			if (($t['assignee'] ?? null) !== null)
				{
				$assign->addToNew($id, [$this->mustPerson($t['assignee'])], $this->owner, (string) $t['created_on']);
				}

			$made[$k] = $id;
			}

		return $made;
		}

	/**
	 * Comments on the items, oldest first (a thread reads in the order the
	 * comments were written here), each linked to its item.
	 *
	 * @param array<string, array<string, mixed>> $comments
	 * @param array<string, int> $made
	 * @return array<string, int> plan key => comment id
	 */
	private function makeComments(int $projectId, array $comments, array $made): array
		{
		$link = new CommentStore($this->pdo, $this->tenant);
		$out  = [];

		uasort($comments, static fn (array $a, array $b): int => [$a['created_on'], self::ppId($a['key'])] <=> [$b['created_on'], self::ppId($b['key'])]);

		foreach ($comments as $k => $c)
			{
			if (!isset($made[$c['parent']]))
				{
				throw new \RuntimeException('the item for ' . $k . ' (' . $c['parent'] . ') was not made');
				}

			$cid = $this->writer->comment('item', $projectId, (string) $c['body'], $this->mustPerson((string) $c['created_by']), (string) $c['created_on']);
			$link->link('item_comments', 'item_id', $cid, 'item', $made[$c['parent']]);
			$out[$k] = $cid;
			}

		return $out;
		}

	/**
	 * Hand order among siblings, 10, 20, 30 ... (ItemStore's spacing):
	 * milestones by due day (none last), then "Without a milestone", then
	 * "Tickets"; task lists and tasks by ProjectPier's order, then id;
	 * tickets by id.
	 *
	 * @param array<string, array<string, mixed>> $items
	 * @return array<string, int>
	 */
	private static function positions(array $items): array
		{
		$groups = [];

		foreach ($items as $k => $t)
			{
			$sort = match (true)
				{
				str_starts_with($k, 'milestone:')   => [0, self::day($t['due'] ?? null) ?? '9999-12-31', 0, self::ppId($k)],
				str_starts_with($k, 'nomilestone:') => [1, '', 0, 0],
				str_starts_with($k, 'tickets:')     => [2, '', 0, 0],
				default                             => [0, '', (int) ($t['order'] ?? 0), self::ppId($k)],
				};
			$groups[(string) $t['parent']][$k] = $sort;
			}

		$out = [];

		foreach ($groups as $siblings)
			{
			asort($siblings);
			$n = 0;

			foreach (array_keys($siblings) as $k)
				{
				$out[$k] = $n += 10;
				}
			}

		return $out;
		}

	/**
	 * The row checks for Part 4, read back from the tables: every item of the
	 * project is one the plan made, at its level (1 at the top, else its
	 * parent's + 1, the parent in the same project, no deeper than the
	 * project's levels), with its title, notes, days, dates, maker, done
	 * state, place among its siblings and who it is for; every item comment
	 * of the project is linked to the planned item in this project, with its
	 * author, date and text. A failure fails the project.
	 *
	 * @param array<string, mixed> $p
	 * @param array<string, array<string, mixed>> $items
	 * @param array<string, int> $made
	 * @param array<string, array<string, mixed>> $comments
	 * @param array<string, int> $said
	 */
	private function checkItems(string $key, array $p, int $id, array $items, array $made, array $comments, array $said): void
		{
		$a     = $this->tenant->accountId();
		$fault = [];
		$keyOf = array_flip($made);

		$st = $this->pdo->prepare('SELECT id, project_id, parent_id, level, title, notes, start_on, due_on, due_at, priority, position, completed_at, completed_by_id,'
			. ' completed_with_id, completed_with_project_id, deleted_at, created_by_id, created_at FROM items WHERE account_id = :a AND project_id = :id');
		$st->execute(['a' => $a, 'id' => $id]);
		$rows = [];

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$rows[(int) $r['id']] = $r;
			}

		if (count($rows) !== count($made) || array_diff_key($rows, $keyOf) !== [])
			{
			$fault[] = 'the number of items';
			}

		$places = [];
		$depth  = count($p['levels']);

		foreach ($rows as $iid => $r)
			{
			if (!isset($keyOf[$iid]))
				{
				continue;
				}

			$t      = $items[$keyOf[$iid]];
			$parent = $r['parent_id'] === null ? null : (int) $r['parent_id'];
			$level  = (int) $r['level'];

			// Strict levels (C2 Q1 A) on every row.
			if (($parent === null) !== ($level === 1) || $level < 1 || $level > $depth
				|| ($parent !== null && (!isset($rows[$parent]) || (int) $rows[$parent]['level'] !== $level - 1)))
				{
				$fault[] = 'an item\'s level';
				}

			$doneBy = ($t['done_on'] ?? null) === null ? null : $this->person($t['done_by'] ?? null);
			$who    = $this->person($t['created_by'] ?? null);

			if ($level !== (int) $t['level'] || $parent !== ($t['parent'] === null ? null : ($made[$t['parent']] ?? -1)) || (string) $r['title'] !== (string) $t['title']
				|| $r['notes'] !== $this->notes($keyOf[$iid], $t)
				|| $r['start_on'] !== self::day($t['start'] ?? null) || $r['due_on'] !== self::day($t['due'] ?? null) || $r['due_at'] !== null || (int) $r['priority'] !== 2
				|| (string) $r['created_at'] !== (string) $t['created_on'] || ($r['created_by_id'] === null ? null : (int) $r['created_by_id']) !== $who
				|| $r['deleted_at'] !== null)
				{
				$fault[] = 'an item as planned';
				}

			if ($r['completed_at'] !== ($t['done_on'] ?? null) || ($r['completed_by_id'] === null ? null : (int) $r['completed_by_id']) !== $doneBy
				|| ($r['completed_with_id'] === null ? null : (int) $r['completed_with_id']) !== ($r['completed_at'] === null ? null : $iid)
				|| $r['completed_with_project_id'] !== null)
				{
				$fault[] = 'an item\'s done mark';
				}

			$place = (string) $r['parent_id'] . '/' . $r['position'];

			if (isset($places[$place]))
				{
				$fault[] = 'two items in one place';
				}

			$places[$place] = true;
			}

		// Who each is for: exactly as planned.
		$want = [];

		foreach ($made as $k => $iid)
			{
			if (($items[$k]['assignee'] ?? null) !== null)
				{
				$want[] = $iid . ':' . $this->mustPerson($items[$k]['assignee']);
				}
			}

		$have = [];

		if ($made !== [])
			{
			$st = $this->pdo->prepare('SELECT item_id, user_id FROM item_assignees WHERE account_id = :a AND item_id IN (' . implode(',', array_map('intval', $made)) . ')');
			$st->execute(['a' => $a]);

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$have[] = (int) $r['item_id'] . ':' . (int) $r['user_id'];
				}
			}

		sort($want);
		sort($have);

		if ($want !== $have)
			{
			$fault[] = 'who the items are for';
			}

		// Item comments: each in this project, linked to its planned item here.
		$st = $this->pdo->prepare('SELECT c.id, c.body, c.author_id, c.written_by_id, c.created_at, c.deleted_at, ic.item_id, i.project_id AS item_project'
			. ' FROM comments c LEFT JOIN item_comments ic ON ic.comment_id = c.id AND ic.account_id = c.account_id'
			. ' LEFT JOIN items i ON i.id = ic.item_id WHERE c.account_id = :a AND c.project_id = :id AND c.kind = \'item\'');
		$st->execute(['a' => $a, 'id' => $id]);
		$byId = array_flip($said);
		$seen = 0;

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$seen++;
			$k = $byId[(int) $r['id']] ?? null;
			$c = $k === null ? null : $comments[$k];

			if ($c === null || $r['item_id'] === null || (int) $r['item_id'] !== ($made[$c['parent']] ?? -1) || (int) $r['item_project'] !== $id
				|| (int) $r['author_id'] !== $this->mustPerson((string) $c['created_by']) || $r['written_by_id'] !== null || $r['deleted_at'] !== null
				|| (string) $r['created_at'] !== (string) $c['created_on'] || (string) $r['body'] !== (string) $c['body'])
				{
				$fault[] = 'a comment as planned';
				}
			}

		$st = $this->pdo->prepare('SELECT COUNT(*) FROM item_comments ic JOIN items i ON i.id = ic.item_id JOIN comments c ON c.id = ic.comment_id'
			. ' WHERE ic.account_id = :a AND i.project_id = :id AND c.project_id <> i.project_id');
		$st->execute(['a' => $a, 'id' => $id]);

		if ($seen !== count($said) || (int) $st->fetchColumn() !== 0)
			{
			$fault[] = 'the number of comments, or one in another project';
			}

		if ($fault !== [])
			{
			throw new \RuntimeException('the check after writing the items of ' . $key . ' found ' . implode(', ', array_unique($fault)) . ' not as planned');
			}
		}

	// ----------------------------------------------------------- discussions

	/**
	 * The project's messages as discussions (Q7 A), oldest first, each with
	 * its opening post and then its comments, oldest first: a thread reads
	 * in the order its comments were written here. Last activity is the
	 * newest of them (the discussions page lists by it); a message whose
	 * comments were off is closed at that time, by the Owner (ProjectPier
	 * keeps no time or person for it).
	 *
	 * @param array<string, array<string, mixed>> $talks plan key => discussion
	 * @param array<string, array<string, mixed>> $posts plan key => comment on one
	 * @return array{discussions: array<string, int>, openings: array<string, int>, comments: array<string, int>, last: array<string, string>}
	 */
	private function makeDiscussions(int $projectId, array $talks, array $posts): array
		{
		$link = new CommentStore($this->pdo, $this->tenant);
		$out  = ['discussions' => [], 'openings' => [], 'comments' => [], 'last' => []];
		$on   = [];

		foreach ($posts as $k => $c)
			{
			$on[$c['parent']][$k] = $c;
			}

		uksort($talks, static fn (string $a, string $b): int => [$talks[$a]['created_on'], self::ppId($a)] <=> [$talks[$b]['created_on'], self::ppId($b)]);

		foreach ($talks as $k => $d)
			{
			$thread = $on[$k] ?? [];
			uksort($thread, static fn (string $a, string $b): int => [$thread[$a]['created_on'], self::ppId($a)] <=> [$thread[$b]['created_on'], self::ppId($b)]);
			$last = self::lastActivity($d, $thread);

			$did = $this->writer->discussion($projectId, (string) $d['title'], (string) $d['created_on'], $last, !empty($d['closed']) ? $last : null, $this->owner);
			$cid = $this->writer->comment('discussion', $projectId, (string) $d['body'] . $this->attachLines($k), $this->mustPerson((string) $d['created_by']), (string) $d['created_on']);
			$link->link('discussion_comments', 'discussion_id', $cid, 'discussion', $did);

			if (!$link->setOpening('discussions', 'opening_comment_id', $did, $cid))
				{
				throw new \RuntimeException('the opening post of ' . $k . ' could not be set');
				}

			foreach ($thread as $ck => $c)
				{
				$ccid = $this->writer->comment('discussion', $projectId, (string) $c['body'], $this->mustPerson((string) $c['created_by']), (string) $c['created_on']);
				$link->link('discussion_comments', 'discussion_id', $ccid, 'discussion', $did);
				$out['comments'][$ck] = $ccid;
				}

			$out['discussions'][$k] = $did;
			$out['openings'][$k]    = $cid;
			$out['last'][$k]        = $last;
			}

		foreach ($posts as $ck => $c)
			{
			if (!isset($out['discussions'][$c['parent']]))
				{
				throw new \RuntimeException('the discussion for ' . $ck . ' (' . $c['parent'] . ') was not made');
				}
			}

		return $out;
		}

	/**
	 * @param array<string, mixed> $d
	 * @param array<string, array<string, mixed>> $thread
	 */
	private static function lastActivity(array $d, array $thread): string
		{
		$last = (string) $d['created_on'];

		foreach ($thread as $c)
			{
			$last = max($last, (string) $c['created_on']);
			}

		return $last;
		}

	/**
	 * The row checks for discussions, read back: every discussion of the
	 * project is a planned one with its title, dates, closed state and
	 * opening post; every discussion comment of the project is the opening
	 * post or a planned comment, linked to its own discussion here, with its
	 * author, date and text. A failure fails the project.
	 *
	 * @param array<string, array<string, mixed>> $talks
	 * @param array<string, array<string, mixed>> $posts
	 * @param array{discussions: array<string, int>, openings: array<string, int>, comments: array<string, int>, last: array<string, string>} $talk
	 */
	private function checkDiscussions(string $key, int $id, array $talks, array $posts, array $talk): void
		{
		$a     = $this->tenant->accountId();
		$fault = [];
		$keyOf = array_flip($talk['discussions']);

		$st = $this->pdo->prepare('SELECT id, project_id, title, opening_comment_id, last_activity_at, comments_closed_at, comments_closed_by_id, deleted_at, created_at, updated_at'
			. ' FROM discussions WHERE account_id = :a AND project_id = :id');
		$st->execute(['a' => $a, 'id' => $id]);
		$rows = $st->fetchAll(PDO::FETCH_ASSOC);

		if (count($rows) !== count($talks) || count($talk['discussions']) !== count($talks))
			{
			$fault[] = 'the number of discussions';
			}

		foreach ($rows as $r)
			{
			$k = $keyOf[(int) $r['id']] ?? null;

			if ($k === null)
				{
				$fault[] = 'a discussion not in the plan';
				continue;
				}

			$d      = $talks[$k];
			$closed = !empty($d['closed']) ? $talk['last'][$k] : null;

			if ((string) $r['title'] !== (string) $d['title'] || (string) $r['created_at'] !== (string) $d['created_on'] || (string) $r['last_activity_at'] !== $talk['last'][$k]
				|| $r['comments_closed_at'] !== $closed || ($r['comments_closed_by_id'] === null ? null : (int) $r['comments_closed_by_id']) !== ($closed === null ? null : $this->owner)
				|| $r['deleted_at'] !== null || $r['updated_at'] !== null || (int) ($r['opening_comment_id'] ?? 0) !== $talk['openings'][$k])
				{
				$fault[] = 'a discussion as planned';
				}
			}

		// Every discussion comment here: the opening post or a planned one, on its own discussion.
		$want = [];

		foreach ($talk['openings'] as $k => $cid)
			{
			$want[$cid] = [$talk['discussions'][$k], ['body' => (string) $talks[$k]['body'] . $this->attachLines($k)] + $talks[$k]];
			}

		foreach ($talk['comments'] as $k => $cid)
			{
			$want[$cid] = [$talk['discussions'][$posts[$k]['parent']], $posts[$k]];
			}

		$st = $this->pdo->prepare('SELECT c.id, c.body, c.author_id, c.written_by_id, c.created_at, c.edited_at, c.deleted_at, dc.discussion_id, d.project_id AS d_project'
			. ' FROM comments c LEFT JOIN discussion_comments dc ON dc.comment_id = c.id AND dc.account_id = c.account_id'
			. ' LEFT JOIN discussions d ON d.id = dc.discussion_id WHERE c.account_id = :a AND c.project_id = :id AND c.kind = \'discussion\'');
		$st->execute(['a' => $a, 'id' => $id]);
		$seen = 0;

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$seen++;
			[$did, $c] = $want[(int) $r['id']] ?? [null, null];

			if ($c === null || $r['discussion_id'] === null || (int) $r['discussion_id'] !== $did || (int) $r['d_project'] !== $id
				|| (int) $r['author_id'] !== $this->mustPerson((string) $c['created_by']) || $r['written_by_id'] !== null || $r['edited_at'] !== null
				|| $r['deleted_at'] !== null || (string) $r['created_at'] !== (string) $c['created_on'] || (string) $r['body'] !== (string) $c['body'])
				{
				$fault[] = 'a discussion comment as planned';
				}
			}

		$st = $this->pdo->prepare('SELECT COUNT(*) FROM discussion_comments dc JOIN discussions d ON d.id = dc.discussion_id JOIN comments c ON c.id = dc.comment_id'
			. ' WHERE dc.account_id = :a AND d.project_id = :id AND c.project_id <> d.project_id');
		$st->execute(['a' => $a, 'id' => $id]);

		if ($seen !== count($want) || (int) $st->fetchColumn() !== 0)
			{
			$fault[] = 'the number of discussion comments, or one in another project';
			}

		if ($fault !== [])
			{
			throw new \RuntimeException('the check after writing the discussions of ' . $key . ' found ' . implode(', ', array_unique($fault)) . ' not as planned');
			}
		}

	// ------------------------------------------------------------------ tags

	/** The tag link table and its column for a thing's plan key. */
	private const TAG_LINKS = [
		'milestone'   => ['item_tags', 'item_id'],
		'nomilestone' => ['item_tags', 'item_id'],
		'tasklist'    => ['item_tags', 'item_id'],
		'task'        => ['item_tags', 'item_id'],
		'ticket'      => ['item_tags', 'item_id'],
		'message'     => ['discussion_tags', 'discussion_id'],
		'file'        => ['file_tags', 'file_id'],
		];

	/** What each tag link table holds, for the row checks' words. */
	private const TAG_WORDS = ['item_tags' => 'items', 'discussion_tags' => 'discussions', 'file_tags' => 'files'];

	/**
	 * The project's tags on the things made ($on: plan key => site id),
	 * earliest first. A tag is made once, the first time one of its links is
	 * made, as made by whoever first used the name in ProjectPier; each link
	 * by who put it on and when (TagStore::addLink()). Called once, after
	 * every thing of the project is made (items with the tickets,
	 * discussions with Links, files with the wiki's pages).
	 *
	 * @param array<string, array<string, mixed>> $tags
	 * @param array<string, array<string, mixed>> $taggings
	 * @param array<string, int> $on
	 * @return array{tags: array<string, int>, taggings: array<string, int>} plan key => tag id
	 */
	private function makeTags(int $projectId, array $tags, array $taggings, array $on): array
		{
		$store = new TagStore($this->pdo, $this->tenant);
		$out   = ['tags' => [], 'taggings' => []];

		uasort($taggings, static fn (array $x, array $y): int => [(string) $x['created_on'], (string) $x['pp']] <=> [(string) $y['created_on'], (string) $y['pp']]);

		foreach ($taggings as $k => $t)
			{
			if (!isset($on[$t['on']]))
				{
				continue;
				}

			$tk = (string) $t['parent'];

			if (!isset($tags[$tk]))
				{
				throw new \RuntimeException('the tag for ' . $k . ' is not in the plan');
				}

			if (!isset($out['tags'][$tk]))
				{
				$name = (string) $tags[$tk]['title'];
				$out['tags'][$tk] = $this->writer->tag($projectId, $name, TagName::key($name), $this->mustPerson((string) $tags[$tk]['created_by']), (string) $tags[$tk]['created_on']);
				}

			[$table, $column] = self::tagLink((string) $t['on']);
			$store->addLink($table, $column, $on[$t['on']], $out['tags'][$tk], $projectId, $this->mustPerson((string) $t['created_by']), null, (string) $t['created_on']);
			$out['taggings'][$k] = $out['tags'][$tk];
			}

		return $out;
		}

	/** @return array{0:string, 1:string} */
	private static function tagLink(string $thing): array
		{
		return self::TAG_LINKS[strtok($thing, ':')] ?? throw new \RuntimeException('no tag link for ' . $thing);
		}

	/**
	 * The row checks for tags, read back: the project's tags are exactly the
	 * ones made, each with its name, key, maker and date and no color; each
	 * link table holds exactly the planned links on this project's things,
	 * with who and when; no thing over 20 tags, no project over 200.
	 *
	 * @param array<string, array<string, mixed>> $tags
	 * @param array<string, array<string, mixed>> $taggings
	 * @param array{tags: array<string, int>, taggings: array<string, int>} $tagged
	 * @param array<string, int> $on
	 */
	private function checkTags(string $key, int $id, array $tags, array $taggings, array $tagged, array $on): void
		{
		$a     = $this->tenant->accountId();
		$fault = [];
		$keyOf = array_flip($tagged['tags']);

		$st = $this->pdo->prepare('SELECT id, name, name_key, color, created_by_id, created_at FROM tags WHERE account_id = :a AND project_id = :id');
		$st->execute(['a' => $a, 'id' => $id]);
		$rows = $st->fetchAll(PDO::FETCH_ASSOC);

		if (count($rows) !== count($tagged['tags']) || count($rows) > TagService::MAX_TAGS)
			{
			$fault[] = 'the number of tags';
			}

		foreach ($rows as $r)
			{
			$k = $keyOf[(int) $r['id']] ?? null;
			$t = $k === null ? null : $tags[$k];

			if ($t === null || (string) $r['name'] !== (string) $t['title'] || (string) $r['name_key'] !== TagName::key((string) $t['title']) || $r['color'] !== null
				|| (int) $r['created_by_id'] !== $this->mustPerson((string) $t['created_by']) || (string) $r['created_at'] !== (string) $t['created_on'])
				{
				$fault[] = 'a tag as planned';
				}
			}

		$want = [];

		foreach ($tagged['taggings'] as $k => $tagId)
			{
			$t = $taggings[$k];
			[$table] = self::tagLink((string) $t['on']);
			$want[$table][] = $on[$t['on']] . '/' . $tagId . '/' . $this->mustPerson((string) $t['created_by']) . '/' . $t['created_on'];
			}

		foreach (array_unique(array_column(self::TAG_LINKS, 1, 0)) as $table => $column)
			{
			$st = $this->pdo->prepare("SELECT `{$column}` AS thing, tag_id, added_by_id, written_by_id, added_at FROM `{$table}` WHERE account_id = :a AND project_id = :id");
			$st->execute(['a' => $a, 'id' => $id]);
			$have = [];
			$per  = [];

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$have[] = (int) $r['thing'] . '/' . (int) $r['tag_id'] . '/' . (int) $r['added_by_id'] . '/' . $r['added_at'];
				$per[(int) $r['thing']] = ($per[(int) $r['thing']] ?? 0) + 1;

				if ($r['written_by_id'] !== null)
					{
					$fault[] = 'a tag link as planned';
					}
				}

			$w = $want[$table] ?? [];
			sort($w);
			sort($have);

			if ($w !== $have || ($per !== [] && max($per) > TagService::MAX_PER_THING))
				{
				$fault[] = 'the tags on ' . self::TAG_WORDS[$table];
				}
			}

		if ($fault !== [])
			{
			throw new \RuntimeException('the check after writing the tags of ' . $key . ' found ' . implode(', ', array_unique($fault)) . ' not as planned');
			}
		}

	// --------------------------------------------------------------- helpers

	/** A ProjectPier datetime's day (the site keeps start and due days with no time). */
	private static function day(?string $at): ?string
		{
		return $at === null ? null : substr($at, 0, 10);
		}

	/** The ProjectPier id at the end of a plan key ("task:6" => 6). */
	private static function ppId(string $key): int
		{
		$at = strrpos($key, ':');

		return $at === false ? 0 : (int) substr($key, $at + 1);
		}

	/** @return list<array{name:string, plural:string}> the plan's level names with the Project set's plurals */
	private static function levels(array $names): array
		{
		$plurals = [];

		foreach ((array) Presets::levels(Presets::DEFAULT_LEVELS) as $l)
			{
			$plurals[$l['name']] = $l['plural'];
			}

		return array_map(static fn (string $n): array => ['name' => $n, 'plural' => $plurals[$n] ?? $n . 's'], $names);
		}

	private function person(?string $ref): ?int
		{
		return $ref === null ? null : ($this->people[$ref] ?? null);
		}

	private function mustPerson(string $ref): int
		{
		if (!isset($this->people[$ref]))
			{
			throw new \RuntimeException('no one here for ' . $ref);
			}

		return $this->people[$ref];
		}
	}
