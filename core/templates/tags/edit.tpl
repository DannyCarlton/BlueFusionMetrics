{{-- Rename or recolor a tag (C5 plan section 4; default theme). Data:
       $head, $tab        for projects/head (tab 'tags')
       $t                 the tag: id, name, color
       $values            name, color as typed (or as they are now)
       $error, $fields    a refusal and each field's own message
       $colors            the 12 color names
       $nameMax           longest tag name (40)
     Everything carrying the tag shows the new name at once: nothing is
     copied onto the things themselves. --}}
@extends('layout')

@section('title', 'Change tag: ' . $t['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Change the tag "{{ $t['name'] }}"</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/tags/{{ $t['id'] }}/edit">
		@csrf
		<div class="field-row">
			<div class="mb-3">
				<label class="form-label" for="tag-name">Name</label>
				<input class="form-control" type="text" id="tag-name" name="name" value="{{ $values['name'] }}" maxlength="{{ $nameMax }}" required {{ isset($fields['name']) ? 'aria-invalid=true aria-describedby=tag-name-error' : '' }}>
				@if (isset($fields['name']))
				<p class="field-error" id="tag-name-error">{{ $fields['name'] }}</p>
				@endif
			</div>
			<div class="mb-3">
				<label class="form-label" for="tag-color">Color</label>
				<select class="form-select" id="tag-color" name="color">
					<option value="">No color</option>
					@foreach ($colors as $c)
					<option value="{{ $c }}" {{ $c === $values['color'] ? 'selected' : '' }}>{{ ucfirst($c) }}</option>
					@endforeach
				</select>
				@if (isset($fields['color']))
				<p class="field-error">{{ $fields['color'] }}</p>
				@endif
			</div>
		</div>
		<p class="hint">Everything carrying this tag shows the change at once.</p>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/tags">Cancel</a>
		</p>
	</form>
</main>
@endsection
