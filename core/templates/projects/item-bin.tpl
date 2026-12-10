{{-- A project's item bin (C2 Q6 A, plan section 7; default theme): the
     items clicked into the bin that the person could restore, each with the
     day it is removed for good. What went in with an item comes back with
     it; only the item clicked can be restored. Data:
       $head, $tab      for projects/head (tab 'bin': no tab marked)
       $notice, $error  after a change / a refusal, or null
       $rows            ItemService::binList() [id, title, level, deletedAt,
                        deletedByName, removedOn, count] plus levelName,
                        deletedText, removedText
       $days            how long the bin keeps things (projects.bin_days)
       $canPurge        settings.manage: "Delete for good"
       $workable        not archived (restoring needs a workable project)
       $discussions     binned discussions the person could restore (C3
                        section 6): DiscussionService::binList() plus
                        deletedText, removedText
       $comments        comments deleted one by one whose thing is not in
                        the bin: CommentService::binList() [id, kind,
                        thingId, thingTitle, authorName, excerpt, ...]
                        plus thingPath, deletedText, removedText
       $modules         (M1 Part 10 step 19d, P10-Q6 A) module rows the
                        person could restore, by module: ModuleBin::list()
                        [module, name, rows: [table, id, title, deletedAt,
                        deletedByName, removedOn] plus deletedText,
                        removedText]. Restoring is checked by ModuleBin, so
                        a row listed here can always be restored --}}
@extends('layout')

@section('title', 'Bin: ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Bin</h2>
	<p class="sub">Deleted {{ bfm_label('item', true, true) }}, {{ bfm_label('discussion', true, true) }} and other things stay here for {{ $days }} {{ $days === 1 ? 'day' : 'days' }}, with everything that went in with them, then are removed for good.</p>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($rows === [] && $discussions === [] && $comments === [] && $modules === [])
	<p class="current-value">The bin is empty.</p>
	@endif

	@if ($rows !== [])
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">{{ bfm_label('item') }}</th>
					<th scope="col">Deleted</th>
					<th scope="col">Removed for good</th>
					<th scope="col"><span class="visually-hidden">Actions</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($rows as $r)
				<tr>
					<td>
						{{ $r['title'] }}
						<span class="detail">{{ $r['levelName'] }}{{ $r['count'] > 1 ? ', with ' . ($r['count'] - 1) . ' beneath it' : '' }}</span>
					</td>
					<td>
						{{ $r['deletedText'] }}
						@if ($r['deletedByName'] !== null)
						<span class="detail">by {{ $r['deletedByName'] }}</span>
						@endif
					</td>
					<td>{{ $r['removedText'] }}</td>
					<td class="actions member-actions">
						@if ($workable)
						<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $r['id'] }}/restore" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Restore</button>
						</form>
						@endif
						@if ($canPurge)
						<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $r['id'] }}/purge">Delete for good…</a>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if ($discussions !== [])
	<h3>{{ bfm_label('discussion', true) }}</h3>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">{{ bfm_label('discussion') }}</th>
					<th scope="col">Deleted</th>
					<th scope="col">Removed for good</th>
					<th scope="col"><span class="visually-hidden">Actions</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($discussions as $r)
				<tr>
					<td>{{ $r['title'] }} <span class="detail">with its {{ bfm_label('comment', true, true) }}</span></td>
					<td>
						{{ $r['deletedText'] }}
						@if ($r['deletedByName'] !== null)
						<span class="detail">by {{ $r['deletedByName'] }}</span>
						@endif
					</td>
					<td>{{ $r['removedText'] }}</td>
					<td class="actions member-actions">
						@if ($workable)
						<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $r['id'] }}/restore" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Restore</button>
						</form>
						@endif
						@if ($canPurge)
						<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $r['id'] }}/purge">Delete for good…</a>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if ($comments !== [])
	<h3>{{ bfm_label('comment', true) }}</h3>
	<p class="sub">{{ bfm_label('comment', true) }} deleted one by one. Each is restored to its place in its thread; until then the thread shows that it was deleted.</p>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">{{ bfm_label('comment') }}</th>
					<th scope="col">Deleted</th>
					<th scope="col">Removed for good</th>
					<th scope="col"><span class="visually-hidden">Actions</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($comments as $r)
				<tr>
					<td>
						{{ $r['excerpt'] }}
						<span class="detail">by {{ $r['authorName'] }}, on <a href="{{ $base }}{{ $r['thingPath'] }}#comment-{{ $r['id'] }}">{{ $r['thingTitle'] }}</a></span>
					</td>
					<td>
						{{ $r['deletedText'] }}
						@if ($r['deletedByName'] !== null)
						<span class="detail">by {{ $r['deletedByName'] }}</span>
						@endif
					</td>
					<td>{{ $r['removedText'] }}</td>
					<td class="actions member-actions">
						@if ($workable)
						<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/comments/{{ $r['id'] }}/restore" class="inline">
							@csrf
							<input type="hidden" name="back" value="bin">
							<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Restore</button>
						</form>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@foreach ($modules as $m)
	<h3>{{ $m['name'] }}</h3>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Name</th>
					<th scope="col">Deleted</th>
					<th scope="col">Removed for good</th>
					<th scope="col"><span class="visually-hidden">Actions</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($m['rows'] as $r)
				<tr>
					<td>{{ $r['title'] }}</td>
					<td>
						{{ $r['deletedText'] }}
						@if ($r['deletedByName'] !== null)
						<span class="detail">by {{ $r['deletedByName'] }}</span>
						@endif
					</td>
					<td>{{ $r['removedText'] }}</td>
					<td class="actions member-actions">
						<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/bin/{{ $m['module'] }}/{{ $r['table'] }}/{{ $r['id'] }}/restore" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Restore</button>
						</form>
						@if ($canPurge)
						<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/bin/{{ $m['module'] }}/{{ $r['table'] }}/{{ $r['id'] }}/purge">Delete for good…</a>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endforeach

	<p class="auth-links"><a href="{{ $base }}/projects/{{ $head['id'] }}#items">Back to {{ $head['name'] }}</a></p>
</main>
@endsection
