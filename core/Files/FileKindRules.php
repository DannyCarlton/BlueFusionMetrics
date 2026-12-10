<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * Applies kinds.php to a file name for one account (C4 §3, §4 step 5).
 *
 * Machinery. Built with the account's file_kinds rows (kind_key => state);
 * changes nothing. Adding and switching kinds is FileKindService's (Part 4),
 * which asks addable() first.
 *
 * Order of judging a name:
 *   1. a refused whole name (.htaccess, desktop.ini...);
 *   2. a refused ending anywhere in the name ("report.php.pdf");
 *   3. the last ending: starting (unless switched off), else added (an
 *      ending row, or a warning case that brings it, such as docm with
 *      "Office files with macros"), else not accepted.
 */
final class FileKindRules
	{
	/** One ending: lower case letters, digits and hyphens, 1-20. */
	public const ENDING = '/\A[a-z0-9][a-z0-9-]{0,19}\z/';

	/** Prefix of a warning case's kind_key. */
	public const CASE_PREFIX = 'case:';

	/** Sent for every added kind; it is always downloaded. */
	public const ADDED_TYPE = 'application/octet-stream';

	/** What to say when a refused kind has an easy way round. */
	private const HINTS = [
		'ppt'  => 'Save it as .pptx and upload that.',
		'docm' => 'Save it without macros, as .docx, and upload that.',
		'xlsm' => 'Save it without macros, as .xlsx, and upload that.',
		'pptm' => 'Save it without macros, as .pptx, and upload that.',
		'htm'  => 'Save it as a PDF and upload that.',
		'html' => 'Save it as a PDF and upload that.',
		'svg'  => 'Save it as a PNG and upload that.',
		'eps'  => 'Save it as a PDF or PNG and upload that.',
		'ps'   => 'Save it as a PDF and upload that.',
		];

	/** @var array<string,mixed>|null */
	private static ?array $data = null;

	/**
	 * @param array<string,string> $rows the account's file_kinds: kind_key => 'added'|'off'
	 */
	public function __construct(private readonly array $rows)
		{
		}

	/** @return array<string,mixed> kinds.php, read once */
	public static function data(): array
		{
		return self::$data ??= require __DIR__ . '/kinds.php';
		}

	// ------------------------------------------------------------ judging

	/**
	 * Every ending in $name, last first: "Plan.v2.final.pdf" gives
	 * ['pdf', 'final', 'v2']. The part before the first dot is the name,
	 * not an ending, except for a name starting with a dot (".bashrc"),
	 * whose only ending is what follows it. Lower case, trimmed.
	 *
	 * @return list<string>
	 */
	public static function endings(string $name): array
		{
		$parts = explode('.', $name);
		array_shift($parts);

		$out = [];

		foreach (array_reverse($parts) as $p)
			{
			$p = strtolower(trim($p));

			if ($p !== '')
				{
				$out[] = $p;
				}
			}

		return $out;
		}

	/**
	 * $name is the cleaned name (FileName::clean, step 5). Decides the kind
	 * only; the content check comes after.
	 */
	public function judge(string $name): KindVerdict
		{
		$data  = self::data();
		$lower = mb_strtolower(trim($name), 'UTF-8');

		foreach ($data['refuse']['names'] as $refusedName)
			{
			if ($lower === $refusedName)
				{
				return KindVerdict::refuse('', "Files named {$name} are never accepted.", true); // word: computer files
				}
			}

		$endings = self::endings($name);

		if ($endings === [])
			{
			return KindVerdict::refuse('', 'Files without an ending (such as .pdf or .jpg) are not accepted. Add the right ending and upload again.'); // word: computer files
			}

		foreach ($endings as $e)
			{
			if (self::isRefused($e))
				{
				return KindVerdict::refuse($e, "Files ending .{$e} are never accepted, even with another ending after it.", true); // word: computer files
				}
			}

		$last = $endings[0];

		if (preg_match(self::ENDING, $last) !== 1)
			{
			return KindVerdict::refuse('', 'Files with this ending are not accepted on this site.'); // word: computer files
			}

		$starting = $data['starting'][$last] ?? null;

		if ($starting !== null && ($this->rows[$last] ?? '') !== 'off')
			{
			return KindVerdict::accept(
				$last,
				'starting',
				(string) $starting['type'],
				(string) $starting['show'],
				(string) $starting['check'],
				(bool) ($starting['originals_only'] ?? false),
			);
			}

		if ($starting === null && $this->isAdded($last))
			{
			return KindVerdict::accept($last, 'added', self::ADDED_TYPE, 'download', 'added');
			}

		$hint = self::HINTS[$last] ?? '';

		return KindVerdict::refuse($last, "Files ending .{$last} are not accepted on this site." . ($hint !== '' ? ' ' . $hint : '')); // word: computer files
		}

	/**
	 * True when $ending may be uploaded here as an added kind: its own row,
	 * or a warning case that brings it.
	 */
	public function isAdded(string $ending): bool
		{
		if (self::isRefused($ending))
			{
			return false;
			}

		if (($this->rows[$ending] ?? '') === 'added')
			{
			return true;
			}

		$case = self::caseBringing($ending);

		return $case !== null && $this->caseAdded($case);
		}

	/** True when an admin has added the warning case ('office-macros', 'office-objects'). */
	public function caseAdded(string $case): bool
		{
		return ($this->rows[self::CASE_PREFIX . $case] ?? '') === 'added';
		}

	/**
	 * True when a file of this ending must not get in here, by itself or
	 * inside something else: refused, or on the warning list and not added.
	 * Used for ZIP contents (F3) and for an added kind's content (§4).
	 */
	public function blocked(string $ending): bool
		{
		if (self::isRefused($ending))
			{
			return true;
			}

		return self::warningEntryFor($ending) !== null && !$this->isAdded($ending);
		}

	public static function isRefused(string $ending): bool
		{
		return in_array($ending, self::data()['refuse']['endings'], true);
		}

	// ------------------------------------------------- the warning list

	/**
	 * The warning entry an ending belongs to, with its key, or null.
	 *
	 * @return array{key:string, label:string, reason:string, case:?string}|null
	 */
	public static function warningEntryFor(string $ending): ?array
		{
		foreach (self::data()['warning'] as $key => $entry)
			{
			if (in_array($ending, $entry['endings'], true))
				{
				return [
					'key'    => (string) $key,
					'label'  => (string) $entry['label'],
					'reason' => (string) $entry['reason'],
					'case'   => isset($entry['case']) ? (string) $entry['case'] : null,
					];
				}
			}

		return null;
		}

	/** The warning case that brings $ending in (docm: 'office-macros'), or null. */
	public static function caseBringing(string $ending): ?string
		{
		$entry = self::warningEntryFor($ending);

		return $entry === null ? null : $entry['case'];
		}

	/**
	 * What adding $key on the Settings page would mean (Part 4 asks this
	 * before showing the confirm):
	 *   'bad'       not an ending; nothing to add
	 *   'refused'   on the refuse list; can never be added
	 *   'starting'  already accepted; switch it off or on instead
	 *   'warning'   allowed after the serious warning and second confirm
	 *   'plain'     allowed; downloaded only
	 * 'key' is the kind_key to store (an ending, or 'case:...').
	 *
	 * @return array{state:string, key:string, label:string, reason:string}
	 */
	public static function addable(string $key): array
		{
		$key = strtolower(trim($key));

		if (str_starts_with($key, self::CASE_PREFIX))
			{
			$case = substr($key, strlen(self::CASE_PREFIX));

			foreach (self::data()['warning'] as $entry)
				{
				if (($entry['case'] ?? null) === $case)
					{
					return ['state' => 'warning', 'key' => $key, 'label' => (string) $entry['label'], 'reason' => (string) $entry['reason']];
					}
				}

			return ['state' => 'bad', 'key' => $key, 'label' => '', 'reason' => 'There is no such case.'];
			}

		$key = ltrim($key, '.');

		if (preg_match(self::ENDING, $key) !== 1)
			{
			return ['state' => 'bad', 'key' => $key, 'label' => '', 'reason' => 'Give an ending of letters and digits, such as abc (no dot needed).'];
			}

		if (self::isRefused($key))
			{
			return ['state' => 'refused', 'key' => $key, 'label' => '.' . $key, 'reason' => 'Files ending .' . $key . ' can harm this site or anyone who sees the folder they are in. They can never be accepted.']; // word: computer files and the folder they are in
			}

		if (isset(self::data()['starting'][$key]))
			{
			return ['state' => 'starting', 'key' => $key, 'label' => '.' . $key, 'reason' => 'Already accepted. It can be switched off or on in the list above.'];
			}

		$entry = self::warningEntryFor($key);

		if ($entry !== null)
			{
			return $entry['case'] !== null
				? ['state' => 'warning', 'key' => self::CASE_PREFIX . $entry['case'], 'label' => $entry['label'], 'reason' => $entry['reason']]
				: ['state' => 'warning', 'key' => $key, 'label' => '.' . $key . ' (' . $entry['label'] . ')', 'reason' => $entry['reason']];
			}

		return ['state' => 'plain', 'key' => $key, 'label' => '.' . $key, 'reason' => ''];
		}

	// ----------------------------------------------------------- lists

	/** @return list<string> starting endings switched off here */
	public function switchedOff(): array
		{
		$out = [];

		foreach ($this->rows as $key => $state)
			{
			if ($state === 'off' && isset(self::data()['starting'][$key]))
				{
				$out[] = (string) $key;
				}
			}

		sort($out);

		return $out;
		}

	/** @return list<string> kind_keys added here (endings and cases) */
	public function added(): array
		{
		$out = [];

		foreach ($this->rows as $key => $state)
			{
			if ($state === 'added')
				{
				$out[] = (string) $key;
				}
			}

		sort($out);

		return $out;
		}

	// ------------------------------------------------------- self-check

	/**
	 * Problems in kinds.php, for the self-test: endings well formed and in
	 * one list only, every starting kind complete, every check named.
	 *
	 * @return list<string>
	 */
	public static function problems(): array
		{
		$data  = self::data();
		$seen  = [];
		$out   = [];
		$shows = ['picture', 'audio', 'video', 'download'];
		$checkPattern = '/\A(picture:(jpeg|png|gif|webp)|finfo:[a-z0-9.+\/,-]+|pdf|text|ics|heic|mp4box|ooxml:(word|excel|powerpoint)|cfb:(word|excel)|rtf|odf:(text|spreadsheet|presentation)|iwork|epub|zip|zipentry:[A-Za-z0-9.*\/_-]+)\z/';

		foreach ($data['starting'] as $e => $k)
			{
			$seen[$e] = ($seen[$e] ?? 0) + 1;

			if (preg_match(self::ENDING, (string) $e) !== 1)
				{
				$out[] = "starting: ending '{$e}' is not well formed";
				}

			foreach (['group', 'type', 'show', 'check'] as $field)
				{
				if (!isset($k[$field]) || !is_string($k[$field]) || $k[$field] === '')
					{
					$out[] = "starting: .{$e} has no {$field}";
					}
				}

			if (!in_array($k['show'] ?? '', $shows, true))
				{
				$out[] = "starting: .{$e} has show '" . ($k['show'] ?? '') . "'";
				}

			if (preg_match($checkPattern, (string) ($k['check'] ?? '')) !== 1)
				{
				$out[] = "starting: .{$e} has an unknown check '" . ($k['check'] ?? '') . "'";
				}

			if (($k['show'] ?? '') === 'picture' && !str_starts_with((string) ($k['check'] ?? ''), 'picture:'))
				{
				$out[] = "starting: .{$e} is shown as a picture without being redrawn";
				}
			}

		$cases = [];

		foreach ($data['warning'] as $key => $entry)
			{
			foreach (['label', 'reason'] as $field)
				{
				if (!isset($entry[$field]) || $entry[$field] === '')
					{
					$out[] = "warning: {$key} has no {$field}";
					}
				}

			if (isset($entry['case']))
				{
				$cases[] = $entry['case'];
				}

			foreach ($entry['endings'] as $e)
				{
				$seen[$e] = ($seen[$e] ?? 0) + 1;

				if (preg_match(self::ENDING, $e) !== 1)
					{
					$out[] = "warning: ending '{$e}' is not well formed";
					}
				}
			}

		if (count($cases) !== count(array_unique($cases)))
			{
			$out[] = 'warning: a case is named twice';
			}

		foreach ($data['refuse']['endings'] as $e)
			{
			$seen[$e] = ($seen[$e] ?? 0) + 1;

			if (preg_match(self::ENDING, $e) !== 1)
				{
				$out[] = "refuse: ending '{$e}' is not well formed";
				}
			}

		foreach ($seen as $e => $n)
			{
			if ($n > 1)
				{
				$out[] = "ending .{$e} is in more than one place";
				}
			}

		foreach ($data['refuse']['names'] as $n)
			{
			if ($n !== strtolower($n))
				{
				$out[] = "refuse: name '{$n}' must be lower case";
				}
			}

		return $out;
		}
	}
