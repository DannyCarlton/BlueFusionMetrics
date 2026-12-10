{{-- "Import questions" for one quiz of a module whose module.json says
     `import` (M2 Part 6, M2-Q11 A, P6-Q1 to Q5 A; default theme). Opened
     from the quiz's own page ({part import}); ModulePages::importPage made
     every check. Data:
       $head, $tab  for projects/head (tab 'module': no core tab is current)
       $imp         ModulePages::importPage(): module, name (the module's),
                    quiz (id, title), questions (how many it holds now),
                    back (the quiz's page), action (this page's address)
       $error       a refusal shown above the form, or null
       $limit       the largest file, in words ("5 MB": 5 MB, or the site's
                    largest file if lower)
       $most        questions an import at most (QuestionReader::MAX_QUESTIONS:
                    140, lowered from 200 by step 6c's timing)
       $kept        the review of a kept file (step 6c,
                    module_import_review): token, name, format, title,
                    questions (how many the file brings), chosen (how many
                    the ticked categories bring), refused and skipped (each:
                    where, text, reason or skipped; the ticked categories'),
                    feedback, drawn, categories (index, name, ticked,
                    questions, refused, skipped; [] for a file without any to
                    choose), list (the chosen questions: where, text, choices
                    with text and right, drawn), over (more than $most),
                    checkNew and checkWhole (Verbs\QuizCheck::html for the
                    questions coming in, and for the whole quiz after; null
                    when there is none), before (an earlier import of the
                    same file into this quiz: when, who, questions, taken;
                    or null); else null
       $done        what a confirm saved: questions, choices, first, last
                    (the positions given), name; else null
     The upload form posts a file to this page's own address, which reads and
     keeps it and draws the review. The review's form posts the token back
     with the ticked categories: "Look again" (step=review) draws the review
     again; "Import" (step=confirm) saves, all or nothing. Nothing is saved
     before that. --}}
@extends('layout')

@section('title', 'Import questions: ' . $imp['quiz']['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Import questions</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($done !== null)
	<section class="import-done" role="status">
		<h3>Imported from {{ $done['name'] }}</h3>
		<p>Saved {{ $done['questions'] === 1 ? '1 question' : $done['questions'] . ' questions' }} and {{ $done['choices'] === 1 ? '1 choice' : $done['choices'] . ' choices' }} into the quiz, numbered {{ $done['first'] }} to {{ $done['last'] }}. The site no longer keeps the file you chose.</p> {{-- word: a computer file --}}
		<p><a href="{{ $imp['back'] }}">Back to the quiz</a></p>
	</section>
	@endif

	@if ($kept !== null)
	<section class="import-read" data-import-token="{{ $kept['token'] }}">
		<h3>What was read from {{ $kept['name'] }}</h3>
		<p>Read as {{ $kept['format'] }}{{ $kept['title'] !== '' ? ': ' . $kept['title'] : '' }}. {{ $kept['questions'] === 1 ? '1 question' : $kept['questions'] . ' questions' }} can come in{{ $kept['refused'] !== [] ? '; ' . count($kept['refused']) . ' cannot' : '' }}{{ $kept['skipped'] !== [] ? '; ' . count($kept['skipped']) . ' skipped (text with no answers)' : '' }}.</p>
		@if ($kept['drawn'])
		<p>Each question's three wrong choices were drawn from other lines' answers. Each one is marked "drawn" in the list below; look them over before saving.</p>
		@endif
		@if ($kept['feedback'] > 0)
		<p>{{ $kept['feedback'] === 1 ? '1 question had' : $kept['feedback'] . ' questions had' }} feedback, which is not kept.</p>
		@endif
		@if ($kept['before'] !== null)
		<div class="import-before" role="note">
			<p><strong>This file was imported into this quiz before</strong>: on {{ $kept['before']['when'] }} by {{ $kept['before']['who'] }}, {{ $kept['before']['questions'] === 1 ? '1 question' : $kept['before']['questions'] . ' questions' }}{{ $kept['before']['taken'] !== [] ? ', from the categories ' . implode(', ', $kept['before']['taken']) : '' }}. Importing it again adds its questions a second time.</p> {{-- word: a computer file --}}
		</div>
		@endif
		@if ($kept['refused'] !== [])
		<h4>Not brought in</h4>
		<ul class="import-refused">
			@foreach ($kept['refused'] as $x)
			<li><strong>{{ ucfirst($x['where']) }}</strong>{{ $x['text'] !== '' ? ' ("' . mb_strimwidth($x['text'], 0, 80, '...', 'UTF-8') . '")' : '' }}: {{ $x['reason'] }}.</li>
			@endforeach
		</ul>
		@endif

		<form method="post" action="{{ $imp['action'] }}" class="import-review">
			@csrf
			<input type="hidden" name="token" value="{{ $kept['token'] }}">
			@if ($kept['categories'] !== [])
			<fieldset class="import-categories">
				<legend>Categories</legend>
				@foreach ($kept['categories'] as $c)
				<div class="form-check"><label class="form-check-label"><input type="checkbox" class="form-check-input" name="categories[]" value="{{ $c['index'] }}" {{ $c['ticked'] ? 'checked' : '' }}> {{ $c['name'] }}: {{ $c['questions'] }} can come in{{ $c['refused'] > 0 ? ', ' . $c['refused'] . ' cannot' : '' }}</label></div>
				@endforeach
			</fieldset>
			<p class="hint">Only the ticked categories come in, at most {{ $most }} questions at a time. "Look again" draws this page again for the ticked ones.</p>
			@endif
			<p class="import-count">{{ $kept['chosen'] === 1 ? '1 question' : $kept['chosen'] . ' questions' }} would come in, numbered after the {{ $imp['questions'] === 1 ? '1 question' : $imp['questions'] . ' questions' }} the quiz holds now.</p>
			@if ($kept['over'])
			<p class="warning">That is more than {{ $most }}. Untick categories to bring the rest in next time.</p>
			@endif
			@if ($kept['list'] !== [])
			<details class="import-questions"{{ $kept['drawn'] ? ' open' : '' }}>
				<summary>The questions that would come in ({{ count($kept['list']) }})</summary>
				<ol>
					@foreach ($kept['list'] as $q)
					<li><span class="import-where">{{ ucfirst($q['where']) }}:</span> {{ $q['text'] }}
						<ul class="import-choices">
							@foreach ($q['choices'] as $ch)
							<li>{{ $ch['text'] }}{{ $ch['right'] ? ' (the right answer)' : ($q['drawn'] ? ' (drawn)' : '') }}</li>
							@endforeach
						</ul>
					</li>
					@endforeach
				</ol>
			</details>
			@endif
			@if ($kept['checkNew'] !== null)
			<h4>Writing checks for the questions coming in</h4>
			{!! $kept['checkNew'] !!} {{-- raw: Verbs\QuizCheck::html(), which escapes every question's words --}}
			@endif
			@if ($kept['checkWhole'] !== null)
			<h4>Writing checks for the whole quiz after the import</h4>
			{!! $kept['checkWhole'] !!} {{-- raw: Verbs\QuizCheck::html(), which escapes every question's words --}}
			@endif
			@if ($kept['checkNew'] !== null)
			<p class="hint">These are warnings only; they never stop an import.</p>
			@endif
			@if ($kept['before'] !== null)
			<div class="form-check"><label class="form-check-label"><input type="checkbox" class="form-check-input" name="again" value="1"> Import it again</label></div>
			@endif
			<div class="button-row">
				<button type="submit" name="step" value="confirm" class="btn btn-primary">Import {{ $kept['chosen'] === 1 ? '1 question' : $kept['chosen'] . ' questions' }}</button>
				@if ($kept['categories'] !== [])
				<button type="submit" name="step" value="review" class="btn btn-secondary btn-sm">Look again with these categories</button>
				@endif
				<a class="btn-link-plain" href="{{ $imp['back'] }}">Back to the quiz</a>
			</div>
		</form>
		<p class="sub">Nothing has been saved to the quiz. The questions are saved only when you press "Import".</p>
	</section>
	@endif

	<p>Into the quiz <strong>{{ $imp['quiz']['title'] }}</strong> ({{ $imp['name'] }}), which holds {{ $imp['questions'] === 1 ? '1 question' : $imp['questions'] . ' questions' }} now. New questions go after those, in the order they come.</p>

	<h3>What it reads</h3>
	<ul class="import-kinds">
		<li><strong>Your quiz JSON:</strong> a title and a list of questions, each with its question, four options and the number of the right one, counting from 0.</li>
		<li><strong>A CSV of questions:</strong> a first line naming five columns, question, right, wrong, wrong, wrong; then one question a line. Commas, semicolons or tabs between columns.</li>
		<li><strong>A QuizJS pair list:</strong> a prompt line, a line of two column titles, then one pair a line. Each pair becomes a question; its three wrong choices are drawn once from other lines' answers and shown before anything is saved.</li>
		<li><strong>Moodle GIFT or Moodle XML:</strong> multiple-choice questions. Formatting is taken as plain text, a question with a picture is left out and said, and feedback is not kept. A bank's categories can be chosen before anything is saved.</li>
	</ul>
	<p>Each question needs exactly four choices, one of them right; any other is listed with the reason and not brought in. At most {{ $limit }} and {{ $most }} questions at a time. Nothing is saved until you have looked over what was read and confirmed it.</p>

	<form method="post" action="{{ $imp['action'] }}" enctype="multipart/form-data">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="import_source">{{ $kept !== null ? 'Or read another file instead' : 'What to import' }}</label> {{-- word: a computer file --}}
			<input class="form-control" type="file" id="import_source" name="source" accept=".json,.csv,.tsv,.txt,.gift,.xml" required>
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-primary">Read it</button>
			<a class="btn-link-plain" href="{{ $imp['back'] }}">Back to the quiz</a>
		</div>
	</form>
</main>
@endsection
