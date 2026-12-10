<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

/**
 * The "Stop these emails" link (C6-BUILDPLAN.md section 7; Q13 A, P-6 A).
 *
 *   /mail/stop?u=<person>&k=<kind>&s=<signature>
 *
 * The signature is an HMAC-SHA256, with the site's secret key
 * (app.secret_key, C6 Part 1), over the account, the person, the kind and
 * the person's current contact address. Nothing is stored per mail. It
 * stops working when their address changes, and it cannot be moved to
 * another person, kind or account: each is inside the signature.
 *
 * k is a kind from the kind list, or "summary" (the daily summary: every
 * kind the person gets in it).
 *
 * The signature is compared with hash_equals(). It is 43 characters of
 * base64url (256 bits, unpadded).
 *
 * Machinery: holds the secret; never on Deps. NotificationService uses it
 * for the stop page; NotifyMail for the links in mail.
 */
final class StopLinks
	{
	/** The k for a daily summary's link: every kind delivered in it. */
	public const SUMMARY = 'summary';

	public function __construct(private readonly string $secret)
		{
		if (preg_match('/\A[0-9a-f]{64}\z/', $secret) !== 1)
			{
			throw new \LogicException(
				"config.php: 'app' => 'secret_key' must be 64 hexadecimal characters (made by the installer)."
			);
			}
		}

	/** The signature for one person's link for one kind. */
	public function sign(int $accountId, int $userId, string $kind, string $address): string
		{
		$msg = implode("\n", ['bfm-stop-v1', (string) $accountId, (string) $userId, $kind, strtolower(trim($address))]);

		return rtrim(strtr(base64_encode(hash_hmac('sha256', $msg, $this->secret, true)), '+/', '-_'), '=');
		}

	/** Whether $signature is the one for these values. */
	public function verify(int $accountId, int $userId, string $kind, string $address, string $signature): bool
		{
		if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $signature) !== 1)
			{
			return false;
			}

		return hash_equals($this->sign($accountId, $userId, $kind, $address), $signature);
		}

	/** The address of the stop page, from app.url (never a request's Host). */
	public function url(string $siteUrl, int $accountId, int $userId, string $kind, string $address): string
		{
		return rtrim($siteUrl, '/') . '/mail/stop?' . http_build_query([
			'u' => $userId,
			'k' => $kind,
			's' => $this->sign($accountId, $userId, $kind, $address),
			], '', '&', PHP_QUERY_RFC3986);
		}
	}
