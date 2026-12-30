{{-- Active logins (default theme). Data:
       $tab       'sessions'
       $notice    message after an action, or null
       $logins    list of [id, device, agent, ip, method, length, started,
                  lastSeen, current], the current login first
       $timezone  the time zone the times are in
     Each row's button is a POST form. On the current login it logs out. --}}
@extends('layout')

@section('title', 'Your logins')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<h2>Where you are logged in</h2>
	<p class="sub">Times are in {{ $timezone }}. "Last seen" is updated every few minutes.</p>

	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Device</th>
					<th scope="col">Address</th>
					<th scope="col">Started</th>
					<th scope="col">Last seen</th>
					<th scope="col"><span class="visually-hidden">Action</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($logins as $login)
				<tr>
					<td>
						<span class="device" title="{{ $login['agent'] }}">{{ $login['device'] }}</span>
						@if ($login['current'])
						<span class="badge text-bg-secondary">This browser</span>
						@endif
						<span class="detail">{{ $login['method'] }} · {{ $login['length'] }}</span>
					</td>
					<td>{{ $login['ip'] !== '' ? $login['ip'] : 'Unknown' }}</td>
					<td>{{ $login['started'] }}</td>
					<td>{{ $login['current'] ? 'Now' : $login['lastSeen'] }}</td>
					<td class="actions">
						<form method="post" action="{{ $base }}/account/sessions/{{ $login['id'] }}/end" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">{{ $login['current'] ? 'Log out here' : 'Log out' }}</button>
						</form>
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>

	@if (count($logins) > 1)
	<form method="post" action="{{ $base }}/account/sessions/end-others" class="form-actions">
		@csrf
		<button type="submit" class="btn btn-primary">Log out all others</button>
	</form>
	@endif
</main>
@endsection
