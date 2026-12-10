<?php
declare(strict_types=1);

namespace Bfm\Core\Tags;

use Bfm\Core\Http\NotFound;

/**
 * Every kind of thing that can carry tags (C5 Q1 B, decision D4), and how
 * to reach it. The CommentKinds pattern; modules add their own kind the
 * same way in M1.
 *
 *   kind      'item', 'discussion', 'file' (later 'osh_lesson'...): the
 *             word in addresses and in log actions ("item.tags_changed")
 *   noun      for messages
 *   table     the thing's own table; it has id, account_id, project_id,
 *             deleted_at, and UNIQUE (id, project_id)
 *   link      the link table: account_id, tag_id, <column>, project_id,
 *             added_by_id, written_by_id, added_at; PK (<column>, tag_id);
 *             (tag_id, project_id) -> tags (id, project_id) CASCADE;
 *             (<column>, project_id) -> table (id, project_id) CASCADE
 *   column    the link table's column naming the thing (item_id)
 *   view      what someone must hold in the thing's project to see the
 *             thing at all; project.view and tag.view are always added
 *   resolve   fn (int $id): TagThing, made by the thing's own service for
 *             the person making the request; 404 for one they may not see
 *             or one in the bin
 *   project   the thing's own table's project column: project_id for
 *             core's things; a module table names its own (M1 Part 10b
 *             step 20d, finding 2), and its UNIQUE (id, <that column>) is
 *             the key the link points at
 *
 * MODULE KINDS (M1 Part 10b step 20d). A module table that takes tags is a
 * kind `<id>_<table>` here, added by later() as in CommentKinds: the adders
 * run the first time a kind this list does not hold is asked for, or the
 * whole list is wanted. Its table is m_<kind>, its link table m_<kind>_tags
 * (column row_id), made by the site (ModuleTables); its resolve is
 * ModuleThing::tagThing(). A module row never moves to another project
 * (P10b-Q10 A), so carry() never meets one.
 *
 * Names go into SQL as identifiers, so they are checked here and come from
 * code (services.php, a module's manifest), never from a request. resolve
 * is a closure so the registry can be built before the services it points
 * at (ItemService itself holds TagService, for moves).
 *
 * Machinery: never on Deps.
 */
final class TagKinds
	{
	/** @var array<string, array{kind:string, noun:string, table:string, link:string, column:string, view:list<string>, resolve:?\Closure, project:string}> */
	private array $kinds = [];

	/** @var list<\Closure(self):void> run once, the first time a kind not yet held is asked for */
	private array $later = [];

	/**
	 * The core's three kinds (C5 Q1 B). The bin tools and self-tests that
	 * never resolve a thing may leave the closures out; resolve() then
	 * refuses.
	 *
	 * @param (\Closure(int):TagThing)|null $itemThing       ItemService::tagThing
	 * @param (\Closure(int):TagThing)|null $discussionThing DiscussionService::tagThing
	 * @param (\Closure(int):TagThing)|null $fileThing       FileService::tagThing
	 */
	public static function core(?\Closure $itemThing = null, ?\Closure $discussionThing = null, ?\Closure $fileThing = null): self
		{
		$kinds = new self();
		$kinds->add('item', 'item', 'items', 'item_tags', 'item_id', ['item.view'], $itemThing);
		$kinds->add('discussion', 'discussion', 'discussions', 'discussion_tags', 'discussion_id', ['comment.view'], $discussionThing);
		$kinds->add('file', 'file', 'files', 'file_tags', 'file_id', ['file.view'], $fileThing);

		return $kinds;
		}

	/** @param list<string> $view */
	public function add(string $kind, string $noun, string $table, string $link, string $column, array $view, ?\Closure $resolve, string $project = 'project_id'): void
		{
		// A kind fits core's 40-character kind columns; a table or column name
		// may use MySQL's 64, as a module table's link tables do (M1 Part 10b
		// step 20a, finding 4).
		if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $kind) !== 1)
			{
			throw new \InvalidArgumentException("Tag kind \"{$kind}\" is not a plain lower_snake name of at most 40 characters.");
			}

		foreach ([$table, $link, $column, $project] as $ident)
			{
			if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $ident) !== 1)
				{
				throw new \InvalidArgumentException("Tag kind \"{$kind}\": \"{$ident}\" is not a plain lower_snake name.");
				}
			}

		if (isset($this->kinds[$kind]))
			{
			throw new \InvalidArgumentException("Tag kind \"{$kind}\" is registered twice.");
			}

		$this->kinds[$kind] = [
			'kind'    => $kind,
			'noun'    => $noun,
			'table'   => $table,
			'link'    => $link,
			'column'  => $column,
			'view'    => array_values(array_unique(array_merge(['project.view', 'tag.view'], $view))),
			'resolve' => $resolve,
			'project' => $project,
			];
		}

	/**
	 * An adder run once, the first time a kind this list does not hold is
	 * asked for or the whole list is wanted (module kinds, M1 Part 10b step
	 * 20d). It calls add() for each of its kinds.
	 *
	 * @param \Closure(self):void $adder
	 */
	public function later(\Closure $adder): void
		{
		$this->later[] = $adder;
		}

	public function has(string $kind): bool
		{
		if (!isset($this->kinds[$kind]))
			{
			$this->runLater();
			}

		return isset($this->kinds[$kind]);
		}

	/**
	 * @return array{kind:string, noun:string, table:string, link:string, column:string, view:list<string>, resolve:?\Closure, project:string}
	 */
	public function get(string $kind): array
		{
		if (!isset($this->kinds[$kind]))
			{
			$this->runLater();
			}

		return $this->kinds[$kind] ?? throw new \LogicException("No tag kind \"{$kind}\" is registered.");
		}

	/** @return list<string> */
	public function kinds(): array
		{
		$this->runLater();

		return array_keys($this->kinds);
		}

	/** Whether a kind is one of core's three (item, discussion, file), not a module's. */
	public static function isCore(string $kind): bool
		{
		return in_array($kind, ['item', 'discussion', 'file'], true);
		}

	/**
	 * The handle for one thing, as the person making the request sees it.
	 * An unknown kind is a 404, like an unknown id (addresses carry kinds).
	 */
	public function resolve(string $kind, int $id): TagThing
		{
		if (!$this->has($kind))
			{
			throw new NotFound();
			}

		$resolve = $this->kinds[$kind]['resolve'] ?? throw new \LogicException("Tag kind \"{$kind}\" was registered without a resolver.");
		$thing   = $resolve($id);

		if (!$thing instanceof TagThing || $thing->kind !== $kind || $thing->id !== $id)
			{
			throw new \LogicException("The resolver for tag kind \"{$kind}\" returned the wrong thing.");
			}

		return $thing;
		}

	/** Runs the adders waiting in later(), once each. */
	private function runLater(): void
		{
		while ($this->later !== [])
			{
			$adder = array_shift($this->later);
			$adder($this);
			}
		}
	}
