<?php
declare(strict_types=1);

/**
 * The one-file setup's self-test (1.3.0, SETUP-BUILDPLAN.md). No database, no web server, nothing on the internet.
 *
 * Sections:
 *   Built      setup/build.php makes one file; its first half holds nothing old PHP cannot read, its second half is
 *              PHP and has neither eval nor a packed part, which virus scanners take for a break-in
 *   Places     bfm_places(): the private part goes beside the outermost web folder, never into one
 *   Run        SetupRun with a made-up release signed by a key made here: whose it is, names, a folder, the empty
 *              folder it is in, a host without links, Stop, a cut-off, and every download it must refuse
 *   Handover   the installer's token, and which releases take it from a button
 *
 * The pages in a browser are tried in a workspace with Apache (devstatus/setup13/README.md).
 *
 *   php bin/setup-selftest.php        exit 0 all pass, 1 any fail
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("setup-selftest is CLI only.\n");
	}

$base = dirname(__DIR__);
require $base . '/core/bootstrap.php';
require $base . '/setup/SetupRun.php';

use Bfm\Core\Files\ZipWriter;
use Bfm\Core\Update\ReleaseKeys;
use Bfm\Core\Update\ShippedFiles;
use Bfm\Core\Update\UpdateFile;
use Bfm\Core\Update\UpdateFiles;
use Bfm\Core\Update\UpdateRefused;
use Bfm\Core\Update\WebReader;
use Bfm\Setup\SetupRun;

$ok   = 0;
$fail = [];
$skip = [];
$check = static function (string $name, bool $is, mixed $more = '') use (&$ok, &$fail): void
	{
	$is ? $ok++ : $fail[] = $name . ($more === '' ? '' : ' -- ' . (is_string($more) ? $more : json_encode($more)));
	};
$refused = static function (callable $do): string
	{
	try
		{
		$do();
		}
	catch (UpdateRefused $e)
		{
		return $e->getMessage();
		}

	return '';
	};

$tmp = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/bfm-setup-test-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void { UpdateFiles::clear($tmp); });

// ===========================================================================
// Built
// ===========================================================================

exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($base . '/setup/build.php') . ' --out=' . escapeshellarg($tmp . '/built.php') . ' 2>&1', $said, $code);
$whole = (string) @file_get_contents($tmp . '/built.php');
$at    = strpos($whole, "__halt_compiler();\n");
$check('built: one file', $code === 0 && $at !== false && strlen($whole) > 80000 && strlen($whole) < 200000, implode(' ', $said));
$first  = substr($whole, 0, (int) $at);
$second = ltrim(substr($whole, (int) $at + 19));
$new    = [];

foreach (token_get_all($first) as $t)
	{
	// what PHP 5.6 cannot read, as far as a token shows it: ??, ?->, fn, match, strict_types, readonly, enum
	if (is_array($t) && (in_array($t[0], [T_COALESCE, T_COALESCE_EQUAL, T_NULLSAFE_OBJECT_OPERATOR, T_FN, T_MATCH, T_DECLARE, T_SPACESHIP], true) || (defined('T_READONLY') && $t[0] === T_READONLY)))
		{
		$new[] = $t[1] . ' on line ' . $t[2];
		}
	}

$check('built: the first half holds nothing old PHP cannot read', $new === [] && preg_match('~^function \w+\([^)]*\b(?:string|int|array|bool) \$|^function [^\n]*\):~m', $first) === 0, $new);
$parses = '';

try
	{
	token_get_all($second, TOKEN_PARSE);
	}
catch (ParseError $e)
	{
	$parses = $e->getMessage();
	}

$check('built: the second half is PHP', str_starts_with($second, "<?php\ndeclare(strict_types=1);") && $parses === '', $parses);
$calls = [];

foreach (token_get_all($whole) as $t)
	{
	if (is_array($t) && $t[0] === T_EVAL)
		{
		$calls[] = 'eval';
		}
	}

foreach (token_get_all($second) as $t)
	{
	if (is_array($t) && ($t[0] === T_EVAL || ($t[0] === T_STRING && in_array(strtolower($t[1]), ['gzuncompress', 'str_rot13', 'create_function', 'assert', 'shell_exec', 'passthru', 'proc_open', 'popen', 'system'], true))))
		{
		$calls[] = $t[1];
		}
	}

$check('built: nothing a virus scanner takes for a break-in', $calls === [], $calls);
$check('built: the keys are the ones this release ships', array_filter(require $base . '/core/Update/release-keys.php', static fn (string $pem): bool => !str_contains($second, var_export($pem, true))) === []);
$check('built: it asks for what the installer insists on', str_contains($first, "'pdo_mysql', 'mbstring', 'json', 'tokenizer', 'openssl', 'dom', 'fileinfo', 'zlib', 'gd'") && str_contains($first, "'BFM_SETUP_NEEDS_PHP', '8.1'") && !str_contains($first, '@@'));

// ===========================================================================
// Places
// ===========================================================================

preg_match('~^function bfm_places.*?^\t}\n~ms', $first, $a);
preg_match('~^function bfm_plain.*?^\t}\n~ms', $first, $b);
preg_match('~^function bfm_is_website.*?^\t}\n~ms', $first, $w);
file_put_contents($tmp . '/places-code.php', "<?php\n" . ($a[0] ?? '') . ($b[0] ?? '') . ($w[0] ?? ''));
require $tmp . '/places-code.php';

foreach ([
	['/home/u/public_html', '/home/u/public_html', '/home/u'],
	['/home/u/public_html/school', '/home/u/public_html', '/home/u'],
	['/home/u/public_html/school.x.com', '/home/u/public_html/school.x.com', '/home/u'],
	['/home/u/school.x.com', '/home/u/school.x.com', '/home/u'],
	['/home/u/domains/x.com/public_html', '/home/u/domains/x.com/public_html', '/home/u/domains/x.com'],
	['/home/d/web/x.com/public_html', '/home/d/web/x.com/public_html', '/home/d/web/x.com'],
	['/home/u/public_html/a', '/elsewhere', '/home/u'],
	['/home/d/web/y.com/public_html', '/home/d/web/y.com/public_html', '/home/d/web/y.com/private', '/home/d/web/y.com'],
	] as $i => $case)
	{
	[$here, $root, $want] = $case;
	$shut = $case[3] ?? null;        // Hestia: nothing may be written there but in private
	$t = $tmp . '/p' . $i;

	foreach ([$here, $root] as $d)
		{
		is_dir($t . $d) || mkdir($t . $d, 0700, true);
		}

	if ($shut !== null)
		{
		if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0))
			{
			continue;        // no folder can be shut to this user
			}

		mkdir($t . $want, 0700);
		chmod($t . $shut, 0500);
		}

	$got = bfm_places($t . $here, $t . $root);
	$shut !== null && chmod($t . $shut, 0700);
	$check("places: {$here}", ($got[0] ?? null) === $t . $want, $got);
	$check("places: ... none of them inside a web folder", array_filter($got, static fn (string $p): bool => preg_match('~/(?:public_html|htdocs|httpdocs|wwwroot)(?:/|$)~', substr($p, strlen($t))) === 1) === [], $got);
	}

// review M1: a site inside another site's folder that no name gives away
foreach ([
	['/home/alice/example.com/school', ['/home/alice/example.com/index.php'], null],
	['/srv/web/html/school.x.com', ['/srv/web/html/index.html'], '/srv/web'],
	['/home/u/school.x.com', ['/home/u/.htaccess', '/home/u/public_html/index.php'], '/home/u'],
	['/home/alice/example.com/school', ['/home/alice/example.com/readme.txt'], null],
	['/home/u/a.com/www', ['/home/u/a.com/index.php'], null],
	['/home/u/b.com/www', ['/home/u/b.com/notes.txt'], '/home/u/b.com'],
	['/home/u/y.com', ['/home/u/.htaccess', '/home/u/.bashrc'], '/home/u'],
	['/home/v/y.com', ['/home/v/.htaccess'], null],
	] as $i => [$here, $files, $want])
	{
	$t = $tmp . '/q' . $i;
	mkdir($t . $here, 0700, true);

	foreach ($files as $f)
		{
		is_dir(dirname($t . $f)) || mkdir(dirname($t . $f), 0700, true);
		file_put_contents($t . $f, '');
		}

	$got = bfm_places($t . $here, $t . $here);
	$check("places: {$here}, inside another site: " . ($want ?? 'nowhere'), $got === ($want === null ? [] : [$t . $want]), $got);
	}

// ===========================================================================
// A made-up release, signed by a key made here
// ===========================================================================

// a settings file of our own: PHP on Windows seldom finds openssl's
file_put_contents($tmp . '/openssl.cnf', "[req]\ndistinguished_name = dn\n[dn]\n");
$rsa   = ['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $tmp . '/openssl.cnf'];
$key   = openssl_pkey_new($rsa);
$other = openssl_pkey_new($rsa);

if ($key === false || $other === false)
	{
	echo "setup-selftest: this PHP cannot make a key: " . openssl_error_string() . "\n";
	exit(1);
	}

$pub  = openssl_pkey_get_details($key)['key'];
$keys = ReleaseKeys::fromPems(['a' => $pub]);
$id   = ReleaseKeys::id(openssl_pkey_get_public($pub));
$v    = '9.8.7';
$top  = "bluefusionmetrics-{$v}/";
$src  = $tmp . '/src';

foreach (['core/version.php' => "<?php\nreturn '{$v}';\n", 'public/index.php' => "<?php // front\n", 'public/.htaccess' => "# rules\n", 'public/install.php' => "<?php // (\$_POST['action'] ?? null) === 'handover'\n",
	'public/themes/a.css' => "a{}\n", 'config/.htaccess' => "deny\n", 'storage/.htaccess' => "deny\n"] as $rel => $text)
	{
	UpdateFiles::write($src . '/' . $rel, $text);
	}

for ($i = 0; $i < 40; $i++)
	{
	UpdateFiles::write("{$src}/core/part{$i}.php", "<?php // {$i} " . str_repeat('x', 500) . "\n");
	}

$list = ShippedFiles::make($src, $v);

/** @param array<string,?string> $over paths put in, changed or (null) left out, by their names in the zip */
$zip = static function (array $over = []) use ($src, $list, $top, $tmp): string
	{
	$in = [$top . ShippedFiles::PATH => $list];

	foreach (array_keys(ShippedFiles::read($list)->files) as $rel)
		{
		$in[$top . $rel] = (string) file_get_contents($src . '/' . $rel);
		}

	$path = $tmp . '/z.zip';
	$out  = fopen($path, 'wb');
	$z    = new ZipWriter($out);
	$z->addString($top . 'storage/files/', '');

	foreach (array_filter($over + $in, static fn (?string $x): bool => $x !== null) as $name => $bytes)
		{
		$z->addString($name, $bytes);
		}

	$z->finish();
	fclose($out);

	return (string) file_get_contents($path);
	};

