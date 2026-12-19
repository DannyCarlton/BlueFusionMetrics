{{-- Access > Updates (UPD Part 2; default theme). An Owner of the site's
     first account only (UpdateService checks). Data:
       $tab      'updates'
       $notice   message after a change, or null
       $version  the version this site runs; $newest whether the site knows
                 it is the newest
       $new      the newer version, or null: version, day, notesHtml, small
                 (only the last number went up), whyNot (a sentence for each
                 reason this site cannot take it; none when it can)
       $isOn     whether the site looks once a day
       $looked   when it last looked, or null for never; $good when it last
                 got an answer; $problem why the last look failed, or null
     Installing from here comes with UPD Part 4; until then the page leads to
     the Upgrading help. --}}
@extends('layout')

@section('title', 'Updates')

@section('content')
<main class="boot account">
	<h1>Access</h1>
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Updates</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($problem !== null)
	<div class="alert alert-warning" role="status">
		<p><strong>The site could not look for a new version.</strong> {{ $problem }}</p>
		<p>Last tried {{ $looked }}.{{ $good !== null ? ' The last time it worked was ' . $good . '.' : '' }}</p>
	</div>
	@endif

	<dl class="facts">
		<dt>This site runs</dt>
		<dd>BlueFusionMetrics {{ $version }}
			@if ($newest)
			<span class="badge text-bg-success">The newest version</span>
			@endif
		</dd>
		<dt>Last looked</dt>
		<dd>{{ $looked ?? 'Not yet' }}</dd>
	</dl>
	<form method="post" action="{{ $base }}/admin/updates/check">
		@csrf
		<p class="form-actions">
			<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-repeat')Check now</button>
		</p>
	</form>

	@if ($new !== null)
	<section class="mt-4" aria-labelledby="new-version">
		<h3 id="new-version">BlueFusionMetrics {{ $new['version'] }} is ready</h3>
		<p class="hint">Released {{ $new['day'] }}.{{ $new['small'] ? ' A small update: fixes only.' : '' }}</p>
		@if ($new['whyNot'] !== [])
		<div class="alert alert-warning mt-2">
			<p><strong>This site cannot use it yet.</strong></p>
			<ul>
				@foreach ($new['whyNot'] as $why)
				<li>{{ $why }}</li>
				@endforeach
			</ul>
		</div>
		@else
		<p>This site's PHP and database can run it. <a href="{{ $base }}/help/upgrading">Upgrading</a> in Help shows how to move to it.</p>
		@endif
		<h4>What changed</h4>
		<div class="description">
			{!! $new['notesHtml'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
		</div>
	</section>
	@endif

	<h3 class="mt-4">Looking for updates</h3>
	<form method="post" action="{{ $base }}/admin/updates/switch" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-check" for="updates-check">
				<input class="form-check-input" type="checkbox" id="updates-check" name="check" value="1" {{ $isOn ? 'checked' : '' }} aria-describedby="updates-check-help">
				<span>Look for a new version once a day</span>
			</label>
			<p class="form-text" id="updates-check-help">The site asks bluefusionmetrics.com, which passes it on to GitHub, where the versions are kept. It sends nothing about this site or the people in it. As with any web address a computer opens, they can see this server's internet address. On to start.</p>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
