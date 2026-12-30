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
    var menu = document.querySelector("details.site-menu");
    var search = document.getElementById("site-search-q");

    if (button) {
      button.addEventListener("click", function () {
        var hide = !body.classList.contains("menu-hidden");
        var path = button.getAttribute("data-cookie-path") || "/";
        body.classList.toggle("menu-hidden", hide);
        button.setAttribute("aria-expanded", hide ? "false" : "true");
        button.textContent = hide ? "Show menu" : "Hide menu";
        // The path is one the layout wrote ({{ $base }}/): nothing else goes into the cookie.
        if (!/^\/[A-Za-z0-9._~\/-]*$/.test(path)) { path = "/"; }
        document.cookie = "bfm_menu=" + (hide ? "hidden" : "") + "; path=" + path
          + "; max-age=" + (hide ? 31536000 : 0) + "; samesite=lax"
          + (window.location.protocol === "https:" ? "; secure" : "");
      });
    }

    // A menu taller than the window (an Access page on a short one): the page you are on is scrolled into view, in the
    // menu alone.
    var here = document.querySelector(".side-menu a[aria-current]");
    var side = document.querySelector(".side-menu");
    if (here && side && side.scrollHeight > side.clientHeight) {
      var gap = here.getBoundingClientRect().bottom - side.getBoundingClientRect().bottom;
      if (gap > 0) { side.scrollTop += gap + here.offsetHeight; }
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
