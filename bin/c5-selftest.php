<?php
declare(strict_types=1);

/**
 * C5 self-test (C5-BUILDPLAN.md section 11): tags and the activity feed.
 *
 * Built up through the Parts; sections so far (Part 1, the tag half):
 *   N  tag names: cleaning, the key (case ignored, accents kept), limits
 *   NF the composed form without intl (core/Text/Nfc.php, E2 decisions 7 A):
 *      with intl, its fallback against Normalizer over every code point the
 *      older of the table's and intl's Unicode knows, each alone and split,
 *      and 100,000 seeded strings of marks, letters and Hangul jamo
 *   K  TagKinds: the core's kinds, what it refuses, unknown kinds 404
 *   P  permissions: log.view registered (site), tag.* worded for C5
 *   A  the action list (core/Log/action-list.php) against the code: every
 *      action written (record(), recordAs(), the raw INSERTs) is
 *      declared; every work action passes the thing's name
 *   L  ActivityLog: the "for" fix; names cleaned and cut at 250
 *   G  FeedService pure parts: grouping (same person, "for", change and
 *      place, 30 minutes), excerpts (140 characters, Markdown removed)
 *   DB SD SV SM SC SP  against the database in a throwaway account
 *      (tests/c5-tags.php): migration 0011's shape; what the database
 *      itself refuses; the service (who, names, limits, tagging, the log,
 *      the bin); moves (kept, made, dropped, the 200 limit, the review's
 *      fingerprint, discussions, files, folders); Copy project; purges
 *   R  keeping the log (Part 4): the setting's rule; nothing removable is
 *      a security entry; only Log/LogRetention.php deletes or changes a
 *      log row (every file in core/ and bin/ read)
 *   RD keeping the log against the database (tests/c5-log.php): preview,
 *      prune in pages, what is kept, once a day, the cleanup job, and the
 *      settings page's question before lowering (P-3 B)
 *
 *   php bin\c5-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c5-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\Actions;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\FeedService;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\StartingRoles;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Tags\TagKinds;
use Bfm\Core\Tags\TagName;
use Bfm\Core\Tags\TagThing;
use Bfm\Core\Text\Nfc;

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

$throws = static function (callable $fn, string $class): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof $class;
		}

	return false;
	};

// ------------------------------------------------------------------ N

$check('N spaces collapse and trim', TagName::clean("  Needs \t\n redo  ") === 'Needs redo');
$check('N controls go', TagName::clean("Gra\x00ded\x07") === 'Graded');
$check('N reversing characters go', TagName::clean("Urgent\u{202E}tnegru") === 'Urgenttnegru');
$check('N invisible joiners go', TagName::clean("Re\u{200B}view") === 'Review');
$check('N non-breaking space is a space', TagName::clean("Extra\u{00A0}credit") === 'Extra credit');
$check('N bad bytes do not break it', TagName::clean("Bad\xC3(") !== '');
$check('N composed form: e + combining accent is é', TagName::clean("Re\u{0301}sume\u{0301}") === "R\u{00E9}sum\u{00E9}");
$check('N the key ignores case', TagName::key('URGENT') === TagName::key('urgent') && TagName::key('Urgent') === 'urgent');
$check('N the key folds sharp s', TagName::key('Straße') === TagName::key('STRASSE'));
$check('N accents are kept: Resume and Résumé differ', TagName::key('Resume') !== TagName::key(TagName::clean("R\u{00E9}sum\u{00E9}")));
$check('N empty refused', TagName::problem(TagName::clean("  \u{200B} ")) === 'Give the tag a name.');
$check('N 40 characters allowed', TagName::problem(str_repeat('é', 40)) === null);
$check('N 41 refused', TagName::problem(str_repeat('a', 41)) === 'At most 40 characters.');
$check('N a 40-character key fits the column (120)', mb_strlen(TagName::key(str_repeat('ß', 40)), 'UTF-8') <= 120);

// ----------------------------------------------------------------- NF

$check('NF without intl: e + combining accent is é; Hangul jamo join; plain text unchanged',
	Nfc::fallback("Re\u{0301}sume\u{0301}") === "R\u{00E9}sum\u{00E9}" && Nfc::fallback("\u{1100}\u{1161}\u{11A8}") === "\u{AC01}"
	&& Nfc::fallback('Plain name.txt') === 'Plain name.txt' && Nfc::fallback("Bad\xC3(") === "Bad\xC3(");
$check('NF the table names its Unicode version', preg_match('/\A\d+\.\d+\z/', Nfc::tableVersion()) === 1, Nfc::tableVersion());

if (class_exists(\Normalizer::class) && class_exists(\IntlChar::class))
	{
	$nfT0  = microtime(true);
	$tv    = array_map('intval', explode('.', Nfc::tableVersion()));
	$rv    = \IntlChar::getUnicodeVersion();
	$limit = (($rv[0] <=> $tv[0]) ?: ($rv[1] <=> $tv[1])) < 0 ? [$rv[0], $rv[1]] : $tv;
	$nfBad = [];
	$nfN   = 0;
	$marks = [];
	$first = [];

	for ($cp = 0; $cp <= 0x10FFFF; $cp++)
		{
		if (($cp >= 0xD800 && $cp <= 0xDFFF) || ($cp >= 0xE000 && $cp <= 0xF8FF) || $cp >= 0xF0000 || !\IntlChar::isdefined($cp))
			{
			continue;
			}

		$age = \IntlChar::charAge($cp);

		if ((($age[0] <=> $limit[0]) ?: ($age[1] <=> $limit[1])) > 0)
			{
			continue;
			}

		$ch = mb_chr($cp, 'UTF-8');

		foreach ([$ch, \Normalizer::normalize($ch, \Normalizer::FORM_D)] as $nfS)
			{
			$nfN++;

			if (Nfc::fallback($nfS) !== \Normalizer::normalize($nfS, \Normalizer::FORM_C))
				{
				$nfBad[] = sprintf('U+%04X', $cp);
				}
			}

		if (\IntlChar::getCombiningClass($cp) > 0)
			{
			$marks[] = $ch;
			}

		$raw = \Normalizer::getRawDecomposition($ch);

		if (is_string($raw))
			{
			$first[mb_substr($raw, 0, 1, 'UTF-8')] = true;
			}
		}

	$check('NF every code point of Unicode ' . implode('.', $limit) . ', alone and split, as intl composes it (' . $nfN . ')', $nfBad === [] && $nfN > 200000,
		implode(' ', array_slice(array_unique($nfBad), 0, 12)));

	// Runs of marks in every order, letters that take them, Hangul jamo,
	// and the Indic vowel signs that join a starter.
	$pool = array_merge($marks, array_map('strval', array_keys($first)), str_split('aeiouAEIOU'),
		["\u{1100}", "\u{1161}", "\u{11A8}", "\u{AC00}", "\u{AC01}", "\u{0B47}", "\u{0B3E}", "\u{0CC6}", "\u{0CD5}", "\u{0CC2}"]);
	mt_srand(7);
	$nfBad = [];

	for ($i = 0; $i < 100000; $i++)
		{
		$nfS = '';

		for ($k = mt_rand(1, 8); $k > 0; $k--)
			{
			$nfS .= $pool[mt_rand(0, count($pool) - 1)];
			}

		if (Nfc::fallback($nfS) !== \Normalizer::normalize($nfS, \Normalizer::FORM_C))
			{
			$nfBad[] = bin2hex($nfS);
			}
		}

	$check('NF 100,000 seeded strings of marks, letters and jamo, as intl composes them', $nfBad === [], implode(' ', array_slice($nfBad, 0, 5)));
	echo sprintf("  (NF: %.1f s)\n", microtime(true) - $nfT0);
	}
else
	{
	echo "  SKIP NF's comparison with intl: this PHP has no intl.\n";
	}

// ------------------------------------------------------------------ K

$none = static fn (int $id): TagThing => throw new NotFound();
$tk   = TagKinds::core($none, $none, $none);
$check('K the core\'s kinds', $tk->kinds() === ['item', 'discussion', 'file']);
$check('K link tables', $tk->get('item')['link'] === 'item_tags' && $tk->get('discussion')['link'] === 'discussion_tags' && $tk->get('file')['link'] === 'file_tags');
$check('K every kind needs project.view and tag.view', array_slice($tk->get('file')['view'], 0, 2) === ['project.view', 'tag.view']
	&& in_array('item.view', $tk->get('item')['view'], true) && in_array('comment.view', $tk->get('discussion')['view'], true)
	&& in_array('file.view', $tk->get('file')['view'], true));
$check('K a kind cannot be registered twice', $throws(fn () => $tk->add('item', 'item', 'items', 'item_tags', 'item_id', [], $none), \InvalidArgumentException::class));
$check('K names must be plain lower_snake', $throws(fn () => $tk->add('x', 'x', 'items; DROP', 'x_tags', 'x_id', [], $none), \InvalidArgumentException::class));
$check('K an unknown kind answers not found', $throws(fn () => $tk->resolve('nothing', 1), NotFound::class));
$check('K a missing resolver is a coding error', $throws(fn () => TagKinds::core()->resolve('item', 1), \LogicException::class));
$wrong = TagKinds::core(static fn (int $id): TagThing => new TagThing('item', $id + 1, 1, 'x', null));
$check('K a resolver returning the wrong thing is a coding error', $throws(fn () => $wrong->resolve('item', 5), \LogicException::class));
$ok = TagKinds::core(static fn (int $id): TagThing => new TagThing('item', $id, 3, 'Lesson', null));
$check('K resolve gives the handle', $ok->resolve('item', 7)->projectId === 3);

// ------------------------------------------------------------------ P

$reg = PermissionRegistry::core();
$check('P log.view is registered, site-wide', $reg->has('log.view') && $reg->scopeOf('log.view') === PermissionRegistry::SITE);
$check('P the starting Admin gets it on a new site', in_array('log.view', StartingRoles::permissionsOf('admin', $reg), true));
$check('P Member and Basic do not', !in_array('log.view', StartingRoles::permissionsOf('member', $reg), true)
	&& !in_array('log.view', StartingRoles::permissionsOf('basic', $reg), true));
$check('P no new tag permission (Q3 A)', array_values(array_filter($reg->names(PermissionRegistry::PROJECT), static fn (string $n): bool => str_starts_with($n, 'tag.'))) === ['tag.view', 'tag.manage']);
$check('P tag.manage worded for things, not just items', str_contains((string) ($reg->get('tag.manage')['description'] ?? ''), 'anything you can see'));

// ---------------------------------------------- DB SD SV SM SC SP

require $basePath . '/tests/c5-tags.php';

// ------------------------------------------------------------------ A
// (after the database half, so its variables cannot meet these)

$actions = new Actions();

// The arguments of the call whose "(" is at $open, split at top-level
// commas; strings and brackets are stepped over.
$argsAt = static function (string $src, int $open): array
	{
	$depth = 0;
	$args  = [];
	$cur   = '';
	$len   = strlen($src);

	for ($i = $open; $i < $len; $i++)
		{
		$ch = $src[$i];

		if ($ch === "'" || $ch === '"')
			{
			$j = $i + 1;

			while ($j < $len && $src[$j] !== $ch)
				{
				$j += $src[$j] === '\\' ? 2 : 1;
				}

			$cur .= substr($src, $i, $j - $i + 1);
			$i    = $j;
			continue;
			}

		if ($ch === '(' || $ch === '[' || $ch === '{')
			{
			$depth++;

			if ($depth === 1)
				{
				continue;
				}
			}
		elseif ($ch === ')' || $ch === ']' || $ch === '}')
			{
			$depth--;

			if ($depth === 0)
				{
				if (trim($cur) !== '')
					{
					$args[] = trim($cur);
					}

				return $args;
				}
			}
		elseif ($ch === ',' && $depth === 1)
			{
			$args[] = trim($cur);
			$cur    = '';
			continue;
			}

		$cur .= $ch;
		}

	return $args;
	};

$files = [];

foreach (['core', 'bin'] as $dir)
	{
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f)
		{
		$p = str_replace('\\', '/', (string) $f);

		// Self-tests write probe actions on purpose (test.probe).
		if (str_ends_with($p, '.php') && !str_contains($p, '-selftest.php') && !str_contains($p, '/storage/'))
			{
			$files[] = $p;
			}
		}
	}

$written   = [];
$undeclared = [];
$unnamed   = [];
$notLiteral = [];
$moduleLines = 0;

foreach ($files as $p)
	{
	$src = (string) file_get_contents($p);
	$rel = substr($p, strlen(str_replace('\\', '/', $basePath)) + 1);

	if (preg_match_all('/->record(As)?\(/', $src, $m, PREG_OFFSET_CAPTURE) > 0)
		{
		foreach ($m[0] as $k => [$text, $at])
			{
			$as   = $m[1][$k][0] === 'As';
			$args = $argsAt($src, $at + strlen($text) - 1);
			$expr = $args[$as ? 1 : 0] ?? '';

			// Only the log's record(): the first argument names an action.
			if (preg_match_all("/'([a-z_.]+)'/", $expr, $lits) === 0)
				{
				if (str_contains($rel, 'Log/ActivityLog.php') || !preg_match('/log\(\)|->log|->activity/', substr($src, max(0, $at - 30), 40)))
					{
					continue;
					}

				// M1 Part 10 (19b): ModuleSave records the line the action names
				// in actions.cbs (`log`), one of its own module's lines in
				// module.json `log`; both are checked at upload (ModuleCheck),
				// so no literal can be in the code. Passed by file and by
				// its one argument, so any other call there is still held.
				if ($rel === 'core/Modules/ModuleSave.php' && trim($expr) === '$line')
					{
					$moduleLines++;
					continue;
					}

				$notLiteral[] = $rel . ': ' . $expr;
				continue;
				}

			$found = [];

			foreach ($lits[1] as $lit)
				{
				if (str_starts_with($lit, '.'))
					{
					// "$kind . '.tags_changed'": every declared action with that ending.
					$ends = array_values(array_filter($actions->all(), static fn (string $a): bool => str_ends_with($a, $lit)));

					if ($ends === [])
						{
						$undeclared[] = $rel . ': *' . $lit;
						}

					$found = array_merge($found, $ends);
					}
				elseif (str_contains($lit, '.'))
					{
					$found[] = $lit;
					}
				}

			foreach ($found as $a)
				{
				$written[$a] = true;

				if (!$actions->known($a))
					{
					$undeclared[] = $rel . ': ' . $a;
					}
				elseif (!$as && $actions->isWork($a) && !$actions->namesPerson($a) && count($args) < 6)
					{
					$unnamed[] = $rel . ': ' . $a;
					}
				}
			}
		}

	// Raw INSERTs (the cleanup job, the installer, migrations): the action is
	// a literal after the label in VALUES, or an 'act' => '...' parameter.
	if (str_contains($src, 'activity_log') && str_contains($src, 'INSERT INTO'))
		{
		preg_match_all("/VALUES\s*\(:aid,\s*'[^']*',\s*'([a-z_]+\.[a-z_.]+)'/", $src, $v);
		preg_match_all("/'act'\s*=>\s*'([a-z_]+\.[a-z_.]+)'/", $src, $w);

		foreach (array_merge($v[1], $w[1]) as $a)
			{
			$written[$a] = true;

			if (!$actions->known($a))
				{
				$undeclared[] = $rel . ': ' . $a;
				}
			}
		}
	}

$check('A the code writes actions (the reader finds them)', count($written) > 60, (string) count($written));
$check('A every action written is declared', $undeclared === [], implode('; ', array_unique($undeclared)));
$check('A every log call names its action in the code', $notLiteral === [], implode('; ', $notLiteral));
$check('A ... save for ModuleSave\'s three, which record the line an action names (checked at upload, M1 Part 10)', $moduleLines === 3,
	(string) $moduleLines);
$check('A every work action passes the thing\'s name', $unnamed === [], implode('; ', $unnamed));
$check('A the work list is Q7 B\'s', $actions->isWork('item.completed') && $actions->isWork('comment.added') && $actions->isWork('file.version_added')
	&& $actions->isWork('member.added') && $actions->isWork('project.archived') && !$actions->isWork('item.tags_changed') && !$actions->isWork('tag.created')
	&& !$actions->isWork('role.updated') && !$actions->isWork('setting.changed'));
$check('A security entries: roles, members, lockouts, settings, file kinds, people, Owner, prunes', $actions->isSecurity('role.updated') && $actions->isSecurity('member.added')
	&& $actions->isSecurity('member.removed') && $actions->isSecurity('lockout.cleared') && $actions->isSecurity('setting.changed') && $actions->isSecurity('file_kind.added')
	&& $actions->isSecurity('user.created') && $actions->isSecurity('owner.set') && $actions->isSecurity('log.pruned') && !$actions->isSecurity('item.created'));
$check('A an unknown action is never work and never removable', !$actions->isWork('nothing.here') && $actions->isSecurity('nothing.here') && !in_array('nothing.here', $actions->removable(), true));
$check('A every kind has a "see" permission or is site-level', array_diff(array_unique(array_map([$actions, 'kind'], $actions->all())), array_keys(Actions::SEE), ['site', 'account']) === []);
$check('A every work action\'s kind is in a Kind filter', array_diff(array_unique(array_map([$actions, 'kind'], $actions->work())), array_merge(...array_column(Actions::FILTERS, 1))) === []);
$check('A a malformed list is refused', $throws(static fn () => new Actions(['x.y' => ['item', 'yes', false, '']]), \LogicException::class));

// ------------------------------------------------------------------ L

$check('L the "for" fix: my own account is mine', ActivityLog::isOwnAccount(5, 'user', 5));
$check('L someone else\'s account keeps "for"', !ActivityLog::isOwnAccount(5, 'user', 6));
$check('L not a person: keeps "for"', !ActivityLog::isOwnAccount(5, 'item', 5));
$check('L a tool (no person) keeps it as it was', !ActivityLog::isOwnAccount(null, 'user', 5));

// ------------------------------------------------------------------ G

$e = static fn (int $id, string $at, string $actor = 'u1|', string $action = 'item.created', string $place = 'item:7'): array
	=> ['id' => $id, 'ts' => (int) strtotime($at . ' UTC'), 'actorKey' => $actor, 'action' => $action, 'place' => $place];

$g = FeedService::group([$e(9, '2026-10-13 10:30:00'), $e(8, '2026-10-13 10:20:00'), $e(7, '2026-10-13 10:00:00')]);
$check('G same person, change and place within 30 minutes: one line', count($g) === 1 && $g[0]['ids'] === [9, 8, 7]);
$g = FeedService::group([$e(9, '2026-10-13 10:31:00'), $e(8, '2026-10-13 10:00:00')]);
$check('G 31 minutes from the first: two lines', count($g) === 2);
$g = FeedService::group([$e(9, '2026-10-13 10:30:00'), $e(8, '2026-10-13 10:15:00'), $e(7, '2026-10-13 09:59:00')]);
$check('G measured from the group\'s first entry, not the previous one', count($g) === 2 && $g[0]['ids'] === [9, 8]);
$g = FeedService::group([$e(9, '2026-10-13 10:30:00', 'u1|'), $e(8, '2026-10-13 10:29:00', 'u1|4')]);
$check('G a different "for": two lines', count($g) === 2);
$g = FeedService::group([$e(9, '2026-10-13 10:30:00'), $e(8, '2026-10-13 10:29:00', 'u1|', 'item.completed')]);
$check('G a different change: two lines', count($g) === 2);
$g = FeedService::group([$e(9, '2026-10-13 10:30:00'), $e(8, '2026-10-13 10:29:00', 'u1|', 'item.created', 'item:8')]);
$check('G a different place: two lines', count($g) === 2);
$g = FeedService::group([$e(9, '2026-10-13 10:30:00'), $e(8, '2026-10-13 10:29:00', 'u2|'), $e(7, '2026-10-13 10:28:00')]);
$check('G only consecutive lines join', count($g) === 3);
$check('G nothing in, nothing out', FeedService::group([]) === []);

$check('G excerpt: short text whole', FeedService::excerpt('Looks good.') === 'Looks good.');
$check('G excerpt: Markdown removed', FeedService::excerpt("**Bold** and [a link](https://x.test) and `code`\n\n> quoted") === 'Bold and a link and code quoted');
$long = str_repeat('word ', 60);
$ex   = FeedService::excerpt($long);
$check('G excerpt: cut at 140 on a word boundary, with an ellipsis', mb_strlen($ex, 'UTF-8') <= 141 && str_ends_with($ex, '…') && str_ends_with(rtrim($ex, '…'), 'word'));
$check('G excerpt: one long word is cut at 140', mb_strlen(FeedService::excerpt(str_repeat('é', 300)), 'UTF-8') === 141);
$check('G excerpt: pictures leave no address', !str_contains(FeedService::excerpt('See ![chart](https://x.test/a.png) here'), 'x.test'));
$check('G details: nested values read as text', FeedService::flatDetails(['from' => 'A', 'to' => ['x' => 1, 'y' => null], 'ok' => true])
	=== [['key' => 'from', 'value' => 'A'], ['key' => 'to', 'value' => 'x: 1, y: (none)'], ['key' => 'ok', 'value' => 'yes']]);

// ------------------------------------------------------------------ R

$def = Settings::definition('log.keep_days');
$check('R log.keep_days: 0 to 36500, default 0 (keep everything)', $def[1] === 0 && $def[2] === 36500 && $def[3] === 0);
$check('R 0 allowed; below 0, a fraction or above 36500 refused', Settings::check('log.keep_days', '0') === 0 && Settings::check('log.keep_days', '-1') === null
	&& Settings::check('log.keep_days', '1.5') === null && Settings::check('log.keep_days', '36501') === null);
$check('R its help says both rules', str_contains($def[5], 'removed once a day') && str_contains($def[5], 'Security entries') && str_contains($def[5], 'always kept'));
$check('R nothing removable is a security entry', array_values(array_filter($actions->removable(), [$actions, 'isSecurity'])) === []);
$check('R the keep-setting\'s changes and the prune summaries are kept', !in_array('setting.changed', $actions->removable(), true) && !in_array('log.pruned', $actions->removable(), true));

$writers = [];

foreach ($files as $p)
	{
	if (preg_match('/\b(DELETE\s+FROM|UPDATE|TRUNCATE(?:\s+TABLE)?|REPLACE\s+INTO)\s+`?activity_log\b/i', (string) file_get_contents($p)) === 1)
		{
		$writers[] = substr($p, strlen(str_replace('\\', '/', $basePath)) + 1);
		}
	}

$check('R only core/Log/LogRetention.php deletes or changes log rows (' . count($files) . ' files read)', $writers === ['core/Log/LogRetention.php'], implode(', ', $writers));

require $basePath . '/tests/c5-log.php';

// ------------------------------------------------------------------ end

echo 'c5-selftest (PHP ' . PHP_VERSION . "): {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
