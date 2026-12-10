<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\StoredFileStore;

/**
 * This account's logo (M3 Part 6b, Q8 A): which stored file it is, and
 * what pages need to show it. Chosen on Access > Look (LookService).
 *
 * Kept as the account setting 'look.logo' (SettingsStore, no migration, as
 * 6a's look.theme), one line of five fields:
 *
 *   "<stored file id> <png|jpeg|webp> <width> <height> <version>"
 *
 * version: the first 16 hex characters of the file's SHA-256. The logo's
 * address carries it (/look/logo/<version>), so a new logo has a new
 * address and the old one can be kept by browsers for a year.
 *
 * The picture itself is a stored file like any upload (C4 §2: random name,
 * outside the public folder, a stored_files row, counted in the site's
 * total). No file version points at it, so the sweep, the purgers and
 * file-check ask referencedSql() too: a stored file this setting names is
 * in use. A value that does not read (edited by hand) means no logo; it
 * never breaks a page.
 *
 * Machinery: holds the settings store; never on Deps.
 */
final class SiteLogo
	{
	public const KEY = 'look.logo';

	/** The kinds a logo may be, by their kinds.php check name. */
	public const KINDS = ['png' => 'image/png', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];

	private const VALUE = '/\A([1-9]\d{0,18}) (png|jpeg|webp) ([1-9]\d{0,4}) ([1-9]\d{0,4}) ([0-9a-f]{16})\z/';

	/** @var array{id:int, kind:string, width:int, height:int, version:string}|false|null */
	private array|false|null $current = null;

	public function __construct(
		private readonly SettingsStore $store,
		private readonly TenantContext $tenant,
		private readonly StoredFileStore $stored,
		private readonly FileStorage $storage,
	)
		{
		}

	/**
	 * The SQL that is true when the stored file $alias.id is this account's
	 * logo. For NOT EXISTS (...) OR-ed beside "a version points at it":
	 *
	 *   ... AND NOT EXISTS (versions) AND NOT ( <this> )
	 *
	 * $alias is a table alias or {T}, never anything from outside.
	 */
	public static function referencedSql(string $alias): string
		{
		if (preg_match('/\A(?:[a-z_][a-z0-9_]*|\{T\})\z/', $alias) !== 1)
			{
			throw new \InvalidArgumentException('Not a table alias.');
			}

		// Compared as numbers: settings' text column and a number cast to
		// text can carry different collations, which MariaDB refuses to
		// compare (found 12-01 on L830). The value's first field is written
		// only by value(), digits with no leading zero.
		return 'EXISTS (SELECT 1 FROM settings lg WHERE lg.account_id = ' . $alias . '.account_id'
			. " AND lg.setting_key = '" . self::KEY . "'"
			. " AND CAST(SUBSTRING_INDEX(lg.setting_value, ' ', 1) AS UNSIGNED) = " . $alias . '.id)';
		}

	/**
	 * A stored value read into its fields, or null when it does not read.
	 *
	 * @return array{id:int, kind:string, width:int, height:int, version:string}|null
	 */
	public static function parse(?string $value): ?array
		{
		if ($value === null || preg_match(self::VALUE, $value, $m) !== 1)
			{
			return null;
			}

		return ['id' => (int) $m[1], 'kind' => $m[2], 'width' => (int) $m[3], 'height' => (int) $m[4], 'version' => $m[5]];
		}

	/** The value kept for a logo. */
	public static function value(int $id, string $kind, int $width, int $height, string $version): string
		{
		$v = $id . ' ' . $kind . ' ' . $width . ' ' . $height . ' ' . $version;

		if (self::parse($v) === null)
			{
			throw new \InvalidArgumentException('Not a logo: ' . $v);
			}

		return $v;
		}

	/**
	 * This account's logo, or null (none, or a value that does not read).
	 * Read once a request; forget() after a change.
	 *
	 * @return array{id:int, kind:string, width:int, height:int, version:string}|null
	 */
	public function current(): ?array
		{
		if ($this->current !== null)
			{
			return $this->current === false ? null : $this->current;
			}

		if (!$this->tenant->isBound())
			{
			return null;
			}

		$logo = self::parse($this->store->get(self::KEY));
		$this->current = $logo ?? false;

		return $logo;
		}

	public function forget(): void
		{
		$this->current = null;
		}

	/**
	 * What the layout prints: the address from the install's root (a page
	 * prints {{ $base }}/ before it) and the picture's size. Null when there
	 * is no logo or it cannot be read: a top bar must never break a page.
	 *
	 * @return array{src:string, width:int, height:int}|null
	 */
	public function forPage(): ?array
		{
		try
			{
			$logo = $this->current();
			}
		catch (\Throwable)
			{
			return null;
			}

		return $logo === null ? null : ['src' => 'look/logo/' . $logo['version'], 'width' => $logo['width'], 'height' => $logo['height']];
		}

	/**
	 * The picture to send for /look/logo/<version>: only this account's
	 * logo, only at its current address. Null otherwise (a 404).
	 *
	 * @return array{path:string, type:string, size:int, version:string, ending:string}|null
	 */
	public function file(string $version): ?array
		{
		$logo = $this->current();

		if ($logo === null || !hash_equals($logo['version'], $version))
			{
			return null;
			}

		$row = $this->stored->find($logo['id']);

		if ($row === null || !str_starts_with(bin2hex($row['sha256']), $logo['version']))
			{
			return null;
			}

		$path = $this->storage->path($this->tenant->accountId(), $row['name']);

		if (!is_file($path))
			{
			return null;
			}

		return [
			'path'    => $path,
			'type'    => self::KINDS[$logo['kind']],
			'size'    => (int) filesize($path),
			'version' => $logo['version'],
			'ending'  => $logo['kind'] === 'jpeg' ? 'jpg' : $logo['kind'],
			];
		}
	}
