{{-- The tags on what moves (C5 Q6 B; default theme), on the move review
     pages for items, discussions and files. Included; reads
     $review['tags'], TagService::moveReview(), or null when nothing changes
     project (then nothing is drawn):
       kept      names: the other project has a tag of the same name
       made      names: added to the other project's list (the mover may
                 manage tags there, and it has room)
       dropped   [name, reason]: taken off
       links     how many tags are on what moves, in all
       hidden    the mover may not see this project's tags: only the count
                 is shown, and the same rules apply
     Each name is shown once, however many things carry it. --}}
@if (($review['tags'] ?? null) !== null && $review['tags']['links'] > 0)
<h3>Tags</h3>
@if ($review['tags']['hidden'])
<p>What moves carries {{ $review['tags']['links'] === 1 ? '1 tag' : $review['tags']['links'] . ' tags' }}. Each is kept when the other {{ bfm_label('project', false, true) }} has a tag of the same name, added to its list when you may manage its tags, and otherwise taken off.</p>
@else
<dl class="tag-review">
	@if ($review['tags']['kept'] !== [])
	<dt>Kept</dt>
	<dd>{{ implode(', ', $review['tags']['kept']) }} <span class="pmeta">(the other {{ bfm_label('project', false, true) }} has {{ count($review['tags']['kept']) === 1 ? 'this tag' : 'these tags' }})</span></dd>
	@endif
	@if ($review['tags']['made'] !== [])
	<dt>Added to its list</dt>
	<dd>{{ implode(', ', $review['tags']['made']) }}</dd>
	@endif
	@if ($review['tags']['dropped'] !== [])
	<dt>Taken off</dt>
	<dd>
		<ul class="review-list">
			@foreach ($review['tags']['dropped'] as $dr)
			<li>{{ $dr['name'] }} <span class="pmeta">({{ $dr['reason'] }})</span></li>
			@endforeach
		</ul>
	</dd>
	@endif
</dl>
@endif
@endif
