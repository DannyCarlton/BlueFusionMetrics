<?php
declare(strict_types=1);

/**
 * The updater's self-test (UPD; UPD-QUESTIONS-PROPOSED.md, Answers;
 * UPD-BUILDPLAN.md). No web: keys made here and thrown away, and a made-up
 * web reader. UP and UB need the database.
 *
 *   UK  the keys: two of ours fit, a short or broken one is refused, a copy
 *       without keys takes nothing
 *   UN  the update notice: read when signed by either key; refused when the
 *       signature, the text, the key or any field is wrong
 *   UW  whether this site can take it: version, PHP, MariaDB; small fixes
 *   UL  the list of shipped files: made, read, what changed, what dropped
 *
 *   UH  the https reader: which addresses it may open (nothing is opened)
 *   UC  looking for a version: what is kept, offered, and said when it fails
 *   UJ  the daily job: when it looks and when it does not
 *   UA  small fixes by themselves (Part 6): only a small fix, only at night,
 *       never past anything an Owner should see first, never again after it
 *       failed or the site went back from it; the Owners mailed once
 *   UP  against the database: Access > Updates and the Projects page's box,
 *       as the Owner of the first account and as everyone else
 *       (tests/update-pages.php)
 *   UB  the database backup and its way back, in e1-selftest's test
 *       database, claude_bfm_pptest (tests/update-backup.php)
 *   UR  an update from start to end, on a made-up site of a few files and the
 *       same test database: done, failed at each step, cut off
 *       (tests/update-run.php)
 *
 * Four parts, so a queue run stays well inside its 300 s: --part=1 runs all
 * but UB, --part=2 UB's round trip of the site's database, --part=3 a failed
 * update put back, --part=4 cut-offs and refusals (UPD Part 8: UB alone had
 * reached 295 s on L830); with none, all.
 *
 *   php bin\update-selftest.php [--part=1|2|3|4] [--no-db]
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("update-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Update\HttpsReader;
use Bfm\Core\Update\UpdateAuto;
use Bfm\Core\Update\UpdateFiles;
use Bfm\Core\Update\UpdateRun;
use Bfm\Core\Update\UpdateStarter;
use Bfm\Core\Update\ReleaseKeys;
use Bfm\Core\Update\ShippedFiles;
use Bfm\Core\Update\UpdateChecker;
use Bfm\Core\Update\UpdateFile;
use Bfm\Core\Update\UpdateJob;
use Bfm\Core\Update\UpdateRefused;
use Bfm\Core\Update\UpdateStore;
use Bfm\Core\Update\WebReader;

$started = microtime(true);
$pass    = 0;
$fail    = 0;
$section = '';

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$section): void
	{
	if ($ok)
		{
		$pass++;
		echo '  ok    ', $section, ' ', $name, "\n";
		return;
		}

	$fail++;
	echo '  FAIL  ', $section, ' ', $name, $detail !== '' ? " -- {$detail}" : '', "\n";
	};

// Windows PHP often has no openssl settings file: making a key needs one, reading never does.
$cnf = (string) tempnam(sys_get_temp_dir(), 'bfm');
file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n");
$made = static function (int $bits) use ($cnf): array
	{
	$key = openssl_pkey_new(['config' => $cnf, 'private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256']);

	if ($key === false)
		{
		throw new RuntimeException('openssl could not make a key: ' . openssl_error_string());
		}

	return [$key, (string) openssl_pkey_get_details($key)['key']];
	};

[$one, $onePub]     = $made(3072);
[$two, $twoPub]     = $made(3072);
[$other, $otherPub] = $made(3072);
[, $shortPub]       = $made(2048);
unlink($cnf);

// ------------------------------------------------------------------ UK

$section = 'UK';
$keys = ReleaseKeys::fromPems(['everyday' => $onePub, 'spare' => $twoPub]);
$idOf = static fn (string $pem): string => ReleaseKeys::id(openssl_pkey_get_public($pem));
$check('two keys are two ids of 16 hex digits', count($keys->ids()) === 2 && preg_match('/\A[0-9a-f]{16}\z/', $keys->ids()[0]) === 1);
$check('an id is the same from the private half', ReleaseKeys::id($one) === $idOf($onePub));

foreach (['a 2048-bit key' => $shortPub, 'text that is no key' => 'hello', 'an empty one' => ''] as $what => $pem)
	{
	$no = false;

	try
		{
		ReleaseKeys::fromPems(['everyday' => $pem]);
		}
	catch (RuntimeException $e)
		{
		$no = str_contains($e->getMessage(), 'release-keys.php');
		}

	$check("{$what} is refused", $no);
	}

while (openssl_error_string() !== false)
	{
	}

$shipped = ReleaseKeys::shipped();
$check('this copy ships with two keys, and they read', count($shipped->ids()) === 2, implode(', ', $shipped->ids()));
$check('neither is one made here', array_intersect($shipped->ids(), [ReleaseKeys::id($one), ReleaseKeys::id($two)]) === []);

// ------------------------------------------------------------------ UN

$section = 'UN';
$good = [
	'product'  => 'bluefusionmetrics',
	'version'  => '1.2.1',
	'released' => '2027-01-04',
	'from'     => '1.2.0',
	'zip'      => ['address' => 'https://github.com/DannyCarlton/BlueFusionMetrics/releases/download/v1.2.1/bluefusionmetrics-1.2.1.zip',
		'bytes' => 2600000, 'sha256' => str_repeat('ab', 32)],
	'php'      => ['min' => '8.1', 'below' => '8.6'],
	'mariadb'  => ['min' => '10.2.1'],
	'notes'    => "**Fixed**\n- A thing.",
	];

$sign = static function (mixed $in, OpenSSLAsymmetricKey $key, ?string $id = null, string $prefix = UpdateFile::PREFIX): string
	{
	$text = is_string($in) ? $in : (string) json_encode($in);
	openssl_sign($prefix . $text, $sig, $key, OPENSSL_ALGO_SHA256);

	return (string) json_encode(['format' => 1, 'signed' => base64_encode($text),
		'signatures' => [['key' => $id ?? ReleaseKeys::id($key), 'signature' => base64_encode($sig)]]]);
	};

$read = static function (string $json, ?ReleaseKeys $with = null) use ($keys): UpdateFile|string
	{
	try
		{
		return UpdateFile::read($json, $with ?? $keys);
		}
	catch (UpdateRefused $e)
		{
		return $e->getMessage();
		}
	};

$refuses = static function (string $name, string $json, string $part, ?ReleaseKeys $with = null) use ($read, $check): void
	{
	$got = $read($json, $with);
	$check($name, is_string($got) && str_contains($got, $part), is_string($got) ? $got : 'it was taken');
	};

$u = $read($sign($good, $one));
$check('signed with the everyday key: read', $u instanceof UpdateFile && $u->version === '1.2.1' && $u->zipBytes === 2600000 && $u->notes === $good['notes'], is_string($u) ? $u : '');
$s = $read($sign($good, $two));
$check('signed with the spare: read, and says by which', $s instanceof UpdateFile && $s->signedBy === ReleaseKeys::id($two), is_string($s) ? $s : '');

$own = $good;
$own['zip']['address'] = 'https://bluefusionmetrics.com/download/v1.2.1/bluefusionmetrics-1.2.1.zip';
$refuses('a zip on bluefusionmetrics.com: refused, GitHub only (Part 8c Q5)', $sign($own, $one), 'where its zip is');

$both = json_decode($sign($good, $other), true);
$both['signatures'][] = json_decode($sign($good, $two), true)['signatures'][0];
$check('two signatures, the second ours: read', $read((string) json_encode($both)) instanceof UpdateFile);

$unsigned = 'not signed by the maker';
$refuses("another's key", $sign($good, $other), $unsigned);
$refuses("another's key under our key's id", $sign($good, $other, ReleaseKeys::id($one)), $unsigned);
$refuses('our key under the other id of ours', $sign($good, $one, ReleaseKeys::id($two)), $unsigned);
$refuses('signed without the prefix (made for something else)', $sign($good, $one, null, ''), $unsigned);

$bent = json_decode($sign($good, $one), true);
$bent['signed'] = base64_encode(str_replace('1.2.1', '1.2.9', (string) base64_decode($bent['signed'])));
$refuses('the text changed after signing', (string) json_encode($bent), $unsigned);
$refuses('no signatures', (string) json_encode(['format' => 1, 'signed' => base64_encode('{}'), 'signatures' => []]), $unsigned);
$refuses('signatures that are not a list', (string) json_encode(['format' => 1, 'signed' => base64_encode('{}'), 'signatures' => 'x']), $unsigned);

$fifth = json_decode($sign($good, $one), true);
$fifth['signatures'] = array_merge(array_fill(0, 4, ['key' => 'x', 'signature' => 'eA==']), $fifth['signatures']);
$refuses('ours fifth in the list: only four are tried', (string) json_encode($fifth), $unsigned);

$refuses('a copy with no keys', $sign($good, $one), 'no keys', ReleaseKeys::fromPems([]));
$refuses('not JSON', '<!doctype html>', 'not an update notice');
$refuses('a later format, unsigned: not believed (Part 8c)', (string) json_encode(['format' => 2, 'anything' => 'x']), $unsigned);
$later = json_decode($sign($good, $one, null, UpdateFile::prefix(2)), true);
$later['format'] = 2;
$refuses('a later format, signed as one: upgrade by hand', (string) json_encode($later), 'by hand');
$later = json_decode($sign($good, $one), true);
$later['format'] = 2;
$refuses('a later format, signed as format 1: not signed', (string) json_encode($later), $unsigned);
$refuses('format 0', (string) json_encode(['format' => 0, 'signed' => '', 'signatures' => []]), 'not an update notice');
$check('the prefix of format 1 is PREFIX', UpdateFile::prefix(UpdateFile::FORMAT) === UpdateFile::PREFIX);
$refuses('65 KB', str_repeat(' ', UpdateFile::MAX_BYTES + 1), 'too large');
$refuses('signed, but not JSON inside', $sign('hello', $one), 'its text');

$faults = [
	['what it is for', ['product' => 'another']],
	['its version', ['version' => '1.2']],
	['its version', ['version' => '1.2.1-beta']],
	['its version', ['version' => "1.2.1\n"]],
	['its version', ['version' => '01.2.1']],
	['its version', ['version' => 1.2]],
	['the versions it updates', ['from' => null]],
	['its date', ['released' => 'today']],
	['where its zip is', ['zip' => ['address' => 'http://github.com/DannyCarlton/BlueFusionMetrics/releases/download/v1.2.1/bluefusionmetrics-1.2.1.zip'] + $good['zip']]],
	['where its zip is', ['zip' => ['address' => 'https://github.com/Someone/BlueFusionMetrics/releases/download/v1.2.1/bluefusionmetrics-1.2.1.zip'] + $good['zip']]],
	['where its zip is', ['zip' => ['address' => 'https://github.com/DannyCarlton/BlueFusionMetrics/releases/download/v1.2.0/bluefusionmetrics-1.2.0.zip'] + $good['zip']]],
	['where its zip is', ['zip' => ['address' => 'https://github.com/DannyCarlton/BlueFusionMetrics/releases/download/../../../x.zip'] + $good['zip']]],
	["its zip's size", ['zip' => ['bytes' => '2600000'] + $good['zip']]],
	["its zip's size", ['zip' => ['bytes' => UpdateFile::MAX_ZIP + 1] + $good['zip']]],
	["its zip's checksum", ['zip' => ['sha256' => str_repeat('AB', 32)] + $good['zip']]],
	['where its zip is', ['zip' => 'x']],
	['the PHP it needs', ['php' => ['min' => '8.1']]],
	['the MariaDB it needs', ['mariadb' => []]],
	['what changed', ['notes' => '']],
	['what changed', ['notes' => str_repeat('x', UpdateFile::MAX_NOTES + 1)]],
	];

foreach ($faults as $i => [$part, $change])
	{
	$refuses('signed, but with a fault: ' . $part . ' (' . ($i + 1) . ')', $sign($change + $good, $one), $part);
	}

// ------------------------------------------------------------------ UW

$section = 'UW';

if (!$u instanceof UpdateFile)
	{
	$check('the notice read above', false);
	}
else
	{
	$check('a site on 1.2.0 can take 1.2.1', $u->whyNot('1.2.0', '8.3.4', '10.11.7') === []);
	$check("a PHP with the host's own ending (8.2.1-1ubuntu) is read", $u->whyNot('1.2.0', '8.2.1-1ubuntu2.14', '10.6.0') === []);

	foreach ([
		['on it already', '1.2.1', '8.3.4', '10.11.7', 'on 1.2.1 already'],
		['on a newer one', '1.3.0', '8.3.4', '10.11.7', 'on 1.3.0 already'],
		['too old to take it by itself', '1.1.0', '8.3.4', '10.11.7', 'by hand once'],
		['PHP too old', '1.2.0', '8.0.30', '10.11.7', 'needs PHP 8.1'],
		['PHP too new', '1.2.0', '8.6.0', '10.11.7', 'not made for PHP 8.6.0'],
		['PHP too new, a trial of it', '1.2.0', '8.6.0RC1', '10.11.7', 'not made for PHP 8.6.0'],
		['MariaDB too old', '1.2.0', '8.3.4', '10.1.48', 'needs MariaDB 10.2.1'],
		] as [$what, $v, $php, $db, $part])
		{
		$why = $u->whyNot($v, $php, $db);
		$check($what, count($why) === 1 && str_contains($why[0], $part), implode(' | ', $why));
		}

	$check('1.2.1 is a small fix for 1.2.0', $u->isSmallFixFor('1.2.0'));
	$check('and not for 1.1.9, 2.2.0, 1.2.1 or 1.2.2', !$u->isSmallFixFor('1.1.9') && !$u->isSmallFixFor('2.2.0') && !$u->isSmallFixFor('1.2.1') && !$u->isSmallFixFor('1.2.2'));

	$ten = $read($sign(['version' => '1.10.0', 'zip' => ['address' => UpdateFile::ZIP_HOMES[0] . 'v1.10.0/bluefusionmetrics-1.10.0.zip'] + $good['zip']] + $good, $one));
	$check('1.10.0 is newer than 1.9.0', $ten instanceof UpdateFile && $ten->isNewerThan('1.9.0') && !$ten->isSmallFixFor('1.9.0'));
	}

// ------------------------------------------------------------------ UL

$section = 'UL';
$dir = sys_get_temp_dir() . '/bfm-update-' . bin2hex(random_bytes(6));
mkdir($dir . '/core/Auth', 0700, true);
file_put_contents($dir . '/index.php', 'a');
file_put_contents($dir . '/core/Auth/x.php', 'b');
file_put_contents($dir . '/core/old.php', 'c');
$list = ShippedFiles::make($dir, '1.2.0');
$check('a copy without the list says so', ShippedFiles::ofSite($dir) === null);
file_put_contents($dir . '/core/files.json', $list);
$site = ShippedFiles::ofSite($dir);
$check('made and read: three files, in order, without itself', $site !== null && $site->version === '1.2.0' && array_keys($site->files) === ['core/Auth/x.php', 'core/old.php', 'index.php']);
$check('nothing changed', $site !== null && $site->against($dir) === ['changed' => [], 'missing' => []]);
file_put_contents($dir . '/index.php', 'changed');
unlink($dir . '/core/Auth/x.php');
file_put_contents($dir . '/stray.txt', 'mine');
$check('one changed, one missing, a stray one left out of it', $site !== null && $site->against($dir) === ['changed' => ['index.php'], 'missing' => ['core/Auth/x.php']]);
$newer = ShippedFiles::read((string) json_encode(['version' => '1.2.1', 'files' => ['index.php' => str_repeat('0', 64), 'core/new.php' => str_repeat('1', 64)]]));
$check('what the newer one dropped', $site !== null && $site->droppedBy($newer) === ['core/Auth/x.php', 'core/old.php']);

foreach (['index.php', 'stray.txt', 'core/old.php', 'core/files.json'] as $f)
	{
	unlink($dir . '/' . $f);
	}

rmdir($dir . '/core/Auth');
rmdir($dir . '/core');
rmdir($dir);

foreach (['../up.php', 'core/../../up.php', '/etc/x', 'C:/x', 'a\\b.php', 'core//x', 'core/x.', './x', "x\0.php", 'a b.php', ''] as $bad)
	{
	$no = false;

	try
		{
		ShippedFiles::read((string) json_encode(['version' => '1.2.0', 'files' => [$bad => str_repeat('0', 64)]]));
		}
	catch (RuntimeException)
		{
		$no = true;
		}

	$check('a path that is refused: ' . json_encode($bad), $no);
	}

$check('every path in this copy would be allowed', (static function () use ($basePath): bool
	{
	foreach (['core', 'help', 'themes', 'public/themes', 'bin'] as $top)
		{
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/' . $top, FilesystemIterator::SKIP_DOTS)) as $f)
			{
			if (!ShippedFiles::isSafe(str_replace('\\', '/', substr($f->getPathname(), strlen($basePath) + 1))))
				{
				echo '        ', $f->getPathname(), "\n";
				return false;
				}
			}
		}

	return true;
	})());

// ------------------------------------------------------------------ UH

$section = 'UH';

foreach ([
	'https://bluefusionmetrics.com/download/update/',
	'https://github.com/DannyCarlton/BlueFusionMetrics/releases/latest/download/update.json',
	'https://release-assets.githubusercontent.com/github-production-release-asset/1?sp=r&sig=a%2Bb',
	'https://objects.githubusercontent.com/x',
	] as $a)
	{
	$check('may open ' . $a, HttpsReader::allowed($a));
	}

foreach ([
	'http://bluefusionmetrics.com/download/update/', 'https://bluefusionmetrics.com.example.net/', 'https://evilgithub.com/', 'https://githubusercontent.com/x',
	'https://a.b.githubusercontent.com/x', 'https://evil.net/.githubusercontent.com', 'https://github.com@evil.net/', 'https://evil.net@github.com/',
	'https://github.com:8443/', 'https://127.0.0.1/', 'https://localhost/', 'https://[::1]/', 'file:///etc/passwd', '//github.com/x', '/download', '',
	"https://github.com/x\r\nHost: y", 'https://github.com', 'https://gist.github.com/x', 'ftp://github.com/x',
	] as $a)
	{
	$check('may not open ' . json_encode($a), !HttpsReader::allowed($a));
	}

foreach ([true, false] as $curl)
	{
	if ($curl && !function_exists('curl_init'))
		{
		continue;
		}

	$said = '';

	try
		{
		(new HttpsReader($curl))->read('https://example.net/x', 100, 1);
		}
	catch (UpdateRefused $e)
		{
		$said = $e->getMessage();
		}

	$check(($curl ? 'by curl' : 'by streams') . ': another address is refused before anything is asked', str_contains($said, 'somewhere it should not'));
	}

// 1.2.1: Windows' own list of trusted certificates, and no waiting for a name server that never answers.
if (function_exists('curl_init'))
	{
	$more = HttpsReader::forThisServer();
	$check('curl on Windows is told to trust Windows\' own list, elsewhere nothing of the kind',
		(($more[CURLOPT_SSL_OPTIONS] ?? null) === 16) === (PHP_OS_FAMILY === 'Windows' && curl_version()['version_number'] >= 0x074700), json_encode($more));
	$check('curl is told not to wait when it is done, where PHP knows how',
		!defined('CURLOPT_QUICK_EXIT') || ($more[constant('CURLOPT_QUICK_EXIT')] ?? null) === true, json_encode($more));
	$check('neither touches the checking of certificates and names',
		array_diff(array_keys($more), [CURLOPT_SSL_OPTIONS, defined('CURLOPT_QUICK_EXIT') ? constant('CURLOPT_QUICK_EXIT') : 0]) === [], json_encode($more));

	$ch = curl_init('https://example.net/');

	foreach ($more as $option => $value)
		{
		$check("this server's curl takes option {$option}", curl_setopt($ch, $option, $value));
		}

	unset($ch);
	}

// ------------------------------------------------------------------ UC

$section = 'UC';
$web = new class implements WebReader
	{
	public string $gives = '';
	public ?string $fails = null;
	public int $asked = 0;
	/** @var list<mixed> */
	public array $with = [];

	public function read(string $address, int $maxBytes, int $seconds): string
		{
		$this->asked++;
		$this->with = [$address, $maxBytes, $seconds];

		return $this->fails === null ? $this->gives : throw new UpdateRefused($this->fails);
		}

	public function save(string $address, string $path, int $maxBytes, int $seconds): void
		{
		}
	};
