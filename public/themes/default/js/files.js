/*
 * Uploading files (C4 plan section 9, build step 8). Loaded by items/show
 * and discussions/show, before comments.js. Does nothing on a page
 * without a file field ([data-file-input]).
 *
 * Without this script every upload is a plain multipart form and works.
 * With it:
 *
 *   Any file field inside [data-file-drop] (the item's Files form, a
 *     comment form's "Attach files"): files can be dropped on it; the
 *     chosen files are listed under it with their sizes, and any larger
 *     than the site accepts (data-max-bytes on the form or the drop area)
 *     is marked. Nothing is sent with such a file chosen, or with more
 *     than data-max-files at once: the reason shows instead.
 *   The item's Files form ([data-file-form]): posted in the background
 *     with a progress bar. The server answers
 *       {ok: true, results: [{name, ok, message, notices}]}
 *       {ok: false, message}                nothing could be tried
 *     Each file's outcome is shown, then the page is fetched again and the
 *     Files section ([data-files]) swapped in fresh, so the list is always
 *     the server's.
 *   window.BfmFiles.send(url, formData, secret, onProgress): the same
 *     upload, for comments.js (a comment with files). A promise of the
 *     answer's JSON object; rejected with plain words when the answer is
 *     not JSON (413: more than the server accepts; 403; anything else:
 *     reload).
 *
 * Requests: POST, multipart (the browser's FormData), the form secret as
 * the _csrf field (already in the form) and the X-CSRF-Token header,
 * "Accept: application/json", cookies of this site only. Built with DOM
 * calls only (no innerHTML). Fetched pages are parsed with DOMParser from
 * the site's own pages; scripts in them never run. Every listener is on
 * the document, so a swapped-in section needs no binding.
 */
