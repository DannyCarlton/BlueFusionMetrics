<?php
declare(strict_types=1);

/**
 * M2 self-test, part 3, section IL (M2 Part 6 step 6d, P6-Q1 to Q5 A and the
 * "Done either way"): importing questions into Learning's own quiz through
 * core's "Import questions" page, as a teacher does, then the quiz's pages
 * as the teacher and a pupil see them. IR holds the readers to a sample of
 * each format and IP the page with a throwaway module; this section is the
 * real module. modules-src/learn/ is uploaded under the throwaway id zqlm
 * (as LQ uploads it as zqln). Check names start IL.
 *
 *   accept    (child) the copy accepted and switched on
 *   quizzes   (child, Tess) a quiz on each of three lessons, by "Add a quiz";
 *             the import page's Help opens Importing questions (U1 decisions
 *             item 7: module.json `help` `import`)
 *   real      (child, Tess) one of your real quiz files (SystematicTheology.us
 *             p3s3c7, which has choices over 200 characters) read and
 *             confirmed: every question and choice as in the file, character
 *             for character, numbered 1 on, each row's log line, core's one
 *             line and record
 *   realdraw  (child, Tess) the quiz's teacher page: the questions in the
 *             file's order, "(4 choices, 1 right)" each, and its writing
 *             checks the same as the review showed before the save
 *   bank      (child, Tess) a Moodle XML bank written for this test (two
 *             categories, HTML, entities, a script, TeX, feedback, the stock
 *             feedback lines, a true/false, a description, two pictures, part
 *             marks, five choices, two right, an essay, a choice over 200
 *             characters): the review; Week 1 into the second lesson's quiz,
 *             Week 2 into the third's; nothing refused saved
 *   csv       (child, Tess) a CSV question list whose cells start = + - @ and
 *             hold a <script>, into the second quiz after the bank's four
 *   bankdraw  (child, Tess) the second quiz's page and a question's page:
 *             every such text drawn as text (escaped), nothing run
 *   crafted   (child, Tess) through the page: a UTF-16 XML with a DOCTYPE and
 *             an external entity (422, nothing kept); an XInclude of a file on
 *             the server (not followed: the question's text is empty, the
 *             choice keeps only its own letter); a bank of 143 questions in two
 *             categories (the review warns; the confirm of both refused, 422,
 *             nothing saved; the small one saved)
 *   midsave   (child, Tess) a save that fails on question 2's third choice
 *             (an empty one; then one of 501 characters), after question 1,
 *             question 2 and two of its choices were written: nothing saved
 *             at all, Learning's rows, lines, core's record and line
 *   pupil     (child, Pam: takes courses, does not teach) the import page and
 *             its POST 403; "Start the quiz" on the first lesson
 *   pupilquiz (child, Pam) her quiz page: every imported question with its
 *             four choices
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "IL <passed> <failed>". Needs L830's path to SystematicTheology.us.
 * Everything is removed at the end, and anything a crashed run left is
 * removed first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\Import\ImportRefused;
use Bfm\Core\Modules\Import\ImportStore;
use Bfm\Core\Modules\Import\QuestionText;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const IL_PASSWORD = 'Right-pass-m2p6d';
const IL_ID       = 'zqlm';
const IL_REAL     = 'C:/home/systematictheology/systematictheology.us/public_html/data/quizzes/p3s3c7.json';
const IL_WEEK1    = 'Default for Church History / Week 1: The early church';
const IL_WEEK2    = 'Default for Church History / Week 2: Scripture';

$stages = ['accept', 'quizzes', 'real', 'realdraw', 'bank', 'csv', 'bankdraw', 'crafted', 'midsave', 'pupil', 'pupilquiz'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-import.php [' . implode('|', $stages) . " <context file>]\n";
	exit(2);
	}

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, $mode): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  IL ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 1200) . ')' : '') . "\n";
	};

$rmTree = static function (string $dir): void
	{
	if (!is_dir($dir))
		{
		return;
		}

	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $item)
		{
		$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}

	@rmdir($dir);
	};

$json = static fn (array $d): string => json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$cfg = bfm_config();

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

/** modules-src/learn/ copied to $dir with the id rewritten to zqlm, as section LA copies it. */
$copyAs = static function (string $dir) use ($basePath): int
	{
	$src = $basePath . DIRECTORY_SEPARATOR . 'modules-src' . DIRECTORY_SEPARATOR . 'learn';
	$n   = 0;
	$it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));

	foreach ($it as $f)
		{
		$rel  = substr($f->getPathname(), strlen($src) + 1);
		$to   = $dir . DIRECTORY_SEPARATOR . $rel;
		$text = (string) file_get_contents($f->getPathname());

		if (preg_match('/\.(json|cbs|md)\z/', $rel) === 1)
			{
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . IL_ID . '"', IL_ID . '.', IL_ID . '_', '/' . IL_ID . '/', 'help:' . IL_ID . '/'], $text);
			}

		if (!is_dir(dirname($to)))
			{
			mkdir(dirname($to), 0775, true);
			}

		file_put_contents($to, $text);
		$n++;
		}

	return $n;
	};

$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-import');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id));

/** A long right answer: Learning's choice holds 500 characters since 0.13.0 (P6-Q2 A); the old column held 200. */
$long = 'Justification is the gracious act of God by which, on the ground of the perfect righteousness of Christ imputed to the sinner'
	. ' and received by faith alone, He declares the sinner righteous before the law, pardoning all sins and accepting him as righteous'
	. ' in His sight.';

