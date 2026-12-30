{{-- A project in the bin, as its address shows it to someone who may
     restore it (C1 plan section 7, P-3 A; default theme). Everyone else
     gets "not found". Data:
       $bin           [id, name, deletedAt, removedOn, withParent,
                      binnedInName, blockedByName, canRestore, canPurge]:
                      withParent  it went in with a project above it, named
                                  binnedInName; only that one restores
                      blockedBy   it went in on its own, but a project above
                                  it went in later; restore that first
       $deletedText, $removedText  when it went in; when it goes for good
       $error         a refusal, or null --}}
@extends('layout')

@section('title', $bin['name'] . ': in the bin')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'trash', 'titleWords' => $bin['name']])

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<div class="alert alert-warning project-state">
		<p>In the bin since {{ $deletedText }}. It will be removed for good on {{ $removedText }}.</p>
		@if ($bin['withParent'])
		<p>It went to the bin with "{{ $bin['binnedInName'] }}". Restore that to bring it back.</p>
		@elseif ($bin['blockedByName'] !== null)
		<p>It is inside "{{ $bin['blockedByName'] }}", which is in the bin too. Restore that first.</p>
		@endif
	</div>

	@if ($bin['canRestore'])
	<form method="post" action="{{ $base }}/projects/{{ $bin['id'] }}/restore" class="button-row">
		@csrf
		<button type="submit" class="btn btn-primary">@icon('arrow-counterclockwise')Restore</button>
	</form>
	@endif
	@if ($bin['canPurge'])
	<p><a class="btn-link-plain" href="{{ $base }}/projects/{{ $bin['id'] }}/purge">Delete for good…</a></p>
	@endif

	<p class="auth-links"><a href="{{ $base }}/projects/bin">The bin</a></p>
</main>
@endsection
