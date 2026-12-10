{{-- Newer / Older for a feed or the Site log (C5 section 8; default
     theme). Included with $newerUrl, $olderUrl (addresses without the base,
     or null when there is no such page) and $pageFeed (capped: the row cap
     stopped this page). The links carry an entry number, never a page
     number. --}}
@if ($pageFeed['capped'])
<p class="hint">Only part of the log was looked at for this page, to keep it quick. Older continues from where it stopped.</p>
@endif
@if ($newerUrl !== null || $olderUrl !== null)
<nav class="feed-paging" aria-label="More activity">
	<ul class="pagination">
		@if ($newerUrl !== null)
		<li class="page-item"><a class="page-link" href="{{ $base }}{{ $newerUrl }}" rel="prev">Newer</a></li>
		@endif
		@if ($olderUrl !== null)
		<li class="page-item"><a class="page-link" href="{{ $base }}{{ $olderUrl }}" rel="next">Older</a></li>
		@endif
	</ul>
</nav>
@endif
