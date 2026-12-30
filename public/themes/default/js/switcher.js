/*
 * Project switcher (C1 Q11 A, P-7 A).
 *
 * Markup (layout.tpl, logged-in only):
 *
 *   <span class="switcher">
 *     <a href="/projects" data-switcher-url="/projects/switcher">Projects</a>
 *   </span>
 *
 * Without this script the link opens the project tree. With it, the link
 * is replaced by a button that opens a filter box and a list. The list is
 * fetched once, the first time it opens, from data-switcher-url:
 *
 *   {"projects": [{"id": 12, "path": "Year 2026 › Math", "color": "blue",
 *                  "recent": true}, ...]}
 *
 * already in order: the person's recently opened projects first, then the
 * rest by path. Typing filters on any part of the path. Keys: Down and Up
 * move through the list, Enter opens, Escape closes. Clicking elsewhere
 * closes it. If the list cannot be fetched, the button simply follows the
 * link.
 *
 * The side menu's "Find projects" line (LOOK, Danny 2026-12-30) is the same
 * markup with two more attributes, since its words are not the plain word:
 *
 *   data-switcher-all    the words of the link under the list ("All projects")
 *   data-switcher-find   the filter box's name for a screen reader
 *
 * There the list opens inside the menu, which is scrolled to show it.
 *
 * Built with DOM calls only (no innerHTML): every path is text, never
 * markup. No inline styles (the site's CSP); classes from app.css.
 */
