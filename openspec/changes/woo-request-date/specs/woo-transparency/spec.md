## MODIFIED Requirements

### Requirement: Publication includes WOO-specific metadata
A published batch MUST record `wooRequestDate`, the day its Woo request was received, next to `wooDecisionDate` and `wooRequestReference`. The date comes from the batch's `caseReceivedDate`, which is filled from the stored request when the batch is created. A batch without a known received date MUST leave `wooRequestDate` out.

#### Scenario: Publication carries the request date
- **GIVEN** a batch created for a case whose stored request was received on 2026-10-01
- **WHEN** the batch is published
- **THEN** its `wooPublication` includes `wooRequestDate` 2026-10-01 next to `wooDecisionDate` and `wooRequestReference`

#### Scenario: Publication without a known request date
- **GIVEN** a batch whose case has no stored request
- **WHEN** the batch is published
- **THEN** its `wooPublication` has no `wooRequestDate`