$spot  = sys_get_temp_dir() . '/bfm-updates-' . bin2hex(random_bytes(6)) . '/updates';
$now   = 1800000000;
$clock = static function () use (&$now): int
	{
	return $now;
	};
$store   = new UpdateStore($spot);
$checker = new UpdateChecker($web, $store, $keys, '1.2.0', $clock);
$look    = static function () use ($checker): string
	{
	try
		{
		return $checker->look();
		}
	catch (UpdateRefused $e)
		{
		return 'refused: ' . $e->getMessage();
		}
	};

$check('never looked: nothing known, nothing offered, no folder made', $checker->offered() === null && !$checker->isNewest() && $checker->lastCheck() === ['at' => null, 'good' => null, 'problem' => null] && !is_dir($spot));
$web->gives = $sign($good, $one);
$check('a newer one: found', $look() === 'BlueFusionMetrics 1.2.1 is ready.');
$check('asked the one fixed address, 64 KB, 10 seconds', $web->with === ['https://bluefusionmetrics.com/download/update/', 65536, 10]);
$check('and offered, read again from the file', $checker->offered()?->version === '1.2.1' && $checker->lastCheck() === ['at' => $now, 'good' => $now, 'problem' => null]);
$check("the folder has its .htaccess, and no half-written file", is_file($spot . '/.htaccess') && count(glob($spot . '/*')) === 2);
$check('a site already on it is offered nothing', (new UpdateChecker($web, $store, $keys, '1.2.1'))->offered() === null);

