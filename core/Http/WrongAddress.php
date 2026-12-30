<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 403 for a form sent from this same site opened at an address that is not
 * its own (Danny 2026-12-30, after his http:// login was called "another
 * website"): http:// where app.url says https://, with or without www., the
 * server's number in place of its name. The form is refused as any other
 * from a foreign origin (CsrfMiddleware); only the words differ, and the
 * page offers the right address, which comes from app.url and never from
 * the request.
 */
final class WrongAddress extends HttpException
	{
	public function __construct(string $opened, private readonly string $address)
		{
		parent::__construct('You opened this site at ' . $opened . ', but its own address is ' . $address
			. ' and it takes forms only from there. Nothing was saved.');
		}

	public function statusCode(): int
		{
		return 403;
		}

	public function shouldLog(): bool
		{
		return true;
		}

	/** The site's own address, for the page's link. */
	public function address(): string
		{
		return $this->address;
		}
	}
