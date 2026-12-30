{{-- One list of files (C4 plan section 9, step 8; default theme). Included
     by files/section (a thing's own files) and comments/thread (under each
     comment), with:
       $fileList     files_rows(): id, name, show ('picture', 'audio',
                     'video', 'download', or 'original' for a photo kept
                     as sent), thumbW / thumbH (shown size, or null),
                     sizeWords, kindText, pending (being virus-checked),
                     byText ("Anna" or "Pat, for Anna"), addedText, version,
                     hasOriginal (a redrawn picture kept its original),
                     mayOriginal (this person may have the original: the
                     originals rule, FileService), can.link (may share it
                     by a no-login link, step 10: links on, "Change any
                     file", not archived, not a photo kept as sent), tags
                     (C5: badges, [] for none)
       $fileProject  the project's id, for the addresses
     Addresses are the download page's (step 9): .../files/{f}/download,
     ?original=1 for the original, and .../thumb for pictures. A file still
     being checked has no link (Q9 B). An original photo is a link only for
     those who may have it; everyone else reads "Not shown: original
     photo". Players load nothing until played (preload none). "Details"
     opens the file's own page (step 11: rename, move, delete). --}}
<ul class="file-list" data-file-list>
	@foreach ($fileList as $f)
	<li class="file file-{{ $f['show'] }}" id="file-{{ $f['id'] }}">
		@if (($arrangement ?? 'top') === 'side' && ($f['show'] !== 'picture' || $f['pending']))
		<span class="row-icon">@icon('file-earmark')</span> {{-- icon: the name follows --}}
		@endif
		@if ($f['pending'])
		<span class="file-name">{{ $f['name'] }}</span>
		<span class="badge text-bg-warning file-state">Being checked</span>
		@elseif ($f['show'] === 'original' && !$f['mayOriginal'])
		<span class="file-name">{{ $f['name'] }}</span>
		<span class="pmeta file-state">Not shown: original photo.</span>
		@elseif ($f['show'] === 'picture')
		<a class="file-thumb" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download">
			@if ($f['thumbW'] !== null)
			<img src="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/thumb" alt="{{ $f['name'] }}" width="{{ $f['thumbW'] }}" height="{{ $f['thumbH'] }}" loading="lazy">
			@else
			<img src="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/thumb" alt="{{ $f['name'] }}" loading="lazy">
			@endif
		</a>
		<a class="file-name" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download">{{ $f['name'] }}</a>
		@if ($f['hasOriginal'] && $f['mayOriginal'])
		<a class="file-original pmeta" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download?original=1">Original</a>
		@endif
		@elseif ($f['show'] === 'audio')
		<a class="file-name" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download">{{ $f['name'] }}</a>
		<audio class="file-player" controls preload="none" src="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download"></audio>
		@elseif ($f['show'] === 'video')
		<a class="file-name" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download">{{ $f['name'] }}</a>
		<video class="file-player" controls preload="none" src="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download"></video>
		@else
		<a class="file-name" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/download">{{ $f['name'] }}</a>
		@endif
		<span class="file-meta pmeta"><span class="row-facts">{{ $f['kindText'] }}, {{ $f['sizeWords'] }} · {{ $f['byText'] }}</span><span class="row-word">, </span><span class="row-date">{{ $f['addedText'] }}</span></span>
		@include('tags/badges', ['tagList' => $f['tags'] ?? [], 'tagProject' => $fileProject])
		<a class="file-open pmeta" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}">Details</a>
		@if ($f['can']['link'] ?? false)
		<a class="file-share pmeta" href="{{ $base }}/projects/{{ $fileProject }}/files/{{ $f['id'] }}/links">Share link</a>
		@endif
		@if ($f['show'] === 'original' && $f['mayOriginal'])
		<span class="badge text-bg-secondary file-state">Original photo: download only</span>
		@endif
	</li>
	@endforeach
</ul>