/** The Moodle XML bank written for this test, laid out as Moodle 4 exports one. */
$bank = str_replace('@LONG@', $long, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<quiz>
<!-- question: 0  -->
  <question type="category">
    <category>
      <text>$course$/top/Default for Church History/Week 1: The early church</text>
    </category>
    <info format="moodle_auto_format">
      <text>Questions for the first week.</text>
    </info>
    <idnumber></idnumber>
  </question>
<!-- question: 101  -->
  <question type="multichoice">
    <name>
      <text>Nicaea</text>
    </name>
    <questiontext format="html">
      <text><![CDATA[<p dir="ltr" style="text-align: left;">Which council met in <strong>325</strong>&nbsp;AD?<br></p>]]></text>
    </questiontext>
    <generalfeedback format="html">
      <text><![CDATA[<p>Nicaea was the first ecumenical council.</p>]]></text>
    </generalfeedback>
    <defaultgrade>1.0000000</defaultgrade>
    <penalty>0.3333333</penalty>
    <hidden>0</hidden>
    <idnumber></idnumber>
    <single>true</single>
    <shuffleanswers>true</shuffleanswers>
    <answernumbering>abc</answernumbering>
    <showstandardinstruction>0</showstandardinstruction>
    <correctfeedback format="html">
      <text>Your answer is correct.</text>
    </correctfeedback>
    <partiallycorrectfeedback format="html">
      <text>Your answer is partially correct.</text>
    </partiallycorrectfeedback>
    <incorrectfeedback format="html">
      <text>Your answer is incorrect.</text>
    </incorrectfeedback>
    <shownumcorrect/>
    <answer fraction="100" format="html">
      <text><![CDATA[<p dir="ltr">Nicaea</p>]]></text>
      <feedback format="html">
        <text></text>
      </feedback>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[<p dir="ltr">Chalcedon</p>]]></text>
      <feedback format="html">
        <text></text>
      </feedback>
    </answer>
    <answer fraction="-25" format="html">
      <text><![CDATA[<p dir="ltr">Ephesus</p>]]></text>
      <feedback format="html">
        <text></text>
      </feedback>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[<p dir="ltr">Constantinople</p>]]></text>
      <feedback format="html">
        <text></text>
      </feedback>
    </answer>
  </question>
<!-- question: 102  -->
  <question type="multichoice">
    <name>
      <text>Incarnation</text>
    </name>
    <questiontext format="html">
      <text><![CDATA[<p>Who wrote <em>On the Incarnation</em>?</p>]]></text>
    </questiontext>
    <generalfeedback format="html">
      <text></text>
    </generalfeedback>
    <single>true</single>
    <correctfeedback format="html">
      <text>Your answer is correct.</text>
    </correctfeedback>
    <answer fraction="100" format="html">
      <text>Athanasius</text>
      <feedback format="html">
        <text><![CDATA[<p>Yes, about 318.</p>]]></text>
      </feedback>
    </answer>
    <answer fraction="0" format="html">
      <text>Augustine</text>
    </answer>
    <answer fraction="0" format="html">
      <text>Origen</text>
    </answer>
    <answer fraction="0" format="html">
      <text>Tertullian</text>
    </answer>
  </question>
<!-- question: 103  -->
  <question type="multichoice">
    <questiontext format="html">
      <text><![CDATA[<p>Which tag is &lt;b&gt;bold&lt;/b&gt;?<script>alert(1)</script></p>]]></text>
    </questiontext>
    <single>true</single>
    <answer fraction="100" format="html">
      <text><![CDATA[&lt;b&gt;]]></text>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[&lt;i&gt;]]></text>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[&lt;u&gt;]]></text>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[&lt;s&gt;]]></text>
    </answer>
  </question>
<!-- question: 104  -->
  <question type="truefalse">
    <questiontext format="html">
      <text>The earth is flat.</text>
    </questiontext>
    <answer fraction="0" format="moodle_auto_format">
      <text>true</text>
    </answer>
    <answer fraction="100" format="moodle_auto_format">
      <text>false</text>
    </answer>
  </question>
<!-- question: 105  -->
  <question type="description">
    <questiontext format="html">
      <text><![CDATA[<p>Read chapter one before these questions.</p>]]></text>
    </questiontext>
  </question>
<!-- question: 106  -->
  <question type="multichoice">
    <questiontext format="html">
      <text><![CDATA[<p>Which city is marked?</p><p><img src="@@PLUGINFILE@@/map.png" alt="a map"></p>]]></text>
    </questiontext>
    <answer fraction="100"><text>Rome</text></answer>
    <answer fraction="0"><text>Antioch</text></answer>
    <answer fraction="0"><text>Alexandria</text></answer>
    <answer fraction="0"><text>Jerusalem</text></answer>
  </question>
<!-- question: 107  -->
  <question type="multichoice">
    <questiontext format="html">
      <text>What is $$x^2$$ when x = 3?</text>
    </questiontext>
    <answer fraction="100"><text>9</text></answer>
    <answer fraction="0"><text>6</text></answer>
    <answer fraction="0"><text>3</text></answer>
    <answer fraction="0"><text>27</text></answer>
  </question>
<!-- question: 0  -->
  <question type="category">
    <category>
      <text>$course$/top/Default for Church History/Week 2: Scripture</text>
    </category>
  </question>
<!-- question: 201  -->
  <question type="multichoice">
    <questiontext format="plain_text">
      <text>Which book comes first in the New Testament?</text>
    </questiontext>
    <answer fraction="100"><text>Matthew</text></answer>
    <answer fraction="0"><text>Mark</text></answer>
    <answer fraction="0"><text>Luke</text></answer>
    <answer fraction="0"><text>John</text></answer>
  </question>
<!-- question: 202  -->
  <question type="multichoice">
    <questiontext format="html">
      <text>Name two Gospels.</text>
    </questiontext>
    <single>false</single>
    <answer fraction="50"><text>Matthew</text></answer>
    <answer fraction="50"><text>Mark</text></answer>
    <answer fraction="-100"><text>Acts</text></answer>
    <answer fraction="-100"><text>Romans</text></answer>
  </question>
<!-- question: 203  -->
  <question type="multichoice">
    <questiontext format="html">
      <text>Which letter did Paul write from prison?</text>
    </questiontext>
    <answer fraction="100"><text>Philippians</text></answer>
    <answer fraction="0"><text>Romans</text></answer>
    <answer fraction="0"><text>Galatians</text></answer>
    <answer fraction="0"><text>1 Corinthians</text></answer>
    <answer fraction="0"><text>Titus</text></answer>
  </question>
<!-- question: 204  -->
  <question type="essay">
    <questiontext format="html">
      <text>Discuss the canon.</text>
    </questiontext>
  </question>
