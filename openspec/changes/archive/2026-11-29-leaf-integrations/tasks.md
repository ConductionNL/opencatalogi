# Tasks: leaf-integrations

## Implementation Tasks

### Task 1: Declare the leaf configuration on `publication` and `organization` (must / MVP)
- **spec_ref**: `openspec/specs/integration-leaves/spec.md#requirement-a-publication-created-from-email-is-unpublished-by-construction-req-002`
- **files**: `lib/Settings/publication_register.json`
- **acceptance_criteria**:
  - GIVEN the register JSON WHEN edited THEN `publication.configuration` carries `linkedTypes: ["mail", "calendar"]` and the REQ-002 `mailObjectTemplate` (key set exactly `{title, summary, description}`), and `organization.configuration` carries `linkedTypes: ["forms", "contacts"]` — each added **alongside** the existing keys (`autoPublish`, `implements`), which are byte-identical before/after
  - GIVEN the file WHEN grepped for `linkedTypes`/`mailObjectTemplate` THEN only `publication` and `organization` carry them; `document`, `catalog`, `listing`, `page`, `theme`, `menu`, `glossary`, `usageCounter` carry neither
  - GIVEN the template WHEN inspected THEN it contains no `publicationDate`, `depublicationDate`, `status`, `organization`, `themes`, or retention key
  - GIVEN each edit WHEN `python3 -m json.tool lib/Settings/publication_register.json` runs THEN it exits 0 and no pre-existing key is dropped
- [x] Implement
- [x] Test
- Built for `publication` only, in the fragment `lib/Settings/register.d/leaf-integrations.json` (ADR-037) rather than the monolith; asserted by `tests/Unit/Settings/LeafIntegrationsDeclarationTest.php`. The `organization` half is open: the organization schema is now OpenRegister's shared one, not part of this register, so `forms`/`contacts` cannot be declared here. That half is dropped from this change (decision 29 Nov 2026, option (c)): Task 1 is done for `publication`, which is the whole of the amended REQ-001.

### Task 2: Add the three manifest widgets (must / MVP)
- **spec_ref**: `openspec/specs/integration-leaves/spec.md#requirement-the-calendar-leaf-on-publications-is-planning-only-and-never-the-gate-req-003`
- **files**: `src/manifest.json`
- **acceptance_criteria**:
  - GIVEN the manifest WHEN edited THEN PublicationDetail gains `pub-calendar` (`integrationId: "calendar"`, title "Planning (does not publish)") and OrganizationDetail gains `org-intake-form` (`integrationId: "forms"`) and `org-contacts` (`integrationId: "contacts"`), each shaped like the existing `pub-files` widget (`id`, `type: "integration"`, `integrationId`, `title`, `icon`)
  - GIVEN the manifest WHEN grepped for `"type": "integration"` THEN the count is 7 and the four pre-existing widgets (`pub-files`, `pub-photos`, `pub-links`, `org-image`) are unchanged
  - GIVEN the widgets and the register template WHEN reviewed THEN no leaf has a write path to `publicationDate`/`depublicationDate`/`status` (REQ-003/REQ-004 review criterion)
- [x] Implement
- [x] Test
- `pub-calendar` added (layout row at the bottom of PublicationDetail). Today there are 3 integration widgets before it, not 4 (`pub-files` became a `publication-attachments` widget), so the count is 4. `org-intake-form` and `org-contacts` wait on the organization half of Task 1: a widget for a linked type the schema does not declare renders nothing. Both are dropped with the organization half (decision 29 Nov 2026, option (c)); `testTheIntegrationWidgetsAreExactlyTheDeclaredSurface` pins the surface.

### Task 3: e2e spec-coverage for mail intake and the new widgets (must / MVP)
- **spec_ref**: `openspec/specs/integration-leaves/spec.md#requirement-a-publication-created-from-email-is-unpublished-by-construction-req-002`
- **files**: `tests/e2e/spec-coverage/integration-leaves.spec.ts`
- **acceptance_criteria**:
  - GIVEN the Mail, Calendar, Forms, and Contacts apps enabled in the test env WHEN the suite runs THEN it covers: create-publication-from-email (draft exists; public/anonymous request for it is denied; absent from sitemap), the planning-event link on PublicationDetail (publication stays unpublished), and widget presence on OrganizationDetail
  - GIVEN a leaf NC app is disabled WHEN the page renders THEN the test tolerates the absent widget (provider `isEnabled()` behaviour)
