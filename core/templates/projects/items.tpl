{{-- A project's items, on its overview (C2 plan section 8; default theme).
     Included by projects/show, so it sees that page's data. Reads:
       $items       items_list_data(): projectId; rows (below); total (every
                    item outside the bin); can (abilities(): add, any,
                    purge, workable, names, plurals); topName, topPlural
                    (level 1's names); view [mine, lost, finished, due,
                    sort, levels]; viewQuery (the view as a query string, sent
                    back by every form so a redirect keeps it); flat (a
                    filter or the due-date sort: one flat list with paths);
                    tagFilter (tags/filter's data, or null) and tagName
                    (the chosen tag, C5);
                    folding (some rows start folded); tally [mine, lost,
                    done]; links (each filter toggled, and clear)
       $binNotice   an item just went to the bin: say where it is
     A row: id, parentId, level, depth, title, pathText, levelName, done,
       dueText, overdue, moment, priority, names (assignees, "(no longer a
       member)" after any who can no longer see the items, Q8 B), lost,
       countText ("4 of 7", over items with nothing beneath, Q11 B),
       folded (beneath level 2, tree view), shownDepth, hasChildren,
       first, last, canDone, canStep, canAdd, childName, order,
       commentsText ("3 comments", or null; C3), newCount (Q13 B; links to
       the item page's "New" line), tags (C5: badges, [] for none).
     Without script everything here is a link or a form posting to the item
     routes; items.js (loaded by projects/show) ticks, reorders (drag and
     the arrows), adds in place, folds and sorts without a page load, and
     fetches this section again after each change. The ipath spans are in
     every row so the script can show the flat due-date view itself.
     The row- classes name a row's parts (LOOK Part 4): arrange-side.css puts
     each in its own place; in the "top" arrangement they say nothing, and
     the words run on as one line. "Done" in words is printed in "side"
     only, hidden from screen readers, which hear it with the title. --}}
<section class="items-section box" id="items" aria-labelledby="items-heading" data-items-section data-order-url="{{ $base }}/projects/{{ $items['projectId'] }}/items/order">
	<div class="items-head">
		<h2 id="items-heading">{{ $items['topPlural'] ?? bfm_label('item', true) }}</h2>
		<p class="items-tools">
			<a href="{{ $base }}{{ $items['links']['mine'] }}" {{ $items['view']['mine'] ? 'aria-current=true' : '' }}>Assigned to me ({{ $items['tally']['mine'] }})</a>
			@if ($items['tally']['lost'] > 0 || $items['view']['lost'])
			<a href="{{ $base }}{{ $items['links']['lost'] }}" {{ $items['view']['lost'] ? 'aria-current=true' : '' }}>Needs a new assignee ({{ $items['tally']['lost'] }})</a>
			@endif
			<a href="{{ $base }}{{ $items['links']['finished'] }}" {{ $items['view']['finished'] ? 'aria-current=true' : '' }}>Show done ({{ $items['tally']['done'] }})</a>
			<a href="{{ $base }}{{ $items['links']['sort'] }}" data-sort-toggle {{ $items['view']['sort'] === 'due' ? 'aria-current=true' : '' }}>Sort by due date</a>
			@if (!$items['flat'] && ($items['folding'] || $items['view']['levels'] === 'all'))
			<a href="{{ $base }}{{ $items['links']['levels'] }}" data-fold-all>{{ $items['view']['levels'] === 'all' ? 'Fold beneath level 2' : 'Show every level' }}</a>
			@endif
			@if ($items['view']['mine'] || $items['view']['lost'] || $items['view']['finished'] || $items['view']['sort'] === 'due' || $items['view']['levels'] === 'all' || $items['view']['tag'] !== null || $items['view']['due'] !== null)
			<a href="{{ $base }}{{ $items['links']['clear'] }}#items">Clear</a>
			@endif
			<a href="{{ $base }}/projects/{{ $items['projectId'] }}/bin">Bin</a>
		</p>
		@include('tags/filter', ['tagFilter' => $items['tagFilter']])
	</div>

	@if ($items['tagName'] !== null)
	<p class="items-note">Only {{ bfm_label('item', true, true) }} tagged "{{ $items['tagName'] }}".</p>
	@endif

	@if ($items['view']['due'] !== null)
	<p class="items-note">Only {{ bfm_label('item', true, true) }} {{ $items['view']['due'] === 'week' ? 'due today or in the next 7 days' : 'that are overdue' }}.</p>
	@endif

	<p class="alert alert-danger" role="alert" data-items-error hidden></p>

	@if ($binNotice)
	<p class="items-note">It can be restored from <a href="{{ $base }}/projects/{{ $items['projectId'] }}/bin">this {{ bfm_label('project', false, true) }}'s bin</a> until the date shown there.</p>
	@endif

	@if ($items['total'] === 0)
	{{-- T1-Q19 A: the next step, or who can take it; archived or in a flat view, the plain line. --}}
	@if ($items['can']['add'] && $items['topName'] !== null && !$items['flat'])
	<p class="current-value">No {{ bfm_label('item', true, true) }} yet. Type the first {{ bfm_mid($items['topName']) }} in the box below and click Add.</p>
	@elseif (!$items['can']['add'] && $items['can']['workable'])
	<p class="current-value">No {{ bfm_label('item', true, true) }} yet. The {{ bfm_label('project', false, true) }}'s Lead and Contributors add them (unless your site changed the roles).</p>
	@else
	<p class="current-value">No {{ bfm_label('item', true, true) }} yet.</p>
	@endif
	@elseif ($items['rows'] === [])
	<p class="current-value">Nothing in this view. <a href="{{ $base }}{{ $items['links']['clear'] }}#items">Show everything</a></p>
	@else
	<ul class="items{{ $items['flat'] ? ' flat' : '' }}{{ $items['view']['sort'] === 'due' ? ' by-due' : '' }}" data-items data-view="{{ $items['viewQuery'] }}">
		@foreach ($items['rows'] as $r)
		<li id="item-{{ $r['id'] }}" class="item depth-{{ $r['shownDepth'] }}{{ $r['done'] ? ' done' : '' }}{{ $r['overdue'] ? ' overdue' : '' }}" data-id="{{ $r['id'] }}" data-parent="{{ $r['parentId'] ?? '' }}" data-depth="{{ $r['depth'] }}" data-due="{{ $r['moment'] ?? '' }}" data-order="{{ $r['order'] }}" data-children="{{ $r['hasChildren'] ? '1' : '' }}" data-reorder="{{ $r['canStep'] ? '1' : '' }}" data-folded="{{ $r['folded'] ? '1' : '' }}" data-tour-row {{ $r['folded'] ? 'hidden' : '' }}>
			<div class="item-main">
				@if ($r['canDone'] && $r['done'])
				<form method="post" action="{{ $base }}/projects/{{ $items['projectId'] }}/items/{{ $r['id'] }}/reopen" class="inline item-tick" data-item-action>
					@csrf
					<input type="hidden" name="view" value="{{ $items['viewQuery'] }}">
					<button type="submit" class="tick tick-on" title="Reopen" aria-label="Reopen: {{ $r['title'] }}"><span aria-hidden="true">✓</span></button>
				</form>
				@elseif ($r['canDone'])
				<form method="post" action="{{ $base }}/projects/{{ $items['projectId'] }}/items/{{ $r['id'] }}/done" class="inline item-tick" data-item-action>
					@csrf
					<input type="hidden" name="view" value="{{ $items['viewQuery'] }}">
					<button type="submit" class="tick" title="Mark done" data-tour="item-done" aria-label="Mark done: {{ $r['title'] }}"><span aria-hidden="true"></span></button>
				</form>
				@else
				<span class="tick tick-static{{ $r['done'] ? ' tick-on' : '' }}" aria-hidden="true" data-tour="item-done">{{ $r['done'] ? '✓' : '' }}</span>
				@endif

				<span class="item-text">
					@if ($r['pathText'] !== '')
					<span class="ipath">{{ $r['pathText'] }} › </span>
					@endif
					<a class="ititle" href="{{ $base }}/projects/{{ $items['projectId'] }}/items/{{ $r['id'] }}" data-tour="item-link">{{ $r['title'] }}</a>
					<span class="visually-hidden">({{ $r['levelName'] }}{{ $r['done'] ? ', done' : '' }})</span>
				</span>

				<span class="item-meta">
					@if ($r['done'] && ($arrangement ?? 'top') === 'side')
					<span class="badge text-bg-success row-label" aria-hidden="true">Done</span>
					@endif
					@if ($r['priority'] === 1)
					<span class="pmeta pmeta-high row-prio">High</span>
					@elseif ($r['priority'] === 3)
					<span class="pmeta row-prio">Low</span>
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
					@if ($r['commentsText'] !== null)
					{{-- word: anchors --}}<a class="pmeta icomments" href="{{ $base }}/projects/{{ $items['projectId'] }}/items/{{ $r['id'] }}#{{ $r['newCount'] > 0 ? 'comments-new' : 'comments' }}">
						{{ $r['commentsText'] }}
						@if ($r['newCount'] > 0)
						<span class="new-count">· {{ $r['newCount'] }} new</span>
						@endif
					</a>
					@endif
					@include('tags/badges', ['tagList' => $r['tags'] ?? [], 'tagProject' => $items['projectId']])
				</span>

				@if ($r['canStep'])
				<span class="item-order">
					@if (!$r['first'])
					<form method="post" action="{{ $base }}/projects/{{ $items['projectId'] }}/items/{{ $r['id'] }}/up" class="inline" data-item-action>
						@csrf
						<input type="hidden" name="view" value="{{ $items['viewQuery'] }}">
						<button type="submit" class="btn-icon" title="Move up" aria-label="Move up: {{ $r['title'] }}"><span aria-hidden="true">↑</span></button>
					</form>
					@endif
					@if (!$r['last'])
					<form method="post" action="{{ $base }}/projects/{{ $items['projectId'] }}/items/{{ $r['id'] }}/down" class="inline" data-item-action>
						@csrf
						<input type="hidden" name="view" value="{{ $items['viewQuery'] }}">
						<button type="submit" class="btn-icon" title="Move down" aria-label="Move down: {{ $r['title'] }}"><span aria-hidden="true">↓</span></button>
					</form>
					@endif
				</span>
				@endif
			</div>
			@if ($r['canAdd'] && !$items['flat'])
			<a class="add-beneath" href="{{ $base }}/projects/{{ $items['projectId'] }}/items/new?parent={{ $r['id'] }}" data-add-parent="{{ $r['id'] }}" data-add-name="{{ $r['childName'] }}">Add {{ bfm_mid($r['childName']) }}</a>
			@endif
		</li>
		@endforeach
	</ul>
	@endif

	@if ($items['can']['add'] && $items['topName'] !== null && !$items['flat'])
	<form method="post" action="{{ $base }}/projects/{{ $items['projectId'] }}/items/new" class="quick-add" data-item-add>
		@csrf
		<input type="hidden" name="parent" value="">
		<input type="hidden" name="view" value="{{ $items['viewQuery'] }}">
		<label class="form-label" for="quick-title">New {{ bfm_mid($items['topName']) }}</label>
		<div class="quick-row">
			<input class="form-control" type="text" id="quick-title" name="title" data-tour="quick-add-title" maxlength="250" required autocomplete="off">
			<button type="submit" class="btn btn-secondary btn-sm" data-tour="quick-add-button">@icon('plus-lg')Add</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $items['projectId'] }}/items/new" data-tour="with-details">With details…</a>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $items['projectId'] }}/items/several" data-add-several>Add several…</a>
		</div>
	</form>
	@elseif (!$items['can']['workable'] && $items['total'] > 0)
	<p class="hint">Archived: {{ bfm_label('item', true, true) }} can be read but not changed.</p>
	@endif
</section>
