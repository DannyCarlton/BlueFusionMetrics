<?php
declare(strict_types=1);

/**
 * The updater's self-test (UPD; UPD-QUESTIONS-PROPOSED.md, Answers;
 * UPD-BUILDPLAN.md). No database, no web: keys made here and thrown away.
 *
 *   UK  the keys: two of ours fit, a short or broken one is refused, a copy
 *       without keys takes nothing
 *   UN  the update notice: read when signed by either key; refused when the
 *       signature, the text, the key or any field is wrong
 *   UW  whether this site can take it: version, PHP, MariaDB; small fixes
 *   UL  the list of shipped files: made, read, what changed, what dropped
 *
 *   php bin\update-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("update-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Update\ReleaseKeys;
use Bfm\Core\Update\ShippedFiles;
use Bfm\Core\Update\UpdateFile;
use Bfm\Core\Update\UpdateRefused;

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
$check('a zip on bluefusionmetrics.com: read', $read($sign($own, $one)) instanceof UpdateFile);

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
$refuses('a later format', (string) json_encode(['format' => 2, 'anything' => 'x']), 'by hand');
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

printf("\nupdate-selftest: %d passed, %d failed (%.1f s)\n", $pass, $fail, microtime(true) - $started);
exit($fail === 0 ? 0 : 1);
