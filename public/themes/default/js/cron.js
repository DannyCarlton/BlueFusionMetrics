/*
 * BFM Cron trigger (B2, decision P-2*).
 *
 * Loaded by the layout on every page when config.php's cron mode is 'bfm'.
 * After the page loads, and then every 60 to 90 seconds while it stays open,
 * it calls the sweep address in the background. The server decides whether
 * anything is due; most calls cost it one small query and answer 204.
 *
 * Rules:
 *
 *   - No cookies (credentials: "omit"). Any request carrying the login cookie
 *     resets that login's idle timer, so an open tab polling with cookies
 *     would keep a login alive for ever.
 *   - A random interval each time, so many open tabs do not fire in step.
 *   - A 404 means the site switched to the server's own cron: stop.
 *   - No page ever waits for this, and a failure is silent (the next call
 *     is simply scheduled).
 *
 * The address comes from the script tag's data-url, so the layout stays the
 * one place that knows it (with the install's folder in front: Q-S2 A).
 * No data-url, no polling: a guessed "/cron/run" would be the wrong
 * address for a site installed in a folder.
 */
(function () {
  "use strict";

  var script = document.currentScript;
  var url = script ? script.getAttribute("data-url") : null;

  if (!window.fetch || !url) {
    return;
  }

  function scheduleNext() {
    window.setTimeout(ping, 60000 + Math.floor(Math.random() * 30000));
  }

  function ping() {
    window.fetch(url, {
      method: "GET",
      credentials: "omit",
      cache: "no-store",
      redirect: "error"
    }).then(function (response) {
      if (response.status !== 404) {
        scheduleNext();
      }
    }, scheduleNext);
  }

  if (document.readyState === "complete") {
    ping();
  } else {
    window.addEventListener("load", ping);
  }
})();
