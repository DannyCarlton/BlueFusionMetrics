<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * One stored file the person may have, ready to send (C4 §7): what
 * FileService::download() and thumb() return, after every check. The
 * path is FileStorage's, never shown; FileResponse builds the response.
 */
final class FileSend
	{
	public function __construct(
		/** On disk, under its random name. */
		public readonly string $path,
		public readonly int $size,
		/** From the fixed map (kinds.php), never the uploader's. */
		public readonly string $type,
		/** The download name, cleaned (FileName::clean). */
		public readonly string $name,
		/** Shown in the browser (redrawn pictures, audio, video, thumbnails, Q13 B); everything else is downloaded. */
		public readonly bool $inline,
		/** "..." quoted, from the stored file's SHA-256: the same bytes, the same tag. */
		public readonly string $etag,
		/** The project the file is in now, for the address check (a moved item takes its files). */
		public readonly int $projectId,
	)
		{
		}
	}
