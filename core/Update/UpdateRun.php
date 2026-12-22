<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\ReadError;
use Bfm\Core\Files\Read\ZipReader;

/**
 * One update, from closing the site to opening it again (UPD Part 4;
 * UPD-Q4 A). Run from updating/engine/, a copy of itself made when the update
 * began (UpdateStarter), so neither the files it replaces nor a faulty new
 * version can change what it does.
 *
 *   updating/            beside core/; while its run.php is there, the site is closed
 *     run.php, engine/   the copy
 *     journal.json       how far it is
 *     update.zip, new/   the new version
 *   storage/updates/<when>-<from>-to-<to>-<hex>/
 *     db/                the database's backup
 *     files/             every file that was replaced or removed, as it was
 *     plan.json          which those are, and which files are new
 *
 * The steps:
 *   wait      pages already being made are let finish
 *   download  the zip; its size and SHA-256 are the signed notice's
 *   unpack    into updating/new/; every file is in core/files.json with its
 *             SHA-256, nothing else is there, and every PHP file parses here
 *   database  the backup
 *   keep      the files that will change, copied
 *   swap      the new files moved in, one by one
 *   migrate   the new version brings the database up to date
 *   trial     the new version must load and draw its login page
 *   finish    the site opens
 * and when a step from swap on fails:
 *   backfiles the old files back, the new ones away
 *   backdata  the database put back, if migrate had begun
 *   finish
 *
 * Before swap nothing of the site has changed: a failure only opens it again.
 *
 * PUTTING A KEPT BACKUP BACK (Part 5), when an Owner asks for it: wait,
 * database (the site as it is now, in a backup folder of its own), then
 * backfiles and backdata from the backup named in the journal's `undo`,
 * then finish. Once backfiles has begun there is only one way, and it is
 * tried for as long as it takes.
 *
 * CUT OFF ANYWHERE. Each step is kept in the journal before and after, can be
 * done twice with the same result, and is tried again at the next request,
 * for a quarter of the time (a host may allow less than was asked); five
 * times cut off at the same place counts as failed. migrate and trial are tried once:
 * they run the new version's own code, and one that dies in them has failed.
 * Going back is tried for as long as it takes.
 */
