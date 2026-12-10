/*
 * Ready-made sets on the new-project form (C1 Q12 B, P-1): picking a set
 * fills the boxes beneath it, so the person sees and can edit the names
 * before saving.
 *
 * Markup (projects/form.tpl):
 *
 *   <fieldset data-preset-group data-preset-sets='{"key": [{...}, ...]}'>
 *     <select data-preset-picker> ... </select>
 *     <input data-preset-field="0.name"> <input data-preset-field="0.plural">
 *     <select data-preset-field="0.tone"> ...
 *   </fieldset>
 *
 * data-preset-field is "<row>.<key>": the box shows row <row>'s <key> of
 * the chosen set, or nothing when the set is shorter.
 *
 * Without this script nothing changes: the boxes stay empty and the server
 * uses the chosen set unless boxes are filled in. On load the boxes are
 * filled only when every one is empty, so a form shown again after a
 * refusal keeps what was typed.
 */
(function () {
  "use strict";

  function init(group) {
    var sets;
    try {
      sets = JSON.parse(group.getAttribute("data-preset-sets") || "{}");
    } catch (e) {
      return;
    }
    if (!sets || typeof sets !== "object") { return; }

    var picker = group.querySelector("select[data-preset-picker]");
    var fields = Array.prototype.slice.call(group.querySelectorAll("[data-preset-field]"));
    if (!picker || fields.length === 0) { return; }

    function fill(key) {
      var rows = Object.prototype.hasOwnProperty.call(sets, key) && Array.isArray(sets[key]) ? sets[key] : [];

      fields.forEach(function (field) {
        var parts = (field.getAttribute("data-preset-field") || "").split(".");
        var row = rows[parseInt(parts[0], 10)];
        var value = row && typeof row[parts[1]] === "string" ? row[parts[1]] : "";

        if (field.tagName === "SELECT") {
          // A tone box keeps a valid choice even on an empty row.
          field.value = value !== "" ? value : field.options[0].value;
        } else {
          field.value = value;
        }
      });
    }

    var allEmpty = fields.every(function (field) {
      return field.tagName === "SELECT" || field.value === "";
    });

    if (allEmpty) { fill(picker.value); }

    picker.addEventListener("change", function () { fill(picker.value); });
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("[data-preset-group]"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
