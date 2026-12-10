<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Words\Words;

/**
 * A bundle's bundle.json, and what applying it would change for one account
 * (M1 Part 17 step 27e; M1-P17-QUESTIONS-PROPOSED.md, P17-Q9 A to Q12 A and
 * "Done either way").
 *
 * ---------------------------------------------------------------------------
 * WHAT A BUNDLE IS (Q11 A)
 * ---------------------------------------------------------------------------
 * One zip: bundle.json at the top and modules/<id>/, one folder per module,
 * each laid out exactly as a module's own zip holds it. ModuleZip::
 * unpackBundle() unpacks it once; each module folder is then checked as an
 * upload is (ModuleCheck), by ModuleAdminService. No theme (Q9 A: a theme is
 * PHP, set for the whole site in config.php). Starting content (M2 Part 9,
 * M2-Q19 A) is files in content/, read by BundleContent.
 *
 * ---------------------------------------------------------------------------
 * bundle.json (format 1)
 * ---------------------------------------------------------------------------
 *   bundle       required: 1, the format this site reads
 *   name         required: 1 to 100 characters, one line
 *   version      required: three whole numbers, as a module's (1.0.0)
 *   description  optional: at most 500 characters
 *   theme        optional: the folder name of the theme it was made for;
 *                the review page says whether this site uses it, and
 *                nothing is changed (Q9 A)
 *   settings     optional: { "osh_pass_mark": 70, ... } values for settings
 *                of the modules it carries; a number, true or false, or
 *                text, each checked against its module.json rule
 *   words        optional: the account's own words, by key (Words::KEYS):
 *                { "project": { "singular": "Course", "plural": "Courses" } }
 *   kinds        optional: words for a kind of project a carried module
 *                declares, by kind and key, the same shape:
 *                { "osh_course": { "member": { "singular": "Student", ... } } }
 *   roles        optional: true adds the grants every carried module's
 *                module.json `roles` suggest (Part 13 step 23e); false or
 *                left out adds none
 *   content      optional (M2 Part 9 step 9a, M2-Q19 A, P9-Q1 A): a list of
 *                at most 10 file names in the zip's content/ folder, each
 *                making one project with its rows (BundleContent), in this
 *                order: [ "getting-started.json" ]
 *
 * Anything else is refused by name. Every fault is listed at once.
 *
 * ---------------------------------------------------------------------------
 * WHAT APPLYING WOULD CHANGE (Q12 A)
 * ---------------------------------------------------------------------------
 * plan() is pure: handed the bundle, the module.json each carried module
 * will have once applied, and what the account holds now, it lists one line
 * per change, each with a key the review page's tick box carries:
 *
 *   setting:<name>          a setting's value
 *   word::<key>             the account's own word
 *   word:<kind>:<key>       a kind's word
 *   grant:<roleId>:<perm>   a suggested grant
 *
 * A value the account already has makes no line, so applying the same bundle
 * twice changes only what differs. A line that replaces a value the account
 * set itself carries `from` ("replaces your value: X"). The words follow the
 * Words tab's rules: a pair equal to core's word (the account's own) or the
 * module's (a kind's) is stored as no row.
 *
 * Machinery: never on Deps; ModuleAdminService reads and plans with it.
 */
