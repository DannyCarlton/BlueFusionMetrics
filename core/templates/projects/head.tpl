{{-- Header of every page about one project (C1; default theme). Included,
     so it sees the including page's data:
       $head         [id, name, path, color, archived, can]: path holds only
                     projects the person may see (a parent they cannot see
                     is left out), and ends with the project's own name
       $tab          'overview', 'activity', 'members', 'tags', 'edit' or
                     'setup'
     The tabs follow $head['can']; each page checks again on the server.
     Details and Setup are hidden while archived: nothing can change then.
     In the "side" arrangement (LOOK Part 3) the project's color is a round
     tile with an icon before its name, in place of the small square, and its
     numbers stand beside the name (LOOK Part 5): $projectNumbers, shared by
     core/services.php, reads them for this id, in that arrangement only.
     @plugins('project.tabs') (M1 Part 6 step 14): tabs modules add, after
     core's, on every page that has this header; $head['kind'] is the
     project's kind or null (M1 Part 13 step 23b: null too while the kind's
     module is off here), and $head['kindLabel'] its words ("Course"),
     shown under the name.
     $head['tabs'] (M1 Part 13 step 23c, P13-Q5 A): module pages drawn as
     tabs after core's and before project.tabs additions, each [label, href
     (without $base), key]; current when $tab is 'module:' and its key. --}}
<header class="project-head">
	@if ($head['path'] !== $head['name'])
	<p class="path">{{ $head['path'] }}</p>
	@endif
	@if (($arrangement ?? 'top') === 'side')
	<div class="title-line">
	@endif
	<h1>
		@if (($arrangement ?? 'top') === 'side')
		<span class="title-tile{{ $head['color'] !== null ? ' pcolor-' . $head['color'] : '' }}">@icon('kanban')</span><span class="title-words">{{ $head['name'] }}</span> {{-- icon: the name follows in its own span --}}
		@elseif ($head['color'] !== null)
		<span class="pcolor pcolor-{{ $head['color'] }}" title="{{ ucfirst($head['color']) }}" aria-hidden="true"></span>
		@endif
		@if (($arrangement ?? 'top') !== 'side')
		{{ $head['name'] }}
		@endif
	</h1>
	@if (($arrangement ?? 'top') === 'side')
	@include('title-numbers', ['titleNumbers' => bfm_title_numbers(($projectNumbers ?? null) === null ? null : $projectNumbers((int) $head['id']), $base . '/projects/' . $head['id'])])
	</div>
	@endif
	@if (($head['kindLabel'] ?? null) !== null)
	<p class="sub">{{ $head['kindLabel'] }}</p>
	@endif
</header>
<nav class="nav nav-underline" aria-label="{{ bfm_label('project') }}">
	<a class="nav-link{{ $tab === 'overview' ? ' active' : '' }}" href="{{ $base }}/projects/{{ $head['id'] }}" {{ $tab === 'overview' ? 'aria-current=page' : '' }}>@icon('house')Overview</a>
	<a class="nav-link{{ $tab === 'activity' ? ' active' : '' }}" href="{{ $base }}/projects/{{ $head['id'] }}/activity" {{ $tab === 'activity' ? 'aria-current=page' : '' }}>@icon('activity')Activity</a>
	@if ($head['can']['members.view'])
	<a class="nav-link{{ $tab === 'members' ? ' active' : '' }}" href="{{ $base }}/projects/{{ $head['id'] }}/members" {{ $tab === 'members' ? 'aria-current=page' : '' }}>@icon('people'){{ bfm_label('member', true) }}</a>
	@endif
	@if ($head['can']['tag.view'] ?? false)
	<a class="nav-link{{ $tab === 'tags' ? ' active' : '' }}" href="{{ $base }}/projects/{{ $head['id'] }}/tags" {{ $tab === 'tags' ? 'aria-current=page' : '' }}>@icon('tags')Tags</a>
	@endif
	@if ($head['can']['project.edit'] && !$head['archived'])
	<a class="nav-link{{ $tab === 'edit' ? ' active' : '' }}" href="{{ $base }}/projects/{{ $head['id'] }}/edit" {{ $tab === 'edit' ? 'aria-current=page' : '' }}>@icon('pencil')Details</a>
	<a class="nav-link{{ $tab === 'setup' ? ' active' : '' }}" href="{{ $base }}/projects/{{ $head['id'] }}/setup" {{ $tab === 'setup' ? 'aria-current=page' : '' }}>@icon('gear')Setup</a>
	@endif
	@foreach (($head['tabs'] ?? []) as $t)
	<a class="nav-link{{ $tab === 'module:' . $t['key'] ? ' active' : '' }}" href="{{ $base }}{{ $t['href'] }}" {{ $tab === 'module:' . $t['key'] ? 'aria-current=page' : '' }}>@icon('puzzle'){{ $t['label'] }}</a>
	@endforeach
	@plugins('project.tabs', ['project' => bfm_point_project($head)])
</nav>
