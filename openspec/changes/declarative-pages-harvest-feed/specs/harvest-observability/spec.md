## MODIFIED Requirements

### Requirement: Each feed has a page that reads OpenRegister's records and runs (REQ-HOB-002)

The system SHALL offer an admin page per OpenCatalogi harvest source showing its last and next run, its sync records counted per status and tombstoned, the errors per run over its last 20 runs, a paged list of its flow runs with their summaries, and Run now, which SHALL start the source's flow through OpenRegister. OpenCatalogi SHALL NOT store runs, records or logs of its own. The page SHALL be declared in `src/manifest.json` as a `detail` page over the shared widgets, and `HarvestFeedDetailView` SHALL NOT be a routed `type: "custom"` page.

#### Scenario: The feed page is manifest config
- **GIVEN** the page `HarvestFeed` on `/settings/harvest/:sourceId`
- **WHEN** it loads
- **THEN** the manifest declares it as `type: "detail"` with the sync records counted per status, the flow run list and the errors of the last 20 runs, with the run actions in its header, and `HarvestFeedDetailView` is no longer a routed `type: "custom"` page

#### Scenario: Every function of the old page is still reachable
- **GIVEN** any function the page offers today (Run now, Switch on or off, Open the source in OpenRegister, a run's errors)
- **WHEN** the new page is live
- **THEN** it is still reachable from the page, with the same rights check

#### Scenario: A feed that does not exist or may not be seen
- **GIVEN** a record id that does not exist or that the reader may not see
- **WHEN** the page loads
- **THEN** the shared not-found state renders