$notice = static function (string $bytes, array $over = [], $with = null) use ($key, $id, $v): string
	{
	$text = json_encode(array_replace_recursive(['product' => 'bluefusionmetrics', 'version' => $v, 'released' => '2026-12-24', 'from' => '1.0.0',
		'zip' => ['address' => UpdateFile::ZIP_HOMES[0] . "v{$v}/bluefusionmetrics-{$v}.zip", 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)],
		'php' => ['min' => '8.1', 'below' => '99.0'], 'mariadb' => ['min' => '10.2.1'], 'notes' => 'x'], $over), JSON_UNESCAPED_SLASHES);
	openssl_sign(UpdateFile::PREFIX . $text, $s, $with ?? $key, OPENSSL_ALGO_SHA256);

	return (string) json_encode(['format' => 1, 'signed' => base64_encode($text), 'signatures' => [['key' => $id, 'signature' => base64_encode($s)]]]);
	};

/** Answers with what it is given, as bluefusionmetrics.com and GitHub would. */
$web = new class implements WebReader
	{
	public string $notice = '';
	public string $zip = '';
	public bool $down = false;
	public int $saves = 0;

	public function read(string $address, int $maxBytes, int $seconds): string
		{
		return $this->down || $address !== SetupRun::NOTICE ? throw new UpdateRefused('This server could not reach it.') : $this->notice;
		}

	public function save(string $address, string $path, int $maxBytes, int $seconds): void
		{
		$this->saves++;
		$this->down ? throw new UpdateRefused('This server could not reach it.') : file_put_contents($path, $this->zip);
		}
	};