(function () {
  "use strict";

  var RELOAD = "Something went wrong. Reload the page and try again.";
  var OFFLINE = "Could not reach the site. Check your connection and try again.";
  var TOO_LARGE = "That is more than this server accepts in one upload. Send fewer or smaller files.";
  var FORBIDDEN = "You do not have permission to do that here.";

  if (typeof window.fetch !== "function" || typeof window.FormData !== "function"
    || typeof window.XMLHttpRequest !== "function" || typeof window.DOMParser !== "function"
    || typeof window.Promise !== "function") {
    return;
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

  function secretOf(form) {
    var field = form.querySelector('input[name="_csrf"]');
    if (field) { return field.value; }
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute("content") || "" : "";
  }

  /* "2.4 MB", "512 KB": as the server words sizes. */
  function sizeWords(bytes) {
    function trim(n) { return String(Math.round(n * 10) / 10); }
    if (bytes >= 1073741824) { return trim(bytes / 1073741824) + " GB"; }
    if (bytes >= 1048576) { return trim(bytes / 1048576) + " MB"; }
    return Math.max(1, Math.ceil(bytes / 1024)) + " KB";
  }

  /* A number from a data- attribute on the field's area or its form, or 0. */
  function limit(input, name) {
    var holder = input.closest("[data-" + name + "]");
    var n = holder ? parseInt(holder.getAttribute("data-" + name) || "", 10) : NaN;
    return isNaN(n) || n < 0 ? 0 : n;
  }

  function limitWords(input) {
    var holder = input.closest("[data-max-words]");
    return holder ? holder.getAttribute("data-max-words") || "" : "";
  }

  /* Why the chosen files cannot be sent, or "". */
  function problemWith(input) {
    var files = input.files || [];
    var most = limit(input, "max-files") || 20;
    var max = limit(input, "max-bytes");
    if (files.length > most) {
      return "At most " + most + " files at once (this is " + files.length + ").";
    }
    for (var i = 0; i < files.length; i++) {
      if (max > 0 && files[i].size > max) {
        return files[i].name + " is " + sizeWords(files[i].size) + "; the largest this site accepts is "
          + (limitWords(input) || sizeWords(max)) + ". Remove it and try again.";
      }
      if (files[i].size === 0) {
        return files[i].name + " is empty. Remove it and try again.";
      }
    }
    return "";
  }

  // ------------------------------------------------------------ sending

  /*
   * Posts a FormData with progress. Resolves with the answer's JSON object
   * (which may say ok: false); rejects with plain words otherwise.
   */
  function send(url, body, secret, onProgress) {
    return new Promise(function (resolve, reject) {
      var target = sameSite(url);
      if (!target) { reject(new Error(RELOAD)); return; }

      var xhr = new XMLHttpRequest();
      xhr.open("POST", target.href, true);
      xhr.setRequestHeader("Accept", "application/json");
      xhr.setRequestHeader("X-CSRF-Token", secret);

      if (typeof onProgress === "function" && xhr.upload) {
        xhr.upload.addEventListener("progress", function (event) {
          if (event.lengthComputable && event.total > 0) { onProgress(event.loaded / event.total); }
        });
      }

      xhr.onload = function () {
        var type = xhr.getResponseHeader("Content-Type") || "";
        if (type.indexOf("application/json") !== -1) {
          var data = null;
          try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
          if (data && typeof data === "object") { resolve(data); return; }
          reject(new Error(RELOAD));
          return;
        }
        reject(new Error(xhr.status === 413 ? TOO_LARGE : (xhr.status === 403 ? FORBIDDEN : RELOAD)));
      };
      xhr.onerror = function () { reject(new Error(OFFLINE)); };
      xhr.onabort = function () { reject(new Error(OFFLINE)); };
      xhr.send(body);
    });
  }

  /* A progress bar placed before the form's buttons; set(0..1), done(). */
  function progressBar(form) {
    var box = document.createElement("div");
    box.className = "file-progress";
    box.setAttribute("role", "status");
    var bar = document.createElement("progress");
    bar.max = 100;
    bar.value = 0;
    var words = document.createElement("span");
    words.textContent = "Uploading… 0%";
    box.appendChild(bar);
    box.appendChild(words);
    var row = form.querySelector(".button-row");
    form.insertBefore(box, row || null);

    return {
      set: function (fraction) {
        var pct = Math.min(100, Math.round(fraction * 100));
        bar.value = pct;
        words.textContent = pct >= 100 ? "Checking the files…" : "Uploading… " + pct + "%";
      },
      done: function () {
        if (box.parentNode) { box.parentNode.removeChild(box); }
      }
    };
  }

  window.BfmFiles = {
    send: send,
    progressBar: progressBar,
    problemWith: problemWith
  };

  // ------------------------------------------------------- chosen files

  /* The list under a field: each chosen file, its size, too large marked. */
  function showChosen(input) {
    var area = input.closest("[data-file-drop]") || input.parentNode;
    var list = area.querySelector("[data-file-chosen]");
    var files = input.files || [];
    var max = limit(input, "max-bytes");

    if (!list) {
      list = document.createElement("ul");
      list.className = "file-chosen";
      list.setAttribute("data-file-chosen", "");
      var hint = area.querySelector(".form-text, .hint");
      area.insertBefore(list, hint || null);
    }
    while (list.firstChild) { list.removeChild(list.firstChild); }

    for (var i = 0; i < files.length; i++) {
      var li = document.createElement("li");
      var big = max > 0 && files[i].size > max;
      li.textContent = files[i].name + " (" + sizeWords(files[i].size) + (big ? ", too large" : "") + ")";
      if (big || files[i].size === 0) { li.className = "file-chosen-bad"; }
      list.appendChild(li);
    }
    list.hidden = files.length === 0;
  }

  document.addEventListener("change", function (event) {
    var input = event.target;
    if (input && input.matches && input.matches("input[type=file][data-file-input]")) {
      showChosen(input);
    }
  });

  // ------------------------------------------------------ drag and drop

  function dropAreaOf(event) {
    var t = event.target;
    return t && t.closest ? t.closest("[data-file-drop]") : null;
  }

  function carriesFiles(event) {
    var types = event.dataTransfer ? event.dataTransfer.types : null;
    if (!types) { return false; }
    for (var i = 0; i < types.length; i++) {
      if (types[i] === "Files") { return true; }
    }
    return false;
  }

  ["dragenter", "dragover"].forEach(function (name) {
    document.addEventListener(name, function (event) {
      var area = dropAreaOf(event);
      if (!area || !carriesFiles(event)) { return; }
      event.preventDefault();
      event.dataTransfer.dropEffect = "copy";
      area.classList.add("file-drop-over");
    });
  });

  document.addEventListener("dragleave", function (event) {
    var area = dropAreaOf(event);
    if (area && !area.contains(event.relatedTarget)) { area.classList.remove("file-drop-over"); }
  });

  document.addEventListener("drop", function (event) {
    var area = dropAreaOf(event);
    if (!area || !carriesFiles(event)) { return; }
    event.preventDefault();
    area.classList.remove("file-drop-over");
    var input = area.querySelector("input[type=file][data-file-input]");
    if (!input || !event.dataTransfer.files || event.dataTransfer.files.length === 0) { return; }
    try {
      input.files = event.dataTransfer.files;
    } catch (e) {
      return;   // an older browser: the field's own button still works
    }
    showChosen(input);
    input.focus();
  });

  // --------------------------------------------- the item's Files form

  /* This page's address without ?done= (it would show again). */
  function pageAddress() {
    var params = new URLSearchParams(window.location.search);
    params.delete("done");
    var q = params.toString();
    return window.location.pathname + (q === "" ? "" : "?" + q);
  }

  function showError(section, form, message) {
    var box = section ? section.querySelector("[data-files-error]") : null;
    if (!box) { window.alert(message); return; }
    box.textContent = message;
    box.hidden = false;
    box.setAttribute("tabindex", "-1");
    box.focus();
  }

  /*
   * Step 12: an upload whose name is already used waits on the server for
   * "new version or separate file?". A plain form with the three answers;
   * it posts normally (the server's answer is a new page).
   */
  function chooseForm(section, url) {
    var target = sameSite(url);
    var form = document.createElement("form");
    form.method = "post";
    form.className = "inline-form file-held";
    if (!target) { return form; }
    form.action = target.href;

    var pageForm = section.querySelector("form[data-file-form]");
    var secret = document.createElement("input");
    secret.type = "hidden";
    secret.name = "_csrf";
    secret.value = pageForm ? secretOf(pageForm) : secretOf(document);
    form.appendChild(secret);

    var place = pageForm ? sameSite(pageForm.getAttribute("action") || "") : null;
    var inField = document.createElement("input");
    inField.type = "hidden";
    inField.name = "in";
    inField.value = place ? (place.searchParams.get("in") || "") : "";
    form.appendChild(inField);

    [["version", "New version", "btn btn-secondary btn-sm"], ["separate", "Separate file", "btn btn-secondary btn-sm"], ["cancel", "Drop it", "btn-link"]].forEach(function (b) {
      var button = document.createElement("button");
      button.type = "submit";
      button.name = "choice";
      button.value = b[0];
      button.className = b[2];
      button.textContent = b[1];
      form.appendChild(button);
    });
    return form;
  }

  /* Each file's outcome, in the section's results box. */
  function showResults(section, results) {
    var box = section.querySelector("[data-files-results]");
    if (!box || !Array.isArray(results) || results.length === 0) { return; }
    var saved = 0;
    var list = document.createElement("ul");
    list.className = "plain";

    results.forEach(function (r) {
      if (!r || typeof r !== "object") { return; }
      if (r.ok === true) { saved++; }
      var li = document.createElement("li");
      li.className = r.ok === true ? "file-ok" : "file-refused";
      var name = document.createElement("strong");
      name.textContent = String(r.name || "");
      li.appendChild(name);
      li.appendChild(document.createTextNode(": " + (r.ok === true ? "uploaded." : String(r.message || ""))));
      (Array.isArray(r.notices) ? r.notices : []).forEach(function (n) {
        var note = document.createElement("span");
        note.className = "file-notice";
        note.textContent = String(n);
        li.appendChild(note);
      });
      if (typeof r.choose === "string") { li.appendChild(chooseForm(section, r.choose)); }
      list.appendChild(li);
    });

    while (box.firstChild) { box.removeChild(box.firstChild); }
    var head = document.createElement("p");
    head.textContent = saved + " of " + results.length + " uploaded.";
    box.appendChild(head);
    box.appendChild(list);
    box.className = "file-results alert " + (saved === results.length ? "alert-success" : "alert-danger");
    box.hidden = false;
    box.setAttribute("tabindex", "-1");
    box.focus();
  }

  /* Fetch the page again and swap the Files section in; the new section. */
  function refreshSection(old) {
    return fetch(pageAddress(), {
      method: "GET",
      credentials: "same-origin",
      headers: { "Accept": "text/html" }
    }).then(function (response) {
      if (!response.ok) { throw new Error(RELOAD); }
      return response.text();
    }).then(function (html) {
      var doc = new DOMParser().parseFromString(html, "text/html");
      var fresh = doc.querySelector("[data-files]");
      if (!fresh) { throw new Error(RELOAD); }
      var node = document.adoptNode(fresh);
      old.parentNode.replaceChild(node, old);
      return node;
    });
  }

  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form || form.tagName !== "FORM" || !form.hasAttribute("data-file-form")) { return; }

    var section = form.closest("[data-files]");
    var input = form.querySelector("input[type=file][data-file-input]");
    var button = form.querySelector('button[type="submit"]');

    event.preventDefault();
    if (form.getAttribute("data-busy") === "1") { return; }

    if (!input || !input.files || input.files.length === 0) {
      showError(section, form, "Choose a file to upload.");
      if (input) { input.focus(); }
      return;
    }

    var problem = problemWith(input);
    if (problem !== "") { showError(section, form, problem); input.focus(); return; }

    var errorBox = section ? section.querySelector("[data-files-error]") : null;
    if (errorBox) { errorBox.hidden = true; errorBox.textContent = ""; }

    form.setAttribute("data-busy", "1");
    if (button) { button.disabled = true; }
    var bar = progressBar(form);

    function release() {
      bar.done();
      form.removeAttribute("data-busy");
      if (button) { button.disabled = false; }
    }

    send(form.getAttribute("action") || "", new FormData(form), secretOf(form), bar.set).then(function (data) {
      if (data.ok !== true) {
        throw new Error(typeof data.message === "string" && data.message !== "" ? data.message : RELOAD);
      }
      var results = data.results;
      return refreshSection(section).then(function (fresh) {
        showResults(fresh, results);
      }, function () {
        // Logged out, or the page changed shape: the plain page still works.
        window.location.reload();
      });
    }).catch(function (err) {
      release();
      showError(section, form, err && err.message ? err.message : RELOAD);
    });
  });
})();
