<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Conflict;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\TooManyRequests;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Settings\Settings;

/**
 * No-login links (C4-BUILDPLAN.md section 7, Q14 B, P-2 A; build step
 * 10). What pages get as Deps::fileLinks().
 *
 * Making, listing and withdrawing (logged-in pages):
 *   - only while files.links_on is 1; otherwise every page here is 404;
 *   - on a file the person may see (FileService::show(), 404 otherwise),
 *     holding "Change any file" in its project (Danny 2026-10-09, B: not
 *     "Upload files" on one's own, so a child cannot publish her work;
 *     a Contributor asks a Lead). The same rule lists a file's links and
 *     withdraws them. Acting for someone, their rights apply (Pat acting
 *     for Anna cannot). Archived: refused in plain words (rule 9; links
 *     stop anyway);
 *   - a link gives the version current when it was made (P-2 A), for
 *     1 to files.link_days days (the maker may choose fewer);
 *   - a photo kept as it was sent (HEIC, a picture too large to redraw)
 *     cannot be shared: it may carry where it was taken, and the
 *     originals rule never reaches someone without a login. A redrawn
 *     picture shares the redrawn copy, never its original;
 *   - the code: 32 letters and digits (about 190 bits), shown once, on
 *     the page that answers the form; only its SHA-256 is kept (as reset
 *     links, B2). The address is built from app.url, never the request.
 *   - one log row per change: file.link_made, file.link_withdrawn.
 *   - a file on a module row, or on a comment on one, is never shared by
 *     link (M1 Part 10b, P10b-Q12 A, Danny 2026-11-02): the links page
 *     offers no form and says why (MODULE_ROW), and make() refuses the
 *     same way. A module row is seen only through its page's permission,
 *     which nobody without a login holds. Links made before still list
 *     and can be withdrawn; open() answers them "gone".
 *
 * Opening (GET /f/{code}, nobody logged in), open():
 *   1. an address with too many wrong codes waits (FileLinkAttempts, the
 *      login lockout's numbers): 429, before the code is looked at;
 *   2. links switched off: 404 for every link at once;
 *   3. a code that matches no link: counted against the address, 404;
 *   4. withdrawn or expired: 404 (not counted: it was given out once);
 *   5. the file must still be standing, read from the rows themselves
 *      (there is no person to ask): not deleted; its project and every
 *      project above it neither in the bin nor archived; its item, or
 *      its comment and the comment's item or discussion, not in the bin;
 *      its folders not in the bin; the version still there and not a
 *      photo kept as sent. Otherwise 404;
 *   6. and its maker must still be able to see it and still hold "Change
 *      any file" there (PermissionEngine answers about anyone): removed
 *      from the project, given a role without it, or deactivated, and
 *      their links stop. Otherwise 404;
 *   7. a version still being virus-checked: 409, as for members.
 * Every 404 says the same words, so nothing tells a wrong code from a
 * withdrawn link.
 *
 * A use (counted, logged with the time and the address) is a request
 * that starts at the file's first byte; a video player's later requests
 * for parts further on are not counted again. Logged as "no-login link"
 * (ActivityLog::withLabel), not as the maker: nobody is logged in.
 */
