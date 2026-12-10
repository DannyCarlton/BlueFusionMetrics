/*
 * Notifications (C6 plan section 6): the top bar's unread count, kept
 * current, and Follow buttons sent in place.
 *
 * Loaded by the layout for a logged-in person, with data-count-url (the
 * install's folder in front: Q-S2 A).
 *
 * The count:
 *   - asked every 60 seconds, and when the tab is shown again, but never
 *     while the tab is hidden;
 *   - sent with "X-BFM-Background: 1", so the server does not count it as
 *     the person using the login (SessionMiddleware): an open tab must not
 *     keep an idle login alive for ever;
 *   - redirect: "error": an ended login answers with a redirect to the
 *     login page, and polling stops; so does any answer that is not
 *     {count: n}.
 *   Markup: <span data-notify-count hidden><span data-notify-n>3</span>...
 *   (the layout prints two: on the Menu button and beside Notifications).
 *
 * Follow buttons: <form data-follow-form> inside <section data-follow-box>.
 * The form is posted as it is, with "Accept: application/json"; the answer
 * {ok: true, html} is the block drawn again, which replaces the old one.
 * Anything else falls back to sending the form normally. Listening on the
 * document, so a replaced block needs nothing set up again.
 *
 * Without this script the count is as of the page load, and Follow posts
 * the form and comes back to #follow.
 */
(function () {
  "use strict";

  var script = document.currentScript;
  var countUrl = script ? script.getAttribute("data-count-url") : null;

  if (!window.fetch) {
    return;
  }

  // ---------------------------------------------------------------- count

  var timer = null;
  var stopped = false;

  // Every count on the page: the top bar prints one on the Menu button
  // (a phone's) and one beside Notifications (M3 Part 4b).
  function show(n) {
    var boxes = document.querySelectorAll("[data-notify-count]");
    Array.prototype.forEach.call(boxes, function (box) {
      var num = box.querySelector("[data-notify-n]");
      if (!num) { return; }
      num.textContent = String(n);
      box.hidden = n <= 0;
    });
  }

  function schedule() {
    if (stopped) { return; }
    window.clearTimeout(timer);
    timer = window.setTimeout(ask, 60000);
  }

  function ask() {
    if (stopped || !countUrl) { return; }
    if (document.visibilityState === "hidden") { return; }

    window.fetch(countUrl, {
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
      redirect: "error",
      headers: { "Accept": "application/json", "X-BFM-Background": "1" }
    }).then(function (res) {
      if (!res.ok) { throw new Error("status " + res.status); }
      return res.json();
    }).then(function (answer) {
      if (!answer || typeof answer.count !== "number") { throw new Error("no count"); }
      show(answer.count);
      schedule();
    }).catch(function () {
      // Logged out, or the site answered something else: stop asking.
      stopped = true;
    });
  }

  if (countUrl) {
    schedule();
    document.addEventListener("visibilitychange", function () {
      if (document.visibilityState === "visible") { ask(); }
    });
  }

  // --------------------------------------------------------------- follow

  document.addEventListener("submit", function (e) {
    var form = e.target;
    if (!form || !form.matches || !form.matches("form[data-follow-form]") || !window.FormData) { return; }
    if (form.getAttribute("data-sending") === "1") { e.preventDefault(); return; }

    var box = form.closest("[data-follow-box]");
    if (!box) { return; }

    e.preventDefault();
    form.setAttribute("data-sending", "1");

    var button = form.querySelector("button[type=\"submit\"]");
    if (button) { button.disabled = true; }

    window.fetch(form.action, {
      method: "POST",
      body: new FormData(form),
      credentials: "same-origin",
      headers: { "Accept": "application/json" }
    }).then(function (res) {
      return res.json();
    }).then(function (answer) {
      if (!answer || !answer.ok || typeof answer.html !== "string") { throw new Error("no block"); }
      var holder = document.createElement("div");
      holder.innerHTML = answer.html;
      var fresh = holder.querySelector("[data-follow-box]");
      if (!fresh) { throw new Error("no block"); }
      box.replaceWith(fresh);
      var again = fresh.querySelector("button[type=\"submit\"]");
      if (again) { again.focus(); }
    }).catch(function () {
      // Send it the plain way: the page comes back to #follow.
      form.removeAttribute("data-sending");
      if (button) { button.disabled = false; }
      form.submit();
    });
  });
})();
