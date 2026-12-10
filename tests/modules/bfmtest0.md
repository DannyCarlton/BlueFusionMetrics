# bfmtest0 — the first test module (M1 Part 4 step 9; Part 5 step 11)

Kept beside the folder, not in it: a module folder holds only the file kinds
P-4 A allows, and .md is not one (ModuleFolder refuses it).

Read-only: one `{data}` and one `{on home.blocks}`. It proves that
`@plugins('home.blocks')` in the real home.tpl, rendered by the real
template Engine with the real services, draws a module's sheet through the
CodeBase Engine (P4-Q2 A), and (step 11) that ModuleRegistry draws it from
its modules row and account_modules row, with its settings in `$setting`.

- **module.json** (step 11): id, name, version 0.1.0, core 0.14.0, and two
  settings: `bfmtest0_greeting` (text, default `Hello <there>`, so the
  escaping shows) and `bfmtest0_count` (int, default 3).
- **install.cbs** declares `note` (title, proj). The site adds id,
  account_id, created_at and updated_at. bin/m1-selftest.php makes
  `m_bfmtest0_note` (P5-Q1 A's name) as a TEMPORARY table on its own
  connection, so nothing is left in the database; step 12's table builder
  makes real ones.
- **plugin.cbs** lists the notes the reader may see, with the reader's name,
  the account's name, its two settings, and `$setting.bfmtestx_other`, a
  setting of another (pretend) module, which must print nothing.

The self-test registers `bfmtestx` as a second ready module (a temporary
folder with one setting, `bfmtestx_other`) so `$setting` carries a field
that is not bfmtest0's.

Never shipped: Stage E2's release gate must refuse tests/ paths (P18-Q2 A). It
stays for section PD; bfmtesta and bfmtestb (Part 18) are the modules that use everything (P18-Q1 A).