$good = $zip();
$n    = 0;

/** A fresh made-up website with the setup file in it. $links: does the host follow a link? */
$site = static function (string $sub = '', string $links = 'yes', bool $claimed = true) use ($tmp, $web, $keys, $good, $notice, &$n): array
	{
	$home = $tmp . '/s' . ++$n;
	$here = $home . '/public_html' . $sub;
	mkdir($here, 0700, true);
	$sub === '' && file_put_contents($here . '/index.php', 'their site');
	file_put_contents($here . '/bfm-setup-x.php', 'the setup');
	$work = $home . '/bfm-setup-work-abc';
	mkdir($work, 0700);
	[$web->notice, $web->zip, $web->down, $web->saves] = [$notice($good), $good, false, 0];
	$ask = static function (string $path) use ($here, $links): array
		{
		if ($links === 'refused' || $links === 'silent')
			{
			return $links === 'refused' ? [403, 'Forbidden'] : [0, ''];
			}

		$dir = dirname($here . '/' . $path);

		return match (basename($path))
			{
			'page.txt'    => is_file($here . '/' . $path) ? [200, "page\n"] : [404, ''],
			'install.php' => is_file($here . '/' . $path) ? [200, '<h1>Requirements</h1>'] : [404, ''],
			default       => is_file($dir . '/index.php') || is_file(dirname($dir) . '/index.php') ? [200, 'php in place'] : [404, ''],
			};
		};
	$make = static fn (): SetupRun => new SetupRun($here . '/bfm-setup-x.php', $work, $web, $keys, $ask);

	$token = '';

	if ($claimed)
		{
		$first = $make();
		$first->lock();
		$token = $first->claim();
		unset($first);
		}

	return ['home' => $home, 'here' => $here, 'work' => $work, 'make' => $make, 'token' => $token];
	};
