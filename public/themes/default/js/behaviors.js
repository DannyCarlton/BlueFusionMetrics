/*
 * A module page's behaviors (M1 Part 15 steps 25e and 25f; P15-Q4, Q7 to
 * Q10 A): reveal, step, requeue and post; and (Part 16 step 26a, P15-Q12
 * and Q13 A) check. Loaded by module-page.tpl only on a page whose sheet
 * declares a {behavior} the site performs.
 *
 * WHAT THE SITE DRAWS (ModuleBehaviors, ModulePages::draw):
 *
 *   <div class="module-content" data-bfm-behaviors>
 *     ... the sheet's content ...
 *     <script type="application/json" data-bfm-behaviors-config>
 *       {"version": 1, "reveal": [...], "step": {...}, "requeue": [...], "post": [...]}
 *     </script>
 *   </div>
 *
 * A sheet can write neither a data- attribute nor a <script>, so nothing a
 * sheet writes can pose as the wrapper or as its configuration. This script
 * looks only inside the wrapper, never at the site's frame (P15-Q4 A), and
 * skips every element inside a <form>: a sheet cannot write one, so a form
 * is always the site's own ({part form}, a comment box). Every class name is
 * held to the engine's rule (a letter, then letters, digits, - and _, at
 * most 64) before it is used.
 *
 * WITHOUT THIS SCRIPT every page works (regardless item 3): the site draws
 * reveal's controls and step's `next` controls with the hidden attribute,
 * and every answer, every item and the `done` content show, each item with
 * its own form. So this script shows and hides with the hidden attribute
 * only (app.css makes [hidden] win over any class rule), never style="",
 * and the Content-Security-Policy stays as it is. When the configuration
 * cannot be read, the script does nothing and the page stays as drawn.
 *
 *   reveal   in each `within` element, the `content` is hidden and each
 *            `control` becomes a real button (focusable, Enter and Space,
 *            announced as a button); pressing it shows the content and the
 *            control goes: once shown, an answer stays shown (P15-Q7 A).
 *            Focus moves to the content.
 *   step     one `items` element at a time, the rest hidden. `progress`
 *            elements show "3 of 12" and are announced (aria-live); with
 *            none, a visually hidden line says it. `done` elements are held
 *            back until the last item leaves the line. An item leaves when
 *            its `next` control is pressed (made a real button) or when a
 *            form in it is accepted. Focus moves to the new item, or to the
 *            `done` content at the end (P15-Q8 A). An item whose form came
 *            back with a message (a refused save, 422) is shown first.
 *   requeue  when a form for `action` in an item is accepted and the value
 *            sent for its field is one of `values`, the item goes to the end
 *            of the line instead of leaving it (P15-Q9 A).
 *   post     a form for `action` is sent in the background, as form-send.js
 *            sends: POST to the form's own address (this site only), form-
 *            encoded, the form secret as the _csrf field and the
 *            X-CSRF-Token header, "Accept: application/json", the pressed
 *            button's name and value with the rest (a one-press answer
 *            form, P15-Q11 A, sends its choice that way). The server runs
 *            every check and the save a page load gets and answers
 *            (core/pages/module-pages.php):
 *              {ok: true, message}     accepted: see below; with opens
 *                                      (an add saying `opens`, M2 Part 2
 *                                      step 2a), the browser goes to that
 *                                      address on this site (the new row's
 *                                      own page) instead
 *              {ok: false, messages}   refused: the messages go above the
 *                                      form's fields, focus moves there, the
 *                                      item stays (step does not move on)
 *              anything else           an HTML page (404, 403, the remove
 *                                      confirm page), a login answer, a
 *                                      network failure: the form is sent the
 *                                      ordinary way, so the reader gets the
 *                                      site's own page (P15-Q10 A)
 *            Only the site's own forms for that action inside the wrapper
 *            (class module-form, with _action, _occurrence and _csrf), and
 *            only while no send of that form is waiting.
 *   check    (P15-Q12 A) the config carries the sitting's key and, for each
 *            question drawn, the HMAC-SHA-256 of "<question>:<choice>" for
 *            every right choice (ModuleCheckKeys; the server never stores
 *            the key). When an answer form for `action` (one press, sitting
 *            beside its question: _beside) is accepted, the script hashes
 *            the question and the pressed choice the same way and compares.
 *            Right: "Right." is said and step moves on. Wrong: the right
 *            choice's button and the pressed one are marked (a class and
 *            words, not color alone), the choices are held, the result is
 *            said in the item with a Continue button, and Continue sends
 *            the item to the end of the line (a wrong choice requeues by
 *            itself, P15-Q9 A). A question with no hashes (none drawn, or
 *            past the 500 hashed) gets no verdict here: the item moves on
 *            as step and requeue say. Every answer was already posted; the
 *            server judges what is finished, not this script.
 *            Shuffle (P15-Q13 A): each time step shows an item, its
 *            check form's choice buttons are put in a new random order.
 *            Without script, the module's own order.
 *   SHA-256 and HMAC are this script's own (below), since the browser's
 *            crypto.subtle works only on HTTPS pages (P15-Q12 A). They are
 *            checked against the standard test values through
 *            window.bfmBehaviorsHash, which holds nothing secret.
 *
 * "ACCEPTED" IS AN EVENT. Post, when the server answers {ok: true},
 * dispatches "bfm-behaviors:accepted" on the form, bubbling, with
 * detail.sent the values it sent by input name (f_knew: "no"), then resets
 * the form, so a requeued item can be answered again. On a one-press change
 * or set form the pressed button becomes the one marked (aria-pressed), and
 * a flag's button turns the other way. A form still in view after that says
 * the server's message ("Saved.") inside it. Nothing else accepts a form: a
 * form sent the ordinary way loads a new page, which the sheet orders from
 * what the server holds (P15-Q9 A's reading), and this script starts again.
 */
