# Proposal: the federation step can be declined

## Problem
The optional `connect-federation` step is done only when the default national directory is already a known listing. An operator who does not want to federate can never finish it, so the setup wizard reopens on every visit.

## Change
- A `skip-federation` setup action records the choice not to connect (`federation_decided` = `declined`).
- The status report counts that choice as done for `connect-federation` and `sync-all-directories`, as `demo_data_decided` already does for the demo-data step.
- The Zuiddrecht example set records its setup choices (`demo_data_decided`, `default_catalog_scope`, `federation_decided`) through the fragment's `appConfig`, so a signed-in user sees the app and not the wizard.

## Out of scope
The wizard button that posts `skip-federation` is a manifest and library change and is tracked on the story.
