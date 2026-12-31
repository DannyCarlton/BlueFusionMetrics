{{-- A page's title (LOOK Part 3). In the "top" arrangement the plain <h1>; in
     "side" the title beside a round tile with the page's icon, on the page
     itself above its box. A page about one {project} has projects/head
     instead. The including page gives:
       $titleWords   the title
       $titleIcon    one of core/Template/Icons.php's names
       $titleAbove   optional [words, href]: the area the page is in, shown
                     above the title in "side" ("Access")
       $titleNumbers optional: bfm_title_numbers(), drawn beside the title in
                     "side" (LOOK Part 5)
       $titleRight   optional: the name of a template drawn at the right of
                     the title in "side"; the page places it itself in "top" --}}
@if (($arrangement ?? 'top') === 'side')
	<header class="page-title">
		@if (($titleAbove ?? null) !== null)
		<p class="path"><a href="{{ $titleAbove['href'] }}">{{ $titleAbove['words'] }}</a> &rsaquo; {{ $titleWords }}</p>
		@endif
		<div class="title-line">
			<h1><span class="title-tile">@icon($titleIcon)</span><span class="title-words">{{ $titleWords }}</span></h1> {{-- icon: the title follows in its own span --}}
			@if (($titleNumbers ?? null) !== null)
			@include('title-numbers')
			@endif
		</div>
		@if (($titleRight ?? null) !== null)
		@include($titleRight)
		@endif
	</header>
@else
	<h1>{{ $titleWords }}</h1>
@endif