(function () {
  "use strict";

  var CLASS = /^[A-Za-z][A-Za-z0-9_-]{0,63}$/;
  var NAME = /^[a-z][a-z0-9_]*$/;
  var INPUT = /^f_[a-z][a-z0-9_]*$/;
  var ACCEPTED = "bfm-behaviors:accepted";
  var made = 0;

  if (typeof document.querySelectorAll !== "function" || typeof Element.prototype.closest !== "function"
    || typeof window.JSON !== "object") {
    return;
  }

  function each(list, fn) {
    Array.prototype.forEach.call(list, fn);
  }

  function isClass(value) {
    return typeof value === "string" && CLASS.test(value);
  }

  /* ------------------------------------------------ SHA-256 and HMAC */

  var K256 = [
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
  ];
  var HEX = /^(?:[0-9a-f]{2})*$/;
  var HASH = /^[0-9a-f]{64}$/;

  function rotr(x, n) {
    return (x >>> n) | (x << (32 - n));
  }

  /* SHA-256 (FIPS 180-4) of a list of bytes (0-255): 32 bytes. */
  function sha256(bytes) {
    var H = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19];
    var m = bytes.slice();
    var bits = bytes.length * 8;
    var w = new Array(64);
    var i, t;

    m.push(0x80);

    while (m.length % 64 !== 56) {
      m.push(0);
    }

    // The length in bits, 64-bit big-endian (a message here is never 2^53 bits).
    var hi = Math.floor(bits / 0x100000000);
    var lo = bits >>> 0;
    m.push((hi >>> 24) & 255, (hi >>> 16) & 255, (hi >>> 8) & 255, hi & 255,
      (lo >>> 24) & 255, (lo >>> 16) & 255, (lo >>> 8) & 255, lo & 255);

    for (i = 0; i < m.length; i += 64) {
      for (t = 0; t < 16; t += 1) {
        w[t] = (m[i + 4 * t] << 24) | (m[i + 4 * t + 1] << 16) | (m[i + 4 * t + 2] << 8) | m[i + 4 * t + 3];
      }

      for (t = 16; t < 64; t += 1) {
        var s0 = rotr(w[t - 15], 7) ^ rotr(w[t - 15], 18) ^ (w[t - 15] >>> 3);
        var s1 = rotr(w[t - 2], 17) ^ rotr(w[t - 2], 19) ^ (w[t - 2] >>> 10);
        w[t] = (w[t - 16] + s0 + w[t - 7] + s1) | 0;
      }

      var a = H[0], b = H[1], c = H[2], d = H[3], e = H[4], f = H[5], g = H[6], h = H[7];

      for (t = 0; t < 64; t += 1) {
        var t1 = (h + (rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25)) + ((e & f) ^ (~e & g)) + K256[t] + w[t]) | 0;
        var t2 = ((rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22)) + ((a & b) ^ (a & c) ^ (b & c))) | 0;
        h = g;
        g = f;
        f = e;
        e = (d + t1) | 0;
        d = c;
        c = b;
        b = a;
        a = (t1 + t2) | 0;
      }

      H[0] = (H[0] + a) | 0;
      H[1] = (H[1] + b) | 0;
      H[2] = (H[2] + c) | 0;
      H[3] = (H[3] + d) | 0;
      H[4] = (H[4] + e) | 0;
      H[5] = (H[5] + f) | 0;
      H[6] = (H[6] + g) | 0;
      H[7] = (H[7] + h) | 0;
    }

    var out = [];

    H.forEach(function (word) {
      out.push((word >>> 24) & 255, (word >>> 16) & 255, (word >>> 8) & 255, word & 255);
    });

    return out;
  }

  /* HMAC-SHA-256 (RFC 2104) of a list of bytes under a key of bytes: 32 bytes. */
  function hmac(key, message) {
    var k = key.length > 64 ? sha256(key) : key.slice();
    var inner = [];
    var outer = [];

    while (k.length < 64) {
      k.push(0);
    }

    k.forEach(function (byte) {
      inner.push(byte ^ 0x36);
      outer.push(byte ^ 0x5c);
    });

    return sha256(outer.concat(sha256(inner.concat(message))));
  }

  /* Text as UTF-8 bytes (a lone surrogate becomes U+FFFD, as TextEncoder does). */
  function utf8(text) {
    var out = [];

    for (var i = 0; i < text.length; i += 1) {
      var c = text.charCodeAt(i);

      if (c < 0x80) {
        out.push(c);
      } else if (c < 0x800) {
        out.push(0xc0 | (c >> 6), 0x80 | (c & 63));
      } else if (c >= 0xd800 && c < 0xdc00 && i + 1 < text.length && text.charCodeAt(i + 1) >= 0xdc00
        && text.charCodeAt(i + 1) < 0xe000) {
        c = 0x10000 + ((c - 0xd800) << 10) + (text.charCodeAt(i + 1) - 0xdc00);
        i += 1;
        out.push(0xf0 | (c >> 18), 0x80 | ((c >> 12) & 63), 0x80 | ((c >> 6) & 63), 0x80 | (c & 63));
      } else if (c >= 0xd800 && c < 0xe000) {
        out.push(0xef, 0xbf, 0xbd);
      } else {
        out.push(0xe0 | (c >> 12), 0x80 | ((c >> 6) & 63), 0x80 | (c & 63));
      }
    }

    return out;
  }

  function toHex(bytes) {
    return bytes.map(function (byte) {
      return (byte < 16 ? "0" : "") + byte.toString(16);
    }).join("");
  }

  /* Lower-case hex as bytes; null for anything else. */
  function fromHex(text) {
    if (typeof text !== "string" || !HEX.test(text)) {
      return null;
    }

    var out = [];

    for (var i = 0; i < text.length; i += 2) {
      out.push(parseInt(text.substr(i, 2), 16));
    }

    return out;
  }

  /* For the standard test values (26b): hex in, hex out; nothing secret. */
  window.bfmBehaviorsHash = Object.freeze({
    sha256: function (dataHex) {
      var data = fromHex(dataHex);
      return data === null ? null : toHex(sha256(data));
    },
    hmac: function (keyHex, dataHex) {
      var key = fromHex(keyHex);
      var data = fromHex(dataHex);
      return key === null || data === null ? null : toHex(hmac(key, data));
    },
    utf8: function (text) {
      return typeof text === "string" ? toHex(utf8(text)) : null;
    }
  });

  /* The wrapper's own configuration: its direct child, the site's JSON block. */
  function readConfig(root) {
    var block = null;

    each(root.children, function (child) {
      if (child.tagName === "SCRIPT" && child.getAttribute("type") === "application/json"
        && child.hasAttribute("data-bfm-behaviors-config")) {
        block = child;
      }
    });

    if (!block) {
      return null;
    }

    try {
      var config = JSON.parse(block.textContent || "");
      return config && typeof config === "object" && config.version === 1 ? config : null;
    } catch (e) {
      return null;
    }
  }

  /* The elements of a class inside scope that the sheet drew: in this wrapper, outside every form. */
  function find(root, scope, name) {
    var out = [];

    if (!isClass(name)) {
      return out;
    }

    each(scope.getElementsByClassName(name), function (el) {
      if (el.closest("[data-bfm-behaviors]") === root && !el.closest("form")) {
        out.push(el);
      }
    });

    return out;
  }

  /* An id for aria-controls, made only where the element has none. */
  function idOf(el) {
    if (!el.id) {
      do {
        made += 1;
      } while (document.getElementById("bfm-b-" + made));
      el.id = "bfm-b-" + made;
    }

    return el.id;
  }

  /* Focus an element the script just showed, so the reader's place moves with it. */
  function focusOn(el) {
    if (!el) {
      return;
    }

    if (!el.hasAttribute("tabindex")) {
      el.setAttribute("tabindex", "-1");
    }

    el.focus();
  }

  /*
   * The sheet's control element, given a real button holding what it held.
   * A control holding a link gets its text only (a link inside a button is
   * not valid markup). One with no text stays hidden: there is nothing to
   * announce. Null when no button was made.
   */
  function makeButton(el, onPress) {
    if (!(el.textContent || "").replace(/\s+/g, "")) {
      return null;
    }

    var button = document.createElement("button");
    button.type = "button";
    button.className = "btn-secondary behavior-control";

    if (el.querySelector("a, button, input, select, textarea")) {
      button.textContent = el.textContent.replace(/\s+/g, " ").trim();
      el.textContent = "";
    } else {
      while (el.firstChild) {
        button.appendChild(el.firstChild);
      }
    }

    el.appendChild(button);
    el.hidden = false;
    button.addEventListener("click", onPress);

    return button;
  }

  /* reveal (P15-Q7 A). */
  function reveal(root, spec) {
    if (!isClass(spec.content) || !isClass(spec.control) || !isClass(spec.within)) {
      return;
    }

    each(find(root, root, spec.within), function (box) {
      var contents = find(root, box, spec.content);
      var controls = find(root, box, spec.control);
      var buttons = [];

      if (contents.length === 0 || controls.length === 0) {
        return;
      }

      function show() {
        contents.forEach(function (el) {
          el.hidden = false;
        });
        buttons.forEach(function (b) {
          b.setAttribute("aria-expanded", "true");
        });
        controls.forEach(function (el) {
          el.hidden = true;
        });
        focusOn(contents[0]);
      }

      var ids = contents.map(idOf).join(" ");

      controls.forEach(function (el) {
        var b = makeButton(el, show);

        if (b) {
          b.setAttribute("aria-expanded", "false");
          b.setAttribute("aria-controls", ids);
          buttons.push(b);
        }
      });

      // Nothing to press: the content stays shown, as without script.
      if (buttons.length > 0) {
        contents.forEach(function (el) {
          el.hidden = true;
        });
      }
    });
  }

  /*
   * step (P15-Q8 A). Gives back what an accepted form needs, or null.
   * onShow, when given, is called with each item as it is shown (check's
   * shuffle, P15-Q13 A): every time, a requeued item's return included.
   */
  function step(root, spec, onShow) {
    if (!isClass(spec.items)) {
      return null;
    }

    // An item inside another item is part of it, not a step of its own.
    var items = find(root, root, spec.items).filter(function (el) {
      var up = el.parentElement ? el.parentElement.closest("." + spec.items) : null;
      return !up || !root.contains(up);
    });

    if (items.length === 0) {
      return null;
    }

    // A list item keeps its own number while the ones before it are hidden.
    items.forEach(function (el) {
      if (el.tagName === "LI" && !el.hasAttribute("value") && el.parentElement && el.parentElement.tagName === "OL"
        && !el.parentElement.hasAttribute("reversed")) {
        var n = 0;
        var start = parseInt(el.parentElement.getAttribute("start") || "1", 10);

        each(el.parentElement.children, function (sib) {
          if (sib.tagName === "LI" && (sib === el || sib.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING)) {
            n += 1;
          }
        });

        el.setAttribute("value", String((isNaN(start) ? 1 : start) + n - 1));
      }
    });

    var line = items.slice();
    var total = items.length;
    var gone = 0;
    var progress = isClass(spec.progress) ? find(root, root, spec.progress) : [];
    var done = isClass(spec.done) ? find(root, root, spec.done) : [];
    var live = null;

    progress.forEach(function (el) {
      el.setAttribute("aria-live", "polite");
    });

    if (progress.length === 0) {
      live = document.createElement("p");
      live.className = "visually-hidden";
      live.setAttribute("aria-live", "polite");
      root.insertBefore(live, root.firstChild);
    }

    function say(text) {
      progress.forEach(function (el) {
        el.textContent = text;
      });

      if (live) {
        live.textContent = text;
      }
    }

    function draw(moveFocus) {
      var current = line.length > 0 ? line[0] : null;

      items.forEach(function (el) {
        el.hidden = el !== current;
      });
      done.forEach(function (el) {
        el.hidden = current !== null;
      });
      say((current ? gone + 1 : total) + " of " + total);

      if (current && typeof onShow === "function") {
        onShow(current);
      }

      if (moveFocus) {
        focusOn(current || done[0] || null);
      }
    }

    function leave(item, again) {
      var at = line.indexOf(item);

      if (at === -1) {
        return;
      }

      line.splice(at, 1);

      if (again) {
        line.push(item);
      } else {
        gone += 1;
      }

      draw(true);
    }

    if (isClass(spec.next)) {
      items.forEach(function (item) {
        find(root, item, spec.next).forEach(function (el) {
          makeButton(el, function () {
            leave(item, false);
          });
        });
      });
    }

    // A refused save (422) draws the page again with the form's messages:
    // that item comes first, so the reader sees what to fix.
    for (var i = 0; i < line.length; i += 1) {
      if (line[i].querySelector("form .alert-danger, form .form-error, form [aria-invalid=\"true\"]")) {
        line.unshift(line.splice(i, 1)[0]);
        break;
      }
    }

    draw(false);

    return { items: items, leave: leave };
  }

  function requeueOf(spec) {
    if (!spec || typeof spec !== "object" || !isClass(spec.items) || typeof spec.action !== "string" || !NAME.test(spec.action)
      || typeof spec.input !== "string" || !INPUT.test(spec.input) || !Array.isArray(spec.values)) {
      return null;
    }

    return {
      action: spec.action,
      input: spec.input,
      values: spec.values.filter(function (v) {
        return typeof v === "string";
      })
    };
  }

  /* ------------------------------------------------------------ check */

  /* check's configuration, held to its shapes (ModuleBehaviors::config()); null when any part is wrong. */
  function checkOf(spec) {
    if (!spec || typeof spec !== "object" || !isClass(spec.items) || typeof spec.action !== "string" || !NAME.test(spec.action)
      || typeof spec.input !== "string" || !INPUT.test(spec.input) || typeof spec.key !== "string" || !HASH.test(spec.key)
      || !spec.right || typeof spec.right !== "object" || Array.isArray(spec.right)) {
      return null;
    }

    var right = {};
    var ok = true;

    Object.keys(spec.right).forEach(function (question) {
      var list = spec.right[question];

      if (!/^[1-9][0-9]{0,17}$/.test(question) || !Array.isArray(list) || !list.every(function (h) {
        return typeof h === "string" && HASH.test(h);
      })) {
        ok = false;
        return;
      }

      right[question] = list.slice();
    });

    return ok ? { action: spec.action, input: spec.input, key: fromHex(spec.key), right: right } : null;
  }

  /* The hash the server drew for this question and choice (ModuleCheckKeys::hash()). */
  function choiceHash(check, question, choice) {
    return toHex(hmac(check.key, utf8(question + ":" + choice)));
  }

  /* An item's answer forms for check's action. */
  function checkForms(check, item) {
    var out = [];

    each(item.querySelectorAll("form.module-form"), function (form) {
      if (hiddenValue(form, "_action") === check.action) {
        out.push(form);
      }
    });

    return out;
  }

  /* A form's choice buttons: the site's one-press buttons sending check's input. */
  function choiceButtons(check, form) {
    var out = [];

    each(form.querySelectorAll("button[type=\"submit\"]"), function (b) {
      if (b.name === check.input) {
        out.push(b);
      }
    });

    return out;
  }

  /* A random whole number from 0 to n - 1; the browser's own source when it has one. */
  function randomBelow(n) {
    if (window.crypto && typeof window.crypto.getRandomValues === "function") {
      var box = new Uint32Array(1);
      window.crypto.getRandomValues(box);
      return box[0] % n;
    }

    return Math.floor(Math.random() * n);
  }

  /* Shuffle (P15-Q13 A): the item's choice buttons in a new order, each among its own row's. */
  function shuffle(check, item) {
    checkForms(check, item).forEach(function (form) {
      var buttons = choiceButtons(check, form);
      var row = buttons.length > 1 ? buttons[0].parentNode : null;

      if (!row || !buttons.every(function (b) {
        return b.parentNode === row;
      })) {
        return;
      }

      for (var i = buttons.length - 1; i > 0; i -= 1) {
        var j = randomBelow(i + 1);
        var swap = buttons[i];
        buttons[i] = buttons[j];
        buttons[j] = swap;
      }

      buttons.forEach(function (b) {
        row.appendChild(b);
      });
    });
  }

  /* A button's own words, without a mark this script added. */
  function label(button) {
    var text = "";

    each(button.childNodes, function (node) {
      if (!(node.nodeType === 1 && node.classList.contains("answer-mark"))) {
        text += node.textContent;
      }
    });

    return text.replace(/\s+/g, " ").trim();
  }

  function mark(button, kind, words) {
    var span = document.createElement("span");
    span.className = "answer-mark";
    span.textContent = " (" + words + ")";
    button.classList.add(kind);
    button.appendChild(span);
  }

  function unmark(form) {
    each(form.querySelectorAll(".answer-mark"), function (span) {
      span.parentNode.removeChild(span);
    });
    each(form.querySelectorAll(".answer-right, .answer-wrong"), function (b) {
      b.classList.remove("answer-right", "answer-wrong");
    });
  }

  /* The root's own polite line, for "Right." as the next item comes. */
  function liveLine(root) {
    var line = null;

    each(root.children, function (child) {
      if (child.hasAttribute("data-bfm-check-live")) {
        line = child;
      }
    });

    if (!line) {
      line = document.createElement("p");
      line.className = "visually-hidden";
      line.setAttribute("aria-live", "polite");
      line.setAttribute("data-bfm-check-live", "");
      root.insertBefore(line, root.firstChild);
    }

    return line;
  }

  /*
   * check's verdict on an accepted answer (see the header). leave(again) is
   * step's; false when this question has no hashes, so the caller does what
   * it does without check.
   */
  function judge(root, check, item, form, sent, leave) {
    var question = typeof sent._beside === "string" ? sent._beside : "";
    var choice = typeof sent[check.input] === "string" ? sent[check.input] : "";
    var right = check.right[question];

    if (!/^[1-9][0-9]{0,17}$/.test(question) || !/^[1-9][0-9]{0,17}$/.test(choice) || !right || right.length === 0) {
      return false;
    }

    var buttons = choiceButtons(check, form);
    var good = right.indexOf(choiceHash(check, question, choice)) !== -1;

    if (good) {
      liveLine(root).textContent = "Right.";
      leave(false);
      return true;
    }

    var pressed = "";
    var answers = [];

    unmark(form);
    buttons.forEach(function (b) {
      if (right.indexOf(choiceHash(check, question, b.value)) !== -1) {
        answers.push(label(b));
        mark(b, "answer-right", "right answer");
      } else if (b.value === choice) {
        pressed = label(b);
        mark(b, "answer-wrong", "your answer");
      }

      b.disabled = true;
    });

    var box = document.createElement("div");
    box.className = "check-result";
    var said = document.createElement("p");
    said.setAttribute("role", "status");
    said.setAttribute("tabindex", "-1");
    said.textContent = "Not right." + (pressed !== "" ? " You chose “" + pressed + "”." : "")
      + (answers.length > 0 ? " The right answer " + (answers.length === 1 ? "is “" + answers[0] + "”."
        : "s are “" + answers.join("”, “") + "”.") : "") + " It comes back later.";
    var row = document.createElement("p");
    row.className = "button-row";
    var go = document.createElement("button");
    go.type = "button";
    go.className = "btn-primary";
    go.textContent = "Continue";
    row.appendChild(go);
    box.appendChild(said);
    box.appendChild(row);
    form.parentNode.insertBefore(box, form.nextSibling);

    go.addEventListener("click", function () {
      if (box.parentNode) {
        box.parentNode.removeChild(box);
      }

      unmark(form);
      each(form.querySelectorAll(".alert-success, .form-notice"), function (el) {
        el.parentNode.removeChild(el);
      });
      buttons.forEach(function (b) {
        b.disabled = false;
      });
      leave(true);
    });

    focusOn(said);
    return true;
  }

  /* A form accepted (see the header): step moves on, or requeue puts the item back (P15-Q9 A). */
  function listen(root, stepper, requeues, check) {
    root.addEventListener(ACCEPTED, function (event) {
      var form = event.target;

      if (!stepper || !form || form.tagName !== "FORM" || form.closest("[data-bfm-behaviors]") !== root) {
        return;
      }

      var item = null;

      stepper.items.forEach(function (el) {
        if (el.contains(form)) {
          item = el;
        }
      });

      if (!item) {
        return;
      }

      var field = form.querySelector("input[type=\"hidden\"][name=\"_action\"]");
      var action = field ? field.value : "";
      var sent = event.detail && event.detail.sent && typeof event.detail.sent === "object" ? event.detail.sent : {};

      // check judges its own action's answers; with no hashes for the
      // question it gives no verdict, and requeue decides as below.
      if (check && action === check.action && judge(root, check, item, form, sent, function (again) {
        stepper.leave(item, again);
      })) {
        return;
      }

      var again = requeues.some(function (r) {
        return r.action === action && Object.prototype.hasOwnProperty.call(sent, r.input)
          && r.values.indexOf(String(sent[r.input])) !== -1;
      });

      stepper.leave(item, again);
    });
  }

  /* The value of one of the site's hidden fields in a form, or null. */
  function hiddenValue(form, name) {
    var field = null;

    each(form.querySelectorAll("input[type=\"hidden\"]"), function (input) {
      if (input.name === name && field === null) {
        field = input;
      }
    });

    return field ? field.value : null;
  }

  /* The form's own address, when it is on this site; else null. */
  function sameSite(form) {
    try {
      var url = new URL(form.getAttribute("action") || window.location.href, window.location.href);
      return url.origin === window.location.origin ? url.href : null;
    } catch (e) {
      return null;
    }
  }

  /* Messages left in a form by an earlier answer, or drawn by the server on a refused page load. */
  function clearMessages(form) {
    each(form.querySelectorAll(".alert-danger, .alert-success, .form-error, .field-error, .form-notice"), function (el) {
      if (el.parentNode) {
        el.parentNode.removeChild(el);
      }
    });
    each(form.querySelectorAll("[aria-invalid]"), function (el) {
      el.removeAttribute("aria-invalid");
    });
  }

  /* Where a message box goes in a form: after the site's hidden fields, before the rest. */
  function firstShown(form) {
    var at = form.firstChild;

    while (at && at.nodeType === 1 && at.tagName === "INPUT" && at.type === "hidden") {
      at = at.nextSibling;
    }

    return at;
  }

  function showRefusal(form, messages) {
    var box = document.createElement("div");
    box.className = "alert alert-danger";
    box.setAttribute("role", "alert");
    box.setAttribute("tabindex", "-1");

    messages.forEach(function (text) {
      var p = document.createElement("p");
      p.textContent = text;
      box.appendChild(p);
    });

    form.insertBefore(box, firstShown(form));
    box.focus();
  }

  /* After an accepted one-press change or set form (P15-Q11 A): the pressed button is the row's value now. */
  function markPressed(form, submitter) {
    if (!submitter || !submitter.hasAttribute("aria-pressed")) {
      return;
    }

    var group = [];

    each(form.querySelectorAll("button[aria-pressed]"), function (b) {
      if (b.name === submitter.name) {
        group.push(b);
      }
    });

    if (group.length === 1) {
      // A flag: on sends 1, off sends nothing; the button now turns it back.
      var on = submitter.value === "1";
      submitter.setAttribute("aria-pressed", on ? "true" : "false");
      submitter.value = on ? "" : "1";
      return;
    }

    group.forEach(function (b) {
      b.setAttribute("aria-pressed", b === submitter ? "true" : "false");
    });
  }

  /* post (P15-Q10 A) on one form; see the header. */
  function sendable(form, url) {
    var waiting = false;
    var ordinary = false;
    var clicked = null;

    // Older browsers give no event.submitter: remember the button pressed.
    form.addEventListener("click", function (event) {
      var b = event.target && event.target.closest ? event.target.closest("button, input") : null;

      if (b && form.contains(b) && b.type === "submit") {
        clicked = b;
      }
    }, true);

    function buttons(off) {
      each(form.querySelectorAll("button, input[type=\"submit\"]"), function (b) {
        if (b.type === "submit") {
          b.disabled = off;
        }
      });

      if (off) {
        form.setAttribute("aria-busy", "true");
      } else {
        form.removeAttribute("aria-busy");
      }
    }

    /* The form sent as without script (a page load), with the pressed button's value. */
    function sendOrdinary(submitter) {
      ordinary = true;
      buttons(false);

      if (submitter && submitter.name) {
        var carry = document.createElement("input");
        carry.type = "hidden";
        carry.name = submitter.name;
        carry.value = submitter.value;
        form.appendChild(carry);
      }

      // The prototype's submit(): a control named "submit" cannot hide it,
      // and it fires no submit event, so this script does not catch it again.
      HTMLFormElement.prototype.submit.call(form);
    }

    form.addEventListener("submit", function (event) {
      if (ordinary) {
        return;
      }

      event.preventDefault();

      if (waiting) {
        return;
      }

      var submitter = event.submitter || clicked;
      clicked = null;

      if (submitter && (submitter.form !== form || submitter.type !== "submit")) {
        submitter = null;
      }

      var body = new URLSearchParams();
      var sent = {};

      new FormData(form).forEach(function (value, key) {
        if (typeof value === "string") {
          body.append(key, value);
          sent[key] = value;
        }
      });

      if (submitter && submitter.name) {
        body.append(submitter.name, submitter.value);
        sent[submitter.name] = submitter.value;
      }

      waiting = true;
      buttons(true);

      fetch(url, {
        method: "POST",
        credentials: "same-origin",
        redirect: "manual",
        headers: { "X-CSRF-Token": hiddenValue(form, "_csrf") || "", "Accept": "application/json" },
        body: body
      }).then(function (response) {
        // A save answers JSON; a redirect means the server did something
        // this script did not ask for, so the page is loaded afresh rather
        // than the form sent again.
        if (response.type === "opaqueredirect") {
          window.location.reload();
          return null;
        }

        var type = response.headers.get("Content-Type") || "";

        if (type.indexOf("application/json") === -1) {
          sendOrdinary(submitter);
          return null;
        }

        return response.json().then(function (data) {
          return data;
        }, function () {
          sendOrdinary(submitter);
          return null;
        });
      }, function () {
        // The site could not be reached: send it the ordinary way.
        sendOrdinary(submitter);
        return null;
      }).then(function (data) {
        if (data === null || ordinary) {
          return;
        }

        if (data && data.ok === true && typeof data.opens === "string" && data.opens !== "") {
          // M2 Part 2 step 2a: the new row's own page, only on this site.
          try {
            var to = new URL(data.opens, window.location.href);

            if (to.origin === window.location.origin) {
              window.location.assign(to.href);
              return;
            }
          } catch (e) {
            // An address that cannot be read: carry on as for any accepted form.
          }
        }

        if (data && data.ok === true) {
          waiting = false;
          buttons(false);
          clearMessages(form);
          form.dispatchEvent(new CustomEvent(ACCEPTED, { bubbles: true, detail: { sent: sent } }));
          form.reset();
          markPressed(form, submitter);

          if (!form.closest("[hidden]")) {
            var notice = document.createElement("p");
            notice.className = "alert alert-success";
            notice.setAttribute("role", "status");
            notice.textContent = typeof data.message === "string" && data.message !== "" ? data.message : "Saved.";
            form.appendChild(notice);

            // The pressed button was disabled while waiting, which drops focus;
            // give it back unless step has moved it on.
            var now = document.activeElement;

            if (submitter && (!now || now === document.body || form.contains(now))) {
              submitter.focus();
            }
          }

          return;
        }

        var messages = data && data.ok === false && Array.isArray(data.messages) ? data.messages.filter(function (m) {
          return typeof m === "string" && m !== "";
        }) : [];

        if (messages.length === 0) {
          sendOrdinary(submitter);
          return;
        }

        waiting = false;
        buttons(false);
        clearMessages(form);
        showRefusal(form, messages);
      });
    });
  }

  /* post (P15-Q10 A): every form of the site's for one of the actions, in this wrapper. */
  function post(root, specs) {
    var actions = specs.filter(function (spec) {
      return spec && typeof spec === "object" && typeof spec.action === "string" && NAME.test(spec.action);
    }).map(function (spec) {
      return spec.action;
    });

    if (actions.length === 0 || typeof window.fetch !== "function" || typeof window.URLSearchParams !== "function"
      || typeof window.FormData !== "function" || typeof window.CustomEvent !== "function" || typeof window.URL !== "function") {
      return;
    }

    each(root.querySelectorAll("form.module-form"), function (form) {
      var url = sameSite(form);

      if (form.closest("[data-bfm-behaviors]") !== root || url === null || actions.indexOf(hiddenValue(form, "_action")) === -1
        || hiddenValue(form, "_occurrence") === null || hiddenValue(form, "_csrf") === null) {
        return;
      }

      sendable(form, url);
    });
  }

  function init(root) {
    if (root.hasAttribute("data-bfm-started")) {
      return;
    }

    root.setAttribute("data-bfm-started", "");

    var config = readConfig(root);

    if (!config) {
      return;
    }

    (Array.isArray(config.reveal) ? config.reveal : []).forEach(function (spec) {
      if (spec && typeof spec === "object") {
        reveal(root, spec);
      }
    });

    var check = checkOf(config.check);
    var stepper = config.step && typeof config.step === "object" ? step(root, config.step, check ? function (item) {
      shuffle(check, item);
    } : null) : null;
    var requeues = (Array.isArray(config.requeue) ? config.requeue : []).map(requeueOf).filter(function (r) {
      return r !== null;
    });

    listen(root, stepper, requeues, check);
    post(root, Array.isArray(config.post) ? config.post : []);
  }

  function start() {
    each(document.querySelectorAll("[data-bfm-behaviors]"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
