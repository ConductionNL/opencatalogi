# Tasks: woo-deadline-field

- [x] 1.1 Write this change against `woo-compliance` (REQ-WDF-001)
- [x] 1.2 Add `wooDeadline` to the `publication` schema in `lib/Settings/publication_register.json` and bump the register and schema versions. Verify: `tests/Unit/Settings/PublicationWooDeadlineFieldTest.php`
- [x] 1.3 Add the English and Dutch title and description to `l10n/source/en.json` and `nl.json`, then `npm run l10n:build`. Verify: `node scripts/check-schema-l10n.js` reports 0 uncovered
