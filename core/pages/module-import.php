<?php
declare(strict_types=1);

/**
 * "Import questions" (M2 Part 6; M2-Q11 A, P6-Q1 to Q5 A): core's page for
 * one quiz of a module whose module.json says `import`, under the quiz row's
 * own address. Inside RequireLogin.
 *
 *   GET  /projects/{id}/rows/{module}/{table}/{row}/import    the page                    module_import_page   (step 6a)
 *   POST /projects/{id}/rows/{module}/{table}/{row}/import    a file: read it, the review  module_import_read   (steps 6b, 6c)
 *                                                             a token: the review again,
 *                                                             or the confirm               module_import_confirm (step 6c)
 *
 * Every check is ModulePages::importPage()'s, in its order, for every POST as
 * for the GET: the project (404), the module drawn and saying `import` with
 * {table} its quiz table (404), the quiz's own page on this kind of project
 * (404), the quiz a row the reader may see in this project (404), that page's
 * permission and the `allow` of both of `import`'s add actions (403). Nothing
 * from the address is printed: the quiz's title is read from its row, the
 * module's name from module.json.
 *
 * READ (step 6b). One file in the field `source`: at most 5 MB, or the site's
 * largest file if lower (P6-Q5 A), checked before it is read. QuestionReader
 * reads it with the add actions' own lengths; a whole-file refusal, or more
 * than QuestionReader::MAX_QUESTIONS (140 since step 6c's timing; 200 in
 * P6-Q5 A) with no categories to choose among, is shown above the form
 * (422). Otherwise the file and what was read are kept in storage/imports/
 * under a random token (ImportStore, an hour at most).
 *
 * THE REVIEW (step 6c). Drawn after the read, and again for a POST with the
 * token and `step` = review (the categories ticked anew). Nothing is saved:
 *   - the format and title; how many questions come in, each one that cannot
 *     by its place, text and reason, the skipped, the feedback not kept
 *   - a file's categories, each with its counts and a tick box (all ticked
 *     at first, P6-Q4 A); only ticked ones come in, at most
 *     QuestionReader::MAX_QUESTIONS (140)
 *   - the questions that would come in with their choices, the right one
 *     marked and every drawn choice of a QuizJS pair list marked as drawn
 *     (open at once for a pair list, so each is seen before anything is saved)
 *   - Part 5's writing checks (Verbs\QuizCheck) for those questions alone,
 *     and, when the quiz already holds questions, for the whole quiz as it
 *     would be after the import; warnings never stop an import
 *   - "imported before": the same file (its SHA-256) into the same quiz,
 *     who and when, the counts and the categories taken then; the confirm
 *     then needs "Import it again" ticked
 * A token is found only for its own account and person, within the hour, and
 * only for this project, module and quiz; otherwise 422 and "read it again".
 *
 * THE CONFIRM (step 6c, `step` = confirm). The ticked categories' questions,
 * refused when none or more than 200, or when imported before and not ticked
 * again (each 422, the review drawn again with the reason). Then
 * ModulePages::importSave(): every question through the module's question
 * action and every choice through its choice action, in one step, all or
 * nothing, each field rule, permission and log line applying, with core's
 * record and its one Site-log line. A refusal draws the review again (422)
 * with nothing saved; otherwise the kept file is removed and the page says
 * what was saved (200). Posting the same confirm again finds no token.
 */

use Bfm\Core\Deps;
use Bfm\Core\Files\FileName;
use Bfm\Core\Files\FileLimits;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Modules\Import\ImportRefused;
use Bfm\Core\Modules\Import\ImportStore;
use Bfm\Core\Modules\Import\QuestionReader;
use Bfm\Core\Modules\Import\ReadQuestions;
use Bfm\Core\Modules\Verbs\QuizCheck;

require_once __DIR__ . '/module-pages.php';

if (!function_exists('module_import_page'))
	{
	function module_import_page(Request $request, Deps $deps): Response
		{
		// A 404 or 403 is thrown and answered as the site answers those; rows that
		// cannot be read throw too, and the site's error page says so.
		return module_import_render($deps, module_import_check($request, $deps), null);
		}
	}

if (!function_exists('module_import_check'))
	{
	/**
	 * ModulePages::importPage() for the address's quiz (404 or 403 thrown).
	 *
	 * @return array<string,mixed>
	 */
	function module_import_check(Request $request, Deps $deps): array
		{
		return $deps->modulePages()->importPage(
			(int) $request->route('id', '0'),
			(string) $request->route('module', ''),
			(string) $request->route('table', ''),
			(int) $request->route('row', '0'),
			);
		}
	}

