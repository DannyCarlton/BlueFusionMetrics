/*
 * A thing's comment thread, upgraded (C3 plan section 9). Loaded by
 * items/show, discussions/show and comments/earlier; does nothing on a
 * page without [data-comments].
 *
 * Without this script every control is a plain link or form and works.
 * With it:
 *
 *   Add, restore, close / reopen: the same forms, posted in the background
 *     with "Accept: application/json". The server answers {ok: true} or
 *     {ok: false, message} (shown in [data-comments-error]). After a
 *     change the page is fetched again and the comments section swapped
 *     in, so marks, order and controls are always the server's.
 *   Delete: the link's address takes a POST; the comment turns into its
 *     "was deleted" mark with Restore, in place (it is in the bin, so no
 *     question first).
 *   Change: the change page's form is fetched and shown in place of the
 *     comment's text; Cancel puts the text back.
 *   Quote (Q4 A): the thread page with ?quote= is fetched and the quoted
 *     text it puts in the form is added to this page's form. A Quote link
 *     outside the section (a discussion's opening post) uses the page's
 *     one thread.
 *   Show earlier: the "earlier" page is fetched and its comments put above
 *     the ones shown, with its own "Show earlier" link.
 *   Files with a comment (C4 Q12 A): when files are chosen in the form's
 *     "Attach files", the whole form goes as multipart through files.js
 *     (window.BfmFiles: progress bar, size checks first). The answer is
 *     {ok: true, id, notices} or {ok: false, message}; notices about the
 *     files are shown above the form after the swap. Without files.js the
 *     browser posts the form itself.
 *
 * Requests: POST, form-encoded, the form secret as _csrf and the
 * X-CSRF-Token header, cookies of this site only. Anything that is not
 * the JSON expected reads as "reload the page". Every click and submit is
 * handled once, on the section, so swapped-in parts need no binding.
 *
 * Built with DOM calls only (no innerHTML). Fetched pages are parsed with
 * DOMParser from the site's own pages; scripts in them never run.
 */
