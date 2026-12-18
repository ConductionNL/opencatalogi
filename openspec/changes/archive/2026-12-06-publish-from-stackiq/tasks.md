# publish-from-stackiq tasks

## 1. Catalogue

- [x] 1.1 `lib/Settings/register.d/publish-from-stackiq.json` seeds `applicatielandschap` by slug, unpublished.
- [x] 1.2 The backfill publishes it once its scope resolves completely.

## 2. Scope resolution

- [x] 2.1 `CatalogScopeSlugResolver::resolveScope()` and `schemaSlugMap()`: schema slugs resolve inside the catalogue's registers; pending list.
- [x] 2.2 `SettingsService::backfillCatalogScopes()` uses it, reads catalogues past RBAC and writes `catalog_scope_pending`.
- [x] 2.3 `CatalogiService::computeRewrittenRegistersAndSchemas()` uses the scoped map.
- [x] 2.4 `CatalogScopePendingListener` on `RegisterCreatedEvent` and `RegisterUpdatedEvent`, registered in `Application`.

## 3. Tests

- [x] 3.1 `tests/Unit/Service/CatalogScopeSlugResolverTest.php`: scoped resolution, a same-slug schema in another register is not taken, pending list.
- [x] 3.2 `tests/Unit/Service/CatalogiServiceTest.php`: the pre-save rewrite is scoped.
- [x] 3.3 `tests/Unit/Listener/CatalogScopePendingListenerTest.php`: runs only for a pending register.
- [x] 3.4 `tests/Unit/Settings/PublishFromStackiqSeedTest.php`: the seed names stackiq's real slugs, ships unpublished, and names none of the never-public schemas.

## 4. Documentation

- [x] 4.1 Manual page `docs/handleidingen/Applicatielandschap.md`.

## 5. Live on :8096

- [x] 5.1 OpenCatalogi without stackiq: the catalogue exists, unpublished, scope on slugs, anonymous search returns nothing from it.
- [x] 5.2 stackiq enabled after OpenCatalogi: the scope resolves to stackiq's ids without a reimport of OpenCatalogi.
- [x] 5.3 Published stackiq objects appear in OpenCatalogi search and in the anonymous public API; unpublished ones do not.
- [x] 5.4 With stackiq's property rules in place, excluded fields are absent from the anonymous API, search results and facets. Object bodies: done live. Still open: `@self.relations`, `@self.description` and explicit facets (6.3).
  - Live 6 Dec 2026 (helper-stackiq-1): Nextcloud 34.0.6 + PostgreSQL 16, OpenRegister main 4e3de844, stackiq development 13dd3e8a, OpenCatalogi development cb4192e; `applicatielandschap` resolved to register 28 and published by the backfill. As admin, a published `module` (contactPerson, dpiaDocumentRef, verwerkingsregisterRef set) and a published `connection` (longDescription, provider, serviceDeskUrl set); admin reads carry the values in the body, `@self.relations` and `@self.description`. Anonymously, none of the six values appears anywhere in the response of: OpenRegister single object, list, `_search` and explicit `_facets[<ruled prop>][type]=terms` on both schemas; OpenCatalogi `/api/applicatielandschap` list, `_search`, explicit facets and both detail routes; `/api/search` with `_search` and explicit facets. All 200, both probe objects listed. `@self.relations` keeps only `moduleA`/`moduleB`, `@self.description` no longer copies `longDescription`, an explicit facet on a ruled property is omitted while `dataExchangeDirection` is still faceted. Positive control: the same facet call as admin returns all six values.
- [x] 5.5 `catalogContract`, `contactPerson` and `aiSystem` objects never appear anonymously.

## 6. Waiting on others

- [x] 6.1 stackiq ships the property-level read rules listed in `design.md` (lane sq).
  - Shipped in stackiq `lib/Settings/register.d/publication-field-rules.json` (development): `authorization.read: ["authenticated"]` on module contactPerson, usages, dpiaDocumentRef, verwerkingsregisterRef (plus the external* keys), suite and catalogService contactPerson, the 14 connection fields of the table and the usage owner, date, service desk and assessment fields; seen on the imported schemas live (module 0.3.16, connection 0.3.9, usage 1.6.6).
- [x] 6.2 stackiq adds `usage.publicationDate` and the public read rule on it (lane sq, `sharing-itsm-exchange`).
  - Shipped in stackiq development: `usage.publicationDate` in `register.d/sharing-itsm-exchange.json`, the read rule `{group: public, match: {publicationDate: {$lte: $now}}, crossOrganisation: true}` in `register.d/publication-field-rules.json`; both present on the imported usage schema live.
- [x] 6.3 OpenRegister strips property-ruled values from `@self.relations`, from the `objectDescriptionField` metadata and from explicitly requested facets (coordinator, see design.md).
  - Shipped in OpenRegister main as change `property-read-rules-hold-on-every-route` (archived 2026-10-05): `RenderObject::withholdEntityCopies()`/`withholdRowCopies()` and `MagicFacetHandler` asking `callerMayFacet()` for explicit facets (single table and union). Seen live under 5.4. Note: an anonymous `@self.description` whose source is withheld now falls back to the object's internal id (`ObjectEntity::jsonSerialize`, `description ?? id`), which is not a ruled value.
