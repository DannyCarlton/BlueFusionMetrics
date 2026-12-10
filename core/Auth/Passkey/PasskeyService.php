<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\CurrentUser;
use Bfm\Core\Auth\LoginOutcome;
use Bfm\Core\Auth\LoginService;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Auth\UserAgentLabel;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\AllowedOrigins;
use Bfm\Core\Log\ActivityLog;

/**
 * Passkeys: adding one to the logged-in user, and logging in with one
 * (B1 plan section 8). No third-party code.
 *
 * Four calls, in two pairs. Each pair is one browser prompt:
 *
 *   registrationOptions()  ->  navigator.credentials.create()  ->  finishRegistration()
 *   loginOptions()         ->  navigator.credentials.get()     ->  finishLogin()
 *
 * Options and responses use WebAuthn's JSON form (every binary value as
 * unpadded base64url), the same shape as the browser's
 * PublicKeyCredential.parseCreationOptionsFromJSON() / .toJSON(), so the
 * client script only converts, never interprets.
 *
 * Checked on every response (plan section 8):
 *   - clientDataJSON: type is webauthn.create / webauthn.get; the challenge
 *     is one we issued, unexpired, unused, for this purpose (and, when
 *     registering, this user); origin is app.url's or an extra_origins
 *     entry; not made inside another site's frame (crossOrigin).
 *   - authenticator data: the RP ID hash is SHA-256 of that origin's host;
 *     user present AND user verified (the device's fingerprint, face or
 *     PIN), so a passkey alone is a full login.
 *   - registration: credential data present and matching the id sent; the
 *     key is one of the offered algorithms and loads cleanly.
 *   - login: the passkey is registered in this account; the user handle
 *     matches its owner; the signature over authenticatorData ||
 *     SHA-256(clientDataJSON) is valid; the sign count moved forward (P-5 A);
 *     the user is not disabled.
 *
 * The challenge is spent before any other check, so a refused response
 * cannot be retried with the same challenge.
 *
 * Attestation is requested as "none" and whatever statement comes back is
 * ignored: we do not check who made the device, only that the user holds
 * the key (plan section 8).
 *
 * Passkey logins never consult or add to the password lockout (F4 D).
 *
 * Adding a passkey needs the current password (Q-P2 A), checked in
 * registrationOptions() before any challenge is issued, so there is no
 * registration challenge without it. The check shares the login lockout,
 * like the change-password page: a taken-over logged-in browser can plant
 * no passkey, and cannot guess the password here without limit.
 *
 * Every passkey stored is reported by mail to a confirmed contact address
 * (B2 step 9, SecurityNotices): whoever added it knew the password, so the
 * owner has to hear about one they did not add.
 *
 * Origins: every call that takes one accepts null (no Origin header) and
 * then uses app.url's. Browsers send Origin on every fetch() POST, so null
 * only happens with odd clients; the verify step checks the origin the
 * browser wrote into clientDataJSON regardless.
 *
 * RP ID: the host of the origin the browser is on, so passkeys made at
 * localhost:8085 work only there, and ones made at the real address only
 * there (G5).
 *
 * User handle: the user's id as 8 bytes, big-endian. Opaque to the device,
 * carries no personal information, and user ids are unique across accounts,
 * so two accounts on one host cannot collide.
 *
 * B3 step 7 (the Q19 rule): passkey.added, passkey.renamed and
 * passkey.removed are logged in the same transaction as the change. A
 * passkey login is not a change and is not logged here (sessions holds it).
 */
