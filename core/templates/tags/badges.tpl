{{-- A thing's tags as badges (C5 plan section 6; default theme). Included
     with:
       $tagList     the tags, by name: id, name, color (one of the 12
                    project colors, or null)
       $tagProject  the project's id, for each badge's link to its tag's
                    page
     The name is always the badge's text; the color is a mark beside it,
     never the only sign (as project colors, C1 P-6 A). Nothing is drawn
     for no tags. --}}
@if ($tagList !== [])
<span class="tag-badges">
	@foreach ($tagList as $tg)
	<a class="tag-badge" href="{{ $base }}/projects/{{ $tagProject }}/tags/{{ $tg['id'] }}">
		@if ($tg['color'] !== null)
		<span class="pcolor pcolor-{{ $tg['color'] }}" aria-hidden="true"></span>
		@endif
		<span class="visually-hidden">Tag: </span>{{ $tg['name'] }}
	</a>
	@endforeach
</span>
@endif
