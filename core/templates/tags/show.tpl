{{-- One tag's page (C5 Q5 B, plan section 6; default theme): everything
     carrying it that the reader can see, grouped by kind. Data:
       $head, $tab     for projects/head (tab 'tags')
       $t              the tag: id, name, color
       $items          id, title, pathText (the items above it), levelName,
                       done; in the items list's order
       $discussions    discussions_row(): id, title, authorName,
                       commentsText, lastText
       $files          files_rows() plus wherePath, whereTitle (the Files
                       page, a folder, or the item or discussion it is on)
       $modules        (M1 Part 10b step 20d) one entry per module table
                       whose rows carry it: kind, module (the module's
                       name), noun (its row page's title), rows (title,
                       url: the row's page), only rows the reader may open
       $sees           kind => whether the reader sees that kind here
       $can            TagService::abilities(): view, manage, locked
     A kind the reader cannot see here is left out, not shown as empty. --}}
@extends('layout')

@section('title', 'Tag: ' . $t['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<nav class="item-path" aria-label="Where it is">
		<a href="{{ $base }}/projects/{{ $head['id'] }}/tags">Tags</a>
	</nav>

	<h2 class="tag-heading">
		@if ($t['color'] !== null)
		<span class="pcolor pcolor-{{ $t['color'] }}" aria-hidden="true"></span>
		@endif
		{{ $t['name'] }}
	</h2>

	@if ($can['manage'])
	<p class="button-row">
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/tags/{{ $t['id'] }}/edit">@icon('pencil')Rename or recolor…</a>
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/tags/{{ $t['id'] }}/delete">@icon('trash')Delete…</a>
	</p>
	@endif

	@if ($items === [] && $discussions === [] && $files === [] && $modules === [])
	<p class="current-value">Nothing you can see carries this tag.</p>
	@endif

	@if ($sees['item'] && $items !== [])
	<section aria-labelledby="tag-items-heading">
		<h3 id="tag-items-heading">{{ bfm_label('item', true) }} ({{ count($items) }})</h3>
		<ul class="items flat">
			@foreach ($items as $r)
			<li class="item{{ $r['done'] ? ' done' : '' }}">
				<div class="item-main">
					<span class="tick tick-static{{ $r['done'] ? ' tick-on' : '' }}" aria-hidden="true">{{ $r['done'] ? '✓' : '' }}</span>
					<span class="item-text">
						@if ($r['pathText'] !== '')
						<span class="ipath">{{ $r['pathText'] }} › </span>
						@endif
						<a class="ititle" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $r['id'] }}">{{ $r['title'] }}</a>
						<span class="visually-hidden">({{ $r['levelName'] }}{{ $r['done'] ? ', done' : '' }})</span>
					</span>
				</div>
			</li>
			@endforeach
		</ul>
		<p class="pmeta"><a href="{{ $base }}/projects/{{ $head['id'] }}?tag={{ $t['id'] }}#items">See them in the {{ bfm_label('item', true, true) }} list</a></p>
	</section>
	@endif

	@if ($sees['discussion'] && $discussions !== [])
	<section aria-labelledby="tag-discussions-heading">
		<h3 id="tag-discussions-heading">{{ bfm_label('discussion', true) }} ({{ count($discussions) }})</h3>
		<ul class="discussion-list">
			@foreach ($discussions as $d)
			<li>
				@if (($arrangement ?? 'top') === 'side')
				<span class="row-icon">@icon('chat-left-text')</span> {{-- icon: the title follows --}}
				@endif
				<a class="dtitle" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}">{{ $d['title'] }}</a>
				<span class="pmeta row-said"><span class="row-facts">{{ $d['authorName'] ?? 'Unknown' }}, {{ $d['commentsText'] }}</span><span class="row-word">, last activity </span><span class="row-date">{{ $d['lastText'] }}</span></span>
			</li>
			@endforeach
		</ul>
	</section>
	@endif

	@if ($sees['file'] && $files !== [])
	<section aria-labelledby="tag-files-heading">
		<h3 id="tag-files-heading">{{ bfm_label('file', true) }} ({{ count($files) }})</h3>
		<ul class="file-list">
			@foreach ($files as $f)
			<li class="file" id="file-{{ $f['id'] }}">
				@if (($arrangement ?? 'top') === 'side')
				<span class="row-icon">@icon('file-earmark')</span> {{-- icon: the title follows --}}
				@endif
				<a class="file-name" href="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $f['id'] }}">{{ $f['name'] }}</a>
				<span class="file-meta pmeta"><span class="row-facts">{{ $f['kindText'] }}, {{ $f['sizeWords'] }} · {{ $f['byText'] }}</span><span class="row-word">, </span><span class="row-date">{{ $f['addedText'] }}</span><span class="row-where"><span class="row-gap"> · </span>in <a href="{{ $base }}{{ $f['wherePath'] }}">{{ $f['whereTitle'] }}</a></span></span>
			</li>
			@endforeach
		</ul>
	</section>
	@endif

	@foreach ($modules as $g)
	<section aria-labelledby="tag-{{ $g['kind'] }}-heading">
		<h3 id="tag-{{ $g['kind'] }}-heading">{{ $g['module'] }}: {{ $g['noun'] }} ({{ count($g['rows']) }})</h3>
		<ul class="tag-module-rows">
			@foreach ($g['rows'] as $r)
			<li><a href="{{ $base }}{{ $r['url'] }}">{{ $r['title'] }}</a></li>
			@endforeach
		</ul>
	</section>
	@endforeach

	<p class="auth-links"><a href="{{ $base }}/projects/{{ $head['id'] }}/tags">All tags</a></p>
</main>
@endsection
