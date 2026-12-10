<?php
declare(strict_types=1);

/**
 * B2 mail self-test. No database, no network.
 *
 * Sections (step 2):
 *   Message       header values with line breaks or control characters
 *                 refused; addresses, kinds, lengths; subject cut at 255;
 *                 invalid UTF-8 in bodies replaced
 *   MimeBuilder   exact bytes of a known message; text-only message; names
 *                 quoted and encoded; non-ASCII and "=?" subjects encoded
 *                 and decodable; long subjects folded; CRLF only; every line
 *                 within limits; boundary only where it belongs
 *   Quoted-printable   "=", trailing space and tab, "." at the start of any
 *                 physical line (also after a soft break), line endings,
 *                 76-character lines, no "=XX" split, round trips
 *   HtmlToText    headings, paragraphs, lists (nested, numbered), links,
 *                 quotes, pre, tables, entities, skipped content, a
 *                 realistic reset message
 *
 * Step 3 sections:
 *   MailConfig    defaults, every refusal, transports built, plain-login rule
 *   MailFailed    safe text, permanent vs temporary
 *   SmtpTransport against a FAKE SMTP SERVER: this file started again as a
 *                 second process with --fake-smtp=<script>, replies scripted.
 *                 Plain send and the exact DATA bytes, dot-stuffing, AUTH
 *                 PLAIN and LOGIN, refused login (reply text and password
 *                 never repeated), 5xx on RCPT, 4xx, bad greeting, HELO
 *                 fallback, no STARTTLS offered, silence (timeout), nothing
 *                 listening, unreadable reply. With a certificate made by the
 *                 test: STARTTLS refused without a certificate list, accepted
 *                 with 'cafile', accepted with verify_peer off (and failures
 *                 then say so), wrong name refused, 'ssl' from the start.
 *   File, Fallback, PhpMail (shell-safe check; real mail() is the Mailpit
 *                 live check, devstatus/scripts/b2-mailpit-send.php)
 *
 * Step 4 adds the retry schedule.
 *
 * Run:
 *   php -d opcache.enable_cli=0 bin\mail-selftest.php
 * or as a "bin" task on the dev status page. Exit 0 all pass, 1 any fail.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("mail-selftest is CLI only.\n");
	}

// ===========================================================================
// Fake SMTP server mode (started by this test in a second process)
// ===========================================================================
foreach (array_slice($argv, 1) as $arg)
	{
	if (str_starts_with($arg, '--fake-smtp='))
		{
		exit(bfm_fake_smtp(substr($arg, 12)));
		}
	}

/**
 * Listens on 127.0.0.1 (a free port), prints "PORT n", takes one connection
 * and answers from the script: replies by command word, "greeting",
 * "DATA_END" (after the "." line), AUTH LOGIN's steps. "silent" never
 * answers; "cert" enables TLS on STARTTLS; "implicit_tls" at once. Prints
 * "LOG <json>" of every line received ("D:" = a DATA line) and exits.
 */
function bfm_fake_smtp(string $scriptFile): int
	{
	$s = json_decode((string) file_get_contents($scriptFile), true);
	$r = $s['replies'] ?? [];

	$ctx = [];
	if (($s['cert'] ?? '') !== '')
		{
		$ctx['ssl'] = ['local_cert' => $s['cert'], 'verify_peer' => false, 'allow_self_signed' => true];
		}

	$errno  = 0;
	$errstr = '';
	$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create($ctx));
	if ($server === false)
		{
		echo "ERR {$errstr}\n";
		return 1;
		}

	$name = (string) stream_socket_get_name($server, false);
	echo 'PORT ' . substr($name, strrpos($name, ':') + 1) . "\n";
	fflush(STDOUT);

	$log  = [];
	$conn = @stream_socket_accept($server, 15);
	if ($conn === false)
		{
		echo 'LOG ' . json_encode(['(no connection)']) . "\n";
		return 1;
		}
	stream_set_timeout($conn, 10);

	$serverTls = STREAM_CRYPTO_METHOD_TLS_SERVER | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_SERVER') ? STREAM_CRYPTO_METHOD_TLSv1_3_SERVER : 0);
	$send      = static function (string $reply) use ($conn): void
		{
		@fwrite($conn, str_replace("\n", "\r\n", $reply) . "\r\n");
		};

	if (!empty($s['implicit_tls']))
		{
		$ok    = @stream_socket_enable_crypto($conn, true, $serverTls);
		$log[] = $ok ? '(tls on)' : '(tls failed)';
		if (!$ok)
			{
			fclose($conn);
			echo 'LOG ' . json_encode($log) . "\n";
			return 0;
			}
		}

	if (!empty($s['silent']))
		{
		while (($line = fgets($conn, 4096)) !== false)
			{
			$log[] = rtrim($line, "\r\n");
			}
		}
	else
		{
		$send($r['greeting'] ?? '220 fake.test ESMTP');
		$data      = false;
		$authLogin = 0;

		while (($line = fgets($conn, 4096)) !== false)
			{
			$line = rtrim($line, "\r\n");

			if ($data)
				{
				$log[] = 'D:' . $line;
				if ($line === '.')
					{
					$data = false;
					$send($r['DATA_END'] ?? '250 2.0.0 queued');
					}
				continue;
				}

			$log[] = $line;

			if ($authLogin === 1)
				{
				$authLogin = 2;
				$send('334 UGFzc3dvcmQ6');
				continue;
				}
			if ($authLogin === 2)
				{
				$authLogin = 0;
				$send($r['AUTH_LOGIN_END'] ?? '235 2.7.0 ok');
				continue;
				}

			$verb = strtoupper((string) strtok($line, ' :'));

			if ($verb === 'AUTH' && stripos($line, 'AUTH LOGIN') === 0)
				{
				$authLogin = 1;
				$send('334 VXNlcm5hbWU6');
				continue;
				}

			$reply = $r[$verb] ?? '500 5.5.1 unknown command';
			$send($reply);

			if ($verb === 'DATA' && str_starts_with($reply, '354'))
				{
				$data = true;
				}
			if ($verb === 'STARTTLS' && str_starts_with($reply, '220'))
				{
				$ok    = @stream_socket_enable_crypto($conn, true, $serverTls);
				$log[] = $ok ? '(tls on)' : '(tls failed)';
				if (!$ok)
					{
					break;
					}
				}
			if ($verb === 'QUIT' || ($s['close_after'] ?? '') === $verb)
				{
				break;
				}
			}
		}

	@fclose($conn);
	echo 'LOG ' . json_encode($log) . "\n";
	return 0;
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Error\Logger;
use Bfm\Core\Mail\FallbackTransport;
use Bfm\Core\Mail\FileTransport;
use Bfm\Core\Mail\HtmlToText;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\MailFailed;
use Bfm\Core\Mail\Message;
use Bfm\Core\Mail\MimeBuilder;
use Bfm\Core\Mail\MimeMessage;
use Bfm\Core\Mail\PhpMailTransport;
use Bfm\Core\Mail\SmtpTransport;
use Bfm\Core\Mail\Transport;

date_default_timezone_set('UTC');

$ok   = 0;
$fail = [];

$check = static function (string $label, bool $cond, string $detail = '') use (&$ok, &$fail): void
	{
	if ($cond)
		{
		$ok++;
		return;
		}
	$fail[] = $label . ($detail !== '' ? ' -- ' . $detail : '');
	};

