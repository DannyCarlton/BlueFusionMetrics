{{-- The feed's filters (C5 Q11 B; default theme). A GET form, so the
     filters live in the address and a bookmark keeps them. Included with:
       $filters     people [id, name] (members of the projects in scope the
                    reader may see on a Members page), kinds [key, label],
                    f (chosen: person, kind, from, to), hidden (only, all:
                    kept as they are), active (any filter set)
       $filterPath  the page's address, without the base
       $clearUrl    the same page with only the hidden values kept --}}
<form method="get" action="{{ $base }}{{ $filterPath }}" class="feed-filters">
	@foreach ($filters['hidden'] as $hk => $hv)
	<input type="hidden" name="{{ $hk }}" value="{{ $hv }}">
	@endforeach
	<div class="mb-0">
		<label class="form-label" for="feed-person">Person</label>
		<select class="form-select" id="feed-person" name="person">
			<option value="">Anyone</option>
			@foreach ($filters['people'] as $pp)
			<option value="{{ $pp['id'] }}" {{ $filters['f']['person'] === $pp['id'] ? 'selected' : '' }}>{{ $pp['name'] }}</option>
			@endforeach
		</select>
	</div>
	<div class="mb-0">
		<label class="form-label" for="feed-kind">Kind</label>
		<select class="form-select" id="feed-kind" name="kind">
			<option value="">Everything</option>
			@foreach ($filters['kinds'] as $k)
			<option value="{{ $k['key'] }}" {{ $filters['f']['kind'] === $k['key'] ? 'selected' : '' }}>{{ $k['label'] }}</option>
			@endforeach
		</select>
	</div>
	<div class="mb-0">
		<label class="form-label" for="feed-from">From</label>
		<input class="form-control" type="date" id="feed-from" name="from" value="{{ $filters['f']['from'] }}">
	</div>
	<div class="mb-0">
		<label class="form-label" for="feed-to">To</label>
		<input class="form-control" type="date" id="feed-to" name="to" value="{{ $filters['f']['to'] }}">
	</div>
	<p class="form-actions">
		<button type="submit" class="btn btn-secondary btn-sm">Show</button>
		@if ($filters['active'])
		<a class="btn-link-plain" href="{{ $base }}{{ $clearUrl }}">Clear</a>
		@endif
	</p>
</form>
