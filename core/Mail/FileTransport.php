<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

/**
 * Saves each message as a .eml file instead of sending it ('transport' =>
 * 'file'). For testing: nothing ever leaves the server. The files open in
 * any mail program.
 *
 * Folder: storage/mail/ (outside the web root, denied by .htaccess too).
 * Name: <UTC date-time>-<message id>.eml, so files sort by time.
 */
final class FileTransport implements Transport
	{
	public function __construct(private readonly string $dir)
		{
		}

	public function send(MimeMessage $message): string
		{
		if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir))
			{
			throw new MailFailed('Could not create the folder for saved mail (storage/mail).');
			}

		$id   = (string) preg_replace('/[^0-9a-f]/', '', substr($message->messageId, 1, 32));
		$path = $this->dir . DIRECTORY_SEPARATOR . gmdate('Ymd-His') . '-' . $id . '.eml';

		if (@file_put_contents($path, $message->toBytes(), LOCK_EX) === false)
			{
			throw new MailFailed('Could not save the message in storage/mail.');
			}

		return 'file';
		}
	}
