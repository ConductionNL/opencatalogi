# Proposal: publication-lists-in-a-portal-catalogue

## Why

portaliq's request catalogue (`/portal/api/intake/catalogue`, `PortalCatalogueReader`) lists a portal's published publications grouped by topic, each with the route of the form that starts the request. It reads three fields on the publication: `portal`, `topic` and `route`. The publication schema no longer declares them, so OpenRegister drops them on save, the scope filter on `portal` finds nothing and every portal catalogue is empty. portaliq's `intake-catalogue-and-address-without-sign-in` T3 (a signed-out visitor sees the catalogue's topics) waits on it.

Ruben decided (25 Nov 2026 21:50 CET): the opencatalogi publication schema gains `portal`, `topic` and `route` again for portaliq's intake catalogue.

## What changes

- A register fragment `lib/Settings/register.d/publication-lists-in-a-portal-catalogue.json` declares the three properties on `publication`: `portal` (the portal's slug, facetable), `topic` (the catalogue heading, facetable) and `route` (the in-portal route of the form binding). All optional, plain strings.
- The publication's merged version moves to 0.0.21 (carried, as before, by `woo-x-access-boundary-hardening.json`, the last fragment in name order).
- Titles and descriptions in `l10n/en.json` and `l10n/nl.json`.

Nothing names a procedure: the fields say where a publication is listed, not what it is about.

## Out of scope

- An editor card for the three fields (no board draws one; they are set through the API or a seed).
- Read rules: the fields follow the publication's own rules.
