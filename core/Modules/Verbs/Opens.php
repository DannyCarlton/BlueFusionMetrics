<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * `opens` (M2 Part 2 step 2a; M2-Q8 A): an add action's site word, taking
 * nothing. After the save the browser goes to the new row's own page instead
 * of back to the page the form was on ("Start" opens the new sitting).
 *
 * WHICH PAGE (page()): the module page whose `row` is the action's table.
 * When several pages have that `row`, module.json's `tables.<t>.page` says
 * which (the row's own page, as for comments and search); with none said,
 * there is no one page, and the upload check refuses the action.
 *
 *   at upload (ModuleCheck, opensAndFor())  a page to open, as above; every
 *            page placing the form of the same kind as it (a project page's
 *            address needs the project the form was posted in) and, on project
 *            pages, opening on every kind it opens on; a table with a `project`
 *            column filled `with <column> = $project.id`, so the new row is in
 *            the page's project (a row page answers 404 for another's); no
 *            reaction runs the action (a reaction has no browser)
 *   the save (ModulePages::write)  303 to the new row's page with "Saved.";
 *            sent in the background (`post`), the JSON answer carries `opens`,
 *            the page's address, and behaviors.js goes there
 *
 * Nothing here reads the database.
 */
final class Opens
	{
	public const NAME = 'opens';

	/** Whether an action says `opens`. */
	public static function says(array $action): bool
		{
		return isset($action['words'][self::NAME]);
		}

	/**
	 * The page a new row of $table opens on: [the page entry, null], or [null,
	 * the reason there is none] in plain words for the upload check.
	 *
	 * @param list<array<string,mixed>>   $pages  module.json's `pages`, as ModuleManifest reads them
	 * @param array<string,mixed>         $tables module.json's `tables`
	 * @return array{0:?array<string,mixed>,1:?string}
	 */
	public static function page(array $pages, array $tables, string $table): array
		{
		$rows = array_values(array_filter($pages, static fn (array $p): bool => ($p['row'] ?? null) === $table));

		if ($rows === [])
			{
			return [null, 'no page of this module has `row` `' . $table . '`, so a new row has no page of its own to open. Give one page'
				. ' "row": "' . $table . '".'];
			}

		$named = $tables[$table]['page'] ?? null;

		if (is_string($named) && $named !== '')
			{
			foreach ($rows as $p)
				{
				if ($p['path'] === $named)
					{
					return [$p, null];
					}
				}

			return [null, 'module.json\'s `tables` `' . $table . '` names the page `' . $named . '`, which is not one whose `row` is `'
				. $table . '`.'];
			}

		if (count($rows) > 1)
			{
			return [null, 'the pages ' . implode(', ', array_map(static fn (array $p): string => '`' . $p['path'] . '`', $rows))
				. ' all have `row` `' . $table . '`, so which one opens is not said. Name it in module.json: "tables": {"' . $table
				. '": {"page": "' . $rows[0]['path'] . '"}}.'];
			}

		return [$rows[0], null];
		}

	/** The new row's path within the module: the page's path with its number. */
	public static function path(array $page, int $rowId): string
		{
		return str_replace('#', (string) $rowId, (string) $page['path']);
		}
	}
