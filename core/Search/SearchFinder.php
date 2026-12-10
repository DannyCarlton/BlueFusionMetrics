<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use PDO;

/**
 * Finds and ranks what matches a search (C7-BUILDPLAN.md section 6), in
 * the database, for one account, inside a scope the caller has already
 * worked out from the searcher's permissions (SearchService). It decides
 * nothing about who may see what: a doc is a candidate only when its
 * project and its "needs" are in the scope it is given.
 *
 * The finding query:
 *   1. per typed word, this account's rows of search_words (the key leads
 *      with account and word, so each is one range read; a word of 3
 *      letters or more is a starts-with LIKE on the key). With two or more
 *      words, the least common one is read first when it has at most
 *      RAREST_ROWS rows, and the others are looked up only in its docs
 *      (P-8 A): the same docs, without reading every row of a common word;
 *   2. per doc, only those holding every typed word (P-1 A: each piece on
 *      its own), with how many of the words are in its title and how often
 *      they occur (each word's count capped at USES_CAP, so a long comment
 *      repeating a word cannot win on repetition alone);
 *   3. the doc not in the bin, in the scope, and within the filters;
 *   4. grouped by the thing it is shown as (Q9 A);
 *   5. ranked (Q8 A): a thing whose own title holds every word first; then
 *      how many words its own title holds; then how often they occur;
 *      then newer first. "Newest first" ranks by the newest change only.
 * Counting stops at COUNT_CAP + 1. The page and the count come from one
 * query (P-8 A): the ranked list is read up to COUNT_CAP + 1 things and
 * the page is cut from it here, since no page lies past COUNT_CAP.
 *
 * Quoted phrases: the query finds docs holding all the words; their stored
 * text is then checked in PHP, in rank order, up to PHRASE_CANDIDATES docs;
 * the groups are then ranked by the same rules, in PHP. Past that many
 * candidates, more() is true and the count says "more than".
 *
 * Every query names the account. Words and permission names reach SQL only
 * as bound values; numbers built into SQL are this class's own.
 *
 * Machinery: never on Deps. Holds the raw connection and answers without
 * asking who is searching.
 */