final class UpdateRun
	{
	public const FORMAT = 1;

	/** A backup's name under storage/updates/: when, from, to. */
	public const BACKUP = '/\A(\d{8}-\d{6})-(\d{1,4}\.\d{1,4}\.\d{1,4})-to-(\d{1,4}\.\d{1,4}\.\d{1,4})-[0-9a-f]{12}\z/';

	/** The order a page shows them in. */
	public const STEPS = ['wait', 'download', 'unpack', 'database', 'keep', 'swap', 'migrate', 'trial', 'finish'];
	public const BACK  = ['backfiles', 'backdata'];

	/** The same, when a kept backup is put back. */
	public const UNDO  = ['wait', 'database', 'backfiles', 'backdata', 'finish'];

	/** The new version's own code runs in these: each has a request to itself, and one try. */
	private const ALONE = ['migrate', 'trial'];
	private const TRIES = 5;

	/** Moved in last, in this order: until the very end a request meets the old front door, which knows about updating/. */
	private const LAST = ['core/files.json', 'core/version.php', 'core/bootstrap.php', 'public/index.php'];

	private const MAX_FILE = 67108864;

	/** @var array<string,mixed> */
	private array $j = [];

	/** The step could not go on yet: tried again at the next request, its tries kept. */
	private bool $again = false;

	/**
	 * @param \Closure():\PDO         $db      a connection to the site's database
	 * @param \Closure(string):void   $migrate brings the database up to the version now in the folder given
	 * @param \Closure(string):void   $trial   throws unless that version works
	 * @param \Closure(int):void|null $sleep   a test's
	 */
	public function __construct(
		private readonly string $base,
		private readonly WebReader $web,
		private readonly \Closure $db,
		private readonly \Closure $migrate,
		private readonly \Closure $trial,
		private readonly ?\Closure $sleep = null,
	)
		{
		}

	public static function folder(string $base): string
		{
		return $base . '/updating';
		}

	/** @return array<string,mixed>|null the journal, or null when it cannot be read */
	public static function journal(string $base): ?array
		{
		$j = json_decode((string) @file_get_contents(self::folder($base) . '/journal.json'), true);

		return is_array($j) && ($j['format'] ?? null) === self::FORMAT && is_string($j['phase'] ?? null) ? $j : null;
		}

	/**
	 * Goes on for about $seconds. Returns the journal as it then is ('phase'
	 * is 'done' once the site is open), or null when another request is at it.
	 *
	 * @return array<string,mixed>|null
	 */
	public function step(int $seconds = 15): ?array
		{
		$lock = @fopen(self::folder($this->base) . '/lock', 'c');

		if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB))
			{
			return null;
			}

		try
			{
			$j = self::journal($this->base);

			if ($j === null)
				{
				throw new UpdateRefused('The update\'s own record cannot be read.');
				}

			$this->j = $j;
			$until   = microtime(true) + $seconds / 4 ** (int) $j['tries'];
			$first   = true;

			while ($this->j['phase'] !== 'done')
				{
				$alone = in_array($this->j['phase'], self::ALONE, true);

				if ($alone && !$first)
					{
					break;
					}

				if (!$this->one($until) || $alone || microtime(true) >= $until)
					{
					break;
					}

				$first = false;
				}

			return $this->j;
			}
		finally
			{
			flock($lock, LOCK_UN);
			fclose($lock);

			if (($this->j['phase'] ?? '') === 'done')
				{
				UpdateFiles::clear(self::folder($this->base));
				}
			}
		}

	/** One go at the step it is in. False when it failed and is worth a pause. */
	private function one(float $until): bool
		{
		$phase = $this->j['phase'];
		$back  = in_array($phase, self::BACK, true) || $phase === 'finish';
		$most  = in_array($phase, self::ALONE, true) ? 1 : self::TRIES;

		if (!$back && $this->j['tries'] >= $most)
			{
			$this->failed($phase === 'migrate' || $phase === 'trial'
				? 'The new version stopped with an error while it was being ' . ($phase === 'migrate' ? 'set up' : 'tried') . '.'
				: 'It was cut off ' . self::TRIES . ' times at the same place.');

			return true;
			}

		$this->j['tries']++;
		$this->save();

		try
			{
			$got = match ($phase)
				{
				'wait'      => $this->wait(),
				'download'  => $this->download(),
				'unpack'    => $this->unpack($until),
				'database'  => $this->database($until),
				'keep'      => $this->keep($until),
				'swap'      => $this->swap($until),
				'migrate'   => $this->migrate(),
				'trial'     => $this->trial(),
				'backfiles' => $this->backFiles($until),
				'backdata'  => $this->backData($until),
				'finish'    => $this->finish(),
				default     => throw new UpdateRefused('The update lost its place.'),
				};
			[$next, $n] = $got;
			}
		catch (\Throwable $e)
			{
			$why = $this->plain($e);

			if ($back)
				{
				// Nothing further to fall back on: kept, shown, and tried again.
				$this->j['trouble'] = $why;
				$this->j['last']    = time();
				$this->save();

				return false;
				}

			$this->failed($why);

			return true;
			}

		if ($this->again)
			{
			$this->again        = false;
			$this->j['last']    = time();
			$this->j['trouble'] = 'Waiting for work begun before the site closed.';
			$this->save();

			return false;
			}

		$this->j['phase']   = $next;
		$this->j['n']       = $n;
		$this->j['part']    = isset($got[2]) ? self::part(...$got[2]) : null;
		$this->j['tries']   = 0;
		$this->j['last']    = time();
		$this->j['trouble'] = null;

		if ($next !== 'done')
			{
			$this->save();
			}

		return true;
		}

	/** How far a step is, in hundredths, for the page that shows it; never 100 while it is not done. */
	private static function part(int $done, int $of): int
		{
		return min(99, intdiv(100 * $done, max(1, $of)));
		}

	private function failed(string $why): void
		{
		$this->j['problem'] ??= $why;
		$this->j['stopped'] ??= $this->j['phase'];
		$this->j['phase']     = in_array($this->j['phase'], ['swap', 'migrate', 'trial'], true) ? 'backfiles' : 'finish';
		$this->j['n']         = 0;
		$this->j['part']      = null;
		$this->j['tries']     = 0;
		$this->j['last']      = time();
		$this->save();
		}

	// ---------------------------------------------------------------- forward

	/** @return array{0:string,1:int} */
	private function wait(): array
		{
		$this->sleep === null ? sleep(5) : ($this->sleep)(5);

		// A background sweep begun from the server's own cron holds this lock; no new one begins while the site is closed.
		$pdo = ($this->db)();

		// Not had in 20 seconds: a sweep still runs. Tried again at the next request; at the fifth, the update does not go on
		// and the site opens as it was (Part 8c, finding 10).
		if ((int) $pdo->query("SELECT GET_LOCK(CONCAT('bfm_cron_', LEFT(SHA1(DATABASE()), 24)), 20)")->fetchColumn() !== 1)
			{
			if ($this->j['tries'] >= self::TRIES)
				{
				throw new UpdateRefused('Work the site began before it closed was still running after two minutes. Try again in a while.');
				}

			$this->again = true;

			return ['wait', 0];
			}

		$pdo->query("SELECT RELEASE_LOCK(CONCAT('bfm_cron_', LEFT(SHA1(DATABASE()), 24)))")->fetchColumn();

		return [$this->j['undo'] === null ? 'download' : 'database', 0];
		}

	/** @return array{0:string,1:int} */
	private function download(): array
		{
		$path = self::folder($this->base) . '/update.zip';
		$zip  = $this->j['zip'];

		if (!$this->isZip($path, $zip))
			{
			$this->web->save($zip['address'], $path, (int) $zip['bytes'], 60);

			if (!$this->isZip($path, $zip))
				{
				@unlink($path);

				throw new UpdateRefused('What was downloaded is not the new version as its maker signed it.');
				}
			}

		return ['unpack', 0];
		}

	private function isZip(string $path, array $zip): bool
		{
		clearstatcache(true, $path);

		return is_file($path) && filesize($path) === $zip['bytes'] && hash_file('sha256', $path) === $zip['sha256'];
		}

	/** @return array{0:string,1:int,2?:?array{0:int,1:int}} the third, while it is not done: how many, of how many */
	private function unpack(float $until): array
		{
		$new = self::folder($this->base) . '/new';
		$top = 'bluefusionmetrics-' . $this->j['to'] . '/';

		try
			{
			$zip  = ZipReader::open(ByteSource::file(self::folder($this->base) . '/update.zip', 4 * self::MAX_FILE));
			$list = $zip->find($top . ShippedFiles::PATH);

			if ($list === null)
				{
				throw new UpdateRefused('The new version does not hold its list of files.');
				}

			$text  = $zip->read($list, ShippedFiles::MAX_BYTES);
			$files = ShippedFiles::read($text);

			if ($files->version !== $this->j['to'])
				{
				throw new UpdateRefused("The new version's list of files is for {$files->version}, not {$this->j['to']}.");
				}

			$n = $this->j['n'];

			if ($n === 0)
				{
				UpdateFiles::clear($new);
				UpdateFiles::folder($new);
				}

			$entries = $zip->entries();
			$there   = 0;

			foreach ($entries as $i => $e)
				{
				$rel = str_starts_with($e->name, $top) ? substr($e->name, strlen($top)) : null;

				if ($rel === null)
					{
					throw new UpdateRefused('The new version holds something outside its own place.');
					}

				if ($e->isFolder || $rel === ShippedFiles::PATH)
					{
					continue;
					}

				$sha = $files->files[$rel] ?? null;

				if ($sha === null)
					{
					throw new UpdateRefused('The new version holds a file that is not in its list: ' . basename($rel) . '.');
					}

				$there++;

				if ($i < $n)
					{
					continue;
					}

				$bytes = $zip->read($e, self::MAX_FILE);

				if (hash('sha256', $bytes) !== $sha)
					{
					throw new UpdateRefused('A file of the new version is not the one in its list: ' . basename($rel) . '.');
					}

				if (str_ends_with($rel, '.php'))
					{
					$this->parses($rel, $bytes);
					}

				UpdateFiles::folder(dirname($new . '/' . $rel));

				if (@file_put_contents($new . '/' . $rel, $bytes) !== strlen($bytes))
					{
					throw new UpdateRefused('The new version could not be unpacked: the disk is full, or the space this site may use is.');
					}

				if (microtime(true) >= $until)
					{
					return ['unpack', $i + 1, [$i + 1, count($entries)]];
					}
				}

			if ($there !== count($files->files))
				{
				throw new UpdateRefused('The new version does not hold every file in its list.');
				}

			foreach (self::LAST as $must)
				{
				if ($must !== ShippedFiles::PATH && !isset($files->files[$must]))
					{
					throw new UpdateRefused("The new version has no {$must}.");
					}
				}

			UpdateFiles::write($new . '/' . ShippedFiles::PATH, $text);
			}
		catch (ReadError $e)
			{
			throw new UpdateRefused('The new version could not be unpacked: ' . $e->getMessage());
			}

		return ['database', 0];
		}

	private function parses(string $rel, string $code): void
		{
		try
			{
			token_get_all($code, TOKEN_PARSE);
			}
		catch (\ParseError $e)
			{
			throw new UpdateRefused('This server\'s PHP (' . PHP_VERSION . ') cannot read a file of the new version: ' . basename($rel) . ", line {$e->getLine()}.");
			}
		}

	/** @return array{0:string,1:int,2?:?array{0:int,1:int}} the third, while it is not done: how many, of how many */
	private function database(float $until): array
		{
		$dir = $this->backup('db');
		$b   = new DatabaseBackup(($this->db)(), $dir);

		if (!is_file($dir . '/' . DatabaseBackup::STATE))
			{
			$b->begin($this->j['from']);
			}

		if (!$b->step(max(1, (int) ($until - microtime(true)))))
			{
			$at = $b->progress();

			return ['database', $this->j['n'] + 1, [$at['tables'], $at['of']]];
			}

		if ($this->j['undo'] === null)
			{
			return ['keep', 0];
			}

		// The whole of the backup it goes back to, before anything is changed: from the next step on there is no other way.
		foreach ($this->plan()['replaced'] + $this->plan()['removed'] as $rel => $sha)
			{
			if (!is_file($this->source('files/' . $rel)) || hash_file('sha256', $this->source('files/' . $rel)) !== $sha)
				{
				throw new UpdateRefused('The backup is missing a file, or holds a damaged one: ' . basename($rel) . '. Nothing was changed.');
				}
			}

		(new DatabaseRestore(($this->db)(), $this->source('db')))->check();
		$this->j['swapped']  = true;
		$this->j['migrated'] = true;

		return ['backfiles', 0];
		}

	/** @return array{0:string,1:int,2?:?array{0:int,1:int}} the third, while it is not done: how many, of how many */
	private function keep(float $until): array
		{
		$plan = $this->plan();
		$todo = $plan['replaced'] + $plan['removed'];
		$i    = 0;

		foreach ($todo as $rel => $sha)
			{
			if ($i++ < $this->j['n'])
				{
				continue;
				}

			UpdateFiles::copy($this->base . '/' . $rel, $this->backup('files/' . $rel), $sha);

			if (microtime(true) >= $until && $i < count($todo))
				{
				return ['keep', $i, [$i, count($todo)]];
				}
			}

		return ['swap', 0];
		}

	/**
	 * What changes: worked out once, before the first file moves, and kept.
	 *
	 * @return array{replaced:array<string,string>, removed:array<string,string>, added:array<string,string>} path => SHA-256: of the old file, the old file, the new file
	 */
	private function plan(): array
		{
		$path = $this->source('plan.json');

		if (is_file($path))
			{
			$text = (string) file_get_contents($path);
			$p    = json_decode($text, true);

			if (!is_array($p) || !is_array($p['replaced'] ?? null) || !is_array($p['removed'] ?? null) || !is_array($p['added'] ?? null))
				{
				throw new UpdateRefused('The update\'s plan cannot be read.');
				}

			// Kept beside the backup, where the site can write: held to what it was when this run first read it, and every line
			// to a place in the site that an update may change (UPD Part 8c, finding 1).
			$sha = hash('sha256', $text);

			if (($this->j['plan'] ?? null) === null)
				{
				$this->j['plan'] = $sha;
				$this->save();
				}
			elseif (!hash_equals($this->j['plan'], $sha))
				{
				throw new UpdateRefused('The update\'s plan was changed while it ran, so it is not followed.');
				}

			foreach (['replaced', 'removed', 'added'] as $part)
				{
				foreach ($p[$part] as $rel => $sha)
					{
					if (!is_string($sha) || preg_match('/\A[0-9a-f]{64}\z/', $sha) !== 1)
						{
						throw new UpdateRefused('The update\'s plan cannot be read.');
						}

					$this->place((string) $rel);
					}
				}

			return $p;
			}

		$new  = ShippedFiles::ofSite(self::folder($this->base) . '/new') ?? throw new UpdateRefused('The new version does not hold its list of files.');
		$old  = ShippedFiles::ofSite($this->base) ?? throw new UpdateRefused('This site has no list of its own files.');
		$p    = ['replaced' => [], 'removed' => [], 'added' => []];
		$list = $new->files + [ShippedFiles::PATH => (string) hash_file('sha256', self::folder($this->base) . '/new/' . ShippedFiles::PATH)];
		ksort($list, SORT_STRING);
		$oldCase = array_change_key_case($old->files, CASE_LOWER);
		$newCase = array_change_key_case($list, CASE_LOWER);

		foreach ($list as $rel => $sha)
			{
			$here = $this->place((string) $rel);

			if (is_file($here))
				{
				$is = (string) hash_file('sha256', $here);

				if ($is !== $sha)
					{
					// A file the site never shipped, where the new version puts one of its own (a theme the Owner added under a
					// name a release now uses): not replaced unasked (Part 8c, finding 12). On a host that ignores letter case,
					// the file this version shipped as another case is the same file.
					if ($rel !== ShippedFiles::PATH && !isset($oldCase[strtolower((string) $rel)]))
						{
						throw new UpdateRefused('The new version brings a file this site already has, which BlueFusionMetrics did not put there: '
							. $rel . '. Move it somewhere else, then install again.');
						}

					$p['replaced'][$rel] = $is;
					}
				}
			elseif (!isset($old->files[$rel]) || self::needed($rel))
				{
				$p['added'][$rel] = $sha;
				}
			// else: the Owner took it away (the installer, the extras), and it stays away
			}

		foreach ($old->droppedBy($new) as $rel)
			{
			// Renamed by letter case only: on a host that ignores case it is the new file itself, which must stay (finding 7).
			if (isset($newCase[strtolower($rel)]) && is_file($this->base . '/' . array_search($newCase[strtolower($rel)], $list, true)))
				{
				continue;
				}

			if (is_file($this->place($rel)))
				{
				$p['removed'][$rel] = (string) hash_file('sha256', $this->base . '/' . $rel);
				}
			}

		$text = json_encode($p, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		UpdateFiles::write($path, $text, 0600);
		$this->j['plan'] = hash('sha256', $text);
		$this->save();

		return $p;
		}

	/**
	 * The full path of a place an update may change, or an UpdateRefused: a plain path (ShippedFiles::isSafe), and not in a
	 * part of the site an update never touches (Part 8c, finding 1). Links are not looked for: an update never runs as root
	 * (Q1 A), so one is a place the site's own user could reach anyway, and some hosts link storage elsewhere on purpose.
	 */
	private function place(string $rel): string
		{
		// The site's own parts: only a release's guard files there (.htaccess) and config's sample.
		$mine = str_starts_with($rel, 'updating/')
			|| (preg_match('~\A(?:config|storage|modules|public/modules)/~', $rel) === 1 && !str_ends_with($rel, '/.htaccess') && $rel !== 'config/config.sample.php');

		if (!ShippedFiles::isSafe($rel) || $mine)
			{
			throw new UpdateRefused('The update names a place it may not change: ' . mb_substr($rel, 0, 100) . '.');
			}

		return $this->base . '/' . $rel;
		}

	private static function needed(string $rel): bool
		{
		return preg_match('~\A(?:core|help|themes|public/themes|bin)/|\Apublic/(?:index\.php|\.htaccess)\z~', $rel) === 1;
		}

	/** @return array{0:string,1:int,2?:?array{0:int,1:int}} the third, while it is not done: how many, of how many */
	private function swap(float $until): array
		{
		$plan = $this->plan();

		if (!$this->j['swapped'])
			{
			$this->j['swapped'] = true;        // begun: from here a failure goes back
			$this->save();
			}

		$in   = array_keys($plan['replaced'] + $plan['added']);
		$in   = array_merge(array_diff($in, self::LAST), array_values(array_intersect(self::LAST, $in)));
		$new  = self::folder($this->base) . '/new/';

		foreach ($in as $i => $rel)
			{
			if ($i < $this->j['n'])
				{
				continue;
				}

			// Not there: it was moved just before a cut-off.
			if (is_file($new . $rel))
				{
				UpdateFiles::move($new . $rel, $this->base . '/' . $rel);
				}

			if (microtime(true) >= $until)
				{
				return ['swap', $i + 1, [$i + 1, count($in)]];
				}
			}

		foreach (array_keys($plan['removed']) as $rel)
			{
			UpdateFiles::remove($this->base . '/' . $rel);
			}

		$this->reset();

		return ['migrate', 0];
		}

	/** @return array{0:string,1:int} */
	private function migrate(): array
		{
		$this->j['migrated'] = true;        // begun: from here going back includes the database
		$this->save();
		($this->migrate)($this->base);

		return ['trial', 0];
		}

	/** @return array{0:string,1:int} */
	private function trial(): array
		{
		($this->trial)($this->base);

		return ['finish', 0];
		}

	// ---------------------------------------------------------------- back

	/** @return array{0:string,1:int,2?:?array{0:int,1:int}} the third, while it is not done: how many, of how many */
	private function backFiles(float $until): array
		{
		$plan = $this->plan();
		$put  = $plan['replaced'] + $plan['removed'];
		// The front door first: every later request comes through it.
		$all  = array_merge(array_intersect(array_reverse(self::LAST), array_keys($put)), array_diff(array_keys($put), self::LAST));

		foreach (array_values($all) as $i => $rel)
			{
			if ($i < $this->j['n'])
				{
				continue;
				}

			$here = $this->base . '/' . $rel;

			if (!is_file($here) || hash_file('sha256', $here) !== $put[$rel])
				{
				UpdateFiles::copy($this->source('files/' . $rel), $here, $put[$rel]);
				}

			if (microtime(true) >= $until)
				{
				return ['backfiles', $i + 1, [$i + 1, count($all)]];
				}
			}

		foreach ($plan['added'] as $rel => $sha)
			{
			$here = $this->base . '/' . $rel;

			if (is_file($here) && hash_file('sha256', $here) === $sha)
				{
				UpdateFiles::remove($here);
				}

			// A part the new version made is left empty by that; one that holds anything else stays.
			for ($d = dirname($rel); $d !== '.' && @rmdir($this->base . '/' . $d); $d = dirname($d))
				{
				}
			}

		$this->reset();

		return [($this->j['migrated'] ?? false) ? 'backdata' : 'finish', 0];
		}

	/** @return array{0:string,1:int,2?:?array{0:int,1:int}} the third, while it is not done: how many, of how many */
	private function backData(float $until): array
		{
		$pdo = ($this->db)();
		$r   = new DatabaseRestore($pdo, $this->source('db'), $this->j['undo'] === null ? $this->newTables() : OurTables::CORE);

		if (!$r->step(max(1, (int) ($until - microtime(true)))))
			{
			$at = $r->progress();

			return ['backdata', $this->j['n'] + 1, $at === null ? null : [$at['done'], $at['of']]];
			}

		// Going back an Owner asked for puts back the logins of the day of the backup: a login ended since, or a person's
		// removed, would work again. So every login ends, and the tokens waiting in mail (UPD Part 8c, finding 9; Q2 A).
		// Cut off here, the step is tried again whole: the restore runs again from its start, then this.
		if ($this->j['undo'] !== null)
			{
			foreach (['sessions', 'passkey_challenges', 'email_tokens', 'reset_requests'] as $t)
				{
				if ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}'")->fetchColumn() === 1)
					{
					$pdo->exec("DELETE FROM `{$t}`");
					}
				}
			}

		return ['finish', 0];
		}

	/** The newer version's own table names, read from its file as text: its code is never run to go back. @return list<string> */
	private function newTables(): array
		{
		$zip  = ZipReader::open(ByteSource::file(self::folder($this->base) . '/update.zip', 4 * self::MAX_FILE));
		$e    = $zip->find('bluefusionmetrics-' . $this->j['to'] . '/core/Update/OurTables.php');
		$text = $e === null ? '' : $zip->read($e);

		return preg_match('/const CORE = \[(.*?)\]/s', $text, $m) === 1 && preg_match_all("/'([a-z][a-z0-9_]{0,63})'/", $m[1], $all) > 0 ? $all[1] : [];
		}

	// ---------------------------------------------------------------- the end

	/** @return array{0:string,1:int} */
	private function finish(): array
		{
		$ok = $this->j['problem'] === null;
		UpdateFiles::write($this->base . '/storage/updates/last.json', json_encode([
			'from'    => $this->j['from'],
			'to'      => $this->j['to'],
			'ok'      => $ok,
			'undo'    => $this->j['undo'] !== null,
			'auto'    => ($this->j['auto'] ?? false) === true,        // Part 6: the nightly job tells the Owners
			'problem' => $this->j['problem'],
			'begun'   => $this->j['begun'],
			'ended'   => time(),
			'backup'  => $this->j['swapped'] ? $this->j['backup'] : null,
			], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n", 0600);

		if (!$ok && !$this->j['swapped'])
			{
			UpdateFiles::clear($this->backup(''));        // nothing was changed: the half backup is of no use
			}

		$this->prune();
		UpdateFiles::remove(self::folder($this->base) . '/run.php');        // the site is open

		return ['done', 0];
		}

	/** The last two backups stay (UPD-Q4 A). */
	private function prune(): void
		{
		$all = array_values(array_filter(glob($this->base . '/storage/updates/*', GLOB_ONLYDIR) ?: [],
			static fn (string $d): bool => preg_match(self::BACKUP, basename($d)) === 1));
		sort($all, SORT_STRING);

		foreach (array_slice($all, 0, -2) as $d)
			{
			UpdateFiles::clear($d);
			}
		}

	/** Where going back reads from: the backup an Owner asked for, or this update's own. */
	private function source(string $part): string
		{
		return $this->j['undo'] === null ? $this->backup($part) : $this->base . '/storage/updates/' . $this->j['undo'] . '/' . $part;
		}

	private function backup(string $part): string
		{
		return $this->base . '/storage/updates/' . $this->j['backup'] . ($part === '' ? '' : '/' . $part);
		}

	private function save(): void
		{
		UpdateFiles::write(self::folder($this->base) . '/journal.json', json_encode($this->j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n", 0600);
		}

	private function reset(): void
		{
		clearstatcache();

		if (function_exists('opcache_reset'))
			{
			@opcache_reset();
			}
		}

	/** An error's words without the server's own paths. */
	private function plain(\Throwable $e): string
		{
		$text = str_replace([$this->base, str_replace('/', '\\', $this->base)], '', $e->getMessage());

		return $e instanceof UpdateRefused || $e instanceof BackupFailed ? $text : 'An error stopped it: ' . mb_substr($text, 0, 500);
		}
	}