$then = $now;
$now += 90000;
$web->fails = 'No way out.';
$check('a look that fails says why', $look() === 'refused: No way out.');
$check('and keeps the notice, and when it last worked', $checker->offered()?->version === '1.2.1' && $checker->lastCheck() === ['at' => $now, 'good' => $then, 'problem' => 'No way out.']);
$web->fails = null;
$web->gives = $sign(['version' => '1.3.0', 'zip' => ['address' => UpdateFile::ZIP_HOMES[0] . 'v1.3.0/bluefusionmetrics-1.3.0.zip'] + $good['zip']] + $good, $other);
$check("another's notice is not kept", str_contains($look(), 'not signed by the maker') && $checker->offered()?->version === '1.2.1' && str_contains((string) $checker->lastCheck()['problem'], 'not signed'));

$was = (string) file_get_contents($spot . '/notice.json');
file_put_contents($spot . '/notice.json', str_replace('"signed":"', '"signed":"AA', $was));
$check('a notice changed on the disk is the same as none, and proves nothing', $checker->offered() === null && !$checker->isNewest());
file_put_contents($spot . '/notice.json', $was);
$check('a copy with other keys does not take it', (new UpdateChecker($web, $store, ReleaseKeys::fromPems(['a' => $otherPub]), '1.2.0'))->offered() === null);

