{{-- The Search tab (C8 Q21 A, plan section 9; default theme).
     settings.manage only (SiteAdminService checks). Data:
       $tab     'search'
       $notice  message after Rebuild, or null
       $s       state ('never', 'building', 'old', 'ready'), words (the
                state in plain words), buildKind (what the build is at, or
                null), unread (log entries the sweep has not read), docs
                (pieces in the list)
     Rebuild is a plain POST form. It only marks the list for the
     background build; the page never does the work. --}}
@extends('layout')

@section('title', 'Search')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Search</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<dl class="facts">
		<dt>The search list</dt>
		<dd>
			<span class="badge {{ $s['state'] === 'ready' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $s['words'] }}</span>
			@if ($s['buildKind'] !== null)
			<span class="detail">Now at: {{ $s['buildKind'] }}</span>
			@endif
		</dd>
		<dt>Changes not yet in it</dt>
		<dd>{{ number_format($s['unread']) }} <span class="detail">The background build reads them every minute.</span></dd>
		<dt>Pieces in it</dt>
		<dd>{{ number_format($s['docs']) }}</dd>
	</dl>

	<h3>Rebuild</h3>
	<p>The list is a copy of the site's {{ bfm_label('project', true, true) }}, {{ bfm_label('item', true, true) }}, {{ bfm_label('discussion', true, true) }}, {{ bfm_label('comment', true, true) }}, {{ bfm_label('file', true, true) }} and {{ bfm_label('folder', true, true) }}, so rebuilding loses nothing. Use it if search misses something it should find.</p>
	<p class="hint">The background build does the work a little each minute. On a large site that can take hours. To rebuild at once from the server, run <code>php bin/search-reindex.php --account=&lt;slug&gt;</code>.</p>
	<form method="post" action="{{ $base }}/admin/settings/search/rebuild" class="form-narrow">
		@csrf
		<p class="form-actions">
			<button type="submit" class="btn btn-secondary btn-sm">Rebuild the search list</button>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
