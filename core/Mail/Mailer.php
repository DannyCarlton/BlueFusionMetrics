<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use Bfm\Core\Template\Engine;
use InvalidArgumentException;
use LogicException;

/**
 * What pages and services use to send mail (B2 plan sections 4 and 8).
 * Reached by pages through Deps::mail().
 *
 *   $deps->mail()->sendNow('reset', $address, 'mail/password-reset', [...])
 *       mail someone is waiting for: rendered, queued, sent in this request;
 *       the SendResult says what happened (P-1 B*)
 *   $deps->mail()->queue('notice.password_changed', $address, 'mail/notice-password-changed', [...])
 *       everything else: rendered and queued; the next sweep sends it
 *
 * Rendering goes through the normal template engine and the D8 chain, so a
 * theme can reword and restyle any message (Q10 B, Q-C2). How a template
 * becomes a Message (subject section, text copy, $siteName and $siteUrl) is
 * MailComposer's job, shared with the installer's test button (step 6).
 *
 * Safe on Deps: it only renders mail templates and queues the result. It
 * cannot read the queue, change mail settings, or reach the database.
 */
final class Mailer
	{
	private ?MailComposer $composer = null;

	/**
	 * @param ?\Closure(): string $siteName C8 (decision 2): the account's site
	 *        name (Access > General), asked once, at the first mail; it is
	 *        the sender's name and the name in every mail. Null: config.php's
	 *        mail.from_name, as before.
	 */
	public function __construct(
		private readonly Engine $view,
		private readonly MailQueue $queue,
		private readonly MailConfig $config,
		private readonly string $siteUrl,
		private readonly ?\Closure $siteName = null,
	)
		{
		}

	private function composer(): MailComposer
		{
		if ($this->composer === null)
			{
			$name = $this->siteName === null ? '' : trim((string) ($this->siteName)());
			$this->composer = new MailComposer($this->view, $name !== '' ? $name : $this->config->fromName, $this->siteUrl);
			}

		return $this->composer;
		}

	/** False when 'transport' is 'none': reset and confirmation pages say so. */
	public function isSetUp(): bool
		{
		return $this->config->isSetUp();
		}

	/**
	 * Rendered, queued, sent now. When mail is not set up nothing is queued
	 * and the result is 'failed' with that reason.
	 *
	 * @param array<string,mixed> $data
	 */
	public function sendNow(string $kind, string $to, string $template, array $data = [], string $toName = ''): SendResult
		{
		if (!$this->isSetUp())
			{
			return SendResult::failed(0, 'Mail is not set up on this site.');
			}

		return $this->queue->queueAndSend($this->compose($kind, $to, $template, $data, $toName));
		}

	/**
	 * Rendered and queued for the next sweep. Returns the queue id, or null
	 * when mail is not set up (nothing is queued; notices are simply not
	 * sent on a site without mail).
	 *
	 * @param array<string,mixed> $data
	 * @param array<string,string> $headers extra headers (C6: the two
	 *        unsubscribe headers only; Message refuses any other)
	 */
	public function queue(string $kind, string $to, string $template, array $data = [], string $toName = '', array $headers = []): ?int
		{
		if (!$this->isSetUp())
			{
			return null;
			}

		return $this->queue->queue($this->compose($kind, $to, $template, $data, $toName, $headers));
		}

	/**
	 * Renders a message without queuing it (tests; a future preview page).
	 *
	 * @param array<string,mixed> $data
	 * @param array<string,string> $headers
	 * @throws InvalidArgumentException for a bad address or header value
	 * @throws LogicException for a template that is not a mail template or
	 *                        sets no subject
	 */
	public function compose(string $kind, string $to, string $template, array $data = [], string $toName = '', array $headers = []): Message
		{
		return $this->composer()->compose($kind, $to, $template, $data, $toName, $headers);
		}
	}
