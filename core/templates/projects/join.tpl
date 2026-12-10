{{-- What an administrator who may join any project (projects.join_any)
     sees at the address of a project they are not in and cannot see (B3
     Q4 B; C1 plan section 8): its name, where it sits, and Join. Nothing
     else in it until they join. Data:
       $project       [id, name, path, visibility, archived]
       $error         a refusal, or null
       $roles         project roles [id, name]
       $acting        acting for someone now (joining is refused then) --}}
@extends('layout')

@section('title', $project['name'])

@section('content')
<main class="boot account">
	@if ($project['path'] !== $project['name'])
	<p class="sub">{{ $project['path'] }}</p>
	@endif
	<h1>{{ $project['name'] }}</h1>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<div class="alert alert-warning join-box">
		<p>You have not joined this {{ bfm_label('project', false, true) }}. As an administrator you may join it; its {{ bfm_label('member', true, true) }} are shown that you joined as an administrator.</p>
		@if ($project['archived'])
		<p>It is archived: after joining you can see it, not change it.</p>
		@endif
		@if ($acting)
		<p>Stop acting for someone first: joining is something you do as yourself.</p>
		@endif
		<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/join" class="inline-form">
			@csrf
			<label class="form-label" for="join-role">Join as</label>
			<select class="form-select" id="join-role" name="role">
				@foreach ($roles as $r)
				<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>
				@endforeach
			</select>
			<button type="submit" class="btn btn-primary">Join</button>
		</form>
	</div>
</main>
@endsection
