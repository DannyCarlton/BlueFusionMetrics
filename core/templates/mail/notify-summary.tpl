{{-- The daily summary (C6 plan section 7, Q10 A; default theme). Data:
       $subject   "Your daily summary: 5 updates"
       $name      the person's display name
       $count     how many lines
       $sections  by project: each name and lines; each line: parts (the
                  sentence as [text, href]: href a full address, or null),
                  excerpt, at (time in the person's zone), items (a
                  group's comments: text, href, excerpt, at)
       $stopUrl   stops the daily summary (every kind in it)
       $prefsUrl, $listUrl, $siteName, $siteUrl
     Only unread lines are in it; read ones were left out. Everything
     printed escaped. --}}
@extends('mail/layout')

@section('subject', $subject)

@section('content')
<p style="margin:0 0 16px 0;">Hello {{ $name }}, here is what happened since your last summary. Things you have already opened are left out.</p>
@foreach ($sections as $s)
<h2 style="margin:18px 0 8px 0;font-size:16px;line-height:1.3;color:#1f2933;border-bottom:1px solid #e3e5e8;padding-bottom:4px;">{{ $s['name'] }}</h2>
@foreach ($s['lines'] as $l)
<div style="margin:0 0 12px 0;">
<p style="margin:0;">
@foreach ($l['parts'] as $pt)
@if ($pt['href'] !== null)
<a href="{{ $pt['href'] }}" style="color:#1f4e79;">{{ $pt['text'] }}</a>
@else
{{ $pt['text'] }}
@endif
@endforeach
<span style="color:#6b7280;font-size:13px;">&middot; {{ $l['at'] }}</span>
</p>
@if ($l['excerpt'] !== null && $l['excerpt'] !== '')
<p style="margin:4px 0 0 0;padding:4px 10px;border-left:3px solid #d1d5db;color:#374151;">{{ $l['excerpt'] }}</p>
@endif
@if ($l['items'] !== [])
<ul style="margin:4px 0 0 0;padding:0 0 0 20px;">
@foreach ($l['items'] as $it)
<li style="margin:0 0 4px 0;">
@if ($it['href'] !== null)
<a href="{{ $it['href'] }}" style="color:#1f4e79;">{{ $it['at'] }}</a>
@else
{{ $it['at'] }}
@endif
@if ($it['excerpt'] !== null && $it['excerpt'] !== '')
<br><span style="color:#374151;">{{ $it['excerpt'] }}</span>
@endif
</li>
@endforeach
</ul>
@endif
</div>
@endforeach
@endforeach
<p style="margin:16px 0 0 0;"><a href="{{ $listUrl }}" style="color:#1f4e79;">See all your notifications</a></p>
@endsection

@section('reason')
You get this summary once a day, on days with something new. Replies are not read: <a href="{{ $listUrl }}" style="color:#6b7280;">reply on the site</a>.<br>
<a href="{{ $stopUrl }}" style="color:#6b7280;">Stop these emails</a> (your daily summary) &middot; <a href="{{ $prefsUrl }}" style="color:#6b7280;">Email me about…</a>
@endsection
