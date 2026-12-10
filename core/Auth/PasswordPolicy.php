<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * Password rules.
 *
 * The floor is 8 characters, per NIST SP 800-63B. That document also advises
 * against composition rules (upper/lower/digit/symbol requirements) and against
 * forced rotation, on the evidence that both push people toward predictable
 * patterns -- Password1!, then Password2!.
 *
 * A length minimum is a poor proxy for strength. "Summer2024!!" is eleven
 * characters and appears in breach corpora; "7hq-Kp2z" is eight and does not.
 * So instead of setting a high bar on length, this checks for the things that
 * actually get accounts taken over:
 *
 *   - passwords that appear in known-compromised lists
 *   - passwords built from the user's own name, email, or site name
 *   - trivial patterns (repeats, keyboard runs, sequences)
 *
 * The other half of the defense is not here, because it does not belong here:
 * rate limiting on login is what stops online guessing, and Argon2id is what
 * makes an offline attack on a stolen hash unprofitable. Both matter more than
 * any rule in this class.
 */
final class PasswordPolicy
	{
	/** NIST SP 800-63B floor for user-chosen secrets. */
	public const MINIMUM_LENGTH = 8;

	/**
	 * Upper bound exists to stop hashing being used as a denial-of-service
	 * vector, not to restrict the user. NIST asks for at least 64 to be allowed.
	 *
	 * Where Argon2id is unavailable and bcrypt is the fallback, BCRYPT_BYTES
	 * below is the real limit (E2 security review, finding 6).
	 */
	public const MAXIMUM_LENGTH = 200;

	/**
	 * bcrypt reads only the first 72 bytes of a password and stops at a NUL
	 * byte (PHP 8.4 and later refuse a NUL outright). On a server whose PHP
	 * lacks Argon2id, a new password longer than this, or holding a NUL, is
	 * refused with its own message rather than stored with its tail ignored
	 * (E2 security review, finding 6, Danny's A, 12-08). A password already
	 * stored is untouched: login still verifies it as before.
	 */
	public const BCRYPT_BYTES = 72;

	/**
	 * @param bool|null $bcryptOnly true or false to say whether the hasher falls
	 *        back to bcrypt (tests); null asks PasswordHasher::algorithm().
	 */
	public function __construct(
		private readonly int $minimumLength = self::MINIMUM_LENGTH,
		private readonly ?string $commonListPath = null,
		private readonly ?bool $bcryptOnly = null,
	)
		{
		}

	/**
	 * Whether new passwords are held to bcrypt's limit on this server.
	 */
	public function bcryptLimit(): bool
		{
		return $this->bcryptOnly ?? (PasswordHasher::algorithm() === PASSWORD_BCRYPT);
		}

	/**
	 * @param array<string,string> $context Values the password must not be built
	 *        from -- email, display name, account name, site host.
	 * @return list<string> Problems found. Empty means acceptable.
	 */
	public function validate(string $password, array $context = []): array
		{
		$problems = [];
		$length = mb_strlen($password);

		if ($length < $this->minimumLength)
			{
			$problems[] = sprintf(
				'Use at least %d characters. This one has %d.',
				$this->minimumLength,
				$length,
			);

			// Everything below is noise if it is already too short.
			return $problems;
			}

		if ($length > self::MAXIMUM_LENGTH)
			{
			$problems[] = sprintf('Keep it under %d characters.', self::MAXIMUM_LENGTH);
			return $problems;
			}

		if ($this->bcryptLimit() && str_contains($password, "\0"))
			{
			$problems[] = 'This password holds a hidden NUL character, which this server cannot store. '
				. 'Type it again by hand.';
			return $problems;
			}

		if ($this->bcryptLimit() && \strlen($password) > self::BCRYPT_BYTES)
			{
			$problems[] = sprintf(
				'This server can use only the first %d bytes of a password, so keep it to %d '
				. 'plain letters, numbers and symbols (an accented letter or a letter from another '
				. 'alphabet counts as 2 to 4). This one is %d bytes.',
				self::BCRYPT_BYTES,
				self::BCRYPT_BYTES,
				\strlen($password),
			);
			return $problems;
			}

		if ($this->isCommon($password))
			{
			$problems[] = 'This password appears on lists of commonly used passwords, '
				. 'which is the first thing an attacker tries. Choose something else.';
			}

		if (($match = $this->containsContext($password, $context)) !== null)
			{
			$problems[] = sprintf(
				'This password contains "%s". Anything derived from your name, email, '
				. 'or the site name is guessed early.',
				$match,
			);
			}

		if ($this->isTrivialPattern($password))
			{
			$problems[] = 'This is a simple pattern (a repeated character, or a run '
				. 'like abcdefgh or 12345678). Mix it up.';
			}

		return $problems;
		}

	/**
	 * Rough strength signal for display only. Never used to accept or reject --
	 * meters are guidance, and a meter that blocks becomes a composition rule
	 * with extra steps.
	 *
	 * @return int 0-4
	 */
	public function strengthHint(string $password): int
		{
		$length = mb_strlen($password);
		$classes = 0;

		foreach (['/[a-z]/u', '/[A-Z]/u', '/\d/u', '/[^\p{L}\p{N}]/u'] as $pattern)
			{
			if (preg_match($pattern, $password))
				{
				$classes++;
				}
			}

		$score = match (true)
			{
			$length >= 20 => 4,
			$length >= 16 => 3,
			$length >= 12 => 2,
			$length >= 8  => 1,
			default       => 0,
			};

		if ($classes >= 3 && $score < 4)
			{
			$score++;
			}

		if ($this->isCommon($password) || $this->isTrivialPattern($password))
			{
			$score = 0;
			}

		return $score;
		}

	// ------------------------------------------------------------------ rules

	private function isCommon(string $password): bool
		{
		$path = $this->commonListPath ?? __DIR__ . '/common-passwords.txt';

		if (!is_file($path))
			{
			return false;
			}

		$needle = mb_strtolower(trim($password));

		$handle = fopen($path, 'rb');
		if ($handle === false)
			{
			return false;
			}

		try
			{
			while (($line = fgets($handle)) !== false)
				{
				$line = trim($line);
				if ($line === '' || $line[0] === '#')
					{
					continue;
					}
				if ($line === $needle)
					{
					return true;
					}
				}
			}
		finally
			{
			fclose($handle);
			}

		return false;
		}

	/**
	 * @param array<string,string> $context
	 */
	private function containsContext(string $password, array $context): ?string
		{
		$haystack = mb_strtolower($password);

		foreach ($context as $value)
			{
			$value = mb_strtolower(trim($value));

			if ($value === '')
				{
				continue;
				}

			// Email: test the part before @, which is the guessable half.
			if (str_contains($value, '@'))
				{
				$value = strstr($value, '@', true) ?: $value;
				}

			// Split on separators so "Danny Carlton" tests "danny" and "carlton".
			foreach (preg_split('/[^\p{L}\p{N}]+/u', $value) ?: [] as $word)
				{
				if (mb_strlen($word) >= 4 && str_contains($haystack, $word))
					{
					return $word;
					}
				}
			}

		return null;
		}

	private function isTrivialPattern(string $password): bool
		{
		// One character repeated.
		if (preg_match('/^(.)\1+$/u', $password))
			{
			return true;
			}

		$lower = mb_strtolower($password);

		// Ascending or descending runs of letters or digits.
		$runs = ['abcdefghijklmnopqrstuvwxyz', '0123456789', 'qwertyuiop', 'asdfghjkl', 'zxcvbnm'];

		foreach ($runs as $run)
			{
			if (str_contains($run, $lower) || str_contains(strrev($run), $lower))
				{
				return true;
				}
			}

		return false;
		}
	}