$web->gives = $sign(['version' => '1.2.0', 'zip' => ['address' => UpdateFile::ZIP_HOMES[0] . 'v1.2.0/bluefusionmetrics-1.2.0.zip'] + $good['zip']] + $good, $one);
$check('an older notice than the one kept, though signed: the newer stays offered, no problem (Part 8c Q4)', $look() === 'BlueFusionMetrics 1.2.1 is ready.' && $checker->offered()?->version === '1.2.1' && $checker->lastCheck()['problem'] === null);
$web->gives = $sign(['version' => '1.2.2', 'zip' => ['address' => UpdateFile::ZIP_HOMES[0] . 'v1.2.2/bluefusionmetrics-1.2.2.zip'] + $good['zip']] + $good, $one);
$check('a newer one: kept in its place', $look() === 'BlueFusionMetrics 1.2.2 is ready.' && $checker->offered()?->version === '1.2.2');
$check('on the newest: nothing offered, no problem', (new UpdateChecker($web, $store, $keys, '1.2.2'))->offered() === null && (new UpdateChecker($web, $store, $keys, '1.2.2'))->isNewest());
unlink($spot . '/notice.json');        // UJ below starts from 1.2.1 again

file_put_contents($spot . '/check.json', 'not json');
$check('a broken check.json reads as never looked', $checker->lastCheck() === ['at' => null, 'good' => null, 'problem' => null]);