final class PasskeyService
	{
	/** The browser prompt's timeout, the same as the challenge's life. */
	public const TIMEOUT_MS = PasskeyChallenges::LIFETIME_SECONDS * 1000;

	// Size ceilings on what a browser sends, well above real responses.
	private const MAX_CLIENT_DATA = 8192;
	private const MAX_ATTESTATION = 65536;
	private const MAX_AUTH_DATA = 8192;
	private const MAX_SIGNATURE = 1024;
	private const MAX_USER_HANDLE = 64;

	private const UNREADABLE = 'The passkey response could not be read. Try again.';

	public function __construct(
		private readonly PasskeyStore $passkeys,
		private readonly PasskeyChallenges $challenges,
		private readonly SessionStore $sessions,
		private readonly SessionContext $context,
		private readonly CredentialStore $users,
		private readonly LoginThrottle $throttle,
		private readonly AllowedOrigins $origins,
		private readonly AuthConfig $auth,
		private readonly Logger $log,
		private readonly SecurityNotices $notices,
		private readonly ActivityLog $activity,
		private readonly Transaction $transaction,
		// C8 (Q17 A): the new-browser warning; optional, so B1's self-tests
		// can build passkeys alone.
		private readonly ?\Bfm\Core\Auth\NewBrowserCheck $browsers = null,
	)
		{
		}

	// ============================================================ registration

	/**
	 * Options for adding a passkey to the logged-in user, after checking
	 * their current password (Q-P2 A).
	 *
	 * $origin is where the browser is (the request's Origin header, or null
	 * for app.url's); it must be one of ours, and its host becomes the RP ID.
	 *
	 * Password check, in the change-password page's order: lockout first
	 * (a locked name gets the lockout message even with the right password);
	 * blank; wrong (recorded as a failure, and the lockout message if it is
	 * the one that locks); right (the name's failures cleared, as a login
	 * does).
	 *
	 * @return array<string,mixed> ready for json_encode()
	 * @throws PasskeyError
	 */
	public function registrationOptions(?string $origin, string $currentPassword, ?string $ipAddress): array
		{
		$user = $this->requireUser();
		$rpId = $this->rpIdFor($origin ?? $this->origins->primary());

		$this->checkPassword($user, $currentPassword, $ipAddress);

		$challenge = $this->challenges->issue('register', $user->id);

		$params = [];
		foreach (self::offeredAlgorithms() as $alg)
			{
			$params[] = ['type' => 'public-key', 'alg' => $alg];
			}

		$exclude = [];
		foreach ($this->passkeys->credentialIdsFor($user->id) as $id)
			{
			$exclude[] = ['type' => 'public-key', 'id' => Base64Url::encode($id)];
			}

		return [
			'rp'                     => ['id' => $rpId, 'name' => $rpId],
			'user'                   => [
				'id'          => Base64Url::encode(self::userHandle($user->id)),
				'name'        => $user->loginName,
				'displayName' => $user->displayName,
			],
			'challenge'              => Base64Url::encode($challenge),
			'pubKeyCredParams'       => $params,
			'timeout'                => self::TIMEOUT_MS,
			'excludeCredentials'     => $exclude,
			'authenticatorSelection' => [
				'residentKey'        => 'required',   // P-4 A: log in without typing a name
				'requireResidentKey' => true,         // the older spelling of the same
				'userVerification'   => 'required',
			],
			'attestation'            => 'none',
		];
		}

	/**
	 * Checks the browser's answer to registrationOptions() and stores the
	 * passkey. $label is what the user typed; blank gets "Chrome on
	 * Windows"-style text from $userAgent. Once stored, "A passkey was
	 * added" is queued to a confirmed contact address, naming this browser
	 * and $ipAddress.
	 *
	 * @param array<mixed> $response the decoded JSON from the browser
	 * @return array{id:int, label:string}
	 * @throws PasskeyError with a message for the user; the detail is logged here
	 */
	public function finishRegistration(array $response, string $label, ?string $userAgent, ?string $ipAddress = null): array
		{
		try
			{
			$added = $this->register($response, $label, $userAgent);
			}
		catch (PasskeyError $e)
			{
			$this->refused('registration', $e);
			throw $e;
			}
		catch (\UnexpectedValueException $e)
			{
			$error = new PasskeyError(self::UNREADABLE, $e->getMessage(), $e);
			$this->refused('registration', $error);
			throw $error;
			}

		// Outside the try: the passkey is stored, so nothing from here on may
		// turn into "refused" for the user. SecurityNotices logs its own
		// failures and never throws for a refused address.
		$this->notices->passkeyAdded($this->requireUser()->id, $added['label'], $ipAddress, $userAgent);

		return $added;
		}

	/**
	 * @param array<mixed> $response
	 * @return array{id:int, label:string}
	 */
	private function register(array $response, string $label, ?string $userAgent): array
		{
		$user  = $this->requireUser();
		$parts = self::responseParts($response, ['clientDataJSON' => self::MAX_CLIENT_DATA, 'attestationObject' => self::MAX_ATTESTATION]);

		$client = self::clientData($parts['clientDataJSON'], 'webauthn.create');

		if (!$this->challenges->consume($client['challenge'], 'register', $user->id))
			{
			throw new PasskeyError(
				'This passkey request has expired or was already used. Try again.',
				'Registration challenge unknown, expired, used, or not this user\'s.',
			);
			}

		$rpId = $this->rpIdFor($client['origin']);

		$attestation = Cbor::decode($parts['attestationObject']);

		if (!$attestation instanceof CborMap || $attestation->text('fmt') === null
			|| $attestation->map('attStmt') === null || $attestation->bytes('authData') === null
		)
			{
			throw new \UnexpectedValueException('Attestation object lacks fmt, attStmt or authData.');
			}

		$data = AuthenticatorData::parse((string) $attestation->bytes('authData'));

		$this->checkAuthenticatorData($data, $rpId);

		if (!$data->hasCredential() || $data->credentialKey === null)
			{
			throw new \UnexpectedValueException('Registration has no credential data (flag AT).');
			}

		$credentialId = (string) $data->credentialId;

		if (!hash_equals($credentialId, $parts['rawId']))
			{
			throw new \UnexpectedValueException('Credential id in authenticator data differs from rawId.');
			}

		if (\strlen($credentialId) > PasskeyStore::MAX_ID_BYTES)
			{
			throw new PasskeyError(
				'This device made a passkey id longer than this site can store.',
				'Credential id is ' . \strlen($credentialId) . ' bytes.',
			);
			}

		try
			{
			$key = CoseKey::fromCose($data->credentialKey);
			}
		catch (\UnexpectedValueException $e)
			{
			throw new PasskeyError(
				'This device made a kind of passkey this site cannot use.',
				$e->getMessage(),
				$e,
			);
			}

		$label = PasskeyStore::cleanLabel($label);

		if ($label === '')
			{
			$label = UserAgentLabel::describe($userAgent);
			}

		$id = $this->transaction->run(function () use ($user, $credentialId, $key, $data, $label): int
			{
			$id = $this->passkeys->add($user->id, $credentialId, $key, $data->signCount, $label);
			$this->activity->record('passkey.added', 'passkey', $id, null, ['label' => $label]);

			return $id;
			});

		return ['id' => $id, 'label' => $label];
		}

	// =================================================================== login

	/**
	 * Options for "Sign in with a passkey" (P-4 A): no name typed, no
	 * allowCredentials list; the device offers the passkeys it holds for
	 * this site.
	 *
	 * @return array<string,mixed> ready for json_encode()
	 * @throws PasskeyError
	 */
	public function loginOptions(?string $origin): array
		{
		$rpId      = $this->rpIdFor($origin ?? $this->origins->primary());
		$challenge = $this->challenges->issue('login', null);

		return [
			'challenge'        => Base64Url::encode($challenge),
			'rpId'             => $rpId,
			'timeout'          => self::TIMEOUT_MS,
			'userVerification' => 'required',
			'allowCredentials' => [],
		];
		}

	/**
	 * Checks the browser's answer to loginOptions() and, if it holds, starts
	 * a login exactly as a password login does (new session, new token, new
	 * form secret), with login_method 'passkey'.
	 *
	 * $lengthKind is the login-length choice from the form, checked against
	 * the offered choices like the password form's.
	 *
	 * C8 (Q17 A): with $request, the browser is recorded and a new one
	 * warned about (NewBrowserCheck), and the outcome carries the browser
	 * cookie, as a password login's does.
	 *
	 * @param array<mixed> $response the decoded JSON from the browser
	 */
	public function finishLogin(array $response, string $lengthKind, ?string $ipAddress, ?string $userAgent, ?\Bfm\Core\Http\Request $request = null): LoginOutcome
		{
		try
			{
			$outcome = $this->login($response, $lengthKind, $ipAddress, $userAgent);

			if ($outcome->ok && $request !== null && $this->browsers !== null && $this->lastLoginUser !== null)
				{
				$outcome = $outcome->withBrowser($this->browsers->atLogin($this->lastLoginUser, $request, 'passkey'));
				}

			return $outcome;
			}
		catch (PasskeyError $e)
			{
			$this->refused('login', $e);
			return LoginOutcome::failed($e->userMessage);
			}
		catch (\UnexpectedValueException $e)
			{
			$this->refused('login', new PasskeyError(self::UNREADABLE, $e->getMessage(), $e));
			return LoginOutcome::failed(self::UNREADABLE);
			}
		}

	/**
	 * @param array<mixed> $response
	 */
	private function login(array $response, string $lengthKind, ?string $ipAddress, ?string $userAgent): LoginOutcome
		{
		if (!\in_array($lengthKind, $this->lengthKinds(), true))
			{
			throw new PasskeyError('That login length is not one of the choices.', 'Length kind ' . $lengthKind . '.');
			}

		$parts = self::responseParts($response, [
			'clientDataJSON'    => self::MAX_CLIENT_DATA,
			'authenticatorData' => self::MAX_AUTH_DATA,
			'signature'         => self::MAX_SIGNATURE,
			'userHandle'        => self::MAX_USER_HANDLE,
		]);

		$client = self::clientData($parts['clientDataJSON'], 'webauthn.get');

		if (!$this->challenges->consume($client['challenge'], 'login', null))
			{
			throw new PasskeyError(
				'This passkey request has expired or was already used. Try again.',
				'Login challenge unknown, expired or used.',
			);
			}

		$rpId = $this->rpIdFor($client['origin']);

		$passkey = $this->passkeys->findForLogin($parts['rawId']);

		if ($passkey === null)
			{
			throw new PasskeyError(
				'This passkey is not registered on this site. It may have been removed; '
				. 'you can delete it from your device.',
				'No passkey with credential id ' . Base64Url::encode($parts['rawId']) . '.',
			);
			}

		if (!hash_equals(self::userHandle($passkey['userId']), $parts['userHandle']))
			{
			throw new PasskeyError(
				'This passkey does not match its account on this site.',
				'User handle mismatch for passkey ' . $passkey['id'] . '.',
			);
			}

		$data = AuthenticatorData::parse($parts['authenticatorData']);

		$this->checkAuthenticatorData($data, $rpId);

		$key    = CoseKey::fromStored($passkey['algorithm'], $passkey['publicKey']);
		$signed = $parts['authenticatorData'] . hash('sha256', $parts['clientDataJSON'], true);

		if (!$key->verify($signed, $parts['signature']))
			{
			throw new PasskeyError(
				'The passkey\'s signature did not check out. Try again.',
				'Bad signature for passkey ' . $passkey['id'] . '.',
			);
			}

		// P-5 A. A device that counts must count up. Synced passkeys report 0
		// every time and are never caught here. Equal counts are refused as
		// well as lower ones (WebAuthn section 7.2 step 21): a counting device
		// never repeats a number.
		$old = $passkey['signCount'];
		$new = $data->signCount;

		if (($old !== 0 || $new !== 0) && $new <= $old)
			{
			$this->log->log('warning', 'Passkey sign count did not increase; login refused (possible copy).', [
				'passkey'  => $passkey['id'],
				'user'     => $passkey['userId'],
				'stored'   => $old,
				'received' => $new,
			]);

			throw new PasskeyError(
				'This passkey did not count up as expected, which can mean it was copied. '
				. 'The login was refused. If this keeps happening, remove the passkey from '
				. 'your account and add it again.',
				'Sign count ' . $new . ' not above stored ' . $old . ' for passkey ' . $passkey['id'] . '.',
			);
			}

		if (!$passkey['active'])
			{
			throw new PasskeyError('This account is disabled.', 'User ' . $passkey['userId'] . ' is disabled.');
			}

		// --- success ---------------------------------------------------------
		$this->passkeys->recordUse($passkey['id'], $new);

		$session = $this->sessions->create(
			$passkey['userId'],
			$lengthKind,
			'passkey',
			$ipAddress,
			$userAgent,
			$passkey['id'],
		);

		$this->users->recordLogin($passkey['userId']);
		$this->sessions->purgeExpired();
		$this->lastLoginUser = $passkey['userId'];

		return LoginOutcome::succeeded($session);
		}

	/** Who the last successful passkey login in this request was (for the new-browser check). */
	private ?int $lastLoginUser = null;

	// ======================================================= the user's list

	/**
	 * The logged-in user's passkeys, oldest first. Times are database-clock
	 * Unix seconds (the page formats them in the user's time zone). No key
	 * material, no credential id.
	 *
	 * @return list<array{id:int, label:string, algorithm:int, createdUnix:int, lastUsedUnix:?int}>
	 */
	public function mine(): array
		{
		return $this->passkeys->listFor($this->requireUser()->id);
		}

	/**
	 * Renames one of the logged-in user's passkeys.
	 *
	 * @return ?string a message when refused; null when renamed
	 */
	public function rename(int $passkeyId, string $label): ?string
		{
		$label = PasskeyStore::cleanLabel($label);

		if ($label === '')
			{
			return 'Enter a name for the passkey.';
			}

		$userId = $this->requireUser()->id;

		$renamed = $this->transaction->run(function () use ($userId, $passkeyId, $label): bool
			{
			if (!$this->passkeys->rename($userId, $passkeyId, $label))
				{
				return false;
				}

			$this->activity->record('passkey.renamed', 'passkey', $passkeyId, null, ['label' => $label]);

			return true;
			});

		return $renamed ? null : 'That passkey no longer exists.';
		}

	/**
	 * Removes one of the logged-in user's passkeys. The device keeps its copy;
	 * it simply stops working here. C6 (section 9): "A passkey was removed"
	 * goes to the person by their choice, naming this browser ($ipAddress,
	 * $userAgent), and is a line in their Notifications list.
	 *
	 * @return bool false when it was already gone (another tab)
	 */
	public function remove(int $passkeyId, ?string $ipAddress = null, ?string $userAgent = null): bool
		{
		$userId = $this->requireUser()->id;
		$label  = '';

		foreach ($this->passkeys->listFor($userId) as $p)
			{
			if ($p['id'] === $passkeyId)
				{
				$label = $p['label'];
				}
			}

		$removed = $this->transaction->run(function () use ($userId, $passkeyId): bool
			{
			if (!$this->passkeys->remove($userId, $passkeyId))
				{
				return false;
				}

			// Finding 16 (Danny's A): the logins it made end with it, but
			// this one (the person is here, removing it).
			$ended = $this->sessions->endForPasskey($userId, $passkeyId, $this->context->record()?->id);
			$this->activity->record('passkey.removed', 'passkey', $passkeyId, null, ['logins_ended' => $ended]);

			return true;
			});

		if ($removed)
			{
			$this->notices->passkeyRemoved($userId, $label, $ipAddress, $userAgent);
			}

		return $removed;
		}

	// ================================================================= shared

	/**
	 * COSE algorithms offered at registration, in order of preference.
	 * Ed25519 only when this PHP can check it.
	 *
	 * @return list<int>
	 */
	public static function offeredAlgorithms(): array
		{
		return CoseKey::eddsaAvailable()
			? [CoseKey::EDDSA, CoseKey::ES256, CoseKey::RS256]
			: [CoseKey::ES256, CoseKey::RS256];
		}

	/** The WebAuthn user handle for a user: the id as 8 bytes, big-endian. */
	public static function userHandle(int $userId): string
		{
		return pack('J', $userId);
		}

	/**
	 * The browser's credential, sent by passkey.js as a JSON string in one
	 * form field, decoded for finishRegistration() / finishLogin(). Anything
	 * unusable (missing, too long, not a JSON object) comes back as [], which
	 * those two refuse as unreadable and log, so pages need no second error
	 * path.
	 *
	 * @return array<mixed>
	 */
	public static function readCredential(?string $json): array
		{
		if ($json === null || $json === '' || \strlen($json) > 200000)
			{
			return [];
			}

		try
			{
			$data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
			}
		catch (\JsonException)
			{
			return [];
			}

		return \is_array($data) ? $data : [];
		}

	/**
	 * The current-password check for adding a passkey (Q-P2 A). Throws
	 * PasskeyError with the message to show; returns when the password is
	 * right.
	 */
	private function checkPassword(CurrentUser $user, string $password, ?string $ipAddress): void
		{
		try
			{
			$this->checkPasswordHeld($user, $password, $ipAddress);
			}
		finally
			{
			$this->throttle->releaseAll();
			}
		}

	/**
	 * The body of checkPassword(), which lets the login name's hold go on every way out
	 * (LoginThrottle::checkAndHold, E2 security review 6c, R-A1).
	 */
	private function checkPasswordHeld(CurrentUser $user, string $password, ?string $ipAddress): void
		{
		$name = $user->loginName;

		$locked = $this->throttle->checkAndHold($name);

		if ($locked > 0)
			{
			throw new PasskeyError(LoginService::lockedMessage($locked), 'Locked out.');
			}

		if ($password === '')
			{
			throw new PasskeyError('Enter your current password.', 'Password blank.');
			}

		// A user with no password (none can exist before C8, Q-P1 D) has a
		// null hash, which verify() treats as wrong.
		if (mb_strlen($password, 'UTF-8') > PasswordPolicy::MAXIMUM_LENGTH
			|| !PasswordHasher::verify($password, $this->users->hashFor($user->id))
		)
			{
			$this->throttle->recordFailure($name, $ipAddress);
			$locked = $this->throttle->lockedForSeconds($name);

			throw new PasskeyError(
				$locked > 0 ? LoginService::lockedMessage($locked) : 'Your current password is wrong.',
				'Wrong current password.',
			);
			}

		$this->throttle->clear($name);
		}

	private function requireUser(): CurrentUser
		{
		$user = $this->context->user();

		if ($user === null)
			{
			throw new PasskeyError('Log in first, then add a passkey.', 'Not logged in.');
			}

		return $user;
		}

	/** The RP ID for an origin the browser reported, which must be one of ours. */
	private function rpIdFor(string $origin): string
		{
		if (!$this->origins->allows($origin))
			{
			throw new PasskeyError(
				'Passkeys are not accepted from this address.',
				'Origin not allowed: ' . mb_substr($origin, 0, 200, 'UTF-8'),
			);
			}

		return (string) parse_url((string) AllowedOrigins::normalize($origin, true), PHP_URL_HOST);
		}

	private function checkAuthenticatorData(AuthenticatorData $data, string $rpId): void
		{
		if (!hash_equals(hash('sha256', $rpId, true), $data->rpIdHash))
			{
			throw new PasskeyError(
				'This passkey belongs to a different site address.',
				'RP ID hash does not match ' . $rpId . '.',
			);
			}

		if (!$data->userPresent() || !$data->userVerified())
			{
			throw new PasskeyError(
				'Your device did not confirm it was you (fingerprint, face or PIN). Try again.',
				'Flags ' . sprintf('0x%02x', $data->flags) . ': user present and user verified are both required.',
			);
			}
		}

	/**
	 * Pulls the id and the named response fields out of the browser's JSON,
	 * each base64url-decoded and size-checked. Returns 'rawId' plus one entry
	 * per field.
	 *
	 * @param array<mixed> $response
	 * @param array<string,int> $fields name => maximum bytes
	 * @return array<string,string>
	 */
	private static function responseParts(array $response, array $fields): array
		{
		if (($response['type'] ?? null) !== 'public-key')
			{
			throw new \UnexpectedValueException('Credential type is not public-key.');
			}

		$rawId = \is_string($response['rawId'] ?? null) ? Base64Url::decode($response['rawId']) : null;

		if ($rawId === null || $rawId === '' || \strlen($rawId) > AuthenticatorData::MAX_CREDENTIAL_ID)
			{
			throw new \UnexpectedValueException('rawId missing or not base64url.');
			}

		// toJSON() sends the same id twice; if both are there they must agree.
		if (isset($response['id']))
			{
			$id = \is_string($response['id']) ? Base64Url::decode($response['id']) : null;
			if ($id === null || !hash_equals($rawId, $id))
				{
				throw new \UnexpectedValueException('id and rawId differ.');
				}
			}

		$inner = $response['response'] ?? null;

		if (!\is_array($inner))
			{
			throw new \UnexpectedValueException('response object missing.');
			}

		$parts = ['rawId' => $rawId];

		foreach ($fields as $name => $max)
			{
			$value = $inner[$name] ?? null;
			$bytes = \is_string($value) && \strlen($value) <= (int) ceil($max * 4 / 3)
				? Base64Url::decode($value)
				: null;

			if ($bytes === null || $bytes === '' || \strlen($bytes) > $max)
				{
				throw new \UnexpectedValueException($name . ' missing, not base64url, or too large.');
				}

			$parts[$name] = $bytes;
			}

		return $parts;
		}

	/**
	 * @return array{challenge:string, origin:string}
	 */
	private static function clientData(string $json, string $type): array
		{
		try
			{
			$d = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
			}
		catch (\JsonException $e)
			{
			throw new \UnexpectedValueException('clientDataJSON is not JSON: ' . $e->getMessage(), 0, $e);
			}

		if (!\is_array($d))
			{
			throw new \UnexpectedValueException('clientDataJSON is not an object.');
			}

		if (($d['type'] ?? null) !== $type)
			{
			throw new \UnexpectedValueException('clientDataJSON type is not ' . $type . '.');
			}

		$challenge = \is_string($d['challenge'] ?? null) ? Base64Url::decode($d['challenge']) : null;

		if ($challenge === null || \strlen($challenge) !== PasskeyChallenges::BYTES)
			{
			throw new \UnexpectedValueException('clientDataJSON challenge missing or wrong size.');
			}

		if (!\is_string($d['origin'] ?? null))
			{
			throw new \UnexpectedValueException('clientDataJSON origin missing.');
			}

		if (\array_key_exists('crossOrigin', $d) && $d['crossOrigin'] !== false)
			{
			throw new PasskeyError(
				'Passkeys cannot be used from inside another site\'s page.',
				'crossOrigin is set.',
			);
			}

		return ['challenge' => $challenge, 'origin' => $d['origin']];
		}

	/**
	 * The login lengths on offer; the same rule as the password form.
	 *
	 * @return list<string>
	 */
	private function lengthKinds(): array
		{
		return $this->auth->allowIndefinite ? ['browser', 'fixed', 'idle'] : ['browser', 'fixed'];
		}

	private function refused(string $ceremony, PasskeyError $e): void
		{
		$this->log->log('notice', 'Passkey ' . $ceremony . ' refused: ' . $e->getMessage(), [
			'shown' => $e->userMessage,
		]);
		}
	}
