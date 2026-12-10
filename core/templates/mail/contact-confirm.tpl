{{-- "Confirm your contact address" (default theme, B2 step 8). Sent to the
     address being confirmed. Data:
       $displayName  the user's name
       $loginName    the login
       $address      the address being confirmed (this mail's own To)
       $token        the link's secret (43 characters, safe in an address)
       $validFor     how long the link works, in words ("24 hours")
     plus $siteName and $siteUrl from Mailer. The link is built from
     $siteUrl (app.url), never the request. --}}
@extends('mail/layout')

@section('subject', 'Confirm your contact address on ' . $siteName)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Confirm your contact address</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 16px 0;">This address, <strong>{{ $address }}</strong>, was given as the contact address for the login <strong>{{ $loginName }}</strong>. Password-reset links and other mail from this site will come here once you confirm it. The link works once, for {{ $validFor }}.</p>
<p style="margin:0 0 20px 0;"><a href="{{ $siteUrl }}/contact/confirm/{{ $token }}" style="display:inline-block;padding:10px 18px;background-color:#1f4e79;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:bold;">Confirm this address</a></p>
<p style="margin:0 0 16px 0;font-size:13px;color:#6b7280;">If the button does not work, copy this address into your browser:<br>{{ $siteUrl }}/contact/confirm/{{ $token }}</p>
<p style="margin:0;">If you did not ask for this, ignore this message. The address will not be used.</p>
@endsection

@section('reason', 'You received this because this address was given as a contact address on ' . $siteName . '.')
