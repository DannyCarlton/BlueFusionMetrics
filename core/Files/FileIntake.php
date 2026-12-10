<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\ExifReader;
use Bfm\Core\Files\Read\ReadError;
use Bfm\Core\Files\Scan\VirusScanner;

/**
 * Takes one upload and either returns it checked, cleaned and ready to
 * store, or refuses it in plain words (C4 §4). Two calls, so the
 * ProjectPier import (E1) can check and store files that did not arrive
 * as uploads:
 *
 *   check (checkUpload / checkLocal)  steps 2-11; nothing is stored
 *   store                             step 12: moved in under random names
 *   discard                           the work folder removed
 *
 * The rows, and the second check of the site total inside the saving
 * transaction, are FileService's (step 6). Step 1 (a request larger than
 * PHP accepts at all) is PostSizeGuard's: PHP has thrown the form away
 * by then.
 *
 * Machinery. Built per account: the kind rules hold its file_kinds rows.
 */
final class FileIntake
	{
	public const UPLOAD = 'upload';
	public const CLEAN  = 'clean';
	public const THUMB  = 'thumb';

	/**
	 * @param \Closure(int):string|null $space step 10: given the bytes an
	 *        upload will take, '' when they fit under the site total, else
	 *        the refusal. Null: no total.
	 */
	public function __construct(
		private readonly FileKindRules $rules,
		private readonly FileStorage $storage,
		private readonly VirusScanner $scanner,
		private readonly int $maxBytes,
		private readonly ?\Closure $space = null,
		private readonly ?int $maxPixels = null,
	)
		{
		}

	/**
	 * Steps 2-11 for one entry of $_FILES (a single file, not a list).
	 *
	 * @param array<string,mixed> $file
	 */
	public function checkUpload(array $file): CheckedUpload
		{
		$error = $file['error'] ?? null;
		$tmp   = $file['tmp_name'] ?? null;
		$name  = $file['name'] ?? null;

		if (!is_int($error) || !is_string($tmp) || !is_string($name))
			{
			throw new UploadRefused('No file was received. Choose one file and try again.'); // word: a computer file
			}

		if ($error !== UPLOAD_ERR_OK)
			{
			throw new UploadRefused(self::uploadError($error), 'PHP upload error ' . $error);
			}

		if (!is_uploaded_file($tmp))
			{
			throw new UploadRefused('No file was received. Choose one file and try again.', 'not an uploaded file'); // word: a computer file
			}

		$work = $this->storage->newWorkDir();

		if (!@move_uploaded_file($tmp, $work . DIRECTORY_SEPARATOR . self::UPLOAD))
			{
			$this->storage->removeWorkDir($work);
			throw new \RuntimeException('Cannot move an upload into its work folder.'); // word: for developers
			}

		return $this->checkWork($work, $name);
		}

	/**
	 * Steps 3-11 for a file already on this server (the ProjectPier import,
	 * tests). The file is copied; the original is left alone.
	 */
	public function checkLocal(string $path, string $name): CheckedUpload
		{
		$work = $this->storage->newWorkDir();

		if (!@copy($path, $work . DIRECTORY_SEPARATOR . self::UPLOAD))
			{
			$this->storage->removeWorkDir($work);
			throw new \RuntimeException('Cannot copy a file into its work folder.'); // word: for developers
			}

		return $this->checkWork($work, $name);
		}

	/**
	 * Step 12: each file moved in under its own random name. If one move
	 * fails, the ones already moved are removed again, so nothing is left
	 * on disk that no row will ever point at.
	 *
	 * @return array{main:array{name:string,size:int,sha256:string}, original:?array{name:string,size:int,sha256:string}, thumb:?array{name:string,size:int,sha256:string}}
	 */
	public function store(CheckedUpload $c, int $accountId): array
		{
		$done = ['main' => null, 'original' => null, 'thumb' => null];

		try
			{
			foreach (['main' => $c->mainPath, 'original' => $c->originalPath, 'thumb' => $c->thumbPath] as $role => $path)
				{
				if ($path !== null)
					{
					$done[$role] = $this->storage->store($path, $accountId);
					}
				}
			}
		catch (\Throwable $e)
			{
			foreach ($done as $blob)
				{
				if ($blob !== null)
					{
					$this->storage->delete($accountId, $blob['name']);
					}
				}

			throw $e;
			}
		finally
			{
			$this->storage->removeWorkDir($c->workDir);
			}

		return $done;
		}

	public function discard(CheckedUpload $c): void
		{
		$this->storage->removeWorkDir($c->workDir);
		}

	// --------------------------------------------------------- the steps

	private function checkWork(string $work, string $rawName): CheckedUpload
		{
		try
			{
			return $this->steps($work, $rawName);
			}
		catch (\Throwable $e)
			{
			$this->storage->removeWorkDir($work);
			throw $e;
			}
		}

	private function steps(string $work, string $rawName): CheckedUpload
		{
		$upload = $work . DIRECTORY_SEPARATOR . self::UPLOAD;
		clearstatcache(true, $upload);
		$size = (int) filesize($upload);

		// 3. size
		if ($size === 0)
			{
			throw new UploadRefused('This file is empty.'); // word: a computer file
			}

		if ($size > $this->maxBytes)
			{
			throw new UploadRefused('This file is ' . FileLimits::words($size) . '; the largest this site accepts is ' . FileLimits::words($this->maxBytes) . '.'); // word: a computer file
			}

		// 4-5. name and kind
		$name = FileName::clean($rawName);
		$kind = $this->rules->judge($name);

		if (!$kind->accepted)
			{
			throw new UploadRefused($kind->refusal);
			}

		// 6. content
		$refusal = (new ContentCheck($this->rules))->run($upload, $kind);

		if ($refusal !== '')
			{
			throw new UploadRefused($refusal);
			}

		$main          = $upload;
		$original      = null;
		$thumb         = null;
		$thumbType     = '';
		$show          = $kind->show;
		$originalsOnly = $kind->originalsOnly;
		$width         = null;
		$height        = null;
		$location      = false;
		$notices       = [];

		// 7. pictures
		if ($kind->show === 'picture')
			{
			$clean = $work . DIRECTORY_SEPARATOR . self::CLEAN;
			$small = $work . DIRECTORY_SEPARATOR . self::THUMB;
			$r     = PictureRedraw::run($upload, substr($kind->check, strlen('picture:')), $clean, $small, $this->maxPixels ?? FileLimits::maxPixels());

			$width    = $r['width'];
			$height   = $r['height'];
			$location = $r['gps'];

			if ($r['state'] === 'redrawn')
				{
				$main      = $clean;
				$original  = $upload;
				$thumb     = $r['thumbType'] !== '' ? $small : null;
				$thumbType = $r['thumbType'];
				}
			else
				{
				$show          = 'download';
				$originalsOnly = true;
				$notices[]     = ($r['state'] === 'too-large'
					? 'This picture is too large for this server to clean'
					: 'This picture could not be cleaned')
					. ', so it is kept as uploaded. It is not shown in the page, and only the people allowed to see original photos can download it.';
				}
			}

		// 8. location in phone videos (F7 B)
		if ($kind->check === 'mp4box')
			{
			try
				{
				$b = LocationBlanker::blank($upload);
				$location = $b['blanked'] > 0 || $b['remaining'] > 0 || $b['tracks'] !== [];

				if ($b['remaining'] > 0 || $b['tracks'] !== [])
					{
					$notices[] = 'This video may carry the place it was recorded, and it could not be removed. Anyone who can download it can see that place.';
					}
				}
			catch (ReadError)
				{
				$notices[] = 'This video may carry the place it was recorded, and it could not be checked. Anyone who can download it can see that place.';
				}
			}

		// 9. phone photos (F5 B)
		if ($kind->originalsOnly)
			{
			$notices[] = 'This photo may carry the place it was taken. It is not shown in the page, and only the people allowed to see original photos can download it.';
			}

		// 9b. TIFF and Photoshop files (E2 6d, finding 25, Danny's A): never
		// redrawn, so one carrying a location is treated like HEIC.
		if (in_array($kind->ending, FileVersionStore::LOCATION_ORIGINALS, true) && ExifReader::read(ByteSource::file($upload))['gps'])
			{
			$location      = true;
			$originalsOnly = true;
			$notices[]     = 'This picture carries the place it was taken. Only the people allowed to see original photos can download it, and it cannot be shared by link.';
			}

		$checked = new CheckedUpload($work, $name, $kind, $main, $kind->type, $show, $originalsOnly, $original, $thumb, $thumbType, $width, $height, $location, 'none', $notices);

		// 10. the site total (Q10 B)
		if ($this->space !== null)
			{
			$refusal = ($this->space)($checked->bytes());

			if ($refusal !== '')
				{
				throw new UploadRefused($refusal);
				}
			}

		// 11. virus scan (Q9 B): the file as it arrived
		$scanState = 'none';

		if ($this->scanner->enabled())
			{
			$scan = $this->scanner->scan($upload);

			if ($scan['state'] === 'infected')
				{
				throw new UploadRefused('This file was found to carry a virus, so it was not accepted.', 'virus: ' . $scan['found']); // word: a computer file
				}

			$scanState = $scan['state'] === 'clean' ? 'clean' : 'pending';

			if ($scanState === 'pending')
				{
				$notices[] = 'This file is being checked for viruses. It can be downloaded once the check is done.'; // word: a computer file
				}
			}

		return new CheckedUpload($work, $name, $kind, $main, $kind->type, $show, $originalsOnly, $original, $thumb, $thumbType, $width, $height, $location, $scanState, $notices);
		}

	private static function uploadError(int $code): string
		{
		return match ($code)
			{
			UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than this server accepts (limit ' . FileLimits::words(FileLimits::phpMaxBytes()) . ').', // word: a computer file
			UPLOAD_ERR_PARTIAL                        => 'The upload was cut off before it finished. Try again.',
			UPLOAD_ERR_NO_FILE                        => 'No file was chosen.', // word: a computer file
			default                                   => 'The server could not receive the file. Try again later; if it keeps happening, tell the site\'s administrator.', // word: a computer file
			};
		}
	}
