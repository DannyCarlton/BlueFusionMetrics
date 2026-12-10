{{-- "Your password was reset" (default theme, B2 step 7, H6b A). Sent only
     to a confirmed contact address, after a reset link was used. Data:
       $displayName  the user's name
       $loginName    the login
       $passkeys     list of [label, added]: every passkey on the login,
                     date added in the user's time zone
       $canceledContact  a waiting contact-address change the reset
                     canceled, partly hidden (E2 6d, finding 13), or null
     plus $siteName and $siteUrl from Mailer.

     Why the passkeys are listed: a reset ends every login and replaces the
     password, but a passkey someone else added still logs in. This is the
     place the owner sees one they do not recognize. --}}
@extends('mail/layout')

@section('subject', 'Your password on ' . $siteName . ' was reset')

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Your password was reset</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 16px 0;">The password for the login <strong>{{ $loginName }}</strong> was just changed with a reset link sent to this address. Every login on every device was ended.</p>
@if ($canceledContact !== null)
<p style="margin:0 0 16px 0;">A change of your contact address to {{ $canceledContact }} was waiting for its confirmation link. The reset canceled it, and that link no longer works. If you asked for the change yourself, ask for it again on your Contact address page.</p>
@endif
@if ($passkeys === [])
<p style="margin:0 0 16px 0;">Your login has no passkeys.</p>
@else
<p style="margin:0 0 8px 0;">Passkeys log in without the password, so the reset did not affect them. These are the passkeys on your login:</p>
<ul style="margin:0 0 16px 0;padding-left:20px;">
@foreach ($passkeys as $passkey)
<li style="margin:0 0 4px 0;"><strong>{{ $passkey['label'] }}</strong>, added {{ $passkey['added'] }}</li>
@endforeach
</ul>
<p style="margin:0 0 16px 0;">If you do not recognize one, remove it: <a href="{{ $siteUrl }}/account/passkeys" style="color:#1f4e79;">review your passkeys</a>.</p>
@endif
<p style="margin:0;">If you did not reset your password, someone else can read this mailbox. Change its password, then contact the site's administrator.</p>
@endsection

@section('reason', 'You received this because the password for your login on ' . $siteName . ' was reset.')
