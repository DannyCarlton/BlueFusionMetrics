<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * Whether this copy of the site can update itself, and the start of an
 * update (UPD Part 4). The site's own side of it: UpdateRun does the rest
 * from its copy in updating/.
 *
 * Decides nothing about who may: UpdateService asks first.
 */
final class UpdateStarter
	{
	/** What the copy in updating/engine/ holds: everything the engine uses, and nothing it does not. */
	public const ENGINE = [
		'Files/Read/ByteSource', 'Files/Read/ReadError', 'Files/Read/ZipEntry', 'Files/Read/ZipReader',
		'Update/BackupFailed', 'Update/DatabaseBackup', 'Update/DatabaseRestore', 'Update/HttpsReader', 'Update/OurTables', 'Update/ShippedFiles',
		'Update/UpdateFiles', 'Update/UpdateNewVersion', 'Update/UpdateRefused', 'Update/UpdateRun', 'Update/UpdateScreen', 'Update/WebReader',
		];

	public function __construct(private readonly string $base)
		{
		}

	/**
	 * Why this copy cannot replace its own files, one sentence each; [] when
	 * it can. $database is the bytes its tables take.
	 *
	 * @return list<string>
	 */
	public function whyNot(int $zipBytes = 0, int $database = 0): array
		{
		if (is_dir($this->base . '/.git') || is_file($this->base . '/.git'))
			{
			return ['This copy of BlueFusionMetrics comes from Git, so Git updates it.'];
			}

		try
			{
			$files = ShippedFiles::ofSite($this->base);
			}
		catch (\RuntimeException)
			{
			$files = null;
			}

		if ($files === null)
			{
			return ['This copy has no list of its own files (core/files.json), which comes in every release since 1.2.0. Upgrade by hand this once.'];
			}

		$why  = [];
		$gone = array_diff(['public/index.php', 'core/bootstrap.php', 'core/Update/engine.php'], array_keys(array_filter($files->files, fn (string $f): bool => is_file($this->base . '/' . $f), ARRAY_FILTER_USE_KEY)));

		if ($gone !== [] || realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== realpath($this->base . '/public/index.php') && PHP_SAPI !== 'cli')
			{
			$why[] = 'The parts of this site are not where a release puts them (public beside core), so it cannot tell which files to replace.';
			}

		$bad = UpdateFiles::notWritable($this->base, array_merge(array_keys($files->files), ['storage/updates/last.json']));

		if ($bad !== [])
			{
			// A few: something is wrong with those. Many: the server is set up that way.
			$why[] = count($bad) <= 10 ? 'The site may not change some of its own files on this server: ' . implode(', ', $bad) . '.'
				: 'The site may not change its own files on this server. That is safer, and it means it is upgraded by hand, as the Help page Upgrading shows.';
			}

		if (!HttpsReader::can())
			{
			$why[] = 'PHP on this server may not open other web addresses, so the new version cannot be downloaded.';
			}

		// The zip, what it unpacks to (about four times that, twice: the new files and the old), and the database.
		$free = @disk_free_space($this->base);
		$need = 9 * $zipBytes + $database + 20971520;

		if ($free !== false && $free > 0 && $free < $need)
			{
			$why[] = 'There is not enough room on the server: about ' . (int) ceil($need / 1048576) . ' MB is needed and ' . (int) floor($free / 1048576) . ' MB is free.';
			}

		return $why;
		}

	/** @return list<string> shipped files someone changed on this site: replaced by an update, and kept in its backup */
	public function changedByHand(): array
		{
		$files = ShippedFiles::ofSite($this->base);

		return $files === null ? [] : $files->against($this->base)['changed'];
		}

	/**
	 * The backup that can be put back: the newest one made by the update that
	 * brought the version now running, whole, files and database.
	 *
	 * @return array{name:string, from:string, when:int}|null
	 */
	public function wayBack(string $here): ?array
		{
		$all = glob($this->base . '/storage/updates/*', GLOB_ONLYDIR) ?: [];
		rsort($all, SORT_STRING);

		foreach ($all as $dir)
			{
			if (preg_match(UpdateRun::BACKUP, basename($dir), $m) !== 1 || $m[3] !== $here || !is_file($dir . '/plan.json'))
				{
				continue;
				}

			try
				{
				$whole = DatabaseBackup::readState($dir . '/db')['finished'] !== null;
				}
			catch (BackupFailed)
				{
				$whole = false;
				}

			if ($whole)
				{
				$when = \DateTimeImmutable::createFromFormat('!Ymd-His', $m[1], new \DateTimeZone('UTC'));

				return ['name' => basename($dir), 'from' => $m[2], 'when' => $when === false ? 0 : $when->getTimestamp()];
				}
			}

		return null;
		}

	/**
	 * Closes the site and leaves the update to the next request. Returns the
	 * token for UpdateScreen::COOKIE. $auto: begun by the nightly job
	 * (UpdateAuto, Part 6), which nobody's page moves on: any request may.
	 *
	 * @throws UpdateRefused
	 */
	public function start(UpdateFile $new, string $from, bool $auto = false): string
		{
		return $this->close($from, $new->version, ['address' => $new->zipAddress, 'bytes' => $new->zipBytes, 'sha256' => $new->zipSha256], null, $auto);
		}

	/**
	 * Closes the site, for wayBack()'s backup to be put back.
	 *
	 * @throws UpdateRefused
	 */
	public function back(string $here): string
		{
		$b = $this->wayBack($here) ?? throw new UpdateRefused('There is no backup to go back to.');

		return $this->close($here, $b['from'], null, $b['name']);
		}

	/** @param ?array{address:string, bytes:int, sha256:string} $zip */
	private function close(string $from, string $to, ?array $zip, ?string $undo, bool $auto = false): string
		{
		$dir = UpdateRun::folder($this->base);

		// One start at a time: two at once (a second click, or the nightly job and an Owner) would clear each other's folder
		// half made (UPD Part 8c, finding 11). Let go when this request ends.
		UpdateFiles::folder($this->base . '/storage/updates');
		$lock = @fopen($this->base . '/storage/updates/start.lock', 'c');

		if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB))
			{
			throw new UpdateRefused('An update is being started already.');
			}

		try
			{
			return $this->closeHeld($dir, $from, $to, $zip, $undo, $auto);
			}
		finally
			{
			flock($lock, LOCK_UN);
			fclose($lock);
			}
		}

	/** @param ?array{address:string, bytes:int, sha256:string} $zip */
	private function closeHeld(string $dir, string $from, string $to, ?array $zip, ?string $undo, bool $auto): string
		{
		if (is_file($dir . '/run.php'))
			{
			throw new UpdateRefused('An update is running already.');
			}

		UpdateFiles::clear($dir);        // left by one whose last step was cut off

		if (!@mkdir($dir, 0755))
			{
			throw new UpdateRefused(is_dir($dir) ? 'What an earlier update left behind could not be cleared away.' : 'The site may not change its own files on this server.');
			}

		try
			{
			foreach (self::ENGINE as $c)
				{
				$path = $this->base . '/core/' . $c . '.php';
				UpdateFiles::copy($path, $dir . '/engine/' . $c . '.php', (string) hash_file('sha256', $path));
				}

			$token = bin2hex(random_bytes(32));
			UpdateFiles::write($dir . '/journal.json', json_encode([
				'format'   => UpdateRun::FORMAT,
				'from'     => $from,
				'to'       => $to,
				'zip'      => $zip,
				'undo'     => $undo,
				'auto'     => $auto,
				'token'    => hash('sha256', $token),
				'begun'    => time(),
				'backup'   => gmdate('Ymd-His') . "-{$from}-to-{$to}-" . bin2hex(random_bytes(6)),
				'phase'    => 'wait',
				'n'        => 0,
				'tries'    => 0,
				'last'     => time(),
				'problem'  => null,
				'stopped'  => null,
				'trouble'  => null,
				'swapped'  => false,
				'migrated' => false,
				], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n", 0600);

			// Last, and in one go: from here the site is closed.
			$engine = $this->base . '/core/Update/engine.php';
			UpdateFiles::copy($engine, $dir . '/run.php', (string) hash_file('sha256', $engine));
			}
		catch (\Throwable $e)
			{
			UpdateFiles::clear($dir);

			throw $e;
			}

		return $token;
		}
	}
