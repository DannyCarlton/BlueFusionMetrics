{{-- Confirm a contact address from its emailed link (default theme, B2
     step 8). Data:
       $state      'ask'  the link is live: show the address and a button
                   'dead' unknown, expired, used, or no longer waiting
                   'done' confirmed (the fixed page at /contact/confirmed)
       $dead       the words for 'dead'
       $token      the link's secret (it is this page's own address)
       $address    the address the link confirms ('ask' only)
       $loginName  the login it belongs to ('ask' only)

     Opening this page never confirms anything: mail scanners open links.
     Only the button's POST does. --}}
@extends('layout')

@section('title', 'Confirm your contact address')

@section('content')
<main class="boot auth">
	<h1>Confirm your contact address</h1>

	@if ($state === 'done')
	<p class="alert alert-success" role="status">Your contact address is confirmed. Password-reset links and
		other mail from this site go there from now on.</p>
	@if ($currentUser !== null)
	<p class="auth-links"><a href="{{ $base }}/account/contact">Back to your contact address</a></p>
	@else
	<p class="auth-links"><a href="{{ $base }}/login">Log in</a></p>
	@endif
	@elseif ($state === 'dead')
	<p class="alert alert-danger" role="alert">{{ $dead }}</p>
	<p class="auth-links"><a href="{{ $base }}/account/contact">Go to your contact address</a></p>
	@else
	<p>Use <strong>{{ $address }}</strong> as the contact address for the login
		<strong>{{ $loginName }}</strong>?</p>

	<form method="post" action="{{ $base }}/contact/confirm/{{ $token }}">
		@csrf
		<button type="submit" class="btn btn-primary">Confirm this address</button>
	</form>

	<p class="hint">If you did not ask for this, close this page. The address will not be used.</p>
	@endif
</main>
@endsection