$go = static function (SetupRun $r, float $each = 5): void
	{
	for ($i = 0; $i < 500 && in_array($r->get('phase'), ['notice', 'download', 'unpack', 'place'], true); $i++)
		{
		$r->go(microtime(true) + $each);
		}
	};
$there = static fn (string $dir): array => array_values(array_diff(scandir($dir) ?: [], ['.', '..']));

$canLink = function_exists('symlink') && @symlink($tmp, $tmp . '/l') && is_link($tmp . '/l');
$check('relative: up and down again', SetupRun::relative('/a/b/public_html', '/a/b/bfm/public') === '../bfm/public' && SetupRun::relative('/a/b', '/a/b/c') === 'c');

// ===========================================================================
// Run
// ===========================================================================

$s = $site('', 'yes', false);
$r = $s['make']();
$check('claim: nobody at first', !$r->isClaimed() && !$r->isMine('') && !$r->isMine(str_repeat('a', 64)));
$r->lock();
$token = $r->claim();
$check('claim: the first browser, and only it', $r->isMine($token) && !$r->isMine(strrev($token)) && !$r->isMine($token . 'a') && $s['make']()->isMine($token));
$check('claim: the token itself is not written down', !str_contains((string) file_get_contents($s['work'] . '/state.json'), $token));
$twice = false;

try
	{
	$r->claim();
	}
catch (LogicException)
	{
	$twice = true;
	}

$check('claim: never twice', $twice);

foreach (['', 'A', 'a b', '../x', 'x/y', '-a', 'a-', str_repeat('a', 41), 'index.php', "a\n", 'ä'] as $bad)
	{
	$check('name refused: ' . json_encode($bad), $r->wrongName($bad) !== null);
	}

mkdir($s['here'] . '/blog');
$check('name: one that is there already is refused, a free one is not', str_contains((string) $r->wrongName('blog'), 'already') && $r->wrongName('school') === null && $r->wrongName('a') === null);

