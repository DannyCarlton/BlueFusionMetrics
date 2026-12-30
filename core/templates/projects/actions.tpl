{{-- The {projects} page's own buttons and links: New, Archived and the Bin (out
     of projects/index, LOOK Part 3): at the top of the side column in the
     "top" arrangement, beside the title in "side". --}}
<p class="projects-actions">
	@if ($canCreate && ($emptyStart ?? null) === null)
	<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/new" data-tour="new-project">@icon('plus-lg')New {{ bfm_label('project', false, true) }}</a>
	@foreach ($kinds as $k)
	<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/new?kind={{ $k['name'] }}">@icon('plus-lg')New {{ $k['label'] }}</a>
	@endforeach
	@endif
	<a href="{{ $base }}/projects/archived">Archived ({{ $archivedCount }})</a>
	<a href="{{ $base }}/projects/bin">Bin ({{ $binCount }})</a>
</p>
