{{-- "Your contact address was changed" / "... was removed" by an
     administrator (C8 decision 13 A; default theme). Sent to the OLD
     confirmed address, with NO Undo link: an administrator usually
     changes an address because the old mailbox is lost or not theirs.
     Data:
       $displayName  the user's name
       $loginName    the login
       $newAddress   the new address partly hidden ("n•••@example.com"), or
                     null when the address was removed
     plus $siteName and $siteUrl from Mailer. --}}
@extends('mail/layout')

@section('subject', 'Your contact address on ' . $siteName . ($newAddress === null ? ' was removed' : ' was changed') . ' by an administrator')

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Your contact address was {{ $newAddress === null ? 'removed' : 'changed' }}</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
@if ($newAddress === null)
<p style="margin:0 0 16px 0;">An administrator of {{ $siteName }} removed this address as the contact address for the login <strong>{{ $loginName }}</strong>. Password reset by email no longer reaches this address.</p>
@else
<p style="margin:0 0 16px 0;">An administrator of {{ $siteName }} changed the contact address for the login <strong>{{ $loginName }}</strong> from this address to <strong>{{ $newAddress }}</strong>. Password-reset links and other mail from this site now go there.</p>
@endif
<p style="margin:0;">If you did not expect this, speak to the site's administrator.</p>
@endsection

@section('reason', 'You received this because this was the confirmed contact address of a login on ' . $siteName . '.')
