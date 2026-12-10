<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Modules\Import\ImportRefused;
use Bfm\Core\Modules\Import\QuestionReader;
use Bfm\Core\Modules\Import\ReadQuestions;
use Bfm\Core\Modules\Verbs\ForPerson;
use Bfm\Core\Modules\Verbs\VerbRun;

/**
 * A bundle's starting content (M2 Part 9 step 9a; M2-Q19 A, P9-Q1 to Q4 A in
 * M2-P9-QUESTIONS-PROPOSED.md): each file bundle.json's `content` names, read
 * and checked against the modules the bundle carries, before anything on the
 * site changes. Nothing here touches the database: BundleContentWriter makes
 * what this has checked.
 *
 * ---------------------------------------------------------------------------
 * A CONTENT FILE (content/<name>.json in the bundle's zip)
 * ---------------------------------------------------------------------------
 *   {
 *     "project": { "name": "Getting started", "kind": "learn_course",
 *                  "description": "...",
 *                  "levels": [ { "name": "Assignment", "plural": "Assignments" } ] },
 *     "rows": [
 *       { "name": "u1", "add": "learn.add_unit", "fields": { "title": "...", "position": 1 } },
 *       { "name": "l1", "add": "learn.add_lesson", "fields": { "title": "...", "unit": "u1" } },
 *       { "name": "q1", "add": "learn.add_quiz", "at": "l1", "fields": { "title": "..." } },
 *       { "questions": "getting-started-quiz.json", "at": "q1" }
 *     ]
 *   }
 *
 *   project  name (1 to 200 characters, one line); kind (optional: a kind
 *            a carried module declares; left out, a plain one); description
 *            (optional, at most 5,000); levels (optional: at most 6, each a
 *            name and plural; left out, the kind's own)
 *   rows     in order, at least one. Each is one of:
 *     add        "<module>.<action>": a plain add of a carried module (not
 *                `beside`, `for`, a verb such as self_reported, nor `with`
 *                the reader), on a table with no person column: only a
 *                teacher's rows are starting content, never a pupil's
 *     at         the short name of an earlier row: the action's `with ...
 *                = $at.id`. Needed exactly when the action has one; the row
 *                must be of a table whose page places the action's form
 *                (add_quiz: a lesson)
 *     fields     column => value, only the action's fields: text, a whole
 *                number or a number, true or false. A field holding an `id`
 *                takes the short name of an earlier row of its `one_of`
 *                table. A project, item, person or day-and-time field
 *                cannot be filled here
 *     name       optional, the row's short name: a letter, then letters,
 *                digits and _ (at most 32), once in the file
 *     questions  a file in content/ in one of "Import questions"'s formats
 *                (QuestionReader; not a QuizJS pair list, whose wrong
 *                choices are drawn at random), saved into the quiz `at`
 *                names through module.json `import`. Every question must
 *                come in (none refused); at most 140 (MAX_QUESTIONS)
 *
 * ---------------------------------------------------------------------------
 * LIMITS AND FAULTS (P9-Q1 A, Q4 A)
 * ---------------------------------------------------------------------------
 * A file at most 1 MB (a questions file 5 MB, ModuleZip). At most 700 rows
 * in a whole bundle (MAX_ROWS: a question and its four choices are five),
 * the ceiling "Import questions" keeps (about 9 s on L830). Every fault names
 * its file, and a row's its number and short name: "content/sample.json,
 * row 14 (q3): ...". A file that is not valid JSON says the line where
 * reading stops (lineOf()).
 *
 * What this cannot check is left to the save (P9-Q2 A): a field's full rule
 * against the rows as saved (ModuleActions::check through ModulePages::
 * contentSave), and the project's own rules (ProjectService::create).
 */
