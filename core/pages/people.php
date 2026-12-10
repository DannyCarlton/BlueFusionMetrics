<?php
declare(strict_types=1);

/**
 * The People pages (C8-BUILDPLAN.md sections 5 and 6), the invitation link
 * page, and the person-responsible buttons (Q8 A).
 *
 * In the Access area, inside RequireLogin; every check is PeopleService's
 * (Deps::people()): users.manage, the Q7 rule, never while acting for
 * someone. What the pages ask Deps::permissions() is only which controls
 * to show.
 *
 *   GET  /admin/people                          the list (Q6 A)          people_index
 *   GET  /admin/people/new                      the add form             people_new_form
 *   POST /admin/people/new                      add or invite            people_create
 *   GET  /admin/people/{id}                     the person's page        person_show
 *   POST /admin/people/{id}/details             name and login name      person_details
 *   POST /admin/people/{id}/switch-off|on       (Q9 A)                   person_switch_off / _on
 *   GET  /admin/people/{id}/password            Set a password form      person_password_form
 *   POST /admin/people/{id}/password            set it (Q11 A)           person_password
 *   POST /admin/people/{id}/reset-link          Send a reset link        person_reset_link
 *   POST /admin/people/{id}/end-logins          End all logins           person_end_logins
 *   POST /admin/people/{id}/passkeys/{p}/remove one passkey              person_passkey_remove
 *   POST /admin/people/{id}/invite-again        Send again (Q2 A)        person_invite_again
 *   GET  /admin/people/{id}/contact             the address form         person_contact_form
 *   POST /admin/people/{id}/contact             (Q12 A)                  person_contact
 *   GET  /admin/people/{id}/owner               Make / Remove Owner      person_owner_form
 *   POST /admin/people/{id}/owner               (Q14 A, own password)    person_owner
 *   POST /admin/people/{id}/links               Responsible for (Q13 A)  person_links
 *   GET  /admin/people/{id}/remove              what goes and what stays person_remove_form
 *   POST /admin/people/{id}/remove              Remove personal details  person_remove
 *                                               (Q10 A, Part 3; the name
 *                                               typed in to confirm)
 *
 * Public, the link is the proof (Deps::invitations()):
 *   GET  /invite/{token}                        Choose your password     invite_form
 *   POST /invite/{token}                        join and log in          invite_accept
 *
 * Anyone logged in, PersonPages deciding (C8 Q22 A, Part 3):
 *   GET  /people/{id}                           a person's page          person_profile
 *
 * The person responsible for someone (Q8 A), from /account/acting-for:
 *   GET  /account/acting-for/{user}/password    Set a password form      child_password_form
 *   POST /account/acting-for/{user}/password    set it                   child_password
 *   POST /account/acting-for/{user}/end-logins  End all logins           child_end_logins
 *
 * After a change each POST redirects (303) with ?done=<code>; the code picks
 * one of a fixed set of messages, some filled from the database (a masked
 * address, a link's lifetime), never from the address bar. A refusal shows
 * the page again with the reason (422). A person who does not exist answers
 * 404 (after the users.manage check, so nobody without it learns which ids
 * exist).
 */

use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Auth\PasswordResetService;
use Bfm\Core\Deps;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\People\InvitationService;
use Bfm\Core\People\PeopleRefused;
use Bfm\Core\People\PeopleService;

// ================================================================== list

if (!function_exists('people_index'))
	{
	function people_index(Request $request, Deps $deps): Response
		{
		$role  = $request->queryInt('role');
		$role  = $role !== null && $role > 0 ? $role : null;
		$state = (string) $request->query('state', '');
		$q     = trim((string) $request->query('q', ''));

		$data = $deps->people()->list([
			'state' => $state,
			'text'  => $q,
			'role'  => $role,
			'page'  => (int) ($request->queryInt('page') ?? 1),
			]);

		$rows = [];

		foreach ($data['rows'] as $r)
			{
			$rows[] = $r + [
				'stateWords' => people_state_words($r['state'], $r['invited'], $data['zone']),
				'lastText'   => $r['lastLogin'] === null ? 'Never' : people_time($r['lastLogin'], $data['zone']),
				];
			}

		$keep = array_filter(['state' => $state, 'q' => $q, 'role' => $role === null ? '' : (string) $role], static fn (string $v): bool => $v !== '');

		return Response::html($deps->view()->render('admin/people', [
			'tab'       => 'people',
			'rows'      => $rows,
			'total'     => $data['total'],
			'page'      => $data['page'],
			'pages'     => $data['pages'],
			'prevUrl'   => $data['page'] > 1 ? '/admin/people?' . http_build_query($keep + ['page' => $data['page'] - 1]) : null,
			'nextUrl'   => $data['page'] < $data['pages'] ? '/admin/people?' . http_build_query($keep + ['page' => $data['page'] + 1]) : null,
			'state'     => $state,
			'q'         => $q,
			'roleId'    => $role,
			'siteRoles' => $data['siteRoles'],
			'zone'      => $data['zone'],
			]));
		}
	}

