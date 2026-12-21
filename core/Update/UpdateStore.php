<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * What the site knows about updates, in storage/updates/ (UPD Part 2):
 *
 *   notice.json  the newest update notice, exactly as it came. Its signature
 *                is checked again at every read, so a changed file is the
 *                same as none.
 *   check.json   when the site last looked, when it last succeeded, and why
 *                the last look failed
 *   last.json    how the last update ended (written by UpdateRun)
 *   auto.json    what the nightly job has told the Owners (UpdateAuto): the
 *                end of the last update it reported, the version it said it
 *                could not install by itself
 *
 * Files and not the database: going back to a database backup (Part 5) must
 * not change what is known here, and the folder holds the backups too. It is
 * outside public/; its .htaccess refuses everyone all the same.
 */
final class UpdateStore
	{
	private const DENY = "# Nothing in here is ever served by the web server.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
		. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

	public function __construct(private readonly string $folder)
		{
		}

	public static function forPackage(string $basePath): self
		{
		return new self($basePath . '/storage/updates');
		}

	public function notice(ReleaseKeys $keys): ?UpdateFile
		{
		$json = $this->get('notice.json', UpdateFile::MAX_BYTES);

		try
			{
			return $json === null ? null : UpdateFile::read($json, $keys);
			}
		catch (UpdateRefused)
			{
			return null;
			}
		}

	/** @return array{at:?int, good:?int, problem:?string} unix seconds */
	public function lastCheck(): array
		{
		$in  = json_decode((string) $this->get('check.json', 4096), true);
		$int = static fn (mixed $v): ?int => is_int($v) && $v > 0 ? $v : null;

		return [
			'at'      => $int($in['at'] ?? null),
			'good'    => $int($in['good'] ?? null),
			'problem' => is_string($in['problem'] ?? null) && $in['problem'] !== '' ? $in['problem'] : null,
			];
		}

	/** @throws UpdateRefused when the folder cannot be written */
	public function saveNotice(string $json): void
		{
		$this->put('notice.json', $json);
		}

	/** @throws UpdateRefused when the folder cannot be written */
	public function saveCheck(int $now, ?string $problem): void
		{
		$this->put('check.json', (string) json_encode([
			'at'      => $now,
			'good'    => $problem === null ? $now : $this->lastCheck()['good'],
			'problem' => $problem,
			], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		}

	/** How the last update ended (UpdateRun::finish), or null. auto: begun by the nightly job. @return array{from:string, to:string, ok:bool, undo:bool, auto:bool, problem:?string, ended:int, backup:?string}|null */
	public function lastUpdate(): ?array
		{
		$in = json_decode((string) $this->get('last.json', 16384), true);

		if (!is_array($in) || !is_string($in['from'] ?? null) || !is_string($in['to'] ?? null) || !is_bool($in['ok'] ?? null) || !is_int($in['ended'] ?? null))
			{
			return null;
			}

		return ['from' => $in['from'], 'to' => $in['to'], 'ok' => $in['ok'], 'undo' => ($in['undo'] ?? null) === true, 'auto' => ($in['auto'] ?? null) === true, 'problem' => is_string($in['problem'] ?? null) ? $in['problem'] : null,
			'ended' => $in['ended'], 'backup' => is_string($in['backup'] ?? null) ? $in['backup'] : null];
		}

	/** @return array{reported:?int, told:?string} UpdateAuto's: see the top */
	public function autoState(): array
		{
		$in = json_decode((string) $this->get('auto.json', 4096), true);

		return [
			'reported' => is_int($in['reported'] ?? null) ? $in['reported'] : null,
			'told'     => is_string($in['told'] ?? null) ? $in['told'] : null,
			];
		}

	/**
	 * @param array{reported:?int, told:?string} $state
	 * @throws UpdateRefused when the folder cannot be written
	 */
	public function saveAutoState(array $state): void
		{
		$this->put('auto.json', (string) json_encode(['reported' => $state['reported'], 'told' => $state['told']], JSON_UNESCAPED_SLASHES));
		}

	private function get(string $name, int $max): ?string
		{
		$path = $this->folder . '/' . $name;

		if (!is_file($path))
			{
			return null;
			}

		$text = @file_get_contents($path, false, null, 0, $max + 1);

		return $text === false || strlen($text) > $max ? null : $text;
		}

	/** Written beside and renamed, so a reader never sees half a file. */
	private function put(string $name, string $text): void
		{
		$fault = new UpdateRefused('The site cannot write to storage/updates/, so it cannot keep what it finds about updates.');

		if (!is_dir($this->folder) && !@mkdir($this->folder, 0775, true) && !is_dir($this->folder))
			{
			throw $fault;
			}

		if (!is_file($this->folder . '/.htaccess'))
			{
			@file_put_contents($this->folder . '/.htaccess', self::DENY);
			}

		$part = $this->folder . '/' . $name . '.' . bin2hex(random_bytes(6));

		if (@file_put_contents($part, $text) !== strlen($text) || !@rename($part, $this->folder . '/' . $name))
			{
			@unlink($part);

			throw $fault;
			}
		}
	}