final class SearchFinder
	{
	public const PAGE              = 20;
	public const COUNT_CAP         = 500;
	public const PHRASE_CANDIDATES = 2000;
	public const COMMENTS_SHOWN    = 3;

	/** A word's count in one piece counts at most this much in the rank. */
	public const USES_CAP = 5;

	/**
	 * The least common typed word leads (P-8 A) when it has at most this
	 * many rows. Past it, looking the other words up doc by doc costs more
	 * than reading their rows in one range.
	 */
	public const RAREST_ROWS = 2000;

	/** Tag link tables, as migration 0011 (c7-selftest checks TagKinds agrees). */
	public const TAG_LINKS = [
		'item'       => ['item_tags', 'item_id'],
		'discussion' => ['discussion_tags', 'discussion_id'],
		'file'       => ['file_tags', 'file_id'],
		];

	private const IN_CHUNK = 200;

	/**
	 * @param int $rarestRows RAREST_ROWS; 0 never leads with the rarest word
	 *                        (c7-selftest compares the two ways)
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly SearchKinds $kinds,
		private readonly int $rarestRows = self::RAREST_ROWS,
	)
		{
		}

	public function kinds(): SearchKinds
		{
		return $this->kinds;
		}

	/**
	 * These things as their own tables hold them now, checked
	 * (SearchIndexer::checked: needs as stored). For the last check before
	 * showing. A thing gone, or whose reader cannot read it, is left out.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{groupKind:string, groupId:int, projectId:int, needs:string, authorId:?int, title:string, titleWords:bool, text:string, done:bool, inBin:bool, changedAt:string}>
	 */
	public function fresh(int $accountId, string $kind, array $ids): array
		{
		if (!$this->kinds->has($kind) || $ids === [])
			{
			return [];
			}

		$out = [];

		foreach ($this->kinds->read($kind, $this->pdo, $accountId, array_values(array_unique(array_map('intval', $ids)))) as $id => $doc)
			{
			$out[(int) $id] = SearchIndexer::checked($kind, (int) $id, $doc);
			}

		return $out;
		}

	/**
	 * Where these things open (SearchKinds::places).
	 *
	 * @param list<int> $ids
	 * @return array<int, array{url:string, under:?string}>
	 */
	public function places(int $accountId, string $kind, array $ids): array
		{
		return $this->kinds->has($kind) ? $this->kinds->places($kind, $this->pdo, $accountId, array_values(array_unique(array_map('intval', $ids)))) : [];
		}

	/**
	 * One page of results. A page past the end gives the last page, and
	 * page says which page that was (item 39).
	 *
	 * @param list<array{needs:list<string>, projects:list<int>}> $scope
	 *        a doc is a candidate when, for one entry, its needs value is
	 *        one of needs and its project one of projects
	 * @param array{docKinds?:?list<string>, groupKinds?:?list<string>, person?:?int, tagKey?:?string, hideDone?:bool} $f
	 * @return array{groups:list<array{kind:string, id:int, ownDoc:?int, comments:int, commentDocs:list<int>}>, count:int, more:bool, hasNext:bool, page:int}
	 */
	public function find(int $accountId, SearchQuery $q, array $scope, array $f, int $page = 1, bool $newest = false): array
		{
		$none = ['groups' => [], 'count' => 0, 'more' => false, 'hasNext' => false, 'page' => 1];
		$page = max(1, $page);

		if ($q->isEmpty())
			{
			return $none;
			}

		$where = $this->where($accountId, $scope, $f);

		if ($where === null)
			{
			return $none;
			}

		[$matchSql, $matchArgs] = $this->matches($accountId, $q);
		$from = "FROM ({$matchSql}) m JOIN search_docs d ON d.id = m.doc_id WHERE {$where[0]}";
		$args = array_merge($matchArgs, $where[1]);
		$n    = count($q->terms);

		return $q->hasPhrases()
			? $this->findPhrases($accountId, $q, $from, $args, $n, $page, $newest)
			: $this->findGrouped($from, $args, $n, $page, $newest);
		}

	/**
	 * The stored rows of these docs, for the page's pieces (the body) and
	 * the last check before showing (kind and thing).
	 *
	 * @param list<int> $docIds
	 * @return array<int, array{id:int, kind:string, thingId:int, groupKind:string, groupId:int, projectId:int, authorId:?int, title:string, body:string, changedAt:string}>
	 */
	public function docs(int $accountId, array $docIds): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $docIds))), self::IN_CHUNK) as $chunk)
			{
			$s = $this->pdo->prepare(
				'SELECT id, kind, thing_id, group_kind, group_id, project_id, author_id, title, body, changed_at
				   FROM search_docs WHERE account_id = ? AND id IN (' . self::marks(count($chunk)) . ')'
			);
			$s->execute(array_merge([$accountId], $chunk));

			foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$out[(int) $r['id']] = [
					'id'        => (int) $r['id'],
					'kind'      => (string) $r['kind'],
					'thingId'   => (int) $r['thing_id'],
					'groupKind' => (string) $r['group_kind'],
					'groupId'   => (int) $r['group_id'],
					'projectId' => (int) $r['project_id'],
					'authorId'  => $r['author_id'] === null ? null : (int) $r['author_id'],
					'title'     => (string) $r['title'],
					'body'      => (string) $r['body'],
					'changedAt' => (string) $r['changed_at'],
					];
				}
			}

		return $out;
		}

	/**
	 * Tag names in these projects, for the Tag filter: one per name as
	 * TagName::key() compares them (the first spelling met), sorted.
	 *
	 * @param list<int> $projectIds
	 * @return list<string>
	 */
	public function tagNames(int $accountId, array $projectIds): array
		{
		$byKey = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $projectIds))), self::IN_CHUNK) as $chunk)
			{
			$s = $this->pdo->prepare(
				'SELECT name, name_key FROM tags WHERE account_id = ? AND project_id IN (' . self::marks(count($chunk)) . ') ORDER BY name, id LIMIT 1000'
			);
			$s->execute(array_merge([$accountId], $chunk));

			foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$byKey[(string) $r['name_key']] ??= (string) $r['name'];
				}
			}

		$names = array_values($byKey);
		usort($names, static fn (string $a, string $b): int => strcasecmp($a, $b));

		return $names;
		}

	// ============================================================ queries

	/**
	 * Step 2: per doc holding every typed word, how many are in its title
	 * (tt) and how often they occur (uses).
	 *
	 * @return array{0:string, 1:list<mixed>}
	 */
	private function matches(int $accountId, SearchQuery $q): array
		{
		$terms = $q->terms;
		$lead  = count($terms) > 1 ? $this->rarest($accountId, $terms) : null;
		$cap   = self::USES_CAP;
		$parts = [];
		$args  = [];

		foreach ($terms as $i => $t)
			{
			[$cond, $pat] = self::cond($t, 'word');

			if ($lead === null || $i === $lead)
				{
				$parts[] = "SELECT doc_id, MAX(in_title) AS in_title, LEAST(SUM(uses), {$cap}) AS u"
					. " FROM search_words WHERE account_id = ? AND {$cond} GROUP BY doc_id";
				array_push($args, $accountId, $pat);

				continue;
				}

			// Only in the leading word's docs: r first, then each doc's own
			// rows through the doc_id index (STRAIGHT_JOIN keeps that order).
			[$lc, $lp] = self::cond($terms[$lead], 'word');
			[$oc, $op] = self::cond($t, 'o.word');
			$parts[]   = "SELECT o.doc_id, MAX(o.in_title) AS in_title, LEAST(SUM(o.uses), {$cap}) AS u"
				. " FROM (SELECT DISTINCT doc_id FROM search_words WHERE account_id = ? AND {$lc}) r"
				. " STRAIGHT_JOIN search_words o ON o.doc_id = r.doc_id AND o.account_id = ? AND {$oc}"
				. ' GROUP BY o.doc_id';
			array_push($args, $accountId, $lp, $accountId, $op);
			}

		$sql = 'SELECT doc_id, SUM(in_title) AS tt, SUM(u) AS uses FROM (' . implode(' UNION ALL ', $parts) . ') t'
			. ' GROUP BY doc_id HAVING COUNT(*) = ' . count($terms);

		return [$sql, $args];
		}

	/**
	 * Which typed word leads (P-8 A): the one with the fewest rows in this
	 * account, counting each no further than RAREST_ROWS + 1. Null when
	 * even the least common has more (every word is common: one range read
	 * per word is then quicker), or when leading is switched off.
	 *
	 * @param list<array{word:string, prefix:bool}> $terms
	 */
	private function rarest(int $accountId, array $terms): ?int
		{
		if ($this->rarestRows <= 0)
			{
			return null;
			}

		$best   = null;
		$fewest = PHP_INT_MAX;

		foreach ($terms as $i => $t)
			{
			[$cond, $pat] = self::cond($t, 'word');
			$s = $this->pdo->prepare(
				"SELECT COUNT(*) FROM (SELECT 1 FROM search_words WHERE account_id = ? AND {$cond} LIMIT " . ($this->rarestRows + 1) . ') c'
			);
			$s->execute([$accountId, $pat]);
			$rows = (int) $s->fetchColumn();

			if ($rows < $fewest)
				{
				$best   = $i;
				$fewest = $rows;
				}

			// A word with no rows: nothing can match; it leads, and the rest is quick.
			if ($rows === 0)
				{
				break;
				}
			}

		return $fewest <= $this->rarestRows ? $best : null;
		}

	/**
	 * One typed word as a condition on $col and its bound value: equal for
	 * a whole word, a starts-with LIKE for a start (Q6 A).
	 *
	 * @param array{word:string, prefix:bool} $t
	 * @return array{0:string, 1:string}
	 */
	private static function cond(array $t, string $col): array
		{
		return $t['prefix']
			? ["{$col} LIKE ?", addcslashes($t['word'], '\\%_') . '%']
			: ["{$col} = ?", $t['word']];
		}

	/**
	 * Step 3. Null when the scope allows nothing.
	 *
	 * @param list<array{needs:list<string>, projects:list<int>}> $scope
	 * @param array<string,mixed> $f
	 * @return array{0:string, 1:list<mixed>}|null
	 */
	private function where(int $accountId, array $scope, array $f): ?array
		{
		$w    = ['d.account_id = ?', 'd.in_bin = 0'];
		$args = [$accountId];
		$or   = [];

		foreach ($scope as $s)
			{
			$needs    = array_values(array_unique(array_map('strval', $s['needs'] ?? [])));
			$projects = array_values(array_unique(array_map('intval', $s['projects'] ?? [])));

			if ($needs === [] || $projects === [])
				{
				continue;
				}

			$or[] = '(d.needs IN (' . self::marks(count($needs)) . ') AND d.project_id IN (' . self::marks(count($projects)) . '))';
			$args = array_merge($args, $needs, $projects);
			}

		if ($or === [])
			{
			return null;
			}

		$w[] = '(' . implode(' OR ', $or) . ')';

		if (!empty($f['hideDone']))
			{
			$w[] = 'd.done = 0';
			}

		foreach (['docKinds' => 'd.kind', 'groupKinds' => 'd.group_kind'] as $key => $col)
			{
			if (isset($f[$key]) && is_array($f[$key]))
				{
				if ($f[$key] === [])
					{
					return null;
					}

				$w[]  = $col . ' IN (' . self::marks(count($f[$key])) . ')';
				$args = array_merge($args, array_values(array_map('strval', $f[$key])));
				}
			}

		if (isset($f['person']) && is_int($f['person']))
			{
			$w[]    = 'd.author_id = ?';
			$args[] = $f['person'];
			}

		if (isset($f['tagKey']) && is_string($f['tagKey']) && $f['tagKey'] !== '')
			{
			$tags = [];

			foreach (self::TAG_LINKS as $kind => [$link, $col])
				{
				$tags[] = "(d.group_kind = '{$kind}' AND EXISTS (SELECT 1 FROM `{$link}` x JOIN tags tg ON tg.id = x.tag_id"
					. " WHERE x.account_id = d.account_id AND x.`{$col}` = d.group_id AND tg.name_key = ?))";
				$args[] = $f['tagKey'];
				}

			$w[] = '(' . implode(' OR ', $tags) . ')';
			}

		return [implode(' AND ', $w), $args];
		}

	/**
	 * Steps 4 and 5 in the database: no phrases.
	 *
	 * @param list<mixed> $args
	 * @return array{groups:list<array{kind:string, id:int, ownDoc:?int, comments:int, commentDocs:list<int>}>, count:int, more:bool, hasNext:bool, page:int}
	 */
	private function findGrouped(string $from, array $args, int $n, int $page, bool $newest): array
		{
		$own   = 'd.kind = d.group_kind AND d.thing_id = d.group_id';
		$order = $newest
			? 'changed DESC, gk, gid DESC'
			: 'own_all DESC, own_tt DESC, uses DESC, changed DESC, gk, gid DESC';

		$s = $this->pdo->prepare(
			"SELECT d.group_kind AS gk, d.group_id AS gid,
			        MAX(CASE WHEN {$own} THEN d.id END) AS own_doc,
			        MAX(CASE WHEN {$own} AND m.tt = {$n} THEN 1 ELSE 0 END) AS own_all,
			        MAX(CASE WHEN {$own} THEN m.tt ELSE 0 END) AS own_tt,
			        MAX(m.uses) AS uses,
			        MAX(d.changed_at) AS changed,
			        SUM(CASE WHEN d.kind = 'comment' THEN 1 ELSE 0 END) AS comments,
			        SUBSTRING_INDEX(GROUP_CONCAT(CASE WHEN d.kind = 'comment' THEN d.id END
			            ORDER BY m.tt DESC, m.uses DESC, d.changed_at DESC, d.id DESC SEPARATOR ','), ',', " . self::COMMENTS_SHOWN . ") AS top
			   {$from}
			  GROUP BY d.group_kind, d.group_id
			  ORDER BY {$order}
			  LIMIT " . (self::COUNT_CAP + 1)
		);
		$s->execute($args);
		$rows = $s->fetchAll(PDO::FETCH_ASSOC);

		// The count and the page from the same rows (P-8 A). A page past the
		// end gives the last page (an old bookmark, a typed page; item 39).
		$count  = count($rows);
		$page   = min($page, self::lastPage($count));
		$groups = [];

		foreach (array_slice($rows, ($page - 1) * self::PAGE, self::PAGE) as $r)
			{
			$groups[] = [
				'kind'        => (string) $r['gk'],
				'id'          => (int) $r['gid'],
				'ownDoc'      => $r['own_doc'] === null ? null : (int) $r['own_doc'],
				'comments'    => (int) $r['comments'],
				'commentDocs' => $r['top'] === null || $r['top'] === '' ? [] : array_map('intval', explode(',', (string) $r['top'])),
				];
			}

		return [
			'groups'  => $groups,
			'count'   => min($count, self::COUNT_CAP),
			'more'    => $count > self::COUNT_CAP,
			'hasNext' => $count > $page * self::PAGE && $page * self::PAGE < self::COUNT_CAP,
			'page'    => $page,
			];
		}

	/** The last page there is for $count things (1 when there are none). */
	private static function lastPage(int $count): int
		{
		return max(1, (int) ceil(min($count, self::COUNT_CAP) / self::PAGE));
		}

	/**
	 * Steps 4 and 5 for a search with quoted phrases: candidates in rank
	 * order from the database, their stored text checked here, then
	 * grouped and ranked by the same rules as findGrouped().
	 *
	 * @param list<mixed> $args
	 * @return array{groups:list<array{kind:string, id:int, ownDoc:?int, comments:int, commentDocs:list<int>}>, count:int, more:bool, hasNext:bool, page:int}
	 */
	private function findPhrases(int $accountId, SearchQuery $q, string $from, array $args, int $n, int $page, bool $newest): array
		{
		$own   = 'd.kind = d.group_kind AND d.thing_id = d.group_id';
		$order = $newest
			? 'd.changed_at DESC, d.id DESC'
			: "(CASE WHEN {$own} AND m.tt = {$n} THEN 1 ELSE 0 END) DESC, m.tt DESC, m.uses DESC, d.changed_at DESC, d.id DESC";

		$s = $this->pdo->prepare(
			"SELECT d.id, d.kind, d.group_kind AS gk, d.group_id AS gid, m.tt, m.uses, d.changed_at, CASE WHEN {$own} THEN 1 ELSE 0 END AS own
			   {$from} ORDER BY {$order} LIMIT " . (self::PHRASE_CANDIDATES + 1)
		);
		$s->execute($args);
		$cands  = $s->fetchAll(PDO::FETCH_ASSOC);
		$capped = count($cands) > self::PHRASE_CANDIDATES;
		$cands  = array_slice($cands, 0, self::PHRASE_CANDIDATES);

		// The phrase check, a chunk of stored text at a time.
		$pass = [];

		foreach (array_chunk($cands, self::IN_CHUNK) as $chunk)
			{
			$text = $this->texts($accountId, array_map(static fn (array $c): int => (int) $c['id'], $chunk));

			foreach ($chunk as $c)
				{
				$t = $text[(int) $c['id']] ?? null;

				// The title counts only where its words are searched (a
				// comment's title is its thing's): some word was found there.
				if ($t !== null && $q->phrasesIn((int) $c['tt'] > 0 ? [$t['title'], $t['body']] : [$t['body']]))
					{
					$pass[] = $c;
					}
				}
			}

		/** @var array<string, array<string,mixed>> $groups */
		$groups = [];

		foreach ($pass as $c)
			{
			$key = $c['gk'] . ':' . $c['gid'];
			$g   = $groups[$key] ?? [
				'kind' => (string) $c['gk'], 'id' => (int) $c['gid'], 'ownDoc' => null, 'ownAll' => 0, 'ownTt' => 0,
				'uses' => 0, 'changed' => '', 'comments' => 0, 'commentDocs' => [],
				];

			if ((int) $c['own'] === 1)
				{
				$g['ownDoc'] = (int) $c['id'];
				$g['ownTt']  = (int) $c['tt'];
				$g['ownAll'] = (int) $c['tt'] === $n ? 1 : 0;
				}

			if ($c['kind'] === 'comment')
				{
				$g['comments']++;

				// Candidates come in rank order, so the first met are the best.
				if (count($g['commentDocs']) < self::COMMENTS_SHOWN)
					{
					$g['commentDocs'][] = (int) $c['id'];
					}
				}

			$g['uses']    = max($g['uses'], (int) $c['uses']);
			$g['changed'] = max($g['changed'], (string) $c['changed_at']);
			$groups[$key] = $g;
			}

		$groups = array_values($groups);

		usort($groups, static function (array $a, array $b) use ($newest): int
			{
			$by = $newest
				? [$b['changed'] <=> $a['changed']]
				: [$b['ownAll'] <=> $a['ownAll'], $b['ownTt'] <=> $a['ownTt'], $b['uses'] <=> $a['uses'], $b['changed'] <=> $a['changed']];

			foreach ($by as $r)
				{
				if ($r !== 0)
					{
					return $r;
					}
				}

			return strcmp($a['kind'], $b['kind']) ?: $b['id'] <=> $a['id'];
			});

		$count = count($groups);
		$page  = min($page, self::lastPage($count));
		$slice = array_slice($groups, ($page - 1) * self::PAGE, self::PAGE);

		return [
			'groups'  => array_map(static fn (array $g): array => [
				'kind' => $g['kind'], 'id' => $g['id'], 'ownDoc' => $g['ownDoc'], 'comments' => $g['comments'], 'commentDocs' => $g['commentDocs'],
				], $slice),
			'count'   => min($count, self::COUNT_CAP),
			'more'    => $capped || $count > self::COUNT_CAP,
			'hasNext' => $count > $page * self::PAGE && $page * self::PAGE < self::COUNT_CAP,
			'page'    => $page,
			];
		}

	/**
	 * @param list<int> $docIds
	 * @return array<int, array{title:string, body:string}>
	 */
	private function texts(int $accountId, array $docIds): array
		{
		if ($docIds === [])
			{
			return [];
			}

		$s = $this->pdo->prepare('SELECT id, title, body FROM search_docs WHERE account_id = ? AND id IN (' . self::marks(count($docIds)) . ')');
		$s->execute(array_merge([$accountId], $docIds));
		$out = [];

		foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$out[(int) $r['id']] = ['title' => (string) $r['title'], 'body' => (string) $r['body']];
			}

		return $out;
		}

	private static function marks(int $n): string
		{
		return implode(',', array_fill(0, max(1, $n), '?'));
		}
	}
