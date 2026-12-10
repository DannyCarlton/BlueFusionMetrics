{{-- "Your password was changed" (default theme, B2 step 9). Sent only to
     a confirmed contact address, after the password was changed on the
     account page (not after a reset or an Undo: they send their own).
     Data:
       $displayName  the user's name
       $loginName    the login
       $when         when, in the user's time zone, zone named
       $device       "Chrome on Windows"-style text from the browser
       $address      the browser's IP address, or "unknown"
     plus $siteName and $siteUrl from Mailer.

     The advice if it was not them: whoever changed it knew the old
     password, so the owner cannot log in with either. A reset link goes to
     this mailbox, ends every login and sets a password only the owner
     knows. --}}
@extends('mail/layout')

@section('subject', 'Your password on ' . $siteName . ' was changed')

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Your password was changed</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 12px 0;">The password for the login <strong>{{ $loginName }}</strong> was changed on the account page. Every other login on every device was ended.</p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px 0;font-size:14px;">
<tr><td style="padding:2px 12px 2px 0;color:#6b7280;">When</td><td style="padding:2px 0;">{{ $when }}</td></tr>
<tr><td style="padding:2px 12px 2px 0;color:#6b7280;">Device</td><td style="padding:2px 0;">{{ $device }}</td></tr>
<tr><td style="padding:2px 12px 2px 0;color:#6b7280;">Address</td><td style="padding:2px 0;">{{ $address }}</td></tr>
</table>
<p style="margin:0 0 8px 0;">If this was you, there is nothing to do.</p>
<p style="margin:0;">If it was not, someone else knows your password. <a href="{{ $siteUrl }}/password/reset" style="color:#1f4e79;">Reset your password</a> now: the link goes to this address, and using it ends every login, theirs included. Then check your passkeys and remove any you do not recognize.</p>
@endsection

@section('reason', 'You received this because the password for your login on ' . $siteName . ' was changed.')