final class BundleContent
	{
	/** P9-Q1 A: rows in a whole bundle at most. */
	public const MAX_ROWS = 700;

	/** A content file at most (a questions file is ModuleZip's 5 MB). */
	public const MAX_BYTES = 1048576;

	/** Rows in one content file's `rows` at most (MAX_ROWS caps the bundle). */
	public const MAX_FILE_ROWS = self::MAX_ROWS;

	/** A row's short name. */
	public const NAME = '/\A[a-z][a-z0-9_]{0,31}\z/';

	/** "<module>.<action>". */
	public const ADD = '/\A([a-z][a-z0-9]{1,11})\.([a-z][a-z0-9_]{0,63})\z/';

	/** Field types content may fill. */
	public const TYPES = ['text', 'note', 'count', 'number', 'flag', 'day', 'choices', 'id'];

	/** Levels a project may be given at most (ProjectService's own rule refuses more on save). */
	public const MAX_LEVELS = 6;

	/**
	 * One content file's text, read and checked.
	 *
	 * $modules: each carried module (in the order they are applied), id =>
	 *   manifest  its module.json as it will be
	 *   actions   ModuleCheck::check()'s `actions` (SheetActions::plan())
	 *   tables    ModuleCheck::check()'s `tables` (table => column => type)
	 *   dir       its folder, whose pages/ are read for where a form is placed
	 * $files: content/'s files, name => full path (questions files are read
	 * from there).
	 *
	 * Returns, when it reads with no fault:
	 *   file     the name, as bundle.json gives it
	 *   project  name, kind (or null), description, levels (or null)
	 *   rows     in order, each: n (its number from 1), name (or null), and
	 *            either module, action, table, at (index of an earlier row,
	 *            or null), fields (column => the value as posted), refs
	 *            (column => index of an earlier row), or for a questions row:
	 *            module, questions (file name), at, read (ReadQuestions as an
	 *            array), table (the quiz table)
	 *   counts   table label => rows it makes, in order first made: "Lessons"
	 *   total    rows it makes in all (a question with its choices: 5)
	 *
	 * @param array<string,array{manifest:array<string,mixed>,actions:array<string,array<string,mixed>>,tables:array<string,array<string,string>>,dir:string}> $modules
	 * @param array<string,string> $files
	 * @return array{content:?array<string,mixed>,faults:list<string>}
	 */
	public static function read(string $file, string $text, array $modules, array $files): array
		{
		$at = 'content/' . $file;

		if (strlen($text) > self::MAX_BYTES)
			{
			return self::refused($at . ' is ' . number_format(strlen($text)) . ' bytes; a content file may be at most 1 MB.');
			}

		if (!mb_check_encoding($text, 'UTF-8'))
			{
			return self::refused($at . ' is not UTF-8 text.');
			}

		if (str_starts_with($text, "\u{FEFF}"))
			{
			$text = substr($text, 3);
			}

		try
			{
			$data = json_decode($text, false, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
			}
		catch (\JsonException $e)
			{
			$line = self::lineOf($text);

			return self::refused($at . ' is not valid JSON' . ($line !== null ? ' (reading stops on line ' . $line . ')' : '') . ': '
				. $e->getMessage() . '.');
			}

		if (!$data instanceof \stdClass)
			{
			return self::refused($at . ' must be one object, { "project": { ... }, "rows": [ ... ] }.');
			}

		$data   = get_object_vars($data);
		$faults = [];

		foreach (array_keys($data) as $key)
			{
			if (!in_array((string) $key, ['project', 'rows'], true))
				{
				$faults[] = $at . ': `' . self::shown((string) $key) . '` is not part of a content file. It has `project` and `rows`.';
				}
			}

		$project = self::project($data['project'] ?? null, $at, $modules, $faults);
		$rows    = $data['rows'] ?? null;
		$out     = [];
		$counts  = [];
		$total   = 0;

		if (!is_array($rows) || !array_is_list($rows) || $rows === [])
			{
			$faults[] = $at . ': `rows` must be a list of at least one row: [ { "add": ..., "fields": { ... } }, ... ].';
			$rows     = [];
			}
		elseif (count($rows) > self::MAX_FILE_ROWS)
			{
			$faults[] = $at . ': `rows` holds ' . count($rows) . ' rows; a bundle makes at most ' . self::MAX_ROWS . '.';
			$rows     = [];
			}

		$names = []; // short name => index in $out

		foreach ($rows as $i => $raw)
			{
			$n     = $i + 1;
			$where = $at . ', row ' . $n;

			if (!$raw instanceof \stdClass)
				{
				$faults[] = $where . ': each row is an object, { "add": ..., "fields": { ... } }.';
				continue;
				}

			$raw  = get_object_vars($raw);
			$name = $raw['name'] ?? null;

			if ($name !== null)
				{
				if (!is_string($name) || preg_match(self::NAME, $name) !== 1)
					{
					$faults[] = $where . ': `name` is a short name: a lower-case letter, then letters, digits and _ (at most 32).';
					$name     = null;
					}
				else
					{
					$where .= ' (' . $name . ')';

					if (isset($names[$name]))
						{
						$faults[] = $where . ': the short name ' . $name . ' is given to row ' . ($out[$names[$name]]['n']) . ' already.';
						$name     = null;
						}
					}
				}

			$row = isset($raw['questions'])
				? self::questionsRow($raw, $where, $at, $modules, $files, $names, $out, $faults)
				: self::addRow($raw, $where, $modules, $names, $out, $faults);

			if ($row === null)
				{
				continue;
				}

			$row['n']    = $n;
			$row['name'] = is_string($name) ? $name : null;
			$index       = count($out);
			$out[]       = $row;

			if (is_string($name))
				{
				$names[$name] = $index;
				}

			foreach ($row['makes'] as $label => $count)
				{
				$counts[$label] = ($counts[$label] ?? 0) + $count;
				$total         += $count;
				}
			}

		if ($faults !== [])
			{
			return ['content' => null, 'faults' => array_values(array_unique($faults))];
			}

		foreach ($out as $k => $row)
			{
			unset($out[$k]['makes']);
			}

		return ['content' => ['file' => $file, 'project' => $project, 'rows' => $out, 'counts' => $counts, 'total' => $total],
			'faults' => []];
		}

	/**
	 * The line where a JSON reader stops reading $text, or null when it reads
	 * to the end (P9-Q4 A): a small scan of JSON's own grammar, so the fault
	 * can say where a comma or quote is missing. PHP's json_decode gives a
	 * reason with no place.
	 */
	public static function lineOf(string $text): ?int
		{
		$pos = 0;
		$len = strlen($text);

		try
			{
			self::skip($text, $pos, $len);
			self::value($text, $pos, $len, 0);
			self::skip($text, $pos, $len);

			if ($pos < $len)
				{
				throw new \RangeException();
				}
			}
		catch (\RangeException)
			{
			return substr_count(substr($text, 0, min($pos, $len)), "\n") + 1;
			}

		return null;
		}

	// ----------------------------------------------------------- internals

	/**
	 * `project`, checked.
	 *
	 * @param array<string,array<string,mixed>> $modules
	 * @param list<string> $faults
	 * @return array{name:string,kind:?string,description:string,levels:?list<array{name:string,plural:string}>}
	 */
	private static function project(mixed $raw, string $at, array $modules, array &$faults): array
		{
		$out = ['name' => '', 'kind' => null, 'description' => '', 'levels' => null];

		if (!$raw instanceof \stdClass)
			{
			$faults[] = $at . ': `project` must be an object, { "name": ..., "kind": ... }.';

			return $out;
			}

		$raw = get_object_vars($raw);

		foreach (array_keys($raw) as $key)
			{
			if (!in_array((string) $key, ['name', 'kind', 'description', 'levels'], true))
				{
				$faults[] = $at . ': `project`.`' . self::shown((string) $key) . '` is not read. It has name, kind, description and levels.';
				}
			}

		$name = $raw['name'] ?? null;

		if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 200 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1)
			{
			$faults[] = $at . ': `project`.`name` must be text of 1 to 200 characters on one line.';
			}
		else
			{
			$out['name'] = trim($name);
			}

		if (array_key_exists('kind', $raw))
			{
			$kind  = $raw['kind'];
			$found = false;

			foreach ($modules as $m)
				{
				// module.json lists its kinds; the site's reading of it keys them by name.
				foreach ((array) ($m['manifest']['kinds'] ?? []) as $key => $k)
					{
					if (is_array($k) && (is_string($key) ? $key : ($k['name'] ?? null)) === $kind)
						{
						$found = true;
						}
					}
				}

			if (!is_string($kind) || !$found)
				{
				$faults[] = $at . ': `project`.`kind` must be a kind one of the bundle\'s modules declares; `'
					. self::shown(is_string($kind) ? $kind : '?') . '` is not.';
				}
			else
				{
				$out['kind'] = $kind;
				}
			}

		if (array_key_exists('description', $raw))
			{
			$d = $raw['description'];

			if (!is_string($d) || mb_strlen($d) > 5000)
				{
				$faults[] = $at . ': `project`.`description` must be text of at most 5,000 characters.';
				}
			else
				{
				$out['description'] = trim($d);
				}
			}

		if (array_key_exists('levels', $raw))
			{
			$l  = $raw['levels'];
			$ok = is_array($l) && array_is_list($l) && $l !== [] && count($l) <= self::MAX_LEVELS;

			$levels = [];

			foreach ($ok ? $l : [] as $level)
				{
				$level = $level instanceof \stdClass ? get_object_vars($level) : null;

				if ($level === null || array_diff(array_keys($level), ['name', 'plural']) !== [] || !is_string($level['name'] ?? null)
					|| !is_string($level['plural'] ?? null) || trim($level['name']) === '' || trim($level['plural']) === '')
					{
					$ok = false;
					break;
					}

				$levels[] = ['name' => trim($level['name']), 'plural' => trim($level['plural'])];
				}

			if (!$ok)
				{
				$faults[] = $at . ': `project`.`levels` must be a list of 1 to ' . self::MAX_LEVELS . ' levels, each { "name": ...,'
					. ' "plural": ... }.';
				}
			else
				{
				$out['levels'] = $levels;
				}
			}

		return $out;
		}

	/**
	 * An `add` row, checked; null when it has a fault (said in $faults).
	 *
	 * @param array<string,mixed> $raw
	 * @param array<string,array<string,mixed>> $modules
	 * @param array<string,int> $names
	 * @param list<array<string,mixed>> $out the rows read so far
	 * @param list<string> $faults
	 * @return array<string,mixed>|null
	 */
	private static function addRow(array $raw, string $where, array $modules, array $names, array $out, array &$faults): ?array
		{
		$before = count($faults);

		foreach (array_keys($raw) as $key)
			{
			if (!in_array((string) $key, ['name', 'add', 'at', 'fields'], true))
				{
				$faults[] = $where . ': `' . self::shown((string) $key) . '` is not part of a row. A row has add, at, fields and name, or'
					. ' questions, at and name.';
				}
			}

		$add = $raw['add'] ?? null;

		if (!is_string($add) || preg_match(self::ADD, $add, $m) !== 1)
			{
			$faults[] = $where . ': `add` must name an action as "<module>.<action>" (learn.add_lesson).';

			return null;
			}

		[, $module, $action] = $m;

		if (!isset($modules[$module]))
			{
			$faults[] = $where . ': `' . $module . '` is not one of the modules this bundle carries.';

			return null;
			}

		$plan = $modules[$module]['actions'][$action] ?? null;

		if (!is_array($plan))
			{
			$faults[] = $where . ': `' . $module . '` has no action `' . $action . '`.';

			return null;
			}

		$table   = (string) ($plan['table'] ?? '');
		$columns = (array) ($modules[$module]['tables'][$table] ?? []);
		$with    = array_map('strval', (array) ($plan['with'] ?? []));

		if (($plan['kind'] ?? null) !== 'add')
			{
			$faults[] = $where . ': `' . $add . '` is a ' . (string) ($plan['kind'] ?? '?') . ' action; starting content only adds rows.';
			}
		elseif (isset($plan['beside']))
			{
			$faults[] = $where . ': `' . $add . '` is drawn beside another row (`beside`); a quiz\'s choices come in a questions row.';
			}
		elseif (VerbRun::says($plan) || ForPerson::column($plan) !== null || in_array('$reader.id', $with, true))
			{
			$faults[] = $where . ': `' . $add . '` is about one person (a verb, `for`, or `with` the reader); starting content makes only'
				. ' a teacher\'s rows.';
			}
		elseif (in_array('person', $columns, true))
			{
			$faults[] = $where . ': `' . $add . '` adds to `' . $table . '`, which has a person column; starting content makes only a'
				. ' teacher\'s rows.';
			}

		if (count($faults) > $before)
			{
			return null;
			}

		// at: exactly when the action fills a column from $at.id.
		$needsAt = in_array('$at.id', $with, true);
		$atIndex = null;

		if (array_key_exists('at', $raw))
			{
			if (!$needsAt)
				{
				$faults[] = $where . ': `' . $add . '` takes nothing from the page\'s row, so the row has no `at`.';
				}
			else
				{
				$atIndex = self::earlier($raw['at'], $names, $where, '`at`', $faults);

				if ($atIndex !== null)
					{
					$tables = self::formTables($modules[$module], $action);
					$of     = (string) $out[$atIndex]['table'];

					if (($out[$atIndex]['module'] ?? null) !== $module || !in_array($of, $tables, true))
						{
						$faults[] = $where . ': `at` names ' . $raw['at'] . ', a row of `' . ($out[$atIndex]['module'] ?? '?') . '.' . $of
							. '`; `' . $add . '` is placed on the page of '
							. ($tables === [] ? 'no row' : 'a row of `' . $module . '.' . implode('` or `' . $module . '.', $tables) . '`') . '.';
						$atIndex  = null;
						}
					}
				}
			}
		elseif ($needsAt)
			{
			$faults[] = $where . ': `' . $add . '` is made on another row\'s page, so the row needs `at`: the short name of an earlier row.';
			}

		// fields
		$fields = [];
		$refs   = [];
		$given  = $raw['fields'] ?? new \stdClass();

		if (!$given instanceof \stdClass)
			{
			$faults[] = $where . ': `fields` must be an object, { "column": value, ... }.';
			$given    = new \stdClass();
			}

		$labels = (array) ($modules[$module]['manifest']['tables'][$table]['fields'] ?? []);
		$named  = [];

		foreach (get_object_vars($given) as $column => $value)
			{
			$column         = (string) $column;
			$field          = $plan['fields'][$column] ?? null;
			$named[$column] = true;

			if (!is_array($field))
				{
				$faults[] = $where . ': `' . self::shown($column) . '` is not one of `' . $add . '`\'s fields ('
					. implode(', ', array_map('strval', array_keys((array) ($plan['fields'] ?? [])))) . ').';
				continue;
				}

			$type = (string) ($field['type'] ?? '');

			if (!in_array($type, self::TYPES, true))
				{
				$faults[] = $where . ': `' . $column . '` is a field of type `' . $type . '`, which starting content cannot fill; leave it out.';
				continue;
				}

			if ($type === 'id')
				{
				$of = self::oneOf($field);

				if ($value === null || $value === '')
					{
					continue;
					}

				$index = self::earlier($value, $names, $where, '`' . $column . '`', $faults);

				if ($index !== null && ($of === null || ($out[$index]['module'] ?? null) !== $module || ($out[$index]['table'] ?? null) !== $of))
					{
					$faults[] = $where . ': `' . $column . '` names ' . $value . ', which is not a row of `' . $module . '.' . ($of ?? '?') . '`.';
					$index    = null;
					}

				if ($index !== null)
					{
					$refs[$column] = $index;
					}

				continue;
				}

			$posted = match (true)
				{
				is_bool($value)   => $value ? '1' : '',
				is_int($value)    => (string) $value,
				is_float($value)  => rtrim(rtrim(sprintf('%.4F', $value), '0'), '.'),
				is_string($value) => $value,
				$value === null   => '',
				default           => null,
				};

			if ($posted === null)
				{
				$faults[] = $where . ': `' . $column . '` must be text, a number, or true or false.';
				continue;
				}

			$fields[$column] = $posted;
			}

		foreach ((array) ($plan['fields'] ?? []) as $column => $field)
			{
			$column = (string) $column;

			if (($field['rules']['required'] ?? false) === true && ($field['type'] ?? '') !== 'flag' && !isset($named[$column]))
				{
				$label    = (string) ($labels[$column]['label'] ?? $column);
				$faults[] = $where . ': `' . $column . '` (' . $label . ') must be given.';
				}
			}

		if (count($faults) > $before)
			{
			return null;
			}

		$label = (string) ($modules[$module]['manifest']['tables'][$table]['plural'] ?? $table);

		return ['module' => $module, 'action' => $action, 'table' => $table, 'at' => $atIndex, 'fields' => $fields, 'refs' => $refs,
			'makes' => [$label => 1]];
		}

	/**
	 * A `questions` row, checked and its file read; null when it has a fault.
	 *
	 * @param array<string,mixed> $raw
	 * @param array<string,array<string,mixed>> $modules
	 * @param array<string,string> $files
	 * @param array<string,int> $names
	 * @param list<array<string,mixed>> $out
	 * @param list<string> $faults
	 * @return array<string,mixed>|null
	 */
	private static function questionsRow(array $raw, string $where, string $self, array $modules, array $files, array $names, array $out,
		array &$faults): ?array
		{
		$before = count($faults);

		foreach (array_keys($raw) as $key)
			{
			if (!in_array((string) $key, ['name', 'questions', 'at'], true))
				{
				$faults[] = $where . ': `' . self::shown((string) $key) . '` is not part of a questions row. It has questions, at and name.';
				}
			}

		$file = $raw['questions'];

		if (!is_string($file) || !isset($files[$file]) || 'content/' . $file === $self)
			{
			$faults[] = $where . ': `questions` must name another file in the bundle\'s content/ folder; `' // word: a computer file
				. self::shown(is_string($file) ? $file : '?') . '` is not there.';

			return null;
			}

		$index = array_key_exists('at', $raw) ? self::earlier($raw['at'], $names, $where, '`at`', $faults) : null;

		if (!array_key_exists('at', $raw))
			{
			$faults[] = $where . ': a questions row needs `at`: the short name of the quiz they go into.';
			}

		if ($index === null)
			{
			return null;
			}

		$module   = (string) $out[$index]['module'];
		$manifest = (array) ($modules[$module]['manifest'] ?? []);
		$quiz     = $manifest['quiz_check']['quiz'] ?? null;
		$import   = $manifest['import'] ?? null;

		if (!is_array($import) || !is_string($quiz) || ($out[$index]['table'] ?? null) !== $quiz || isset($out[$index]['questions']))
			{
			$faults[] = $where . ': `at` names ' . $raw['at'] . ', which is not a quiz questions can be imported into (module.json'
				. ' `import`).';

			return null;
			}

		$qPlan = $modules[$module]['actions'][(string) ($import['questions'] ?? '')] ?? null;
		$cPlan = $modules[$module]['actions'][(string) ($import['choices'] ?? '')] ?? null;
		$qc    = (array) ($manifest['quiz_check'] ?? []);

		if (!is_array($qPlan) || !is_array($cPlan))
			{
			$faults[] = $where . ': `' . $module . '`\'s `import` names actions it does not have.';

			return null;
			}

		$length = static function (array $plan, string $column): ?array
			{
			$l = $plan['fields'][$column]['rules']['length'] ?? null;

			return is_array($l) && count($l) === 2 ? [(int) $l[0], (int) $l[1]] : null;
			};

		$reader = new QuestionReader(QuestionReader::MAX_BYTES, $length($qPlan, (string) ($qc['questions']['text'] ?? '')),
			$length($cPlan, (string) ($qc['choices']['text'] ?? '')), static fn (int $max): int => 0);

		try
			{
			$read = $reader->read((string) @file_get_contents($files[$file]), $file);
			}
		catch (ImportRefused $e)
			{
			$faults[] = $where . ': content/' . $file . ': ' . $e->getMessage();

			return null;
			}

		if ($read->drawn())
			{
			$faults[] = $where . ': content/' . $file . ' is a QuizJS pair list, whose wrong choices are drawn at random. Give each'
				. ' question its four choices.';
			}

		foreach (array_slice($read->refused, 0, 5) as $r)
			{
			$faults[] = $where . ': content/' . $file . ', ' . $r['where'] . ': ' . $r['reason'];
			}

		if ($read->questions === [])
			{
			$faults[] = $where . ': content/' . $file . ' holds no question that can come in.';
			}
		elseif (count($read->questions) > QuestionReader::MAX_QUESTIONS)
			{
			$faults[] = $where . ': content/' . $file . ' holds ' . count($read->questions) . ' questions; a quiz takes at most '
				. QuestionReader::MAX_QUESTIONS . ' at a time.';
			}

		if (count($faults) > $before)
			{
			return null;
			}

		$qLabel = (string) ($manifest['tables'][(string) ($qPlan['table'] ?? '')]['plural'] ?? 'Questions');
		$cLabel = (string) ($manifest['tables'][(string) ($cPlan['table'] ?? '')]['plural'] ?? 'Choices');
		$q      = count($read->questions);
		$c      = 0;

		foreach ($read->questions as $question)
			{
			$c += count($question['choices']);
			}

		return ['module' => $module, 'questions' => $file, 'at' => $index, 'table' => $quiz, 'read' => $read->toArray(),
			'makes' => [$qLabel => $q, $cLabel => $c]];
		}

	/**
	 * The index of the earlier row a short name names, or null (the fault
	 * said).
	 *
	 * @param array<string,int> $names
	 * @param list<string> $faults
	 */
	private static function earlier(mixed $name, array $names, string $where, string $what, array &$faults): ?int
		{
		if (!is_string($name) || !isset($names[$name]))
			{
			$faults[] = $where . ': ' . $what . ' must be the short name of an earlier row; `' . self::shown(is_string($name) ? $name : '?')
				. '` is not one.';

			return null;
			}

		return $names[$name];
		}

	/**
	 * The tables whose pages place $action's form: the `row` of each page in
	 * module.json whose sheet says {part form <action>}.
	 *
	 * @param array<string,mixed> $module
	 * @return list<string>
	 */
	private static function formTables(array $module, string $action): array
		{
		$out = [];

		foreach ((array) ($module['manifest']['pages'] ?? []) as $page)
			{
			$row   = $page['row'] ?? null;
			$sheet = $page['sheet'] ?? null;

			if (!is_string($row) || !is_string($sheet) || preg_match(ModuleManifest::PAGE_SHEET, $sheet) !== 1)
				{
				continue;
				}

			$text = (string) @file_get_contents($module['dir'] . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR
				. str_replace('/', DIRECTORY_SEPARATOR, $sheet));

			if (preg_match('/\{part\s+form\s+' . preg_quote($action, '/') . '\s*\}/', $text) === 1 && !in_array($row, $out, true))
				{
				$out[] = $row;
				}
			}

		return $out;
		}

	/** An `id` field's `one_of` table, or null. */
	private static function oneOf(array $field): ?string
		{
		$o = $field['rules']['one_of'] ?? null;

		if (is_string($o))
			{
			return $o;
			}

		if (is_array($o))
			{
			$t = $o['table'] ?? ($o[0] ?? null);

			return is_string($t) ? $t : null;
			}

		return null;
		}

	/** A JSON value from $pos; RangeException where it stops being one. */
	private static function value(string $t, int &$pos, int $len, int $depth): void
		{
		if ($depth > 64 || $pos >= $len)
			{
			throw new \RangeException();
			}

		$ch = $t[$pos];

		if ($ch === '{' || $ch === '[')
			{
			$close = $ch === '{' ? '}' : ']';
			$pos++;
			self::skip($t, $pos, $len);

			if ($pos < $len && $t[$pos] === $close)
				{
				$pos++;

				return;
				}

			while (true)
				{
				if ($close === '}')
					{
					if ($pos >= $len || $t[$pos] !== '"')
						{
						throw new \RangeException();
						}

					self::string($t, $pos, $len);
					self::skip($t, $pos, $len);

					if ($pos >= $len || $t[$pos] !== ':')
						{
						throw new \RangeException();
						}

					$pos++;
					self::skip($t, $pos, $len);
					}

				self::value($t, $pos, $len, $depth + 1);
				self::skip($t, $pos, $len);

				if ($pos < $len && $t[$pos] === ',')
					{
					$pos++;
					self::skip($t, $pos, $len);
					continue;
					}

				if ($pos < $len && $t[$pos] === $close)
					{
					$pos++;

					return;
					}

				throw new \RangeException();
				}
			}

		if ($ch === '"')
			{
			self::string($t, $pos, $len);

			return;
			}

		foreach (['true', 'false', 'null'] as $word)
			{
			if (substr($t, $pos, strlen($word)) === $word)
				{
				$pos += strlen($word);

				return;
				}
			}

		if (preg_match('/-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $t, $m, 0, $pos) === 1)
			{
			$pos += strlen($m[0]);

			return;
			}

		throw new \RangeException();
		}

	/** A JSON string from $pos (at its opening quote). */
	private static function string(string $t, int &$pos, int $len): void
		{
		$pos++;

		while ($pos < $len)
			{
			$ch = $t[$pos];

			if ($ch === '"')
				{
				$pos++;

				return;
				}

			if ($ch === "\n" || ord($ch) < 0x20)
				{
				throw new \RangeException();
				}

			$pos += $ch === '\\' ? 2 : 1;
			}

		throw new \RangeException();
		}

	/** Past spaces, tabs and line breaks. */
	private static function skip(string $t, int &$pos, int $len): void
		{
		while ($pos < $len && strpos(" \t\r\n", $t[$pos]) !== false)
			{
			$pos++;
			}
		}

	/** A name from a content file, safe in a message. */
	private static function shown(string $name): string
		{
		$name = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $name);

		return strlen($name) > 60 ? substr($name, 0, 60) . '...' : $name;
		}

	/** @return array{content:null,faults:list<string>} */
	private static function refused(string $why): array
		{
		return ['content' => null, 'faults' => [$why]];
		}
	}
