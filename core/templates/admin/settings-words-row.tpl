{{-- One row of the Words tab (M1 Part 14 step 24c; default theme): a
     word's two boxes and its sample line. Included by admin/settings-words
     with $r, one of its $rows or a section's rows (see that file). --}}
<fieldset class="choices" data-word-row>
	<legend class="form-label">{{ $r['coreS'] }}</legend>
	<div class="mb-3">
		<label class="form-label" for="{{ $r['id'] }}-s">Singular</label>
		<input class="form-control" type="text" id="{{ $r['id'] }}-s" name="{{ $r['name'] }}[singular]" value="{{ $r['singular'] }}" placeholder="{{ $r['greyS'] }}" maxlength="{{ $max }}" data-word-box="singular" aria-describedby="{{ $r['id'] }}-sample" {{ $r['errorS'] !== null ? 'aria-invalid=true' : '' }}>
		@if ($r['errorS'] !== null)
		<p class="field-error">{{ $r['errorS'] }}</p>
		@endif
	</div>
	<div class="mb-3">
		<label class="form-label" for="{{ $r['id'] }}-p">Plural</label>
		<input class="form-control" type="text" id="{{ $r['id'] }}-p" name="{{ $r['name'] }}[plural]" value="{{ $r['plural'] }}" placeholder="{{ $r['greyP'] }}" maxlength="{{ $max }}" data-word-box="plural" aria-describedby="{{ $r['id'] }}-sample" {{ $r['errorP'] !== null ? 'aria-invalid=true' : '' }}>
		@if ($r['errorP'] !== null)
		<p class="field-error">{{ $r['errorP'] }}</p>
		@endif
	</div>
	<p class="hint" id="{{ $r['id'] }}-sample" aria-live="polite">Reads: <span data-word-sample>{{ $r['sample'] }}</span></p>
</fieldset>