<!-- question: 205  -->
  <question type="multichoice">
    <questiontext format="html">
      <text><![CDATA[<p>Which manuscript is shown?</p>]]></text>
      <file name="codex.png" path="/" encoding="base64">iVBORw0KGgo=</file>
    </questiontext>
    <answer fraction="100"><text>Sinaiticus</text></answer>
    <answer fraction="0"><text>Vaticanus</text></answer>
    <answer fraction="0"><text>Alexandrinus</text></answer>
    <answer fraction="0"><text>Bezae</text></answer>
  </question>
<!-- question: 206  -->
  <question type="multichoice">
    <questiontext format="html">
      <text>Which best states justification by faith?</text>
    </questiontext>
    <answer fraction="100"><text>@LONG@</text></answer>
    <answer fraction="0"><text>Justification is a process by which a person is made holy over a lifetime.</text></answer>
    <answer fraction="0"><text>Justification is earned by keeping the law.</text></answer>
    <answer fraction="0"><text>Justification is the same as baptism.</text></answer>
  </question>
<!-- question: 207  -->
  <question type="multichoice">
    <questiontext format="html">
      <text>Who wrote the letter to the Hebrews?</text>
    </questiontext>
    <answer fraction="100"><text>Paul</text></answer>
    <answer fraction="100"><text>Apollos</text></answer>
    <answer fraction="0"><text>Peter</text></answer>
    <answer fraction="0"><text>James</text></answer>
  </question>
</quiz>
XML);

/** What Week 1 and Week 2 bring in: [question, [choices], index of the right one]. */
$week1 = [
	['Which council met in 325 AD?', ['Nicaea', 'Chalcedon', 'Ephesus', 'Constantinople'], 0],
	['Who wrote On the Incarnation?', ['Athanasius', 'Augustine', 'Origen', 'Tertullian'], 0],
	['Which tag is <b>bold</b>?', ['<b>', '<i>', '<u>', '<s>'], 0],
	['What is $$x^2$$ when x = 3?', ['9', '6', '3', '27'], 0],
	];
$week2 = [
	['Which book comes first in the New Testament?', ['Matthew', 'Mark', 'Luke', 'John'], 0],
	['Which best states justification by faith?', [$long, 'Justification is a process by which a person is made holy over a lifetime.',
		'Justification is earned by keeping the law.', 'Justification is the same as baptism.'], 0],
	];

/** The CSV question list: cells a spreadsheet would run, and markup. */
$csv = "question,right,wrong,wrong,wrong\n"
	. "=1+1 is what?,=SUM(A1:A2),+cmd|' /C calc'!A0,-2+3,\"@HYPERLINK(\"\"http://example.test\"\")\"\n"
	. "<script>alert(1)</script> in a cell?,<b>right</b>,w1,w2,w3\n";