if (!function_exists('module_import_store'))
	{
	function module_import_store(): ImportStore
		{
		return ImportStore::forPackage(dirname(__DIR__, 2));
		}
	}

if (!function_exists('module_import_read'))
	{
	/** The POST: with a token, the review again or the confirm (6c); else read the uploaded file and keep it (6b). */
	function module_import_read(Request $request, Deps $deps): Response
		{
		$imp   = module_import_check($request, $deps);
		$token = (string) ($request->post('token') ?? '');

		if ($token !== '')
			{
			return module_import_confirm($request, $deps, $imp, $token);
			}

		$entry = $request->files('source');

		if (!is_array($entry) || !is_string($entry['tmp_name'] ?? null) || !is_int($entry['error'] ?? null) || !is_string($entry['name'] ?? null)
			|| $entry['error'] === UPLOAD_ERR_NO_FILE)
			{
			return module_import_render($deps, $imp, 'Choose one file to import.', 422); // word: a computer file
			}

		$max = module_import_max($deps);

		if ($entry['error'] === UPLOAD_ERR_INI_SIZE || $entry['error'] === UPLOAD_ERR_FORM_SIZE)
			{
			return module_import_render($deps, $imp, QuestionReader::tooLarge($max), 422);
			}

		if ($entry['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($entry['tmp_name']))
			{
			return module_import_render($deps, $imp, 'The file did not arrive whole. Try again.', 422); // word: a computer file
			}

		return module_import_take($deps, $imp, $entry['tmp_name'], $entry['name']);
		}
	}

if (!function_exists('module_import_max'))
	{
	/** P6-Q5 A: 5 MB a file, or the site's largest file if lower. */
	function module_import_max(Deps $deps): int
		{
		return max(1, min(QuestionReader::MAX_BYTES, $deps->files()->maxUploadBytes()));
		}
	}

if (!function_exists('module_import_take'))
	{
	/**
	 * Reads one file that arrived (the POST, after PHP's own upload checks; the
	 * self-tests call this with a file of their own), keeps it, and draws the
	 * review with every category ticked. $path is read only after its size is
	 * checked.
	 *
	 * @param array<string,mixed> $imp ModulePages::importPage()
	 */
	function module_import_take(Deps $deps, array $imp, string $path, string $name, ?\Closure $pick = null): Response
		{
		$max  = module_import_max($deps);
		$size = @filesize($path);

		if ($size === false)
			{
			return module_import_render($deps, $imp, 'The file did not arrive whole. Try again.', 422); // word: a computer file
			}

		if ($size > $max)
			{
			return module_import_render($deps, $imp, QuestionReader::tooLarge($max), 422);
			}

		$bytes = (string) @file_get_contents($path);
		$clean = FileName::clean($name);
		$len   = $imp['lengths'] ?? [];

		try
			{
			$read = (new QuestionReader($max, $len['question'] ?? null, $len['choice'] ?? null, $pick))->read($bytes, $clean);
			}
		catch (ImportRefused $e)
			{
			return module_import_render($deps, $imp, $e->getMessage(), 422);
			}

		$over = $read->overLimit(QuestionReader::MAX_QUESTIONS);

		if ($over !== null)
			{
			return module_import_render($deps, $imp, $over, 422);
			}

		$user  = $deps->user();
		$token = module_import_store()->keep($bytes, [
			'account' => $deps->accountId(),
			'user'    => $user !== null ? $user->id : 0,
			'project' => (int) ($imp['project'] ?? 0),
			'module'  => (string) $imp['module'],
			'quiz'    => (int) $imp['quiz']['id'],
			'name'    => $clean,
			], $read);

		$rec = ['token' => $token, 'name' => $clean, 'sha256' => hash('sha256', $bytes)];

		return module_import_render($deps, $imp, null, 200, module_import_review($deps, $imp, $rec, $read, array_keys($read->categories())));
		}
	}

if (!function_exists('module_import_confirm'))
	{
	/**
	 * A POST with the token of a kept file (step 6c): `step` = review draws
	 * the review again with the categories ticked now; `step` = confirm saves.
	 *
	 * @param array<string,mixed> $imp ModulePages::importPage()
	 */
	function module_import_confirm(Request $request, Deps $deps, array $imp, string $token): Response
		{
		$store = module_import_store();
		$user  = $deps->user();
		$rec   = $store->find($token, $deps->accountId(), $user !== null ? $user->id : 0);

		if ($rec === null || ($rec['project'] ?? null) !== (int) ($imp['project'] ?? 0) || ($rec['module'] ?? null) !== (string) $imp['module']
			|| ($rec['quiz'] ?? null) !== (int) $imp['quiz']['id'] || !is_array($rec['read'] ?? null))
			{
			$gone = 'The file read for this page is no longer kept (it is kept for an hour) or was read by someone else.'; // word: a computer file

			return module_import_render($deps, $imp, $gone . ' Choose it and read it again.', 422);
			}

		$read   = ReadQuestions::fromArray($rec['read']);
		$ticked = module_import_ticked($read, $request->postArray('categories'));
		$step   = (string) ($request->post('step') ?? '');

		if ($step !== 'confirm')
			{
			return module_import_render($deps, $imp, null, 200, module_import_review($deps, $imp, $rec, $read, $ticked));
			}

		$chosen = module_import_chosen($read, $ticked);
		$again  = $request->post('again') === '1';
		$error  = null;

		if ($chosen === [])
			{
			$error = 'No question would come in. Tick at least one category that holds questions.';
			}
		elseif (count($chosen) > QuestionReader::MAX_QUESTIONS)
			{
			$error = 'The ticked categories hold ' . count($chosen) . ' questions; at most ' . QuestionReader::MAX_QUESTIONS . ' can be imported at'
				. ' once. Split the file, or untick categories and import the rest next time.'; // word: a computer file
			}
		elseif (!$again && $deps->modulePages()->importBefore((string) $imp['module'], (int) $imp['quiz']['id'], (string) $rec['sha256']) !== null)
			{
			$error = 'This file was imported into this quiz before. Tick "Import it again" to bring its questions in once more.'; // word: a computer file
			}

		if ($error !== null)
			{
			return module_import_render($deps, $imp, $error, 422, module_import_review($deps, $imp, $rec, $read, $ticked));
			}

		$names = array_keys($read->categories());
		$taken = count($names) > 1 || ($names !== [] && $names[0] !== '') ? array_values(array_map('strval', $ticked)) : [];
		$in    = array_fill_keys(array_map('strval', $ticked), true);

		try
			{
			$done = $deps->modulePages()->importSave((int) $imp['project'], (string) $imp['module'], (string) $request->route('table', ''),
				(int) $imp['quiz']['id'], $chosen, [
				'sha256'     => (string) $rec['sha256'],
				'name'       => (string) $rec['name'],
				'refused'    => count(array_filter($read->refused, static fn (array $x): bool => isset($in[(string) $x['category']]))),
				'skipped'    => count(array_filter($read->skipped, static fn (array $x): bool => isset($in[(string) $x['category']]))),
				'categories' => $taken,
				]);
			}
		catch (ImportRefused $e)
			{
			return module_import_render($deps, $imp, $e->getMessage(), 422, module_import_review($deps, $imp, $rec, $read, $ticked));
			}

		$store->remove($token);

		return module_import_render($deps, $imp, null, 200, null, $done + ['name' => (string) $rec['name']]);
		}
	}

if (!function_exists('module_import_ticked'))
	{
	/**
	 * The categories ticked, by name, from the posted tick boxes (each box's
	 * value is the category's place in the file's list, from 0). A file with
	 * no categories to choose among is taken whole.
	 *
	 * @param array<mixed> $posted
	 * @return list<string>
	 */
	function module_import_ticked(ReadQuestions $read, array $posted): array
		{
		$names = array_map('strval', array_keys($read->categories()));

		if (count($names) <= 1 && ($names === [] || $names[0] === ''))
			{
			return $names;
			}

		$out = [];

		foreach ($posted as $v)
			{
			if (is_string($v) && preg_match('/\A(0|[1-9][0-9]{0,5})\z/', $v) === 1 && isset($names[(int) $v]))
				{
				$out[(int) $v] = $names[(int) $v];
				}
			}

		ksort($out);

		return array_values($out);
		}
	}

if (!function_exists('module_import_chosen'))
	{
	/**
	 * The questions of the ticked categories, in the file's order.
	 *
	 * @param list<string> $ticked
	 * @return list<array<string,mixed>>
	 */
	function module_import_chosen(ReadQuestions $read, array $ticked): array
		{
		$in = array_fill_keys($ticked, true);

		return array_values(array_filter($read->questions, static fn (array $q): bool => isset($in[(string) $q['category']])));
		}
	}

if (!function_exists('module_import_review'))
	{
	/**
	 * What the review shows (step 6c; see the header).
	 *
	 * @param array<string,mixed> $imp ModulePages::importPage()
	 * @param array<string,mixed> $rec token, name, sha256 (ImportStore::find, or what take() kept)
	 * @param list<string>        $ticked
	 * @return array<string,mixed>
	 */
	function module_import_review(Deps $deps, array $imp, array $rec, ReadQuestions $read, array $ticked): array
		{
		$in     = array_fill_keys($ticked, true);
		$chosen = module_import_chosen($read, $ticked);
		$cats   = [];
		$i      = 0;

		foreach ($read->categories() as $name => $c)
			{
			$cats[] = ['index' => $i++, 'name' => $name === '' ? 'No category' : (string) $name, 'ticked' => isset($in[(string) $name])] + $c;
			}

		$choose = count($cats) > 1 || ($cats !== [] && $cats[0]['name'] !== 'No category');
		$asked  = static fn (array $q): array => ['title' => (string) $q['text'], 'choices' => array_map(static fn (array $c): array
			=> ['text' => (string) $c['text'], 'correct' => (bool) $c['right']], (array) $q['choices'])];
		$new    = array_map($asked, $chosen);
		$whole  = null;

		if ((int) $imp['questions'] > 0 && $chosen !== [])
			{
			$whole = QuizCheck::html(QuizCheck::check(array_merge($deps->modulePages()->quizQuestions((string) $imp['module'],
				(int) $imp['quiz']['id']), $new)));
			}

		$before = $deps->modulePages()->importBefore((string) $imp['module'], (int) $imp['quiz']['id'], (string) $rec['sha256']);

		if ($before !== null)
			{
			$before['when'] = substr($before['at'], 0, 16) . ' UTC';
			$before['taken'] = array_map(static fn (string $c): string => $c === '' ? 'No category' : $c, $before['categories']);
			}

		$shown = static fn (array $x): bool => !$choose || isset($in[(string) $x['category']]);

		return [
			'token'      => (string) $rec['token'],
			'name'       => (string) $rec['name'],
			'format'     => $read->formatName(),
			'title'      => $read->title,
			'questions'  => count($read->questions),
			'chosen'     => count($chosen),
			'refused'    => array_values(array_filter($read->refused, $shown)),
			'skipped'    => array_values(array_filter($read->skipped, $shown)),
			'feedback'   => count(array_filter($chosen, static fn (array $q): bool => !empty($q['feedback']))),
			'drawn'      => $read->drawn(),
			'categories' => $choose ? $cats : [],
			'list'       => $chosen,
			'over'       => count($chosen) > QuestionReader::MAX_QUESTIONS,
			'checkNew'   => $chosen === [] ? null : QuizCheck::html(QuizCheck::check($new)),
			'checkWhole' => $whole,
			'before'     => $before,
			];
		}
	}

if (!function_exists('module_import_render'))
	{
	/**
	 * The import page: a refusal above the form ($error) or none; the review
	 * of a kept file ($kept, module_import_review); or what a confirm saved
	 * ($done: questions, choices, first, last, name).
	 *
	 * @param array<string,mixed>      $imp  ModulePages::importPage()
	 * @param array<string,mixed>|null $kept
	 * @param array<string,mixed>|null $done
	 */
	function module_import_render(Deps $deps, array $imp, ?string $error, int $status = 200, ?array $kept = null, ?array $done = null): Response
		{
		$response = Response::html($deps->view()->render('projects/module-import', [
			'head'  => $imp['head'],
			'tab'   => 'module',
			'imp'   => $imp,
			'error' => $error,
			'limit' => FileLimits::words(module_import_max($deps)),
			'most'  => QuestionReader::MAX_QUESTIONS,
			'kept'  => $kept,
			'done'  => $done,
			]));

		return $status === 200 ? $response : $response->withStatus($status);
		}
	}

if (!function_exists('module_import_summary'))
	{
	/**
	 * What was read from a file, in counts (step 6b; the review grows from
	 * it): its format and title, how many questions come in, the ones that
	 * cannot with each line and reason, the skipped, how many had feedback,
	 * the categories with their counts, and whether wrong choices were drawn.
	 *
	 * @return array<string,mixed>
	 */
	function module_import_summary(ReadQuestions $read): array
		{
		$cats = [];

		foreach ($read->categories() as $name => $c)
			{
			$cats[] = ['name' => $name === '' ? 'No category' : $name] + $c;
			}

		return [
			'format'     => $read->formatName(),
			'title'      => $read->title,
			'questions'  => count($read->questions),
			'refused'    => $read->refused,
			'skipped'    => $read->skipped,
			'feedback'   => $read->feedback(),
			'drawn'      => $read->drawn(),
			'categories' => count($cats) > 1 || ($cats !== [] && $cats[0]['name'] !== 'No category') ? $cats : [],
			];
		}
	}
