{{-- Home page (default theme). Data: $account. A visitor's page: it names no
     PHP version or server software (U1 decisions item 6).
     @plugins('home.blocks'): what modules add to the home page (M1 Part 4;
     the point and its records are in core/Modules/SheetHostBfm.php). --}}
@extends('layout')

@section('title', 'BlueFusionMetrics')

@section('content')
<main class="boot">
	<h1>BlueFusionMetrics</h1>
	<p class="sub">Running through the real HTTP layer and the A2 template engine.</p>
	<dl>
		<dt>Account</dt><dd>#{{ $account }}</dd>
		<dt>Rendered by</dt><dd>core/templates/home.tpl</dd>
	</dl>
	@plugins('home.blocks')
	<p class="note">This page is served by a page function through the router,
	middleware, kernel and template engine. A real dashboard replaces it once
	there is something to show.</p>
</main>
@endsection