// =================================================================== add

if (!function_exists('people_new_form'))
	{
	function people_new_form(Request $request, Deps $deps): Response
		{
		return people_new_page($deps, null, [], [
			'name'     => '',
			'login'    => '',
			'contact'  => '',
			'how'      => $deps->mail()->isSetUp() ? 'invite' : 'typed',
			'must'     => true,
			'roles'    => null,
			'limit'    => null,
			'projects' => [],
			]);
		}
	}

if (!function_exists('people_create'))
	{
	function people_create(Request $request, Deps $deps): Response
		{
		$typed = people_new_typed($request);
		$svc   = $deps->people();

		try
			{
			if ($typed['how'] === 'invite')
				{
				$out = $svc->invite($typed['name'], $typed['login'], $typed['contact'], $typed['roles'], $typed['limit'], $typed['projects']);

				return Response::redirect('/admin/people/' . $out['id'] . '?done=invited-' . $out['mail']);
				}

			$id = $svc->add(
				$typed['name'],
				$typed['login'],
				$typed['contact'] === '' ? null : $typed['contact'],
				(string) $request->post('password', ''),
				$typed['must'],
				$typed['roles'],
				$typed['limit'],
				$typed['projects'],
				);
			}
		catch (PeopleRefused $e)
			{
			return people_new_page($deps, $e->getMessage(), $e->fields, $typed)->withStatus(422);
			}

		return Response::redirect('/admin/people/' . $id . '?done=created');
		}
	}

if (!function_exists('people_new_typed'))
	{
	/**
	 * What the add form posted, cleaned only enough to send back (the
	 * service checks everything). Site roles and the Limit count only when
	 * the form showed them (roles_shown=1): otherwise the starting choice.
	 * A ticked project with no role chosen is sent as role 0, which the
	 * service refuses with a reason.
	 *
	 * @return array{name:string, login:string, contact:string, how:string, must:bool, roles:?list<int>, limit:?int, projects:array<int,int>}
	 */
	function people_new_typed(Request $request): array
		{
		$roles = null;
		$limit = null;

		if ($request->post('roles_shown') === '1')
			{
			$roles = [];

			foreach ($request->postArray('site_roles') as $v)
				{
				if (is_string($v) && preg_match('/\A\d{1,18}\z/', $v) === 1)
					{
					$roles[] = (int) $v;
					}
				}

			$limit = $request->postInt('limit');
			}

		$projects = [];
		$picked   = $request->postArray('project_role');

		foreach ($request->postArray('add_project') as $pid)
			{
			if (is_string($pid) && preg_match('/\A\d{1,18}\z/', $pid) === 1)
				{
				$rid                  = $picked[$pid] ?? '';
				$projects[(int) $pid] = is_string($rid) && preg_match('/\A\d{1,18}\z/', $rid) === 1 ? (int) $rid : 0;
				}
			}

		return [
			'name'     => (string) $request->post('display_name', ''),
			'login'    => (string) $request->post('login_name', ''),
			'contact'  => trim((string) $request->post('contact_email', '')),
			'how'      => $request->post('how') === 'invite' ? 'invite' : 'typed',
			'must'     => $request->post('must_change') === '1',
			'roles'    => $roles,
			'limit'    => $limit,
			'projects' => $projects,
			];
		}
	}

