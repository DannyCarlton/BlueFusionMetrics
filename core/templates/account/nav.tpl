{{-- Tab bar for the account pages (default theme). Included by each of them,
     so it sees their $tab ('sessions', 'password', 'passkeys', 'contact',
     'notify', 'look', 'acting', 'lockouts') and the shared $canSecurity (B3:
     security.manage, decided by Deps::permissions(), never by the
     template). "Locked-out users" shows only to those who may use it; the
     page itself refuses anyone else. "Act for someone" (B3 step 13) shows
     to people responsible for anyone ($canActFor) and to anyone acting for
     someone now ($actingFor). "Email me about" (C6) shows to everyone;
     while acting for someone it is that person's page (Q16 A). "Light or
     dark" (M3 Part 3 step 3d) shows to everyone, and is always one's own.
     @plugins('account.tabs') (M1 Part 6 step 14): tabs modules add, last. --}}
<nav class="nav nav-underline" aria-label="Your account">
	<a class="nav-link{{ $tab === 'sessions' ? ' active' : '' }}" href="{{ $base }}/account/sessions" {{ $tab === 'sessions' ? 'aria-current=page' : '' }}>@icon('laptop')Logins</a>
	<a class="nav-link{{ $tab === 'password' ? ' active' : '' }}" href="{{ $base }}/account/password" {{ $tab === 'password' ? 'aria-current=page' : '' }}>@icon('key')Password</a>
	<a class="nav-link{{ $tab === 'passkeys' ? ' active' : '' }}" href="{{ $base }}/account/passkeys" {{ $tab === 'passkeys' ? 'aria-current=page' : '' }}>@icon('fingerprint')Passkeys</a>
	<a class="nav-link{{ $tab === 'contact' ? ' active' : '' }}" href="{{ $base }}/account/contact" {{ $tab === 'contact' ? 'aria-current=page' : '' }}>@icon('envelope')Contact address</a>
	<a class="nav-link{{ $tab === 'notify' ? ' active' : '' }}" href="{{ $base }}/account/notifications" {{ $tab === 'notify' ? 'aria-current=page' : '' }}>@icon('bell')Email me about</a>
	<a class="nav-link{{ $tab === 'look' ? ' active' : '' }}" href="{{ $base }}/account/look" {{ $tab === 'look' ? 'aria-current=page' : '' }}>@icon('circle-half')Light or dark</a>
	@if ($canActFor || $actingFor !== null)
	<a class="nav-link{{ $tab === 'acting' ? ' active' : '' }}" href="{{ $base }}/account/acting-for" {{ $tab === 'acting' ? 'aria-current=page' : '' }}>@icon('person-badge')Act for someone</a>
	@endif
	@if ($canSecurity)
	<a class="nav-link{{ $tab === 'lockouts' ? ' active' : '' }}" href="{{ $base }}/account/lockouts" {{ $tab === 'lockouts' ? 'aria-current=page' : '' }}>@icon('lock')Locked-out users</a>
	@endif
	@plugins('account.tabs')
</nav>
