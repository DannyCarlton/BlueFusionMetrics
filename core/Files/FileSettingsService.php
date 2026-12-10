<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Files\Scan\ClamdScanner;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleRefused;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsService;

/**
 * The two Files settings pages (C4-BUILDPLAN.md section 9, build step 15):
 *
 *   Files       the four files.* settings, with what this server allows
 *               (PHP's upload limit, the largest picture it can redraw),
 *               the space in use, and the virus scanner's state with how
 *               many files wait for it.
 *   File kinds  starting kinds switched off or on; kinds added, with the
 *               serious warning and a second confirm for warning-list
 *               entries (F2, F2b); the refuse list shown, never reachable.
 *
 * What pages get as Deps::fileSettings(). Every method checks
 * settings.manage (site) before it reads or changes anything. Refusals are
 * FileRefused with plain words (and the form field they belong to).
 *
 * Logging: each saved setting is one 'setting.changed' row, written by
 * SettingsService as on the general Settings page; each kinds change is
 * one row ('file_kinds.switched', 'file_kind.added' with the warning that
 * was shown, 'file_kind.removed'), in the same transaction as the change.
 */
final class FileSettingsService
	{
	/** The settings the Files page holds, in page order. */
	public const KEYS = ['files.max_mb', 'files.site_total_mb', 'files.links_on', 'files.link_days'];

	public function __construct(
		private readonly Permissions $guard,
		private readonly SettingsService $settingsService,
		private readonly Settings $settings,
		private readonly FileKindStore $kinds,
		private readonly StoredFileStore $stored,
		private readonly FileVersionStore $versions,
		private readonly FilesConfig $config,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	// ============================================================== Files

	/**
	 * Everything the Files page shows. Asks the scanner (at most 3 seconds)
	 * when one is set up.
	 *
	 * @return array{
	 *   values: array<string,int>,
	 *   uploadsOff: bool,
	 *   phpMaxBytes: ?int, phpMaxWords: string, uploadMaxIni: string, postMaxIni: string,
	 *   phpCapMb: ?int, effectiveWords: string, phpCaps: bool,
	 *   usedBytes: int, usedWords: string, totalWords: string, overTotal: bool,
	 *   maxPixels: int, maxPixelsWords: string,
	 *   scanner: array{set:bool, address:string, ok:?bool, said:string},
	 *   pending: int
	 * }
	 */
	public function overview(): array
		{
		$this->guard->require('settings.manage');

		$values = [];

		foreach (self::KEYS as $key)
			{
			$values[$key] = $this->settings->int($key);
			}

		$phpMax  = FileLimits::phpMaxBytes();
		$noLimit = $phpMax === PHP_INT_MAX;
		$setting = $values['files.max_mb'] * 1048576;
		$used    = $this->stored->total();
		$total   = $values['files.site_total_mb'] * 1048576;
		$pixels  = FileLimits::maxPixels();

		return [
			'values'         => $values,
			'uploadsOff'     => $phpMax === 0,
			'phpMaxBytes'    => $noLimit ? null : $phpMax,
			'phpMaxWords'    => $noLimit ? 'no limit' : FileLimits::words(max(1, $phpMax)),
			'uploadMaxIni'   => (string) ini_get('upload_max_filesize'),
			'postMaxIni'     => (string) ini_get('post_max_size'),
			'phpCapMb'       => self::phpCapMb(),
			'effectiveWords' => FileLimits::words(max(1, FileLimits::maxBytes($values['files.max_mb']))),
			'phpCaps'        => !$noLimit && $phpMax > 0 && $phpMax < $setting,
			'usedBytes'      => $used,
			'usedWords'      => $used === 0 ? 'nothing yet' : FileLimits::words($used),
			'totalWords'     => $total === 0 ? 'no limit' : FileLimits::words($total),
			'overTotal'      => $total > 0 && $used >= $total,
			'maxPixels'      => $pixels,
			'maxPixelsWords' => self::pixelWords($pixels),
			'scanner'        => $this->scannerState(),
			'pending'        => $this->versions->pendingCount(),
			];
		}

	/**
	 * Saves the Files page. Every value is checked before any is saved, so
	 * a refusal saves nothing. A key not sent keeps its value.
	 *
	 * @param array<string,mixed> $posted setting key => what was typed
	 * @return list<string> the keys that changed
	 * @throws FileRefused naming each field that was refused
	 */
	public function save(array $posted): array
		{
		$this->guard->require('settings.manage');

		$values = [];
		$fields = [];

		foreach (self::KEYS as $key)
			{
			$raw = $posted[$key] ?? null;

			if (!is_string($raw))
				{
				continue;
				}

			$def = Settings::definition($key);
			$v   = Settings::check($key, $raw);

			if ($v === null)
				{
				$fields[$key] = "{$def[4]}: a whole number from {$def[1]} to {$def[2]}.";
				continue;
				}

			$cap = self::phpCapMb();

			if ($key === 'files.max_mb' && $cap !== null && $v > $cap)
				{
				$fields[$key] = "This server takes at most {$cap} MB in one upload (its upload_max_filesize and post_max_size), so the largest file can be at most {$cap} MB. Whoever runs the server can raise those two."; // word: a computer file
				continue;
				}

			$values[$key] = $v;
			}

		if ($fields !== [])
			{
			throw new FileRefused('Nothing was saved. ' . implode(' ', $fields), $fields);
			}

		$changed = [];

		foreach ($values as $key => $v)
			{
			try
				{
				if ($this->settingsService->set($key, (string) $v))
					{
					$changed[] = $key;
					}
				}
			catch (RoleRefused $e)
				{
				// Checked above with the same rule; kept so a change to the
				// rule cannot slip past as a 500.
				throw new FileRefused($e->getMessage(), [$key => $e->getMessage()]);
				}
			}

		return $changed;
		}

	/**
	 * The most whole megabytes PHP takes in one upload, or null when PHP
	 * sets no limit (or uploads are off: the page says so instead). Never
	 * below 1, the setting's own minimum.
	 */
	public static function phpCapMb(): ?int
		{
		$php = FileLimits::phpMaxBytes();

		if ($php === PHP_INT_MAX || $php === 0)
			{
			return null;
			}

		return max(1, intdiv($php, 1048576));
		}

	/** "about 11 megapixels (a 4000 x 2800 photo)". */
	public static function pixelWords(int $pixels): string
		{
		if ($pixels <= 0)
			{
			return 'none: this server has too little memory to redraw pictures';
			}

		$mp   = $pixels / 1000000;
		$w    = (int) (floor(sqrt($pixels * 4 / 3) / 100) * 100);
		$h    = $w > 0 ? (int) (floor($pixels / $w / 100) * 100) : 0;
		$size = $w > 0 && $h > 0 ? " (a {$w} x {$h} photo)" : '';

		return 'about ' . ($mp >= 10 ? (string) (int) round($mp) : rtrim(rtrim(number_format($mp, 1, '.', ''), '0'), '.')) . ' megapixels' . $size;
		}

	/** @return array{set:bool, address:string, ok:?bool, said:string} */
	private function scannerState(): array
		{
		if ($this->config->clamav === '')
			{
			return ['set' => false, 'address' => '', 'ok' => null, 'said' => ''];
			}

		$scanner = $this->config->scanner();
		$ping    = $scanner instanceof ClamdScanner ? $scanner->ping() : ['ok' => false, 'said' => 'Not a scanner this page can ask.'];

		return ['set' => true, 'address' => $this->config->clamav, 'ok' => $ping['ok'], 'said' => $ping['said']];
		}

	// ========================================================= File kinds

	/**
	 * Everything the File kinds page shows.
	 *
	 * @return array{
	 *   groups: list<array{title:string, kinds:list<array{ending:string, on:bool, offBy:string, offAt:string}>}>,
	 *   offCount: int,
	 *   added: list<array{key:string, label:string, reason:string, warning:bool, works:bool, by:string, at:string}>,
	 *   warning: list<array{label:string, reason:string, endings:list<string>, items:list<array{key:string, label:string, added:bool}>}>,
	 *   refusedEndings: list<string>,
	 *   refusedNames: list<string>
	 * }
	 */
	public function kinds(): array
		{
		$this->guard->require('settings.manage');

		$details = $this->kinds->details();
		$rows    = array_map(static fn (array $d): string => $d['state'], $details);
		$rules   = new FileKindRules($rows);
		$data    = FileKindRules::data();

		$groups   = [];
		$offCount = 0;

		foreach ($data['starting'] as $ending => $k)
			{
			$ending = (string) $ending;
			$on     = ($rows[$ending] ?? '') !== 'off';
			$offCount += $on ? 0 : 1;

			$groups[(string) $k['group']][] = [
				'ending' => $ending,
				'on'     => $on,
				'offBy'  => $on ? '' : $details[$ending]['by'],
				'offAt'  => $on ? '' : $details[$ending]['at'],
				];
			}

		$added = [];

		foreach ($details as $key => $d)
			{
			if ($d['state'] !== 'added')
				{
				continue;
				}

			$a = FileKindRules::addable((string) $key);

			$added[] = [
				'key'     => (string) $key,
				'label'   => $a['label'] !== '' ? $a['label'] : (string) $key,
				'reason'  => $a['state'] === 'warning' ? $a['reason'] : '',
				'warning' => $a['state'] === 'warning',
				// A row for a refused or starting ending (written by hand)
				// changes nothing; shown so it can be removed.
				'works'   => in_array($a['state'], ['warning', 'plain'], true) && $a['key'] === (string) $key,
				'by'      => $d['by'],
				'at'      => $d['at'],
				];
			}

		$warning = [];

		foreach ($data['warning'] as $entry)
			{
			$items = [];

			if (isset($entry['case']))
				{
				$case    = (string) $entry['case'];
				$items[] = [
					'key'   => FileKindRules::CASE_PREFIX . $case,
					'label' => (string) $entry['label'],
					'added' => $rules->caseAdded($case),
					];
				}
			else
				{
				foreach ($entry['endings'] as $e)
					{
					$items[] = ['key' => (string) $e, 'label' => '.' . $e, 'added' => ($rows[$e] ?? '') === 'added'];
					}
				}

			$warning[] = [
				'label'   => (string) $entry['label'],
				'reason'  => (string) $entry['reason'],
				'endings' => isset($entry['case']) ? array_map(static fn (string $e): string => '.' . $e, $entry['endings']) : [],
				'items'   => $items,
				];
			}

		$groupList = [];

		foreach ($groups as $title => $kinds)
			{
			$groupList[] = ['title' => $title, 'kinds' => $kinds];
			}

		return [
			'groups'         => $groupList,
			'offCount'       => $offCount,
			'added'          => $added,
			'warning'        => $warning,
			'refusedEndings' => array_map(static fn (string $e): string => '.' . $e, $data['refuse']['endings']),
			'refusedNames'   => $data['refuse']['names'],
			];
		}

	/**
	 * Starting kinds: those in $on are accepted, every other starting kind
	 * is switched off. Endings that are not starting kinds are ignored.
	 * Files already uploaded are not touched.
	 *
	 * @param list<mixed> $on
	 * @return array{off:list<string>, on:list<string>} what changed
	 */
	public function setStarting(array $on): array
		{
		$this->guard->require('settings.manage');

		$want = [];

		foreach ($on as $e)
			{
			if (is_string($e))
				{
				$want[strtolower(trim($e))] = true;
				}
			}

		$rows    = $this->kinds->rows();
		$change  = ['off' => [], 'on' => []];

		foreach (array_keys(FileKindRules::data()['starting']) as $ending)
			{
			$ending = (string) $ending;
			$isOn   = ($rows[$ending] ?? '') !== 'off';

			if (isset($want[$ending]) && !$isOn)
				{
				$change['on'][] = $ending;
				}
			elseif (!isset($want[$ending]) && $isOn)
				{
				$change['off'][] = $ending;
				}
			}

		if ($change['off'] === [] && $change['on'] === [])
			{
			return $change;
			}

		$actor = (int) $this->guard->actorId();

		$this->transaction->run(function () use ($change, $actor): void
			{
			foreach ($change['off'] as $e)
				{
				$this->kinds->set($e, 'off', $actor);
				}

			foreach ($change['on'] as $e)
				{
				$this->kinds->clear($e);
				}

			$this->log->record('file_kinds.switched', 'file_kind', null, null, [
				'switched_off' => $change['off'],
				'switched_on'  => $change['on'],
				]);
			});

		return $change;
		}

	/**
	 * What adding $typed would mean, for the page before it asks:
	 * FileKindRules::addable() plus whether it is already added.
	 *
	 * @return array{state:string, key:string, label:string, reason:string, already:bool}
	 */
	public function planAdd(string $typed): array
		{
		$this->guard->require('settings.manage');

		$a = FileKindRules::addable($typed);

		return $a + ['already' => ($this->kinds->rows()[$a['key']] ?? '') === 'added'];
		}

	/**
	 * Adds a kind. A warning-list entry needs $confirmed (the page's second
	 * confirm); its log row keeps the warning that was shown.
	 *
	 * @return array{state:string, key:string, label:string, reason:string}
	 * @throws FileRefused
	 */
	public function add(string $typed, bool $confirmed): array
		{
		$this->guard->require('settings.manage');

		$a = FileKindRules::addable($typed);

		switch ($a['state'])
			{
			case 'bad':
				throw new FileRefused($a['reason'], ['kind' => $a['reason']]);

			case 'refused':
				throw new FileRefused($a['reason'], ['kind' => $a['reason']]);

			case 'starting':
				$msg = "{$a['label']} is accepted from the start. Switch it on or off in the list on this page.";
				throw new FileRefused($msg, ['kind' => $msg]);
			}

		if (($this->kinds->rows()[$a['key']] ?? '') === 'added')
			{
			$msg = "{$a['label']} is already added.";
			throw new FileRefused($msg, ['kind' => $msg]);
			}

		if ($a['state'] === 'warning' && !$confirmed)
			{
			$msg = "Adding {$a['label']} needs the second confirmation: read the warning and tick the box.";
			throw new FileRefused($msg, ['confirm' => $msg]);
			}

		$actor = (int) $this->guard->actorId();

		$this->transaction->run(function () use ($a, $actor): void
			{
			$this->kinds->set($a['key'], 'added', $actor);
			$this->log->record('file_kind.added', 'file_kind', null, null, [
				'kind'    => $a['key'],
				'label'   => $a['label'],
				'warning' => $a['state'] === 'warning' ? $a['reason'] : null,
				]);
			});

		return $a;
		}

	/**
	 * Removes an added kind: files of that kind can no longer be uploaded.
	 * Files already uploaded are not touched.
	 *
	 * @throws FileRefused when $key is not added here
	 */
	public function remove(string $key): void
		{
		$this->guard->require('settings.manage');

		$key  = strtolower(trim($key));
		$rows = $this->kinds->rows();

		if (($rows[$key] ?? '') !== 'added')
			{
			throw new FileRefused('That kind is not added on this site.');
			}

		$a = FileKindRules::addable($key);

		$this->transaction->run(function () use ($key, $a): void
			{
			$this->kinds->clear($key);
			$this->log->record('file_kind.removed', 'file_kind', null, null, [
				'kind'  => $key,
				'label' => $a['label'] !== '' ? $a['label'] : $key,
				]);
			});
		}
	}
