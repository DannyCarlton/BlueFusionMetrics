{{-- "The change to your contact address was undone" (default theme, B2
     step 8, Q-S3 C). Sent to the restored address after Undo. Data:
       $displayName  the user's name
       $loginName    the login
       $passkeys     list of [label, added]: every passkey on the login,
                     date added in the user's time zone
     plus $siteName and $siteUrl from Mailer.

     Why the passkeys are listed, with a warning: Undo ends every login and
     replaces the password, but whoever changed the address knew the
     password and could have added a passkey, which still logs in. Undo
     does not remove passkeys (Q-S3 C); this is where the owner sees one
     they do not recognize. --}}
@extends('mail/layout')

@section('subject', 'The change to your contact address on ' . $siteName . ' was undone')

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">The change was undone</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 16px 0;">This address is again the contact address for the login <strong>{{ $loginName }}</strong>. The password was replaced and every login on every device was ended.</p>
@if ($passkeys === [])
<p style="margin:0 0 16px 0;">Your login has no passkeys.</p>
@else
<p style="margin:0 0 8px 0;padding:10px 12px;border:1px solid #b3261e;border-radius:4px;color:#b3261e;"><strong>Check your passkeys.</strong> Undo does not remove them. Whoever changed your address knew your password, so they could have added a passkey, and a passkey logs in without the password. One you do not recognize still works until you remove it.</p>
<ul style="margin:8px 0 16px 0;padding-left:20px;">
@foreach ($passkeys as $passkey)
<li style="margin:0 0 4px 0;"><strong>{{ $passkey['label'] }}</strong>, added {{ $passkey['added'] }}</li>
@endforeach
</ul>
<p style="margin:0 0 16px 0;">Log in with your new password, then <a href="{{ $siteUrl }}/account/passkeys" style="color:#1f4e79;">review your passkeys</a> and remove any you do not recognize.</p>
@endif
<p style="margin:0;">If you did not undo this change, someone else can read this mailbox. Change its password, then contact the site's administrator.</p>
@endsection

@section('reason', 'You received this because a contact-address change on ' . $siteName . ' was undone from this address.')