if (!function_exists('people_new_page'))
	{
	/**
	 * @param array<string,string> $fields
	 * @param array{name:string, login:string, contact:string, how:string, must:bool, roles:?list<int>, limit:?int, projects:array<int,int>} $typed
	 */
	function people_new_page(Deps $deps, ?string $error, array $fields, array $typed): Response
		{
		$svc     = $deps->people();
		$choices = $svc->addChoices();
		$roles   = $svc->roleChoices();
		$member  = null;
		$full    = null;

		foreach ($roles['siteRoles'] as $r)
			{
			$member = $r['key'] === 'member' ? $r['id'] : $member;
			}

		foreach ($roles['limits'] as $r)
			{
			$full = $r['key'] === 'full' ? $r['id'] : $full;
			}

		$ticked = [];

		foreach ($typed['roles'] ?? ($member === null ? [] : [$member]) as $rid)
			{
			$ticked[$rid] = true;
			}

		return Response::html($deps->view()->render('admin/person-new', [
			'tab'          => 'people',
			'error'        => $error,
			'fields'       => $fields,
			'typed'        => $typed,
			'mailOn'       => $deps->mail()->isSetUp(),
			// Not 'canRoles': that is the shared tab flag, and the engine refuses
			// page data under a shared name.
			'giveRoles'    => $svc->mayGiveRoles(),
			'siteRoles'    => $roles['siteRoles'],
			'limits'       => $roles['limits'],
			'tickedRoles'  => $ticked,
			'limitId'      => $typed['limit'] ?? $full,
			'projects'     => $choices['projects'],
			'projectRoles' => $choices['roles'],
			'defaultRole'  => $choices['member'],
			'minimum'      => PasswordPolicy::MINIMUM_LENGTH,
			'inviteFor'    => $svc->inviteFor(),
			]));
		}
	}

// ======================================================== person's page

if (!function_exists('person_show'))
	{
	function person_show(Request $request, Deps $deps): Response
		{
		return person_page($request, $deps, people_id($request), null, null);
		}
	}

if (!function_exists('person_page'))
	{
	/**
	 * @param ?array{name:string, login:string} $typed the details boxes after a refusal
	 */
	function person_page(Request $request, Deps $deps, int $id, ?PeopleRefused $refused, ?array $typed): Response
		{
		try
			{
			$d = $deps->people()->person($id);
			}
		catch (PeopleRefused)
			{
			throw new NotFound();
			}

		$zone = $d['zone'];
		$p    = $d['person'];
		$det  = $d['details'];

		$logins = [];

		foreach ($d['logins'] as $l)
			{
			$logins[] = $l + ['startedText' => people_time($l['started'], $zone), 'seenText' => people_time($l['seen'], $zone)];
			}

		$passkeys = [];

		foreach ($d['passkeys'] as $k)
			{
			$passkeys[] = $k + [
				'addedText' => people_time($k['createdUnix'], $zone),
				'usedText'  => $k['lastUsedUnix'] === null ? 'Never' : people_time($k['lastUsedUnix'], $zone),
				];
			}

		$linked = [];

		foreach ($d['responsibleFor'] as $l)
			{
			$linked[$l['id']] = true;
			}

		$by = [];

		foreach ($d['responsiblePeople'] as $l)
			{
			$by[$l['id']] = true;
			}

		$response = Response::html($deps->view()->render('admin/person', [
			'tab'         => 'people',
			'notice'      => $refused === null ? person_notice($request, $deps, $d) : null,
			'error'       => $refused?->getMessage(),
			'fields'      => $refused?->fields ?? [],
			'nameBox'     => $typed['name'] ?? $p['name'],
			'loginBox'    => $typed['login'] ?? $p['login'],
			'p'           => $p,
			'd'           => $d,
			'stateWords'  => people_state_words($d['state'], $det['invited'] ?? null, $zone),
			'createdText' => ($det['created'] ?? null) === null ? 'Not recorded' : people_time($det['created'], $zone),
			'lastText'    => ($det['lastLogin'] ?? null) === null ? 'Never' : people_time($det['lastLogin'], $zone),
			'pwText'      => ($det['passwordChanged'] ?? null) === null ? 'Not recorded' : people_time($det['passwordChanged'], $zone),
			'inviteText'  => $d['inviteEnds'] === null ? null : people_time($d['inviteEnds'], $zone),
			'logins'      => $logins,
			'passkeys'    => $passkeys,
			// Whom this person could be made responsible for: not an Owner,
			// not already linked. Who could be made responsible for them:
			// anyone active not already linked (not for an Owner at all).
			'forChoices'  => array_values(array_filter($d['linkChoices'], static fn (array $x): bool => !$x['owner'] && !isset($linked[$x['id']]))),
			'byChoices'   => $p['owner'] ? [] : array_values(array_filter($d['linkChoices'], static fn (array $x): bool => !isset($by[$x['id']]))),
			'zone'        => $zone,
			'canAct'      => $d['mayChange'] && !$p['removed'],
			]));

		return $refused === null ? $response : $response->withStatus(422);
		}
	}

