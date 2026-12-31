/*
 * A project's items, upgraded (C2 plan section 8). Loaded by
 * projects/show; does nothing on a page without [data-items-section].
 *
 * Without this script every control is a plain link or form and works.
 * With it:
 *
 *   Tick, reopen, up, down, quick add: the same forms, posted in the
 *     background with "Accept: application/json". The server answers
 *     {ok: true}, {ok: true, redirect} (a page listing what a done or
 *     reopen click would reach: the browser goes there) or {ok: false,
 *     message} (shown in [data-items-error]). After a change the project
 *     page is fetched again and the items section swapped in, so counts,
 *     order and filters are always the server's; so are the numbers
 *     beside the title.
 *   Add in place: "Add lesson" under a row opens a one-line form there
 *     (a copy of the quick-add form with that row as parent).
 *   Fold: rows with something beneath get a button that shows or hides
 *     it. The server folds beneath level 2 (data-folded); unfolding is
 *     remembered while the page is open.
 *   Sort by due date (Q9 C): a switch remembered in this browser
 *     (localStorage, key bfm.items.sort). The list is re-sorted here, flat,
 *     with each item's path; the stored order never changes. When the page
 *     was asked for with ?sort=due or a filter, the link is just followed.
 *   Drag to reorder: rows the person may reorder (data-reorder) can be
 *     dragged among their siblings, with what is beneath them; the new
 *     order of that set of siblings is posted to data-order-url. The up
 *     and down arrows do the same from the keyboard.
 *
 * Requests: POST, form-encoded, the form secret as _csrf and the
 * X-CSRF-Token header, cookies of this site only. Anything that is not
 * the JSON expected reads as "reload the page".
 *
 * Built with DOM calls only (no innerHTML). The swapped-in section is
 * parsed with DOMParser from the site's own page; scripts in it never run.
 */
