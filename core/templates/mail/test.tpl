{{-- Test message (default theme): the installer's "Send a test message"
     button (H2a A), and the B2 self-tests. No data beyond $siteName and
     $siteUrl. --}}
@extends('mail/layout')

@section('subject', 'Test message from ' . $siteName)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">It works</h1>
<p style="margin:0 0 12px 0;">This test message from <strong>{{ $siteName }}</strong> reached you, so the site can send mail.</p>
<p style="margin:0;">Password reset links and other notices will come from the same address.</p>
@endsection

@section('reason', 'You received this because someone pressed "Send a test message" while setting up the site.')
