<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * What FileKindRules::judge() decided about one file name (C4 §3, §4
 * step 5): accepted as a kind, with how it is sent and checked, or
 * refused, with the reason in plain words.
 */
final class KindVerdict
	{
	private function __construct(
		public readonly bool $accepted,
		/** The ending judged, lower case; '' when the name has none. */
		public readonly string $ending,
		/** 'starting' or 'added'; '' when refused. */
		public readonly string $source,
		/** Content-Type sent; '' when refused. */
		public readonly string $type,
		/** 'picture', 'audio', 'video' or 'download'; '' when refused. */
		public readonly string $show,
		/** The content check to run (kinds.php); '' when refused. */
		public readonly string $check,
		/** HEIC: the stored file is the original (§7). */
		public readonly bool $originalsOnly,
		/** Plain words for the uploader; '' when accepted. */
		public readonly string $refusal,
		/** Refused by the refuse list: never accepted, by name or anywhere in a ZIP. */
		public readonly bool $never = false,
	)
		{
		}

	public static function accept(string $ending, string $source, string $type, string $show, string $check, bool $originalsOnly = false): self
		{
		return new self(true, $ending, $source, $type, $show, $check, $originalsOnly, '');
		}

	public static function refuse(string $ending, string $refusal, bool $never = false): self
		{
		return new self(false, $ending, '', '', '', '', false, $refusal, $never);
		}
	}
