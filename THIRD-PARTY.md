# Parts carried under other licences

BlueFusionMetrics itself is under the Apache License 2.0 (LICENSE), copyright 2026 Danny Carlton. The package also carries
the parts below, each unchanged and each under its own licence, whose text sits beside it.

| Part | Version | Where | Licence |
|---|---|---|---|
| Bootstrap (stylesheet only) | 5.3.9 | public/themes/default/vendor/bootstrap/ | MIT, copyright 2011-2026 The Bootstrap Authors |
| Bootstrap Icons (the icons the site uses, in one file) | 1.13.2 | public/themes/default/vendor/bootstrap-icons/ | MIT, copyright 2019-2024 The Bootstrap Authors |
| Poppins (the lettering of titles, menu and buttons in the looks with the menu at the left; 500 and 600, Latin letters) | 6.0.0 (npm @fontsource/poppins) | public/themes/default/vendor/poppins/ | SIL Open Font License 1.1, copyright 2020 The Poppins Project Authors (OFL.txt) |
| CodeBase Engine (the sheet engine modules are written in) | 1.13.0 | core/lib/cbs/ | MIT, copyright 2026 Danny Carlton |
| The common-passwords list (from SecLists, xato-net-10-million-passwords-100000.txt) | commit ceb2223e | core/Auth/common-passwords.txt | MIT, copyright 2018 Daniel Miessler (its text is in the file's header) |
| Tables worked out from the Unicode Character Database (composed forms; letters without their accents for search) | Unicode 15.1 (nfc-table) | core/Text/nfc-table.php, core/Search/fold-table.php | Unicode License v3, copyright 2004-2025 Unicode, Inc. (its text is in core/Text/UNICODE-LICENSE.txt) |

bootstrap-device-dark.css, beside Bootstrap, is made from Bootstrap's own stylesheet (its dark-only rules) and is under the
same licence.
