<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Files\CsvWriter;

/**
 * What an --import did (E1 Part 3; Part 8a: the search list and the
 * summary): a folder storage/imports/projectpier-<UTC time>-import/ beside
 * the check it ran on, holding import.md (opening with the summary the run
 * printed, word for word: summary()), made.csv (every person, project,
 * item, discussion, comment, folder, file, version and tag made, with its
 * id here) and not-made.csv (each project not made, and why). Never served
 * by the site.
 */
final class ImportRecord
	{
	/**
	 * The run's summary, one line each, as --import prints it and import.md
	 * opens with it: who and where, people, projects (each one not made by
	 * name), items, discussions and tags, files, the search list, and what
	 * stays only in the check's report.
	 *
	 * @param array{people: array<string, int>, projects: array<string, int>, things: array<string, int>, failed: array<string, string>, made_people: int} $result
	 * @param array{things: int, rows: int, seconds: float, error: string} $search
	 * @return list<string>
	 */
	/** "1 comment", "2 comments": a count with its word (E1 Part 9b: the report read by hand said "1 comments"). */
	public static function n(int $n, string $one, string $many): string
		{
		return $n . ' ' . ($n === 1 ? $one : $many);
		}

	public static function summary(Plan $plan, array $result, array $search): array
		{
		$a = $plan->about;
		$n = self::counts($plan, $result);
		$l = [];

		$l[] = sprintf('Imported from ProjectPier %s (prefix "%s") into account %d, %s, acting as %s.', $a['source']['database'], $a['source']['prefix'],
			$a['account']['id'], $a['account']['name'], $a['owner']['name']);
		$l[] = sprintf('People: %d made as invited (invitation not sent), %d matched to someone here. Projects: %d of %d made.', $result['made_people'],
			count($plan->people) - $result['made_people'], count($result['projects']), count($plan->projects));

		foreach ($result['failed'] as $key => $why)
			{
			$l[] = 'NOT MADE: ' . $plan->projects[$key]['name'] . ' (' . $key . '): ' . $why;
			}

		$l[] = sprintf('Items: %d made (milestones, task lists, tasks; %s under "Tickets"), with %s on them.', $n['item'], self::n($n['ticket'], 'ticket', 'tickets'),
			self::n($n['item comment'], 'comment', 'comments'));
		$l[] = sprintf('Discussions: %d made (messages, and "Links" with %s), with %s on them. Tags: %d made, put on %s.', $n['discussion'],
			self::n($n['link'], 'link', 'links'), self::n($n['discussion comment'], 'comment', 'comments'), $n['tag'], self::n($n['tagging'], 'thing', 'things'));
		$l[] = sprintf('Files: %d in %s (%s), with %s and %s on them; %s.', $n['file'], self::n($n['folder'], 'folder', 'folders'),
			self::n($n['wiki page'], 'wiki page', 'wiki pages'), self::n($n['version'], 'version', 'versions'), self::n($n['file comment'], 'comment', 'comments'),
			self::n($n['attachment'], 'attachment line', 'attachment lines'));
		$l[] = $search['error'] === ''
			? sprintf('Search: the account\'s search list built again, %s read, %s (%.1f s).', self::n($search['things'], 'thing', 'things'),
				self::n($search['rows'], 'row', 'rows'), $search['seconds'])
			: sprintf('SEARCH NOT BUILT: %s. The import stands; run php bin/search-reindex.php --account=%s to build it.', $search['error'], $a['account']['slug'] ?? $a['account']['id']);
		$l[] = 'Only in the check\'s report: time records, reminders, forms, subscriptions, ProjectPier\'s log, companies and contacts.';

		return $l;
		}

	/**
	 * @param array{people: array<string, int>, projects: array<string, int>, things: array<string, int>, failed: array<string, string>, made_people: int, cleared: int} $result
	 * @param array{things: int, rows: int, seconds: float, error: string} $search
	 * @return string the folder
	 */
	public static function write(Plan $plan, array $result, CheckRecord $check, string $importsDir, string $startedAt, float $seconds, array $search): string
		{
		$stamp = gmdate('Ymd-His', (int) strtotime($startedAt . ' UTC'));
		$dir   = $importsDir . '/projectpier-' . $stamp . '-import';

		for ($n = 2; is_dir($dir); $n++)
			{
			$dir = $importsDir . '/projectpier-' . $stamp . '-import-' . $n;
			}

		if (!mkdir($dir, 0770, true) && !is_dir($dir))
			{
			throw new \RuntimeException('Cannot make ' . $dir);
			}

		$made = [];

		foreach ($plan->people as $ppId => $p)
			{
			if ($p['action'] === 'make' && isset($result['people'][$p['ref']]))
				{
				$made[] = ['person', 'users:' . $ppId, $result['people'][$p['ref']], $p['name'], $p['login'], 'invited, invitation not sent'];
				}
			}

		foreach ($result['projects'] as $key => $id)
			{
			$p      = $plan->projects[$key];
			$made[] = [!empty($p['group']) ? 'parent project (from "::")' : ($p['parent'] === null ? 'project' : 'sub-project'), $p['pp_id'] === null ? '' : 'projects:' . $p['pp_id'],
				$id, $p['name'], '', count($p['members']) . ' members' . (($p['kept_out'] ?? []) === [] ? '' : ', ' . count($p['kept_out']) . ' kept out')];
			}

		foreach ($result['things'] as $key => $id)
			{
			$t = $plan->things[$key];

			if ($t['kind'] === 'item')
				{
				$made[] = ['item, level ' . $t['level'], (string) $t['pp'], $id, $t['title'], '', trim((($t['done_on'] ?? null) !== null ? 'done' : '')
					. (($t['assignee'] ?? null) !== null ? ' for ' . ($plan->names[$t['assignee']] ?? $t['assignee']) . (!empty($t['assignee_outside']) ? ' (not a member)' : '') : ''))];
				}
			elseif ($t['kind'] === 'discussion')
				{
				$made[] = ['discussion', (string) $t['pp'], $id, $t['title'], '', !empty($t['closed']) ? 'closed (comments were off in ProjectPier)' : ''];
				}
			elseif ($t['kind'] === 'tag')
				{
				$made[] = ['tag', '', $id, $t['title'], '', ''];
				}
			elseif ($t['kind'] === 'tagging')
				{
				$made[] = ['tag put on ' . strtok((string) $t['on'], ':') . ': ' . ($plan->things[$t['on']]['title'] ?? $t['on']), (string) $t['pp'], $id, $t['title'], '', ''];
				}
			elseif ($t['kind'] === 'folder')
				{
				$made[] = ['folder', (string) $t['pp'], $id, $t['title'], '', (string) ($t['note'] ?? '')];
				}
			elseif ($t['kind'] === 'file')
				{
				$made[] = ['file', (string) $t['pp'], $id, $t['title'], '', trim((!empty($t['closed']) ? 'closed (comments were off in ProjectPier). ' : '') . (string) ($t['note'] ?? ''))];
				}
			elseif ($t['kind'] === 'version')
				{
				$made[] = ['file version ' . $t['number'], (string) $t['pp'], $id, $t['title'], '', $t['bytes'] . ' bytes, uploaded as ' . $t['uploaded']];
				}
			elseif ($t['kind'] === 'attachment')
				{
				$made[] = ['attachment line on ' . strtok((string) $t['parent'], ':') . ': ' . ($plan->things[$t['parent']]['title'] ?? $t['parent']), (string) $t['pp'], $id, $t['title'],
					'', 'links to the file'];
				}
			else
				{
				$made[] = ['comment on ' . ($plan->things[$t['parent']]['title'] ?? $t['parent']), (string) $t['pp'], $id, $t['title'], '', !empty($t['anonymous']) ? 'anonymous in ProjectPier' : ''];
				}
			}

		$n = self::counts($plan, $result);

		self::csv($dir . '/made.csv', ['what', 'from ProjectPier', 'id here', 'name', 'login', 'note'], $made);

		$failed = [];

		foreach ($result['failed'] as $key => $why)
			{
			$failed[] = [$key, $plan->projects[$key]['name'], $why];
			}

		self::csv($dir . '/not-made.csv', ['plan key', 'name', 'why'], $failed);

		$a  = $plan->about;
		$md = [];
		$md[] = '# ProjectPier import: what was done';
		$md[] = '';
		$md[] = 'Imported ' . $startedAt . ' UTC with --import, in ' . sprintf('%.1f', $seconds) . ' s, from **' . $a['source']['database'] . '** (prefix "'
			. $a['source']['prefix'] . '") into account ' . $a['account']['id'] . ', **' . $a['account']['name'] . '**, acting as its Owner ' . $a['owner']['name'] . '.';
		$md[] = '';
		$md[] = 'The check it ran on: ' . $check->dir . '/report.md (' . $check->data['checked_at'] . ' UTC). Read that report for everything left out and why.';
		$md[] = '';
		$md[] = '## Summary';
		$md[] = '';
		$md[] = 'As the run printed it:';
		$md[] = '';
		$md[] = '```text';

		foreach (self::summary($plan, $result, $search) as $line)
			{
			$md[] = $line;
			}

		$md[] = '```';
		$md[] = '';
		$md[] = '## Made';
		$md[] = '';
		$md[] = '- People: ' . $result['made_people'] . ' made as invited ' . ($result['made_people'] === 1 ? 'person' : 'people') . ' (no password, invitation not sent: when ready, send each from Access > People, on the person\'s page, with "Send again" under "Logging in"); '
			. count(array_filter($plan->people, static fn (array $p): bool => $p['action'] === 'join')) . ' matched to someone already here.';
		$md[] = '- Projects: ' . count($result['projects']) . ' of ' . count($plan->projects) . ', each with its members and roles.';
		$md[] = '- Items: ' . $n['item'] . ' (milestones, task lists and tasks, with "Without a milestone" where a project needed one; ' . self::n($n['ticket'], 'ticket', 'tickets')
			. ' under a "Tickets" item in their project, their type, priority, state and category in the notes), with '
			. self::n($n['item comment'], 'comment', 'comments') . ' on them (each ticket change is one).';
		$md[] = '- Discussions: ' . $n['discussion'] . ' (made from messages, the additional text and the milestone line in each opening post; one "Links"'
			. ' discussion in each project that had links, ' . self::n($n['link'], 'link', 'links') . ', a comment each), with ' . self::n($n['discussion comment'], 'comment', 'comments') . ' on them.';
		$md[] = '- Files: ' . $n['file'] . ' in ' . self::n($n['folder'], 'folder', 'folders') . ', with ' . self::n($n['version'], 'version', 'versions') . ' (every ProjectPier revision, in order, each checked'
			. ' as an upload is) and ' . self::n($n['file comment'], 'comment', 'comments') . ' on them; ' . self::n($n['attachment'], 'line', 'lines') . ' linking an attached file, closing its item\'s notes or'
			. ' its discussion\'s opening post. ' . $n['wiki page'] . ' of the files are wiki pages, as Markdown files in a "Wiki" folder, each revision a version.'
			. ' File versions this site would not take are in the check\'s folder, refused/.';
		$md[] = '- Tags: ' . $n['tag'] . ', put on ' . $n['tagging'] . ' ' . ($n['tagging'] === 1 ? 'thing' : 'things') . ': items (tickets too), discussions and files ("Important" on each message and file ProjectPier marked important).';
		$md[] = '- Not imported, only in the check\'s report: time records, reminders, forms, subscriptions, ProjectPier\'s log, companies and contacts.';
		$md[] = $search['error'] === ''
			? '- The search list: the account\'s whole list built again at the end (' . self::n($search['things'], 'thing', 'things') . ' read, ' . self::n($search['rows'], 'row', 'rows') . '), so'
				. ' everything imported can be searched for at once.'
			: '- The search list: NOT built (' . $search['error'] . '). Everything imported is in place but cannot be searched for until'
				. ' php bin/search-reindex.php --account=' . ($a['account']['slug'] ?? $a['account']['id']) . ' is run.';

		if ($result['failed'] !== [])
			{
			$md[] = '';
			$md[] = '## Not made';
			$md[] = '';

			foreach ($failed as [$key, $name, $why])
				{
				$md[] = '- ' . $name . ': ' . $why;
				}

			$md[] = '';
			$md[] = 'Nothing of a project that was not made was written. Put the cause right, put the projects that were made in the bin and empty it, and run --check and --import again.';
			}

		$md[] = '';
		$md[] = '## The files in this folder';
		$md[] = '';
		$md[] = '| File | Rows | What it holds |';
		$md[] = '|---|---:|---|';
		$md[] = '| made.csv | ' . count($made) . ' | every person, project, item, discussion, comment, folder, file, version and tag made, with its id here |';
		$md[] = '| not-made.csv | ' . count($failed) . ' | each project not made, and why |';

		file_put_contents($dir . '/import.md', implode("\n", $md) . "\n");

		return $dir;
		}

	/**
	 * What --import made, by kind: items, item comments, discussions,
	 * discussion comments, folders, files, file versions, file comments,
	 * attachment lines, tags, tag links; and of those, tickets, wiki pages
	 * and links.
	 *
	 * @param array{things: array<string, int>} $result
	 * @return array<string, int>
	 */
	public static function counts(Plan $plan, array $result): array
		{
		$n = ['item' => 0, 'item comment' => 0, 'discussion' => 0, 'discussion comment' => 0, 'folder' => 0, 'file' => 0, 'version' => 0, 'file comment' => 0,
			'attachment' => 0, 'tag' => 0, 'tagging' => 0, 'ticket' => 0, 'wiki page' => 0, 'link' => 0];

		foreach (array_keys($result['things']) as $key)
			{
			$t = $plan->things[$key];
			$k = $t['kind'] === 'comment' ? match ($plan->things[$t['parent']]['kind'] ?? '') { 'discussion' => 'discussion comment', 'file' => 'file comment', default => 'item comment' } : $t['kind'];

			if (isset($n[$k]))
				{
				$n[$k]++;
				}

			// Part 7's things, also counted within the kinds above.
			foreach (['ticket:' => 'ticket', 'wikipage:' => 'wiki page', 'link:' => 'link'] as $start => $what)
				{
				if (str_starts_with($key, $start))
					{
					$n[$what]++;
					}
				}
			}

		return $n;
		}

	/** @param list<string> $head @param list<list<mixed>> $rows */
	private static function csv(string $path, array $head, array $rows): void
		{
		$h = fopen($path, 'wb');

		if ($h === false)
			{
			throw new \RuntimeException('Cannot write ' . $path);
			}

		fwrite($h, CsvWriter::BOM . CsvWriter::line($head));

		foreach ($rows as $r)
			{
			fwrite($h, CsvWriter::line($r));
			}

		fclose($h);
		}
	}