if ($canLink)
	{
	$check('link: tried and followed, and taken away again', $r->tryLink() === 'yes' && $there($s['here']) === ['bfm-setup-x.php', 'blog', 'index.php'] && !is_dir($s['work'] . '/try'), $there($s['here']));
	$check('way: "here" is refused in a website that has things in it', $refused(static fn () => $r->choose('here', '')) !== '' && $refused(static fn () => $r->choose('address', '')) !== '' && $refused(static fn () => $r->choose('x', 'school')) !== '');
	$r->choose('folder', 'school');
	$go($r);
	$check('folder: done, one link, everything beside the web folder', $r->get('phase') === 'done' && readlink($s['here'] . '/school') === '../bfm/public' && is_file($s['home'] . '/bfm/core/version.php') && is_dir($s['home'] . '/bfm/storage/files'), $r->get('phase'));
	$same = array_filter(ShippedFiles::read($list)->files, static fn (string $sha, string $f): bool => @hash_file('sha256', $s['home'] . '/bfm/' . $f) !== $sha, ARRAY_FILTER_USE_BOTH);
	$check('folder: every file as in the signed list', $same === [], array_keys($same));
	$code = $r->code();
	$check('handover: the token is the installer\'s, and kept', strlen($code) === 48 && $code === trim((string) file_get_contents($s['home'] . '/bfm/storage/install-token.txt')) && $r->code() === $code);
	$check('handover: this release takes it from a button', $r->handsOver());
	file_put_contents($s['home'] . '/bfm/public/install.php', "<?php // an older installer\n");
	$check('handover: an older one does not', !$r->handsOver());
	$check('done: loaded again it is still there, whose it is too', $s['make']()->get('phase') === 'done' && $s['make']()->isMine($token) && is_file($s['here'] . '/bfm-setup-x.php') && !$r->isInstalled());

	if (PHP_OS_FAMILY !== 'Windows' && function_exists('posix_geteuid') && posix_geteuid() !== 0)
		{
		chmod($s['here'], 0500);
		$check('leave: a host that keeps the file: the notes stay, so nobody else can claim it', !$r->leave() && $s['make']()->get('phase') === 'gone' && $s['make']()->isMine($token) && !$s['make']()->isMine(str_repeat('a', 64)));
		chmod($s['here'], 0700);
		}

	$check('leave: the setup and its folder are gone, the site stays', $r->leave() && $there($s['here']) === ['blog', 'index.php', 'school'] && $there($s['home']) === ['bfm', 'public_html'], $there($s['home']));

	// a second one beside it: another folder
	$s2 = $site();
	mkdir($s2['home'] . '/bfm');
	$r = $s2['make']();
	$r->tryLink();
	$r->choose('folder', 'office');
	$go($r);
	$check('folder: a bfm that is there already is left alone', $there($s2['home'] . '/bfm') === [] && readlink($s2['here'] . '/office') === '../bfm-office/public');
	$r->stop();
	$check('stop: takes away what it made, and nothing else', $there($s2['home']) === ['bfm', 'public_html'] && $there($s2['here']) === ['index.php'], $there($s2['here']));

	// the empty folder it is in
	$s = $site('/home');
	$r = $s['make']();
	file_put_contents($s['here'] . '/error_log', 'the host\'s');
	$check('here: alone, but for what hosts put there', $r->isAlone());
	$r->tryLink();
	$r->choose('here', '');
	$go($r);
	$check('here: a link for each thing in public/', $r->get('phase') === 'done' && $there($s['here']) === ['.htaccess', 'bfm-setup-x.php', 'error_log', 'index.php', 'install.php', 'themes'] && is_link($s['here'] . '/index.php'), $there($s['here']));
	$r->stop();
	$check('here: Stop leaves the folder as it was', $there($s['here']) === ['error_log'], $there($s['here']));

	// installed meanwhile: never taken away
	$s = $site();
	$r = $s['make']();
	$r->tryLink();
	$r->choose('folder', 'school');
	$go($r);
	file_put_contents($s['home'] . '/bfm/config/config.php', '<?php return [];');
	$check('stop: never a site whose installer has been begun', str_contains($refused(static fn () => $r->stop()), 'left as it is') && is_link($s['here'] . '/school'));

	// the server cannot ask itself: the person looks
	$s = $site('', 'silent');
	$r = $s['make']();
	$check('look: no answer is "unknown", not "no"', $r->tryLink() === 'unknown');
	$r->choose('folder', 'school');
	$go($r);
	$check('look: it asks the person', $r->get('phase') === 'look' && is_link($s['here'] . '/school'));
	$r->seen(false);
	$check('look: "something else": the link goes, the site gets an address of its own', $r->get('phase') === 'done' && $r->get('way') === 'address' && !is_link($s['here'] . '/school') && is_file($s['home'] . '/bfm/core/version.php') && !$r->handsOver());

	// cut off after each step, and gone on with by a new page load
	$s = $site();
	$r = $s['make']();
	$r->tryLink();
	$r->choose('folder', 'school');

	for ($i = 0; $i < 300 && $s['make']()->get('phase') !== 'done'; $i++)
		{
		$s['make']()->go(0);
		}

	$check('cut off after every file: whole at the end', $s['make']()->get('phase') === 'done' && $i > 40 && $web->saves === 1 && count($there($s['home'] . '/bfm/core')) === 42, [$i, $web->saves, count($there($s['home'] . '/bfm/core'))]);
	}
