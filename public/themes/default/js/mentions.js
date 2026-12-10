/*
 * The @ list for mentions (C3 plan section 8, Q12 B). Loaded by the item
 * and discussion pages, the comment change page and the discussion form;
 * does nothing without a textarea[data-mention-url].
 *
 * Typing @ at the start of a word in such a box opens a short list of the
 * people who can read these comments, filtered by what follows the @.
 * Up / Down move, Enter or Tab chooses, Escape closes; a click chooses.
 * Choosing puts the stored form into the box: @[Pat Carlton](u:42). The
 * page shows the person's current name in its place once saved.
 *
 * The list comes from the box's data-mention-url (JSON: {ok, people:
 * [{id, name}]}), fetched once per address and kept for the page. Names
 * and numbers only; the server decides who is on it.
 *
 * Without this script, @ and a login name (@pat@carlton.home) is turned
 * into a mention when the comment is saved.
 *
 * Listeners are on the document, so boxes swapped in by comments.js work
 * without binding. Built with DOM calls only (no innerHTML).
 */
(function () {
  "use strict";

  if (typeof window.fetch !== "function" || typeof window.Promise !== "function") {
    return;
  }

  var MAX_SHOWN = 8;
  var TRIGGER = /(^|[\s(>])@([^\s@\[\]()]{0,40})$/;
  var cache = {};
  var open = null;   // {box, list, status, people, start, active}
  var serial = 0;

  function sameSite(url) {
    try {
      var u = new URL(url, window.location.href);
      return u.origin === window.location.origin ? u.href : null;
    } catch (e) {
      return null;
    }
  }

  /* The people for one address: fetched once, then kept. */
  function peopleFor(box) {
    var url = sameSite(box.getAttribute("data-mention-url") || "");
    if (!url) { return Promise.resolve([]); }

    if (!cache[url]) {
      cache[url] = fetch(url, {
        method: "GET",
        credentials: "same-origin",
        headers: { "Accept": "application/json" }
      }).then(function (response) {
        var type = response.headers.get("Content-Type") || "";
        if (!response.ok || type.indexOf("application/json") === -1) { return { people: [] }; }
        return response.json();
      }).then(function (data) {
        if (!data || data.ok !== true || !Array.isArray(data.people)) { return []; }
        return data.people.filter(function (p) {
          return p && typeof p.id === "number" && typeof p.name === "string" && p.name !== "";
        });
      }).catch(function () {
        delete cache[url];
        return [];
      });
    }

    return cache[url];
  }

  /* Names starting with the query first, then any word starting with it, then containing it. */
  function matches(people, query) {
    var q = query.toLowerCase();
    var first = [], word = [], inside = [];

    people.forEach(function (p) {
      var name = p.name.toLowerCase();
      if (q === "" || name.indexOf(q) === 0) { first.push(p); }
      else if (name.indexOf(" " + q) !== -1) { word.push(p); }
      else if (name.indexOf(q) !== -1) { inside.push(p); }
    });

    return first.concat(word, inside).slice(0, MAX_SHOWN);
  }

  function caretQuery(box) {
    if (typeof box.selectionStart !== "number" || box.selectionStart !== box.selectionEnd) { return null; }
    var before = box.value.slice(0, box.selectionStart);
    var m = TRIGGER.exec(before);
    if (!m) { return null; }
    return { query: m[2], start: box.selectionStart - m[2].length - 1 };
  }

  function close() {
    if (!open) { return; }
    var box = open.box;
    if (open.list.parentNode) { open.list.parentNode.removeChild(open.list); }
    if (open.status.parentNode) { open.status.parentNode.removeChild(open.status); }
    box.setAttribute("aria-expanded", "false");
    box.removeAttribute("aria-activedescendant");
    box.removeAttribute("aria-controls");
    open = null;
  }

  function setActive(n) {
    if (!open) { return; }
    var items = open.list.children;
    if (items.length === 0) { return; }
    open.active = (n + items.length) % items.length;

    for (var i = 0; i < items.length; i++) {
      items[i].setAttribute("aria-selected", i === open.active ? "true" : "false");
    }

    open.box.setAttribute("aria-activedescendant", items[open.active].id);
  }

  function choose(n) {
    if (!open || !open.people[n]) { return; }
    var box = open.box;
    var p = open.people[n];
    var name = p.name.replace(/[\[\]]/g, function (c) { return c === "[" ? "(" : ")"; }).replace(/[\r\n]+/g, " ");
    var text = "@[" + name + "](u:" + String(p.id) + ") ";
    var end = box.selectionStart;
    var start = open.start;

    box.value = box.value.slice(0, start) + text + box.value.slice(end);
    close();
    box.focus();
    box.setSelectionRange(start + text.length, start + text.length);
  }

  function show(box, people, start) {
    if (open && open.box !== box) { close(); }

    if (people.length === 0) {
      close();
      return;
    }

    if (!open) {
      serial++;
      var list = document.createElement("ul");
      list.id = "mention-list-" + serial;
      list.className = "mention-list";
      list.setAttribute("role", "listbox");
      list.setAttribute("aria-label", "People to mention");

      // A click chooses without the box losing focus first.
      list.addEventListener("mousedown", function (event) {
        var li = event.target.closest ? event.target.closest("li[data-n]") : null;
        event.preventDefault();
        if (li) { choose(parseInt(li.getAttribute("data-n"), 10)); }
      });

      var status = document.createElement("span");
      status.className = "visually-hidden";
      status.setAttribute("role", "status");

      box.parentNode.insertBefore(list, box.nextSibling);
      box.parentNode.insertBefore(status, list.nextSibling);
      open = { box: box, list: list, status: status, people: [], start: start, active: 0 };
      box.setAttribute("aria-controls", list.id);
      box.setAttribute("aria-expanded", "true");
    }

    open.people = people;
    open.start = start;

    while (open.list.firstChild) { open.list.removeChild(open.list.firstChild); }

    people.forEach(function (p, n) {
      var li = document.createElement("li");
      li.id = open.list.id + "-" + n;
      li.setAttribute("role", "option");
      li.setAttribute("data-n", String(n));
      li.textContent = p.name;
      open.list.appendChild(li);
    });

    // Just below the box, inside its field.
    open.list.style.top = String(box.offsetTop + box.offsetHeight) + "px";
    open.list.style.left = String(box.offsetLeft) + "px";
    open.status.textContent = people.length + (people.length === 1 ? " name" : " names") + ". Up and down to choose, Enter to insert.";
    setActive(0);
  }

  function update(box) {
    var at = caretQuery(box);
    if (!at) { close(); return; }

    peopleFor(box).then(function (people) {
      // The box may have moved on while the list was fetched.
      var now = caretQuery(box);
      if (!now || document.activeElement !== box) { return; }
      show(box, matches(people, now.query), now.start);
    });
  }

  function isMentionBox(el) {
    return el && el.tagName === "TEXTAREA" && el.hasAttribute("data-mention-url");
  }

  document.addEventListener("input", function (event) {
    var box = event.target;
    if (!isMentionBox(box)) { return; }
    if (!box.hasAttribute("aria-autocomplete")) {
      box.setAttribute("aria-autocomplete", "list");
      box.setAttribute("aria-expanded", "false");
    }
    update(box);
  });

  document.addEventListener("keydown", function (event) {
    if (!open || event.target !== open.box) { return; }

    if (event.key === "ArrowDown" || event.key === "Down") {
      event.preventDefault();
      setActive(open.active + 1);
    } else if (event.key === "ArrowUp" || event.key === "Up") {
      event.preventDefault();
      setActive(open.active - 1);
    } else if (event.key === "Enter" || event.key === "Tab") {
      if (event.shiftKey || event.ctrlKey || event.altKey || event.metaKey) { return; }
      event.preventDefault();
      choose(open.active);
    } else if (event.key === "Escape" || event.key === "Esc") {
      event.preventDefault();
      event.stopPropagation();
      close();
    }
  });

  // Moving the caret away from the @ word, or leaving the box, closes it.
  document.addEventListener("click", function (event) {
    if (open && event.target === open.box) { update(open.box); }
  });

  document.addEventListener("focusout", function (event) {
    if (open && event.target === open.box) { close(); }
  });
})();