$csvRows = [
	['=1+1 is what?', ['=SUM(A1:A2)', "+cmd|' /C calc'!A0", '-2+3', '@HYPERLINK("http://example.test")'], 0],
	['<script>alert(1)</script> in a cell?', ['<b>right</b>', 'w1', 'w2', 'w3'], 0],
	];

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'IL-' . $mode . " 0 1\n";
		exit(1);
		}

	$a    = (int) $ctx['account'];
	$mods = (string) $ctx['mods'];

	try
		{
		if ($mode === 'accept')
			{
			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(IL_ID, IL_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . IL_ID . ')', ($done['id'] ?? '') === IL_ID,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(IL_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/module-import.php';

			$who  = in_array($mode, ['pupil', 'pupilquiz'], true) ? 'pam' : 'tess';
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process (one request in a browser).
			$c    = $as($a, (int) $ctx[$who], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$base = '/projects/' . $P . '/' . IL_ID . '/';

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-import'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . IL_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => IL_ID, 'path' => $path]);
				};
			$hit = static function (callable $fn): array
				{
				try
					{
					$r = $fn();

					return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'), 'thrown' => ''];
					}
				catch (NotFound)
					{
					return ['status' => 404, 'body' => '', 'location' => '', 'thrown' => '404'];
					}
				catch (Forbidden)
					{
					return ['status' => 403, 'body' => '', 'location' => '', 'thrown' => '403'];
					}
				catch (\Throwable $e)
					{
					return ['status' => 0, 'body' => '', 'location' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at '
						. basename($e->getFile()) . ':' . $e->getLine()];
					}
				};
			$get  = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			$send = static fn (string $path, string $action, int $n, array $fields = []): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => (string) $n]
				+ $fields), $deps));
			$flat = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr($flat($r['body']), 0, 800);
			$opened = static fn (array $r, string $page): int => $r['status'] === 303
				&& preg_match('~\A' . preg_quote($base . $page . '/', '~') . '(\d+)\?done=saved\z~', $r['location'], $m) === 1 ? (int) $m[1] : 0;
			$importUri = static fn (int $z): string => '/projects/' . $P . '/rows/' . IL_ID . '/quiz/' . $z . '/import';
			$route     = static fn (int $z): array => ['id' => (string) $P, 'module' => IL_ID, 'table' => 'quiz', 'row' => (string) $z];
			$importGet = static fn (int $z): array => $hit(static fn (): Response => module_import_page((new Request('GET', $importUri($z), [], [],
				['REQUEST_METHOD' => 'GET'] + $server, [], $app))->withRouteParams($route($z)), $deps));
			$postAt = static fn (int $z, array $post): array => $hit(static fn (): Response => module_import_read(new Request('POST',
				$importUri($z), [], $post, ['REQUEST_METHOD' => 'POST'] + $server, [], $app, $route($z), []), $deps));

			$store  = ImportStore::forPackage($basePath);
			$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-il-' . $mode . '-' . bin2hex(random_bytes(4));
			mkdir($tmpDir, 0775, true);
			$tokens = [];
			/** A file arriving at the import page, as the POST hands it on after PHP's upload checks. */
			$take = static function (int $z, string $name, string $bytes) use ($hit, $deps, $P, $tmpDir, &$tokens): array
				{
				$imp  = $deps->modulePages()->importPage($P, IL_ID, 'quiz', $z);
				$path = $tmpDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(4));
				file_put_contents($path, $bytes);
				$r = $hit(static fn (): Response => module_import_take($deps, $imp, $path, $name));

				if (preg_match('~data-import-token="([0-9a-f]{32})"~', $r['body'], $m) === 1)
					{
					$tokens[] = $m[1];
					$r['token'] = $m[1];
					}

				return $r;
				};
			$rowsOf = static function (int $quiz) use ($pdo, $a): array
				{
				$s = $pdo->prepare('SELECT id, title, position FROM m_zqlm_question WHERE account_id = ? AND quiz = ? AND deleted_at IS NULL'
					. ' ORDER BY position, id');
				$s->execute([$a, $quiz]);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			/** A quiz as [question, [choices in order], index of the right one], from its rows. */
			$quizAs = static function (int $quiz) use ($pdo, $a, $rowsOf): array
				{
				$out = [];

				foreach ($rowsOf($quiz) as $q)
					{
					$s = $pdo->prepare('SELECT text, correct FROM m_zqlm_choice WHERE account_id = ? AND question = ? AND deleted_at IS NULL ORDER BY id');
					$s->execute([$a, (int) $q['id']]);
					$ch    = $s->fetchAll(\PDO::FETCH_ASSOC);
					$right = array_keys(array_filter(array_map('intval', array_column($ch, 'correct'))));
					$out[] = [(string) $q['title'], array_column($ch, 'text'), count($right) === 1 ? $right[0] : $right];
					}

				return $out;
				};
			$count = static function (string $sql, array $p = []) use ($pdo): int
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return (int) $s->fetchColumn();
				};
			$logged  = static fn (string $action): int => $count('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = ?', [$a, $action]);
			$records = static function () use ($pdo, $a): array
				{
				$s = $pdo->prepare("SELECT * FROM question_imports WHERE account_id = ? AND module_id = '" . IL_ID . "' ORDER BY id");
				$s->execute([$a]);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$section = static fn (string $html): string => preg_match('~<section class="quiz-check">.*?</section>~s', $html, $m) === 1 ? $m[0] : '';
			$out     = [];

			try
				{
				if ($mode === 'quizzes')
					{
					foreach ([1, 2, 3] as $k)
						{
						$r = $send('teach/lesson/' . (int) $ctx['l' . $k], 'add_quiz', 1, ['f_title' => ['Divergent theories', 'Church history',
							'Scripture'][$k - 1] . ' quiz']);
						$out['z' . $k] = $opened($r, 'teach/quiz');
						$check('"Add a quiz" on lesson ' . $k . '\'s Teach page opens the new quiz', $out['z' . $k] > 0, $text($r));
						}

					$c->get(\Bfm\Core\Http\CurrentRoute::class)->set('module.row.import', $route($out['z1']));
					$r = $importGet($out['z1']);
					$check('... and its Help link opens Learning\'s Importing questions topic (U1 decisions item 7)',
						preg_match('~class="nav-link site-help" href="[^"]*/help/' . IL_ID . '/import-questions\?p=' . $P . '"~', $r['body']) === 1,
						preg_match('~class="nav-link site-help" href="([^"]+)"~', $r['body'], $hm) === 1 ? $hm[1] : 'no Help link');
					$check('the first quiz\'s import page draws for Tess (200): Learning\'s quiz, 0 questions, 5 MB and 140 at a time',
						$r['status'] === 200 && str_contains($flat($r['body']), 'which holds 0 questions now.')
						&& str_contains($flat($r['body']), 'At most 5 MB and 140 questions at a time.'), $text($r));
					$imp = $deps->modulePages()->importPage($P, IL_ID, 'quiz', $out['z1']);
					$check('... the reader holds a question to Learning\'s 2 to 500 characters and a choice to 1 to 500 (0.13.0, P6-Q2 A)',
						($imp['lengths'] ?? null) === ['question' => [2, 500], 'choice' => [1, 500]], json_encode($imp['lengths'] ?? null));
					}
				elseif (($mode === 'real' || $mode === 'realdraw') && !is_file(IL_REAL))
					{
					// Danny's real quiz file is on L830 only (E2 Part 4): elsewhere (the
					// Linux trial, CI) these two stages are skipped and said, not failed.
					echo '  SKIP  IL ' . $mode . ': the real file ' . IL_REAL . " is on L830 only\n";
					if ($mode === 'real')
						{
						$out['n1'] = 0;
						}
					}
				elseif ($mode === 'real')
					{
					$z     = (int) $ctx['z1'];
					$bytes = (string) @file_get_contents(IL_REAL);
					$file  = json_decode($bytes, true);
					$want  = [];

					foreach ((array) ($file['questions'] ?? []) as $q)
						{
						$want[] = [(string) $q['question'], array_map('strval', (array) $q['options']), (int) $q['correct']];
						}

					$n       = count($want);
					$longest = max(array_map(static fn (array $q): int => max(array_map(static fn (string $o): int => mb_strlen($o, 'UTF-8'), $q[1])),
						$want ?: [['', ['']]]));
					$check('your file p3s3c7.json is read on L830: ' . $n . ' questions, a choice of ' . $longest . ' characters (over the old 200, why'
						. ' it was chosen)', $n >= 10 && $longest > 200, IL_REAL);

					$r    = $take($z, 'p3s3c7.json', $bytes);
					$body = $r['body'];
					$tok  = (string) ($r['token'] ?? '');
					$check('the review (200): "Read as your quiz JSON: ' . ($file['title'] ?? '') . '. ' . $n . ' questions can come in." none refused',
						$r['status'] === 200 && $tok !== '' && str_contains($flat($body), 'Read as your quiz JSON: ' . (string) ($file['title'] ?? '') . '. '
						. $n . ' questions can come in. ') && !str_contains($body, 'import-refused'), $text($r));
					$check('... no categories to choose, ' . $n . ' would come in after 0, nothing drawn, no "imported before"',
						!str_contains($body, 'name="categories[]"') && str_contains($flat($body), $n . ' questions would come in, numbered after the 0'
						. ' questions the quiz holds now.') && !str_contains($body, '(drawn)') && !str_contains($body, 'import-before'), $text($r));
					$check('... the writing checks for the questions coming in, and none for a whole quiz (it holds none)',
						$section($body) !== '' && substr_count($body, '<section class="quiz-check">') === 1, $text($r));
					$out['realCheck'] = $section($body);

					$r = $postAt($z, ['token' => $tok, 'step' => 'confirm']);
					$check('the confirm (200): "Saved ' . $n . ' questions and ' . (4 * $n) . ' choices into the quiz, numbered 1 to ' . $n . '."',
						$r['status'] === 200 && str_contains($flat($r['body']), 'Imported from p3s3c7.json Saved ' . $n . ' questions and ' . (4 * $n)
						. ' choices into the quiz, numbered 1 to ' . $n . '.'), $text($r));
					$got   = $quizAs($z);
					$wrong = [];

					foreach ($want as $i => $q)
						{
						if (($got[$i] ?? null) !== $q)
							{
							$wrong[] = 'question ' . ($i + 1) . ': ' . json_encode($got[$i] ?? null, JSON_UNESCAPED_UNICODE);
							}
						}

					$check('Learning\'s quiz is the file, character for character: ' . $n . ' questions in its order, each with its four options in'
						. ' order and only the file\'s right one ticked', count($got) === $n && $wrong === [], count($got) . ' | '
						. implode(' | ', array_slice($wrong, 0, 3)));
					$check('... numbered 1 to ' . $n, array_map('intval', array_column($rowsOf($z), 'position')) === range(1, $n));
					$check('... the long choices whole: ' . $longest . ' characters saved', $count('SELECT MAX(CHAR_LENGTH(text)) FROM m_zqlm_choice'
						. ' WHERE account_id = ?', [$a]) === $longest);
					$check('each row\'s own line in Learning\'s words: ' . $n . ' question lines, ' . (4 * $n) . ' choice lines; core\'s one line',
						$logged(IL_ID . '.question.added') === $n && $logged(IL_ID . '.choice.added') === 4 * $n
						&& $logged('module.questions_imported') === 1);
					$rec = $records();
					$check('core\'s record: the quiz, the file\'s name and SHA-256, Tess, the counts, no categories', count($rec) === 1
						&& (int) $rec[0]['quiz_id'] === $z && $rec[0]['file_name'] === 'p3s3c7.json' && $rec[0]['file_sha256'] === hash('sha256', $bytes)
						&& (int) $rec[0]['user_id'] === (int) $ctx['tess'] && (int) $rec[0]['question_count'] === $n
						&& (int) $rec[0]['choice_count'] === 4 * $n && (int) $rec[0]['refused_count'] === 0
						&& json_decode((string) $rec[0]['categories'], true) === [], json_encode($rec));
					$check('the kept file removed', $store->find($tok, $a, (int) $ctx['tess']) === null);
					$out['n1'] = $n;
					}
				elseif ($mode === 'realdraw')
					{
					$z    = (int) $ctx['z1'];
					$file = json_decode((string) @file_get_contents(IL_REAL), true);
					$r    = $get('teach/quiz/' . $z);
					preg_match_all('~<li class="question"><a href="\.\./question/\d+">(.*?)</a> <span class="counts">\((\d+) choices, (\d+)'
						. ' right\)</span>~s', $r['body'], $lm, PREG_SET_ORDER);
					$titles = array_map(static fn (array $q): string => (string) $q['question'], (array) ($file['questions'] ?? []));
					$check('the quiz\'s teacher page (200) lists the ' . count($titles) . ' questions in the file\'s order, each "(4 choices, 1 right)"',
						$r['status'] === 200 && array_map(static fn (array $x): string => $flat($x[1]), $lm) === $titles
						&& array_unique(array_map(static fn (array $x): string => $x[2] . '/' . $x[3], $lm)) === ['4/1'], $text($r));
					$page = $section($r['body']);
					$check('... its writing checks are the review\'s, word for word (the review warned of what the quiz now shows)', $page !== ''
						&& $flat($page) === $flat((string) ($ctx['realCheck'] ?? '')), $flat($page) . ' || ' . $flat((string) ($ctx['realCheck'] ?? '')));
					}
				elseif ($mode === 'bank')
					{
					$z2   = (int) $ctx['z2'];
					$z3   = (int) $ctx['z3'];
					$r    = $take($z2, 'church history.xml', $bank);
					$body = $r['body'];
					$f    = $flat($body);
					$tok  = (string) ($r['token'] ?? '');
					$check('the bank\'s review (200): "Read as Moodle XML. 6 questions can come in; 7 cannot; 1 skipped (text with no answers)."',
						$r['status'] === 200 && $tok !== '' && str_contains($f, 'Read as Moodle XML. 6 questions can come in; 7 cannot; 1 skipped (text'
						. ' with no answers).'), $text($r));
					$check('... the two categories by their names, each ticked, with its counts',
						str_contains($body, 'name="categories[]" value="0" checked> ' . IL_WEEK1 . ': 4 can come in, 2 cannot</label>')
						&& str_contains($body, 'name="categories[]" value="1" checked> ' . IL_WEEK2 . ': 2 can come in, 5 cannot</label>'), $body);
					$check('... 2 questions had feedback, which is not kept (Moodle\'s stock "Your answer is correct." lines not counted)',
						str_contains($f, '2 questions had feedback, which is not kept.'), $f);
					$refusals = [
						'The earth is flat.'                       => 'it is a true/false question',
						'Which city is marked?'                    => 'it has a picture',
						'Name two Gospels.'                        => 'choice 1 is worth 50% (part marks)',
						'Which letter did Paul write from prison?' => '5 choices; a question needs exactly four',
						'Discuss the canon.'                       => 'it is an essay question',
						'Which manuscript is shown?'               => 'it has a picture',
						'Who wrote the letter to the Hebrews?'     => '2 choices are marked right; exactly one may be',
						];
					$missing = [];

					foreach ($refusals as $qt => $why)
						{
						if (preg_match('~Line \d+ \("' . preg_quote($qt, '~') . '"\): ' . preg_quote($why, '~') . '\.~', $f) !== 1)
							{
							$missing[] = $qt;
							}
						}

					$check('... each one not brought in by its line, text and reason (true/false, two pictures, part marks, five choices, an essay, two'
						. ' right)', $missing === [], implode(' | ', $missing) . ' || ' . $f);
					$check('... the question text made plain (tags gone, entities read, the script and its words removed), drawn escaped',
						str_contains($f, 'Which council met in 325 AD?') && str_contains($body, 'Which tag is &lt;b&gt;bold&lt;/b&gt;?')
						&& !str_contains($body, '<script>alert') && !str_contains($f, 'alert(1)') && str_contains($f, 'What is $$x^2$$ when x = 3?'),
						substr($f, 0, 1200));

					$r = $postAt($z2, ['token' => $tok, 'step' => 'confirm', 'categories' => ['0']]);
					$check('Week 1 confirmed into the second lesson\'s quiz (200): 4 questions and 16 choices, numbered 1 to 4', $r['status'] === 200
						&& str_contains($flat($r['body']), 'Saved 4 questions and 16 choices into the quiz, numbered 1 to 4.'), $text($r));
					$check('... Learning\'s quiz holds exactly Week 1\'s four, as plain text, each with its right one', $quizAs($z2) === $week1,
						json_encode($quizAs($z2), JSON_UNESCAPED_UNICODE));

					$r   = $take($z3, 'church history.xml', $bank);
					$tk3 = (string) ($r['token'] ?? '');
					$check('the same bank read for the third lesson\'s quiz: no "imported before" (another quiz)', $r['status'] === 200 && $tk3 !== ''
						&& !str_contains($r['body'], 'import-before'), $text($r));
					$r = $postAt($z3, ['token' => $tk3, 'step' => 'confirm', 'categories' => ['1']]);
					$check('Week 2 confirmed into it (200): 2 questions and 8 choices, numbered 1 to 2', $r['status'] === 200
						&& str_contains($flat($r['body']), 'Saved 2 questions and 8 choices into the quiz, numbered 1 to 2.'), $text($r));
					$check('... the third quiz holds Week 2\'s two, the long right answer whole (' . mb_strlen($long, 'UTF-8') . ' characters)',
						$quizAs($z3) === $week2 && mb_strlen($long, 'UTF-8') > 200, json_encode($quizAs($z3), JSON_UNESCAPED_UNICODE));
					$refusedText = array_keys($refusals);
					$saved       = $count('SELECT COUNT(*) FROM m_zqlm_question WHERE account_id = ? AND title IN ('
						. implode(',', array_fill(0, count($refusedText), '?')) . ')', array_merge([$a], $refusedText));
					$check('nothing the form would refuse was saved: none of the seven refused questions, and no description', $saved === 0
						&& $count('SELECT COUNT(*) FROM m_zqlm_question WHERE account_id = ? AND title LIKE ?', [$a, 'Read chapter one%']) === 0);
					$rec = $records();
					$check('two records for the bank, each naming its quiz and the category taken, each counting its category\'s refusals (2 and 5)',
						count($rec) === (is_file(IL_REAL) ? 3 : 2) && (int) $rec[count($rec) - 2]['quiz_id'] === $z2 && json_decode((string) $rec[count($rec) - 2]['categories'], true) === [IL_WEEK1]
						&& (int) $rec[count($rec) - 2]['refused_count'] === 2 && (int) $rec[count($rec) - 2]['skipped_count'] === 1 && (int) $rec[count($rec) - 1]['quiz_id'] === $z3
						&& json_decode((string) $rec[count($rec) - 1]['categories'], true) === [IL_WEEK2] && (int) $rec[count($rec) - 1]['refused_count'] === 5, json_encode($rec));
					}
				elseif ($mode === 'csv')
					{
					$z2  = (int) $ctx['z2'];
					$r   = $take($z2, 'formulas.csv', $csv);
					$tok = (string) ($r['token'] ?? '');
					$check('a CSV whose cells start = + - @ and hold markup: its review (200), 2 can come in, after the quiz\'s 4, drawn escaped',
						$r['status'] === 200 && $tok !== '' && str_contains($flat($r['body']), 'Read as a CSV of questions. 2 questions can come in.')
						&& str_contains($flat($r['body']), 'numbered after the 4 questions the quiz holds now.')
						&& !str_contains($r['body'], '<script>') && str_contains($r['body'], '&lt;script&gt;alert(1)&lt;/script&gt; in a cell?'), $text($r));
					$r = $postAt($z2, ['token' => $tok, 'step' => 'confirm']);
					$check('... confirmed (200): numbered 5 to 6', $r['status'] === 200 && str_contains($flat($r['body']),
						'Saved 2 questions and 8 choices into the quiz, numbered 5 to 6.'), $text($r));
					$check('... saved exactly as written, every leading = + - @ and the markup kept as text', array_slice($quizAs($z2), 4) === $csvRows,
						json_encode(array_slice($quizAs($z2), 4), JSON_UNESCAPED_UNICODE));
					$s = $pdo->prepare('SELECT id FROM m_zqlm_question WHERE account_id = ? AND quiz = ? AND position = 5');
					$s->execute([$a, $z2]);
					$out['formulaQ'] = (int) $s->fetchColumn();
					}
				elseif ($mode === 'bankdraw')
					{
					$z2 = (int) $ctx['z2'];
					$r  = $get('teach/quiz/' . $z2);
					preg_match_all('~<li class="question"><a href="\.\./question/\d+">(.*?)</a> <span class="counts">\((\d+) choices, (\d+)'
						. ' right\)</span>~s', $r['body'], $lm, PREG_SET_ORDER);
					$check('the second quiz\'s teacher page (200): its 6 questions in order, each "(4 choices, 1 right)"', $r['status'] === 200
						&& array_map(static fn (array $x): string => $flat($x[1]), $lm) === array_column(array_merge($week1, $csvRows), 0)
						&& array_unique(array_map(static fn (array $x): string => $x[2] . '/' . $x[3], $lm)) === ['4/1'], $text($r));
					$check('... the markup drawn as text (escaped), nothing to run', str_contains($r['body'], 'Which tag is &lt;b&gt;bold&lt;/b&gt;?')
						&& str_contains($r['body'], '&lt;script&gt;alert(1)&lt;/script&gt; in a cell?') && !str_contains($r['body'], '<script>alert'),
						$r['body']);
					$r = $get('teach/question/' . (int) $ctx['formulaQ']);
					$f = $flat($r['body']);
					$check('the formula question\'s page (200) shows each cell as written text', $r['status'] === 200 && str_contains($f, '=1+1 is what?')
						&& str_contains($f, '=SUM(A1:A2)') && str_contains($f, "+cmd|' /C calc'!A0") && str_contains($f, '-2+3')
						&& str_contains($f, '@HYPERLINK("http://example.test")') && !str_contains($r['body'], '<a href="http://example.test'), $text($r));
					}
				elseif ($mode === 'crafted')
					{
					$z3     = (int) $ctx['z3'];
					$secret = 'C:/Windows/win.ini';
					$heldAt = static fn (): int => count($rowsOf($z3));
					$was    = [$heldAt(), count($records())];

					$xxe = "\xFF\xFE" . mb_convert_encoding("<?xml version=\"1.0\" encoding=\"UTF-16\"?>\n<!DOCTYPE quiz [<!ENTITY xxe SYSTEM \"file:///"
						. $secret . "\">]>\n<quiz><question type=\"multichoice\"><questiontext><text>&xxe;</text></questiontext>"
						. "<answer fraction=\"100\"><text>a</text></answer><answer fraction=\"0\"><text>b</text></answer>"
						. "<answer fraction=\"0\"><text>c</text></answer><answer fraction=\"0\"><text>d</text></answer></question></quiz>\n", 'UTF-16LE', 'UTF-8');
					$r = $take($z3, 'evil16.xml', $xxe);
					$check('a UTF-16 XML with a DOCTYPE declaring an external entity: 422 above the form, nothing kept', $r['status'] === 422
						&& !isset($r['token']) && str_contains($flat($r['body']), 'The XML file declares a DOCTYPE, which Moodle never writes'), $text($r));

					$xi = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<quiz xmlns:xi=\"http://www.w3.org/2001/XInclude\">\n"
						. "<question type=\"multichoice\"><questiontext format=\"html\"><text><xi:include href=\"file:///" . $secret . "\" parse=\"text\"/>"
						. "</text></questiontext><answer fraction=\"100\"><text>a</text></answer><answer fraction=\"0\"><text>b</text></answer>"
						. "<answer fraction=\"0\"><text>c</text></answer><answer fraction=\"0\"><text>d</text></answer></question>\n"
						. "<question type=\"multichoice\"><questiontext format=\"html\"><text>Which letter is first?</text></questiontext>"
						. "<answer fraction=\"100\"><text>a</text></answer><answer fraction=\"0\"><text>b<xi:include href=\"file:///" . $secret
						. "\" parse=\"text\"/></text></answer><answer fraction=\"0\"><text>c</text></answer><answer fraction=\"0\"><text>d</text>"
						. "</answer></question>\n</quiz>\n";
					$r = $take($z3, 'include.xml', $xi);
					$f = $flat($r['body']);
					$check('an XInclude of a file on the server is not followed: the first question\'s text is empty (refused), the second\'s'
						. ' choice is "b" alone; nothing of the file appears', $r['status'] === 200 && str_contains($f, '1 question can come in; 1 cannot.')
						&& str_contains($f, ': the question is empty.') && str_contains($f, 'Which letter is first? a (the right answer) b c d')
						&& stripos($f, '[fonts]') === false && stripos($f, '16-bit') === false && stripos($f, '[extensions]') === false, $f);

					$gift = "\$CATEGORY: \$course\$/top/Big\n\n";

					for ($i = 1; $i <= 141; $i++)
						{
						$gift .= 'Big question ' . $i . " {=right ~one ~two ~three}\n\n";
						}

					$gift .= "\$CATEGORY: \$course\$/top/Small\n\nSmall question 1 {=right ~one ~two ~three}\n\nSmall question 2 {=right ~one ~two ~three}\n";
					$r   = $take($z3, 'too many.gift', $gift);
					$tok = (string) ($r['token'] ?? '');
					$check('a bank of 143 questions in two categories goes to the review (200), which says 143 would come in, more than 140',
						$r['status'] === 200 && $tok !== '' && str_contains($flat($r['body']), '143 questions would come in')
						&& str_contains($flat($r['body']), 'That is more than 140. Untick categories to bring the rest in next time.'), $text($r));
					$r = $postAt($z3, ['token' => $tok, 'step' => 'confirm', 'categories' => ['0', '1']]);
					$check('... its confirm with both ticked: 422, at most 140, nothing saved', $r['status'] === 422
						&& str_contains($flat($r['body']), 'The ticked categories hold 143 questions; at most 140 can be imported at once.')
						&& [$heldAt(), count($records())] === $was, $text($r));
					$r = $postAt($z3, ['token' => $tok, 'step' => 'confirm', 'categories' => ['1']]);
					$check('... with "Small" alone (200): its 2, numbered 3 to 4; one more record', $r['status'] === 200
						&& str_contains($flat($r['body']), 'Saved 2 questions and 8 choices into the quiz, numbered 3 to 4.') && $heldAt() === $was[0] + 2
						&& count($records()) === $was[1] + 1, $text($r));
					}
				elseif ($mode === 'midsave')
					{
					$z      = (int) $ctx['z1'];
					$four   = static fn (string $r): array => [['text' => $r, 'right' => true], ['text' => 'w1', 'right' => false],
						['text' => 'w2', 'right' => false], ['text' => 'w3', 'right' => false]];
					$counts = static fn (): array => [count($rowsOf($z)), $count('SELECT COUNT(*) FROM m_zqlm_question WHERE account_id = ?', [$a]),
						$count('SELECT COUNT(*) FROM m_zqlm_choice WHERE account_id = ?', [$a]), $logged(IL_ID . '.question.added'),
						$logged(IL_ID . '.choice.added'), $logged('module.questions_imported'), count($records())];
					$before = $counts();

					foreach (['an empty one' => '', 'one of 501 characters' => str_repeat('x', 501)] as $what => $bad)
						{
						$second = $four('r');
						$second[2]['text'] = $bad;
						$threw  = '';

						try
							{
							$deps->modulePages()->importSave($P, IL_ID, 'quiz', $z, [
								['where' => 'question 1 (line 2)', 'text' => 'A sound question?', 'choices' => $four('right')],
								['where' => 'question 2 (line 7)', 'text' => 'Its third choice is bad?', 'choices' => $second],
								], ['sha256' => str_repeat('d', 64), 'name' => 'half.json', 'refused' => 0, 'skipped' => 0, 'categories' => []]);
							}
						catch (ImportRefused $e)
							{
							$threw = $e->getMessage();
							}

						$check('a save failing on question 2\'s third choice (' . $what . '), after question 1, question 2 and two of its choices were'
							. ' written: refused naming the question and the choice, in the field rule\'s words', str_starts_with($threw,
							'Question 2 (line 7), choice 3: Choice: ') && str_ends_with($threw, 'Nothing was saved.'), $threw);
						$check('... and nothing saved at all: Learning\'s questions and choices, their lines, core\'s record and line', $counts() === $before,
							json_encode([$before, $counts()]));
						}

					$check('the real quiz still holds exactly the file\'s questions', count($rowsOf($z)) === (int) $ctx['n1']);
					}
				elseif ($mode === 'pupil')
					{
					$z = (int) $ctx['z1'];
					$check('Pam (takes courses, does not teach): the import page 403', $importGet($z)['status'] === 403);
					$check('... its POST with a token 403, before the token is looked at', $postAt($z, ['token' => str_repeat('ef', 16), 'step' => 'confirm'])
						['status'] === 403);
					$r = $send('lesson/' . (int) $ctx['l1'], 'start_quiz', 1, ['f_quiz' => (string) $z]);
					$out['sitting'] = $opened($r, 'quiz');
					$check('... "Start" on the first lesson opens her sitting of the imported quiz', $out['sitting'] > 0, $text($r));
					}
				elseif ($mode === 'pupilquiz')
					{
					$z    = (int) $ctx['z1'];
					$r    = $get('quiz/' . (int) $ctx['sitting']);
					$f    = $flat($r['body']);
					$file = json_decode((string) @file_get_contents(IL_REAL), true);
					$miss = [];

					foreach ((array) ($file['questions'] ?? []) as $i => $q)
						{
						foreach (array_merge([(string) $q['question']], array_map('strval', (array) $q['options'])) as $t)
							{
							if (!str_contains($f, QuestionText::squash($t)))
								{
								$miss[] = ($i + 1) . ': ' . mb_substr($t, 0, 60, 'UTF-8');
								}
							}
						}

					$check('her quiz page (200): one card a question (' . count((array) ($file['questions'] ?? [])) . '), every imported question and all'
						. ' four of its choices on it', $r['status'] === 200 && substr_count($r['body'], '<li class="card">')
						=== count((array) ($file['questions'] ?? [])) && $miss === [], $text($r) . ' | ' . implode(' | ', array_slice($miss, 0, 5)));
					}
				}
			finally
				{
				foreach ($tokens as $t)
					{
					$store->remove($t);
					}

				foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f)
					{
					@unlink($f);
					}

				@rmdir($tmpDir);
				}

			if ($out !== [])
				{
				file_put_contents((string) $argv[2], json_encode($out + $ctx));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'IL-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-il-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AIL-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-import.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return false;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return (int) $m[2] === 0;
	};

