{{-- A project's overview (C1 plan section 9; default theme). Data:
       $head, $tab     for projects/head (tab 'overview')
       $notice         message after a change, or null
       $error          a refusal, or null
       $p              ProjectService::show(): id, name, description,
                       descriptionHtml (built by Markdown::toHtml, every tag
                       its own), visibility, priority, statusId, status
                       ([label, tone, setBy, setAt] or null), statuses (this
                       project's own labels [id, label, tone]), completedAt,
                       completedByName, archivedIn, archivedInName, levels,
                       children, can
       $can            what the person may do here (also in $p)
       $priorityText   High / Normal / Low
       $startText, $dueText, $statusSetAt, $completedAt   words, or null
       $children       visible sub-projects, as tree rows
       $archived       archived itself or with a project above
       $canJoin        projects.join_any and not a member (B3 Q4 B)
       $roles          project roles [id, name], for Join
       $acting         acting for someone now (joining is refused then)
       $memberCount, $memberNames   who is in it (when members.view)
       $notices        administrator joins and acting-for entries
       $tones          tone key => word
       $items          the item list (C2), or null when the person may not
                       see this project's items; drawn by projects/items
       $binNotice      an item just went to the bin
       $canCopy        somewhere a copy may go (C2 plan section 11); offered
                       while archived too, as a template
       $kinds          the kinds on here other than this project's own (M1
                       Part 13 step 23b): "Add a <label> inside it" each.
                       The plain button makes one of this project's kind
                       (P13-Q2 A); "Add a plain ... inside it" when it has one
       $discussions    the Discussions block (C3 section 9): rows (the 5
                       with the latest activity, discussions_row(), with
                       newCount, Q13 B, and tags, C5), total,
                       can (view, start, workable); null without
                       comment.view
       $filesBlock     the Files block (C4 section 9): files (the 5 newest
                       free-standing, files_rows()), total, and while it is
                       empty add and locked (T1-Q21 A); null without
                       file.view
       $recent         Recent activity (C5 Q9 B): FeedService::project()
                       with 10 lines and times, drawn by feed/lines
       $projectFollow  NotificationService::projectFollowView() (C6):
                       "Follow this project", drawn by
                       notifications/project-follow
     Buttons follow $can; every action checks again on the server. While
     archived only Unarchive, Move and Delete are offered (rule 9).
     Named points (M1 Part 6 step 14): project.sidebar after the
     description, at the top of the main column (M3 Part 5b: the details
     moved to the side column), project.after at the end; project.tabs is in
     projects/head. Each carries the project (bfm_point_project).
     In the "side" arrangement every part is a box of its own (LOOK Part 4):
     main's class boxes, and each part in a .box. --}}
@extends('layout')

@section('title', $p['name'])

{{-- items.js does nothing on a page without [data-items-section]. --}}
@section('scripts')
<script src="{{ bfm_asset($base, 'js/items.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account has-side boxes">
	@include('projects/head')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($canJoin)
	<div class="alert alert-warning join-box">
		<p>You can see this {{ bfm_label('project', false, true) }} but have not joined it. As an administrator you may join; its {{ bfm_label('member', true, true) }} are shown that you joined as an administrator.</p>
		@if ($acting)
		<p>Stop acting for someone first: joining is something you do as yourself.</p>
		@endif
		<form method="post" action="{{ $base }}/projects/{{ $p['id'] }}/join" class="inline-form">
			@csrf
			<label class="form-label" for="join-role">Join as</label>
			<select class="form-select" id="join-role" name="role">
				@foreach ($roles as $r)
				<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>
				@endforeach
			</select>
			<button type="submit" class="btn btn-primary">Join</button>
		</form>
	</div>
	@endif

	@if ($archived)
	<div class="alert alert-warning project-state">
		@if ($p['archivedIn'] === $p['id'])
		<p>Archived: it can be seen but not changed.</p>
		@if ($can['project.edit'])
		<p><a href="{{ $base }}/projects/{{ $p['id'] }}/unarchive">Unarchive…</a></p>
		@endif
		@else
		<p>Archived with "{{ $p['archivedInName'] }}": it can be seen but not changed until that is unarchived.</p>
		@endif
	</div>
	@endif

	{{-- The look (M3 Part 5b, Danny 11-30 A): ProjectCamp's main column and side column. The side column is two
	     parts so a phone shows Status and Details first, then the main column, then the rest (arrange-top.css's .page-cols
	     grid places them; from 992 pixels up both parts form one column on the right). --}}
	<div class="page-cols">
	<div class="page-side page-side-top">
		@if (($arrangement ?? 'top') === 'side')
		<section class="box">
		@endif
		<h2>Status</h2>
		<div class="status-line">
			@if ($p['status'] !== null)
			<span class="tone tone-{{ $p['status']['tone'] }}">{{ $p['status']['label'] }}<span class="visually-hidden"> ({{ $tones[$p['status']['tone']] }})</span></span>
			<span class="pmeta">Set{{ $p['status']['setBy'] !== null ? ' by ' . $p['status']['setBy'] : '' }}{{ $statusSetAt !== null ? ' on ' . $statusSetAt : '' }}</span>
			@else
			<span class="pmeta">No status set.</span>
			@endif
			@if ($p['completedAt'] !== null)
			<span class="badge text-bg-success">Done</span>
			<span class="pmeta">Marked done{{ $p['completedByName'] !== null ? ' by ' . $p['completedByName'] : '' }}{{ $completedAt !== null ? ' on ' . $completedAt : '' }}</span>
			@endif
		</div>
		@if ($can['project.edit'] && !$archived && $p['statuses'] !== [])
		<form method="post" action="{{ $base }}/projects/{{ $p['id'] }}/status" class="inline-form">
			@csrf
			<label for="status-id" class="visually-hidden">Status</label>
			<select class="form-select" id="status-id" name="status_id">
				<option value="">No status</option>
				@foreach ($p['statuses'] as $s)
				<option value="{{ $s['id'] }}" {{ $s['id'] === $p['statusId'] ? 'selected' : '' }}>{{ $s['label'] }} ({{ $tones[$s['tone']] }})</option>
				@endforeach
			</select>
			<button type="submit" class="btn btn-secondary btn-sm">Set status</button>
		</form>
		@endif

		@if (($arrangement ?? 'top') === 'side')
		</section>
		@endif
		@if (($arrangement ?? 'top') === 'side')
		<section class="box">
		@endif
		<h2>Details</h2>
		<dl>
			<dt>Priority</dt><dd>{{ $priorityText }}</dd>
			<dt>Starts</dt><dd>{{ $startText ?? 'Not set' }}</dd>
			<dt>Due</dt><dd>{{ $dueText ?? 'Not set' }}</dd>
			<dt>Who can see it</dt><dd>{{ $p['visibility'] === 'open' ? 'Open' : bfm_label('member', true) . ' only' }}</dd>
		</dl>
		@if (($arrangement ?? 'top') === 'side')
		</section>
		@endif
	</div>

	<div class="page-main">
		@if ($p['description'] !== '')
		@if (($arrangement ?? 'top') === 'side')
		<div class="box">
		@endif
		<div class="description">
			{!! $p['descriptionHtml'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
		</div>
		@if (($arrangement ?? 'top') === 'side')
		</div>
		@endif
		@endif

		@if (($arrangement ?? 'top') === 'side')
		<div class="box box-loose">
		@endif
		@plugins('project.sidebar', ['project' => bfm_point_project($head)])
		@if (($arrangement ?? 'top') === 'side')
		</div>
		@endif

		@if ($items !== null)
		@include('projects/items')
		@endif

		@if ($discussions !== null)
		<section class="discussions-block box" aria-labelledby="discussions-heading">
			<h2 id="discussions-heading">{{ bfm_label('discussion', true) }}</h2>
			@if ($discussions['rows'] === [])
			@if ($discussions['can']['start'])
			<p class="current-value">No {{ bfm_label('discussion', true, true) }} yet. Start one to talk something over with the {{ bfm_label('project', false, true) }}'s {{ bfm_label('member', true, true) }}.</p>
			@elseif ($discussions['can']['workable'])
			<p class="current-value">No {{ bfm_label('discussion', true, true) }} yet. The Lead and Contributors can start one (unless your site changed the roles).</p>
			@else
			<p class="current-value">No {{ bfm_label('discussion', true, true) }} yet.</p>
			@endif
			@else
			<ul class="discussion-list">
				@foreach ($discussions['rows'] as $d)
				<li>
					@if (($arrangement ?? 'top') === 'side')
					<span class="row-icon">@icon('chat-left-text')</span> {{-- icon: the title follows --}}
					@endif
					<a class="dtitle" href="{{ $base }}/projects/{{ $p['id'] }}/discussions/{{ $d['id'] }}">{{ $d['title'] }}</a>
					<span class="pmeta row-said"><span class="row-facts">{{ $d['commentsText'] }}</span><span class="row-word">, last activity </span><span class="row-date">{{ $d['lastText'] }}</span></span>
					@if ($d['newCount'] > 0)
					<a class="new-count" href="{{ $base }}/projects/{{ $p['id'] }}/discussions/{{ $d['id'] }}#comments-new">{{ $d['newCount'] }} new</a>
					@endif
					@include('tags/badges', ['tagList' => $d['tags'] ?? [], 'tagProject' => $p['id']])
				</li>
				@endforeach
			</ul>
			@endif
			<p class="button-row">
				@if ($discussions['total'] > 0)
				<a class="btn-link-plain" href="{{ $base }}/projects/{{ $p['id'] }}/discussions">All {{ bfm_label('discussion', true, true) }} ({{ $discussions['total'] }})</a>
				@endif
				@if ($discussions['can']['start'])
				<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $p['id'] }}/discussions/new">@icon('plus-lg')New {{ bfm_label('discussion', false, true) }}</a>
				@endif
			</p>
		</section>
		@endif

		@if ($filesBlock !== null)
		<section class="files-block box" aria-labelledby="files-block-heading">
			<h2 id="files-block-heading">{{ bfm_label('file', true) }}</h2>
			@if ($filesBlock['files'] === [])
			@if ($filesBlock['add'])
			<p class="current-value empty-next">No {{ bfm_label('file', true, true) }} yet. Upload them on the <a href="{{ $base }}/projects/{{ $p['id'] }}/files">{{ bfm_label('file', true) }}</a> page.</p>
			@elseif (!$filesBlock['locked'])
			<p class="current-value">No {{ bfm_label('file', true, true) }} yet. The Lead and Contributors can upload them (unless your site changed the roles).</p>
			@else
			<p class="current-value">No {{ bfm_label('file', true, true) }} yet.</p>
			@endif
			@else
			@include('files/list', ['fileList' => $filesBlock['files'], 'fileProject' => $p['id']])
			@endif
			@if ($filesBlock['files'] !== [] || !$filesBlock['add'])
			<p class="button-row">
				<a class="btn-link-plain" href="{{ $base }}/projects/{{ $p['id'] }}/files">{{ $filesBlock['total'] > 0 ? 'All ' . bfm_label('file', true, true) . ' (' . $filesBlock['total'] . ')' : bfm_label('file', true) }}</a>
			</p>
			@endif
		</section>
		@endif

		<section class="recent-block box" aria-labelledby="recent-heading">
			<h2 id="recent-heading">Recent activity</h2>
			@if ($recent['lines'] === [])
			<p class="current-value">No activity yet. What anyone does in this {{ bfm_label('project', false, true) }} shows here, newest first.</p>
			@else
			@include('feed/lines', ['feedLines' => $recent['lines']])
			@endif
			<p class="button-row">
				<a class="btn-link-plain" href="{{ $base }}/projects/{{ $p['id'] }}/activity">All activity</a>
			</p>
		</section>
	</div>

	<div class="page-side page-side-rest">
		@if (($arrangement ?? 'top') === 'side')
		<section class="box">
		@endif
		<h2 id="follow-heading">Following</h2>
		@include('notifications/project-follow')
		@if (($arrangement ?? 'top') === 'side')
		</section>
		@endif

		@if (($arrangement ?? 'top') === 'side')
		<section class="box">
		@endif
		<h2>Inside it</h2>
		@if ($children === [])
		@if ($can['project.edit'] && !$archived)
		<p class="current-value">None yet. Each {{ bfm_label('project', false, true) }} inside this one has its own {{ bfm_label('item', true, true) }} and the same {{ bfm_label('member', true, true) }}.</p>
		@else
		<p class="current-value">No {{ bfm_label('project', true, true) }} inside this one.</p>
		@endif
		@else
		<ul class="ptree">
			@foreach ($children as $r)
			<li class="{{ $r['completed'] ? 'done' : '' }}">
				<a class="pname" href="{{ $base }}/projects/{{ $r['id'] }}">
					@if ($r['color'] !== null)
					<span class="pcolor pcolor-{{ $r['color'] }}" aria-hidden="true"></span>
					@endif
					{{ $r['name'] }}
				</a>
				@if ($r['status'] !== null)
				<span class="tone tone-{{ $r['status']['tone'] }}">{{ $r['status']['label'] }}<span class="visually-hidden"> ({{ $tones[$r['status']['tone']] }})</span></span>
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
		@if ($can['project.edit'] && !$archived)
		<p class="button-row">
			<a class="btn btn-secondary btn-sm" data-tour="new-inside" href="{{ $base }}/projects/new?parent={{ $p['id'] }}">@icon('plus-lg')New {{ $head['kindLabel'] ?? bfm_label('project', false, true) }} inside it</a>
			@foreach ($kinds as $k)
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/new?parent={{ $p['id'] }}&amp;kind={{ $k['name'] }}">@icon('plus-lg')New {{ $k['label'] }} inside it</a>
			@endforeach
			@if ($head['kindLabel'] !== null)
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/new?parent={{ $p['id'] }}&amp;kind=plain">@icon('plus-lg')New plain {{ bfm_label('project', false, true, 0) }} inside it</a>
			@endif
		</p>
		@endif

		@if (($arrangement ?? 'top') === 'side')
		</section>
		@endif

		@if ($can['members.view'])
		@if (($arrangement ?? 'top') === 'side')
		<section class="box">
		@endif
		<h2>{{ bfm_label('member', true) }}</h2>
		<p>
			@if ($memberCount === 0)
			Nobody yet.
			@else
			{{ $memberCount }} {{ bfm_label('member', $memberCount !== 1, true) }}: {{ implode(', ', $memberNames) }}{{ $memberCount > count($memberNames) ? ', …' : '' }}
			@endif
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $p['id'] }}/members">{{ ($can['members.manage'] ? 'Manage ' : 'See ') . bfm_label('member', true, true) }}</a>
		</p>
		@if ($notices !== [])
		<ul class="plain">
			@foreach ($notices as $n)
			<li>{{ $n['who'] }} {{ $n['what'] }}{{ $n['for'] !== null ? ' (' . $n['for'] . ')' : '' }}, {{ $n['atText'] }}</li>
			@endforeach
		</ul>
		@endif
		@if (($arrangement ?? 'top') === 'side')
		</section>
		@endif
		@endif

		@if ($can['project.edit'] || $can['project.delete'] || $canCopy)
		@if (($arrangement ?? 'top') === 'side')
		<section class="box">
		@endif
		<h2>Actions</h2>
		<div class="button-row">
			@if ($can['project.edit'] && !$archived)
			@if ($p['completedAt'] === null)
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $p['id'] }}/complete">@icon('check2-square')Mark done…</a>
			@else
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $p['id'] }}/reopen">@icon('arrow-counterclockwise')Reopen…</a>
			@endif
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $p['id'] }}/archive">@icon('archive')Archive…</a>
			@endif
			@if ($can['project.delete'])
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $p['id'] }}/move">@icon('folder-symlink')Move…</a>
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $p['id'] }}/delete">@icon('trash')Delete…</a>
			@endif
			@if ($canCopy)
			<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $p['id'] }}/copy">@icon('copy')Copy…</a>
			@endif
		</div>
		@if (($arrangement ?? 'top') === 'side')
		</section>
		@endif
		@endif
	</div>
	</div>

	@if (($arrangement ?? 'top') === 'side')
	<div class="box box-loose">
	@endif
	@plugins('project.after', ['project' => bfm_point_project($head)])
	@if (($arrangement ?? 'top') === 'side')
	</div>
	@endif
</main>
@endsection
