{{-- The Words tab (M1 Part 14 steps 24b and 24c; P14-Q6 A, Q7 A; default
     theme). settings.manage only (WordsService checks). The account's own
     words, then a section per kind of project of each module on here.
     Data:
       $tab       'words'
       $notice    message after a change, or null
       $error     a refusal, or null (nothing was saved)
       $max       the longest word, in characters
       $rows      the account's seven, in order: [key, name (the boxes' name
                  prefix, words[<key>]), id, coreS (core's word: the legend),
                  greyS, greyP (what an empty box means: core's word, shown in
                  grey), singular, plural (what to show in the boxes: what was
                  typed after a refusal, else the saved word, else ''), errorS,
                  errorP (each box's refusal, or null), sample (the line
                  beside the row)]
       $sections  one per kind on here: [kind, label, moduleName, id, rows],
                  its rows as above with name kinds[<kind>][<key>], greyS and
                  greyP the module's word (or, where it gives none,
                  fromModule false and the account's own word), and the first
                  row the kind's word for "project", its label and plural
     Plain form; one Save for every section. Both boxes empty means the word
     in grey. words-sample.js redraws each sample line as its boxes change;
     without it the line shows the saved words. --}}
@extends('layout')

@section('title', 'Words')

{{-- words-sample.js does nothing on a page without [data-word-row]. --}}
@section('scripts')
<script src="{{ bfm_asset($base, 'js/words-sample.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Words</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p class="hint">The words the site uses for its own things, on every page, in mail and in notifications. Write each as it would start a heading; it is lowered for the middle of a sentence only when its second letter is already lower case, so "UK office" and "PDF" stay as written. The plural is never made by adding "s". Leave both boxes empty to use the word shown in grey. Names of levels inside each {{ bfm_label('project', false, true) }} are set on its Setup page.</p>

	<form method="post" action="{{ $base }}/admin/settings/words" class="form-narrow">
		@csrf
		@foreach ($rows as $r)
		@include('admin/settings-words-row', ['r' => $r])
		@endforeach

		@foreach ($sections as $sec)
		<section class="word-kind" aria-labelledby="{{ $sec['id'] }}">
			<h3 id="{{ $sec['id'] }}">{{ $sec['label'] }} <span class="sub">({{ $sec['moduleName'] }})</span></h3>
			<p class="hint">Used on {{ $sec['label'] }} pages and on lines about them, anywhere on the site. Leave both boxes empty to use the word in grey: {{ $sec['moduleName'] }}'s, or where it gives none, the word above. Kept while {{ $sec['moduleName'] }} is off.</p>
			@foreach ($sec['rows'] as $r)
			@include('admin/settings-words-row', ['r' => $r])
			@endforeach
		</section>
		@endforeach

		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