final class ModuleBundle
	{
	/** bundle.json's own format. */
	public const FORMAT = 1;

	/** bundle.json at most 64 KB. */
	public const MAX_BYTES = 65536;

	/** Modules in one bundle at most (as a module's `needs`). */
	public const MAX_MODULES = ModuleManifest::MAX_NEEDS;

	/** Values in `settings`, and kinds in `kinds`, at most. */
	public const MAX_SETTINGS = 200;
	public const MAX_KINDS    = 50;

	/** The fields read. */
	public const FIELDS = ['bundle', 'name', 'version', 'description', 'theme', 'settings', 'words', 'kinds', 'roles', 'content'];

	/** P9-Q1 A: content files (each one project) in a bundle at most. */
	public const MAX_CONTENT = 10;

	/** A content file's name in content/ (M2 Part 9 step 9a). */
	public const CONTENT_FILE = '/\A[a-z0-9][a-z0-9_-]{0,63}\.json\z/';

	/** A theme's folder name (ThemeResolver's rule). */
	public const THEME = '/\A[a-z0-9_-]{1,64}\z/';

	/**
	 * bundle.json's text, checked on its own (the modules it names are
	 * checked by plan()).
	 *
	 * @return array{bundle:?array{name:string,version:string,description:string,theme:?string,settings:array<string,string>,words:array<string,array{0:string,1:string}>,kinds:array<string,array<string,array{0:string,1:string}>>,roles:bool,content:list<string>},faults:list<string>}
	 */
	public static function read(string $text): array
		{
		if (strlen($text) > self::MAX_BYTES)
			{
			return self::refused('bundle.json is ' . number_format(strlen($text)) . ' bytes; it may be at most 64 KB.');
			}

		if (!mb_check_encoding($text, 'UTF-8'))
			{
			return self::refused('bundle.json is not UTF-8 text.');
			}

		if (str_starts_with($text, "\u{FEFF}"))
			{
			$text = substr($text, 3);
			}

		try
			{
			$data = json_decode($text, false, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
			}
		catch (\JsonException $e)
			{
			return self::refused('bundle.json is not valid JSON (' . $e->getMessage() . ').');
			}

		if (!$data instanceof \stdClass)
			{
			return self::refused('bundle.json must be one object, { ... }, with the bundle\'s fields.');
			}

		$data   = get_object_vars($data);
		$faults = [];

		foreach (array_keys($data) as $key)
			{
			$key = (string) $key;

			if ($key === 'themes')
				{
				$faults[] = 'bundle.json: `themes`: a bundle carries no theme. A theme is installed by hand (its folder in themes/ and'
					. ' config.php); bundle.json may name the one it was made for in `theme`.';
				}
			elseif (!in_array($key, self::FIELDS, true))
				{
				$faults[] = 'bundle.json: `' . self::shown($key) . '` is not a field a bundle has. It has: ' . implode(', ', self::FIELDS) . '.';
				}
			}

		$out = ['name' => '', 'version' => '', 'description' => '', 'theme' => null, 'settings' => [], 'words' => [], 'kinds' => [],
			'roles' => false, 'content' => []];

		// ----------------------------------------------------- bundle, name, version
		if (($data['bundle'] ?? null) !== self::FORMAT)
			{
			$faults[] = 'bundle.json: `bundle` must be 1, the format this site reads.';
			}

		$name = $data['name'] ?? null;

		if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1)
			{
			$faults[] = 'bundle.json: `name` must be text of 1 to 100 characters on one line.';
			}
		else
			{
			$out['name'] = trim($name);
			}

		$version = $data['version'] ?? null;

		if (!is_string($version) || preg_match(ModuleManifest::VERSION, $version) !== 1)
			{
			$faults[] = 'bundle.json: `version` must be three whole numbers joined by dots, as a module\'s is (1.0.0).';
			}
		else
			{
			$out['version'] = $version;
			}

		if (array_key_exists('description', $data))
			{
			$d = $data['description'];

			if (!is_string($d) || mb_strlen($d) > 500 || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $d) === 1)
				{
				$faults[] = 'bundle.json: `description` must be text of at most 500 characters.';
				}
			else
				{
				$out['description'] = trim($d);
				}
			}

		if (array_key_exists('theme', $data))
			{
			$t = $data['theme'];

			if (!is_string($t) || preg_match(self::THEME, $t) !== 1)
				{
				$faults[] = 'bundle.json: `theme` must be a theme\'s folder name: lower-case letters, digits, _ and -.'; // word: a theme's folder on the server
				}
			else
				{
				$out['theme'] = $t;
				}
			}

		if (array_key_exists('roles', $data))
			{
			if (!is_bool($data['roles']))
				{
				$faults[] = 'bundle.json: `roles` must be true (add the roles its modules suggest) or false.';
				}
			else
				{
				$out['roles'] = $data['roles'];
				}
			}

		// -------------------------------------------------------------- content
		if (array_key_exists('content', $data))
			{
			$c = $data['content'];

			if (!is_array($c) || !array_is_list($c))
				{
				$faults[] = 'bundle.json: `content` must be a list of file names in the zip\'s content/ folder: [ "sample.json" ].'; // word: a computer file
				}
			elseif (count($c) > self::MAX_CONTENT)
				{
				$faults[] = 'bundle.json: `content` names ' . count($c) . ' files; a bundle may make at most ' . self::MAX_CONTENT . ' ' // word: a computer file
					. bfm_label('project', true, true) . '.';
				}
			else
				{
				foreach ($c as $i => $name)
					{
					if (!is_string($name) || preg_match(self::CONTENT_FILE, $name) !== 1)
						{
						$faults[] = 'bundle.json: `content`, entry ' . ($i + 1) . ': a file name in content/: lower-case letters, digits, _ and -,' // word: a computer file
							. ' ending .json (sample.json).';
						continue;
						}

					if (in_array($name, $out['content'], true))
						{
						$faults[] = 'bundle.json: `content` names ' . $name . ' twice.';
						continue;
						}

					$out['content'][] = $name;
					}
				}
			}

		// ------------------------------------------------------------- settings
		if (array_key_exists('settings', $data))
			{
			$s = $data['settings'];

			if (!$s instanceof \stdClass)
				{
				$faults[] = 'bundle.json: `settings` must be an object, { "name": value, ... }.';
				}
			elseif (count(get_object_vars($s)) > self::MAX_SETTINGS)
				{
				$faults[] = 'bundle.json: `settings` may hold at most ' . self::MAX_SETTINGS . ' values.';
				}
			else
				{
				foreach (get_object_vars($s) as $k => $v)
					{
					$k = (string) $k;

					if (preg_match(ModuleManifest::NAME, $k) !== 1)
						{
						$faults[] = 'bundle.json: `settings`: `' . self::shown($k) . '` is not a setting\'s name.';
						continue;
						}

					$raw = match (true)
						{
						is_bool($v)               => $v ? '1' : '0',
						is_int($v)                => (string) $v,
						is_string($v)             => $v,
						default                   => null,
						};

					if ($raw === null || strlen($raw) > 4000)
						{
						$faults[] = 'bundle.json: `settings`.`' . $k . '` must be a whole number, true or false, or text.';
						continue;
						}

					$out['settings'][$k] = $raw;
					}
				}
			}

		// ---------------------------------------------------------------- words
		if (array_key_exists('words', $data))
			{
			$out['words'] = self::words($data['words'], 'bundle.json: `words`', $faults);
			}

		if (array_key_exists('kinds', $data))
			{
			$k = $data['kinds'];

			if (!$k instanceof \stdClass)
				{
				$faults[] = 'bundle.json: `kinds` must be an object, { "kind": { "key": { "singular": ..., "plural": ... } } }.';
				}
			elseif (count(get_object_vars($k)) > self::MAX_KINDS)
				{
				$faults[] = 'bundle.json: `kinds` may hold at most ' . self::MAX_KINDS . ' kinds.';
				}
			else
				{
				foreach (get_object_vars($k) as $kind => $words)
					{
					$kind = (string) $kind;

					if (strlen($kind) > ModuleManifest::KIND_MAX || preg_match(ModuleManifest::KIND_NAME, $kind) !== 1)
						{
						$faults[] = 'bundle.json: `kinds`: `' . self::shown($kind) . '` is not a kind\'s name (osh_course).';
						continue;
						}

					$out['kinds'][$kind] = self::words($words, 'bundle.json: `kinds`.`' . $kind . '`', $faults);
					}
				}
			}

		return $faults === [] ? ['bundle' => $out, 'faults' => []] : ['bundle' => null, 'faults' => array_values(array_unique($faults))];
		}

	/**
	 * What applying the bundle would change for one account (see the header).
	 *
	 * @param array<string,mixed>               $bundle    read()'s bundle
	 * @param array<string,array<string,mixed>> $manifests carried module id => its module.json once applied (in apply order)
	 * @param array{settings:array<string,string>,words:array<string,array<string,array{0:string,1:string}>>,roles:array<int,array<string,mixed>>} $here
	 *        settings: the account's stored values by name; words: kind ('' its own) => key => stored pair;
	 *        roles: ModuleSuggestedRoles::rolesFor()
	 * @return array{changes:list<array<string,mixed>>,skipped:list<array<string,mixed>>,faults:list<string>}
	 */
	public static function plan(array $bundle, array $manifests, array $here): array
		{
		$faults  = [];
		$changes = [];
		$skipped = [];

		// ------------------------------------------------------------- settings
		$specs = [];

		foreach ($manifests as $id => $m)
			{
			foreach ((array) ($m['settings'] ?? []) as $name => $spec)
				{
				$specs[(string) $name] = ['module' => (string) $id, 'moduleName' => (string) ($m['name'] ?? $id), 'spec' => $spec];
				}
			}

		foreach ($bundle['settings'] as $name => $raw)
			{
			$found = $specs[$name] ?? null;

			if ($found === null)
				{
				$faults[] = 'bundle.json: `settings` names `' . $name . '`, which none of the modules it carries has.';
				continue;
				}

			$spec   = $found['spec'];
			$target = ModuleManifest::check($spec, (string) $raw);

			if ($target === null)
				{
				$faults[] = 'bundle.json: `settings`.`' . $name . '`: ' . ModuleManifest::ruleText($spec);
				continue;
				}

			$stored = $here['settings'][$name] ?? null;
			$inUse  = $stored !== null ? ModuleManifest::check($spec, $stored) : null;
			$inUse  = $inUse ?? ModuleManifest::value($spec);

			if ($target === $inUse)
				{
				continue;
				}

			$changes[] = [
				'key'        => 'setting:' . $name,
				'type'       => 'setting',
				'module'     => $found['module'],
				'moduleName' => $found['moduleName'],
				'name'       => $name,
				'label'      => (string) $spec['label'],
				'store'      => ModuleManifest::stored($target),
				'value'      => $target,
				'to'         => self::settingText($spec, $target),
				'before'     => $inUse,
				'from'       => $stored !== null ? self::settingText($spec, ModuleManifest::check($spec, $stored) ?? $stored) : null,
				];
			}

		// ------------------------------------------------- the account's words
		foreach ($bundle['words'] as $key => $pair)
			{
			$target = $pair === Words::CORE[$key] ? null : $pair;
			$stored = $here['words'][''][$key] ?? null;

			if ($target === $stored)
				{
				continue;
				}

			$changes[] = [
				'key'    => 'word::' . $key,
				'type'   => 'word',
				'kind'   => '',
				'word'   => $key,
				'pair'   => $target,
				'stored' => $stored,
				'to'     => $pair[0] . ' / ' . $pair[1],
				'from'   => $stored !== null ? $stored[0] . ' / ' . $stored[1] : null,
				];
			}

		// ------------------------------------------------------- a kind's words
		$kinds = [];

		foreach ($manifests as $id => $m)
			{
			foreach ((array) ($m['kinds'] ?? []) as $kind => $k)
				{
				$kinds[(string) $kind] = ['module' => (string) $id, 'entry' => $k];
				}
			}

		foreach ($bundle['kinds'] as $kind => $words)
			{
			$found = $kinds[$kind] ?? null;

			if ($found === null)
				{
				$faults[] = 'bundle.json: `kinds` names `' . $kind . '`, which none of the modules it carries declares.';
				continue;
				}

			foreach ($words as $key => $pair)
				{
				$module = $key === 'project'
					? [(string) $found['entry']['label'], (string) $found['entry']['plural']]
					: (isset($found['entry']['words'][$key]) ? array_values(array_map('strval', (array) $found['entry']['words'][$key])) : null);
				$target = $module !== null && $pair === $module ? null : $pair;
				$stored = $here['words'][$kind][$key] ?? null;

				if ($target === $stored)
					{
					continue;
					}

				$changes[] = [
					'key'    => 'word:' . $kind . ':' . $key,
					'type'   => 'word',
					'kind'   => $kind,
					'label'  => (string) $found['entry']['label'],
					'module' => $found['module'],
					'word'   => $key,
					'pair'   => $target,
					'stored' => $stored,
					'given'  => $module !== null,
					'to'     => $pair[0] . ' / ' . $pair[1],
					'from'   => $stored !== null ? $stored[0] . ' / ' . $stored[1] : null,
					];
				}
			}

		// --------------------------------------------------------------- roles
		if ($bundle['roles'])
			{
			foreach ($manifests as $id => $m)
				{
				$p = ModuleSuggestedRoles::plan((array) ($m['permissions'] ?? []), $here['roles']);

				foreach ($p['groups'] as $g)
					{
					foreach ($g['perms'] as $perm)
						{
						$changes[] = [
							'key'        => 'grant:' . $g['roleId'] . ':' . $perm['name'],
							'type'       => 'grant',
							'module'     => (string) $id,
							'moduleName' => (string) ($m['name'] ?? $id),
							'roleId'     => (int) $g['roleId'],
							'role'       => (string) $g['name'],
							'scope'      => (string) $g['scope'],
							'permission' => (string) $perm['name'],
							'label'      => (string) $perm['label'],
							'implied'    => (bool) $perm['implied'],
							'from'       => null,
							];
						}
					}

				foreach ($p['skipped'] as $s)
					{
					$skipped[] = $s + ['module' => (string) $id, 'moduleName' => (string) ($m['name'] ?? $id)];
					}
				}
			}

		return ['changes' => $changes, 'skipped' => $skipped, 'faults' => $faults];
		}

	/** A value as the review writes it: on or off for a bool. */
	public static function settingText(array $spec, int|string $value): string
		{
		if (($spec['type'] ?? '') === 'bool')
			{
			return (string) $value === '1' ? 'on' : 'off';
			}

		$text = (string) $value;

		return mb_strlen($text) > 120 ? mb_substr($text, 0, 120) . '...' : $text;
		}

	// ----------------------------------------------------------- internals

	/**
	 * A `words` object: key => [singular, plural], each checked as the Words
	 * tab checks a typed word.
	 *
	 * @param list<string> $faults
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function words(mixed $raw, string $at, array &$faults): array
		{
		if (!$raw instanceof \stdClass)
			{
			$faults[] = $at . ' must be an object, { "key": { "singular": ..., "plural": ... } }.';

			return [];
			}

		$out = [];

		foreach (get_object_vars($raw) as $key => $w)
			{
			$key = (string) $key;

			if (!in_array($key, Words::KEYS, true))
				{
				$faults[] = $at . ': `' . self::shown($key) . '` is not one of the site\'s words (' . implode(', ', Words::KEYS) . ').';
				continue;
				}

			$w = $w instanceof \stdClass ? get_object_vars($w) : null;

			if ($w === null || array_diff(array_keys($w), ['singular', 'plural']) !== [] || !is_string($w['singular'] ?? null)
				|| !is_string($w['plural'] ?? null))
				{
				$faults[] = $at . '.`' . $key . '` must be { "singular": ..., "plural": ... }, both given: the plural is never made by'
					. ' adding s.';
				continue;
				}

			$pair = [self::clean($w['singular']), self::clean($w['plural'])];
			$bad  = false;

			foreach ($pair as $i => $word)
				{
				$why = $word === '' ? 'it is empty' : Words::refusal($word);

				if ($why !== null)
					{
					$faults[] = $at . '.`' . $key . '`.' . ($i === 0 ? 'singular' : 'plural') . ': ' . rtrim($why, '.') . '.';
					$bad      = true;
					}
				}

			if (!$bad)
				{
				$out[$key] = $pair;
				}
			}

		return $out;
		}

	/** A word as the Words tab keeps it: trimmed, runs of spaces made one. */
	private static function clean(string $raw): string
		{
		$t = preg_replace('/ {2,}/', ' ', trim($raw, " \t\n\r\0\x0B"));

		return is_string($t) ? $t : '';
		}

	/** A name from bundle.json, safe in a message. */
	private static function shown(string $name): string
		{
		$name = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $name);

		return strlen($name) > 60 ? substr($name, 0, 60) . '...' : $name;
		}

	/** @return array{bundle:null,faults:list<string>} */
	private static function refused(string $why): array
		{
		return ['bundle' => null, 'faults' => [$why]];
		}
	}
