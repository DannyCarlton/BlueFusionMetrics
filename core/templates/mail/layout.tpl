{{-- Mail layout (default theme). Every mail template @extends('mail/layout').

     Mail programs strip <style> blocks and ignore class names, so every
     style is inline, and the structure is tables (the only layout that
     every mail program renders the same). The page CSP does not apply to
     mail; nothing here loads a file from anywhere.

     Sections a message fills:
       subject   @section('subject', '...'): the Subject line (Mailer reads
                 it back; also the <title> here)
       content   the message
       reason    one sentence in the footer saying why this mail was sent

     Data every mail template gets from Mailer: $siteName, $siteUrl (from
     app.url, never the request). Links in mail are always absolute. --}}
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('subject')</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f5f7;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5f7;">
<tr>
<td align="center" style="padding:24px 12px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background-color:#ffffff;border:1px solid #e3e5e8;border-radius:6px;">
<tr>
<td style="padding:18px 28px;border-bottom:1px solid #e3e5e8;font-family:Arial,Helvetica,sans-serif;font-size:18px;font-weight:bold;color:#1f2933;">{{ $siteName }}</td>
</tr>
<tr>
<td style="padding:24px 28px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1f2933;">
@yield('content')
</td>
</tr>
<tr>
<td style="padding:16px 28px;border-top:1px solid #e3e5e8;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#6b7280;">
<p style="margin:0 0 6px 0;">@yield('reason')</p>
<p style="margin:0;"><a href="{{ $siteUrl }}" style="color:#6b7280;">{{ $siteUrl }}</a></p>
</td>
</tr>
</table>
</td>
</tr>
</table>
</body>
</html>