- [x] Implement
- [x] Test

- Live 29 Nov 2026 (NC 34 + MariaDB, #3396): REQ-002 and REQ-003 green. The REQ-004 test is removed with the organization half (decision 29 Nov 2026, option (c)).

### Task 4: Documentation (must / MVP)
- **spec_ref**: `openspec/specs/integration-leaves/spec.md#requirement-leaves-are-declared-in-the-register-and-the-manifest-nowhere-else-req-001`
- **files**: `docs/`, `CHANGELOG.md`
- **acceptance_criteria**:
  - GIVEN `docs/` WHEN read THEN it records the mail-intake flow for desk employees (with the "arrives as draft, publish is the normal editorial act" framing), the planning-vs-gate distinction, and the OFF list with reasons
  - GIVEN `CHANGELOG.md` WHEN read THEN it records the four new leaves
- [x] Implement
- [x] Test

## Verification
- [x] All tasks checked off
- [x] `openspec validate leaf-integrations --type change --strict` passes
- [x] Manual testing against acceptance criteria (create a publication from a real email; link an event, a form, a contact)
  - Live 29 Nov 2026 (NC 34 + MariaDB, Mail 5.9.3 on a local IMAP mailbox): an email's "New publication from this mail" created a `draft` with the subject as title, the body start as summary and "Received by email from <name> <address> on <date>" as description, `publicationDate` null; the anonymous publication route answered 404 in every catalogue and neither the catalogue lists nor the DCAT feed named it. An event linked on the Planning card showed there and left `publicationDate` unset (e2e REQ-003 green). A form and a contact cannot be linked yet: the organization half of Task 1 is open (the organization is OpenRegister's shared entity; `_linked/forms` answers 400 "not found in any magic table"), which is the organization half dropped by the decision of 29 Nov 2026, option (c); the publication half is verified.
- [x] Code review against spec requirements
  - 29 Nov 2026: the fragment, the manifest and the e2e file checked against the amended REQ-001 to REQ-003; `lib/` holds no `IntegrationProvider`; the template carries no gate, lifecycle or classification key (`LeafIntegrationsDeclarationTest` 8/8).

## Tests (company-wide ADR-009)
- [x] Browser tests (Playwright MCP): `tests/e2e/spec-coverage/integration-leaves.spec.ts` (Task 3)
  - Live 29 Nov 2026 (NC 34 + MariaDB, Calendar 6.7.0, Contacts 8.9.5, Forms 5.4.5): REQ-002 mail intake and REQ-003 planning green; the REQ-004 test is removed with the organization half.
- [x] All tests pass; zero new failures vs a self-measured baseline
  - 29 Nov 2026: `LeafIntegrationsDeclarationTest` 8/8 (phpunit-unit.xml), eslint clean on the e2e file, `openspec validate leaf-integrations --type change --strict` valid; the closing diff changes no app code.
- PHPUnit: N/A — this change ships no PHP.
- Newman/Postman: N/A — no HTTP endpoint is added; the mail-intake write goes through OpenRegister's existing object API.

## Documentation (company-wide ADR-010)
- [x] `docs/` records the intake flow and the leaf matrix (Task 4)
- [x] Screenshot of the Mail-sidebar create-publication button and the PublicationDetail planning widget committed to `docs/images/` (live 29 Nov 2026, NC 34 + MariaDB, Mail 5.9.3 on a local IMAP mailbox, Calendar 6.7.0: `mail-sidebar-create-publication.png`, `mail-new-publication-dialog.png`, `publication-planning-widget.png`, linked from `docs/features/integration-leaves.md`)

## i18n (company-wide ADR-005)
- [x] Widget titles ("Planning (does not publish)", "Intake form", "Contacts") are new user-facing strings: `nl_NL` and `en_US` entries added via the mechanism the existing widget titles use. The `mailObjectTemplate` provenance string is stored object data, not UI copy — it ships in English per the all-code-is-English rule.
- "Planning (does not publish)" added in en and nl (`l10n/*.json`, rebuilt `.js`); "Intake form" and "Contacts" are not needed: the organization widgets are dropped.
