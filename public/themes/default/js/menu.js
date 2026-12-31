/*
 * The side menu (LOOK Part 3): core/templates/frame-side.tpl's markup in the
 * "side" arrangement. The menu itself needs no script. This adds:
 *
 *   Hide menu / Show menu   [data-menu-switch]: hides the menu at the left on
 *       a wide window and gives the page its room. The choice is kept in this
 *       browser for a year in a cookie, bfm_menu (its path, the install's own
 *       folder, from data-cookie-path), because the server then draws the
 *       next page right at once: a choice kept in the script's own storage
 *       would show the menu for a moment on every page. It holds the one word
 *       "hidden" and says nothing about the person.
 *   the parts and lists that fold (LOOK Part 6a)   details[data-fold]: they
 *       fold without a script too; this keeps what the person folded or opened
 *       for a year in a second cookie, bfm_fold, as "work0.access1" (1 open, 0
 *       shut). Only what differs from data-fold-start, how it starts on this
 *       page, is kept: put back as it was, it is as if never touched.
 *   /       goes to the search box, unless the person is typing somewhere,
 *           holds another key down, or the box is not shown.
 *   Escape  closes the opened Menu of a narrow window (or first the list of
 *           "Find projects" in it: switcher.js).
 */
(function () {
  "use strict";

  function start() {
    var body = document.body;
    var button = document.querySelector("[data-menu-switch]");
    var path = (button && button.getAttribute("data-cookie-path")) || "/";
    // The path is one the layout wrote ({{ $base }}/): nothing else goes into a cookie.
    if (!/^\/[A-Za-z0-9._~\/-]*$/.test(path)) { path = "/"; }

    // One plain word, or "" to forget it.
    function keep(name, value) {
      document.cookie = name + "=" + value + "; path=" + path
        + "; max-age=" + (value !== "" ? 31536000 : 0) + "; samesite=lax"
        + (window.location.protocol === "https:" ? "; secure" : "");
    }

    function folds() {
      var kept = {};
      var found = /(?:^|;\s*)bfm_fold=([a-z01.]+)/.exec(document.cookie);
      (found ? found[1].split(".") : []).forEach(function (f) {
        if (/^(work|site|projects|access)[01]$/.test(f)) { kept[f.slice(0, -1)] = f.slice(-1); }
      });
      return kept;
    }

    Array.prototype.forEach.call(document.querySelectorAll(".side-menu details[data-fold]"), function (part) {
      var name = part.getAttribute("data-fold");
      var starts = part.getAttribute("data-fold-start") === "open";
      var last = part.open;
      part.addEventListener("toggle", function () {
        if (part.open === last) { return; }   // the browser also says so of one drawn open
        last = part.open;
        var kept = folds();
        if (last === starts) { delete kept[name]; } else { kept[name] = last ? "1" : "0"; }
        keep("bfm_fold", Object.keys(kept).map(function (k) { return k + kept[k]; }).join("."));
      });
    });
    var menu = document.querySelector("details.site-menu");
    var search = document.getElementById("site-search-q");

    if (button) {
      button.addEventListener("click", function () {
        var hide = !body.classList.contains("menu-hidden");
        body.classList.toggle("menu-hidden", hide);
        button.setAttribute("aria-expanded", hide ? "false" : "true");
        button.textContent = hide ? "Show menu" : "Hide menu";
        keep("bfm_menu", hide ? "hidden" : "");
      });
    }

    // A menu taller than its room: the page you are on, the last one marked that shows, is scrolled into view, in the
    // menu alone.
    var here = Array.prototype.filter.call(document.querySelectorAll(".side-scroll a[aria-current]"), function (a) { return a.getClientRects().length > 0; }).pop();
    var side = document.querySelector(".side-scroll");
    while (side && side.scrollHeight <= side.clientHeight) { side = side.parentElement && side.parentElement.closest(".side-menu"); }
    if (here && side) {
      var gap = here.getBoundingClientRect().bottom - side.getBoundingClientRect().bottom;
      if (gap > -here.offsetHeight) { side.scrollTop += gap + 2 * here.offsetHeight; }
    }

    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape" && !event.defaultPrevented && menu && menu.open && menu.contains(event.target)) {
        menu.open = false;
        menu.querySelector("summary").focus();
        return;
      }

      if (event.key !== "/" || event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || !search) { return; }
      var at = event.target;
      if (at && at.closest && at.closest("input, textarea, select, [contenteditable]")) { return; }
      if (search.getClientRects().length === 0) { return; }
      event.preventDefault();
      search.focus();
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
