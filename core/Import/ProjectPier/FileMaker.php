<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Files\CheckedUpload;
use Bfm\Core\Files\FileIntake;
use Bfm\Core\Files\FileKindRules;
use Bfm\Core\Files\FileKindStore;
use Bfm\Core\Files\FileSaver;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Files\UploadRefused;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsStore;
use PDO;

/**
 * ProjectPier's files through the site's own upload checks (E1 Part 6,
 * Q11 A): every revision is checked as any upload is (FileIntake's steps 3
 * to 11: empty, the largest file, the account's file kinds, the content
 * against its kind, pictures redrawn, phone videos' places blanked, the site
 * total, a virus scan when one is set up), then stored under a random name
 * as an upload is.
 *
 *   judge()   for the plan (--check and --import alike): '' when the site
 *             would take the revision, else the refusal in the site's own
 *             words. Nothing is kept
 *   check()   for --import: the checked copy, waiting to be stored
 *   store()   moves its files in (FileIntake::store) and writes their
 *             stored_files rows, inside the caller's transaction (one a
 *             project). FileSaver will not save inside someone else's
 *             transaction, since a later failure there would leave files
 *             on disk that no row points at; here the importer takes that
 *             duty itself: every file moved in for the project is listed,
 *             and undo() deletes them when the project rolls back
 *   kept() / undo()  the project committed / rolled back
 *
 * The largest file is the account's setting alone (files.max_mb): PHP's own
 * upload limits are for uploads through a page, and the command line's
 * php.ini may hold others. Built for one account; never on Deps.
 */
final class FileMaker
	{
	private ?FileIntake $intake = null;

	/** @var list<string> storage names moved in for the project being made */
	private array $moved = [];

	public function __construct(
		private readonly PDO $pdo,
		private readonly TenantContext $tenant,
		private readonly FileStorage $storage,
		private readonly FilesConfig $config,
		private readonly Settings $settings,
		private readonly string $appUrl,
		)
		{
		}

	/**
	 * The site's own file folder, scanner and settings (config.php through
	 * services.php), with the importer's connection, so every row is in the
	 * importer's transaction.
	 */
	public static function open(PDO $pdo, TenantContext $tenant): self
		{
		$basePath = dirname(__DIR__, 3);
		$config   = bfm_config();
		$c        = new Container();
		((require $basePath . '/core/services.php')($config))($c);

		return new self(
			$pdo,
			$tenant,
			$c->get(FileStorage::class),
			$c->get(FilesConfig::class),
			new Settings(new SettingsStore($pdo, $tenant), $c->get(\Bfm\Core\Error\Logger::class)),
			(string) ($config['app']['url'] ?? ''),
			);
		}

	/** open() with a tenant of its own, bound to $accountId (the self-tests; the plan alone). */
	public static function forAccount(PDO $pdo, int $accountId): self
		{
		$tenant = new TenantContext();
		$tenant->bind($accountId);

		return self::open($pdo, $tenant);
		}

	/** The site's web address (config.php), for links to imported files. '' when it is not an http(s) address. */
	public function appUrl(): string
		{
		return preg_match('~\Ahttps?://[^/\s]~i', $this->appUrl) === 1 ? rtrim($this->appUrl, '/') : '';
		}

	public function storage(): FileStorage
		{
		return $this->storage;
		}

	/** The largest file this account takes, in bytes (its setting). */
	public function maxBytes(): int
		{
		return max(0, $this->settings->int('files.max_mb')) * 1048576;
		}

	/**
	 * '' when the site would take these bytes under this name, else why not.
	 * Throws only when the bytes cannot be read at all.
	 */
	public function judge(Source $src, string $repositoryId, string $name): string
		{
		try
			{
			$this->intake()->discard($this->check($src, $repositoryId, $name)[0]);

			return '';
			}
		catch (UploadRefused $e)
			{
			return $e->getMessage();
			}
		}

	/**
	 * The revision's bytes checked as an upload (FileIntake::checkLocal),
	 * with the SHA-256 of the bytes as ProjectPier holds them (32 raw bytes):
	 * the stored copy's for a file kept as it came, the original's beside a
	 * redrawn picture.
	 *
	 * @return array{0: CheckedUpload, 1: string}
	 * @throws UploadRefused
	 */
	public function check(Source $src, string $repositoryId, string $name): array
		{
		$bytes = $src->content($repositoryId);

		if ($bytes === null)
			{
			throw new \RuntimeException('the content of ' . $repositoryId . ' is not there any more');
			}

		$work = $this->storage->newWorkDir();

		try
			{
			$path = $work . DIRECTORY_SEPARATOR . 'source';

			if (file_put_contents($path, $bytes) !== strlen($bytes))
				{
				throw new \RuntimeException('Cannot write ' . $repositoryId . ' into a work folder.');
				}

			$sha = hash('sha256', $bytes, true);
			unset($bytes);

			return [$this->intake()->checkLocal($path, $name), $sha];
			}
		finally
			{
			$this->storage->removeWorkDir($work);
			}
		}

	/**
	 * The checked copy moved in and its stored_files rows written (inside the
	 * caller's transaction). What is moved is remembered for undo().
	 *
	 * @return array{main:int, original:?int, thumb:?int} stored_files ids
	 */
	public function store(CheckedUpload $c): array
		{
		$account = $this->tenant->accountId();
		$blobs   = $this->intake()->store($c, $account);
		$stored  = new StoredFileStore($this->pdo, $this->tenant);
		$ids     = ['main' => 0, 'original' => null, 'thumb' => null];

		foreach ($blobs as $role => $b)
			{
			if ($b !== null)
				{
				$this->moved[] = $b['name'];
				$ids[$role]    = $stored->add($b['name'], $b['size'], $b['sha256']);
				}
			}

		return $ids;
		}

	/** Throws when the account's files are over its total (the import's last check, under the account's lock). */
	public function checkTotal(): void
		{
		$total = $this->settings->int('files.site_total_mb') * 1048576;

		if ($total > 0)
			{
			$used = (new StoredFileStore($this->pdo, $this->tenant))->lockedTotal();

			if ($used > $total)
				{
				throw new \RuntimeException('the files would take more than the space this site allows for files (' . $used . ' bytes of ' . $total . ')');
				}
			}
		}

	/** The project's transaction committed: its files stay. */
	public function kept(): void
		{
		$this->moved = [];
		}

	/** The project's transaction rolled back: the files moved in for it are deleted. */
	public function undo(): int
		{
		$n = 0;

		foreach ($this->moved as $name)
			{
			if ($this->storage->delete($this->tenant->accountId(), $name))
				{
				$n++;
				}
			}

		$this->moved = [];

		return $n;
		}

	private function intake(): FileIntake
		{
		if ($this->intake !== null)
			{
			return $this->intake;
			}

		$rules = new FileKindRules((new FileKindStore($this->pdo, $this->tenant))->rows());
		$total = $this->settings->int('files.site_total_mb') * 1048576;
		$space = null;

		if ($total > 0)
			{
			$space = fn (int $bytes): string => FileSaver::spaceRefusal($bytes, (new StoredFileStore($this->pdo, $this->tenant))->total(), $total);
			}

		return $this->intake = new FileIntake($rules, $this->storage, $this->config->scanner(), $this->maxBytes(), $space);
		}
	}