if (!function_exists('person_notice'))
	{
	/**
	 * The message for ?done=<code>. Mail outcomes name the address partly
	 * hidden, read from the person's row, never from the address bar.
	 *
	 * @param array<string,mixed> $d PeopleService::person()
	 */
	function person_notice(Request $request, Deps $deps, array $d): ?string
		{
		$code    = (string) $request->query('done', '');
		$contact = $d['person']['contact'];
		$pending = $d['details']['pending'] ?? null;
		$svc     = $deps->people();
		$masked  = $contact === null ? 'their address' : PasswordResetService::maskAddress((string) $contact);
		$waiting = $pending ?? $contact;
		$waiting = $waiting === null ? 'the new address' : PasswordResetService::maskAddress((string) $waiting);

		return match ($code)
			{
			'created'           => 'Added.' . ($contact !== null && !($d['details']['verified'] ?? false)
				? ' Their contact address is not confirmed yet: use "Change" beside it to send a confirmation link or mark it confirmed.' : ''),
			'invited-sent'      => 'Added, and an invitation was sent to ' . $masked . '. It works for ' . $svc->inviteFor() . '.',
			'invited-retrying'  => 'Added. The invitation to ' . $masked . ' could not be sent just now; it will be tried again for 30 minutes.',
			'invited-failed'    => 'Added, but the invitation could not be sent. Use "Send again" later, or set a password instead.',
			'resent-sent'       => 'A new invitation was sent to ' . $masked . '. It works for ' . $svc->inviteFor() . '; the earlier link no longer works.',
			'resent-retrying'   => 'The new invitation could not be sent just now; it will be tried again for 30 minutes. The earlier link no longer works.',
			'resent-failed'     => 'The new invitation could not be sent; the earlier link no longer works. Try "Send again" later.',
			'reset-sent'        => 'A reset link was sent to ' . $masked . '. It works for ' . $svc->resetFor() . '.',
			'reset-retrying'    => 'The reset link to ' . $masked . ' could not be sent just now; it will be tried again for 30 minutes.',
			'reset-failed'      => 'The reset link could not be sent. Try again later, or set a password instead.',
			'saved'             => 'Saved.',
			'same'              => 'Nothing had changed.',
			'off'               => 'Switched off. Every login of theirs has ended and their emailed links no longer work.',
			'on'                => 'Switched back on. They can log in again.',
			'password'          => 'Password set. Every login of theirs has ended; they have been told by mail where mail can reach them.',
			'ended'             => 'Every login of theirs has ended.',
			'passkey'           => 'Passkey removed. It no longer logs them in, and every browser logged in with it is logged out.',
			'passkey-gone'      => 'That passkey had already been removed.',
			'contact-sent'      => 'A confirmation link was sent to ' . $waiting . '. It works for ' . $svc->confirmFor() . '. Until it is used, a confirmed address they had keeps working.',
			'contact-retrying'  => 'The confirmation link could not be sent just now; it will be tried again for 30 minutes.',
			'contact-failed'    => 'The confirmation link could not be sent. Try again later, or mark the address confirmed.',
			'contact-confirmed' => 'Contact address saved as confirmed.',
			'contact-removed'   => 'Contact address removed. Reset links can no longer reach them.',
			'contact-unchanged' => 'That is already their contact address.',
			'owner-made'        => 'They are now an Owner.',
			'owner-removed'     => 'They are no longer an Owner.',
			'link'              => 'Saved.',
			'removed'           => 'Personal details removed. This person is now ' . $d['person']['name'] . ' everywhere on the site, the log included.',
			default             => null,
			};
		}
	}

