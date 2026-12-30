{{-- A bundle's review (M1 Part 17 step 27e; P17-Q9 A to Q12 A; default
     theme). Owners of the first account only (ModuleAdminService checks;
     404 for anyone else). Data:
       $tab      'modules'
       $p        ModuleAdminService::bundleReview(): token, fileName,
                 bundle (name, version, description, theme, ... or null),
                 faults (bundle.json's own, list), modules (in the order
                 they are added and switched on: id, name, version, action
                 add/update/use, from, on, steps, faults), changes (each
                 with key and type setting/word/grant; a setting has label,
                 moduleName, to and from; a word kind, label, word, to and
                 from; a grant role, label, moduleName and implied), skipped
                 (suggested grants not offered: name, perms, moduleName),
                 theme (ModuleAdminService::bundleTheme(): wanted, title,
                 here, hereTitle, stored, storedTitle, state none, here,
                 offer, missing, faulty or unknown, key, tick, faults; M3
                 Part 8b), ok, nothing, hash
       $groups   the changes by type, in order: heading (Settings, Words,
                 Suggested roles) and changes; a type with none is left out
       $checked  change key => whether its box is ticked
       $content  the starting content's lines (M2 Part 9 step 9b; once
                 applied, only those waiting): key, file, project, kind,
                 counts (label => rows), total, state (new, made, binned,
                 purged), now (its name now), tick (a tick box), ticked,
                 says (the counts as words: "Units 1, Lessons 3")
       $made     projects just made (id, name, rows) when others were refused
       $contentTicks  any content line has a tick box
       $applied  drawn straight after the apply, with content waiting
       $assets   the apply could not copy a module's assets
       $errors   why the last step was refused (list), or []
       $passwordWrong  the password was wrong
     Before the apply, one form: a tick box per change, all ticked at first
     (Q12 A), "Use the <title> look" when the bundle's theme is offered
     (unticked when an Owner chose another theme; M3 Part 8b), and per
     content line (a purged one unticked, P9-Q3 A), the
     plan's hash and the Owner's own password. Once applied with content
     left ticked ($p['pending']), a second form makes it: its own request,
     since a module switched on is known to the site only from the next one.
     Works without script. --}}
@extends('layout')

