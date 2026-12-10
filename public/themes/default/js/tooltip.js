/*
 * Tooltip behavior. Vanilla, no Popper, no Bootstrap JS.
 *
 * Usage:
 *     <button data-tooltip="Archived projects stay searchable.">Archive</button>
 *
 * Optional:
 *     data-tooltip-placement="top" | "bottom"   (default: bottom, flips if it
 *                                                would leave the viewport)
 *
 * The arrow:
 *
 *   Its tip always sits at the horizontal center of the trigger. Its base sits
 *   ARROW_SKEW pixels to one side of the tip. So it leans by a constant amount
 *   when the box is centered, and leans further as the box is pushed sideways to
 *   stay on screen -- which keeps it pointing at the thing it belongs to. A
 *   symmetric arrow lies in that situation.
 *
 * What this gets right that a naive implementation does not:
 *
 *   - Keyboard. Shows on focus, not only hover. A tooltip a keyboard user
 *     cannot reach is decoration.
 *   - Screen readers. The tooltip element gets an id and the trigger gets
 *     aria-describedby while it is shown, so the text is announced.
 *   - Escape dismisses it, and it stays visible while the pointer is over the
 *     trigger. Both are required by WCAG 2.1 SC 1.4.13.
 *   - Touch. There is no hover on touch, so a tooltip that only opens on hover
 *     is invisible on a phone. Touch is left alone here deliberately -- the
 *     answer is not to hijack tap, it is to not hide essential text in a
 *     tooltip in the first place.
 *   - Top layer. Where the browser supports the popover API the tooltip is
 *     promoted out of the flow, so it cannot be clipped by an ancestor with
 *     overflow:hidden. That clipping is the most common tooltip bug in table
 *     and card layouts.
 */
