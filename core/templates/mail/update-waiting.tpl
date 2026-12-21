{{-- "Ready, but not installed by itself" (UPD Part 6; default theme). To
     each active Owner of the site's first account with a confirmed
     address, once for each version, when small fixes are set to install by
     themselves and this one could not (UpdateAuto::install). Data:
       $displayName  the Owner's name
       $from, $to    the version the site runs, and the new one
       $reasons      a sentence for each reason
       $updatesUrl   Access > Updates
     plus $siteName and $siteUrl from Mailer. --}}
@extends('mail/layout')

@section('subject', 'BlueFusionMetrics ' . $to . ' is ready for ' . $siteName)

@section('content')
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#1f2933;">BlueFusionMetrics {{ $to }} is ready</h1>
<p style="margin:0 0 12px 0;">Hello {{ $displayName }},</p>
<p style="margin:0 0 12px 0;">{{ $to }} is a small update that fixes things. {{ $siteName }} runs {{ $from }}, and small fixes are set to install by themselves, but this one was not, because:</p>
<ul style="margin:0 0 12px 0;padding-left:20px;">
@foreach ($reasons as $why)
<li style="margin:0 0 4px 0;">{{ $why }}</li>
@endforeach
</ul>
<p style="margin:0;"><a href="{{ $updatesUrl }}" style="color:#1f4e79;">Access &gt; Updates</a> shows the same, and you can install it there yourself. You will not get this email again for {{ $to }}.</p>
@endsection

@section('reason')
You get this because you are an Owner of {{ $siteName }}, and small fixes are set to install by themselves (Access &gt; Updates).
@endsection
