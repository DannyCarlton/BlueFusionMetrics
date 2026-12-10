/*
 * Password reveal toggle, plus a Caps Lock notice.
 *
 * Usage:
 *     <input type="password" name="password" data-password-toggle>
 *
 * Everything is built by script. If this file fails to load you get an ordinary
 * password field, which is why the button must not exist in the markup.
 *
 * Notes on the choices:
 *
 *   - Toggling the `type` attribute is the standard technique. It has a known
 *     wrinkle: some password managers key off type="password" and can lose
 *     track of a field that changes underneath them. Swapping the attribute in
 *     place (rather than replacing the element) keeps the same node, which is
 *     what most managers actually watch.
 *   - The revealed state is never persisted, and reverts on submit. A password
 *     left legible on a screen after the page moves on is a small but pointless
 *     risk.
 *   - Focus stays on the button after a toggle. Returning it to the input reads
 *     as helpful but strands keyboard users, who would have to shift-tab back
 *     to switch it off again.
 *   - Caps Lock is the single most common cause of "my password does not work",
 *     and the browser will not tell you on a masked field.
 */
(function () {
  "use strict";

  var SVG_NS = "http://www.w3.org/2000/svg";

  function svg(paths) {
    var node = document.createElementNS(SVG_NS, "svg");
    node.setAttribute("viewBox", "0 0 24 24");
    node.setAttribute("aria-hidden", "true");
    node.setAttribute("focusable", "false");

    paths.forEach(function (spec) {
      var el = document.createElementNS(SVG_NS, spec.tag);
      Object.keys(spec.attrs).forEach(function (key) {
        el.setAttribute(key, spec.attrs[key]);
      });
      node.appendChild(el);
    });

    return node;
  }

  function eyeIcon() {
    var node = svg([
      { tag: "path", attrs: { d: "M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12z" } },
      { tag: "circle", attrs: { cx: "12", cy: "12", r: "2.75" } }
    ]);
    node.setAttribute("class", "bfm-password__icon-show");
    return node;
  }

  function eyeOffIcon() {
    var node = svg([
      { tag: "path", attrs: { d: "M9.9 5.7A10.7 10.7 0 0 1 12 5.5c6.4 0 10 6.5 10 6.5a17.6 17.6 0 0 1-3.4 4.2" } },
      { tag: "path", attrs: { d: "M6.4 7.6A17.4 17.4 0 0 0 2 12s3.6 6.5 10 6.5a10.9 10.9 0 0 0 3.9-.7" } },
      { tag: "path", attrs: { d: "M9.9 9.9a3 3 0 0 0 4.2 4.2" } },
      { tag: "path", attrs: { d: "M3.5 3.5l17 17" } }
    ]);
    node.setAttribute("class", "bfm-password__icon-hide");
    return node;
  }

  function enhance(input) {
    if (input.dataset.passwordEnhanced === "1") { return; }
    input.dataset.passwordEnhanced = "1";

    var wrap = document.createElement("span");
    wrap.className = "bfm-password";

    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);

    var button = document.createElement("button");
    button.type = "button";           /* never submit the form */
    button.className = "bfm-password__toggle";
    button.setAttribute("aria-pressed", "false");
    button.setAttribute("aria-label", "Show password");
    button.setAttribute("title", "Show password");
    button.appendChild(eyeIcon());
    button.appendChild(eyeOffIcon());
    wrap.appendChild(button);

    var caps = document.createElement("p");
    caps.className = "bfm-password__caps";
    caps.textContent = "Caps Lock is on.";
    /* polite, not assertive: useful, not an interruption */
    caps.setAttribute("aria-live", "polite");
    wrap.parentNode.insertBefore(caps, wrap.nextSibling);

    /* Reserve exactly as much room as the button occupies. */
    requestAnimationFrame(function () {
      var width = button.getBoundingClientRect().width;
      if (width) {
        wrap.style.setProperty("--bfm-password-inset", (width + 4) + "px");
      }
    });

    function setRevealed(revealed) {
      /* Preserve the caret. Changing type resets selection in some browsers. */
      var start = null;
      var end = null;
      try {
        start = input.selectionStart;
        end = input.selectionEnd;
      } catch (e) { /* selection unsupported on this input */ }

      input.type = revealed ? "text" : "password";
      button.setAttribute("aria-pressed", revealed ? "true" : "false");

      var label = revealed ? "Hide password" : "Show password";
      button.setAttribute("aria-label", label);
      button.setAttribute("title", label);

      if (start !== null) {
        try { input.setSelectionRange(start, end); } catch (e) { /* ignore */ }
      }
    }

    button.addEventListener("click", function () {
      setRevealed(input.type === "password");
    });

    /* Never let a revealed password survive the page moving on. */
    var form = input.form;
    if (form) {
      form.addEventListener("submit", function () { setRevealed(false); });
    }

    function checkCaps(event) {
      if (typeof event.getModifierState !== "function") { return; }
      caps.classList.toggle("is-on", event.getModifierState("CapsLock"));
    }

    input.addEventListener("keydown", checkCaps);
    input.addEventListener("keyup", checkCaps);
    input.addEventListener("focus", checkCaps);
    input.addEventListener("blur", function () { caps.classList.remove("is-on"); });
  }

  function init() {
    var inputs = document.querySelectorAll("input[data-password-toggle]");
    Array.prototype.forEach.call(inputs, enhance);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