$blocked = $spot . '/a-file';
file_put_contents($blocked, 'x');
$said = '';

try
	{
	(new UpdateChecker($web, new UpdateStore($blocked . '/updates'), $keys, '1.2.0'))->look();
	}
catch (UpdateRefused $e)
	{
	$said = $e->getMessage();
	}

$check('a folder that cannot be written says so', str_contains($said, 'cannot write to storage/updates/'));
unlink($blocked);

// ------------------------------------------------------------------ UJ

$section = 'UJ';
$on  = true;
$job = new UpdateJob($checker, static function () use (&$on): bool
	{
	return $on;
	}, $clock);
$asks = static function () use ($job, $web): string
	{
	$n = $web->asked;

	return $job->run(10) . ' [' . ($web->asked - $n) . ']';
	};
$check('hourly, by the name updates', $job->name() === 'updates' && $job->everySeconds() === 3600);
$on = false;
$check('switched off: it asks nothing', $asks() === 'Looking for updates is switched off. [0]');
$on = true;
$web->gives = $sign($good, $one);
$check('never looked: it looks', $asks() === 'BlueFusionMetrics 1.2.1 is ready. [1]');
$now += 3600;
$check('an hour later: it does not', $asks() === 'Looked less than a day ago. [0]');
$now += 82790;
$check('a day later, ten seconds short: it looks', $asks() === 'BlueFusionMetrics 1.2.1 is ready. [1]');
$web->fails = 'No way out.';
$now += 86400;
$check('a look that fails is a result, not a fault', $asks() === 'Could not look: No way out. [1]');
$now += 18000;
$check('five hours after a failure: not yet', $asks() === 'Looked less than a day ago. [0]');
$now += 3600;
$check('six hours after: again', $asks() === 'Could not look: No way out. [1]');
$now -= 900000;
$web->fails = null;
$check('a clock set back does not stop it', $asks() === 'BlueFusionMetrics 1.2.1 is ready. [1]');
$job->run(2);
$now += 90000;
$job->run(2);
$check('told it has 2 seconds, it asks for no more', $web->with[2] === 2);

