<?php
declare(strict_types=1);

namespace Bfm\Core\Error;

/**
 * Append-only application log: one JSON object per line, UTC timestamps.
 *
 * One line per event keeps the file greppable and lets the dev status page read
 * the tail without parsing multi-line records. JSON keeps structure (status,
 * reference, class, file, line) without a format to hand-parse later.
 *
 * Two rules this class exists to guarantee:
 *
 *   1. UTC, always. The app stores and logs in UTC and converts for display
 *      (project decision, 2026-09-16). A server whose php.ini timezone is wrong
 *      -- as L830's was, Europe/Berlin -- must not shift log times. gmdate()
 *      ignores the ini setting, so this holds regardless of the server.
 *
 *   2. No function arguments in any trace. PHP writes call arguments into
 *      stack traces, and on 2026-07-20 a database password fragment reached the
 *      terminal that way. formatTrace() rebuilds the trace from getTrace() with
 *      the 'args' key dropped, so a logged trace can never carry a credential.
 *
 * If the log directory cannot be written, the logger falls back to PHP's own
 * error_log() rather than throwing -- a failure to log must never turn into a
 * second failure that takes down the request.
 */
final class Logger
	{
	public function __construct(
		private readonly string $logDir,
	)
		{
		}

	/**
	 * Records one event. Returns the reference id assigned to it, so the caller
	 * can show that id to the user and match it to this line later.
	 *
	 * @param array<string,scalar|null> $context
	 */
	public function log(string $level, string $message, array $context = []): string
		{
		$reference = $this->newReference();

		$record = [
			'time'    => gmdate('Y-m-d\TH:i:s\Z'),
			'ref'     => $reference,
			'level'   => $level,
			'message' => $message,
		];

		foreach ($context as $key => $value)
			{
			// Never let a context key overwrite a core field.
			if (!isset($record[$key]))
				{
				$record[$key] = $value;
				}
			}

		$this->write($record);

		return $reference;
		}

	/**
	 * Records a throwable. Returns the reference id.
	 *
	 * The trace is argument-free -- see formatTrace().
	 */
	public function logThrowable(string $level, \Throwable $e, string $message = ''): string
		{
		$reference = $this->newReference();

		$record = [
			'time'    => gmdate('Y-m-d\TH:i:s\Z'),
			'ref'     => $reference,
			'level'   => $level,
			'message' => $message !== '' ? $message : $e->getMessage(),
			'class'   => $e::class,
			'file'    => $e->getFile(),
			'line'    => $e->getLine(),
			'uri'     => $this->requestUri(),
			'trace'   => $this->formatTrace($e),
		];

		$this->write($record);

		return $reference;
		}

	/**
	 * Eight hex characters. Enough to be unique among the errors one deployment
	 * will ever show a user, short enough to read over the phone.
	 */
	public function newReference(): string
		{
		return bin2hex(random_bytes(4));
		}

	/**
	 * Rebuilds the trace as a list of "file:line class::function" strings, with
	 * NO arguments. This is the credential-safety guarantee: getTraceAsString()
	 * and getTrace() both include call arguments, and this deliberately omits
	 * them.
	 *
	 * @return list<string>
	 */
	public function formatTrace(\Throwable $e): array
		{
		$lines = [];

		foreach ($e->getTrace() as $frame)
			{
			$where = ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? '0');

			$call = '';
			if (isset($frame['class']))
				{
				$call = $frame['class'] . ($frame['type'] ?? '::');
				}
			$call .= $frame['function'] ?? '';

			// Note: no $frame['args'] -- deliberately dropped.
			$lines[] = $where . '  ' . $call . '()';
			}

		return $lines;
		}

	/**
	 * @param array<string,mixed> $record
	 */
	private function write(array $record): void
		{
		$json = json_encode(
			$record,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);

		if ($json === false)
			{
			$json = '{"ref":"' . ($record['ref'] ?? '????????') . '","message":"log encode failed"}';
			}

		$line = $json . "\n";

		if ($this->ensureDir())
			{
			$file = $this->logDir . DIRECTORY_SEPARATOR . 'app-' . gmdate('Y-m-d') . '.log';
			if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== false)
				{
				return;
				}
			}

		// Fallback: never fail the request because logging failed.
		error_log('BlueFusionMetrics ' . rtrim($line));
		}

	private function ensureDir(): bool
		{
		if (is_dir($this->logDir))
			{
			return true;
			}

		// @ -- a race where another request creates it first is fine.
		return @mkdir($this->logDir, 0775, true) || is_dir($this->logDir);
		}

	private function requestUri(): string
		{
		$method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
		$uri    = (string) ($_SERVER['REQUEST_URI'] ?? '');

		return trim($method . ' ' . self::withoutSearchWords($uri));
		}

	/**
	 * C7 (stated: nothing of a search is kept): a /search address is logged
	 * without its query, which holds the words typed and the filters; so is
	 * any address whose query carries one (the login page's ?return= after a
	 * search while logged out). Any other address is logged as it came.
	 * Public and static for c7-selftest.
	 */
	public static function withoutSearchWords(string $uri): string
		{
		$at = strcspn($uri, '?#');

		if ($at === strlen($uri))
			{
			return $uri;
			}

		$path = substr($uri, 0, $at);
		$rest = rawurldecode(rawurldecode(substr($uri, $at)));

		return preg_match('#/search/?\z#i', rawurldecode($path)) === 1 || preg_match('#/search/?[?\#]#i', $rest) === 1
			? $path . '?(search words left out)'
			: $uri;
		}
	}
