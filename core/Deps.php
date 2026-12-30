<?php
declare(strict_types=1);

namespace Bfm\Core;

use Bfm\Core\Auth\AccountService;
use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\CurrentUser;
use Bfm\Core\Auth\LoginService;
use Bfm\Core\Auth\Passkey\PasskeyService;
use Bfm\Core\Auth\PasswordResetService;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Cron\CronTrigger;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Error\Logger;
use Bfm\Core\Files\FileLinkService;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\FileSettingsService;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Log\FeedService;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Notify\NotificationService;
use Bfm\Core\Permissions\AccessReport;
use Bfm\Core\Permissions\ActingForService;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Search\SearchService;
use Bfm\Core\Settings\SettingsService;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Template\Engine;

/**
 * The bridge between the machinery (classes) and the pages (functions).
 *
 * A page is a plain function -- home_show(Request $req, Deps $deps): Response.
 * It needs *some* shared machinery: the logger, the current account id, and
 * (from A2) the renderer and (from C1) repositories. Deps carries exactly those
 * and nothing more.
 *
 * The whole safety argument for "functions for pages" lives here (A1 Q0/Q3):
 *
 *   There is deliberately NO method that returns the raw PDO or the Connection.
 *   A page therefore cannot run an unfiltered, cross-account query -- not
 *   because a rule forbids it, but because the handle is not reachable from
 *   what the page was given. Data access will arrive as repositories
 *   (TenantRepository subclasses) whose every query is already account-scoped;
 *   those get added to Deps as the domain phases build them.
 *
 * Deps is built once per request by the kernel, from the container. It is
 * read-only: a page reads from it, it does not configure anything through it.
 *
 * Adding a capability here is a deliberate act. If a getter for something
 * dangerous (a raw connection, the container itself) ever seems necessary, that
 * is the signal the design is being bent -- stop and reconsider, do not add it.
 */
