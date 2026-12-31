/*
 * The tour (T1 Part 3; T1-QUESTIONS-PROPOSED.md, Answers and Build plan).
 * Loaded by layout.tpl for a logged-in person who is not acting for
 * someone. Vanilla, no library; no inline script or style anywhere (the
 * site's CSP refuses both): its look is css/tour.css, and every position
 * is set through element.style, which the CSP allows.
 *
 * What it reads:
 *   - its own script tag: data-steps-url (GET /tour/steps: the example
 *     sets and both tours' steps, from HelpService::tour(), plus "which",
 *     the tour this person takes, and "askName"), data-close-url (POST
 *     /tour/close: the Projects page's box goes for good) and data-page
 *     (the route the page answers, as help/tutorial.md's page= names it).
 *   - the pages' marks: data-tour="..." on each button a step circles
 *     (template-check rule 18 keeps them), data-tour-row on each list line
 *     (a step with row= picks its line by the example's title, or the
 *     first), data-tour-start on what starts the tour (the Projects page's
 *     box; Start the tour on the tour's help topic, drawn hidden and shown
 *     here, so it is never a dead button).
 *
 * What it does: dims the page, circles the step's button (a ring that
 * never takes a click), and puts a box beside it with the step's words,
 * its arrow narrow and leaning as the site's tooltips draw theirs. A step
 * with do=click goes on when the person clicks the circled button; do=next
 * when they press Next; do=ask asks "What will you use this site for?"
 * (the answer picks the example's names: {eg:top} and the rest, filled
 * into the words and, by fill=, into the form's fields); do=finish ends.
 * Skip jumps to the step skip= names. Pause, or going to a page the step
 * is not on, leaves a small "Back to the tour" bar; Stop hides everything.
 *
 * Progress lives in this tab for this visit only (T1-Q11 A: sessionStorage,
 * key bfm.tour; no database change). Stop keeps it, so starting again picks
 * up where the person was; the end of the tour clears it, and posts
 * data-close-url so the Projects page stops offering the tour.
 *
 * A step is "here" when the page is the step's page (or page=any), or when
 * its circled button is on this page: a form drawn again with its faults
 * after a refused post answers another route, but is the same form.
 * After a click that should have left the page and did not (a form the
 * browser refused to send), the step clicked is shown again.
 *
 * Keyboard and screen readers: the box is a non-modal dialog named by its
 * title and described by its words; it takes the focus when a step is
 * shown. "Go to it" moves the focus to the circled button. Escape inside
 * the box pauses the tour. On a phone the box is as wide as the screen
 * allows, and a top-bar button inside the closed Menu opens the Menu.
 */
