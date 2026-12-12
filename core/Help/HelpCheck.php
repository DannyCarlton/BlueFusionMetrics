<?php
declare(strict_types=1);

namespace Bfm\Core\Help;

/**
 * Rule 17 of bin/template-check.php, the user guide (U1 Part 1f; U1-Q12 A):
 * core's help folder held to what HelpService needs, so a page never links to
 * a topic that is not there. A module's help is held to the same at its
 * upload (ModuleCheck::helpFaults).
 *
 *   - help/topics.json reads (HelpLibrary::readIndex);
 *   - every topic it names is a file help/<topic>.md that reads (a title
 *     line, UTF-8, at most 64 KB), and every .md file in help/ is named;
 *   - the seven words are placeholders, in the files and in the groups'
 *     titles and "for" lines (HelpLibrary::wordFaults);
 *   - each technical word is explained where a page first uses it, outside
 *     a "For a technical helper" section (HelpLibrary::termFaults, E2 Part
 *     4b-3; core's help only, not a module's upload);
 *   - every help: link names one of core's topics (core never names a
 *     module's: core never references modules), every site: link a path of
 *     the site;
 *   - every GET route is in `routes` or `none`, and both name only routes
 *     there are: a page added later without a topic fails the check;
 *   - a topic's tour lines (T1 Part 1, help/tutorial.md) read, each step's
 *     page is a GET route, and they are left out of the checks above
 *     (HelpLibrary::tour, withoutTour).
 */
