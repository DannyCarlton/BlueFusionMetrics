{{-- The person's projects as a tree (C1 Q10 C; default theme): the home
     page after login and /projects. Data:
       $notice         message after a change, or null
       $rows           ProjectService::tree() plus words: [id, name, depth,
                       parentId, color, priority, dueOn, completed, status
                       ([label, tone] or null), dueText, priorityText,
                       countText ("4 of 7 done" over its items with
                       nothing beneath, C2 Q11 B; null when it has none or
                       the person may not see its items)].
                       Visible, unarchived projects only, siblings High,
                       Normal, Low, then by name; depth counts only the
                       projects shown
       $archivedCount  archived projects the person may see
       $binCount       binned projects the person may restore
       $canCreate      projects.create (a top-level project)
       $kinds          the kinds of the modules on here (M1 Part 13 step 23b,
                       P13-Q3 A, Q7 A): a "New <label>" button each beside
                       "New project", and the Kind filter while there is any
       $kindFilter     the filter chosen: '' all, 'plain', or a kind's name;
                       each row's kindLabel is its kind's label or null
       $due, $dueActing  "due for me" (C2 plan section 9), drawn by
                       projects/due above the tree; $due null for nobody
       $numbers        the person's own overdue and due this week, beside the
                       title in the "side" arrangement (LOOK Part 5)
       $feed           the latest activity across every project the person
                       sees (C5 Q9 B): FeedService::home() with 20 lines
                       and times, drawn by feed/lines; moreUrl continues
                       on /activity (null when there is no more)
     $tourOffer  true while the person has neither said No thanks to the
                 tour nor finished it (T1), and is not acting for someone
     $lookOffer    the new look, offered to an Owner of a site that kept the
                 look it had before 1.4.0 (LOOK Part 6e, LOOK-Q11 A), until a
                 theme is chosen or an Owner says No thanks: [title, picture
                 (an address under the install, or null)], or null
     $updateOffer  a newer version's number, for an Owner of the first account
                 (UPD Part 2), or null
       $emptyStart the page with no {projects} for someone who may start one
                   (T1 Part 3b, T1-Q17 A): 'first', or 'new' when some are
                   archived; the large button takes the tour's circle, and
                   the empty "Due for you" box and the small New buttons are
                   left out. Null otherwise
     @plugins('home.blocks') (M2 Part 3 step 3d): what modules add to the
     home page, under "due for me". This is the home page after login, so
     the point is here as well as in home.tpl (a visitor's). --}}
@extends('layout')

@section('title', bfm_label('project', true))

@section('content')
<main class="boot account has-side boxes">
	@include('title', ['titleIcon' => 'kanban', 'titleWords' => bfm_label('project', true), 'titleRight' => 'projects/actions', 'titleNumbers' => $numbers])

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if (($updateOffer ?? null) !== null)
	<div class="alert alert-info update-offer" role="status">
		<p class="mb-0"><strong>BlueFusionMetrics {{ $updateOffer }} is ready.</strong> <a class="alert-link" href="{{ $base }}/admin/updates">See what is new</a></p>
	</div>
	@endif

	@if (($lookOffer ?? null) !== null)
	<section class="alert alert-primary look-offer" aria-labelledby="look-offer-heading">
		@if ($lookOffer['picture'] !== null)
		<img class="look-offer-picture" src="{{ $base }}/{{ $lookOffer['picture'] }}" alt="A page in the new look" width="560" height="350">
		@endif
		<div>
			<p id="look-offer-heading" class="fs-5 mb-2"><strong>There is a new look</strong></p>
			<p>It is called {{ $lookOffer['title'] }}: the menu goes down the left side of every page, and lists are easier to read. There are others to choose from too. Your site stays as it is until you choose one, and you can always change back.</p>
			<div class="d-flex flex-wrap align-items-center gap-2">
				<a class="btn btn-primary" href="{{ $base }}/admin/settings/look">See the looks</a>
				<form method="post" action="{{ $base }}/admin/settings/look" class="inline">
					@csrf
					<input type="hidden" name="do" value="offer-close">
					<button type="submit" class="btn btn-link">No thanks</button>
				</form>
			</div>
		</div>
	</section>
	@endif

	@if ($tourOffer ?? false)
	{{-- T1 (Danny 12-12: "an obvious notice of the available tutorial"; a box until dismissed). Take the tour opens the
	     tour's help topic; from T1 Part 3, tour.js starts the tour itself from data-tour-start. No thanks: gone for good. --}}
	<section class="alert alert-primary tour-offer" aria-labelledby="tour-offer-heading">
		<p id="tour-offer-heading" class="fs-5 mb-2"><strong>New here? Take a first tour of the site</strong></p>
		<p>It walks you through the site once, on its real pages. A circle shows each button to click, and a box beside it says what to do. You can stop at any time.</p>
		<div class="d-flex flex-wrap align-items-center gap-2">
			<a class="btn btn-primary" href="{{ $base }}/help/tutorial" data-tour-start>Take the tour</a>
			<form method="post" action="{{ $base }}/tour/close" class="inline">
				@csrf
				<button type="submit" class="btn btn-link">No thanks</button>
			</form>
		</div>
	</section>
	@endif

	{{-- The look (M3 Part 5b, Danny 11-30 A): ProjectCamp's main column and side column, as on a project's
	     overview. The side column's top part (the New buttons, Archived, Bin, the Kind filter) comes first on a
	     phone; its rest (Recent activity) after the main column. --}}
	<div class="page-cols">
	@if (($arrangement ?? 'top') !== 'side' || $kinds !== [])
	<div class="page-side page-side-top">
		@if (($arrangement ?? 'top') !== 'side')
		@include('projects/actions')
		@endif

		@if ($kinds !== [])
		<form method="get" action="{{ $base }}/projects" class="d-flex flex-wrap align-items-center gap-2 kind-filter">
			<label class="form-label mb-0" for="kind-filter">Kind</label>
			<select class="form-select" id="kind-filter" name="kind">
				<option value="" {{ $kindFilter === '' ? 'selected' : '' }}>All</option>
				<option value="plain" {{ $kindFilter === 'plain' ? 'selected' : '' }}>Plain {{ bfm_label('project', true, true) }}</option>
				@foreach ($kinds as $k)
				<option value="{{ $k['name'] }}" {{ $kindFilter === $k['name'] ? 'selected' : '' }}>{{ $k['plural'] }}</option>
				@endforeach
			</select>
			<button type="submit" class="btn btn-secondary btn-sm">Show</button>
		</form>
		@endif
	</div>
	@endif

	<div class="page-main">
		@if ($due !== null && ($emptyStart ?? null) === null)
		@include('projects/due')
		@endif

		@if (($arrangement ?? 'top') === 'side')
		<div class="box box-loose">
		@endif
		@plugins('home.blocks')
		@if (($arrangement ?? 'top') === 'side')
		</div>
		<section class="box">
		@endif

		<h2>All {{ bfm_label('project', true, true) }}</h2>
		@if ($rows === [] && $kindFilter !== '')
		<p class="current-value">None of that kind that you can see.</p>
		@elseif (($emptyStart ?? null) !== null)
		<div class="empty-start">
			<h3>{{ $emptyStart === 'first' ? 'Start your first ' : 'Start a new ' }}{{ bfm_label('project', false, true) }}</h3>
			<p>Each {{ bfm_label('project', false, true) }} holds the work for one goal: its {{ bfm_label('item', true, true) }}, {{ bfm_label('discussion', true, true) }}, {{ bfm_label('file', true, true) }} and the people working on it.</p>
			<p class="no-print"><a class="btn btn-primary btn-lg" href="{{ $base }}/projects/new" data-tour="new-project">@icon('plus-lg'){{ $emptyStart === 'first' ? 'Start your first ' : 'Start a new ' }}{{ bfm_label('project', false, true) }}</a></p>
			@if ($kinds !== [])
			<p class="no-print empty-kinds">Or start one of these:
				@foreach ($kinds as $k)
				<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/new?kind={{ $k['name'] }}">@icon('plus-lg')New {{ $k['label'] }}</a>
				@endforeach
			</p>
			@endif
		</div>
		@elseif ($rows === [] && !$canCreate && !$dueActing)
		<p class="current-value">You are not in any {{ bfm_label('project', false, true) }} yet. Whoever runs this site adds you to the {{ bfm_label('project', true, true) }} you work in, and they show up here.</p>
		@elseif ($rows === [])
		<p class="current-value">No {{ bfm_label('project', true, true) }} you can see yet.</p>
		@else
		<ul class="ptree">
			@foreach ($rows as $r)
			<li class="depth-{{ min($r['depth'], 6) }}{{ $r['completed'] ? ' done' : '' }}" data-tour-row>
				<a class="pname" href="{{ $base }}/projects/{{ $r['id'] }}" data-tour="project-link">
					@if ($r['color'] !== null)
					<span class="pcolor pcolor-{{ $r['color'] }}" aria-hidden="true"></span>
					@endif
					{{ $r['name'] }}
				</a>
				@if ($r['kindLabel'] !== null)
				<span class="pmeta row-kind">{{ $r['kindLabel'] }}</span>
				@endif
				@if ($r['status'] !== null)
				<span class="tone tone-{{ $r['status']['tone'] }}">{{ $r['status']['label'] }}<span class="visually-hidden"> ({{ ucfirst($r['status']['tone']) }})</span></span>
				@endif
				@if ($r['priority'] === 1)
				<span class="pmeta pmeta-high row-prio">High priority</span>
				@elseif ($r['priority'] === 3)
				<span class="pmeta row-prio">Low priority</span>
				@endif
				@if ($r['dueText'] !== null)
				<span class="pmeta row-due"><span class="row-word">Due<span class="row-gap"> </span></span><span class="row-date">{{ $r['dueText'] }}</span></span>
				@endif
				@if ($r['countText'] !== null)
				<span class="pmeta row-count">{{ $r['countText'] }}</span>
				@endif
				@if ($r['completed'])
				<span class="badge text-bg-success">Done</span>
				@endif
			</li>
			@endforeach
		</ul>
		@endif
		@if (($arrangement ?? 'top') === 'side')
		</section>
		@endif
	</div>

	<div class="page-side page-side-rest">
		@if ($feed['lines'] !== [])
		<section class="recent-block box" aria-labelledby="home-feed-heading">
			<h2 id="home-feed-heading">Recent activity</h2>
			@include('feed/lines', ['feedLines' => $feed['lines']])
			<p class="button-row">
				<a class="btn-link-plain" href="{{ $base }}/activity">All activity, with filters</a>
				@if ($feed['moreUrl'] !== null)
				<a class="btn-link-plain" href="{{ $base }}{{ $feed['moreUrl'] }}">Older</a>
				@endif
			</p>
		</section>
		@endif
	</div>
	</div>
</main>
@endsection
