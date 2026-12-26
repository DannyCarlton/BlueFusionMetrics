/*
 * Background form sending (B2, decision P-1 B*): for forms whose work
 * includes sending mail someone is waiting for (password reset request;
 * in step 8 the contact-address change and "Resend").
 *
 * Markup:
 *
 *   <div data-send-area>                        replaced by the answer
 *     <p data-send-error hidden></p>            a refusal goes here
 *     <form data-send-form data-sending="Sending...">  ... </form>
 *   </div>
 *
 * On submit the form is posted in the background, the button is disabled
 * and the data-sending text shows under the form, beside a turning ring.
 * With data-sending-slow="..." on the form, that text takes its place when
 * there is no answer after ten seconds (SLOW_MS). The server does the work
 * (and sends the mail) in that same request and answers JSON:
 *
 *   {ok: true, message}           the area is replaced by the message
 *   {ok: true, redirect}          the browser goes there (a site path; the
 *                                 install's folder is added here, Q-S2 A)
 *   {ok: false, message}          the message goes in [data-send-error];
 *                                 the form stays, any password typed is
 *                                 cleared, the button comes back
 *
 * Anything else (an HTML error page, a network failure) reads as "reload
 * the page". Without this script the form posts normally and the server
 * returns the whole page with the same answer: nothing depends on it.
 *
 * Requests: POST, form-encoded, the form secret sent both as the _csrf
 * field (already in the form) and the X-CSRF-Token header, cookies of this
 * site only, and "Accept: application/json" so the server answers JSON.
 */
(function () {
  "use strict";

  var RELOAD = "Something went wrong. Reload the page and try again.";
  var OFFLINE = "Could not reach the site. Check your connection and try again.";
  var SLOW_MS = 10000;

  if (typeof window.fetch !== "function" || typeof window.URLSearchParams !== "function"
    || typeof window.FormData !== "function") {
    return;
  }

  /* The install's folder, from the layout's bfm-base meta tag (as passkey.js). */
  function basePath() {
    var meta = document.querySelector('meta[name="bfm-base"]');
    var base = meta ? meta.getAttribute("content") || "" : "";
    return /^(\/[A-Za-z0-9._~-]+)*$/.test(base) ? base : "";
  }

  /* Only a site-relative path; anything else goes home. */
  function safePath(path) {
    return (typeof path === "string" && /^\/(?![\/\\])/.test(path) && !/[\x00-\x1f\\]/.test(path)) ? path : "/";
  }

  function clearPasswords(form) {
    Array.prototype.forEach.call(form.querySelectorAll('input[type="password"]'), function (input) {
      input.value = "";
    });
  }

  function init(form) {
    var area = form.closest("[data-send-area]") || form;
    var errorBox = area.querySelector("[data-send-error]");
    var button = form.querySelector('button[type="submit"]');
    var pending = null;
    var slowTimer = null;

    /* The line under the form: a ring that turns, and what is going on. */
    function showPending() {
      var ring = document.createElement("span");
      var words = document.createElement("span");
      var slow = form.getAttribute("data-sending-slow");

      ring.className = "spinner-border spinner-border-sm";
      ring.setAttribute("aria-hidden", "true");
      words.textContent = form.getAttribute("data-sending") || "Sending...";
      pending = document.createElement("p");
      pending.className = "form-sending";
      pending.setAttribute("role", "status");
      pending.appendChild(ring);
      pending.appendChild(document.createTextNode(" "));
      pending.appendChild(words);
      form.parentNode.insertBefore(pending, form.nextSibling);

      if (slow) {
        slowTimer = window.setTimeout(function () { words.textContent = slow; }, SLOW_MS);
      }
    }

    function showError(message) {
      if (errorBox) {
        errorBox.textContent = message;
        errorBox.hidden = false;
        if (typeof errorBox.focus === "function") {
          errorBox.setAttribute("tabindex", "-1");
          errorBox.focus();
        }
      } else {
        window.alert(message);
      }
    }

    function done() {
      window.clearTimeout(slowTimer);
      if (pending && pending.parentNode) { pending.parentNode.removeChild(pending); }
      pending = null;
      if (button) { button.disabled = false; }
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      if (pending) { return; }

      var body = new URLSearchParams();
      new FormData(form).forEach(function (value, key) {
        if (typeof value === "string") { body.append(key, value); }
      });
      var secretField = form.querySelector('input[name="_csrf"]');
      var secret = secretField ? secretField.value : "";

      if (errorBox) { errorBox.hidden = true; }
      if (button) { button.disabled = true; }

      showPending();

      fetch(form.getAttribute("action") || window.location.pathname, {
        method: "POST",
        credentials: "same-origin",
        headers: { "X-CSRF-Token": secret, "Accept": "application/json" },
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
          window.clearTimeout(slowTimer);
          // The area may be the form itself, with the "Sending..." line
          // beside it rather than inside: remove that first.
          if (pending && pending.parentNode) { pending.parentNode.removeChild(pending); }
          var notice = document.createElement("p");
          notice.className = "alert alert-success";
          notice.setAttribute("role", "status");
          notice.textContent = typeof data.message === "string" ? data.message : "Done.";
          area.parentNode.replaceChild(notice, area);
          return;
        }

        throw new Error(typeof data.message === "string" && data.message !== "" ? data.message : RELOAD);
      }).catch(function (err) {
        done();
        clearPasswords(form);
        showError(err && err.message ? err.message : RELOAD);
      });
    });
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("form[data-send-form]"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
