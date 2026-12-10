<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\OwnPassword;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Settings\LookService;
use Bfm\Core\Settings\ThemeRefused;

/**
 * The Modules page's work (M1-BUILDPLAN.md section 5; M1 Part 5 step 12,
 * with P5-Q2 A, P5-Q4 A, P5-Q5 A and P5-Q6 A). What pages get, through
 * Deps::modules(). Every check is made here, so a page that forgot one still
 * cannot add, accept or switch anything.
 *
 * ---------------------------------------------------------------------------
 * WHO (Q2 A, Q3 A, P5-Q5 A)
 * ---------------------------------------------------------------------------
 * An Owner of the site's first account (the lowest id; on a one-account
 * site, its Owners), logged in as themselves: not while acting for someone.
 * Anyone else gets 404 from every method, the tab is not shown to them, and
 * nobody learns which modules exist. Adding, accepting and updating need
 * the Owner's own password again (OwnPassword: a wrong one counts toward the
 * login lockout). On and Off need only the Owner.
 *
 * ---------------------------------------------------------------------------
 * ADDING OR UPDATING BY UPLOAD (P5-Q2 A)
 * ---------------------------------------------------------------------------
 *   upload()   the zip is checked and unpacked by ModuleZip into
 *              storage/modules-incoming/<token>/<id>/ (outside public/);
 *              nothing on the site changes
 *   review()   ModuleCheck reads the folder: every fault, or what it brings
 *              (tables and columns, settings, the named points it adds to,
 *              its pages, what it needs) and, for an update, what changes
 *   confirm()  with the Owner's password: checked again; the table steps
 *              run first, while the folder on the site still serves (they
 *              only add tables and columns, which the old files ignore);
 *              then the old folder becomes modules/.<id>-previous, the new
 *              one moves in, the row says ready at the new version and the
 *              previous folder is deleted
 *   discard()  the upload is deleted
 *
 * If a table step fails, nothing has moved: the old folder still serves,
 * the upload stays for another try, and the module's row is marked Faulty
 * naming the step and the steps that ran before it. An upload nobody
 * confirms is deleted after 24 hours (ModuleIncomingJob).
 *
 * ---------------------------------------------------------------------------
 * FOLDERS COPIED BY FTP (P5 note 8)
 * ---------------------------------------------------------------------------
 * A folder in modules/ with no row, or whose files changed since its row
 * was written, is checked when the page is shown, and the result kept in
 * storage/cache/modules/<id>.json under the folder's fingerprint, so the
 * sheets are read again only when a file changes. Nothing is written to
 * the database by looking: such a folder is drawn by no page until an
 * Owner accepts it (accept(), with their password), which also makes or
 * updates its tables.
 *
 * ---------------------------------------------------------------------------
 * ADDITIONS NOBODY CAN SEE (section 5's third section; Part 6 step 14)
 * ---------------------------------------------------------------------------
 * overview() also lists, for each module that can draw (ready, files as
 * checked), the named points its plugin.cbs adds to that no template of the
 * active theme fires (TemplatePoints::fired, the template check's reader):
 * an addition that is on and shows nowhere. The points come from the same
 * kept check as an FTP-copied folder's, so the sheets are read again only
 * when a file changes.
 *
 * ---------------------------------------------------------------------------
 * FAULTS WHILE DRAWING (Part 6 step 15; correction 9, P6-Q4 A)
 * ---------------------------------------------------------------------------
 * Each module's line carries what ModuleFaults counted on its row: how many,
 * the latest in plain words, and when the first and the latest happened
 * (UTC, as the site's error log). clearFaults() ("Clear") sets them back to
 * none and is not logged: it changes no module and no account, and the
 * error log keeps every fault. A module that drawing set Faulty (a sheet
 * that stopped reading) offers "Check it again": accept(), which reads every
 * sheet again. Accept and an update clear the count as well (saveRow, when
 * a row becomes ready).
 *
 * The config switch (config.php 'modules' => ['load' => false]) is said at
 * the top of the page (overview()'s `loads`); the page works as ever, so an
 * Owner can fix what made someone turn modules off.
 *
 * ---------------------------------------------------------------------------
 * PERMISSIONS IN NO ROLE (Part 10 step 19c, P10-Q9 A)
 * ---------------------------------------------------------------------------
 * A module's permissions go to no role (B3 Q15 C, LMS L6 C), and in a
 * project even an Owner holds only what their role holds, so a module just
 * switched on can answer 403 to everyone. Each module on for this account
 * whose line reads Ready says how many of its permissions no site or project
 * role of this account holds (`unroled`), and the page links to Roles and
 * Limits. A Limit is not a role: a permission held only by a Limit still
 * reaches nobody. One query for the whole page (heldByRoles).
 *
 * SUGGESTED ROLES (Part 13 step 23e, P13-Q10 A to Q12 A): the same module's
 * line also counts the grants its module.json `roles` suggest that this
 * account's starting roles and Limits do not hold yet (`suggest`,
 * ModuleSuggestedRoles::plan over rolesFor(), two queries for the page),
 * and the page links "Add suggested roles" to the role editor's review
 * page (/admin/roles/suggested/<id>), which asks suggestion() for the
 * module's permissions: the same Owner check, and 404 unless the module is
 * on for this account and Ready. Granting is RoleService's (roles.manage).
 *
 * ---------------------------------------------------------------------------
 * SEARCH (Part 10b step 20b)
 * ---------------------------------------------------------------------------
 * Search stores each searched module row with its `shows`, its `search`
 * columns and its page's permission. An update that changes any of them for
 * a table (or makes a table searched) marks that kind, so every account's
 * search reads its rows again in the background (SearchSweep::markKinds);
 * a table no longer searched has its rows removed (forgetKinds). A new
 * module, and a folder accepted after FTP (whose earlier module.json is
 * gone), mark every kind they have. Search failing to be told is logged and
 * never stops the update: Settings > Search > Rebuild reads everything again.
 *
 * ---------------------------------------------------------------------------
 * PROJECT KINDS (Part 13 step 23b, P13-Q6 A)
 * ---------------------------------------------------------------------------
 * An update, or an accept of files changed by FTP, that takes back a kind
 * (module.json `kinds`) which some project on the site still has is refused,
 * naming the kind and how many projects have it (kindFaults(), from
 * ModuleKinds::inUse): those projects would carry a kind nobody can read, as
 * removal would leave them (Part 17 refuses that too). Not kept with the
 * folder's check, since it changes without the files changing.
 *
 * ---------------------------------------------------------------------------
 * A MODULE'S DATA (Part 17 step 27b; P17-Q4 A, Q5 A, Q6 A, Q7 A)
 * ---------------------------------------------------------------------------
 * dataPlan() says what a module whose tables were made holds for this
 * account (ModuleData::plan), on or off, and this login's download receipt.
 * download() asks the Owner's own password again, since the zip holds every
 * row, an owned table's included, which an Owner without the table's "see
 * all" reads on no page; it hands the page a writer that streams the zip to
 * the browser (nothing is kept on the server) and, only once the last byte
 * is out, writes the receipt (module_data_downloads, migration 0021) and
 * one Site-log line, module.data_downloaded. "Delete its data" (step 27c)
 * is refused without a fresh receipt of this Owner's, in this login.
 *
 * ---------------------------------------------------------------------------
 * DELETE ITS DATA (Part 17 step 27c; P17-Q1 A, Q2 A, Q3 A, Q5 A, Q7 A)
 * ---------------------------------------------------------------------------
 * deletePlan() says what would go (dataPlan()'s counts, the projects that
 * become plain, the log lines blanked, search entries and notifications) and
 * why it cannot run now. deleteData() runs it, refused while the module is on
 * here, without a receipt of this Owner's in this login under an hour old
 * (Q5 A), unless its name is typed exactly, and without the Owner's own
 * password; then, under the site's module lock, ModuleDataDeleter works until
 * done or DELETE_SECONDS pass (Q7 A). A run cut off leaves the module
 * Deleting: it cannot be switched on, its line says so, and deleteData()
 * carries on with only the Owner's password ("Finish deleting": the download
 * and the typed name were asked when it started, and what is left is a part
 * of what that download holds).
 *
 * ---------------------------------------------------------------------------
 * REMOVE FROM THE SITE (Part 17 step 27d; P17-Q3 A, Q8 A)
 * ---------------------------------------------------------------------------
 * removePlan() says what removal would drop and delete, and why it cannot run
 * now (ModuleRemover::plan: on in any account, a delete cut off, a row in any
 * account, a project of its kinds, another module that needs it). remove()
 * asks the Owner's own password, then, under the site's module lock, runs
 * ModuleRemover. Offered on every module line whose row is not removed. A
 * removal cut off part way leaves the row Faulty with ModuleRemover::REMOVING:
 * nothing but "Remove from the site" is offered for it (no Accept, which
 * would find its tables recorded and gone). A removed module whose folder the
 * site did not delete reads "Removed; its folder is still on the server"
 * with the path, and an upload of the same id is refused until that folder
 * is deleted by hand or accepted (P17-Q8 A: the site never deletes files it
 * did not put there).
 *
 * ---------------------------------------------------------------------------
 * BUNDLES (Part 17 step 27e; P17-Q9 A to Q12 A)
 * ---------------------------------------------------------------------------
 * A bundle is one zip: bundle.json and modules/<id>/ (ModuleZip::
 * unpackBundle, ModuleBundle). bundleUpload() unpacks it beside the uploads;
 * bundleReview() says, for this account, what each module would be (added,
 * updated, or the site's own copy kept when it is the same or newer), each
 * checked as an upload is, and every setting, word and suggested grant it
 * would change, with "replaces your value" where the account set its own;
 * bundleApply(), with the Owner's own password and the ticks, adds and
 * updates the modules in the order their needs set (a failure stops before
 * anything is switched on, naming the step), switches them on here, then
 * makes the ticked changes, each logged as its own tab logs it. No theme
 * carried (Q9 A), no "remove bundle" (M1 Q12 A). Starting content came with
 * M2 Part 9. The theme a bundle names (M3 Part 8b, Q15 A): when it is
 * installed here and passes the Look tab's checks, the review offers "Use the
 * <title> look" as one more tick box (unticked when this account's Owner
 * already chose another theme), and the apply chooses it as the Look tab
 * would; when it is not installed, the review says so.
 *
 * ---------------------------------------------------------------------------
 * ONE AT A TIME
 * ---------------------------------------------------------------------------
 * Every change takes a named database lock (this database's name in it, so
 * installtest and the main site on one server do not block each other).
 * A second change while one runs is refused, not queued.
 */
