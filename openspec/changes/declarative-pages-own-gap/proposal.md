# Pages with a one-off widget gap are manifest config

## Why

Ruben decided on 29 Dec 2026 that every page in every Conduction app becomes manifest config over shared nextcloud-vue widgets. Two OpenCatalogi pages were still hand-written views because the library lacked one piece each: `/search` (`FederationSearch`) and the redaction page (`WooRedactionView`). Story: ConductionNL/opencatalogi#4124.

## What changes

- `/search` becomes a manifest `type: "search"` page with one source: the federation endpoint `/api/federation/publications`. It opens with the first results, pages 20 at a time, shows a result's source, and opens a local result on PublicationDetail and a federated one on FederatedPublication. This uses the endpoint sources added to nextcloud-vue in ConductionNL/nextcloud-vue#3844. `FederationSearch.vue` and its spec are deleted.
- The redaction page (`WooRedaction`) follows in the same change once its nextcloud-vue piece exists.

## Impact

`src/manifest.json`, `src/registry.js`, the deleted view, the l10n check (it now reads a search page's state labels), and the catalogue. Needs a nextcloud-vue release that contains #3844.