if (!function_exists('person_details'))
	{
	function person_details(Request $request, Deps $deps): Response
		{
		$id    = people_id($request);
		$name  = (string) $request->post('display_name', '');
		$login = (string) $request->post('login_name', '');

		try
			{
			$changed = $deps->people()->change($id, $name, $login);
			}
		catch (PeopleRefused $e)
			{
			return person_page($request, $deps, $id, $e, ['name' => $name, 'login' => $login]);
			}

		return people_back($id, $changed ? 'saved' : 'same');
		}
	}

if (!function_exists('person_switch_off'))
	{
	function person_switch_off(Request $request, Deps $deps): Response
		{
		return people_act($request, $deps, static fn (int $id): string => $deps->people()->switchOff($id) ? 'off' : 'same');
		}
	}

if (!function_exists('person_switch_on'))
	{
	function person_switch_on(Request $request, Deps $deps): Response
		{
		return people_act($request, $deps, static fn (int $id): string => $deps->people()->switchOn($id) ? 'on' : 'same');
		}
	}

if (!function_exists('person_reset_link'))
	{
	function person_reset_link(Request $request, Deps $deps): Response
		{
		return people_act($request, $deps, static fn (int $id): string => 'reset-' . $deps->people()->sendReset($id, $request));
		}
	}

if (!function_exists('person_end_logins'))
	{
	function person_end_logins(Request $request, Deps $deps): Response
		{
		return people_act($request, $deps, static function (int $id) use ($deps, $request): string
			{
			$deps->people()->endLogins($id, $request, PeopleService::AREA_ADMIN);

			return 'ended';
			});
		}
	}

if (!function_exists('person_passkey_remove'))
	{
	function person_passkey_remove(Request $request, Deps $deps): Response
		{
		$pk = (int) $request->route('passkey', '0');

		return people_act($request, $deps, static fn (int $id): string => $deps->people()->removePasskey($id, $pk, $request) ? 'passkey' : 'passkey-gone');
		}
	}

if (!function_exists('person_invite_again'))
	{
	function person_invite_again(Request $request, Deps $deps): Response
		{
		return people_act($request, $deps, static fn (int $id): string => 'resent-' . $deps->people()->resendInvite($id));
		}
	}

// ===================================================== Set a password

if (!function_exists('person_password_form'))
	{
	function person_password_form(Request $request, Deps $deps): Response
		{
		return people_password_page($request, $deps, people_id($request), 'admin', null, true);
		}
	}

if (!function_exists('person_password'))
	{
	function person_password(Request $request, Deps $deps): Response
		{
		return people_password_post($request, $deps, people_id($request), 'admin');
		}
	}

if (!function_exists('child_password_form'))
	{
	function child_password_form(Request $request, Deps $deps): Response
		{
		// Decision 44 A (Danny, 2026-10-20): "choose your own" starts unticked
		// here; the person responsible usually keeps a young child's password.
		// The People page's form starts ticked (Q3 A).
		return people_password_page($request, $deps, (int) $request->route('user', '0'), 'account', null, false);
		}
	}

if (!function_exists('child_password'))
	{
	function child_password(Request $request, Deps $deps): Response
		{
		return people_password_post($request, $deps, (int) $request->route('user', '0'), 'account');
		}
	}

if (!function_exists('child_end_logins'))
	{
	function child_end_logins(Request $request, Deps $deps): Response
		{
		try
			{
			$deps->people()->endLogins((int) $request->route('user', '0'), $request, PeopleService::AREA_ACCOUNT);
			}
		catch (PeopleRefused $e)
			{
			require_once __DIR__ . '/account.php';

			return account_acting_for_page($request, $deps, $e->getMessage())->withStatus(422);
			}

		return Response::redirect('/account/acting-for?done=ended');
		}
	}

