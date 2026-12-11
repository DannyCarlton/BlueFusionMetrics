{{-- Home page (default theme). A visitor's page only: a logged-in person gets
     the project tree instead (core/pages/home.php, C1 Q10 C). It names no PHP
     version or server software (U1 decisions item 6).

     Q4 A (Danny 2026-12-11): a plain welcome, the site's name and a Log in
     button, no build notes. Replaces the A2 placeholder text that shipped in
     1.0.0. $siteBarName is the site's name from the General tab, shared with
     every page (see layout.tpl).

     @plugins('home.blocks'): what modules add to the home page (M1 Part 4;
     the point and its records are in core/Modules/SheetHostBfm.php). --}}
@extends('layout')

@section('title', $siteBarName)

@section('content')
<main class="boot">
	<h1>{{ $siteBarName }}</h1>
	<p><a class="btn btn-primary" href="{{ $base }}/login">Log in</a></p>
	@plugins('home.blocks')
</main>
@endsection
