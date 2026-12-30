{{-- Files settings (C4 step 15, plan section 9; default theme).
     settings.manage only (FileSettingsService checks). Data:
       $tab       'files'
       $notice    message after a change, or null
       $error     a refusal, or null
       $fields    setting key => its own refusal
       $o         FileSettingsService::overview(): values, uploadsOff,
                  phpMaxBytes (null = no limit), phpMaxWords, uploadMaxIni,
                  postMaxIni, phpCapMb, effectiveWords, phpCaps, usedWords,
                  totalWords, overTotal, maxPixelsWords, scanner [set,
                  address, ok, said], pending
       $maxMb, $totalMb, $linkDays   what to show in the boxes (what was
                  typed, after a refusal)
       $linksOn   true when links are (or were chosen to be) on
     Plain form; one Save for the four settings. Nothing is saved unless
     all four pass. --}}
@extends('layout')

@section('title', bfm_label('file') . ' settings')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">{{ bfm_label('file', true) }}</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($o['uploadsOff'])
	<p class="warning">This server has uploads switched off (file_uploads in php.ini). Nobody can upload anything until whoever runs the server turns them on.</p>
	@endif

	<form method="post" action="{{ $base }}/admin/settings/files" class="form-narrow">
		@csrf
		<fieldset class="choices">
			<legend class="form-label">Sizes</legend>
			<div class="mb-3">
				<label class="form-label" for="max-mb">Largest file (MB)</label> {{-- word: a computer file's size --}}
				<input class="form-control" type="number" id="max-mb" name="max_mb" value="{{ $maxMb }}" min="1" max="{{ $o['phpCapMb'] ?? 10000 }}" step="1" required aria-describedby="max-mb-help">
				@if (isset($fields['files.max_mb']))
				<p class="field-error">{{ $fields['files.max_mb'] }}</p>
				@endif
				<p class="form-text" id="max-mb-help">The largest file anyone can upload. Default 25. {{-- word: a computer file's size --}}
					@if ($o['phpMaxBytes'] !== null)
					This server takes at most {{ $o['phpMaxWords'] }} in one upload (upload_max_filesize {{ $o['uploadMaxIni'] }}, post_max_size {{ $o['postMaxIni'] }} in php.ini), so this cannot be set higher than {{ $o['phpCapMb'] }} MB.
					@endif
				</p>
				@if ($o['phpCaps'])
				<p class="warning">Uploads stop at {{ $o['effectiveWords'] }} on this server, below this setting.</p>
				@endif
			</div>
			<div class="mb-3">
				<label class="form-label" for="total-mb">Space for all files (MB)</label> {{-- word: computer files' size --}}
				<input class="form-control" type="number" id="total-mb" name="site_total_mb" value="{{ $totalMb }}" min="0" max="10000000" step="1" required aria-describedby="total-mb-help">
				@if (isset($fields['files.site_total_mb']))
				<p class="field-error">{{ $fields['files.site_total_mb'] }}</p>
				@endif
				<p class="form-text" id="total-mb-help">The most space all uploaded files together may take, counting each picture's original and preview. 0 means no limit. In use now: {{ $o['usedWords'] }}; limit: {{ $o['totalWords'] }}.</p> {{-- word: computer files' size --}}
				@if ($o['overTotal'])
				<p class="warning">The space is full. New uploads are refused until files are removed for good or this is raised.</p> {{-- word: computer files' size --}}
				@endif
			</div>
		</fieldset>

		<fieldset class="choices">
			<legend class="form-label">Links for people without a login</legend>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="links_on" value="0" {{ $linksOn ? '' : 'checked' }}>
				<span>Off</span>
				<span class="form-text d-block choice-hint">Nobody can make a link. Links already made stop working.</span>
			</label>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="links_on" value="1" {{ $linksOn ? 'checked' : '' }}>
				<span>On</span>
				<span class="form-text d-block choice-hint">In each {{ bfm_label('project', false, true) }}, people who may change any {{ bfm_label('file', false, true) }} in it can make a link that opens one {{ bfm_label('file', false, true) }} without logging in.</span>
			</label>
			@if (isset($fields['files.links_on']))
			<p class="field-error">{{ $fields['files.links_on'] }}</p>
			@endif
			<div class="mb-3">
				<label class="form-label" for="link-days">Days a link works</label>
				<input class="form-control" type="number" id="link-days" name="link_days" value="{{ $linkDays }}" min="1" max="90" step="1" required aria-describedby="link-days-help">
				@if (isset($fields['files.link_days']))
				<p class="field-error">{{ $fields['files.link_days'] }}</p>
				@endif
				<p class="form-text" id="link-days-help">1 to 90. Default 7. Links already made keep the end date they were given.</p>
			</div>
		</fieldset>

		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</p>
	</form>

	<h3>What this server can do</h3>
	<dl class="facts">
		<dt>Largest picture shown on pages</dt>
		<dd>{{ $o['maxPixelsWords'] }}. Pictures are redrawn so that what people see carries nothing hidden; a larger one is kept as sent, for download only, by {{ bfm_label('member', true, true) }} of its {{ bfm_label('project', false, true) }}. Raising memory_limit in php.ini raises this.</dd>

		<dt>Virus checking</dt>
		@if (!$o['scanner']['set'])
		<dd>Not set up. Files are checked by kind and content only. To add ClamAV, set 'files' =&gt; 'clamav' in config.php to clamd's address (host:port, or a socket path).</dd> {{-- word: computer files; a config.php key --}}
		@elseif ($o['scanner']['ok'])
		<dd>ClamAV at {{ $o['scanner']['address'] }}: {{ $o['scanner']['said'] }} Its StreamMaxLength (in clamd.conf; 25 MB unless changed) must be at least the largest file, or larger files wait to be checked for good.</dd> {{-- word: a computer file's size --}}
		@else
		<dd class="warning">ClamAV at {{ $o['scanner']['address'] }}: {{ $o['scanner']['said'] }} Uploads are kept, but nobody can download them until it answers and has checked them.</dd>
		@endif

		<dt>{{ bfm_label('file', true) }} waiting to be checked</dt>
		@if ($o['pending'] === 0)
		<dd>None.</dd>
		@else
		<dd>
			{{ $o['pending'] }}. Nobody can download {{ $o['pending'] === 1 ? 'it' : 'them' }} until the scanner has checked {{ $o['pending'] === 1 ? 'it' : 'them' }}; the hourly job asks again.
			@if (!$o['scanner']['set'])
			The scanner is no longer set up, so {{ $o['pending'] === 1 ? 'it stays' : 'they stay' }} waiting until it is, or until deleted.
			@endif
		</dd>
		@endif
	</dl>
	</div>
	</div>
</main>
@endsection
