{{-- "A passkey was added" (default theme, B2 step 9). Sent only to a
     confirmed contact address, after a passkey was stored. Data:
       $displayName  the user's name
       $loginName    the login
       $label        the passkey's name as stored (typed, or made from the
                     browser); escaped like everything else
       $when         when, in the user's time zone, zone named
       $device       "Chrome on Windows"-style text from the browser
       $address      the browser's IP address, or "unknown"
     plus $siteName and $siteUrl from Mailer.

     The advice if it was not them: adding a passkey needs the password
     (Q-P2 A), so whoever did it knows it. Resetting the password ends
     their logins but does not remove the passkey; both steps are needed,
     in that order (reset first, so they cannot add another). --}}
@extends('mail/layout')

@section('subject', 'A passkey was added to your login on ' . $siteName)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">A passkey was added</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 12px 0;">A passkey named <strong>{{ $label }}</strong> was added to the login <strong>{{ $loginName }}</strong>. It logs in without the password.</p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px 0;font-size:14px;">
<tr><td style="padding:2px 12px 2px 0;color:#6b7280;">When</td><td style="padding:2px 0;">{{ $when }}</td></tr>
<tr><td style="padding:2px 12px 2px 0;color:#6b7280;">Device</td><td style="padding:2px 0;">{{ $device }}</td></tr>
<tr><td style="padding:2px 12px 2px 0;color:#6b7280;">Address</td><td style="padding:2px 0;">{{ $address }}</td></tr>
</table>
<p style="margin:0 0 8px 0;">If this was you, there is nothing to do.</p>
<p style="margin:0;">If it was not, someone else knows your password and now holds a way in without it. First <a href="{{ $siteUrl }}/password/reset" style="color:#1f4e79;">reset your password</a> (the link goes to this address; using it ends every login), then log in and <a href="{{ $siteUrl }}/account/passkeys" style="color:#1f4e79;">remove the passkey</a>. Resetting the password alone does not remove it.</p>
@endsection

@section('reason', 'You received this because a passkey was added to your login on ' . $siteName . '.')
