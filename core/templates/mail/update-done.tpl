{{-- "Updated by itself" or "could not be installed by itself" (UPD Part 6;
     default theme). To each active Owner of the site's first account with a
     confirmed address, once, after an update the nightly job began has
     ended (UpdateAuto::report). Data:
       $displayName  the Owner's name
       $ok           whether it worked
       $from, $to    the version before, and the one tried
       $problem      why it did not work, or null
       $when         when it ended, in the site's time zone, zone named
       $updatesUrl   Access > Updates
     plus $siteName and $siteUrl from Mailer. --}}
@extends('mail/layout')

@section('subject', $ok ? $siteName . ' was updated to BlueFusionMetrics ' . $to : 'BlueFusionMetrics ' . $to . ' could not be installed on ' . $siteName)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">{{ $ok ? 'Updated to BlueFusionMetrics ' . $to : $to . ' could not be installed' }}</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
@if ($ok)
<p style="margin:0 0 12px 0;">Last night {{ $siteName }} installed BlueFusionMetrics {{ $to }} by itself. It is a small update that fixes things. The site was on {{ $from }} before, and it was open again on {{ $when }}.</p>
<p style="margin:0 0 8px 0;">There is nothing you need to do.</p>
<p style="margin:0;">If something does not work as it did, <a href="{{ $updatesUrl }}" style="color:#1f4e79;">Access &gt; Updates</a> can take the site back to {{ $from }}. Everything added or changed since the update would be lost.</p>
@else
<p style="margin:0 0 12px 0;">Last night {{ $siteName }} tried to install BlueFusionMetrics {{ $to }} by itself, and it did not work: {{ $problem }}</p>
<p style="margin:0 0 8px 0;">Everything was put back as it was, on {{ $from }}, on {{ $when }}. Nothing anyone saved was lost.</p>
<p style="margin:0;">The site will not try {{ $to }} again by itself. <a href="{{ $updatesUrl }}" style="color:#1f4e79;">Access &gt; Updates</a> shows what happened, and you can try installing it there, or show this email to your technical helper.</p>
@endif
@endsection

@section('reason')
You get this because you are an Owner of {{ $siteName }}, and small fixes are set to install by themselves (Access &gt; Updates).
@endsection
