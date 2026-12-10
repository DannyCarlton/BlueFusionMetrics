{{-- "Your login name was locked" (C6 section 9, Q14 A; default theme).
     One per lockout, never per attempt. By the person's choice (Security:
     your login name was locked). Data: $displayName, $loginName, $when,
     $address (where the last wrong password came from), $minutes,
     $stopUrl, $stopWhat, $prefsUrl, $siteName, $siteUrl. --}}
@extends('mail/layout')

@section('subject', 'Your login on ' . $siteName . ' was locked after wrong passwords')

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Your login name was locked</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 12px 0;">Too many wrong passwords were tried for the login <strong>{{ $loginName }}</strong>, so it was locked on {{ $when }} for {{ $minutes }} minutes. The last try came from address {{ $address }}. Passkeys still log in while it is locked.</p>
<p style="margin:0 0 8px 0;">If this was you, wait for the lock to end, or <a href="{{ $siteUrl }}/password/reset" style="color:#1f4e79;">reset your password</a>.</p>
<p style="margin:0;">If it was not, someone is guessing your password. Nothing was let in. A long password that you use nowhere else keeps it that way; you can <a href="{{ $siteUrl }}/account/password" style="color:#1f4e79;">change it</a> once you are logged in.</p>
@endsection

@section('reason')
This is a security notice about your login on {{ $siteName }}.<br>
<a href="{{ $stopUrl }}" style="color:#6b7280;">Stop these emails</a> ({{ $stopWhat }}) &middot; <a href="{{ $prefsUrl }}" style="color:#6b7280;">Email me about…</a>
@endsection
