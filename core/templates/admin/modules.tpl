{{-- The Modules tab (M1 Part 5 step 12; P5-Q2 A, P5-Q5 A, P5-Q6 A;
     default theme). Owners of the first account only (ModuleAdminService
     answers 404 to anyone else). One list while the site has one account
     (P5-Q6 A). Data:
       $tab     'modules'
       $notice  message after a change, or null
       $errors  every reason a step was refused (list), or []
       $core    BlueFusionMetrics' version (core/version.php)
       $rows    one per module: id, name, version, state ('ready', 'needs',
                'faulty', 'new', 'changed', 'missing'), words (the state in
                plain words), faults and needs (lists of sentences), action
                (the label of the step that makes it ready, or null), on
                (on for this account), switch (may be switched on)
       $maxZip  the largest zip, in MB
       $unseen  "Additions nobody can see" (M1 Part 6 step 14): per module
                that can draw, id, name and points (the named points its
                plugin.cbs adds to that no template of the active theme
                fires); [] when there are none
       $loads   false when config.php turns modules off ('modules' =>
                ['load' => false]; M1 Part 6 step 15, correction 10)
       Each row also has drawn (P6-Q4 A): faults while drawing pages since
       the last Clear, Accept or update, as count, text (the latest),
       first and latest (each "YYYY-MM-DD HH:MM UTC"), or null when none;
       Clear posts to /admin/modules/clear/<id>.
       Each row also has suggest (M1 Part 13 step 23e, P13-Q12 A): for a
       module on here and Ready, how many grants its module.json `roles`
       suggest that this account's starting roles and Limits do not hold;
       0 otherwise. Said with a link, "Add suggested roles", to the review
       page (/admin/roles/suggested/<id>), where nothing changes until the
       Owner confirms.
       Each row also has data (M1 Part 17 step 27b): its tables were made, so
       "Download its data" is offered; delete (step 27c): it also is off
       here, so "Delete its data" is offered; and deleting: a delete of its
       data here stopped before the end, so the line offers "Finish
       deleting" and no Switch on.
       Each row also has unroled (M1 Part 10 step 19c, P10-Q9 A): for a
       module on here and Ready, how many of its permissions no site or
       project role of this account holds; 0 otherwise. Said with a link to
       Roles and Limits: until a role holds one, nobody may use what needs
       it in a project (an Owner holds only what their role holds there).
       $removed (M1 Part 17 step 27d2, P17-Q14 A): the backups removal
       kept, newest first (ModuleBackups::all()): backup, id, name,
       version, removedAt (null while a removal is unfinished), folder
       (it holds the module's files); each links to its page,
       /admin/modules/removed/<backup>, for Restore, Download and Delete.
     Every action is a plain form; the page works without script. --}}
@extends('layout')

@section('title', 'Modules')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Modules</h2>
	<p class="sub">A module adds to the site only while it is on. Switching one off hides everything it adds and deletes nothing. This site runs BlueFusionMetrics {{ $core }}.</p>

	@if (!($loads ?? true))
	<div class="alert alert-danger" role="alert">
		<p><strong>Modules are not loaded.</strong> The site's config.php has 'modules' =&gt; ['load' =&gt; false], so no module adds anything for any account and every module page answers "not found". Nothing was deleted, and this page works as usual. Once the fault is fixed, set it back to true in config.php on the server.</p>
	</div>
	@endif

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<p>{{ count($errors) === 1 ? 'That was refused:' : 'That was refused, for these reasons:' }}</p>
		<ul>
			@foreach ($errors as $e)
			<li>{{ $e }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($rows === [])
	<p class="current-value">No modules yet.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Module</th>
					<th scope="col">Version</th>
					<th scope="col">State</th>
					<th scope="col">On for this site</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($rows as $m)
				<tr>
					<td>
						<strong>{{ $m['name'] }}</strong> <span class="detail">{{ $m['id'] }}</span>
						@if ($m['faults'] !== [] || $m['needs'] !== [])
						<ul class="detail">
							@foreach (array_merge($m['faults'], $m['needs']) as $f)
							<li>{{ $f }}</li>
							@endforeach
						</ul>
						@endif
						@if (($m['unroled'] ?? 0) > 0)
						<p class="detail">{{ $m['unroled'] }} of its permissions {{ $m['unroled'] === 1 ? 'is' : 'are' }} in no role yet. <a href="{{ $base }}/admin/roles">Roles and Limits</a></p>
						@endif
						@if (($m['suggest'] ?? 0) > 0)
						<p class="detail">It suggests {{ $m['suggest'] }} {{ $m['suggest'] === 1 ? 'grant' : 'grants' }} for the starting roles that {{ $m['suggest'] === 1 ? 'is' : 'are' }} not there yet. <a href="{{ $base }}/admin/roles/suggested/{{ $m['id'] }}">Add suggested roles</a></p>
						@endif
						@if ($m['deleting'] ?? false)
						<p class="detail"><strong>Deleting its data stopped before the end.</strong> It cannot be switched on until that is finished. <a href="{{ $base }}/admin/modules/delete/{{ $m['id'] }}">Finish deleting</a></p>
						@elseif ($m['data'] ?? false)
						<p class="detail">
							<a href="{{ $base }}/admin/modules/data/{{ $m['id'] }}">Download its data</a>
							@if ($m['delete'] ?? false)
							· <a href="{{ $base }}/admin/modules/delete/{{ $m['id'] }}">Delete its data</a>
							@endif
						</p>
						@endif
						@if ($m['remove'] ?? false)
						<p class="detail"><a href="{{ $base }}/admin/modules/remove/{{ $m['id'] }}">Remove from the site</a></p>
						@endif
						@if (($m['drawn'] ?? null) !== null)
						<div class="detail module-faults">
							<p><strong>{{ $m['drawn']['count'] }} {{ $m['drawn']['count'] === 1 ? 'fault' : 'faults' }} while drawing pages or running its reactions</strong>, {{ $m['drawn']['first'] === $m['drawn']['latest'] ? 'at ' . $m['drawn']['latest'] : 'from ' . $m['drawn']['first'] . ' to ' . $m['drawn']['latest'] }}. The latest: {{ $m['drawn']['text'] }}</p>
							<form method="post" action="{{ $base }}/admin/modules/clear/{{ $m['id'] }}" class="inline-form">
								@csrf
								<button type="submit" class="btn btn-secondary btn-sm">Clear</button>
							</form>
						</div>
						@endif
					</td>
					<td>{{ $m['version'] }}</td>
					<td>
						<span class="badge {{ $m['state'] === 'ready' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $m['words'] }}</span>
						@if ($m['action'] !== null)
						<a href="{{ $base }}/admin/modules/accept/{{ $m['id'] }}">{{ $m['action'] }}</a>
						@endif
					</td>
					<td>
						@if ($m['on'])
						<form method="post" action="{{ $base }}/admin/modules/off/{{ $m['id'] }}" class="inline-form">
							@csrf
							On <button type="submit" class="btn btn-secondary btn-sm">Switch off</button>
						</form>
						@elseif ($m['switch'])
						<form method="post" action="{{ $base }}/admin/modules/on/{{ $m['id'] }}" class="inline-form">
							@csrf
							Off <button type="submit" class="btn btn-primary">Switch on</button>
						</form>
						@else
						Off
						@endif
					</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if (($unseen ?? []) !== [])
	<h3>Additions nobody can see</h3>
	<p>These modules add to places on the page that this site's theme does not have, so what they add there shows nowhere. A theme made for these modules, or a newer version of the module, fixes it.</p>
	<ul>
		@foreach ($unseen as $u)
		<li><strong>{{ $u['name'] }}</strong> <span class="detail">{{ $u['id'] }}</span>: {{ implode(', ', $u['points']) }}</li>
		@endforeach
	</ul>
	@endif

	@if (($removed ?? []) !== [])
	<h3>Removed modules</h3>
	<p>A backup kept when each was removed from the site: its files, and every account's settings, role grants and words for its kinds. Kept until you delete it.</p> {{-- word: the module's files in the backup --}}
	<ul>
		@foreach ($removed as $x)
		<li>
			<strong>{{ $x['name'] }}</strong> <span class="detail">{{ $x['id'] }} {{ $x['version'] }}, {{ $x['removedAt'] !== null ? 'removed ' . substr((string) $x['removedAt'], 0, 16) . ' UTC' : 'removal not finished' }}{{ $x['folder'] ? '' : ', no files' }}</span> {{-- word: the module's files in the backup --}}
			<a href="{{ $base }}/admin/modules/removed/{{ $x['backup'] }}#restore">Restore</a>
			· <a href="{{ $base }}/admin/modules/removed/{{ $x['backup'] }}#download">Download</a>
			· <a href="{{ $base }}/admin/modules/removed/{{ $x['backup'] }}#delete">Delete</a>
		</li>
		@endforeach
	</ul>
	@endif

	<h3>Add or update a module</h3>
	<p>Upload the module's zip: one folder, named as the module's id, at most {{ $maxZip }} MB. Nothing on the site changes until you have seen what the module brings and confirmed with your password. An update must have a higher version number than the copy on the site.</p> {{-- word: a folder in the zip --}}
	<form method="post" action="{{ $base }}/admin/modules/upload" enctype="multipart/form-data" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="mod-zip">Module zip</label>
			<input class="form-control" id="mod-zip" name="module" type="file" accept=".zip,application/zip" required>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('upload')Upload and check</button>
		</p>
	</form>
	<p class="hint">A module folder copied into modules/ on the server shows in the list above. No page draws it until you accept it here.</p> {{-- word: a folder on the server --}}

	{{-- M1 Part 17 step 27e (P17-Q9 A to Q12 A): a bundle's upload; its review page lists every change with a tick box. --}}
	<h3>Apply a bundle</h3>
	<p>A bundle sets up several modules at once: one zip holding bundle.json and a modules/ folder, at most {{ $maxZip }} MB. It adds or updates its modules, switches them on for this site, and sets the settings, words and suggested roles it names. You see every change, each with a tick box, before anything happens. A bundle never carries a theme.</p> {{-- word: a folder in the zip --}}
	<form method="post" action="{{ $base }}/admin/modules/bundle" enctype="multipart/form-data" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="mod-bundle">Bundle zip</label>
			<input class="form-control" id="mod-bundle" name="bundle" type="file" accept=".zip,application/zip" required>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('upload')Upload and review</button>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
