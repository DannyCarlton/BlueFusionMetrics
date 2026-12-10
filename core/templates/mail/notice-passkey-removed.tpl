{{-- "A passkey was removed" (C6 section 9, Q14 A; default theme). By the
     person's choice (Security: a passkey was removed). Data: $displayName,
     $loginName, $label, $when, $device, $address, $stopUrl, $stopWhat,
     $prefsUrl, $siteName, $siteUrl. --}}
@extends('mail/layout')

@section('subject', 'A passkey was removed from your login on ' . $siteName)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">A passkey was removed</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 12px 0;">The passkey named <strong>{{ $label }}</strong> was removed from the login <strong>{{ $loginName }}</strong> on {{ $when }}, from {{ $device }} at address {{ $address }}. It no longer logs in here.</p>
<p style="margin:0 0 8px 0;">If this was you, there is nothing to do.</p>
<p style="margin:0;">If it was not, someone is logged in as you. <a href="{{ $siteUrl }}/password/reset" style="color:#1f4e79;">Reset your password</a> now: the link goes to this address, and using it ends every login, theirs included. Then <a href="{{ $siteUrl }}/account/passkeys" style="color:#1f4e79;">check your passkeys</a>.</p>
@endsection

@section('reason')
This is a security notice about your login on {{ $siteName }}.<br>
<a href="{{ $stopUrl }}" style="color:#6b7280;">Stop these emails</a> ({{ $stopWhat }}) &middot; <a href="{{ $prefsUrl }}" style="color:#6b7280;">Email me about…</a>
@endsection
