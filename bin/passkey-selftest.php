<?php
declare(strict_types=1);

/**
 * B1 Part 2 passkey self-test (steps 9 and 10).
 *
 * Contains a SOFTWARE AUTHENTICATOR: it makes real keys (P-256 and RSA with
 * openssl, Ed25519 with sodium when present), builds the CBOR attestation
 * object and signed assertions byte for byte as a browser and device would,
 * and runs them through PasskeyService. Then it tampers with them.
 *
 * Sections:
 *   Base64Url           round trips, strictness
 *   Cbor                every accepted type, every refusal, int/text key split
 *   AuthenticatorData   layout, flags, credential data, extensions, cut-offs
 *   CoseKey             ES256 / RS256 / EdDSA in and out, bad keys refused,
 *                       signatures checked
 *   Registration        options, success per algorithm, labels, and each
 *                       refusal (replay, duplicate, origin, RP ID, flags,
 *                       type, crossOrigin, id mismatch, other user's
 *                       challenge, expiry, not logged in, sizes, algorithm);
 *                       (B2 step 9) the "passkey added" notice: only to a
 *                       confirmed address, label escaped, device, address,
 *                       links from app.url, none for a refusal
 *   Login               options, success, session and counters, and each
 *                       refusal (replay, sign count equal / lower / reset,
 *                       signature, other key, user handle, unknown passkey,
 *                       other account, flags, origin, RP ID, type, disabled
 *                       user, login lengths, wrong-purpose and expired
 *                       challenges); synced passkeys (count 0) allowed;
 *                       password lockout ignored (F4 D)
 *   Store               list / rename / remove limited to the owner
 *   Password gate       (step 10, Q-P2 A) adding needs the current password:
 *                       blank, wrong (recorded), lockout, right (cleared);
 *                       no challenge exists without it
 *   Routes              (step 10) the real routes, pages and templates
 *                       through a real Kernel, one container per request:
 *                       login page box and script, passkey login end to end
 *                       (cookie, guest cleared, return path), CSRF, bad
 *                       input as JSON 400, account page, add with password,
 *                       rename, remove, another user's passkey untouchable,
 *                       logged-out JSON call sent to the login page
 *
 * Against the real database, in two throwaway accounts created at the start
 * and removed at the end, even on failure. Expiry is tested by moving times
 * in the database, never by sleeping.
 *
 * Run:
 *   php -d opcache.enable_cli=0 bin\passkey-selftest.php
 * or as a "bin" task on the dev status page. Exit 0 all pass, 1 any fail.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("passkey-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\CurrentUser;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\Passkey\AuthenticatorData;
use Bfm\Core\Auth\Passkey\Base64Url;
use Bfm\Core\Auth\Passkey\Cbor;
use Bfm\Core\Auth\Passkey\CborBytes;
use Bfm\Core\Auth\Passkey\CborMap;
use Bfm\Core\Auth\Passkey\CoseKey;
use Bfm\Core\Auth\Passkey\PasskeyChallenges;
use Bfm\Core\Auth\Passkey\PasskeyError;
use Bfm\Core\Auth\Passkey\PasskeyService;
use Bfm\Core\Auth\Passkey\PasskeyStore;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionRecord;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\AllowedOrigins;
use Bfm\Core\Http\HttpException;
use Bfm\Core\Http\Kernel;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Http\Router;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\MailQueue;
use Bfm\Core\Template\Engine;

date_default_timezone_set('UTC');

// Cookie names carry app.install_id (B2, P-7), as index.php sets them.
AuthCookies::configure(bfm_config());

/** Every test user's password. */
const PKTEST_PW = 'correct horse battery staple';

// ===========================================================================
// Test-side CBOR encoder (the device's half; the app only decodes)
// ===========================================================================

/** An ordered CBOR map for the encoder: pairs keep their order and kinds. */
final class PkTestMap
	{
	/**
	 * @param list<array{0:int|string, 1:mixed}> $pairs
	 */
	public function __construct(public readonly array $pairs)
		{
		}
	}

function bfm_pk_head(int $major, int $n): string
	{
	if ($n < 24)
		{
		return chr(($major << 5) | $n);
		}
	if ($n < 0x100)
		{
		return chr(($major << 5) | 24) . chr($n);
		}
	if ($n < 0x10000)
		{
		return chr(($major << 5) | 25) . pack('n', $n);
		}
	if ($n < 0x100000000)
		{
		return chr(($major << 5) | 26) . pack('N', $n);
		}
	return chr(($major << 5) | 27) . pack('J', $n);
	}

function bfm_pk_cbor(mixed $v): string
	{
	if (is_int($v))
		{
		return $v >= 0 ? bfm_pk_head(0, $v) : bfm_pk_head(1, -1 - $v);
		}
	if ($v instanceof CborBytes)
		{
		return bfm_pk_head(2, strlen($v->bytes)) . $v->bytes;
		}
	if (is_string($v))
		{
		return bfm_pk_head(3, strlen($v)) . $v;
		}
	if ($v === false)
		{
		return "\xf4";
		}
	if ($v === true)
		{
		return "\xf5";
		}
	if ($v === null)
		{
		return "\xf6";
		}
	if ($v instanceof PkTestMap)
		{
		$out = bfm_pk_head(5, count($v->pairs));
		foreach ($v->pairs as [$k, $val])
			{
			$out .= bfm_pk_cbor($k) . bfm_pk_cbor($val);
			}
		return $out;
		}
	if (is_array($v) && array_is_list($v))
		{
		$out = bfm_pk_head(4, count($v));
		foreach ($v as $item)
			{
			$out .= bfm_pk_cbor($item);
			}
		return $out;
		}
	throw new LogicException('Test encoder cannot encode ' . get_debug_type($v));
	}

// ===========================================================================
// Software authenticator
// ===========================================================================

/**
 * openssl_pkey_new() on Windows often needs an openssl.cnf it cannot find
 * by itself. Tries without one, then the usual XAMPP places.
 */
function bfm_pk_newkey(array $options): \OpenSSLAsymmetricKey
	{
	$candidates = [
		null,
		getenv('OPENSSL_CONF') ?: null,
		dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
		dirname(PHP_BINARY, 2) . '/apache/conf/openssl.cnf',
		'C:/xampp/php/extras/ssl/openssl.cnf',
		'C:/xampp/apache/conf/openssl.cnf',
	];
	$errors = [];

	foreach ($candidates as $cnf)
		{
		if ($cnf !== null && !is_file($cnf))
			{
			continue;
			}

		$key = @openssl_pkey_new($cnf === null ? $options : $options + ['config' => $cnf]);

		if ($key !== false)
			{
			return $key;
			}

		while (($e = openssl_error_string()) !== false)
			{
			$errors[] = $e;
			}
		}

	throw new RuntimeException('openssl_pkey_new failed: ' . implode(' | ', array_slice($errors, 0, 4)));
	}

/**
 * A device key: its COSE public key (for registration) and a signer.
 *
 * @return array{cose: PkTestMap, sign: \Closure(string): string, alg: int}
 */
function bfm_pk_device(string $kind): array
	{
	if ($kind === 'es256')
		{
		$key = bfm_pk_newkey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$d   = openssl_pkey_get_details($key);
		$x   = str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT);
		$y   = str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);

		return [
			'cose' => new PkTestMap([[1, 2], [3, -7], [-1, 1], [-2, new CborBytes($x)], [-3, new CborBytes($y)]]),
			'sign' => static function (string $data) use ($key): string
				{
				openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256);
				return $sig;
				},
			'alg'  => -7,
			'x'    => $x,
			'y'    => $y,
			];
		}

	if ($kind === 'rs256' || $kind === 'rs1024')
		{
		$key = bfm_pk_newkey(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $kind === 'rs256' ? 2048 : 1024]);
		$d   = openssl_pkey_get_details($key);

		return [
			'cose' => new PkTestMap([[1, 3], [3, -257], [-1, new CborBytes($d['rsa']['n'])], [-2, new CborBytes($d['rsa']['e'])]]),
			'sign' => static function (string $data) use ($key): string
				{
				openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256);
				return $sig;
				},
			'alg'  => -257,
			'n'    => $d['rsa']['n'],
			];
		}

	// ed25519
	$pair   = sodium_crypto_sign_keypair();
	$secret = sodium_crypto_sign_secretkey($pair);
	$public = sodium_crypto_sign_publickey($pair);

	return [
		'cose' => new PkTestMap([[1, 1], [3, -8], [-1, 6], [-2, new CborBytes($public)]]),
		'sign' => static fn (string $data): string => sodium_crypto_sign_detached($data, $secret),
		'alg'  => -8,
		];
	}

/**
 * The browser's registration response (toJSON() form) for $options.
 *
 * $o: origin (required), credId (required), cose (required), and optional
 * overrides: type, challenge, rpId, flags, count, rawId, fmt, attStmt,
 * omitAttStmt, crossOrigin, clientDataJSON (raw text).
 *
 * @param array<string,mixed> $options
 * @param array<string,mixed> $o
 * @return array<string,mixed>
 */
