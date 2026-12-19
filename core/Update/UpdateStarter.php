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
				: 'The site may not change its own files on this server. That is safer, and it means someone with access to the server updates it: php bin/update.php';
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
	 * Closes the site and leaves the update to the next request. Returns the
	 * token for UpdateScreen::COOKIE.
	 *
	 * @throws UpdateRefused
	 */
	public function start(UpdateFile $new, string $from): string
		{
		$dir = UpdateRun::folder($this->base);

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
				'to'       => $new->version,
				'zip'      => ['address' => $new->zipAddress, 'bytes' => $new->zipBytes, 'sha256' => $new->zipSha256],
				'token'    => hash('sha256', $token),
				'begun'    => time(),
				'backup'   => gmdate('Ymd-His') . "-{$from}-to-{$new->version}-" . bin2hex(random_bytes(6)),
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