final class Deps
	{
	public function __construct(
		private readonly Logger $logger,
		private readonly TenantContext $tenant,
		private readonly Engine $view,
		private readonly SessionContext $session,
		private readonly LoginService $auth,
		private readonly AccountService $account,
		private readonly PasskeyService $passkeys,
		private readonly Mailer $mailer,
		private readonly CronTrigger $cron,
		private readonly PasswordResetService $passwordReset,
		private readonly ContactService $contact,
		private readonly Permissions $permissions,
		private readonly ActingForService $actingFor,
		private readonly RoleService $roles,
		private readonly MembershipService $members,
		private readonly AccessReport $access,
		private readonly ProjectService $projects,
		private readonly SettingsService $settings,
		private readonly ItemService $items,
		private readonly CommentService $comments,
		private readonly DiscussionService $discussions,
		private readonly FileService $files,
		private readonly FileLinkService $fileLinks,
		private readonly FileSettingsService $fileSettings,
		private readonly TagService $tags,
		private readonly FeedService $feed,
		private readonly NotificationService $notifications,
		private readonly SearchService $search,
		private readonly \Bfm\Core\Settings\AccountSettingsService $accountSettings,
		private readonly \Bfm\Core\People\PeopleService $people,
		private readonly \Bfm\Core\People\InvitationService $invitations,
		private readonly \Bfm\Core\Settings\SiteAdminService $siteAdmin,
		private readonly \Bfm\Core\People\PersonPages $personPages,
		private readonly \Bfm\Core\Modules\ModuleAdminService $modules,
		private readonly \Bfm\Core\Modules\ModuleSettingsService $moduleSettings,
		// M1 Part 6 step 14. Optional, so a Deps built by hand (a test) needs no change.
		private readonly ?\Bfm\Core\Modules\ModulePages $modulePages = null,
		// M1 Part 10 step 19d. Optional for the same reason.
		private readonly ?\Bfm\Core\Modules\ModuleBin $moduleBin = null,
		// M1 Part 14 step 24b. Optional for the same reason.
		private readonly ?\Bfm\Core\Words\WordsService $words = null,
		// M3 Part 6a. Optional for the same reason.
		private readonly ?\Bfm\Core\Settings\LookService $look = null,
		// U1 Part 1c. Optional for the same reason.
		private readonly ?\Bfm\Core\Help\HelpService $help = null,
		// UPD Part 2. Optional for the same reason.
		private readonly ?\Bfm\Core\Update\UpdateService $updates = null,
		// The site's own addresses, for the login page (12-30). Optional for the same reason.
		private readonly ?\Bfm\Core\Http\AllowedOrigins $origins = null,
	)
		{
		}

	public function log(): Logger
		{
		return $this->logger;
		}

	/**
	 * The template engine (A2). A page renders its HTML with it:
	 *   Response::html($deps->view()->render('home', [...]))
	 * Safe to hand over: it reads template files and runs them with only the
	 * data it is given; it holds no database handle and no container.
	 */
	public function view(): Engine
		{
		return $this->view;
		}

	/**
	 * The account (tenant) this request belongs to. Every page runs in the
	 * context of exactly one account; this is that account's id.
	 */
	public function accountId(): int
		{
		return $this->tenant->accountId();
		}

	/**
	 * The logged-in user, or null for a visitor (B1). Read-only facts only:
	 * no token, no form secret, no password hash. Throws if asked before the
	 * session middleware has run, rather than answering "nobody".
	 */
	public function user(): ?CurrentUser
		{
		return $this->session->user();
		}

	public function isLoggedIn(): bool
		{
		return $this->session->isLoggedIn();
		}

	/**
	 * Password login and logout (B1 step 5), for the login and logout pages.
	 *
	 * A deliberate addition. It is safe to hand to pages because of what it
	 * does NOT offer: no token, no form secret, no password hash, no way to
	 * act on another account. A successful attempt returns a LoginOutcome
	 * that puts the cookie on the response itself, so the token never
	 * passes through the page's hands.
	 */
	public function auth(): LoginService
		{
		return $this->auth;
		}

	/**
	 * The addresses the site takes forms from, its own first ("https://example.com"): the login page tells a person who has
	 * the site open at any other. Public facts; none for a Deps built by hand.
	 *
	 * @return list<string>
	 */
	public function siteOrigins(): array
		{
		return $this->origins?->all() ?? [];
		}

	/**
	 * The account pages' tool (B1 step 6): the user's logins, password,
	 * contact address, and (admins only) locked-out users.
	 *
	 * A deliberate addition. Safe because every method acts only on the
	 * logged-in user's own rows in this account, the lockout and reset-request
	 * methods require security.manage themselves (B3), and nothing it returns
	 * is a credential.
	 */
	public function account(): AccountService
		{
		return $this->account;
		}

	/**
	 * Passkeys (B1 step 10): the login button's two calls, and the logged-in
	 * user's own passkeys (add, list, rename, remove).
	 *
	 * A deliberate addition. Safe because it returns options (public by
	 * design: a challenge, the site's host, the user's own name) and plain
	 * lists with no key material or credential ids; adding needs the current
	 * password (Q-P2 A); every per-user method acts only on the logged-in
	 * user's rows in this account; a successful login comes back as a
	 * LoginOutcome that puts the cookie on the response itself.
	 */
	public function passkeys(): PasskeyService
		{
		return $this->passkeys;
		}

	/**
	 * Outgoing mail (B2 step 4): render a mail template and send it now
	 * (sendNow, for mail the visitor is waiting for) or queue it for the
	 * next sweep (queue, for notices).
	 *
	 * A deliberate addition. Safe because it only renders templates named
	 * "mail/..." and queues the result: it cannot read the queue, change
	 * the mail settings, or reach the database, and links in mail are built
	 * from app.url, never from the request.
	 */
	public function mail(): Mailer
		{
		return $this->mailer;
		}

	/**
	 * BFM Cron's trigger (B2 step 5), for the /cron/run page only.
	 *
	 * A deliberate addition. Safe because it offers exactly two things:
	 * whether pages trigger the sweep, and "run what is due". Nothing a
	 * page passes can choose a job, an account or a message, and it returns
	 * nothing.
	 */
	public function cron(): CronTrigger
		{
		return $this->cron;
		}

	/**
	 * Password reset by email (B2 step 7), for the public reset pages.
	 *
	 * A deliberate addition. Safe because it takes only a login name or a
	 * link secret and returns plain words: the reset mail goes to the
	 * user's own confirmed address, never one the visitor types; no hash,
	 * token or full address comes back; every query is scoped to this
	 * account; the daily limit is enforced inside it, not by the page.
	 */
	public function passwordReset(): PasswordResetService
		{
		return $this->passwordReset;
		}

	/**
	 * The contact address (B2 step 8): the logged-in user's Contact address
	 * page (change with the current password, remove, resend, cancel) and
	 * the public confirm and undo links.
	 *
	 * A deliberate addition. Safe because the page methods act only on the
	 * logged-in user's own row in this account and changing or removing a
	 * confirmed address needs the current password under the login lockout;
	 * the link methods act only on the user a live link belongs to; mail
	 * goes only to the address being confirmed or the old confirmed one; no
	 * link secret, hash or password hash comes back.
	 */
	public function contact(): ContactService
		{
		return $this->contact;
		}

	/**
	 * "May the person making this request do this, here?" (B3). Every page
	 * asks through this, never by reading a role or an Owner flag itself:
	 *   $deps->permissions()->require('item.any', $projectId);
	 *
	 * A deliberate addition. Safe because it answers only about the
	 * logged-in person (and, for project permissions, whom they are acting
	 * for), returns booleans and project ids, and changes nothing. Asking
	 * about anyone else goes through services that check roles.manage.
	 */
	public function permissions(): Permissions
		{
		return $this->permissions;
		}

	/**
	 * Acting for someone (B3 step 6, P-3 A): the menu of people, whom I act
	 * for now, start, stop, and noteProject() for project pages.
	 *
	 * A deliberate addition. Safe because it changes only the logged-in
	 * person's own login, only toward someone they are linked to who is
	 * active and not an Owner; site permissions never follow it; every
	 * change is logged; and the link is re-checked on every request.
	 */
	public function actingFor(): ActingForService
		{
		return $this->actingFor;
		}

	/**
	 * Roles, Limits and who holds them (B3 Part 2: the role editor and the
	 * "why" page's change controls).
	 *
	 * A deliberate addition. Safe because this one is built with Permissions
	 * as its guard: every method checks roles.manage (users.manage for links;
	 * an Owner for Owner changes) against the logged-in person before it
	 * reads or changes anything, refuses with a plain message where the rules
	 * say no, and logs every change in the same transaction. The bin tools'
	 * trusted copy (ToolAccess) cannot be made outside the command line.
	 */
	public function roles(): RoleService
		{
		return $this->roles;
		}

	/**
	 * Project members (B3 Part 2: the temporary members page; C1's project
	 * pages later).
	 *
	 * A deliberate addition. Safe for the same reason as roles(): checked
	 * against the logged-in person (members.view / members.manage in that
	 * project, as a member; roles.manage for a Limit lift; projects.join_any
	 * to join), and every change logged.
	 */
	public function members(): MembershipService
		{
		return $this->members;
		}

	/**
	 * "What can this person do, and why" (B3 Part 2). Read-only. Your own
	 * answers for anyone; anyone else's only with roles.manage.
	 */
	public function access(): AccessReport
		{
		return $this->access;
		}

	/**
	 * Projects (C1): the tree, the project page, making, changing, ending,
	 * moving, the bin and the switcher.
	 *
	 * A deliberate addition. Safe because it is built with Permissions as its
	 * guard: every read and change is checked on the server against the
	 * person making the request (a project they may not see answers 404),
	 * rules refuse with plain words, and every change is logged in the same
	 * transaction. Every query is account-scoped; the purger it holds is
	 * reached only after settings.manage is checked.
	 */
	public function projects(): ProjectService
		{
		return $this->projects;
		}

	/**
	 * Site settings (C1 P-2 B: the bin's day count; C8 adds the rest).
	 * Safe because every call checks settings.manage and logs each change.
	 */
	public function settings(): SettingsService
		{
		return $this->settings;
		}

	/**
	 * Items (C2): a project's items, the item page, adding, changing,
	 * assigning, marking done, ordering, the bin, moving.
	 *
	 * A deliberate addition. Safe for the same reasons as projects(): built
	 * with Permissions as its guard, every read and change is checked on the
	 * server against the person making the request (items they may not see
	 * answer 404), rules refuse with plain words, and every change is logged
	 * in the same transaction. Every query is account-scoped.
	 */
	public function items(): ItemService
		{
		return $this->items;
		}

	/**
	 * Comments (C3): the thread on an item or discussion, adding, changing,
	 * deleting and restoring a comment, closing, versions, counts, "N new".
	 *
	 * A deliberate addition. Safe for the same reasons as items(): built
	 * with Permissions as its guard, every read and change is checked on the
	 * server against the person making the request (comments they may not
	 * read answer 404), rules refuse with plain words, and every change is
	 * logged in the same transaction. Pages name a kind and an id; the thing
	 * itself is looked up by its own service, never taken from the page.
	 */
	public function comments(): CommentService
		{
		return $this->comments;
		}

	/**
	 * Discussions (C3, Q1 C): a project's titled threads: the list, the
	 * page, starting, changing, deleting, the bin, moving.
	 *
	 * A deliberate addition. Safe for the same reasons as items(): built
	 * with Permissions as its guard, checked on the server, refused in plain
	 * words, logged in the same transaction; the purger it holds is reached
	 * only after settings.manage is checked.
	 */
	public function discussions(): DiscussionService
		{
		return $this->discussions;
		}

	/**
	 * Files (C4): the files on an item, on a thread's comments, and on a
	 * project's Files page; uploading onto an item, with a comment, or
	 * free-standing.
	 *
	 * A deliberate addition. Safe for the same reasons as comments(): built
	 * with Permissions as its guard, every read and change is checked on the
	 * server against the person making the request (files they may not see
	 * answer 404), rules refuse in plain words, and every change is logged
	 * in the same transaction. Pages name a kind and an id, and pass uploads
	 * as UploadSource (PHP's own uploads only; a path on the server cannot
	 * be passed from a page). The stores, the saver and the storage folder
	 * stay machinery: no path, stored name or database handle comes back.
	 */
	public function files(): FileService
		{
		return $this->files;
		}

	/**
	 * No-login links (C4 step 10): a file's links page (list, make,
	 * withdraw) and the public /f/{code} page.
	 *
	 * A deliberate addition. Safe because making, listing and withdrawing
	 * are checked on the server against the person making the request, as
	 * files() is (the file seen, and "Change any file" in its project),
	 * refused in plain words, and logged in the same
	 * transaction; and open() takes only a code and the request's address
	 * and returns the one file that code was made for, after checking the
	 * link, the file, its place and its maker's sight of it, under the
	 * per-address limit. No code is kept: only its hash; no path, stored
	 * name or database handle comes back.
	 */
	public function fileLinks(): FileLinkService
		{
		return $this->fileLinks;
		}

	/**
	 * The Files and File kinds settings pages (C4 step 15).
	 *
	 * A deliberate addition. Safe because every method checks
	 * settings.manage against the person making the request before it
	 * reads or changes anything; settings are saved through the same
	 * SettingsService rules; a kind on the refuse list can never be added
	 * (FileKindRules::addable), a warning-list kind only with the second
	 * confirm; every change is logged in the same transaction. It returns
	 * sizes, counts and the scanner's state; no path, stored name or
	 * database handle.
	 */
	public function fileSettings(): FileSettingsService
		{
		return $this->fileSettings;
		}

	/**
	 * Tags (C5): a project's list (make, rename, recolor, delete), the tags
	 * on an item, discussion or file, and putting them on or taking them
	 * off.
	 *
	 * A deliberate addition. Safe for the same reasons as items(): built
	 * with Permissions as its guard, every read and change is checked on the
	 * server against the person making the request (tag.view to see,
	 * tag.manage to change; a project or thing they may not see answers
	 * 404), rules refuse in plain words, and every change is logged in the
	 * same transaction. Pages name a kind and an id; the thing is looked up
	 * by its own service (TagKinds), never taken from the page, and a tag
	 * from another project is refused by the service and by the database.
	 */
	public function tags(): TagService
		{
		return $this->tags;
		}

	/**
	 * The activity feeds and the Site log (C5 Part 3): a project's Activity
	 * tab and Recent activity, the home page's feed, the Site log.
	 *
	 * A deliberate addition. Safe because it only reads, and checks every
	 * entry against the person making the request when the page is shown:
	 * a project they may not see answers 404; an entry shows only where they
	 * may see its project and its kind of thing; admin entries and the Site
	 * log need log.view, and the Site log leaves out thing names and details
	 * for projects they may not see (P-4 B). It returns words and entry
	 * numbers; no database handle, and nothing the log does not already say.
	 */
	public function feed(): FeedService
		{
		return $this->feed;
		}

	/**
	 * Notifications (C6 Part 2): the top bar's count, the Notifications
	 * page, marking read when a thing is opened, Follow buttons, and the
	 * "Email me about" page.
	 *
	 * A deliberate addition. Safe because the list, the count and marking
	 * read act only on the logged-in person's own lines; follows and mail
	 * choices act only on the person whose rights the page uses (the one
	 * acted for, under the link B3 re-checks on every request); a follow is
	 * refused (404) for a thing that person may not see; every line is
	 * checked against its reader when shown; a change to mail choices is
	 * logged in the same transaction. It returns words, numbers and
	 * addresses inside the site; no database handle.
	 */
	public function notifications(): NotificationService
		{
		return $this->notifications;
		}

	/**
	 * Search (C7 Part 3): the /search page and the top bar's box.
	 *
	 * A deliberate addition. Safe because it only reads (what it writes is
	 * the search list, a copy rebuilt from the source tables), answers only
	 * about the person making the request (the one acted for, under B3's
	 * link), works out what may be found from Permissions on every search
	 * (a project they may not see answers 404), reads every result shown
	 * again from its own table and checks it again, never names another
	 * account, and keeps nothing of what was searched. It returns words,
	 * numbers and addresses inside the site; no database handle.
	 */
	public function search(): SearchService
		{
		return $this->search;
		}

	/**
	 * The General tab's site facts (C8 Q19 A): the site's name and time
	 * zone, and what only config.php holds.
	 *
	 * A deliberate addition. Safe because reading the tab and saving check
	 * settings.manage against the person making the request, the rules
	 * refuse in plain words, every change is logged in the same transaction,
	 * it acts only on this account's own row, and "Set on the server" carries
	 * no secret (the secret key is reported only as set or not).
	 */
	public function accountSettings(): \Bfm\Core\Settings\AccountSettingsService
		{
		return $this->accountSettings;
		}

	/**
	 * People (C8): adding and inviting people, the People list and a
	 * person's page, changing names, switching off and on, passwords,
	 * logins, passkeys, contact addresses, Owners and "responsible for".
	 *
	 * A deliberate addition. Safe because it is built with Permissions as
	 * its guard: every method checks users.manage against the logged-in
	 * person (never while acting for someone), only an Owner changes an
	 * Owner (and types their own password to make or remove one), nobody
	 * does to themselves what belongs on their own account pages, rules
	 * refuse in plain words, and every change is a security entry in the
	 * log, in the same transaction. The one exception is checked as
	 * strictly: the person responsible for someone (a link B3 made) may set
	 * that person's password and end their logins, and nothing else, never
	 * for an Owner. No password hash, token or link secret comes back.
	 */
	public function people(): \Bfm\Core\People\PeopleService
		{
		return $this->people;
		}

	/**
	 * The invitation link's page (C8 Q1 A), public: whether a link is live,
	 * and choosing a password with it.
	 *
	 * A deliberate addition. Safe because it takes only a link secret and
	 * the typed password, acts only on the person a live link in this
	 * account belongs to (active, invited, no password yet), uses the link
	 * up before anything changes, and returns words and a login outcome that
	 * puts the cookie on the response itself; no hash, token or address
	 * comes back.
	 */
	public function invitations(): \Bfm\Core\People\InvitationService
		{
		return $this->invitations;
		}

	/**
	 * The Mail and Search tabs (C8 Q20 A, Q21 A): the account's mail for the
	 * days it is kept, "Send again" for a failed one, the search list's
	 * state and Rebuild.
	 *
	 * A deliberate addition. Safe because every method checks
	 * settings.manage against the person making the request before it reads
	 * or changes anything; it reads only this account's mail rows and never
	 * their text (only whether it is kept); "Send again" only puts a failed
	 * mail back in the queue as it was written, to the address it was
	 * written for; Rebuild only marks the account's search list for the
	 * background build, as the command-line tool does; both changes are
	 * logged. No database handle comes back.
	 */
	public function siteAdmin(): \Bfm\Core\Settings\SiteAdminService
		{
		return $this->siteAdmin;
		}

	/**
	 * A person's page (C8 Q22 A): /people/{id}, and whether a name is a
	 * link to it.
	 *
	 * A deliberate addition. Safe because it answers only for the person
	 * making the request: their page shows a name and the projects the
	 * reader already shares with that person, and nothing else (no login
	 * name, address or last login); anyone who shares no project with them
	 * and lacks users.manage gets 404, as for a person who does not exist.
	 * No database handle comes back.
	 */
	public function personPages(): \Bfm\Core\People\PersonPages
		{
		return $this->personPages;
		}

	/**
	 * The Modules page (M1 Part 5 step 12). Owners of the first account
	 * only: every method answers 404 to anyone else. Adding, accepting and
	 * updating ask for the Owner's own password; every change is logged. No
	 * database handle or path comes back.
	 */
	public function modules(): \Bfm\Core\Modules\ModuleAdminService
		{
		return $this->modules;
		}

	/**
	 * Access > Updates and the Projects page's box (UPD Part 2).
	 *
	 * A deliberate addition. Safe because it answers only an Owner of the
	 * site's first account, not acting for anyone (404, or no box, to anyone
	 * else); it asks one fixed address, which no caller can choose, and takes
	 * only a notice signed with a release key; the switch is logged;
	 * installing needs that Owner's own password. No database handle, path
	 * or key comes back.
	 */
	public function updates(): \Bfm\Core\Update\UpdateService
		{
		return $this->updates ?? throw new \LogicException('This Deps was built without Updates.');
		}

	/**
	 * The Module settings tab (M1 Part 6 step 13, P6-Q2 A): the settings of
	 * each module on for this account. Safe because every read and save
	 * checks settings.manage and each change is logged.
	 */
	public function moduleSettings(): \Bfm\Core\Modules\ModuleSettingsService
		{
		return $this->moduleSettings;
		}

	/**
	 * A module's own pages (M1 Part 6 step 14, P6-Q3 A). Safe because it
	 * answers only for the person making the request: a project they may not
	 * see, a module not drawn for this account and a page module.json does not
	 * name answer 404; a page whose permission they lack answers 403. It gives
	 * back only the page's markup (drawn by the sheet engine, which reads only
	 * this account's rows), its title, the module's name and the project's
	 * header. No database handle or path comes back.
	 */
	public function modulePages(): \Bfm\Core\Modules\ModulePages
		{
		return $this->modulePages ?? throw new \LogicException('Deps was built without the module pages.');
		}

	/**
	 * Module rows in a project's bin (M1 Part 10 step 19d, P10-Q6 A). Safe
	 * because every read is held to the host's own bin condition (the rows
	 * the person could read were they not binned, this account's only),
	 * restore checks the table's remove permissions in the project, and
	 * "Delete for good" checks settings.manage; each change is logged. No
	 * database handle comes back, only rows' names, dates and ids.
	 */
	public function moduleBin(): \Bfm\Core\Modules\ModuleBin
		{
		return $this->moduleBin ?? throw new \LogicException('Deps was built without the module bin.');
		}

	/**
	 * The Words tab (M1 Part 14 step 24b, P14-Q7 A): the account's own words
	 * for its seven things. Safe because reading and saving check
	 * settings.manage against the person making the request, every word is
	 * checked before anything is saved, every change is logged in the same
	 * transaction, and it acts only on this account's rows. No database
	 * handle comes back. (Printing a word is bfm_label(), not this.)
	 */
	public function words(): \Bfm\Core\Words\WordsService
		{
		return $this->words ?? throw new \LogicException('Deps was built without the Words tab.');
		}

	/**
	 * The Look tab, Access > Look (M3 Part 6a, Q7 A): the installed themes
	 * and this account's choice of one. Safe because every method but
	 * mayUse() checks that the person making the request is an Owner of
	 * this account and not acting for anyone (403 otherwise), a theme is
	 * chosen only from the folders already on the server and only when
	 * every check passes (core/Template/ThemeCheck: nothing in a theme is
	 * run to check it), it writes nothing but this account's own setting,
	 * and each change is logged in the same transaction. No database
	 * handle or file path outside the themes' public folders comes back.
	 */
	public function look(): \Bfm\Core\Settings\LookService
		{
		return $this->look ?? throw new \LogicException('Deps was built without the Look tab.');
		}

	/**
	 * The user guide (U1 Part 1c; U1-QUESTIONS-PROPOSED.md, Answers). Safe
	 * because it only reads: core's help folder and the help/ folders of the
	 * modules on for this account, text files never run, drawn as Markdown
	 * with every typed character escaped. A visitor gets only the public
	 * topics; a topic of a module that is off is not there. No path or
	 * database handle comes back, only titles, addresses and drawn pages.
	 */
	public function help(): \Bfm\Core\Help\HelpService
		{
		return $this->help ?? throw new \LogicException('Deps was built without the help pages.');
		}

	// Intentionally absent, and to stay absent:
	//   pdo() / connection() / db()  -- pages never touch the raw handle
	//   container()                  -- pages never reach past what they are given
	//   session() / sessionRecord()  -- the token and form secret stay in machinery
	}