(function () {
  "use strict";

  var RELOAD = "Something went wrong. Reload the page and try again.";
  var OFFLINE = "Could not reach the site. Check your connection and try again.";

  if (typeof window.fetch !== "function" || typeof window.URLSearchParams !== "function"
    || typeof window.FormData !== "function" || typeof window.DOMParser !== "function") {
    return;
  }

  var busy = false;

  function secretIn(section) {
    var field = section.querySelector('input[name="_csrf"]');
    if (field) { return field.value; }
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute("content") || "" : "";
  }

  /* Only an address on this site, as the page gave it. */
  function sameSite(url) {
    try {
      var u = new URL(url, window.location.href);
      return u.origin === window.location.origin ? u : null;
    } catch (e) {
      return null;
    }
  }

  /* This page's address without ?quote= and ?done= (they would act again). */
  function pageAddress() {
    var params = new URLSearchParams(window.location.search);
    params.delete("quote");
    params.delete("done");
    var q = params.toString();
    return window.location.pathname + (q === "" ? "" : "?" + q);
  }

  function getPage(url) {
    return fetch(url, {
      method: "GET",
      credentials: "same-origin",
      headers: { "Accept": "text/html" }
    }).then(function (response) {
      if (!response.ok) { throw new Error(RELOAD); }
      return response.text();
    }, function () {
      throw new Error(OFFLINE);
    }).then(function (html) {
      return new DOMParser().parseFromString(html, "text/html");
    });
  }

  function formBody(form) {
    var body = new URLSearchParams();
    new FormData(form).forEach(function (value, key) {
      if (typeof value === "string") { body.append(key, value); }
    });
    return body;
  }

  function init(section) {
    var errorBox = section.querySelector("[data-comments-error]");
    section.bfmQuote = function (link) { return quote(link); };

    function showError(message) {
      if (!errorBox) { window.alert(message); return; }
      errorBox.textContent = message;
      errorBox.hidden = false;
      errorBox.setAttribute("tabindex", "-1");
      errorBox.focus();
    }

    function clearError() {
      if (errorBox) { errorBox.hidden = true; errorBox.textContent = ""; }
    }

    /* Post in the background; on success fetch the thread again. */
    function send(url, body, focus) {
      var target = sameSite(url);
      if (busy || !target) { return; }
      busy = true;
      clearError();
      if (!body.has("_csrf")) { body.append("_csrf", secretIn(section)); }

      fetch(target.href, {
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
        if (data.ok === true) {
          busy = false;
          if (focus && focus.added && typeof data.id === "number") { focus.id = data.id; }
          refresh(section, focus);
          return;
        }
        throw new Error(typeof data.message === "string" && data.message !== "" ? data.message : RELOAD);
      }).catch(function (err) {
        busy = false;
        showError(err && err.message ? err.message : RELOAD);
      });
    }

    function commentOf(el) {
      var li = el.closest("li.comment");
      return li && /^comment-\d+$/.test(li.id) ? li : null;
    }

    // ---- change in place

    function openEdit(link) {
      var li = commentOf(link);
      if (!li || busy || li.querySelector("form[data-comment-edit-form]")) { return; }
      var url = sameSite(link.getAttribute("href") || "");
      if (!url) { return; }
      busy = true;
      clearError();

      getPage(url.href).then(function (doc) {
        busy = false;
        var form = doc.querySelector("form[data-comment-edit-form]");
        if (!form) { window.location.assign(url.href); return; }
        var node = document.adoptNode(form);
        var body = li.querySelector("[data-comment-body]");
        var actions = li.querySelector(".comment-actions");
        if (body) { body.hidden = true; }
        if (actions) { actions.hidden = true; }
        li.appendChild(node);
        var box = node.querySelector("textarea");
        if (box) { box.focus(); }
      }).catch(function (err) {
        busy = false;
        showError(err && err.message ? err.message : RELOAD);
      });
    }

    function closeEdit(form) {
      var li = commentOf(form);
      form.parentNode.removeChild(form);
      if (!li) { return; }
      var body = li.querySelector("[data-comment-body]");
      var actions = li.querySelector(".comment-actions");
      if (body) { body.hidden = false; }
      if (actions) {
        actions.hidden = false;
        var change = actions.querySelector("[data-comment-edit]");
        if (change) { change.focus(); }
      }
    }

    // ---- quote

    function quote(link) {
      var mine = section.querySelector("form[data-comment-form] textarea");
      var url = sameSite(link.getAttribute("href") || "");
      if (!mine || !url || busy) { return false; }
      busy = true;
      clearError();

      getPage(url.href).then(function (doc) {
        busy = false;
        var theirs = doc.querySelector("form[data-comment-form] textarea");
        var text = theirs ? theirs.value : "";
        if (text === "") { return; }
        var now = mine.value.replace(/\s+$/, "");
        mine.value = (now === "" ? "" : now + "\n\n") + text;
        mine.focus();
        mine.setSelectionRange(mine.value.length, mine.value.length);
        mine.scrollIntoView({ block: "center" });
      }).catch(function (err) {
        busy = false;
        showError(err && err.message ? err.message : RELOAD);
      });
      return true;
    }

    // ---- show earlier

    function earlier(link) {
      var url = sameSite(link.getAttribute("href") || "");
      var list = section.querySelector("[data-comment-list]");
      var row = link.closest("[data-comments-earlier-row]");
      if (!url || !list || busy) { return false; }
      busy = true;
      clearError();

      getPage(url.href).then(function (doc) {
        busy = false;
        var theirs = doc.querySelector("[data-comment-list]");
        if (!theirs) { window.location.assign(url.href); return; }
        var first = list.firstChild;
        Array.prototype.slice.call(theirs.children).forEach(function (li) {
          list.insertBefore(document.adoptNode(li), first);
        });
        var next = doc.querySelector("[data-comments-earlier-row]");
        if (row) {
          if (next) { row.parentNode.replaceChild(document.adoptNode(next), row); }
          else { row.parentNode.removeChild(row); }
        }
        var top = list.querySelector("li.comment .comment-time, li.comment button");
        if (top) { top.focus(); }
      }).catch(function (err) {
        busy = false;
        showError(err && err.message ? err.message : RELOAD);
      });
      return true;
    }

    // ---- one listener each

    section.addEventListener("click", function (event) {
      var el = event.target.closest ? event.target.closest("a") : null;
      if (!el || !section.contains(el)) { return; }

      if (el.hasAttribute("data-comment-edit")) {
        event.preventDefault();
        openEdit(el);
      } else if (el.hasAttribute("data-comment-cancel")) {
        var form = el.closest("form[data-comment-edit-form]");
        if (form) { event.preventDefault(); closeEdit(form); }
      } else if (el.hasAttribute("data-comment-delete")) {
        event.preventDefault();
        var li = commentOf(el);
        send(el.getAttribute("href") || "", new URLSearchParams(), { id: li ? li.id.slice(8) : null, what: "restore" });
      } else if (el.hasAttribute("data-comment-quote")) {
        if (quote(el)) { event.preventDefault(); }
      } else if (el.hasAttribute("data-comments-earlier")) {
        if (earlier(el)) { event.preventDefault(); }
      }
    });

    /* A comment with files: multipart through files.js, with progress. */
    function sendWithFiles(form, input) {
      var files = window.BfmFiles;
      var problem = files.problemWith(input);
      if (problem !== "") { showError(problem); input.focus(); return; }
      if (busy) { return; }
      busy = true;
      clearError();

      var button = form.querySelector('button[type="submit"]');
      var bar = files.progressBar(form);
      if (button) { button.disabled = true; }

      files.send(form.getAttribute("action") || "", new FormData(form), secretIn(section), bar.set).then(function (data) {
        if (data.ok !== true) {
          throw new Error(typeof data.message === "string" && data.message !== "" ? data.message : RELOAD);
        }
        busy = false;
        refresh(section, { added: true, id: typeof data.id === "number" ? data.id : null, what: "comment" }, data.notices);
      }).catch(function (err) {
        busy = false;
        bar.done();
        if (button) { button.disabled = false; }
        showError(err && err.message ? err.message : RELOAD);
      });
    }

    section.addEventListener("submit", function (event) {
      var form = event.target;
      if (!form || form.tagName !== "FORM" || !section.contains(form)) { return; }

      if (form.hasAttribute("data-comment-form")) {
        var picked = form.querySelector("input[type=file][data-file-input]");
        if (picked && picked.files && picked.files.length > 0) {
          // Without files.js, the browser sends the form itself.
          if (!window.BfmFiles || typeof window.BfmFiles.send !== "function") { return; }
          event.preventDefault();
          var text = form.querySelector("textarea");
          if (text && text.value.trim() === "") { text.focus(); return; }
          sendWithFiles(form, picked);
          return;
        }
      }

      if (form.hasAttribute("data-comment-form") || form.hasAttribute("data-comment-edit-form")) {
        event.preventDefault();
        var box = form.querySelector("textarea");
        if (box && box.value.trim() === "") { box.focus(); return; }
        var li = commentOf(form);
        send(form.getAttribute("action") || "", formBody(form),
          form.hasAttribute("data-comment-form") ? { added: true, id: null, what: "comment" } : { id: li ? li.id.slice(8) : null, what: "comment" });
      } else if (form.hasAttribute("data-comment-action")) {
        event.preventDefault();
        var mark = commentOf(form);
        send(form.getAttribute("action") || "", formBody(form), mark ? { id: mark.id.slice(8), what: "comment" } : { id: null, what: "switch" });
      }
    });
  }

  /* Fetch the page again and swap the comments section in. */
  function refresh(old, focus, notices) {
    getPage(pageAddress()).then(function (doc) {
      var fresh = doc.querySelector("[data-comments]");
      if (!fresh) { throw new Error("no thread"); }
      var node = document.adoptNode(fresh);
      old.parentNode.replaceChild(node, old);
      init(node);
      showNotices(node, notices);
      restoreFocus(node, focus);
    }).catch(function () {
      // Logged out, or the page changed shape: the plain page still works.
      window.location.reload();
    });
  }

  /* Notes about files just saved with a comment, above the form. */
  function showNotices(section, notices) {
    if (!Array.isArray(notices) || notices.length === 0) { return; }
    var box = document.createElement("div");
    box.className = "alert alert-success";
    box.setAttribute("role", "status");
    notices.forEach(function (n) {
      var p = document.createElement("p");
      p.textContent = String(n);
      box.appendChild(p);
    });
    var form = section.querySelector("form[data-comment-form]");
    section.insertBefore(box, form || null);
  }

  function restoreFocus(section, focus) {
    if (!focus) { return; }
    var target = null;

    if (focus.id !== null && /^\d+$/.test(String(focus.id))) {
      var li = section.querySelector("#comment-" + String(focus.id));
      if (li) {
        target = focus.what === "restore" ? li.querySelector("button") : null;
        target = target || li.querySelector(".comment-time") || li.querySelector("button");
        li.scrollIntoView({ block: "nearest" });
      }
    } else if (focus.what === "switch") {
      target = section.querySelector(".comments-switch button");
    }

    target = target || section.querySelector("form[data-comment-form] textarea");
    if (target && typeof target.focus === "function") { target.focus(); }
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("[data-comments]"), init);

    // Quote links outside a thread (the opening post) fill that page's thread form.
    document.addEventListener("click", function (event) {
      var link = event.target.closest ? event.target.closest("a[data-comment-quote]") : null;
      if (!link || link.closest("[data-comments]")) { return; }
      var section = document.querySelector("[data-comments]");
      if (section && typeof section.bfmQuote === "function" && section.bfmQuote(link)) {
        event.preventDefault();
      }
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
