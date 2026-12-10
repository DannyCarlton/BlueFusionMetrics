<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Error\Logger;

/**
 * Faults while drawing, kept on the module's row (M1-BUILDPLAN.md section 6;
 * M1 Part 6 step 15, with correction 9 and P6-Q4 A). The one writer of
 * modules.draw_faults, draw_fault_text, draw_fault_first and
 * draw_fault_latest (migration 0017), and of the Faulty state a drawing
 * fault sets.
 *
 * ---------------------------------------------------------------------------
 * TWO KINDS (correction 9)
 * ---------------------------------------------------------------------------
 *   counted  a fault while a sheet was drawn: a query the host refused, a
 *            record of the wrong shape, a value the sheet could not print, a
 *            part or verb that threw. That one addition printed nothing; the
 *            module goes on being drawn. The count rises.
 *   sheet    a sheet of the module stopped reading (plugin.cbs, a page,
 *            install.cbs). The Modules page read every sheet before the
 *            module was ready and the files are unchanged since (the
 *            fingerprint), so the engine changed under them (a new engine
 *            copy-in). The module is set Faulty for the whole site, with the
 *            reason, and no page draws it for any account until an Owner
 *            presses "Check it again" on the Modules page (Accept, which reads
 *            every sheet again). Counted too.
 *
 * A fault in the site's own wiring (a template handing a point the wrong
 * records, an engine that will not start) belongs to no module and is not
 * kept here; ModulePoints logs it.
 *
 * Since M1 Part 11 step 21d, a reaction BFM Cron could not save (P11-Q4 A)
 * is counted here too, with its reason (ModuleReactionJob, which builds its
 * own object with no shutdown hook and flushes once per account); the
 * Modules page says "while drawing pages or running its reactions".
 *
 * ---------------------------------------------------------------------------
 * WRITTEN ONCE A REQUEST PER MODULE (P6-Q4 A)
 * ---------------------------------------------------------------------------
 * Faults are gathered while the page is drawn and written by flush(): one
 * UPDATE per module that had any, after the page has been sent (a shutdown
 * function, registered at the first fault), so a page with a fault costs no
 * database write while it is drawn. A write that fails is logged and never
 * reaches the reader. Each fault is in the site's error log as well
 * (ModulePoints logs it as it happens).
 *
 * A count belongs to the files it was drawn from: a row whose version is no
 * longer the one drawn (an update arrived meanwhile) is left alone.
 *
 * Cleared (count, text and times) by "Clear" on the Modules page, by Accept
 * and by an update (ModuleAdminService::saveRow, whenever a row becomes
 * ready): new or re-checked files start with no faults.
 */
