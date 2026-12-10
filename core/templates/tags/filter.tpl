{{-- The Tag filter above a list (C5 Q5 B; default theme): the items list,
     the Discussions list, the Files page. Included with $tagFilter,
     tags_filter_data(), or null (then nothing is drawn):
       id         a word naming the list, for the field's id
       action     the list's address, without the install's folder
       options    the project's tags, by name: id, name, color
       selected   the chosen tag's id, or null
       keep       the list's other choices (name => value), sent again as
                  hidden fields so choosing a tag keeps them
     One tag at a time, in the address (?tag=ID), so a bookmark keeps it.
     A select and a Show button, with or without script: sending on
     "change" would reload the page at every arrow key in a closed select,
     which keyboard users cannot avoid. --}}
@if ($tagFilter !== null)
<form method="get" action="{{ $base }}{{ $tagFilter['action'] }}" class="tag-filter-form">
	@foreach ($tagFilter['keep'] as $k => $v)
	<input type="hidden" name="{{ $k }}" value="{{ $v }}">
	@endforeach
	<label class="form-label" for="tag-filter-{{ $tagFilter['id'] }}">Tag</label>
	<select class="form-select" id="tag-filter-{{ $tagFilter['id'] }}" name="tag">
		<option value="">Any tag</option>
		@foreach ($tagFilter['options'] as $o)
		<option value="{{ $o['id'] }}" {{ $o['id'] === $tagFilter['selected'] ? 'selected' : '' }}>{{ $o['name'] }}</option>
		@endforeach
	</select>
	<button type="submit" class="btn btn-secondary btn-sm">Show</button>
</form>
@endif
