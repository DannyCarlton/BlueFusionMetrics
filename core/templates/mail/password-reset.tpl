{{-- Password reset link (default theme, B2 step 7). Data:
       $displayName  the user's name
       $loginName    the login the link is for
       $token        the link's secret (43 characters, safe in an address)
       $validFor     how long the link works, in words ("1 hour")
     plus $siteName and $siteUrl from Mailer. The link is built from
     $siteUrl (app.url), never the request. --}}
@extends('mail/layout')

@section('subject', 'Reset your password on ' . $siteName)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Reset your password</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 16px 0;">A password reset was requested for the login <strong>{{ $loginName }}</strong>. To choose a new password, use this link. It works once, for {{ $validFor }}.</p>
<p style="margin:0 0 20px 0;"><a href="{{ $siteUrl }}/password/reset/{{ $token }}" style="display:inline-block;padding:10px 18px;background-color:#1f4e79;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:bold;">Set a new password</a></p>
<p style="margin:0 0 16px 0;font-size:13px;color:#6b7280;">If the button does not work, copy this address into your browser:<br>{{ $siteUrl }}/password/reset/{{ $token }}</p>
<p style="margin:0;">If you did not ask for this, ignore this message. Your password stays as it is.</p>
@endsection

@section('reason', 'You received this because a password reset was requested for your login on ' . $siteName . '.')