final class ModuleAdminService
	{
	/** Hours an unconfirmed upload is kept (P5-Q2 A). */
	public const INCOMING_HOURS = 24;

	/**
	 * The most seconds one "Delete its data" request works before it stops and
	 * offers "Finish deleting" (P17-Q7 A): well inside a shared host's 30 to 60.
	 * Less when PHP's own limit is lower (half of it, at least 5).
	 */
	public const DELETE_SECONDS = 20;

	private const TOKEN = '/\A[0-9a-f]{32}\z/';

	/** A bundle's theme tick box: this and the theme's folder name (M3 Part 8b). */
	public const THEME_KEY = 'theme:';

	/**
	 * 2: the kept check holds the points plugin.cbs adds to (Part 6 step 14).
	 * 3: what a table takes, and the site's `+added` step (Part 10b step 20a).
	 * 4: reactions, clean-ups and `with` (engine 1.3.0; Part 11 step 21c).
	 * 5: module.json's `kinds` read, no longer refused (Part 13 step 23b).
	 * 6: a page's `kinds` and `tab`, ModuleCheck's after_remove and row-page
	 *    rules for them, and the review line saying both (Part 13 step 23c).
	 * 7: a permission's `roles` read, no longer refused (Part 13 step 23e).
	 * 8: a kind's `words` read, no longer refused; a table's `label` and
	 *    `plural`, required where its rows are met by name (Part 14 step 24c).
	 * 9: engine 1.5.0; step 9e, behavior verbs on a module's pages and a form
	 *    beside its {data} row (Part 15 step 25d).
	 * 10: a table's `second_page` and a page's `link` read, no longer refused;
	 *    step 9h holds them to the pages (M2 Part 3 step 3g).
	 * 11: a table's `names` read, no longer refused; step 9i holds it to
	 *    install.cbs (M2 Part 3 step 3i).
	 */
	private const CHECK_VERSION = 11;

	private ?bool $may = null;

	/** @var array{settings:list<string>,lines:list<string>}|null */
	private ?array $words = null;

	/** @var array<string,true>|null every permission a site or project role of this account holds */
	private ?array $held = null;

	/** @var array<int,array<string,mixed>>|null this account's roles and Limits, for suggested roles (step 23e) */
	private ?array $planRoles = null;

	/**
	 * @param \Closure():\PDO $db
	 * @param \Closure():int  $firstAccount the site's first account (the lowest id): whose Owners may
	 *                                     use the page. A closure so the self-test can name its own.
	 * @param (\Closure():list<string>)|null $firedPoints the named points the active theme's templates
	 *                                     fire (Part 6 step 14); null: "Additions nobody can see" is empty
	 * @param (\Closure(list<string>, list<string>):void)|null $searchMarks search kinds to read again and
	 *                                     kinds no longer searched (Part 10b step 20b; SearchSweep); null: none
	 * @param (\Closure(string):array<string,int>)|null $kindsInUse a module's project kinds that projects on the
	 *                                     site have, with how many (Part 13 step 23b; ModuleKinds::inUse); null: none
	 * @param (\Closure():ModuleData)|null $data what a module holds for this account, and its download (Part 17
	 *                                     step 27b); null: dataPlan() and download() answer 404
	 * @param (\Closure():ModuleDataDeleter)|null $deleter "Delete its data" (Part 17 step 27c); null: deletePlan()
	 *                                     and deleteData() answer 404, and no module reads as Deleting
	 * @param (\Closure():ModuleRemover)|null $remover "Remove from the site" (Part 17 step 27d); null: removePlan()
	 *                                     and remove() answer 404
	 * @param (\Closure():ModuleBackups)|null $backups the backups removal keeps (Part 17 step 27d2); null: removal
	 *                                     keeps none, and the Removed modules list is empty
	 * @param (\Closure():string)|null $activeTheme the theme this site uses (ThemeResolver), for a bundle's review
	 *                                     (Part 17 step 27e, P17-Q9 A); null: not known, and the review says so
	 * @param (\Closure():LookService)|null $look the Look tab's service (M3 Part 8b): what the review says of the
	 *                                     bundle's theme, and choosing it on the apply; null: named only, never offered
	 */
	public function __construct(
		private readonly ModuleRegistry $registry,
		private readonly \Closure $db,
		private readonly TenantContext $tenant,
		private readonly Permissions $permissions,
		private readonly PermissionEngine $engine,
		private readonly SessionContext $session,
		private readonly LoginThrottle $throttle,
		private readonly CredentialStore $users,
		private readonly ActivityLog $log,
		private readonly Logger $logger,
		private readonly Platform $platform,
		private readonly string $basePath,
		private readonly string $coreVersion,
		private readonly \Closure $firstAccount,
		private readonly ?\Closure $firedPoints = null,
		private readonly ?\Closure $searchMarks = null,
		private readonly ?\Closure $kindsInUse = null,
		private readonly ?\Closure $data = null,
		private readonly ?\Closure $deleter = null,
		private readonly ?\Closure $remover = null,
		private readonly ?\Closure $backups = null,
		private readonly ?\Closure $activeTheme = null,
		// M2 Part 9 step 9b: what makes a bundle's starting content (fn (): BundleContentWriter).
		private readonly ?\Closure $content = null,
		// M3 Part 8b: the Look tab's service (fn (): LookService), for the bundle's theme.
		private readonly ?\Closure $look = null,
	)
		{
		}

	// ================================================================= who

	/** Whether the person making the request may use the Modules page (for the tab, too). */
	public function mayUse(): bool
		{
		if ($this->may !== null)
			{
			return $this->may;
			}

		if (!$this->tenant->isBound() || !$this->session->isResolved() || $this->session->user() === null
			|| $this->permissions->actingFor() !== null)
			{
			return $this->may = false;
			}

		$me = (int) $this->session->user()->id;

		if (!(bool) ($this->engine->facts($me)['owner'] ?? false))
			{
			return $this->may = false;
			}

		return $this->may = (int) ($this->firstAccount)() === $this->tenant->accountId();
		}

	// ================================================================ list

	/**
	 * One row per module the site knows (a folder, a row, or both), by id;
	 * and "Additions nobody can see" (see the header): for each module that
	 * can draw, its name and the points it adds to that the active theme
	 * never fires.
	 *
	 * @return array{core:string, loads:bool, rows:list<array<string,mixed>>, unseen:list<array{id:string,name:string,points:list<string>}>}
	 */
	public function overview(): array
		{
		$this->authorize();

		$rows     = $this->rows();
		$folders  = $this->registry->folders();
		$on       = $this->onHere();
		$deleting = $this->deleter === null ? [] : ($this->deleter)()->deletingHere();
		$ids      = array_values(array_unique(array_merge(array_keys($rows), $folders)));
		sort($ids, SORT_STRING);

		$out = [];

		foreach ($ids as $id)
			{
			if (($rows[$id]['state'] ?? '') === 'removed' && !in_array($id, $folders, true))
				{
				continue;
				}

			$line = $this->describe((string) $id, $rows[$id] ?? null, in_array($id, $folders, true), $rows, $on);

			// Part 17 step 27b: "Download its data", for a module whose tables were made.
			$line['data'] = isset($rows[$id]) && $rows[$id]['state'] !== 'removed' && $rows[$id]['tables_at'] !== null
				&& $this->data !== null;

			// Part 17 step 27c (P17-Q7 A): a delete cut off part way; such a
			// module cannot be switched on until it is finished. "Delete its
			// data" is offered for one that holds data here and is off.
			$line['deleting'] = isset($deleting[$id]);
			$line['delete']   = $line['data'] && $this->deleter !== null && !$line['on'];

			if ($line['deleting'])
				{
				$line['switch'] = false;
				}

			// Part 17 step 27d: "Remove from the site", for every module the site
			// has a row for that is not removed; its page says why it cannot run.
			$line['remove'] = isset($rows[$id]) && $rows[$id]['state'] !== 'removed' && $this->remover !== null;

			$out[] = $line;
			}

		return ['core' => $this->coreVersion, 'loads' => $this->registry->loads(), 'rows' => $out,
			'unseen' => $this->unseen($out, $rows),
			// Part 17 step 27d2 (P17-Q14 A): "Removed modules", newest first.
			'removed' => $this->backups === null ? [] : ($this->backups)()->all()];
		}

	/**
	 * One module's id, name and module.json permissions (with their `roles`),
	 * for the review page of its suggested roles (Part 13 step 23e, P13-Q12
	 * A). The Modules page's own check, and only for a module on for this
	 * account and Ready, as the page's button.
	 *
	 * @return array{id:string,name:string,permissions:array<string,array<string,mixed>>}
	 * @throws NotFound for anyone else, an unknown id, or a module not on here and Ready
	 */
	public function suggestion(string $id): array
		{
		$this->authorize();

		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1 || !in_array($id, $this->registry->folders(), true))
			{
			throw new NotFound();
			}

		$rows = $this->rows();
		$item = $this->describe($id, $rows[$id] ?? null, true, $rows, $this->onHere());

		if (!$item['on'] || $item['state'] !== 'ready')
			{
			throw new NotFound();
			}

		$manifest = $this->registry->read($id)['manifest'];

		if ($manifest === null)
			{
			throw new NotFound();
			}

		return ['id' => $id, 'name' => (string) $manifest['name'], 'permissions' => (array) $manifest['permissions']];
		}

	/**
	 * A module's count of faults while drawing, its text and times, back to
	 * none ("Clear"; P6-Q4 A). Not logged (see the header).
	 *
	 * @return bool false when there was nothing to clear
	 * @throws NotFound for a module the site has no row for
	 */
	public function clearFaults(string $id): bool
		{
		$this->authorize();

		if (!isset($this->rows()[$id]))
			{
			throw new NotFound();
			}

		return ModuleFaults::clear($this->pdo(), $id);
		}

	// ======================================================== its data

	/**
	 * What a module holds for this account, for its download page (see the
	 * header): its name and version, whether it is on here, ModuleData::plan(),
	 * and this login's receipt, if any, with `fresh` true while it is under an
	 * hour old.
	 *
	 * @return array{id:string,name:string,version:string,on:bool,plan:array<string,mixed>,receipt:?array{made_at:string,row_count:int,file_count:int,zip_bytes:int,fresh:bool}}
	 * @throws NotFound for anyone else, an unknown id, or a module whose tables were never made
	 */
	public function dataPlan(string $id): array
		{
		$this->authorize();

		[$row, $name] = $this->dataModule($id);

		return ['id' => $id, 'name' => $name, 'version' => (string) $row['version'], 'on' => isset($this->onHere()[$id]),
			'plan' => $this->data()->plan($id), 'receipt' => $this->receipt($id)];
		}

	/**
	 * The download, after the Owner's own password (see the header): the
	 * zip's file name and the writer the page streams it with. The writer
	 * writes the zip to the stream it is given; then, only when the browser
	 * is still there, the receipt and the Site-log line.
	 *
	 * @return array{filename:string,write:\Closure(resource):void}
	 * @throws NotFound as dataPlan()
	 * @throws ModuleRefused a wrong password, or more than one download can carry
	 */
	public function download(string $id, string $password, ?string $clientIp): array
		{
		$this->authorize();

		[$row, $name, $manifest] = $this->dataModule($id);

		$this->password($password, $clientIp);

		$plan = $this->data()->plan($id);

		if ($plan['fault'] !== null)
			{
			throw ModuleRefused::one($plan['fault']);
			}

		$pdo     = $this->pdo();
		$account = $this->tenant->accountId();
		$me      = (int) $this->session->user()->id;
		$login   = $this->session->record()?->id ?? throw new NotFound();
		$made    = time();

		$s = $pdo->prepare('SELECT `name` FROM `accounts` WHERE `id` = :a');
		$s->execute(['a' => $account]);
		$accountName = (string) $s->fetchColumn();

		$s = $pdo->prepare('SELECT `display_name` FROM `users` WHERE `id` = :u AND `account_id` = :a');
		$s->execute(['u' => $me, 'a' => $account]);
		$by = (string) $s->fetchColumn();

		$about = ['name' => $name, 'version' => (string) $row['version'], 'account' => $accountName, 'by' => $by, 'made' => $made,
			'settings' => is_array($manifest['settings'] ?? null) ? $manifest['settings'] : null];

		$write = function ($out) use ($id, $name, $about, $account, $me, $login, $pdo): void
			{
			$zip  = new \Bfm\Core\Files\ZipWriter($out);
			$done = $this->data()->write($id, $about, $zip);
			$zip->finish();
			@fflush($out);

			// A browser that went away part way: no receipt (ignore_user_abort is
			// off, so PHP usually stops before here; this covers it when not).
			if (connection_aborted() === 1)
				{
				return;
				}

			$pdo->prepare(
				'INSERT INTO `module_data_downloads` (`account_id`, `module_id`, `user_id`, `session_id`, `made_at`, `row_count`,'
				. ' `file_count`, `zip_bytes`) VALUES (:a, :m, :u, :s, NOW(), :r, :f, :b) ON DUPLICATE KEY UPDATE `user_id` = VALUES(`user_id`),'
				. ' `made_at` = VALUES(`made_at`), `row_count` = VALUES(`row_count`), `file_count` = VALUES(`file_count`),'
				. ' `zip_bytes` = VALUES(`zip_bytes`)'
			)->execute(['a' => $account, 'm' => $id, 'u' => $me, 's' => $login, 'r' => $done['rows'], 'f' => $done['files'],
				'b' => $zip->written()]);

			$this->log->record('module.data_downloaded', 'module', null, null, ['module' => $id, 'rows' => $done['rows'],
				'comments' => $done['comments'], 'files' => $done['files'], 'missing' => $done['missing'], 'bytes' => $zip->written()], $name);
			};

		return ['filename' => $id . '-data-' . gmdate('Ymd-His', $made) . '.zip', 'write' => $write];
		}

	/**
	 * What "Delete its data" would remove, for its confirm page (see the
	 * header): dataPlan(), plus `deleting` (a delete cut off part way: when it
	 * started and its progress, or null), `reaches` (the projects that become
	 * plain, by name, and the log lines, search entries and notifications
	 * about its rows) and `refused` (why it cannot run now: list, [] when it
	 * can; the typed name and the password are asked on the post).
	 *
	 * @return array<string,mixed>
	 * @throws NotFound as dataPlan(), and on a site built without the deleter
	 */
	public function deletePlan(string $id): array
		{
		$out      = $this->dataPlan($id);
		$deleter  = $this->deleter();
		$deleting = $deleter->underWay($id);

		$out['deleting'] = $deleting;
		$out['reaches']  = $deleter->reaches($id);
		$out['refused']  = $this->deleteRefusals($id, $out['on'], $out['receipt'], $deleting);

		return $out;
		}

	/**
	 * "Delete its data", or "Finish deleting" one cut off part way (see the
	 * header). Done: true once everything is gone; false when the time ran out
	 * first (the module stays Deleting; call again to carry on).
	 *
	 * @return array{done:bool,name:string}
	 * @throws NotFound as deletePlan()
	 * @throws ModuleRefused on here, no fresh download, the name not typed (field confirm_name), a wrong password
	 *         (field password), or another change to the site's modules running
	 */
	public function deleteData(string $id, string $typedName, string $password, ?string $clientIp): array
		{
		$this->authorize();

		[, $name] = $this->dataModule($id);
		$deleter  = $this->deleter();

		$this->password($password, $clientIp);

		return $this->locked(function () use ($id, $name, $typedName, $deleter): array
			{
			$deleting = $deleter->underWay($id);
			$refused  = $this->deleteRefusals($id, isset($this->onHere()[$id]), $this->receipt($id), $deleting);

			if ($refused !== [])
				{
				throw new ModuleRefused($refused);
				}

			if ($deleting === null && trim($typedName) !== $name)
				{
				throw ModuleRefused::one('Type the module\'s name exactly, ' . $name . ', to confirm.', 'confirm_name');
				}

			$done = $deleter->run($id, $name, (int) $this->session->user()->id, microtime(true) + self::deleteSeconds());

			return ['done' => $done['done'], 'name' => $name];
			});
		}

	// ===================================================== remove from the site

	/**
	 * What "Remove from the site" would do, for its confirm page (see the
	 * header): the module's id, name, version and state, `cutOff` (a removal
	 * stopped part way), and ModuleRemover::plan() (its refusals, tables,
	 * settings and grants in every account, and whether the site deletes its
	 * folder).
	 *
	 * @return array{id:string,name:string,version:string,state:string,cutOff:bool,plan:array<string,mixed>}
	 * @throws NotFound for anyone else, an unknown or removed module, or a site built without the remover
	 */
	public function removePlan(string $id): array
		{
		$this->authorize();

		[$row, $name] = $this->removeModule($id);

		return ['id' => $id, 'name' => $name, 'version' => (string) $row['version'], 'state' => (string) $row['state'],
			'cutOff' => str_starts_with((string) $row['faults'], ModuleRemover::REMOVING), 'plan' => $this->remover()->plan($id, $row)];
		}

	/**
	 * "Remove from the site", after the Owner's own password, under the site's
	 * module lock (see the header).
	 *
	 * @return array{name:string,folder:string,path:string,why:?string,tables:int}
	 * @throws NotFound as removePlan()
	 * @throws ModuleRefused a wrong password (field password), a refusal of ModuleRemover::plan(), a table that could
	 *         not be dropped, or another change to the site's modules running
	 */
	public function remove(string $id, string $password, ?string $clientIp): array
		{
		$this->authorize();

		[, $name] = $this->removeModule($id);
		$remover  = $this->remover();

		$this->password($password, $clientIp);

		return $this->locked(function () use ($id, $name, $remover): array
			{
			$row = $this->rows()[$id] ?? null;

			if ($row === null || $row['state'] === 'removed')
				{
				throw new NotFound();
				}

			// Part 17 step 27d2 (P17-Q13 A): the backup, written only once nothing
			// refuses and before anything is removed; finished once run() is done.
			// A run cut off part way leaves it `writing`, and the next removal of
			// the module takes it up again (ModuleBackups::write()).
			$backup = null;

			if ($this->backups !== null)
				{
				$refused = $remover->plan($id, $row)['refused'];

				if ($refused !== [])
					{
					throw new ModuleRefused($refused);
					}

				$me     = $this->session->user();
				$backup = ($this->backups)()->write($id, $row, $name, (int) $me?->id, (string) ($me?->displayName ?? $me?->loginName ?? ''));
				}

			$done = $remover->run($id, $row, $name) + ['name' => $name, 'backup' => $backup];

			if ($backup !== null)
				{
				($this->backups)()->finish($backup);
				}

			return $done;
			});
		}

	/**
	 * A module the site has a row for, not removed: its row and its name
	 * (module.json's when it reads, else its id). 404 otherwise.
	 *
	 * @return array{0:array<string,mixed>,1:string}
	 */
	private function removeModule(string $id): array
		{
		if ($this->remover === null || preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			throw new NotFound();
			}

		$row = $this->rows()[$id] ?? null;

		if ($row === null || $row['state'] === 'removed')
			{
			throw new NotFound();
			}

		$manifest = in_array($id, $this->registry->folders(), true) ? $this->registry->read($id)['manifest'] : null;

		return [$row, (string) ($manifest['name'] ?? $id)];
		}

	/** The remover, or 404 when the site was built without it. */
	private function remover(): ModuleRemover
		{
		return $this->remover !== null ? ($this->remover)() : throw new NotFound();
		}

	/**
	 * Why an upload of $id cannot be added while a removed module's folder is
	 * still in modules/ (P17-Q8 A: the update path would delete it, and the
	 * site never deletes files it did not put there). [] otherwise.
	 *
	 * @param array<string,mixed>|null $row
	 * @return list<string>
	 */
	private function removedFolderFaults(string $id, ?array $row): array
		{
		if ($row === null || $row['state'] !== 'removed' || !is_dir($this->registry->dir($id)))
			{
			return [];
			}

		return ['`' . $id . '` was removed from the site, and its old folder is still at ' . $this->registry->dir($id) . '. Delete' // word: the module's folder on the server
			. ' that folder by hand first, or add the module back from it with "Accept it" on the Modules page.']; // word: the module's folder on the server
		}

	/**
	 * Why "Delete its data" cannot run now (P17-Q5 A; see the header): on
	 * here, or, for a delete not yet under way, no receipt of this Owner's in
	 * this login under an hour old. [] when it can.
	 *
	 * @param array<string,mixed>|null $receipt  receipt()
	 * @param array<string,mixed>|null $deleting ModuleDataDeleter::underWay()
	 * @return list<string>
	 */
	private function deleteRefusals(string $id, bool $on, ?array $receipt, ?array $deleting): array
		{
		if ($on)
			{
			return ['`' . $id . '` is on for this site. Switch it off first: its data can be deleted only while nothing draws or saves it.'];
			}

		if ($deleting !== null)
			{
			return [];
			}

		if ($receipt === null)
			{
			return ['Download its data first, in this login: deleting it needs a copy made within the hour.'];
			}

		if (!$receipt['fresh'])
			{
			return ['Your download was made at ' . $receipt['made_at'] . ' UTC, more than an hour ago. Download its data again first.'];
			}

		return [];
		}

	/** The deleter, or 404 when the site was built without it. */
	private function deleter(): ModuleDataDeleter
		{
		return $this->deleter !== null ? ($this->deleter)() : throw new NotFound();
		}

	/** DELETE_SECONDS, or less when PHP's own limit is lower (see the constant). */
	private static function deleteSeconds(): int
		{
		$limit = (int) ini_get('max_execution_time');

		return $limit > 0 ? max(5, min(self::DELETE_SECONDS, intdiv($limit, 2))) : self::DELETE_SECONDS;
		}

	/**
	 * For each module that can draw, the points it adds to that no template
	 * of the active theme fires. [] without the theme's list.
	 *
	 * @param list<array<string,mixed>>          $out  overview()'s rows
	 * @param array<string,array<string,mixed>> $rows the modules rows
	 * @return list<array{id:string,name:string,points:list<string>}>
	 */
	private function unseen(array $out, array $rows): array
		{
		if ($this->firedPoints === null)
			{
			return [];
			}

		$fired  = ($this->firedPoints)();
		$unseen = [];

		foreach ($out as $item)
			{
			// Ready (or ready and waiting for a module it needs): files as checked.
			if ($item['state'] !== 'ready' && !($item['state'] === 'needs' && ($rows[$item['id']]['state'] ?? '') === 'ready'))
				{
				continue;
				}

			$fingerprint = ModuleFolder::walk($this->registry->dir($item['id']))['fingerprint'];

			if ($fingerprint === null)
				{
				continue;
				}

			$missing = array_values(array_diff($this->cachedCheck($item['id'], $fingerprint, $rows)['points'] ?? [], $fired));

			if ($missing !== [])
				{
				$unseen[] = ['id' => $item['id'], 'name' => (string) $item['name'], 'points' => $missing];
				}
			}

		return $unseen;
		}

	// ===================================================== removed modules

	/**
	 * What restoring a backup would put back, and why it cannot run now
	 * (Part 17 step 27d2, P17-Q13 A): the backup's module, `faults` (refused
	 * while a module of that id is on the site, or its folder is in modules/, // word: the module's folder on the server
	 * or the backup holds no files, or the files fail the upload check), and // word: the module's files in the backup
	 * each setting value, role grant and word with `ok` and, when it cannot go
	 * back, `why`.
	 *
	 * @return array{backup:string,id:string,name:string,version:string,state:string,removedAt:?string,by:string,faults:list<string>,
	 *               settings:list<array<string,mixed>>,grants:list<array<string,mixed>>,words:list<array<string,mixed>>,bytes:int}
	 * @throws NotFound for anyone else, a name that is not a backup, or a site built without backups
	 */
	public function restorePlan(string $backup): array
		{
		$this->authorize();

		[$about, $b] = $this->backup($backup);
		$id          = (string) $about['id'];
		$rows        = $this->rows();
		$row         = $rows[$id] ?? null;
		$faults      = [];
		$manifest    = null;

		if ($row !== null && $row['state'] !== 'removed')
			{
			$faults[] = $about['state'] !== 'done'
				? 'Removing `' . $id . '` from the site has not finished, so this backup is not whole yet. Finish removing it first:'
					. ' "Remove from the site" on its line.'
				: '`' . $id . '` is on the site, so it cannot be restored from a backup. Remove it from the site first, or keep'
					. ' the one that is there.';
			}

		if (is_dir($this->registry->dir($id)) || is_link($this->registry->dir($id)))
			{
			$faults[] = 'A folder for `' . $id . '` is in modules/ (' . $this->registry->dir($id) . '). Delete it by hand, or' // word: the module's folder on the server
				. ' accept it on the Modules page, before restoring.';
			}

		$files = $b->filesDir($backup);

		if ($files === null)
			{
			$faults[] = 'This backup holds no files of the module (it had no folder on the server when it was removed), so there' // word: the module's files and folder on the server
				. ' is nothing to add back. Upload the module instead.';
			}
		elseif ($faults === [])
			{
			// The same checks as an upload (Q13 A): a backup today's site would
			// refuse is refused, with the reasons.
			$check = $this->checkFolder($files, $id, $rows, null);
			array_push($check['faults'], ...$this->kindFaults($id, $check));
			array_push($faults, ...$check['faults'], ...$check['needs']);
			$manifest = $check['manifest'];

			if ($manifest === null && $faults === [])
				{
				$faults[] = 'Its module.json does not read.';
				}
			}

		[$settings, $grants, $words] = $this->putBackPlan($about, $manifest);

		return [
			'backup'    => $backup,
			'id'        => $id,
			'name'      => (string) $about['name'],
			'version'   => (string) $about['version'],
			'state'     => (string) $about['state'],
			'removedAt' => $about['removed_at'] ?? null,
			'by'        => (string) ($about['by']['label'] ?? ''),
			'faults'    => $faults,
			'settings'  => $settings,
			'grants'    => $grants,
			'words'     => $words,
			'bytes'     => (int) (array_column($b->all(), 'bytes', 'backup')[$backup] ?? 0),
			];
		}

	/**
	 * Restore a backup (P17-Q13 A): with the Owner's own password, under the
	 * site's module lock, checked again; its files added back as an upload is // word: the module's files in the backup
	 * (the table steps first, then the folder moved into modules/), the row // word: the module's folder on the server
	 * ready and off in every account; then each setting value, grant and word
	 * that can go back, never over one set since. Logged module.restored. The
	 * backup stays until it is deleted.
	 *
	 * @return array{id:string,version:string,notice:?string,settings:int,grants:int,words:int,skipped:int}
	 * @throws NotFound as restorePlan()
	 * @throws ModuleRefused a wrong password (field password), a refusal of restorePlan(), or a step that failed
	 */
	public function restore(string $backup, string $password, ?string $clientIp): array
		{
		$this->authorize();
		$this->backup($backup);
		$this->password($password, $clientIp);

		return $this->locked(function () use ($backup): array
			{
			$plan = $this->restorePlan($backup);

			if ($plan['faults'] !== [])
				{
				throw new ModuleRefused($plan['faults']);
				}

			[, $b] = $this->backup($backup);
			$id    = $plan['id'];
			$token = bin2hex(random_bytes(16));
			$dir   = $this->incomingDir() . DIRECTORY_SEPARATOR . $token . DIRECTORY_SEPARATOR . $id;

			// A copy to move in: the backup keeps its own.
			if (!ModuleBackups::copyTree((string) $b->filesDir($backup), $dir))
				{
				self::rmTree(dirname($dir));

				throw ModuleRefused::one('The site cannot write to storage/modules-incoming/, so it cannot restore the module.');
				}

			$rows    = $this->rows();
			$row     = $rows[$id] ?? null;
			$check   = $this->checkFolder($dir, $id, $rows, null);
			$version = (string) ($check['manifest']['version'] ?? '');

			array_push($check['faults'], ...$this->kindFaults($id, $check));

			try
				{
				self::refuseIf($check);
				$ran = ModuleTables::run($this->pdo(), $id, $check['sql'], $check['pending'], $this->marks($check));
				}
			catch (ModuleRefused $e)
				{
				self::rmTree(dirname($dir));

				throw $e;
				}

			if (!@rename($dir, $this->registry->dir($id)))
				{
				self::rmTree(dirname($dir));
				$why = 'The module\'s tables are made again, but its files could not be moved into modules/' . $id . '/. Close' // word: the module's files on the server
					. ' anything that has a file in that folder open and restore it again.'; // word: the module's files on the server
				$this->saveRow($id, $version, 'faulty', [$why], null, false, true);

				throw ModuleRefused::one($why);
				}

			self::rmTree($this->incomingDir() . DIRECTORY_SEPARATOR . $token);

			$this->saveRow($id, $version, 'ready', null, ModuleFolder::walk($this->registry->dir($id))['fingerprint'], true, true);

			$notice = $this->copyAssets($id);
			$put    = $this->putBack($plan);

			$this->log->record('module.restored', 'module', null, null, [
				'module'   => $id,
				'version'  => $version,
				'backup'   => $backup,
				'from'     => $row['version'] ?? null,
				'tables'   => $ran,
				'settings' => $put['settings'],
				'grants'   => $put['grants'],
				'words'    => $put['words'],
				'skipped'  => $put['skipped'],
				], (string) ($check['manifest']['name'] ?? $id));

			$this->markSearch($id, null, $check['manifest']);

			return ['id' => $id, 'version' => $version, 'notice' => $notice] + $put;
			});
		}

	/**
	 * A backup as one zip, streamed to the browser, after the Owner's own
	 * password (P17-Q14 A): backup.json and its files. Logged // word: the module's files in the backup
	 * module.backup_downloaded once the last byte is out.
	 *
	 * @return array{write:\Closure():void,filename:string}
	 * @throws NotFound as restorePlan()
	 * @throws ModuleRefused a wrong password (field password)
	 */
	public function backupDownload(string $backup, string $password, ?string $clientIp): array
		{
		$this->authorize();

		[$about, $b] = $this->backup($backup);
		$this->password($password, $clientIp);

		$write = function () use ($b, $backup, $about): void
			{
			$out = fopen('php://output', 'wb');
			$zip = new \Bfm\Core\Files\ZipWriter($out);
			$n   = $b->zip($backup, $zip);

			$this->log->record('module.backup_downloaded', 'module', null, null,
				['module' => (string) $about['id'], 'backup' => $backup, 'files' => $n['files'], 'bytes' => $zip->written()],
				(string) $about['name']);
			};

		return ['write' => $write, 'filename' => $backup . '.zip'];
		}

	/**
	 * A backup, deleted for good, after the Owner's own password (P17-Q14 A).
	 * Logged module.backup_deleted.
	 *
	 * @throws NotFound as restorePlan()
	 * @throws ModuleRefused a wrong password (field password), or a backup the site could not delete
	 */
	public function backupDelete(string $backup, string $password, ?string $clientIp): void
		{
		$this->authorize();
		$this->backup($backup);
		$this->password($password, $clientIp);

		$this->locked(function () use ($backup): void
			{
			[$about, $b] = $this->backup($backup);

			if (!$b->delete($backup))
				{
				throw ModuleRefused::one('The site could not delete every file of the backup (storage/modules-removed/' . $backup // word: a file on the server
					. '/). Delete what is left by hand.');
				}

			$this->log->record('module.backup_deleted', 'module', null, null,
				['module' => (string) $about['id'], 'backup' => $backup, 'version' => (string) $about['version']], (string) $about['name']);
			});
		}

	/**
	 * A backup's backup.json and the store, or 404.
	 *
	 * @return array{0:array<string,mixed>,1:ModuleBackups}
	 */
	private function backup(string $backup): array
		{
		if ($this->backups === null || preg_match(ModuleBackups::NAME, $backup) !== 1)
			{
			throw new NotFound();
			}

		$b = ($this->backups)();

		try
			{
			return [$b->read($backup), $b];
			}
		catch (\InvalidArgumentException)
			{
			throw new NotFound();
			}
		}

	/**
	 * Each setting value, grant and word in a backup, with whether it can go
	 * back and why not: its account gone, a setting the module no longer has
	 * or whose rule its value breaks, a role deleted since, a permission or
	 * kind the module no longer declares. Without module.json (it does not
	 * read, or there are no files) nothing is `ok`. // word: the module's files in the backup
	 *
	 * @param array<string,mixed>      $about
	 * @param array<string,mixed>|null $manifest
	 * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>,2:list<array<string,mixed>>}
	 */
	private function putBackPlan(array $about, ?array $manifest): array
		{
		$pdo      = $this->pdo();
		$accounts = array_fill_keys(array_map('intval', $pdo->query('SELECT `id` FROM `accounts`')->fetchAll(\PDO::FETCH_COLUMN)), true);
		$roles    = [];

		foreach ($pdo->query('SELECT `id`, `account_id`, `name` FROM `roles`')->fetchAll(\PDO::FETCH_NUM) as [$rid, $aid, $rname])
			{
			$roles[(int) $rid] = ['account' => (int) $aid, 'name' => (string) $rname];
			}

		$noManifest = 'the module\'s files did not pass the check, so nothing is put back'; // word: the module's files in the backup
		$settings   = [];
		$grants     = [];
		$words      = [];

		foreach ((array) $about['settings'] as $s)
			{
			$spec  = $manifest['settings'][$s['key']] ?? null;
			$why   = match (true)
				{
				$manifest === null                                         => $noManifest,
				!isset($accounts[(int) $s['account_id']])                  => 'its account is gone',
				!is_array($spec)                                           => 'the module no longer has this setting',
				ModuleManifest::check($spec, (string) $s['value']) === null => 'the value no longer meets its rule: ' . ModuleManifest::ruleText($spec),
				default                                                    => null,
				};
			$settings[] = $s + ['ok' => $why === null, 'why' => $why];
			}

		foreach ((array) $about['grants'] as $g)
			{
			$role = $roles[(int) $g['role_id']] ?? null;
			$why  = match (true)
				{
				$manifest === null                                                 => $noManifest,
				$role === null || $role['account'] !== (int) $g['account_id']      => 'the role ' . ($g['role'] !== '' ? '"' . $g['role'] . '" ' : '') . 'was deleted since',
				!isset($manifest['permissions'][$g['permission']])                 => 'the module no longer has this permission',
				default                                                            => null,
				};
			$grants[] = $g + ['ok' => $why === null, 'why' => $why, 'roleNow' => $role['name'] ?? null];
			}

		foreach ((array) $about['words'] as $w)
			{
			$why = match (true)
				{
				$manifest === null                        => $noManifest,
				!isset($accounts[(int) $w['account_id']]) => 'its account is gone',
				!isset($manifest['kinds'][$w['kind']])    => 'the module no longer declares this kind',
				default                                   => null,
				};
			$words[] = $w + ['ok' => $why === null, 'why' => $why];
			}

		return [$settings, $grants, $words];
		}

	/**
	 * Every `ok` setting value, grant and word of restorePlan()'s, put back.
	 * Never over a value set since (INSERT IGNORE): what an Owner has done
	 * since the removal stays. How many went in, and how many were skipped.
	 *
	 * @param array<string,mixed> $plan restorePlan()
	 * @return array{settings:int,grants:int,words:int,skipped:int}
	 */
	private function putBack(array $plan): array
		{
		$pdo = $this->pdo();
		$me  = (int) $this->session->user()?->id;
		$out = ['settings' => 0, 'grants' => 0, 'words' => 0, 'skipped' => 0];

		$s = $pdo->prepare('INSERT IGNORE INTO `settings` (`account_id`, `setting_key`, `setting_value`, `updated_by_id`, `updated_at`)'
			. ' VALUES (:a, :k, :v, :u, NOW())');
		$g = $pdo->prepare('INSERT IGNORE INTO `role_permissions` (`account_id`, `role_id`, `permission`) VALUES (:a, :r, :p)');
		$w = $pdo->prepare('INSERT IGNORE INTO `account_words` (`account_id`, `kind`, `word_key`, `singular`, `plural`, `updated_by_id`,'
			. ' `created_at`, `updated_at`) VALUES (:a, :k, :w, :s, :p, :u, NOW(), NOW())');

		foreach ($plan['settings'] as $x)
			{
			if (!$x['ok'])
				{
				$out['skipped']++;
				continue;
				}

			$s->execute(['a' => $x['account_id'], 'k' => $x['key'], 'v' => $x['value'], 'u' => $me > 0 ? $me : null]);
			$out['settings'] += $s->rowCount();
			}

		foreach ($plan['grants'] as $x)
			{
			if (!$x['ok'])
				{
				$out['skipped']++;
				continue;
				}

			$g->execute(['a' => $x['account_id'], 'r' => $x['role_id'], 'p' => $x['permission']]);
			$out['grants'] += $g->rowCount();
			}

		foreach ($plan['words'] as $x)
			{
			if (!$x['ok'])
				{
				$out['skipped']++;
				continue;
				}

			$w->execute(['a' => $x['account_id'], 'k' => $x['kind'], 'w' => $x['word_key'], 's' => $x['singular'],
				'p' => $x['plural'], 'u' => $me > 0 ? $me : null]);
			$out['words'] += $w->rowCount();
			}

		return $out;
		}

	// ============================================================== upload

	/**
	 * A zip from the upload form, checked and unpacked. The token the review
	 * page is found by.
	 *
	 * @throws ModuleRefused
	 */
	public function upload(string $zipPath, string $originalName): string
		{
		$this->authorize();
		$this->sweepIncoming(self::INCOMING_HOURS * 3600);

		$token = bin2hex(random_bytes(16));
		$dir   = $this->incomingDir() . DIRECTORY_SEPARATOR . $token;

		if (!is_dir($this->incomingDir()) && !@mkdir($this->incomingDir(), 0775, true) && !is_dir($this->incomingDir()))
			{
			throw ModuleRefused::one('The site cannot write to storage/modules-incoming/, so it cannot take an upload.');
			}

		if (!@mkdir($dir, 0775))
			{
			throw ModuleRefused::one('The site cannot write to storage/modules-incoming/, so it cannot take an upload.');
			}

		try
			{
			$id = ModuleZip::unpack($zipPath, $dir);
			}
		catch (\Throwable $e)
			{
			self::rmTree($dir);

			throw $e instanceof ModuleRefused ? $e : ModuleRefused::one('The zip could not be unpacked.');
			}

		$meta = [
			'id'   => $id,
			'by'   => (int) $this->session->user()?->id,
			'at'   => time(),
			'name' => mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/', '', $originalName), 0, 200, 'UTF-8'),
			];

		@file_put_contents($dir . DIRECTORY_SEPARATOR . 'upload.json', json_encode($meta), LOCK_EX);

		return $token;
		}

	/**
	 * What an upload brings, or why it cannot be added.
	 *
	 * @return array{token:string, id:string, update:?string, check:array<string,mixed>, fileName:string}
	 */
	public function review(string $token): array
		{
		$this->authorize();

		[$dir, $id, $meta] = $this->incoming($token);
		$rows  = $this->rows();
		$row   = $rows[$id] ?? null;
		$old   = $row !== null && $row['state'] !== 'removed' ? (string) $row['version'] : null;
		$check = $this->checkFolder($dir, $id, $rows, $old);

		array_push($check['faults'], ...$this->kindFaults($id, $check));
		array_push($check['faults'], ...$this->removedFolderFaults($id, $row));

		return [
			'token'    => $token,
			'id'       => $id,
			'update'   => $old,
			'check'    => $check,
			'fileName' => (string) ($meta['name'] ?? ''),
			];
		}

	/** An upload, deleted. */
	public function discard(string $token): void
		{
		$this->authorize();

		[$dir] = $this->incoming($token);
		self::rmTree(dirname($dir));
		}

	/**
	 * Add or update the module from an upload (P5-Q2 A, see the header).
	 *
	 * @return array{id:string, version:string, update:?string, ran:list<string>, notice:?string}
	 * @throws ModuleRefused
	 */
	public function confirm(string $token, string $password, ?string $clientIp): array
		{
		$this->authorize();

		[$dir, $id] = $this->incoming($token);
		$this->password($password, $clientIp);

		return $this->locked(function () use ($dir, $id, $token): array
			{
			$rows    = $this->rows();
			$row     = $rows[$id] ?? null;
			$old     = $row !== null && $row['state'] !== 'removed' ? (string) $row['version'] : null;
			$check   = $this->checkFolder($dir, $id, $rows, $old);
			$version = (string) ($check['manifest']['version'] ?? '');

			array_push($check['faults'], ...$this->kindFaults($id, $check));
			array_push($check['faults'], ...$this->removedFolderFaults($id, $row));
			self::refuseIf($check);

			$done = $this->installFolder($dir, $id, $row, $check, $old, []);
			self::rmTree($this->incomingDir() . DIRECTORY_SEPARATOR . $token);

			return $done;
			});
		}

	/**
	 * A checked folder put in place, as confirm() and a bundle (step 27e) do it
	 * (P5-Q2 A, see the header): the table steps first, while any folder on the
	 * site still serves; then the old folder becomes modules/.<id>-previous,
	 * the new one moves in, the row says ready at the new version, the previous
	 * folder is deleted, assets/ is copied, and module.added or module.updated
	 * is logged ($extra joins its details). A table step that fails marks an
	 * existing row Faulty and throws; a move that fails throws (movedFault).
	 *
	 * @param array<string,mixed>|null $row   the module's row before
	 * @param array<string,mixed>      $check checkFolder()'s answer, already refused if faulty
	 * @param array<string,mixed>      $extra more for the log line's details
	 * @return array{id:string, version:string, update:?string, ran:list<string>, notice:?string}
	 * @throws ModuleRefused
	 */
	private function installFolder(string $dir, string $id, ?array $row, array $check, ?string $old, array $extra): array
		{
		$version = (string) ($check['manifest']['version'] ?? '');

		// Part 10b step 20b: module.json as it is before the update, for search.
		$before = $old === null ? null : ($this->registry->read($id)['manifest'] ?? null);

		// E2 Part 4: before any table is made, so nothing is left half done.
		$this->refuseUnwritableModules($id);

		try
			{
			$ran = ModuleTables::run($this->pdo(), $id, $check['sql'], $check['pending'], $this->marks($check));
			}
		catch (ModuleRefused $e)
			{
			if ($row !== null)
				{
				$this->saveRow($id, (string) $row['version'], 'faulty', [$e->getMessage()], $row['fingerprint'],
					$row['uploaded_at'] !== null, false);
				}

			throw $e;
			}

		$current  = $this->registry->dir($id);
		$previous = dirname($current) . DIRECTORY_SEPARATOR . '.' . $id . '-previous';

		// A run that stopped between its two moves left the only copy as
		// .<id>-previous: put it back first. Both there: it is a leftover.
		if (is_dir($previous) && !is_dir($current))
			{
			@rename($previous, $current);
			}

		if (is_dir($previous))
			{
			self::rmTree($previous);
			}

		$had = is_dir($current);

		if ($had && !@rename($current, $previous))
			{
			$this->movedFault($id, $row, $version);
			}

		if (!@rename($dir, $current))
			{
			if ($had)
				{
				@rename($previous, $current);
				}

			$this->movedFault($id, $row, $version);
			}

		$fingerprint = ModuleFolder::walk($current)['fingerprint'];
		$this->saveRow($id, $version, 'ready', null, $fingerprint, true, true);

		self::rmTree($previous);

		$notice = $this->copyAssets($id);

		$this->log->record($old === null ? 'module.added' : 'module.updated', 'module', null, null,
			['module' => $id, 'version' => $version, 'from' => $old, 'tables' => $ran] + $extra,
			(string) ($check['manifest']['name'] ?? $id));

		$this->markSearch($id, $before, $check['manifest']);

		return ['id' => $id, 'version' => $version, 'update' => $old, 'ran' => $ran, 'notice' => $notice];
		}

	// ============================================================= bundles

	/**
	 * A bundle's zip from the Modules page (Part 17 step 27e, P17-Q11 A),
	 * checked and unpacked by ModuleZip::unpackBundle() into
	 * storage/modules-incoming/<token>/, as an upload is; nothing on the site
	 * changes. The token its review page is found by. An upload nobody applies
	 * is deleted after INCOMING_HOURS, as any upload.
	 *
	 * @throws ModuleRefused
	 */
	public function bundleUpload(string $zipPath, string $originalName): string
		{
		$this->authorize();
		$this->sweepIncoming(self::INCOMING_HOURS * 3600);

		$token = bin2hex(random_bytes(16));
		$dir   = $this->incomingDir() . DIRECTORY_SEPARATOR . $token;

		if (!is_dir($this->incomingDir()) && !@mkdir($this->incomingDir(), 0775, true) && !is_dir($this->incomingDir()))
			{
			throw ModuleRefused::one('The site cannot write to storage/modules-incoming/, so it cannot take an upload.');
			}

		if (!@mkdir($dir, 0775))
			{
			throw ModuleRefused::one('The site cannot write to storage/modules-incoming/, so it cannot take an upload.');
			}

		try
			{
			ModuleZip::unpackBundle($zipPath, $dir);
			}
		catch (\Throwable $e)
			{
			self::rmTree($dir);

			throw $e instanceof ModuleRefused ? $e : ModuleRefused::one('The zip could not be unpacked.');
			}

		@file_put_contents($dir . DIRECTORY_SEPARATOR . 'upload.json', json_encode([
			'bundle' => true,
			'by'     => (int) $this->session->user()?->id,
			'at'     => time(),
			'name'   => mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/', '', $originalName), 0, 200, 'UTF-8'),
			]), LOCK_EX);

		return $token;
		}

	/**
	 * What applying a bundle would do here, for its review page (P17-Q12 A):
	 *
	 *   bundle   bundle.json as read (name, version, description, theme, ...),
	 *            or null when it does not read
	 *   faults   bundle.json's own faults, and a setting or kind it names that
	 *            no carried module has
	 *   modules  each carried module, in the order it is added and switched
	 *            on (after the carried modules it needs): id, name, version,
	 *            action (add; update, from the site's version; use: the site
	 *            has the same or a newer one, which is kept, P5), from, on
	 *            (already on here), steps (table steps to run) and faults
	 *            (the upload's checks, ModuleCheck, as for an upload)
	 *   changes  ModuleBundle::plan()'s lines, each with its tick-box key
	 *   skipped  suggested grants whose starting role this account deleted
	 *   theme    the theme it was made for and the one this site uses (Q9 A),
	 *            and what is offered (M3 Part 8b): bundleTheme()'s answer
	 *   ok       nothing refuses it; nothing: ok, and it would change nothing
	 *   hash     what the page was drawn from; a confirm against another plan
	 *            is refused and the page drawn again
	 *
	 * @return array<string,mixed>
	 * @throws NotFound for anyone else, or a token that is not a bundle's
	 */
	public function bundleReview(string $token): array
		{
		$this->authorize();

		[$dir, $meta] = $this->bundleIncoming($token);
		$plan         = $this->bundlePlan($dir, $meta);

		foreach ($plan['modules'] as $i => $m)
			{
			unset($plan['modules'][$i]['check']);
			}

		unset($plan['contents']);

		// M2 Part 9 step 9b: once applied, the content lines it left ticked, to be made next.
		$pending = isset($meta['content']) && is_array($meta['content']) ? array_values(array_map('strval', $meta['content'])) : null;

		return ['token' => $token, 'pending' => $pending] + $plan;
		}

	/** A bundle's upload, deleted. */
	public function bundleDiscard(string $token): void
		{
		$this->authorize();

		[$dir] = $this->bundleIncoming($token);
		self::rmTree($dir);
		}

	/**
	 * Apply a bundle ("Done either way", P17-Q12 A), with the Owner's own
	 * password, under the site's module lock, checked again:
	 *
	 *   1. each module it adds or updates, in order, exactly as an upload's
	 *      confirm (installFolder: table steps, then a copy of its folder moved
	 *      in; the upload keeps its own);
	 *      one that fails stops here, before anything is switched on, and the
	 *      refusal says which step (the ones before it stay added, off;
	 *      applying the bundle again carries on, since they then read as the
	 *      site's own)
	 *   2. On for this account, each module not on yet, in order
	 *   3. each change whose key is in $ticked: settings, words, suggested
	 *      grants, each logged as its own tab logs it (setting.changed,
	 *      role.updated), with the bundle named; then the theme it was made
	 *      for, when offered and ticked (M3 Part 8b), as the Look tab
	 *      chooses it
	 *
	 * Logged module.bundle_applied with what it did and how many lines were
	 * left unticked; the upload is deleted. No "remove bundle" (M1 Q12 A).
	 *
	 * Starting content (M2 Part 9 step 9b) is not made here: the permissions,
	 * log lines and sheets of a module switched on in this request are known
	 * only to the next one. The content lines left ticked are kept in the
	 * upload (upload.json `content`), with the upload, and bundleContent()
	 * makes them; `content` in the answer is how many wait.
	 *
	 * @param list<string> $ticked the change keys the Owner left ticked
	 * @return array{name:string,version:string,added:list<string>,updated:list<string>,on:list<string>,notice:?string,theme:?string,settings:int,words:int,grants:int,left:int,content:int}
	 * @throws NotFound as bundleReview()
	 * @throws ModuleRefused a wrong password (field password), a plan drawn since (field plan), a refusal, or a step that failed
	 */
	public function bundleApply(string $token, array $ticked, string $hash, string $password, ?string $clientIp): array
		{
		$this->authorize();

		[$dir, $meta] = $this->bundleIncoming($token);
		$this->password($password, $clientIp);

		return $this->locked(function () use ($dir, $meta, $ticked, $hash): array
			{
			$plan = $this->bundlePlan($dir, $meta);
			$all  = $plan['faults'];

			foreach ($plan['modules'] as $m)
				{
				foreach ($m['faults'] as $f)
					{
					$all[] = '`' . $m['id'] . '`: ' . $f;
					}
				}

			if ($all !== [])
				{
				throw new ModuleRefused($all);
				}

			if (!hash_equals($plan['hash'], $hash))
				{
				throw ModuleRefused::one('What the bundle would change on this site has changed since the page was drawn, so nothing was'
					. ' applied. This is what it would do now.', 'plan');
				}

			$bundle = $plan['bundle'];
			$extra  = ['bundle' => $bundle['name'] . ' ' . $bundle['version']];
			$steps  = count(array_filter($plan['modules'], static fn (array $m): bool => $m['action'] !== 'use'));
			$step   = 0;
			$done   = ['added' => [], 'updated' => [], 'on' => [], 'notice' => null];

			// 1. Added or updated, in order; a failure stops before anything is switched on.
			foreach ($plan['modules'] as $m)
				{
				if ($m['action'] === 'use')
					{
					continue;
					}

				$step++;

				// A copy is moved in, as restore() does: the upload keeps its own,
				// so applying it again after a later step failed still lists this
				// module (then as the site's own, kept).
				$tmp = $this->incomingDir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));

				try
					{
					if (!ModuleBackups::copyTree($dir . DIRECTORY_SEPARATOR . ModuleZip::BUNDLE_DIR . DIRECTORY_SEPARATOR . $m['id'],
						$tmp . DIRECTORY_SEPARATOR . $m['id']))
						{
						throw ModuleRefused::one('The site cannot write to storage/modules-incoming/, so it cannot put the module in place.');
						}

					$r = $this->installFolder($tmp . DIRECTORY_SEPARATOR . $m['id'], $m['id'], $this->rows()[$m['id']] ?? null, $m['check'],
						$m['action'] === 'update' ? $m['from'] : null, $extra);
					}
				catch (ModuleRefused $e)
					{
					$first = $done['added'] === [] && $done['updated'] === [];

					throw new ModuleRefused(array_merge(
						['Step ' . $step . ' of ' . $steps . ', ' . ($m['action'] === 'add' ? 'adding' : 'updating') . ' `' . $m['id'] . '` '
							. $m['version'] . ', failed:'],
						$e->faults,
						[$first ? 'Nothing was switched on and nothing else was changed.'
							: 'The modules before it were added or updated and are off. Nothing was switched on and nothing else was changed;'
								. ' applying the bundle again carries on from this step.'],
						));
					}
				finally
					{
					self::rmTree($tmp);
					}

				$done[$m['action'] === 'add' ? 'added' : 'updated'][] = $m['id'];
				$done['notice'] ??= $r['notice'];
				}

			// 2. On for this account, in order.
			$this->registry->forget();

			foreach ($plan['modules'] as $m)
				{
				if (!$m['on'])
					{
					$this->turnOn($m['id'], $m['name'], $extra);
					$done['on'][] = $m['id'];
					}
				}

			$this->registry->forget();

			// 3. What was left ticked.
			$put = $this->bundleChanges($plan['changes'], array_fill_keys(array_map('strval', $ticked), true), $extra);

			// 3b. The theme it was made for, when offered and left ticked (M3 Part 8b): chosen as the Look tab
			// chooses, its own Site log line naming the bundle. The plan's hash holds the offer, so a theme
			// changed since the page was drawn has refused the apply above; a refusal now is only logged.
			$done['theme'] = null;
			$theme         = $plan['theme'];

			if ($theme['state'] === 'offer' && $this->look !== null)
				{
				if (in_array($theme['key'], array_map('strval', $ticked), true))
					{
					try
						{
						($this->look)()->choose((string) $theme['wanted'], $extra);
						$done['theme'] = (string) $theme['wanted'];
						}
					catch (ThemeRefused $e)
						{
						$this->logger->log('warning', 'Applying the bundle ' . $bundle['name'] . ' could not choose its theme '
							. $theme['wanted'] . ': ' . $e->getMessage() . ' ' . implode(' ', $e->faults));
						}
					}
				else
					{
					$put['left']++;
					}
				}

			// 4. The content lines left ticked wait for bundleContent() (see above).
			$want    = array_fill_keys(array_map('strval', $ticked), true);
			$content = [];

			foreach ($plan['content'] as $line)
				{
				if ($line['tick'] && isset($want[$line['key']]))
					{
					$content[] = (string) $line['key'];
					}
				}

			$this->log->record('module.bundle_applied', 'module', null, null, [
				'bundle'   => $bundle['name'],
				'version'  => $bundle['version'],
				'added'    => $done['added'],
				'updated'  => $done['updated'],
				'on'       => $done['on'],
				'settings' => $put['settings'],
				'words'    => $put['words'],
				'grants'   => $put['grants'],
				'theme'    => $done['theme'],
				'left'     => $put['left'],
				'content'  => count($content),
				], $bundle['name']);

			if ($content === [])
				{
				self::rmTree($dir);
				}
			else
				{
				$meta['content']  = $content;
				$meta['contents'] = $plan['contents'];
				@file_put_contents($dir . DIRECTORY_SEPARATOR . 'upload.json', json_encode($meta), LOCK_EX);
				}

			return ['name' => $bundle['name'], 'version' => $bundle['version']] + $done + $put + ['content' => count($content)];
			});
		}

	/**
	 * Make a bundle's starting content (M2 Part 9 step 9b; P9-Q2 A, Q3 A,
	 * Q7 A), the step after bundleApply(): each content line the apply left
	 * ticked (upload.json `content`) and still ticked in $ticked, in
	 * bundle.json's order, under the site's module lock, checked again
	 * (bundlePlan). Each project is all or nothing (BundleContentWriter::make):
	 * one refused leaves nothing of itself and the others are still made. A
	 * line made before (another apply, another tab) is passed over.
	 *
	 * Logged module.bundle_content_made with the projects made and how many
	 * were refused. With none refused the upload is deleted; otherwise it
	 * keeps the refused lines only, so the page offers them again.
	 *
	 * @param list<string> $ticked content line keys
	 * @return array{name:string,made:list<array{id:int,name:string,rows:int}>,refused:list<string>,left:int}
	 * @throws NotFound as bundleReview(), and for an upload with no content waiting
	 * @throws ModuleRefused the bundle no longer reads, or nothing ticked
	 */
	public function bundleContent(string $token, array $ticked): array
		{
		$this->authorize();

		[$dir, $meta] = $this->bundleIncoming($token);

		if (!isset($meta['content'], $meta['contents']) || !is_array($meta['content']) || !is_array($meta['contents']) || $this->content === null)
			{
			throw new NotFound();
			}

		return $this->locked(function () use ($dir, $meta, $ticked): array
			{
			$plan = $this->bundlePlan($dir, $meta);
			$all  = $plan['faults'];

			foreach ($plan['modules'] as $m)
				{
				foreach ($m['faults'] as $f)
					{
					$all[] = '`' . $m['id'] . '`: ' . $f;
					}

				if ($m['action'] !== 'use' || !$m['on'])
					{
					$all[] = '`' . $m['id'] . '` is not in place and on yet: apply the bundle first.';
					}
				}

			if ($all !== [])
				{
				throw new ModuleRefused($all);
				}

			$waiting = array_fill_keys(array_map('strval', $meta['content']), true);
			$want    = array_fill_keys(array_map('strval', $ticked), true);
			$chosen  = array_values(array_filter($plan['content'], static fn (array $l): bool => $l['tick'] && isset($waiting[$l['key']])
				&& isset($want[$l['key']])));

			if ($chosen === [])
				{
				throw ModuleRefused::one('Nothing is ticked, so nothing was made. Tick what to make, or delete this upload.');
				}

			$bundle  = (string) $plan['bundle']['name'];
			$writer  = ($this->content)();
			$made    = [];
			$refused = [];
			$again   = [];

			foreach ($chosen as $line)
				{
				try
					{
					$made[] = $writer->make($bundle, $plan['contents'][$line['file']]);
					}
				catch (BundleContentRefused $e)
					{
					$refused[] = $e->getMessage();
					$again[]   = (string) $line['key'];
					}
				}

			$left = count($waiting) - count($chosen);

			$this->log->record('module.bundle_content_made', 'module', null, null, [
				'bundle'  => $bundle,
				'version' => (string) $plan['bundle']['version'],
				'made'    => array_map(static fn (array $p): string => $p['name'], $made),
				'rows'    => array_sum(array_map(static fn (array $p): int => $p['rows'], $made)),
				'refused' => count($refused),
				'left'    => $left,
				], $bundle);

			if ($refused === [])
				{
				self::rmTree($dir);
				}
			else
				{
				$meta['content'] = $again;
				@file_put_contents($dir . DIRECTORY_SEPARATOR . 'upload.json', json_encode($meta), LOCK_EX);
				}

			return ['name' => $bundle, 'made' => $made, 'refused' => $refused, 'left' => $left];
			});
		}

	/**
	 * An upload's folder and upload.json, when it is a bundle's; 404 otherwise.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	private function bundleIncoming(string $token): array
		{
		if (preg_match(self::TOKEN, $token) !== 1)
			{
			throw new NotFound();
			}

		$root = $this->incomingDir() . DIRECTORY_SEPARATOR . $token;
		$meta = json_decode((string) @file_get_contents($root . DIRECTORY_SEPARATOR . 'upload.json'), true);

		if (!is_array($meta) || ($meta['bundle'] ?? false) !== true || !is_file($root . DIRECTORY_SEPARATOR . 'bundle.json')
			|| !is_dir($root . DIRECTORY_SEPARATOR . ModuleZip::BUNDLE_DIR))
			{
			throw new NotFound();
			}

		return [$root, $meta];
		}

	/**
	 * bundleReview()'s answer, with each added or updated module's check kept
	 * (`check`) for bundleApply().
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	private function bundlePlan(string $dir, array $meta): array
		{
		$read    = ModuleBundle::read((string) @file_get_contents($dir . DIRECTORY_SEPARATOR . 'bundle.json'));
		$bundle  = $read['bundle'];
		$faults  = $read['faults'];
		$rows    = $this->rows();
		$on      = $this->onHere();
		$folders = $this->registry->folders();
		$in      = $dir . DIRECTORY_SEPARATOR . ModuleZip::BUNDLE_DIR;
		$ids     = [];

		foreach (@scandir($in) ?: [] as $id)
			{
			if (preg_match(ModuleManifest::MODULE_ID, $id) === 1 && is_dir($in . DIRECTORY_SEPARATOR . $id))
				{
				$ids[] = (string) $id;
				}
			}

		sort($ids, SORT_STRING);

		// What each will be: added, updated, or the site's own copy used (P5:
		// versions only rise, so an older or equal copy never replaces it).
		$modules   = [];
		$effective = [];

		foreach ($ids as $id)
			{
			$declared = $this->registry->readAt($in . DIRECTORY_SEPARATOR . $id, $id)['manifest'];
			$row      = $rows[$id] ?? null;
			$here     = $row !== null && $row['state'] !== 'removed' ? (string) $row['version'] : null;
			$version  = (string) ($declared['version'] ?? '');
			$action   = $here === null ? 'add' : ($version === '' || ModuleManifest::compare($version, $here) > 0 ? 'update' : 'use');
			$site     = $action === 'use' && in_array($id, $folders, true) ? $this->registry->read($id)['manifest'] : null;

			$modules[$id] = [
				'id'      => $id,
				'name'    => (string) ($site['name'] ?? $declared['name'] ?? $id),
				'version' => $version,
				'action'  => $action,
				'from'    => $here,
				'on'      => isset($on[$id]),
				'steps'   => 0,
				'faults'  => [],
				'check'   => null,
				];
			$effective[$id] = $action === 'use' ? $site : $declared;
			}

		[$order, $circle] = self::bundleOrder($effective);

		if ($circle !== [])
			{
			$faults[] = 'The modules it carries need each other in a circle (through `' . implode('`, `', $circle) . '`), so none of them'
				. ' can be switched on first.';
			}

		// The site's rows as they will be, so a module that needs another the
		// bundle carries is checked against the version it brings; and (M2 Part 2
		// step 2c) the carried copies' folders, read in place of the site's.
		$will    = $rows;
		$carried = [];

		foreach ($modules as $id => $m)
			{
			if ($m['action'] !== 'use')
				{
				$will[$id]    = ['version' => $m['version'], 'state' => 'ready'] + ($rows[$id] ?? []);
				$carried[$id] = $in . DIRECTORY_SEPARATOR . $id;
				}
			}

		foreach ($order as $id)
			{
			$m = $modules[$id];

			if ($m['action'] === 'use')
				{
				$row  = $rows[$id];
				$walk = ModuleFolder::walk($this->registry->dir($id));

				if ($row['state'] !== 'ready' || $walk['fingerprint'] === null || !is_string($row['fingerprint'])
					|| !hash_equals($row['fingerprint'], $walk['fingerprint']) || $effective[$id] === null)
					{
					$m['faults'][] = 'The site\'s own copy (' . $m['from'] . ') is not ready: its line on the Modules page says why. The'
						. ' bundle\'s copy (' . $m['version'] . ') is not newer, so it is not used in its place.';
					}
				}
			else
				{
				$check = $this->checkFolder($in . DIRECTORY_SEPARATOR . $id, $id, $will, $m['action'] === 'update' ? $m['from'] : null,
					$carried);
				array_push($check['faults'], ...$this->kindFaults($id, $check));
				array_push($check['faults'], ...$this->removedFolderFaults($id, $rows[$id] ?? null));

				$m['faults'] = array_merge($check['faults'], $check['needs']);

				if ($check['manifest'] === null && $m['faults'] === [])
					{
					$m['faults'][] = 'Its module.json does not read.';
					}

				$m['steps'] = count($check['pending']);
				$m['check'] = $check;
				}

			// Switching it on, as switchOn() asks: what it needs outside the
			// bundle on here, and no delete of its data cut off here.
			if (!$m['on'])
				{
				foreach (array_keys((array) ($effective[$id]['needs'] ?? [])) as $other)
					{
					if (!isset($modules[(string) $other]) && !isset($on[(string) $other]))
						{
						$m['faults'][] = 'It needs `' . $other . '`, which is not on for this site and not in the bundle. Switch that on'
							. ' first.';
						}
					}

				if ($this->deleter !== null && ($this->deleter)()->underWay($id) !== null)
					{
					$m['faults'][] = 'Deleting its data was cut off part way, so it cannot be switched on. Finish deleting it first:'
						. ' "Delete its data" on its line.';
					}
				}

			$modules[$id] = $m;
			}

		// What the account holds, and the lines that would change it.
		$changes = ['changes' => [], 'skipped' => [], 'faults' => []];

		if ($bundle !== null)
			{
			$manifests = [];

			foreach ($order as $id)
				{
				if (is_array($effective[$id]))
					{
					$manifests[$id] = $effective[$id];
					}
				}

			$changes = ModuleBundle::plan($bundle, $manifests, $this->bundleHere());
			array_push($faults, ...$changes['faults']);
			}

		$list  = array_values(array_map(static fn (string $id): array => $modules[$id], $order));
		$ok    = $faults === [] && array_filter($list, static fn (array $m): bool => $m['faults'] !== []) === [];
		$theme = $this->bundleTheme($bundle['theme'] ?? null);

		// M2 Part 9 step 9a: the starting content, checked against the carried modules as they will be.
		[$lines, $contents] = [[], []];

		if ($bundle !== null && $bundle['content'] !== [] && $ok)
			{
			$kinds = [];

			foreach ($effective as $m)
				{
				// Keyed by name once read (ModuleManifest), a list as module.json writes it.
				foreach ((array) ($m['kinds'] ?? []) as $key => $k)
					{
					$name = is_string($key) ? $key : (is_array($k) ? ($k['name'] ?? null) : null);

					if (is_array($k) && is_string($name))
						{
						$kinds[$name] = (string) ($k['label'] ?? $name);
						}
					}
				}

			// Once applied, the content as the apply checked it (upload.json `contents`): checking it again would run
			// the upload check, and a request that checks modules cannot draw them (the engine takes one host a process).
			if (isset($meta['contents']) && is_array($meta['contents']) && $this->content !== null)
				{
				$contents = $meta['contents'];
				$lines    = ($this->content)()->lines((string) $bundle['name'], array_values($contents), $kinds);
				}
			else
				{
				[$lines, $contents, $more] = $this->bundleContentPlan($dir, $bundle, $order, $modules, $effective, $carried, $kinds);
				array_push($faults, ...$more);
				$ok = $faults === [];
				}
			}

		return [
			'fileName' => (string) ($meta['name'] ?? ''),
			'bundle'   => $bundle,
			'faults'   => array_values(array_unique($faults)),
			'modules'  => $list,
			'changes'  => $changes['changes'],
			'skipped'  => $changes['skipped'],
			'content'  => $ok ? $lines : [],
			'contents' => $ok ? $contents : [],
			'theme'    => $theme,
			'ok'       => $ok,
			'nothing'  => $ok && $changes['changes'] === [] && $theme['state'] !== 'offer'
				&& array_filter($list, static fn (array $m): bool => $m['action'] !== 'use' || !$m['on']) === []
				&& array_filter($lines, static fn (array $l): bool => $l['tick']) === [],
			'hash'     => sha1((string) json_encode([
				array_map(static fn (array $m): array => [$m['id'], $m['action'], $m['version'], $m['from'], $m['on']], $list),
				array_map(static fn (array $c): array => [$c['key'], $c['to'] ?? null, $c['from'] ?? null], $changes['changes']),
				array_map(static fn (array $l): array => [$l['key'], $l['state'], $l['total']], $lines),
				[$theme['state'], $theme['wanted'], $theme['here'], $theme['stored']],
				])),
			];
		}

	/**
	 * A bundle's content files, read and checked (BundleContent), and their
	 * review lines (BundleContentWriter::lines): [lines, contents by file,
	 * faults]. Each module is checked as it will be: a carried copy by its
	 * upload check (kept in `check`), the site's own copy by the same check
	 * of its folder. At most BundleContent::MAX_ROWS rows in all (P9-Q1 A).
	 *
	 * @param array<string,mixed>                     $bundle
	 * @param list<string>                            $order
	 * @param array<string,array<string,mixed>>       $modules
	 * @param array<string,array<string,mixed>|null>  $effective
	 * @param array<string,string>                    $carried
	 * @param array<string,string>                    $kinds   kind name => its label
	 * @return array{0:list<array<string,mixed>>,1:array<string,array<string,mixed>>,2:list<string>}
	 */
	private function bundleContentPlan(string $dir, array $bundle, array $order, array $modules, array $effective, array $carried,
		array $kinds): array
		{
		if ($this->content === null)
			{
			return [[], [], ['This site cannot make starting content (BundleContentWriter is not set up), so a bundle with `content`'
				. ' cannot be applied here.']];
			}

		$faults = [];
		$folder = $dir . DIRECTORY_SEPARATOR . ModuleZip::CONTENT_DIR;
		$files  = [];

		foreach (@scandir($folder) ?: [] as $name)
			{
			if (preg_match(ModuleZip::CONTENT_NAME, (string) $name) === 1 && is_file($folder . DIRECTORY_SEPARATOR . $name))
				{
				$files[(string) $name] = $folder . DIRECTORY_SEPARATOR . $name;
				}
			}

		$mods = [];

		foreach ($order as $id)
			{
			$check = $modules[$id]['check'] ?? null;
			$from  = $carried[$id] ?? $this->registry->dir($id);

			if (!is_array($check))
				{
				$check = $this->checkFolder($from, $id, $this->rows(), null, $carried);
				}

			$mods[$id] = ['manifest' => (array) ($effective[$id] ?? []), 'actions' => (array) ($check['actions'] ?? []),
				'tables' => (array) ($check['tables'] ?? []), 'dir' => $from];
			}

		$contents = [];
		$total    = 0;

		foreach ($bundle['content'] as $file)
			{
			if (!isset($files[$file]))
				{
				$faults[] = 'bundle.json: `content` names ' . $file . ', which is not in the zip\'s content/ folder.'; // word: a computer file
				continue;
				}

			$read = BundleContent::read($file, (string) @file_get_contents($files[$file]), $mods, $files);
			array_push($faults, ...$read['faults']);

			if ($read['content'] !== null)
				{
				$contents[$file] = $read['content'];
				$total          += (int) $read['content']['total'];
				}
			}

		if ($total > BundleContent::MAX_ROWS)
			{
			$faults[] = 'The starting content makes ' . number_format($total) . ' rows; a bundle may make at most '
				. number_format(BundleContent::MAX_ROWS) . ' (a question and its four choices are five).';
			}

		if ($faults !== [])
			{
			return [[], [], $faults];
			}

		return [($this->content)()->lines((string) $bundle['name'], array_values($contents), $kinds), $contents, []];
		}

	/**
	 * The carried modules in the order they are added and switched on: each
	 * after the carried modules it needs. And the ones met again while their
	 * own needs were being followed: a circle (none of them can go first).
	 *
	 * @param array<string,array<string,mixed>|null> $manifests
	 * @return array{0:list<string>,1:list<string>}
	 */
	private static function bundleOrder(array $manifests): array
		{
		$order  = [];
		$state  = [];
		$circle = [];

		$visit = static function (string $id) use (&$visit, &$order, &$state, &$circle, $manifests): void
			{
			if (($state[$id] ?? 0) === 2)
				{
				return;
				}

			if (($state[$id] ?? 0) === 1)
				{
				$circle[$id] = true;

				return;
				}

			$state[$id] = 1;

			foreach (array_keys((array) ($manifests[$id]['needs'] ?? [])) as $other)
				{
				if (array_key_exists((string) $other, $manifests))
					{
					$visit((string) $other);
					}
				}

			$state[$id] = 2;
			$order[]    = $id;
			};

		foreach (array_keys($manifests) as $id)
			{
			$visit((string) $id);
			}

		$circle = array_map('strval', array_keys($circle));
		sort($circle, SORT_STRING);

		return [$order, $circle];
		}

	/**
	 * What this account holds that a bundle may change: its stored settings,
	 * its words (kind '' its own), and its roles as ModuleSuggestedRoles reads
	 * them.
	 *
	 * @return array{settings:array<string,string>,words:array<string,array<string,array{0:string,1:string}>>,roles:array<int,array<string,mixed>>}
	 */
	/**
	 * What a bundle's review says of the theme it names (Q9 A; M3 Part 8b,
	 * Q15 A), for this account:
	 *
	 *   wanted, title      the folder name bundle.json gives, and its theme's
	 *                      title (the name when it is not installed)
	 *   here, hereTitle    the theme this account's pages use
	 *   stored, storedTitle the theme an Owner chose on Access > Look, or null
	 *   state              none (bundle.json names no theme), here (in use
	 *                      already), offer (installed and passing the Look
	 *                      tab's checks: a tick box), missing (not installed
	 *                      on this server), faulty (installed, refused by
	 *                      those checks: faults), unknown (no Look service)
	 *   key, tick          the tick box's key (THEME_KEY and the name) and
	 *                      whether it starts ticked: unticked when the Owner
	 *                      already chose another theme
	 *   faults             why it cannot be chosen (faulty)
	 *
	 * Never breaks the review: a Look service that cannot answer reads as
	 * unknown.
	 *
	 * @return array{wanted:?string, title:?string, here:?string, hereTitle:?string, stored:?string, storedTitle:?string, state:string,
	 *   key:?string, tick:bool, faults:list<string>}
	 */
	private function bundleTheme(?string $wanted): array
		{
		$out = ['wanted' => $wanted, 'title' => $wanted, 'here' => null, 'hereTitle' => null, 'stored' => null, 'storedTitle' => null,
			'state' => $wanted === null ? 'none' : 'unknown', 'key' => null, 'tick' => false, 'faults' => []];

		if ($this->look !== null)
			{
			try
				{
				$o = ($this->look)()->offer($wanted ?? 'default');
				$out = [
					'wanted'      => $wanted,
					'title'       => $wanted === null ? null : $o['title'],
					'here'        => $o['active'],
					'hereTitle'   => $o['activeTitle'],
					'stored'      => $o['stored'],
					'storedTitle' => $o['storedTitle'],
					] + $out;

				if ($wanted !== null)
					{
					$out['state'] = match (true)
						{
						!$o['installed']        => 'missing',
						$o['active'] === $wanted => 'here',
						$o['faults'] !== []     => 'faulty',
						default                 => 'offer',
						};
					$out['faults'] = $out['state'] === 'faulty' ? $o['faults'] : [];

					if ($out['state'] === 'offer')
						{
						$out['key']  = self::THEME_KEY . $wanted;
						$out['tick'] = $o['stored'] === null;
						}
					}

				return $out;
				}
			catch (\Throwable $e)
				{
				$this->logger->log('warning', 'A bundle\'s review could not ask the Look tab about its theme: ' . $e->getMessage());
				}
			}

		if ($this->activeTheme !== null)
			{
			$out['here'] = $out['hereTitle'] = (string) ($this->activeTheme)();

			if ($wanted !== null && $out['here'] === $wanted)
				{
				$out['state'] = 'here';
				}
			}

		return $out;
		}

	private function bundleHere(): array
		{
		$pdo     = $this->pdo();
		$account = $this->tenant->accountId();
		$out     = ['settings' => [], 'words' => [], 'roles' => ModuleSuggestedRoles::rolesFor($pdo, $account)];

		$s = $pdo->prepare('SELECT `setting_key`, `setting_value` FROM `settings` WHERE `account_id` = :a');
		$s->execute(['a' => $account]);

		foreach ($s->fetchAll(\PDO::FETCH_NUM) as [$k, $v])
			{
			$out['settings'][(string) $k] = (string) $v;
			}

		$s = $pdo->prepare('SELECT `kind`, `word_key`, `singular`, `plural` FROM `account_words` WHERE `account_id` = :a');
		$s->execute(['a' => $account]);

		foreach ($s->fetchAll(\PDO::FETCH_NUM) as [$kind, $key, $sg, $pl])
			{
			$out['words'][(string) $kind][(string) $key] = [(string) $sg, (string) $pl];
			}

		return $out;
		}

	/**
	 * The plan's changes whose key is in $want, written and logged as each
	 * tab logs its own change, $extra joining the details (the bundle's name).
	 * Never a change the plan does not hold: a posted key is only a tick.
	 *
	 * @param list<array<string,mixed>> $changes ModuleBundle::plan()'s
	 * @param array<string,true>        $want
	 * @param array<string,mixed>       $extra
	 * @return array{settings:int,words:int,grants:int,left:int}
	 */
	private function bundleChanges(array $changes, array $want, array $extra): array
		{
		$pdo     = $this->pdo();
		$account = $this->tenant->accountId();
		$me      = (int) $this->session->user()?->id;
		$me      = $me > 0 ? $me : null;
		$out     = ['settings' => 0, 'words' => 0, 'grants' => 0, 'left' => 0];
		$grants  = [];

		$setting = $pdo->prepare('INSERT INTO `settings` (`account_id`, `setting_key`, `setting_value`, `updated_by_id`, `updated_at`)'
			. ' VALUES (:a, :k, :v, :u, NOW()) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`),'
			. ' `updated_by_id` = VALUES(`updated_by_id`), `updated_at` = NOW()');
		$wordDel = $pdo->prepare('DELETE FROM `account_words` WHERE `account_id` = :a AND `kind` = :k AND `word_key` = :w');
		$wordSet = $pdo->prepare('INSERT INTO `account_words` (`account_id`, `kind`, `word_key`, `singular`, `plural`, `updated_by_id`,'
			. ' `created_at`) VALUES (:a, :k, :w, :s, :p, :u, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE `singular` = VALUES(`singular`),'
			. ' `plural` = VALUES(`plural`), `updated_by_id` = VALUES(`updated_by_id`), `updated_at` = UTC_TIMESTAMP()');
		$grant   = $pdo->prepare('INSERT IGNORE INTO `role_permissions` (`account_id`, `role_id`, `permission`) VALUES (:a, :r, :p)');

		foreach ($changes as $c)
			{
			if (!isset($want[$c['key']]))
				{
				$out['left']++;
				continue;
				}

			if ($c['type'] === 'setting')
				{
				$setting->execute(['a' => $account, 'k' => $c['name'], 'v' => $c['store'], 'u' => $me]);
				$this->log->record('setting.changed', 'setting', null, null, [
					'setting' => $c['name'],
					'module'  => $c['module'],
					'from'    => $c['before'],
					'to'      => $c['value'],
					] + $extra);
				$out['settings']++;
				}
			elseif ($c['type'] === 'word')
				{
				if ($c['pair'] === null)
					{
					$wordDel->execute(['a' => $account, 'k' => $c['kind'], 'w' => $c['word']]);
					}
				else
					{
					$wordSet->execute(['a' => $account, 'k' => $c['kind'], 'w' => $c['word'], 's' => $c['pair'][0], 'p' => $c['pair'][1],
						'u' => $me]);
					}

				$none = $c['kind'] === '' ? \Bfm\Core\Words\WordsService::CORE_TEXT
					: (($c['given'] ?? false) ? \Bfm\Core\Words\WordsService::MODULE_TEXT : \Bfm\Core\Words\WordsService::ACCOUNT_TEXT);

				$this->log->record('setting.changed', 'setting', null, null, [
					'setting' => 'words.' . ($c['kind'] === '' ? '' : $c['kind'] . '.') . $c['word'],
					'from'    => \Bfm\Core\Words\WordsService::text($c['stored'], $none),
					'to'      => \Bfm\Core\Words\WordsService::text($c['pair'], $none),
					] + $extra);
				$out['words']++;
				}
			elseif ($c['type'] === 'grant')
				{
				$grant->execute(['a' => $account, 'r' => $c['roleId'], 'p' => $c['permission']]);

				if ($grant->rowCount() > 0)
					{
					$grants[$c['roleId'] . ' ' . $c['module']][] = $c['permission'];
					$out['grants']++;
					}
				}
			}

		// One role.updated per role (and module), as RoleService::addGrants logs a suggestion.
		foreach ($grants as $at => $added)
			{
			[$roleId, $module] = explode(' ', $at, 2);
			$this->log->record('role.updated', 'role', (int) $roleId, null, ['added' => $added, 'suggested' => $module] + $extra);
			}

		if ($grants !== [])
			{
			$this->engine->forget();
			}

		return $out;
		}

	// ============================================================== accept

	/**
	 * A folder already in modules/ (copied by FTP, changed by FTP, or left
	 * Faulty by a table step that failed): checked again, its tables made or
	 * updated, and the row set ready at the version its files say.
	 *
	 * @return array{id:string, version:string, ran:list<string>, notice:?string}
	 * @throws ModuleRefused
	 */
	public function accept(string $id, string $password, ?string $clientIp): array
		{
		$this->authorize();

		if (!in_array($id, $this->registry->folders(), true))
			{
			throw new NotFound();
			}

		$this->password($password, $clientIp);

		return $this->locked(function () use ($id): array
			{
			$rows    = $this->rows();
			$row     = $rows[$id] ?? null;

			// Part 17 step 27d: a removal cut off part way finishes only by removing.
			if ($row !== null && str_starts_with((string) $row['faults'], ModuleRemover::REMOVING))
				{
				throw ModuleRefused::one('Removing `' . $id . '` from the site stopped part way, so it cannot be accepted. Finish removing'
					. ' it first: "Remove from the site" on its line.');
				}

			$dir     = $this->registry->dir($id);
			$check   = $this->checkFolder($dir, $id, $rows, null);
			$version = (string) ($check['manifest']['version'] ?? '');

			array_push($check['faults'], ...$this->kindFaults($id, $check));
			self::refuseIf($check);

			try
				{
				$ran = ModuleTables::run($this->pdo(), $id, $check['sql'], $check['pending'], $this->marks($check));
				}
			catch (ModuleRefused $e)
				{
				$this->saveRow($id, $version, 'faulty', [$e->getMessage()], $check['fingerprint'], $row !== null
					&& $row['uploaded_at'] !== null, false);

				throw $e;
				}

			$this->saveRow($id, $version, 'ready', null, $check['fingerprint'], $row !== null && $row['uploaded_at'] !== null, true);

			$notice = $this->copyAssets($id);

			$this->log->record('module.accepted', 'module', null, null,
				['module' => $id, 'version' => $version, 'from' => $row['version'] ?? null, 'tables' => $ran],
				(string) ($check['manifest']['name'] ?? $id));

			// The files changed in place, so what they said before is not known.
			$this->markSearch($id, null, $check['manifest']);

			return ['id' => $id, 'version' => $version, 'ran' => $ran, 'notice' => $notice];
			});
		}

	// ============================================================ on / off

	/**
	 * On for this account (Q3 A). Only a ready module whose files are the
	 * ones checked, and only once every module it needs is on here.
	 *
	 * @return bool false when it was already on
	 * @throws ModuleRefused
	 */
	public function switchOn(string $id): bool
		{
		$this->authorize();

		return $this->locked(function () use ($id): bool
			{
			$rows = $this->rows();
			$row  = $rows[$id] ?? throw new NotFound();
			$on   = $this->onHere();

			if (isset($on[$id]))
				{
				return false;
				}

			// Part 17 step 27c (P17-Q7 A): a delete of its data here was cut off.
			if ($this->deleter !== null && ($this->deleter)()->underWay($id) !== null)
				{
				throw ModuleRefused::one('Deleting `' . $id . '`\'s data was cut off part way, so it cannot be switched on. Finish deleting'
					. ' it first: "Delete its data" on its line.');
				}

			$walk = ModuleFolder::walk($this->registry->dir($id));

			if ($row['state'] !== 'ready' || $walk['fingerprint'] === null || !is_string($row['fingerprint'])
				|| !hash_equals($row['fingerprint'], $walk['fingerprint']))
				{
				throw ModuleRefused::one('`' . $id . '` is not ready, so it cannot be switched on. Its line on this page says why.');
				}

			$read  = $this->registry->read($id);
			$needs = [];

			foreach (($read['manifest']['needs'] ?? []) as $other => $version)
				{
				if (!isset($on[$other]))
					{
					$needs[] = '`' . $id . '` needs `' . $other . '`, which is not on for this site. Switch that on first.';
					}
				}

			if ($read['manifest'] === null)
				{
				$needs[] = '`' . $id . '`: its module.json does not read.';
				}

			if ($needs !== [])
				{
				throw new ModuleRefused($needs);
				}

			$this->turnOn($id, (string) ($read['manifest']['name'] ?? $id), []);

			return true;
			});
		}

	/**
	 * On for this account, logged module.switched_on ($extra joins its
	 * details), its reactions' cursor set to now. The caller has checked.
	 *
	 * @param array<string,mixed> $extra
	 */
	private function turnOn(string $id, string $name, array $extra): void
		{
		$this->pdo()->prepare(
			'INSERT INTO `account_modules` (`account_id`, `module_id`, `on_at`, `off_at`) VALUES (:a, :m, NOW(), NULL)'
			. ' ON DUPLICATE KEY UPDATE `on_at` = VALUES(`on_at`), `off_at` = NULL'
		)->execute(['a' => $this->tenant->accountId(), 'm' => $id]);

		$this->log->record('module.switched_on', 'module', null, null, ['module' => $id] + $extra, $name);

		// M1 Part 11 step 21d (P11-Q3 A): its reactions hear what happens from
		// now on, never the time before it was on or while it was off. The
		// newest entry is the line just written, in this same step.
		$this->pdo()->prepare(
			'INSERT INTO `module_cursors` (`account_id`, `module_id`, `last_log_id`)'
			. ' SELECT :a, :m, COALESCE(MAX(`id`), 0) FROM `activity_log` WHERE `account_id` = :a2'
			. ' ON DUPLICATE KEY UPDATE `last_log_id` = VALUES(`last_log_id`)'
		)->execute(['a' => $this->tenant->accountId(), 'm' => $id, 'a2' => $this->tenant->accountId()]);
		}

	/**
	 * Off for this account (Q4 A: everything it adds disappears; nothing is
	 * deleted). Refused while a module that needs it is on here.
	 *
	 * @return bool false when it was already off
	 * @throws ModuleRefused
	 */
	public function switchOff(string $id): bool
		{
		$this->authorize();

		return $this->locked(function () use ($id): bool
			{
			$rows = $this->rows();

			if (!isset($rows[$id]))
				{
				throw new NotFound();
				}

			$on = $this->onHere();

			if (!isset($on[$id]))
				{
				return false;
				}

			$users = [];

			foreach (array_keys($on) as $other)
				{
				$read = $other === $id ? null : $this->registry->read((string) $other);

				if ($read !== null && isset($read['manifest']['needs'][$id]))
					{
					$users[] = '`' . $other . '`';
					}
				}

			if ($users !== [])
				{
				throw ModuleRefused::one(implode(', ', $users) . (count($users) === 1 ? ' needs' : ' need') . ' `' . $id
					. '` and ' . (count($users) === 1 ? 'is' : 'are') . ' on. Switch ' . (count($users) === 1 ? 'it' : 'them')
					. ' off first.');
				}

			$this->pdo()->prepare('UPDATE `account_modules` SET `off_at` = NOW() WHERE `account_id` = :a AND `module_id` = :m')
				->execute(['a' => $this->tenant->accountId(), 'm' => $id]);

			$read = $this->registry->read($id);
			$this->log->record('module.switched_off', 'module', null, null, ['module' => $id], (string) ($read['manifest']['name'] ?? $id));

			return true;
			});
		}

	// ======================================================= housekeeping

	/**
	 * Uploads older than $seconds, deleted (ModuleIncomingJob; also before
	 * each upload). How many went. Asks no person: it is the site's own
	 * folder.
	 */
	public function sweepIncoming(int $seconds): int
		{
		$gone = 0;
		$root = $this->incomingDir();

		foreach (@scandir($root) ?: [] as $name)
			{
			if (preg_match(self::TOKEN, $name) !== 1 || !is_dir($root . DIRECTORY_SEPARATOR . $name))
				{
				continue;
				}

			$mark = $root . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . 'upload.json';
			$time = (int) (@filemtime(is_file($mark) ? $mark : $root . DIRECTORY_SEPARATOR . $name) ?: 0);

			if ($time > 0 && $time < time() - $seconds)
				{
				self::rmTree($root . DIRECTORY_SEPARATOR . $name);
				$gone++;
				}
			}

		return $gone;
		}

	// ----------------------------------------------------------- internals

	/**
	 * Search told which of the module's kinds to read again, and which are
	 * no longer searched (see the header). Never throws: logged.
	 *
	 * @param array<string,mixed>|null $before module.json before; null: not known
	 * @param array<string,mixed>|null $after  after
	 */
	private function markSearch(string $id, ?array $before, ?array $after): void
		{
		if ($this->searchMarks === null)
			{
			return;
			}

		try
			{
			$c = \Bfm\Core\Search\ModuleSearchKinds::changed($id, $before, $after);

			if ($c['mark'] !== [] || $c['gone'] !== [])
				{
				($this->searchMarks)($c['mark'], $c['gone']);
				}
			}
		catch (\Throwable $e)
			{
			$this->logger->logThrowable('error', $e, 'Module `' . $id . '`: search could not be told its tables changed; Settings > Search >'
				. ' Rebuild reads everything again.');
			}
		}

	/** The data service, or 404 when the site was built without it. */
	private function data(): ModuleData
		{
		return $this->data !== null ? ($this->data)() : throw new NotFound();
		}

	/**
	 * A module the site knows whose tables were made, not removed: its row,
	 * its name (module.json's when it reads, else its id) and module.json
	 * (null when it does not read). 404 otherwise.
	 *
	 * @return array{0:array<string,mixed>,1:string,2:?array<string,mixed>}
	 */
	private function dataModule(string $id): array
		{
		if ($this->data === null || preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			throw new NotFound();
			}

		$row = $this->rows()[$id] ?? null;

		if ($row === null || $row['state'] === 'removed' || $row['tables_at'] === null)
			{
			throw new NotFound();
			}

		$manifest = in_array($id, $this->registry->folders(), true) ? $this->registry->read($id)['manifest'] : null;

		return [$row, (string) ($manifest['name'] ?? $id), $manifest];
		}

	/**
	 * This Owner's receipt for the module, in this login, or null.
	 *
	 * @return array{made_at:string,row_count:int,file_count:int,zip_bytes:int,fresh:bool}|null
	 */
	private function receipt(string $id): ?array
		{
		$login = $this->session->record()?->id;

		if ($login === null)
			{
			return null;
			}

		$s = $this->pdo()->prepare(
			'SELECT `made_at`, `row_count`, `file_count`, `zip_bytes`, `made_at` >= NOW() - INTERVAL 1 HOUR AS `fresh`'
			. ' FROM `module_data_downloads` WHERE `account_id` = :a AND `module_id` = :m AND `session_id` = :s AND `user_id` = :u'
		);
		$s->execute(['a' => $this->tenant->accountId(), 'm' => $id, 's' => $login, 'u' => (int) $this->session->user()->id]);
		$r = $s->fetch(\PDO::FETCH_ASSOC);

		return $r === false ? null : ['made_at' => (string) $r['made_at'], 'row_count' => (int) $r['row_count'],
			'file_count' => (int) $r['file_count'], 'zip_bytes' => (int) $r['zip_bytes'], 'fresh' => (bool) (int) $r['fresh']];
		}

	private function authorize(): void
		{
		if (!$this->mayUse())
			{
			throw new NotFound();
			}
		}

	private function pdo(): \PDO
		{
		return ($this->db)();
		}

	/** @throws ModuleRefused */
	private function password(string $password, ?string $clientIp): void
		{
		$me      = $this->session->user();
		$problem = $me === null ? 'Log in again.'
			: OwnPassword::problem($this->throttle, $this->users, (int) $me->id, (string) $me->loginName, $password, $clientIp);

		if ($problem !== null)
			{
			throw ModuleRefused::one($problem, 'password');
			}
		}

	/**
	 * Run $work under the site's module lock.
	 *
	 * @template T
	 * @param \Closure():T $work
	 * @return T
	 * @throws ModuleRefused when another change holds the lock
	 */
	private function locked(\Closure $work): mixed
		{
		$pdo = $this->pdo();
		$got = $pdo->query("SELECT GET_LOCK(CONCAT(IFNULL(DATABASE(), ''), '.bfm_modules'), 0)")->fetchColumn();

		if ((int) $got !== 1)
			{
			throw ModuleRefused::one('Another change to the site\'s modules is running. Try again in a minute.');
			}

		try
			{
			return $work();
			}
		finally
			{
			$pdo->query("SELECT RELEASE_LOCK(CONCAT(IFNULL(DATABASE(), ''), '.bfm_modules'))");
			}
		}

	/**
	 * The modules rows, by id.
	 *
	 * @return array<string,array{id:string,version:string,state:string,faults:?string,fingerprint:?string,tables_at:?string,uploaded_at:?string,draw_faults:int|string,draw_fault_text:?string,draw_fault_first:?string,draw_fault_latest:?string}>
	 */
	private function rows(): array
		{
		$out = [];

		foreach ($this->pdo()->query('SELECT `id`, `version`, `state`, `faults`, `fingerprint`, `tables_at`, `uploaded_at`, `draw_faults`,'
			. ' `draw_fault_text`, `draw_fault_first`, `draw_fault_latest` FROM `modules` ORDER BY `id`')->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$out[(string) $r['id']] = $r;
			}

		return $out;
		}

	/** @return array<string,true> modules on for this account */
	private function onHere(): array
		{
		$s = $this->pdo()->prepare('SELECT `module_id` FROM `account_modules` WHERE `account_id` = :a AND `on_at` IS NOT NULL'
			. ' AND `off_at` IS NULL');
		$s->execute(['a' => $this->tenant->accountId()]);

		return array_fill_keys(array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN)), true);
		}

	/**
	 * The settings and log lines the engine must know while checking: every
	 * ready module's, and every folder's in modules/ and in uploads, so any
	 * one of them can be checked in this request (ModuleCheck::startEngine;
	 * log lines since Part 11 step 21c, as the events reactions name).
	 *
	 * @return array{settings:list<string>,lines:list<string>}
	 */
	private function allWords(): array
		{
		if ($this->words !== null)
			{
			return $this->words;
			}

		$names = $this->registry->settingNames();
		$lines = $this->registry->eventLines();

		$add = function (string $dir, string $id) use (&$names, &$lines): void
			{
			$words = ModuleCheck::wordsOf($this->registry, $dir, $id);
			array_push($names, ...$words['settings']);
			array_push($lines, ...$words['lines']);
			};

		foreach ($this->registry->folders() as $id)
			{
			$add($this->registry->dir($id), $id);
			}

		foreach (@scandir($this->incomingDir()) ?: [] as $token)
			{
			if (preg_match(self::TOKEN, $token) !== 1)
				{
				continue;
				}

			// An upload's one module, or (Part 17 step 27e) each module of a
			// bundle's, in its own folder of the upload.
			foreach ([$this->incomingDir() . DIRECTORY_SEPARATOR . $token,
				$this->incomingDir() . DIRECTORY_SEPARATOR . $token . DIRECTORY_SEPARATOR . ModuleZip::BUNDLE_DIR] as $in)
				{
				foreach (@scandir($in) ?: [] as $id)
					{
					$dir = $in . DIRECTORY_SEPARATOR . $id;

					if (preg_match(ModuleManifest::MODULE_ID, $id) === 1 && is_dir($dir))
						{
						$add($dir, $id);
						}
					}
				}
			}

		$names = array_values(array_unique($names));
		sort($names, SORT_STRING);
		$lines = array_values(array_unique($lines));
		sort($lines, SORT_STRING);

		return $this->words = ['settings' => $names, 'lines' => $lines];
		}

	/**
	 * ModuleCheck::check() with the site's facts.
	 *
	 * M2 Part 2 step 2c: $carried (a bundle's modules, id => their folder in
	 * the upload) are read there in place of the site's folders, and every
	 * module on in any account is handed in, so an upload cannot take away a
	 * column one of them reads.
	 *
	 * @param array<string,array<string,mixed>> $rows
	 * @param array<string,string>              $carried
	 * @return array<string,mixed>
	 */
	private function checkFolder(string $dir, string $id, array $rows, ?string $newerThan, array $carried = []): array
		{
		$site = [];

		foreach ($rows as $rid => $r)
			{
			$site[(string) $rid] = ['version' => (string) $r['version'], 'state' => (string) $r['state']];
			}

		$words   = $this->allWords();
		$readers = [];

		foreach ($this->onAnywhere() as $other)
			{
			$readers[$other] = $carried[$other] ?? $this->registry->dir($other);
			}

		return ModuleCheck::check($this->registry, $dir, $id, $site, ModuleTables::applied($this->pdo(), $id), $newerThan,
			$this->platform->tableOptions(), $words['settings'], $words['lines'], $carried, $readers);
		}

	/**
	 * Every module on in any account of the site, by id (M2 Part 2 step 2c):
	 * the modules whose reads of another module's tables an upload must keep
	 * working. A module whose row says removed is left out.
	 *
	 * @return list<string>
	 */
	private function onAnywhere(): array
		{
		$out = [];

		foreach ($this->pdo()->query('SELECT DISTINCT am.`module_id` FROM `account_modules` am JOIN `modules` m ON m.`id` = am.`module_id`'
			. " WHERE am.`on_at` IS NOT NULL AND am.`off_at` IS NULL AND m.`state` <> 'removed' ORDER BY am.`module_id`")
			->fetchAll(\PDO::FETCH_COLUMN) as $mid)
			{
			if (preg_match(ModuleManifest::MODULE_ID, (string) $mid) === 1)
				{
				$out[] = (string) $mid;
				}
			}

		return $out;
		}

	/**
	 * Kinds a project on the site still has that the folder's module.json no
	 * longer declares (see PROJECT KINDS in the header), each a fault. [] when
	 * module.json does not read (its own faults say why).
	 *
	 * @param array<string,mixed> $check checkFolder()'s answer
	 * @return list<string>
	 */
	private function kindFaults(string $id, array $check): array
		{
		if ($this->kindsInUse === null || $check['manifest'] === null)
			{
			return [];
			}

		$kept = (array) ($check['manifest']['kinds'] ?? []);
		$out  = [];

		foreach (($this->kindsInUse)($id) as $kind => $n)
			{
			if (!isset($kept[$kind]))
				{
				$out[] = $id . '/module.json: `kinds` no longer has `' . $kind . '`, and ' . number_format($n) . ' '
					. ($n === 1 ? bfm_label('project', false, true, 0) . ' on the site is' : bfm_label('project', true, true, 0) . ' on the site are') . ' of that kind. Keep the kind, or make '
					. ($n === 1 ? 'it a plain ' . bfm_label('project', false, true, 0) . ' on its' : 'them plain ' . bfm_label('project', true, true, 0) . ' on their') . ' Setup page first.';
				}
			}

		return $out;
		}

	/** @throws ModuleRefused with the faults, then what it needs */
	private static function refuseIf(array $check): void
		{
		$all = array_merge($check['faults'], $check['needs']);

		if ($check['manifest'] === null && $all === [])
			{
			$all[] = 'Its module.json does not read.';
			}

		if ($all !== [])
			{
			throw new ModuleRefused($all);
			}
		}

	/** @return array<string,string> step name => mark */
	private function marks(array $check): array
		{
		$out = [];

		foreach ($check['steps'] as $step)
			{
			$out[$step['name']] = $step['mark'];
			}

		return $out;
		}

	/**
	 * The modules row, written whole. $uploaded: whether the site wrote the
	 * folder (uploaded_at, which removal reads); $tables: set tables_at now.
	 *
	 * @param list<string>|null $faults
	 */
	private function saveRow(string $id, string $version, string $state, ?array $faults, ?string $fingerprint, bool $uploaded,
		bool $tables): void
		{
		$this->pdo()->prepare(
			'INSERT INTO `modules` (`id`, `version`, `state`, `faults`, `fingerprint`, `tables_at`, `uploaded_at`, `created_at`, `updated_at`)'
			. ' VALUES (:id, :v, :s, :f, :fp, ' . ($tables ? 'NOW()' : 'NULL') . ', ' . ($uploaded ? 'NOW()' : 'NULL') . ', NOW(), NOW())'
			. ' ON DUPLICATE KEY UPDATE `version` = VALUES(`version`), `state` = VALUES(`state`), `faults` = VALUES(`faults`),'
			. ' `fingerprint` = VALUES(`fingerprint`),'
			// Part 6 step 15: files checked and ready start with no drawing faults.
			. ($state === 'ready' ? ' `draw_faults` = 0, `draw_fault_text` = NULL, `draw_fault_first` = NULL, `draw_fault_latest` = NULL,' : '')
			. ' `tables_at` = ' . ($tables ? 'VALUES(`tables_at`)' : '`tables_at`') . ','
			. ' `uploaded_at` = ' . ($uploaded ? 'IFNULL(`uploaded_at`, VALUES(`uploaded_at`))' : '`uploaded_at`') . ','
			. ' `updated_at` = NOW()'
		)->execute([
			'id' => $id,
			'v'  => $version,
			's'  => $state,
			'f'  => $faults === null ? null : implode("\n", $faults),
			'fp' => $fingerprint,
			]);
		}

	/**
	 * E2 Part 4 (a Linux trial, 12-07): a server where the web server's user
	 * may not write modules/ (INSTALL.md had named only config and storage)
	 * made the tables, then failed the move and said to close open files.
	 * Now refused first, naming the real cause; nothing is changed.
	 *
	 * @throws ModuleRefused
	 */
	private function refuseUnwritableModules(string $id): void
		{
		$base = dirname($this->registry->dir($id));

		if (is_dir($base) && is_writable($base))
			{
			return;
			}

		throw ModuleRefused::one('The web server may not write to the modules/ folder on the server, so `' . $id . '` cannot be put' // word: a folder on the server
			. ' there. Whoever runs the server gives modules/ and public/modules/ to the web server\'s user (as config/ and storage/);' // word: folders on the server
			. ' then upload it again. Nothing on the site was changed.');
		}

	/**
	 * The files could not be moved in. Their tables are made, so the row is
	 * Faulty and the upload stays for another try.
	 *
	 * @param array<string,mixed>|null $row
	 * @return never
	 */
	private function movedFault(string $id, ?array $row, string $version): never
		{
		$why = 'The module\'s tables are made, but its files could not be moved into modules/' . $id . '/. Close anything that has' // word: the module's files on the server
			. ' a file in that folder open and confirm the upload again.'; // word: the module's files on the server

		$this->saveRow($id, $row === null ? $version : (string) $row['version'], 'faulty', [$why], $row['fingerprint'] ?? null,
			$row !== null && $row['uploaded_at'] !== null, false);

		throw ModuleRefused::one($why);
		}

	/**
	 * One module's line on the page.
	 *
	 * @param array<string,mixed>|null           $row
	 * @param array<string,array<string,mixed>> $rows
	 * @param array<string,true>                 $on
	 * @return array<string,mixed>
	 */
	private function describe(string $id, ?array $row, bool $folder, array $rows, array $on): array
		{
		$item = [
			'id'       => $id,
			'name'     => $id,
			'version'  => $row !== null ? (string) $row['version'] : '',
			'state'    => '',
			'words'    => '',
			'faults'   => [],
			'needs'    => [],
			'action'   => null,
			'on'       => isset($on[$id]),
			'switch'   => false,
			// Part 10 step 19c (P10-Q9 A): of its permissions, how many no
			// role here holds; counted only while it is on and ready.
			'unroled'  => 0,
			// Part 13 step 23e: grants its `roles` suggest that are not held
			// yet; counted only while it is on and ready.
			'suggest'  => 0,
			'uploaded' => $row !== null && $row['uploaded_at'] !== null,
			// Part 6 step 15 (P6-Q4 A): faults while drawing, or null.
			'drawn'    => $row !== null && ((int) $row['draw_faults'] > 0 || $row['draw_fault_text'] !== null) ? [
				'count'  => (int) $row['draw_faults'],
				'text'   => (string) $row['draw_fault_text'],
				'first'  => $row['draw_fault_first'] === null ? '' : substr((string) $row['draw_fault_first'], 0, 16) . ' UTC',
				'latest' => $row['draw_fault_latest'] === null ? '' : substr((string) $row['draw_fault_latest'], 0, 16) . ' UTC',
				] : null,
			];

		// Part 17 step 27d: a removal cut off part way; only "Remove from the
		// site" finishes it (no Accept: its tables are recorded and gone).
		if ($row !== null && $row['state'] === 'faulty' && str_starts_with((string) $row['faults'], ModuleRemover::REMOVING))
			{
			$item['name']   = $folder ? (string) ($this->registry->read($id)['manifest']['name'] ?? $id) : $id;
			$item['state']  = 'faulty';
			$item['words']  = 'Removing it stopped part way';
			$item['faults'] = [(string) $row['faults']];

			return $item;
			}

		if (!$folder)
			{
			$item['state']  = 'missing';
			$item['words']  = 'Its folder is not there'; // word: the module's folder on the server
			$item['faults'] = ['modules/' . $id . '/ is not on the server. Uploading the same version again is refused: copy its folder back (from the module\'s zip, or the modules folder in the bundle\'s zip), then click Accept the changed files.']; // word: the module's folder on the server

			return $item;
			}

		$walk = ModuleFolder::walk($this->registry->dir($id));
		$same = $row !== null && is_string($row['fingerprint']) && $walk['fingerprint'] !== null
			&& hash_equals($row['fingerprint'], $walk['fingerprint']);

		// Part 10 step 19a: tables made before the site added its own columns
		// to every module table wait for "Update its tables" (ModuleRegistry
		// draws nothing of the module until then).
		$missing = $same && $row['state'] === 'ready' ? ModuleTables::missingSiteSteps(ModuleTables::applied($this->pdo(), $id)) : [];

		if ($missing !== [])
			{
			$read           = $this->registry->read($id);
			$item['name']   = (string) ($read['manifest']['name'] ?? $id);
			$item['state']  = 'changed';
			$item['words']  = 'Needs updating';
			$item['action'] = 'Update its tables';
			$item['faults'] = ['Its tables (' . implode(', ', $missing) . ') were made before this version of BlueFusionMetrics added'
				. ' its own columns to every module table. It is not shown to anyone until its tables are updated.'];

			return $item;
			}

		if ($same && $row['state'] === 'ready')
			{
			$read          = $this->registry->read($id);
			$item['name']  = (string) ($read['manifest']['name'] ?? $id);
			$item['needs'] = $this->needsHere($read['manifest']['needs'] ?? [], $rows, $on, $id);
			$item['state'] = $item['needs'] === [] ? 'ready' : 'needs';
			$item['words'] = $item['needs'] === [] ? 'Ready' : 'Missing a module it needs';
			$item['switch'] = $read['manifest'] !== null;

			if ($item['on'] && $item['state'] === 'ready' && ($read['manifest']['permissions'] ?? []) !== [])
				{
				$item['unroled'] = count(self::unroled(array_map('strval', array_keys($read['manifest']['permissions'])),
					$this->held()));
				// Part 13 step 23e: what its suggested roles would still add.
				$item['suggest'] = ModuleSuggestedRoles::plan($read['manifest']['permissions'],
					$this->planRoles ??= ModuleSuggestedRoles::rolesFor($this->pdo(), $this->tenant->accountId()))['count'];
				}

			return $item;
			}

		if ($same && $row['state'] === 'faulty' && (string) $row['faults'] !== '')
			{
			$read           = $this->registry->read($id);
			$item['name']   = (string) ($read['manifest']['name'] ?? $id);
			$item['state']  = 'faulty';
			$item['words']  = 'Faulty';
			$item['faults'] = explode("\n", (string) $row['faults']);
			// Part 6 step 15: set Faulty while a page was drawn (a sheet that
			// stopped reading); Accept reads every sheet again.
			$item['action'] = str_starts_with((string) $row['faults'], ModuleFaults::DRAWN) ? 'Check it again' : 'Try its tables again';

			return $item;
			}

		$check = $this->cachedCheck($id, (string) $walk['fingerprint'], $rows);

		$item['name']    = $check['name'] !== '' ? $check['name'] : $id;
		$item['version'] = $check['version'] !== '' ? $check['version'] : $item['version'];

		if ($check['faults'] !== [])
			{
			$item['state']  = 'faulty';
			$item['words']  = 'Faulty';
			$item['faults'] = $check['faults'];

			return $item;
			}

		$needs = $this->needsOnSite($check['needsDeclared'], $rows);

		if ($needs !== [])
			{
			$item['state'] = 'needs';
			$item['words'] = 'Missing a module it needs';
			$item['needs'] = $needs;

			return $item;
			}

		if ($row === null || $row['state'] === 'removed')
			{
			$item['state']  = 'new';
			$item['words']  = $check['pending'] !== [] ? 'Needs its tables' : 'Not yet accepted';
			$item['action'] = $check['pending'] !== [] ? 'Make its tables' : 'Accept it';

			// Part 17 step 27d (P17-Q8 A): removed, and the site did not delete its folder.
			if ($row !== null)
				{
				$item['words']  = 'Removed; its folder is still on the server'; // word: the module's folder on the server
				$item['faults'] = ['It was removed from the site. Its folder is still at ' . $this->registry->dir($id) . ': delete it by' // word: the module's folder on the server
					. ' hand, or accept it to add the module back from it.'];
				}

			return $item;
			}

		$item['state']  = 'changed';
		$item['words']  = $check['pending'] !== [] ? 'Needs updating' : 'Its files changed since they were checked'; // word: the module's files on the server
		$item['action'] = $check['pending'] !== [] ? 'Update its tables' : 'Accept the changed files'; // word: the module's files on the server

		return $item;
		}

	/**
	 * Of $names, the ones no role holds, in their order (P10-Q9 A).
	 *
	 * @param list<string>       $names a module's permissions
	 * @param array<string,true> $held  heldByRoles()
	 * @return list<string>
	 */
	public static function unroled(array $names, array $held): array
		{
		return array_values(array_filter($names, static fn (string $name): bool => !isset($held[$name])));
		}

	/**
	 * Every permission a site role or a project role of the account holds
	 * (Limits are not roles: see the header). One query.
	 *
	 * @return array<string,true>
	 */
	public static function heldByRoles(\PDO $pdo, int $accountId): array
		{
		$s = $pdo->prepare('SELECT DISTINCT p.`permission` FROM `role_permissions` p'
			. ' JOIN `roles` r ON r.`id` = p.`role_id` AND r.`account_id` = p.`account_id`'
			. " WHERE p.`account_id` = :a AND r.`scope` IN ('site', 'project')");
		$s->execute(['a' => $accountId]);

		return array_fill_keys(array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN)), true);
		}

	/** @return array<string,true> heldByRoles() for this account, once a request */
	private function held(): array
		{
		return $this->held ??= self::heldByRoles($this->pdo(), $this->tenant->accountId());
		}

	/**
	 * The full check of a folder in modules/, kept under its fingerprint,
	 * the steps recorded for it and core's version (P5 note 8), and (M2 Part
	 * 10 step 10b) the site's modules as they stand: each row's version,
	 * state, fingerprint and tables, and the modules on anywhere. The check
	 * reads them (a module's `needs`, and its reads of a needed module's
	 * tables, M2 Part 2 step 2c), so a check kept from before a needed
	 * module was accepted or switched on is not shown after it: the folder's
	 * own key would not change, and the module stayed Faulty, with no Accept,
	 * once the module it reads was ready (found by m2-pages-check).
	 *
	 * @param array<string,array<string,mixed>> $rows
	 * @return array{name:string, version:string, faults:list<string>, pending:list<string>, needsDeclared:array<string,string>, points:list<string>}
	 */
	private function cachedCheck(string $id, string $fingerprint, array $rows): array
		{
		$applied = ModuleTables::applied($this->pdo(), $id);
		$site    = [];

		foreach ($rows as $rid => $r)
			{
			$site[] = $rid . ' ' . $r['version'] . ' ' . $r['state'] . ' ' . (is_string($r['fingerprint'] ?? null) ? bin2hex($r['fingerprint']) : '-')
				. ' ' . ($r['tables_at'] ?? '-');
			}

		$key     = self::CHECK_VERSION . '|' . bin2hex($fingerprint) . '|' . sha1(implode("\n", $applied)) . '|' . $this->coreVersion
			. '|' . sha1(implode(',', $this->allWords()['settings']) . '|' . implode(',', $this->allWords()['lines']))
			. '|' . sha1(implode("\n", $site) . '|' . implode(',', $this->onAnywhere()));
		$file    = $this->basePath . '/storage/cache/modules/' . $id . '.json';

		if (is_file($file))
			{
			$saved = json_decode((string) @file_get_contents($file), true);

			if (is_array($saved) && ($saved['key'] ?? null) === $key && is_array($saved['check'] ?? null))
				{
				return $saved['check'];
				}
			}

		$full  = $this->checkFolder($this->registry->dir($id), $id, $rows, null);
		$check = [
			'name'          => (string) ($full['manifest']['name'] ?? ''),
			'version'       => (string) ($full['manifest']['version'] ?? ''),
			'faults'        => $full['manifest'] === null && $full['faults'] === [] ? ['Its module.json does not read.'] : $full['faults'],
			'pending'       => $full['pending'],
			'needsDeclared' => $full['manifest']['needs'] ?? [],
			'points'        => $full['review']['points'] ?? [],
			];

		// Not kept when the engine could not start for this request: the
		// fault is about the request, not the files.
		if (!in_array('The sheet engine was already started in this request with other settings. Load the page again to check the module.',
			$check['faults'], true))
			{
			if (!is_dir(dirname($file)))
				{
				@mkdir(dirname($file), 0775, true);
				}

			@file_put_contents($file, json_encode(['key' => $key, 'check' => $check]), LOCK_EX);
			}

		return $check;
		}

	/**
	 * What a module still needs on the site (present, ready, new enough).
	 *
	 * @param array<string,string> $needs
	 * @param array<string,array<string,mixed>> $rows
	 * @return list<string>
	 */
	private function needsOnSite(array $needs, array $rows): array
		{
		$out = [];

		foreach ($needs as $other => $version)
			{
			$r = $rows[$other] ?? null;

			if ($r === null || $r['state'] !== 'ready')
				{
				$out[] = 'It needs `' . $other . '` (' . $version . ' or later), which is not ready on this site.';
				}
			elseif (ModuleManifest::compare((string) $r['version'], (string) $version) < 0)
				{
				$out[] = 'It needs `' . $other . '` ' . $version . ' or later; the site has ' . $r['version'] . '.';
				}
			}

		return $out;
		}

	/**
	 * For a ready module: what it needs that is missing on the site, or
	 * (when it is on here) not on here.
	 *
	 * @param array<string,string> $needs
	 * @param array<string,array<string,mixed>> $rows
	 * @param array<string,true> $on
	 * @return list<string>
	 */
	private function needsHere(array $needs, array $rows, array $on, string $id): array
		{
		$out = $this->needsOnSite($needs, $rows);

		if ($out === [] && isset($on[$id]))
			{
			foreach (array_keys($needs) as $other)
				{
				if (!isset($on[$other]))
					{
					$out[] = 'It needs `' . $other . '`, which is off, so it draws nothing until that is on.';
					}
				}
			}

		return $out;
		}

	/**
	 * An upload's folder, module id and details; 404 for a token that is not
	 * one, or is gone.
	 *
	 * @return array{0:string,1:string,2:array<string,mixed>}
	 */
	private function incoming(string $token): array
		{
		if (preg_match(self::TOKEN, $token) !== 1)
			{
			throw new NotFound();
			}

		$root = $this->incomingDir() . DIRECTORY_SEPARATOR . $token;
		$meta = json_decode((string) @file_get_contents($root . DIRECTORY_SEPARATOR . 'upload.json'), true);
		$id   = is_array($meta) ? (string) ($meta['id'] ?? '') : '';

		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1 || !is_dir($root . DIRECTORY_SEPARATOR . $id))
			{
			throw new NotFound();
			}

		return [$root . DIRECTORY_SEPARATOR . $id, $id, $meta];
		}

	private function incomingDir(): string
		{
		return $this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'modules-incoming';
		}

	/**
	 * assets/ copied to public/modules/<id>/ (section 5), replacing what was
	 * there. A sentence for the page when the site cannot write there, else
	 * null.
	 */
	private function copyAssets(string $id): ?string
		{
		$from = $this->registry->dir($id) . DIRECTORY_SEPARATOR . 'assets';
		$to   = $this->basePath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . $id;

		self::rmTree($to);

		if (!is_dir($from))
			{
			return null;
			}

		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST);

		if (!is_dir($to) && !@mkdir($to, 0775, true) && !is_dir($to))
			{
			return 'The site could not write to public/modules/' . $id . '/. Copy the module\'s assets/ folder there by hand.'; // word: a folder on the server
			}

		foreach ($it as $item)
			{
			$target = $to . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($from) + 1);

			$ok = $item->isDir() ? (is_dir($target) || @mkdir($target, 0775, true)) : @copy($item->getPathname(), $target);

			if (!$ok)
				{
				return 'The site could not write to public/modules/' . $id . '/. Copy the module\'s assets/ folder there by hand.'; // word: a folder on the server
				}
			}

		return null;
		}

	/** A folder the site wrote, and everything in it. */
	private static function rmTree(string $dir): void
		{
		if (!is_dir($dir) || is_link($dir))
			{
			return;
			}

		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($it as $item)
			{
			$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
			}

		@rmdir($dir);
		}
	}
