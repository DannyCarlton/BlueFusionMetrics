<?php
declare(strict_types=1);

/**
 * C4 self-test (C4-BUILDPLAN.md §11): files and attachments.
 *
 * Built up through Part 1; sections so far:
 *   B  Blueprint: binary(), generated(), int() default
 *   S  the four files.* settings
 *   K  kind rules: kinds.php well formed; judging names (starting, added,
 *      switched off, refused anywhere in the name, refused whole names,
 *      no ending, warning cases); blocked() for ZIP contents; addable()
 *      for the Settings page
 *   Z C O V F  the three readers, OldOffice and LocationBlanker, with
 *      hostile input (tests/c4-readers.php)
 *   N L T X E P I H  the intake: names, limits, storage, content sniffing,
 *      EXIF, redrawing, every content check, the post-size guard
 *      (tests/c4-intake.php)
 *   Q D R M U A  the stores and saving, against the database in throwaway
 *      accounts: keys, folders, stored files and versions, no-login links,
 *      added kinds, saving rows and disk together, the site total under a
 *      lock, wiring (tests/c4-stores.php)
 *   W 1 2 3 G  FileService (Part 2 step 7): the registry and upload
 *      sources; the three setups (who sees, who adds, "Pat, for Anna", a
 *      comment with files saved together, the client's Q12 A); files
 *      following moved items and discussions; the rules; and D, sending:
 *      who may download what, the originals rule, versions, thumbnails
 *      (tests/c4-service.php)
 *   Y  sending without a server: byte ranges, every header, names, 304,
 *      416, the file's own policy kept (tests/c4-send.php)
 *   J  no-login links (Part 2 step 10): who may make, list and withdraw;
 *      the code kept only as its hash; opening without a login; every
 *      thing that stops a link; photos kept as sent never shared; wrong
 *      codes per address (tests/c4-links.php)
 *   K2 the Files page (Part 3 step 11): folders, rename, move within and
 *      between projects, the bin, removing for good (bytes after the
 *      commit, shared stored files kept, rollbacks delete nothing), the
 *      purgers with files, the cleanup job and the sweep; versions
 *      (step 12); comments on files (step 13); Copy project's files
 *      (step 14) (tests/c4-files.php)
 *   AV the real ClamAV scanner against a pretend clamd on a local port
 *      (step 14, tests/c4-clamd.php)
 *   SF the two Files settings pages' service (Part 4 step 15): who may,
 *      the overview, saving, starting kinds, adding with the second
 *      confirm, never the refuse list, removing, the scanner's PING
 *      (tests/c4-settings.php)
 *   TL the command-line tools (step 16), run as processes: file-bin,
 *      file-check, and the item and discussion bins' lists
 *      (tests/c4-tools.php)
 *
 *   php bin\c4-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c4-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\SchemaViolation;
use Bfm\Core\Files\FileKindRules;
use Bfm\Core\Settings\Settings;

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

$throws = static function (callable $fn): bool
	{
	try
		{
		$fn();
		return false;
		}
	catch (SchemaViolation)
		{
		return true;
		}
	};

// ------------------------------------------------------------------ B

$sql = (new Blueprint('folders_test'))
	->isGlobal()
	->id()
	->bigint('parent_id', nullable: true)
	->generated('parent_key', 'BIGINT UNSIGNED', 'IFNULL(`parent_id`, 0)')
	->binary('sha256', 32)
	->int('use_count', default: 0)
	->toSql();

$check('B generated column SQL', str_contains($sql, '`parent_key` BIGINT UNSIGNED GENERATED ALWAYS AS (IFNULL(`parent_id`, 0)) STORED'), $sql);
$check('B binary column SQL', str_contains($sql, '`sha256` BINARY(32) NOT NULL'));
$check('B int default SQL', str_contains($sql, '`use_count` INT UNSIGNED NOT NULL DEFAULT 0'));
$check('B generated refuses a type with script', $throws(static fn () => (new Blueprint('t'))->generated('g', 'BIGINT; DROP', '1')));
$check('B generated refuses two statements', $throws(static fn () => (new Blueprint('t'))->generated('g', 'INT', '1; DROP TABLE x')));
$check('B binary refuses length 0', $throws(static fn () => (new Blueprint('t'))->binary('b', 0)));
$check('B binary refuses length 256', $throws(static fn () => (new Blueprint('t'))->binary('b', 256)));

// ------------------------------------------------------------------ S

foreach (['files.max_mb' => 25, 'files.site_total_mb' => 0, 'files.links_on' => 0, 'files.link_days' => 7] as $key => $default)
	{
	$def = Settings::definition($key);
	$check("S {$key} default {$default}", $def[3] === $default);
	$check("S {$key} default within its range", $def[3] >= $def[1] && $def[3] <= $def[2]);
	}

$check('S links_on refuses 2', Settings::check('files.links_on', '2') === null);
$check('S max_mb refuses 0', Settings::check('files.max_mb', '0') === null);
$check('S site_total_mb takes 10000000', Settings::check('files.site_total_mb', '10000000') === 10000000);

// ------------------------------------------------------------------ K

$problems = FileKindRules::problems();
$check('K kinds.php has no problems', $problems === [], implode('; ', $problems));

$check('K endings, last first', FileKindRules::endings('Plan.v2.final.PDF') === ['pdf', 'final', 'v2']);
$check('K endings of a dot name', FileKindRules::endings('.bashrc') === ['bashrc']);
$check('K no endings', FileKindRules::endings('README') === []);

$none = new FileKindRules([]);

$v = $none->judge('IMG_0001.JPG');
$check('K jpg accepted as a picture', $v->accepted && $v->ending === 'jpg' && $v->show === 'picture' && $v->check === 'picture:jpeg' && $v->source === 'starting');

$v = $none->judge('IMG_0002.HEIC');
$check('K heic accepted, originals only', $v->accepted && $v->originalsOnly && $v->show === 'download');

$v = $none->judge('Lesson 3.docx');
$check('K docx accepted with the Office check', $v->accepted && $v->check === 'ooxml:word');

foreach (['shell.php', 'shell.PHP', 'Report.php.pdf', 'x.phtml.jpg', 'a.phar', 'Shortcut.lnk', 'Saved.URL', 'list.searchConnector-ms', 'lib.Library-MS'] as $name)
	{
	$v = $none->judge($name);
	$check("K {$name} refused", !$v->accepted && str_contains($v->refusal, 'never accepted'), $v->refusal);
	}

foreach (['.htaccess', '.HTACCESS', '.user.ini', 'Desktop.ini', 'WEB.CONFIG', '.htpasswd'] as $name)
	{
	$v = $none->judge($name);
	$check("K whole name {$name} refused", !$v->accepted && str_contains($v->refusal, 'never accepted'), $v->refusal);
	}

$v = $none->judge('README');
$check('K a name without an ending refused', !$v->accepted && str_contains($v->refusal, 'without an ending'));

$v = $none->judge('setup.exe');
$check('K exe not accepted until added', !$v->accepted && str_contains($v->refusal, 'not accepted on this site'));

$v = $none->judge('Budget.xlsm');
$check('K xlsm refused with the way round', !$v->accepted && str_contains($v->refusal, '.xlsx'), $v->refusal);

$v = $none->judge('Old deck.ppt');
$check('K ppt refused with the way round', !$v->accepted && str_contains($v->refusal, '.pptx'), $v->refusal);

$v = $none->judge('notes.xyz');
$check('K an unknown ending refused', !$v->accepted);

$v = $none->judge("photo.jp\u{0435}g");
$check('K an ending with a look-alike letter refused', !$v->accepted);

$exe = new FileKindRules(['exe' => 'added']);
$v = $exe->judge('setup.EXE');
$check('K exe accepted once added', $v->accepted && $v->source === 'added');
$check('K added kind is downloaded only', $v->show === 'download' && $v->type === FileKindRules::ADDED_TYPE && $v->check === 'added');

$macros = new FileKindRules(['case:office-macros' => 'added']);
$check('K docm accepted with Office macros added', $macros->judge('Grades.docm')->accepted);
$check('K pptm accepted with Office macros added', $macros->judge('Talk.pptm')->accepted);
$check('K the macros case does not bring exe', !$macros->judge('setup.exe')->accepted);
$check('K caseAdded', $macros->caseAdded('office-macros') && !$macros->caseAdded('office-objects'));

$off = new FileKindRules(['pdf' => 'off']);
$v = $off->judge('a.pdf');
$check('K a switched-off starting kind refused', !$v->accepted && str_contains($v->refusal, 'not accepted on this site'));
$check('K switchedOff lists it', $off->switchedOff() === ['pdf']);

$forced = new FileKindRules(['php' => 'added', 'lnk' => 'added', '.htaccess' => 'added']);
$check('K a hand-written row cannot add php', !$forced->judge('x.php')->accepted);
$check('K a hand-written row cannot add lnk', !$forced->judge('x.lnk')->accepted);
$check('K a hand-written row cannot add .htaccess', !$forced->judge('.htaccess')->accepted);
$check('K isAdded false for refused', !$forced->isAdded('php'));

$check('K blocked: php always', $none->blocked('php') && $exe->blocked('php') && $forced->blocked('php'));
$check('K blocked: exe until added', $none->blocked('exe') && !$exe->blocked('exe'));
$check('K blocked: docm until the case is added', $none->blocked('docm') && !$macros->blocked('docm'));
$check('K blocked: pdf never', !$none->blocked('pdf'));
$check('K blocked: an unknown ending is not', !$none->blocked('xyz'));

$a = FileKindRules::addable('php');
$check('K addable php: refused', $a['state'] === 'refused');
$a = FileKindRules::addable('.Library-MS');
$check('K addable .Library-MS: refused', $a['state'] === 'refused' && $a['key'] === 'library-ms');
$a = FileKindRules::addable('.EXE');
$check('K addable .EXE: warning, key exe', $a['state'] === 'warning' && $a['key'] === 'exe' && $a['reason'] !== '');
$a = FileKindRules::addable('docm');
$check('K addable docm: the macros case', $a['state'] === 'warning' && $a['key'] === 'case:office-macros');
$a = FileKindRules::addable('case:office-objects');
$check('K addable case:office-objects: warning', $a['state'] === 'warning');
$check('K the old case name is gone', FileKindRules::addable('case:rtf-objects')['state'] === 'bad');
$check('K refuse list marks never', $none->judge('x.php')->never && $none->judge('.htaccess')->never && !$none->judge('setup.exe')->never && !$none->judge('README')->never);
$a = FileKindRules::addable('case:nothing');
$check('K addable case:nothing: bad', $a['state'] === 'bad');
$a = FileKindRules::addable('pdf');
$check('K addable pdf: starting', $a['state'] === 'starting');
$a = FileKindRules::addable('abc');
$check('K addable abc: plain', $a['state'] === 'plain' && $a['key'] === 'abc');
foreach (['a b', '', '-x', str_repeat('a', 21), 'p.df', "\u{0430}bc"] as $bad)
	{
	$check('K addable "' . $bad . '": bad', FileKindRules::addable($bad)['state'] === 'bad');
	}

$check('K added() lists keys', (new FileKindRules(['exe' => 'added', 'case:office-macros' => 'added', 'pdf' => 'off']))->added() === ['case:office-macros', 'exe']);

// ------------------------------------------------------------ Z C O V F

require $basePath . '/tests/c4-readers.php';

// ------------------------------------------------------ N L T X E P I H

require $basePath . '/tests/c4-intake.php';

// ------------------------------------------------------ Q D R M U A

require $basePath . '/tests/c4-stores.php';

// ------------------------------------------------------- W 1 2 3 G

require $basePath . '/tests/c4-service.php';

// ------------------------------------------------------------------ Y

require $basePath . '/tests/c4-send.php';

// ------------------------------------------------------------------ J

require $basePath . '/tests/c4-links.php';

// ----------------------------------------------------------------- K2

require $basePath . '/tests/c4-files.php';

// ------------------------------------------------------------------ AV

require $basePath . '/tests/c4-clamd.php';

// ------------------------------------------------------------------ SF

require $basePath . '/tests/c4-settings.php';

// ------------------------------------------------------------------ TL

require $basePath . '/tests/c4-tools.php';

// ------------------------------------------------------------------ end

echo 'c4-selftest (PHP ' . PHP_VERSION . "): {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