$c   = $services();
$pdo = $c->get(\PDO::class);

$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);
	return $s;
	};
$ins = static function (string $sql, array $p) use ($pdo): int
	{
	$pdo->prepare($sql)->execute($p);
	return (int) $pdo->lastInsertId();
	};
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

$clear = static function () use ($pdo): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlm\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules', 'question_imports'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqlm'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqlm'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqlm%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqlm.%'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqlm\\_%'");
	};

try
	{
	$clear();
	$copyAs($mods . DIRECTORY_SEPARATOR . IL_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning import', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(IL_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@il.local', 'Owen Owner', true);
	$tess = $person('tess@il.local', 'Tess Teacher', false);
	$pam  = $person('pam@il.local', 'Pam Pupil', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pam' => $pam];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Systematic Theology', '', IL_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pam, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], IL_ID . '.' . $perm]);
			}
		}

	$unit   = $ins('INSERT INTO m_zqlm_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'The work of Christ', $course, $tess]);
	$lesson = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqlm_lesson (account_id, title, body, position, unit, opens_after,'
		. ' course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NOW(), NOW())',
		[$a, $title, 'Read the chapter.', $pos, $unit, $course, $tess]);
	$ctx += ['course' => $course, 'l1' => $lesson('Divergent theories of the atonement', 1), 'l2' => $lesson('The early church', 2),
		'l3' => $lesson('Scripture', 3)];

	foreach (['quizzes', 'real', 'realdraw', 'bank', 'csv', 'bankdraw', 'crafted', 'midsave', 'pupil', 'pupilquiz'] as $stage)
		{
		$child($stage, $ctx);
		$back = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'context-' . $stage . '.json'), true);
		$ctx  = is_array($back) ? $back + $ctx : $ctx;
		}
	}
catch (\Throwable $e)
	{
	if ($pdo->inTransaction())
		{
		$pdo->rollBack();
		}

	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		$clear();

		if (isset($a))
			{
			bfm_selftest_purge($pdo, (int) $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $a]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqlm table, module row, import record, project of its kind or folder', (int) $one("SELECT COUNT(*) FROM"
		. " information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlm\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqlm'") === 0
		&& (int) $one("SELECT COUNT(*) FROM question_imports WHERE module_id = 'zqlm'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqlm\\_%'") === 0 && !is_dir($tmp));
	}

echo 'IL ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