(function () {
  "use strict";

  var GAP = 9;            /* distance from the trigger, leaves room for the arrow */
  var EDGE = 8;           /* minimum distance from the viewport edge */
  var SHOW_DELAY = 350;   /* hover intent; avoids flicker when crossing a toolbar */
  var HIDE_DELAY = 80;

  var ARROW_W = 11;       /* base width. Bootstrap's is ~16 -- this is the "narrower" */
  var ARROW_H = 7;
  var ARROW_SKEW = 13;    /* how far the base sits from the tip when centered */
  var CORNER = 10;        /* keep the arrow clear of the rounded corners */
  var OVERLAP = 2;        /* px the arrow fill reaches into the box, hiding its border */

  var tip = null;
  var arrow = null;
  var fillPath = null;
  var edgePath = null;
  var current = null;
  var showTimer = null;
  var hideTimer = null;
  var counter = 0;

  var supportsPopover =
    typeof HTMLElement !== "undefined" &&
    HTMLElement.prototype.hasOwnProperty("popover");

  var SVG_NS = "http://www.w3.org/2000/svg";

  function element() {
    if (tip) { return tip; }

    tip = document.createElement("div");
    tip.className = "bfm-tooltip";
    tip.setAttribute("role", "tooltip");
    tip.id = "bfm-tooltip-" + (++counter);

    arrow = document.createElementNS(SVG_NS, "svg");
    arrow.setAttribute("class", "bfm-tooltip__arrow");
    arrow.setAttribute("aria-hidden", "true");
    arrow.setAttribute("height", String(ARROW_H + 1));

    fillPath = document.createElementNS(SVG_NS, "path");
    fillPath.setAttribute("class", "bfm-tooltip__arrow-fill");

    edgePath = document.createElementNS(SVG_NS, "path");
    edgePath.setAttribute("class", "bfm-tooltip__arrow-edge");

    arrow.appendChild(fillPath);
    arrow.appendChild(edgePath);

    if (supportsPopover) {
      /* "manual" rather than "auto": auto popovers light-dismiss each other,
         which would close a menu the moment a tooltip inside it appeared. */
      tip.popover = "manual";
    }

    document.body.appendChild(tip);
    return tip;
  }

  function clamp(value, min, max) {
    if (max < min) { return (min + max) / 2; }
    return value < min ? min : (value > max ? max : value);
  }

  /*
   * Draws the arrow into the SVG.
   *
   * Coordinate note, because this is where the first version went wrong:
   * getBoundingClientRect() returns BORDER-box dimensions, but an absolutely
   * positioned child is placed relative to the PADDING box -- offset inward by
   * the border width. Mixing the two leaves the arrow floating a pixel or two
   * away from the box, which reads as a disconnected shape.
   *
   * So the SVG is pulled back by the measured border width on both axes, and
   * the triangle's base is extended OVERLAP px into the body of the tooltip so
   * the fill covers the box's own border line where the two meet.
   */
  function drawArrow(boxWidth, boxHeight, borderWidth, tipX, placement) {
    var apexX = clamp(tipX, CORNER + ARROW_W, boxWidth - CORNER - ARROW_W);
    var baseX = clamp(apexX - ARROW_SKEW, CORNER + ARROW_W / 2, boxWidth - CORNER - ARROW_W / 2);

    var left = baseX - ARROW_W / 2;
    var right = baseX + ARROW_W / 2;
    var height = ARROW_H + OVERLAP;

    var d, edge;

    if (placement === "top") {
      /* Tooltip is above the trigger: arrow hangs off the bottom, pointing down.
         Local y=0 maps to the outer bottom edge minus OVERLAP. */
      arrow.style.top = (boxHeight - OVERLAP - borderWidth) + "px";

      d = "M" + left + ",0" +
          " L" + right + ",0" +
          " L" + right + "," + OVERLAP +
          " L" + apexX + "," + (OVERLAP + ARROW_H) +
          " L" + left + "," + OVERLAP + " Z";

      edge = "M" + left + "," + OVERLAP +
             " L" + apexX + "," + (OVERLAP + ARROW_H) +
             " L" + right + "," + OVERLAP;
    } else {
      /* Tooltip is below: arrow sits on top, pointing up.
         Local y=0 maps to ARROW_H above the outer top edge. */
      arrow.style.top = (-(ARROW_H + borderWidth)) + "px";

      d = "M" + left + "," + ARROW_H +
          " L" + apexX + ",0" +
          " L" + right + "," + ARROW_H +
          " L" + right + "," + height +
          " L" + left + "," + height + " Z";

      edge = "M" + left + "," + ARROW_H +
             " L" + apexX + ",0" +
             " L" + right + "," + ARROW_H;
    }

    /* x is measured against the border box too, so pull left by the border. */
    arrow.style.left = (-borderWidth) + "px";
    arrow.setAttribute("width", String(boxWidth));
    arrow.setAttribute("height", String(height));
    arrow.setAttribute("viewBox", "0 0 " + boxWidth + " " + height);

    fillPath.setAttribute("d", d);
    edgePath.setAttribute("d", edge);
  }

  function place(trigger, node, preferred) {
    var rect = trigger.getBoundingClientRect();
    var box = node.getBoundingClientRect();

    var placement = preferred === "top" ? "top" : "bottom";

    var roomBelow = window.innerHeight - rect.bottom;
    var roomAbove = rect.top;

    if (placement === "bottom" && roomBelow < box.height + GAP + EDGE && roomAbove > roomBelow) {
      placement = "top";
    } else if (placement === "top" && roomAbove < box.height + GAP + EDGE && roomBelow > roomAbove) {
      placement = "bottom";
    }

    var top = placement === "top"
      ? rect.top - box.height - GAP
      : rect.bottom + GAP;

    /* Center on the trigger, then pull back inside the viewport. Shifting
       instead of flipping keeps the tooltip near what it describes -- and the
       arrow absorbs the difference. */
    var left = rect.left + (rect.width - box.width) / 2;
    var max = window.innerWidth - box.width - EDGE;

    if (left > max) { left = max; }
    if (left < EDGE) { left = EDGE; }

    node.dataset.placement = placement;
    node.style.top = Math.round(top) + "px";
    node.style.left = Math.round(left) + "px";

    /* Trigger center expressed in the tooltip's own coordinate space. */
    var borderWidth = parseFloat(window.getComputedStyle(node).borderTopWidth) || 0;
    var tipX = (rect.left + rect.width / 2) - Math.round(left);
    drawArrow(box.width, box.height, borderWidth, tipX, placement);
  }

  function show(trigger) {
    var text = trigger.getAttribute("data-tooltip");
    if (!text) { return; }

    var node = element();
    current = trigger;

    node.textContent = text;          /* clears previous content, arrow included */
    node.appendChild(arrow);
    node.style.transform = "";

    if (supportsPopover && !node.matches(":popover-open")) {
      try { node.showPopover(); } catch (e) { /* already open */ }
    }

    /* Measure with the final text in place, before the transition starts. */
    place(trigger, node, trigger.getAttribute("data-tooltip-placement"));

    trigger.setAttribute("aria-describedby", node.id);

    /* Next frame, so the browser has a start state to animate from. */
    requestAnimationFrame(function () {
      node.classList.add("is-visible");
    });
  }

  function hide() {
    if (!tip) { return; }

    tip.classList.remove("is-visible");

    if (current) {
      current.removeAttribute("aria-describedby");
      current = null;
    }

    if (supportsPopover && tip.matches(":popover-open")) {
      /* Wait out the fade so it does not vanish abruptly. */
      window.setTimeout(function () {
        if (tip && !tip.classList.contains("is-visible")) {
          try { tip.hidePopover(); } catch (e) { /* already closed */ }
        }
      }, 150);
    }
  }

  function scheduleShow(trigger, immediate) {
    window.clearTimeout(hideTimer);
    window.clearTimeout(showTimer);

    if (immediate) { show(trigger); return; }

    showTimer = window.setTimeout(function () { show(trigger); }, SHOW_DELAY);
  }

  function scheduleHide() {
    window.clearTimeout(showTimer);
    window.clearTimeout(hideTimer);
    hideTimer = window.setTimeout(hide, HIDE_DELAY);
  }

  function triggerFor(event) {
    return event.target.closest ? event.target.closest("[data-tooltip]") : null;
  }

  document.addEventListener("mouseover", function (event) {
    var el = triggerFor(event);
    if (el && el !== current) { scheduleShow(el, false); }
  });

  document.addEventListener("mouseout", function (event) {
    var el = triggerFor(event);
    if (el) {
      /* Ignore movement between the trigger and its own children. */
      if (event.relatedTarget && el.contains(event.relatedTarget)) { return; }
      scheduleHide();
    }
  });

  /* Focus shows immediately -- a keyboard user has already made a deliberate
     move to get here, so the hover-intent delay is just latency. */
  document.addEventListener("focusin", function (event) {
    var el = triggerFor(event);
    if (el) { scheduleShow(el, true); }
  });

  document.addEventListener("focusout", function (event) {
    if (triggerFor(event)) { scheduleHide(); }
  });

  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && current) {
      window.clearTimeout(showTimer);
      hide();
    }
  });

  /* A tooltip pinned to a position that has since moved is worse than none. */
  window.addEventListener("scroll", function () { if (current) { hide(); } }, true);
  window.addEventListener("resize", function () { if (current) { hide(); } });
})();
