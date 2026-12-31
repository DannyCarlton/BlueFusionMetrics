{{-- "Due for me" (C2 plan section 9; Q12 B, P-4 A; default theme). Included
     by projects/index, above the tree, so it sees that page's data. Reads:
       $due        ItemService::dueForMe() plus words: zone, today,
                   sections [id, name, self, count, groups [key (overdue,
                   today, week, later), label, items [id, projectId, title,
                   projectPath (only projects the viewer may see), priority,
                   due, dueText (the viewer's zone)]]]. The first section is
                   the person's own (or, while acting for someone, theirs);
                   the rest are the people they are responsible for, each
                   showing only projects both of them may see items in.
       $dueActing  acting for someone now: the heading names them
     In the "side" arrangement a heading of the person's own section has an
     id: the numbers beside the page's title lead there (LOOK Part 5).
     Undated items, items not started yet, done ones, binned ones and those
     in archived projects never reach this list. Others' sections are folded
     (details) and work without script. --}}
<section class="due box" aria-labelledby="due-heading" data-tour="due-list">
	@foreach ($due['sections'] as $s)
	@if ($s['self'])
	<h2 id="due-heading">{{ $dueActing ? 'Due for ' . $s['name'] : 'Due for you' }}</h2>
	@if ($s['count'] === 0)
	<p class="current-value">Nothing with a due date is waiting{{ $dueActing ? '' : ' for you' }}.</p>
	@endif
	@foreach ($s['groups'] as $g)
	<h3 class="due-group due-{{ $g['key'] }}"{{ ($arrangement ?? 'top') === 'side' ? ' id=due-' . $g['key'] : '' }}>{{ $g['label'] }} <span class="pmeta">({{ count($g['items']) }})</span></h3>
	<ul class="due-list">
		@foreach ($g['items'] as $i)
		<li>
			<a class="ititle" href="{{ $base }}/projects/{{ $i['projectId'] }}/items/{{ $i['id'] }}">{{ $i['title'] }}</a>
			<span class="pmeta row-where">{{ $i['projectPath'] }}</span>
			<span class="pmeta{{ $g['key'] === 'overdue' ? ' pmeta-overdue' : '' }} row-due"><span class="row-word">{{ $g['key'] === 'overdue' ? 'Was due' : 'Due' }}<span class="row-gap"> </span></span><span class="row-date">{{ $i['dueText'] }}</span></span>
			@if ($i['priority'] === 1)
			<span class="pmeta pmeta-high row-prio">High</span>
			@endif
		</li>
		@endforeach
	</ul>
	@endforeach
	@else
	<details class="due-other">
		<summary>Due for {{ $s['name'] }} ({{ $s['count'] }})</summary>
		@if ($s['count'] === 0)
		<p class="current-value">Nothing with a due date in the {{ bfm_label('project', true, true) }} you both can see.</p>
		@endif
		@foreach ($s['groups'] as $g)
		<h4 class="due-group due-{{ $g['key'] }}">{{ $g['label'] }} <span class="pmeta">({{ count($g['items']) }})</span></h4>
		<ul class="due-list">
			@foreach ($g['items'] as $i)
			<li>
				<a class="ititle" href="{{ $base }}/projects/{{ $i['projectId'] }}/items/{{ $i['id'] }}">{{ $i['title'] }}</a>
				<span class="pmeta row-where">{{ $i['projectPath'] }}</span>
				<span class="pmeta{{ $g['key'] === 'overdue' ? ' pmeta-overdue' : '' }} row-due"><span class="row-word">{{ $g['key'] === 'overdue' ? 'Was due' : 'Due' }}<span class="row-gap"> </span></span><span class="row-date">{{ $i['dueText'] }}</span></span>
				@if ($i['priority'] === 1)
				<span class="pmeta pmeta-high row-prio">High</span>
				@endif
			</li>
			@endforeach
		</ul>
		@endforeach
	</details>
	@endif
	@endforeach
</section>
