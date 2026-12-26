<?php
declare(strict_types=1);

/**
 * Core's version (M1 P5-Q7 A): 0.N.0, N the count of finished Sections.
 *
 *   0.14.0  A0-A2, B1-B3, C1-C8
 *   0.15.0  planned for M1's end, never used: M1 to E1 stayed 0.14.0
 *   1.0.0   at release (E2 Part 1c, 2026-12-07): the first release
 *   1.1.0   2026-12: the first tour and the empty pages (T1); 1.0.1 was never released
 *   1.2.0   2026-12: the site finds and installs its own updates (UPD)
 *   1.2.1   2026-12: the update check on servers with no certificate list or a dead name server
 *   1.3.0   2026-12: the one-file setup (setup/)
 *   1.3.1   2026-12: the update check waits longer for a slow answer, and says so
 *
 * A module's module.json names the oldest core it runs on in its "core"
 * field; ModuleRegistry compares it with this. Read through
 * bfm_core_version() (core/bootstrap.php), never required directly.
 */
return '1.3.1';
