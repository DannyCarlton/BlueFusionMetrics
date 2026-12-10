{{-- Feed lines (C5 section 8; default theme). Included with:
       $feedLines   lines from FeedService::project() / home(), with
                    atText (the time in the reader's zone): parts (the
                    sentence as [text, href]: href an address inside the
                    site, built by FeedService, or null), excerpt (a
                    comment's first 140 characters, plain text, or null),
                    where (the project's name when it is not the page's
                    own, else null), count, and for a group (count > 1)
                    children, each with parts, excerpt and atText
     Every piece is printed escaped. A group opens with HTML's own
     details element: no script needed. --}}
<ol class="feed">
	@foreach ($feedLines as $l)
	<li class="feed-line">
		@if ($l['count'] > 1)
		<details class="feed-groupbox">
			<summary>
				@icon(bfm_thing_icon($l['action'])) {{-- icon: the line's sentence follows --}}
				@foreach ($l['parts'] as $pt)
				@if ($pt['href'] !== null)
				<a href="{{ $base }}{{ $pt['href'] }}">{{ $pt['text'] }}</a>
				@else
				{{ $pt['text'] }}
				@endif
				@endforeach
				@if (($l['where'] ?? null) !== null && $l['where'] !== '')
				<span class="feed-where">in {{ $l['where'] }}</span>
				@endif
				<span class="pmeta"><time datetime="{{ $l['at'] }}Z">{{ $l['atText'] }}</time></span>
			</summary>
			<ol class="feed-group">
				@foreach ($l['children'] as $c)
				<li>
					@foreach ($c['parts'] as $pt)
					@if ($pt['href'] !== null)
					<a href="{{ $base }}{{ $pt['href'] }}">{{ $pt['text'] }}</a>
					@else
					{{ $pt['text'] }}
					@endif
					@endforeach
					<span class="pmeta"><time datetime="{{ $c['at'] }}Z">{{ $c['atText'] }}</time></span>
					@if ($c['excerpt'] !== null && $c['excerpt'] !== '')
					<span class="feed-excerpt">{{ $c['excerpt'] }}</span>
					@endif
				</li>
				@endforeach
			</ol>
		</details>
		@else
		@icon(bfm_thing_icon($l['action'])) {{-- icon: the line's sentence follows --}}
		@foreach ($l['parts'] as $pt)
		@if ($pt['href'] !== null)
		<a href="{{ $base }}{{ $pt['href'] }}">{{ $pt['text'] }}</a>
		@else
		{{ $pt['text'] }}
		@endif
		@endforeach
		@if (($l['where'] ?? null) !== null && $l['where'] !== '')
		<span class="feed-where">in {{ $l['where'] }}</span>
		@endif
		<span class="pmeta"><time datetime="{{ $l['at'] }}Z">{{ $l['atText'] }}</time></span>
		@if ($l['excerpt'] !== null && $l['excerpt'] !== '')
		<span class="feed-excerpt">{{ $l['excerpt'] }}</span>
		@endif
		@endif
	</li>
	@endforeach
</ol>
