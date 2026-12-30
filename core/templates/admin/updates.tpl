{{-- Access > Updates (UPD Part 2; default theme). An Owner of the site's
     first account only (UpdateService checks). Data:
       $tab      'updates'
       $notice   message after a change, or null
       $version  the version this site runs; $newest whether the site knows
                 it is the newest
       $new      the newer version, or null: version, day, notesHtml, small
                 (only the last number went up), whyNot (a sentence for each
                 reason this site cannot take it; none when it can), byHand
                 (why it cannot replace its own files), changed (shipped
                 files someone changed here)
       $last     how the last update ended: from, to, ok, problem, when; or null
       $refused  why Install, or going back, was refused: message, password (it
                 was that), back (it was going back); or null
       $back     the backup the last update made: from (the version), day; or
                 null
       $isOn     whether the site looks once a day
       $isAuto   whether small fixes are installed by themselves (Part 6)
       $looked   when it last looked, or null for never; $good when it last
                 got an answer; $problem why the last look failed, or null
     Install posts the Owner's own password (UPD Part 4). Check now is sent
     by form-send.js: a slow answer shows as one. --}}
@extends('layout')

@section('title', 'Updates')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/form-send.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Updates</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($last !== null && $last['ok'] && $last['undo'])
	<p class="alert alert-success" role="status">Went back from {{ $last['from'] }} to {{ $last['to'] }} on {{ $last['when'] }}.</p>
	@elseif ($last !== null && $last['ok'])
	<p class="alert alert-success" role="status">Updated from {{ $last['from'] }} to {{ $last['to'] }}{{ $last['auto'] ? ' by itself, at night,' : '' }} on {{ $last['when'] }}.</p>
	@elseif ($last !== null)
	<div class="alert alert-danger" role="status">
		<p><strong>{{ $last['undo'] ? 'The site could not go back to ' . $last['to'] . '.' : $last['to'] . ' could not be installed' . ($last['auto'] ? ' by itself.' : '.') }}</strong> {{ $last['problem'] }}</p>
		<p>The site is as it was, on {{ $last['from'] }}. Tried {{ $last['when'] }}.{{ $last['auto'] ? ' It is not tried again by itself.' : '' }}</p>
	</div>
	@endif

	@if ($refused !== null && ($refused['back'] ? $back === null : $new === null))
	<p class="alert alert-danger" role="alert">{{ $refused['message'] }}</p>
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
	<div data-send-area>
	<p class="alert alert-danger" role="alert" data-send-error hidden></p>
	<form method="post" action="{{ $base }}/admin/updates/check" data-send-form data-sending="Looking for a new version..." data-sending-slow="This is taking longer than usual. Still looking...">
		@csrf
		<p class="form-actions">
			<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-repeat')Check now</button>
		</p>
	</form>
	</div>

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
		@if ($new['byHand'] !== [])
		<div class="alert alert-warning mt-2">
			<p><strong>This site cannot install it by itself.</strong> <a class="alert-link" href="{{ $base }}/help/upgrading">Upgrading</a> in Help shows how to do it by hand.</p>
			<ul>
				@foreach ($new['byHand'] as $why)
				<li>{{ $why }}</li>
				@endforeach
			</ul>
		</div>
		@endif
		@endif
		<h4 class="mt-3">What changed</h4>
		<div class="description">
			{!! $new['notesHtml'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
		</div>
		@if ($new['whyNot'] === [] && $new['byHand'] === [])
		<h4 class="mt-3">Install it</h4>
		<p>It takes a few minutes. The site is closed to everyone while it runs: first the database and every file that will change are backed up, then the new version is put in and tried. If it does not work, everything is put back as it is now.</p> {{-- word: the site's own files on the server --}}
		@if ($new['changed'] !== [])
		<div class="alert alert-warning">
			<p><strong>Someone changed these files on this server.</strong> The new version replaces them. The changed ones are kept in the backup.</p> {{-- word: files on the server --}}
			<ul>
				@foreach ($new['changed'] as $f)
				<li>{{ $f }}</li>
				@endforeach
			</ul>
		</div>
		@endif
		@if ($refused !== null && !$refused['back'])
		<p class="alert alert-danger" role="alert">{{ $refused['message'] }}</p>
		@endif
		<form method="post" action="{{ $base }}/admin/updates/install" class="form-narrow">
			@csrf
			<input type="hidden" name="version" value="{{ $new['version'] }}">
			<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
			<div class="mb-3">
				<label class="form-label" for="upd-password">Your own current password</label>
				<input class="form-control" id="upd-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $refused !== null && $refused['password'] && !$refused['back'] ? 'aria-invalid=true' : '' }}>
			</div>
			<p class="form-actions">
				<button type="submit" class="btn btn-primary">Install {{ $new['version'] }}</button>
			</p>
		</form>
		@endif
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
		<div class="mb-3">
			<label class="form-check" for="updates-auto">
				<input class="form-check-input" type="checkbox" id="updates-auto" name="auto" value="1" {{ $isAuto ? 'checked' : '' }} aria-describedby="updates-auto-help">
				<span>Install small fixes by themselves</span>
			</label>
			<p class="form-text" id="updates-auto-help">Only a version that fixes things, such as 1.2.1 after 1.2.0, and only at night, between 1 and 5 in the morning by the site's time zone. It is the same as installing it here: a backup first, the site closed for a few minutes, and everything put back if the new version does not work. Each Owner gets an email afterwards. A bigger version always waits for you. Off to start.</p>
			@if ($isAuto && !$isOn)
			<p class="form-text text-body-emphasis" id="updates-auto-off">This works only while the site looks for a new version once a day.</p>
			@endif
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</p>
	</form>

	@if ($back !== null)
	<section class="mt-4" aria-labelledby="go-back">
		<h3 id="go-back">Going back to {{ $back['from'] }}</h3>
		<p>The site was backed up on {{ $back['day'] }}, just before it was updated to {{ $version }}. If {{ $version }} does not work for you, the site can go back to that.</p>
		<p class="alert alert-warning"><strong>Everything added or changed since then is lost</strong>, on every page and for everyone. What the database holds now is kept on the server for a technical helper, but no page can bring it back. <strong>Everyone is logged out</strong>, you too: each person logs in again afterwards.</p>
		@if ($refused !== null && $refused['back'])
		<p class="alert alert-danger" role="alert">{{ $refused['message'] }}</p>
		@endif
		<form method="post" action="{{ $base }}/admin/updates/back" class="form-narrow">
			@csrf
			<input type="hidden" name="version" value="{{ $back['from'] }}">
			<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
			<div class="mb-3">
				<label class="form-label" for="back-password">Your own current password</label>
				<input class="form-control" id="back-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $refused !== null && $refused['password'] && $refused['back'] ? 'aria-invalid=true' : '' }}>
			</div>
			<p class="form-actions">
				<button type="submit" class="btn btn-danger">Go back to {{ $back['from'] }}</button>
			</p>
		</form>
	</section>
	@endif
	</div>
	</div>
</main>
@endsection
