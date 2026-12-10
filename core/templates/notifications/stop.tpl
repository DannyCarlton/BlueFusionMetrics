{{-- "Stop these emails" (C6 plan section 7; Q13 A, P-6 A; default theme).
     Reached from the link in a notification mail; nobody needs to be
     logged in. Data:
       $state    dead     the link does not work (wrong, or the address
                          it was sent to has changed)
                 ask      one button; opening the link changed nothing,
                          because mail scanners open links
                 already  that mail is already off
                 done     stopped; Undo is offered
                 undone   put back as it was
       $what     what stops: a kind's name ("New comments") or "your
                 daily summary"
       $address  the address, shortened ("a…@example.com")
       $was      for Undo: kind => the choice before
       $qs       the link's own u, k and s, for the forms' addresses
     Everything printed escaped. --}}
@extends('layout')

@section('title', 'Stop these emails')

@section('content')
<main class="boot account">
	<h1>Stop these emails</h1>

	@if ($state === 'dead')
	<p class="alert alert-danger" role="alert">This link no longer works. It may be mistyped, or the email address it was sent to has changed since.</p>
	<p>You can choose what you are emailed about on <a href="{{ $base }}/account/notifications">Email me about</a> once you are logged in.</p>
	@elseif ($state === 'ask')
	<p>Stop emails about <strong>{{ $what }}</strong> to {{ $address }}?</p>
	<form method="post" action="{{ $base }}/mail/stop?{{ $qs }}" class="form-actions">
		@csrf
		<button type="submit" class="btn btn-primary">Stop these emails</button>
	</form>
	<p class="sub">Everything still shows in your Notifications list on the site. You can change this, and the rest, on <a href="{{ $base }}/account/notifications">Email me about</a>.</p>
	@elseif ($state === 'already')
	<p>Emails about <strong>{{ $what }}</strong> to {{ $address }} are already stopped.</p>
	<p class="sub">To get them again, choose on <a href="{{ $base }}/account/notifications">Email me about</a> once you are logged in.</p>
	@elseif ($state === 'done')
	<p class="alert alert-success" role="status">Done: no more emails about <strong>{{ $what }}</strong> to {{ $address }}.</p>
	@if ($was !== [])
	<form method="post" action="{{ $base }}/mail/stop/undo?{{ $qs }}" class="form-actions">
		@csrf
		@foreach ($was as $k => $choice)
		<input type="hidden" name="was[{{ $k }}]" value="{{ $choice }}">
		@endforeach
		<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Undo</button>
	</form>
	@endif
	<p class="sub">Everything still shows in your Notifications list on the site. See all your choices on <a href="{{ $base }}/account/notifications">Email me about</a>.</p>
	@else
	<p class="alert alert-success" role="status">Put back: emails about <strong>{{ $what }}</strong> to {{ $address }} will come as before.</p>
	<p class="sub">See all your choices on <a href="{{ $base }}/account/notifications">Email me about</a>.</p>
	@endif
</main>
@endsection
