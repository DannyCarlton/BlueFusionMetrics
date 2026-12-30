{{-- One item (C2 plan section 8; default theme), with its files (C4) and
     its comment thread (C3). Data:
       $head, $tab      for projects/head (tab 'overview')
       $notice, $error  after a change / a refusal, or null
       $i               ItemService::show(): id, projectId, parentId, level,
                        levelName, childLevelName, title, notes, notesHtml
                        (built by Markdown::toHtml, every tag its own),
                        startOn, priority, due, completedAt,
                        completedByName, createdByName, path [id, title,
                        level] (the items above it, top first), zone
       $can             change, done, add (as show() gives them) and
                        workable (not archived)
       $children        the items directly beneath it, as list rows
                        (items_row(): title, levelName, done, dueText,
                        overdue, names, countText, ...; commentsText and
                        newCount, C3)
       $people          assignees [id, name, lost, assignedBy, assignedAt,
                        assignedText]; lost = can no longer see this
                        project's items (Q8 B)
       $dueText, $overdue, $startText, $priorityText, $createdText,
       $completedText   words, or null
       $thread          comments_thread_data() (C3), or null when the
                        person may not see comments here
       $files           files_section_data() (C4), or null when the
                        person may not see files here; drawn by
                        files/section
       $tagForm         tags_thing_data() (C5), or null when the person
                        may not see tags here; drawn by tags/thing.
                        tags.js adds the picker's filter and "New tag";
                        children rows carry tags (badges) too
       $follow          NotificationService::followView() + action (C6):
                        the Follow button, drawn by notifications/follow
     Buttons follow $can; every action checks again on the server.
     Named points (M1 Part 6 step 14): item.sidebar after the facts and
     notes, item.after after the comments. Each carries the project and
     the item (bfm_point_project, bfm_point_item).
     In the "side" arrangement the page is a stack of boxes (LOOK Part 4):
     main's class boxes, and each part in a .box. --}}
@extends('layout')

@section('title', $i['title'])

{{-- comments.js does nothing on a page without [data-comments];
     mentions.js nothing without a textarea[data-mention-url]; files.js
     nothing without a form[data-file-form] or a comment form's file field.
     files.js comes first: comments.js sends files through it. --}}
@section('scripts')
<script src="{{ bfm_asset($base, 'js/files.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/comments.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/mentions.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/tags.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account boxes">
	@include('projects/head')

	<nav class="item-path" aria-label="Where it is">
		<a href="{{ $base }}/projects/{{ $head['id'] }}#items">{{ $head['name'] }}</a>
		@foreach ($i['path'] as $up)
		<span aria-hidden="true">›</span>
		<a href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $up['id'] }}">{{ $up['title'] }}</a>
		@endforeach
	</nav>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if (($arrangement ?? 'top') === 'side')
	<div class="box item-box">
	@endif
	<div class="item-heading">
		<p class="level-name">{{ $i['levelName'] }}</p>
		<h2 class="item-title{{ $i['completedAt'] !== null ? ' done' : '' }}">{{ $i['title'] }}</h2>
		@if ($i['completedAt'] !== null)
		<p class="status-line">
			<span class="badge text-bg-success">Done</span>
			<span class="pmeta">Marked done{{ $i['completedByName'] !== null ? ' by ' . $i['completedByName'] : '' }}{{ $completedText !== null ? ' on ' . $completedText : '' }}</span>
		</p>
		@endif
	</div>

	@include('notifications/follow')

	@if ($can['done'] && $can['workable'])
	<div class="button-row">
		@if ($i['completedAt'] === null)
		<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/done" class="inline">
			@csrf
			<input type="hidden" name="back" value="item">
			<button type="submit" class="btn btn-primary">@icon('check2-square')Mark done</button>
		</form>
		@else
		<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/reopen" class="inline">
			@csrf
			<input type="hidden" name="back" value="item">
			<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Reopen</button>
		</form>
		@endif
	</div>
	@endif

	<dl class="item-facts">
		<dt>Due</dt>
		<dd>
			@if ($dueText === null)
			Not set
			@else
			<span class="{{ $overdue ? 'pmeta-overdue' : '' }}">{{ $dueText }}{{ $overdue ? ' (overdue)' : '' }}</span>
			@if ($i['due']['time'] !== null)
			<span class="pmeta">{{ $i['zone'] }}</span>
			@endif
			@endif
		</dd>
		<dt>Starts</dt><dd>{{ $startText ?? 'Not set' }}</dd>
		<dt>Priority</dt><dd>{{ $priorityText }}</dd>
		<dt>Assigned to</dt>
		<dd>
			@if ($people === [])
			Nobody
			@else
			<ul class="plain assignees">
				@foreach ($people as $a)
				<li>
					{{ $a['name'] }}
					@if ($a['lost'])
					<span class="badge text-bg-warning">no longer in this {{ bfm_label('project', false, true) }}</span>
					@endif
					<span class="pmeta">assigned{{ $a['assignedBy'] !== null ? ' by ' . $a['assignedBy'] : '' }}{{ $a['assignedText'] !== null ? ', ' . $a['assignedText'] : '' }}</span>
				</li>
				@endforeach
			</ul>
			@endif
		</dd>
		<dt>Added</dt><dd>{{ $i['createdByName'] ?? 'Unknown' }}{{ $createdText !== null ? ', ' . $createdText : '' }}</dd>
	</dl>

	@if ($i['notes'] !== null && $i['notes'] !== '')
	<div class="description">
		{!! $i['notesHtml'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
	</div>
	@endif

	@plugins('item.sidebar', ['project' => bfm_point_project($head), 'item' => bfm_point_item($i)])

	@if ($tagForm !== null)
	@include('tags/thing')
	@endif
	@if (($arrangement ?? 'top') === 'side')
	</div>
	@endif

	@if ($files !== null)
	@include('files/section')
	@endif

	@if ($i['childLevelName'] !== null)
	@if (($arrangement ?? 'top') === 'side')
	<section class="box">
	@endif
	<h2>Beneath it</h2>
	@if ($children === [])
	<p class="current-value">Nothing yet.</p>
	@else
	<ul class="items flat">
		@foreach ($children as $r)
		<li class="item{{ $r['done'] ? ' done' : '' }}{{ $r['overdue'] ? ' overdue' : '' }}">
			<div class="item-main">
				<span class="tick tick-static{{ $r['done'] ? ' tick-on' : '' }}" aria-hidden="true">{{ $r['done'] ? '✓' : '' }}</span>
				<span class="item-text">
					<a class="ititle" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $r['id'] }}">{{ $r['title'] }}</a>
					<span class="visually-hidden">({{ $r['levelName'] }}{{ $r['done'] ? ', done' : '' }})</span>
				</span>
				<span class="item-meta">
					@if ($r['done'] && ($arrangement ?? 'top') === 'side')
					<span class="badge text-bg-success row-label" aria-hidden="true">Done</span>
					@endif
					@if ($r['dueText'] !== null)
					<span class="pmeta{{ $r['overdue'] ? ' pmeta-overdue' : '' }} row-due"><span class="{{ $r['overdue'] ? 'row-late' : 'row-word' }}">{{ $r['overdue'] ? 'Overdue' : 'Due' }}<span class="row-gap">{{ $r['overdue'] ? ', ' : ' ' }}</span></span><span class="row-date">{{ $r['dueText'] }}</span></span>
					@endif
					@if ($r['names'] !== '')
					<span class="pmeta{{ $r['lost'] ? ' pmeta-lost' : '' }} row-who">{{ $r['names'] }}</span>
					@endif
					@if ($r['countText'] !== null)
					<span class="pmeta icount">{{ $r['countText'] }}</span>
					@endif
					@include('tags/badges', ['tagList' => $r['tags'] ?? [], 'tagProject' => $head['id']])
					@if ($r['commentsText'] !== null)
					{{-- word: anchors --}}<a class="pmeta icomments" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $r['id'] }}#{{ $r['newCount'] > 0 ? 'comments-new' : 'comments' }}">
						{{ $r['commentsText'] }}
						@if ($r['newCount'] > 0)
						<span class="new-count">· {{ $r['newCount'] }} new</span>
						@endif
					</a>
					@endif
				</span>
			</div>
		</li>
		@endforeach
	</ul>
	@endif
	@if ($can['add'] && $can['workable'])
	<p class="button-row">
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/items/new?parent={{ $i['id'] }}&amp;back=item">@icon('plus-lg')Add {{ bfm_mid($i['childLevelName']) }} beneath it</a>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/items/several?parent={{ $i['id'] }}">Add several beneath it…</a>
	</p>
	@endif
	@if (($arrangement ?? 'top') === 'side')
	</section>
	@endif
	@endif

	@if ($can['change'] && $can['workable'])
	@if (($arrangement ?? 'top') === 'side')
	<section class="box">
	@endif
	<h2>Actions</h2>
	<div class="button-row">
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/edit">@icon('pencil')Change…</a>
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/move">@icon('folder-symlink')Move…</a>
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/delete">@icon('trash')Delete…</a>
	</div>
	@if (($arrangement ?? 'top') === 'side')
	</section>
	@endif
	@endif

	@if ($thread !== null)
	@include('comments/thread')
	@endif

	@if (($arrangement ?? 'top') === 'side')
	<div class="box box-loose">
	@endif
	@plugins('item.after', ['project' => bfm_point_project($head), 'item' => bfm_point_item($i)])
	@if (($arrangement ?? 'top') === 'side')
	</div>
	@endif

	<p class="auth-links"><a href="{{ $base }}/projects/{{ $head['id'] }}#items">Back to {{ $head['name'] }}</a></p>
</main>
@endsection
