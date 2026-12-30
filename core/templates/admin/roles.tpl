{{-- Roles and Limits (B3 plan section 9; default theme). Data:
       $tab       'roles'
       $notice    message after a change, or null
       $sections  list of [scope, title, about, rows, addLabel]; rows are
                  [id, name, description, holders, count, off, orphans]:
                  count = permissions it gives, off = permissions it holds
                  of a module switched off here (M1 Part 6 step 13),
                  orphans = permissions it holds that nothing provides any
                  more (a removed module)
     roles.manage only: the page is refused (403) before rendering
     otherwise. --}}
@extends('layout')

@section('title', 'Roles and Limits')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@foreach ($sections as $section)
	<h2>{{ $section['title'] }}</h2>
	<p class="sub">{{ $section['about'] }}</p>

	@if ($section['rows'] === [])
	<p class="current-value">None yet.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Name</th>
					<th scope="col">Permissions</th>
					<th scope="col">Held by</th>
					<th scope="col"><span class="visually-hidden">Actions</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($section['rows'] as $row)
				<tr>
					<td>
						<a href="{{ $base }}/admin/roles/{{ $row['id'] }}">{{ $row['name'] }}</a>
						@if ($row['description'] !== null)
						<span class="detail">{{ $row['description'] }}</span>
						@endif
					</td>
					<td>
						{{ $row['count'] }}
						@if ($row['off'] > 0)
						<span class="badge text-bg-secondary">{{ $row['off'] }} from modules switched off</span>
						@endif
						@if ($row['orphans'] > 0)
						<span class="badge text-bg-warning">{{ $row['orphans'] }} no longer provided</span>
						@endif
					</td>
					<td>{{ $row['holders'] }}</td>
					<td class="actions">
						<a class="btn btn-secondary btn-sm" href="{{ $base }}/admin/roles/{{ $row['id'] }}">@icon('pencil')Edit</a>
						<a class="btn btn-secondary btn-sm" href="{{ $base }}/admin/roles/{{ $row['id'] }}/delete">@icon('trash')Delete</a>
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif
	<p class="form-actions"><a class="btn btn-secondary btn-sm" href="{{ $base }}/admin/roles/new?scope={{ $section['scope'] }}">{{ $section['addLabel'] }}</a></p>
	@endforeach
	</div>
	</div>
</main>
@endsection
