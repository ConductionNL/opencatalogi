# published-service-and-case-type-catalogue Specification

## Purpose
OpenCatalogi publishes a public catalogue of the services a resident or a company can request, each entry with its cost, its duration and a binding to the form that starts it, and publishes case types with links to their form and their API description. Case types can be imported from an external catalogue through integriq's gateway and resynchronised, with the difference shown and locally changed properties flagged before anything is applied. The citizen-facing rendering belongs to portaliq.

## Requirements

### Requirement: A public catalogue lists everything that can be requested (REQ-PSC-101)

The app MUST publish a catalogue of the services a resident or a company
can request. Each entry MUST name what the requester gets, what it costs
and how long it takes, and MUST carry a form binding of case type,
audience and form name. The catalogue MUST be readable without an account
and MUST be searchable through the existing search surface. An entry whose
form cannot be resolved MUST be shown as unavailable rather than hidden.

Evidence: three driven passers (glpi, xxllnc-zaken, znuny). Matrix hole,
and number 8 of the sweep's twenty-five loudest.

#### Scenario: A resident finds what they can request

- **GIVEN** a catalogue with published entries
- **WHEN** an anonymous reader opens it
- **THEN** the entries are listed with their cost and their duration.

#### Scenario: An entry carries the form that starts it

- **GIVEN** an entry bound to a case type and an audience
- **WHEN** the entry is read through the API
- **THEN** the binding is in the response for the portal to resolve.

#### Scenario: An entry with no resolvable form is not hidden

- **GIVEN** an entry whose bound form is unpublished
- **WHEN** the catalogue is read
- **THEN** the entry is listed as unavailable
- **AND** the administrator's list names it.
- @e2e exclude covered by tests/Unit/Service/ServiceCatalogueServiceTest.php::testAnUnavailableEntryIsStillListed and tests/Unit/Service/ServiceCatalogueServiceTest.php::testTheAdministratorsListNamesEveryUnavailableEntry (phpunit)

### Requirement: A published case type links to its form and its API description (REQ-PSC-102)

A case type published in the catalogue MUST carry a link to the form that
starts it and a link to the API description of the interface behind it.

Evidence: one driven passer (xxllnc-zaken).

#### Scenario: An integrator finds the interface from the type

- **GIVEN** a published case type
- **WHEN** it is opened
- **THEN** its form and its API description are both linked from it.
- @e2e exclude covered by tests/Unit/Service/CaseTypeCatalogueServiceTest.php::testAPublishedCaseTypeLinksToItsFormAndItsApiDescription (phpunit)

### Requirement: Case types are imported from a published external catalogue and resynchronised (REQ-PSC-103)

The app MUST be able to read an external case type catalogue as a harvest
source and import definitions from it. Every imported definition MUST
record the source, the version and the moment of the import, and MUST show
that date. A resynchronisation MUST show the difference against the source
before anything is applied, and MUST flag a property that was changed
locally. Nothing MUST be applied without that step.

Evidence: one driven passer (dimpact-zac) and one documented (atabix).

#### Scenario: A definition arrives from the national catalogue

- **GIVEN** a registered external catalogue
- **WHEN** an administrator imports a definition
- **THEN** the definition exists locally with its source, version and import date.
- @e2e exclude covered by tests/Unit/Service/CaseTypeCatalogueServiceTest.php::testAnImportRecordsItsSourceVersionAndMoment (phpunit)

#### Scenario: A resync shows what changed before it applies

- **GIVEN** an imported definition the source has since changed
- **WHEN** the administrator resynchronises it
- **THEN** the difference is shown and nothing is applied until it is accepted.
- @e2e exclude covered by tests/Unit/Service/CaseTypeCatalogueServiceTest.php::testNothingIsAppliedWhenNothingIsAccepted (phpunit)

#### Scenario: A locally changed property is flagged

- **GIVEN** an imported definition with a property changed locally
- **WHEN** a resynchronisation would overwrite it
- **THEN** that property is flagged in the difference.
- @e2e exclude covered by tests/Unit/Service/CaseTypeCatalogueServiceTest.php::testTheDiffFlagsAPropertyChangedLocally (phpunit)

### Requirement: An administrator sees which catalogue entries need repair (REQ-PSC-104)

The app MUST list, for an administrator, every catalogue entry that is not
available, with the reason it is unavailable. The list MUST be served on
`GET /api/service-catalogue/unavailable`, MUST refuse non-administrators, and
MUST be shown as the "Needs repair" list on the service catalogue page.

> @e2e exclude The list is a manifest widget over the admin endpoint; the endpoint's filter and refusal are covered by ServiceCatalogueControllerTest.

#### Scenario: a broken entry shows up with its reason

- **GIVEN** a catalogue entry marked unavailable with the reason "form removed"
- **WHEN** an administrator requests the unavailable entries
- **THEN** that entry MUST be listed with the reason "form removed"

#### Scenario: a non-administrator is refused

- **GIVEN** a signed-in user who is not an administrator
- **WHEN** they request the unavailable entries
- **THEN** the request MUST be refused