final class HelpCheck
	{
	/**
	 * @param list<string> $getRoutes every GET route's name (not fallbacks: a module's pages are its own)
	 * @return array{faults: list<string>, topics: int}
	 */
	public static function core(string $basePath, array $getRoutes): array
		{
		$dir    = rtrim($basePath, '/\\') . '/help';
		$faults = [];
		$text   = @file_get_contents($dir . '/topics.json');

		if (!is_string($text))
			{
			return ['faults' => ['help/topics.json is not there: every page\'s Help link needs it.'], 'topics' => 0];
			}

		$json = json_decode($text);

		if ($json === null && json_last_error() !== JSON_ERROR_NONE)
			{
			return ['faults' => ['help/topics.json is not JSON: ' . json_last_error_msg() . '.'], 'topics' => 0];
			}

		$read = HelpLibrary::readIndex($json, null);

		if ($read['index'] === null)
			{
			return ['faults' => $read['faults'], 'topics' => 0];
			}

		$index  = $read['index'];
		$topics = [];

		foreach ($index['groups'] as $g)
			{
			foreach (HelpLibrary::wordFaults($g['title'] . "\n" . $g['for']) as $f)
				{
				$faults[] = 'help/topics.json group ' . $g['name'] . ' (its title, then its "for" line): ' . $f;
				}

			foreach ($g['topics'] as $t)
				{
				$topics[$t] = true;
				}
			}

		foreach (glob($dir . '/*.md') ?: [] as $file)
			{
			if (!isset($topics[basename($file, '.md')]))
				{
				$faults[] = 'help/' . basename($file) . ' is in no group of help/topics.json.';
				}
			}

		foreach (array_keys($topics) as $t)
			{
			$where = 'help/' . $t . '.md';
			$body  = @file_get_contents($dir . '/' . $t . '.md');

			if (!is_string($body))
				{
				$faults[] = $where . ' is named in help/topics.json and is not there.';
				continue;
				}

			$r = HelpLibrary::readTopic($body, $where);

			if ($r['title'] === null)
				{
				array_push($faults, ...$r['faults']);
				continue;
				}

			foreach (HelpLibrary::tourFaults($body, $getRoutes) as $f)
				{
				$faults[] = $where . ' (the tour) ' . $f;
				}

			$body = HelpLibrary::withoutTour(HelpLibrary::lines($body));

			foreach (HelpLibrary::wordFaults($body) as $f)
				{
				$faults[] = $where . ' ' . $f;
				}

			foreach (HelpLibrary::termFaults($body) as $f)
				{
				$faults[] = $where . ' ' . $f;
				}

			foreach (HelpLibrary::links($body) as [$form, $to, $line])
				{
				$at = $where . ' line ' . $line . ': [...](' . $form . ':' . $to . ')';

				if ($form === 'site' && HelpLibrary::sitePath($to) === null)
					{
					$faults[] = $at . ' is not a path of the site (/account, /projects).';
					}
				elseif ($form === 'help' && str_contains($to, '/'))
					{
					$faults[] = $at . ' names a module\'s help; core\'s help names only its own topics (core never references modules).';
					}
				elseif ($form === 'help' && !isset($topics[$to]))
					{
					$faults[] = $at . ' names no topic of help/topics.json.';
					}
				}
			}

		$known = array_flip($getRoutes);

		foreach ($getRoutes as $route)
			{
			if (!isset($index['routes'][$route]) && !in_array($route, $index['none'], true))
				{
				$faults[] = 'help/topics.json: the page `' . $route . '` has no topic in `routes`, and is not in `none`.';
				}
			}

		foreach (array_merge(array_keys($index['routes']), $index['none']) as $route)
			{
			if (!isset($known[$route]))
				{
				$faults[] = 'help/topics.json names the route `' . $route . '`, which core/routes.php does not have.';
				}
			}

		return ['faults' => $faults, 'topics' => count($topics)];
		}

	/**
	 * Rule 18 of bin/template-check.php (T1 Part 2): the tour's marks. Every
	 * data-tour mark the steps of help/tutorial.md name (on=, and each fill=
	 * mark) is on some template in core/templates, and every data-tour mark
	 * on a template is named by a step, so a restyle that drops a button's
	 * mark fails the check instead of breaking the tour quietly. A mark is
	 * written data-tour="name", or data-tour=name inside {{ }}.
	 *
	 * @return array{faults: list<string>, marks: int}
	 */
	public static function tourMarks(string $basePath): array
		{
		$base = rtrim($basePath, '/\\');
		$text = @file_get_contents($base . '/help/' . HelpService::TOUR_TOPIC . '.md');

		if (!is_string($text))
			{
			return ['faults' => ['help/' . HelpService::TOUR_TOPIC . '.md is not there: the tour has no steps.'], 'marks' => 0];
			}

		$named = [];

		foreach (HelpLibrary::tour($text)['steps'] as $list)
			{
			foreach ($list as $st)
				{
				if ($st['on'] !== null)
					{
					$named[$st['on']] = true;
					}

				foreach ($st['fill'] as [$mark])
					{
					$named[$mark] = true;
					}
				}
			}

		$placed = [];
		$dir    = $base . '/core/templates';
		$walk   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

		foreach ($walk as $file)
			{
			if (!$file->isFile() || $file->getExtension() !== 'tpl')
				{
				continue;
				}

			$rel = 'core/templates/' . str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));

			if (preg_match_all('~data-tour="?([a-z][a-z0-9-]{0,39})~', (string) file_get_contents($file->getPathname()), $m) > 0)
				{
				foreach ($m[1] as $mark)
					{
					$placed[$mark][$rel] = true;
					}
				}
			}

		$faults = [];

		foreach (array_keys($named) as $mark)
			{
			if (!isset($placed[$mark]))
				{
				$faults[] = 'the tour\'s steps name the mark "' . $mark . '", and no template in core/templates has data-tour="' . $mark . '".';
				}
			}

		foreach ($placed as $mark => $files)
			{
			if (!isset($named[$mark]))
				{
				$faults[] = implode(', ', array_keys($files)) . ': data-tour="' . $mark . '" is named by no step of help/'
					. HelpService::TOUR_TOPIC . '.md (a mark left over, or a typing slip).';
				}
			}

		return ['faults' => $faults, 'marks' => count($named)];
		}

	/**
	 * Every GET route's name, from core/routes.php.
	 *
	 * @return list<string>
	 */
	public static function getRoutes(string $basePath): array
		{
		$router = new \Bfm\Core\Http\Router();
		((require rtrim($basePath, '/\\') . '/core/routes.php')())($router);

		return $router->names('GET');
		}
	}
