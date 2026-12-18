{{-- A project's Tags page (C5 Q5 B, plan section 6; default theme). Data:
       $head, $tab    for projects/head (tab 'tags')
       $notice        a ?done= message, or null
       $error         a refusal for the whole page, or null
       $fields        the new-tag form's field messages (name, color)
       $values        the new-tag form's values (name, color)
       $rows          every tag, by name: id, name, color, counts (item,
                      discussion, file, module: how many the reader can see
                      carry it, the bin left out; module is every module
                      table's rows together, M1 Part 10b step 20d), total
       $can           TagService::abilities(): view, manage, locked
       $sees          kind => whether the reader sees that kind here at
                      all; a column they cannot see shows a dash; module:
                      whether any module table drawn here takes tags (the
                      column is shown only then)
       $colors        the 12 color names (C1 P-6 A)
       $max           most tags in one list (200)
       $nameMax       longest tag name (40)
     Rename, recolor and delete for "Manage tags" holders; each is its own
     page and checks again. --}}
@extends('layout')

@section('title', 'Tags: ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Tags</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif
	@if ($can['locked'] !== null && $error === null)
	<p class="alert alert-warning">{{ $can['locked'] }}</p>
	@endif

	@if ($rows === [])
	<p class="current-value">No tags yet.{{ $can['manage'] ? ' Make one under New tag below, then put it on ' . bfm_label('item', true, true) . ', ' . bfm_label('discussion', true, true) . ' and ' . bfm_label('file', true, true) . ' from their own pages.' : '' }}</p>
	@else
	<div class="table-responsive">
	<table class="table tag-table">
		<caption class="visually-hidden">Tags, and how many things you can see carry each</caption>
		<thead>
			<tr>
				<th scope="col">Tag</th>
				<th scope="col" class="num">{{ bfm_label('item', true) }}</th>
				<th scope="col" class="num">{{ bfm_label('discussion', true) }}</th>
				<th scope="col" class="num">{{ bfm_label('file', true) }}</th>
				@if ($sees['module'])
				<th scope="col" class="num">Module rows</th>
				@endif
				@if ($can['manage'])
				<th scope="col"><span class="visually-hidden">Change</span></th>
				@endif
			</tr>
		</thead>
		<tbody>
			@foreach ($rows as $r)
			<tr id="tag-{{ $r['id'] }}">
				<th scope="row">
					<a class="tag-badge" href="{{ $base }}/projects/{{ $head['id'] }}/tags/{{ $r['id'] }}">
						@if ($r['color'] !== null)
						<span class="pcolor pcolor-{{ $r['color'] }}" aria-hidden="true"></span>
						@endif
						{{ $r['name'] }}
					</a>
				</th>
				<td class="num">{{ $sees['item'] ? $r['counts']['item'] : '–' }}</td>
				<td class="num">{{ $sees['discussion'] ? $r['counts']['discussion'] : '–' }}</td>
				<td class="num">{{ $sees['file'] ? $r['counts']['file'] : '–' }}</td>
				@if ($sees['module'])
				<td class="num">{{ $r['counts']['module'] }}</td>
				@endif
				@if ($can['manage'])
				<td class="tag-actions">
					<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/tags/{{ $r['id'] }}/edit" aria-label="Rename or recolor {{ $r['name'] }}">Change</a>
					<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/tags/{{ $r['id'] }}/delete" aria-label="Delete {{ $r['name'] }}">Delete</a>
				</td>
				@endif
			</tr>
			@endforeach
		</tbody>
	</table>
	</div>
	<p class="hint">{{ count($rows) }} of at most {{ $max }}. Things in the bin are not counted.</p>
	@endif

	@if ($can['manage'])
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/tags" class="tag-add-form">
		@csrf
		<h3>New tag</h3>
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
		<p class="hint">Up to {{ $nameMax }} characters. Letter case is ignored: "Urgent" and "urgent" are one tag.</p>
		<div class="button-row">
			<button type="submit" class="btn btn-primary">@icon('plus-lg')Add tag</button>
		</div>
	</form>
	@endif

	<p class="auth-links"><a href="{{ $base }}/projects/{{ $head['id'] }}">Back to {{ $head['name'] }}</a></p>
</main>
@endsection
