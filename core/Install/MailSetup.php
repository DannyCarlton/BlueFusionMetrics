<?php
declare(strict_types=1);

namespace Bfm\Core\Install;

use Bfm\Core\Cron\CronConfig;
use Bfm\Core\Mail\MailComposer;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\MailFailed;
use Bfm\Core\Mail\Message;
use Bfm\Core\Mail\PhpMailTransport;
use Bfm\Core\Mail\SmtpTransport;
use InvalidArgumentException;
use RuntimeException;

/**
 * The installer's mail step (B2 plan section 9), apart from its page.
 *
 *   fromForm()  the form's fields -> the 'mail' block and cron mode for
 *               config.php, or messages naming what is wrong. Checked the
 *               way MailConfig checks config.php at boot (it runs last, as
 *               a backstop), so a block this accepts can never stop the
 *               site from starting.
 *   sendTest()  "Send a test message" (H2a A): sent at once, with the
 *               settings on the form, and the result in plain words.
 *
 * Transport follows from the form: SMTP details given -> 'smtp' (SMTP
 * first, mail() if it fails: I1 A); none -> 'mail'. 'none' is what "Skip"
 * writes. 'file' is for testing and is not offered.
 *
 * The test button tries SMTP alone, without the mail() fallback: a fallback
 * would report "sent" while SMTP is broken, which is exactly what the
 * owner is trying to find out. With no SMTP details it tries mail().
 *
 * The SMTP password is never written back into the page. The installer
 * keeps the last one typed in its (token-gated) PHP session, and a blank
 * field means "keep that one", so pressing the test button does not make
 * the owner type it again.
 */
