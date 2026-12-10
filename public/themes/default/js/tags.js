/*
 * The tag picker on an item's, discussion's or file's page (C5 plan
 * section 6): a "Find a tag" box that hides the tick boxes not matching,
 * and "New tag", which adds a tag to the project's list in place and ticks
 * it. Both ship hidden in tags/thing.tpl and are shown here.
 *
 * Markup (tags/thing.tpl):
 *
 *   <form data-tag-form data-new-url=".../projects/{id}/tags"> (with @csrf)
 *     <div data-tag-filter-row hidden><input data-tag-filter></div>
 *     <p data-tag-empty>...no tags yet...</p>
 *     <div data-tag-boxes>
 *       <label data-tag-name="Urgent"><input type="checkbox" name="tags[]" value="7">...</label>
 *     </div>
 *     <div data-tag-new hidden>
 *       <input data-tag-new-name> <button data-tag-new-add>
 *       <p data-tag-new-error hidden></p>
 *     </div>
 *   </form>
 *
 * "New tag" posts the form's hidden fields (the form secret) plus name to
 * data-new-url with "Accept: application/json"; the answer is {ok: true,
 * tag: {id, name, color}} or {ok: false, message}. The server makes every
 * check (Manage tags, the 200-tag list, a name already used). Making the
 * tag does not put it on this thing: the new box comes ticked, and Save
 * tags saves it with the rest.
 *
 * Without this script the picker is the plain tick boxes and new tags are
 * made on the Tags page. Nothing here is needed to save.
 */
(function () {
  "use strict";

  function lower(s) {
    return (s || "").toLocaleLowerCase();
  }

  function init(form) {
    var boxes = form.querySelector("[data-tag-boxes]");
    var filterRow = form.querySelector("[data-tag-filter-row]");
    var filter = form.querySelector("[data-tag-filter]");
    var newRow = form.querySelector("[data-tag-new]");
    var newName = form.querySelector("[data-tag-new-name]");
    var newAdd = form.querySelector("[data-tag-new-add]");
    var newError = form.querySelector("[data-tag-new-error]");
    var url = form.getAttribute("data-new-url");
    if (!boxes) { return; }

    function applyFilter() {
      var q = filter ? lower(filter.value.trim()) : "";
      Array.prototype.forEach.call(boxes.querySelectorAll("[data-tag-name]"), function (label) {
        label.hidden = q !== "" && lower(label.getAttribute("data-tag-name")).indexOf(q) === -1;
      });
    }

    if (filter && filterRow) {
      filterRow.hidden = false;
      filter.addEventListener("input", applyFilter);
      // Enter in the box finds; it does not save the form.
      filter.addEventListener("keydown", function (e) {
        if (e.key === "Enter") { e.preventDefault(); }
      });
    }

    if (!newRow || !newName || !newAdd || !url || !window.fetch || !window.FormData) { return; }

    newRow.hidden = false;

    function showError(text) {
      if (!newError) { return; }
      newError.textContent = text;
      newError.hidden = text === "";
    }

    function addBox(tag) {
      var existing = boxes.querySelector('input[name="tags[]"][value="' + String(tag.id) + '"]');
      if (existing) {
        existing.checked = true;
        return;
      }

      var label = document.createElement("label");
      label.className = "choice-inline";
      label.setAttribute("data-tag-name", tag.name);

      var box = document.createElement("input");
      box.type = "checkbox";
      box.className = "form-check-input";
      box.name = "tags[]";
      box.value = String(tag.id);
      box.checked = true;
      label.appendChild(box);

      if (tag.color) {
        var mark = document.createElement("span");
        mark.className = "pcolor pcolor-" + tag.color;
        mark.setAttribute("aria-hidden", "true");
        label.appendChild(mark);
      }

      var text = document.createElement("span");
      text.textContent = tag.name;
      label.appendChild(text);

      boxes.appendChild(label);

      var empty = form.querySelector("[data-tag-empty]");
      if (empty) { empty.hidden = true; }
    }

    function add() {
      var name = newName.value.trim();
      if (name === "") {
        showError("Type the new tag's name.");
        newName.focus();
        return;
      }

      var data = new FormData();
      Array.prototype.forEach.call(form.querySelectorAll('input[type="hidden"]'), function (h) {
        if (h.name) { data.append(h.name, h.value); }
      });
      data.append("name", name);

      newAdd.disabled = true;
      showError("");

      fetch(url, {
        method: "POST",
        body: data,
        credentials: "same-origin",
        headers: { "Accept": "application/json" }
      }).then(function (res) {
        return res.json().catch(function () { return { ok: false }; });
      }).then(function (answer) {
        if (answer && answer.ok && answer.tag) {
          addBox(answer.tag);
          newName.value = "";
          if (filter) { filter.value = ""; applyFilter(); }
          newName.focus();
          return;
        }
        showError(answer && typeof answer.message === "string" && answer.message !== ""
          ? answer.message
          : "The tag could not be added. Reload the page and try again.");
      }).catch(function () {
        showError("The tag could not be added: the site did not answer. Try again.");
      }).then(function () {
        newAdd.disabled = false;
      });
    }

    newAdd.addEventListener("click", add);
    // Enter in the name box adds the tag; it does not save the form.
    newName.addEventListener("keydown", function (e) {
      if (e.key === "Enter") {
        e.preventDefault();
        add();
      }
    });
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("form[data-tag-form]"), init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