else
	{
	$skip[] = 'links: this computer does not let PHP make one, so the ways with a link are not tried here (GitHub tries them)';
	}

$s = $site('', 'refused');
$r = $s['make']();
$check('no links: said, and the trial is cleared away', $r->tryLink() === 'no' && $there($s['here']) === ['bfm-setup-x.php', 'index.php']);
$check('no links: a folder of the website is not offered', $refused(static fn () => $r->choose('folder', 'school')) !== '');
$r->choose('address', '');
$go($r);
$check('no links: everything is put beside the web folder, nothing in it', $r->get('phase') === 'done' && is_file($s['home'] . '/bfm/public/index.php') && $there($s['here']) === ['bfm-setup-x.php', 'index.php'] && !$r->handsOver());

// ---- what the security review of 12-24 found (SETUP-BUILDPLAN.md, Part 7)

$s = $site('', 'refused');
$mine = $s['token'];
$s['make']()->tryLink();

foreach (['', substr((string) file_get_contents($s['work'] . '/state.json'), 0, 40), '[]', 'null', '{"phase":"where"}', '{"phase":"where","claim":null}', '{"phase":"where","claim":"x"}'] as $i => $text)
	{
	file_put_contents($s['work'] . '/state.json', $text);
	$l = $s['make']();
	$check("L3: notes that cannot be read are nobody's, not free for anyone ({$i})", $l->isClaimed() && $l->get('phase') === 'lost' && !$l->isMine($mine) && !$l->isMine(str_repeat('0', 64)));
	}

$s = $site('', 'refused');
$r = new SetupRun($s['here'] . '/bfm-setup-x.php', $s['work'], $web, $keys, static fn (string $p): array => [404, ''], '9.8.8');
$r->tryLink();
$r->choose('address', '');
$check('L7: a release older than this setup is refused, however well signed', str_contains($refused(static fn () => $go($r)), 'older than this setup'));

$s = $site('', 'refused');
$r = $s['make']();
$r->tryLink();
$r->choose('address', '');
$r->go(0);
$r->go(0);
$r->go(0);
$check('L9: half unpacked', is_file($s['work'] . '/release.zip') && is_dir($s['work'] . '/new') && $r->get('phase') === 'unpack', $r->get('phase'));
$r->stop();
$check('L9: Stop there leaves nothing', $there($s['home']) === ['public_html'] && $there($s['here']) === ['index.php']);
$check('L9: Stop makes room before it writes anything', preg_match("~function stop\\(\\).*?unlink\\(\\\$this->work \\. '/release\\.zip'\\).*?made'\\] = ~s", (string) file_get_contents($base . '/setup/SetupRun.php')) === 1);

$s = $site('', 'refused');
$r = $s['make']();
$r->tryLink();
$r->choose('address', '');
$go($r);
$code = $r->code();
$modes = static fn (string $p): string => substr(sprintf('%o', fileperms($p)), -4);

if (PHP_OS_FAMILY !== 'Windows')
	{
	$check('M2: the token, config and storage are closed to everyone else', $modes($s['home'] . '/bfm/storage/install-token.txt') === '0600' && $modes($s['home'] . '/bfm/storage') === '0700' && $modes($s['home'] . '/bfm/config') === '0700');
	}

file_put_contents($s['home'] . '/bfm/config/config.php', '<?php return [];');
$check('N4: Stop on a begun site says so, and the setup can then go alone', str_contains($refused(static fn () => $r->stop()), 'left as it is') && $r->hasBegun() && $r->get('phase') === 'done' && $r->leave() && $there($s['home']) === ['bfm', 'public_html'] && $there($s['here']) === ['index.php']);