function bfm_pk_register(array $options, array $o): array
	{
	$client = [
		'type'        => $o['type'] ?? 'webauthn.create',
		'challenge'   => $o['challenge'] ?? $options['challenge'],
		'origin'      => $o['origin'],
		'crossOrigin' => $o['crossOrigin'] ?? false,
	];
	$clientJson = $o['clientDataJSON'] ?? json_encode($client, JSON_UNESCAPED_SLASHES);

	$credId   = $o['credId'];
	$authData = hash('sha256', $o['rpId'] ?? $options['rp']['id'], true)
		. chr($o['flags'] ?? 0x45)                 // UP | UV | AT
		. pack('N', $o['count'] ?? 0)
		. str_repeat("\0", 16)                     // AAGUID
		. pack('n', strlen($credId)) . $credId
		. bfm_pk_cbor($o['cose']);

	$pairs = [['fmt', $o['fmt'] ?? 'none']];
	if (empty($o['omitAttStmt']))
		{
		$pairs[] = ['attStmt', $o['attStmt'] ?? new PkTestMap([])];
		}
	$pairs[] = ['authData', new CborBytes($authData)];

	$rawId = $o['rawId'] ?? $credId;

	return [
		'id'                      => Base64Url::encode($rawId),
		'rawId'                   => Base64Url::encode($rawId),
		'type'                    => 'public-key',
		'response'                => [
			'clientDataJSON'    => Base64Url::encode($clientJson),
			'attestationObject' => Base64Url::encode(bfm_pk_cbor(new PkTestMap($pairs))),
			'transports'        => ['internal'],
			],
		'authenticatorAttachment' => 'platform',
		'clientExtensionResults'  => [],
		];
	}

/**
 * The browser's login response (toJSON() form) for $options.
 *
 * $o: origin, credId, sign (signer), userHandle (raw bytes, or null to
 * leave it out); optional: type, challenge, rpId, flags, count, flipSig.
 *
 * @param array<string,mixed> $options
 * @param array<string,mixed> $o
 * @return array<string,mixed>
 */
function bfm_pk_assert(array $options, array $o): array
	{
	$clientJson = json_encode([
		'type'        => $o['type'] ?? 'webauthn.get',
		'challenge'   => $o['challenge'] ?? $options['challenge'],
		'origin'      => $o['origin'],
		'crossOrigin' => false,
	], JSON_UNESCAPED_SLASHES);

	$authData = hash('sha256', $o['rpId'] ?? $options['rpId'], true)
		. chr($o['flags'] ?? 0x05)                 // UP | UV
		. pack('N', $o['count'] ?? 0);

	$sig = ($o['sign'])($authData . hash('sha256', $clientJson, true));

	if (!empty($o['flipSig']))
		{
		$last = strlen($sig) - 1;
		$sig[$last] = chr(ord($sig[$last]) ^ 0x01);
		}

	$inner = [
		'clientDataJSON'    => Base64Url::encode($clientJson),
		'authenticatorData' => Base64Url::encode($authData),
		'signature'         => Base64Url::encode($sig),
		];

	if ($o['userHandle'] !== null)
		{
		$inner['userHandle'] = Base64Url::encode($o['userHandle']);
		}

	return [
		'id'                      => Base64Url::encode($o['credId']),
		'rawId'                   => Base64Url::encode($o['credId']),
		'type'                    => 'public-key',
		'response'                => $inner,
		'authenticatorAttachment' => 'platform',
		'clientExtensionResults'  => [],
		];
	}

// ===========================================================================
// Harness
// ===========================================================================
$fail = [];
$ok   = 0;

$check = static function (string $name, bool $cond) use (&$fail, &$ok): void
	{
	$cond ? $ok++ : $fail[] = $name;
	};

$throws = static function (callable $fn): bool
	{
	try
		{
		$fn();
		return false;
		}
	catch (\RuntimeException | \LogicException)
		{
		return true;
		}
	};

/** The user message of the PasskeyError $fn throws; null when it does not throw one. */
$refusal = static function (callable $fn): ?string
	{
	try
		{
		$fn();
		return null;
		}
	catch (PasskeyError $e)
		{
		return $e->userMessage;
		}
	};

$hasSodium = CoseKey::eddsaAvailable();

// ===========================================================================
// Base64Url
// ===========================================================================
$rt = true;
for ($i = 0; $i <= 40; $i++)
	{
	// random_bytes(0) is a ValueError on this PHP, so length 0 is written out.
	$b = $i === 0 ? '' : random_bytes($i);
	$rt = $rt && Base64Url::decode(Base64Url::encode($b)) === $b;
	}
$check('b64: round trip 0-40 bytes', $rt);
$check('b64: alphabet', Base64Url::encode("\xfb\xff\xbf") === '-_-_');
$check('b64: no padding written', Base64Url::encode('a') === 'YQ');
$check('b64: "=" refused', Base64Url::decode('YQ==') === null);
$check('b64: "+" and "/" refused', Base64Url::decode('+/+/') === null);
$check('b64: whitespace refused', Base64Url::decode('YQ ') === null);
$check('b64: impossible length refused', Base64Url::decode('YWJjZ') === null);
$check('b64: empty is empty', Base64Url::decode('') === '');

// ===========================================================================
// Cbor
// ===========================================================================
$ints = [0, 1, 23, 24, 255, 256, 65535, 65536, 4294967295, 4294967296, PHP_INT_MAX, -1, -24, -25, -256, -257, PHP_INT_MIN];
$allInts = true;
foreach ($ints as $n)
	{
	$allInts = $allInts && Cbor::decode(bfm_pk_cbor($n)) === $n;
	}
$check('cbor: integers round trip, incl. PHP_INT_MAX and PHP_INT_MIN', $allInts);
$check('cbor: non-minimal length accepted', Cbor::decode("\x18\x05") === 5);

$b = Cbor::decode(bfm_pk_cbor(new CborBytes("\x00\xff")));
$check('cbor: byte string -> CborBytes', $b instanceof CborBytes && $b->bytes === "\x00\xff");
$check('cbor: text string -> string', Cbor::decode(bfm_pk_cbor('héllo')) === 'héllo');
$check('cbor: false/true/null', Cbor::decode("\xf4") === false && Cbor::decode("\xf5") === true && Cbor::decode("\xf6") === null);
$check('cbor: array', Cbor::decode(bfm_pk_cbor([1, 'a', [2]])) === [1, 'a', [2]]);

$m = Cbor::decode(bfm_pk_cbor(new PkTestMap([[3, 'int three'], ['3', 'text three'], [-1, new CborBytes('k')]])));
$check('cbor: map decoded', $m instanceof CborMap && $m->count() === 3);
$check('cbor: int key 3 and text key "3" kept apart',
	$m instanceof CborMap && $m->get(3) === 'int three' && $m->get('3') === 'text three');
$check('cbor: typed getters', $m instanceof CborMap && $m->text(3) === 'int three' && $m->bytes(-1) === 'k'
	&& $m->int(99) === null && !$m->has(99));
$check('cbor: int() on text throws', $throws(static fn () => $m->int(3)));
$check('cbor: bytes() on text throws', $throws(static fn () => $m->bytes('3')));
$check('cbor: text() on bytes throws', $throws(static fn () => $m->text(-1)));
$check('cbor: map() on text throws', $throws(static fn () => $m->map(3)));

$refused = [
	'empty input'              => '',
	'tag'                      => "\xc0\x00",
	'half float'               => "\xf9\x00\x00",
	'double'                   => "\xfb" . str_repeat("\x00", 8),
	'undefined'                => "\xf7",
	'simple value'             => "\xe0",
	'indefinite array'         => "\x9f\x01\xff",
	'indefinite bytes'         => "\x5f\x41\x00\xff",
	'reserved length code'     => "\x1c",
	'integer beyond PHP int'   => "\x1b\xff\xff\xff\xff\xff\xff\xff\xff",
	'huge declared length'     => "\x5b\x40\x00\x00\x00\x00\x00\x00\x00",
	'length past the end'      => "\x42a",
	'invalid UTF-8 text'       => "\x62\xc3\x28",
	'byte-string map key'      => "\xa1\x41\x00\x00",
	'array map key'            => "\xa1\x80\x00",
	'duplicate int key'        => "\xa2\x01\x00\x01\x00",
	'duplicate text key'       => "\xa2\x61a\x00\x61a\x00",
	'nesting too deep'         => str_repeat("\x81", Cbor::MAX_DEPTH + 1) . "\x00",
	'too many entries'         => "\x99\x04\x01" . str_repeat("\x00", 1025),
	'trailing byte'            => "\x00\x00",
	'map cut short'            => "\xa2\x01\x00",
	];
foreach ($refused as $label => $bytes)
	{
	$check('cbor: refused - ' . $label, $throws(static fn () => Cbor::decode($bytes)));
	}
$check('cbor: max depth itself accepted', Cbor::decode(str_repeat("\x81", Cbor::MAX_DEPTH) . "\x00") !== null);

$offset = 1;
$check('cbor: decodeAt reads one item and moves the offset',
	Cbor::decodeAt("\xff\x19\x01\x00\xee", $offset) === 256 && $offset === 4);
$bad = 99;
$check('cbor: decodeAt refuses an offset outside the data', $throws(static fn () => Cbor::decodeAt("\x00", $bad)));

// ===========================================================================
// AuthenticatorData
// ===========================================================================
$rpHash = hash('sha256', 'bfm.example', true);

$ad = AuthenticatorData::parse($rpHash . "\x05" . pack('N', 7));
$check('authdata: minimal 37 bytes', $ad->rpIdHash === $rpHash && $ad->signCount === 7
	&& $ad->userPresent() && $ad->userVerified() && !$ad->hasCredential());