final class MailSetup
	{
	/** Seconds to wait for each SMTP reply; config.php can change it later. */
	public const TIMEOUT = 15;

	/**
	 * @param array<string,mixed> $post
	 * @param string $heldPassword the SMTP password typed on an earlier try, or ''
	 * @return array{mail:array<string,mixed>, cron:string, password:string, config:?MailConfig, errors:list<string>}
	 */
	public static function fromForm(array $post, string $heldPassword, string $appUrl, bool $mailAvailable): array
		{
		$errors = [];

		$field = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';

		$from       = $field('mail_from');
		$fromName   = $field('mail_from_name');
		$host       = $field('smtp_host');
		$portText   = $field('smtp_port');
		$encryption = $field('smtp_encryption');
		$username   = $field('smtp_username');
		$typed      = is_string($post['smtp_password'] ?? null) ? $post['smtp_password'] : '';
		$cafile     = $field('smtp_cafile');
		$noVerify   = ($post['smtp_no_verify'] ?? '') === '1';
		$cron       = $field('cron_mode');

		// ------------------------------------------------------- sender
		try
			{
			Message::checkAddress('From address', $from);
			}
		catch (InvalidArgumentException)
			{
			$errors[] = 'The From address is not a usable email address.';
			}

		if ($fromName === '')
			{
			$fromName = 'BlueFusionMetrics';
			}

		try
			{
			Message::checkHeaderText('From name', $fromName);

			if (mb_strlen($fromName, 'UTF-8') > Message::MAX_NAME)
				{
				$errors[] = 'The From name is longer than ' . Message::MAX_NAME . ' characters.';
				}
			}
		catch (InvalidArgumentException)
			{
			$errors[] = 'The From name contains a line break or another character that cannot go in a mail header.';
			}

		// ------------------------------------------------------- how it is sent
		$password = '';
		$smtp     = null;

		if ($host === '')
			{
			if (!$mailAvailable)
				{
				$errors[] = "PHP's mail() is switched off on this server, so SMTP details are needed. Or skip mail for now.";
				}
			}
		else
			{
			$host = strtolower($host);

			if (filter_var($host, FILTER_VALIDATE_IP) === false
				&& filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
			)
				{
				$errors[] = 'The SMTP server must be a host name or IP address only, such as smtp.example.com: no "ssl://" and no port.';
				}

			$port = preg_match('/\A\d{1,5}\z/', $portText) === 1 ? (int) $portText : 0;

			if ($port < 1 || $port > 65535)
				{
				$errors[] = 'The SMTP port must be a whole number from 1 to 65535 (usually 587, or 465 for "encrypted from the start").';
				}

			if (!in_array($encryption, MailConfig::ENCRYPTIONS, true))
				{
				$errors[] = 'Choose how the SMTP connection is encrypted.';
				}
			elseif ($encryption === 'none' && !SmtpTransport::isLoopback($host))
				{
				$errors[] = '"No encryption" is allowed only for a mail server on this same machine (127.0.0.1 or localhost). Choose STARTTLS or "encrypted from the start".';
				}

			if (preg_match('/[\x00-\x1F\x7F]/', $username) === 1 || strlen($username) > 255)
				{
				$errors[] = 'The SMTP user name contains a control character or is over 255 characters.';
				}

			if ($username !== '')
				{
				$password = $typed !== '' ? $typed : $heldPassword;

				if ($password === '')
					{
					$errors[] = 'Enter the SMTP password for that user name.';
					}
				}

			if ($cafile !== '' && (!is_file($cafile) || !is_readable($cafile)))
				{
				$errors[] = 'The certificate list file does not exist or cannot be read by the web server: ' . $cafile;
				}

			$smtp = [
				'host'        => $host,
				'port'        => $port,
				'encryption'  => $encryption,
				'username'    => $username,
				'password'    => $password,
				'timeout'     => self::TIMEOUT,
				'cafile'      => $cafile,
				'verify_peer' => !$noVerify,
			];
			}

		// ------------------------------------------------------- scheduled work
		if (!in_array($cron, CronConfig::MODES, true))
			{
			$errors[] = 'Choose how scheduled work runs.';
			$cron     = 'bfm';
			}

		$mail = [
			'transport' => $smtp === null ? 'mail' : 'smtp',
			'from'      => $from,
			'from_name' => $fromName,
		];

		if ($smtp !== null)
			{
			$mail['smtp'] = $smtp;
			}

		// ------------------------------------------------------- backstop
		$config = null;

		if ($errors === [])
			{
			try
				{
				$config = MailConfig::fromConfig(['mail' => $mail, 'app' => ['url' => $appUrl]]);
				}
			catch (RuntimeException $e)
				{
				$errors[] = (string) preg_replace("/\Aconfig\.php: 'mail' => /", '', $e->getMessage());
				}
			}

		return [
			'mail'     => $mail,
			'cron'     => $cron,
			'password' => $password,
			'config'   => $config,
			'errors'   => $errors,
		];
		}

	/**
	 * What "Skip" writes: mail not set up; reset and confirmation pages say so.
	 *
	 * @return array<string,mixed>
	 */
	public static function skipped(): array
		{
		return ['transport' => 'none'];
		}

	/**
	 * Sends mail/test to $to, now, with $config's settings: SMTP alone when
	 * the form had SMTP details, mail() otherwise.
	 *
	 * @return array{ok:bool, text:string}
	 */
	public static function sendTest(MailConfig $config, MailComposer $composer, string $to): array
		{
		$to = trim($to);

		try
			{
			Message::checkAddress('Test address', $to);
			$message = $composer->compose('test', $to, 'mail/test');
			}
		catch (InvalidArgumentException)
			{
			return ['ok' => false, 'text' => 'The test address is not a usable email address.'];
			}

		$smtp = $config->transport === 'smtp';

		try
			{
			$transport = $smtp ? $config->smtp() : new PhpMailTransport();
			$transport->send($config->builder()->build($message));
			}
		catch (MailFailed $e)
			{
			$code = $e->getCode();

			return [
				'ok'   => false,
				'text' => 'Not sent. ' . $e->getMessage()
					. ($code > 0 ? ' (The server\'s reply code was ' . $code . '.)' : ''),
			];
			}

		if ($smtp)
			{
			return [
				'ok'   => true,
				'text' => 'The SMTP server ' . $config->smtpHost . ' accepted the test message for ' . $to
					. '. Check that mailbox, including its spam folder.',
			];
			}

		return [
			'ok'   => true,
			'text' => "PHP's mail() accepted the test message for " . $to . '. That only means this server'
				. ' took it: check that mailbox, including its spam folder, where mail() messages often land.',
		];
		}

	/** True when PHP's mail() can be called here (not in disable_functions). */
	public static function mailAvailable(): bool
		{
		return function_exists('mail');
		}

	/**
	 * The line to add to the server's crontab for 'server' mode.
	 */
	public static function cronLine(string $basePath): string
		{
		$script = realpath($basePath . '/bin/cron.php');
		$script = $script === false ? $basePath . '/bin/cron.php' : $script;

		// stdout is a line a run: without >/dev/null, cron mails it every minute (E2 4b-5). stderr still reaches cron's mail.
		return '* * * * * php ' . (str_contains($script, ' ') ? '"' . $script . '"' : $script) . ' >/dev/null';
		}

	/**
	 * Default From address: noreply@ plus app.url's host (H2b A).
	 */
	public static function defaultFrom(string $appUrl): string
		{
		$host = (string) parse_url($appUrl, PHP_URL_HOST);

		// "localhost" has no dot; Message refuses such an address. Leave the
		// field for the owner to fill in rather than suggest a broken one.
		return str_contains($host, '.') ? 'noreply@' . strtolower($host) : '';
		}
	}
