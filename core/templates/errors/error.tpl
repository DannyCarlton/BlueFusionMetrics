{{-- Themed error page (A2 Q7). Data: $status, $reason, $message, $reference,
     $detail (a list of lines, empty unless debug is on and the viewer is on
     the server itself -- the error handler decides that before it gets here).
     If this template fails, the handler falls back to its built-in page. --}}
@extends('layout')

@section('title', $status . ' ' . $reason)

@section('content')
<main class="boot">
	<h1>{{ $status }} {{ $reason }}</h1>
	<p>{{ $message }}</p>
	@if ($reference !== '')
	<p class="sub">Reference: <code>{{ $reference }}</code></p>
	@endif
	@if ($detail !== [])
	<pre class="detail">@foreach ($detail as $line){{ $line }}
@endforeach</pre>
	@endif
	<p><a href="{{ $base }}/">Home</a></p>
</main>
@endsection