$check('authdata: flags read', !AuthenticatorData::parse($rpHash . "\x01" . pack('N', 0))->userVerified());
$check('authdata: under 37 bytes refused', $throws(static fn () => AuthenticatorData::parse(str_repeat("\0", 36))));
$check('authdata: extra byte refused', $throws(static fn () => AuthenticatorData::parse($rpHash . "\x05" . pack('N', 0) . "\x00")));

$coseStub = bfm_pk_cbor(new PkTestMap([[1, 2], [3, -7]]));
$withCred = $rpHash . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', 4) . 'CRED' . $coseStub;
$ad = AuthenticatorData::parse($withCred);
$check('authdata: credential data read', $ad->hasCredential() && $ad->credentialId === 'CRED'
	&& $ad->credentialKey instanceof CborMap && $ad->credentialKey->int(3) === -7);
$check('authdata: credential data cut short refused',
	$throws(static fn () => AuthenticatorData::parse($rpHash . "\x45" . pack('N', 0) . str_repeat("\0", 10))));
$check('authdata: zero-length credential id refused',
	$throws(static fn () => AuthenticatorData::parse($rpHash . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', 0) . $coseStub)));
$check('authdata: credential id past the end refused',
	$throws(static fn () => AuthenticatorData::parse($rpHash . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', 500) . 'CRED')));
$check('authdata: credential key not a map refused',
	$throws(static fn () => AuthenticatorData::parse($rpHash . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', 4) . 'CRED' . "\x01")));
$check('authdata: bytes after the key refused', $throws(static fn () => AuthenticatorData::parse($withCred . "\x00")));

$ext = bfm_pk_cbor(new PkTestMap([['credProtect', 2]]));
$check('authdata: extensions consumed (ED)',
	AuthenticatorData::parse($rpHash . "\x85" . pack('N', 0) . $ext)->signCount === 0);
$check('authdata: ED set, extensions not a map refused',
	$throws(static fn () => AuthenticatorData::parse($rpHash . "\x85" . pack('N', 0) . "\x01")));
$check('authdata: ED set, extensions missing refused',
	$throws(static fn () => AuthenticatorData::parse($rpHash . "\x85" . pack('N', 0))));

// ===========================================================================
// Keys (software authenticator devices)
// ===========================================================================
try
	{
	$es  = bfm_pk_device('es256');
	$rs  = bfm_pk_device('rs256');
	$rsW = bfm_pk_device('rs1024');
	$es2 = bfm_pk_device('es256');
	}
catch (\Throwable $e)
	{
	echo 'passkey-selftest: cannot make test keys: ' . $e->getMessage() . "\n";
	echo "passkey-selftest: {$ok} passed, " . count($fail) . " failed\n";
	exit(1);
	}
$ed = $hasSodium ? bfm_pk_device('ed25519') : null;

$coseOf = static fn (PkTestMap $m): CborMap => Cbor::decode(bfm_pk_cbor($m));

// ===========================================================================
// CoseKey
// ===========================================================================
$k = CoseKey::fromCose($coseOf($es['cose']));
$check('cose: ES256 accepted, stored as PEM', $k->algorithm === -7 && str_starts_with($k->stored, '-----BEGIN PUBLIC KEY-----'));
$sig = ($es['sign'])('hello');
$check('cose: ES256 good signature verifies', $k->verify('hello', $sig));
$check('cose: ES256 other data fails', !$k->verify('hellO', $sig));
$check('cose: ES256 other key fails', !$k->verify('hello', ($es2['sign'])('hello')));
$check('cose: ES256 garbage signature fails, no throw', !$k->verify('hello', 'not a signature'));
$check('cose: fromStored round trip verifies', CoseKey::fromStored(-7, $k->stored)->verify('hello', $sig));

$badY = $es['y'];
$badY[31] = chr(ord($badY[31]) ^ 0x01);
$check('cose: ES256 point not on the curve refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 2], [3, -7], [-1, 1], [-2, new CborBytes($es['x'])], [-3, new CborBytes($badY)]])))));
$check('cose: ES256 wrong curve refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 2], [3, -7], [-1, 2], [-2, new CborBytes($es['x'])], [-3, new CborBytes($es['y'])]])))));
$check('cose: ES256 wrong key type refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 3], [3, -7], [-1, 1], [-2, new CborBytes($es['x'])], [-3, new CborBytes($es['y'])]])))));
$check('cose: ES256 31-byte x refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 2], [3, -7], [-1, 1], [-2, new CborBytes(substr($es['x'], 1))], [-3, new CborBytes($es['y'])]])))));
$check('cose: ES256 coordinates as text refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 2], [3, -7], [-1, 1], [-2, 'x'], [-3, 'y']])))));
$check('cose: text key "3" is not the algorithm', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 2], ['3', -7], [-1, 1], [-2, new CborBytes($es['x'])], [-3, new CborBytes($es['y'])]])))));
$check('cose: unsupported algorithm refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap([[1, 2], [3, -35]])))));
$check('cose: fromStored unknown algorithm refused', $throws(static fn () => CoseKey::fromStored(-35, 'x')));
$check('cose: unreadable stored PEM verifies false', !CoseKey::fromStored(-7, 'not a pem')->verify('hello', $sig));

$r = CoseKey::fromCose($coseOf($rs['cose']));
$rsig = ($rs['sign'])('hello');
$check('cose: RS256 2048 accepted, verifies', $r->algorithm === -257 && $r->verify('hello', $rsig));
$check('cose: RS256 bad signature fails', !$r->verify('hellO', $rsig));
$check('cose: RS256 1024-bit refused', $throws(static fn () => CoseKey::fromCose($coseOf($rsW['cose']))));
$check('cose: RS256 exponent 1 refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 3], [3, -257], [-1, new CborBytes($rs['n'])], [-2, new CborBytes("\x01")]])))));
$check('cose: RS256 even exponent refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 3], [3, -257], [-1, new CborBytes($rs['n'])], [-2, new CborBytes("\x01\x00\x00")]])))));
$check('cose: RS256 leading zero bytes on n tolerated', CoseKey::fromCose($coseOf(new PkTestMap(
	[[1, 3], [3, -257], [-1, new CborBytes("\x00\x00" . $rs['n'])], [-2, new CborBytes("\x01\x00\x01")]])))->verify('hello', $rsig));

if ($ed !== null)
	{
	$e = CoseKey::fromCose($coseOf($ed['cose']));
	$check('cose: EdDSA accepted, stored raw base64url', $e->algorithm === -8 && strlen((string) Base64Url::decode($e->stored)) === 32);
	$check('cose: EdDSA verifies', $e->verify('hello', ($ed['sign'])('hello')));
	$check('cose: EdDSA bad signature fails', !$e->verify('hellO', ($ed['sign'])('hello')));
	$check('cose: EdDSA short signature fails, no throw', !$e->verify('hello', 'short'));
	$check('cose: EdDSA wrong curve refused', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
		[[1, 1], [3, -8], [-1, 7], [-2, new CborBytes(str_repeat('a', 32))]])))));
	}
else
	{
	$check('cose: EdDSA refused without sodium', $throws(static fn () => CoseKey::fromCose($coseOf(new PkTestMap(
		[[1, 1], [3, -8], [-1, 6], [-2, new CborBytes(str_repeat('a', 32))]])))));
	}

// ===========================================================================
// PasskeyService against the real database
// ===========================================================================
$config    = bfm_config();
$container = new Container();
((require $basePath . '/core/services.php')($config))($container);

$check('services: PasskeyService registered', $container->has(PasskeyService::class));

try
	{
	$pdo = $container->get(\PDO::class);
	$check('services: PasskeyService builds', $container->get(PasskeyService::class) instanceof PasskeyService);
	}
catch (\Throwable $e)
	{
	echo 'passkey-selftest: database unavailable (' . $e->getMessage() . "), cannot run the service checks.\n";
	echo "passkey-selftest: {$ok} passed, " . count($fail) . " failed\n";
	foreach ($fail as $f)
		{
		echo "  FAIL: {$f}\n";
		}
	exit(1);
	}

$slugs      = ['selftest-' . bin2hex(random_bytes(4)), 'selftest-' . bin2hex(random_bytes(4))];
$accountIds = [];
$logDir     = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-pktest-' . bin2hex(random_bytes(3));

try
	{
	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};

	foreach ($slugs as $s)
		{
		$q('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())', ['n' => 'passkey-selftest', 's' => $s]);
		$accountIds[] = (int) $pdo->lastInsertId();
		}
	[$acctA, $acctB] = $accountIds;

	// B3: each account's starting roles and Limits; every user needs a Limit.
	require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
	$fullLimit = [];
	foreach ($accountIds as $a)
		{
		$fullLimit[$a] = bfm_selftest_seed($pdo, $a)['full'];
		}

	$newUser = static function (int $account, string $login, string $name) use ($q, $pdo, $fullLimit): CurrentUser
		{
		$q('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, created_at) VALUES (:a, :l, :d, :h, :lim, NOW())',
			['a' => $account, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash(PKTEST_PW), 'lim' => $fullLimit[$account]]);
		return new CurrentUser((int) $pdo->lastInsertId(), $login, $name, false, null);
		};

	$ann   = $newUser($acctA, 'ann@selftest.local', 'Ann');
	$bob   = $newUser($acctA, 'bob@selftest.local', 'Bob');
	$carl  = $newUser($acctA, 'carl@selftest.local', 'Carl');
	$other = $newUser($acctB, 'ann@selftest.local', 'Ann elsewhere');

	$tenantA = new TenantContext();
	$tenantA->bind($acctA);
	$tenantB = new TenantContext();
	$tenantB->bind($acctB);

	$authOn  = AuthConfig::fromConfig([]);
	$authOff = AuthConfig::fromConfig(['auth' => ['allow_indefinite' => false]]);
	$origins = AllowedOrigins::fromConfig(['app' => ['url' => 'https://bfm.example', 'extra_origins' => ['http://localhost:8085']]]);
	$logger  = new Logger($logDir);

	$ORIGIN = 'https://bfm.example';
	$UA     = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

	// B2 step 9: "A passkey was added" notices are queued through a 'file'
	// transport (queue() never sends; a sweep would only write .eml files)
	// on the real templates, so the test can read them from mail_queue.
	$pkMailCfg = MailConfig::fromConfig(['app' => ['url' => 'https://bfm.example'], 'mail' => ['transport' => 'file', 'from_name' => 'Passkey Test']]);

	$svc = static function (?CurrentUser $user, TenantContext $t, ?AuthConfig $a = null, int $sessionId = 0) use ($pdo, $origins, $logger, $authOn, $pkMailCfg, $container, $logDir): PasskeyService
		{
		$a ??= $authOn;
		$ctx = new SessionContext();
		if ($user === null)
			{
			$ctx->bindGuest();
			}
		else
			{
			$ctx->bind(new SessionRecord($sessionId, $user->id, 'browser', 'password', str_repeat('a', 64), null, false), $user);
			}
		return new PasskeyService(
			new PasskeyStore($pdo, $t),
			new PasskeyChallenges($pdo, $t),
			new SessionStore($pdo, $t, $a),
			$ctx,
			new CredentialStore($pdo, $t),
			new LoginThrottle($pdo, $t, $a),
			$origins,
			$a,
			$logger,
			new SecurityNotices(
				new CredentialStore($pdo, $t),
				new Mailer(
					$container->get(Engine::class),
					new MailQueue($pdo, $t, $pkMailCfg->makeTransport($logDir, $logger), $pkMailCfg->builder(), $logger),
					$pkMailCfg,
					'https://bfm.example',
				),
				$logger,
			),
			new \Bfm\Core\Log\ActivityLog($pdo, $t, $ctx),
			new \Bfm\Core\Db\Transaction($pdo),
		);
		};

	$challengeRow = static function (array $options) use ($q): array|false
		{
		$raw = (string) Base64Url::decode($options['challenge']);
		return $q('SELECT * FROM passkey_challenges WHERE challenge_hash = :h', ['h' => hash('sha256', $raw)])->fetch();
		};
	$passkeyRow = static fn (int $id): array|false => $q('SELECT * FROM passkeys WHERE id = :id', ['id' => $id])->fetch();
	$sessionsOf = static fn (int $uid): int => (int) $q('SELECT COUNT(*) FROM sessions WHERE user_id = :u', ['u' => $uid])->fetchColumn();

	$annSvc = $svc($ann, $tenantA);

	// =======================================================================
	// Registration
	// =======================================================================
	$opt = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$algs = array_column($opt['pubKeyCredParams'], 'alg');
	$check('reg options: rp id and name are the host', $opt['rp'] === ['id' => 'bfm.example', 'name' => 'bfm.example']);
	$check('reg options: user handle is the id as 8 bytes',
		$opt['user']['id'] === Base64Url::encode(pack('J', $ann->id)) && $opt['user']['name'] === 'ann@selftest.local'
		&& $opt['user']['displayName'] === 'Ann');
	$check('reg options: 32-byte challenge', strlen((string) Base64Url::decode($opt['challenge'])) === 32);
	$check('reg options: algorithms', $hasSodium ? $algs === [-8, -7, -257] : $algs === [-7, -257]);
	$check('reg options: discoverable + user verification required',
		$opt['authenticatorSelection'] === ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required']);
	$check('reg options: attestation none, 5 minute timeout', $opt['attestation'] === 'none' && $opt['timeout'] === 300000);
	$check('reg options: nothing to exclude yet', $opt['excludeCredentials'] === []);
	$check('reg options: json_encode clean', json_encode($opt) !== false);

	$row = $challengeRow($opt);
	$check('challenge: stored as hash, purpose, user',
		$row !== false && $row['purpose'] === 'register' && (int) $row['user_id'] === $ann->id
		&& (int) $row['account_id'] === $acctA && strlen($row['challenge_hash']) === 64);
	$check('challenge: raw value not in the table',
		(int) $q('SELECT COUNT(*) FROM passkey_challenges WHERE challenge_hash = :c', ['c' => $opt['challenge']])->fetchColumn() === 0);
	$life = (int) $q('SELECT TIMESTAMPDIFF(SECOND, created_at, expires_at) FROM passkey_challenges WHERE id = :id', ['id' => $row['id']])->fetchColumn();
	$check('challenge: lives 5 minutes', $life === 300);

	// --- success (ES256) ----------------------------------------------------
	$credA = random_bytes(32);
	$resp  = bfm_pk_register($opt, ['origin' => $ORIGIN, 'credId' => $credA, 'cose' => $es['cose']]);
	$reg   = $annSvc->finishRegistration($resp, '', $UA);
	$pkA   = $passkeyRow($reg['id']);
	$check('reg ES256: stored', $pkA !== false && (int) $pkA['user_id'] === $ann->id && (int) $pkA['algorithm'] === -7
		&& (int) $pkA['account_id'] === $acctA && (int) $pkA['sign_count'] === 0);
	$check('reg ES256: credential id stored as base64url', $pkA !== false && $pkA['credential_id'] === Base64Url::encode($credA));
	$check('reg ES256: default label from the browser', $reg['label'] === 'Chrome on Windows' && $pkA['label'] === 'Chrome on Windows');
	$check('reg ES256: challenge spent', $challengeRow($opt) === false);

	$addedMail = static fn (): array => (array) ($q("SELECT * FROM mail_queue WHERE account_id = :a AND kind = 'notice.passkey_added' ORDER BY id DESC LIMIT 1", ['a' => $acctA])->fetch() ?: []);
	$addedRows = static fn (): int => (int) $q("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notice.passkey_added'", ['a' => $acctA])->fetchColumn();
	$check('notice (B2 step 9): none without a confirmed contact address', $addedRows() === 0);

	$refused = $refusal(static fn () => $annSvc->finishRegistration($resp, '', $UA));
	$check('reg: same response again refused (challenge used)', $refused !== null && str_contains($refused, 'expired or was already used'));

	$opt2 = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$check('reg options: existing passkey excluded',
		$opt2['excludeCredentials'] === [['type' => 'public-key', 'id' => Base64Url::encode($credA)]]);
	$refused = $refusal(static fn () => $annSvc->finishRegistration(
		bfm_pk_register($opt2, ['origin' => $ORIGIN, 'credId' => $credA, 'cose' => $es['cose']]), '', $UA));
	$check('reg: duplicate credential id refused', $refused === 'This passkey is already registered.');

	// --- labels (and, B2 step 9, the "passkey added" notice) -------------------
	$q('UPDATE users SET contact_email = :e, contact_verified_at = NOW() WHERE id = :u', ['e' => 'ann@mail.example', 'u' => $ann->id]);
	$opt  = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$credR = random_bytes(24);
	$reg  = $annSvc->finishRegistration(
		bfm_pk_register($opt, ['origin' => $ORIGIN, 'credId' => $credR, 'cose' => $rs['cose'], 'count' => 5]),
		"  Work\tlaptop <b>\x01  ", $UA, '198.51.100.4');
	$pkR = $passkeyRow($reg['id']);
	$check('reg RS256: stored with its count', $pkR !== false && (int) $pkR['algorithm'] === -257 && (int) $pkR['sign_count'] === 5);
	$check('reg: label cleaned', $reg['label'] === 'Work laptop <b>');

	$nm   = $addedMail();
	$html = (string) ($nm['body_html'] ?? '');
	$check('notice: queued (not sent now) to the confirmed contact address',
		$addedRows() === 1 && ($nm['state'] ?? '') === 'waiting' && ($nm['to_address'] ?? '') === 'ann@mail.example', (string) ($nm['to_address'] ?? ''));
	$check('notice: subject', ($nm['subject'] ?? '') === 'A passkey was added to your login on Passkey Test', (string) ($nm['subject'] ?? ''));
	$check('notice: the label (escaped), the login, the device and the address',
		str_contains($html, 'Work laptop &lt;b&gt;') && !str_contains($html, 'Work laptop <b>') && str_contains($html, 'ann@selftest.local')
		&& str_contains($html, 'Chrome on Windows') && str_contains($html, '198.51.100.4'));
	$check('notice: reset and passkeys links built from app.url',
		str_contains($html, 'href="https://bfm.example/password/reset"') && str_contains($html, 'href="https://bfm.example/account/passkeys"'));
	$check('notice: a text copy', str_contains((string) ($nm['body_text'] ?? ''), 'Work laptop <b>'));
	$refused = $refusal(static fn () => $annSvc->finishRegistration(
		bfm_pk_register($opt, ['origin' => $ORIGIN, 'credId' => random_bytes(16), 'cose' => $rs['cose']]), '', $UA, '198.51.100.4'));
	$check('notice: none for a refused registration', $refused !== null && $addedRows() === 1);
	// Unconfirmed from here on: the registrations below must queue nothing.
	$q('UPDATE users SET contact_verified_at = NULL WHERE id = :u', ['u' => $ann->id]);
	$check('label: cut to 100 characters', mb_strlen(PasskeyStore::cleanLabel(str_repeat('é', 150))) === 100);
	$check('label: invalid UTF-8 becomes empty', PasskeyStore::cleanLabel("bad\xc3\x28") === '');

	// --- the extra (dev) origin, RP ID localhost --------------------------------
	$optL = $annSvc->registrationOptions('http://localhost:8085', PKTEST_PW, null);
	$check('reg options: extra origin gives rp id localhost', $optL['rp']['id'] === 'localhost');
	$credL = random_bytes(16);
	$regL = $annSvc->finishRegistration(
		bfm_pk_register($optL, ['origin' => 'http://localhost:8085', 'credId' => $credL, 'cose' => $es2['cose']]), 'Local', $UA);
	$check('reg: accepted at the extra origin', $regL['label'] === 'Local');

	// --- attestation other than none is ignored, not checked -------------------
	$opt = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$credP = random_bytes(16);
	$regP = $annSvc->finishRegistration(bfm_pk_register($opt, [
		'origin' => $ORIGIN, 'credId' => $credP, 'cose' => $es2['cose'], 'fmt' => 'packed',
		'attStmt' => new PkTestMap([['alg', -7], ['sig', new CborBytes('whatever')]]),
		]), 'Packed', $UA);
	$check('reg: attestation statement ignored (fmt packed accepted)', $regP['label'] === 'Packed');

	if ($ed !== null)
		{
		$opt = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
		$credE = random_bytes(16);
		$regE = $annSvc->finishRegistration(
			bfm_pk_register($opt, ['origin' => $ORIGIN, 'credId' => $credE, 'cose' => $ed['cose'], 'count' => 1]), 'Ed', $UA);
		$pkE = $passkeyRow($regE['id']);
		$check('reg EdDSA: stored', $pkE !== false && (int) $pkE['algorithm'] === -8);
		}
	$check('notice: none while the address is unconfirmed', $addedRows() === 1);

	// --- refusals -------------------------------------------------------------
	$regRefusal = static function (array $overrides, ?PasskeyService $service = null, ?array $options = null)
		use ($annSvc, $refusal, $ORIGIN, $es, $UA): ?string
		{
		$service ??= $annSvc;
		$options ??= $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
		$o = $overrides + ['origin' => $ORIGIN, 'credId' => random_bytes(16), 'cose' => $es['cose']];
		return $refusal(static fn () => $service->finishRegistration(bfm_pk_register($options, $o), '', $UA));
		};

	$unreadable = 'The passkey response could not be read. Try again.';

	$check('reg refused: foreign origin', $regRefusal(['origin' => 'https://evil.example']) === 'Passkeys are not accepted from this address.');
	$optX = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$regRefusal(['origin' => 'https://evil.example'], null, $optX);
	$check('reg refused: foreign origin still spends the challenge', $challengeRow($optX) === false);
	$check('reg refused: RP ID hash of another site', $regRefusal(['rpId' => 'evil.example']) === 'This passkey belongs to a different site address.');
	$check('reg refused: RP ID of the extra origin used at the main one', $regRefusal(['rpId' => 'localhost']) === 'This passkey belongs to a different site address.');
	$check('reg refused: user not verified', str_contains((string) $regRefusal(['flags' => 0x41]), 'did not confirm it was you'));
	$check('reg refused: user not present', str_contains((string) $regRefusal(['flags' => 0x44]), 'did not confirm it was you'));
	$check('reg refused: no credential data (AT off)', $regRefusal(['flags' => 0x05]) === $unreadable);
	$check('reg refused: webauthn.get type', $regRefusal(['type' => 'webauthn.get']) === $unreadable);
	$check('reg refused: crossOrigin true', $regRefusal(['crossOrigin' => true]) === 'Passkeys cannot be used from inside another site\'s page.');
	$check('reg refused: rawId differs from the credential', $regRefusal(['rawId' => random_bytes(16)]) === $unreadable);
	$check('reg refused: attStmt missing', $regRefusal(['omitAttStmt' => true]) === $unreadable);
	$check('reg refused: challenge never issued', str_contains((string) $regRefusal(['challenge' => Base64Url::encode(random_bytes(32))]), 'expired or was already used'));
	$check('reg refused: short challenge', $regRefusal(['challenge' => Base64Url::encode(random_bytes(16))]) === $unreadable);
	$check('reg refused: clientDataJSON not JSON', $regRefusal(['clientDataJSON' => '{not json']) === $unreadable);
	$check('reg refused: clientDataJSON too large',
		$regRefusal(['clientDataJSON' => json_encode(['type' => 'webauthn.create', 'pad' => str_repeat('x', 9000)])]) === $unreadable);
	$check('reg refused: 192-byte credential id',
		str_contains((string) $regRefusal(['credId' => random_bytes(192)]), 'longer than this site can store'));
	$check('reg refused: unsupported algorithm',
		str_contains((string) $regRefusal(['cose' => new PkTestMap([[1, 2], [3, -35]])]), 'cannot use'));
	$check('reg refused: RSA 1024', str_contains((string) $regRefusal(['cose' => $rsW['cose']]), 'cannot use'));

	$bobSvc = $svc($bob, $tenantA);
	$optAnn = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$check('reg refused: another user\'s challenge',
		str_contains((string) $regRefusal([], $bobSvc, $optAnn), 'expired or was already used'));
	$check('reg refused: the other user\'s attempt spent it', $challengeRow($optAnn) === false);

	$optOld = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$q('UPDATE passkey_challenges SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE challenge_hash = :h',
		['h' => hash('sha256', (string) Base64Url::decode($optOld['challenge']))]);
	$check('reg refused: expired challenge', str_contains((string) $regRefusal([], null, $optOld), 'expired or was already used'));
	$check('reg refused: expired challenge row removed', $challengeRow($optOld) === false);

	$guestSvc = $svc(null, $tenantA);
	$check('reg refused: not logged in (options)', $refusal(static fn () => $guestSvc->registrationOptions($ORIGIN, PKTEST_PW, null)) === 'Log in first, then add a passkey.');
	$check('reg refused: not logged in (finish)', $refusal(static fn () => $guestSvc->finishRegistration(
		bfm_pk_register($opt, ['origin' => $ORIGIN, 'credId' => random_bytes(16), 'cose' => $es['cose']]), '', $UA)) === 'Log in first, then add a passkey.');
	$check('reg refused: options for a foreign origin', $refusal(static fn () => $annSvc->registrationOptions('https://evil.example', PKTEST_PW, null)) !== null);
	$check('reg refused: options for a non-origin', $refusal(static fn () => $annSvc->registrationOptions('https://bfm.example/path', PKTEST_PW, null)) !== null);

	$shapes = [
		'type missing'        => static fn (array $r): array => array_diff_key($r, ['type' => 1]),
		'rawId not base64url' => static fn (array $r): array => ['rawId' => 'a+b/'] + $r,
		'id differs'          => static fn (array $r): array => ['id' => Base64Url::encode('zz')] + $r,
		'response missing'    => static fn (array $r): array => array_diff_key($r, ['response' => 1]),
		'field not a string'  => static function (array $r): array
			{
			$r['response']['attestationObject'] = ['x'];
			return $r;
			},
		];
	foreach ($shapes as $label => $mangle)
		{
		$o = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
		$r = $mangle(bfm_pk_register($o, ['origin' => $ORIGIN, 'credId' => random_bytes(16), 'cose' => $es['cose']]));
		$check('reg refused: ' . $label, $refusal(static fn () => $annSvc->finishRegistration($r, '', $UA)) === $unreadable);
		}

	$check('reg: nothing stored by the refusals',
		(int) $q('SELECT COUNT(*) FROM passkeys WHERE account_id = :a', ['a' => $acctA])->fetchColumn() === ($ed !== null ? 5 : 4));

	// =======================================================================
	// Login
	// =======================================================================
	$guest = $svc(null, $tenantA);
	$lopt  = $guest->loginOptions($ORIGIN);
	$check('login options: shape', $lopt['rpId'] === 'bfm.example' && $lopt['allowCredentials'] === []
		&& $lopt['userVerification'] === 'required' && $lopt['timeout'] === 300000
		&& strlen((string) Base64Url::decode($lopt['challenge'])) === 32);
	$row = $challengeRow($lopt);
	$check('login options: challenge has no user', $row !== false && $row['purpose'] === 'login' && $row['user_id'] === null);

	$annHandle = pack('J', $ann->id);
	$assertA = static fn (array $options, array $o = []) => bfm_pk_assert($options, $o + [
		'origin' => $ORIGIN, 'credId' => $credA, 'sign' => $es['sign'], 'userHandle' => $annHandle,
		]);

	// --- success, synced-style count 0 -----------------------------------------
	$before = $sessionsOf($ann->id);
	$out = $guest->finishLogin($assertA($lopt), 'fixed', '203.0.113.5', $UA);
	$check('login ES256: accepted', $out->ok);
	$sess = $q('SELECT * FROM sessions WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => $ann->id])->fetch();
	$check('login: new session, method passkey, chosen length',
		$sessionsOf($ann->id) === $before + 1 && $sess['login_method'] === 'passkey' && $sess['length_kind'] === 'fixed'
		&& $sess['ip_address'] === '203.0.113.5');
	$check('login: the session names its passkey (finding 16)', (int) $sess['passkey_id'] === (int) $pkA['id']);
	$check('login: cookie set through the outcome',
		array_key_exists(AuthCookies::sessionName(true), $out->applyCookies(Response::text(''), true)->cookies()));
	$pk = $passkeyRow((int) $pkA['id']);
	$check('login: last used stamped', $pk !== false && $pk['last_used_at'] !== null);
	$check('login: user last_login_at stamped',
		$q('SELECT last_login_at FROM users WHERE id = :u', ['u' => $ann->id])->fetchColumn() !== null);

	$check('login refused: same response again', !$guest->finishLogin($assertA($lopt), 'fixed', null, $UA)->ok);

	$out2 = $guest->finishLogin($assertA($guest->loginOptions($ORIGIN)), 'browser', null, $UA);
	$check('login: count 0 again is fine (synced passkey)', $out2->ok);

	// --- sign counter (P-5 A) ---------------------------------------------------
	$assertR = static fn (array $options, int $count, array $o = []) => bfm_pk_assert($options, $o + [
		'origin' => $ORIGIN, 'credId' => $credR, 'sign' => $rs['sign'], 'userHandle' => $annHandle, 'count' => $count,
		]);
	$check('count: 6 after 5 accepted (RS256)', $guest->finishLogin($assertR($guest->loginOptions($ORIGIN), 6), 'browser', null, $UA)->ok);
	$check('count: stored 6', (int) $passkeyRow((int) $pkR['id'])['sign_count'] === 6);

	$before = $sessionsOf($ann->id);
	$o = $guest->finishLogin($assertR($guest->loginOptions($ORIGIN), 6), 'browser', null, $UA);
	$check('count: equal refused', !$o->ok && str_contains((string) $o->message, 'did not count up'));
	$check('count: lower refused', !$guest->finishLogin($assertR($guest->loginOptions($ORIGIN), 3), 'browser', null, $UA)->ok);
	$check('count: back to 0 refused', !$guest->finishLogin($assertR($guest->loginOptions($ORIGIN), 0), 'browser', null, $UA)->ok);
	$check('count: refusals changed nothing',
		(int) $passkeyRow((int) $pkR['id'])['sign_count'] === 6 && $sessionsOf($ann->id) === $before);
	$check('count: 7 accepted afterwards', $guest->finishLogin($assertR($guest->loginOptions($ORIGIN), 7), 'browser', null, $UA)->ok);

	$logText = '';
	foreach ((array) glob($logDir . DIRECTORY_SEPARATOR . '*.log') as $f)
		{
		$logText .= (string) file_get_contents((string) $f);
		}
	$check('count: refusal logged as a warning', str_contains($logText, '"level":"warning"') && str_contains($logText, 'possible copy'));
	$check('log: refusals logged with their detail', str_contains($logText, 'Passkey login refused') && str_contains($logText, 'Passkey registration refused'));
	$check('log: no key material or challenge in the log', !str_contains($logText, 'BEGIN PUBLIC KEY') && !str_contains($logText, $lopt['challenge']));

	// --- refusals ---------------------------------------------------------------
	$loginMessage = static function (array $o = [], ?PasskeyService $service = null, string $length = 'browser', ?array $options = null)
		use ($guest, $assertA, $ORIGIN, $UA): ?string
		{
		$service ??= $guest;
		$options ??= $service->loginOptions($ORIGIN);
		$out = $service->finishLogin($assertA($options, $o), $length, null, $UA);
		return $out->ok ? null : $out->message;
		};

	$check('login refused: bad signature', $loginMessage(['flipSig' => true]) === 'The passkey\'s signature did not check out. Try again.');
	$check('login refused: signed by another key', $loginMessage(['sign' => $es2['sign']]) === 'The passkey\'s signature did not check out. Try again.');
	$check('login refused: wrong user handle', $loginMessage(['userHandle' => pack('J', $bob->id)]) === 'This passkey does not match its account on this site.');
	$check('login refused: user handle missing', $loginMessage(['userHandle' => null]) === $unreadable);
	$check('login refused: unknown passkey', str_contains((string) $loginMessage(['credId' => random_bytes(32)]), 'not registered on this site'));
	$check('login refused: user not verified', str_contains((string) $loginMessage(['flags' => 0x01]), 'did not confirm it was you'));
	$check('login refused: user not present', str_contains((string) $loginMessage(['flags' => 0x04]), 'did not confirm it was you'));
	$check('login refused: foreign origin', $loginMessage(['origin' => 'https://evil.example']) === 'Passkeys are not accepted from this address.');
	$check('login refused: RP ID hash of another site', $loginMessage(['rpId' => 'evil.example']) === 'This passkey belongs to a different site address.');
	$check('login refused: localhost passkey at the main address', $loginMessage(['rpId' => 'localhost']) === 'This passkey belongs to a different site address.');
	$check('login refused: webauthn.create type', $loginMessage(['type' => 'webauthn.create']) === $unreadable);
	$check('login refused: unknown length', $loginMessage([], null, 'forever') === 'That login length is not one of the choices.');
	$check('login refused: "indefinitely" when switched off',
		$loginMessage([], $svc(null, $tenantA, $authOff), 'idle') === 'That login length is not one of the choices.');
	$check('login: "indefinitely" when allowed', $loginMessage([], null, 'idle') === null);

	$regOpt = $annSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$check('login refused: a registration challenge',
		str_contains((string) $loginMessage(['challenge' => $regOpt['challenge']]), 'expired or was already used'));

	$oldOpt = $guest->loginOptions($ORIGIN);
	$q('UPDATE passkey_challenges SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE challenge_hash = :h',
		['h' => hash('sha256', (string) Base64Url::decode($oldOpt['challenge']))]);
	$check('login refused: expired challenge', str_contains((string) $loginMessage([], null, 'browser', $oldOpt), 'expired or was already used'));

	$guestB = $svc(null, $tenantB);
	$check('login refused: passkey from another account',
		str_contains((string) $loginMessage([], $guestB), 'not registered on this site'));
	$check('login refused: challenge from another account',
		str_contains((string) $loginMessage([], $guestB, 'browser', $guest->loginOptions($ORIGIN)), 'expired or was already used'));

	// --- disabled user --------------------------------------------------------
	$carlSvc = $svc($carl, $tenantA);
	$credC   = random_bytes(16);
	$carlSvc->finishRegistration(bfm_pk_register($carlSvc->registrationOptions($ORIGIN, PKTEST_PW, null),
		['origin' => $ORIGIN, 'credId' => $credC, 'cose' => $es2['cose']]), '', $UA);
	$q('UPDATE users SET is_active = 0 WHERE id = :u', ['u' => $carl->id]);
	$o = $guest->finishLogin(bfm_pk_assert($guest->loginOptions($ORIGIN),
		['origin' => $ORIGIN, 'credId' => $credC, 'sign' => $es2['sign'], 'userHandle' => pack('J', $carl->id), 'count' => 1]),
		'browser', null, $UA);
	$check('login refused: disabled user', !$o->ok && $o->message === 'This account is disabled.' && $sessionsOf($carl->id) === 0);
	$q('UPDATE users SET is_active = 1 WHERE id = :u', ['u' => $carl->id]);

	// --- the password lockout is ignored (F4 D) ---------------------------------
	$throttle = new LoginThrottle($pdo, $tenantA, $authOn);
	for ($i = 0; $i < 5; $i++)
		{
		$throttle->recordFailure('ann@selftest.local', '203.0.113.7');
		}
	$check('lockout: name is locked for passwords', $throttle->lockedForSeconds('ann@selftest.local') > 0);
	$check('lockout: passkey login still accepted', $loginMessage() === null);
	$check('lockout: passkey login neither added nor cleared failures',
		(int) $q('SELECT COUNT(*) FROM login_attempts WHERE account_id = :a', ['a' => $acctA])->fetchColumn() === 5);
	$throttle->clear('ann@selftest.local');

	if ($ed !== null)
		{
		$check('login EdDSA: accepted', $guest->finishLogin(bfm_pk_assert($guest->loginOptions($ORIGIN),
			['origin' => $ORIGIN, 'credId' => $credE, 'sign' => $ed['sign'], 'userHandle' => $annHandle, 'count' => 2]),
			'browser', null, $UA)->ok);
		}

	$check('login at the extra origin with its own passkey', $guest->finishLogin(bfm_pk_assert(
		$guest->loginOptions('http://localhost:8085'),
		['origin' => 'http://localhost:8085', 'credId' => $credL, 'sign' => $es2['sign'], 'userHandle' => $annHandle]),
		'browser', null, $UA)->ok);

	// =======================================================================
	// Store: list, rename, remove are the owner's only
	// =======================================================================
	$store = new PasskeyStore($pdo, $tenantA);
	$list  = $store->listFor($ann->id);
	$check('store: list has the user\'s passkeys only, no key material',
		count($list) === $store->countFor($ann->id) && count($list) >= 4 && !isset($list[0]['publicKey'])
		&& $list[0]['label'] === 'Chrome on Windows');
	$idA = (int) $pkA['id'];
	$check('store: rename by owner', $store->rename($ann->id, $idA, 'Phone') && $passkeyRow($idA)['label'] === 'Phone');
	$check('store: rename to the same name is still success', $store->rename($ann->id, $idA, 'Phone'));
	$check('store: rename by another user refused', !$store->rename($bob->id, $idA, 'Mine now') && $passkeyRow($idA)['label'] === 'Phone');
	$check('store: remove by another user refused', !$store->remove($bob->id, $idA) && $passkeyRow($idA) !== false);
	$check('store: other account cannot see it', (new PasskeyStore($pdo, $tenantB))->listFor($ann->id) === []);
	// E2 6d finding 17: credential ids compare case and all (migration 0027, utf8mb4_bin).
	$cUp = 'Zq17ABCDEFGHIJKLMNOPQw';   // a last character that re-encodes as itself
	$cLo = 'zq17abcdefghijklmnopqw';
	$insPk = static fn (string $cid) => $q("INSERT INTO passkeys (account_id, user_id, credential_id, public_key, algorithm, sign_count, label, created_at) VALUES (:a, :u, :c, 'x', -7, 0, 'Case 17', NOW())",
		['a' => $acctA, 'u' => $ann->id, 'c' => $cid]);
	$insPk($cUp);
	$up17 = (int) $pdo->lastInsertId();
	$dup17 = false;
	try
		{
		$insPk($cLo);
		}
	catch (\PDOException)
		{
		$dup17 = true;
		}
	$lo17 = (int) $pdo->lastInsertId();
	$check('store (17): an id differing only in case is a different passkey', !$dup17 && $lo17 !== $up17);
	$check('store (17): a lookup finds the exact one',
		($store->findForLogin((string) Base64Url::decode($cLo))['id'] ?? 0) === $lo17 && ($store->findForLogin((string) Base64Url::decode($cUp))['id'] ?? 0) === $up17);
	$q('DELETE FROM passkeys WHERE id IN (' . $up17 . ', ' . $lo17 . ')');
	// E2 6d finding 16 (Danny's A): removing a passkey ends the logins it made, but the remover's own.
	$rId       = (int) $pkR['id'];
	$rSessions = static fn (): int => (int) $q('SELECT COUNT(*) FROM sessions WHERE passkey_id = :p', ['p' => $rId])->fetchColumn();
	$keepRow   = (int) $q('SELECT id FROM sessions WHERE passkey_id = :p ORDER BY id LIMIT 1', ['p' => $rId])->fetchColumn();
	$rBefore   = $rSessions();
	$pwRows    = (int) $q("SELECT COUNT(*) FROM sessions WHERE user_id = :u AND passkey_id IS NULL", ['u' => $ann->id])->fetchColumn();
	$check('remove (16): its logins end, the remover\'s own stays, others untouched',
		$rBefore >= 2 && $svc($ann, $tenantA, null, $keepRow)->remove($rId) && $rSessions() === 1
		&& (int) $q('SELECT COUNT(*) FROM sessions WHERE id = :i', ['i' => $keepRow])->fetchColumn() === 1
		&& (int) $q("SELECT COUNT(*) FROM sessions WHERE user_id = :u AND passkey_id IS NULL", ['u' => $ann->id])->fetchColumn() === $pwRows,
		$rBefore . ' / ' . $rSessions());
	$check('remove (16): logged with the logins ended',
		(json_decode((string) $q("SELECT details FROM activity_log WHERE action = 'passkey.removed' AND target_id = :i ORDER BY id DESC LIMIT 1", ['i' => $rId])->fetchColumn(), true)['logins_ended'] ?? -1) === $rBefore - 1);
	$check('store: remove by owner', $store->remove($ann->id, $idA) && $passkeyRow($idA) === false);
	$check('login refused: removed passkey', str_contains((string) $loginMessage(), 'not registered on this site'));

	// --- housekeeping -----------------------------------------------------------
	$q('UPDATE passkey_challenges SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE account_id = :a', ['a' => $acctA]);
	$guest->loginOptions($ORIGIN);
	$check('challenges: issuing clears expired ones',
		(int) $q('SELECT COUNT(*) FROM passkey_challenges WHERE account_id = :a', ['a' => $acctA])->fetchColumn() === 1);
	$check('challenges: bad purpose and user pairs refused',
		$throws(static fn () => (new PasskeyChallenges($pdo, $tenantA))->issue('register', null))
		&& $throws(static fn () => (new PasskeyChallenges($pdo, $tenantA))->issue('login', 5))
		&& $throws(static fn () => (new PasskeyChallenges($pdo, $tenantA))->issue('other', null)));

	// =======================================================================
	// Password gate (step 10, Q-P2 A)
	// =======================================================================
	$bobName      = 'bob@selftest.local';
	$bobThrottle  = new LoginThrottle($pdo, $tenantA, $authOn);
	$attemptsOf   = static fn (string $n): int => (int) $q(
		'SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = :n', ['a' => $acctA, 'n' => $n],
	)->fetchColumn();
	$challengesOf = static fn (int $uid): int
		=> (int) $q('SELECT COUNT(*) FROM passkey_challenges WHERE user_id = :u', ['u' => $uid])->fetchColumn();
	$before = $challengesOf($bob->id);

	$check('gate: blank password refused, not recorded',
		$refusal(static fn () => $bobSvc->registrationOptions($ORIGIN, '', null)) === 'Enter your current password.'
		&& $attemptsOf($bobName) === 0);
	$check('gate: wrong password refused and recorded',
		$refusal(static fn () => $bobSvc->registrationOptions($ORIGIN, 'wrong', '203.0.113.8')) === 'Your current password is wrong.'
		&& $attemptsOf($bobName) === 1);
	$check('gate: over-long password refused as wrong, recorded',
		$refusal(static fn () => $bobSvc->registrationOptions($ORIGIN, str_repeat('x', 5000), null)) === 'Your current password is wrong.'
		&& $attemptsOf($bobName) === 2);
	$check('gate: the refusals issued no challenge', $challengesOf($bob->id) === $before);

	$last = null;
	for ($i = 0; $i < 3; $i++)
		{
		$last = $refusal(static fn () => $bobSvc->registrationOptions($ORIGIN, 'wrong', null));
		}
	$check('gate: the fifth failure locks, and says so', str_starts_with((string) $last, 'Too many failed attempts'));
	$check('gate: it is the login lockout', $bobThrottle->lockedForSeconds($bobName) > 0);
	$check('gate: locked, the right password is refused too',
		str_starts_with((string) $refusal(static fn () => $bobSvc->registrationOptions($ORIGIN, PKTEST_PW, null)), 'Too many failed attempts'));
	$check('gate: locked, nothing more recorded and no challenge',
		$attemptsOf($bobName) === 5 && $challengesOf($bob->id) === $before);

	$bobThrottle->clear($bobName);
	$refusal(static fn () => $bobSvc->registrationOptions($ORIGIN, 'wrong', null));
	$gated = $bobSvc->registrationOptions($ORIGIN, PKTEST_PW, null);
	$check('gate: right password gives options and clears the failures',
		$gated['rp']['id'] === 'bfm.example' && $attemptsOf($bobName) === 0);
	$check('gate: exactly one challenge, for this user', $challengesOf($bob->id) === $before + 1);
	$check('gate: no Origin header -> app.url\'s host',
		$bobSvc->registrationOptions(null, PKTEST_PW, null)['rp']['id'] === 'bfm.example'
		&& $guest->loginOptions(null)['rpId'] === 'bfm.example');

	// =======================================================================
	// Routes (step 10): the real routes, pages and templates, one container
	// per request, as auth-selftest does.
	// =======================================================================
	$globalMiddleware = require $basePath . '/core/middleware.php';
	$real = new Router($ORIGIN);
	((require $basePath . '/core/routes.php')())($real);

	$run = static function (Request $request) use ($config, $basePath, $acctA, $authOn, $origins, $real, $globalMiddleware): Response
		{
		$c = new Container();
		((require $basePath . '/core/services.php')($config))($c);

		$t = new TenantContext();
		$t->bind($acctA);
		$c->value(TenantContext::class, $t);
		$c->value(AuthConfig::class, $authOn);
		$c->value(AllowedOrigins::class, $origins);

		return (new Kernel($c, $real, $globalMiddleware, $basePath . '/core/pages'))->handle($request);
		};

	$mk = static fn (string $method, string $path, array $post = [], array $server = [], array $cookies = [], array $query = []): Request
		=> new Request($method, $path, $query, $post, $server, $cookies, $ORIGIN);

	$status = static function (callable $fn): string
		{
		try
			{
			return 'status:' . $fn()->status;
			}
		catch (HttpException $e)
			{
			return 'http:' . $e->statusCode();
			}
		};

	$json = static fn (Response $r): mixed => json_decode($r->body(), true);
	$sn   = AuthCookies::sessionName(true);
	$gn   = AuthCookies::guestName(true);
	$from = ['HTTP_ORIGIN' => $ORIGIN, 'HTTP_USER_AGENT' => $UA];

	// A passkey for Ann to log in with through the routes.
	$credW = random_bytes(20);
	$annSvc->finishRegistration(bfm_pk_register($annSvc->registrationOptions($ORIGIN, PKTEST_PW, null),
		['origin' => $ORIGIN, 'credId' => $credW, 'cose' => $es['cose']]), 'Route key', $UA);

	// --- the login page -----------------------------------------------------
	$r    = $run($mk('GET', '/login'));
	$body = $r->body();
	$gs   = preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $body, $m) === 1 ? $m[1] : '';
	$p1   = strpos($body, '/js/passkey.js');
	$p2   = strpos($body, '/js/password-field.js');
	$check('page: login has the passkey box, hidden',
		preg_match('/<div class="passkey-login"[^>]*data-options-url="\/login\/passkey\/options"[^>]*\shidden>/', $body) === 1);
	$check('page: login has no passkey button in the markup', !str_contains($body, 'Sign in with a passkey'));
	$check('page: passkey.js loads, before password-field.js', $p1 !== false && $p2 !== false && $p1 < $p2);
	$check('page: login form has the id the box points at', str_contains($body, 'id="login-form"'));
	$check('page: guest secret issued', $gs !== '' && ($r->cookie($gn)['value'] ?? '') === $gs);

	$guestJar = [$gn => $gs];

	// --- passkey login through the routes -------------------------------------
	$check('route: login options without the form secret -> 403',
		$status(static fn () => $run($mk('POST', '/login/passkey/options', [], $from, $guestJar))) === 'http:403');
	$check('route: login options from another site -> 403',
		$status(static fn () => $run($mk('POST', '/login/passkey/options', ['_csrf' => $gs],
			['HTTP_ORIGIN' => 'https://evil.example'], $guestJar))) === 'http:403');

	$r = $run($mk('POST', '/login/passkey/options', [], $from + ['HTTP_X_CSRF_TOKEN' => $gs], $guestJar));
	$j = $json($r);
	$check('route: login options as JSON (secret in the header)',
		$r->status === 200 && str_starts_with((string) $r->header('Content-Type'), 'application/json')
		&& ($j['ok'] ?? null) === true && ($j['options']['rpId'] ?? '') === 'bfm.example');

	$r = $run($mk('POST', '/login/passkey', ['_csrf' => $gs, 'credential' => '{not json', 'return' => '/account'], $from, $guestJar));
	$check('route: unreadable credential -> JSON 400, plain message, no login',
		$r->status === 400 && $json($r) === ['ok' => false, 'message' => $unreadable] && $r->cookie($sn) === null);

	$assertion = bfm_pk_assert($j['options'], ['origin' => $ORIGIN, 'credId' => $credW, 'sign' => $es['sign'], 'userHandle' => $annHandle]);
	$r = $run($mk('POST', '/login/passkey', [
		'_csrf' => $gs, 'credential' => json_encode($assertion), 'length' => 'fixed', 'return' => '/account/passkeys',
		], $from, $guestJar));
	$token = (string) ($r->cookie($sn)['value'] ?? '');
	$check('route: passkey login -> JSON ok with the return path',
		$r->status === 200 && $json($r) === ['ok' => true, 'redirect' => '/account/passkeys']);
	$check('route: session cookie set, guest cookie cleared',
		preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 && ($r->cookie($gn)['expires'] ?? 0) === 1);
	$row = $q('SELECT login_method, length_kind, csrf_secret FROM sessions WHERE token_hash = :h', ['h' => hash('sha256', $token)])->fetch();
	$check('route: a passkey login of the chosen length', $row !== false && $row['login_method'] === 'passkey' && $row['length_kind'] === 'fixed');

	$secret = $row === false ? '' : (string) $row['csrf_secret'];
	$me     = [$sn => $token];

	$r = $run($mk('POST', '/login/passkey', ['_csrf' => $secret, 'return' => '/login'], $from, $me));
	$check('route: already logged in -> ok, unsafe return becomes /, no new login',
		$json($r) === ['ok' => true, 'redirect' => '/'] && $r->cookie($sn) === null);

	// --- the account page ------------------------------------------------------
	$r    = $run($mk('GET', '/account/passkeys', [], [], $me));
	$body = $r->body();
	$check('page: passkeys page lists this user\'s passkeys',
		$r->status === 200 && str_contains($body, 'value="Route key"') && str_contains($body, 'value="Local"')
		&& !str_contains($body, 'Carl'));
	$check('page: nav has Passkeys, marked current',
		preg_match('~<a class="nav-link active" href="/account/passkeys" aria-current=page>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?Passkeys</a>~', $body) === 1);
	$check('page: add form hidden in the markup, the "cannot add" note shown',
		preg_match('/<form method="post" action="\/account\/passkeys\/options"[^>]*\shidden>/', $body) === 1
		&& str_contains($body, '<p class="alert alert-warning" data-passkey-unsupported>'));
	$check('page: passkey.js loaded', str_contains($body, '/js/passkey.js'));
	$check('page: no key material or credential id on the page',
		!str_contains($body, 'BEGIN PUBLIC KEY') && !str_contains($body, Base64Url::encode($credW)));

	// --- adding through the routes ---------------------------------------------------
	$r = $run($mk('POST', '/account/passkeys/options', ['_csrf' => $secret, 'password' => 'wrong'], $from, $me));
	$check('route: add options, wrong password -> JSON 400',
		$r->status === 400 && ($json($r)['message'] ?? '') === 'Your current password is wrong.');

	$r = $run($mk('POST', '/account/passkeys/options', ['_csrf' => $secret, 'password' => PKTEST_PW], $from, $me));
	$j = $json($r);
	$check('route: add options, right password -> options, failure cleared',
		$r->status === 200 && ($j['options']['rp']['id'] ?? '') === 'bfm.example' && $attemptsOf('ann@selftest.local') === 0);

	$credN = random_bytes(16);
	$reg   = bfm_pk_register($j['options'], ['origin' => $ORIGIN, 'credId' => $credN, 'cose' => $es2['cose']]);
	$r     = $run($mk('POST', '/account/passkeys', ['_csrf' => $secret, 'credential' => json_encode($reg), 'label' => '  Added  '], $from, $me));
	$newId = (int) $q('SELECT id FROM passkeys WHERE credential_id = :c', ['c' => Base64Url::encode($credN)])->fetchColumn();
	$check('route: passkey added -> JSON ok, back to the list',
		$r->status === 200 && $json($r) === ['ok' => true, 'redirect' => '/account/passkeys?done=added']
		&& $newId > 0 && $passkeyRow($newId)['label'] === 'Added');

	$r = $run($mk('POST', '/account/passkeys', ['_csrf' => $secret, 'credential' => json_encode($reg), 'label' => ''], $from, $me));
	$check('route: the same registration again -> JSON 400', $r->status === 400 && ($json($r)['ok'] ?? null) === false);

	$check('route: added notice shown', str_contains($run($mk('GET', '/account/passkeys', [], [], $me, ['done' => 'added']))->body(), 'Passkey added.'));

	// --- rename and remove ---------------------------------------------------------
	$carlPk = (int) $q('SELECT id FROM passkeys WHERE credential_id = :c', ['c' => Base64Url::encode($credC)])->fetchColumn();

	$r = $run($mk('POST', '/account/passkeys/' . $newId . '/rename', ['_csrf' => $secret, 'label' => 'Tablet'], [], $me));
	$check('route: rename -> 303, renamed',
		$r->status === 303 && $r->header('Location') === '/account/passkeys?done=renamed' && $passkeyRow($newId)['label'] === 'Tablet');

	$r = $run($mk('POST', '/account/passkeys/' . $newId . '/rename', ['_csrf' => $secret, 'label' => " \x01 "], [], $me));
	$check('route: blank rename -> page with the message, name kept',
		$r->status === 200 && str_contains($r->body(), 'Enter a name for the passkey.') && $passkeyRow($newId)['label'] === 'Tablet');

	$r = $run($mk('POST', '/account/passkeys/' . $carlPk . '/rename', ['_csrf' => $secret, 'label' => 'Mine now'], [], $me));
	$check('route: another user\'s passkey cannot be renamed',
		str_contains($r->body(), 'That passkey no longer exists.') && $passkeyRow($carlPk)['label'] !== 'Mine now');

	$r = $run($mk('POST', '/account/passkeys/' . $carlPk . '/delete', ['_csrf' => $secret], [], $me));
	$check('route: another user\'s passkey cannot be removed',
		$r->header('Location') === '/account/passkeys?done=gone' && $passkeyRow($carlPk) !== false);

	$check('route: remove without the form secret -> 403',
		$status(static fn () => $run($mk('POST', '/account/passkeys/' . $newId . '/delete', [], [], $me))) === 'http:403');

	$r = $run($mk('POST', '/account/passkeys/' . $newId . '/delete', ['_csrf' => $secret], [], $me));
	$check('route: remove -> 303, removed',
		$r->header('Location') === '/account/passkeys?done=removed' && $passkeyRow($newId) === false);

	// --- logged out ------------------------------------------------------------------
	$r = $run($mk('POST', '/account/passkeys/options', ['_csrf' => $gs, 'password' => PKTEST_PW], $from, $guestJar));
	$check('route: logged out, add options -> 303 to the login page',
		$r->status === 303 && str_starts_with((string) $r->header('Location'), '/login'));
	}
catch (\Throwable $e)
	{
	$fail[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage()
		. ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}
finally
	{
	foreach ($accountIds as $a)
		{
		foreach (['passkey_challenges', 'passkeys', 'login_attempts', 'sessions', 'mail_queue', 'users'] as $t)
			{
			$pdo->prepare("DELETE FROM `{$t}` WHERE account_id = :a")->execute(['a' => $a]);
			}
		require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
		bfm_selftest_purge($pdo, $a);
		$pdo->prepare("DELETE FROM accounts WHERE id = :a AND slug LIKE 'selftest-%'")->execute(['a' => $a]);
		}

	if ($accountIds !== [])
		{
		$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
		$check('cleanup: no throwaway accounts left', $left === 0);
		}

	foreach ((array) glob($logDir . DIRECTORY_SEPARATOR . '*') as $f)
		{
		@unlink((string) $f);
		}
	@rmdir($logDir);
	}

// ===========================================================================
// Report
// ===========================================================================
echo "passkey-selftest: {$ok} passed, " . count($fail) . " failed"
	. ($hasSodium ? '' : ' (sodium not loaded: Ed25519 success cases skipped)') . "\n";
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}

exit($fail === [] ? 0 : 1);