(function () {
  "use strict";

  var RELOAD = "Something went wrong. Reload the page and try again.";
  var OFFLINE = "Could not reach the site. Check your connection and try again.";
  var SORT_KEY = "bfm.items.sort";

  if (typeof window.fetch !== "function" || typeof window.URLSearchParams !== "function"
    || typeof window.FormData !== "function" || typeof window.DOMParser !== "function") {
    return;
  }

  var expanded = {};
  var busy = false;

  /* The install's folder, from the layout's bfm-base meta tag (as form-send.js). */
  function basePath() {
    var meta = document.querySelector('meta[name="bfm-base"]');
    var base = meta ? meta.getAttribute("content") || "" : "";
    return /^(\/[A-Za-z0-9._~-]+)*$/.test(base) ? base : "";
  }

  /* Only a site-relative path; anything else goes home. */
  function safePath(path) {
    return (typeof path === "string" && /^\/(?![\/\\])/.test(path) && !/[\x00-\x1f\\]/.test(path)) ? path : "/";
  }

  function readPref() {
    try { return window.localStorage.getItem(SORT_KEY) === "due" ? "due" : "hand"; } catch (e) { return "hand"; }
  }

  function writePref(value) {
    try { window.localStorage.setItem(SORT_KEY, value); } catch (e) { /* private window: not remembered */ }
  }

  function secretIn(section) {
    var field = section.querySelector('input[name="_csrf"]');
    if (field) { return field.value; }
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute("content") || "" : "";
  }

  function rowsOf(list) {
    return list ? Array.prototype.slice.call(list.querySelectorAll(":scope > li.item")) : [];
  }

  function depthOf(row) {
    return parseInt(row.getAttribute("data-depth") || "0", 10) || 0;
  }

  /* The row and everything after it that sits deeper: what is beneath it. */
  function blockOf(rows, row) {
    var at = rows.indexOf(row);
    var depth = depthOf(row);
    var out = [row];
    for (var n = at + 1; n < rows.length && depthOf(rows[n]) > depth; n++) { out.push(rows[n]); }
    return out;
  }

  function init(section) {
    var list = section.querySelector("[data-items]");
    var errorBox = section.querySelector("[data-items-error]");
    var serverFlat = list ? list.classList.contains("flat") : true;
    var sortLink = section.querySelector("[data-sort-toggle]");
    var foldAll = section.querySelector("[data-fold-all]");
    var quickAdd = section.querySelector("form[data-item-add]");

    function showError(message) {
      if (!errorBox) { window.alert(message); return; }
      errorBox.textContent = message;
      errorBox.hidden = false;
      errorBox.setAttribute("tabindex", "-1");
      errorBox.focus();
    }

    /* Post a form's fields (or given ones) in the background. */
    function send(url, body, focus) {
      if (busy) { return; }
      busy = true;
      if (errorBox) { errorBox.hidden = true; }

      fetch(url, {
        method: "POST",
        credentials: "same-origin",
        headers: { "X-CSRF-Token": secretIn(section), "Accept": "application/json" },
        body: body
      }).then(function (response) {
        var type = response.headers.get("Content-Type") || "";
        if (type.indexOf("application/json") === -1) { throw new Error(RELOAD); }
        return response.json();
      }, function () {
        throw new Error(OFFLINE);
      }).then(function (data) {
        if (!data || typeof data !== "object") { throw new Error(RELOAD); }
        if (data.ok === true && typeof data.redirect === "string") {
          window.location.assign(basePath() + safePath(data.redirect));
          return;
        }
        if (data.ok === true) {
          busy = false;
          refresh(focus);
          return;
        }
        throw new Error(typeof data.message === "string" && data.message !== "" ? data.message : RELOAD);
      }).catch(function (err) {
        busy = false;
        showError(err && err.message ? err.message : RELOAD);
      });
    }

    function formBody(form) {
      var body = new URLSearchParams();
      new FormData(form).forEach(function (value, key) {
        if (typeof value === "string") { body.append(key, value); }
      });
      return body;
    }

    function focusFor(el) {
      var row = el.closest("li.item");
      var button = el.closest("form") ? el.closest("form").querySelector("button") : null;
      return {
        row: row ? row.id : null,
        kind: button ? (button.classList.contains("tick") ? "tick" : (button.getAttribute("title") || "")) : "",
        add: el.closest("form[data-item-add]") ? true : false
      };
    }

    // ---- forms: tick, reopen, up, down, quick add, add beneath

    function bindForm(form) {
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        var title = form.querySelector('input[name="title"]');
        if (title && title.value.trim() === "") { title.focus(); return; }
        send(form.getAttribute("action") || "", formBody(form), focusFor(form));
      });
    }

    Array.prototype.forEach.call(section.querySelectorAll("form[data-item-action], form[data-item-add]"), bindForm);

    // ---- add in place

    Array.prototype.forEach.call(section.querySelectorAll("a[data-add-parent]"), function (link) {
      link.addEventListener("click", function (event) {
        if (!quickAdd) { return; }
        event.preventDefault();

        var row = link.closest("li.item");
        var open = row.querySelector("form.add-here");
        if (open) { open.parentNode.removeChild(open); link.focus(); return; }

        var form = quickAdd.cloneNode(true);
        var parent = form.querySelector('input[name="parent"]');
        var input = form.querySelector('input[name="title"]');
        var label = form.querySelector("label");
        var more = form.querySelector("a");
        var id = "add-" + link.getAttribute("data-add-parent");

        form.classList.add("add-here");
        if (parent) { parent.value = link.getAttribute("data-add-parent") || ""; }
        if (input) { input.id = id; input.value = ""; }
        if (label) {
          label.setAttribute("for", id);
          // The link's own words ("Add task", the level name as the server wrote it, U1 Part 3): no
          // "a" before a name that may take "an" ("Add a assignment"), and no lower-casing of "PE class".
          label.textContent = (link.textContent || "").replace(/\s+/g, " ").trim();
        }
        if (more) { more.setAttribute("href", link.getAttribute("href") || "#"); }
        // "Add several" in the copy goes beneath that row too (plan section 10).
        var several = form.querySelector("a[data-add-several]");
        if (several) {
          several.setAttribute("href", (several.getAttribute("href") || "").split("?")[0]
            + "?parent=" + encodeURIComponent(link.getAttribute("data-add-parent") || ""));
        }

        form.addEventListener("keydown", function (e) {
          if (e.key === "Escape") { e.preventDefault(); form.parentNode.removeChild(form); link.focus(); }
        });

        bindForm(form);
        link.parentNode.insertBefore(form, link.nextSibling);
        if (input) { input.focus(); }
      });
    });

    if (!list) { return; }

    // ---- fold

    function hasChildRow(rows, row) {
      var at = rows.indexOf(row);
      return at + 1 < rows.length && depthOf(rows[at + 1]) > depthOf(row);
    }

    function showFolds() {
      var rows = rowsOf(list);
      var shown = [];

      rows.forEach(function (row) {
        var depth = depthOf(row);
        shown.length = depth;
        var visible = shown.every(function (s) { return s; });
        row.hidden = !visible;
        var open = visible && expanded[row.getAttribute("data-id")] === true;
        shown[depth] = open;
        var button = row.querySelector(".fold");
        if (button) {
          button.setAttribute("aria-expanded", open ? "true" : "false");
          button.textContent = open ? "▾" : "▸";
        }
      });
    }

    function addFolds() {
      if (list.classList.contains("flat")) { return; }
      var rows = rowsOf(list);

      rows.forEach(function (row, n) {
        if (!hasChildRow(rows, row) || row.querySelector(".fold")) { return; }
        var id = row.getAttribute("data-id");
        // Opened unless the server folded what is beneath it.
        if (!(id in expanded)) { expanded[id] = rows[n + 1].getAttribute("data-folded") !== "1"; }

        var title = row.querySelector(".ititle");
        var button = document.createElement("button");
        button.type = "button";
        button.className = "fold btn-icon";
        button.setAttribute("aria-label", "Show or hide what is beneath: " + (title ? title.textContent : ""));
        button.addEventListener("click", function () {
          expanded[id] = !expanded[id];
          showFolds();
        });

        var text = row.querySelector(".item-text");
        text.parentNode.insertBefore(button, text);
      });

      if (foldAll) { foldAll.hidden = true; }
      showFolds();
    }

    // ---- sort by due date (client side)

    function applySort(mode) {
      var rows = rowsOf(list);

      if (mode === "due") {
        rows.sort(function (a, b) {
          var da = a.getAttribute("data-due") || "";
          var db = b.getAttribute("data-due") || "";
          if (da === "" || db === "") {
            if (da !== db) { return da === "" ? 1 : -1; }
          } else if (+da !== +db) {
            return +da - +db;
          }
          return (+a.getAttribute("data-order")) - (+b.getAttribute("data-order"));
        });
        rows.forEach(function (row) { row.hidden = false; list.appendChild(row); });
        list.classList.add("flat", "by-due");
        if (sortLink) { sortLink.setAttribute("aria-current", "true"); }
        if (foldAll) { foldAll.hidden = true; }
        return;
      }

      rows.sort(function (a, b) {
        return (+a.getAttribute("data-order")) - (+b.getAttribute("data-order"));
      });
      rows.forEach(function (row) { list.appendChild(row); });
      list.classList.remove("flat", "by-due");
      if (sortLink) { sortLink.removeAttribute("aria-current"); }
      addFolds();
    }

    if (sortLink && !serverFlat) {
      sortLink.addEventListener("click", function (event) {
        event.preventDefault();
        var next = list.classList.contains("by-due") ? "hand" : "due";
        writePref(next);
        applySort(next);
      });
    }

    // ---- drag to reorder (hand order only)

    var dragging = null;

    function clearMarks() {
      Array.prototype.forEach.call(list.querySelectorAll(".drop-before, .drop-after, .dragging"), function (el) {
        el.classList.remove("drop-before", "drop-after", "dragging");
      });
    }

    rowsOf(list).forEach(function (row) {
      if (row.getAttribute("data-reorder") !== "1") { return; }

      var handle = document.createElement("span");
      handle.className = "drag-handle";
      handle.setAttribute("aria-hidden", "true");
      handle.title = "Drag to reorder";
      handle.textContent = "⋮⋮";
      var main = row.querySelector(".item-main");
      main.insertBefore(handle, main.firstChild);
      row.setAttribute("draggable", "true");

      row.addEventListener("dragstart", function (event) {
        if (list.classList.contains("by-due") || event.target !== row) { event.preventDefault(); return; }
        dragging = row;
        row.classList.add("dragging");
        if (event.dataTransfer) {
          event.dataTransfer.effectAllowed = "move";
          event.dataTransfer.setData("text/plain", row.getAttribute("data-id") || "");
        }
      });

      row.addEventListener("dragend", function () {
        dragging = null;
        clearMarks();
      });
    });

    list.addEventListener("dragover", function (event) {
      if (!dragging) { return; }
      var target = event.target.closest ? event.target.closest("li.item") : null;
      if (!target || target === dragging || target.getAttribute("data-parent") !== dragging.getAttribute("data-parent")) { return; }
      event.preventDefault();
      clearMarks();
      dragging.classList.add("dragging");
      var box = target.getBoundingClientRect();
      target.classList.add(event.clientY < box.top + box.height / 2 ? "drop-before" : "drop-after");
    });

    list.addEventListener("drop", function (event) {
      if (!dragging) { return; }
      var target = list.querySelector(".drop-before, .drop-after");
      event.preventDefault();
      if (!target) { clearMarks(); return; }

      var before = target.classList.contains("drop-before");
      var rows = rowsOf(list);
      var moving = blockOf(rows, dragging);
      var targetBlock = blockOf(rows, target);
      var anchor = before ? targetBlock[0] : targetBlock[targetBlock.length - 1].nextSibling;
      var parent = dragging.getAttribute("data-parent") || "";

      clearMarks();

      // Dropped where it already is (just after the sibling above it).
      if (moving.indexOf(anchor) !== -1) { dragging = null; return; }

      moving.forEach(function (row) { list.insertBefore(row, anchor); });

      var body = new URLSearchParams();
      body.append("_csrf", secretIn(section));
      body.append("parent", parent);
      body.append("view", list.getAttribute("data-view") || "");
      rowsOf(list).forEach(function (row) {
        if ((row.getAttribute("data-parent") || "") === parent) { body.append("ids[]", row.getAttribute("data-id") || ""); }
      });

      var focus = { row: dragging.id, kind: "", add: false };
      dragging = null;
      send(section.getAttribute("data-order-url") || "", body, focus);
    });

    // ---- start

    if (!serverFlat && readPref() === "due") {
      applySort("due");
    } else {
      addFolds();
    }
  }

  /* Fetch the project page again and swap the items section in. */
  function refresh(focus) {
    var old = document.querySelector("[data-items-section]");
    if (!old) { return; }

    fetch(window.location.pathname + window.location.search, {
      method: "GET",
      credentials: "same-origin",
      headers: { "Accept": "text/html" }
    }).then(function (response) {
      if (!response.ok) { throw new Error("bad answer"); }
      return response.text();
    }).then(function (html) {
      var doc = new DOMParser().parseFromString(html, "text/html");
      var fresh = doc.querySelector("[data-items-section]");
      if (!fresh) { throw new Error("no list"); }
      var node = document.adoptNode(fresh);
      old.parentNode.replaceChild(node, old);
      swapNumbers(doc);
      init(node);
      restoreFocus(node, focus);
    }).catch(function () {
      // Logged out, or the page changed shape: the plain page still works.
      window.location.reload();
    });
  }

  /* The numbers beside the title count the same items (LOOK Part 5). */
  function swapNumbers(doc) {
    var old = document.querySelector("[data-title-numbers]");
    var fresh = doc.querySelector("[data-title-numbers]");
    if (old && fresh) { old.parentNode.replaceChild(document.adoptNode(fresh), old); }
  }

  function restoreFocus(section, focus) {
    if (!focus) { return; }
    var target = null;

    if (focus.add) {
      target = section.querySelector("form[data-item-add] input[name='title']");
    } else if (focus.row) {
      var row = section.querySelector("#" + focus.row.replace(/[^A-Za-z0-9_-]/g, ""));
      if (row) {
        if (focus.kind === "tick") { target = row.querySelector(".tick"); }
        else if (focus.kind !== "") {
          Array.prototype.forEach.call(row.querySelectorAll("button[title]"), function (b) {
            if (!target && b.getAttribute("title") === focus.kind) { target = b; }
          });
        }
        target = target || row.querySelector(".ititle");
      }
    }

    if (target && typeof target.focus === "function") { target.focus(); }
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("[data-items-section]"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
