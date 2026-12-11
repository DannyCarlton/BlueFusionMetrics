/*
 * Time zone picker (C8 General tab). Vanilla, no dependencies.
 *
 * Works on any element marked data-zone-picker holding a <select> of
 * optgroups and an input.zone-filter (hidden until this runs, so without
 * script there is never a dead box):
 *
 *   - Filter: the list is rebuilt from a snapshot as you type (hiding
 *     <option> elements does not work in Safari). The choice is kept if it
 *     survives the filter; otherwise the first match is taken, so the
 *     field is never left empty. Enter moves to the list instead of
 *     sending the form.
 *   - Picking (Q5 A, 2026-12-11): a click on a zone in the open list, or
 *     Enter on it, closes the list to one line showing the choice and
 *     clears the search, so the pick is visibly made.
 *   - Browser's zone: a hint names it with a "Use it" button (Q5, shown
 *     whenever the browser's zone is in the list, so it is one click away
 *     again after a search). Never chosen by itself: this picker edits a
 *     zone that is already set.
 */
(function ()
	{
	"use strict";

	function setUp(box)
		{
		var select = box.querySelector("select");
		var filter = box.querySelector("input.zone-filter");
		var hint   = box.querySelector("[data-zone-detected]");

		if (!select || !filter)
			{
			return;
			}

		var all = [];

		Array.prototype.forEach.call(select.querySelectorAll("optgroup"), function (group)
			{
			Array.prototype.forEach.call(group.querySelectorAll("option"), function (option)
				{
				all.push({ region: group.label, value: option.value, label: option.textContent });
				});
			});

		function repopulate(term)
			{
			var needle = term.toLowerCase().replace(/_/g, " ");
			var keep   = select.value;
			var groups = {};
			var order  = [];

			all.forEach(function (zone)
				{
				if (needle && zone.label.toLowerCase().indexOf(needle) === -1)
					{
					return;
					}

				if (!groups[zone.region])
					{
					groups[zone.region] = [];
					order.push(zone.region);
					}

				groups[zone.region].push(zone);
				});

			select.textContent = "";

			order.forEach(function (region)
				{
				var group = document.createElement("optgroup");
				group.label = region;

				groups[region].forEach(function (zone)
					{
					var option = document.createElement("option");
					option.value = zone.value;
					option.textContent = zone.label;
					group.appendChild(option);
					});

				select.appendChild(group);
				});

			if (Array.prototype.some.call(select.options, function (o) { return o.value === keep; }))
				{
				select.value = keep;
				}
			else if (select.options.length)
				{
				select.selectedIndex = 0;
				}

			select.size = select.options.length > 1 && needle ? Math.min(8, select.options.length) : 1;
			}

		filter.hidden = false;

		filter.addEventListener("input", function ()
			{
			repopulate(filter.value);
			});

		filter.addEventListener("keydown", function (event)
			{
			if (event.key === "Enter")
				{
				event.preventDefault();
				select.focus();
				}
			});

		// A click on the list's scroll bar is not a pick: its target is the
		// select, not an option.
		function choose()
			{
			filter.value = "";
			repopulate("");
			select.focus();
			}

		select.addEventListener("click", function (event)
			{
			if (select.size > 1 && event.target && event.target.tagName === "OPTION")
				{
				choose();
				}
			});

		select.addEventListener("keydown", function (event)
			{
			if (event.key === "Enter" && select.size > 1)
				{
				event.preventDefault();
				choose();
				}
			});

		var detected = null;

		try
			{
			detected = Intl.DateTimeFormat().resolvedOptions().timeZone;
			}
		catch (e)
			{
			detected = null;
			}

		if (!hint || !detected || !all.some(function (z) { return z.value === detected; }))
			{
			return;
			}

		hint.textContent = "Your browser is set to " + detected.replace(/_/g, " ") + ". ";

		var use = document.createElement("button");
		use.type = "button";
		use.className = "btn-link";
		use.textContent = "Use it";
		use.addEventListener("click", function ()
			{
			filter.value = "";
			repopulate("");
			select.value = detected;
			select.focus();
			});

		hint.appendChild(use);
		hint.hidden = false;
		}

	document.addEventListener("DOMContentLoaded", function ()
		{
		Array.prototype.forEach.call(document.querySelectorAll("[data-zone-picker]"), setUp);
		});
	}());
