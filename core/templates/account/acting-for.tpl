{{-- Act for someone (B3 plan section 7, P-3 A; default theme). Data:
       $tab      'acting'
       $notice   message after start or stop, or null
       $error    why a start (or C8: a password or End all logins) was
                 refused, or null
       $current  [id, name, login] of whom I act for now, or null
       $choices  the active, non-Owner people I am responsible for
     While on: project checks use only their rights; site-wide checks
     always use mine; every change is logged as mine, for them; every page
     shows the banner with Stop.

     C8 (Q8 A): beside each person, "Set a password" (its own page) and
     "End all logins" (one click, the person is told by their choice).
     Not offered while acting for anyone: those are done as yourself, and
     PeopleService refuses them then too. --}}
@extends('layout')

@section('title', 'Act for someone')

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

	<h2>Act for someone</h2>
	<p class="sub">You are responsible for the people below. While you act for one of them,
		{{ bfm_label('project', false, true) }} pages use their rights and only theirs; site-wide
		things (roles, people, settings) still use yours. What you change is logged as yours, for them.</p>

	@if ($current !== null)
	<div class="current-value">
		<span>Acting for <strong>{{ $current['name'] }}</strong> now.</span>
		<form method="post" action="{{ $base }}/account/acting-for/stop" class="inline">
			@csrf
			<button type="submit" class="btn btn-secondary btn-sm">Stop</button>
		</form>
	</div>
	@endif

	@if ($choices === [])
	<p class="current-value">You are not responsible for anyone.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Person</th>
					<th scope="col"><span class="visually-hidden">Act for them</span></th>
					<th scope="col">Their login</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($choices as $c)
				<tr>
					<td>{{ $c['name'] }} <span class="detail">{{ $c['login'] }}</span></td>
					<td class="actions">
						@if ($current !== null && $current['id'] === $c['id'])
						<span class="badge text-bg-success">acting now</span>
						@else
						<form method="post" action="{{ $base }}/account/acting-for" class="inline">
							@csrf
							<input type="hidden" name="user" value="{{ $c['id'] }}">
							<button type="submit" class="btn btn-secondary btn-sm">Act for {{ $c['name'] }}</button>
						</form>
						@endif
					</td>
					<td class="actions">
						@if ($current === null)
						<a class="btn btn-secondary btn-sm" href="{{ $base }}/account/acting-for/{{ $c['id'] }}/password">Set a password</a>
						<form method="post" action="{{ $base }}/account/acting-for/{{ $c['id'] }}/end-logins" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">End all logins</button>
						</form>
						@else
						<span class="detail">Stop acting for someone to use these.</span>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	<p class="hint">"Set a password" ends every login of theirs. "End all logins" logs them out everywhere; they can log in again with their password.</p>
	@endif
</main>
@endsection
