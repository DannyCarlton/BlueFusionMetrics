<?php
declare(strict_types=1);

/**
 * M1 self-test, section BH (M1 Part 18 step 28b; M1-P18-QUESTIONS-PROPOSED.md
 * P18-Q1 A): the two test modules, tests/modules/bfmtesta and bfmtestb
 * (bfmtestb needs bfmtesta), taken through their whole life through the real
 * Modules service, in a throwaway account the Modules page is told is the
 * site's first.
 *
 *   upload    each folder zipped as it stands and uploaded; the review names
 *             no fault; confirming makes every table (m_bfmtesta_note and its
 *             comment, tag, file and follow tables, question, choice,
 *             answer, attempt; m_bfmtestb_tally)
 *   setup     two projects (one of bfmtesta's kind), Pia a Contributor in the
 *             first, an item, the modules' permissions granted to the
 *             starting roles, notes, questions and choices written by hand
 *   on        bfmtestb refused while bfmtesta is off here; both on
 *   pages     (child `pages`, Olive) every page of both modules and every
 *             named point bfmtesta's plugin.cbs fills, through the real page
 *             functions: what each draws, escaped, only this project's rows;
 *             a row of another project at this project's address is 404
 *   saves     (child `writer`, Olive) add, a refused add, change, set, remove
 *             with its confirm page, a change to another project's row at
 *             this project's address (404), a question, a choice, a tally;
 *             (child `pupil`, Pia) report beside each question (in the
 *             background and the ordinary way), a choice not on the list,
 *             pick, another question's choice (422), an add and the setup
 *             page without the write permission (403). Each save: its row,
 *             its project, its person, one log line; each refusal: nothing
 *   jobs      (child `jobs`) Ned added to the project after switch-on:
 *             ModuleReactionJob::runAccount runs start_attempt once, as Ned,
 *             for Ned in the project, one log line; a second run hears
 *             nothing new. ModuleCleanupJob::runAccount: an attempt aged 31
 *             days removed, one aged 29 days and a new one kept
 *   off       bfmtesta refused while bfmtestb (which needs it) is on; then
 *             bfmtestb, then bfmtesta, off; every row of both kept; (child
 *             `off`, Olive) every page 404, nothing at any named point, no
 *             tab in the project's header
 *   delete    bfmtesta's data: refused before a download; downloaded
 *             (ModuleAdminService::download, its zip read back: README, a CSV
 *             for each table with the rows); then deleteData with the name
 *             typed: every row of every bfmtesta table here gone, the project
 *             of its kind plain again, its Site-log lines' names blanked;
 *             bfmtestb's rows untouched
 *   removal   bfmtesta refused while bfmtestb, which needs it, is on the
 *             site, and nothing changed; bfmtestb refused while its table
 *             holds a row, then its data downloaded and deleted, then removed:
 *             its table dropped, its folder deleted, its row "removed";
 *             then bfmtesta removed the same way, its setting and grants
 *             gone; module.removed logged twice; both backups listed
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BH <passed> <failed>". The engine holds one reader a process, and
 * the parent has started the checking engine, so each reader is a child: this
 * file run again with the child's name and a context file.
 */

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'pages', 'writer', 'pupil', 'jobs', 'off'], true))
	{
	echo "usage: m1-test-modules.php [pages|writer|pupil|jobs|off <context file>]\n";
	exit(2);
	}

