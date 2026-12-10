# bfmtestb — the test module that needs another (M1 Part 18 step 28b)

Kept beside the folder, not in it, for the reason bfmtesta.md gives. Never
shipped (P18-Q2 A).

It needs bfmtesta 0.1.0 (`needs` in module.json), so section BH proves that
it cannot work for an account until bfmtesta is on there, and that bfmtesta
cannot be removed from the site while bfmtestb is on it. Otherwise small: one
project permission, one table `tally` (label, course), one add action, one
project page `tally` with a tab, and `{on project.after}`.
