/*
 * The add-a-person form (C8 P-5 A, Q1 A). The form works without this.
 *
 *  - The login name starts as the contact address: while the login box
 *    has not been typed in by hand, typing an address copies it there.
 *    Once the login box is edited by hand it is left alone.
 *  - The starting-password box shows only while "Type a starting
 *    password" is chosen. Without script it always shows, and the server
 *    ignores it for an invitation.
 */
(function ()
	{
	'use strict';

	var form = document.querySelector('form[data-people-new]');

	if (!form)
		{
		return;
		}

	var contact = form.querySelector('[data-contact]');
	var login   = form.querySelector('[data-login]');
	var typed   = form.querySelector('[data-typed-only]');
	var hows    = form.querySelectorAll('[data-how]');
	var touched = login && login.value !== '' && (!contact || login.value !== contact.value);

	if (contact && login)
		{
		login.addEventListener('input', function ()
			{
			touched = login.value !== '';
			});

		contact.addEventListener('input', function ()
			{
			if (!touched)
				{
				login.value = contact.value.trim().toLowerCase();
				}
			});
		}

	function showTyped()
		{
		if (!typed)
			{
			return;
			}

		var chosen = form.querySelector('[data-how]:checked');
		typed.hidden = chosen !== null && chosen.value === 'invite';
		}

	for (var i = 0; i < hows.length; i++)
		{
		hows[i].addEventListener('change', showTyped);
		}

	showTyped();
	}());