if (!function_exists('people_password_post'))
	{
	/**
	 * Shared by the People page ('admin') and the person responsible
	 * ('account'); the area is passed on, so each uses only its own rule
	 * (PeopleService::AREA_*, C8 Part 4).
	 */
	function people_password_post(Request $request, Deps $deps, int $id, string $area): Response
		{
		$must = $request->post('must_change') === '1';

		try
			{
			$deps->people()->setPassword($id, (string) $request->post('new_password', ''), $must, $area === 'admin' ? PeopleService::AREA_ADMIN : PeopleService::AREA_ACCOUNT);
			}
		catch (PeopleRefused $e)
			{
			return people_password_page($request, $deps, $id, $area, $e->getMessage(), $must)->withStatus(422);
			}

		return Response::redirect($area === 'admin' ? '/admin/people/' . $id . '?done=password' : '/account/acting-for?done=password');
		}
	}

if (!function_exists('people_password_page'))
	{
	/**
	 * The "Set a password" form. Someone it cannot be shown for (no such
	 * person: 404; yourself, switched off: the reason on the page it came
	 * from); anyone who may not help them gets PeopleService's 403.
	 */
	function people_password_page(Request $request, Deps $deps, int $id, string $area, ?string $error, bool $must): Response
		{
		try
			{
			$who = $deps->people()->helpTarget($id, $area === 'admin' ? PeopleService::AREA_ADMIN : PeopleService::AREA_ACCOUNT);
			}
		catch (PeopleRefused $e)
			{
			if ($area === 'account')
				{
				require_once __DIR__ . '/account.php';

				return account_acting_for_page($request, $deps, $e->getMessage())->withStatus(422);
				}

			return person_page(new Request('GET', '/admin/people/' . $id, [], [], [], [], ''), $deps, $id, $e, null);
			}

		return Response::html($deps->view()->render('admin/person-password', [
			'tab'     => $area === 'admin' ? 'people' : 'acting',
			'area'    => $area,
			'who'     => $who,
			'action'  => $area === 'admin' ? '/admin/people/' . $id . '/password' : '/account/acting-for/' . $id . '/password',
			'back'    => $area === 'admin' ? '/admin/people/' . $id : '/account/acting-for',
			'error'   => $error,
			'must'    => $must,
			'minimum' => PasswordPolicy::MINIMUM_LENGTH,
			]));
		}
	}

// ===================================================== contact address

if (!function_exists('person_contact_form'))
	{
	function person_contact_form(Request $request, Deps $deps): Response
		{
		return person_contact_page($deps, people_id($request), null, [], '', 'send');
		}
	}

if (!function_exists('person_contact'))
	{
	function person_contact(Request $request, Deps $deps): Response
		{
		$id      = people_id($request);
		$action  = (string) $request->post('action', '');
		$how     = $action === 'remove' ? 'remove' : ((string) $request->post('how') === 'confirmed' ? 'confirmed' : 'send');
		$address = (string) $request->post('contact_email', '');

		try
			{
			$code = $deps->people()->setContact($id, $how === 'remove' ? null : $address, $how, $request->post('vouched') === '1');
			}
		catch (PeopleRefused $e)
			{
			return person_contact_page($deps, $id, $e->getMessage(), $e->fields, $address, $how)->withStatus(422);
			}

		return people_back($id, 'contact-' . $code);
		}
	}

if (!function_exists('person_contact_page'))
	{
	/** @param array<string,string> $fields */
	function person_contact_page(Deps $deps, int $id, ?string $error, array $fields, string $typed, string $how): Response
		{
		try
			{
			$d = $deps->people()->person($id);
			}
		catch (PeopleRefused)
			{
			throw new NotFound();
			}

		return Response::html($deps->view()->render('admin/person-contact', [
			'tab'       => 'people',
			'p'         => $d['person'],
			'verified'  => $d['details']['verified'] ?? false,
			'pending'   => $d['details']['pending'] ?? null,
			'mailOn'    => $d['mailOn'],
			'error'     => $error,
			'fields'    => $fields,
			'typed'     => $typed,
			'how'       => $how,
			'confirmFor'=> $deps->people()->confirmFor(),
			]));
		}
	}

// ================================================================= Owner

if (!function_exists('person_owner_form'))
	{
	function person_owner_form(Request $request, Deps $deps): Response
		{
		return person_owner_page($deps, people_id($request), null);
		}
	}

