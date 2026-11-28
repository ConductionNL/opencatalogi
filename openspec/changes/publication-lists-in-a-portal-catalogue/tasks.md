# Tasks: publication-lists-in-a-portal-catalogue

- [x] 1.1 `lib/Settings/register.d/publication-lists-in-a-portal-catalogue.json`: `portal`, `topic`, `route` on `publication`; merged version 0.0.21 in `woo-x-access-boundary-hardening.json` (REQ-PPC-001). Verify: `tests/Unit/Settings/PublicationPortalCatalogueSchemaTest.php`.
- [x] 1.2 Titles and descriptions in `l10n/en.json` and `l10n/nl.json`. Verify: `node scripts/check-schema-l10n.js` adds no uncovered string.
- [ ] 2.1 Live: a publication saved with the three fields keeps them and is found by a `portal` filter; portaliq's catalogue lists it under its topic (portaliq `intake-catalogue-and-address-without-sign-in` T3).