// =========================================================== the children
if ($mode !== 'main')
	{
	if (PHP_SAPI !== 'cli')
		{
		http_response_code(403);
		exit("CLI only.\n");
		}

	$basePath = dirname(__DIR__);
	require $basePath . '/core/bootstrap.php';
	require_once $basePath . '/core/Template/helpers.php';

	foreach (['module-pages', 'projects', 'items', 'people', 'account', 'home'] as $pageFile)
		{
		require_once $basePath . '/core/pages/' . $pageFile . '.php';
		}

	$pass = 0;
	$fail = 0;

	$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, $mode): void
		{
		if ($ok)
			{
			$pass++;
			return;
			}

		$fail++;
		echo '  FAIL  BH ' . $mode . ': ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
		};

	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['user']))
		{
		echo 'BH-' . $mode . " 0 1\n";
		exit(1);
		}

	$cfg  = bfm_config();
	$app  = (string) ($cfg['app']['url'] ?? '');
	$A    = (int) $ctx['account'];
	$P    = (int) $ctx['project'];

	try
		{
		$c = new \Bfm\Core\Container();
		((require $basePath . '/core/services.php')($cfg))($c);
		$c->value('modules.dir', (string) $ctx['mods']);
		$tenant = $c->get(\Bfm\Core\Db\TenantContext::class);
		$tenant->bind($A);
		$sessions  = new \Bfm\Core\Auth\SessionStore($c->get(\PDO::class), $tenant, \Bfm\Core\Auth\AuthConfig::fromConfig([]));
		$new       = $sessions->create((int) $ctx['user'], 'browser', 'password', '192.0.2.9', 'm1-test-modules');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(\Bfm\Core\Auth\SessionContext::class)->bind($rec, $u);
		$deps = $c->get(\Bfm\Core\Deps::class);
		$pts  = $c->get(\Bfm\Core\Modules\ModulePoints::class);

		$req = static function (string $method, string $path, array $route = [], array $post = [], bool $asJson = false) use ($app)
			: \Bfm\Core\Http\Request
			{
			return (new \Bfm\Core\Http\Request($method, $path, [], $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10',
				'HTTP_USER_AGENT' => 'm1-test-modules'] + ($asJson ? ['HTTP_ACCEPT' => 'application/json'] : []), [], $app))
				->withRouteParams(array_map('strval', $route));
			};
		$hit = static function (callable $fn): array
			{
			try
				{
				$r = $fn();

				return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'),
					'json' => json_decode($r->body(), true), 'thrown' => ''];
				}
			catch (\Throwable $e)
				{
				$status = match (true)
					{
					$e instanceof \Bfm\Core\Http\NotFound   => 404,
					$e instanceof \Bfm\Core\Http\Forbidden  => 403,
					$e instanceof \Bfm\Core\Http\BadRequest => 400,
					default                                 => 0,
					};

				return ['status' => $status, 'body' => '', 'location' => '', 'json' => null,
					'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()];
				}
			};
		$site = static fn (string $module, string $path): array => $hit(static fn () => module_page_site(
			$req('GET', '/' . $module . ($path === '' ? '' : '/' . $path), ['module' => $module, 'path' => $path]), $deps));
		$page = static fn (string $module, string $path, int $project = 0): array => $hit(static fn () => module_page_project(
			$req('GET', '/projects/' . ($project ?: $P) . '/' . $module . '/' . $path, ['id' => $project ?: $P, 'module' => $module, 'path' => $path]),
			$deps));

		/** Each form the page drew: its hidden fields and its markup. */
		$forms = static function (string $html): array
			{
			$out = [];
			preg_match_all('~<form\b[^>]*>.*?</form>~s', $html, $m);

			foreach ($m[0] as $form)
				{
				preg_match_all('~<input\b(?=[^>]*\btype="hidden")[^>]*>~', $form, $hidden);
				$fields = [];

				foreach ($hidden[0] as $tag)
					{
					if (preg_match('~\bname="([^"]*)"~', $tag, $n) === 1 && preg_match('~\bvalue="([^"]*)"~', $tag, $v) === 1)
						{
						$fields[$n[1]] = html_entity_decode($v[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
						}
					}

				$out[] = ['fields' => $fields, 'html' => $form];
				}

			return $out;
			};
		$formsFor = static fn (string $html, string $action): array => array_values(array_filter($forms($html),
			static fn (array $f): bool => ($f['fields'][\Bfm\Core\Modules\ModuleForms::ACTION_FIELD] ?? '') === $action));
		$besides  = static fn (array $list): array => array_map(static fn (array $f): int
			=> (int) ($f['fields'][\Bfm\Core\Modules\ModuleForms::BESIDE_FIELD] ?? 0), $list);
		$config   = static fn (string $html): ?array => preg_match('~<script type="application/json" data-bfm-behaviors-config>(.*?)</script>~s',
			$html, $cm) === 1 ? json_decode($cm[1], true) : null;
		$bodyOf   = static function (array $r): string
			{
			$text = (string) preg_replace('/\s+/', ' ', strip_tags($r['body']));
			$at   = strpos($text, 'Nothing was saved');

			return $r['thrown'] . ' ' . substr($text, $at === false ? 0 : $at, 400);
			};
		$send     = static fn (string $module, string $path, array $fields, bool $asJson = false): array => $hit(static fn ()
			=> module_post_project($req('POST', '/projects/' . $P . '/' . $module . '/' . $path, ['id' => $P, 'module' => $module,
			'path' => $path], $fields, $asJson), $deps));
		$pdo      = $c->get(\PDO::class);
		$one      = static function (string $sql, array $p = []) use ($pdo): mixed
			{
			$s = $pdo->prepare($sql);
			$s->execute($p);

			return $s->fetchColumn();
			};
		$rowOf    = static function (string $table, int $id) use ($pdo, $A): array
			{
			$s = $pdo->prepare('SELECT * FROM `m_' . $table . '` WHERE account_id = ? AND id = ?');
			$s->execute([$A, $id]);

			return $s->fetch(\PDO::FETCH_ASSOC) ?: [];
			};
		$binned   = static fn (string $table, int $id): bool => ($rowOf($table, $id)['deleted_at'] ?? null) !== null;
		$lastId   = static fn (string $table): int => (int) $one('SELECT COALESCE(MAX(id), 0) FROM `m_' . $table . '` WHERE account_id = ?', [$A]);
		$lines    = static fn (string $action): int => (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = ?',
			[$A, $action]);
		/** A form's hidden fields from the page as drawn: the $n-th form of $action. */
		$fieldsOf = static fn (array $r, string $action, int $n = 0): array => $formsFor($r['body'], $action)[$n]['fields'] ?? [];
		$saved    = static fn (array $r): bool => $r['status'] === 303 || ($r['status'] === 200 && ($r['json']['ok'] ?? null) === true);

		if ($mode === 'pages')
			{
			$n1  = (int) $ctx['note'];
			$n2  = (int) $ctx['otherNote'];
			$qs  = array_map('intval', (array) $ctx['questions']);
			$chs = (array) $ctx['choices'];

			// ------------------------------------------------------ the site page
			$r = $site('bfmtesta', '');
			$b = $r['body'];
			$check('pages: the site page (Test board) draws in the site\'s frame', $r['status'] === 200 && str_contains($b, '<h1>Test board</h1>')
				&& str_contains($b, '</html>') && !str_contains($b, 'class="project-head"'), $bodyOf($r));
			$check('pages: ... $setting at its default, escaped', str_contains($b, '<p class="bfmtesta-greeting">Hello &lt;there&gt;</p>'), $bodyOf($r));
			$check('pages: ... the account\'s notes, titles escaped, in title order',
				preg_match('~<ul class="bfmtesta-board"><li>Elsewhere note</li><li>First &lt;note&gt;</li></ul>~', $b) === 1, $bodyOf($r));

			// ------------------------------------------------------ project pages
			$r = $page('bfmtesta', 'notes');
			$b = $r['body'];
			$check('pages: notes draws inside the project\'s header', $r['status'] === 200 && str_contains($b, 'class="project-head"')
				&& str_contains($b, '<h2>Test notes</h2>'), $bodyOf($r));
			$check('pages: ... this project\'s note, linked to its own page, not the other project\'s',
				str_contains($b, 'note/' . $n1 . '">First &lt;note&gt;</a>') && !str_contains($b, 'Elsewhere note'), $bodyOf($r));
			$check('pages: ... the add form', count($formsFor($b, 'add_note')) === 1);
			$check('pages: ... both modules\' tabs in the header (Test notes, Tally)', str_contains($b, '>Test notes<') && str_contains($b, '>Tally<'),
				$bodyOf($r));
			$check('pages: ... and what bfmtesta adds to project.tabs', str_contains($b, '<span class="bfmtesta-ptab">A ' . $P . '</span>'), $bodyOf($r));

			$r = $page('bfmtesta', 'note/' . $n1);
			$b = $r['body'];
			$check('pages: note/# draws its row: title escaped, body through |markdown', $r['status'] === 200
				&& str_contains($b, '<p class="title">First &lt;note&gt;</p>') && str_contains($b, '<strong>bold</strong>'), $bodyOf($r));
			$check('pages: ... its change, set and remove forms', count($formsFor($b, 'edit_note')) === 1 && count($formsFor($b, 'mark_done')) === 1
				&& count($formsFor($b, 'drop_note')) === 1);
			$check('pages: ... comments and files posting to the row\'s own address',
				str_contains($b, '/projects/' . $P . '/rows/bfmtesta/note/' . $n1 . '/'), $bodyOf($r));
			$r = $page('bfmtesta', 'note/' . $n2);
			$check('pages: note/# for the other project\'s note: 404', $r['status'] === 404, $r['status'] . ' ' . $bodyOf($r));
			$r = $page('bfmtesta', 'note/999999999');
			$check('pages: note/# for no such note: 404', $r['status'] === 404, $r['status'] . ' ' . $bodyOf($r));

			$r = $page('bfmtesta', 'setup');
			$check('pages: setup draws the question and choice forms', $r['status'] === 200 && count($formsFor($r['body'], 'add_question')) === 1
				&& count($formsFor($r['body'], 'add_choice')) === 1, $bodyOf($r));
			$adds = $formsFor($r['body'], 'add_choice')[0]['html'] ?? '';
			// P18-Q6 A: only this project's, though the reader may see the other's.
			$check('pages: ... the choice form lists this project\'s questions only', str_contains($adds, 'Q one') && str_contains($adds, 'Q two')
				&& !str_contains($adds, 'Q elsewhere'), $adds);

			$r   = $page('bfmtesta', 'drill');
			$b   = $r['body'];
			$cfg = $config($b);
			$check('pages: drill draws with its behaviors block (reveal, step, requeue, post)', $r['status'] === 200 && is_array($cfg)
				&& array_keys($cfg) === ['version', 'reveal', 'step', 'requeue', 'post'], $bodyOf($r) . json_encode($cfg));
			$check('pages: ... one report form beside each question, in position order', $besides($formsFor($b, 'report')) === $qs,
				json_encode($besides($formsFor($b, 'report'))) . ' want ' . json_encode($qs));

			$r     = $page('bfmtesta', 'quiz/1');
			$b     = $r['body'];
			$cfg   = $config($b);
			$picks = $formsFor($b, 'pick');
			$check('pages: quiz/# draws with step, post and check', $r['status'] === 200 && is_array($cfg)
				&& isset($cfg['step'], $cfg['post'], $cfg['check']), $bodyOf($r) . json_encode($cfg));
			$check('pages: ... one pick form beside each question', $besides($picks) === $qs, json_encode($besides($picks)));
			$check('pages: ... each listing only its own question\'s choices (`matching`)', count($picks) === 2
				&& str_contains($picks[0]['html'], $chs[0][0]) && str_contains($picks[0]['html'], $chs[0][1]) && !str_contains($picks[0]['html'], $chs[1][0])
				&& str_contains($picks[1]['html'], $chs[1][0]) && !str_contains($picks[1]['html'], $chs[0][0]),
				json_encode(array_column($picks, 'html')));

			$r = $page('bfmtestb', 'tally');
			$check('pages: bfmtestb\'s tally draws with its add form', $r['status'] === 200 && str_contains($r['body'], '<h2>Tally</h2>')
				&& count($formsFor($r['body'], 'add_tally')) === 1, $bodyOf($r));

			// ------------------------------------------------------ named points
			// home.tpl is drawn only to a visitor (home_show sends a person to the
			// project tree), so the point is drawn here by rendering the template
			// as home_show does, for this reader.
			$r = $hit(static fn () => \Bfm\Core\Http\Response::html($deps->view()->render('home', ['account' => $A, 'php' => PHP_VERSION,
				'sapi' => PHP_SAPI])));
			$check('points: home.blocks in the home template, with $setting, $reader and $account', $r['status'] === 200
				&& str_contains($r['body'], '<div class="bfmtesta-home"><p>Hello &lt;there&gt;, Olive Owner at BH test modules</p></div>'), $bodyOf($r));

			$r = $hit(static fn () => account_password_form($req('GET', '/account/password'), $deps));
			$check('points: account.tabs in the account pages\' tab bar', $r['status'] === 200
				&& str_contains($r['body'], '<a href="/bfmtesta" class="bfmtesta-acct">Test board</a>'), $bodyOf($r));

			$r = $hit(static fn () => project_show($req('GET', '/projects/' . $P, ['id' => $P]), $deps));
			$b = $r['body'];
			$check('points: project.sidebar with the kind\'s words and the `load project` set',
				$r['status'] === 200 && str_contains($b, '<div class="bfmtesta-side"><p>Pupils of this test course</p><ul><li>First &lt;note&gt;</li></ul></div>'),
				$bodyOf($r));
			$check('points: project.after from both modules', str_contains($b, '<p class="bfmtesta-after">After BH Course &amp; Co</p>')
				&& str_contains($b, '<p class="bfmtestb-after">B after BH Course &amp; Co</p>'), $bodyOf($r));
			$check('points: project.tabs on the project\'s own page', str_contains($b, '<span class="bfmtesta-ptab">A ' . $P . '</span>'));

			$item = (int) $ctx['item'];
			$r    = $hit(static fn () => item_show($req('GET', '/projects/' . $P . '/items/' . $item, ['id' => $P, 'item' => $item]), $deps));
			$check('points: item.sidebar and item.after on the item\'s page', $r['status'] === 200
				&& str_contains($r['body'], '<p class="bfmtesta-iside">Item Essay &lt;one&gt;</p>')
				&& str_contains($r['body'], '<p class="bfmtesta-iafter">After item ' . $item . ' in ' . $P . '</p>'), $bodyOf($r));

			$pia = (int) $ctx['pia'];
			$r   = $hit(static fn () => person_profile($req('GET', '/people/' . $pia, ['id' => $pia]), $deps));
			$check('points: person.details on a person\'s page', $r['status'] === 200
				&& str_contains($r['body'], '<p class="bfmtesta-person">Person Pia Pupil</p>'), $bodyOf($r));

			$check('pages: no fault drawing any of it', $pts->faults() === [], implode(' | ', $pts->faults()));
			}

		if ($mode === 'writer')
			{
			$olive = (int) $ctx['olive'];

			// ------------------------------------------------------------ add
			$f      = $fieldsOf($page('bfmtesta', 'notes'), 'add_note');
			$before = $lastId('bfmtesta_note');
			$r      = $send('bfmtesta', 'notes', $f + ['f_title' => 'x', 'f_body' => 'Too short a title.']);
			$check('saves: add refused for a title under 2 characters: the page again, 422, nothing written', $r['status'] === 422
				&& $lastId('bfmtesta_note') === $before && $lines('bfmtesta.note.added') === 0, $r['status'] . ' ' . $bodyOf($r));

			$r  = $send('bfmtesta', 'notes', $f + ['f_title' => 'Second <note>', 'f_body' => 'Two.']);
			$id = $lastId('bfmtesta_note');
			$nr = $rowOf('bfmtesta_note', $id);
			$check('saves: add: 303 back to notes, the row in this project, by Olive, one log line', $r['status'] === 303
				&& str_contains($r['location'], '/projects/' . $P . '/bfmtesta/notes') && $id > $before && ($nr['title'] ?? '') === 'Second <note>'
				&& (int) ($nr['course'] ?? 0) === $P && (int) ($nr['added_by_id'] ?? 0) === $olive && $lines('bfmtesta.note.added') === 1,
				$r['status'] . ' ' . $r['location'] . ' ' . json_encode($nr) . $r['thrown']);

			// --------------------------------------------------------- change
			$at = 'note/' . $id;
			$r  = $send('bfmtesta', $at, $fieldsOf($page('bfmtesta', $at), 'edit_note') + ['f_title' => 'Second note, changed',
				'f_body' => 'Changed.']);
			$nr = $rowOf('bfmtesta_note', $id);
			$check('saves: change: 303, the row changed, one log line', $r['status'] === 303 && ($nr['title'] ?? '') === 'Second note, changed'
				&& ($nr['body'] ?? '') === 'Changed.' && $lines('bfmtesta.note.changed') === 1, $r['status'] . ' ' . json_encode($nr) . $r['thrown']);

			// ------------------------------------------------------------ set
			$r = $send('bfmtesta', $at, $fieldsOf($page('bfmtesta', $at), 'mark_done') + ['f_done' => '1']);
			$check('saves: set: 303, done, one log line', $r['status'] === 303 && (int) ($rowOf('bfmtesta_note', $id)['done'] ?? 0) === 1
				&& $lines('bfmtesta.note.done') === 1, $r['status'] . ' ' . $bodyOf($r));

			// -------------------------------------- another project's row here
			$n2 = (int) $ctx['otherNote'];
			$r  = $send('bfmtesta', 'note/' . $n2, $fieldsOf($page('bfmtesta', $at), 'edit_note') + ['f_title' => 'Taken over', 'f_body' => '']);
			$check('saves: change to another project\'s note at this project\'s address: 404, unchanged', $r['status'] === 404
				&& ($rowOf('bfmtesta_note', $n2)['title'] ?? '') === 'Elsewhere note' && $lines('bfmtesta.note.changed') === 1,
				$r['status'] . ' ' . $bodyOf($r));
			$r  = $send('bfmtesta', 'note/' . $n2, $fieldsOf($page('bfmtesta', $at), 'drop_note') + ['_confirm' => '1']);
			$check('saves: remove of another project\'s note at this project\'s address: 404, still there', $r['status'] === 404
				&& $rowOf('bfmtesta_note', $n2) !== [] && !$binned('bfmtesta_note', $n2), $r['status'] . ' ' . $bodyOf($r));

			// --------------------------------------------- remove, confirmed
			$fd = $fieldsOf($page('bfmtesta', $at), 'drop_note');
			$r  = $send('bfmtesta', $at, $fd);
			$check('saves: remove asks first: a confirm page with its own confirm form, the row still there', $r['status'] === 200
				&& str_contains($r['body'], 'name="_confirm" value="1"') && !$binned('bfmtesta_note', $id)
				&& $lines('bfmtesta.note.removed') === 0, $r['status'] . ' ' . $bodyOf($r));
			$r = $send('bfmtesta', $at, $fd + ['_confirm' => '1']);
			$check('saves: remove confirmed: 303 to notes (after_remove), the row in the bin, one log line', $r['status'] === 303
				&& str_contains($r['location'], '/projects/' . $P . '/bfmtesta/notes') && $binned('bfmtesta_note', $id)
				&& $lines('bfmtesta.note.removed') === 1, $r['status'] . ' ' . $r['location'] . $r['thrown']);

			// -------------------------------------------- questions, choices
			$setup = $page('bfmtesta', 'setup');
			$r     = $send('bfmtesta', 'setup', $fieldsOf($setup, 'add_question') + ['f_title' => 'Q three', 'f_position' => '3']);
			$qr    = $rowOf('bfmtesta_question', $lastId('bfmtesta_question'));
			$check('saves: a question: 303, in this project, one log line', $r['status'] === 303 && ($qr['title'] ?? '') === 'Q three'
				&& (int) ($qr['position'] ?? 0) === 3 && (int) ($qr['course'] ?? 0) === $P && $lines('bfmtesta.question.added') === 1,
				$r['status'] . ' ' . json_encode($qr) . $bodyOf($r));
			$q1 = (int) $ctx['questions'][0];
			$r  = $send('bfmtesta', 'setup', $fieldsOf($setup, 'add_choice') + ['f_question' => (string) $q1, 'f_text' => 'Choice 1c']);
			$cr = $rowOf('bfmtesta_choice', $lastId('bfmtesta_choice'));
			$check('saves: a choice for a question: 303, in this project, one log line', $r['status'] === 303 && ($cr['text'] ?? '') === 'Choice 1c'
				&& (int) ($cr['question'] ?? 0) === $q1 && (int) ($cr['course'] ?? 0) === $P && $lines('bfmtesta.choice.added') === 1,
				$r['status'] . ' ' . json_encode($cr) . $bodyOf($r));
			$r = $send('bfmtesta', 'setup', $fieldsOf($setup, 'add_choice') + ['f_question' => '999999999', 'f_text' => 'Choice nowhere']);
			$check('saves: a choice for no such question: 422, nothing written', $r['status'] === 422 && $lines('bfmtesta.choice.added') === 1,
				$r['status'] . ' ' . $bodyOf($r));
			$r = $send('bfmtesta', 'setup', $fieldsOf($setup, 'add_choice') + ['f_question' => (string) $ctx['otherQuestion'], 'f_text' => 'Choice across']);
			$check('saves: a choice for another project\'s question Olive may see (P18-Q6 A): 422, nothing written', $r['status'] === 422
				&& $lines('bfmtesta.choice.added') === 1, $r['status'] . ' ' . $bodyOf($r));

			// ------------------------------------------------------- bfmtestb
			$r  = $send('bfmtestb', 'tally', $fieldsOf($page('bfmtestb', 'tally'), 'add_tally') + ['f_label' => 'Tally one']);
			$tr = $rowOf('bfmtestb_tally', $lastId('bfmtestb_tally'));
			$check('saves: bfmtestb\'s tally: 303, in this project, one log line', $r['status'] === 303 && ($tr['label'] ?? '') === 'Tally one'
				&& (int) ($tr['course'] ?? 0) === $P && $lines('bfmtestb.tally.added') === 1, $r['status'] . ' ' . json_encode($tr) . $bodyOf($r));
			}

		if ($mode === 'pupil')
			{
			$pia  = (int) $ctx['pia'];
			$qs   = array_map('intval', (array) $ctx['questions']);
			$cids = (array) $ctx['choiceIds'];
			$mine = static fn (): int => (int) $one('SELECT COUNT(*) FROM m_bfmtesta_answer WHERE account_id = ? AND person_id = ?', [$A, $pia]);

			// --------------------------------------------------------- report
			$drill = $page('bfmtesta', 'drill');
			$r     = $send('bfmtesta', 'drill', $fieldsOf($drill, 'report', 0) + ['f_knew' => 'no'], true);
			$ar    = $rowOf('bfmtesta_answer', $lastId('bfmtesta_answer'));
			$check('saves: report beside the first question, in the background: 200 {ok: true}, Pia\'s, for that question, this project',
				$r['status'] === 200 && ($r['json']['ok'] ?? null) === true && (int) ($ar['question'] ?? 0) === $qs[0] && ($ar['knew'] ?? '') === 'no'
				&& (int) ($ar['person_id'] ?? 0) === $pia && (int) ($ar['course'] ?? 0) === $P && $lines('bfmtesta.answer.added') === 1,
				$r['status'] . ' ' . $r['body'] . ' ' . json_encode($ar) . $r['thrown']);
			$r  = $send('bfmtesta', 'drill', $fieldsOf($drill, 'report', 1) + ['f_knew' => 'yes']);
			$ar = $rowOf('bfmtesta_answer', $lastId('bfmtesta_answer'));
			$check('saves: report beside the second, the ordinary way: 303, for that question', $r['status'] === 303
				&& (int) ($ar['question'] ?? 0) === $qs[1] && ($ar['knew'] ?? '') === 'yes' && $lines('bfmtesta.answer.added') === 2,
				$r['status'] . ' ' . json_encode($ar) . $r['thrown']);
			$n = $mine();
			$r = $send('bfmtesta', 'drill', $fieldsOf($drill, 'report', 0) + ['f_knew' => 'maybe'], true);
			$check('saves: report with a choice not on the list: 422 {ok: false}, nothing written', $r['status'] === 422
				&& ($r['json']['ok'] ?? null) === false && $mine() === $n && $lines('bfmtesta.answer.added') === 2, $r['status'] . ' ' . $r['body']);

			// ----------------------------------------------------------- pick
			$quiz = $page('bfmtesta', 'quiz/1');
			$r    = $send('bfmtesta', 'quiz/1', $fieldsOf($quiz, 'pick', 0) + ['f_choice' => (string) $cids[0][0]]);
			$ar   = $rowOf('bfmtesta_answer', $lastId('bfmtesta_answer'));
			$check('saves: pick one of the first question\'s choices: 303, Pia\'s, that choice, beside that question, one log line',
				$r['status'] === 303 && (int) ($ar['choice'] ?? 0) === (int) $cids[0][0] && (int) ($ar['question'] ?? 0) === $qs[0]
				&& (int) ($ar['person_id'] ?? 0) === $pia && $lines('bfmtesta.answer.picked') === 1, $r['status'] . ' ' . json_encode($ar) . $bodyOf($r));
			$n = $mine();
			$r = $send('bfmtesta', 'quiz/1', $fieldsOf($quiz, 'pick', 0) + ['f_choice' => (string) $cids[1][0]], true);
			$check('saves: pick, beside the first question, a choice of the second (`matching`): 422, nothing written', $r['status'] === 422
				&& $mine() === $n && $lines('bfmtesta.answer.picked') === 1, $r['status'] . ' ' . $r['body']);

			// ------------------------------------- without the write permission
			$before = $lastId('bfmtesta_note');
			$r      = $send('bfmtesta', 'notes', [\Bfm\Core\Modules\ModuleForms::ACTION_FIELD => 'add_note',
				\Bfm\Core\Modules\ModuleForms::OCCURRENCE_FIELD => '1', 'f_title' => 'Pia\'s note', 'f_body' => '']);
			$check('saves: add_note without bfmtesta.write: 403, nothing written', $r['status'] === 403 && $lastId('bfmtesta_note') === $before,
				$r['status'] . ' ' . $bodyOf($r));
			$r = $page('bfmtesta', 'setup');
			$check('saves: the setup page without bfmtesta.write: 403', $r['status'] === 403, $r['status'] . ' ' . $bodyOf($r));
			// P18-Q7 A: a form whose `allow` she does not hold draws nothing.
			$r = $page('bfmtesta', 'notes');
			$check('saves: no add form drawn on notes for her (P18-Q7 A), the notes still listed', $r['status'] === 200
				&& $formsFor($r['body'], 'add_note') === [] && str_contains($r['body'], 'First &lt;note&gt;'), $bodyOf($r));
			$r = $page('bfmtesta', 'note/' . (int) $ctx['note']);
			$check('saves: ... nor the change, set and remove forms on a note', $r['status'] === 200 && $formsFor($r['body'], 'edit_note') === []
				&& $formsFor($r['body'], 'mark_done') === [] && $formsFor($r['body'], 'drop_note') === [], $bodyOf($r));
			$r = $page('bfmtesta', 'drill');
			$check('saves: ... while the report forms she may send are drawn', count($formsFor($r['body'], 'report')) === count($qs) + 1, $bodyOf($r)); // + Olive's Q three
			}

		if ($mode === 'jobs')
			{
			$ned  = (int) $ctx['ned'];
			$pia  = (int) $ctx['pia'];
			$jobs = [];

			foreach ($c->get(\Bfm\Core\Cron\JobRegistry::class)->all() as $job)
				{
				$jobs[$job->name()] = $job;
				}

			$check('jobs: both module jobs are BFM Cron jobs', isset($jobs['modules.reactions'], $jobs['modules.cleanups']), implode(', ', array_keys($jobs)));

			$attempts = static function () use ($pdo, $A): array
				{
				$s = $pdo->prepare('SELECT id, pupil, course, added_by_id FROM m_bfmtesta_attempt WHERE account_id = ? ORDER BY id');
				$s->execute([$A]);

				return array_map(static fn (array $r): array => array_map('intval', $r), $s->fetchAll(\PDO::FETCH_ASSOC));
				};

			// ------------------------------------------------------ reaction
			$out = $jobs['modules.reactions']->runAccount($A);
			$check('jobs: the reaction ran once (Ned added), nothing refused', ($out['ran'] ?? null) === 1 && ($out['refused'] ?? null) === 0
				&& array_key_exists('fault', $out) && $out['fault'] === null, json_encode($out));
			$rows = $attempts();
			$check('jobs: ... start_attempt as Ned: an attempt for Ned, in the project, added by Ned', count($rows) === 1
				&& $rows[0]['pupil'] === $ned && $rows[0]['course'] === $P && $rows[0]['added_by_id'] === $ned, json_encode($rows));
			$check('jobs: ... one log line', $lines('bfmtesta.attempt.started') === 1);
			$out = $jobs['modules.reactions']->runAccount($A);
			$check('jobs: a second run hears nothing new', ($out['ran'] ?? null) === 0 && count($attempts()) === 1, json_encode($out));

			// ------------------------------------------------------ clean-up
			$pdo->prepare('INSERT INTO m_bfmtesta_attempt (account_id, pupil, course, added_by_id, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
				->execute([$A, $pia, $P, $pia]);
			$fresh = (int) $pdo->lastInsertId();
			$pdo->prepare('INSERT INTO m_bfmtesta_attempt (account_id, pupil, course, added_by_id, created_at)'
				. ' VALUES (?, ?, ?, ?, UTC_TIMESTAMP() - INTERVAL 29 DAY)')->execute([$A, $pia, $P, $pia]);
			$young = (int) $pdo->lastInsertId();
			$pdo->prepare('UPDATE m_bfmtesta_attempt SET created_at = UTC_TIMESTAMP() - INTERVAL 31 DAY WHERE account_id = ? AND id = ?')
				->execute([$A, $rows[0]['id'] ?? 0]);

			$out = $jobs['modules.cleanups']->runAccount($A);
			$check('jobs: the clean-up looked at one table and removed one row', ($out['tables'] ?? null) === 1 && ($out['removed'] ?? null) === 1
				&& array_key_exists('fault', $out) && $out['fault'] === null, json_encode($out));
			$left = array_column($attempts(), 'id');
			$check('jobs: ... the attempt aged 31 days gone; 29 days and today kept', $left === [$fresh, $young]
				&& !in_array($rows[0]['id'] ?? 0, $left, true), json_encode($left));
			}

		if ($mode === 'off')
			{
			$n1 = (int) $ctx['note'];

			foreach ([['site', 'bfmtesta', ''], ['project', 'bfmtesta', 'notes'], ['project', 'bfmtesta', 'note/' . $n1],
				['project', 'bfmtesta', 'setup'], ['project', 'bfmtesta', 'drill'], ['project', 'bfmtesta', 'quiz/1'], ['project', 'bfmtestb', 'tally']]
				as [$kind, $module, $path])
				{
				$r = $kind === 'site' ? $site($module, $path) : $page($module, $path);
				$check('off: ' . $module . '/' . $path . ' is 404', $r['status'] === 404, $r['status'] . ' ' . $bodyOf($r));
				}

			$r = $hit(static fn () => \Bfm\Core\Http\Response::html($deps->view()->render('home', ['account' => $A, 'php' => PHP_VERSION,
				'sapi' => PHP_SAPI])));
			$check('off: nothing at home.blocks', $r['status'] === 200 && !str_contains($r['body'], 'bfmtesta-'), $bodyOf($r));
			$r = $hit(static fn () => account_password_form($req('GET', '/account/password'), $deps));
			$check('off: nothing at account.tabs', $r['status'] === 200 && !str_contains($r['body'], 'bfmtesta-'), $bodyOf($r));
			$r = $hit(static fn () => project_show($req('GET', '/projects/' . $P, ['id' => $P]), $deps));
			$check('off: the project page: nothing at project.tabs, .sidebar or .after from either module, no module tab',
				$r['status'] === 200 && !str_contains($r['body'], 'bfmtesta-') && !str_contains($r['body'], 'bfmtestb-')
				&& !str_contains($r['body'], '>Test notes<') && !str_contains($r['body'], '>Tally<'), $bodyOf($r));
			$item = (int) $ctx['item'];
			$r    = $hit(static fn () => item_show($req('GET', '/projects/' . $P . '/items/' . $item, ['id' => $P, 'item' => $item]), $deps));
			$check('off: nothing at item.sidebar or item.after', $r['status'] === 200 && !str_contains($r['body'], 'bfmtesta-'), $bodyOf($r));
			$pia = (int) $ctx['pia'];
			$r   = $hit(static fn () => person_profile($req('GET', '/people/' . $pia, ['id' => $pia]), $deps));
			$check('off: nothing at person.details', $r['status'] === 200 && !str_contains($r['body'], 'bfmtesta-'), $bodyOf($r));
			$check('off: no fault drawing any of it', $pts->faults() === [], implode(' | ', $pts->faults()));
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'BH-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$LIFE          = 'BH';
$LIFE_IDS      = ['bfmtesta', 'bfmtestb'];
$LIFE_SETTINGS = ['bfmtesta_greeting'];
$LIFE_EVENTS   = [];

foreach ($LIFE_IDS as $lifeId)
	{
	$lifeJson = json_decode((string) file_get_contents(__DIR__ . '/modules/' . $lifeId . '/module.json'), true);

	foreach ((array) ($lifeJson['log'] ?? []) as $lifeLine)
		{
		$LIFE_EVENTS[] = (string) ($lifeLine['name'] ?? '');
		}
	}

require __DIR__ . '/m1-life-harness.php';

use Bfm\Core\Items\ItemService;
use Bfm\Core\Modules\ModuleRefused;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;

/** A test module's folder as path => contents, the way its zip holds it. */
$folder = static function (string $id) use ($basePath): array
	{
	$root = $basePath . '/tests/modules/' . $id;
	$out  = [];
	$it   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

	foreach ($it as $f)
		{
		if ($f->isFile())
			{
			$rel       = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
			$out[$rel] = (string) file_get_contents($f->getPathname());
			}
		}

	ksort($out);

	return $out;
	};

/** A reader in a process of its own (this file run again): true when it passed. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ABH-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m1-test-modules.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return false;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return (int) $m[2] === 0;
	};

/** The site's caches of the test modules' sheets and facts (the children draw with the real storage). */
$dropCaches = static function () use ($basePath, $rmTree, $LIFE_IDS): void
	{
	foreach ($LIFE_IDS as $id)
		{
		$rmTree($basePath . '/storage/cache/sheets/' . $id);

		foreach (glob($basePath . '/storage/cache/modules/' . $id . '*') ?: [] as $f)
			{
			is_dir($f) ? $rmTree($f) : @unlink($f);
			}
		}
	};

try
	{
	$dropCaches();

	// ============================================================ setup
	[$A, $keys] = $newAccount('BH test modules');
	$first      = $A;
	$olive      = $addUser($A, $keys, 'olive@bh.local', 'Olive Owner', true);
	$pia        = $addUser($A, $keys, 'pia@bh.local', 'Pia Pupil', false);
	$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (?, ?, ?, NOW())', [$A, $pia, $keys['basic']]);
	$tok        = $login($olive, $A);

	// ============================================================ upload
	foreach (['bfmtesta', 'bfmtestb'] as $id)
		{
		$files = $folder($id);
		$check('upload: ' . $id . '\'s folder read (module.json, install.cbs, actions.cbs, plugin.cbs ...)',
			isset($files['module.json'], $files['install.cbs'], $files['actions.cbs'], $files['plugin.cbs']), implode(',', array_keys($files)));

		$done  = null;
		$why   = '';

		try
			{
			$done = $upload($tok, $A, $id, $files);
			}
		catch (ModuleRefused $e)
			{
			$why = implode(' | ', $e->faults);
			}
		catch (\Throwable $e)
			{
			$why = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
			}

		$check('upload: ' . $id . ' uploaded and confirmed with no fault', is_array($done) && $why === '', $why !== '' ? $why : json_encode($done));
		}

	$tablesOf = static fn (string $id): array => $q("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND table_name LIKE 'm\\_" . $id . "\\_%' ORDER BY table_name")->fetchAll(\PDO::FETCH_COLUMN);
	$made = $tablesOf('bfmtesta');

	foreach (['m_bfmtesta_note', 'm_bfmtesta_note_comments', 'm_bfmtesta_note_files', 'm_bfmtesta_note_tags', 'm_bfmtesta_note_follows',
		'm_bfmtesta_question', 'm_bfmtesta_choice', 'm_bfmtesta_answer', 'm_bfmtesta_attempt'] as $t)
		{
		$check('upload: confirming made ' . $t, in_array($t, $made, true), implode(',', $made));
		}

	$check('upload: confirming made m_bfmtestb_tally', $tablesOf('bfmtestb') === ['m_bfmtestb_tally'], implode(',', $tablesOf('bfmtestb')));

	// ======================================================= setup, part 2
	// Projects, members and an item before either module is on, so the
	// reactions' cursor (set at switch-on, P11-Q3 A) hears none of it.
	$levels = [['name' => 'Unit', 'plural' => 'Units']];
	$P      = $as($tok, $A)->get(ProjectService::class)->create(['name' => 'BH Course & Co', 'levels' => $levels], null);
	$P2     = $as($tok, $A)->get(ProjectService::class)->create(['name' => 'BH Elsewhere', 'levels' => $levels], null);
	$as($tok, $A)->get(MembershipService::class)->add($P, $pia, $keys['contributor']);
	$item   = $as($tok, $A)->get(ItemService::class)->create($P, null, ['title' => 'Essay <one>'], [])[0];
	$q('UPDATE projects SET kind = ? WHERE account_id = ? AND id = ?', ['bfmtesta_course', $A, $P]);

	foreach ([
		'full'        => ['bfmtesta.see', 'bfmtesta.write', 'bfmtesta.see_all', 'bfmtestb.see'],
		'lead'        => ['bfmtesta.see', 'bfmtesta.write', 'bfmtesta.see_all', 'bfmtestb.see'],
		'contributor' => ['bfmtesta.see', 'bfmtestb.see'],
		'restricted'  => ['bfmtesta.see', 'bfmtestb.see'],
		'basic'       => ['bfmtesta.board'],
		'admin'       => ['bfmtesta.board'],
		] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$A, $keys[$role], $perm]);
			}
		}

	$row = static fn (string $table, array $values): int => $fill('m_bfmtesta_' . $table, ['account_id' => $A, 'added_by_id' => $olive] + $values);
	$n1  = $row('note', ['title' => 'First <note>', 'body' => 'Some **bold** words.', 'done' => 0, 'course' => $P]);
	$n2  = $row('note', ['title' => 'Elsewhere note', 'body' => 'Not here.', 'done' => 0, 'course' => $P2]);
	// Written out of order, so `order position` is seen.
	$q2  = $row('question', ['title' => 'Q two', 'position' => 2, 'course' => $P]);
	$q1  = $row('question', ['title' => 'Q one', 'position' => 1, 'course' => $P]);
	$qx  = $row('question', ['title' => 'Q elsewhere', 'position' => 1, 'course' => $P2]);
	$ch  = [];

	foreach ([[$q1, ['Choice 1a', 'Choice 1b']], [$q2, ['Choice 2a', 'Choice 2b']]] as $k => [$qid, $texts])
		{
		foreach ($texts as $i => $text)
			{
			$ch[$k][$text] = $row('choice', ['question' => $qid, 'text' => $text, 'correct' => $i === 0 ? 1 : 0, 'course' => $P]);
			}
		}

	// ================================================================ on
	$why = $refusal(static fn () => $svc($tok, $A)->switchOn('bfmtestb'));
	$check('on: bfmtestb refused while bfmtesta is off here', $why !== [] || $svc($tok, $A)->switchOn('bfmtestb') === false, json_encode($why));
	$check('on: bfmtesta switched on', $svc($tok, $A)->switchOn('bfmtesta') === true);
	$check('on: then bfmtestb', $svc($tok, $A)->switchOn('bfmtestb') === true);

	$context = ['account' => $A, 'mods' => $mods, 'project' => $P, 'otherProject' => $P2, 'item' => $item, 'pia' => $pia, 'olive' => $olive,
		'note' => $n1, 'otherNote' => $n2, 'questions' => [$q1, $q2], 'otherQuestion' => $qx,
		'choices' => [array_keys($ch[0]), array_keys($ch[1])], 'choiceIds' => [array_values($ch[0]), array_values($ch[1])]];

	// ============================================================= pages
	$child('pages', ['user' => $olive] + $context);

	// ============================================================= saves
	$child('writer', ['user' => $olive] + $context);
	$child('pupil', ['user' => $pia] + $context);

	// ============================================================== jobs
	$ned = $addUser($A, $keys, 'ned@bh.local', 'Ned New', false);
	$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (?, ?, ?, NOW())', [$A, $ned, $keys['basic']]);
	$as($tok, $A)->get(MembershipService::class)->add($P, $ned, $keys['contributor']);
	$child('jobs', ['user' => $olive, 'ned' => $ned] + $context);

	// =============================================================== off
	$counts = static function () use ($one, $A): array
		{
		$out = [];

		foreach (['bfmtesta_note', 'bfmtesta_question', 'bfmtesta_choice', 'bfmtesta_answer', 'bfmtesta_attempt', 'bfmtestb_tally'] as $t)
			{
			$out[$t] = (int) $one('SELECT COUNT(*) FROM `m_' . $t . '` WHERE account_id = ?', [$A]);
			}

		return $out;
		};
	$before = $counts();
	$why    = $refusal(static fn () => $svc($tok, $A)->switchOff('bfmtesta'));
	$check('off: bfmtesta refused while bfmtestb, which needs it, is on', $has($why, '`bfmtestb` needs `bfmtesta`'), json_encode($why));
	$check('off: bfmtestb switched off', $svc($tok, $A)->switchOff('bfmtestb') === true);
	$check('off: then bfmtesta', $svc($tok, $A)->switchOff('bfmtesta') === true);
	$check('off: every row of both kept', $counts() === $before && min($before) > 0, json_encode($counts()));
	$child('off', ['user' => $olive] + $context);

	// ============================================================ delete
	$why = $svc($tok, $A)->deletePlan('bfmtesta')['refused'] ?? [];
	$check('delete: refused before a download in this login', $has($why, 'Download its data first'), json_encode($why));

	$d   = $svc($tok, $A)->download('bfmtesta', PW, '192.0.2.10');
	$m   = fopen('php://memory', 'w+b');
	($d['write'])($m);
	rewind($m);
	$zip = $readZip((string) stream_get_contents($m));
	$csv = static function (string $table) use ($zip): string
		{
		foreach ($zip as $name => $bytes)
			{
			if (str_ends_with((string) $name, 'tables/' . $table . '.csv'))
				{
				return (string) $bytes;
				}
			}

		return '';
		};
	$check('delete: the download holds README.txt and a CSV for each of its tables', array_filter(array_keys($zip),
		static fn ($n): bool => str_ends_with((string) $n, 'README.txt')) !== []
		&& $csv('note') !== '' && $csv('question') !== '' && $csv('choice') !== '' && $csv('answer') !== '' && $csv('attempt') !== '',
		implode(', ', array_keys($zip)));
	$check('delete: ... the notes CSV holds the notes, binned one too', str_contains($csv('note'), 'First <note>')
		&& str_contains($csv('note'), 'Second note, changed') && str_contains($csv('note'), 'Elsewhere note'), substr($csv('note'), 0, 600));
	$check('delete: ... no table of bfmtestb', $csv('tally') === '');
	$check('delete: with the download nothing refuses', ($svc($tok, $A)->deletePlan('bfmtesta')['refused'] ?? ['?']) === [],
		json_encode($svc($tok, $A)->deletePlan('bfmtesta')['refused'] ?? null));

	$tallies = $counts()['bfmtestb_tally'];
	$done    = false;

	for ($i = 0; $i < 5 && !$done; $i++)
		{
		$done = (bool) ($svc($tok, $A)->deleteData('bfmtesta', 'Test module A', PW, '192.0.2.10')['done'] ?? false);
		}

	$after = $counts();
	$check('delete: done', $done);
	$check('delete: every row of every bfmtesta table here gone', $after['bfmtesta_note'] === 0 && $after['bfmtesta_question'] === 0
		&& $after['bfmtesta_choice'] === 0 && $after['bfmtesta_answer'] === 0 && $after['bfmtesta_attempt'] === 0, json_encode($after));
	$check('delete: ... bfmtestb\'s rows untouched', $after['bfmtestb_tally'] === $tallies && $tallies > 0, json_encode($after));
	$check('delete: ... the project of its kind plain again', $one('SELECT kind FROM projects WHERE id = ?', [$P]) === null);
	$gone  = \Bfm\Core\Log\LogRetention::MODULE_DATA_GONE;
	$named = (int) $one("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action LIKE 'bfmtesta.%' AND target_name IS NOT NULL"
		. ' AND target_name <> ?', [$A, $gone]);
	$told  = (int) $one("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action LIKE 'bfmtesta.%'"
		. " AND (details LIKE '%First <note>%' OR details LIKE '%Second note%' OR details LIKE '%Choice 1c%')", [$A]);
	$check('delete: ... its Site-log lines\' names blanked, their values gone', $named === 0 && $told === 0
		&& $logged($A, 'bfmtesta.note.added') === 1, $named . ' named, ' . $told . ' with values');

	// =========================================================== removal
	$state   = static fn (string $id): ?string => ($v = $one('SELECT state FROM modules WHERE id = ?', [$id])) === false ? null : (string) $v;
	$refused = static fn (string $id): array => (array) ($svc($tok, $A)->removePlan($id)['plan']['refused'] ?? ['?']);

	$why = $refused('bfmtesta');
	$check('removal: bfmtesta refused while bfmtestb, which needs it, is on the site: that and nothing else', $has($why, '`bfmtestb` needs it')
		&& count($why) === 1, json_encode($why));
	$why = $refusal(static fn () => $svc($tok, $A)->remove('bfmtesta', PW, '192.0.2.10'));
	$check('removal: ... the removal itself refused, nothing changed', $has($why, 'needs it') && $state('bfmtesta') === 'ready'
		&& $tablesOf('bfmtesta') !== [] && is_dir($mods . '/bfmtesta'), json_encode($why));

	$why = $refused('bfmtestb');
	$check('removal: bfmtestb refused while its table holds a row', $has($why, 'Its tables still hold 1 row'), json_encode($why));
	$d = $svc($tok, $A)->download('bfmtestb', PW, '192.0.2.10');
	$m = fopen('php://memory', 'w+b');
	($d['write'])($m);
	$check('removal: ... bfmtestb\'s data downloaded and deleted', (bool) ($svc($tok, $A)->deleteData('bfmtestb', 'Test module B', PW,
		'192.0.2.10')['done'] ?? false) && $counts()['bfmtestb_tally'] === 0);
	$check('removal: ... then nothing refuses it', $refused('bfmtestb') === [], json_encode($refused('bfmtestb')));

	$done = $svc($tok, $A)->remove('bfmtestb', PW, '192.0.2.10');
	$check('removal: bfmtestb removed: its table dropped, its folder deleted, its row removed', $tablesOf('bfmtestb') === []
		&& !is_dir($mods . '/bfmtestb') && $state('bfmtestb') === 'removed', json_encode($done));
	$check('removal: ... its grant gone', (int) $one("SELECT COUNT(*) FROM role_permissions WHERE permission LIKE 'bfmtestb.%'") === 0);
	$check('removal: ... then nothing refuses bfmtesta', $refused('bfmtesta') === [], json_encode($refused('bfmtesta')));

	$done = $svc($tok, $A)->remove('bfmtesta', PW, '192.0.2.10');
	$check('removal: bfmtesta removed: every table dropped, its folder deleted, its row removed', $tablesOf('bfmtesta') === []
		&& !is_dir($mods . '/bfmtesta') && $state('bfmtesta') === 'removed', json_encode($done));
	$check('removal: ... its setting and grants gone, its steps forgotten', (int) $one("SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'bfmtesta\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM role_permissions WHERE permission LIKE 'bfmtesta.%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM migrations WHERE module_id = 'bfmtesta'") === 0);
	$check('removal: ... module.removed logged twice', $logged($A, 'module.removed') === 2);
	$backups = array_values(array_filter($svc($tok, $A)->overview()['removed'] ?? [], static fn (array $b): bool
		=> str_starts_with((string) ($b['backup'] ?? ''), 'bfmtesta-') || str_starts_with((string) ($b['backup'] ?? ''), 'bfmtestb-')));
	$check('removal: ... both backups listed under Removed modules', count($backups) === 2, json_encode($backups));
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

$dropCaches();
$finish();
