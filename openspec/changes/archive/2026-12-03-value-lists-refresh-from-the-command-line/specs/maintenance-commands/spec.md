# Maintenance commands (delta)

## ADDED Requirements

### Requirement: The value lists are refreshed from the command line (REQ-IMC-004)

`occ opencatalogi:value-lists:refresh` SHALL run the same refresh as the daily value-list job, SHALL print one line per list with how many members it created, updated and deprecated or why it was not refreshed, SHALL print the results as JSON with `--output=json`, and SHALL exit 1 when a list was not refreshed.

#### Scenario: A setup script writes Woo publications on a fresh install

- **GIVEN** a fresh install on which the daily value-list job has not run yet
- **WHEN** the script runs `occ opencatalogi:value-lists:refresh` and then installs an example set with Woo publications
- **THEN** the publications are written with their Woo category and document action