(function () {
  "use strict";

  if (typeof window.fetch !== "function" || typeof window.URLSearchParams !== "function"
    || !document.querySelector) {
    return;
  }

  var me = document.currentScript || document.querySelector("script[data-steps-url]");
  if (!me) { return; }

  var STEPS_URL = me.getAttribute("data-steps-url") || "";
  var CLOSE_URL = me.getAttribute("data-close-url") || "";
  var PAGE = me.getAttribute("data-page") || "";
  var STATE_KEY = "bfm.tour";
  var DATA_KEY = "bfm.tour.data";
  var MARK = /^[a-z][a-z0-9-]{0,39}$/;
  var GAP = 14;          /* box to button, room for the arrow */
  var EDGE = 8;          /* box to the screen's edge */
  var PAD = 6;           /* ring around the button */
  var ARROW_W = 13;
  var ARROW_H = 8;
  var ARROW_SKEW = 15;
  var CORNER = 12;
  var OVERLAP = 2;
  var AFTER_CLICK = 600; /* ms before showing the next step on the same page */
  var SVG_NS = "http://www.w3.org/2000/svg";

  /* Pages a step can be sent to without an id in the address. */
  var PATHS = {
    "projects": "/projects",
    "projects.new": "/projects/new",
    "admin": "/admin",
    "admin.people": "/admin/people",
    "admin.people.new": "/admin/people/new"
  };

  var state = null;
  var data = null;
  var ui = null;
  var target = null;      /* the circled element, while a step is shown */
  var shownStep = -1;     /* the step index drawn, so a redraw does not steal the focus */
  var leaving = false;    /* the page is unloading: show nothing new */
  var timer = null;
  var frame = 0;

  // ---------------------------------------------------------------- storage

  function readJson(key) {
    try {
      var raw = window.sessionStorage.getItem(key);
      return raw ? JSON.parse(raw) : null;
    } catch (e) {
      return null;
    }
  }

  function writeJson(key, value) {
    try {
      if (value === null) { window.sessionStorage.removeItem(key); }
      else { window.sessionStorage.setItem(key, JSON.stringify(value)); }
    } catch (e) { /* private mode: the tour lasts this page only */ }
  }

  function save() { writeJson(STATE_KEY, state); }

  function validData(d) {
    if (!d || typeof d !== "object" || d.ok !== true) { return false; }
    if (d.which !== "full" && d.which !== "short") { return false; }
    if (!Array.isArray(d.examples) || !Array.isArray(d.full) || !Array.isArray(d.short)) { return false; }
    return d[d.which].length > 0;
  }

  function validState(s) {
    return !!s && typeof s === "object" && (s.tour === "full" || s.tour === "short")
      && typeof s.i === "number" && s.i >= 0;
  }

  // ---------------------------------------------------------------- helpers

  function basePath() {
    var meta = document.querySelector('meta[name="bfm-base"]');
    var base = meta ? meta.getAttribute("content") || "" : "";
    return /^(\/[A-Za-z0-9._~-]+)*$/.test(base) ? base : "";
  }

  function sameOrigin(url) {
    try {
      var u = new URL(url, window.location.href);
      return u.origin === window.location.origin ? u.href : null;
    } catch (e) {
      return null;
    }
  }

  function esc(text) {
    return String(text).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function secret() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta && meta.getAttribute("content")) { return meta.getAttribute("content"); }
    var field = document.querySelector('input[name="_csrf"]');
    return field ? field.value : "";
  }

  function steps() { return data && state ? data[state.tour] || [] : []; }

  function exampleSet() {
    if (!data || !state) { return null; }
    for (var k = 0; k < data.examples.length; k++) {
      if (data.examples[k].id === state.set) { return data.examples[k]; }
    }
    return data.examples[0] || null;
  }

  /* One of the chosen set's names; "top" is the typed one for "My own". */
  function nameOf(key) {
    var set = exampleSet();
    if (!set) { return ""; }
    if (key === "top" && set.top === "") { return state.own || ""; }
    return typeof set[key] === "string" ? set[key] : "";
  }

  function withNames(html) {
    return String(html).replace(/\{eg:([a-z0-9]{1,20})\}/g, function (all, key) { return esc(nameOf(key)); });
  }

  function textWithNames(text) {
    return String(text).replace(/\{eg:([a-z0-9]{1,20})\}/g, function (all, key) { return nameOf(key); });
  }

  /* A day this many days from today, as a date field takes it. */
  function dayFromToday(days) {
    var d = new Date();
    d.setDate(d.getDate() + days);
    var m = d.getMonth() + 1;
    var day = d.getDate();
    return d.getFullYear() + "-" + (m < 10 ? "0" : "") + m + "-" + (day < 10 ? "0" : "") + day;
  }

  function shown(el) {
    return !!el && !el.closest("[hidden]") && !(ui && ui.root.contains(el));
  }

  function marked(mark, within) {
    if (!MARK.test(mark || "")) { return null; }
    var all = (within || document).querySelectorAll('[data-tour="' + mark + '"]');
    for (var k = 0; k < all.length; k++) {
      if (shown(all[k])) { return all[k]; }
    }
    return null;
  }

  /* The step's circled element on this page, or null. */
  function findTarget(st) {
    if (!st || !st.on) { return null; }
    if (!st.row) { return marked(st.on); }

    var rows = document.querySelectorAll("[data-tour-row]");
    var first = null;
    var title = st.row === "first" ? "" : nameOf(st.row).trim();

    for (var k = 0; k < rows.length; k++) {
      var el = shown(rows[k]) ? marked(st.on, rows[k]) : null;
      if (!el) { continue; }
      if (!first) { first = el; }
      if (title === "") { break; }
      var link = rows[k].querySelector('[data-tour="item-link"], [data-tour="project-link"]');
      if (link && link.textContent.trim() === title) { return el; }
    }
    return first;
  }

  function isHere(st) {
    if (!st) { return false; }
    if (st.page === "any" || st.page === PAGE) { return true; }
    return findTarget(st) !== null;
  }

  // ---------------------------------------------------------------- the box

  function button(label, kind, action) {
    var b = document.createElement("button");
    b.type = "button";
    b.className = "btn btn-sm " + (kind === "main" ? "btn-primary" : "btn-secondary");
    b.textContent = label;
    b.setAttribute("data-tour-action", action);
    return b;
  }

  function build() {
    if (ui) { return ui; }

    var root = document.createElement("div");
    root.className = "tour";

    var ring = document.createElement("div");
    ring.className = "tour-ring";
    ring.setAttribute("aria-hidden", "true");
    ring.hidden = true;

    var scrim = document.createElement("div");
    scrim.className = "tour-scrim";
    scrim.setAttribute("aria-hidden", "true");
    scrim.hidden = true;

    var box = document.createElement("div");
    box.className = "tour-box";
    box.setAttribute("role", "dialog");
    box.setAttribute("aria-modal", "false");
    box.setAttribute("aria-labelledby", "tour-title");
    box.setAttribute("aria-describedby", "tour-text");
    box.hidden = true;

    var count = document.createElement("p");
    count.className = "tour-count";

    var title = document.createElement("h2");
    title.className = "tour-title";
    title.id = "tour-title";
    title.setAttribute("tabindex", "-1");

    var text = document.createElement("div");
    text.className = "tour-text";
    text.id = "tour-text";

    var extra = document.createElement("div");
    extra.className = "tour-extra";

    var actions = document.createElement("div");
    actions.className = "tour-actions";

    var arrow = document.createElementNS(SVG_NS, "svg");
    arrow.setAttribute("class", "tour-arrow");
    arrow.setAttribute("aria-hidden", "true");
    var fill = document.createElementNS(SVG_NS, "path");
    fill.setAttribute("class", "tour-arrow-fill");
    var edge = document.createElementNS(SVG_NS, "path");
    edge.setAttribute("class", "tour-arrow-edge");
    arrow.appendChild(fill);
    arrow.appendChild(edge);

    box.appendChild(count);
    box.appendChild(title);
    box.appendChild(text);
    box.appendChild(extra);
    box.appendChild(actions);
    box.appendChild(arrow);

    var pill = document.createElement("div");
    pill.className = "tour-pill";
    pill.setAttribute("role", "region");
    pill.setAttribute("aria-label", "The tour");
    pill.hidden = true;
    var pillText = document.createElement("span");
    pillText.className = "tour-pill-text";
    pillText.setAttribute("role", "status");
    pill.appendChild(pillText);
    pill.appendChild(button("Back to the tour", "main", "back"));
    pill.appendChild(button("Stop", "", "stop"));

    root.appendChild(scrim);
    root.appendChild(ring);
    root.appendChild(box);
    root.appendChild(pill);
    document.body.appendChild(root);

    root.addEventListener("click", onAction);
    box.addEventListener("keydown", function (event) {
      if (event.key === "Escape") { event.preventDefault(); pause(); }
    });

    ui = { root: root, ring: ring, scrim: scrim, box: box, count: count, title: title, text: text, extra: extra,
      actions: actions, arrow: arrow, fill: fill, edge: edge, pill: pill, pillText: pillText };
    return ui;
  }

  function hideAll() {
    target = null;
    shownStep = -1;
    if (!ui) { return; }
    ui.ring.hidden = true;
    ui.scrim.hidden = true;
    ui.box.hidden = true;
    ui.pill.hidden = true;
    document.documentElement.classList.remove("tour-on");
  }

  function showPill(words) {
    build();
    hideAll();
    ui.pillText.textContent = words;
    ui.pill.hidden = false;
  }

  // ---------------------------------------------------------------- placing

  function clamp(value, min, max) {
    if (max < min) { return (min + max) / 2; }
    return value < min ? min : (value > max ? max : value);
  }

  /* The arrow, as tooltip.js draws it: tip at the button's middle, base off to one side. */
  function drawArrow(boxWidth, boxHeight, border, tipX, placement) {
    var apexX = clamp(tipX, CORNER + ARROW_W, boxWidth - CORNER - ARROW_W);
    var baseX = clamp(apexX - ARROW_SKEW, CORNER + ARROW_W / 2, boxWidth - CORNER - ARROW_W / 2);
    var left = baseX - ARROW_W / 2;
    var right = baseX + ARROW_W / 2;
    var height = ARROW_H + OVERLAP;
    var d, e;

    if (placement === "top") {
      ui.arrow.style.top = (boxHeight - OVERLAP - border) + "px";
      d = "M" + left + ",0 L" + right + ",0 L" + right + "," + OVERLAP + " L" + apexX + "," + (OVERLAP + ARROW_H)
        + " L" + left + "," + OVERLAP + " Z";
      e = "M" + left + "," + OVERLAP + " L" + apexX + "," + (OVERLAP + ARROW_H) + " L" + right + "," + OVERLAP;
    } else {
      ui.arrow.style.top = (-(ARROW_H + border)) + "px";
      d = "M" + left + "," + ARROW_H + " L" + apexX + ",0 L" + right + "," + ARROW_H + " L" + right + "," + height
        + " L" + left + "," + height + " Z";
      e = "M" + left + "," + ARROW_H + " L" + apexX + ",0 L" + right + "," + ARROW_H;
    }

    ui.arrow.style.left = (-border) + "px";
    ui.arrow.setAttribute("width", String(boxWidth));
    ui.arrow.setAttribute("height", String(height));
    ui.arrow.setAttribute("viewBox", "0 0 " + boxWidth + " " + height);
    ui.fill.setAttribute("d", d);
    ui.edge.setAttribute("d", e);
  }

  function place() {
    frame = 0;
    if (!ui || ui.box.hidden) { return; }

    var box = ui.box;
    var vw = window.innerWidth || document.documentElement.clientWidth || 0;
    var vh = window.innerHeight || document.documentElement.clientHeight || 0;

    if (!target || !document.contains(target)) {
      box.setAttribute("data-placement", "center");
      ui.arrow.style.display = "none";
      box.style.left = "";
      box.style.top = "";
      return;
    }

    var r = target.getBoundingClientRect();
    ui.ring.style.left = Math.round(r.left - PAD) + "px";
    ui.ring.style.top = Math.round(r.top - PAD) + "px";
    ui.ring.style.width = Math.round(r.width + PAD * 2) + "px";
    ui.ring.style.height = Math.round(r.height + PAD * 2) + "px";

    var b = box.getBoundingClientRect();
    var below = vh - r.bottom - PAD;
    var above = r.top - PAD;
    var placement = below >= b.height + GAP + EDGE || below >= above ? "bottom" : "top";

    if ((placement === "bottom" ? below : above) < b.height + GAP + EDGE) {
      /* Neither side has room (a tall button, a short screen): the box sits at the screen's foot. */
      box.setAttribute("data-placement", "dock");
      ui.arrow.style.display = "none";
      box.style.left = "";
      box.style.top = "";
      return;
    }

    var top = placement === "top" ? r.top - PAD - b.height - GAP : r.bottom + PAD + GAP;
    var left = clamp(r.left + (r.width - b.width) / 2, EDGE, vw - b.width - EDGE);

    box.setAttribute("data-placement", placement);
    box.style.top = Math.round(top) + "px";
    box.style.left = Math.round(left) + "px";
    ui.arrow.style.display = "";

    var border = parseFloat(window.getComputedStyle(box).borderTopWidth) || 0;
    drawArrow(b.width, b.height, border, (r.left + r.width / 2) - Math.round(left), placement);
  }

  /*
   * The browser scrolled after the step was placed: an address ending in a line's own name (#item-5, after Add)
   * jumps there once the page has loaded, which can push the circled button off the screen. Bring it back, once;
   * a button still on the screen is left where it is.
   */
  function backInView() {
    if (leaving || !state || state.off || state.paused || !ui || ui.box.hidden || !target || !target.scrollIntoView) { return; }
    var r = target.getBoundingClientRect();
    var vh = window.innerHeight || document.documentElement.clientHeight || 0;
    if (r.top >= 0 && r.bottom <= vh) { return; }
    try { target.scrollIntoView({ block: "center", behavior: "auto" }); } catch (e) { target.scrollIntoView(); }
    place();
  }

  function schedulePlace() {
    if (frame) { return; }
    frame = window.requestAnimationFrame ? window.requestAnimationFrame(place) : window.setTimeout(place, 16);
  }

  // ---------------------------------------------------------------- filling

  /*
   * fill= types the example's names into the step's fields. The first time
   * a step is shown it fills each field; drawn again (the items list swapped
   * in after a quick add, the form drawn again after a refusal), it fills
   * only a field that is empty, so it never undoes the person's own typing.
   */
  function fillFields(st) {
    var first = state.filled !== state.i;
    (st.fill || []).forEach(function (f) {
      var el = marked(f.mark);
      if (!el || !("value" in el)) { return; }
      if (!first && el.value !== "") { return; }
      var value = /^\+[0-9]{1,3}$/.test(f.value) ? dayFromToday(parseInt(f.value.slice(1), 10)) : nameOf(f.value);
      if (value === "") { return; }
      el.value = value;
      el.dispatchEvent(new Event("input", { bubbles: true }));
      el.dispatchEvent(new Event("change", { bubbles: true }));
    });
    if (first) { state.filled = state.i; save(); }
  }

  // ---------------------------------------------------------------- drawing

  function draw(st) {
    build();
    var list = steps();
    var fresh = shownStep !== state.i;

    target = findTarget(st);
    if (target) {
      /* The Menu of a narrow window, and a part of the side menu folded inside it (LOOK Part 6a). */
      for (var shut = target.closest("details:not([open])"); shut; shut = shut.closest("details:not([open])")) { shut.open = true; }
    }

    fillFields(st);

    ui.pill.hidden = true;
    ui.box.hidden = false;
    ui.ring.hidden = !target;
    ui.scrim.hidden = !!target;
    document.documentElement.classList.add("tour-on");

    if (fresh) {
      ui.count.textContent = "Step " + st.n + " of " + list.length;
      ui.title.textContent = textWithNames(st.title);
      /* The step's words, drawn by the server as the help page draws them (escaped Markdown); only the
         example's names go in here, escaped. */
      ui.text.innerHTML = withNames(st.html);
      drawExtra(st);
      drawActions(st);
    }

    place();
    if (fresh) {
      shownStep = state.i;
      if (target && target.scrollIntoView) {
        try { target.scrollIntoView({ block: "center", behavior: "auto" }); } catch (e) { target.scrollIntoView(); }
        place();
        window.setTimeout(backInView, 300);
      }
      try { ui.title.focus({ preventScroll: true }); } catch (e) { ui.title.focus(); }
    }
  }

  function drawExtra(st) {
    var extra = ui.extra;
    while (extra.firstChild) { extra.removeChild(extra.firstChild); }
    if (st["do"] !== "ask") { return; }

    var group = document.createElement("div");
    group.className = "tour-choices";
    group.setAttribute("role", "group");
    group.setAttribute("aria-labelledby", "tour-title");
    data.examples.forEach(function (set) {
      var b = button(set.label, "main", "choose");
      b.setAttribute("data-set", set.id);
      group.appendChild(b);
    });
    extra.appendChild(group);
  }

  /* After "My own": what to call the first one. */
  function askName(set) {
    var extra = ui.extra;
    while (extra.firstChild) { extra.removeChild(extra.firstChild); }

    var form = document.createElement("form");
    form.className = "tour-name";
    form.setAttribute("novalidate", "");
    var label = document.createElement("label");
    label.className = "form-label";
    label.setAttribute("for", "tour-own");
    label.textContent = data.askName || "Its name";
    var input = document.createElement("input");
    input.className = "form-control";
    input.type = "text";
    input.id = "tour-own";
    input.maxLength = 150;
    input.autocomplete = "off";
    input.value = state.own || "";
    var go = button("Next", "main", "named");
    go.type = "submit";

    form.appendChild(label);
    form.appendChild(input);
    form.appendChild(go);
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var name = input.value.trim();
      if (name === "") { input.setAttribute("aria-invalid", "true"); input.focus(); return; }
      state.set = set.id;
      state.own = name.slice(0, 150);
      goTo(state.i + 1);
    });
    extra.appendChild(form);
    input.focus();
  }

  function drawActions(st) {
    var actions = ui.actions;
    while (actions.firstChild) { actions.removeChild(actions.firstChild); }

    var doing = st["do"];
    if (doing === "finish") {
      actions.appendChild(button(state.tour === "full" ? "Keep it" : "Done", "main", "finish"));
      /* T1-Q15 A: the full tour's practice work can go to the bin, through the site's own Delete page. */
      if (madeTop() !== null) { actions.appendChild(button("Move it to the bin", "", "bin")); }
      return;
    }
    if (doing === "next" || (doing === "click" && !target)) {
      actions.appendChild(button("Next", "main", "next"));
    }
    if (doing === "click" && target) {
      actions.appendChild(button("Go to it", "", "focus"));
    }
    if (st.skip) {
      actions.appendChild(button("Skip", "", "skip"));
    }
    if (doing !== "ask") {
      actions.appendChild(button("Pause", "", "pause"));
    }
    actions.appendChild(button("Stop", "", "stop"));
  }

  // ---------------------------------------------------------------- moving

  function render(onLoad) {
    if (leaving) { return; }
    if (!state || state.off || !data) { hideAll(); return; }

    var list = steps();
    var st = list[state.i];
    if (!st) { end(false); return; }

    if (state.paused) { showPill("The tour is paused."); return; }

    if (!isHere(st)) {
      /* A click that should have left the page did not (a form the browser held back): show its step again. */
      var back = typeof state.from === "number" ? list[state.from] : null;
      if (back && isHere(back) && findTarget(back)) {
        state.i = state.from;
        state.from = null;
        state.filled = state.i;
        save();
        render(onLoad);
        return;
      }
      if (onLoad === "click") { return; }
      showPill("The tour's next step is on another page.");
      return;
    }

    state.from = null;
    if (st.page !== "any") { state.url = window.location.href; }
    noteMade(st);
    save();
    draw(st);
  }

  /* The full tour's own {projects}, in the order made: T1 Part 4's Move it to the bin starts from the first. */
  function noteMade(st) {
    if (state.tour !== "full" || st.page !== "project") { return; }
    var m = /\/projects\/([0-9]+)(?:\/|$)/.exec(window.location.pathname);
    if (!m) { return; }
    state.made = Array.isArray(state.made) ? state.made : [];
    if (state.made.indexOf(m[1]) === -1) { state.made.push(m[1]); }
  }

  function goTo(index) {
    state.i = index;
    state.from = null;
    state.paused = false;
    save();

    var st = steps()[index];
    if (st && !isHere(st) && PATHS[st.page]) {
      leaving = true;
      hideAll();
      window.location.assign(basePath() + PATHS[st.page]);
      return;
    }
    render();
  }

  /*
   * Where Next leads. A do=click step shows Next only when its button is not on the page (no {projects} yet, or
   * one with no {items}): the click that would have opened the following page cannot be made, so the steps on
   * pages only that click leads to are passed over. Anyone just invited gets to the end of the short tour.
   */
  function afterNext(st) {
    var list = steps();
    var n = state.i + 1;
    if (st && st["do"] === "click" && !target) {
      while (list[n] && !isHere(list[n]) && !PATHS[list[n].page]) { n++; }
    }
    return n;
  }

  /* The circled button was clicked: the next step, once the page has moved (or at once, on the same page). */
  function clicked() {
    state.from = state.i;
    state.i = state.i + 1;
    save();
    window.clearTimeout(timer);
    timer = window.setTimeout(function () { render("click"); }, AFTER_CLICK);
  }

  function pause() {
    if (!state) { return; }
    state.paused = true;
    save();
    render();
    if (ui && !ui.pill.hidden) { ui.pill.querySelector("button").focus(); }
  }

  function back() {
    if (!state) { return; }
    state.paused = false;
    state.off = false;
    save();
    var st = steps()[state.i];
    if (isHere(st)) { render(); return; }
    var url = (state.url && sameOrigin(state.url)) || (st && PATHS[st.page] ? basePath() + PATHS[st.page] : null);
    if (url) {
      leaving = true;
      hideAll();
      window.location.assign(url);
      return;
    }
    render();
  }

  function stop() {
    if (!state) { return; }
    state.off = true;
    save();
    hideAll();
  }

  /* The top {project} the full tour made (state.made[0]), or null: Move it to the bin offers only that one. */
  function madeTop() {
    if (!state || state.tour !== "full" || !Array.isArray(state.made) || state.made.length === 0) { return null; }
    var id = String(state.made[0]);
    return /^[1-9][0-9]{0,18}$/.test(id) ? id : null;
  }

  /*
   * Move it to the bin (T1 Part 4): the tour ends as at Keep it, then opens the {project}'s own Delete page,
   * which lists everything inside it and moves it to the bin only when its button is clicked (restorable for
   * the bin's usual days). Nothing is deleted by the script itself.
   */
  function toBin() {
    var id = madeTop();
    if (id === null) { end(true); return; }
    var url = basePath() + "/projects/" + id + "/delete";
    leaving = true;
    end(true, function () { window.location.assign(url); });
  }

  /* The tour's end: progress cleared; at the last step the Projects page's box goes for good. then() runs once the post is answered. */
  function end(finished, then) {
    var after = typeof then === "function" ? then : function () {};
    state = null;
    writeJson(STATE_KEY, null);
    writeJson(DATA_KEY, null);
    hideAll();
    if (!finished || CLOSE_URL === "") { after(); return; }

    var offer = document.querySelector(".tour-offer");
    if (offer) { offer.parentNode.removeChild(offer); }

    var body = new URLSearchParams();
    body.append("_csrf", secret());
    window.fetch(CLOSE_URL, {
      method: "POST",
      credentials: "same-origin",
      redirect: "manual",
      keepalive: true,
      headers: { "X-CSRF-Token": secret() },
      body: body
    }).then(function () { after(); }, function () { /* the box comes back next visit; No thanks still works */ after(); });
  }

  function onAction(event) {
    var b = event.target.closest ? event.target.closest("[data-tour-action]") : null;
    if (!b || !state) { return; }
    var action = b.getAttribute("data-tour-action");
    var st = steps()[state.i];

    if (action === "next") { goTo(afterNext(st)); }
    else if (action === "skip" && st && st.skip) { goTo(st.skip - 1); }
    else if (action === "pause") { pause(); }
    else if (action === "stop") { stop(); }
    else if (action === "back") { back(); }
    else if (action === "finish") { end(true); }
    else if (action === "bin") { toBin(); }
    else if (action === "focus" && target) {
      if (!target.matches("a[href], button, input, select, textarea, [tabindex]")) { target.setAttribute("tabindex", "-1"); }
      target.focus();
    }
    else if (action === "choose") {
      var id = b.getAttribute("data-set");
      var set = null;
      data.examples.forEach(function (e) { if (e.id === id) { set = e; } });
      if (!set) { return; }
      if (set.top === "") { askName(set); return; }
      state.set = set.id;
      goTo(state.i + 1);
    }
  }

  /* Any click on the circled button of a do=click step moves the tour on (mouse, Enter or Space alike). */
  document.addEventListener("click", function (event) {
    if (!state || state.off || state.paused || !target || shownStep !== state.i) { return; }
    var st = steps()[state.i];
    if (!st || st["do"] !== "click") { return; }
    if (event.target === target || (event.target.nodeType === 1 && target.contains(event.target))) { clicked(); }
  }, true);

  // ---------------------------------------------------------------- starting

  function loadData(fresh) {
    if (!fresh) {
      var kept = readJson(DATA_KEY);
      if (validData(kept)) { return Promise.resolve(kept); }
    }
    return window.fetch(STEPS_URL, { credentials: "same-origin", headers: { "Accept": "application/json" } })
      .then(function (response) {
        if (!response.ok) { throw new Error("no tour"); }
        return response.json();
      })
      .then(function (d) {
        if (!validData(d)) { throw new Error("no tour"); }
        writeJson(DATA_KEY, d);
        return d;
      });
  }

  function start(event) {
    var el = event.currentTarget;
    event.preventDefault();
    loadData(true).then(function (d) {
      data = d;
      var kept = readJson(STATE_KEY);
      if (validState(kept) && kept.tour === d.which && kept.i < d[d.which].length) {
        state = kept;                      /* T1-Q11 A: pick up where they were */
      } else {
        state = { tour: d.which, i: 0, set: d.examples.length ? d.examples[0].id : "", own: "", filled: -1, made: [] };
      }
      state.off = false;
      state.paused = false;
      state.from = null;
      shownStep = -1;
      goTo(state.i);
    })["catch"](function () {
      /* No tour to run: the link still leads to the written steps. */
      var href = el.getAttribute("href");
      var url = href ? sameOrigin(href) : null;
      if (url) { window.location.assign(url); }
    });
  }

  function init() {
    if (STEPS_URL === "") { return; }
    watch();

    Array.prototype.forEach.call(document.querySelectorAll("[data-tour-start]"), function (el) {
      el.addEventListener("click", start);
      var wrap = el.closest(".help-tour-start");
      if (wrap) { wrap.hidden = false; }
    });

    var kept = readJson(STATE_KEY);
    if (!validState(kept) || kept.off) { return; }
    state = kept;

    loadData(false).then(function (d) {
      if (d.which !== state.tour) { end(false); return; }
      data = d;
      render("load");
    })["catch"](function () { hideAll(); });
  }

  /* The page changing under a step (items.js swaps the list in after a quick add or a tick): find the button again. */
  function watch() {
    if (typeof window.MutationObserver !== "function" || !document.body) { return; }
    var redraw = 0;
    new MutationObserver(function (records) {
      if (!state || state.off || state.paused || !data || !ui) { return; }
      for (var k = 0; k < records.length; k++) {
        if (!ui.root.contains(records[k].target)) {
          window.clearTimeout(redraw);
          redraw = window.setTimeout(function () {
            if (!state || state.off || state.paused || leaving) { return; }
            var st = steps()[state.i];
            if (shownStep === state.i && st && (target === null || !document.contains(target)) && findTarget(st)) {
              shownStep = -1;   /* the button is new: draw the step again (its fields filled if empty) */
              render();
            } else {
              schedulePlace();
            }
          }, 150);
          return;
        }
      }
    }).observe(document.body, { childList: true, subtree: true });
  }

  window.addEventListener("pagehide", function () { leaving = true; });
  window.addEventListener("beforeunload", function () { leaving = true; });
  window.addEventListener("pageshow", function (event) {
    /* Back to a page kept in the browser's memory: it is a new visit to it. */
    if (event.persisted) { leaving = false; var s = readJson(STATE_KEY); if (validState(s)) { state = s; shownStep = -1; render("load"); } }
  });
  window.addEventListener("load", function () { window.setTimeout(backInView, 50); });
  window.addEventListener("resize", schedulePlace);
  window.addEventListener("scroll", schedulePlace, true);

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
