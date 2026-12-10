<?php
declare(strict_types=1);

namespace Bfm\Core\Log;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\TenantRepository;
use PDO;

/**
 * activity_log: every change, with who made it (B3 Q19 rule; plan section 8).
 *
 * Who made it is never the caller's to say:
 *   - a logged-in request: the session's user, and the person they are
 *     acting for, if any (P-3 A);
 *   - bin tools, the installer, migrations: a fixed label, via withLabel();
 *   - a public link (password reset, contact undo): recordAs() names the
 *     user the link belongs to, since no one is logged in;
 *   - a module's reaction in BFM Cron (M1 Part 11 step 21d, P11-Q2 A):
 *     automatic() records the module's label and, as "for", the person
 *     whose event it reacted to ("The osh module, automatically, for Anna").
 * A change with none of these is a coding error and throws, rather than
 * saving a record that says "nobody".
 *
 * Callers write inside Transaction::run() together with the change itself,
 * so neither is ever saved without the other.
 *
 * details holds the before and after values that changed, as JSON. Keys that
 * look like credentials are refused outright: a password, hash, token or
 * secret never reaches this table, even by mistake.
 *
 * Nothing here updates or deletes a row. How long rows are kept (C5 Q14)
 * is Log\LogRetention's job, the only code that removes one; a check in
 * bin/c5-selftest.php fails on a DELETE or UPDATE of this table anywhere
 * else.
 *
 * C5 (plan section 7): every work action passes the thing's name at that
 * moment ($name, kept in target_name), so the feed can name a thing after
 * it is gone. And an entry whose target is the actor's own account is
 * recorded without "for": Pat changing her own password while acting for
 * Anna is Pat's change, not "Pat, for Anna".
 *
 * Machinery: services hold it; it is never on Deps.
 */
