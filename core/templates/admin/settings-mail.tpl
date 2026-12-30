{{-- The Mail tab (C8 Q20 A, plan section 9, P-2 A; default theme).
     settings.manage only (SiteAdminService checks). Data:
       $tab        'mail'
       $notice     message after Send again, or null
       $failed     every failed mail (page 1 only), newest first
       $rows       the rest (waiting, sending, sent), newest first, one page
                   Each row: id, kindWords, to, toName, subject, state,
                   stateWords, attempts, error (safe text or null), when,
                   sentWhen (or null), hasText (its text still kept)
       $total      how many in $rows' list; $page, $pages; $prevUrl, $nextUrl
       $counts     state => how many (waiting, sending, sent, failed)
       $keptDays   how long a mail's row is kept (30)
       $mailOn     whether mail is set up on this site
       $zone       the reader's zone (times are in it)
     Send again is a plain POST form, one per failed mail whose text is
     still kept. --}}
@extends('layout')

@section('title', 'Mail')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Mail</h2>
	<p class="sub">The mail this site sent or tried to send in the last {{ $keptDays }} days. Times are in {{ $zone }}. The mail server is set in config.php (see "Set on the server" on the <a href="{{ $base }}/admin/settings">General</a> tab).</p>

	@if (!$mailOn)
	<p class="warning">Mail is not set up on this site, so nothing is sent: invitations, reset links and notices cannot reach anyone.</p>
	@endif
	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<p class="current-value">{{ number_format($counts['sent']) }} sent, {{ number_format($counts['waiting'] + $counts['sending']) }} waiting, {{ number_format($counts['failed']) }} failed.</p>

	@if ($failed !== [])
	<h3>Failed</h3>
	<p class="hint">Each was tried 3 times over about half an hour. Send again puts it back in the queue, as it was written, to the same address.</p>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">When</th>
					<th scope="col">To</th>
					<th scope="col">Kind</th>
					<th scope="col">Subject</th>
					<th scope="col">Why it failed</th>
					<th scope="col">Again</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($failed as $m)
				<tr>
					<td>{{ $m['when'] }}</td>
					<td>
						{{ $m['to'] }}
						@if ($m['toName'] !== '')
						<span class="detail">{{ $m['toName'] }}</span>
						@endif
					</td>
					<td>{{ $m['kindWords'] }}</td>
					<td>{{ $m['subject'] }}</td>
					<td>{{ $m['error'] ?? 'No reason was given.' }}</td>
					<td>
						@if ($m['hasText'])
						<form method="post" action="{{ $base }}/admin/settings/mail/{{ $m['id'] }}/resend">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">Send again</button>
						</form>
						@else
						<span class="detail">Text no longer kept</span>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	<h3>Sent and waiting</h3>
	@if ($rows === [])
	<p class="current-value">None.</p>
	@else
	<p class="sub">{{ number_format($total) }} {{ $total === 1 ? 'mail' : 'mails' }}{{ $pages > 1 ? ', page ' . $page . ' of ' . $pages : '' }}.</p>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">When</th>
					<th scope="col">To</th>
					<th scope="col">Kind</th>
					<th scope="col">Subject</th>
					<th scope="col">State</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($rows as $m)
				<tr>
					<td>{{ $m['when'] }}</td>
					<td>
						{{ $m['to'] }}
						@if ($m['toName'] !== '')
						<span class="detail">{{ $m['toName'] }}</span>
						@endif
					</td>
					<td>{{ $m['kindWords'] }}</td>
					<td>{{ $m['subject'] }}</td>
					<td>
						<span class="badge {{ $m['state'] === 'sent' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $m['stateWords'] }}</span>
						@if ($m['state'] === 'sent' && $m['sentWhen'] !== null)
						<span class="detail">{{ $m['sentWhen'] }}</span>
						@endif
						@if ($m['state'] !== 'sent' && $m['attempts'] > 0)
						<span class="detail">{{ $m['attempts'] }} {{ $m['attempts'] === 1 ? 'try' : 'tries' }} so far{{ $m['error'] !== null ? ': ' . $m['error'] : '' }}</span>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if ($prevUrl !== null || $nextUrl !== null)
	<nav class="feed-paging" aria-label="More mail">
		<ul class="pagination">
			@if ($prevUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $prevUrl }}" rel="prev">Previous</a></li>
			@endif
			@if ($nextUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $nextUrl }}" rel="next">Next</a></li>
			@endif
		</ul>
	</nav>
	@endif
	</div>
	</div>
</main>
@endsection
