# HU CDMS site identity

The 2026-12-03 user-provided round and horizontal artwork is preserved in `frontend/branding`. Home-screen icons use the round artwork. Small favicons use the existing Hebron University crest for legibility. The share card places the original uncropped banner above a bilingual identity footer, at 1200×630 pixels.

Public identity: **HU CDMS**; **جامعة الخليل — كلية الطب — الدائرة السريرية**; **Hebron University — College of Medicine — Clinical Department**.

Browser favicon revision 2 preserves the user-supplied university crest's alpha channel in PNG/ICO and removes the white SVG backing rectangle. Home-screen icons retain their separate opaque backing for OS masking. The supplied transparent crest matches `frontend/src/assets/hebron.png`; browser export flattening, rather than the source image, caused the square white background.

Static Open Graph and Twitter metadata in `frontend/index.html` is available before JavaScript or authentication. Every shared route uses the general institutional card; no student's details or private record data are added. Do not add a site-wide `og:url` or canonical URL that could replace the actual shared deep link.

`site.webmanifest` provides 192px/512px icons and a separate maskable icon, with `/` as the stable app identity and launch location. Apple uses the root 180px touch icon and the short name HU CDMS. This change adds home-screen identity, not offline data caching or a service worker.

Public assets under `/assets/branding/` include a version in their names because the container configuration caches `/assets/` immutably. Increment that version and the corresponding metadata/manifest references when changing the artwork. Existing home-screen shortcuts and messaging previews may retain cached images; removing and re-adding a shortcut refreshes its stored identity.

Search crawling remains disallowed. Specific link-preview agents can read the public shell and images; `/api/`, `/sanctum/` and `/storage/` stay disallowed in those rules. Application authentication and authorization are unchanged.

The frontend build validates image dimensions, static metadata, manifest paths, conventional icon paths, and the cPanel deployment allow-list. Run `npm run check:branding` for source assets or `npm run check:branding -- --production` for the committed production root. Publish with the usual cPanel Deploy HEAD Commit after pulling; no Laravel migration is required.
