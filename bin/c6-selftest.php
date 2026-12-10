<?php
declare(strict_types=1);

/**
 * C6 self-test (C6-BUILDPLAN.md section 11): notifications.
 *
 * Built up through the Parts; sections so far (Part 1, the rules half):
 *   K  the kinds (core/Notify/kind-list.php): names, starting choices
 *      (Q8 A, section 5), security kinds never summarized, delivery()
 *   A  the action list against the kinds: every work action feeds a kind
 *      or is listed as telling nobody, so a new action cannot be missed
 *   I  reading numbers out of a log entry's details
 *   T  what an entry is about (NotifyRules::thingOf)
 *   DB NJ NF NC NP NM  against the database in a throwaway account
 *      (tests/c6-notify.php): migration 0012's shape; the job (cursor,
 *      batches, once per person per change, a new account starts at its
 *      newest entry); follows (who starts following, stopping holds,
 *      assigned / mentioned / commenting again re-follow); who is told
 *      for each kind (setups 1-3: a team, a school year with a parent,
 *      someone acting for another), never the actor, the strongest reason;
 *      copies and no copies of copies; permissions dropped; how each line
 *      will be mailed
 *   PL PF PP PR PS PW  Part 2, the pages (tests/c6-pages.php): the list
 *      and count, grouping, marking read, paging; Follow buttons;
 *      "Email me about"; the pages render; the count never keeps a login
 *      alive
 *   MH ML MN MS MD MX MP  Part 3, mail (tests/c6-mail.php): the two
 *      unsubscribe headers; stop links; right-away mail (the wait, merged
 *      by thing, read and unseen dropped, late to the summary, the hourly
 *      limit); the daily summary across zones; due reminders; security
 *      notices; the stop page
 *   CL  Part 4, the cleanup additions (tests/c6-cleanup.php): old
 *      notification lines and due-reminder records removed by age
 *
 *   php bin\c6-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c6-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Log\Actions;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Notify\NotifyRules;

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

// ------------------------------------------------------------------ K

$kinds = new NotifyKinds();

$check('K the kinds, in page order', $kinds->all() === [
	'assigned', 'mentioned', 'for_you', 'due', 'comment', 'done', 'due_changed', 'project_new', 'new_version', 'members',
	'sec_passkey_removed', 'sec_locked_out', 'sec_logins_ended',
	// C8 (Q17 A).
	'sec_new_browser',
	], implode(',', $kinds->all()));

$rightAway = ['assigned', 'mentioned', 'for_you', 'due', 'sec_passkey_removed', 'sec_locked_out', 'sec_logins_ended', 'sec_new_browser'];
$summary   = ['comment', 'done', 'due_changed', 'project_new', 'new_version', 'members'];
$check('K Right away to start: assigned, mentioned, for you, due, security (section 5)',
	array_values(array_filter($kinds->all(), static fn (string $k): bool => $kinds->starting($k) === 'now')) === $rightAway);
$check('K Daily summary to start: the rest (section 5)',
	array_values(array_filter($kinds->all(), static fn (string $k): bool => $kinds->starting($k) === 'summary')) === $summary);
$check('K nothing starts as Don\'t email', array_filter($kinds->all(), static fn (string $k): bool => $kinds->starting($k) === 'off') === []);
$check('K the work kinds allow all three choices', array_filter($summary, static fn (string $k): bool => $kinds->choices($k) !== ['now', 'summary', 'off']) === []);
$check('K security kinds: Right away or Don\'t email, never a summary', $kinds->choices('sec_locked_out') === ['now', 'off']
	&& $kinds->isSecurity('sec_passkey_removed') && !$kinds->isSecurity('comment'));
$check('K every kind has a name for the page', array_filter($kinds->all(), static fn (string $k): bool => trim($kinds->name($k)) === '') === []);
$check('K names fit the columns (50)', array_filter($kinds->all(), static fn (string $k): bool => strlen($k) > 50) === []);

$check('K delivery: nothing stored is the starting choice', $kinds->delivery('comment', null) === 'summary' && $kinds->delivery('assigned', null) === 'now');
$check('K delivery: a stored choice wins', $kinds->delivery('comment', 'off') === 'off' && $kinds->delivery('assigned', 'summary') === 'summary');
$check('K delivery: a stored choice the kind does not allow is ignored', $kinds->delivery('sec_logins_ended', 'summary') === 'now');
$check('K delivery: a stored nonsense value is ignored', $kinds->delivery('done', 'weekly') === 'summary');
$check('K an unknown kind is a coding error', $throws(static fn () => $kinds->delivery('nothing', null), \LogicException::class));

$bad = static fn (array $kindRows): callable => static fn () => new NotifyKinds(['kinds' => $kindRows, 'quiet' => []]);
$check('K refused: a bad kind name', $throws($bad(['Bad-Name' => ['x', 'now', ['now'], [], false]]), \LogicException::class));
$check('K refused: a starting choice the kind does not allow', $throws($bad(['x' => ['x', 'summary', ['now', 'off'], [], false]]), \LogicException::class));
$check('K refused: an unknown choice', $throws($bad(['x' => ['x', 'now', ['now', 'weekly'], [], false]]), \LogicException::class));
$check('K refused: a security kind that allows a summary', $throws($bad(['x' => ['x', 'now', ['now', 'summary'], [], true]]), \LogicException::class));
$check('K refused: a malformed row', $throws($bad(['x' => ['x', 'now']]), \LogicException::class));

// ------------------------------------------------------------------ A

$actions = new Actions();
$fed     = [];

foreach ($kinds->all() as $k)
	{
	foreach ($kinds->feeds($k) as $a)
		{
		if ($a !== '*')
			{
			$fed[$a] = true;
			}
		}
	}

$quiet = array_flip($kinds->quiet());
$work  = $actions->work();

$missing = array_values(array_filter($work, static fn (string $a): bool => !isset($fed[$a]) && !isset($quiet[$a])));
$check('A every work action feeds a kind or is listed as telling nobody (' . count($work) . ' work actions)', $missing === [], implode(', ', $missing));

$both = array_values(array_intersect(array_keys($fed), array_keys($quiet)));
$check('A no action both feeds a kind and tells nobody', $both === [], implode(', ', $both));

$unknown = array_values(array_filter(array_merge(array_keys($fed), array_keys($quiet)), static fn (string $a): bool => !$actions->known($a) || !$actions->isWork($a)));
$check('A every action named is a declared work action', $unknown === [], implode(', ', $unknown));

$check('A only one kind takes every work action (for the person acted for, Q4 A)',
	array_values(array_filter($kinds->all(), static fn (string $k): bool => in_array('*', $kinds->feeds($k), true))) === ['for_you']);
$check('A edits, moves, the bin and restores tell nobody (Q6 A)', isset($quiet['item.moved'], $quiet['item.deleted'], $quiet['item.restored'],
	$quiet['discussion.changed'], $quiet['comment.deleted'], $quiet['file.moved'], $quiet['file.restored']));
$check('A Q6 A\'s list feeds a kind', isset($fed['item.assigned'], $fed['comment.added'], $fed['item.completed'], $fed['item.reopened'],
	$fed['item.updated'], $fed['discussion.started'], $fed['file.added'], $fed['file.version_added'], $fed['member.added'], $fed['member.removed']));

// ------------------------------------------------------------------ I

$check('I numbers: whole numbers above 0, each once', NotifyRules::ids([3, 3, 5, '7', 0, -2, 1.5, 'x', '08', null, [9]]) === [3, 5, 7]);
$check('I numbers: not a list is none', NotifyRules::ids('3') === [] && NotifyRules::ids(null) === []);

// ------------------------------------------------------------------ T

$tRules = (new \ReflectionClass(NotifyRules::class))->newInstanceWithoutConstructor();
$en     = static fn (string $action, string $type, ?int $id, array $d = [], ?string $name = 'Essay', ?int $pid = 4): array => [
	'id' => 1, 'actor' => 2, 'for' => null, 'action' => $action, 'targetType' => $type, 'targetId' => $id,
	'name' => $name, 'projectId' => $pid, 'details' => $d, 'at' => '2026-10-14 12:00:00',
	];

$t = $tRules->thingOf($en('item.created', 'item', 9));
$check('T an item entry is about the item', $t['type'] === 'item' && $t['id'] === 9 && $t['name'] === 'Essay');
$t = $tRules->thingOf($en('comment.added', 'comment', 30, ['on' => 'item', 'thing' => 9]));
$check('T a comment is about its thing, with the comment kept', $t['type'] === 'item' && $t['id'] === 9 && $t['commentId'] === 30 && $t['on'] === 'comment');
$t = $tRules->thingOf($en('comment.added', 'comment', 30, ['on' => 'file', 'thing' => 12]));
$check('T a comment on a file is about the file', $t['type'] === 'file' && $t['id'] === 12);
$check('T a comment on an unknown kind is about nothing', $tRules->thingOf($en('comment.added', 'comment', 30, ['on' => 'osh_lesson', 'thing' => 1])) === null);
$t = $tRules->thingOf($en('discussion.started', 'discussion', 5, ['post' => 31]));
$check('T a new discussion keeps its opening post', $t['type'] === 'discussion' && $t['commentId'] === 31);
$t = $tRules->thingOf($en('member.added', 'user', 7, ['project' => 'English'], null));
$check('T a member entry is about the project, named', $t['type'] === 'project' && $t['id'] === 4 && $t['name'] === 'English');
$t = $tRules->thingOf($en('item.added_several', 'item', null, [], null));
$check('T "Add several" at the top is about the project', $t['type'] === 'project' && $t['id'] === 4);
$t = $tRules->thingOf($en('item.created', 'item', 9, ['title' => 'Old essay'], null));
$check('T an old entry without a recorded name uses its title', $t['name'] === 'Old essay');
$check('T a site entry is about nothing', $tRules->thingOf($en('role.updated', 'role', 3)) === null);

// ------------------------------------------------- DB NJ NF NC NP NM

require $basePath . '/tests/c6-notify.php';

// ------------------------------------------- PL PF PP PR PS PW (Part 2)

require $basePath . '/tests/c6-pages.php';

// --------------------------------------- MH ML MN MS MD MX MP (Part 3)

require $basePath . '/tests/c6-mail.php';

// ------------------------------------------------------ CL (Part 4)

require $basePath . '/tests/c6-cleanup.php';

// ------------------------------------------------------------------ end

echo 'c6-selftest (PHP ' . PHP_VERSION . "): {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
