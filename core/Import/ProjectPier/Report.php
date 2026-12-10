<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Files\CsvWriter;

/**
 * The trial run's report (E1 Part 2, Q2 A): one Markdown file and a folder of
 * CSV files, in storage/imports/projectpier-<UTC time>/, never served by the
 * site. Says what an import would make, what it would leave out and why,
 * and every row that needs a look. Also writes check.json, the record
 * --import looks for (a check of the same database, for the same account,
 * within the day).
 *
 * The CSVs go through CsvWriter (a UTF-8 BOM, and a cell a spreadsheet would
 * run as a formula is guarded), since their text comes from ProjectPier.
 */
final class Report
	{
	/** The CSVs and what each holds, in the order report.md lists them. */
	public const FILES = [
		'people.csv'         => 'every ProjectPier user: matched to someone here by email, or made as an invited person (invitation not sent)',
		'roles.csv'          => 'every project membership: the person\'s ProjectPier permissions and the role they would get',
		'made.csv'           => 'every project, item, discussion, comment, folder, file, version and tag that would be made, and from which row',
		'left-out.csv'       => 'rows that would not be imported, and why',
		'orphans.csv'        => 'rows pointing at something that is not in the database (what was done with each)',
		'dates.csv'          => 'dates that are missing or cannot be real, and what was done with each',
		'private.csv'        => 'things ProjectPier marked private: imported like everything else (private marks are not kept)',
		'text.csv'           => 'text that was not UTF-8, and how it was read',
		'shortened.csv'      => 'names, titles and text cut to this site\'s limits',
		'refused.csv'        => 'file versions this site\'s upload checks would refuse, and why; each one\'s content is kept in the folder refused/ beside this file',
		'companies.csv'      => 'ProjectPier\'s companies (this site has no companies)',
		'contacts.csv'       => 'ProjectPier\'s contacts, with and without a login',
		'log.csv'            => 'ProjectPier\'s activity log (not imported: the site\'s log records only what is done here)',
		'time.csv'           => 'time records (no module here holds them)',
		'reminders.csv'      => 'reminder settings',
		'forms.csv'          => 'forms',
		'subscriptions.csv'  => 'subscriptions to messages and tickets (this site follows whole projects)',
		'pinned.csv'         => 'text pinned to project pages',
		'chat-addresses.csv' => 'people\'s chat addresses',
		];

	private const KIND_WORDS = [
		'project'         => 'projects',
		'sub-project'     => 'sub-projects',
		'group project'   => 'parent projects made from names with "::"',
		'item'            => 'items (milestones, task lists, tasks, tickets)',
		'discussion'      => 'discussions',
		'comment'         => 'comments',
		'folder'          => 'folders',
		'file'            => 'files',
		'version'         => 'file versions',
		'tag'             => 'tags',
		'tagging'         => 'tags put on things',
		'attachment'      => 'attachment lines (a link to the file, closing a discussion\'s opening comment or an item\'s notes)',
		];

	/**
	 * Writes the report into a new folder under $importsDir.
	 *
	 * @return string the folder
	 */
	public static function write(Plan $plan, Source $src, string $importsDir): string
		{
		if (!is_dir($importsDir) && !mkdir($importsDir, 0770, true) && !is_dir($importsDir))
			{
			throw new \RuntimeException('Cannot make ' . $importsDir);
			}

		$stamp = gmdate('Ymd-His', (int) strtotime($plan->about['checked_at'] . ' UTC'));
		$dir   = $importsDir . '/projectpier-' . $stamp;

		for ($n = 2; is_dir($dir); $n++)
			{
			$dir = $importsDir . '/projectpier-' . $stamp . '-' . $n;
			}

		if (!mkdir($dir, 0770))
			{
			throw new \RuntimeException('Cannot make ' . $dir);
			}

		$r     = new self($plan, $src);
		$rows  = [];

		foreach (self::FILES as $file => $what)
			{
			$rows[$file] = $file === 'log.csv' ? $r->writeLog($dir . '/' . $file) : $r->writeCsv($dir . '/' . $file, $r->table($file));
			}

		$r->keepRefused($dir . '/refused');
		file_put_contents($dir . '/report.md', $r->markdown($rows, $dir));
		file_put_contents($dir . '/check.json', json_encode([
			'format'      => 1,
			'checked_at'  => $plan->about['checked_at'],
			'source'      => $src->identity(),
			'account'     => $plan->about['account']['id'],
			'fingerprint' => $src->fingerprint(),
			'stops'       => $plan->stops,
			'made'        => $plan->madeCounts(),
			'people'      => self::peopleCounts($plan),
			'me'          => (string) ($plan->about['me'] ?? ''),
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

		return $dir;
		}

	private function __construct(private readonly Plan $plan, private readonly Source $src)
		{
		}

	/**
	 * Q11 A: a refused file goes into the report's folder with the reason:
	 * each refused version's content, under refused/, named by its file and
	 * revision so nothing is lost (never served by the site: storage/).
	 */
	private function keepRefused(string $dir): void
		{
		if ($this->plan->refused === [])
			{
			return;
			}

		if (!is_dir($dir) && !mkdir($dir, 0770) && !is_dir($dir))
			{
			throw new \RuntimeException('Cannot make ' . $dir);
			}

		foreach ($this->plan->refused as $x)
			{
			$bytes = $this->src->content($x['repository']);

			if ($bytes !== null && file_put_contents($dir . '/' . self::refusedName($x), $bytes) !== strlen($bytes))
				{
				throw new \RuntimeException('Cannot write ' . $dir . '/' . self::refusedName($x));
				}
			}
		}

	/** "7-1-script.php": file 7, revision 1, the name it had (no folders, nothing that is not a plain file name). */
	private static function refusedName(array $x): string
		{
		$name = (string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string) $x['name']);

		return $x['file'] . '-' . $x['number'] . '-' . ltrim($name, '.');
		}

	/**
	 * How many ProjectPier users would join as someone here and how many
	 * would be made: --import compares it with its own plan, since the
	 * site's people can change after the check (Part 3).
	 *
	 * @return array{join:int, make:int}
	 */
	public static function peopleCounts(Plan $plan): array
		{
		$out = ['join' => 0, 'make' => 0];

		foreach ($plan->people as $p)
			{
			$out[$p['action']]++;
			}

		return $out;
		}

	/**
	 * Who the person running the import is (decisions item 1 A, 12-07): with
	 * --me, the ProjectPier user who becomes the Owner; without it, whether
	 * any ProjectPier user matched the Owner, and how to be one.
	 */
	public static function meLine(Plan $plan): string
		{
		$me = (string) ($plan->about['me'] ?? '');

		foreach ($plan->people as $x)
			{
			if (!empty($x['me']))
				{
				return 'You: with --me=' . $me . ', ProjectPier user ' . $x['pp_login'] . ' (' . $x['name'] . ') is you here, #' . $x['site_id'] . ' ' . $x['site_name']
					. ', the account\'s first Owner: their memberships, roles and everything they wrote are yours, and no second person is made for them.';
				}
			}

		if ($me !== '')
			{
			return 'You: --me=' . $me . ' names no ProjectPier user (see what stops the import).';
			}

		$ownerId = (int) ($plan->about['me_owner_id'] ?? 0);

		foreach ($plan->people as $x)
			{
			if ($x['action'] === 'join' && (int) $x['site_id'] === $ownerId && $ownerId > 0)
				{
				return 'You: ProjectPier user ' . $x['pp_login'] . ' matched you, the account\'s first Owner, by email: you join the projects they were in.';
				}
			}

		return 'You: no ProjectPier user is you here, so you join no imported project (each opens on "You have not joined this project", with Join). If one of'
			. ' ProjectPier\'s users is you, run --check and --import with --me=<their ProjectPier login>: you then take their place.';
		}

	// ------------------------------------------------------------- the CSVs

	/** @return array{0:list<string>, 1:list<list<mixed>>} header, rows */
	private function table(string $file): array
		{
		$p = $this->plan;

		switch ($file)
			{
			case 'people.csv':
				$out = [];

				foreach ($p->people as $x)
					{
					$out[] = [$x['pp_id'], $x['pp_login'], $x['email'], $x['name'], $x['company'], $x['admin'] ? 'yes' : 'no', $x['owner_staff'] ? 'yes' : 'no',
						$x['action'] === 'join' ? (!empty($x['me']) ? 'you (--me): #' : 'matched to #') . $x['site_id'] . ' ' . $x['site_name'] : 'made, invited (invitation not sent)',
						$x['login'], $x['contact'], $x['action'] === 'join' ? '(as they are)' : ($x['site_role'] === 'admin' ? 'Admin' : 'Member'),
						$x['pp_timezone'], $x['zone'], implode('; ', $x['notes'])];
					}

				return [['ProjectPier id', 'ProjectPier login', 'email', 'name', 'company', 'ProjectPier administrator', 'owner company',
					'becomes', 'login here', 'contact address', 'site role', 'ProjectPier time zone (hours)', 'time zone here', 'notes'], $out];

			case 'roles.csv':
				return [['project', 'person', 'ProjectPier permissions', 'role here'],
					array_map(static fn (array $x): array => [$x['project'], $x['person'], $x['permissions'], $x['role']], $p->roles)];

			case 'made.csv':
				$out = [];

				foreach ($p->projects as $x)
					{
					$out[] = [!empty($x['group']) ? 'parent project (from "::")' : ($x['parent'] === null ? 'project' : 'sub-project'), $x['pp_id'] === null ? '' : 'projects:' . $x['pp_id'],
						$x['parent'] === null ? '' : $this->path($x['parent']), '', $x['name'], $x['done_on'] === null ? '' : 'done', $this->clip((string) $x['description']),
						$x['created_on'], $this->who($x['created_by']), $x['done_on'] ?? '',
						implode(', ', array_map(fn (string $ref, string $role): string => $this->who($ref) . ' ' . ucfirst($role), array_keys($x['members']), $x['members']))];
					}

				foreach ($p->things as $x)
					{
					$under = $x['parent'] !== null && isset($p->things[$x['parent']]) ? $p->things[$x['parent']]['title'] : '';
					$text  = (string) ($x['notes'] ?? $x['body'] ?? $x['description'] ?? $x['note'] ?? '');

					if ($x['kind'] === 'tagging')
						{
						$under = $p->things[$x['on']]['title'] ?? '';
						}
					elseif ($x['kind'] === 'attachment')
						{
						$text = 'links to ' . $p->things[$x['file']]['title'];
						}
					elseif ($x['kind'] === 'version')
						{
						$text = $x['bytes'] . ' bytes' . ($x['comment'] !== '' ? '; ' . $x['comment'] : '');
						}
					elseif ($x['kind'] === 'file' || $x['kind'] === 'folder')
						{
						$text = trim((string) ($x['note'] ?? '') . (($x['note'] ?? '') !== '' && ($x['description'] ?? '') !== '' ? '. ' : '') . (string) ($x['description'] ?? ''));
						}

					$out[] = [$x['kind'] === 'item' ? 'item, level ' . $x['level'] : $x['kind'], (string) $x['pp'], $this->path($x['project']), $under, $x['title'],
						($x['kind'] === 'discussion' || $x['kind'] === 'file') && !empty($x['closed']) ? 'closed for comments' : '', $this->clip($text), (string) ($x['created_on'] ?? ''),
						$this->who($x['created_by'] ?? null), (string) ($x['done_on'] ?? ''),
						$x['kind'] === 'item' && ($x['assignee'] ?? null) !== null ? 'for ' . $this->who($x['assignee']) . (!empty($x['assignee_outside']) ? ' (not a member)' : '') : ''];
					}

				return [['what', 'ProjectPier row', 'in project', 'under', 'name or title', 'state', 'text (first 200 characters)', 'made on (UTC)', 'made by',
					'done on (UTC)', 'people'], $out];

			case 'left-out.csv':
				return [['ProjectPier table', 'id', 'what', 'why'], array_map('array_values', $p->leftOut)];

			case 'orphans.csv':
				return [['ProjectPier table', 'id', 'what', 'points at'], array_map('array_values', $p->orphans)];

			case 'dates.csv':
				return [['ProjectPier table', 'id', 'column', 'value', 'what was done'], array_map('array_values', $p->badDates)];

			case 'private.csv':
				return [['ProjectPier table', 'id', 'project', 'what was marked private'], array_map(static fn (array $x): array => [$x['table'], $x['id'], $x['project'], $x['what']], $p->private)];

			case 'text.csv':
				return [['ProjectPier table', 'id', 'column', 'what was done'], array_map('array_values', $p->text)];

			case 'shortened.csv':
				return [['ProjectPier table', 'id', 'column', 'characters', 'now'], array_map('array_values', $p->shortened)];

			case 'refused.csv':
				return [['ProjectPier table', 'id', 'project', 'file', 'revision', 'bytes', 'why', 'kept in this folder as'],
					array_map(static fn (array $x): array => [$x['table'], $x['id'], $x['project'], $x['name'], $x['number'], $x['bytes'], $x['why'], 'refused/' . self::refusedName($x)], $p->refused)];

			default:
				$key  = substr($file, 0, -4);
				$rows = $p->reportOnly[$key] ?? [];
				$head = [];

				foreach ($rows as $r)
					{
					foreach (array_keys($r) as $c)
						{
						$head[$c] = true;
						}
					}

				$head = array_keys($head);
				$out  = [];

				foreach ($rows as $r)
					{
					$line = [];

					foreach ($head as $c)
						{
						$line[] = isset($r[$c]) ? (is_scalar($r[$c]) ? (string) $r[$c] : json_encode($r[$c])) : '';
						}

					$out[] = $line;
					}

				return [$head === [] ? ['(none)'] : array_map('strval', $head), $out];
			}
		}

	/** @param array{0:list<string>, 1:list<list<mixed>>} $t */
	private function writeCsv(string $path, array $t): int
		{
		$h = fopen($path, 'wb');

		if ($h === false)
			{
			throw new \RuntimeException('Cannot write ' . $path);
			}

		fwrite($h, CsvWriter::BOM . CsvWriter::line($t[0]));

		foreach ($t[1] as $row)
			{
			fwrite($h, CsvWriter::line(array_map(static fn (mixed $c): mixed => is_int($c) || $c === null ? $c : (string) $c, $row)));
			}

		fclose($h);

		return count($t[1]);
		}

	/** ProjectPier's log, a row at a time (it can be long). */
	private function writeLog(string $path): int
		{
		$h = fopen($path, 'wb');

		if ($h === false)
			{
			throw new \RuntimeException('Cannot write ' . $path);
			}

		$projects = [];

		foreach ($this->plan->projects as $x)
			{
			if ($x['pp_id'] !== null)
				{
				$projects[(int) $x['pp_id']] = $x['name'];
				}
			}

		fwrite($h, CsvWriter::BOM . CsvWriter::line(['id', 'when (UTC)', 'project', 'what', 'kind of thing', 'its id', 'action', 'by', 'private']));
		$n = 0;

		$this->src->each('application_logs', function (array $r) use ($h, $projects, &$n): void
			{
			$u = (int) ($r['taken_by_id'] ?? $r['created_by_id'] ?? 0);
			$p = (int) ($r['project_id'] ?? 0);
			fwrite($h, CsvWriter::line([(string) $r['id'], (string) ($r['created_on'] ?? ''), $p === 0 ? '' : ($projects[$p] ?? 'project ' . $p),
				(string) ($r['object_name'] ?? ''), (string) ($r['rel_object_manager'] ?? ''), (string) ($r['rel_object_id'] ?? ''), (string) ($r['action'] ?? ''),
				$u === 0 ? '' : ($this->plan->people[$u]['name'] ?? 'user ' . $u), (int) ($r['is_private'] ?? 0) === 1 ? 'yes' : 'no']));
			$n++;
			});

		fclose($h);

		return $n;
		}

	// ------------------------------------------------------------ report.md

	/** @param array<string, int> $rows file => rows written */
	private function markdown(array $rows, string $dir): string
		{
		$p   = $this->plan;
		$a   = $p->about;
		$src = $a['source'];
		$md  = [];

		$md[] = '# ProjectPier import: trial run';
		$md[] = '';
		$md[] = 'Checked ' . $a['checked_at'] . ' UTC with --check. **Nothing was written to the site.** This folder is the whole report: ' . $dir;
		$md[] = '';
		$md[] = '## From and to';
		$md[] = '';
		$md[] = '- ProjectPier database: **' . $src['database'] . '** on ' . $src['host'] . ':' . $src['port'] . ', table prefix "' . $src['prefix'] . '".';
		$md[] = '- Its version: ' . $a['version'] . '. Plugins with tables: ' . ($a['plugins'] === [] ? 'none' : implode(', ', $this->pluginNames($a['plugins']))) . '.';
		$md[] = '- Its files: ' . ($a['storage'] === 'fs' ? 'on disk; read from the upload folder ' . ($a['upload'] ?? '(none given)') : 'inside the database (file_repo)') . '.';
		$md[] = '- Its text: ' . $this->charsetWords($a['charsets']) . ($p->text === [] ? '' : ' ' . ImportRecord::n(count($p->text), 'value was', 'values were') . ' not UTF-8 (text.csv).');

		if ($a['missing'] !== [])
			{
			$md[] = '- Columns this older database lacks (read as empty): ' . implode(', ', $a['missing']) . '.';
			}

		$md[] = '- The owner company: ' . ($a['owner_company'] === null ? 'none' : $a['owner_company']['name']) . '.';
		$md[] = '- Into: account ' . $a['account']['id'] . ', **' . $a['account']['name'] . '** (' . $a['account']['slug'] . '). The import acts as its Owner '
			. $a['owner']['name'] . ' (' . $a['owner']['login'] . '): anonymous comments, and anything whose writer is gone, are written in that name.';
		$md[] = '';
		$md[] = '## Can the import go ahead?';
		$md[] = '';

		if ($p->stops === [])
			{
			$md[] = 'Yes. Nothing stops it. Read "Needs a look" first; --import runs only within a day of this check, and only if the database has not changed since.';
			}
		else
			{
			$md[] = '**No.** Put these right, then run --check again:';
			$md[] = '';

			foreach ($p->stops as $s)
				{
				$md[] = '- ' . $s;
				}
			}

		$md[] = '';
		$md[] = '## Needs a look';
		$md[] = '';
		$look = $p->attention;

		// E1 Part 9b: refused.csv's rows are file versions ("3 rows file versions" read wrong).
		foreach ([['left-out.csv', 'row', 'rows', 'left out (why for each)'], ['orphans.csv', 'row', 'rows', 'pointing at something that is not there'],
			['dates.csv', 'row', 'rows', 'with missing or impossible dates'],
			['shortened.csv', 'row', 'rows', 'cut to this site\'s limits'], ['text.csv', 'row', 'rows', 'not UTF-8'],
			['refused.csv', 'file version', 'file versions', 'this site would refuse (their content kept in refused/)']] as [$f, $one, $many, $words])
			{
			if (($rows[$f] ?? 0) > 0)
				{
				$look[] = ImportRecord::n($rows[$f], $one, $many) . ' ' . $words . ': ' . $f . '.';
				}
			}

		if ($look === [])
			{
			$md[] = 'Nothing.';
			}

		foreach ($look as $l)
			{
			$md[] = '- ' . $l;
			}

		$md[] = '';
		$md[] = '## What would be made';
		$md[] = '';
		$md[] = '| What | How many |';
		$md[] = '|---|---:|';

		foreach ($p->madeCounts() as $kind => $n)
			{
			$md[] = '| ' . (self::KIND_WORDS[$kind] ?? $kind) . ' | ' . $n . ' |';
			}

		$joins = count(array_filter($p->people, static fn (array $x): bool => $x['action'] === 'join'));
		$mine  = count(array_filter($p->people, static fn (array $x): bool => !empty($x['me'])));
		$md[] = '';
		$md[] = 'People: ' . count($p->people) . ' ProjectPier ' . (count($p->people) === 1 ? 'user' : 'users') . '. ' . ($mine > 0 ? '1 is you (--me, below); ' : '') . ($joins - $mine) . ' matched by email to someone already here (joining'
			. ' the account as they are); ' . (count($p->people) - $joins) . ' made as invited ' . (count($p->people) - $joins === 1 ? 'person' : 'people') . ' with no password, the invitation not sent: when ready, send each from'
			. ' Access > People, on the person\'s page, with "Send again" under "Logging in" (someone with no address gets a password set there instead). Until then they cannot log in; their names still show on what they wrote. ProjectPier\'s passwords cannot be carried over.';
		$md[] = '';
		$md[] = self::meLine($p);
		$md[] = '';
		$md[] = 'Members: each project gets exactly its ProjectPier members, with a role from their permissions (roles.csv). Here a sub-project also takes in its'
			. ' parent\'s members, so anyone in the parent who was not in the sub-project in ProjectPier is kept out of it, as "Remove" on its Members tab does'
			. ' (roles.csv, "Kept out").';
		$md[] = '';
		$md[] = 'Projects: each keeps its levels as items: "Milestone, Task list, Task", or "Task list, Task" in a project with no milestones; task lists with no milestone go'
			. ' under an item "Without a milestone". A name with "::" is a path: "Fiction::Sci Fi::The Talisman" becomes the project The Talisman inside Sci Fi inside'
			. ' Fiction, the parent projects made once each with no members of their own. ProjectPier\'s private marks are not kept: what was marked private is'
			. ' imported like everything else (' . count($p->private) . ' ' . (count($p->private) === 1 ? 'thing' : 'things') . ', private.csv). Messages become discussions; tickets become items under "Tickets"; wiki pages become Markdown files in a "Wiki" folder;'
			. ' links become one discussion, "Links".';
		$md[] = '';
		$md[] = '## The files in this folder';
		$md[] = '';
		$md[] = '| File | Rows | What it holds |';
		$md[] = '|---|---:|---|';

		foreach (self::FILES as $f => $what)
			{
			$md[] = '| ' . $f . ' | ' . ($rows[$f] ?? 0) . ' | ' . $what . ' |';
			}

		$md[] = '| check.json | | the record --import looks for: which database, which account, when, and the database\'s row counts |';
		$md[] = '';
		$md[] = 'The CSVs open in any spreadsheet. They hold people\'s names and emails and private text from ProjectPier: keep this folder as private as the database.';
		$md[] = '';
		$md[] = '## ProjectPier rows read';
		$md[] = '';
		$md[] = '| Table | Rows |';
		$md[] = '|---|---:|';

		foreach ($p->read as $t => $n)
			{
			$md[] = '| ' . $src['prefix'] . $t . ' | ' . $n . ' |';
			}

		return implode("\n", $md) . "\n";
		}

	// --------------------------------------------------------------- helpers

	/** A project's names from the top, "Fiction / Sci Fi / The Talisman". */
	private function path(string $key): string
		{
		$names = [];
		$seen  = [];

		while ($key !== null && isset($this->plan->projects[$key]) && !isset($seen[$key]))
			{
			$seen[$key] = true;
			array_unshift($names, $this->plan->projects[$key]['name']);
			$key = $this->plan->projects[$key]['parent'];
			}

		return implode(' / ', $names);
		}

	private function who(?string $ref): string
		{
		return $ref === null ? '' : ($this->plan->names[$ref] ?? $ref);
		}

	private function clip(string $text): string
		{
		$t = trim((string) preg_replace('/\s+/u', ' ', $text));

		return mb_strlen($t, 'UTF-8') > 200 ? mb_substr($t, 0, 197, 'UTF-8') . '...' : $t;
		}

	/** @param array<string, int> $charsets */
	private function charsetWords(array $charsets): string
		{
		$parts = [];

		foreach ($charsets as $cs => $n)
			{
			$parts[] = $n . ' ' . ($n === 1 ? 'table' : 'tables') . ' in ' . ($cs === 'utf8mb3' ? 'utf8' : $cs);
			}

		$line = implode(', ', $parts) . '.';

		if (isset($charsets['latin1']))
			{
			$line .= ' Text in latin1 tables was read as the bytes stored (old ProjectPier sites stored UTF-8 there).';
			}

		return $line;
		}

	/** @param list<string> $tables @return list<string> */
	private function pluginNames(array $tables): array
		{
		$names = ['project_files' => 'Files', 'project_tickets' => 'Tickets', 'project_times' => 'Time', 'wiki_pages' => 'Wiki', 'project_links' => 'Links',
			'reminders' => 'Reminders', 'project_forms' => 'Form', 'tags' => 'Tags'];
		$out   = [];

		foreach ($tables as $t)
			{
			if (isset($names[$t]))
				{
				$out[] = $names[$t];
				}
			}

		return $out;
		}
	}