(function () {
  "use strict";

  var MAX_SHOWN = 60;

  if (typeof window.fetch !== "function") { return; }

  function init(holder) {
    var link = holder.querySelector("a[data-switcher-url]");
    if (!link) { return; }

    var url = link.getAttribute("data-switcher-url") || "";
    var tree = link.getAttribute("href") || "";
    // Both are site paths the layout wrote ({{ $base }}/...): nothing else.
    if (!/^\/[A-Za-z0-9._~\/-]*$/.test(url) || !/^\/[A-Za-z0-9._~\/-]*$/.test(tree)) { return; }

    var uid = "switcher-" + Math.random().toString(36).slice(2, 8);
    var projects = null;
    var loading = false;
    var shown = [];
    var active = -1;

    var button = document.createElement("button");
    button.type = "button";
    button.className = "btn-link";
    // The link's icon (M3 Part 5d) goes with it; its words are the link's text.
    var icon = link.querySelector("svg.bi");
    if (icon) { button.appendChild(icon.cloneNode(true)); }
    button.appendChild(document.createTextNode(link.textContent));
    button.setAttribute("aria-expanded", "false");
    button.setAttribute("aria-controls", uid + "-panel");

    var panel = document.createElement("div");
    panel.className = "switcher-panel";
    panel.id = uid + "-panel";
    panel.hidden = true;

    var input = document.createElement("input");
    input.type = "text";
    input.autocomplete = "off";
    input.spellcheck = false;
    input.setAttribute("role", "combobox");
    input.setAttribute("aria-label", link.getAttribute("data-switcher-find") || "Find a " + link.textContent.replace(/s$/, "").toLowerCase());
    input.setAttribute("aria-autocomplete", "list");
    input.setAttribute("aria-controls", uid + "-list");
    input.setAttribute("aria-expanded", "true");
    input.placeholder = "Type to filter";

    var list = document.createElement("ul");
    list.className = "switcher-list";
    list.id = uid + "-list";
    list.setAttribute("role", "listbox");

    var empty = document.createElement("p");
    empty.className = "switcher-empty";
    empty.setAttribute("role", "status");
    empty.hidden = true;

    var all = document.createElement("a");
    all.href = tree;
    all.className = "btn-link-plain";
    all.textContent = link.getAttribute("data-switcher-all") || "All " + link.textContent.toLowerCase();

    panel.appendChild(input);
    panel.appendChild(list);
    panel.appendChild(empty);
    panel.appendChild(all);

    link.hidden = true;
    holder.insertBefore(button, link);
    holder.appendChild(panel);

    function hrefFor(id) {
      return tree.replace(/\/+$/, "") + "/" + id;
    }

    function setActive(n) {
      var items = list.querySelectorAll("a[role=option]");
      if (items.length === 0) { active = -1; input.removeAttribute("aria-activedescendant"); return; }
      active = (n + items.length) % items.length;
      Array.prototype.forEach.call(items, function (a, i) {
        a.setAttribute("aria-selected", i === active ? "true" : "false");
      });
      input.setAttribute("aria-activedescendant", items[active].id);
      items[active].scrollIntoView({ block: "nearest" });
    }

    // In the side menu the panel lies in the menu's own flow: scroll the menu, never the page, until all of it shows.
    function intoView() {
      var menu = holder.closest(".side-menu");
      while (menu && menu.scrollHeight <= menu.clientHeight) { menu = menu.parentElement && menu.parentElement.closest(".site-menu-body"); }
      if (!menu) { return; }
      var gap = panel.getBoundingClientRect().bottom + 8 - menu.getBoundingClientRect().bottom;
      if (gap > 0) { menu.scrollTop += Math.min(gap, button.getBoundingClientRect().top - menu.getBoundingClientRect().top); }
    }

    function render() {
      var words = input.value.toLowerCase().split(/\s+/).filter(function (w) { return w !== ""; });

      shown = (projects || []).filter(function (p) {
        var path = p.path.toLowerCase();
        return words.every(function (w) { return path.indexOf(w) !== -1; });
      }).slice(0, MAX_SHOWN);

      while (list.firstChild) { list.removeChild(list.firstChild); }

      shown.forEach(function (p, i) {
        var li = document.createElement("li");
        var a = document.createElement("a");
        a.href = hrefFor(p.id);
        a.id = uid + "-opt-" + i;
        a.setAttribute("role", "option");
        a.setAttribute("aria-selected", "false");
        a.tabIndex = -1;

        if (typeof p.color === "string" && /^[a-z]+$/.test(p.color)) {
          var mark = document.createElement("span");
          mark.className = "pcolor pcolor-" + p.color;
          mark.setAttribute("aria-hidden", "true");
          a.appendChild(mark);
        }

        a.appendChild(document.createTextNode(p.path));

        if (p.recent === true) {
          var r = document.createElement("span");
          r.className = "recent-mark";
          r.textContent = "recent";
          a.appendChild(r);
        }

        li.appendChild(a);
        list.appendChild(li);
      });

      empty.hidden = shown.length !== 0;
      // Typing while the list is still coming (U1 Part 3): say so, not "Nothing to show yet."
      empty.textContent = projects === null ? "Loading…" : (projects.length === 0 ? "Nothing to show yet." : "Nothing matches.");
      setActive(0);
      intoView();
    }

    function open() {
      panel.hidden = false;
      button.setAttribute("aria-expanded", "true");
      input.value = "";
      input.focus();

      if (projects !== null) { render(); return; }
      if (loading) { return; }
      loading = true;
      empty.hidden = false;
      empty.textContent = "Loading…";

      fetch(url, { method: "GET", credentials: "same-origin", headers: { "Accept": "application/json" } })
        .then(function (response) {
          var type = response.headers.get("Content-Type") || "";
          if (!response.ok || type.indexOf("application/json") === -1) { throw new Error("bad answer"); }
          return response.json();
        })
        .then(function (data) {
          var rows = data && Array.isArray(data.projects) ? data.projects : null;
          if (rows === null) { throw new Error("bad answer"); }
          projects = rows.filter(function (p) {
            return p && typeof p.id === "number" && p.id > 0 && Math.floor(p.id) === p.id && typeof p.path === "string";
          });
          loading = false;
          render();
        })
        .catch(function () {
          // The plain page still works.
          window.location.assign(tree);
        });
    }

    function close(refocus) {
      panel.hidden = true;
      button.setAttribute("aria-expanded", "false");
      if (refocus) { button.focus(); }
    }

    button.addEventListener("click", function () {
      if (panel.hidden) { open(); } else { close(true); }
    });

    input.addEventListener("input", render);

    input.addEventListener("keydown", function (event) {
      if (event.key === "ArrowDown") {
        event.preventDefault();
        setActive(active + 1);
      } else if (event.key === "ArrowUp") {
        event.preventDefault();
        setActive(active - 1);
      } else if (event.key === "Enter") {
        event.preventDefault();
        if (active >= 0 && shown[active]) { window.location.assign(hrefFor(shown[active].id)); }
      } else if (event.key === "Escape") {
        event.preventDefault();
        close(true);
      }
    });

    panel.addEventListener("keydown", function (event) {
      if (event.key === "Escape") {
        event.preventDefault();
        close(true);
      }
    });

    document.addEventListener("click", function (event) {
      if (!panel.hidden && !holder.contains(event.target)) { close(false); }
    });
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll(".switcher"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