@section('title', $p['bundle'] !== null ? 'Bundle: ' . $p['bundle']['name'] : 'Bundle')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	@if ($p['bundle'] !== null)
	<h2>Apply the bundle {{ $p['bundle']['name'] }} <span class="detail">{{ $p['bundle']['version'] }}</span></h2>
	@if ($p['bundle']['description'] !== '')
	<p class="sub">{{ $p['bundle']['description'] }}</p>
	@endif
	@else
	<h2>Apply a bundle</h2>
	@endif
	<p class="detail">Uploaded as {{ $p['fileName'] }}. Nothing on the site has changed yet.</p>

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<ul>
			@foreach ($errors as $e)
			<li>{{ $e }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($p['faults'] !== [])
	<div class="alert alert-danger" role="alert">
		<p>It cannot be applied:</p>
		<ul>
			@foreach ($p['faults'] as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($p['theme']['state'] === 'here')
	<p class="bundle-theme">Made for the {{ $p['theme']['title'] }} theme, which this site uses.</p>
	@elseif ($p['theme']['state'] === 'offer')
	<p class="bundle-theme">Made for the {{ $p['theme']['title'] }} theme; this site uses {{ $p['theme']['hereTitle'] }}. Applying it can switch this site to the {{ $p['theme']['title'] }} look: its tick box is under Look below.</p>
	@elseif ($p['theme']['state'] === 'missing')
	<p class="bundle-theme">Made for the {{ $p['theme']['title'] }} theme, which is not installed here, so this site keeps its look. Once whoever runs the site installs it, an Owner can choose it on <a href="{{ $base }}/admin/settings/look">Access &gt; Look</a>.</p>
	@elseif ($p['theme']['state'] === 'faulty')
	<div class="bundle-theme">
		<p>Made for the {{ $p['theme']['title'] }} theme, which is installed here but fails {{ count($p['theme']['faults']) === 1 ? 'one check' : count($p['theme']['faults']) . ' checks' }}, so it cannot be chosen and this site keeps its look. Whoever installed it can fix {{ count($p['theme']['faults']) === 1 ? 'it' : 'them' }}:</p>
		<ul class="detail">
			@foreach ($p['theme']['faults'] as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
	</div>
	@elseif ($p['theme']['state'] === 'unknown')
	<p class="bundle-theme">Made for the {{ $p['theme']['title'] }} theme; this site uses {{ $p['theme']['hereTitle'] ?? 'another theme' }}.</p>
	@endif

	<h3>Modules</h3>
	@if ($p['modules'] === [])
	<p class="current-value">None.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Module</th>
					<th scope="col">Version</th>
					<th scope="col">What happens</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($p['modules'] as $m)
				<tr>
					<td>
						<strong>{{ $m['name'] }}</strong> <span class="detail">{{ $m['id'] }}</span>
						@if ($m['faults'] !== [])
						<ul class="detail">
							@foreach ($m['faults'] as $f)
							<li>{{ $f }}</li>
							@endforeach
						</ul>
						@endif
					</td>
					<td>{{ $m['version'] }}</td>
					<td>
						@if ($m['action'] === 'add')
						Added
						@elseif ($m['action'] === 'update')
						Updated from {{ $m['from'] }}
						@else
						The site's own {{ $m['from'] }} is kept (the same or newer)
						@endif
						@if ($m['steps'] > 0)
						<span class="detail">{{ $m['steps'] }} {{ $m['steps'] === 1 ? 'table step' : 'table steps' }}</span>
						@endif
						<br>{{ $m['on'] ? 'Already on for this site' : 'Then switched on for this site' }}
					</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if ($p['pending'] !== null)
	@if ($applied)
	<p class="alert alert-success mt-3" role="status">The bundle was applied. Each change it made is in the Site log.</p>
	@if ($assets)
	<p class="alert alert-warning" role="status">The site could not copy a module's assets/ folder to public/modules/; copy that folder there by hand.</p> {{-- word: a folder on the server --}}
	@endif
	@endif
	@if ($made !== [])
	<p class="alert alert-success" role="status">Made, with every row:</p>
	<ul class="bundle-made">
		@foreach ($made as $m)
		<li><a href="{{ $base }}/projects/{{ $m['id'] }}">{{ $m['name'] }}</a> <span class="detail">{{ $m['rows'] }} {{ $m['rows'] === 1 ? 'row' : 'rows' }}</span></li>
		@endforeach
	</ul>
	@endif
	@if ($content !== [])
	<form method="post" action="{{ $base }}/admin/modules/bundle/{{ $p['token'] }}/content">
		@csrf
		<h3>Starting content</h3>
		<p>Each is made with all its rows, or not at all. You are made the Lead of each, and every row goes in its Activity.</p>
		<ul class="check-list bundle-content list-unstyled">
			@foreach ($content as $l)
			<li>
				@if ($l['tick'])
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="content[]" value="{{ $l['key'] }}" {{ ($checked[$l['key']] ?? false) ? 'checked' : '' }}>
					<strong>{{ $l['project'] }}</strong>
					@if ($l['kind'] !== null)
					<span class="detail">{{ $l['kind'] }}</span>
					@endif
					<span class="counts">{{ $l['says'] }}</span>
				</label>
				@else
				<strong>{{ $l['project'] }}</strong>: made before
				@endif
			</li>
			@endforeach
		</ul>
		<p class="form-actions"><button type="submit" class="btn btn-primary">Make the starting content</button></p>
	</form>
	@endif
	@elseif ($p['ok'] && $p['nothing'])
	<p class="alert alert-success mt-3" role="status">Nothing to change: this site already has everything this bundle sets.</p>
	@if ($content !== [])
	<h3>Starting content</h3>
	<ul class="bundle-content">
		@foreach ($content as $l)
		<li>
			<strong>{{ $l['project'] }}</strong>:
			@if ($l['state'] === 'binned')
			made before, and in the bin now ({{ $l['now'] }}): restore it there to have it back.
			@else
			made before{{ $l['now'] !== null && $l['now'] !== $l['project'] ? ', now called ' . $l['now'] : '' }}; not made again.
			@endif
		</li>
		@endforeach
	</ul>
	@endif
	@elseif ($p['ok'])
	<form method="post" action="{{ $base }}/admin/modules/bundle/{{ $p['token'] }}">
		@csrf
		<input type="hidden" name="plan" value="{{ $p['hash'] }}">

		<h3>Changes</h3>
		@if ($p['changes'] === [])
		<p class="current-value">No settings, words or roles to change.</p>
		@else
		<p>Untick anything you want to keep as it is. A line marked "replaces your value" changes something this account set itself.</p>

		@foreach ($groups as $g)
		<h4>{{ $g['heading'] }}</h4>
		<ul class="check-list list-unstyled">
			@foreach ($g['changes'] as $c)
			<li>
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="apply[]" value="{{ $c['key'] }}" {{ ($checked[$c['key']] ?? true) ? 'checked' : '' }}>
					@if ($c['type'] === 'setting')
					{{ $c['label'] }} <span class="detail">{{ $c['moduleName'] }}</span>: {{ $c['to'] }}
					@elseif ($c['type'] === 'word')
					@if ($c['kind'] === '')
					This account's word "{{ $c['word'] }}": {{ $c['to'] }}
					@else
					{{ $c['label'] }} <span class="detail">{{ $c['kind'] }}</span>, its word "{{ $c['word'] }}": {{ $c['to'] }}
					@endif
					@else
					{{ $c['role'] }} gains "{{ $c['label'] }}" <span class="detail">{{ $c['moduleName'] }}</span>
					@if ($c['implied'])
					<span class="detail">(the Full Limit lets through what the roles above give)</span>
					@endif
					@endif
					@if (($c['from'] ?? null) !== null)
					<span class="badge text-bg-secondary text-wrap text-start">replaces your value: {{ $c['from'] }}</span>
					@endif
				</label>
			</li>
			@endforeach
		</ul>
		@endforeach
		@endif

		@if ($p['skipped'] !== [])
		<p class="detail">Not offered, since this account no longer has the starting role or Limit they suggest:</p>
		<ul class="detail">
			@foreach ($p['skipped'] as $s)
			<li>{{ $s['name'] }} <span class="detail">{{ $s['moduleName'] }}</span>: {{ implode(', ', $s['perms']) }}</li>
			@endforeach
		</ul>
		@endif

		@if ($p['theme']['state'] === 'offer')
		<h3>Look</h3>
		<ul class="check-list bundle-look list-unstyled">
			<li>
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="apply[]" value="{{ $p['theme']['key'] }}" {{ ($checked[$p['theme']['key']] ?? false) ? 'checked' : '' }}>
					Use the {{ $p['theme']['title'] }} look
					<br><span class="detail">The {{ $p['theme']['title'] }} theme's colors on every page, in place of {{ $p['theme']['hereTitle'] }}. An Owner can change it again on Access &gt; Look.</span>
					@if ($p['theme']['stored'] !== null)
					<br><span class="badge text-bg-secondary text-wrap text-start">left unticked: an Owner chose {{ $p['theme']['storedTitle'] }} on Access &gt; Look</span>
					@endif
				</label>
			</li>
		</ul>
		@endif

		@if ($content !== [])
		<h3>Starting content</h3>
		<p>Each line makes one {{ bfm_label('project', false, true, 0) }} with its rows. Untick any you do not want.</p>
		<ul class="check-list bundle-content list-unstyled">
			@foreach ($content as $l)
			<li>
				@if ($l['tick'])
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="apply[]" value="{{ $l['key'] }}" {{ ($checked[$l['key']] ?? false) ? 'checked' : '' }}>
					<strong>{{ $l['project'] }}</strong>
					@if ($l['kind'] !== null)
					<span class="detail">{{ $l['kind'] }}</span>
					@endif
					<span class="counts">{{ $l['says'] }}</span>
					@if ($l['state'] === 'purged')
					<span class="badge text-bg-secondary text-wrap text-start">made before and purged from the bin since: ticking it makes it again</span>
					@endif
				</label>
				@else
				<strong>{{ $l['project'] }}</strong>:
				@if ($l['state'] === 'binned')
				made before, and in the bin now ({{ $l['now'] }}): restore it there to have it back.
				@else
				made before{{ $l['now'] !== null && $l['now'] !== $l['project'] ? ', now called ' . $l['now'] : '' }}; not made again.
				@endif
				@endif
			</li>
			@endforeach
		</ul>
		@endif

		<h3>Apply it</h3>
		<p>The modules are added or updated first, in the order above; if one fails, nothing is switched on and nothing else changes. Then they are switched on for this site, and the ticked changes are made. Each change goes in the Site log.</p>
		@if ($contentTicks)
		<p>The ticked starting content is made next, on the page that follows.</p>
		@endif
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="mb-password">Your own current password</label>
			<input class="form-control" id="mb-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $passwordWrong ? 'aria-invalid=true' : '' }}>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-primary">Apply the bundle</button></p>
	</form>
	@endif

	<form method="post" action="{{ $base }}/admin/modules/bundle/{{ $p['token'] }}/discard" class="inline-form">
		@csrf
		<button type="submit" class="btn btn-secondary btn-sm">@icon('trash')Delete this upload</button>
		<a class="btn-link-plain" href="{{ $base }}/admin/modules">Back to Modules</a>
	</form>
	</div>
	</div>
</main>
@endsection
