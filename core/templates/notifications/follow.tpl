{{-- The Follow button on an item's, discussion's or file's page (C6 plan
     section 6, Q2 A; default theme). Included with $follow,
     NotificationService::followView() plus:
       action      where the form posts (.../items/{i}/follow), without the
                   install's folder
     followView: following (bool), stopped (bool), why (one line: why they
     follow, or how following works), who (null for yourself; the name of
     the person acted for, whose follow this is, Q16 A).
     A plain POST form: follow=1 follows, follow=0 stops; the page comes
     back to #follow. notifications.js sends it in place and swaps in the
     answer's copy of this block. Stopping sticks until the person is
     assigned, mentioned or comments again (Q2 A, P-2 A). --}}
<section class="follow-box" id="follow" data-follow-box aria-label="Following">
	<form method="post" action="{{ $base }}{{ $follow['action'] }}" class="inline" data-follow-form>
		@csrf
		@if ($follow['following'])
		<input type="hidden" name="follow" value="0">
		<span class="badge text-bg-success">{{ $follow['who'] === null ? 'Following' : $follow['who'] . ' is following' }} ✓</span>
		<button type="submit" class="btn-link">@icon('bell-slash')Stop following</button>
		@else
		<input type="hidden" name="follow" value="1">
		<button type="submit" class="btn btn-secondary btn-sm">@icon('bell'){{ $follow['who'] === null ? 'Follow' : 'Follow for ' . $follow['who'] }}</button>
		@endif
	</form>
	<p class="hint">{{ $follow['why'] }}</p>
</section>
