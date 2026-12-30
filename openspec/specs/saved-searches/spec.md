# saved-searches Specification

## Purpose
A signed-in resident saves a search on the portal with a frequency and hears about new publications that match it. Matching only ever returns publications the resident could have found themselves, new since the last run, and the notice reaches the resident through portaliq as a message that links to the publication page of the site. A failed run sends late, never not at all.

## Requirements

### Requirement: A signed-in resident saves a search with a frequency (REQ-SSA-001)

Implements hydra `woo-citizen-journey` design C2, journey steps J6.1 and J6.2.

The `saveSearch` action SHALL create a `savedSearch` with the resident's `subjectRef` as `owner`, the given `title` and `query`, `frequency` one of `immediate`, `daily` or `weekly` (default `daily`) and `active: true`. A query that is not the contract shape, or an unknown frequency, SHALL answer 422. The resident SHALL be able to change the title and frequency, pause and delete their own saved searches. A saved search of another subject SHALL answer 404.

#### Scenario: Save a search from the search block

- **GIVEN** a signed-in resident who searched for "windpark" in information category infocat014
- **WHEN** they save it as "Windpark" without a frequency
- **THEN** a saved search "Windpark" owned by them exists with `frequency: daily` and `active: true`
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchServiceTest.php::testSavingWithoutAFrequencyMakesADailyActiveSearchOwnedByTheResident (phpunit)

#### Scenario: Pause in one click

- **GIVEN** a notice about a saved search
- **WHEN** the resident opens it and chooses pause
- **THEN** the saved search has `active: false` and the next run skips it
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testSaveAndPauseASearch and tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testDailyAndWeeklyWaitForTheirMoment (phpunit)

### Requirement: Matching finds only publications the resident could have found, new since the last run (REQ-SSA-002)

Implements hydra `woo-citizen-journey`: A saved search MUST notify only about publications the resident could have found.

The job SHALL run each due saved search through the anonymous public search path of `GET /api/search`. A match SHALL be a `publication` that is public at the moment of the run and whose `publicationDate` lies after `lastRunAt` and at or before the moment of the run. A saved search without `lastRunAt` SHALL be baselined without a notice.

#### Scenario: A publication that is not public yet

- **GIVEN** a matching publication whose publication date lies in the future
- **WHEN** the job runs
- **THEN** it is not in any notice until the day it becomes public
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testAPublicationThatIsNotPublicYetOrOutsideTheWindowIsNotInAnyNotice (phpunit)

#### Scenario: A new saved search

- **GIVEN** a saved search created a minute ago, with ten older matching publications
- **WHEN** the job runs
- **THEN** no notice is sent and `lastRunAt` is set
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testANewSavedSearchIsBaselinedWithoutANotice (phpunit)

### Requirement: The frequency decides when and how the resident hears (REQ-SSA-003)

Implements hydra `woo-citizen-journey`: A saved search MUST notify only about publications the resident could have found (the frequency half).

The job SHALL run every 15 minutes. `immediate` searches SHALL be handled every run with one notice per match. `daily` searches SHALL be handled once a day after 07:00, and `weekly` searches on Monday after 07:00, each with one notice listing at most 20 publications and the total count. A paused search SHALL be skipped.

#### Scenario: A daily digest

- **GIVEN** a daily saved search and three new matching publications since yesterday
- **WHEN** the job runs after 07:00
- **THEN** the saved search is saved once with the three publications in `lastMatches` and a new `lastNotifiedAt`
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testADailyDigestListsTheNewPublicationsOnce (phpunit)

#### Scenario: Immediately

- **GIVEN** an immediate saved search and two new matches
- **WHEN** the job runs
- **THEN** `lastNotifiedAt` changes twice, once per publication
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testImmediateSendsOneNoticePerPublication (phpunit)

### Requirement: The notice reaches the resident through portaliq, and a crash sends late, not never (REQ-SSA-004)

Implements hydra `woo-citizen-journey`: Every answer, decision and alert MUST reach the resident through portaliq's notice path.

