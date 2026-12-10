<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Http\NotFound;

/**
 * Every kind of thing files hang on through a link table (decision D4),
 * and how to reach it. The twin of Comments\CommentKinds; modules add
 * their own in M1.
 *
 *   kind      'item', 'comment' (later 'osh_lesson'...): the value in
 *             files.kind and in the link table's kind column
 *   noun      for messages: "Ben can't see this item"
 *   table     the thing's own table (id, account_id, project_id)
 *   link      the link table: account_id, file_id (PK), kind (CHECK = this
 *             kind), <column>; (file_id, kind) -> files (id, kind) CASCADE;
 *             <column> -> table RESTRICT
 *   column    the link table's column naming the thing (item_id)
 *   view      what someone must hold in the thing's project to see its
 *             files; project.view and file.view are always added
 *   resolve   fn (int $id): FileThing, made by the thing's own service for
 *             the person making the request; 404 for one they may not see
 *             or one in the bin
 *   project   the thing's own table's project column: project_id for
 *             core's things; a module table names its own (M1 Part 10b
 *             step 20c, finding 2)
 *
 * MODULE KINDS (M1 Part 10b step 20c), as CommentKinds': a module table
 * that takes files is a kind `<id>_<table>`, added by later() the first time
 * a kind this list does not hold is asked for or the whole list is wanted.
 * Its link table is m_<kind>_files (column row_id); its resolve is
 * ModuleThing::fileThing(); its view adds the row page's permission.
 *
 * Free-standing files ('project', FileStore::FREE_STANDING) have no link
 * table: their project and folder are their place. FileService handles
 * them itself, so that name cannot be registered here.
 *
 * Names go into SQL as identifiers, so they are checked here and come from
 * code (services.php, a module's manifest), never from a request. resolve
 * is a closure so the registry can be built before the services it points
 * at.
 *
 * Machinery: never on Deps.
 */
final class FileKinds
	{
	/** @var array<string, array{kind:string, noun:string, table:string, link:string, column:string, view:list<string>, resolve:\Closure}> */
	private array $kinds = [];

	/** @var list<\Closure(self):void> run once, the first time a kind not yet held is asked for */
	private array $later = [];

	/**
	 * The core's two linked kinds (C4 section 5), for services.php, the
	 * tools and the self-test. Each caller passes closures that reach its
	 * own ItemService and CommentService (web or tool).
	 *
	 * @param \Closure(int):FileThing $itemThing ItemService::fileThing
	 * @param \Closure(int):FileThing $commentThing CommentService::fileThing
	 */
	public static function core(\Closure $itemThing, \Closure $commentThing): self
		{
		$kinds = new self();
		$kinds->add('item', 'item', 'items', 'item_files', 'item_id', ['item.view'], $itemThing);
		$kinds->add('comment', 'comment', 'comments', 'comment_files', 'comment_id', ['comment.view'], $commentThing);

		return $kinds;
		}

	/**
	 * @param list<string> $view
	 */
	public function add(string $kind, string $noun, string $table, string $link, string $column, array $view, \Closure $resolve,
		string $project = 'project_id'): void
		{
		// A kind fits core's 40-character kind columns; a table or column name
		// may use MySQL's 64, as a module table's link tables do (M1 Part 10b
		// step 20a, finding 4).
		if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $kind) !== 1)
			{
			throw new \InvalidArgumentException("File kind \"{$kind}\" is not a plain lower_snake name of at most 40 characters."); // word: for developers
			}

		foreach ([$table, $link, $column, $project] as $ident)
			{
			if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $ident) !== 1)
				{
				throw new \InvalidArgumentException("File kind \"{$kind}\": \"{$ident}\" is not a plain lower_snake name."); // word: for developers
				}
			}

		if ($kind === FileStore::FREE_STANDING)
			{
			throw new \InvalidArgumentException("File kind \"{$kind}\" is the free-standing kind; it has no link table and is not registered."); // word: for developers
			}

		if (isset($this->kinds[$kind]))
			{
			throw new \InvalidArgumentException("File kind \"{$kind}\" is registered twice."); // word: for developers
			}

		$this->kinds[$kind] = [
			'kind'    => $kind,
			'noun'    => $noun,
			'table'   => $table,
			'link'    => $link,
			'column'  => $column,
			'view'    => array_values(array_unique(array_merge(['project.view', 'file.view'], $view))),
			'resolve' => $resolve,
			'project' => $project,
			];
		}

	/**
	 * An adder run once, the first time a kind this list does not hold is
	 * asked for or the whole list is wanted (module kinds, M1 Part 10b step
	 * 20c). It calls add() for each of its kinds.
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
	 * @return array{kind:string, noun:string, table:string, link:string, column:string, view:list<string>, resolve:\Closure}
	 */
	public function get(string $kind): array
		{
		if (!isset($this->kinds[$kind]))
			{
			$this->runLater();
			}

		return $this->kinds[$kind] ?? throw new \LogicException("No file kind \"{$kind}\" is registered."); // word: for developers
		}

	/** @return list<string> */
	public function kinds(): array
		{
		$this->runLater();

		return array_keys($this->kinds);
		}

	/**
	 * kind => its link table, column and thing table: what
	 * FileStore::linkProblems() checks every file against.
	 *
	 * @return array<string, array{link:string, column:string, table:string, project:string}>
	 */
	public function linkKinds(): array
		{
		$this->runLater();

		$out = [];

		foreach ($this->kinds as $kind => $k)
			{
			$out[$kind] = ['link' => $k['link'], 'column' => $k['column'], 'table' => $k['table'], 'project' => $k['project']];
			}

		return $out;
		}

	/**
	 * The handle for one thing, as the person making the request sees it.
	 * An unknown kind is a 404, like an unknown id (addresses carry kinds).
	 */
	public function resolve(string $kind, int $id): FileThing
		{
		if (!$this->has($kind))
			{
			throw new NotFound();
			}

		$thing = ($this->kinds[$kind]['resolve'])($id);

		if (!$thing instanceof FileThing || $thing->kind !== $kind || $thing->id !== $id)
			{
			throw new \LogicException("The resolver for file kind \"{$kind}\" returned the wrong thing."); // word: for developers
			}

		return $thing;
		}

	/** Runs the later() adders, once each. */
	private function runLater(): void
		{
		while ($this->later !== [])
			{
			$adder = array_shift($this->later);
			$adder($this);
			}
		}
	}
