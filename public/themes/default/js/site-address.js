/*
 * The login page's "This site's address is ..." line (Danny 2026-12-30).
 *
 * Markup (auth/login.tpl):
 *
 *   <p data-site-address="https://example.com ..." hidden>... <a href="https://example.com/login">...</a></p>
 *
 * The attribute lists the addresses the site takes forms from (AllowedOrigins),
 * its own first. When the browser has the page open at any other, the login
 * would be refused, so the line is shown before anyone types a password. Its
 * link keeps the page the person was on the way to (?return=...).
 */
(function () {
  "use strict";

  var line = document.querySelector("[data-site-address]");
  if (!line) { return; }

  var own = (line.getAttribute("data-site-address") || "").split(" ");
  if (own[0] === "" || own.indexOf(window.location.origin) !== -1) { return; }

  var link = line.querySelector("a");
  if (link) { link.href += window.location.search; }
  line.hidden = false;
}());
