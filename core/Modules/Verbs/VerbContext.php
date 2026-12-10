<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * What the site's words on an action need besides the action itself and its
 * row (M1 Part 12 step 22d), worked out by the page function before the
 * save starts, so nothing inside the save's step reads a sheet or a setting:
 *
 *   actions   every action of the module (SheetActions::plan()): the
 *             choices all_steps_seen reads are named only by the `one_of`
 *             of the actions that write them (ModuleCheck step 9d)
 *   settings  the module's settings in use for this account (a stored
 *             value that passes its rule, else the default), for an
 *             at_least that names one
 *   targets   each module table the words read, as the host reads it for
 *             this reader (ModulePoints::target): its name, the host's
 *             condition (the account, OwnerRule, the bin), its columns
 *   marked    the tables module.json marks "self_reported": true, so the
 *             site's `self_reported` column is there
 */
final class VerbContext
	{
	/**
	 * @param array<string,array<string,mixed>> $actions  action name => its plan
	 * @param array<string,int|string>          $settings setting name => value in use
	 * @param array<string,array{name:string,scope:array{sql:string,params:list<mixed>},columns:array<string,string>,owned:bool}> $targets
	 * @param array<string,bool>                $marked   table => true when module.json marks it
	 */
	public function __construct(
		public readonly array $actions,
		public readonly array $settings,
		public readonly array $targets,
		public readonly array $marked,
	)
		{
		}

	/**
	 * The context for one action: its module's actions, settings and
	 * module.json `tables` (ModulePoints::placed()), and a way to read a
	 * table as the host does. Null when the action says none of the site's
	 * words, so the save takes no context.
	 *
	 * @param array<string,mixed>               $action  the action's plan
	 * @param array<string,array<string,mixed>> $actions every action of the module
	 * @param array<string,int|string>          $settings
	 * @param array<string,mixed>               $tables  module.json's `tables`
	 * @param \Closure(string):array{name:string,scope:array{sql:string,params:list<mixed>},columns:array<string,string>,owned:bool} $target
	 * @throws \RuntimeException from $target: a table that could not be worked out (the caller shows the page's notice)
	 */
	public static function for(array $action, array $actions, array $settings, array $tables, \Closure $target): ?self
		{
		if (!VerbRun::says($action))
			{
			return null;
			}

		$targets = [];

		foreach (VerbRun::tables($action, $actions) as $table)
			{
			$targets[$table] = $target($table);
			}

		$marked = [];

		foreach ($tables as $table => $entry)
			{
			$marked[(string) $table] = is_array($entry) && ($entry['self_reported'] ?? false) === true;
			}

		return new self($actions, $settings, $targets, $marked);
		}

	/** Whether module.json marks $table "self_reported": true. */
	public function marked(string $table): bool
		{
		return $this->marked[$table] ?? false;
		}
	}
