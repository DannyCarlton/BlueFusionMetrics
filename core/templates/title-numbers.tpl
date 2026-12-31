{{-- The numbers beside a title (LOOK Part 5, LOOK-Q8 A), in the "side"
     arrangement only: how many are overdue, how many are due this week, and
     on a {project} how many are done. Each is a link to that list, and a 0
     is not shown. Included by title.tpl and projects/head with
       $titleNumbers   bfm_title_numbers(): [words, href, late] each
     The place is drawn when there is no number too (the stylesheet hides it
     while empty): items.js swaps it with the list after a change. --}}
<p class="title-numbers" data-title-numbers>
	@foreach ($titleNumbers as $n)
	<a class="title-number{{ $n['late'] ? ' title-number-late' : '' }}" href="{{ $n['href'] }}">{{ $n['words'] }}</a>
	@endforeach
</p>
