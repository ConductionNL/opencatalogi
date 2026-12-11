# Tasks: navigation-advanced-foldout

- [x] **T01**: In `src/manifest.json`, move Documentation, Store and Features & roadmap into the Advanced foldout (`section: "settings"`), order Store, Reports, Features & roadmap, Flows, and drop the Restart tutorial entry (NAF-001). Verify: `tests/e2e/app-chrome.spec.ts`; in a browser the foldout lists the five entries with icons and Personal settings offers the tour again.
- [ ] **T02**: Once the documentation site is corrected, move Documentation back to the footer (ADR-126 Decision 2), and drop the exception from NAF-001. Verify: `tests/e2e/app-chrome.spec.ts`; hydra gate-107 no longer reports Documentation.
