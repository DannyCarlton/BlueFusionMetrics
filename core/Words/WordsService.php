<?php
declare(strict_types=1);

namespace Bfm\Core\Words;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Settings\SettingsRefused;

/**
 * The Words tab (M1 Part 14 steps 24b and 24c; P14-Q6 A, Q7 A): the
 * account's own words, and its words for each kind of project a module on
 * here brings, for people with settings.manage. What pages get as
 * Deps::words().
 *
 * The same people and the same rules as the other settings tabs:
 *   - reading the tab and saving both need settings.manage (403 otherwise)
 *   - every word is checked first (Words::refusal; a plural with a
 *     singular, and the other way round); one that breaks a rule refuses
 *     the lot, naming each box, and nothing is saved
 *   - then one transaction: the account_words rows and one
 *     'setting.changed' log row per word changed, with the old and the new
 *     ("Project / Projects" to "Course / Courses"; "core's word" for none)
 *
 * THE ACCOUNT'S OWN WORDS (kind ''). Both boxes empty, or exactly core's
 * word, means core's word: the row is deleted, never kept empty or kept
 * equal to core's. Only the seven keys are read, so a made-up one is
 * ignored, not an error. Logged as setting words.<key>.
 *
 * A KIND'S WORDS (P14-Q6 A). One section per kind on for this account
 * (Words::kindWords()): the label and plural (its word for "project") and
 * the other six. Both boxes empty, or exactly the module's word for that
 * key, means the module's word: no row, so a later version of the module
 * that changes its word is followed. Where the module gives no word for a
 * key, an empty box means the account's own word (then core's), and a
 * typed word is kept even when it matches that word: it is this kind's,
 * and stays when the account's word changes. A kind that is not on here
 * is ignored like an unknown key; its rows are kept (the module may come
 * back on) and are removed only by "Delete its data" (Part 17,
 * ModuleKinds::clearAccount()). Logged as setting words.<kind>.<key>, "the
 * module's word" or "the account's word" for none.
 */
