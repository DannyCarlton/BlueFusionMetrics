<?php
declare(strict_types=1);

/**
 * The Modules tab (M1-BUILDPLAN.md section 5; M1 Part 5 step 12, with
 * P5-Q2 A, P5-Q5 A and P5-Q6 A). In the Access area, inside RequireLogin.
 * Every check is ModuleAdminService's (Deps::modules()): Owners of the first
 * account only, 404 for anyone else; the Owner's own password for adding,
 * accepting and updating.
 *
 *   GET  /admin/modules                       the one list (P5-Q6 A)   modules_index
 *   POST /admin/modules/upload                a zip, checked, unpacked modules_upload
 *   GET  /admin/modules/review/{token}        what it brings, or why   modules_review
 *                                             not
 *   POST /admin/modules/review/{token}        confirm (password)       modules_confirm
 *   POST /admin/modules/review/{token}/discard                         modules_discard
 *   GET  /admin/modules/accept/{id}           a folder in modules/:    modules_accept_form
 *                                             make its tables, accept
 *                                             changed files, try again
 *   POST /admin/modules/accept/{id}           (password)               modules_accept
 *   POST /admin/modules/on/{id}               On for this account      modules_on
 *   POST /admin/modules/off/{id}              Off                      modules_off
 *   POST /admin/modules/clear/{id}            faults while drawing     modules_clear
 *                                             back to none (Part 6
 *                                             step 15, P6-Q4 A)
 *   GET  /admin/modules/data/{id}             what it holds for this   modules_data
 *                                             account (Part 17 step
 *                                             27b, P17-Q4 A)
 *   POST /admin/modules/data/{id}             (password) the zip,      modules_data_download
 *                                             streamed as it is made
 *   GET  /admin/modules/delete/{id}           what "Delete its data"   modules_delete_form
 *                                             removes, and why it
 *                                             cannot run yet (Part 17
 *                                             step 27c)
 *   POST /admin/modules/delete/{id}           (name, password) delete, modules_delete
 *                                             or finish deleting; a
 *                                             run that stops before
 *                                             the end comes back with
 *                                             ?done=partial (P17-Q7 A)
 *   GET  /admin/modules/remove/{id}           what "Remove from the     modules_remove_form
 *                                             site" drops and deletes,
 *                                             and why it cannot run
 *                                             yet (Part 17 step 27d)
 *   POST /admin/modules/remove/{id}           (password) remove        modules_remove
 *   GET  /admin/modules/removed/{backup}      a backup removal kept:   modules_backup
 *                                             what it holds, what
 *                                             restoring puts back, and
 *                                             why it cannot (Part 17
 *                                             step 27d2, P17-Q13 A)
 *   POST /admin/modules/removed/{backup}/restore   (password)          modules_backup_restore
 *   POST /admin/modules/removed/{backup}/download  (password) the zip  modules_backup_download
 *   POST /admin/modules/removed/{backup}/delete    (password)          modules_backup_delete
 *   POST /admin/modules/bundle                a bundle's zip, checked, modules_bundle_upload
 *                                             unpacked (Part 17 step
 *                                             27e, P17-Q11 A)
 *   GET  /admin/modules/bundle/{token}        what it would change     modules_bundle
 *                                             here, a tick box per
 *                                             change (P17-Q12 A)
 *   POST /admin/modules/bundle/{token}        (password, ticks) apply  modules_bundle_apply
 *   POST /admin/modules/bundle/{token}/content  (ticks) its starting   modules_bundle_content
 *                                             content, the step after
 *                                             the apply (M2 Part 9
 *                                             step 9b)
 *   POST /admin/modules/bundle/{token}/discard                         modules_bundle_discard
 *
 * After a change each POST redirects (303) with ?done=<code>; the code picks
 * one of a fixed set of messages. A refusal shows the page again with every
 * reason (422). The file name an Owner uploaded is shown on the review page
 * only as text.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModuleRefused;
use Bfm\Core\Modules\ModuleZip;

if (!function_exists('modules_index'))
	{
	function modules_index(Request $request, Deps $deps): Response
		{
		return modules_list_page($request, $deps, []);
		}
	}

if (!function_exists('modules_upload'))
	{
	function modules_upload(Request $request, Deps $deps): Response
		{
		$service = $deps->modules();

		if (!$service->mayUse())
			{
			throw new NotFound();
			}

		$entry = $request->files('module');
		$error = modules_upload_problem($entry, 'module');

		if ($error !== null)
			{
			return modules_list_page($request, $deps, [$error])->withStatus(422);
			}

		try
			{
			$token = $service->upload($entry['tmp_name'], $entry['name']);
			}
		catch (ModuleRefused $e)
			{
			return modules_list_page($request, $deps, $e->faults)->withStatus(422);
			}

		return Response::redirect('/admin/modules/review/' . $token);
		}
	}

if (!function_exists('modules_review'))
	{
	function modules_review(Request $request, Deps $deps): Response
		{
		return modules_review_page($deps, (string) $request->route('token', ''), [], false);
		}
	}

if (!function_exists('modules_confirm'))
	{
	function modules_confirm(Request $request, Deps $deps): Response
		{
		$token = (string) $request->route('token', '');

		try
			{
			$done = $deps->modules()->confirm($token, (string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_review_page($deps, $token, $e->faults, $e->field === 'password')->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=' . ($done['update'] === null ? 'added' : 'updated')
			. ($done['notice'] !== null ? '-assets' : ''));
		}
	}

if (!function_exists('modules_discard'))
	{
	function modules_discard(Request $request, Deps $deps): Response
		{
		$deps->modules()->discard((string) $request->route('token', ''));

		return Response::redirect('/admin/modules?done=discarded');
		}
	}

if (!function_exists('modules_accept_form'))
	{
	function modules_accept_form(Request $request, Deps $deps): Response
		{
		return modules_accept_page($deps, modules_route_id($request), [], false);
		}
	}

if (!function_exists('modules_accept'))
	{
	function modules_accept(Request $request, Deps $deps): Response
		{
		$id = modules_route_id($request);

		try
			{
			$done = $deps->modules()->accept($id, (string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_accept_page($deps, $id, $e->faults, $e->field === 'password')->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=accepted' . ($done['notice'] !== null ? '-assets' : ''));
		}
	}

if (!function_exists('modules_on'))
	{
	function modules_on(Request $request, Deps $deps): Response
		{
		try
			{
			$changed = $deps->modules()->switchOn(modules_route_id($request));
			}
		catch (ModuleRefused $e)
			{
			return modules_list_page($request, $deps, $e->faults)->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=' . ($changed ? 'on' : 'same'));
		}
	}

if (!function_exists('modules_clear'))
	{
	function modules_clear(Request $request, Deps $deps): Response
		{
		$cleared = $deps->modules()->clearFaults(modules_route_id($request));

		return Response::redirect('/admin/modules?done=' . ($cleared ? 'cleared' : 'same'));
		}
	}

if (!function_exists('modules_off'))
	{
	function modules_off(Request $request, Deps $deps): Response
		{
		try
			{
			$changed = $deps->modules()->switchOff(modules_route_id($request));
			}
		catch (ModuleRefused $e)
			{
			return modules_list_page($request, $deps, $e->faults)->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=' . ($changed ? 'off' : 'same'));
		}
	}

if (!function_exists('modules_data'))
	{
	function modules_data(Request $request, Deps $deps): Response
		{
		return modules_data_page($deps, modules_route_id($request), [], false);
		}
	}

if (!function_exists('modules_data_download'))
	{
	/**
	 * The zip, streamed (P17-Q7 A): application/zip as an attachment, under a
	 * name made only of the module's id and the time, so nothing from a
	 * person reaches the header. A refusal (the password, a module too large
	 * for one download) draws the page again with the reason, 422.
	 */
	function modules_data_download(Request $request, Deps $deps): Response
		{
		$id = modules_route_id($request);

		try
			{
			$zip = $deps->modules()->download($id, (string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_data_page($deps, $id, $e->faults, $e->field === 'password')->withStatus(422);
			}

		return Response::stream($zip['write'], [
			'Content-Type'           => 'application/zip',
			'Content-Disposition'    => 'attachment; filename="' . $zip['filename'] . '"',
			'X-Content-Type-Options' => 'nosniff',
			]);
		}
	}

if (!function_exists('modules_delete_form'))
	{
	function modules_delete_form(Request $request, Deps $deps): Response
		{
		return modules_delete_page($deps, modules_route_id($request), [], null, $request->query('done') === 'partial');
		}
	}

if (!function_exists('modules_delete'))
	{
	/**
	 * "Delete its data", or "Finish deleting" (P17-Q7 A): done, back to the
	 * list with its notice; stopped before the end, back to this page, which
	 * offers Finish deleting. A refusal draws the page again with the reason,
	 * 422.
	 */
	function modules_delete(Request $request, Deps $deps): Response
		{
		$id = modules_route_id($request);

		try
			{
			$done = $deps->modules()->deleteData($id, (string) $request->post('confirm_name', ''),
				(string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_delete_page($deps, $id, $e->faults, $e->field, false)->withStatus(422);
			}

		return Response::redirect($done['done'] ? '/admin/modules?done=data-deleted' : '/admin/modules/delete/' . $id . '?done=partial');
		}
	}

if (!function_exists('modules_remove_form'))
	{
	function modules_remove_form(Request $request, Deps $deps): Response
		{
		return modules_remove_page($deps, modules_route_id($request), [], false);
		}
	}

if (!function_exists('modules_remove'))
	{
	/**
	 * "Remove from the site" (P17-Q8 A): done, back to the list, whose notice
	 * says whether the site deleted the module's folder. A refusal draws the
	 * page again with the reason, 422.
	 */
	function modules_remove(Request $request, Deps $deps): Response
		{
		$id = modules_route_id($request);

		try
			{
			$done = $deps->modules()->remove($id, (string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_remove_page($deps, $id, $e->faults, $e->field === 'password')->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=' . ($done['folder'] === 'left' ? 'removed-left' : 'removed'));
		}
	}

if (!function_exists('modules_backup'))
	{
	function modules_backup(Request $request, Deps $deps): Response
		{
		return modules_backup_page($deps, modules_route_backup($request), [], null);
		}
	}

if (!function_exists('modules_backup_restore'))
	{
	/** Restored: back to the list, which says what was put back. A refusal draws the page again, 422. */
	function modules_backup_restore(Request $request, Deps $deps): Response
		{
		$backup = modules_route_backup($request);

		try
			{
			$done = $deps->modules()->restore($backup, (string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_backup_page($deps, $backup, $e->faults, $e->field === 'password' ? 'restore' : null)->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=' . ($done['skipped'] > 0 ? 'restored-skipped' : 'restored')
			. ($done['notice'] !== null ? '-assets' : ''));
		}
	}

if (!function_exists('modules_backup_download'))
	{
	/** The backup as one zip, streamed, under a name made only of the backup's own name. */
	function modules_backup_download(Request $request, Deps $deps): Response
		{
		$backup = modules_route_backup($request);

		try
			{
			$zip = $deps->modules()->backupDownload($backup, (string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_backup_page($deps, $backup, $e->faults, $e->field === 'password' ? 'download' : null)->withStatus(422);
			}

		return Response::stream($zip['write'], [
			'Content-Type'           => 'application/zip',
			'Content-Disposition'    => 'attachment; filename="' . $zip['filename'] . '"',
			'X-Content-Type-Options' => 'nosniff',
			]);
		}
	}

if (!function_exists('modules_backup_delete'))
	{
	function modules_backup_delete(Request $request, Deps $deps): Response
		{
		$backup = modules_route_backup($request);

		try
			{
			$deps->modules()->backupDelete($backup, (string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			return modules_backup_page($deps, $backup, $e->faults, $e->field === 'password' ? 'delete' : null)->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=backup-deleted');
		}
	}

if (!function_exists('modules_bundle_upload'))
	{
	/** A bundle's zip (P17-Q11 A): checked and unpacked, then its review page. A refusal draws the list again, 422. */
	function modules_bundle_upload(Request $request, Deps $deps): Response
		{
		$service = $deps->modules();

		if (!$service->mayUse())
			{
			throw new NotFound();
			}

		$entry = $request->files('bundle');
		$error = modules_upload_problem($entry, 'bundle');

		if ($error !== null)
			{
			return modules_list_page($request, $deps, [$error])->withStatus(422);
			}

		try
			{
			$token = $service->bundleUpload($entry['tmp_name'], $entry['name']);
			}
		catch (ModuleRefused $e)
			{
			return modules_list_page($request, $deps, $e->faults)->withStatus(422);
			}

		return Response::redirect('/admin/modules/bundle/' . $token);
		}
	}

if (!function_exists('modules_bundle'))
	{
	function modules_bundle(Request $request, Deps $deps): Response
		{
		$done = $request->query('done');

		return modules_bundle_page($deps, (string) $request->route('token', ''), [], null, null, [], is_string($done) ? $done : null);
		}
	}

if (!function_exists('modules_bundle_apply'))
	{
	/**
	 * Apply what was left ticked (P17-Q12 A): apply[] holds the ticked
	 * changes' keys, plan the hash the page was drawn from. Applied: back to
	 * the list. A wrong password or a refusal draws the review again with the
	 * ticks as they were, 422; a plan that changed since draws it afresh,
	 * every box ticked, 409.
	 */
	function modules_bundle_apply(Request $request, Deps $deps): Response
		{
		$token  = (string) $request->route('token', '');
		$ticked = array_values(array_filter($request->postArray('apply'), 'is_string'));
		$hash   = $request->post('plan', '');

		try
			{
			$done = $deps->modules()->bundleApply($token, $ticked, is_string($hash) ? $hash : '',
				(string) $request->post('current_password', ''), $request->clientIp());
			}
		catch (ModuleRefused $e)
			{
			if ($e->field === 'plan')
				{
				return modules_bundle_page($deps, $token, $e->faults, null, null)->withStatus(409);
				}

			return modules_bundle_page($deps, $token, $e->faults, $e->field, $ticked)->withStatus(422);
			}

		// M2 Part 9 step 9b: starting content left ticked is made next, in its own request.
		if ($done['content'] > 0)
			{
			return Response::redirect('/admin/modules/bundle/' . $token . '?done=applied' . ($done['notice'] !== null ? '-assets' : ''));
			}

		return Response::redirect('/admin/modules?done=bundle-applied' . ($done['notice'] !== null ? '-assets' : ''));
		}
	}

if (!function_exists('modules_bundle_content'))
	{
	/**
	 * Make the starting content the apply left ticked (M2 Part 9 step 9b,
	 * P9-Q2 A): content[] holds the ticked lines' keys. All made: back to the
	 * list. Any project refused: the page again (200), naming what was made
	 * and each refusal by file, row and reason, offering the refused ones
	 * again. A refusal of the whole step draws the page with its reasons, 422.
	 */
	function modules_bundle_content(Request $request, Deps $deps): Response
		{
		$token  = (string) $request->route('token', '');
		$ticked = array_values(array_filter($request->postArray('content'), 'is_string'));

		try
			{
			$done = $deps->modules()->bundleContent($token, $ticked);
			}
		catch (ModuleRefused $e)
			{
			return modules_bundle_page($deps, $token, $e->faults, null, $ticked)->withStatus(422);
			}

		if ($done['refused'] === [])
			{
			return Response::redirect('/admin/modules?done=bundle-content' . ($done['left'] > 0 ? '-left' : ''));
			}

		return modules_bundle_page($deps, $token, $done['refused'], null, null, $done['made']);
		}
	}

if (!function_exists('modules_bundle_discard'))
	{
	function modules_bundle_discard(Request $request, Deps $deps): Response
		{
		$deps->modules()->bundleDiscard((string) $request->route('token', ''));

		return Response::redirect('/admin/modules?done=bundle-discarded');
		}
	}

// ================================================================ shared

if (!function_exists('modules_bundle_page'))
	{
	/**
	 * @param list<string>      $errors
	 * @param ?string           $field  password when it was the password that was wrong
	 * @param list<string>|null $ticked the keys left ticked, after a refusal; null: every box as it starts (a
	 *                                  change ticked; content made before and purged since unticked, P9-Q3 A;
	 *                                  the theme unticked when the account chose another, M3 Part 8b)
	 * @param list<array{id:int,name:string,rows:int}> $made starting content just made, when some was refused
	 * @param ?string           $done   applied or applied-assets: drawn straight after the apply
	 */
	function modules_bundle_page(Deps $deps, string $token, array $errors, ?string $field, ?array $ticked, array $made = [],
		?string $done = null): Response
		{
		$plan    = $deps->modules()->bundleReview($token);
		$checked = [];
		$groups  = [];

		foreach (['setting' => 'Settings', 'word' => 'Words', 'grant' => 'Suggested roles'] as $type => $heading)
			{
			$these = array_values(array_filter($plan['changes'], static fn (array $c): bool => $c['type'] === $type));

			if ($these !== [])
				{
				$groups[] = ['heading' => $heading, 'changes' => $these];
				}
			}

		foreach ($plan['changes'] as $c)
			{
			$checked[$c['key']] = $ticked === null || in_array($c['key'], $ticked, true);
			}

		// M3 Part 8b: the theme's tick box starts unticked when this account already chose another theme.
		if ($plan['theme']['state'] === 'offer')
			{
			$checked[$plan['theme']['key']] = $ticked === null ? $plan['theme']['tick'] : in_array($plan['theme']['key'], $ticked, true);
			}

		// M2 Part 9: once applied, only the lines waiting are offered, all ticked.
		$waiting = $plan['pending'] !== null ? array_fill_keys($plan['pending'], true) : null;
		$content = [];

		foreach ($plan['content'] as $l)
			{
			if ($waiting !== null && !isset($waiting[$l['key']]))
				{
				continue;
				}

			$says = [];

			foreach ($l['counts'] as $label => $n)
				{
				$says[] = $label . ' ' . number_format((int) $n);
				}

			$content[]          = $l + ['says' => implode(', ', $says)];
			$checked[$l['key']] = $l['tick'] && ($ticked !== null ? in_array($l['key'], $ticked, true) : ($waiting !== null || $l['ticked']));
			}

		return Response::html($deps->view()->render('admin/module-bundle', [
			'tab'           => 'modules',
			'p'             => $plan,
			'groups'        => $groups,
			'checked'       => $checked,
			'content'       => $content,
			'contentTicks'  => array_filter($content, static fn (array $l): bool => $l['tick']) !== [],
			'made'          => $made,
			'applied'       => $waiting !== null && in_array($done, ['applied', 'applied-assets'], true),
			'assets'        => $done === 'applied-assets',
			'errors'        => $errors,
			'passwordWrong' => $field === 'password',
			]));
		}
	}

if (!function_exists('modules_upload_problem'))
	{
	/**
	 * Why an uploaded zip did not arrive as one usable file, or null. $what:
	 * module or bundle, for the words.
	 */
	function modules_upload_problem(mixed $entry, string $what): ?string
		{
		if (!is_array($entry) || !is_string($entry['tmp_name'] ?? null) || !is_int($entry['error'] ?? null)
			|| !is_string($entry['name'] ?? null))
			{
			return 'Choose one ' . $what . ' zip to upload.';
			}

		if ($entry['error'] === UPLOAD_ERR_NO_FILE)
			{
			return 'Choose a ' . $what . ' zip to upload.';
			}

		if ($entry['error'] === UPLOAD_ERR_INI_SIZE || $entry['error'] === UPLOAD_ERR_FORM_SIZE)
			{
			return 'The zip is larger than this server takes in one upload. A ' . $what . '\'s zip may be at most 20 MB; the'
				. ' server\'s own limit (upload_max_filesize in php.ini) may be lower.';
			}

		if ($entry['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($entry['tmp_name']))
			{
			return 'The upload did not arrive whole. Try again.';
			}

		return null;
		}
	}

if (!function_exists('modules_backup_page'))
	{
	/**
	 * @param list<string> $errors
	 * @param ?string      $wrong which form's password was wrong: restore, download or delete
	 */
	function modules_backup_page(Deps $deps, string $backup, array $errors, ?string $wrong): Response
		{
		$plan = $deps->modules()->restorePlan($backup);

		return Response::html($deps->view()->render('admin/module-backup', [
			'tab'    => 'modules',
			'b'      => $plan,
			'size'   => \Bfm\Core\Modules\ModuleData::size($plan['bytes']),
			'errors' => $errors,
			'wrong'  => $wrong,
			]));
		}
	}

if (!function_exists('modules_route_backup'))
	{
	/** The {backup} in the address, or 404: it is a backup's name or nothing. */
	function modules_route_backup(Request $request): string
		{
		$backup = (string) $request->route('backup', '');

		if (preg_match(\Bfm\Core\Modules\ModuleBackups::NAME, $backup) !== 1)
			{
			throw new NotFound();
			}

		return $backup;
		}
	}

if (!function_exists('modules_remove_page'))
	{
	/** @param list<string> $errors */
	function modules_remove_page(Deps $deps, string $id, array $errors, bool $passwordWrong): Response
		{
		return Response::html($deps->view()->render('admin/module-remove', [
			'tab'           => 'modules',
			'r'             => $deps->modules()->removePlan($id),
			'errors'        => $errors,
			'passwordWrong' => $passwordWrong,
			]));
		}
	}

if (!function_exists('modules_delete_page'))
	{
	/** @param list<string> $errors */
	function modules_delete_page(Deps $deps, string $id, array $errors, ?string $field, bool $partial): Response
		{
		$data = $deps->modules()->deletePlan($id);

		return Response::html($deps->view()->render('admin/module-delete', [
			'tab'           => 'modules',
			'd'             => $data,
			'size'          => \Bfm\Core\Modules\ModuleData::size($data['plan']['bytes']),
			'errors'        => $errors,
			'passwordWrong' => $field === 'password',
			'nameWrong'     => $field === 'confirm_name',
			'partial'       => $partial && $data['deleting'] !== null,
			]));
		}
	}

if (!function_exists('modules_data_page'))
	{
	/** @param list<string> $errors */
	function modules_data_page(Deps $deps, string $id, array $errors, bool $passwordWrong): Response
		{
		$data = $deps->modules()->dataPlan($id);

		return Response::html($deps->view()->render('admin/module-data', [
			'tab'           => 'modules',
			'd'             => $data,
			'size'          => \Bfm\Core\Modules\ModuleData::size($data['plan']['bytes']),
			'errors'        => $errors,
			'passwordWrong' => $passwordWrong,
			]));
		}
	}

if (!function_exists('modules_list_page'))
	{
	/** @param list<string> $errors */
	function modules_list_page(Request $request, Deps $deps, array $errors): Response
		{
		$overview = $deps->modules()->overview();
		$assets   = 'The site could not copy its assets/ folder to public/modules/; copy that folder there by hand.'; // word: a folder on the server

		return Response::html($deps->view()->render('admin/modules', [
			'tab'     => 'modules',
			'notice'  => $errors === [] ? modules_notice($request, [
				'added'           => 'The module was added. Switch it on below for it to show.',
				'added-assets'    => 'The module was added. ' . $assets,
				'updated'         => 'The module was updated.',
				'updated-assets'  => 'The module was updated. ' . $assets,
				'accepted'        => 'Done. The module is ready.',
				'accepted-assets' => 'Done. The module is ready. ' . $assets,
				'discarded'       => 'The upload was deleted.',
				// Part 13 step 23e: after the review of suggested roles.
				'roles'           => 'The suggested roles were added. Each change is in the Site log.',
				'roles-none'      => 'Nothing was added: every suggested grant was already there.',
				'on'              => 'Switched on.',
				'off'             => 'Switched off. Nothing it holds was deleted; switching it on brings it all back.',
				'cleared'         => 'Cleared. The count starts again from the next fault.',
				// Part 17 step 27c.
				'data-deleted'    => 'Its data was deleted. The Site log records what went. The module is off and holds nothing for this site.',
				// Part 17 step 27d.
				'removed'         => 'The module was removed from the site. The Site log records what went. A backup is kept under Removed modules below; uploading it again instead starts from nothing.',
				'removed-left'    => 'The module was removed from the site. The site left its folder in place, since it did not write it or something in it changed after it did; its line below says where it is.', // word: the module's folder on the server
				// Part 17 step 27d2.
				'restored'                => 'The module was restored from its backup, with every setting, grant and word it had. It is off in every account. The backup is kept until you delete it.',
				'restored-assets'         => 'The module was restored from its backup. It is off in every account. ' . $assets,
				'restored-skipped'        => 'The module was restored from its backup. It is off in every account. Some settings, grants or words could not be put back; the Site log names how many.',
				'restored-skipped-assets' => 'The module was restored from its backup. It is off in every account. Some settings, grants or words could not be put back. ' . $assets,
				'backup-deleted'          => 'The backup was deleted.',
				// Part 17 step 27e.
				'bundle-applied'          => 'The bundle was applied. Each change it made is in the Site log.',
				'bundle-applied-assets'   => 'The bundle was applied. Each change it made is in the Site log. ' . $assets,
				'bundle-discarded'        => 'The bundle\'s upload was deleted.',
				// M2 Part 9 step 9b.
				'bundle-content'          => 'The starting content was made. Each row is in its ' . bfm_label('project', false, true, 0)
					. '\'s Activity; the Site log names the bundle.',
				'bundle-content-left'     => 'The ticked starting content was made. Each row is in its ' . bfm_label('project', false, true, 0)
					. '\'s Activity; the Site log names the bundle. What was left unticked was not made.',
				'same'            => 'Nothing had changed.',
				]) : null,
			'errors'  => $errors,
			'core'    => $overview['core'],
			'loads'   => $overview['loads'],
			'rows'    => $overview['rows'],
			'unseen'  => $overview['unseen'],
			'removed' => $overview['removed'] ?? [],
			'maxZip'  => (int) (ModuleZip::MAX_ZIP_BYTES / 1048576),
			]));
		}
	}

if (!function_exists('modules_review_page'))
	{
	/** @param list<string> $errors */
	function modules_review_page(Deps $deps, string $token, array $errors, bool $passwordWrong): Response
		{
		$review = $deps->modules()->review($token);
		$check  = $review['check'];

		return Response::html($deps->view()->render('admin/module-review', [
			'tab'           => 'modules',
			'token'         => $review['token'],
			'id'            => $review['id'],
			'update'        => $review['update'],
			'fileName'      => $review['fileName'],
			'faults'        => $check['faults'],
			'needs'         => $check['needs'],
			'r'             => $check['review'],
			'pending'       => $check['pending'],
			'ok'            => $check['manifest'] !== null && $check['faults'] === [] && $check['needs'] === [],
			'errors'        => $errors,
			'passwordWrong' => $passwordWrong,
			]));
		}
	}

if (!function_exists('modules_accept_page'))
	{
	/** @param list<string> $errors */
	function modules_accept_page(Deps $deps, string $id, array $errors, bool $passwordWrong): Response
		{
		$line = null;

		foreach ($deps->modules()->overview()['rows'] as $row)
			{
			if ($row['id'] === $id)
				{
				$line = $row;
				}
			}

		if ($line === null || ($line['action'] === null && $errors === []))
			{
			throw new NotFound();
			}

		return Response::html($deps->view()->render('admin/module-accept', [
			'tab'           => 'modules',
			'm'             => $line,
			'errors'        => $errors,
			'passwordWrong' => $passwordWrong,
			]));
		}
	}

if (!function_exists('modules_route_id'))
	{
	/** The {id} in the address, or 404: it is a module id or nothing. */
	function modules_route_id(Request $request): string
		{
		$id = (string) $request->route('id', '');

		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			throw new NotFound();
			}

		return $id;
		}
	}

if (!function_exists('modules_notice'))
	{
	/** @param array<string,string> $messages */
	function modules_notice(Request $request, array $messages): ?string
		{
		$code = $request->query('done');

		return ($code !== null && isset($messages[$code])) ? $messages[$code] : null;
		}
	}
