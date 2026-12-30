{{-- The title of every Access page (LOOK Part 3): "Access" in the "top"
     arrangement, whose menu beside it says which page; in "side" the page's
     own name, with "Access" above it. Reads the page's $tab. --}}
@if (($arrangement ?? 'top') === 'side')
	@include('title', ['titleIcon' => bfm_access_tab($tab, $canRoles)['icon'], 'titleWords' => bfm_access_tab($tab, $canRoles)['words'], 'titleAbove' => ['words' => 'Access', 'href' => $base . '/admin']])
@else
	<h1>Access</h1>
@endif
