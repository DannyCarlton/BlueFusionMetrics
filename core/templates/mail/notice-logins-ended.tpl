{{-- "Your logins were ended" (C6 section 9, Q14 A; default theme). By the
     person's choice (Security: all your logins were ended). Data:
     $displayName, $loginName, $when, $count, $byAdmin (true: an
     administrator did it, C8), $device, $address (the browser that did
     it, when it was the person), $stopUrl, $stopWhat, $prefsUrl,
     $siteName, $siteUrl. --}}
@extends('mail/layout')

@section('subject', ($byAdmin ? 'An administrator ended your logins on ' : 'Your other logins on ') . $siteName . ($byAdmin ? '' : ' were ended'))

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">{{ $byAdmin ? 'Your logins were ended' : 'Your other logins were ended' }}</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
@if ($byAdmin)
<p style="margin:0 0 12px 0;">An administrator ended {{ $count }} {{ $count === 1 ? 'login' : 'logins' }} of <strong>{{ $loginName }}</strong> on {{ $when }}. Log in again to carry on.</p>
@else
<p style="margin:0 0 12px 0;">{{ $count }} {{ $count === 1 ? 'login' : 'logins' }} of <strong>{{ $loginName }}</strong> {{ $count === 1 ? 'was' : 'were' }} ended on {{ $when }} with "End all other logins", from {{ $device }} at address {{ $address }}. That browser is still logged in.</p>
<p style="margin:0 0 8px 0;">If this was you, there is nothing to do.</p>
<p style="margin:0;">If it was not, someone is logged in as you and has shut you out. <a href="{{ $siteUrl }}/password/reset" style="color:#1f4e79;">Reset your password</a> now: the link goes to this address, and using it ends every login, theirs included.</p>
@endif
@endsection

@section('reason')
This is a security notice about your login on {{ $siteName }}.<br>
<a href="{{ $stopUrl }}" style="color:#6b7280;">Stop these emails</a> ({{ $stopWhat }}) &middot; <a href="{{ $prefsUrl }}" style="color:#6b7280;">Email me about…</a>
@endsection
