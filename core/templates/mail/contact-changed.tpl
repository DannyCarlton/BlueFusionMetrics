{{-- "Your contact address was changed" / "... was removed" (default theme,
     B2 step 8, I4 step 3). Sent to the OLD confirmed address, with Undo.
     Data:
       $displayName  the user's name
       $loginName    the login
       $newAddress   the new address partly hidden ("n•••@example.com"), or
                     null when the address was removed
       $token        the undo link's secret (43 characters)
       $validFor     how long the undo link works, in words ("7 days")
     plus $siteName and $siteUrl from Mailer.

     Undo puts this address back, ends every login and asks for a new
     password: whoever made the change knew the old one. --}}
@extends('mail/layout')

@section('subject', 'Your contact address on ' . $siteName . ($newAddress === null ? ' was removed' : ' was changed'))

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Your contact address was {{ $newAddress === null ? 'removed' : 'changed' }}</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
@if ($newAddress === null)
<p style="margin:0 0 16px 0;">This address is no longer the contact address for the login <strong>{{ $loginName }}</strong>: it was removed. Password reset by email no longer works for that login.</p>
@else
<p style="margin:0 0 16px 0;">The contact address for the login <strong>{{ $loginName }}</strong> was changed from this address to <strong>{{ $newAddress }}</strong>. Password-reset links and other mail from this site now go there.</p>
@endif
<p style="margin:0 0 8px 0;"><strong>Not you?</strong> Undo it. This puts this address back, logs out every device, and asks you for a new password. The link works once, for {{ $validFor }}.</p>
<p style="margin:0 0 20px 0;"><a href="{{ $siteUrl }}/contact/undo/{{ $token }}" style="display:inline-block;padding:10px 18px;background-color:#1f4e79;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:bold;">Undo this change</a></p>
<p style="margin:0 0 16px 0;font-size:13px;color:#6b7280;">If the button does not work, copy this address into your browser:<br>{{ $siteUrl }}/contact/undo/{{ $token }}</p>
<p style="margin:0;">If you made this change yourself, you need do nothing.</p>
@endsection

@section('reason', 'You received this because this was the confirmed contact address of a login on ' . $siteName . '.')