foreach (['notice.json', 'check.json', '.htaccess'] as $f)
	{
	unlink($spot . '/' . $f);
	}

rmdir($spot);
rmdir(dirname($spot));

// ------------------------------------------------------------------ UA

$section = 'UA';
$check('the night: 1:00 to 4:59 by the site\'s own clock', !UpdateAuto::isNight(1800000000 - 1800000000 % 86400 + 3599, 'UTC') && UpdateAuto::isNight(1800000000 - 1800000000 % 86400 + 3600, 'UTC')
	&& UpdateAuto::isNight(1800000000 - 1800000000 % 86400 + 17999, 'UTC') && !UpdateAuto::isNight(1800000000 - 1800000000 % 86400 + 18000, 'UTC'));
$midnight = (new DateTimeImmutable('2027-01-10 00:00:00', new DateTimeZone('America/Chicago')))->getTimestamp();
$check('in the site\'s time zone, not the server\'s', UpdateAuto::isNight($midnight + 7200, 'America/Chicago') && !UpdateAuto::isNight($midnight + 7200, 'UTC'));
$check('a zone it does not know is UTC', UpdateAuto::isNight(1800000000 - 1800000000 % 86400 + 7200, 'Nowhere/Else'));

// A site of the updater's own files and a front door, in the temporary folder: never this copy.
$aSite = sys_get_temp_dir() . '/bfm-auto-' . bin2hex(random_bytes(6));

foreach (array_merge(array_map(static fn (string $c): string => "core/{$c}.php", array_merge(UpdateStarter::ENGINE, ['Update/engine'])), ['core/bootstrap.php', 'public/index.php']) as $f)
	{
	UpdateFiles::folder(dirname($aSite . '/' . $f));
	copy($basePath . '/' . $f, $aSite . '/' . $f);
	}

file_put_contents($aSite . '/' . ShippedFiles::PATH, ShippedFiles::make($aSite, '1.2.0'));
$aStore   = new UpdateStore($aSite . '/storage/updates');
$aWeb     = new class implements WebReader
	{
	public string $gives = '';

	public function read(string $address, int $maxBytes, int $seconds): string
		{
		return $this->gives;
		}

	public function save(string $address, string $path, int $maxBytes, int $seconds): void
		{
		}
	};