final class WordsService
	{
	/** What the log says for "no word of the account's: core's applies". */
	public const CORE_TEXT = "core's word";

	/** For a kind's word: none stored, the module's applies. */
	public const MODULE_TEXT = "the module's word";

	/** For a kind's word the module does not give: none stored, the account's own (or core's) applies. */
	public const ACCOUNT_TEXT = "the account's word";

	/**
	 * @param \Closure():\PDO $db the connection, asked for only when a query runs
	 */
	public function __construct(
		private readonly Permissions $guard,
		private readonly Words $words,
		private readonly \Closure $db,
		private readonly TenantContext $tenant,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	/**
	 * Each of the seven, in order: its key, core's pair and the account's
	 * stored pair (null: core's applies).
	 *
	 * @return list<array{key:string, core:array{0:string,1:string}, stored:?array{0:string,1:string}}>
	 */
	public function tab(): array
		{
		$this->guard->require('settings.manage');

		$out = [];

		foreach ($this->words->accountWords() as $key => $w)
			{
			$out[] = ['key' => $key, 'core' => $w['core'], 'stored' => $w['stored']];
			}

		return $out;
		}

	/**
	 * The kind sections (P14-Q6 A), one per kind on for this account:
	 * Words::kindWords() as it stands.
	 *
	 * @return array<string, array{kind:string, label:string, moduleName:string,
	 *     words:array<string, array{stored:?array{0:string,1:string}, module:?array{0:string,1:string}, applies:array{0:string,1:string}}>}>
	 */
	public function kindsTab(): array
		{
		$this->guard->require('settings.manage');

		return $this->words->kindWords();
		}

	/**
	 * Saves what was typed: the account's own words, key => ['singular' =>
	 * ..., 'plural' => ...], and the kinds' words, kind => key => the same.
	 * Field refusals are keyed "<key>.singular" and "<key>.plural" for the
	 * account's own words, "<kind>.<key>.singular" and "<kind>.<key>.plural"
	 * for a kind's.
	 *
	 * @param array<string, array{singular?:string, plural?:string}>                       $typed
	 * @param array<string, array<string, array{singular?:string, plural?:string}>>        $kinds
	 * @return list<string> the words that changed: "<key>", or "<kind>.<key>"
	 * @throws SettingsRefused
	 */
	public function save(array $typed, array $kinds = []): array
		{
		$this->guard->require('settings.manage');

		$fields = [];
		$want   = [];   // '' or kind => key => pair or null

		// --------------------------------------------- the account's own
		foreach (Words::KEYS as $key)
			{
			if (!isset($typed[$key]) || !is_array($typed[$key]))
				{
				continue;
				}

			$pair = self::checked($typed[$key], $key, Words::CORE[$key], $fields);

			if ($pair !== false)
				{
				$want[''][$key] = $pair === Words::CORE[$key] ? null : $pair;
				}
			}

		// ------------------------------------------------ each kind on here
		$on = $this->words->kindWords();

		foreach ($kinds as $kind => $byKey)
			{
			$kind = (string) $kind;

			if (!isset($on[$kind]) || !is_array($byKey))
				{
				continue;
				}

			foreach (Words::KEYS as $key)
				{
				if (!isset($byKey[$key]) || !is_array($byKey[$key]))
					{
					continue;
					}

				$module = $on[$kind]['words'][$key]['module'];
				$pair   = self::checked($byKey[$key], $kind . '.' . $key, $on[$kind]['words'][$key]['applies'], $fields);

				if ($pair !== false)
					{
					$want[$kind][$key] = $module !== null && $pair === $module ? null : $pair;
					}
				}
			}

		if ($fields !== [])
			{
			throw new SettingsRefused(
				count($fields) === 1 ? 'One word needs fixing. Nothing was saved.' : count($fields) . ' words need fixing. Nothing was saved.',
				$fields,
				);
			}

		// ------------------------------------------------- what changed
		$current = ['' => array_map(static fn (array $w): ?array => $w['stored'], $this->words->accountWords())];

		foreach ($on as $kind => $k)
			{
			$current[$kind] = array_map(static fn (array $w): ?array => $w['stored'], $k['words']);
			}

		$changes = [];

		foreach ($want as $kind => $byKey)
			{
			foreach ($byKey as $key => $pair)
				{
				$before = $current[$kind][$key] ?? null;

				if ($pair !== $before)
					{
					$changes[] = [$kind, $key, $before, $pair];
					}
				}
			}

		if ($changes === [])
			{
			return [];
			}

		$this->transaction->run(function () use ($changes, $on): void
			{
			$pdo     = ($this->db)();
			$account = $this->tenant->accountId();
			$actor   = $this->guard->actorId();

			$delete = $pdo->prepare('DELETE FROM account_words WHERE account_id = ? AND kind = ? AND word_key = ?');
			$upsert = $pdo->prepare(
				'INSERT INTO account_words (account_id, kind, word_key, singular, plural, updated_by_id, created_at)'
				. ' VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
				. ' ON DUPLICATE KEY UPDATE singular = VALUES(singular), plural = VALUES(plural),'
				. ' updated_by_id = VALUES(updated_by_id), updated_at = UTC_TIMESTAMP()'
			);

			foreach ($changes as [$kind, $key, $before, $after])
				{
				if ($after === null)
					{
					$delete->execute([$account, $kind, $key]);
					}
				else
					{
					$upsert->execute([$account, $kind, $key, $after[0], $after[1], $actor]);
					}

				$none = $kind === '' ? self::CORE_TEXT : ($on[$kind]['words'][$key]['module'] !== null ? self::MODULE_TEXT : self::ACCOUNT_TEXT);

				$this->log->record('setting.changed', 'setting', null, null, [
					'setting' => 'words.' . ($kind === '' ? '' : $kind . '.') . $key,
					'from'    => self::text($before, $none),
					'to'      => self::text($after, $none),
					]);
				}
			});

		$this->words->forget();

		return array_map(static fn (array $c): string => ($c[0] === '' ? '' : $c[0] . '.') . $c[1], $changes);
		}

	/** A pair as the log writes it; $none for no row. */
	public static function text(?array $pair, string $none = self::CORE_TEXT): string
		{
		return $pair === null ? $none : $pair[0] . ' / ' . $pair[1];
		}

	/**
	 * One word's two boxes, checked: the pair, null for two empty boxes, or
	 * false when a box is refused (its reason added to $fields under
	 * "<at>.singular" or "<at>.plural"). $empty is what an empty box means,
	 * named in the reasons.
	 *
	 * @param array<string,mixed>          $boxes
	 * @param array{0:string,1:string}     $empty
	 * @param array<string,string>         $fields
	 * @return array{0:string,1:string}|null|false
	 */
	private static function checked(array $boxes, string $at, array $empty, array &$fields): array|null|false
		{
		$s = self::clean($boxes['singular'] ?? '');
		$p = self::clean($boxes['plural'] ?? '');

		if ($s === '' && $p === '')
			{
			return null;
			}

		$bad = false;

		foreach (['singular' => $s, 'plural' => $p] as $box => $word)
			{
			$why = $word === ''
				? ($box === 'plural'
					? 'Fill in the plural too: it is never made by adding "s". Or empty both boxes to use "' . $empty[1] . '".'
					: 'Fill in the singular too, or empty both boxes to use "' . $empty[0] . '".')
				: Words::refusal($word);

			if ($why !== null)
				{
				$fields[$at . '.' . $box] = $why;
				$bad                      = true;
				}
			}

		return $bad ? false : [$s, $p];
		}

	/**
	 * What was typed, trimmed, with runs of spaces made one: a word is one
	 * line, and "Task  list" is "Task list". Anything not a string is ''.
	 */
	private static function clean(mixed $raw): string
		{
		if (!is_string($raw))
			{
			return '';
			}

		// Byte-wise trim of ASCII space only: a multibyte letter is never cut.
		$t = preg_replace('/ {2,}/', ' ', trim($raw, " \t\n\r\0\x0B"));

		return is_string($t) ? $t : '';
		}
	}
