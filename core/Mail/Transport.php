<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

/**
 * One way of handing a message over for delivery (B2 plan section 4).
 *
 * Transports are machinery: only MailQueue calls them, and nothing but
 * Mailer goes on Deps.
 */
interface Transport
	{
	/**
	 * Hands the message over. Returns the way it finally went: 'smtp',
	 * 'mail' or 'file' (mail_queue.transport). A fallback transport returns
	 * whichever of its two delivered.
	 *
	 * @throws MailFailed with a message that is safe to store and show
	 */
	public function send(MimeMessage $message): string;
	}
