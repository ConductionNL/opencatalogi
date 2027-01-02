## MODIFIED Requirements

### Requirement: The WOO batch detail is manifest configuration (WBD-MF-001)
The page `WooBatchDetail` on `/woo/:id` SHALL be declared in `src/manifest.json` as a shared page type with the progress summary, the redaction state, the four-column assessment board, the inventarislijst download and the approval-gated actions, and SHALL NOT be a routed `type: "custom"` page.

#### Scenario: The page is declared, not hand-written
- GIVEN the page `WooBatchDetail` on `/woo/:id`
- WHEN it loads
- THEN the manifest declares it as type:detail with progress summary stats, a four-column assessment board that moves through the assessment PUT, the redaction state, the inventarislijst download and the approval-gated actions, and `WooBatchDetailView` is no longer a routed `type: "custom"` page
- @e2e exclude The page structure is manifest configuration that the manifest validation gate checks; a Playwright run on a stack follows in the same story once the converted page is live.

#### Scenario: Every function the page offers stays reachable
- GIVEN any function the page offers today
- WHEN the new page is live
- THEN it is still reachable from the page, with the same rights check
- @e2e exclude The functions are the existing endpoints behind the same checks; the converted page is verified on a stack in the same story.

#### Scenario: A batch that does not exist or may not be seen
- GIVEN a record id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared not-found state renders
- @e2e exclude The not-found state is rendered by the shared detail page, which has its own tests in nextcloud-vue.