if (!function_exists('person_owner'))
	{
	function person_owner(Request $request, Deps $deps): Response
		{
		$id   = people_id($request);
		$make = $request->post('owner') === '1';

		try
			{
			$deps->people()->setOwner($id, $make, (string) $request->post('current_password', ''), $request);
			}
		catch (PeopleRefused $e)
			{
			return person_owner_page($deps, $id, $e->getMessage())->withStatus(422);
			}

		return people_back($id, $make ? 'owner-made' : 'owner-removed');
		}
	}

if (!function_exists('person_owner_page'))
	{
	function person_owner_page(Deps $deps, int $id, ?string $error): Response
		{
		try
			{
			$d = $deps->people()->person($id);
			}
		catch (PeopleRefused)
			{
			throw new NotFound();
			}

		if (!$d['viewerOwner'])
			{
			throw new \Bfm\Core\Http\Forbidden('Only an Owner can make or remove an Owner.');
			}

		return Response::html($deps->view()->render('admin/person-owner', [
			'tab'   => 'people',
			'p'     => $d['person'],
			'make'  => !$d['person']['owner'],
			'error' => $error,
			]));
		}
	}

// ===================================================== responsible for

if (!function_exists('person_links'))
	{
	/**
	 * One form, four actions (Q13 A), each naming both people:
	 *   for     this person becomes responsible for the one chosen
	 *   by      the one chosen becomes responsible for this person
	 *   remove  ends the link responsible -> for
	 *   copies  copies of the notifications of 'for' to 'responsible' on or off
	 */
	function person_links(Request $request, Deps $deps): Response
		{
		$id     = people_id($request);
		$other  = (int) $request->postInt('other', 0);
		$resp   = (int) $request->postInt('responsible', 0);
		$for    = (int) $request->postInt('for', 0);
		$svc    = $deps->people();
		$action = (string) $request->post('action', '');

		try
			{
			$changed = match ($action)
				{
				'for'    => $svc->addLink($id, $other),
				'by'     => $svc->addLink($other, $id),
				'remove' => $svc->removeLink($resp, $for),
				'copies' => $svc->setCopies($resp, $for, $request->post('copies') === '1'),
				default  => throw new PeopleRefused('Choose what to change.'),
				};
			}
		catch (PeopleRefused $e)
			{
			return person_page($request, $deps, $id, $e, null);
			}

		return people_back($id, $changed ? 'link' : 'same');
		}
	}

// ============================================ remove personal details

if (!function_exists('person_remove_form'))
	{
	function person_remove_form(Request $request, Deps $deps): Response
		{
		return person_remove_page($deps, people_id($request), null, []);
		}
	}

if (!function_exists('person_remove'))
	{
	function person_remove(Request $request, Deps $deps): Response
		{
		$id = people_id($request);

		try
			{
			$deps->people()->removeDetails($id, (string) $request->post('confirm_name', ''));
			}
		catch (PeopleRefused $e)
			{
			return person_remove_page($deps, $id, $e->getMessage(), $e->fields)->withStatus(422);
			}

		return people_back($id, 'removed');
		}
	}

if (!function_exists('person_remove_page'))
	{
	/**
	 * What goes and what stays, then the name typed in to confirm (section
	 * 7). Someone it cannot be done for (active, an Owner, yourself, already
	 * removed) gets the page with the reason and no button; the service
	 * refuses the POST anyway.
	 *
	 * @param array<string,string> $fields
	 */
	function person_remove_page(Deps $deps, int $id, ?string $error, array $fields): Response
		{
		try
			{
			$d = $deps->people()->person($id);
			}
		catch (PeopleRefused)
			{
			throw new NotFound();
			}

		$p   = $d['person'];
		$why = match (true)
			{
			$p['removed']    => 'This person\'s details were already removed.',
			$d['self']       => 'You cannot remove your own details here.',
			$p['owner']      => 'An Owner\'s details cannot be removed. Remove them as an Owner first.',
			!$d['mayChange'] => 'Only an Owner can change an Owner.',
			$p['active']     => 'Switch this person off first. Their details can be removed only once they are switched off.',
			default          => null,
			};

		return Response::html($deps->view()->render('admin/person-remove', [
			'tab'         => 'people',
			'p'           => $p,
			'why'         => $why,
			'error'       => $error,
			'fields'      => $fields,
			'newName'     => \Bfm\Core\People\PeopleStore::removedName($p['id']),
			]));
		}
	}

