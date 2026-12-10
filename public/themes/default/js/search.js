/*
 * search.js (C7 Part 3): on the search page, a change to a filter (Kind,
 * Person, Tag, Hide done) sends the form at once. Without script the
 * Search button does the same; nothing else depends on this file.
 *
 * Both ways leave empty fields out of the address (item 48, 2026-10-19):
 * "search?q=museum&kind=item", not "...&person=&tag=". The page reads a
 * missing field and an empty one the same way.
 */
(function ()
	{
	'use strict';

	var box  = document.querySelector('[data-search-filters]');
	var form = box ? box.closest('form') : null;

	if (!form || typeof FormData === 'undefined' || typeof URLSearchParams === 'undefined')
		{
		return;
		}

	function go()
		{
		var params = new URLSearchParams();

		new FormData(form).forEach(function (value, name)
			{
			if (typeof value === 'string' && value.trim() !== '')
				{
				params.append(name, value);
				}
			});

		var qs = params.toString();

		window.location.assign(form.getAttribute('action') + (qs === '' ? '' : '?' + qs));
		}

	form.addEventListener('submit', function (e)
		{
		e.preventDefault();
		go();
		});

	box.addEventListener('change', function (e)
		{
		var t = e.target;

		if (t && (t.tagName === 'SELECT' || (t.tagName === 'INPUT' && t.type === 'checkbox')))
			{
			go();
			}
		});
	}());
