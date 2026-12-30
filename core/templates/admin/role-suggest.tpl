{{-- What a module's suggested roles would add, before anything changes (M1
     Part 13 step 23e; P13-Q10 A, Q11 A, Q12 A; default theme). Opened by
     "Add suggested roles" on the Modules page. Data:
       $tab      'roles'
       $module   id, name
       $lines    one sentence per role or Limit that would gain something,
                 under its current name, with the permissions' labels; Full
                 grants the site adds (P13-Q13 A) are a sentence of their own
       $skipped  one sentence per starting role or Limit this account no
                 longer has, with what it would have gained, or []
       $count    grants confirming adds
       $hash     what this page was drawn from; sent on confirm, so a change
                 to the roles meanwhile draws the page again
       $error    why the confirm was refused, or null
     Nothing changes until "Add them". It never removes a grant. --}}
@extends('layout')

@section('title', 'Suggested roles: ' . $module['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Suggested roles: {{ $module['name'] }}</h2>
	<p class="sub">{{ $module['name'] }} suggests some of its permissions for BlueFusionMetrics' starting roles. Nothing changes until you add them, and nothing is taken away.</p>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert">
		<p>{{ $error }}</p>
	</div>
	@endif

	@if ($count === 0)
	<p class="current-value">Nothing to add: every suggested grant is already there.</p>
	@else
	<h3>Adding them will:</h3>
	<ul class="change-list">
		@foreach ($lines as $line)
		<li>{{ $line }}</li>
		@endforeach
	</ul>
	<p class="sub">It applies to everyone who holds them from their next page load. Each role that changes gets one line in the Site log.</p>
	@endif

	@if ($skipped !== [])
	<ul class="detail">
		@foreach ($skipped as $s)
		<li>{{ $s }}</li>
		@endforeach
	</ul>
	@endif

	<form method="post" action="{{ $base }}/admin/roles/suggested/{{ $module['id'] }}">
		@csrf
		<input type="hidden" name="plan" value="{{ $hash }}">
		<p class="form-actions">
			@if ($count > 0)
			<button type="submit" class="btn btn-primary">@icon('plus-lg')Add them</button>
			@endif
			<a class="btn-link-plain" href="{{ $base }}/admin/modules">Back to Modules</a>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
