/*
 * Copy buttons (C4 build step 10). Loaded by files/links. Does nothing on
 * a page without a button[data-copy].
 *
 * A button[data-copy="<id>"] copies the text of the field with that id.
 * The button is hidden in the page and shown here, so it never appears
 * where it cannot work. Without this script the field is read-only and
 * its text can be selected and copied by hand.
 *
 * The clipboard call needs a secure page (https or localhost); on plain
 * http the field's text is selected and the browser's copy command used.
 * Either way "Copied." shows only when the browser said it worked; when it
 * did not, the text is left selected for the person to copy.
 */
(function () {
  "use strict";

  function select(field) {
    field.focus();
    field.select();
  }

  document.querySelectorAll("button[data-copy]").forEach(function (button) {
    var field = document.getElementById(button.getAttribute("data-copy"));

    if (!field) {
      return;
    }

    var done = button.parentNode ? button.parentNode.querySelector("[data-copy-done]") : null;

    function copied() {
      if (done) {
        done.hidden = false;
      }
    }

    button.hidden = false;
    field.addEventListener("focus", function () {
      field.select();
    });

    button.addEventListener("click", function () {
      if (done) {
        done.hidden = true;
      }

      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(field.value).then(copied, function () {
          select(field);
        });
        return;
      }

      select(field);

      try {
        if (document.execCommand("copy")) {
          copied();
        }
      } catch (e) {
        // Left selected: the person copies it.
      }
    });
  });
}());