// ============================================================ invitations

if (!function_exists('invite_form'))
	{
	function invite_form(Request $request, Deps $deps): Response
		{
		$token = (string) $request->route('token', '');

		return invite_page($deps, $token, $deps->invitations()->check($token), []);
		}
	}

if (!function_exists('invite_accept'))
	{
	function invite_accept(Request $request, Deps $deps): Response
		{
		$token = (string) $request->route('token', '');
		$inv   = $deps->invitations();
		$out   = $inv->accept($token, (string) $request->post('new_password', ''), (string) $request->post('new_password_confirm', ''), $request);

		if ($out['login'] !== null)
			{
			return $out['login']->applyCookies(Response::redirect('/'), $request->isSecure());
			}

		if ($out['dead'])
			{
			return invite_page($deps, $token, null, []);
			}

		return invite_page($deps, $token, $inv->check($token), $out['errors'])->withStatus(422);
		}
	}

if (!function_exists('invite_page'))
	{
	/**
	 * @param ?array{name:string, loginName:string} $who null: the link is dead
	 * @param list<string> $errors
	 */
	function invite_page(Deps $deps, string $token, ?array $who, array $errors): Response
		{
		return Response::html($deps->view()->render('auth/invite', [
			'valid'     => $who !== null,
			'dead'      => InvitationService::deadMessage(),
			'token'     => $token,
			'name'      => $who['name'] ?? '',
			'loginName' => $who['loginName'] ?? '',
			'errors'    => $errors,
			'minimum'   => $deps->invitations()->passwordMinimum(),
			]));
		}
	}

// ================================================================ shared

if (!function_exists('people_id'))
	{
	function people_id(Request $request): int
		{
		return (int) $request->route('id', '0');
		}
	}

if (!function_exists('people_back'))
	{
	function people_back(int $id, string $code): Response
		{
		return Response::redirect('/admin/people/' . $id . '?done=' . $code);
		}
	}

if (!function_exists('people_act'))
	{
	/**
	 * Runs one change on the person in the address; back to their page with
	 * the code it returns, or their page with the refusal.
	 *
	 * @param callable(int): string $work
	 */
	function people_act(Request $request, Deps $deps, callable $work): Response
		{
		$id = people_id($request);

		try
			{
			$code = $work($id);
			}
		catch (PeopleRefused $e)
			{
			return person_page($request, $deps, $id, $e, null);
			}

		return people_back($id, $code);
		}
	}

// ======================================================= a person's page

if (!function_exists('person_profile'))
	{
	/**
	 * GET /people/{id} (C8 Q22 A, section 10): the person's name and the
	 * projects the reader shares with them. PersonPages decides who may
	 * open it; anyone else, and a person who does not exist, get 404.
	 */
	function person_profile(Request $request, Deps $deps): Response
		{
		$p = $deps->personPages()->page(people_id($request));

		return Response::html($deps->view()->render('person-page', [
			'person' => $p,
			]));
		}
	}

if (!function_exists('people_time'))
	{
	/** Unix seconds in the reader's zone ("Oct 20, 2026 8:15 AM"). */
	function people_time(int $unix, string $zone): string
		{
		try
			{
			$z = new \DateTimeZone($zone);
			}
		catch (\Exception)
			{
			$z = new \DateTimeZone('UTC');
			}

		return (new \DateTimeImmutable('@' . $unix))->setTimezone($z)->format('M j, Y g:i A');
		}
	}

if (!function_exists('people_state_words'))
	{
	/** Active / Switched off / Invited (date) / Details removed. */
	function people_state_words(string $state, ?int $invitedUnix, string $zone): string
		{
		return match ($state)
			{
			'removed' => 'Details removed',
			'off'     => 'Switched off',
			'invited' => 'Invited, not yet joined' . ($invitedUnix === null ? '' : ' (' . (new \DateTimeImmutable('@' . $invitedUnix))->setTimezone(new \DateTimeZone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC'))->format('M j, Y') . ')'),
			default   => 'Active',
			};
		}
	}
