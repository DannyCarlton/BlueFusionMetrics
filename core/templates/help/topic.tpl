{{-- One help topic (U1 Part 1c; U1-Q5 A, Q6 A; default theme). Data from
     core/pages/help.php:
       $t        HelpService::topic(): title (its words filled), html (the
                 body, drawn by Markdown::toHelpHtml), group (title, href:
                 its "start here" topic), book ('' for core's, else the
                 module's id), next (title, href) or null
                 tour: true on the tour's own topic (T1 Part 1)
       $visitor  true when nobody is logged in --}}
@extends('layout')

@section('title', $t['title'] . ' - Help')

@section('content')
<main class="boot account help-page help-topic">
	@include('title', ['titleIcon' => 'question-circle', 'titleWords' => $t['title']])
	<p class="help-trail"><a href="{{ $base }}/help">@icon('question-circle')Help</a> &rsaquo; <a href="{{ $t['group']['href'] }}">{{ $t['group']['title'] }}</a></p>

	@if ($t['tour'] ?? false)
	{{-- T1 Part 1: drawn hidden; the tour's script shows it once it has loaded, so it is never a dead button. --}}
	<p class="help-tour-start" hidden><button type="button" class="btn btn-primary" data-tour-start>Start the tour</button></p>
	@endif

	<div class="help-body">
	{!! $t['html'] !!} {{-- raw: built by Markdown::toHelpHtml, every tag ours, the help file's text escaped --}}
	</div>

	@if ($t['next'] !== null)
	<p class="help-next">Next: <a href="{{ $t['next']['href'] }}">{{ $t['next']['title'] }}</a></p>
	@endif
</main>
@endsection
