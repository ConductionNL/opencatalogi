# integration-leaves Specification

## Purpose
Which OpenRegister integration leaves OpenCatalogi declares and the mail-intake contract for publications. A leaf is declared in the publication register (schema `configuration`, the fragment `lib/Settings/register.d/leaf-integrations.json` per ADR-037) and rendered either by a manifest integration widget or, for mail, by OpenRegister's Mail-sidebar surface. OpenCatalogi ships no leaf provider code. Organization leaves are not OpenCatalogi's: the organization schema is OpenRegister's shared one.

## Requirements

### Requirement: Leaves are declared in the register and the manifest, nowhere else (REQ-001)
Every OpenCatalogi integration leaf MUST consist solely of schema `configuration` keys in the publication register (`linkedTypes`, and for mail `mailObjectTemplate`) plus manifest integration widgets in `src/manifest.json`. OpenCatalogi MUST NOT implement an `IntegrationProvider` and MUST NOT add per-leaf Vue components. Only the `publication` schema MAY carry `linkedTypes` or `mailObjectTemplate`, and the pre-existing integration widgets MUST NOT change.

#### Scenario: The leaf surface is enumerable from two files

- GIVEN the repository at this change's completion,
- WHEN `lib/Settings/` is searched for `linkedTypes`/`mailObjectTemplate` and `src/manifest.json` for `"type": "integration"`,
- THEN the register MUST declare exactly `publication` → `linkedTypes: ["mail", "calendar"]` + `mailObjectTemplate`, and the manifest MUST add exactly the widget `pub-calendar` on PublicationDetail,
- AND no organization leaf (forms, contacts) is declared: the organization schema is OpenRegister's shared one, so such leaves belong to an OpenRegister change (decision 29 Nov 2026, option (c)),
- AND `lib/` MUST contain no `IntegrationProvider` implementation.

> @e2e exclude static repo-shape assertion — verified by the task acceptance-criteria greps and the register-import validation, not a DOM behaviour.

#### Scenario: The register imports with valid leaf declarations

- GIVEN the edited register,
- WHEN it is imported into OpenRegister,
- THEN `Schema::validateLinkedTypesValue()` and `Schema::validateMailObjectTemplateValue()` MUST accept every declared value,
- AND no pre-existing configuration key (`autoPublish`, `implements`, `x-openregister-shareable`) is dropped or changed.

> @e2e exclude backend import validation — covered by OpenRegister's validators; asserted via the JSON round-trip check in Task 1.

### Requirement: A publication created from email is unpublished by construction (REQ-002)
The `publication` schema MUST declare `"mail"` in `configuration.linkedTypes` and a `configuration.mailObjectTemplate` mapping exactly `title`, `summary` and `description`, none of which sets publication state. Creating a publication from an email MUST remain a per-email human action in the NC Mail sidebar; nothing in this capability may create objects from mail automatically.

#### Scenario: An emailed publication request becomes a draft, not a publication

- GIVEN a desk employee viewing a request email in NC Mail,
- WHEN they use the create-publication-from-email button,
- THEN a `publication` object exists with `title` from the subject, `summary` from the preview, and a provenance `description`,
- AND the object has no `publicationDate` and is not readable by the `public` group, not in the sitemap, and not harvested.
- AND this holds by construction: `publication.authorization.read` grants the `public` group access via `{"publicationDate": {"$lte": "$now"}}`, so the date property IS the publication gate, and the object stays a draft until an editor performs the normal publish act.

@e2e tests/e2e/spec-coverage/integration-leaves.spec.ts

#### Scenario: The template cannot smuggle publication state

- GIVEN the `mailObjectTemplate` in the imported register,
- WHEN its key set is inspected,
- THEN it MUST equal exactly `{title, summary, description}`, mapping `title` → `"{{subject}}"`, `summary` → `"{{preview}}"`, and `description` → a provenance string naming `{{senderName}}`, `{{sender}}`, and `{{date}}` followed by `{{preview}}`,
- AND it MUST NOT contain `publicationDate`, `depublicationDate`, `status`, `organization`, `themes`, or any retention property,
- AND adding any date, status, or classification key to the template is a violation of this requirement, not a configuration choice.

> @e2e exclude static template-shape assertion — covered by the Task 1 acceptance criteria; the runtime consequence (draft invisibility) is the previous scenario.

### Requirement: The calendar leaf on publications is planning-only and never the gate (REQ-003)
The `publication` schema MUST declare `"calendar"` in `configuration.linkedTypes`, and PublicationDetail MUST carry one calendar integration widget titled "Planning (does not publish)" that links CalDAV events to a publication for planning. No leaf action may read or write `publicationDate`, `depublicationDate`, or `status`: linking, editing, or deleting an event MUST leave the publication's visibility unchanged.

#### Scenario: An editor plans a publish date without publishing

- GIVEN an unpublished publication,
- WHEN an editor links a "publish Friday" calendar event via the leaf widget,
- THEN the event is shown on PublicationDetail,
- AND the publication remains unpublished when Friday passes (no property changed).

@e2e tests/e2e/spec-coverage/integration-leaves.spec.ts

#### Scenario: Deleting a planning event depublishes nothing

- GIVEN a published publication with a linked planning event,
- WHEN the event is unlinked or deleted,
- THEN `publicationDate` is unchanged and the publication remains publicly readable.

> @e2e exclude negative-coupling assertion — the leaf has no write path to object properties by construction (OpenRegister `CalendarProvider` links VEVENTs only); covered by the Task 2 review criterion and OpenRegister's provider tests.
