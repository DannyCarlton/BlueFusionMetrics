{{-- The General tab (C1 P-2 B: the bin's day count; C5: how long the log
     is kept; C8 Q19 A: the site's name and time zone, and "Set on the
     server"; default theme). settings.manage only (SettingsService and
     AccountSettingsService check). Data:
       $tab        'settings'
       $notice     message after a change, or null
       $error      a refusal, or null
       $fields     box => its refusal ('site.name', 'site.timezone')
       $nameBox    what to show in the site name box (what was typed,
                   after a refusal; else the saved name). The top bar's
                   $siteBarName (shared) stays the saved one
       $siteZone   the zone to show selected
       $zones      region => [value, label ("Chicago (UTC-05:00)")]
       $facts      "Set on the server": [what, key, value]
       $settings   [key, type, label, help, value, min, max, default,
                   typed]: typed is what to show in the box (what was
                   typed, after a refusal or a question)
       $confirm    null, or what lowering "Keep the log for" would remove
                   (C5 P-3 B): key, value, countText ("1,234 entries"),
                   oldest, newest (dates in the person's zone). Nothing
                   was saved; the form posts the same values again with
                   confirm[key]=value

     The zone picker is a plain grouped select without script.
     zone-picker.js adds a filter box (the installer's way: the list is
     rebuilt as you type, since hiding options does not work in Safari)
     and a "Use it" button for the browser's zone (Q5, 2026-12-11: shown
     whenever that zone is in the list). A click or Enter on a zone in the
     open list closes it to the choice (Q5 A). It never changes the choice
     by itself: this is the site's zone, already set, not a new one. --}}
@extends('layout')

@section('title', 'General settings')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/zone-picker.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">General</h2>
	<p class="sub">Login lengths and the lockout are on the <a href="{{ $base }}/admin/settings/logins">Logins</a> tab; file sizes, links and kinds on <a href="{{ $base }}/admin/settings/files">{{ bfm_label('file', true) }}</a> and <a href="{{ $base }}/admin/settings/file-kinds">File kinds</a>.</p> {{-- word: computer file sizes and kinds --}}

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif
	@if ($confirm !== null)
	<div class="alert alert-danger" role="alert" id="log-confirm">
		<p><strong>Keeping the log for {{ $confirm['value'] }} {{ $confirm['value'] === 1 ? 'day' : 'days' }} removes {{ $confirm['countText'] }}</strong>, from {{ $confirm['oldest'] }} to {{ $confirm['newest'] }}, at the next cleanup (within about an hour). There is no bin for the log: they cannot be brought back. Security entries are kept.</p>
		<p>Nothing has been saved yet. Press “Remove them and save” to go ahead, or change the number.</p>
	</div>
	@endif

	<form method="post" action="{{ $base }}/admin/settings" class="form-narrow">
		@csrf
		@if ($confirm !== null)
		<input type="hidden" name="confirm[{{ $confirm['key'] }}]" value="{{ $confirm['value'] }}">
		@endif

		<fieldset class="choices">
			<legend class="form-label">The site</legend>
			<div class="mb-3">
				<label class="form-label" for="site-name">Site name</label>
				<input class="form-control" type="text" id="site-name" name="site_name" value="{{ $nameBox }}" maxlength="100" required aria-describedby="site-name-help">
				@if (isset($fields['site.name']))
				<p class="field-error">{{ $fields['site.name'] }}</p>
				@endif
				<p class="form-text" id="site-name-help">Shown in the top bar of every page. 1 to 100 characters.</p>
			</div>
			<div class="mb-3 zone-picker" data-zone-picker>
				<label class="form-label" for="site-timezone">Site time zone</label>
				<input type="search" id="site-timezone-filter" class="zone-filter" placeholder="Type to search, e.g. Chicago or +05:30" autocomplete="off" spellcheck="false" aria-label="Search time zones" aria-controls="site-timezone" hidden>
				<select class="form-select" id="site-timezone" name="site_timezone" required aria-describedby="site-timezone-help">
					@foreach ($zones as $region => $list)
					<optgroup label="{{ $region }}">
						@foreach ($list as $z)
						<option value="{{ $z['value'] }}" {{ $z['value'] === $siteZone ? 'selected' : '' }}>{{ $z['label'] }}</option>
						@endforeach
					</optgroup>
					@endforeach
				</select>
				@if (isset($fields['site.timezone']))
				<p class="field-error">{{ $fields['site.timezone'] }}</p>
				@endif
				<p class="form-text" id="site-timezone-help">Dates and times are shown in this zone to everyone who has not chosen their own. Changing it moves their times at once.</p>
				<p class="form-text" data-zone-detected hidden></p>
			</div>
		</fieldset>

		<fieldset class="choices">
			<legend class="form-label">The bin and the log</legend>
			@foreach ($settings as $i => $s)
			<div class="mb-3">
				<label class="form-label" for="setting-{{ $i }}">{{ $s['label'] }}</label>
				<input class="form-control" type="number" id="setting-{{ $i }}" name="settings[{{ $s['key'] }}]" value="{{ $s['typed'] }}" min="{{ $s['min'] }}" max="{{ $s['max'] }}" step="1" required aria-describedby="setting-{{ $i }}-help">
				<p class="form-text" id="setting-{{ $i }}-help">{{ $s['help'] }} Default {{ $s['default'] }}.</p>
			</div>
			@endforeach
		</fieldset>

		<p class="form-actions">
			@if ($confirm !== null)
			<button type="submit" class="btn btn-danger">Remove them and save</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/settings">Cancel</a>
			@else
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
			@endif
		</p>
	</form>

	<h3>Set on the server</h3>
	<p class="sub">Only config.php can change these, on the server itself. They are listed here so nobody hunts for them on a page.</p>
	<dl class="facts">
		@foreach ($facts as $f)
		<dt>{{ $f['what'] }}</dt>
		<dd>{{ $f['value'] ?? '' }} <span class="pmeta">config.php: {{ $f['key'] }}</span></dd>
		@endforeach
	</dl>
	</div>
	</div>
</main>
@endsection
