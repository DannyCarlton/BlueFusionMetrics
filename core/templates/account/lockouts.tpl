{{-- Locked-out users, admins only (default theme; P-8c A). Data:
       $tab         'lockouts'
       $notice      message after an unlock or a clear, or null
       $locked      list of [name, failures, minutes, lastIp, isUser]
       $rule        [attempts, window, minutes] from the auth settings
       $resets      (B2 step 9, J4) login names whose password-reset
                    requests are used up for the day: list of [name,
                    requests, hours, minutes, lastIp]; hours and minutes
                    say when the next request is allowed without Clear
       $resetLimit  requests allowed per login name in 24 hours
     Names nobody has are listed too (typos, guessing); unlocking one is
     harmless. Reset requests are only recorded for real users, so the
     second list has no "No such user" tag. The page refuses non-admins
     with a 403 before rendering. --}}
@extends('layout')

@section('title', 'Locked-out users')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<h2>Locked-out users</h2>
	<p class="sub">A login name is locked for {{ $rule['minutes'] }} minutes after
		{{ $rule['attempts'] }} wrong passwords within {{ $rule['window'] }} minutes.
		Unlocking lets it try again at once.</p>

	@if ($locked === [])
	<p class="current-value">No login names are locked right now.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Login name</th>
					<th scope="col">Failed tries</th>
					<th scope="col">Unlocks by itself in</th>
					<th scope="col">Last address</th>
					<th scope="col"><span class="visually-hidden">Action</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($locked as $row)
				<tr>
					<td>
						<span>{{ $row['name'] }}</span>
						@if (!$row['isUser'])
						<span class="badge text-bg-warning">No such user</span>
						@endif
					</td>
					<td>{{ $row['failures'] }}</td>
					<td>about {{ $row['minutes'] }} {{ $row['minutes'] === 1 ? 'minute' : 'minutes' }}</td>
					<td>{{ $row['lastIp'] !== '' ? $row['lastIp'] : 'Unknown' }}</td>
					<td class="actions">
						<form method="post" action="{{ $base }}/account/lockouts/unlock" class="inline">
							@csrf
							<input type="hidden" name="login_name" value="{{ $row['name'] }}">
							<button type="submit" class="btn btn-secondary btn-sm">Unlock</button>
						</form>
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	<h2>Reset requests used up</h2>
	<p class="sub">A login name may be sent {{ $resetLimit }} password-reset
		{{ $resetLimit === 1 ? 'link' : 'links' }} in 24 hours when asked from one place, and
		{{ $resetAll }} when asked from many places together. Clearing gives it a full
		allowance again at once; reset links already sent keep working.</p>

	@if ($resets === [])
	<p class="current-value">No login name has used up its reset requests.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Login name</th>
					<th scope="col">Requests today</th>
					<th scope="col">Allowed again in</th>
					<th scope="col">Last address</th>
					<th scope="col"><span class="visually-hidden">Action</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($resets as $row)
				<tr>
					<td>{{ $row['name'] }}</td>
					<td>{{ $row['requests'] }}</td>
					<td>about
						@if ($row['hours'] > 0)
						{{ $row['hours'] }} {{ $row['hours'] === 1 ? 'hour' : 'hours' }}
						@endif
						@if ($row['minutes'] > 0 || $row['hours'] === 0)
						{{ $row['minutes'] }} {{ $row['minutes'] === 1 ? 'minute' : 'minutes' }}
						@endif
					</td>
					<td>{{ $row['lastIp'] !== '' ? $row['lastIp'] : 'Unknown' }}</td>
					<td class="actions">
						<form method="post" action="{{ $base }}/account/lockouts/clear-resets" class="inline">
							@csrf
							<input type="hidden" name="login_name" value="{{ $row['name'] }}">
							<button type="submit" class="btn btn-secondary btn-sm">Clear</button>
						</form>
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif
</main>
@endsection
