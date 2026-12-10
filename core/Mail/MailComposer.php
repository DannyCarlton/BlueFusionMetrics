<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use Bfm\Core\Template\Engine;
use InvalidArgumentException;
use LogicException;

/**
 * Turns a mail template into a Message (B2 plan section 8). No queue, no
 * database: Mailer uses it before queuing, and the installer's "Send a test
 * message" button (step 6) uses it before sending straight through a
 * transport, when no queue exists yet.
 *
 *   - mail/<name> is the HTML copy; it @extends('mail/layout').
 *   - Its subject is @section('subject', ...): the wording lives in the
 *     template. Tags are removed and entities decoded; a template without
 *     one is a bug and throws.
 *   - mail/text/<name>, when a theme or core has it, is the text copy;
 *     otherwise HtmlToText makes one from the HTML (J3 C). The engine
 *     escapes {{ }} output for HTML, so the text template's output has its
 *     entities decoded.
 *   - Every mail template also gets $siteName and $siteUrl, which caller
 *     data cannot replace. Links in mail are built from $siteUrl (app.url),
 *     never the request's Host header.
 */
final class MailComposer
	{
	public function __construct(
		private readonly Engine $view,
		private readonly string $siteName,
		private readonly string $siteUrl
	)
		{
		}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,string> $headers extra headers (Message::EXTRA_HEADERS)
	 * @throws InvalidArgumentException for a bad address or header value
	 * @throws LogicException for a template that is not a mail template or
	 *                        sets no subject
	 */
	public function compose(string $kind, string $to, string $template, array $data = [], string $toName = '', array $headers = []): Message
		{
		if (!str_starts_with($template, 'mail/') || str_starts_with($template, 'mail/text/') || $template === 'mail/layout')
			{
			throw new LogicException("Mail template names start \"mail/\" and are not the layout or a text copy: \"{$template}\".");
			}

		$data = array_merge($data, [
			'siteName' => $this->siteName !== '' ? $this->siteName : 'BlueFusionMetrics',
			'siteUrl'  => rtrim($this->siteUrl, '/'),
		]);

		$html    = $this->view->render($template, $data);
		$subject = $this->view->section('subject');

		if ($subject === null || trim(strip_tags($subject)) === '')
			{
			throw new LogicException("Mail template \"{$template}\" sets no subject: add @section('subject', '...').");
			}

		$subject = self::plain($subject);

		$textName = 'mail/text/' . substr($template, 5);

		if ($this->view->resolver()->has($textName))
			{
			$text = trim(html_entity_decode($this->view->render($textName, $data), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			}
		else
			{
			$text = HtmlToText::convert($html);
			}

		// C8 (decision 2): the name in the footer is the sender's name too.
		// Only a name actually set (never the fallback above).
		return new Message($kind, $to, $subject, $html, $text, $toName, $headers, mb_substr($this->siteName, 0, Message::MAX_NAME, 'UTF-8'));
		}

	/** Section HTML -> one line of plain text. */
	private static function plain(string $html): string
		{
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim((string) preg_replace('/\s+/u', ' ', $text));
		}
	}