final class ModuleFaults
	{
	/**
	 * How the reason starts when drawing set a module Faulty. The Modules
	 * page reads it to offer "Check it again" instead of "Try its tables
	 * again".
	 */
	public const DRAWN = 'While a page was being drawn: ';

	/** The longest text kept on the row (the error log has it whole). */
	public const MAX_TEXT = 2000;

	/** @var array<string,array{version:string,count:int,latest:string,sheet:?string}> */
	private array $pending = [];

	private bool $hooked = false;

	/**
	 * @param \Closure():\PDO $db asked for only when there is something to write
	 */
	public function __construct(
		private readonly \Closure $db,
		private readonly Logger $logger,
		private readonly bool $atShutdown = true,
	)
		{
		}

	/** A fault while one of the module's sheets was drawn. */
	public function counted(string $id, string $version, string $text): void
		{
		$entry = $this->entry($id, $version);

		$entry['count']++;
		$entry['latest'] = $text;

		$this->pending[$id] = $entry;
		$this->hook();
		}

	/** One of the module's sheets stopped reading: Faulty for the whole site (see the header). */
	public function sheet(string $id, string $version, string $text): void
		{
		$entry = $this->entry($id, $version);

		$entry['count']++;
		$entry['latest'] = $text;
		$entry['sheet']  = $entry['sheet'] ?? $text;

		$this->pending[$id] = $entry;
		$this->hook();
		}

	/**
	 * What this request has gathered and not yet written, by module id.
	 *
	 * @return array<string,array{version:string,count:int,latest:string,sheet:?string}>
	 */
	public function pending(): array
		{
		return $this->pending;
		}

	/**
	 * Writes what was gathered: one UPDATE per module. Never throws. Called
	 * at shutdown; a test calls it itself.
	 */
	public function flush(): void
		{
		$pending       = $this->pending;
		$this->pending = [];

		if ($pending === [])
			{
			return;
			}

		try
			{
			$pdo = ($this->db)();
			}
		catch (\Throwable $e)
			{
			$this->logger->logThrowable('warning', $e, 'Module faults were not counted on the Modules page (no database).');

			return;
			}

		foreach ($pending as $id => $entry)
			{
			try
				{
				self::write($pdo, (string) $id, $entry);
				}
			catch (\Throwable $e)
				{
				$this->logger->logThrowable('warning', $e, 'Module `' . $id . '`: its faults were not counted on the Modules page.');
				}
			}
		}

	/**
	 * Count, text and times back to none. For the Modules page's Clear
	 * (ModuleAdminService). True when the row had any.
	 */
	public static function clear(\PDO $pdo, string $id): bool
		{
		$s = $pdo->prepare(
			'UPDATE `modules` SET `draw_faults` = 0, `draw_fault_text` = NULL, `draw_fault_first` = NULL, `draw_fault_latest` = NULL'
			. ' WHERE `id` = :id AND (`draw_faults` > 0 OR `draw_fault_text` IS NOT NULL)'
		);
		$s->execute(['id' => $id]);

		return $s->rowCount() > 0;
		}

	/** The text as kept on the row: control characters out, at most MAX_TEXT characters. */
	public static function text(string $text): string
		{
		$text = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $text);

		return mb_strlen($text, 'UTF-8') > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT - 1, 'UTF-8') . '…' : $text;
		}

	// ----------------------------------------------------------- internals

	/**
	 * One module's UPDATE.
	 *
	 * MySQL applies a single-table UPDATE's assignments left to right, each
	 * seeing the ones before it. So `faults` is assigned BEFORE `state`: it
	 * reads the state as the row had it. A sheet fault marks only a row that
	 * is still ready (another request may have marked it already; an Owner
	 * may have accepted new files: the version condition).
	 *
	 * @param array{version:string,count:int,latest:string,sheet:?string} $entry
	 */
	private static function write(\PDO $pdo, string $id, array $entry): void
		{
		$sql = 'UPDATE `modules` SET'
			. ' `draw_faults` = LEAST(`draw_faults` + :n, 4294967295),'
			. ' `draw_fault_text` = :t,'
			. ' `draw_fault_first` = IFNULL(`draw_fault_first`, UTC_TIMESTAMP()),'
			. ' `draw_fault_latest` = UTC_TIMESTAMP()';
		$params = ['n' => $entry['count'], 't' => self::text($entry['latest']), 'id' => $id];

		if ($entry['sheet'] !== null)
			{
			$sql .= ', `faults` = IF(`state` = \'ready\', :f, `faults`), `state` = IF(`state` = \'ready\', \'faulty\', `state`)';
			$params['f'] = self::text(self::DRAWN . $entry['sheet'] . ' Nothing of this module is drawn for any account until'
				. ' it is checked again here.');
			}

		$sql .= ' WHERE `id` = :id';

		if ($entry['version'] !== '')
			{
			$sql .= ' AND `version` = :v';
			$params['v'] = $entry['version'];
			}

		$pdo->prepare($sql)->execute($params);
		}

	/** @return array{version:string,count:int,latest:string,sheet:?string} */
	private function entry(string $id, string $version): array
		{
		return $this->pending[$id] ?? ['version' => $version, 'count' => 0, 'latest' => '', 'sheet' => null];
		}

	private function hook(): void
		{
		if ($this->hooked || !$this->atShutdown)
			{
			return;
			}

		$this->hooked = true;
		register_shutdown_function(function (): void
			{
			$this->flush();
			});
		}
	}