final class ActivityLog extends TenantRepository
	{
	/**
	 * A details key that looks like a credential, refused outright. Public since
	 * M1 Part 10 step 19b: ModuleSave leaves such a module column out of its
	 * line rather than have the line refused.
	 */
	public const FORBIDDEN_KEY = '/pass|hash|token|secret|csrf|credential/i';

	/**
	 * Every target_type core itself writes (record(), recordAs(), and the raw
	 * INSERTs of the cleanup job, the scans, retention, the installer and the
	 * migrations), as read from the code on 2026-10-29. A module row's entry
	 * is recorded as `<id>_<table>` (M1 Part 10, finding 5), and ModuleCheck
	 * refuses a module table whose kind would be one of these, so the Site
	 * log can never mistake a module's row for one of core's things.
	 */
	public const CORE_TYPES = [
		'account', 'comment', 'discussion', 'file', 'file_kind', 'folder', 'item', 'log', 'login_name', 'mail', 'module',
		'passkey', 'project', 'role', 'setting', 'site', 'stored_file', 'tag', 'user',
		];

	public function __construct(
		PDO $pdo,
		TenantContext $tenant,
		private readonly ?SessionContext $session,
		private readonly ?string $label = null,
		private readonly ?int $labelFor = null,
	)
		{
		parent::__construct($pdo, $tenant);
		}

	protected function table(): string
		{
		return 'activity_log';
		}

	/**
	 * The same log, recording as a tool instead of a person
	 * ('bin/set-role.php', 'install').
	 */
	public function withLabel(string $label): self
		{
		if (preg_match('/\A[A-Za-z0-9 ._\/-]{1,50}\z/', $label) !== 1)
			{
			throw new \InvalidArgumentException('An actor label is 1-50 plain characters.');
			}

		return new self($this->pdo, $this->tenant, null, $label);
		}

	/**
	 * The same log, recording a module's automatic work for one person (M1
	 * Part 11 step 21d, P11-Q2 A): the tool label ('module osh') as the actor,
	 * the person as "for". Nobody typed it, so no user is the actor.
	 */
	public function automatic(string $label, int $forUserId): self
		{
		if ($forUserId < 1)
			{
			throw new \InvalidArgumentException('Automatic work is recorded for a person.');
			}

		return new self($this->pdo, $this->tenant, null, $this->withLabel($label)->label, $forUserId);
		}

	/**
	 * Records one change by whoever is making this request.
	 *
	 * @param array<string,mixed> $details
	 * @param ?string $name the thing's name now (C5): required in practice
	 *                      for work actions, checked by bin/c5-selftest.php
	 */
	public function record(
		string $action,
		string $targetType,
		?int $targetId,
		?int $projectId = null,
		array $details = [],
		?string $name = null,
	): void
		{
		[$actor, $for, $label] = $this->actor();

		if (self::isOwnAccount($actor, $targetType, $targetId))
			{
			$for = null;
			}

		$this->write($actor, $for, $label, $action, $targetType, $targetId, $projectId, $details, $name);
		}

	/**
	 * The "for" fix (C5 section 7): a change to the actor's own account is
	 * the actor's, never made for someone else.
	 */
	public static function isOwnAccount(?int $actor, string $targetType, ?int $targetId): bool
		{
		return $actor !== null && $targetType === 'user' && $targetId === $actor;
		}

	/**
	 * Records a change made through a public link, where the link's owner is
	 * the actor (nobody is logged in); and the ProjectPier import's lines,
	 * where the account's first Owner acts (E1 Part 3, Q3 A). $name as in
	 * record().
	 *
	 * @param array<string,mixed> $details
	 */
	public function recordAs(
		int $actorUserId,
		string $action,
		string $targetType,
		?int $targetId,
		?int $projectId = null,
		array $details = [],
		?string $name = null,
	): void
		{
		$this->write($actorUserId, null, null, $action, $targetType, $targetId, $projectId, $details, $name);
		}

	/**
	 * The latest entries about one thing, newest first (the "why" page, tests).
	 *
	 * @return list<array{id:int, actor:?int, for:?int, label:?string, action:string, targetType:string, targetId:?int, projectId:?int, details:array<string,mixed>, at:string}>
	 */
	public function forTarget(string $targetType, int $targetId, int $limit = 50): array
		{
		return $this->rows(
			$this->scoped(
				'SELECT * FROM {T} WHERE {SCOPE} AND target_type = :ttype AND target_id = :tid'
				. ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)),
				['ttype' => $targetType, 'tid' => $targetId],
			)->fetchAll()
		);
		}

	/**
	 * The latest entries for one project, newest first.
	 *
	 * @return list<array{id:int, actor:?int, for:?int, label:?string, action:string, targetType:string, targetId:?int, projectId:?int, details:array<string,mixed>, at:string}>
	 */
	public function forProject(int $projectId, int $limit = 50): array
		{
		return $this->rows(
			$this->scoped(
				'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :pid ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)),
				['pid' => $projectId],
			)->fetchAll()
		);
		}

	/**
	 * Entries after a given id, oldest first (self-tests count exactly what
	 * one call wrote).
	 *
	 * @return list<array{id:int, actor:?int, for:?int, label:?string, action:string, targetType:string, targetId:?int, projectId:?int, details:array<string,mixed>, at:string}>
	 */
	public function since(int $afterId): array
		{
		return $this->rows(
			$this->scoped('SELECT * FROM {T} WHERE {SCOPE} AND id > :after ORDER BY id', ['after' => $afterId])->fetchAll()
		);
		}

	public function lastId(): int
		{
		return (int) $this->scoped('SELECT COALESCE(MAX(id), 0) FROM {T} WHERE {SCOPE}')->fetchColumn();
		}

	/** The id of the latest entry of one action by one person, or 0. */
	public function latestIdOf(string $action, int $actorUserId): int
		{
		return (int) $this->scoped(
			'SELECT COALESCE(MAX(id), 0) FROM {T} WHERE {SCOPE} AND action = :act AND actor_user_id = :actor',
			['act' => $action, 'actor' => $actorUserId],
		)->fetchColumn();
		}

	/**
	 * True when an entry of this action, by this person, for this person,
	 * on this project exists after $afterId (so a thing is recorded once per
	 * stretch, not on every page view).
	 */
	public function existsSince(int $afterId, string $action, int $actorUserId, ?int $forUserId, ?int $projectId): bool
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND id > :after AND action = :act AND actor_user_id = :actor'
			. ' AND for_user_id <=> :fid AND project_id <=> :pid',
			['after' => $afterId, 'act' => $action, 'actor' => $actorUserId, 'fid' => $forUserId, 'pid' => $projectId],
		)->fetchColumn() > 0;
		}

	// ------------------------------------------------------------ internal

	/** @return array{0:?int, 1:?int, 2:?string} actor, for, label */
	private function actor(): array
		{
		if ($this->label !== null)
			{
			return [null, $this->labelFor, $this->label];
			}

		if ($this->session !== null && $this->session->isResolved())
			{
			$user = $this->session->user();

			if ($user !== null)
				{
				return [$user->id, $this->session->record()?->actingForUserId, null];
				}
			}

		throw new \LogicException(
			'A change is being made with nobody to record it against: not logged in, no tool label, not recordAs().'
		);
		}

	/** @param array<string,mixed> $details */
	private function write(
		?int $actor,
		?int $for,
		?string $label,
		string $action,
		string $targetType,
		?int $targetId,
		?int $projectId,
		array $details,
		?string $name,
	): void
		{
		if (preg_match('/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/', $action) !== 1 || strlen($action) > 100)
			{
			throw new \InvalidArgumentException("Log action \"{$action}\" is not of the form thing.verb.");
			}

		if (preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $targetType) !== 1)
			{
			throw new \InvalidArgumentException("Log target type \"{$targetType}\" must be a plain slug, never a class name.");
			}

		self::guardDetails($details);

		$json = $details === []
			? null
			: json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

		$this->insertScoped([
			'actor_user_id' => $actor,
			'for_user_id'   => $for,
			'actor_label'   => $label,
			'action'        => $action,
			'target_type'   => $targetType,
			'target_id'     => $targetId,
			'target_name'   => self::cleanName($name),
			'project_id'    => $projectId,
			'details'       => $json,
			'created_at'    => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
		]);
		}

	/** At most 250 characters, one line; empty is no name. */
	private static function cleanName(?string $name): ?string
		{
		if ($name === null)
			{
			return null;
			}

		$name = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $name));

		return $name === '' ? null : mb_substr($name, 0, 250, 'UTF-8');
		}

	/** @param array<mixed> $details */
	private static function guardDetails(array $details): void
		{
		foreach ($details as $key => $value)
			{
			if (is_string($key) && preg_match(self::FORBIDDEN_KEY, $key) === 1)
				{
				throw new \LogicException("Log details may not carry \"{$key}\": credentials never go in the log.");
				}

			if (is_array($value))
				{
				self::guardDetails($value);
				}
			elseif (is_object($value))
				{
				throw new \LogicException('Log details hold plain values and arrays only.');
				}
			}
		}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @return list<array{id:int, actor:?int, for:?int, label:?string, action:string, targetType:string, targetId:?int, projectId:?int, details:array<string,mixed>, at:string}>
	 */
	private function rows(array $rows): array
		{
		$out = [];

		foreach ($rows as $r)
			{
			$details = $r['details'] === null ? [] : json_decode((string) $r['details'], true);

			$out[] = [
				'id'         => (int) $r['id'],
				'actor'      => $r['actor_user_id'] === null ? null : (int) $r['actor_user_id'],
				'for'        => $r['for_user_id'] === null ? null : (int) $r['for_user_id'],
				'label'      => $r['actor_label'] === null ? null : (string) $r['actor_label'],
				'action'     => (string) $r['action'],
				'targetType' => (string) $r['target_type'],
				'targetId'   => $r['target_id'] === null ? null : (int) $r['target_id'],
				'name'       => isset($r['target_name']) ? (string) $r['target_name'] : null,
				'projectId'  => $r['project_id'] === null ? null : (int) $r['project_id'],
				'details'    => is_array($details) ? $details : [],
				'at'         => (string) $r['created_at'],
			];
			}

		return $out;
		}
	}
