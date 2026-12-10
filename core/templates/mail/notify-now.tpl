{{-- A right-away notification mail about one thing (C6 plan section 7,
     Q9 A; default theme). Data:
       $subject   the subject line (NotifyMail: one line's sentence, or
                  "3 new comments on “Essay”")
       $name      the person's display name
       $lines     the lines, oldest first; each: parts (the sentence as
                  [text, href]: href a full address, or null), excerpt (a
                  comment's first words, or null), at (time in the
                  person's zone), items (for a group: each comment's
                  text, href, excerpt, at)
       $title, $thingUrl (or null), $where (the project, or null)
       $reason    why they got it ("You are following “Essay”.")
       $stopUrl, $stopWhat   "Stop these emails" and the kind it stops
       $prefsUrl, $listUrl   "Email me about" and the Notifications page
       $siteName, $siteUrl
     Everything printed escaped. Replies are not read (Q12 A). --}}
@extends('mail/layout')

@section('subject', $subject)

@section('content')
<p style="margin:0 0 16px 0;">Hello {{ $name }},</p>
@foreach ($lines as $l)
<div style="margin:0 0 16px 0;">
<p style="margin:0 0 4px 0;">
@foreach ($l['parts'] as $pt)
@if ($pt['href'] !== null)
<a href="{{ $pt['href'] }}" style="color:#1f4e79;font-weight:bold;">{{ $pt['text'] }}</a>
@else
{{ $pt['text'] }}
@endif
@endforeach
<span style="color:#6b7280;font-size:13px;">&middot; {{ $l['at'] }}</span>
</p>
@if ($l['excerpt'] !== null && $l['excerpt'] !== '')
<p style="margin:4px 0 0 0;padding:6px 10px;border-left:3px solid #d1d5db;color:#374151;">{{ $l['excerpt'] }}</p>
@endif
@if ($l['items'] !== [])
<ul style="margin:6px 0 0 0;padding:0 0 0 20px;">
@foreach ($l['items'] as $it)
<li style="margin:0 0 6px 0;">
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
@if ($thingUrl !== null)
<p style="margin:16px 0 0 0;"><a href="{{ $thingUrl }}" style="display:inline-block;padding:8px 14px;background-color:#1f4e79;color:#ffffff;text-decoration:none;border-radius:4px;">Open {{ $title }}</a></p>
@endif
@endsection

@section('reason')
{{ $reason }} This message is sent automatically and replies are not read: <a href="{{ $thingUrl ?? $listUrl }}" style="color:#6b7280;">reply on the site</a>.<br>
<a href="{{ $stopUrl }}" style="color:#6b7280;">Stop these emails</a> ({{ $stopWhat }}) &middot; <a href="{{ $prefsUrl }}" style="color:#6b7280;">Email me about…</a>
@endsection
