<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

/**
 * Settings the rules refuse, all at once (C8 Logins and General tabs): the
 * message for the top of the page and one per field, so the page can mark
 * each box. Nothing was saved. A missing permission is not this: that is a
 * 403 (Forbidden).
 */
final class SettingsRefused extends \RuntimeException
	{
	/**
	 * @param array<string,string> $fields field key => what is wrong with it
	 */
	public function __construct(string $message, public readonly array $fields = [])
		{
		parent::__construct($message);
		}
	}