final class FileLinkService
	{
	public const CODE_LENGTH  = 32;
	public const CODE_PATTERN = '/\A[A-Za-z0-9]{32}\z/';
	public const LOG_LABEL    = 'no-login link';

	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

	private const GONE = 'This link does not work. It may have expired or been withdrawn. Ask the person who sent it for a new one.';

	/** Why a file on a module row has no no-login link (P10b-Q12 A). */
	public const MODULE_ROW = 'Files on a module\'s rows can only be opened by people who can see the row, so this file cannot be shared by link.'; // word: core's words for P10b-Q12 A's sentence; moduleRowReason() prints it in the account's

	/** Why a photo kept as sent has none (step 10). */
	public const ORIGINAL_PHOTO = 'This photo is kept as it was sent and may carry the place it was taken, so it cannot be shared by link.';

	/** @var array<int,string>|null user id => display name, per request */
	private ?array $people = null;

	public function __construct(
		private readonly Permissions $guard,
		private readonly FileService $files,
		private readonly FileLinkStore $links,
		private readonly FileLinkAttempts $attempts,
		private readonly FileStore $fileStore,
		private readonly FileVersionStore $versions,
		private readonly StoredFileStore $stored,
		private readonly FolderStore $folders,
		private readonly FileKinds $kinds,
		private readonly CommentKinds $commentKinds,
		private readonly UserAccessStore $access,
		private readonly PermissionEngine $engine,
		private readonly Settings $settings,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly FileStorage $storage,
		private readonly string $appUrl,
	)
		{
		}

	/** files.links_on: links may be made and opened. */
	public function enabled(): bool
		{
		return $this->settings->int('files.links_on') === 1;
		}

	/** The longest a link may work (files.link_days). */
	public function maxDays(): int
		{
		return $this->settings->int('files.link_days');
		}

	// ======================================================= logged in

	/**
	 * A file's links page: the file (FileService::show()), its links newest
	 * first, and the longest a new one may work. 404 when links are off or
	 * the file is not the person's to see; 403 when they may not share it;
	 * FileRefused (plain words) when its project is archived.
	 *
	 * Each link: FileLinkStore's row plus version (its number), state
	 * ('live', 'withdrawn', 'expired'), createdByName, withdrawnByName.
	 * shareable false, with whyNot, for a photo kept as sent or a file on a
	 * module row (P10b-Q12 A).
	 *
	 * @return array{file:array<string,mixed>, links:list<array<string,mixed>>, maxDays:int, shareable:bool, whyNot:?string}
	 */
	public function forFile(int $fileId): array
		{
		$f       = $this->manageable($fileId);
		$numbers = array_column($this->versions->forFile($fileId), 'number', 'id');
		$rows    = [];

		foreach ($this->links->forFile($fileId) as $l)
			{
			$rows[] = $l + [
				'version'         => $numbers[$l['versionId']] ?? null,
				'state'           => $l['withdrawnAt'] !== null ? 'withdrawn' : ($l['live'] ? 'live' : 'expired'),
				'createdByName'   => (string) $this->personName($l['createdBy']),
				'withdrawnByName' => $this->personName($l['withdrawnBy']),
				];
			}

		$whyNot = self::whyNot($f);

		return ['file' => $f, 'links' => $rows, 'maxDays' => $this->maxDays(), 'shareable' => $whyNot === null, 'whyNot' => $whyNot];
		}

	/**
	 * Makes a link to the file's current version, working for $days days.
	 * Returns the address with the code in it: the only time the code
	 * exists outside the request. Refusals as forFile(); plus FileRefused
	 * for a photo kept as sent and for a number of days out of range
	 * (fields['days']).
	 *
	 * @return array{id:int, url:string, version:int, expiresAt:string}
	 */
	public function make(int $fileId, int $days): array
		{
		$f      = $this->manageable($fileId);
		$whyNot = self::whyNot($f);

		if ($whyNot !== null)
			{
			throw new FileRefused($whyNot);
			}

		$max = $this->maxDays();

		if ($days < 1 || $days > $max)
			{
			$msg = "A link can work for 1 to {$max} " . ($max === 1 ? 'day' : 'days') . '.';
			throw new FileRefused($msg, ['days' => $msg]);
			}

		$me   = $this->guard->projectSubjectId() ?? throw new \LogicException('A link needs a person to make it.');
		$code = self::newCode();

		$id = $this->transaction->run(function () use ($f, $fileId, $code, $me, $days): int
			{
			$id = $this->links->create($fileId, (int) $f['versionId'], hash('sha256', $code, true), $me, $days);

			$this->log->record('file.link_made', 'file', $fileId, (int) $f['on']['projectId'], [
				'link'    => $id,
				'name'    => (string) $f['name'],
				'version' => (int) $f['version'],
				'days'    => $days,
				]);

			return $id;
			});

		$l = $this->links->find($id) ?? throw new \LogicException("Link {$id} was not saved.");

		return ['id' => $id, 'url' => $this->url($code), 'version' => (int) $f['version'], 'expiresAt' => $l['expiresAt']];
		}

	/**
	 * Withdraws one of the file's links: it stops at once. 404 for a link
	 * of another file; FileRefused when it has already stopped.
	 */
	public function withdraw(int $fileId, int $linkId): void
		{
		$f = $this->manageable($fileId);
		$l = $this->links->find($linkId);

		if ($l === null || $l['fileId'] !== $fileId)
			{
			throw new NotFound();
			}

		if ($l['withdrawnAt'] !== null)
			{
			throw new FileRefused('That link was already withdrawn.');
			}

		if (!$l['live'])
			{
			throw new FileRefused('That link has already expired.');
			}

		$me = $this->guard->projectSubjectId();

		$this->transaction->run(function () use ($f, $fileId, $linkId, $me): void
			{
			if (!$this->links->withdraw($linkId, $me))
				{
				throw new FileRefused('That link was already withdrawn.');
				}

			$this->log->record('file.link_withdrawn', 'file', $fileId, (int) $f['on']['projectId'], [
				'link' => $linkId,
				'name' => (string) $f['name'],
				]);
			});
		}

	// =========================================================== public

	/**
	 * The file a code opens, checked (steps 1-7 above). $ip is the
	 * request's address; $countUse says whether this request is a use
	 * (it starts at the first byte, and is not HEAD).
	 *
	 * @throws TooManyRequests 429, the address waits
	 * @throws NotFound        404, the same words whatever the reason
	 * @throws Conflict        409, still being virus-checked
	 */
	public function open(string $code, string $ip, bool $countUse): FileSend
		{
		$wait = $this->attempts->lockedForSeconds($ip);

		if ($wait > 0)
			{
			$min = max(1, (int) ceil($wait / 60));

			throw new TooManyRequests(
				'Too many links that do not work were tried from your network. Try again in ' . $min . ' minute' . ($min === 1 ? '' : 's') . '.',
				$wait,
				);
			}

		if (!$this->enabled())
			{
			throw self::gone();
			}

		$link = preg_match(self::CODE_PATTERN, $code) === 1 ? $this->links->findByHash(hash('sha256', $code, true)) : null;

		if ($link === null)
			{
			$this->attempts->recordFailure($ip);
			throw self::gone();
			}

		if (!$link['live'])
			{
			throw self::gone();
			}

		[$f, $v] = $this->standing($link);

		if ($v['scanState'] === 'pending')
			{
			throw new Conflict('This file is still being checked for viruses. Try again in a few minutes.'); // word: a computer file
			}

		$send = $this->sendable($f, $v);

		if ($countUse)
			{
			$this->transaction->run(function () use ($link, $f, $v, $ip): void
				{
				// Expired or withdrawn a moment ago: not a use, and not sent.
				if (!$this->links->used($link['id']))
					{
					throw self::gone();
					}

				$this->log->withLabel(self::LOG_LABEL)->record('file.link_used', 'file', (int) $f['id'], (int) $f['projectId'], [
					'link'    => (int) $link['id'],
					'version' => (int) $v['number'],
					'ip'      => FileLinkAttempts::address($ip),
					]);
				});
			}

		return $send;
		}

	/** A new code: 32 letters and digits, each equally likely. */
	public static function newCode(): string
		{
		$out = '';

		while (strlen($out) < self::CODE_LENGTH)
			{
			foreach (str_split(random_bytes(48)) as $byte)
				{
				$n = ord($byte);

				// 248 = 62 * 4: bytes from 248 up are skipped, so no
				// character comes up more often than another.
				if ($n < 248)
					{
					$out .= self::ALPHABET[$n % 62];

					if (strlen($out) === self::CODE_LENGTH)
						{
						break;
						}
					}
				}
			}

		return $out;
		}

	// ========================================================== helpers

	/**
	 * The file, when links are on and the person may share it. 404, 403,
	 * or FileRefused (archived) otherwise.
	 *
	 * @return array<string,mixed> FileService::show()
	 */
	private function manageable(int $fileId): array
		{
		if (!$this->enabled())
			{
			throw new NotFound();
			}

		$f      = $this->files->show($fileId);
		$locked = $this->archivedReason((int) $f['on']['projectId']);

		if ($locked !== null)
			{
			throw new FileRefused($locked);
			}

		if (!$this->guard->can('file.any', (int) $f['on']['projectId']))
			{
			throw new Forbidden('Sharing this ' . bfm_label('file', false, true) . ' by link needs "Change any ' . bfm_label('file', false, true, 0) . '" in this ' . bfm_label('project', false, true) . '. Ask someone who has it.');
			}

		return $f;
		}

	/** Why links cannot be made here (the project or one above it archived), or null. */
	private function archivedReason(int $projectId): ?string
		{
		$tree = $this->engine->projects();
		$arch = ProjectTree::firstWith($tree, $projectId, 'archivedAt');

		if ($arch === null)
			{
			return null;
			}

		return $arch === $projectId
			? 'This ' . bfm_label('project', false, true) . ' is archived, so its ' . bfm_label('file', true, true) . ' cannot be shared by link and links made earlier do not work. Unarchive it to share ' . bfm_label('file', true, true) . ' again.'
			: 'This ' . bfm_label('project', false, true) . " is archived with \"{$tree[$arch]['name']}\", so its " . bfm_label('file', true, true) . ' cannot be shared by link and links made earlier do not work.';
		}

	/**
	 * Why this file cannot be shared by link, or null when it can: a file on
	 * a module row (P10b-Q12 A) or a photo kept as sent.
	 *
	 * @param array<string,mixed> $f FileService::show()
	 */
	private static function whyNot(array $f): ?string
		{
		if (self::onModuleRow((string) $f['on']['kind'], isset($f['on']['onKind']) ? (string) $f['on']['onKind'] : null))
			{
			return self::moduleRowReason();
			}

		return $f['show'] === 'original' ? self::ORIGINAL_PHOTO : null;
		}

	/** MODULE_ROW in the account's words (M1 Part 14 step 24f), as people read it. */
	public static function moduleRowReason(): string
		{
		return bfm_label('file', true) . ' on a module\'s rows can only be opened by people who can see the row, so this '
			. bfm_label('file', false, true) . ' cannot be shared by link.';
		}

	/**
	 * Whether a file hangs on a module row (its kind `<id>_<table>`), or on
	 * a comment on one (P10b-Q12 A). Read from the kind's name alone, as
	 * comments_module_kind() does: core's kinds (item, comment, discussion,
	 * file, the free-standing 'project') have no `_`, and a module's id has
	 * none, so every module kind has one. FileService's "Share link" asks the
	 * same.
	 */
	public static function onModuleRow(string $kind, ?string $onKind): bool
		{
		$row = static fn (?string $k): bool => $k !== null && preg_match('/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/', $k) === 1;

		return $row($kind) || ($kind === 'comment' && $row($onKind));
		}

	/**
	 * The file and version a live link gives, when both are still standing
	 * and its maker can still see the file (steps 5 and 6). 404 otherwise.
	 *
	 * @param array<string,mixed> $link
	 * @return array{0:array<string,mixed>, 1:array<string,mixed>} FileStore row, FileVersionStore row
	 */
	private function standing(array $link): array
		{
		$f = $this->fileStore->find((int) $link['fileId']);

		if ($f === null || $f['deletedAt'] !== null)
			{
			throw self::gone();
			}

		$v = $this->versions->find((int) $link['versionId']);

		if ($v === null || $v['fileId'] !== $f['id'] || FileVersionStore::isUntouchedOriginal($v))
			{
			throw self::gone();
			}

		$pid  = (int) $f['projectId'];
		$tree = $this->engine->projects();

		if (!isset($tree[$pid])
			|| ProjectTree::firstWith($tree, $pid, 'deletedAt') !== null
			|| ProjectTree::firstWith($tree, $pid, 'archivedAt') !== null)
			{
			throw self::gone();
			}

		// What the maker must still hold (step 6): sight of the file, and
		// the right to share it (Danny 2026-10-09, B).
		$view = ['project.view', 'file.view', 'file.any'];

		if ($f['kind'] === FileStore::FREE_STANDING)
			{
			if ($f['folderId'] !== null)
				{
				$trail = $this->folders->trail((int) $f['folderId']);

				if ($trail === [])
					{
					throw self::gone();
					}

				foreach ($trail as $folder)
					{
					if ($folder['deletedAt'] !== null)
						{
						throw self::gone();
						}
					}
				}
			}
		else
			{
			// P10b-Q12 A: never a file on a module row, whatever the
			// registry holds (a link made before the rule stays dead).
			if (self::onModuleRow((string) $f['kind'], null) || !$this->kinds->has($f['kind']))
				{
				throw self::gone();
				}

			$def   = $this->kinds->get($f['kind']);
			$thing = $this->fileStore->stateOf($def['table'], $def['link'], $def['column'], 'file_id', (int) $f['id'], $def['project']);

			if ($thing === null || $thing['deletedAt'] !== null || $thing['projectId'] !== $pid)
				{
				throw self::gone();
				}

			$view = array_merge($view, $def['view']);

			// A comment hangs on a thing of its own (an item, a
			// discussion); in the bin, its comments' files go with it.
			if ($def['table'] === 'comments')
				{
				$ck = $thing['kind'];

				if ($ck === null || self::onModuleRow('comment', (string) $ck) || !$this->commentKinds->has($ck))
					{
					throw self::gone();
					}

				$cdef = $this->commentKinds->get($ck);
				$on   = $this->fileStore->stateOf($cdef['table'], $cdef['link'], $cdef['column'], 'comment_id', $thing['id'], $cdef['project']);

				if ($on === null || $on['deletedAt'] !== null)
					{
					throw self::gone();
					}

				$view = array_merge($view, $cdef['view']);
				}
			}

		foreach (array_unique($view) as $permission)
			{
			if (!$this->engine->allows((int) $link['createdBy'], $permission, $pid))
				{
				throw self::gone();
				}
			}

		return [$f, $v];
		}

	/**
	 * The version's file as FileService sends it to members: the redrawn
	 * copy for a picture, shown in the page for pictures, audio and video
	 * (Q13 B), downloaded otherwise. A row with no file on disk is a fault
	 * (500, logged), as for members.
	 *
	 * @param array<string,mixed> $f
	 * @param array<string,mixed> $v
	 */
	private function sendable(array $f, array $v): FileSend
		{
		$s = $this->stored->find((int) $v['storedFileId']);

		if ($s === null)
			{
			throw new \RuntimeException("Stored file {$v['storedFileId']} has no row in this account."); // word: for developers
			}

		$path = $this->storage->path($this->stored->accountId(), $s['name']);

		if (!is_file($path))
			{
			throw new \RuntimeException("Stored file {$v['storedFileId']} ({$s['name']}) is missing from disk."); // word: for developers
			}

		$show = (string) (FileKindRules::data()['starting'][$v['ending']]['show'] ?? 'download');

		return new FileSend(
			path: $path,
			size: (int) filesize($path),
			type: (string) $v['contentType'],
			name: $f['currentVersionId'] === $v['id'] ? (string) $f['name'] : (string) $v['uploadedName'],
			inline: in_array($show, ['picture', 'audio', 'video'], true),
			etag: '"' . substr(bin2hex($s['sha256']), 0, 40) . '"',
			projectId: (int) $f['projectId'],
			);
		}

	private function url(string $code): string
		{
		return rtrim($this->appUrl, '/') . '/f/' . $code;
		}

	private function personName(?int $userId): ?string
		{
		if ($userId === null)
			{
			return null;
			}

		$this->people ??= array_column($this->access->everyone(), 'name', 'id');

		return $this->people[$userId] ?? ('#' . $userId);
		}

	private static function gone(): NotFound
		{
		return new NotFound(self::GONE);
		}
	}
