<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

/**
 * Hand-written SMTP client (B2 plan section 4). No third-party code.
 *
 *   connect (plain, or ssl:// for 'ssl') -> greeting 220
 *   EHLO (HELO if the server refuses EHLO)
 *   'tls': STARTTLS -> 220 -> encryption on -> EHLO again. A server that does
 *          not offer STARTTLS is an error, never a quiet fall back to plain.
 *   login when a user name is set: AUTH PLAIN, else AUTH LOGIN
 *   MAIL FROM, RCPT TO, DATA (dot-stuffed), QUIT
 *
 * Every reply code is checked. Any failure is a MailFailed with a message safe
 * to store: the server's reply text is included except for the login step,
 * whose replies are never repeated anywhere, and the password never appears.
 *
 * Certificates (P-5 D): checked always, against the system's list or the
 * 'cafile' named in config.php. 'verify_peer' => false switches the check
 * off, as a last resort; every failure message then says so.
 *
 * Encrypted only (Q-S1): 'none' is refused before connecting unless the
 * server is on this machine (Q-S1a B).
 */
final class SmtpTransport implements Transport
	{
	private const MAX_REPLY_LINES = 100;

	private const MAX_LINE = 2048;

	private readonly string $password;

	/** @var resource|null */
	private $socket = null;

	private bool $quitSent = false;

	/**
	 * @param string $encryption 'tls' (STARTTLS), 'ssl' (encrypted from the
	 *                           start, usually port 465) or 'none'
	 * @param string $heloHost   this site's host name, for EHLO
	 */
	public function __construct(
		private readonly string $host,
		private readonly int $port,
		private readonly string $encryption,
		private readonly string $username,
		#[\SensitiveParameter] string $password,
		private readonly int $timeout,
		private readonly bool $verifyPeer,
		private readonly string $cafile,
		private readonly string $heloHost
	)
		{
		$this->password = $password;
		}

	public function send(MimeMessage $message): string
		{
		$this->quitSent = false;

		// Q-S1: SMTP is encrypted only. Checked here as well as in MailConfig,
		// so no caller (the installer's test button included) can send in
		// the clear to another machine.
		if ($this->encryption === 'none' && !self::isLoopback($this->host))
			{
			throw new MailFailed("SMTP is encrypted only on this site: set 'encryption' to 'tls' or 'ssl'.");
			}

		try
			{
			$this->connect();
			$this->expect('greeting', [220]);

			$capabilities = $this->hello();

			if ($this->encryption === 'tls')
				{
				if (!array_key_exists('STARTTLS', $capabilities))
					{
					throw new MailFailed('The SMTP server does not offer STARTTLS, so the connection cannot be encrypted. If it supports encryption from the start, set \'encryption\' to \'ssl\' (usually port 465).');
					}

				$this->command('STARTTLS', 'STARTTLS', [220]);
				$this->startTls();
				$capabilities = $this->hello();
				}

			if ($this->username !== '')
				{
				$this->login($capabilities);
				}

			$this->command('MAIL FROM:<' . $message->envelopeFrom . '>', 'MAIL FROM', [250]);
			$this->command('RCPT TO:<' . $message->envelopeTo . '>', 'RCPT TO', [250, 251]);
			$this->command('DATA', 'DATA', [354]);
			$this->write(self::dotStuff($message->toBytes()) . ".\r\n", 'the message');
			$this->expect('the message', [250]);
			$this->quit();

			return 'smtp';
			}
		catch (MailFailed $e)
			{
			if (!$this->verifyPeer && $this->encryption !== 'none')
				{
				throw new MailFailed('(certificate checking is off) ' . $e->getMessage(), $e->getCode());
				}
			throw $e;
			}
		finally
			{
			$this->close();
			}
		}

	/**
	 * DATA-phase transparency (RFC 5321 4.5.2): a line starting with "." gets
	 * a second one. Also makes sure the data ends with CRLF, so the ".\r\n"
	 * that follows is a line of its own.
	 */
	public static function dotStuff(string $data): string
		{
		if (!str_ends_with($data, "\r\n"))
			{
			$data .= "\r\n";
			}

		return (string) preg_replace('/^\./m', '..', $data);
		}

	/** localhost, 127.0.0.0/8 or ::1. */
	public static function isLoopback(string $host): bool
		{
		$host = strtolower(trim($host, '[]'));

		if ($host === 'localhost')
			{
			return true;
			}

		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
			{
			return str_starts_with($host, '127.');
			}

		return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
			&& inet_pton($host) === inet_pton('::1');
		}

	// ------------------------------------------------------------ connection

	private function connect(): void
		{
		$host   = filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $this->host . ']' : $this->host;
		$remote = ($this->encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $this->port;

		$errno    = 0;
		$errstr   = '';
		$warnings = [];

		set_error_handler(static function (int $no, string $msg) use (&$warnings): bool
			{
			$warnings[] = $msg;
			return true;
			});

		try
			{
			$socket = stream_socket_client(
				$remote,
				$errno,
				$errstr,
				$this->timeout,
				STREAM_CLIENT_CONNECT,
				stream_context_create(['ssl' => $this->sslOptions()])
			);
			}
		finally
			{
			restore_error_handler();
			}

		if ($socket === false)
			{
			$tls = $this->tlsProblem($warnings);
			throw new MailFailed($tls ?? sprintf(
				'Could not connect to the SMTP server %s port %d: %s',
				$this->host,
				$this->port,
				$errstr !== '' ? $errstr : ($warnings !== [] ? end($warnings) : 'no reason given')
			));
			}

		$this->socket = $socket;
		stream_set_timeout($this->socket, $this->timeout);
		}

	private function startTls(): void
		{
		$warnings = [];

		set_error_handler(static function (int $no, string $msg) use (&$warnings): bool
			{
			$warnings[] = $msg;
			return true;
			});

		try
			{
			$ok = stream_socket_enable_crypto($this->socket, true, self::cryptoMethod());
			}
		finally
			{
			restore_error_handler();
			}

		if ($ok !== true)
			{
			// The connection is unusable after a failed handshake: no QUIT.
			$this->quitSent = true;
			throw new MailFailed($this->tlsProblem($warnings) ?? 'Could not start encryption with the SMTP server (STARTTLS).');
			}
		}

	/** @return array<string,mixed> */
	private function sslOptions(): array
		{
		$options = [
			'verify_peer'         => $this->verifyPeer,
			'verify_peer_name'    => $this->verifyPeer,
			'allow_self_signed'   => !$this->verifyPeer,
			'peer_name'           => trim($this->host, '[]'),
			'SNI_enabled'         => true,
			'disable_compression' => true,
			'crypto_method'       => self::cryptoMethod(),
		];

		if ($this->cafile !== '')
			{
			$options['cafile'] = $this->cafile;
			}

		return $options;
		}

	/** TLS 1.2 or newer. */
	private static function cryptoMethod(): int
		{
		$method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;

		if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT'))
			{
			$method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
			}

		return $method;
		}

	/**
	 * A plain-words message when PHP's warnings show a certificate problem,
	 * else null.
	 *
	 * @param list<string> $warnings
	 */
	private function tlsProblem(array $warnings): ?string
		{
		$all = implode(' ', $warnings);

		if (stripos($all, 'did not match expected') !== false)
			{
			return "The SMTP server's certificate is for a different name than '{$this->host}'. Set 'host' to the name the certificate is for.";
			}

		if (stripos($all, 'certificate verify failed') !== false)
			{
			return "Could not verify the SMTP server's certificate ({$this->host}). If the server is genuine, this host may lack a certificate list: set 'cafile' to one (e.g. from curl.se/docs/caextract.html). 'verify_peer' => false only as a last resort.";
			}

		if (stripos($all, 'SSL operation failed') !== false || stripos($all, 'Failed to enable crypto') !== false)
			{
			return 'Encryption with the SMTP server failed: ' . end($warnings);
			}

		return null;
		}

	private function close(): void
		{
		if ($this->socket === null)
			{
			return;
			}

		if (!$this->quitSent)
			{
			@fwrite($this->socket, "QUIT\r\n");
			}

		@fclose($this->socket);
		$this->socket = null;
		}

	// ------------------------------------------------------------ conversation

	/**
	 * EHLO, or HELO when the server refuses EHLO.
	 *
	 * @return array<string,string> capability keyword (upper case) => rest of the line
	 */
	private function hello(): array
		{
		$name = $this->heloName();

		$this->write('EHLO ' . $name . "\r\n", 'EHLO');
		[$code, $lines] = $this->readReply('EHLO');

		if ($code === 250)
			{
			$capabilities = [];

			foreach (array_slice($lines, 1) as $line)
				{
				if (preg_match('/\A([A-Za-z0-9][A-Za-z0-9-]*)(?:[ =](.*))?\z/', $line, $m) === 1)
					{
					$capabilities[strtoupper($m[1])] = trim($m[2] ?? '');
					}
				}

			return $capabilities;
			}

		if ($code >= 500)
			{
			$this->command('HELO ' . $name, 'HELO', [250]);
			return [];
			}

		throw $this->refused('EHLO', $code, $lines);
		}

	/** @param array<string,string> $capabilities */
	private function login(array $capabilities): void
		{
		if ($this->encryption === 'none' && !self::isLoopback($this->host))
			{
			throw new MailFailed("Refusing to send the SMTP password over an unencrypted connection. Set 'encryption' to 'tls' or 'ssl'.");
			}

		if (!array_key_exists('AUTH', $capabilities))
			{
			throw new MailFailed('The SMTP server does not accept a login on this connection, but a user name is set.');
			}

		$methods = preg_split('/\s+/', strtoupper($capabilities['AUTH'])) ?: [];

		if (in_array('PLAIN', $methods, true))
			{
			$this->write('AUTH PLAIN ' . base64_encode("\0" . $this->username . "\0" . $this->password) . "\r\n", 'login');
			$this->expectLogin([235]);
			return;
			}

		if (in_array('LOGIN', $methods, true))
			{
			$this->write("AUTH LOGIN\r\n", 'login');
			$this->expectLogin([334]);
			$this->write(base64_encode($this->username) . "\r\n", 'login');
			$this->expectLogin([334]);
			$this->write(base64_encode($this->password) . "\r\n", 'login');
			$this->expectLogin([235]);
			return;
			}

		throw new MailFailed('The SMTP server offers no login method this site supports (it supports PLAIN and LOGIN).');
		}

	/**
	 * Login replies are never repeated: some servers echo what they received.
	 *
	 * @param list<int> $ok
	 */
	private function expectLogin(array $ok): void
		{
		[$code] = $this->readReply('login');

		if (!in_array($code, $ok, true))
			{
			throw new MailFailed("The SMTP server refused the user name or password ({$code}).", $code);
			}
		}

	private function quit(): void
		{
		$this->quitSent = true;

		try
			{
			$this->write("QUIT\r\n", 'QUIT');
			$this->readReply('QUIT');
			}
		catch (MailFailed)
			{
			// The message is already accepted; a rude goodbye changes nothing.
			}
		}

	/** @param list<int> $ok */
	private function command(string $line, string $step, array $ok): void
		{
		$this->write($line . "\r\n", $step);
		$this->expect($step, $ok);
		}

	/** @param list<int> $ok */
	private function expect(string $step, array $ok): void
		{
		[$code, $lines] = $this->readReply($step);

		if (!in_array($code, $ok, true))
			{
			throw $this->refused($step, $code, $lines);
			}
		}

	/** @param list<string> $lines */
	private function refused(string $step, int $code, array $lines): MailFailed
		{
		return new MailFailed("The SMTP server refused {$step}: {$code} " . implode(' ', $lines), $code);
		}

	/**
	 * One reply, all its lines. Returns the code and the text of each line.
	 *
	 * @return array{0:int, 1:list<string>}
	 */
	private function readReply(string $step): array
		{
		$code  = 0;
		$lines = [];

		for ($i = 0; $i < self::MAX_REPLY_LINES; $i++)
			{
			$line = fgets($this->socket, self::MAX_LINE);

			if ($line === false)
				{
				$this->quitSent = true;
				$meta = stream_get_meta_data($this->socket);
				throw new MailFailed(($meta['timed_out'] ?? false)
					? "The SMTP server did not answer within {$this->timeout} seconds ({$step})."
					: "The SMTP server closed the connection ({$step}).");
				}

			$line = rtrim($line, "\r\n");

			if (preg_match('/\A([2-5]\d\d)(?:([ -])(.*))?\z/s', $line, $m) !== 1
				|| ($code !== 0 && (int) $m[1] !== $code))
				{
				throw new MailFailed("The SMTP server sent a reply this site cannot read ({$step}).");
				}

			$code    = (int) $m[1];
			$lines[] = $m[3] ?? '';

			if (($m[2] ?? ' ') === ' ')
				{
				return [$code, $lines];
				}
			}

		throw new MailFailed("The SMTP server sent an over-long reply ({$step}).");
		}

	private function write(string $data, string $step): void
		{
		$left = $data;

		while ($left !== '')
			{
			$n = @fwrite($this->socket, $left);

			if ($n === false || $n === 0)
				{
				$this->quitSent = true;
				throw new MailFailed("Lost the connection to the SMTP server ({$step}).");
				}

			$left = (string) substr($left, $n);
			}
		}

	/** A usable EHLO name: the site's host name, [address] for an IP, else localhost. */
	private function heloName(): string
		{
		$h = strtolower($this->heloHost);

		if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
			{
			return '[' . $h . ']';
			}

		if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
			{
			return '[IPv6:' . $h . ']';
			}

		if (preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\z/', $h) === 1 && strlen($h) <= 253)
			{
			return $h;
			}

		return 'localhost';
		}
	}
