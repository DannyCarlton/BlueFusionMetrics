<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

/**
 * Ready-made level names and status label sets (C1-BUILDPLAN.md section 6),
 * starting tag lists (C5 P-2 A), and the project colors (P-6 A). Data in
 * preset-sets.php; modules add sets in M1. Static only: no database.
 */
final class Presets
	{
	/** P-6 A. Stored by name; tokens.css gives each a light and a dark shade. */
	public const COLORS = [
		'red', 'orange', 'amber', 'yellow', 'lime', 'green',
		'teal', 'cyan', 'blue', 'indigo', 'purple', 'gray',
		];

	/** P-1a A. */
	public const TONES = ['good', 'watch', 'problem', 'paused'];

	public const TONE_LABELS = [
		'good'    => 'Good',
		'watch'   => 'Watch',
		'problem' => 'Problem',
		'paused'  => 'Paused',
		];

	public const DEFAULT_LEVELS   = 'project';
	public const DEFAULT_STATUSES = 'general';

	/**
	 * A top-level project's tags start empty unless a set is chosen (C5;
	 * a sub-project starts with a copy of its parent's list, P-2 A). Not a
	 * key in the data: the form's "None".
	 */
	public const NO_TAGS = 'none';

	/** @var array{levels: array<string, array{0:string, 1:list<array{0:string,1:string}>}>, statuses: array<string, array{0:string, 1:list<array{0:string,1:string}>}>, tags: array<string, array{0:string, 1:list<array{0:string,1:?string}>}>}|null */
	private static ?array $data = null;

	/**
	 * key => [name, [[singular, plural], ...]]
	 *
	 * @return array<string, array{0:string, 1:list<array{0:string,1:string}>}>
	 */
	public static function levelSets(): array
		{
		return self::data()['levels'];
		}

	/**
	 * key => [name, [[label, tone], ...]]
	 *
	 * @return array<string, array{0:string, 1:list<array{0:string,1:string}>}>
	 */
	public static function statusSets(): array
		{
		return self::data()['statuses'];
		}

	/**
	 * key => [name, [[tag name, color or null], ...]] (C5 P-2 A).
	 *
	 * @return array<string, array{0:string, 1:list<array{0:string,1:?string}>}>
	 */
	public static function tagSets(): array
		{
		return self::data()['tags'];
		}

	/** @return list<array{name:string, color:?string}>|null */
	public static function tags(string $key): ?array
		{
		$set = self::tagSets()[$key] ?? null;

		return $set === null ? null : array_map(
			static fn (array $t): array => ['name' => $t[0], 'color' => $t[1]],
			$set[1],
		);
		}

	/** @return list<array{name:string, plural:string}>|null */
	public static function levels(string $key): ?array
		{
		$set = self::levelSets()[$key] ?? null;

		return $set === null ? null : array_map(
			static fn (array $l): array => ['name' => $l[0], 'plural' => $l[1]],
			$set[1],
		);
		}

	/** @return list<array{label:string, tone:string}>|null */
	public static function statuses(string $key): ?array
		{
		$set = self::statusSets()[$key] ?? null;

		return $set === null ? null : array_map(
			static fn (array $s): array => ['label' => $s[0], 'tone' => $s[1]],
			$set[1],
		);
		}

	public static function isColor(?string $color): bool
		{
		return $color === null || in_array($color, self::COLORS, true);
		}

	public static function isTone(string $tone): bool
		{
		return in_array($tone, self::TONES, true);
		}

	/** @return array{levels: array<string, array{0:string, 1:list<array{0:string,1:string}>}>, statuses: array<string, array{0:string, 1:list<array{0:string,1:string}>}>, tags: array<string, array{0:string, 1:list<array{0:string,1:?string}>}>} */
	private static function data(): array
		{
		return self::$data ??= require __DIR__ . '/preset-sets.php';
		}
	}
