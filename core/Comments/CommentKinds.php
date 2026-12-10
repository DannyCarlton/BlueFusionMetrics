<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

use Bfm\Core\Http\NotFound;

/**
 * Every kind of thing that can be commented on (decision D4), and how to
 * reach it. The pattern C4's files and every module copy:
 *
 *   kind      'item', 'discussion' (later 'file', 'osh_lesson'...): the value
 *             in comments.kind and in the link table's kind column
 *   noun      for messages: "Ben can't see this item"
 *   table     the thing's own table; it has id, account_id, project_id,
 *             deleted_at, comments_closed_at and comments_closed_by_id
 *   link      the link table: account_id, comment_id (PK), kind (CHECK =
 *             this kind), <column>; (comment_id, kind) -> comments (id,
 *             kind) CASCADE; <column> -> table RESTRICT
 *   column    the link table's column naming the thing (item_id)
 *   seen      the "N new" table: account_id, user_id, <column>, seen_at
 *   view      what someone must hold in the thing's project to read its
 *             comments (mentions are refused for anyone without all of
 *             them); project.view and comment.view are always added
 *   opening   [column on table, permission] when the thing has an opening
 *             post that is itself a comment (discussions)
 *   resolve   fn (int $id): CommentThing, made by the thing's own service
 *             for the person making the request; 404 for one they may not
 *             see or one in the bin
 *   touch     optional fn (int $id): void after a new comment (a
 *             discussion's last activity)
 *   project   the thing's own table's project column: project_id for
 *             core's things; a module table names its own (M1 Part 10b
 *             step 20c, finding 2)
 *
 * MODULE KINDS (M1 Part 10b step 20c). A module table that takes comments
 * is a kind `<id>_<table>` here, added by later(): the adders run the first
 * time a kind this list does not hold is asked for, or the whole list is
 * wanted, so a page that only shows an item's thread never reads a module's
 * files. Its table is m_<kind>, its link and "N new" tables m_<kind>_comments
 * and m_<kind>_seen (column row_id), made by the site (ModuleTables); its
 * resolve is ModuleThing::commentThing(); its view adds the row page's
 * permission, so mentions are refused for anyone who could not open the
 * row's page.
 *
 * Names go into SQL as identifiers, so they are checked here and come from
 * code (services.php, a module's manifest), never from a request. resolve
 * and touch are closures so that the registry can be built before the
 * services it points at (DiscussionService itself holds CommentService).
 *
 * Machinery: never on Deps.
 */
final class CommentKinds
	{
	/** @var array<string, array{kind:string, noun:string, table:string, link:string, column:string, seen:string, view:list<string>, opening:?array{0:string,1:string}, resolve:\Closure, touch:?\Closure}> */
	private array $kinds = [];

	/** @var list<\Closure(self):void> run once, the first time a kind not yet held is asked for */
	private array $later = [];

	/**
	 * The core's two kinds (C3), defined once for services.php, the bin
	 * tools and the self-test. Each caller passes closures that reach its
	 * own ItemService and DiscussionService (web or tool).
	 *
	 * @param \Closure(int):CommentThing $itemThing ItemService::commentThing
	 * @param \Closure(int):CommentThing $discussionThing DiscussionService::commentThing
	 * @param \Closure(int):void $touchDiscussion DiscussionStore::touch
	 * @param (\Closure(int):CommentThing)|null $fileThing FileService::commentThing
	 *        (C4 step 13, Q4 B: comments on free-standing files); the bin
	 *        tools and older self-tests leave it out
	 */
	public static function core(\Closure $itemThing, \Closure $discussionThing, \Closure $touchDiscussion, ?\Closure $fileThing = null): self
		{
		$kinds = new self();
		$kinds->add('item', 'item', 'items', 'item_comments', 'item_id', 'item_seen', ['item.view'], $itemThing);
		$kinds->add(
			'discussion', 'discussion', 'discussions', 'discussion_comments', 'discussion_id', 'discussion_seen', [],
			$discussionThing, $touchDiscussion, ['opening_comment_id', 'discussion.start'],
		);

		if ($fileThing !== null)
			{
			$kinds->add('file', 'file', 'files', 'file_comments', 'file_id', 'file_seen', ['file.view'], $fileThing);
			}

		return $kinds;
		}

	/**
	 * @param list<string> $view
	 * @param array{0:string,1:string}|null $opening [column, permission]
	 */
	public function add(
		string $kind,
		string $noun,
		string $table,
		string $link,
		string $column,
		string $seen,
		array $view,
		\Closure $resolve,
		?\Closure $touch = null,
		?array $opening = null,
		string $project = 'project_id',
	): void
		{
		// A kind fits core's 40-character kind columns; a table or column name
		// may use MySQL's 64, as a module table's link tables do (M1 Part 10b
		// step 20a, finding 4).
		if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $kind) !== 1)
			{
			throw new \InvalidArgumentException("Comment kind \"{$kind}\" is not a plain lower_snake name of at most 40 characters."); // word: for developers
			}

		foreach (array_merge([$table, $link, $column, $seen, $project], $opening === null ? [] : [$opening[0]]) as $ident)
			{
			if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $ident) !== 1)
				{
				throw new \InvalidArgumentException("Comment kind \"{$kind}\": \"{$ident}\" is not a plain lower_snake name."); // word: for developers
				}
			}

		if (isset($this->kinds[$kind]))
			{
			throw new \InvalidArgumentException("Comment kind \"{$kind}\" is registered twice."); // word: for developers
			}

		$this->kinds[$kind] = [
			'kind'    => $kind,
			'noun'    => $noun,
			'table'   => $table,
			'link'    => $link,
			'column'  => $column,
			'seen'    => $seen,
			'view'    => array_values(array_unique(array_merge(['project.view', 'comment.view'], $view))),
			'opening' => $opening,
			'resolve' => $resolve,
			'touch'   => $touch,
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
	 * @return array{kind:string, noun:string, table:string, link:string, column:string, seen:string, view:list<string>, opening:?array{0:string,1:string}, resolve:\Closure, touch:?\Closure}
	 */
	public function get(string $kind): array
		{
		if (!isset($this->kinds[$kind]))
			{
			$this->runLater();
			}

		return $this->kinds[$kind] ?? throw new \LogicException("No comment kind \"{$kind}\" is registered."); // word: for developers
		}

	/** @return list<string> */
	public function kinds(): array
		{
		$this->runLater();

		return array_keys($this->kinds);
		}

	/**
	 * The handle for one thing, as the person making the request sees it.
	 * An unknown kind is a 404, like an unknown id (addresses carry kinds).
	 */
	public function resolve(string $kind, int $id): CommentThing
		{
		if (!$this->has($kind))
			{
			throw new NotFound();
			}

		$thing = ($this->kinds[$kind]['resolve'])($id);

		if (!$thing instanceof CommentThing || $thing->kind !== $kind || $thing->id !== $id)
			{
			throw new \LogicException("The resolver for comment kind \"{$kind}\" returned the wrong thing."); // word: for developers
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
