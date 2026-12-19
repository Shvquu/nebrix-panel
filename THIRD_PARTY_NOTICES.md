# Third-party components

Besides the Composer dependencies listed in `composer.lock`, the following components are distributed with Nebrix:

| Component | Version | License | Location | Source |
|---|---|---|---|---|
| noVNC (core) | 1.7.0 | MPL-2.0 (`public/assets/vendor/novnc/LICENSE.txt`) | `public/assets/vendor/novnc/core` | npm package `@novnc/novnc`, integrity `sha512-ucEJOx4T2avIRCleodk7YobZj5O2Ga2AeLfQ69A/yjG9HHba2+PDgwSkN3FttrmG+70ZGx21sElNFouK13RzyA==` |
| pako (bundled with noVNC) | as shipped with noVNC 1.7.0 | MIT (`public/assets/vendor/novnc/vendor/pako/LICENSE`) | `public/assets/vendor/novnc/vendor/pako` | same package |
| Inter (variable font) | 4.1 | SIL Open Font License 1.1 (`public/assets/fonts/critical/LICENSE.txt`) | `public/assets/fonts/critical/InterVariable.woff2` | `web/InterVariable.woff2` and `LICENSE.txt` of the release archive `Inter-4.1.zip` (github.com/rsms/inter/releases), unmodified |
| Lucide icons (path data only) | main branch, December 2026 | ISC (text below) | `resources/views/macros/icons.twig` | github.com/lucide-icons/lucide, `icons/<name>.svg`; only the path data of the icons in use was copied into the Twig macro (stroke width 1.75 instead of 2) |
| Simple Icons (path data only) | 16.41.0 | CC0-1.0 (public domain) | `resources/views/macros/social.twig` | npm package simple-icons, `icons/<name>.svg`; only the path data of the social network icons in use. The brand names and logos remain trademarks of their owners and are only used to link to the company's profiles. |

The files are unmodified copies of the published package. To update, download the new version from the npm registry, verify its integrity hash against the registry metadata, replace both directories and update this file.

## Composer dependencies with notable licenses

Invoice PDFs are rendered with **dompdf** (LGPL-2.1) and its libraries php-font-lib (LGPL-2.1-or-later), php-svg-lib (LGPL-3.0-or-later), masterminds/html5 (MIT) and sabberworm/php-css-parser (MIT). They are used unmodified as libraries installed by Composer; their license texts ship in `vendor/`. dompdf bundles the DejaVu fonts (Bitstream Vera / DejaVu license), which are embedded into generated PDFs.


## Lucide icons – ISC License

```
ISC License

Copyright (c) 2026 Lucide Icons and Contributors

Permission to use, copy, modify, and/or distribute this software for any
purpose with or without fee is hereby granted, provided that the above
copyright notice and this permission notice appear in all copies.

THE SOFTWARE IS PROVIDED "AS IS" AND THE AUTHOR DISCLAIMS ALL WARRANTIES
WITH REGARD TO THIS SOFTWARE INCLUDING ALL IMPLIED WARRANTIES OF
MERCHANTABILITY AND FITNESS. IN NO EVENT SHALL THE AUTHOR BE LIABLE FOR
ANY SPECIAL, DIRECT, INDIRECT, OR CONSEQUENTIAL DAMAGES OR ANY DAMAGES
WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS, WHETHER IN AN
ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION, ARISING OUT OF
OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THIS SOFTWARE.
```

Part of the Lucide set is derived from Feather (MIT, Copyright (c) 2013-present Cole Bemis); of the icons used here that applies to
arrow-left, arrow-right, arrow-up-right, calendar, check, chevron-down/left/right/up, clock, code, database, download, external-link,
hash, headphones, info, key, life-buoy, link, lock, log-in, log-out, monitor, moon, more-horizontal, percent, plus, power, search,
server, terminal, trash, upload, x and x-circle. The MIT notice is reproduced in the Lucide repository's `LICENSE` file.

## Inter – SIL Open Font License 1.1

The font file is used unmodified; the licence text ships next to it (`public/assets/fonts/critical/LICENSE.txt`). The OFL requires no
attribution in the interface; the reserved font name "Inter" is not used for a modified version.
