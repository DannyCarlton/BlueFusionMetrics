<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * Uploads waiting for "new version or separate file?" (C4 section 5, Q3
 * B): a checked upload whose name is already used in its place on the
 * Files page waits in its work folder, untouched, for up to an hour.
 *
 * The work folder's own random name (128 bits, FileStorage::NAME) is the
 * hold's token. Beside the files it holds hold.json: what the check found
 * (so the upload need not be checked again) and whose it is: the account,
 * the person typing, the person acted for, the project, the folder, and the
 * file of the same name. Only that person in that account and project can
 * take it (FileService checks), and only within the hour.
 *
 * The sweep (FilePurger) removes held folders older than an hour; every
 * other work folder after a day.
 *
 * Machinery: FileService holds it. Never on Deps.
 */
final class FileHolds
	{
	public const FILE = 'hold.json';

	/** Seconds a held upload waits (section 5). */
	public const WAIT = 3600;

	/** The only files a work folder holds (FileIntake's names). */
	private const PARTS = [FileIntake::UPLOAD, FileIntake::CLEAN, FileIntake::THUMB];

	public function __construct(private readonly FileStorage $storage)
		{
		}

	/**
	 * Keeps $c waiting. Returns its token.
	 *
	 * @param array{accountId:int, actorId:?int, subjectId:int, projectId:int, folderId:?int, sameFileId:int} $owner
	 */
	public function hold(CheckedUpload $c, array $owner): string
		{
		$token = basename($c->workDir);

		if (preg_match(FileStorage::NAME, $token) !== 1 || !is_dir($c->workDir))
			{
			throw new \LogicException('Only an upload in its own work folder can wait.');
			}

		$part = static function (?string $path) use ($c): ?string
			{
			if ($path === null)
				{
				return null;
				}

			if (dirname($path) !== $c->workDir || !in_array(basename($path), self::PARTS, true))
				{
				throw new \LogicException('A held upload\'s files are in its work folder.');
				}

			return basename($path);
			};

		$data = [
			'owner'  => $owner,
			'at'     => time(),
			'upload' => [
				'name'          => $c->name,
				'kind'          => [
					'ending'        => $c->kind->ending,
					'source'        => $c->kind->source,
					'type'          => $c->kind->type,
					'show'          => $c->kind->show,
					'check'         => $c->kind->check,
					'originalsOnly' => $c->kind->originalsOnly,
					],
				'main'          => $part($c->mainPath),
				'type'          => $c->type,
				'show'          => $c->show,
				'originalsOnly' => $c->originalsOnly,
				'original'      => $part($c->originalPath),
				'thumb'         => $part($c->thumbPath),
				'thumbType'     => $c->thumbType,
				'width'         => $c->width,
				'height'        => $c->height,
				'locationFound' => $c->locationFound,
				'scanState'     => $c->scanState,
				'notices'       => $c->notices,
				],
			];

		$json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		if (@file_put_contents($c->workDir . DIRECTORY_SEPARATOR . self::FILE, $json, LOCK_EX) === false)
			{
			throw new \RuntimeException('Cannot keep an upload waiting: its note cannot be written.');
			}

		return $token;
		}

	/**
	 * A held upload and whose it is, or null: no such token, the wrong
	 * account, or waited too long (then it is removed). Nothing is checked
	 * about the person here; FileService does that.
	 *
	 * @return array{upload:CheckedUpload, owner:array<string,mixed>}|null
	 */
	public function find(string $token, int $accountId): ?array
		{
		if (preg_match(FileStorage::NAME, $token) !== 1)
			{
			return null;
			}

		$dir  = $this->dir($token);
		$note = $dir . DIRECTORY_SEPARATOR . self::FILE;

		if (!is_file($note))
			{
			return null;
			}

		$data = json_decode((string) @file_get_contents($note), true);

		if (!is_array($data) || !is_array($data['owner'] ?? null) || !is_array($data['upload'] ?? null))
			{
			return null;
			}

		if ((int) ($data['owner']['accountId'] ?? 0) !== $accountId)
			{
			return null;
			}

		if ((int) ($data['at'] ?? 0) < time() - self::WAIT)
			{
			$this->storage->removeWorkDir($dir);

			return null;
			}

		$u    = $data['upload'];
		$k    = (array) ($u['kind'] ?? []);
		$path = static function (mixed $part) use ($dir): ?string
			{
			if ($part === null)
				{
				return null;
				}

			if (!is_string($part) || !in_array($part, self::PARTS, true) || !is_file($dir . DIRECTORY_SEPARATOR . $part))
				{
				throw new \RuntimeException('A held upload is missing its files.');
				}

			return $dir . DIRECTORY_SEPARATOR . $part;
			};

		$kind = KindVerdict::accept(
			(string) ($k['ending'] ?? ''),
			(string) ($k['source'] ?? ''),
			(string) ($k['type'] ?? ''),
			(string) ($k['show'] ?? ''),
			(string) ($k['check'] ?? ''),
			(bool) ($k['originalsOnly'] ?? false),
			);

		$upload = new CheckedUpload(
			$dir,
			(string) ($u['name'] ?? ''),
			$kind,
			(string) $path($u['main'] ?? null),
			(string) ($u['type'] ?? ''),
			(string) ($u['show'] ?? ''),
			(bool) ($u['originalsOnly'] ?? false),
			$path($u['original'] ?? null),
			$path($u['thumb'] ?? null),
			(string) ($u['thumbType'] ?? ''),
			isset($u['width']) ? (int) $u['width'] : null,
			isset($u['height']) ? (int) $u['height'] : null,
			(bool) ($u['locationFound'] ?? false),
			(string) ($u['scanState'] ?? 'none'),
			array_values(array_map('strval', (array) ($u['notices'] ?? []))),
			);

		// The note stays: saving moves the files and removes the folder; a
		// refusal leaves the hold as it was.
		return ['upload' => $upload, 'owner' => $data['owner']];
		}

	/** Drops a held upload (Cancel, or no longer wanted). */
	public function drop(string $token): void
		{
		if (preg_match(FileStorage::NAME, $token) === 1)
			{
			$this->storage->removeWorkDir($this->dir($token));
			}
		}

	private function dir(string $token): string
		{
		return $this->storage->root() . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . $token;
		}
	}
