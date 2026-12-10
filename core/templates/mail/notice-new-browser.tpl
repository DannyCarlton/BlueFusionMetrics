{{-- "A sign-in from a new browser" (C8 Q17 A, plan section 8; default
     theme). By the person's choice (Security: a sign-in from a new
     browser), Right away to start, never in a summary. Sent when someone
     logs in as them from a browser not seen in the last 90 days, and they
     have logged in from another browser before. Data:
     $displayName, $loginName, $when, $device ("Chrome on Windows"),
     $address (IP, or "unknown"), $method ('password' or 'passkey'),
     $stopUrl, $stopWhat, $prefsUrl, $siteName, $siteUrl. --}}
@extends('mail/layout')

@section('subject', 'A sign-in to ' . $siteName . ' from a new browser')

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">A sign-in from a new browser</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 12px 0;">Someone logged in as <strong>{{ $loginName }}</strong> on {{ $when }} from a browser this site has not seen you use before: {{ $device }}, at address {{ $address }}, with {{ $method === 'passkey' ? 'a passkey' : 'your password' }}.</p>
<p style="margin:0 0 8px 0;">If this was you (a new computer, a new browser, or cleared browser data), there is nothing to do.</p>
<p style="margin:0;">If it was not you, someone has your {{ $method === 'passkey' ? 'passkey' : 'password' }}. <a href="{{ $siteUrl }}/password/reset" style="color:#1f4e79;">Reset your password</a> now: the link goes to this address, and using it ends every login, theirs included. Then check your passkeys on your account pages.</p>
@endsection

@section('reason')
This is a security notice about your login on {{ $siteName }}.<br>
<a href="{{ $stopUrl }}" style="color:#6b7280;">Stop these emails</a> ({{ $stopWhat }}) &middot; <a href="{{ $prefsUrl }}" style="color:#6b7280;">Email me about…</a>
@endsection
