<?php
declare(strict_types=1);

namespace Bfm\Core\Cli;

use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Comments\CommentStore;
use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Comments\MentionStore;
use Bfm\Core\Comments\SeenStore;
use Bfm\Core\Comments\VersionStore;
use Bfm\Core\Container;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Discussions\DiscussionStore;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Items\AssigneeStore;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Projects\ProjectStatusStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Projects\ProjectVisitStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsService;
use Bfm\Core\Settings\SettingsStore;

/**
 * What every B3 bin tool needs: the database, the account (from
 * --account=<slug>, or the only one), and the services built for a tool
 * (ToolAccess guard: trusted, logged under the tool's name).
 *
 * Command line only. The services it builds are never reachable from a page.
 */
final class ToolContext
	{
	private ?CommentService $comments = null;

	private ?DiscussionService $discussions = null;

	private ?CommentKinds $commentKinds = null;

	private ?\Bfm\Core\Files\FileService $files = null;

	private ?\Bfm\Core\People\PeopleService $people = null;

	private function __construct(
		public readonly \PDO $pdo,
		public readonly TenantContext $tenant,
		public readonly int $accountId,
		private readonly ToolAccess $access,
		private readonly Container $container,
		private ?PermissionEngine $engine = null,
	)
		{
		}

	/**
	 * @throws \RuntimeException with a plain message (the tool prints it and exits 2)
	 */
	public static function open(string $basePath, string $label, ?string $slug): self
		{
		if (PHP_SAPI !== 'cli')
			{
			throw new \LogicException('Tools run on the command line only.');
			}

		$access    = new ToolAccess($label);
		$container = new Container();
		((require $basePath . '/core/services.php')(bfm_config()))($container);
		$pdo = $container->get(\PDO::class);

		// Accounts are install-wide, so this lookup is not tenant-scoped.
		if ($slug !== null)
			{
			$stmt = $pdo->prepare('SELECT id FROM accounts WHERE slug = :s');
			$stmt->execute(['s' => $slug]);
			$id = $stmt->fetchColumn();

			if ($id === false)
				{
				throw new \RuntimeException("No account with slug \"{$slug}\".");
				}
			}
		else
			{
			$accounts = $pdo->query('SELECT id, slug FROM accounts ORDER BY id')->fetchAll();

			if (count($accounts) !== 1)
				{
				throw new \RuntimeException(count($accounts) === 0
					? 'There are no accounts. Run the installer first.'
					: "This install has several accounts; name one with --account=<slug>:\n  "
						. implode("\n  ", array_column($accounts, 'slug')));
				}

			$id = $accounts[0]['id'];
			}

		$tenant = new TenantContext();
		$tenant->bind((int) $id);

		return new self($pdo, $tenant, (int) $id, $access, $container);
		}

	public function engine(): PermissionEngine
		{
		return $this->engine ??= new PermissionEngine(
			$this->container->get(PermissionRegistry::class),
			new RoleStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			new ProjectStore($this->pdo, $this->tenant),
			new MembershipStore($this->pdo, $this->tenant),
			$this->container->get(\Bfm\Core\Error\Logger::class),
		);
		}

	public function roles(): RoleService
		{
		return new RoleService(
			$this->access,
			new RoleStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			new UserLinkStore($this->pdo, $this->tenant),
			$this->engine(),
			$this->container->get(PermissionRegistry::class),
			$this->log(),
			new Transaction($this->pdo),
			null,
		);
		}

	public function memberships(): MembershipService
		{
		return new MembershipService(
			$this->access,
			new MembershipStore($this->pdo, $this->tenant),
			new ProjectStore($this->pdo, $this->tenant),
			new RoleStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			$this->engine(),
			$this->log(),
			new Transaction($this->pdo),
			null,
		);
		}

	/**
	 * People, as a tool (C8 step 14): bin/add-user.php, set-password.php and
	 * set-contact.php make their changes through the same PeopleService the
	 * People pages use, so a tool and a page can never disagree. Trusted
	 * (ToolAccess: no Q7 rule), logged under the tool's name.
	 *
	 * Its mail and notices come from the container, whose tenant is bound
	 * here to this account (once).
	 */
	public function people(): \Bfm\Core\People\PeopleService
		{
		if ($this->people !== null)
			{
			return $this->people;
			}

		$c = $this->container;
		$t = $c->get(TenantContext::class);

		if (!$t->isBound())
			{
			$t->bind($this->accountId);
			}

		return $this->people = new \Bfm\Core\People\PeopleService(
			$this->access,
			new \Bfm\Core\People\PeopleStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			new RoleStore($this->pdo, $this->tenant),
			$c->get(\Bfm\Core\Auth\SessionStore::class),
			$this->engine(),
			$this->log(),
			new Transaction($this->pdo),
			new \Bfm\Core\Auth\PasswordPolicy(),
			(string) parse_url((string) (bfm_config()['app']['url'] ?? ''), PHP_URL_HOST),
			$this->roles(),
			$this->memberships(),
			new UserLinkStore($this->pdo, $this->tenant),
			$c->get(\Bfm\Core\Auth\CredentialStore::class),
			$c->get(\Bfm\Core\Auth\EmailTokens::class),
			$c->get(\Bfm\Core\Auth\ContactMail::class),
			$c->get(\Bfm\Core\Auth\ResetRequests::class),
			$c->get(\Bfm\Core\Auth\LoginThrottle::class),
			$c->get(\Bfm\Core\Auth\Passkey\PasskeyStore::class),
			$c->get(\Bfm\Core\Auth\SecurityNotices::class),
			new \Bfm\Core\Notify\NotificationStore($this->pdo, $this->tenant),
			$c->get(\Bfm\Core\Notify\NotifyKinds::class),
			$c->get(\Bfm\Core\Mail\Mailer::class),
			$c->get(\Bfm\Core\Auth\AuthConfig::class),
			$c->get(\Bfm\Core\Error\Logger::class),
			$this->logRetention(),
		);
		}

	/** Projects, as a tool (C1): create, bin, restore, purge. */
	public function projects(): ProjectService
		{
		return new ProjectService(
			$this->access,
			new ProjectStore($this->pdo, $this->tenant),
			new ProjectStatusStore($this->pdo, $this->tenant),
			new ProjectLevelStore($this->pdo, $this->tenant),
			new ItemStore($this->pdo, $this->tenant),
			new ProjectVisitStore($this->pdo, $this->tenant),
			new MembershipStore($this->pdo, $this->tenant),
			new RoleStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			$this->engine(),
			new ProjectPurger($this->pdo),
			$this->settingsReader(),
			$this->log(),
			new Transaction($this->pdo),
			null,
			new AssigneeStore($this->pdo, $this->tenant),
		);
		}

	/** Items, as a tool (C2): the item-bin tool's list, restore and purge. */
	public function items(): ItemService
		{
		return new ItemService(
			$this->access,
			new ItemStore($this->pdo, $this->tenant),
			new AssigneeStore($this->pdo, $this->tenant),
			new ProjectLevelStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			$this->engine(),
			new ItemPurger($this->pdo),
			$this->settingsReader(),
			$this->log(),
			new Transaction($this->pdo),
			null,
		);
		}

	/**
	 * Comments, as a tool (C3): the bin tools' lists and restores. Built
	 * with discussions(), as the two point at each other through
	 * CommentKinds.
	 */
	public function comments(): CommentService
		{
		if ($this->comments === null)
			{
			$this->buildComments();
			}

		return $this->comments;
		}

	/** Discussions, as a tool (C3): the discussion-bin tool's list, restore and purge. */
	public function discussions(): DiscussionService
		{
		if ($this->discussions === null)
			{
			$this->buildComments();
			}

		return $this->discussions;
		}

	private function buildComments(): void
		{
		$items  = $this->items();
		$dstore = new DiscussionStore($this->pdo, $this->tenant);
		$self   = $this;
		$kinds  = CommentKinds::core(
			static fn (int $id): CommentThing => $items->commentThing($id),
			static fn (int $id): CommentThing => $self->discussions()->commentThing($id),
			static function (int $id) use ($dstore): void
				{
				$dstore->touch($id);
				},
			// C4 step 16: comments on free-standing files, for file-bin.php.
			static fn (int $id): CommentThing => $self->files()->commentThing($id),
			);
		$this->commentKinds = $kinds;

		$this->comments = new CommentService(
			$this->access,
			$kinds,
			new CommentStore($this->pdo, $this->tenant),
			new MentionStore($this->pdo, $this->tenant),
			new VersionStore($this->pdo, $this->tenant),
			new SeenStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			new MembershipStore($this->pdo, $this->tenant),
			$this->engine(),
			$this->settingsReader(),
			$this->log(),
			new Transaction($this->pdo),
			);

		$this->discussions = new DiscussionService(
			$this->access,
			$dstore,
			$this->comments,
			new CommentStore($this->pdo, $this->tenant),
			new UserAccessStore($this->pdo, $this->tenant),
			$this->engine(),
			new CommentPurger($this->pdo),
			$this->settingsReader(),
			$this->log(),
			new Transaction($this->pdo),
			);
		}

	/** The folder uploads are kept in (C4), as config.php names it. */
	public function fileStorage(): \Bfm\Core\Files\FileStorage
		{
		return $this->container->get(\Bfm\Core\Files\FileStorage::class);
		}

	/**
	 * Files, as a tool (C4 step 16): the file-bin tool's list, restore and
	 * purge, and the bin tools' lists of binned files. Removing for good
	 * deletes the stored bytes after the commit, as the pages do.
	 */
	public function files(): \Bfm\Core\Files\FileService
		{
		if ($this->files !== null)
			{
			return $this->files;
			}

		$items    = $this->items();
		$comments = $this->comments();
		$tx       = new Transaction($this->pdo);
		$storage  = $this->fileStorage();
		$settings = $this->settingsReader();
		$kinds    = \Bfm\Core\Files\FileKinds::core(
			static fn (int $id): \Bfm\Core\Files\FileThing => $items->fileThing($id),
			static fn (int $id): \Bfm\Core\Files\FileThing => $comments->fileThing($id),
			);
		$saver    = new \Bfm\Core\Files\FileSaver(
			$storage,
			$this->container->get(\Bfm\Core\Files\FilesConfig::class),
			$settings,
			new \Bfm\Core\Files\FileKindStore($this->pdo, $this->tenant),
			new \Bfm\Core\Files\StoredFileStore($this->pdo, $this->tenant),
			new \Bfm\Core\Files\FileStore($this->pdo, $this->tenant),
			new \Bfm\Core\Files\FileVersionStore($this->pdo, $this->tenant),
			$tx,
			);

		return $this->files = new \Bfm\Core\Files\FileService(
			$this->access,
			$kinds,
			new \Bfm\Core\Files\FileStore($this->pdo, $this->tenant),
			new \Bfm\Core\Files\FileVersionStore($this->pdo, $this->tenant),
			new \Bfm\Core\Files\StoredFileStore($this->pdo, $this->tenant),
			new \Bfm\Core\Files\FolderStore($this->pdo, $this->tenant),
			$saver,
			$comments,
			$this->commentKinds,
			new UserAccessStore($this->pdo, $this->tenant),
			$this->engine(),
			$this->log(),
			new UserLinkStore($this->pdo, $this->tenant),
			$storage,
			$settings,
			$tx,
			new \Bfm\Core\Files\FilePurger($this->pdo, $storage, $tx),
			);
		}

	/** Site settings, as a tool. */
	public function settings(): SettingsService
		{
		return new SettingsService(
			$this->access,
			$this->settingsReader(),
			new SettingsStore($this->pdo, $this->tenant),
			$this->log(),
			new Transaction($this->pdo),
			$this->logRetention(),
			$this->tenant,
		);
		}

	/** One setting's value for this account, as Settings reads it. */
	public function setting(string $key): int
		{
		return $this->settingsReader()->int($key);
		}

	/** Removing old log entries (C5): bin/log-prune.php. */
	public function logRetention(): \Bfm\Core\Log\LogRetention
		{
		return $this->container->get(\Bfm\Core\Log\LogRetention::class);
		}

	private function settingsReader(): Settings
		{
		return new Settings(new SettingsStore($this->pdo, $this->tenant), $this->container->get(\Bfm\Core\Error\Logger::class));
		}

	/** The account's log, recording as this tool. */
	public function log(): ActivityLog
		{
		return (new ActivityLog($this->pdo, $this->tenant, null))->withLabel($this->access->label);
		}

	/** A user's id by login name in this account, or null. */
	public function userId(string $loginName): ?int
		{
		$stmt = $this->pdo->prepare('SELECT id FROM users WHERE account_id = :a AND login_name = :l');
		$stmt->execute(['a' => $this->accountId, 'l' => \Bfm\Core\Auth\LoginName::normalize($loginName)]);
		$id = $stmt->fetchColumn();

		return $id === false ? null : (int) $id;
		}

	/** A role or Limit id by its name within a scope, or null. */
	public function roleId(string $scope, string $name): ?int
		{
		$stmt = $this->pdo->prepare('SELECT id FROM roles WHERE account_id = :a AND scope = :s AND name = :n');
		$stmt->execute(['a' => $this->accountId, 's' => $scope, 'n' => $name]);
		$id = $stmt->fetchColumn();

		return $id === false ? null : (int) $id;
		}

	/**
	 * Splits argv into --name=value options and plain words. Unknown
	 * option names are refused by the caller.
	 *
	 * @param list<string> $argv
	 * @return array{0: array<string,string>, 1: list<string>}
	 */
	public static function args(array $argv): array
		{
		$opts  = [];
		$words = [];

		foreach (array_slice($argv, 1) as $arg)
			{
			if (preg_match('/\A--([a-z][a-z-]*)(?:=(.*))?\z/s', $arg, $m) === 1)
				{
				$opts[$m[1]] = $m[2] ?? '';
				}
			else
				{
				$words[] = $arg;
				}
			}

		return [$opts, $words];
		}
	}