For each notice opencatalogi SHALL write a `portalMessage` into portaliq's register for the search's owner, with the rule key `opencatalogi.savedSearch.matched` and a `recordLink` to the saved search in `mySavedSearches`. The subject SHALL name the search, and the publication when the notice holds one. The subject and body SHALL be in Dutch only. The body SHALL list each publication with its link, and say how many more there are past twenty. opencatalogi's manifest SHALL declare the rule key as a plain key, and SHALL NOT declare a change rule on the saved search, so saving the search's own bookkeeping never sends a notice. `lastRunAt` SHALL move to the end of the window only in the save after the last message, or alone when nothing matched. When portaliq is not installed the job SHALL do nothing and SHALL NOT fail.

#### Scenario: One message per new publication for an immediate search

- **GIVEN** an immediate saved search "Windpark" of subject `subject-1` and two new matching publications
- **WHEN** the job runs
- **THEN** two messages are written for `subject-1`, each with rule key `opencatalogi.savedSearch.matched`
- **AND** the first has subject `Nieuwe publicatie voor uw zoekopdracht "Windpark": Publicatie p1` and a link to the saved search
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testImmediateWritesOneMatchMessagePerPublication (phpunit)

#### Scenario: A digest is one message

- **GIVEN** a weekly saved search with 25 new matches
- **WHEN** the job runs on Monday after 07:00
- **THEN** one message is written with subject `25 nieuwe publicaties voor uw zoekopdracht "Windpark"`, twenty publication lines and the line `En nog 5. Zoek opnieuw om ze allemaal te zien.`
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testADigestIsOneMessageWithAtMostTwentyPublications (phpunit)

#### Scenario: The message cannot be written

- **GIVEN** an immediate saved search with a new match
- **WHEN** writing the message throws
- **THEN** the saved search is not saved, `lastRunAt` is unchanged, and the next run writes the message
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testLastRunAtMovesOnlyAfterTheMessageWasWritten (phpunit)

#### Scenario: The save of a notice fails

- **GIVEN** a daily saved search with matches
- **WHEN** saving the notice throws
- **THEN** `lastRunAt` is unchanged and the next run finds the same matches
- @e2e exclude covered by tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testAFailedNoticeLeavesLastRunAtSoTheNextRunFindsTheSameMatches (phpunit)

#### Scenario: The manifest declares the rule key, not a change rule

- **GIVEN** a subject with audience `citizen`
- **WHEN** portaliq asks for opencatalogi's contribution
- **THEN** its notifications are exactly `["opencatalogi.savedSearch.matched"]`
- @e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testTheSavedSearchNoticeIsADeclaredRuleKeyNotAChangeRule (phpunit)

### Requirement: A notice links to the publication page of the site
The public link to a publication, in a saved-search notice, in a resident's dossier and on a shared dossier, MUST be
the publication page of portaliq's site, `/index.php/apps/portaliq/site?route=/publicatie/<id>`, made absolute with
`IURLGenerator::getAbsoluteURL()`, whenever portaliq is installed. An admin's `publication_url_template` MUST win.
Without portaliq the link MUST be opencatalogi's public publication API.

#### Scenario: A match notice
- **GIVEN** a resident with a saved search and portaliq installed
- **WHEN** a new publication matches and the notice is written
- **THEN** its body MUST link to the publication page of the site, not to the API
- @e2e exclude covered by tests/Unit/Service/Portal/PublicationLinkerTest.php::testTheLinkOpensThePublicationPageOfTheSite and tests/Unit/Service/Portal/SavedSearchMatcherTest.php::testImmediateWritesOneMatchMessagePerPublication (phpunit)

### Requirement: The frequency reads in words
The saved-search frequency MUST read "Direct", "Dagelijks" or "Wekelijks" in the list, on the card and in the form,
never `immediate`, `daily` or `weekly`.

#### Scenario: A daily search
- **GIVEN** a saved search with frequency `daily`
- **WHEN** the resident opens "Mijn zoekopdrachten"
- **THEN** it MUST read "Dagelijks"
- @e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testTheFrequencyReadsInWords, which asserts the words in the list column labels and the form options of the manifest (phpunit)

### Requirement: The portal pages name their group and say their name once
"Mijn dossiers" and "Mijn zoekopdrachten" MUST declare `group: "Openbare informatie"`, and their intro text MUST NOT
repeat the page name as a heading.

#### Scenario: The resident menu
- **GIVEN** a signed-in resident
- **WHEN** the site builds the menu
- **THEN** both pages MUST sit under "Openbare informatie"
- @e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testThePagesShareAGroupAndSayTheirNameOnce (phpunit)
