/*
 * The Words tab's sample lines (M1 Part 14 step 24b, P14-Q7 A): as a word is
 * typed, the line beside it shows how pages will print it, before saving.
 *
 * Markup (admin/settings-words.tpl):
 *
 *   <div data-word-row>
 *     <input data-word-box="singular" placeholder="Project">
 *     <input data-word-box="plural" placeholder="Projects">
 *     <p data-word-sample>Projects · 3 projects in the bin · open this project</p>
 *   </div>
 *
 * An empty box shows core's word (its placeholder). The line is the one
 * settings_words_sample() draws on the server, and the mid-sentence rule is
 * Words::mid(): the first letter lowered only when the second is already a
 * lower-case letter ("Task list" gives "task list"; "UK office" stays).
 *
 * Without this script the line shows the saved words until the page is
 * saved. Nothing is sent anywhere.
 */
(function () {
  "use strict";

  var lower;
  try {
    lower = new RegExp("^\\p{Ll}$", "u");
  } catch (e) {
    lower = /^[a-zß-öø-ÿ]$/;
  }

  function mid(word) {
    var chars = Array.from(word);
    if (chars.length < 2 || !lower.test(chars[1])) { return word; }
    return chars[0].toLowerCase() + chars.slice(1).join("");
  }

  function shown(box) {
    var v = box.value.trim().replace(/ {2,}/g, " ");
    return v !== "" ? v : (box.getAttribute("placeholder") || "");
  }

  function init(row) {
    var s = row.querySelector('[data-word-box="singular"]');
    var p = row.querySelector('[data-word-box="plural"]');
    var out = row.querySelector("[data-word-sample]");
    if (!s || !p || !out) { return; }

    function draw() {
      var one = shown(s);
      var many = shown(p);
      out.textContent = many + " · 3 " + mid(many) + " in the bin · open this " + mid(one);
    }

    s.addEventListener("input", draw);
    p.addEventListener("input", draw);
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("[data-word-row]"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
