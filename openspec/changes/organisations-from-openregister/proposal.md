# Catalogs read their organisation from OpenRegister

## Why

OpenRegister now owns the organisation (openregister `consolidate-organisation-on-or`). Its task 5.2 points the leaf apps at OpenRegister's Organisation API before their own organisation schemas are retired. In opencatalogi the catalog screens still read organisations from the app's own `organization` schema through the object store: the catalog form lists them with `getCollection('organization')`, and the catalog view and the catalog list name one with `getObject('organization', …)`. Once the schema is retired those screens would show no organisation at all.

A catalog stores its organisation's uuid in `organization`. `openregister:organisations:adopt` keeps that uuid, so the stored reference keeps resolving against OpenRegister and no catalog needs rewriting.

## What changes

- A new service `src/services/organisations.js` reads the organisations from `/apps/openregister/api/organisations/search` once per page load, keeps them in a reactive list, and matches a stored reference on the organisation's uuid or id.
- The catalog form offers those organisations by uuid and name, and selects the catalog's own when it is edited.
- The catalog view and the catalog list name the catalog's organisation from that list.
- A failed read leaves the list empty: the screens show no organisation rather than a stale one, and the list keeps saying "Unknown Organization".

## Out of scope

- Retiring opencatalogi's `organization` schema and its organisations page: that follows once every leaf app reads from OpenRegister.
- stackiq's own organisation schema (its own change, per openregister task 5.2).

## Story

ConductionNL/opencatalogi#3887
