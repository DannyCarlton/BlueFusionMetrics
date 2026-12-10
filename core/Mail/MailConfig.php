<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use Bfm\Core\Error\Logger;
use InvalidArgumentException;
use RuntimeException;

/**
 * The 'mail' block of config.php (B2 plan section 3). Defaults live here, as
 * for AuthConfig; a value that is present but unusable stops the boot with a
 * message naming it.
 *
 *   'transport'  'none'  mail not set up: reset and confirmation pages say so
 *                'mail'  PHP mail() only
 *                'smtp'  SMTP first; mail() if SMTP fails (I1 A)
 *                'file'  save each message under storage/mail/ (testing)
 *   'from', 'from_name'
 *   'smtp' => host, port, encryption ('tls' | 'ssl' | 'none'), username,
 *             password, timeout (seconds per step), verify_peer, cafile
 *
 * The EHLO name is the host of app.url.
 *
 * SMTP is encrypted only (Q-S1, Danny 2026-09-24: "SMTP on secure only"):
 * 'encryption' => 'none' is refused for any mail server not on this
 * machine, login or not. A server on this machine (127.0.0.1 / localhost,
 * e.g. a Mailpit test catcher) may use 'none' (Q-S1a B): that connection
 * never crosses a network.
 */
final class MailConfig
	{
	public const TRANSPORTS = ['none', 'mail', 'smtp', 'file'];

	public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

	private function __construct(
		public readonly string $transport,
		public readonly string $from,
		public readonly string $fromName,
		public readonly string $smtpHost,
		public readonly int $smtpPort,
		public readonly string $smtpEncryption,
		public readonly string $smtpUsername,
		private readonly string $smtpPassword,
		public readonly int $smtpTimeout,
		public readonly bool $verifyPeer,
		public readonly string $cafile,
		public readonly string $heloHost
	)
		{
		}

	/**
	 * @param array<string,mixed> $config the whole loaded config.php
	 */
	public static function fromConfig(array $config): self
		{
		$mail = $config['mail'] ?? [];
		$smtp = is_array($mail) ? ($mail['smtp'] ?? []) : [];

		if (!is_array($mail) || !is_array($smtp))
			{
			throw new RuntimeException("config.php: 'mail' and 'mail' => 'smtp' must be arrays.");
			}

		$transport = $mail['transport'] ?? 'none';

		if (!in_array($transport, self::TRANSPORTS, true))
			{
			throw self::bad("'transport' must be one of: 'none', 'mail', 'smtp', 'file'.");
			}

		$from     = self::string($mail, 'from', 'noreply@example.com', "'from'");
		$fromName = self::string($mail, 'from_name', 'BlueFusionMetrics', "'from_name'");

		try
			{
			Message::checkAddress('From address', $from);
			}
		catch (InvalidArgumentException)
			{
			throw self::bad("'from' is not a usable email address.");
			}

		try
			{
			Message::checkHeaderText('From name', $fromName);
			}
		catch (InvalidArgumentException)
			{
			throw self::bad("'from_name' contains a line break, control character or invalid UTF-8.");
			}

		if (mb_strlen($fromName, 'UTF-8') > Message::MAX_NAME)
			{
			throw self::bad("'from_name' is longer than " . Message::MAX_NAME . ' characters.');
			}

		$host       = trim(self::string($smtp, 'host', '', "'smtp' => 'host'"));
		$port       = $smtp['port'] ?? 587;
		$encryption = $smtp['encryption'] ?? 'tls';
		$username   = self::string($smtp, 'username', '', "'smtp' => 'username'");
		$password   = self::string($smtp, 'password', '', "'smtp' => 'password'");
		$timeout    = $smtp['timeout'] ?? 15;
		$verify     = $smtp['verify_peer'] ?? true;
		$cafile     = self::string($smtp, 'cafile', '', "'smtp' => 'cafile'");

		if (!is_int($port) || $port < 1 || $port > 65535)
			{
			throw self::bad("'smtp' => 'port' must be a whole number from 1 to 65535.");
			}

		if (!in_array($encryption, self::ENCRYPTIONS, true))
			{
			throw self::bad("'smtp' => 'encryption' must be 'tls', 'ssl' or 'none'.");
			}

		if (!is_int($timeout) || $timeout < 1 || $timeout > 120)
			{
			throw self::bad("'smtp' => 'timeout' must be a whole number of seconds from 1 to 120.");
			}

		if (!is_bool($verify))
			{
			throw self::bad("'smtp' => 'verify_peer' must be true or false.");
			}

		if (preg_match('/[\x00-\x1F\x7F]/', $username) === 1 || strlen($username) > 255)
			{
			throw self::bad("'smtp' => 'username' contains a control character or is over 255 characters.");
			}

		if ($cafile !== '' && (!is_file($cafile) || !is_readable($cafile)))
			{
			throw self::bad("'smtp' => 'cafile' names a file that does not exist or cannot be read.");
			}

		if ($host !== '' && !self::isHost($host))
			{
			throw self::bad("'smtp' => 'host' must be a host name or IP address only (no 'ssl://', no port).");
			}

		if ($transport === 'smtp' && $host === '')
			{
			throw self::bad("'transport' is 'smtp' but 'smtp' => 'host' is empty.");
			}

		if ($encryption === 'none' && $host !== '' && !SmtpTransport::isLoopback($host))
			{
			throw self::bad("'smtp' => 'encryption' must be 'tls' or 'ssl': SMTP is encrypted only on this site. ('none' is accepted only for a mail server on this machine.)");
			}

		$appUrl   = is_array($config['app'] ?? null) ? (string) ($config['app']['url'] ?? '') : '';
		$heloHost = (string) (parse_url($appUrl, PHP_URL_HOST) ?: 'localhost');

		return new self(
			$transport,
			$from,
			$fromName,
			$host,
			$port,
			$encryption,
			$username,
			$password,
			$timeout,
			$verify,
			$cafile,
			$heloHost
		);
		}

	public function isSetUp(): bool
		{
		return $this->transport !== 'none';
		}

	/** True when certificate checking is switched off: the installer warns. */
	public function certificateCheckOff(): bool
		{
		return $this->transport === 'smtp' && $this->smtpEncryption !== 'none' && !$this->verifyPeer;
		}

	public function builder(): MimeBuilder
		{
		return new MimeBuilder($this->from, $this->fromName);
		}

	/**
	 * The configured way of sending, or null for 'none'.
	 *
	 * @param string $storagePath the package's storage/ folder
	 */
	public function makeTransport(string $storagePath, ?Logger $logger = null): ?Transport
		{
		return match ($this->transport)
			{
			'none' => null,
			'mail' => new PhpMailTransport(),
			'file' => new FileTransport($storagePath . DIRECTORY_SEPARATOR . 'mail'),
			'smtp' => new FallbackTransport($this->smtp(), new PhpMailTransport(), $logger),
			};
		}

	/** SMTP alone, without the mail() fallback: the installer's test button. */
	public function smtp(): SmtpTransport
		{
		return new SmtpTransport(
			$this->smtpHost,
			$this->smtpPort,
			$this->smtpEncryption,
			$this->smtpUsername,
			$this->smtpPassword,
			$this->smtpTimeout,
			$this->verifyPeer,
			$this->cafile,
			$this->heloHost
		);
		}

	private static function isHost(string $host): bool
		{
		return filter_var($host, FILTER_VALIDATE_IP) !== false
			|| filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
		}

	/** @param array<string,mixed> $block */
	private static function string(array $block, string $key, string $default, string $label): string
		{
		$v = $block[$key] ?? $default;

		if (!is_string($v))
			{
			throw self::bad("{$label} must be text.");
			}

		return $v;
		}

	private static function bad(string $what): RuntimeException
		{
		return new RuntimeException("config.php: 'mail' => " . $what);
		}
	}
