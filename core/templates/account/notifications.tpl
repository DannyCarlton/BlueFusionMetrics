{{-- "Email me about" (C6 plan section 6, Q8 A, Q10 A, Q16 A, Q17 A;
     default theme). Data:
       $tab        'notify'
       $notice     after Save, or null
       $v          NotificationService::prefsView():
                     who        null for yourself; the name of the person
                                acted for, whose page this is (Q16 A)
                     name       their name
                     kinds      one row per kind: kind, name, current,
                                start, choices [value, label]
                     security   the security kinds, the same shape (Right
                                away or Don't email; never a summary)
                     alwaysSent the notices that are always mailed
                     hour, hours [value, label], zone   the summary hour,
                                in their time zone
                     copies     people they are responsible for: id,
                                name, on (Q5 A)
                     mailOn, confirmed, greyed (Q17 A)
       $cronPoll, $canSettings  shared: for the P-1 A note to admins
     The in-app list gets everything whatever is chosen here (Q8 A). While
     greyed the mail choices and the hour are shown, disabled, and kept;
     copies still save. The server checks every value again. --}}
@extends('layout')

@section('title', 'Email me about')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<h2>Email me about</h2>
	@if ($v['who'] !== null)
	<p class="alert alert-warning">These are <strong>{{ $v['who'] }}</strong>'s choices. You are acting for {{ $v['who'] }}; saving is logged as yours, for {{ $v['who'] }}.</p>
	@endif
	<p class="sub">Everything also appears under <a href="{{ $base }}/notifications">Notifications</a>, whatever you choose here. These choices are about email only.</p>

	@if (!$v['mailOn'])
	<div class="alert alert-warning" role="status"><p>This site doesn't send mail, so nothing is emailed. The choices below are kept for when mail is set up.</p></div>
	@elseif (!$v['confirmed'])
	<div class="alert alert-warning" role="status"><p>{{ $v['who'] === null ? 'You have' : $v['who'] . ' has' }} no confirmed email address, so nothing is emailed.
		@if ($v['who'] === null)
		<a href="{{ $base }}/account/contact">Add or confirm one on the Contact address page.</a>
		@endif
		The choices below are kept for when there is one.</p></div>
	@endif

	<form method="post" action="{{ $base }}/account/notifications">
		@csrf
		<fieldset class="notify-prefs" {{ $v['greyed'] ? 'disabled' : '' }}>
			<legend class="visually-hidden">How each kind is emailed</legend>
			<div class="table-responsive">
				<table class="table notify-table">
					<thead>
						<tr>
							<th scope="col">What</th>
							@foreach ($v['kinds'][0]['choices'] ?? [] as $c)
							<th scope="col">{{ $c['label'] }}</th>
							@endforeach
						</tr>
					</thead>
					<tbody>
					@foreach ($v['kinds'] as $k)
						<tr>
							<th scope="row" id="kind-{{ $k['kind'] }}">{{ $k['name'] }}</th>
							@foreach ($k['choices'] as $c)
							<td>
								<label class="choice-inline">
									<input class="form-check-input" type="radio" name="kind[{{ $k['kind'] }}]" value="{{ $c['value'] }}" {{ $k['current'] === $c['value'] ? 'checked' : '' }} aria-describedby="kind-{{ $k['kind'] }}">
									<span class="visually-hidden">{{ $c['label'] }}</span>
								</label>
							</td>
							@endforeach
						</tr>
					@endforeach
					@foreach ($v['security'] as $k)
						<tr>
							<th scope="row" id="kind-{{ $k['kind'] }}">{{ $k['name'] }}</th>
							<td>
								<label class="choice-inline">
									<input class="form-check-input" type="radio" name="kind[{{ $k['kind'] }}]" value="now" {{ $k['current'] === 'now' ? 'checked' : '' }} aria-describedby="kind-{{ $k['kind'] }}">
									<span class="visually-hidden">Right away</span>
								</label>
							</td>
							<td><span class="hint">Never in a summary</span></td>
							<td>
								<label class="choice-inline">
									<input class="form-check-input" type="radio" name="kind[{{ $k['kind'] }}]" value="off" {{ $k['current'] === 'off' ? 'checked' : '' }} aria-describedby="kind-{{ $k['kind'] }}">
									<span class="visually-hidden">Don't email</span>
								</label>
							</td>
						</tr>
					@endforeach
					</tbody>
				</table>
			</div>

			<div class="mb-3">
				<label class="form-label" for="summary-hour">Send the daily summary at</label>
				<select class="form-select" id="summary-hour" name="hour" aria-describedby="summary-hour-help">
					@foreach ($v['hours'] as $h)
					<option value="{{ $h['value'] }}" {{ $h['value'] === $v['hour'] ? 'selected' : '' }}>{{ $h['label'] }}</option>
					@endforeach
				</select>
				<p class="form-text" id="summary-hour-help">In {{ $v['zone'] }}. Due reminders come at this hour too. Only on days with something new.</p>
				@if ($cronPoll && $canSettings)
				<p class="form-text">For summaries and reminders on time, use the server's cron: this site runs its background work only while someone has a page open.</p>
				@endif
			</div>
		</fieldset>

		@if ($v['copies'] !== [])
		<fieldset class="notify-copies">
			<legend>Copies</legend>
			<p class="hint">For each person {{ $v['who'] === null ? 'you are' : $v['who'] . ' is' }} responsible for: a copy of what they are told, in the Notifications list and by the choices above.</p>
			@foreach ($v['copies'] as $c)
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="copies[]" value="{{ $c['id'] }}" {{ $c['on'] ? 'checked' : '' }}>
				Send me copies of what {{ $c['name'] }} is told
			</label>
			@endforeach
		</fieldset>
		@endif

		<div class="button-row">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</div>
	</form>

	<h3>Always sent</h3>
	<p class="hint">These go to a confirmed address whatever is chosen above, because they are about the safety of the login.</p>
	<ul class="plain">
		@foreach ($v['alwaysSent'] as $a)
		<li>{{ $a }}</li>
		@endforeach
	</ul>
</main>
@endsection
