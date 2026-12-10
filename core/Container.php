<?php
declare(strict_types=1);

namespace Bfm\Core;

/**
 * The container: the box that holds the application's shared machinery and
 * hands it out on request.
 *
 * "No autowiring, no reflection" (decision D5 / A1 Q1). Each service is
 * registered with an explicit closure that says exactly how to build it. That
 * is more typing than a container that inspects constructors and guesses, and
 * it is the point: a missing dependency is named at the exact registration that
 * lacks it, not surfaced from deep inside a reflection routine.
 *
 * Two kinds of registration:
 *
 *   shared()  -- built once, the same instance returned every time. For things
 *                with state or a connection: the database, the logger.
 *   factory() -- built fresh on every get(). For things that must not be shared
 *                between uses.
 *
 * A page function never touches this container. It receives a Deps object (see
 * Deps.php) carrying only the safe handles. The container is wired at boot in
 * core/services.php and used by the kernel to build Deps; it does not leak past
 * there.
 */
final class Container
	{
	/** @var array<string, \Closure(Container): mixed> */
	private array $factories = [];

	/** @var array<string, bool> true = shared (memoised), false = per-call */
	private array $shared = [];

	/** @var array<string, mixed> built shared instances */
	private array $instances = [];

	/**
	 * Ids currently mid-construction, in order. Used to detect and report a
	 * dependency cycle instead of recursing until the stack blows.
	 *
	 * @var list<string>
	 */
	private array $building = [];

	/**
	 * Registers a service built once and reused.
	 *
	 * @param \Closure(Container): mixed $factory
	 */
	public function shared(string $id, \Closure $factory): void
		{
		$this->factories[$id] = $factory;
		$this->shared[$id]    = true;
		unset($this->instances[$id]);
		}

	/**
	 * Registers a service built fresh on every get().
	 *
	 * @param \Closure(Container): mixed $factory
	 */
	public function factory(string $id, \Closure $factory): void
		{
		$this->factories[$id] = $factory;
		$this->shared[$id]    = false;
		}

	/**
	 * Registers an already-built value under an id. Useful for configuration
	 * arrays and for the request-scoped values the kernel binds per request.
	 */
	public function value(string $id, mixed $value): void
		{
		$this->factories[$id]  = static fn (): mixed => $value;
		$this->shared[$id]     = true;
		$this->instances[$id]  = $value;
		}

	public function has(string $id): bool
		{
		return isset($this->factories[$id]);
		}

	/**
	 * Builds (or returns the memoised) service for an id.
	 *
	 * Throws with the resolution chain when the id is unknown or when a cycle
	 * is detected -- "A -> B -> A" rather than a stack-overflow fatal.
	 */
	public function get(string $id): mixed
		{
		if (array_key_exists($id, $this->instances))
			{
			return $this->instances[$id];
			}

		if (!isset($this->factories[$id]))
			{
			throw new \RuntimeException(
				'No service registered for "' . $id . '"' . $this->chainSuffix()
			);
			}

		if (in_array($id, $this->building, true))
			{
			$cycle = implode(' -> ', [...$this->building, $id]);
			throw new \RuntimeException('Dependency cycle: ' . $cycle);
			}

		$this->building[] = $id;

		try
			{
			$value = ($this->factories[$id])($this);
			}
		finally
			{
			array_pop($this->building);
			}

		if ($this->shared[$id])
			{
			$this->instances[$id] = $value;
			}

		return $value;
		}

	/**
	 * The current build chain, for error messages, e.g. " (resolving: Kernel -> Router)".
	 */
	private function chainSuffix(): string
		{
		if ($this->building === [])
			{
			return '';
			}

		return ' (resolving: ' . implode(' -> ', $this->building) . ')';
		}
	}