$throws = static function (string $label, callable $fn, string $class = InvalidArgumentException::class) use ($check): void
	{
	try
		{
		$fn();
		$check($label, false, 'no exception');
		}
	catch (Throwable $e)
		{
		$check($label, $e instanceof $class, get_class($e) . ': ' . $e->getMessage());
		}
	};

$same = static function (string $label, string $got, string $want) use ($check): void
	{
	$check($label, $got === $want, 'got ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ' want ' . json_encode($want, JSON_UNESCAPED_UNICODE));
	};

/** Header value -> text: unfold, then decode encoded words (whitespace between words ignored). */
$decodeHeader = static function (string $value): string
	{
	$unfolded = str_replace("\r\n", '', $value);
	if (preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]*)\?=/', $unfolded, $m) === 0)
		{
		return $unfolded;
		}
	return implode('', array_map(static fn (string $b): string => (string) base64_decode($b, true), $m[1]));
	};

$msg = static function (array $o = []): Message
	{
	return new Message(
		$o['kind'] ?? 'test',
		$o['to'] ?? 'j@example.com',
		$o['subject'] ?? 'Hello',
		$o['html'] ?? '<p>Hi</p>',
		$o['text'] ?? 'Hi',
		$o['name'] ?? ''
	);
	};

$fixedDate = new DateTimeImmutable('2026-09-24 15:00:00', new DateTimeZone('UTC'));
$fixedId   = '0123456789abcdef0123456789abcdef';
$builder   = new MimeBuilder('noreply@example.com', 'BlueFusionMetrics');

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-mailtest-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

/** Deletes a folder and everything in it (the test's own temp folder only). */
$rmTree = static function (string $dir) use (&$rmTree): void
	{
	foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*') as $f)
		{
		is_dir((string) $f) ? $rmTree((string) $f) : @unlink((string) $f);
		}
	@rmdir($dir);
	};