$aNow     = $midnight + 2 * 3600;        // 2:00 at night in Chicago
$aClock   = static function () use (&$aNow): int
	{
	return $aNow;
	};
$aChecker = new UpdateChecker($aWeb, $aStore, $keys, '1.2.0', $aClock);
$aOn      = true;
$aPhp     = '8.3.6';
$asked    = 0;
$begun    = [];
$mailed   = [];
$auto     = static function () use ($aChecker, $aSite, $aStore, &$aOn, &$asked, &$begun, &$mailed, $aClock, &$aPhp): UpdateAuto
	{
	return new UpdateAuto($aChecker, new UpdateStarter($aSite), $aStore,
		static function () use (&$aOn): bool
			{
			return $aOn;
			},
		static fn (): string => 'America/Chicago',
		static function () use (&$asked): array
			{
			$asked++;

			return ['mariadb' => '10.11.7', 'database' => 1000];
			},
		static function (string $from, string $to) use (&$begun): void
			{
			$begun[] = "{$from}>{$to}";
			},
		static function (string $template, array $data) use (&$mailed): int
			{
			$mailed[] = [$template, $data];

			return 2;
			},
		$aClock, $aPhp);
	};
$notice = static function (string $version, array $more = []) use ($sign, $good, $one): string
	{
	return $sign(['version' => $version, 'zip' => ['address' => UpdateFile::ZIP_HOMES[0] . "v{$version}/bluefusionmetrics-{$version}.zip"] + $good['zip']] + $more + $good, $one);
	};
$offer = static function (string $version, array $more = []) use ($aWeb, $aChecker, $notice): void
	{
	$aWeb->gives = $notice($version, $more);
	$aChecker->look();
	};
$closed = static fn (): bool => is_file($aSite . '/updating/run.php');
$open   = static function () use ($aSite): void
	{
	UpdateFiles::clear($aSite . '/updating');
	};
$lastIs = static function (array $last) use ($aSite): void
	{
	file_put_contents($aSite . '/storage/updates/last.json', json_encode($last + ['problem' => null, 'begun' => 1, 'ended' => 1800000000, 'backup' => null]));
	};

$aOn = false;
$check('switched off: it does nothing, and says nothing', $auto()->install() === null && $asked === 0 && $begun === []);
$aOn = true;
$check('nothing offered: nothing to install', $auto()->install() === 'Nothing to install by itself.' && $asked === 0);
$offer('1.3.0');
$check('1.3.0 after 1.2.0 is more than a small fix: it waits for an Owner', $auto()->install() === '1.3.0 is more than a small fix: it waits for an Owner.' && !$closed());
unlink($aSite . '/storage/updates/notice.json');        // the highest version seen is kept (Part 8c Q4): 1.2.1 from here
$offer('1.2.1');
$aNow = $midnight + 14 * 3600;
$check('a small fix in the day: it waits for the night', $auto()->install() === '1.2.1 waits for the night.' && !$closed() && $asked === 0);
$aNow = $midnight + 2 * 3600;
$aPhp = '8.0.30';
$said = $auto()->install();
$check('at night, but this PHP cannot run it: not installed, and why', str_starts_with($said, '1.2.1 was not installed by itself: It needs PHP 8.1') && !$closed() && $begun === [], $said);
$check('the Owners mailed once, with the reasons', count($mailed) === 1 && $mailed[0][0] === 'mail/update-waiting' && $mailed[0][1]['to'] === '1.2.1' && $mailed[0][1]['from'] === '1.2.0'
	&& str_contains($mailed[0][1]['reasons'][0], 'PHP 8.1'));
$auto()->install();
$check('and not again the next hour', count($mailed) === 1);
$aPhp = '8.3.6';
file_put_contents($aSite . '/core/bootstrap.php', "<?php // changed by hand\n" . file_get_contents($aSite . '/core/bootstrap.php'));
$said = $auto()->install();
$check('a file changed by hand: not installed; it names the file, and the list is for an Owner to see', str_contains($said, 'core/bootstrap.php') && str_contains($said, 'An Owner should see') && !$closed(), $said);
file_put_contents($aSite . '/core/bootstrap.php', file_get_contents($basePath . '/core/bootstrap.php'));
$offer('1.2.2');
$aPhp = '8.0.30';
$auto()->install();
$check('a newer small fix that cannot be installed either: told again, once', count($mailed) === 2 && $mailed[1][1]['to'] === '1.2.2');
$aPhp = '8.3.6';
unlink($aSite . '/storage/updates/notice.json');        // back to 1.2.1: the highest seen is kept otherwise (Part 8c Q4)
$offer('1.2.1');
$lastIs(['from' => '1.2.0', 'to' => '1.2.1', 'ok' => false, 'undo' => false, 'auto' => true]);
$check('one that failed here before is not tried again by itself', $auto()->install() === '1.2.1 did not install here before: it waits for an Owner.' && !$closed());
$lastIs(['from' => '1.2.1', 'to' => '1.2.0', 'ok' => true, 'undo' => true, 'auto' => false]);
$check('nor one the site went back from', $auto()->install() === 'The site went back from 1.2.1: it waits for an Owner.' && !$closed());
$lastIs(['from' => '1.1.9', 'to' => '1.2.0', 'ok' => true, 'undo' => false, 'auto' => false]);
$said = $auto()->install();
$j    = UpdateRun::journal($aSite);
$check('at night, nothing in the way: it begins, the Site log\'s line first', $said === 'Began installing 1.2.1 by itself.' && $closed() && $begun === ['1.2.0>1.2.1'], $said);
$check('the update\'s journal says the nightly job began it, and holds the signed zip', $j !== null && $j['auto'] === true && $j['from'] === '1.2.0' && $j['to'] === '1.2.1' && $j['zip']['sha256'] === $good['zip']['sha256']);
$check('not twice at once', str_contains((string) (static function () use ($auto): string
	{
	try
		{
		return (string) $auto()->install();
		}
	catch (UpdateRefused $e)
		{
		return $e->getMessage();
		}
	})(), 'running already'));
