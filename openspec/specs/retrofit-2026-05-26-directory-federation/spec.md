---
status: done
---

# retrofit-2026-05-26-directory-federation Specification

## Purpose
Provides the directory federation side bar for managing and synchronizing publication types across federated sources. Lets users create, copy, delete, and toggle the enablement of publication types, synchronize the directory and individual types with their source, and view listings through add-directory and view-directory modals with formatted dates and action labels.

## Requirements
### Requirement: Publication-type management (REQ-DIR-001)
The directory side bar MUST allow creating, copying, and deleting publication types, MUST toggle a publication type's enablement, MUST resolve a publication type's id, and MUST reflect the set of checked/switched publication types.

#### Scenario: Publication type toggled
<!-- @e2e exclude covered by src/sidebars/directory/DirectorySideBarSwitches.spec.js 'copies a publication type whose switch turned on' and 'deletes a publication type whose switch turned off while types are loaded' (a switch change copies or removes the publication type; mutation-checked by inverting the copy condition) (jest) -->
- **GIVEN** a listed publication type
- **WHEN** its enablement toggle is changed
- **THEN** the publication type's enabled state MUST be updated

### Requirement: Directory synchronization (REQ-DIR-002)
The directory side bar MUST synchronize the directory and individual publication types with their source, and MUST resolve the active listing item and open external links.

#### Scenario: Directory synchronized
@e2e exclude synchronisation pulls listings from a remote OpenCatalogi installation (an external system); the test stack has no second installation to sync from.
- **GIVEN** the directory side bar
- **WHEN** the synchronize-directory action runs
- **THEN** the directory listings MUST be refreshed from their source

### Requirement: Directory listing modals (REQ-DIR-003)
The add-directory and view-directory modals MUST display a listing (with formatted dates and action labels) and MUST close on completion.

#### Scenario: Listing displayed
<!-- @e2e exclude covered in part by src/modals/directory/ViewDirectoryModal.spec.js 'shows every section of a full listing' and 'falls back to the title and shows a plain organization' (the listing's name, summary, description, organization, publication types and metadata; jest); the modal shows no dates at all, so the 'formatted dates' clause does not hold and has no test -->
- **GIVEN** a listing passed to the view-directory modal
- **WHEN** the modal renders
- **THEN** the listing's fields MUST be displayed with formatted dates

### Requirement: Add a directory by its address (REQ-DIR-004)

An administrator MUST be able to add another organisation's directory by its
address from the directory page. Adding MUST synchronise the directory at once
and pull in its catalogues as listings.

#### Scenario: a new directory brings its catalogues
@e2e exclude needs a remote OpenCatalogi installation that offers catalogues (an external system); the test stack has no second installation.

- **GIVEN** a remote installation that offers two catalogues
- **WHEN** an administrator adds its directory address
- **THEN** two listings from that installation MUST appear on the directory page

### Requirement: Scheduled and on-demand synchronisation (REQ-DIR-005)

A background job MUST synchronise every known directory on the interval set in
the admin settings. The admin settings MUST also offer a button that
synchronises all directories now.

#### Scenario: sync now refreshes the listings
@e2e exclude needs a remote directory that changed since the last sync (an external system); the test stack has no second installation.

- **GIVEN** a remote directory that added a catalogue since the last sync
- **WHEN** an administrator chooses to synchronise directories now
- **THEN** the new catalogue MUST appear as a listing

### Requirement: Edit or remove a listing (REQ-DIR-006)

An administrator MUST be able to edit a listing, including its integration
level (search, sync or none), and remove it. Only listings with integration
level "search" MUST take part in federated search.

#### Scenario: a listing leaves federated search
@e2e exclude the THEN is that the server stops sending federated search requests to a remote listing, an outbound call not observable in the page.

- **GIVEN** a listing with integration level "search"
- **WHEN** an administrator sets it to "none"
- **THEN** federated search MUST no longer query that listing
