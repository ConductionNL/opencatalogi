## ADDED Requirements

### Requirement: Declining the national directory completes the federation step

The setup status MUST report `connect-federation` and `sync-all-directories` as done when the operator chose not to connect, recorded by the `skip-federation` action. The action MUST NOT pull from or announce to the directory.

#### Scenario: An operator who chose not to connect finishes the step

- GIVEN the optional setup step `connect-federation` and an operator who chose not to connect
- WHEN the setup status is read
- THEN that step reports done and the wizard does not open on its own
- @e2e exclude the wizard opening is CnAppRoot behaviour tested in nextcloud-vue; the status document is covered by tests/Unit/Controller/SetupControllerTest.php

#### Scenario: The Zuiddrecht set records the setup choices

- GIVEN the zuiddrecht example set
- WHEN it is installed
- THEN the fragment records `demo_data_decided`, `default_catalog_scope` and that it does not connect
- AND the app opens without the 7-step setup wizard
- @e2e exclude the install runs in OpenRegister's example-set loader; the fragment shape is validated by ExampleSetFragmentShape
