---
status: proposed
---

# Woo compliance

## ADDED Requirements

### Requirement: A publication may carry its statutory Woo deadline (REQ-WDF-001)

The `publication` schema SHALL define an optional `wooDeadline` property of type string with format
`date-time`, with a title and a description. A publication without a `wooDeadline` SHALL stay valid.
The property is data for the annual Woo report, which counts a publication as on time, late, not yet
due or overdue against it.

#### Scenario: A publication records its Woo deadline
<!-- @e2e exclude Schema configuration; proven by PublicationWooDeadlineFieldTest. -->

- **GIVEN** the opencatalogi publication schema
- **WHEN** a publication is created or edited
- **THEN** it accepts an optional date-time `wooDeadline`, with a title and a description
- **AND** a publication without one stays valid

#### Scenario: The schema version moves
<!-- @e2e exclude Register configuration; proven by PublicationWooDeadlineFieldTest. -->

- **GIVEN** the publication register configuration
- **WHEN** the property is added
- **THEN** the register and the publication schema versions are higher than on main