try
	{
	$check('dom extension loaded (HtmlToText needs it)', extension_loaded('dom'));

	// =======================================================================
	// Message
	// =======================================================================
	$m = $msg(['kind' => 'notice.password_changed', 'name' => '  Jo Smith ', 'subject' => '  Hello  ']);
	$check('Message: valid one built', $m instanceof Message);
	$same('Message: name trimmed', $m->toName, 'Jo Smith');
	$same('Message: subject trimmed', $m->subject, 'Hello');

	$throws('Message: CRLF + Bcc in address refused', static fn () => $msg(['to' => "j@example.com\r\nBcc: x@evil.test"]));
	$throws('Message: LF in address refused', static fn () => $msg(['to' => "j@example.com\n"]));
	$throws('Message: LF + Bcc in subject refused', static fn () => $msg(['subject' => "Hi\nBcc: x@evil.test"]));
	$throws('Message: CR alone in subject refused', static fn () => $msg(['subject' => "Hi\rthere"]));
	$throws('Message: NUL in subject refused', static fn () => $msg(['subject' => "Hi\0there"]));
	$throws('Message: tab in subject refused', static fn () => $msg(['subject' => "Hi\tthere"]));
	$throws('Message: U+2028 in subject refused', static fn () => $msg(['subject' => "Hi\u{2028}there"]));
	$throws('Message: NEL in subject refused', static fn () => $msg(['subject' => "Hi\u{0085}there"]));
	$throws('Message: invalid UTF-8 in subject refused', static fn () => $msg(['subject' => "Hi \xC3("]));
	$throws('Message: CRLF in name refused', static fn () => $msg(['name' => "Jo\r\nBcc: x@evil.test"]));
	$throws('Message: name over 100 characters refused', static fn () => $msg(['name' => str_repeat('n', 101)]));
	$throws('Message: empty subject refused', static fn () => $msg(['subject' => '   ']));
	$throws('Message: empty text copy refused', static fn () => $msg(['text' => " \n "]));

	$throws('Message: not an address refused', static fn () => $msg(['to' => 'not-an-address']));
	$throws('Message: quoted local part with < refused', static fn () => $msg(['to' => '"a<b"@example.com']));
	$throws('Message: space in address refused', static fn () => $msg(['to' => 'a b@example.com']));
	$throws('Message: comma in address refused', static fn () => $msg(['to' => 'a@example.com,b@example.com']));
	$throws('Message: empty address refused', static fn () => $msg(['to' => '']));

	$addr190 = str_repeat('a', 64) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.com';
	$addr191 = str_repeat('a', 64) . '@' . str_repeat('b', 61) . '.' . str_repeat('c', 60) . '.com';
	$check('Message: test address lengths are 190 / 191', strlen($addr190) === 190 && strlen($addr191) === 191);
	$check('Message: 190-character address accepted', $msg(['to' => $addr190])->toAddress === $addr190);
	$throws('Message: 191-character address refused', static fn () => $msg(['to' => $addr191]));

	$throws('Message: uppercase kind refused', static fn () => $msg(['kind' => 'Reset']));
	$throws('Message: kind with space refused', static fn () => $msg(['kind' => 'a b']));
	$throws('Message: 51-character kind refused', static fn () => $msg(['kind' => str_repeat('k', 51)]));
	$check('Message: 50-character kind accepted', $msg(['kind' => str_repeat('k', 50)])->kind === str_repeat('k', 50));

	$long = $msg(['subject' => str_repeat('word ', 80)]);
	$check('Message: long subject cut to 255 characters', mb_strlen($long->subject, 'UTF-8') === 255, (string) mb_strlen($long->subject, 'UTF-8'));
	$check('Message: cut subject ends with an ellipsis', str_ends_with($long->subject, "\u{2026}"));
	$check('Message: 255-character subject kept whole', $msg(['subject' => str_repeat('s', 255)])->subject === str_repeat('s', 255));

	$subBefore = mb_substitute_character();
	$bad       = $msg(['text' => "a\xFFb", 'html' => "<p>c\xFEd</p>"]);
	$check('Message: invalid UTF-8 in text replaced', mb_check_encoding($bad->text, 'UTF-8') && $bad->text === "a\u{FFFD}b", json_encode($bad->text));
	$check('Message: invalid UTF-8 in html replaced', mb_check_encoding($bad->html, 'UTF-8') && str_contains($bad->html, "\u{FFFD}"));
	$check('Message: mbstring substitute character restored', mb_substitute_character() === $subBefore);

	// =======================================================================
	// MimeBuilder: the exact bytes of a known message
	// =======================================================================
	$known = $builder->build($msg(['name' => 'Jo Smith']), $fixedDate, $fixedId);
	$b     = '=_bfm_' . $fixedId;
	$want  = "Date: Thu, 24 Sep 2026 15:00:00 +0000\r\n"
		. "From: \"BlueFusionMetrics\" <noreply@example.com>\r\n"
		. "To: \"Jo Smith\" <j@example.com>\r\n"
		. "Subject: Hello\r\n"
		. "Message-ID: <{$fixedId}@example.com>\r\n"
		. "MIME-Version: 1.0\r\n"
		. "Auto-Submitted: auto-generated\r\n"
		. "Content-Type: multipart/alternative;\r\n boundary=\"{$b}\"\r\n"
		. "\r\n"
		. "--{$b}\r\n"
		. "Content-Type: text/plain; charset=UTF-8\r\n"
		. "Content-Transfer-Encoding: quoted-printable\r\n"
		. "\r\n"
		. "Hi\r\n"
		. "--{$b}\r\n"
		. "Content-Type: text/html; charset=UTF-8\r\n"
		. "Content-Transfer-Encoding: quoted-printable\r\n"
		. "\r\n"
		. "<p>Hi</p>\r\n"
		. "--{$b}--\r\n";
	$same('MimeBuilder: known message, exact bytes', $known->toBytes(), $want);
	$same('MimeBuilder: Message-ID from the From domain', $known->messageId, "<{$fixedId}@example.com>");
	$same('MimeBuilder: envelope from', $known->envelopeFrom, 'noreply@example.com');
	$same('MimeBuilder: envelope to', $known->envelopeTo, 'j@example.com');
	$same('MimeBuilder: header() ignores case', (string) $known->header('subject'), 'Hello');
	$check('MimeBuilder: header() null when absent', $known->header('Bcc') === null);

	$block = $known->headerBlock(['to', 'SUBJECT']);
	$check('MimeBuilder: headerBlock leaves out To and Subject', !str_contains($block, "\r\nTo:") && !str_contains($block, 'Subject:') && str_starts_with($block, 'Date: '));
	$check('MimeBuilder: headerBlock ends with CRLF', str_ends_with($block, "\r\n"));
	$check('MimeBuilder: boundary appears exactly three times', substr_count($known->body, $b) === 3);

	$textOnly = $builder->build($msg(['html' => '']), $fixedDate, $fixedId);
	$same('MimeBuilder: text-only Content-Type', (string) $textOnly->header('Content-Type'), 'text/plain; charset=UTF-8');
	$same('MimeBuilder: text-only encoding', (string) $textOnly->header('Content-Transfer-Encoding'), 'quoted-printable');
	$same('MimeBuilder: text-only body', $textOnly->body, "Hi\r\n");
	$check('MimeBuilder: text-only has no boundary', !str_contains($textOnly->toBytes(), 'boundary'));

	$chicago = new DateTimeImmutable('2026-09-24 10:00:00', new DateTimeZone('America/Chicago'));
	$same('MimeBuilder: Date header always UTC', (string) $builder->build($msg(), $chicago, $fixedId)->header('Date'), 'Thu, 24 Sep 2026 15:00:00 +0000');

	$r1 = $builder->build($msg());
	$r2 = $builder->build($msg());
	$check('MimeBuilder: default Message-ID random and well formed', $r1->messageId !== $r2->messageId && preg_match('/\A<[0-9a-f]{32}@example\.com>\z/', $r1->messageId) === 1);

	$throws('MimeBuilder: bad unique value refused', static fn () => $builder->build($msg(), $fixedDate, 'ABC'));
	$throws('MimeBuilder: From address with CRLF refused', static fn () => new MimeBuilder("noreply@example.com\r\nBcc: x@evil.test"));
	$throws('MimeBuilder: From address not an address refused', static fn () => new MimeBuilder('noreply'));
	$throws('MimeBuilder: From name with LF refused', static fn () => new MimeBuilder('noreply@example.com', "BFM\nBcc: x@evil.test"));

	// -- names ---------------------------------------------------------------
	$noName = $builder->build($msg(), $fixedDate, $fixedId);
	$same('MimeBuilder: To without a name is the bare address', (string) $noName->header('To'), 'j@example.com');

	$quoted = $builder->build($msg(['name' => 'Jo "JJ" Smith\\x']), $fixedDate, $fixedId);
	$same('MimeBuilder: quotes and backslash in a name escaped', (string) $quoted->header('To'), '"Jo \"JJ\" Smith\\\\x" <j@example.com>');

	$accented = $builder->build($msg(['name' => 'José Ñúñez']), $fixedDate, $fixedId);
	$to       = (string) $accented->header('To');
	$check('MimeBuilder: non-ASCII name encoded', str_starts_with($to, '=?UTF-8?B?') && str_ends_with($to, ' <j@example.com>'), $to);
	$same('MimeBuilder: non-ASCII name decodes back', $decodeHeader(substr($to, 0, (int) strrpos($to, ' <'))), 'José Ñúñez');

	$eqName = $builder->build($msg(['name' => 'a =?x?= b']), $fixedDate, $fixedId);
	$check('MimeBuilder: name containing "=?" encoded', str_starts_with((string) $eqName->header('To'), '=?UTF-8?B?'));

	$longName = $builder->build($msg(['name' => str_repeat('N', 60)]), $fixedDate, $fixedId);
	$check('MimeBuilder: long name puts the address on its own line', str_ends_with((string) $longName->header('To'), "\"\r\n <j@example.com>"));

	$fromAccent = (new MimeBuilder('noreply@example.com', 'Équipe BFM'))->build($msg(), $fixedDate, $fixedId);
	$from       = (string) $fromAccent->header('From');
	$check('MimeBuilder: non-ASCII From name encoded', str_starts_with($from, '=?UTF-8?B?') && str_ends_with($from, ' <noreply@example.com>'), $from);

	$fromBare = (new MimeBuilder('noreply@example.com'))->build($msg(), $fixedDate, $fixedId);
	$same('MimeBuilder: From without a name is the bare address', (string) $fromBare->header('From'), 'noreply@example.com');

	// -- subjects ------------------------------------------------------------
	$fr    = 'Réinitialiser votre mot de passe — BlueFusionMetrics ✓ ünïcödé';
	$frMsg = $builder->build($msg(['subject' => $fr]), $fixedDate, $fixedId);
	$subj  = (string) $frMsg->header('Subject');
	$check('MimeBuilder: non-ASCII subject encoded', str_starts_with($subj, '=?UTF-8?B?'));
	$same('MimeBuilder: non-ASCII subject decodes back', $decodeHeader($subj), $fr);
	$check('MimeBuilder: subject is only encoded words and folds', trim((string) preg_replace('/=\?UTF-8\?B\?[A-Za-z0-9+\/=]*\?=/', '', str_replace("\r\n ", '', $subj))) === '');

	$wordsOk = true;
	preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]*)\?=/', $subj, $wm);
	foreach ($wm[0] as $i => $word)
		{
		$wordsOk = $wordsOk && strlen($word) <= 75 && mb_check_encoding((string) base64_decode($wm[1][$i], true), 'UTF-8');
		}
	$check('MimeBuilder: each encoded word <= 75 and whole characters only', $wordsOk && count($wm[0]) > 1, (string) count($wm[0]));

	$eqSubj = $builder->build($msg(['subject' => 'Price =?utf-8?Q?x?= trick']), $fixedDate, $fixedId);
	$check('MimeBuilder: ASCII subject containing "=?" encoded', str_starts_with((string) $eqSubj->header('Subject'), '=?UTF-8?B?'));
	$same('MimeBuilder: ... and decodes to the literal text', $decodeHeader((string) $eqSubj->header('Subject')), 'Price =?utf-8?Q?x?= trick');

	$longAscii = trim(str_repeat('Your weekly summary for the project ', 7));
	$foldMsg   = $builder->build($msg(['subject' => $longAscii]), $fixedDate, $fixedId);
	$foldVal   = (string) $foldMsg->header('Subject');
	$check('MimeBuilder: long ASCII subject folded', str_contains($foldVal, "\r\n "));
	$same('MimeBuilder: folded subject unfolds to the original', str_replace("\r\n", '', $foldVal), $longAscii);

	// -- line rules over several whole messages --------------------------------
	$bigHtml = '<p>' . str_repeat('Lörem ipsum dolor sit amet, ', 200) . '</p>' . "\n.\n" . '<p>' . str_repeat('x', 500) . '</p>';
	$bigText = str_repeat('é', 400) . "\n.\n" . str_repeat("tab\there ", 30) . " \n";
	$samples = [
		'known'   => $known,
		'french'  => $frMsg,
		'folded'  => $foldMsg,
		'longTo'  => $longName,
		'big'     => $builder->build($msg(['subject' => $fr, 'html' => $bigHtml, 'text' => $bigText, 'name' => 'José Ñúñez']), $fixedDate, $fixedId),
	];

	foreach ($samples as $name => $mime)
		{
		$bytes = $mime->toBytes();
		$check("lines {$name}: CRLF only (no bare CR or LF)", preg_match('/(?<!\r)\n|\r(?!\n)/', $bytes) === 0);

		[$head, $body] = explode("\r\n\r\n", $bytes, 2);
		$headMax = max(array_map('strlen', explode("\r\n", $head)));
		$bodyMax = max(array_map('strlen', explode("\r\n", $body)));
		$check("lines {$name}: header lines <= 78", $headMax <= 78, (string) $headMax);
		$check("lines {$name}: body lines <= 76", $bodyMax <= 76, (string) $bodyMax);
		$check("lines {$name}: every line <= 998 bytes", max($headMax, $bodyMax) <= 998);
		$check("lines {$name}: no line in the body is a lone \".\"", preg_match('/^\.\r?$/m', $body) === 0);
		$check("lines {$name}: only printable ASCII", preg_match('/[^\x20-\x7E\r\n]/', $bytes) === 0);
		}

	$bigBody = $samples['big']->body;
	$parts   = explode('--=_bfm_' . $fixedId, $bigBody);
	$check('big: four pieces around three boundaries', count($parts) === 4);
	$textPart = explode("\r\n\r\n", $parts[1], 2)[1] ?? '';
	$htmlPart = explode("\r\n\r\n", $parts[2], 2)[1] ?? '';
	$same('big: text part decodes back (CRLF endings)', quoted_printable_decode(substr($textPart, 0, -2)), str_replace("\n", "\r\n", $bigText));
	$same('big: html part decodes back', quoted_printable_decode(substr($htmlPart, 0, -2)), str_replace("\n", "\r\n", $bigHtml));

	// =======================================================================
	// Quoted-printable
	// =======================================================================
	$qp = [MimeBuilder::class, 'quotedPrintable'];
	$same('QP: "=" encoded', $qp('a=b'), 'a=3Db');
	$same('QP: space inside a line kept', $qp('a b'), 'a b');
	$same('QP: trailing space encoded', $qp('abc '), 'abc=20');
	$same('QP: trailing space before a line end encoded', $qp("abc \nx"), "abc=20\r\nx");
	$same('QP: tab encoded', $qp("a\tb\t"), 'a=09b=09');
	$same('QP: "." at line start encoded', $qp('.hidden'), '=2Ehidden');
	$same('QP: lone "." line encoded', $qp("a\n.\nb"), "a\r\n=2E\r\nb");
	$same('QP: "." elsewhere kept', $qp('a.b.'), 'a.b.');
	$same('QP: UTF-8 bytes encoded', $qp('é'), '=C3=A9');
	$same('QP: control characters encoded', $qp("a\x01\x7Fb"), 'a=01=7Fb');
	$same('QP: CRLF, CR and LF all become CRLF', $qp("a\r\nb\rc\nd"), "a\r\nb\r\nc\r\nd");
	$same('QP: empty lines kept', $qp("a\n\nb"), "a\r\n\r\nb");

	$afterSoft = str_repeat('x', 75) . '.abc';
	$same('QP: "." starting a line after a soft break encoded', $qp($afterSoft), str_repeat('x', 75) . "=\r\n=2Eabc");

	$long75 = str_repeat('y', 75);
	$same('QP: 75 characters fit on one line', $qp($long75), $long75);
	$same('QP: 76 characters get a soft break', $qp($long75 . 'z'), $long75 . "=\r\nz");

	$qpSamples = [
		'ascii'  => str_repeat('The quick brown fox. ', 40),
		'utf8'   => str_repeat('é✓ü', 120),
		'equals' => str_repeat('=', 200),
		'mixed'  => "line one \n\tindented\n.\n" . str_repeat('ab ', 90) . "\nend \t",
		'dots'   => str_repeat('.', 300),
		];
	foreach ($qpSamples as $name => $sample)
		{
		$enc   = $qp($sample);
		$lines = explode("\r\n", $enc);
		$valid = true;
		foreach ($lines as $line)
			{
			$valid = $valid
				&& strlen($line) <= 76
				&& preg_match('/\A(?:[\x21-\x3C\x3E-\x7E ]|=[0-9A-F]{2})*=?\z/', $line) === 1
				&& !str_ends_with($line, ' ')
				&& !str_starts_with($line, '.');
			}
		$check("QP {$name}: every line <= 76, tokens whole, no trailing space, no leading dot", $valid);
		$same("QP {$name}: round trip", quoted_printable_decode($enc), str_replace("\n", "\r\n", $sample));
		}

	// =======================================================================
	// HtmlToText
	// =======================================================================
	$h = [HtmlToText::class, 'convert'];
	$same('Html: h1 underlined with =', $h('<h1>Title</h1><p>Body text.</p>'), "Title\n=====\n\nBody text.");
	$same('Html: h2 underlined with -', $h('<h2>Sub</h2><p>x</p>'), "Sub\n---\n\nx");
	$same('Html: h3 plain', $h('<h3>Sub</h3><p>x</p>'), "Sub\n\nx");
	$same('Html: underline width counts characters, not bytes', $h('<h1>Café</h1>'), "Café\n====");
	$same('Html: paragraphs separated by a blank line', $h('<p>a</p><p>b</p>'), "a\n\nb");
	$same('Html: whitespace collapsed', $h("<p>  a \n  b  </p>"), 'a b');
	$same('Html: inline elements keep their spaces', $h('<p><b>bold</b> and <i>italic</i>, <span>done</span>.</p>'), 'bold and italic, done.');
	$same('Html: br', $h('a<br>b'), "a\nb");
	$same('Html: double br gives a blank line', $h('a<br><br>b'), "a\n\nb");
	$same('Html: div starts a new line', $h('<div>a</div><div>b</div>'), "a\nb");
	$same('Html: hr', $h('<p>a</p><hr><p>b</p>'), "a\n\n" . str_repeat('-', 40) . "\n\nb");

	$same('Html: bullet list', $h("<ul>\n<li>One</li>\n<li>Two</li>\n</ul>"), "- One\n- Two");
	$same('Html: numbered list', $h('<ol><li>A</li><li>B</li></ol>'), "1. A\n2. B");
	$same('Html: numbered list with start', $h('<ol start="3"><li>A</li><li>B</li></ol>'), "3. A\n4. B");
	$same('Html: nested list indented', $h('<ul><li>One<ul><li>Sub</li></ul></li><li>Two</li></ul>'), "- One\n  - Sub\n- Two");
	$same('Html: list separated from paragraphs', $h('<p>Before</p><ul><li>x</li></ul><p>After</p>'), "Before\n\n- x\n\nAfter");
	$same('Html: paragraph inside an item stays on the marker line', $h('<ul><li><p>x</p></li></ul>'), '- x');

	$same('Html: link shows its address', $h('<p><a href="https://example.com/reset/abc">Reset password</a></p>'), 'Reset password (https://example.com/reset/abc)');
	$same('Html: link whose text is its address not repeated', $h('<a href="https://example.com/">https://example.com</a>'), 'https://example.com');
	$same('Html: mailto with the address as text', $h('<a href="mailto:help@example.com">help@example.com</a>'), 'help@example.com');
	$same('Html: mailto with other text', $h('<a href="mailto:help@example.com?subject=Hi">Write to us</a>'), 'Write to us (help@example.com)');
	$same('Html: relative link shows text only', $h('<a href="/account">Account</a>'), 'Account');
	$same('Html: javascript: link shows text only', $h('<a href="javascript:alert(1)">Click</a>'), 'Click');
	$same('Html: link with no text shows the address', $h('<a href="https://x.example/"><img src="a.png"></a>'), 'https://x.example/');
	$same('Html: image link uses alt text', $h('<a href="https://x.example/"><img src="a.png" alt="Logo"></a>'), 'Logo (https://x.example/)');
	$same('Html: image alt', $h('<p><img src="a.png" alt="Site logo"> Welcome</p>'), 'Site logo Welcome');

	$same('Html: blockquote', $h('<blockquote><p>q1</p><p>q2</p></blockquote>'), "> q1\n>\n> q2");
	$same('Html: pre keeps spacing', $h("<pre>a  b\n  c</pre>"), "a  b\n  c");
	$same('Html: table cells one per line', $h('<table><tr><td>A</td><td>B</td></tr><tr><td>C</td></tr></table>'), "A\nB\nC");
	$same('Html: entities decoded', $h('<p>&amp; &lt; &eacute; a&nbsp;b</p>'), '& < é a b');
	$same('Html: non-ASCII kept', $h('<p>Café — ünïcode ✓</p>'), 'Café — ünïcode ✓');
	$same('Html: head, style, script dropped', $h('<html><head><title>T</title><style>p{}</style></head><body><p>x</p><script>y()</script></body></html>'), 'x');
	$same('Html: empty input', $h(''), '');
	$same('Html: whitespace-only input', $h("  \n "), '');

	$badUtf = $h("<p>a\xFFb</p>");
	$check('Html: invalid UTF-8 gives valid UTF-8', mb_check_encoding($badUtf, 'UTF-8') && str_contains($badUtf, 'a') && str_contains($badUtf, 'b'), json_encode($badUtf));

	$reset = <<<'HTML'
		<table role="presentation" width="100%"><tr><td>
		<h1>Password reset</h1>
		<p>Someone asked to reset the password for <strong>danny@family.home</strong>.</p>
		<p><a href="https://bfm.example/password/reset/TOKEN">Choose a new password</a></p>
		<p>The link works for 1 hour. If you did not ask for this, ignore this message.</p>
		</td></tr></table>
		HTML;
	$same('Html: realistic reset message', $h($reset),
		"Password reset\n==============\n\n"
		. "Someone asked to reset the password for danny@family.home.\n\n"
		. "Choose a new password (https://bfm.example/password/reset/TOKEN)\n\n"
		. 'The link works for 1 hour. If you did not ask for this, ignore this message.');

	// =======================================================================
	// MailFailed
	// =======================================================================
	$mf = new MailFailed("bad\r\nthing\x00  here", 550);
	$same('MailFailed: control characters and runs of spaces cleaned', $mf->getMessage(), 'bad thing here');
	$check('MailFailed: 5xx permanent', $mf->isPermanent());
	$check('MailFailed: 4xx not permanent', !(new MailFailed('x', 421))->isPermanent());
	$check('MailFailed: no code not permanent', !(new MailFailed('x'))->isPermanent());
	$check('MailFailed: cut to 255 characters', mb_strlen((new MailFailed(str_repeat('z', 400)))->getMessage(), 'UTF-8') === 255);

	// =======================================================================
	// MailConfig
	// =======================================================================
	$cfg = static function (array $mail, string $url = 'http://l830.bluefusionmetrics.com'): MailConfig
		{
		return MailConfig::fromConfig(['app' => ['url' => $url], 'mail' => $mail]);
		};
	$smtpOk = ['transport' => 'smtp', 'from' => 'noreply@l830.bluefusionmetrics.com', 'smtp' => ['host' => '127.0.0.1', 'port' => 1025, 'encryption' => 'none']];

	$none = MailConfig::fromConfig([]);
	$check('MailConfig: no block means transport none', $none->transport === 'none' && !$none->isSetUp());
	$check('MailConfig: none builds no transport', $none->makeTransport($tmp) === null);
	$check('MailConfig: defaults (from, name, port 587, tls, 15 s, verify on)',
		$none->from === 'noreply@example.com' && $none->fromName === 'BlueFusionMetrics' && $none->smtpPort === 587
		&& $none->smtpEncryption === 'tls' && $none->smtpTimeout === 15 && $none->verifyPeer && $none->cafile === '');

	$l830 = $cfg($smtpOk);
	$check('MailConfig: smtp builds SMTP with mail() fallback', $l830->makeTransport($tmp) instanceof FallbackTransport);
	$check('MailConfig: smtp() alone for the test button', $l830->smtp() instanceof SmtpTransport);
	$same('MailConfig: EHLO name from app.url', $l830->heloHost, 'l830.bluefusionmetrics.com');
	$check('MailConfig: mail builds PhpMailTransport', $cfg(['transport' => 'mail'])->makeTransport($tmp) instanceof PhpMailTransport);
	$check('MailConfig: file builds FileTransport', $cfg(['transport' => 'file'])->makeTransport($tmp) instanceof FileTransport);
	$same('MailConfig: builder uses from and name', (string) $cfg(['from' => 'a@example.org', 'from_name' => 'Site'])->builder()->build($msg(), $fixedDate, $fixedId)->header('From'), '"Site" <a@example.org>');
	$check('MailConfig: certificate check off reported', $cfg(['transport' => 'smtp', 'smtp' => ['host' => 'smtp.example.com', 'verify_peer' => false]])->certificateCheckOff());
	$check('MailConfig: certificate check on not reported', !$cfg(['transport' => 'smtp', 'smtp' => ['host' => 'smtp.example.com']])->certificateCheckOff());
	$check('MailConfig: login without encryption to this machine allowed', $cfg(['transport' => 'smtp', 'smtp' => ['host' => 'localhost', 'encryption' => 'none', 'username' => 'u']])->smtpUsername === 'u');
	$check('MailConfig: no encryption to this machine allowed (Q-S1a B)', $cfg($smtpOk)->smtpEncryption === 'none');
	try
		{
		(new SmtpTransport('smtp.example.com', 25, 'none', '', '', 2, true, '', 'x.test'))->send($known);
		$check('SmtpTransport: no encryption to another machine refused before connecting', false);
		}
	catch (MailFailed $e)
		{
		$check('SmtpTransport: no encryption to another machine refused before connecting', str_starts_with($e->getMessage(), 'SMTP is encrypted only'), $e->getMessage());
		}

	$refusals = [
		'mail block not an array'          => ['__raw' => 'smtp'],
		'unknown transport'                => ['transport' => 'sendgrid'],
		'from not an address'              => ['from' => 'nobody'],
		'from with CRLF'                   => ['from' => "a@example.com\r\nBcc: x@evil.test"],
		'from_name with LF'                => ['from_name' => "Site\nBcc: x@evil.test"],
		'from_name not text'               => ['from_name' => 5],
		'port 0'                           => ['smtp' => ['port' => 0]],
		'port as text'                     => ['smtp' => ['port' => '587']],
		'port 70000'                       => ['smtp' => ['port' => 70000]],
		'encryption starttls'              => ['smtp' => ['encryption' => 'starttls']],
		'timeout 0'                        => ['smtp' => ['timeout' => 0]],
		'timeout 121'                      => ['smtp' => ['timeout' => 121]],
		'verify_peer as text'              => ['smtp' => ['verify_peer' => 'no']],
		'cafile missing'                   => ['smtp' => ['cafile' => $tmp . DIRECTORY_SEPARATOR . 'no-such.pem']],
		'host with ssl://'                 => ['smtp' => ['host' => 'ssl://smtp.example.com']],
		'host with port'                   => ['smtp' => ['host' => 'smtp.example.com:587']],
		'smtp with no host'                => ['transport' => 'smtp'],
		'username with control character'  => ['smtp' => ['username' => "u\n"]],
		'login without encryption, remote' => ['transport' => 'smtp', 'smtp' => ['host' => 'smtp.example.com', 'encryption' => 'none', 'username' => 'u']],
		'no encryption, remote, no login'  => ['transport' => 'smtp', 'smtp' => ['host' => 'smtp.example.com', 'encryption' => 'none']],
		'no encryption, remote IP'         => ['transport' => 'smtp', 'smtp' => ['host' => '192.0.2.10', 'encryption' => 'none']],
	];
	foreach ($refusals as $label => $mail)
		{
		$throws("MailConfig: refused, {$label}", static function () use ($mail): void
			{
			MailConfig::fromConfig(['mail' => $mail['__raw'] ?? $mail]);
			}, RuntimeException::class);
		}
	try
		{
		MailConfig::fromConfig(['mail' => ['smtp' => ['port' => 0]]]);
		}
	catch (RuntimeException $e)
		{
		$check('MailConfig: message names the setting', str_starts_with($e->getMessage(), "config.php: 'mail' => 'smtp' => 'port'"), $e->getMessage());
		}

	// =======================================================================
	// Small pieces: dot-stuffing, loopback, shell-safe addresses
	// =======================================================================
	$same('dotStuff: leading dots doubled, lone dot too', SmtpTransport::dotStuff(".a\r\nb\r\n.\r\n"), "..a\r\nb\r\n..\r\n");
	$same('dotStuff: missing final CRLF added', SmtpTransport::dotStuff('no end'), "no end\r\n");
	$same('dotStuff: dot after a line break', SmtpTransport::dotStuff("a\r\n.b"), "a\r\n..b\r\n");
	$same('dotStuff: dots inside lines untouched', SmtpTransport::dotStuff("a.b.\r\n"), "a.b.\r\n");

	foreach (['localhost', 'LOCALHOST', '127.0.0.1', '127.5.5.5', '::1', '[::1]', '0:0:0:0:0:0:0:1'] as $h)
		{
		$check("isLoopback: {$h} yes", SmtpTransport::isLoopback($h));
		}
	foreach (['10.0.0.1', '128.0.0.1', 'smtp.example.com', '::2', 'localhost.example.com'] as $h)
		{
		$check("isLoopback: {$h} no", !SmtpTransport::isLoopback($h));
		}

	$check('isShellSafe: plain address', PhpMailTransport::isShellSafe('noreply@example.com'));
	$check('isShellSafe: plus and dots', PhpMailTransport::isShellSafe('no.reply+x@mail.example.com'));
	foreach (['a|b@example.com', '-oQ/tmp@example.com', "a'b@example.com", 'a$b@example.com', 'a`b@example.com', 'a&b@example.com'] as $a)
		{
		$check("isShellSafe: {$a} refused", !PhpMailTransport::isShellSafe($a));
		}

	// =======================================================================
	// FileTransport
	// =======================================================================
	$mailDir = $tmp . DIRECTORY_SEPARATOR . 'storage-mail';
	$saved   = (new FileTransport($mailDir))->send($known);
	$files   = (array) glob($mailDir . DIRECTORY_SEPARATOR . '*.eml');
	$check('File: returns file', $saved === 'file');
	$check('File: folder made, one .eml named by time and id', count($files) === 1 && preg_match('/\\d{8}-\\d{6}-' . $fixedId . '\\.eml\z/', (string) $files[0]) === 1, json_encode($files));
	$check('File: exact bytes saved', $files !== [] && file_get_contents((string) $files[0]) === $known->toBytes());
	$blocker = $tmp . DIRECTORY_SEPARATOR . 'a-file';
	file_put_contents($blocker, 'x');
	$throws('File: folder that cannot be made fails as MailFailed', static fn () => (new FileTransport($blocker . DIRECTORY_SEPARATOR . 'sub'))->send($known), MailFailed::class);

	// =======================================================================
	// FallbackTransport
	// =======================================================================
	$fake = static function (?string $fail, string $name, int $code = 0): Transport
		{
		return new class ($fail, $name, $code) implements Transport
			{
			public int $calls = 0;

			public function __construct(private ?string $fail, private string $name, private int $code)
				{
				}

			public function send(MimeMessage $message): string
				{
				$this->calls++;
				if ($this->fail !== null)
					{
					throw new MailFailed($this->fail, $this->code);
					}
				return $this->name;
				}
			};
		};

	$logDir = $tmp . DIRECTORY_SEPARATOR . 'logs';
	$logger = new Logger($logDir);

	$a = $fake(null, 'smtp');
	$b = $fake(null, 'mail');
	$check('Fallback: first works, second untouched', (new FallbackTransport($a, $b, $logger))->send($known) === 'smtp' && $b->calls === 0);

	$a = $fake('refused RCPT', 'smtp', 550);
	$b = $fake(null, 'mail');
	$check('Fallback: first fails, second delivers', (new FallbackTransport($a, $b, $logger))->send($known) === 'mail' && $b->calls === 1);
	$logText = implode('', array_map('file_get_contents', (array) glob($logDir . DIRECTORY_SEPARATOR . '*.log')));
	$check('Fallback: first failure logged as a warning with its reason', str_contains($logText, '"level":"warning"') && str_contains($logText, 'refused RCPT'));

	try
		{
		(new FallbackTransport($fake(str_repeat('s', 300), 'smtp', 535), $fake('mail() said no', 'mail')))->send($known);
		$check('Fallback: both fail -> MailFailed', false);
		}
	catch (MailFailed $e)
		{
		$check('Fallback: both fail -> both reasons, second not cut off', str_starts_with($e->getMessage(), 'SMTP: sss') && str_ends_with($e->getMessage(), '| mail(): mail() said no'), $e->getMessage());
		$check('Fallback: both fail -> first SMTP code kept', $e->getCode() === 535);
		}

	// =======================================================================
	// SmtpTransport against the fake server
	// =======================================================================
	$runServer = static function (array $script, array $opts, ?MimeMessage $m = null) use ($tmp, $known): array
		{
		$file = $tmp . DIRECTORY_SEPARATOR . 'script-' . bin2hex(random_bytes(4)) . '.json';
		file_put_contents($file, json_encode($script));

		$cmd = [PHP_BINARY];
		$ini = php_ini_loaded_file();
		if ($ini !== false)
			{
			array_push($cmd, '-c', $ini);
			}
		array_push($cmd, '-d', 'opcache.enable_cli=0', __FILE__, '--fake-smtp=' . $file);

		$pipes = [];
		$proc  = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($proc))
			{
			return ['result' => null, 'error' => null, 'log' => ['(could not start the fake server)'], 'elapsed' => 0.0];
			}

		$first = (string) fgets($pipes[1]);
		if (!str_starts_with($first, 'PORT '))
			{
			$errOut = stream_get_contents($pipes[2]);
			proc_close($proc);
			return ['result' => null, 'error' => null, 'log' => ['(fake server did not start: ' . trim($first . ' ' . $errOut) . ')'], 'elapsed' => 0.0];
			}

		$o = $opts + [
			'host' => '127.0.0.1', 'encryption' => 'none', 'username' => '', 'password' => '',
			'timeout' => 5, 'verify' => true, 'cafile' => '', 'helo' => 'l830.bluefusionmetrics.com',
		];
		$t = new SmtpTransport($o['host'], (int) substr($first, 5), $o['encryption'], $o['username'], $o['password'],
			$o['timeout'], $o['verify'], $o['cafile'], $o['helo']);

		$result = null;
		$error  = null;
		$start  = microtime(true);
		try
			{
			$result = $t->send($m ?? $known);
			}
		catch (MailFailed $e)
			{
			$error = $e;
			}
		$elapsed = microtime(true) - $start;

		$out = (string) stream_get_contents($pipes[1]);
		stream_get_contents($pipes[2]);
		proc_close($proc);

		$log = ['(no log from the fake server)'];
		if (preg_match('/^LOG (.*)$/m', $out, $lm) === 1)
			{
			$log = (array) json_decode($lm[1], true);
			}

		return ['result' => $result, 'error' => $error, 'log' => $log, 'elapsed' => $elapsed];
		};

	$errText = static fn (array $r): string => $r['error'] instanceof MailFailed ? $r['error']->getMessage() : '(no error) log=' . json_encode($r['log']);
	$basic   = ['EHLO' => "250-fake.test\n250-PIPELINING\n250 8BITMIME", 'MAIL' => '250 2.1.0 ok', 'RCPT' => '250 2.1.5 ok', 'DATA' => '354 go ahead', 'QUIT' => '221 bye', 'HELO' => '250 fake.test'];
	$pw      = 'pw-SECRET-1';
	$user    = 'user@example.com';

	// -- plain send: the whole conversation and the exact bytes
	$r = $runServer(['replies' => $basic], []);
	$check('SMTP plain: delivered, returns smtp', $r['result'] === 'smtp', $errText($r));
	$cmds = array_values(array_filter($r['log'], static fn ($l) => !str_starts_with((string) $l, 'D:')));
	$same('SMTP plain: commands in order', json_encode($cmds), json_encode(['EHLO l830.bluefusionmetrics.com', 'MAIL FROM:<noreply@example.com>', 'RCPT TO:<j@example.com>', 'DATA', 'QUIT']));
	$dataLines = array_map(static fn ($l) => substr((string) $l, 2), array_values(array_filter($r['log'], static fn ($l) => str_starts_with((string) $l, 'D:'))));
	$check('SMTP plain: data ends with a lone "."', end($dataLines) === '.');
	array_pop($dataLines);
	$same('SMTP plain: server received exactly the built bytes', implode("\r\n", $dataLines) . "\r\n", $known->toBytes());

	// -- dot-stuffing through the wire
	$dotty = new MimeMessage([['Subject', 'x']], ".starts with a dot\r\n.\r\nend\r\n", '<a@example.com>', 'a@example.com', 'b@example.com');
	$r     = $runServer(['replies' => $basic], [], $dotty);
	$data  = array_values(array_filter($r['log'], static fn ($l) => str_starts_with((string) $l, 'D:')));
	$same('SMTP dot-stuffing: leading and lone dots doubled on the wire', json_encode($data), json_encode(['D:Subject: x', 'D:', 'D:..starts with a dot', 'D:..', 'D:end', 'D:.']));

	// -- AUTH PLAIN
	$r = $runServer(['replies' => ['EHLO' => "250-fake.test\n250-AUTH PLAIN LOGIN\n250 8BITMIME", 'AUTH' => '235 2.7.0 ok'] + $basic], ['username' => $user, 'password' => $pw]);
	$check('SMTP AUTH PLAIN: delivered', $r['result'] === 'smtp', $errText($r));
	$check('SMTP AUTH PLAIN: exact login line', in_array('AUTH PLAIN ' . base64_encode("\0{$user}\0{$pw}"), $r['log'], true), json_encode($r['log']));

	// -- AUTH LOGIN (and the old "AUTH=" form)
	$r = $runServer(['replies' => ['EHLO' => "250-fake.test\n250 AUTH=LOGIN"] + $basic], ['username' => $user, 'password' => $pw]);
	$check('SMTP AUTH LOGIN: delivered', $r['result'] === 'smtp', $errText($r));
	$loginAt = array_search('AUTH LOGIN', $r['log'], true);
	$check('SMTP AUTH LOGIN: name then password, base64',
		$loginAt !== false && ($r['log'][$loginAt + 1] ?? '') === base64_encode($user) && ($r['log'][$loginAt + 2] ?? '') === base64_encode($pw), json_encode($r['log']));

	// -- refused login
	$r = $runServer(['replies' => ['EHLO' => "250-fake.test\n250 AUTH PLAIN", 'AUTH' => '535 5.7.8 echo-of-secret-reply bad credentials'] + $basic], ['username' => $user, 'password' => $pw]);
	$check('SMTP refused login: MailFailed 535', $r['error'] instanceof MailFailed && $r['error']->getCode() === 535, $errText($r));
	$check('SMTP refused login: server reply text not repeated', !str_contains($errText($r), 'echo-of-secret-reply'));
	$check('SMTP refused login: password not in the message', !str_contains($errText($r), $pw) && !str_contains($errText($r), base64_encode("\0{$user}\0{$pw}")));
	$check('SMTP refused login: stops before MAIL FROM', !in_array('MAIL FROM:<noreply@example.com>', $r['log'], true));

	// -- 5xx on RCPT
	$r = $runServer(['replies' => ['RCPT' => '550 5.1.1 <j@example.com>: user unknown'] + $basic], []);
	$check('SMTP 550 on RCPT: MailFailed 550, permanent', $r['error'] instanceof MailFailed && $r['error']->getCode() === 550 && $r['error']->isPermanent(), $errText($r));
	$check('SMTP 550 on RCPT: reason kept', str_contains($errText($r), 'user unknown') && str_contains($errText($r), 'RCPT TO'));
	$check('SMTP 550 on RCPT: no DATA sent', !in_array('DATA', $r['log'], true));
	$check('SMTP 550 on RCPT: QUIT still sent', in_array('QUIT', $r['log'], true));

	// -- 4xx, server hangs up
	$r = $runServer(['replies' => ['MAIL' => '421 4.3.2 shutting down'] + $basic, 'close_after' => 'MAIL'], []);
	$check('SMTP 421 on MAIL: MailFailed 421, not permanent', $r['error'] instanceof MailFailed && $r['error']->getCode() === 421 && !$r['error']->isPermanent(), $errText($r));

	// -- bad greeting
	$r = $runServer(['replies' => ['greeting' => '554 5.3.2 no service'] + $basic], []);
	$check('SMTP 554 greeting: MailFailed 554', $r['error'] instanceof MailFailed && $r['error']->getCode() === 554 && str_contains($errText($r), 'greeting'), $errText($r));

	// -- unreadable reply
	$r = $runServer(['replies' => ['greeting' => 'hello there'] + $basic], []);
	$check('SMTP unreadable greeting: MailFailed', $r['error'] instanceof MailFailed && str_contains($errText($r), 'cannot read'), $errText($r));

	// -- EHLO refused, HELO works
	$r = $runServer(['replies' => ['EHLO' => '502 5.5.1 not implemented'] + $basic], []);
	$check('SMTP HELO fallback: delivered', $r['result'] === 'smtp', $errText($r));
	$check('SMTP HELO fallback: HELO sent', in_array('HELO l830.bluefusionmetrics.com', $r['log'], true));

	// -- tls required, not offered
	$r = $runServer(['replies' => ['EHLO' => "250-fake.test\n250 AUTH PLAIN"] + $basic], ['encryption' => 'tls', 'username' => $user, 'password' => $pw]);
	$check('SMTP no STARTTLS: MailFailed naming STARTTLS', $r['error'] instanceof MailFailed && str_contains($errText($r), 'STARTTLS'), $errText($r));
	$check('SMTP no STARTTLS: password never sent', !str_contains(json_encode($r['log']), base64_encode("\0{$user}\0{$pw}")) && !preg_grep('/^AUTH/', $r['log']));

	// -- user name set, no AUTH offered
	$r = $runServer(['replies' => $basic], ['username' => $user, 'password' => $pw]);
	$check('SMTP no AUTH offered: MailFailed', $r['error'] instanceof MailFailed && str_contains($errText($r), 'does not accept a login'), $errText($r));

	// -- silence
	$r = $runServer(['silent' => true], ['timeout' => 1]);
	$check('SMTP silent server: timeout MailFailed', $r['error'] instanceof MailFailed && str_contains($errText($r), 'did not answer within 1 seconds'), $errText($r));
	$check('SMTP silent server: gave up in under 5 s', $r['elapsed'] < 5.0, sprintf('%.1f s', $r['elapsed']));

	// -- nothing listening
	$probe = stream_socket_server('tcp://127.0.0.1:0');
	$pname = (string) stream_socket_get_name($probe, false);
	fclose($probe);
	$closedPort = (int) substr($pname, strrpos($pname, ':') + 1);
	try
		{
		(new SmtpTransport('127.0.0.1', $closedPort, 'none', '', '', 2, true, '', 'x.test'))->send($known);
		$check('SMTP nothing listening: MailFailed', false);
		}
	catch (MailFailed $e)
		{
		$check('SMTP nothing listening: "Could not connect"', str_starts_with($e->getMessage(), 'Could not connect to the SMTP server 127.0.0.1 port ' . $closedPort), $e->getMessage());
		}

	// -- TLS, with a certificate made here
	$makeCert = static function (string $cn, string $dir): ?array
		{
		$configs = [null, (string) getenv('OPENSSL_CONF'), 'C:\\xampp\\php\\extras\\openssl\\openssl.cnf', 'C:\\xampp\\php\\extras\\ssl\\openssl.cnf', 'C:\\xampp\\apache\\conf\\openssl.cnf', 'C:\\xampp\\php85\\extras\\ssl\\openssl.cnf'];
		foreach ($configs as $conf)
			{
			if ($conf !== null && ($conf === '' || !is_file($conf)))
				{
				continue;
				}
			$opt = ['digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
			if ($conf !== null)
				{
				$opt['config'] = $conf;
				}
			$key  = @openssl_pkey_new($opt);
			$csr  = $key ? @openssl_csr_new(['commonName' => $cn], $key, $opt) : false;
			$cert = ($csr && $key) ? @openssl_csr_sign($csr, null, $key, 3650, $opt, random_int(1, PHP_INT_MAX)) : false;
			if ($cert !== false && openssl_x509_export($cert, $certPem) && openssl_pkey_export($key, $keyPem, null, $opt))
				{
				$base = $dir . DIRECTORY_SEPARATOR . 'cert-' . preg_replace('/[^a-z0-9]/', '-', $cn);
				file_put_contents($base . '-server.pem', $certPem . $keyPem);
				file_put_contents($base . '-ca.pem', $certPem);
				return ['server' => $base . '-server.pem', 'ca' => $base . '-ca.pem'];
				}
			while (openssl_error_string() !== false)
				{
				}
			}
		return null;
		};

	$cert  = $makeCert('127.0.0.1', $tmp);
	$wrong = $makeCert('mail.example.test', $tmp);
	$check('TLS: test certificates made (openssl)', $cert !== null && $wrong !== null);

	if ($cert !== null && $wrong !== null)
		{
		$tlsReplies = ['EHLO' => "250-fake.test\n250-STARTTLS\n250 AUTH PLAIN", 'STARTTLS' => '220 2.0.0 ready', 'AUTH' => '235 2.7.0 ok'] + $basic;
		$tlsOpts    = ['encryption' => 'tls', 'username' => $user, 'password' => $pw];

		$r = $runServer(['replies' => $tlsReplies, 'cert' => $cert['server']], $tlsOpts);
		$check('TLS no list: refused with the cafile advice', $r['error'] instanceof MailFailed && str_contains($errText($r), "'cafile'"), $errText($r));
		$check('TLS no list: password never sent', !preg_grep('/^AUTH/', $r['log']) && !str_contains(json_encode($r['log']), $pw));

		$r = $runServer(['replies' => $tlsReplies, 'cert' => $cert['server']], $tlsOpts + ['cafile' => $cert['ca']]);
		$check('TLS with cafile: delivered', $r['result'] === 'smtp', $errText($r));
		$tlsAt  = array_search('(tls on)', $r['log'], true);
		$authAt = array_search('AUTH PLAIN ' . base64_encode("\0{$user}\0{$pw}"), $r['log'], true);
		$check('TLS with cafile: EHLO again after STARTTLS, login only after encryption',
			$tlsAt !== false && ($r['log'][$tlsAt + 1] ?? '') === 'EHLO l830.bluefusionmetrics.com' && $authAt !== false && $authAt > $tlsAt, json_encode($r['log']));

		$r = $runServer(['replies' => $tlsReplies, 'cert' => $cert['server']], $tlsOpts + ['verify' => false]);
		$check('TLS verify_peer off: delivered', $r['result'] === 'smtp', $errText($r));

		$r = $runServer(['replies' => ['RCPT' => '550 5.1.1 user unknown'] + $tlsReplies, 'cert' => $cert['server']], $tlsOpts + ['verify' => false]);
		$check('TLS verify_peer off: failures say checking is off', str_starts_with($errText($r), '(certificate checking is off)'), $errText($r));

		$r = $runServer(['replies' => $tlsReplies, 'cert' => $wrong['server']], $tlsOpts + ['cafile' => $wrong['ca']]);
		$check('TLS wrong name: refused, names the mismatch', $r['error'] instanceof MailFailed && str_contains($errText($r), 'different name'), $errText($r));

		$r = $runServer(['replies' => ['EHLO' => "250-fake.test\n250 AUTH PLAIN", 'AUTH' => '235 2.7.0 ok'] + $basic, 'cert' => $cert['server'], 'implicit_tls' => true], ['encryption' => 'ssl', 'username' => $user, 'password' => $pw, 'cafile' => $cert['ca']]);
		$check('SSL from the start: delivered', $r['result'] === 'smtp', $errText($r));
		$check('SSL from the start: encrypted before the first command', ($r['log'][0] ?? '') === '(tls on)', json_encode($r['log']));

		$r = $runServer(['replies' => $basic, 'cert' => $cert['server'], 'implicit_tls' => true], ['encryption' => 'ssl']);
		$check('SSL from the start, no list: refused with the cafile advice', $r['error'] instanceof MailFailed && str_contains($errText($r), "'cafile'"), $errText($r));
		}
	}
catch (Throwable $e)
	{
	$fail[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage()
		. ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}
finally
	{
	$rmTree($tmp);
	}

// ===========================================================================
// Report
// ===========================================================================
echo 'mail-selftest (PHP ' . PHP_VERSION . "): {$ok} passed, " . count($fail) . " failed\n";
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}

exit($fail === [] ? 0 : 1);
