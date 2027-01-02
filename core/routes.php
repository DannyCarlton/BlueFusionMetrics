<?php
declare(strict_types=1);

/**
 * Core route table.
 *
 * Returns a closure that registers the core routes on a Router. Modules will
 * register their own routes the same way once the module system (M1) exists.
 *
 * Starts deliberately small: just the home page. Real routes arrive with the
 * domain phases (projects in C1, and so on). The handler is a plain function
 * name; the page function lives in core/pages/ and is loaded by the kernel.
 */

use Bfm\Core\Auth\RequireLogin;
use Bfm\Core\Http\Router;

/**
 * @return \Closure(Router): void
 */
return static function (): \Closure
	{
	return static function (Router $r): void
		{
		// Handler is [file, function]: the kernel loads core/pages/<file> then
		// calls <function>. The file is relative to the pages directory the
		// kernel was given. Explicit over convention (matches the no-autowiring
		// stance) -- each route says exactly which file backs it.
		//
		// Public routes (no login): the home page (P-1 B) and the login pages.
		// Everything else goes inside the RequireLogin group below, so a new
		// route is protected unless someone deliberately puts it out here.
		$r->get('/', ['home.php', 'home_show'], 'home');

		$r->get('/login', ['auth.php', 'auth_login_form'], 'login');
		$r->post('/login', ['auth.php', 'auth_login'], 'login.submit');

		// Public too: an expired login's "Log out" should just land on the
		// home page, not bounce through the login form. POST only, and the
		// CSRF check applies, so another site cannot log anyone out.
		$r->post('/logout', ['auth.php', 'auth_logout'], 'logout');

		// Passkey login (B1 step 10, P-4 A): two script requests from the
		// login page's button. JSON answers; the CSRF check applies (the guest
		// secret, sent as X-CSRF-Token and _csrf).
		$r->post('/login/passkey/options', ['auth.php', 'auth_passkey_options'], 'login.passkey.options');
		$r->post('/login/passkey', ['auth.php', 'auth_passkey_login'], 'login.passkey');

		// Password reset by email (B2 step 7): public by nature. The request
		// form's POST is sent by form-send.js and answers JSON when asked
		// (P-1 B*). {token:token} refuses anything but a 43-character link
		// secret before the database is asked; GET never uses a link up.
		$r->get('/password/reset', ['auth.php', 'auth_reset_request_form'], 'password.reset');
		$r->post('/password/reset', ['auth.php', 'auth_reset_request'], 'password.reset.submit');
		$r->get('/password/reset/{token:token}', ['auth.php', 'auth_reset_form'], 'password.reset.link');
		$r->post('/password/reset/{token:token}', ['auth.php', 'auth_reset'], 'password.reset.link.submit');

		// Contact-address links (B2 step 8): public, the link is the proof. A
		// GET shows a button or form and never acts; the POST does the work.
		$r->get('/contact/confirm/{token:token}', ['auth.php', 'contact_confirm_form'], 'contact.confirm');
		$r->post('/contact/confirm/{token:token}', ['auth.php', 'contact_confirm'], 'contact.confirm.submit');
		$r->get('/contact/confirmed', ['auth.php', 'contact_confirmed'], 'contact.confirmed');
		$r->get('/contact/undo/{token:token}', ['auth.php', 'contact_undo_form'], 'contact.undo');
		$r->post('/contact/undo/{token:token}', ['auth.php', 'contact_undo'], 'contact.undo.submit');

		// Invitations (C8 Q1 A, Q2 A): public, the link is the proof. GET shows
		// the "Choose your password" form and changes nothing; the POST joins
		// and logs in (InvitationService).
		$r->get('/invite/{token:token}', ['people.php', 'invite_form'], 'invite');
		$r->post('/invite/{token:token}', ['people.php', 'invite_accept'], 'invite.submit');

		// BFM Cron's trigger (B2 step 5): called in the background by the
		// layout's cron.js, without cookies. Public by design: it takes no
		// input and only runs work already due; 404 in 'server' cron mode.
		$r->get('/cron/run', ['cron.php', 'cron_run'], 'cron.run');

		// No-login links (C4 step 10, Q14 B): public by nature, the code is
		// the proof. {code:linkcode} refuses anything but 32 letters and
		// digits before the database is asked. GET only: opening changes
		// nothing but the link's count and the log. FileLinkService checks
		// the link, the file and its maker, under a per-address limit.
		$r->get('/f/{code:linkcode}', ['files.php', 'file_link_open'], 'file.link.open');

		// The account's logo (M3 Part 6b, Q8 A): public, as the top bar it
		// is drawn in is on the login page too. {version} is the first 16 hex
		// characters of the picture's SHA-256, so a new logo has a new
		// address; anything but the current one is a 404 (LookService).
		$r->get('/look/logo/{version:slug}', ['settings-look.php', 'look_logo'], 'look.logo');

		// The accent color's stylesheet (M3 Part 6c, Q8 A): public, as every
		// page loads it after the theme's. {version} changes with the color,
		// the theme and the theme's files (SiteAccent); anything but the
		// current one is a 404.
		$r->get('/look/accent/{version:slug}', ['settings-look.php', 'look_accent'], 'look.accent');

		// The four colors' stylesheet (LOOK Part 6c): public, as the accent's.
		$r->get('/look/colors/{version:slug}', ['settings-look.php', 'look_colors'], 'look.colors');

		// "Stop these emails" (C6 section 7; Q13 A, P-6 A): public, the
		// signed link (?u=&k=&s=) is the proof. GET shows one button and
		// changes nothing (mail scanners open links). POST stops: from that
		// button, or from a mail program's own Unsubscribe button (RFC 8058,
		// the one POST CsrfMiddleware does not check). Undo is an ordinary
		// checked form.
		// The user guide (U1 Part 1c; U1-Q7 A): public, so the login page's
		// Help link works; HelpService gives a visitor the public topics only
		// and sends them to log in for any other.
		$r->get('/help', ['help.php', 'help_index'], 'help');
		$r->get('/help/{topic:slug}', ['help.php', 'help_topic'], 'help.topic');
		$r->get('/help/{module:module}/{topic:slug}', ['help.php', 'help_module_topic'], 'help.module.topic');

		$r->get('/mail/stop', ['notifications.php', 'mail_stop_form'], 'mail.stop');
		$r->post('/mail/stop', ['notifications.php', 'mail_stop'], 'mail.stop.submit');
		$r->post('/mail/stop/undo', ['notifications.php', 'mail_stop_undo'], 'mail.stop.undo');

		$r->group(['middleware' => [RequireLogin::class]], static function (Router $r): void
			{
			// Account pages (B1 step 6, plan section 6). All POSTs pass the
			// CSRF check. The lockout pair is admins only (P-8c A), enforced
			// in AccountService.
			$r->get('/account', ['account.php', 'account_index'], 'account');

			$r->get('/account/sessions', ['account.php', 'account_sessions'], 'account.sessions');
			$r->post('/account/sessions/{id:int}/end', ['account.php', 'account_session_end'], 'account.sessions.end');
			$r->post('/account/sessions/end-others', ['account.php', 'account_sessions_end_others'], 'account.sessions.end_others');

			$r->get('/account/password', ['account.php', 'account_password_form'], 'account.password');
			$r->post('/account/password', ['account.php', 'account_password'], 'account.password.submit');

			$r->get('/account/contact', ['account.php', 'account_contact_form'], 'account.contact');
			$r->post('/account/contact', ['account.php', 'account_contact'], 'account.contact.submit');
			// B2 step 8: resend is sent by form-send.js (P-1 B*); cancel is a
			// plain form. Neither needs the password: neither changes where
			// mail goes. Resend mails the address already waiting (pending,
			// or unconfirmed and in use); cancel only drops the pending one.
			$r->post('/account/contact/resend', ['account.php', 'account_contact_resend'], 'account.contact.resend');
			$r->post('/account/contact/cancel', ['account.php', 'account_contact_cancel'], 'account.contact.cancel');

			$r->get('/account/lockouts', ['account.php', 'account_lockouts'], 'account.lockouts');
			$r->post('/account/lockouts/unlock', ['account.php', 'account_unlock'], 'account.lockouts.unlock');
			// B2 step 9 (J4): clear a login name's reset requests for the day.
			// Admins only, enforced in AccountService like the unlock.
			$r->post('/account/lockouts/clear-resets', ['account.php', 'account_clear_resets'], 'account.lockouts.clear_resets');

			// Passkeys (B1 step 10). options and add are script requests with
			// JSON answers; options needs the current password (Q-P2 A).
			// rename and delete are plain forms.
			$r->get('/account/passkeys', ['account.php', 'account_passkeys'], 'account.passkeys');
			$r->post('/account/passkeys/options', ['account.php', 'account_passkey_options'], 'account.passkeys.options');
			$r->post('/account/passkeys', ['account.php', 'account_passkey_add'], 'account.passkeys.add');
			$r->post('/account/passkeys/{id:int}/rename', ['account.php', 'account_passkey_rename'], 'account.passkeys.rename');
			$r->post('/account/passkeys/{id:int}/delete', ['account.php', 'account_passkey_delete'], 'account.passkeys.delete');

			// Light or dark (M3 Part 3 step 3d, Q4 A): always one's own.
			$r->get('/account/look', ['account.php', 'account_look'], 'account.look');
			$r->post('/account/look', ['account.php', 'account_look_save'], 'account.look.save');
			// T1 (Danny 12-12): No thanks on the Projects page's tour box.
			$r->post('/tour/close', ['account.php', 'account_tour_close'], 'tour.close');
			// T1 Part 3: the tour's steps and example names, for tour.js (JSON; HelpService::tour()).
			$r->get('/tour/steps', ['help.php', 'help_tour_steps'], 'tour.steps');

			// "Email me about" (C6 section 6): one's own, or while acting for
			// someone, theirs (Q16 A). No person in the address: nobody can
			// open another person's page.
			$r->get('/account/notifications', ['notifications.php', 'account_notifications'], 'account.notifications');
			$r->post('/account/notifications', ['notifications.php', 'account_notifications_save'], 'account.notifications.save');

			// Notifications (C6 section 6): the list, the top bar's count
			// (JSON, asked every minute by notifications.js as a background
			// request), Mark all read. Always the logged-in person's own.
			$r->get('/notifications', ['notifications.php', 'notifications_index'], 'notifications');
			$r->get('/notifications/count', ['notifications.php', 'notifications_count'], 'notifications.count');
			$r->post('/notifications/read-all', ['notifications.php', 'notifications_read_all'], 'notifications.read_all');

			// Acting for someone (B3 step 13, P-3 A). ActingForService refuses
			// anyone the person is not responsible for.
			$r->get('/account/acting-for', ['account.php', 'account_acting_for'], 'account.acting_for');
			$r->post('/account/acting-for', ['account.php', 'account_acting_for_start'], 'account.acting_for.start');
			$r->post('/account/acting-for/stop', ['account.php', 'account_acting_for_stop'], 'account.acting_for.stop');
			// C8 Q8 A: the person responsible for someone sets their password
			// or ends their logins. PeopleService checks the link.
			$r->get('/account/acting-for/{user:int}/password', ['people.php', 'child_password_form'], 'account.acting_for.password');
			$r->post('/account/acting-for/{user:int}/password', ['people.php', 'child_password'], 'account.acting_for.password.submit');
			$r->post('/account/acting-for/{user:int}/end-logins', ['people.php', 'child_end_logins'], 'account.acting_for.end_logins');

			// B3 Part 2 (plan sections 9-11). Every permission is checked by the
			// service each page calls (roles.manage for the editor; own answers
			// or roles.manage for /admin/access; members.view / members.manage
			// as a member for the members page), never by the route.
			$r->get('/admin', ['admin.php', 'admin_index'], 'admin');

			// A person's page (C8 Q22 A, section 10): anyone who shares a
			// project with them, and users.manage; PersonPages decides, and
			// anyone else gets 404.
			$r->get('/people/{id:int}', ['people.php', 'person_profile'], 'person.page');

			// People (C8 Q6 A). users.manage (and the Q7 rule) checked by
			// PeopleService on every one; Owners only for /owner. "new" cannot
			// clash with {id:int}.
			$r->get('/admin/people', ['people.php', 'people_index'], 'admin.people');
			$r->get('/admin/people/new', ['people.php', 'people_new_form'], 'admin.people.new');
			$r->post('/admin/people/new', ['people.php', 'people_create'], 'admin.people.create');
			$r->get('/admin/people/{id:int}', ['people.php', 'person_show'], 'admin.person');
			$r->post('/admin/people/{id:int}/details', ['people.php', 'person_details'], 'admin.person.details');
			$r->post('/admin/people/{id:int}/switch-off', ['people.php', 'person_switch_off'], 'admin.person.switch_off');
			$r->post('/admin/people/{id:int}/switch-on', ['people.php', 'person_switch_on'], 'admin.person.switch_on');
			$r->get('/admin/people/{id:int}/password', ['people.php', 'person_password_form'], 'admin.person.password');
			$r->post('/admin/people/{id:int}/password', ['people.php', 'person_password'], 'admin.person.password.submit');
			$r->post('/admin/people/{id:int}/reset-link', ['people.php', 'person_reset_link'], 'admin.person.reset_link');
			$r->post('/admin/people/{id:int}/end-logins', ['people.php', 'person_end_logins'], 'admin.person.end_logins');
			$r->post('/admin/people/{id:int}/passkeys/{passkey:int}/remove', ['people.php', 'person_passkey_remove'], 'admin.person.passkey_remove');
			$r->post('/admin/people/{id:int}/invite-again', ['people.php', 'person_invite_again'], 'admin.person.invite_again');
			$r->get('/admin/people/{id:int}/contact', ['people.php', 'person_contact_form'], 'admin.person.contact');
			$r->post('/admin/people/{id:int}/contact', ['people.php', 'person_contact'], 'admin.person.contact.submit');
			$r->get('/admin/people/{id:int}/owner', ['people.php', 'person_owner_form'], 'admin.person.owner');
			$r->post('/admin/people/{id:int}/owner', ['people.php', 'person_owner'], 'admin.person.owner.submit');
			$r->post('/admin/people/{id:int}/links', ['people.php', 'person_links'], 'admin.person.links');
			// C8 Part 3 (Q10 A, section 7): Remove personal details, the name
			// typed in to confirm. PeopleService checks it all.
			$r->get('/admin/people/{id:int}/remove', ['people.php', 'person_remove_form'], 'admin.person.remove.form');
			$r->post('/admin/people/{id:int}/remove', ['people.php', 'person_remove'], 'admin.person.remove');

			$r->get('/admin/roles', ['admin.php', 'admin_roles'], 'admin.roles');
			$r->get('/admin/roles/new', ['admin.php', 'admin_role_new'], 'admin.roles.new');
			$r->post('/admin/roles/new', ['admin.php', 'admin_role_create'], 'admin.roles.create');
			$r->get('/admin/roles/{id:int}', ['admin.php', 'admin_role_edit'], 'admin.roles.edit');
			$r->post('/admin/roles/{id:int}', ['admin.php', 'admin_role_update'], 'admin.roles.update');
			$r->get('/admin/roles/{id:int}/delete', ['admin.php', 'admin_role_delete_form'], 'admin.roles.delete_form');
			$r->post('/admin/roles/{id:int}/delete', ['admin.php', 'admin_role_delete'], 'admin.roles.delete');
			// M1 Part 13 step 23e (P13-Q12 A): a module's suggested roles, the
			// review and its one confirm. The Modules page's check (Owners of
			// the first account; the module on here and Ready, else 404), then
			// roles.manage, both by the services. "suggested" cannot clash
			// with {id:int}.
			$r->get('/admin/roles/suggested/{module:module}', ['admin.php', 'admin_roles_suggested'], 'admin.roles.suggested');
			$r->post('/admin/roles/suggested/{module:module}', ['admin.php', 'admin_roles_suggested_add'], 'admin.roles.suggested.add');

			$r->get('/admin/access', ['admin.php', 'admin_access'], 'admin.access');
			$r->post('/admin/access/site-roles', ['admin.php', 'admin_access_site_roles'], 'admin.access.site_roles');
			$r->post('/admin/access/limit', ['admin.php', 'admin_access_limit'], 'admin.access.limit');

			// The administrator's list of every project (B3; C1 links it to
			// the project pages). The members pages moved under /projects.
			$r->get('/admin/projects', ['admin.php', 'admin_projects'], 'admin.projects');

			// The Site log (C5 Q8 B): log.view, checked by FeedService. Reading
			// it is not logged (it is reading, like every other page).
			$r->get('/admin/log', ['feed.php', 'feed_site'], 'admin.log');

			// Site settings (C1 P-2 B: the bin's day count; C8 adds the rest).
			// settings.manage, checked by SettingsService.
			$r->get('/admin/settings', ['admin.php', 'admin_settings'], 'admin.settings');
			$r->post('/admin/settings', ['admin.php', 'admin_settings_save'], 'admin.settings.save');

			// Files settings (C4 step 15, plan section 9): two more tabs of the
			// Access area. settings.manage, checked by FileSettingsService.
			// GET .../add only shows the warning and second confirm; adding is
			// the POST. Kinds travel in the form or the query, never the path.
			$r->get('/admin/settings/files', ['settings-files.php', 'settings_files'], 'admin.settings.files');
			$r->post('/admin/settings/files', ['settings-files.php', 'settings_files_save'], 'admin.settings.files.save');
			$r->get('/admin/settings/file-kinds', ['settings-files.php', 'settings_file_kinds'], 'admin.settings.file_kinds');
			$r->post('/admin/settings/file-kinds/starting', ['settings-files.php', 'settings_file_kinds_starting'], 'admin.settings.file_kinds.starting');
			$r->get('/admin/settings/file-kinds/add', ['settings-files.php', 'settings_file_kind_add_form'], 'admin.settings.file_kinds.add_form');
			$r->post('/admin/settings/file-kinds/add', ['settings-files.php', 'settings_file_kind_add'], 'admin.settings.file_kinds.add');
			$r->post('/admin/settings/file-kinds/remove', ['settings-files.php', 'settings_file_kind_remove'], 'admin.settings.file_kinds.remove');

			// The Logins tab (C8 Q16 A, plan section 3): login lengths, the
			// lockout, emailed links. settings.manage, checked by SettingsService.
			$r->get('/admin/settings/logins', ['settings-logins.php', 'settings_logins'], 'admin.settings.logins');
			$r->post('/admin/settings/logins', ['settings-logins.php', 'settings_logins_save'], 'admin.settings.logins.save');

			// The Mail and Search tabs (C8 Q20 A, Q21 A, section 9).
			// settings.manage, checked by SiteAdminService. Send again is one
			// failed mail of this account; Rebuild only marks the search list
			// for the background build.
			$r->get('/admin/settings/mail', ['settings-mail.php', 'settings_mail'], 'admin.settings.mail');
			$r->post('/admin/settings/mail/{id:int}/resend', ['settings-mail.php', 'settings_mail_resend'], 'admin.settings.mail.resend');
			$r->get('/admin/settings/search', ['settings-mail.php', 'settings_search'], 'admin.settings.search');
			$r->post('/admin/settings/search/rebuild', ['settings-mail.php', 'settings_search_rebuild'], 'admin.settings.search.rebuild');

			// The Words tab (M1 Part 14 step 24b, P14-Q7 A): the account's own
			// words. settings.manage, checked by WordsService.
			$r->get('/admin/settings/words', ['settings-words.php', 'settings_words'], 'admin.settings.words');
			$r->post('/admin/settings/words', ['settings-words.php', 'settings_words_save'], 'admin.settings.words.save');

			// The Look tab (M3 Part 6a, Q7 A): the installed themes and this
			// account's choice of one. Owners of this account only, not while
			// acting for anyone; checked by LookService (403).
			$r->get('/admin/settings/look', ['settings-look.php', 'settings_look'], 'admin.settings.look');
			$r->post('/admin/settings/look', ['settings-look.php', 'settings_look_save'], 'admin.settings.look.save');

			// LOOK Part 6c: four colors not saved yet: a sample page drawn in them, and their stylesheet
			// (an Owner only, as the tab). {four}: "ffd91f-236c16-236c16-ffd91f".
			$r->get('/admin/settings/look/sample/{four:slug}', ['settings-look.php', 'settings_look_sample'], 'admin.settings.look.sample');
			$r->get('/admin/settings/look/try/{four:slug}', ['settings-look.php', 'settings_look_try'], 'admin.settings.look.try');
			// LOOK Part 6e: the same sample in any installed theme ({name}: ThemeCheck's rule for a theme's name is
			// asked by LookService), for a theme that brings no picture; an Owner only.
			$r->get('/admin/settings/look/theme/{name:[a-z0-9_-]+}', ['settings-look.php', 'settings_look_theme'], 'admin.settings.look.theme');

			// The Module settings tab (M1 Part 6 step 13, P6-Q2 A): the settings
			// of each module on for this account. settings.manage, checked by
			// ModuleSettingsService. Not the Modules tab below (Owners only).
			$r->get('/admin/settings/modules', ['settings-modules.php', 'settings_modules'], 'admin.settings.modules');
			$r->post('/admin/settings/modules', ['settings-modules.php', 'settings_modules_save'], 'admin.settings.modules.save');

			// Updates (UPD Part 2). Owners of the first account only:
			// UpdateService answers 404 to anyone else.
			$r->get('/admin/updates', ['updates.php', 'updates_index'], 'admin.updates');
			$r->post('/admin/updates/check', ['updates.php', 'updates_check'], 'admin.updates.check');
			$r->post('/admin/updates/install', ['updates.php', 'updates_install'], 'admin.updates.install');
			$r->post('/admin/updates/back', ['updates.php', 'updates_back'], 'admin.updates.back');
			$r->post('/admin/updates/switch', ['updates.php', 'updates_switch'], 'admin.updates.switch');

			// The Modules tab (M1 Part 5 step 12; P5-Q2 A, P5-Q5 A, P5-Q6 A).
			// Owners of the first account only: ModuleAdminService answers 404
			// to anyone else. {token} is 32 hex characters; {id} a module id.
			$r->get('/admin/modules', ['modules.php', 'modules_index'], 'admin.modules');
			$r->post('/admin/modules/upload', ['modules.php', 'modules_upload'], 'admin.modules.upload');
			$r->get('/admin/modules/review/{token}', ['modules.php', 'modules_review'], 'admin.modules.review');
			$r->post('/admin/modules/review/{token}', ['modules.php', 'modules_confirm'], 'admin.modules.confirm');
			$r->post('/admin/modules/review/{token}/discard', ['modules.php', 'modules_discard'], 'admin.modules.discard');
			$r->get('/admin/modules/accept/{id}', ['modules.php', 'modules_accept_form'], 'admin.modules.accept_form');
			$r->post('/admin/modules/accept/{id}', ['modules.php', 'modules_accept'], 'admin.modules.accept');
			$r->post('/admin/modules/on/{id}', ['modules.php', 'modules_on'], 'admin.modules.on');
			$r->post('/admin/modules/off/{id}', ['modules.php', 'modules_off'], 'admin.modules.off');
			// Part 6 step 15 (P6-Q4 A): a module's count of faults while drawing,
			// back to none. Owners of the first account, as the rest of the tab.
			$r->post('/admin/modules/clear/{id}', ['modules.php', 'modules_clear'], 'admin.modules.clear');
			// Part 17 step 27b (P17-Q4 A, Q5 A): what a module holds for this
			// account, and its download after the Owner's own password.
			$r->get('/admin/modules/data/{id}', ['modules.php', 'modules_data'], 'admin.modules.data');
			$r->post('/admin/modules/data/{id}', ['modules.php', 'modules_data_download'], 'admin.modules.data.download');
			// Part 17 step 27c (P17-Q1 A to Q3 A, Q5 A, Q7 A): "Delete its data",
			// and "Finish deleting" one cut off part way. GET lists what goes and
			// why it cannot run yet; the POST deletes, after the name and password.
			$r->get('/admin/modules/delete/{id}', ['modules.php', 'modules_delete_form'], 'admin.modules.delete_form');
			$r->post('/admin/modules/delete/{id}', ['modules.php', 'modules_delete'], 'admin.modules.delete');
			// Part 17 step 27d (P17-Q3 A, Q8 A): "Remove from the site". GET lists
			// what goes and why it cannot run yet; the POST removes, after the
			// Owner's own password.
			$r->get('/admin/modules/remove/{id}', ['modules.php', 'modules_remove_form'], 'admin.modules.remove_form');
			$r->post('/admin/modules/remove/{id}', ['modules.php', 'modules_remove'], 'admin.modules.remove');

			// Part 17 step 27d2 (P17-Q13 A, Q14 A): a backup removal kept. The GET
			// shows what it holds and what restoring would put back; each POST asks
			// the Owner's own password.
			$r->get('/admin/modules/removed/{backup}', ['modules.php', 'modules_backup'], 'admin.modules.backup');
			$r->post('/admin/modules/removed/{backup}/restore', ['modules.php', 'modules_backup_restore'], 'admin.modules.backup_restore');
			$r->post('/admin/modules/removed/{backup}/download', ['modules.php', 'modules_backup_download'], 'admin.modules.backup_download');
			$r->post('/admin/modules/removed/{backup}/delete', ['modules.php', 'modules_backup_delete'], 'admin.modules.backup_delete');

			// Part 17 step 27e (P17-Q9 A to Q12 A): a bundle. The upload is checked
			// and unpacked; the GET reviews what it would change here, a tick box
			// per change; the POST applies the ticked ones, after the Owner's own
			// password. {token} is 32 hex characters, as an upload's.
			$r->post('/admin/modules/bundle', ['modules.php', 'modules_bundle_upload'], 'admin.modules.bundle_upload');
			$r->get('/admin/modules/bundle/{token}', ['modules.php', 'modules_bundle'], 'admin.modules.bundle');
			$r->post('/admin/modules/bundle/{token}', ['modules.php', 'modules_bundle_apply'], 'admin.modules.bundle_apply');
			// M2 Part 9 step 9b: the starting content, the step after the apply.
			$r->post('/admin/modules/bundle/{token}/content', ['modules.php', 'modules_bundle_content'], 'admin.modules.bundle_content');
			$r->post('/admin/modules/bundle/{token}/discard', ['modules.php', 'modules_bundle_discard'], 'admin.modules.bundle_discard');

			// Projects (C1-BUILDPLAN.md sections 8-10). Every check is made by
			// ProjectService / MembershipService; a project the person may not
			// see answers 404 on every one of these. The fixed words (new,
			// archived, bin, switcher) cannot clash with {id:int}.
			//
			// /activity: the feed across every project the person sees (C5
			// Q9 B); the home page shows its latest lines. FeedService checks.
			$r->get('/activity', ['feed.php', 'feed_all'], 'activity');

			// Search (C7 Q11 A, Q14 A): anyone logged in; GET, so a search can be
			// bookmarked. SearchService works out what the person may find on
			// every search (a project they may not see answers 404). Nothing
			// of a search is kept.
			$r->get('/search', ['search.php', 'search_page'], 'search');
			$r->get('/projects', ['projects.php', 'projects_index'], 'projects');
			$r->get('/projects/archived', ['projects.php', 'projects_archived'], 'projects.archived');
			$r->get('/projects/bin', ['projects.php', 'projects_bin'], 'projects.bin');
			$r->get('/projects/switcher', ['projects.php', 'projects_switcher'], 'projects.switcher');
			$r->get('/projects/new', ['projects.php', 'project_new_form'], 'projects.new');
			$r->post('/projects/new', ['projects.php', 'project_create'], 'projects.create');

			$r->get('/projects/{id:int}', ['projects.php', 'project_show'], 'project');
			$r->get('/projects/{id:int}/edit', ['projects.php', 'project_edit_form'], 'project.edit');
			$r->post('/projects/{id:int}/edit', ['projects.php', 'project_update'], 'project.update');
			$r->post('/projects/{id:int}/status', ['projects.php', 'project_status'], 'project.status');
			$r->get('/projects/{id:int}/setup', ['projects.php', 'project_setup_form'], 'project.setup');
			$r->post('/projects/{id:int}/setup', ['projects.php', 'project_setup'], 'project.setup.save');

			// Q5 A: each GET lists what the action reaches; the POST does it.
			foreach (['complete', 'reopen', 'archive', 'unarchive', 'delete'] as $action)
				{
				$r->get('/projects/{id:int}/' . $action, ['projects.php', 'project_' . $action . '_form'], 'project.' . $action . '.form');
				$r->post('/projects/{id:int}/' . $action, ['projects.php', 'project_' . $action], 'project.' . $action);
				}

			$r->post('/projects/{id:int}/restore', ['projects.php', 'project_restore'], 'project.restore');
			$r->get('/projects/{id:int}/purge', ['projects.php', 'project_purge_form'], 'project.purge.form');
			$r->post('/projects/{id:int}/purge', ['projects.php', 'project_purge'], 'project.purge');

			$r->get('/projects/{id:int}/move', ['projects.php', 'project_move_form'], 'project.move.form');
			$r->post('/projects/{id:int}/move/review', ['projects.php', 'project_move_review'], 'project.move.review');
			$r->post('/projects/{id:int}/move', ['projects.php', 'project_move'], 'project.move');

			// Copy project (C2 plan section 11): the choices page, then one POST.
			// Any project the person may see, archived ones included.
			$r->get('/projects/{id:int}/copy', ['projects.php', 'project_copy_form'], 'project.copy.form');
			$r->post('/projects/{id:int}/copy', ['projects.php', 'project_copy'], 'project.copy');

			// The Activity tab (C5 Q9 B, Q10 B): this project and the
			// sub-projects the person sees; ?only=1 this project only; ?all=1
			// admin entries too, for log.view (Q7 C). FeedService checks.
			$r->get('/projects/{id:int}/activity', ['feed.php', 'feed_project'], 'project.activity');

			// Members (replaces B3's temporary page under /admin).
			$r->get('/projects/{id:int}/members', ['projects.php', 'project_members'], 'project.members');
			$r->post('/projects/{id:int}/members/add', ['projects.php', 'project_member_add'], 'project.members.add');
			$r->post('/projects/{id:int}/members/add-login', ['projects.php', 'project_member_add_login'], 'project.members.add_login');
			$r->post('/projects/{id:int}/members/{user:int}/role', ['projects.php', 'project_member_role'], 'project.members.role');
			$r->post('/projects/{id:int}/members/{user:int}/remove', ['projects.php', 'project_member_remove'], 'project.members.remove');
			$r->post('/projects/{id:int}/members/{user:int}/restore', ['projects.php', 'project_member_restore'], 'project.members.restore');
			$r->post('/projects/{id:int}/members/{user:int}/add-back', ['projects.php', 'project_member_add_back'], 'project.members.add_back');
			$r->post('/projects/{id:int}/members/{user:int}/lift', ['projects.php', 'project_member_lift'], 'project.members.lift');
			$r->post('/projects/{id:int}/members/{user:int}/restore-limit', ['projects.php', 'project_member_restore_limit'], 'project.members.restore_limit');
			$r->post('/projects/{id:int}/visibility', ['projects.php', 'project_visibility'], 'project.visibility');
			$r->post('/projects/{id:int}/join', ['projects.php', 'project_join'], 'project.join');

			// Follow buttons (C6 section 6, Q2 A): follow=1 or 0. Each
			// thing's own service is asked first (404 as its page);
			// NotificationService checks again and writes the follow.
			$r->post('/projects/{id:int}/follow', ['notifications.php', 'project_follow'], 'project.follow');
			$r->post('/projects/{id:int}/items/{item:int}/follow', ['notifications.php', 'item_follow'], 'item.follow');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/follow', ['notifications.php', 'discussion_follow'], 'discussion.follow');
			$r->post('/projects/{id:int}/files/{file:int}/follow', ['notifications.php', 'file_follow'], 'file.follow');

			// Items (C2-BUILDPLAN.md section 8). Every check is made by
			// ItemService; an item the person may not see, or one whose address
			// names another project, answers 404. "new" and "order" cannot clash
			// with {item:int}. Done and reopen are one click (POST) when they
			// reach nothing else; their GET lists what follows first (Q5 A).
			$r->get('/projects/{id:int}/bin', ['items.php', 'project_item_bin'], 'project.bin');
			// M1 Part 10 step 19d (P10-Q6 A): a module row in the project's
			// bin, by module id, table (as install.cbs names it) and row.
			// Restore: one of the table's remove permissions there; Delete for
			// good: settings.manage. ModuleBin checks; 404 for anything else.
			$r->post('/projects/{id:int}/bin/{module:module}/{table:[a-z][a-z0-9_]*}/{row:int}/restore', ['items.php', 'module_row_restore'], 'module.row.restore');
			$r->get('/projects/{id:int}/bin/{module:module}/{table:[a-z][a-z0-9_]*}/{row:int}/purge', ['items.php', 'module_row_purge_form'], 'module.row.purge.form');
			$r->post('/projects/{id:int}/bin/{module:module}/{table:[a-z][a-z0-9_]*}/{row:int}/purge', ['items.php', 'module_row_purge'], 'module.row.purge');
			// M1 Part 10b step 20c (P10b-Q5 A, Q6 A): a module row's own address
			// and what its comment thread and Files section post, as an item's.
			// Core's checks through ModuleThing (the row's page may be opened:
			// its permission, the module on, the row seen); 404 for anything
			// else, and for an address naming another project than the row's.
			// A comment's and a file's own addresses are core's, below.
			$row = '/projects/{id:int}/rows/{module:module}/{table:[a-z][a-z0-9_]*}/{row:int}';
			$r->get($row, ['module-rows.php', 'module_row_go'], 'module.row');
			$r->post($row . '/comments', ['module-rows.php', 'module_row_comment_add'], 'module.row.comments.add');
			$r->get($row . '/comments', ['module-rows.php', 'module_row_comments_earlier'], 'module.row.comments.earlier');
			$r->post($row . '/close-comments', ['module-rows.php', 'module_row_comments_close'], 'module.row.comments.close');
			$r->post($row . '/open-comments', ['module-rows.php', 'module_row_comments_open'], 'module.row.comments.open');
			$r->get($row . '/comments/people', ['module-rows.php', 'module_row_comments_people'], 'module.row.comments.people');
			$r->post($row . '/files', ['module-rows.php', 'module_row_files_add'], 'module.row.files.add');
			// Step 20d: its tags (TagService: tag.manage there) and its Follow
			// button (a table with a follows table; NotificationService).
			$r->post($row . '/tags', ['module-rows.php', 'module_row_tags_set'], 'module.row.tags.set');
			$r->post($row . '/follow', ['module-rows.php', 'module_row_follow'], 'module.row.follow');
			// M2 Part 6 step 6a (M2-Q11 A): "Import questions" for a quiz row of a module whose
			// module.json says `import`. ModulePages::importPage checks (the project, the module and
			// its quiz table, the row, the quiz page's permission and both add actions' allow).
			$r->get($row . '/import', ['module-import.php', 'module_import_page'], 'module.row.import');
			// Step 6b (P6-Q1 to Q5 A): the upload, read and kept in storage/imports/ for the review (6c).
			$r->post($row . '/import', ['module-import.php', 'module_import_read'], 'module.row.import.read');
			$r->get('/projects/{id:int}/items/new', ['items.php', 'item_new_form'], 'items.new');
			$r->post('/projects/{id:int}/items/new', ['items.php', 'item_create'], 'items.create');
			$r->post('/projects/{id:int}/items/order', ['items.php', 'items_order'], 'items.order');
			// "Add several" (plan section 10): POST previews, or saves with
			// action=save; nothing is saved while a line is wrong.
			$r->get('/projects/{id:int}/items/several', ['items.php', 'items_several_form'], 'items.several');
			$r->post('/projects/{id:int}/items/several', ['items.php', 'items_several'], 'items.several.submit');

			$r->get('/projects/{id:int}/items/{item:int}', ['items.php', 'item_show'], 'item');
			$r->get('/projects/{id:int}/items/{item:int}/edit', ['items.php', 'item_edit_form'], 'item.edit');
			$r->post('/projects/{id:int}/items/{item:int}/edit', ['items.php', 'item_update'], 'item.update');
			$r->get('/projects/{id:int}/items/{item:int}/done', ['items.php', 'item_done_form'], 'item.done.form');
			$r->post('/projects/{id:int}/items/{item:int}/done', ['items.php', 'item_done'], 'item.done');
			$r->get('/projects/{id:int}/items/{item:int}/reopen', ['items.php', 'item_reopen_form'], 'item.reopen.form');
			$r->post('/projects/{id:int}/items/{item:int}/reopen', ['items.php', 'item_reopen'], 'item.reopen');
			$r->get('/projects/{id:int}/items/{item:int}/delete', ['items.php', 'item_delete_form'], 'item.delete.form');
			$r->post('/projects/{id:int}/items/{item:int}/delete', ['items.php', 'item_delete'], 'item.delete');
			$r->post('/projects/{id:int}/items/{item:int}/restore', ['items.php', 'item_restore'], 'item.restore');
			$r->get('/projects/{id:int}/items/{item:int}/purge', ['items.php', 'item_purge_form'], 'item.purge.form');
			$r->post('/projects/{id:int}/items/{item:int}/purge', ['items.php', 'item_purge'], 'item.purge');
			$r->post('/projects/{id:int}/items/{item:int}/up', ['items.php', 'item_up'], 'item.up');
			$r->post('/projects/{id:int}/items/{item:int}/down', ['items.php', 'item_down'], 'item.down');
			$r->get('/projects/{id:int}/items/{item:int}/move', ['items.php', 'item_move_form'], 'item.move.form');
			$r->post('/projects/{id:int}/items/{item:int}/move/review', ['items.php', 'item_move_review'], 'item.move.review');
			$r->post('/projects/{id:int}/items/{item:int}/move', ['items.php', 'item_move'], 'item.move');

			// Files on an item (C4-BUILDPLAN.md sections 5 and 9). FileService
			// checks: file.own and the item seen; 404 for an item unseen. One or
			// several files (files[]); files.js asks for JSON. Comments with
			// files go through the comment routes above.
			$r->post('/projects/{id:int}/items/{item:int}/files', ['files.php', 'item_files_add'], 'item.files.add');

			// Sending a file (C4 section 7): FileService decides, FileResponse
			// sends (headers, one byte range, 304). ?v= an earlier version,
			// ?original=1 the untouched picture (members, or a child's own
			// people). An old address after a move redirects.
			$r->get('/projects/{id:int}/files/{file:int}/download', ['files.php', 'file_download'], 'file.download');
			$r->get('/projects/{id:int}/files/{file:int}/thumb', ['files.php', 'file_thumb'], 'file.thumb');

			// A file's no-login links (C4 step 10, section 9): the list and
			// a form to make one; the POST answers with the new link shown
			// once. Withdraw is one click. FileLinkService checks: links on
			// (404 otherwise), the file seen (404), and "Change any file"
			// in its project (403; Danny 2026-10-09, B).
			$r->get('/projects/{id:int}/files/{file:int}/links', ['files.php', 'file_links'], 'file.links');
			$r->post('/projects/{id:int}/files/{file:int}/links', ['files.php', 'file_link_make'], 'file.links.make');
			$r->post('/projects/{id:int}/files/{file:int}/links/{link:int}/withdraw', ['files.php', 'file_link_withdraw'], 'file.links.withdraw');

			// The Files page and folders (C4 step 11, section 9). FileService
			// checks everything: unseen answers 404, no permission 403. "bin",
			// "upload" and "folders" cannot clash with {file:int}. A file or
			// folder whose address names another project answers 404 (a file's
			// own page redirects to where it is now).
			$r->get('/projects/{id:int}/files', ['files-page.php', 'files_index'], 'files');
			$r->get('/projects/{id:int}/files/bin', ['files-page.php', 'files_bin'], 'files.bin');
			$r->post('/projects/{id:int}/files/upload', ['files-page.php', 'files_upload'], 'files.upload');
			$r->post('/projects/{id:int}/files/folders', ['files-page.php', 'folder_create'], 'folders.create');
			$r->get('/projects/{id:int}/files/folders/{folder:int}', ['files-page.php', 'files_folder'], 'folder');
			$r->get('/projects/{id:int}/files/{file:int}', ['files-page.php', 'file_show'], 'file');

			// Versions (C4 step 12, Q3 B): a new one onto a file's page; one
			// removed at once (Change any file); the answer to "new version or
			// separate file?" for an upload waiting under its token (FileHolds).
			$r->post('/projects/{id:int}/files/{file:int}/versions', ['files-page.php', 'file_version_add'], 'file.versions.add');
			$r->post('/projects/{id:int}/files/{file:int}/versions/{n:int}/remove', ['files-page.php', 'file_version_remove'], 'file.versions.remove');
			$r->post('/projects/{id:int}/files/held/{token:slug}', ['files-page.php', 'files_held'], 'files.held');

			// Comments on a free-standing file (C4 step 13, Q4 B): as an item's.
			// A file on an item or comment answers 404 (FileService::commentThing).
			$r->post('/projects/{id:int}/files/{file:int}/comments', ['files-page.php', 'file_comment_add'], 'file.comments.add');
			$r->get('/projects/{id:int}/files/{file:int}/comments', ['files-page.php', 'file_comments_earlier'], 'file.comments.earlier');
			$r->post('/projects/{id:int}/files/{file:int}/close-comments', ['files-page.php', 'file_comments_close'], 'file.comments.close');
			$r->post('/projects/{id:int}/files/{file:int}/open-comments', ['files-page.php', 'file_comments_open'], 'file.comments.open');
			$r->get('/projects/{id:int}/files/{file:int}/comments/people', ['files-page.php', 'file_comments_people'], 'file.comments.people');

			foreach (['file' => '/projects/{id:int}/files/{file:int}', 'folder' => '/projects/{id:int}/files/folders/{folder:int}'] as $what => $at)
				{
				// One handler per action for both; it tells them apart by
				// {folder} in the address (files_what()).
				$r->get($at . '/rename', ['files-page.php', 'fileish_rename_form'], $what . '.rename.form');
				$r->post($at . '/rename', ['files-page.php', 'fileish_rename'], $what . '.rename');
				$r->get($at . '/move', ['files-page.php', 'fileish_move_form'], $what . '.move.form');
				$r->post($at . '/move', ['files-page.php', 'fileish_move'], $what . '.move');
				$r->post($at . '/move/review', ['files-page.php', 'fileish_move_review'], $what . '.move.review');
				$r->post($at . '/move/project', ['files-page.php', 'fileish_move_project'], $what . '.move.project');
				$r->get($at . '/delete', ['files-page.php', 'fileish_delete_form'], $what . '.delete.form');
				$r->post($at . '/delete', ['files-page.php', 'fileish_delete'], $what . '.delete');
				$r->post($at . '/restore', ['files-page.php', 'fileish_restore'], $what . '.restore');
				$r->get($at . '/purge', ['files-page.php', 'fileish_purge_form'], $what . '.purge.form');
				$r->post($at . '/purge', ['files-page.php', 'fileish_purge'], $what . '.purge');
				}

			// Comments (C3-BUILDPLAN.md section 9). Every check is made by
			// CommentService; a comment or thing the person may not read, or one
			// whose address names another project, answers 404. No page of its
			// own: /comments/{c} only redirects to its place in its thread.
			$r->post('/projects/{id:int}/items/{item:int}/comments', ['comments.php', 'item_comment_add'], 'item.comments.add');
			$r->get('/projects/{id:int}/items/{item:int}/comments', ['comments.php', 'item_comments_earlier'], 'item.comments.earlier');
			$r->post('/projects/{id:int}/items/{item:int}/close-comments', ['comments.php', 'item_comments_close'], 'item.comments.close');
			$r->post('/projects/{id:int}/items/{item:int}/open-comments', ['comments.php', 'item_comments_open'], 'item.comments.open');
			// The @ list (C3 Part 3): names of people who can read the comments.
			$r->get('/projects/{id:int}/items/{item:int}/comments/people', ['comments.php', 'item_comments_people'], 'item.comments.people');

			$r->get('/projects/{id:int}/comments/{comment:int}', ['comments.php', 'comment_go'], 'comment');
			$r->get('/projects/{id:int}/comments/{comment:int}/edit', ['comments.php', 'comment_edit_form'], 'comment.edit');
			$r->post('/projects/{id:int}/comments/{comment:int}/edit', ['comments.php', 'comment_update'], 'comment.update');
			$r->get('/projects/{id:int}/comments/{comment:int}/delete', ['comments.php', 'comment_delete_form'], 'comment.delete.form');
			$r->post('/projects/{id:int}/comments/{comment:int}/delete', ['comments.php', 'comment_delete'], 'comment.delete');
			$r->post('/projects/{id:int}/comments/{comment:int}/restore', ['comments.php', 'comment_restore'], 'comment.restore');
			// Earlier versions (P-1 B); removing one is "Change any comment",
			// at once, no bin (P-4 A), after one confirm page.
			$r->get('/projects/{id:int}/comments/{comment:int}/versions', ['comments.php', 'comment_versions'], 'comment.versions');
			$r->get('/projects/{id:int}/comments/{comment:int}/versions/{version:int}/remove', ['comments.php', 'comment_version_remove_form'], 'comment.version.remove.form');
			$r->post('/projects/{id:int}/comments/{comment:int}/versions/{version:int}/remove', ['comments.php', 'comment_version_remove'], 'comment.version.remove');

			// Discussions (Q1 C): titled threads per project. "new" cannot clash
			// with {discussion:int}. Checks by DiscussionService.
			$r->get('/projects/{id:int}/discussions', ['discussions.php', 'discussions_index'], 'discussions');
			$r->get('/projects/{id:int}/discussions/people', ['discussions.php', 'discussions_new_people'], 'discussions.people');
			$r->get('/projects/{id:int}/discussions/new', ['discussions.php', 'discussion_new_form'], 'discussions.new');
			$r->post('/projects/{id:int}/discussions/new', ['discussions.php', 'discussion_create'], 'discussions.create');
			$r->get('/projects/{id:int}/discussions/{discussion:int}', ['discussions.php', 'discussion_show'], 'discussion');
			$r->get('/projects/{id:int}/discussions/{discussion:int}/edit', ['discussions.php', 'discussion_edit_form'], 'discussion.edit');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/edit', ['discussions.php', 'discussion_update'], 'discussion.update');
			$r->get('/projects/{id:int}/discussions/{discussion:int}/delete', ['discussions.php', 'discussion_delete_form'], 'discussion.delete.form');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/delete', ['discussions.php', 'discussion_delete'], 'discussion.delete');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/restore', ['discussions.php', 'discussion_restore'], 'discussion.restore');
			$r->get('/projects/{id:int}/discussions/{discussion:int}/purge', ['discussions.php', 'discussion_purge_form'], 'discussion.purge.form');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/purge', ['discussions.php', 'discussion_purge'], 'discussion.purge');
			$r->get('/projects/{id:int}/discussions/{discussion:int}/move', ['discussions.php', 'discussion_move_form'], 'discussion.move.form');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/move/review', ['discussions.php', 'discussion_move_review'], 'discussion.move.review');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/move', ['discussions.php', 'discussion_move'], 'discussion.move');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/comments', ['discussions.php', 'discussion_comment_add'], 'discussion.comments.add');
			$r->get('/projects/{id:int}/discussions/{discussion:int}/comments', ['discussions.php', 'discussion_comments_earlier'], 'discussion.comments.earlier');
			$r->get('/projects/{id:int}/discussions/{discussion:int}/comments/people', ['discussions.php', 'discussion_comments_people'], 'discussion.comments.people');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/close-comments', ['discussions.php', 'discussion_comments_close'], 'discussion.comments.close');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/open-comments', ['discussions.php', 'discussion_comments_open'], 'discussion.comments.open');

			// Tags (C5-BUILDPLAN.md section 6). Every check is made by
			// TagService; what a tag is on, by each thing's own service. A tag
			// or thing the person may not see, or whose address names another
			// project, answers 404; changing without "Manage tags" 403. Putting
			// tags on a thing posts every tick box at once (tags[]).
			$r->get('/projects/{id:int}/tags', ['tags.php', 'tags_index'], 'tags');
			$r->post('/projects/{id:int}/tags', ['tags.php', 'tag_create'], 'tags.create');
			$r->get('/projects/{id:int}/tags/{tag:int}', ['tags.php', 'tag_show'], 'tag');
			$r->get('/projects/{id:int}/tags/{tag:int}/edit', ['tags.php', 'tag_edit_form'], 'tag.edit');
			$r->post('/projects/{id:int}/tags/{tag:int}/edit', ['tags.php', 'tag_update'], 'tag.update');
			$r->get('/projects/{id:int}/tags/{tag:int}/delete', ['tags.php', 'tag_delete_form'], 'tag.delete.form');
			$r->post('/projects/{id:int}/tags/{tag:int}/delete', ['tags.php', 'tag_delete'], 'tag.delete');
			$r->post('/projects/{id:int}/items/{item:int}/tags', ['tags.php', 'item_tags_set'], 'item.tags');
			$r->post('/projects/{id:int}/discussions/{discussion:int}/tags', ['tags.php', 'discussion_tags_set'], 'discussion.tags');
			$r->post('/projects/{id:int}/files/{file:int}/tags', ['tags.php', 'file_tags_set'], 'file.tags');

			// A module's own pages (M1 Part 6 step 14; P-6 A, P-7 A, P6-Q3 A,
			// correction 6). Fallbacks: tried only when no core address matches
			// under any method, and only for a module drawn for this account
			// (index.php's acceptFallback), so core's addresses always win and an
			// unknown word still answers 404 to everyone. Inside RequireLogin:
			// no module page opens without a login. ModulePages finds the page in
			// module.json, checks the project (404) and the permission (403).
			// Project addresses first, so /projects/... never reads as a module.
			$r->fallback('/projects/{id:int}/{module:module}', ['module-pages.php', 'module_page_project'], 'module.project');
			$r->fallback('/projects/{id:int}/{module:module}/{path:modpath}', ['module-pages.php', 'module_page_project'], 'module.project.path');
			$r->fallback('/{module:module}', ['module-pages.php', 'module_page_site'], 'module.site');
			$r->fallback('/{module:module}/{path:modpath}', ['module-pages.php', 'module_page_site'], 'module.site.path');

			// A module form posts to the page that drew it (Part 9 step 18c,
			// P9-Q1 A): the same four addresses, POST, accepted by the same
			// closure. CsrfMiddleware has checked the request secret before any
			// of this; ModulePages makes every other check, in order.
			$r->fallbackPost('/projects/{id:int}/{module:module}', ['module-pages.php', 'module_post_project'], 'module.project.post');
			$r->fallbackPost('/projects/{id:int}/{module:module}/{path:modpath}', ['module-pages.php', 'module_post_project'], 'module.project.path.post');
			$r->fallbackPost('/{module:module}', ['module-pages.php', 'module_post_site'], 'module.site.post');
			$r->fallbackPost('/{module:module}/{path:modpath}', ['module-pages.php', 'module_post_site'], 'module.site.path.post');
			});
		};
	};
