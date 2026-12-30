{{-- File kinds (C4 step 15, plan sections 3 and 9, F2, F2b; default theme).
     settings.manage only (FileSettingsService checks). Data:
       $tab     'file-kinds'
       $notice  message after a change, or null
       $error   a refusal, or null
       $typed   the Add box's text, kept after a refusal
       $k       FileSettingsService::kinds():
                  groups   [title, kinds: [ending, on, offBy, offAt]]
                  offCount starting kinds switched off
                  added    [key, label, reason, warning, works, by, at]
                  warning  [label, reason, endings, items: [key, label,
                           added]]
                  refusedEndings, refusedNames
     Four parts: the starting list (tick boxes, one Save); kinds added
     here (Remove each); add a kind (a warning-list kind goes to the
     warning page and its second confirm); the refuse list, shown only. --}}
@extends('layout')

@section('title', 'File kinds') {{-- word: kinds of computer file --}}

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">File kinds</h2> {{-- word: kinds of computer file --}}
	<p class="sub">Which kinds of file can be uploaded, by the ending of their name. Every file is also checked: its content must be what its ending says.</p> {{-- word: computer files --}}

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<h3>Accepted from the start</h3>
	<p>
		Untick a kind to stop it being uploaded here. Files already uploaded are not changed. {{-- word: computer files --}}
		@if ($k['offCount'] > 0)
		{{ $k['offCount'] }} switched off.
		@endif
	</p>
	<form method="post" action="{{ $base }}/admin/settings/file-kinds/starting">
		@csrf
		@foreach ($k['groups'] as $g)
		<fieldset class="choices kind-group">
			<legend class="form-label">{{ $g['title'] }}</legend>
			@foreach ($g['kinds'] as $kind)
			<label class="form-check choice-inline">
				<input class="form-check-input" type="checkbox" name="on[]" value="{{ $kind['ending'] }}" {{ $kind['on'] ? 'checked' : '' }}>
				<span>.{{ $kind['ending'] }}</span>
				@if (!$kind['on'])
				<span class="badge text-bg-warning" title="Switched off by {{ $kind['offBy'] !== '' ? $kind['offBy'] : 'someone no longer here' }}, {{ $kind['offAt'] }}">off</span>
				@endif
			</label>
			@endforeach
		</fieldset>
		@endforeach
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</p>
	</form>

	<h3>Added on this site</h3>
	@if ($k['added'] === [])
	<p>None. Only the kinds above can be uploaded.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Kind</th>
					<th scope="col">Added by</th>
					<th scope="col"><span class="visually-hidden">Remove</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($k['added'] as $a)
				<tr>
					<td>
						{{ $a['label'] }}
						@if ($a['warning'])
						<span class="badge text-bg-warning">warning</span>
						<span class="detail">{{ $a['reason'] }}</span>
						@endif
						@if (!$a['works'])
						<span class="detail">Has no effect: it can never be added, or is accepted from the start.</span>
						@endif
					</td>
					<td>{{ $a['by'] !== '' ? $a['by'] : 'someone no longer here' }} <span class="detail">{{ $a['at'] }}</span></td>
					<td>
						<form method="post" action="{{ $base }}/admin/settings/file-kinds/remove">
							@csrf
							<input type="hidden" name="kind" value="{{ $a['key'] }}">
							<button type="submit" class="btn-link">Remove</button>
						</form>
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	<h3>Add a kind</h3>
	<form method="post" action="{{ $base }}/admin/settings/file-kinds/add" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="kind">Ending</label>
			<input class="form-control" type="text" id="kind" name="kind" value="{{ $typed }}" maxlength="40" required aria-describedby="kind-help" autocomplete="off" spellcheck="false">
			<p class="form-text" id="kind-help">Such as stl or sketch, without the dot. An added kind is always downloaded, never shown on the page, and its content is not checked beyond not being a kind refused here.</p>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('plus-lg')Add</button>
		</p>
	</form>

	<h3>Accepted only after a warning</h3>
	<p>These can harm the computers of people who open them. Adding one shows the danger and asks you to confirm a second time; the log keeps what was shown.</p>
	@foreach ($k['warning'] as $w)
	<div class="alert alert-warning">
		<p><strong>{{ $w['label'] }}</strong>{{ $w['endings'] !== [] ? ' (' . implode(', ', $w['endings']) . ')' : '' }}. {{ $w['reason'] }}</p>
		<p>
			@foreach ($w['items'] as $item)
			@if ($item['added'])
			<span class="badge text-bg-secondary">{{ $item['label'] }}: added</span>
			@else
			<a href="{{ $base }}/admin/settings/file-kinds/add?kind={{ rawurlencode($item['key']) }}">Add {{ $item['label'] }}</a>
			@endif
			@endforeach
		</p>
	</div>
	@endforeach

	<h3>Never accepted</h3>
	<p>These can run on the server or act on a computer that merely shows the folder they are in. {{-- word: a folder on a computer --}} Nobody can add them, and a name carrying one of these endings anywhere (report.php.pdf) is refused too.</p>
	<p class="detail">{{ implode(' ', $k['refusedEndings']) }}</p>
	<p class="detail">Names: {{ implode(' ', $k['refusedNames']) }}</p>
	</div>
	</div>
</main>
@endsection
