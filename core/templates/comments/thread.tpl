{{-- A thing's comment thread (C3 plan section 9; default theme). Included
     by items/show, discussions/show and comments/earlier, so it sees the
     including page's data:
       $thread   comments_thread_data(): kind, thingId, projectId, title,
                 path (the thing's page, without the folder), can (view,
                 add, closed, close, reason), comments (oldest first, each
                 CommentService's row plus byText, createdText, editedText,
                 editedWhen, deletedText), earlier (how many before the
                 first shown), firstId, body / error / fields (the form,
                 refilled after a refusal or by ?quote=), help, max,
                 showForm (false on the "earlier" page), page,
                 firstNewId / newCount (Q13 B: the "New" line goes above
                 the first new comment shown, id comments-new),
                 mentionUrl (the @ list's address, for mentions.js),
                 files (C4: comment id => its files, files_rows(), drawn
                 by files/list under the comment), attach (C4 Q12 A: add,
                 whether the form takes files; maxBytes, maxWords,
                 limitText)
     Each comment also has isNew and versions (earlier versions kept,
     P-1 B: "edited" links to them while there are any).
     Deleted comments keep their place as a one-line mark (Q8 B), with
     Restore for whoever may. Every control is a plain link or form;
     comments.js upgrades them ([data-comments] and the data- hooks). --}}
<section class="comments box" id="comments" data-comments data-thread-url="{{ $base }}{{ $thread['path'] }}" aria-labelledby="comments-heading">
	<h2 id="comments-heading">{{ bfm_label('comment', true) }}</h2>

	<div class="alert alert-danger" data-comments-error role="alert" hidden></div>

	@if ($thread['earlier'] > 0 && $thread['firstId'] !== null)
	<p class="comments-earlier" data-comments-earlier-row>
		<a href="{{ $base }}{{ $thread['path'] }}/comments?before={{ $thread['firstId'] }}" data-comments-earlier>Show {{ $thread['earlier'] }} earlier {{ bfm_label('comment', $thread['earlier'] !== 1, true) }}</a>
	</p>
	@endif

	@if ($thread['comments'] === [])
	<p class="current-value" data-comments-none>No {{ bfm_label('comment', true, true) }} yet.{{ $thread['showForm'] && $thread['can']['add'] ? ' Write the first one below.' : '' }}</p>
	@endif

	<ol class="comment-list" data-comment-list>
		@foreach ($thread['comments'] as $c)
		@if ($c['id'] === $thread['firstNewId'])
		<li class="comments-new-line" id="comments-new"><span>New{{ $thread['newCount'] > 1 ? ' (' . $thread['newCount'] . ')' : '' }}</span></li>
		@endif
		@if ($c['deleted'])
		<li class="comment comment-deleted" id="comment-{{ $c['id'] }}">
			<div class="comment-mark">
				<span>This {{ bfm_label('comment', false, true) }} by {{ $c['authorName'] }} was deleted{{ $c['deletedText'] !== null ? ' (' . $c['deletedText'] . ')' : '' }}.</span>
				@if ($c['can']['restore'])
				<form method="post" action="{{ $base }}/projects/{{ $thread['projectId'] }}/comments/{{ $c['id'] }}/restore" class="inline" data-comment-action>
					@csrf
					<button type="submit" class="btn-link-plain">Restore</button>
				</form>
				@endif
			</div>
		</li>
		@else
		{{-- word: class names --}}<li class="comment{{ $c['isNew'] ? ' comment-new' : '' }}" id="comment-{{ $c['id'] }}">
			<header class="comment-head">
				<span class="comment-author">{{ $c['byText'] }}</span>
				@if ($c['authorGone'])
				<span class="badge text-bg-warning">no longer in this {{ bfm_label('project', false, true) }}</span>
				@endif
				<a class="comment-time pmeta" href="#comment-{{ $c['id'] }}">{{ $c['createdText'] }}</a>
				@if ($c['editedText'] !== null && $c['versions'] > 0)
				<span class="pmeta">(<a href="{{ $base }}/projects/{{ $thread['projectId'] }}/comments/{{ $c['id'] }}/versions" title="{{ $c['editedWhen'] ?? '' }}: see earlier versions">{{ $c['editedText'] }}</a>)</span>
				@elseif ($c['editedText'] !== null)
				<span class="pmeta" title="{{ $c['editedWhen'] ?? '' }}">({{ $c['editedText'] }})</span>
				@endif
				@if ($c['isNew'])
				<span class="visually-hidden">(new)</span>
				@endif
			</header>
			<div class="comment-body description" data-comment-body>
				{!! $c['html'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
			</div>
			@if (isset($thread['files'][$c['id']]))
			<div class="comment-files">
				@include('files/list', ['fileList' => $thread['files'][$c['id']], 'fileProject' => $thread['projectId']])
			</div>
			@endif
			@if ($thread['can']['add'] || $c['can']['change'] || $c['can']['delete'])
			<p class="comment-actions">
				@if ($thread['can']['add'])
				<a class="btn-link-plain" href="{{ $base }}{{ $thread['path'] }}?quote={{ $c['id'] }}#comment-form" data-comment-quote>Quote</a>
				@endif
				@if ($c['can']['change'])
				<a class="btn-link-plain" href="{{ $base }}/projects/{{ $thread['projectId'] }}/comments/{{ $c['id'] }}/edit" data-comment-edit>Change</a>
				@endif
				@if ($c['can']['delete'])
				<a class="btn-link-plain" href="{{ $base }}/projects/{{ $thread['projectId'] }}/comments/{{ $c['id'] }}/delete" data-comment-delete>Delete</a>
				@endif
			</p>
			@endif
		</li>
		@endif
		@endforeach
	</ol>

	@if ($thread['showForm'])
	@if ($thread['can']['add'])
	<form method="post" action="{{ $base }}{{ $thread['path'] }}/comments" enctype="multipart/form-data" class="comment-form" id="comment-form" data-comment-form>
		@csrf
		@if ($thread['error'] !== null)
		<div class="alert alert-danger" role="alert"><p>{{ $thread['error'] }}</p></div>
		@endif
		<div class="mb-3">
			<label class="form-label" for="comment-body">New {{ bfm_label('comment', false, true) }}</label>
			{{-- word: ids --}}<textarea class="form-control" id="comment-body" name="body" data-tour="comment-box" rows="5" maxlength="{{ $thread['max'] }}" required data-mention-url="{{ $base }}{{ $thread['mentionUrl'] }}" aria-describedby="comment-help{{ isset($thread['fields']['body']) ? ' comment-error' : '' }}" {{ isset($thread['fields']['body']) ? 'aria-invalid=true' : '' }}>{{ $thread['body'] }}</textarea>
			<p class="form-text" id="comment-help">{{ $thread['help'] }}</p>
			@if (isset($thread['fields']['body']))
			<p class="field-error" id="comment-error">{{ $thread['fields']['body'] }}</p>
			@endif
		</div>
		@if ($thread['attach']['add'])
		<div class="mb-3 file-drop" data-file-drop data-max-bytes="{{ $thread['attach']['maxBytes'] }}" data-max-words="{{ $thread['attach']['maxWords'] }}">
			<label class="form-label" for="comment-files">Attach {{ bfm_label('file', true, true) }} <span class="pmeta">(optional)</span></label>
			{{-- word: ids and field names --}}<input class="form-control" type="file" id="comment-files" name="files[]" multiple data-file-input aria-describedby="comment-files-help{{ isset($thread['fields']['files']) ? ' comment-files-error' : '' }}">
			<p class="form-text" id="comment-files-help">{{ $thread['attach']['limitText'] }} If one cannot be accepted, nothing is saved and your text stays here.</p>
			@if (isset($thread['fields']['files']))
			<p class="field-error" id="comment-files-error">{{ $thread['fields']['files'] }}</p>
			@endif
		</div>
		@endif
		<div class="button-row">
			<button type="submit" class="btn btn-primary" data-tour="comment-add">@icon('plus-lg')Add {{ bfm_label('comment', false, true) }}</button>
		</div>
	</form>
	@elseif ($thread['can']['reason'] !== null)
	<p class="alert alert-warning comments-closed">{{ $thread['can']['reason'] }}</p>
	@endif

	@if ($thread['can']['close'])
	<form method="post" action="{{ $base }}{{ $thread['path'] }}/{{ $thread['can']['closed'] ? 'open-comments' : 'close-comments' }}" class="inline comments-switch" data-comment-action>
		@csrf
		<button type="submit" class="btn-link-plain">{{ ($thread['can']['closed'] ? 'Reopen ' : 'Close ') . bfm_label('comment', true, true) }}</button>
	</form>
	@endif
	@endif
</section>
