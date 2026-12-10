{{-- "Your password was changed" by someone else (C6 Q15 A; C8; default
     theme). Always sent to a confirmed address: no choice on "Email me
     about". Data: $displayName, $loginName, $when, $ended (logins ended),
     $how ('tool': bin/set-password.php; 'page': an administrator on the
     People page; 'parent': the person responsible for them), $mustChange
     (asked to choose their own at the next login), $siteName, $siteUrl. --}}
@extends('mail/layout')

@section('subject', 'Your password on ' . $siteName . ' was changed by ' . ($how === 'parent' ? 'the person responsible for you' : 'an administrator'))

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">Your password was changed</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
@if ($how === 'parent')
<p style="margin:0 0 12px 0;">The person responsible for you on {{ $siteName }} set a new password for the login <strong>{{ $loginName }}</strong> on {{ $when }}. Every login was ended ({{ $ended }}), and any lockout on the name was cleared.</p>
@elseif ($how === 'page')
<p style="margin:0 0 12px 0;">An administrator of {{ $siteName }} set a new password for the login <strong>{{ $loginName }}</strong> on {{ $when }}. Every login was ended ({{ $ended }}), and any lockout on the name was cleared.</p>
@else
<p style="margin:0 0 12px 0;">An administrator of {{ $siteName }} set a new password for the login <strong>{{ $loginName }}</strong> on {{ $when }}, using the server's own tools. Every login was ended ({{ $ended }}), and any lockout on the name was cleared.</p>
@endif
@if ($mustChange)
<p style="margin:0 0 8px 0;">If you asked for this, you will be told the new password. When you next log in you will be asked to choose your own.</p>
@else
<p style="margin:0 0 8px 0;">If you asked for this, you will be told the new password; change it once you are logged in.</p>
@endif
<p style="margin:0;">If you did not ask for it, speak to the site's administrator. You can also <a href="{{ $siteUrl }}/password/reset" style="color:#1f4e79;">reset your password</a> yourself: the link goes to this address.</p>
@endsection

@section('reason', 'You received this because the password for your login on ' . $siteName . ' was changed.')
