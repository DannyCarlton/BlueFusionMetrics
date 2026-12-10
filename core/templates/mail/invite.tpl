{{-- An invitation to join (C8 Q1 A, Q2 A; default theme). Sent to the
     contact address an administrator typed on the add form, or again with
     "Send again" (the earlier link then stops working). Data:
       $displayName  the new person's name
       $loginName    the login name chosen for them (P-5 A)
       $inviter      the name of whoever invited them
       $siteTitle    the site's name (Access > General)
       $token        the link's secret (43 characters)
       $validFor     how long the link works, in words ("7 days")
     plus $siteName and $siteUrl from Mailer.
     The link page asks them to choose a password; opening it changes
     nothing. Joining confirms this address as their contact address. --}}
@extends('mail/layout')

@section('subject', 'You are invited to ' . $siteTitle)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">You are invited to {{ $siteTitle }}</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 12px 0;">{{ $inviter }} has made a login for you on {{ $siteTitle }}. Your login name is <strong>{{ $loginName }}</strong>.</p>
<p style="margin:0 0 8px 0;">To join, choose your password. The link works once, for {{ $validFor }}.</p>
<p style="margin:0 0 20px 0;"><a href="{{ $siteUrl }}/invite/{{ $token }}" style="display:inline-block;padding:10px 18px;background-color:#1f4e79;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:bold;">Choose your password</a></p>
<p style="margin:0 0 16px 0;font-size:13px;color:#6b7280;">If the button does not work, copy this address into your browser:<br>{{ $siteUrl }}/invite/{{ $token }}</p>
<p style="margin:0;">If you did not expect this, you need do nothing: without your password nobody can use the login.</p>
@endsection

@section('reason', 'You received this because ' . $inviter . ' invited this address to ' . $siteTitle . '.')
