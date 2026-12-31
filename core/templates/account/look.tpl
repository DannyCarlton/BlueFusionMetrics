{{-- Light or dark (M3 Part 3 step 3d, Q4 A; default theme). Data:
       $tab      'look'
       $notice   after Save, or null
       $error    a refused value, or null (the page answers 422)
       $look     'light', 'dark' or 'device' (Same as my device), or null for
                 someone who has not chosen: then how the theme in use starts
                 is ticked ($startLook, layout.tpl), and a line says so
       $choices  list of [value, label, hint]
     Always the logged-in person's own choice, also while acting for
     someone: the pages are drawn for whoever is looking at them. layout.tpl
     prints it on <html> as data-bs-theme (template-check rule 14). The
     server checks the value again. --}}
@extends('layout')

@section('title', 'Light or dark')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<h2>Light or dark</h2>
	<p class="sub">How these pages are drawn for you, in every browser you log in with. Nobody else sees your choice.</p>

	@if ($look === null)
	<p class="current-value">You have not chosen yet, so your pages {{ ['light' => 'are light, as this site starts', 'dark' => 'are dark, as this site starts'][$startLook ?? ''] ?? 'follow your device' }}.</p>
	@endif

	<form method="post" action="{{ $base }}/account/look">
		@csrf
		<fieldset class="look-choices">
			<legend class="visually-hidden">Light or dark</legend>
			@foreach ($choices as $c)
			<label class="form-check">
				<input class="form-check-input" type="radio" name="look" value="{{ $c['value'] }}" {{ ($look ?? $startLook ?? 'device') === $c['value'] ? 'checked' : '' }} aria-describedby="look-{{ $c['value'] }}-hint">
				{{ $c['label'] }}
				<span class="form-text d-block" id="look-{{ $c['value'] }}-hint">{{ $c['hint'] }}</span>
			</label>
			@endforeach
		</fieldset>

		<div class="button-row">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</div>
	</form>
</main>
@endsection
