<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * One upload that passed every check (C4 §4 steps 1-11), waiting in its
 * work folder to be stored (step 12, FileIntake::store) or thrown away
 * (FileIntake::discard). Nothing is in the database yet.
 */
final class CheckedUpload
	{
	public function __construct(
		public readonly string $workDir,
		/** Cleaned (FileName::clean); the download name. */
		public readonly string $name,
		public readonly KindVerdict $kind,
		/** The file people get: the redrawn copy for pictures, else as uploaded. */
		public readonly string $mainPath,
		/** Content-Type sent for it, from kinds.php (never the uploader's). */
		public readonly string $type,
		/** 'picture', 'audio', 'video' or 'download'. */
		public readonly string $show,
		/**
		 * The stored file is an untouched original (HEIC, or a picture that
		 * could not be redrawn): download only, and only to the people the
		 * originals rule allows (§7).
		 */
		public readonly bool $originalsOnly,
		/** The untouched picture, kept beside a redrawn one (Q8 C); null otherwise. */
		public readonly ?string $originalPath,
		/** A thumbnail at most 400 px on the long side; null when the picture is that small already, or is no picture. */
		public readonly ?string $thumbPath,
		public readonly string $thumbType,
		public readonly ?int $width,
		public readonly ?int $height,
		/** A location was found in the upload (and removed from what people get, unless a notice says not). */
		public readonly bool $locationFound,
		/** 'none' (no scanner), 'clean', or 'pending' (scanner down; not downloadable yet). */
		public readonly string $scanState,
		/** @var list<string> Plain words for the uploader, shown after the upload. */
		public readonly array $notices,
	)
		{
		}

	/** Bytes all its files will take on disk. */
	public function bytes(): int
		{
		$n = (int) filesize($this->mainPath);

		foreach ([$this->originalPath, $this->thumbPath] as $p)
			{
			if ($p !== null)
				{
				$n += (int) filesize($p);
				}
			}

		return $n;
		}
	}
