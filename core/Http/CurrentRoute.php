<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * The route this request matched (U1 Part 1d): its name and the parameters
 * from its path, set by the Kernel once the router has matched and before
 * the page runs. The layout's Help link asks it which topic the page has
 * (Help\HelpService::linkFor). One per request (a shared service); empty
 * until a route matches (an error page drawn before that has no route).
 */
final class CurrentRoute
	{
	private ?string $name = null;

	/** @var array<string,string> */
	private array $params = [];

	/** @param array<string,string> $params */
	public function set(string $name, array $params): void
		{
		$this->name   = $name;
		$this->params = $params;
		}

	public function name(): ?string
		{
		return $this->name;
		}

	/** @return array<string,string> */
	public function params(): array
		{
		return $this->params;
		}
	}
