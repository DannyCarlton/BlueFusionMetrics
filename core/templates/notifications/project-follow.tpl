{{-- "Follow this project" on a project's page (C6 plan section 6, Q2 A,
     P-3 A; default theme). Included with $projectFollow,
     NotificationService::projectFollowView():
       projectId   the project
       following   follows this project itself
       above       projects above it that are followed [id, name]: they
                   include this one already (P-3 A)
       who         null for yourself; the name of the person acted for
     A plain POST form to /projects/{id}/follow (follow=1 or 0), back to
     #follow; notifications.js sends it in place. Following tells about new
     items, discussions and files here and in the sub-projects (P-3 A,
     P-4 A). --}}
<section class="follow-box" id="follow" data-follow-box aria-label="Following">
	<form method="post" action="{{ $base }}/projects/{{ $projectFollow['projectId'] }}/follow" class="inline" data-follow-form>
		@csrf
		@if ($projectFollow['following'])
		<input type="hidden" name="follow" value="0">
		<span class="badge text-bg-success">{{ $projectFollow['who'] === null ? 'Following' : $projectFollow['who'] . ' is following' }} ✓</span>
		<button type="submit" class="btn-link">@icon('bell-slash')Stop following</button>
		@else
		<input type="hidden" name="follow" value="1">
		<button type="submit" class="btn btn-secondary btn-sm">@icon('bell')Follow this {{ bfm_label('project', false, true) }}{{ $projectFollow['who'] === null ? '' : ' for ' . $projectFollow['who'] }}</button>
		@endif
	</form>
	<p class="hint">Followers hear about new {{ bfm_label('item', true, true) }}, {{ bfm_label('discussion', true, true) }} and {{ bfm_label('file', true, true) }} here and in the {{ bfm_label('project', true, true) }} inside it.</p>
	@foreach ($projectFollow['above'] as $a)
	<p class="hint">{{ $projectFollow['who'] === null ? 'You follow' : $projectFollow['who'] . ' follows' }} <a href="{{ $base }}/projects/{{ $a['id'] }}">“{{ $a['name'] }}”</a>, which includes this one.</p>
	@endforeach
</section>
