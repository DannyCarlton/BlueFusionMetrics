{{-- A module's own page (M1 Part 6 step 14; P-6 A, P6-Q3 A; default
     theme). The frame is the site's; what is inside is the page's sheet,
     pages/<file>.cbs of the module, drawn by the sheet engine (one {page
     site} or {page project}). Data:
       $title        the page's title, from module.json
       $moduleName   the module's name, from module.json
       $html         what the sheet drew, or null when it could not be drawn
                     (the reason is in the site's log for its Owners)
       $head         a project page: projects/head's facts (the project's
                     header and tabs, with what modules add to project.tabs);
                     null on a site page
       $notice       after a save (M1 Part 10 step 19b): "Saved.",
                     "Nothing had changed." or "Removed."; on a row's own
                     page that shows comments or files (Part 10b step 20c),
                     also core's comment and file notices; null otherwise
       $error        a refusal above the page (Part 10b step 20c: a comment
                     sent to a row whose comments were closed meanwhile, an
                     archived project), or null
       $thingScripts the page drew core's comment thread, Files section or
                     Tags section (Part 10b steps 20c, 20d: {part comments},
                     {part files}, {part tags}): files.js, comments.js,
                     mentions.js and tags.js upgrade them, as on an item's
                     page; without script they work as forms
       $follow       a row's own page whose table has a follows table (step
                     20d): NotificationService::followView() + action, the
                     Follow button (notifications/follow), drawn by the
                     frame above the sheet; null on any other page
       $mark         "self-reported" on the own page of a row module.json's
                     table marks "self_reported" and whose mark is set (M1
                     Part 12 step 22d, P12-Q8 A), drawn by the frame above
                     the sheet so no module can leave it out; null otherwise
       $tab          'module' (no core tab is current), or 'module:<id>/<path>'
                     for a page with a `tab` (M1 Part 13 step 23c), which
                     marks its own tab current in projects/head
       $behaviors    the JSON behaviors.js reads, for a page whose sheet
                     declares a {behavior} the site performs (M1 Part 15 step
                     25e, ModuleBehaviors); null otherwise. With it, the
                     sheet's content is wrapped in the site's own element
                     (data-bfm-behaviors, which no sheet can write), the JSON
                     is drawn as a data block after the content inside it
                     (not run, so the Content-Security-Policy is unchanged;
                     every < > & and quote is a \u escape), and behaviors.js
                     is loaded. The script searches that element alone.
                     Without script the page works as drawn: the controls
                     that need it carry the hidden attribute
     The sheet's markup is printed as it comes: the engine escapes every
     value it prints and allows only the page kind's tags, and every
     address in it has passed the site's address check (SheetHostBfm). The
     comment thread and Files section inside it are core's own templates,
     drawn by the site and placed by the sheet's parts. On a project page
     the header holds the <h1>, so a sheet starts at <h2>. A site page's
     sheet starts with its own <h1>: in the "side" arrangement it is taken
     out of the box and drawn as every page's title is (bfm_split_title()). --}}
@extends('layout')

@section('title', $title)

@section('scripts')
@if ($thingScripts)
<script src="{{ bfm_asset($base, 'js/files.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/comments.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/mentions.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/tags.js') }}" defer></script>
@endif
@if ($behaviors !== null)
<script src="{{ bfm_asset($base, 'js/behaviors.js') }}" defer></script>
@endif
@endsection

@section('content')
<main class="boot{{ $head !== null ? ' account' : '' }}">
	@if ($head !== null)
	@include('projects/head')
	@elseif (($arrangement ?? 'top') === 'side' && ($split = bfm_split_title($html)) !== null)
	@include('title', ['titleIcon' => 'puzzle', 'titleWords' => $split['words']])
	@endif

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($follow !== null && $html !== null)
	@include('notifications/follow')
	@endif

	@if ($mark !== null && $html !== null)
	<p class="pmeta row-mark"><strong>Self-reported.</strong> This rests on the person's own report, not on answers the site checked.</p>
	@endif

	@if ($html !== null && $behaviors !== null)
	<div class="module-content" data-bfm-behaviors>
	{!! $split['rest'] ?? $html !!} {{-- raw: drawn by the sheet engine, which escapes every value and allows only the page kind's tags --}}
	<script type="application/json" data-bfm-behaviors-config>{!! $behaviors !!}</script> {{-- raw: ModuleBehaviors::json(), every < > & and quote a \u escape --}}
	</div>
	@elseif ($html !== null)
	{!! $split['rest'] ?? $html !!} {{-- raw: drawn by the sheet engine, which escapes every value and allows only the page kind's tags --}}
	@else
	@if ($head === null)
	@include('title', ['titleIcon' => 'puzzle', 'titleWords' => $title])
	@else
	<h2>{{ $title }}</h2>
	@endif
	<div class="alert alert-danger" role="alert"><p>This page of {{ $moduleName }} could not be shown. The reason is in the site's log for its Owners.</p></div>
	@endif
</main>
@endsection