$open();

// Telling the Owners afterwards.
$mailed = [];
$lastIs(['from' => '1.2.0', 'to' => '1.2.1', 'ok' => true, 'undo' => false, 'auto' => false]);
$check('an update an Owner made: nothing to tell', $auto()->report() === null && $mailed === []);
$lastIs(['from' => '1.2.0', 'to' => '1.2.1', 'ok' => true, 'undo' => false, 'auto' => true, 'ended' => 1800000100]);
$check('one it made: the Owners told it worked', $auto()->report() === 'Installed 1.2.1 by itself; 2 Owners told.' && count($mailed) === 1 && $mailed[0][0] === 'mail/update-done'
	&& $mailed[0][1]['ok'] === true && $mailed[0][1]['from'] === '1.2.0' && $mailed[0][1]['to'] === '1.2.1' && str_contains($mailed[0][1]['when'], 'Jan') && str_ends_with($mailed[0][1]['when'], 'CST'));
$check('once', $auto()->report() === null && count($mailed) === 1);
$aOn = false;
$lastIs(['from' => '1.2.1', 'to' => '1.2.2', 'ok' => false, 'undo' => false, 'auto' => true, 'problem' => 'It broke.', 'ended' => 1800090000]);
$check('one that failed, with the switch off since: told all the same, with why', $auto()->report() === '1.2.2 did not install by itself; 2 Owners told.' && count($mailed) === 2
	&& $mailed[1][1]['ok'] === false && $mailed[1][1]['problem'] === 'It broke.');
$aOn = true;

// The hourly job with it: reports first, whatever the switches say; installs after looking.
$aWeb->gives = $notice('1.2.1');
$lastIs(['from' => '1.2.0', 'to' => '1.2.0', 'ok' => true, 'undo' => false, 'auto' => true, 'ended' => 1800190000]);
$mailed = [];
$looks  = false;
$job    = new UpdateJob($aChecker, static function () use (&$looks): bool
	{
	return $looks;
	}, $aClock, $auto());
$said = $job->run(10);
$check('the job, looking switched off: it tells the Owners, and installs nothing', $said === 'Installed 1.2.0 by itself; 2 Owners told. Looking for updates is switched off.' && !$closed(), $said);
$looks = true;
$lastIs(['from' => '1.1.9', 'to' => '1.2.0', 'ok' => true, 'undo' => false, 'auto' => false]);
$said = $job->run(10);
$check('the job, at night: looks, then begins installing', str_ends_with($said, 'Began installing 1.2.1 by itself.') && $closed(), $said);
$open();
$aNow += 12 * 3600;
$said = $job->run(10);
$check('the job, in the day: looked less than a day ago, and waits for the night', $said === 'Looked less than a day ago. 1.2.1 waits for the night.', $said);

UpdateFiles::clear($aSite);

// ------------------------------------------------------------------ UP

$section = 'UP';

$part = 0;

foreach (array_slice($argv, 1) as $a)
	{
	if (preg_match('/\A--part=([1-4])\z/', $a, $m) === 1)
		{
		$part = (int) $m[1];
		}
	}

if (in_array('--no-db', $argv, true))
	{
	echo "  (UP and UB skipped: --no-db)\n";
	}
else
	{
	if ($part === 0 || $part === 1)
		{
		require $basePath . '/tests/update-pages.php';
		$section = 'UR';
		require $basePath . '/tests/update-run.php';
		}

	if ($part !== 1)
		{
		$section = 'UB';
		$ubPart  = $part;        // 2: the site's database there and back; 3: a failed update put back; 4: cut-offs and refusals; 0: all
		require $basePath . '/tests/update-backup.php';
		}
	}

printf("\nupdate-selftest: %d passed, %d failed (%.1f s)\n", $pass, $fail, microtime(true) - $started);
exit($fail === 0 ? 0 : 1);
