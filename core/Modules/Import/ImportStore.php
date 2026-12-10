<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * Where an uploaded question file waits between the read (step 6b) and the
 * confirm (step 6c): storage/imports/ in the package, outside public/, each
 * upload under a random 32-letter token.
 *
 *   <token>.upload  the bytes as sent (6c hashes them for "imported before")
 *   <token>.json    who and where (account, user, project, module, quiz),
 *                   the file's cleaned name, its size and SHA-256, when, and
 *                   what was read (ReadQuestions::toArray, so a QuizJS pair
 *                   list's drawn choices are the ones shown and saved)
 *
 * find() gives a record only to the account and person who uploaded it, and
 * only within MAX_AGE; remove() at the confirm (6c); sweep() removes anything
 * older, and runs each time a file is kept. Nothing here is ever served.
 */
final class ImportStore
	{
	/** An hour between the read and the confirm ("Done either way"). */
	public const MAX_AGE = 3600;

	public function __construct(private readonly string $dir)
		{
		}

	public static function forPackage(string $basePath): self
		{
		return new self(rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'imports');
		}

	/**
	 * Keeps one upload and what was read from it; its token.
	 *
	 * @param array{account:int, user:int, project:int, module:string, quiz:int, name:string} $meta
	 */
	public function keep(string $bytes, array $meta, ReadQuestions $read, ?int $now = null): string
		{
		$now ??= time();

		if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir))
			{
			throw new \RuntimeException('The site cannot write to storage/imports/, so it cannot keep an upload.'); // word: for the site's administrator
			}

		$this->sweep($now);
		$token  = bin2hex(random_bytes(16));
		$record = $meta + ['kept_at' => $now, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'read' => $read->toArray()];
		$json   = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

		if (@file_put_contents($this->path($token, 'upload'), $bytes, LOCK_EX) !== strlen($bytes)
			|| @file_put_contents($this->path($token, 'json'), $json, LOCK_EX) !== strlen($json))
			{
			$this->remove($token);
			throw new \RuntimeException('The site cannot write to storage/imports/, so it cannot keep an upload.'); // word: for the site's administrator
			}

		return $token;
		}

	/**
	 * The record kept under $token, with 'token' added, if it is this
	 * account's and this person's and not past MAX_AGE; else null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function find(string $token, int $accountId, int $userId, ?int $now = null): ?array
		{
		if (!self::isToken($token))
			{
			return null;
			}

		$raw    = @file_get_contents($this->path($token, 'json'));
		$record = is_string($raw) ? json_decode($raw, true) : null;

		if (!is_array($record) || ($record['account'] ?? null) !== $accountId || ($record['user'] ?? null) !== $userId
			|| (int) ($record['kept_at'] ?? 0) + self::MAX_AGE < ($now ?? time()) || !is_file($this->path($token, 'upload')))
			{
			return null;
			}

		return $record + ['token' => $token];
		}

	/** The kept bytes, or null. Only after find() said the record is the reader's. */
	public function bytes(string $token): ?string
		{
		$raw = self::isToken($token) ? @file_get_contents($this->path($token, 'upload')) : false;

		return is_string($raw) ? $raw : null;
		}

	public function remove(string $token): void
		{
		if (self::isToken($token))
			{
			@unlink($this->path($token, 'upload'));
			@unlink($this->path($token, 'json'));
			}
		}

	/** Removes every kept upload older than MAX_AGE; how many files went. */
	public function sweep(?int $now = null): int
		{
		$now  ??= time();
		$gone = 0;

		// Two patterns, not GLOB_BRACE: some systems' PHP lacks it.
		$all = array_merge(glob($this->dir . DIRECTORY_SEPARATOR . '*.upload', GLOB_NOSORT) ?: [],
			glob($this->dir . DIRECTORY_SEPARATOR . '*.json', GLOB_NOSORT) ?: []);

		foreach ($all as $f)
			{
			$t = @filemtime($f);

			if ($t !== false && $t + self::MAX_AGE < $now && preg_match('/\A[0-9a-f]{32}\.(?:upload|json)\z/', basename($f)) === 1 && @unlink($f))
				{
				$gone++;
				}
			}

		return $gone;
		}

	private static function isToken(string $token): bool
		{
		return preg_match('/\A[0-9a-f]{32}\z/', $token) === 1;
		}

	private function path(string $token, string $ext): string
		{
		return $this->dir . DIRECTORY_SEPARATOR . $token . '.' . $ext;
		}
	}
