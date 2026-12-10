/*
 * Passkeys (B1 step 10): the "Sign in with a passkey" button on the login
 * page (P-4 A) and the "Add a passkey" form on /account/passkeys.
 *
 * Progressive enhancement. Nothing that needs this script works without
 * it: the login button is built here, and the add form is hidden in the
 * markup until this script shows it. A browser that cannot use passkeys
 * (or has script off) never sees a control that cannot work; the account
 * page's "cannot add" note stays visible instead.
 *
 * The server speaks WebAuthn's JSON form (every binary value unpadded
 * base64url). This file only converts between that and the ArrayBuffers
 * the browser API takes. The browser's own parse...FromJSON() is used
 * where it exists; the response is always converted here, because some
 * password-manager extensions replace the credential object with one whose
 * toJSON() is incomplete.
 *
 * Requests: POST, form-encoded, the form secret sent both as the _csrf field
 * and the X-CSRF-Token header. Answers are JSON: {ok: true, options},
 * {ok: true, redirect} or {ok: false, message}. Anything else (an HTML
 * error page, a redirect to the login page after a login ended) is reported
 * as "reload the page".
 *
 * Adding a passkey sends the current password with the first request
 * (Q-P2 A). The field is cleared as soon as that request returns, whatever
 * happens next.
 */
