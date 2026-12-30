{{-- The bin (C1 Q4 B, plan section 7; default theme): projects that went
     to the bin themselves, where the person may restore them; a
     settings.manage holder sees every one, with "Delete for good". Data:
       $notice, $error  after a change / a refusal, or null
       $rows            [id, name, path, deletedAt, removedOn, canRestore,
                        withParent, deletedText, removedText]; withParent:
                        a project above it went to the bin later, so that
                        one must be restored first
       $itemLines       [id, path, count]: projects with items in their own
                        bin (C2 plan section 7), where the person may add
                        or change items; each links to that bin
       $days            how long the bin keeps things (projects.bin_days)
       $canPurge        settings.manage --}}
@extends('layout')

@section('title', 'Bin')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'trash', 'titleWords' => 'Bin'])
	<p class="sub">Deleted {{ bfm_label('project', true, true) }} stay here for {{ $days }} {{ $days === 1 ? 'day' : 'days' }}, with everything inside them, then are removed for good.</p>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($rows === [])
	<p class="current-value">The bin is empty.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">{{ bfm_label('project') }}</th>
					<th scope="col">Deleted</th>
					<th scope="col">Removed for good</th>
					<th scope="col"><span class="visually-hidden">Actions</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($rows as $r)
				<tr>
					<td>{{ $r['path'] }}</td>
					<td>{{ $r['deletedText'] }}</td>
					<td>{{ $r['removedText'] }}</td>
					<td class="actions member-actions">
						@if ($r['canRestore'])
						<form method="post" action="{{ $base }}/projects/{{ $r['id'] }}/restore" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Restore</button>
						</form>
						@elseif ($r['withParent'])
						<span class="detail">Restore the {{ bfm_label('project', false, true) }} above it first</span>
						@endif
						@if ($canPurge && !$r['withParent'])
						<a class="btn-link-plain" href="{{ $base }}/projects/{{ $r['id'] }}/purge">Delete for good…</a>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if ($itemLines !== [])
	<h2>{{ bfm_label('item', true) }} in each {{ bfm_label('project', false, true) }}'s bin</h2>
	<ul class="plain">
		@foreach ($itemLines as $l)
		<li><a href="{{ $base }}/projects/{{ $l['id'] }}/bin">{{ $l['path'] }}</a>: {{ $l['count'] }} {{ bfm_label('item', $l['count'] !== 1, true, $l['id']) }}</li>
		@endforeach
	</ul>
	@endif

	<p class="auth-links"><a href="{{ $base }}/projects">All {{ bfm_label('project', true, true) }}</a></p>
</main>
@endsection
