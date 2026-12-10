<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * One file someone is uploading, before it is checked: what FileService's
 * upload methods take.
 *
 *   fromFiles($_FILES['files'])   a page: every file in one form field,
 *                                 one or several (name="files[]")
 *   local($path, $name)           the command line only: the ProjectPier
 *                                 import (E1) and the self-tests
 *
 * local() exists only on the command line (as ToolAccess), so a page can
 * never turn a path on the server into an "upload": everything a page
 * passes went through PHP's own upload handling, and FileIntake checks
 * is_uploaded_file() on it.
 */
final class UploadSource
	{
	private function __construct(
		/** @var array{name:string, tmp_name:string, error:int}|null */
		private readonly ?array $file,
		private readonly ?string $path,
		private readonly string $rawName,
		/** The name as sent, cleaned (FileName::clean): for messages about this file. */
		public readonly string $name,
	)
		{
		}

	/**
	 * Every file in one entry of $_FILES, for a field of one file
	 * (name="file") or several (name="files[]"). A field left empty (no
	 * file chosen) gives none; anything not shaped as PHP builds it is left
	 * out. A file PHP could not receive (too large, cut off) is kept: the
	 * check refuses it with its reason.
	 *
	 * @return list<self>
	 */
	public static function fromFiles(mixed $entry, int $depth = 0): array
		{
		if (!is_array($entry) || !array_key_exists('name', $entry) || !array_key_exists('tmp_name', $entry) || !array_key_exists('error', $entry) || $depth > 3)
			{
			return [];
			}

		if (is_array($entry['name']))
			{
			$out = [];

			foreach ($entry['name'] as $k => $name)
				{
				$one = [
					'name'     => $name,
					'tmp_name' => is_array($entry['tmp_name']) ? ($entry['tmp_name'][$k] ?? null) : null,
					'error'    => is_array($entry['error']) ? ($entry['error'][$k] ?? null) : null,
					];

				array_push($out, ...self::fromFiles($one, $depth + 1));
				}

			return $out;
			}

		if (!is_string($entry['name']) || !is_string($entry['tmp_name']) || !is_int($entry['error']))
			{
			return [];
			}

		if ($entry['error'] === UPLOAD_ERR_NO_FILE)
			{
			return [];
			}

		return [new self(
			['name' => $entry['name'], 'tmp_name' => $entry['tmp_name'], 'error' => $entry['error']],
			null,
			$entry['name'],
			FileName::clean($entry['name']),
			)];
		}

	/** A file already on this server. The command line only. */
	public static function local(string $path, string $name): self
		{
		if (PHP_SAPI !== 'cli')
			{
			throw new \LogicException('UploadSource::local() exists only on the command line.');
			}

		if (!is_file($path))
			{
			throw new \InvalidArgumentException('No file there.');
			}

		return new self(null, $path, $name, FileName::clean($name));
		}

	/** Steps 2-11 (C4 section 4): checked and ready to save, or UploadRefused. */
	public function check(FileIntake $intake): CheckedUpload
		{
		if ($this->file !== null)
			{
			return $intake->checkUpload($this->file);
			}

		return $intake->checkLocal((string) $this->path, $this->rawName);
		}
	}
