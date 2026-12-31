/*
 * The four colors on the Look tab (LOOK Part 6c): as a color is picked, or a
 * ready-made set is chosen, the two sample frames are drawn in it, before
 * anything is saved.
 *
 * Markup: admin/look-colors.tpl, whose header lists the hooks. The frames
 * hold pages of this site (admin/look-sample.tpl), so their last stylesheet
 * can be changed from here: the new one is added first and the old one taken
 * away once it has loaded, so the sample never goes bare in between.
 *
 * Without this script a set is a link that draws the page again with it, and
 * "Show them in the sample" does the same with the color boxes. Nothing is
 * saved from here: Save is the form's own button.
 */
(function () {
  "use strict";

  var ORDER = ["header", "menu", "buttons", "highlight"];

  function init(section) {
    var boxes = ORDER.map(function (name) { return section.querySelector('input[name="' + name + '"]'); });
    var frames = Array.prototype.slice.call(section.querySelectorAll("[data-look-frame]"));
    var sets = Array.prototype.slice.call(section.querySelectorAll("a[data-colors]"));
    var show = section.querySelector("[data-look-show]");
    var back = section.querySelector("[data-look-back]");
    var saved = section.querySelector("[data-look-saved]");
    var unsaved = section.querySelector("[data-look-unsaved]");
    var moved = section.querySelector("[data-look-moved]");
    var inUse = section.getAttribute("data-saved") || "own";
    if (boxes.indexOf(null) !== -1 || !saved || !unsaved || !moved) { return; }

    // The colors shown now ("own": the theme's), and the boxes' values when the page was drawn in the ones in use.
    var shown = saved.hidden ? code() : inUse;
    var timer = null;
    var asked = 0;

    function code() {
      return boxes.map(function (b) { return b.value.toLowerCase().replace("#", ""); }).join("-");
    }

    function dress(frame, address) {
      var doc = frame.contentDocument;
      if (!doc || !doc.head) { return; }
      var old = Array.prototype.slice.call(doc.head.querySelectorAll("link[data-look-try]"));
      if (address === null) {
        old.forEach(function (l) { l.remove(); });
        return;
      }
      var link = doc.createElement("link");
      link.rel = "stylesheet";
      link.setAttribute("data-look-try", "");
      link.addEventListener("load", function () { old.forEach(function (l) { l.remove(); }); });
      link.href = address;
      doc.head.appendChild(link);
    }

    function say(isSaved, words) {
      saved.hidden = !isSaved;
      unsaved.hidden = isSaved;
      if (back) { back.hidden = isSaved; }
      moved.textContent = "";
      words.forEach(function (w) {
        var li = document.createElement("li");
        li.textContent = w;
        moved.appendChild(li);
      });
      moved.hidden = words.length === 0;
    }

    function draw() {
      var now = code();
      var mine = ++asked;
      shown = now;
      sets.forEach(function (a) {
        if (a.getAttribute("data-colors") === now) { a.setAttribute("aria-current", "true"); } else { a.removeAttribute("aria-current"); }
      });

      var address = section.getAttribute("data-try") + now;
      fetch(address, { credentials: "same-origin" }).then(function (r) {
        if (mine !== asked || !r.ok) { return; }
        frames.forEach(function (f) { dress(f, address); });
        var words = r.headers.get("X-Look-Moved") || "";
        say(now === inUse, words === "" ? [] : words.split(" | "));
      }).catch(function () { /* the sample stays as it was; Save still works */ });
    }

    function later() {
      window.clearTimeout(timer);
      timer = window.setTimeout(draw, 120);
    }

    boxes.forEach(function (b) { b.addEventListener("input", later); });

    sets.forEach(function (a) {
      a.addEventListener("click", function (e) {
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) { return; }
        e.preventDefault();
        a.getAttribute("data-colors").split("-").forEach(function (c, i) { boxes[i].value = "#" + c; });
        draw();
      });
    });

    // A frame that finishes loading after a color was picked still holds the older ones.
    frames.forEach(function (f) {
      f.addEventListener("load", function () {
        if (shown !== "own" && f.getAttribute("src").indexOf(shown) === -1) { dress(f, section.getAttribute("data-try") + shown); }
      });
    });

    if (show) { show.hidden = true; }
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("[data-look-colors]"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