(function () {
  "use strict";

  var RELOAD = "Something went wrong. Reload the page and try again.";

  var supported = typeof window.PublicKeyCredential === "function"
    && !!navigator.credentials
    && typeof navigator.credentials.create === "function"
    && typeof navigator.credentials.get === "function"
    && typeof window.fetch === "function";

  // ---------------------------------------------------------- base64url

  function toBuffer(text) {
    var b64 = String(text).replace(/-/g, "+").replace(/_/g, "/");
    while (b64.length % 4) { b64 += "="; }
    var bin = atob(b64);
    var bytes = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) { bytes[i] = bin.charCodeAt(i); }
    return bytes.buffer;
  }

  function toText(buffer) {
    var bytes = new Uint8Array(buffer);
    var bin = "";
    for (var i = 0; i < bytes.length; i++) { bin += String.fromCharCode(bytes[i]); }
    return btoa(bin).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
  }

  // ------------------------------------------------ options, both ways

  function creationOptions(json) {
    if (typeof PublicKeyCredential.parseCreationOptionsFromJSON === "function") {
      return PublicKeyCredential.parseCreationOptionsFromJSON(json);
    }
    var o = Object.assign({}, json);
    o.challenge = toBuffer(json.challenge);
    o.user = Object.assign({}, json.user, { id: toBuffer(json.user.id) });
    o.excludeCredentials = (json.excludeCredentials || []).map(function (c) {
      return Object.assign({}, c, { id: toBuffer(c.id) });
    });
    return o;
  }

  function requestOptions(json) {
    if (typeof PublicKeyCredential.parseRequestOptionsFromJSON === "function") {
      return PublicKeyCredential.parseRequestOptionsFromJSON(json);
    }
    var o = Object.assign({}, json);
    o.challenge = toBuffer(json.challenge);
    o.allowCredentials = (json.allowCredentials || []).map(function (c) {
      return Object.assign({}, c, { id: toBuffer(c.id) });
    });
    return o;
  }

  function credentialJSON(cred) {
    var r = cred.response;
    var out = {
      id: cred.id,
      rawId: toText(cred.rawId),
      type: cred.type,
      authenticatorAttachment: cred.authenticatorAttachment || null,
      clientExtensionResults: {},
      response: { clientDataJSON: toText(r.clientDataJSON) }
    };

    if (r.attestationObject) {
      out.response.attestationObject = toText(r.attestationObject);
    }
    if (r.authenticatorData) {
      out.response.authenticatorData = toText(r.authenticatorData);
      out.response.signature = toText(r.signature);
      out.response.userHandle = r.userHandle ? toText(r.userHandle) : null;
    }
    return out;
  }

  // ------------------------------------------------------------ requests

  function formSecret(form) {
    var field = form ? form.querySelector('input[name="_csrf"]') : null;
    if (field && field.value) { return field.value; }
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute("content") || "" : "";
  }

  function post(url, fields, secret) {
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (key) { body.append(key, fields[key]); });
    body.append("_csrf", secret);

    return fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "X-CSRF-Token": secret, "Accept": "application/json" },
      body: body
    }).then(function (response) {
      var type = response.headers.get("Content-Type") || "";
      if (type.indexOf("application/json") === -1) { throw new Error(RELOAD); }
      return response.json();
    }).then(function (data) {
      if (!data || data.ok !== true) {
        throw new Error(data && typeof data.message === "string" ? data.message : RELOAD);
      }
      return data;
    });
  }

  /* Only a site-relative path; anything else goes home. */
  function safePath(path) {
    return (typeof path === "string" && /^\/(?![\/\\])/.test(path) && !/[\x00-\x1f\\]/.test(path)) ? path : "/";
  }

  /* The install's folder ("" at a host's root, else e.g. "/pm"), from the
     layout's bfm-base meta tag (Q-S2 A). The server names redirects as if
     the site sat at the host's root; the folder is added here. Anything
     but a plain folder path reads as "". */
  function basePath() {
    var meta = document.querySelector('meta[name="bfm-base"]');
    var base = meta ? meta.getAttribute("content") || "" : "";
    return /^(\/[A-Za-z0-9._~-]+)*$/.test(base) ? base : "";
  }

  function go(path) {
    window.location.assign(basePath() + safePath(path));
  }

  /* The words to show for a failure: the browser's own errors by name,
     the server's message as sent. */
  function describe(err, adding) {
    var name = err && err.name;
    if (name === "NotAllowedError") {
      return adding
        ? "No passkey was made. The prompt was closed or timed out."
        : "No passkey was used. The prompt was closed or timed out, or this device has no passkey for this site.";
    }
    if (name === "InvalidStateError") { return "This device already holds a passkey for your account here."; }
    if (name === "AbortError") { return "The passkey prompt was canceled."; }
    if (name === "SecurityError") { return "The browser refused to use a passkey at this address."; }
    if (name === "NotSupportedError") { return "This device cannot make a kind of passkey this site accepts."; }
    if (name === "TypeError") { return "Could not reach the site. Check your connection and try again."; }
    return err && err.message ? err.message : RELOAD;
  }

  function show(box, message) {
    box.textContent = message;
    box.hidden = false;
  }

  // --------------------------------------------------------------- login

  function initLogin(box) {
    var form = document.getElementById(box.getAttribute("data-form") || "");
    var errorBox = box.querySelector("[data-passkey-error]");
    if (!form || !errorBox) { return; }

    var button = document.createElement("button");
    button.type = "button";
    button.className = "btn btn-secondary btn-passkey";
    button.textContent = "Sign in with a passkey";
    box.insertBefore(button, errorBox);
    box.hidden = false;

    button.addEventListener("click", function () {
      var secret = formSecret(form);
      var length = form.querySelector('input[name="length"]:checked');
      var back = form.querySelector('input[name="return"]');

      errorBox.hidden = true;
      button.disabled = true;

      post(box.getAttribute("data-options-url"), {}, secret)
        .then(function (data) {
          return navigator.credentials.get({ publicKey: requestOptions(data.options) });
        })
        .then(function (cred) {
          if (!cred) { throw new Error(describe({ name: "NotAllowedError" }, false)); }
          return post(box.getAttribute("data-login-url"), {
            credential: JSON.stringify(credentialJSON(cred)),
            length: length ? length.value : "browser",
            "return": back ? back.value : "/"
          }, secret);
        })
        .then(function (data) {
          go(data.redirect);
        })
        .catch(function (err) {
          show(errorBox, describe(err, false));
          button.disabled = false;
        });
    });
  }

  // ----------------------------------------------------------------- add

  function initAdd(form) {
    var errorBox = form.querySelector("[data-passkey-error]");
    var password = form.querySelector('input[name="password"]');
    var label = form.querySelector('input[name="label"]');
    var button = form.querySelector('button[type="submit"]');
    if (!errorBox || !password || !label || !button) { return; }

    var note = document.querySelector("[data-passkey-unsupported]");
    if (note) { note.hidden = true; }
    form.hidden = false;

    form.addEventListener("submit", function (event) {
      event.preventDefault();

      var secret = formSecret(form);
      var typed = password.value;

      errorBox.hidden = true;
      button.disabled = true;

      post(form.getAttribute("action"), { password: typed }, secret)
        .then(function (data) {
          password.value = "";
          return navigator.credentials.create({ publicKey: creationOptions(data.options) });
        })
        .then(function (cred) {
          if (!cred) { throw new Error(describe({ name: "NotAllowedError" }, true)); }
          return post(form.getAttribute("data-add-url"), {
            credential: JSON.stringify(credentialJSON(cred)),
            label: label.value
          }, secret);
        })
        .then(function (data) {
          go(data.redirect);
        })
        .catch(function (err) {
          password.value = "";
          show(errorBox, describe(err, true));
          button.disabled = false;
          password.focus();
        });
    });
  }

  // ---------------------------------------------------------------- start

  function init() {
    if (!supported) { return; }
    Array.prototype.forEach.call(document.querySelectorAll("[data-passkey-login]"), initLogin);
    Array.prototype.forEach.call(document.querySelectorAll("form[data-passkey-add]"), initAdd);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