if ($canLink)
	{
	$s = $site();
	mkdir($s['work'] . '/try/public', 0700, true);
	symlink('../bfm-setup-work-abc/try/public', $s['here'] . '/bfm-setup-try-' . substr('bfm-setup-work-abc', -12));
	$r = $s['make']();
	$check('L10: a trial cut off before does not make this host one that refuses links', $r->tryLink() === 'yes' && $there($s['here']) === ['bfm-setup-x.php', 'index.php'], $r->get('link'));

	foreach (['a page there' => [[200, 404], true], 'a page there that moves on' => [[301, 404], true], 'nothing there' => [[404, 404], false], 'a website that answers any name' => [[200, 200], false], 'no answer' => [[0, 0], false]] as $what => [[$that, $any], $no])
		{
		$s = $site();
		$s['make']()->tryLink();
		$r = new SetupRun($s['here'] . '/bfm-setup-x.php', $s['work'], $web, $keys, static fn (string $p): array => [$p === 'blog/' ? $that : $any, '']);
		$check("L6: {$what}", str_contains($refused(static fn () => $r->choose('folder', 'blog')), 'already has a page') === $no);
		}
	}

// what it must refuse
$big = str_repeat('y', 100);

foreach ([
	'signed by another key'          => [static fn (string $z): string => $notice($z, [], $other), $good, 'not signed'],
	'not a notice'                   => [static fn (string $z): string => 'x', $good, ''],
	'another product'                => [static fn (string $z): string => $notice($z, ['product' => 'x']), $good, ''],
	'a zip somewhere else'           => [static fn (string $z): string => $notice($z, ['zip' => ['address' => 'https://example.com/a.zip']]), $good, ''],
	'another checksum'               => [static fn (string $z): string => $notice($z, ['zip' => ['sha256' => str_repeat('0', 64)]]), $good, 'as its maker signed it'],
	'a newer PHP needed'             => [static fn (string $z): string => $notice($z, ['php' => ['min' => '98.0']]), $good, 'runs on PHP 98.0'],
	'a file changed'                 => [$notice, $zip([$top . 'core/part3.php' => $big]), 'not the one in its list'],
	'a file more'                    => [$notice, $zip([$top . 'core/more.php' => $big]), 'not in its list'],
	'a file missing'                 => [$notice, $zip([$top . 'core/part3.php' => null]), 'every file in its list'],
	'no list'                        => [$notice, $zip([$top . ShippedFiles::PATH => null]), 'its list of files'],
	'a list of another version'      => [$notice, $zip([$top . ShippedFiles::PATH => ShippedFiles::make($src, '9.8.6')]), 'another version'],
	'a file outside its own folder'  => [$notice, $zip(['other/x.php' => $big]), 'outside its own place'],
	] as $what => [$make, $bytes, $want])
	{
	$s = $site('', 'refused');
	$r = $s['make']();
	$r->tryLink();
	$r->choose('address', '');
	[$web->notice, $web->zip] = [$make($bytes), $bytes];
	$why = $refused(static fn () => $go($r));
	$check("refused: {$what}", $why !== '' && str_contains($why, $want) && !is_dir($s['home'] . '/bfm') && $r->get('problem') === $why, $why);
	$r->stop();
	$check("refused: {$what}: Stop leaves nothing", $there($s['home']) === ['public_html'] && $there($s['here']) === ['index.php']);
	}

$s = $site('', 'refused');
$r = $s['make']();
$r->tryLink();
$r->choose('address', '');
$web->down = true;
$check('no way to the internet: said', $refused(static fn () => $go($r)) !== '');
$web->down = false;
$go($r);
$check('... and Try again goes to the end', $r->get('phase') === 'done');

echo 'setup-selftest (PHP ', PHP_VERSION, "): {$ok} passed, ", count($fail), ' failed', $skip === [] ? '' : ', ' . count($skip) . ' skipped', "\n";

foreach ($skip as $x)
	{
	echo "  SKIP: {$x}\n";
	}

foreach ($fail as $x)
	{
	echo "  FAIL: {$x}\n";
	}

exit($fail === [] ? 0 : 1);
