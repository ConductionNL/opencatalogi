---
status: done
---

# Capability: opencatalogi-store-migration

## Purpose

Keep the opencatalogi `useObjectStore` on the canonical `createObjectStore` factory from `@conduction/nextcloud-vue`, behind a stable public API, so that the views call one store and never the library's store directly.

> @e2e exclude Whole-spec Pinia store capability: every scenario asserts store internals (inner Pinia id, CRUD delegation, the shape of the collection and pagination answers, the plugin set, the public methods, the catalogue endpoint) with no user-facing surface of its own. Each scenario names the Jest test that proves it. The user-visible flows the store serves (list, create, copy, lock) are covered as real-UI tests under dashboard, catalogs and publications.

## Requirements

### Requirement: Outer store wraps the canonical lib store (REQ-OSM-1)
The opencatalogi `useObjectStore` (Pinia id `'object'`) **MUST** delegate its CRUD operations to an inner store created via `@conduction/nextcloud-vue`'s `createObjectStore`. The inner store **MUST** use a distinct Pinia id so both stores can coexist on the same Pinia instance.

#### Scenario: Inner store id is distinct
<!-- @e2e exclude covered by src/store/modules/object.storeShape.spec.js "wraps an inner store with its own Pinia id, so both can share one Pinia"; seen failing with the inner id changed -->
- **GIVEN** the outer Pinia store named `'object'`
- **WHEN** the inner lib store is instantiated
- **THEN** its Pinia id **MUST** be `'opencatalogi-objects-inner'`

#### Scenario: CRUD delegation
<!-- @e2e exclude covered by src/store/modules/object.spec.js "mirrors results, pagination and facets into the inner store" (a fetched collection reaches the inner store and the outer answer keeps its shape) and "fetches single object successfully" -->
- **GIVEN** a registered object type
- **WHEN** `fetchCollection` or `fetchObject` is called on the outer store
- **THEN** the call **MUST** be forwarded to the inner store
- **AND** the result **MUST** be reshaped to match the public API (especially `getCollection(type)` returning `{ results: [...] }`)

### Requirement: Plugin set (REQ-OSM-2)
The inner store **MUST** be constructed with the following plugins from the lib, in this order:
1. `filesPlugin`
2. `auditTrailsPlugin`
3. `relationsPlugin`
4. `lifecyclePlugin`
5. `selectionPlugin`
6. `liveUpdatesPlugin`

#### Scenario: All 6 plugins are mounted
<!-- @e2e exclude covered by src/store/modules/object.storeShape.spec.js "builds the inner store with the six library plugins, in order"; seen failing with the selection plugin removed -->
- **GIVEN** the inner store factory call
- **WHEN** the `plugins:` array is inspected
- **THEN** it **MUST** hold exactly these six plugins, in this order

### Requirement: Public API preservation (REQ-OSM-3)
The outer store **MUST** keep the public methods, getters and state shapes the views call, so that a view never needs to know about the inner store. The publish and depublish actions (`publishObject`, `depublishObject`, `massPublishObjects`, `massDepublishObjects`) are not part of it: OpenRegister retired them, and the dialogs write the publication dates themselves.

#### Scenario: getCollection shape preserved
<!-- @e2e exclude covered by src/store/modules/object.storeShape.spec.js "answers an unfetched collection as an object with a results array, not a bare array" and src/store/modules/object.spec.js "fetches collection successfully" -->
- **GIVEN** any registered type
- **WHEN** `objectStore.getCollection(type)` is read
- **THEN** the return **MUST** be `{ results: Array<any> }`, not a bare array

#### Scenario: Pagination shape preserved
<!-- @e2e exclude covered by src/store/modules/object.storeShape.spec.js "answers pagination with the six keys the views read" and src/store/modules/object.spec.js "derives pagination with legacy defaults" -->
- **GIVEN** a fetched collection
- **WHEN** `objectStore.getPagination(type)` is read
- **THEN** the return **MUST** include the keys `total`, `page`, `pages`, `limit`, `next`, `prev`

#### Scenario: All public methods remain callable
<!-- @e2e exclude covered by src/store/modules/object.storeShape.spec.js "keeps every public method the views call" (the 49 methods it lists, from `setActiveObject` to `setState`, are all functions) -->
- **GIVEN** the outer store instance
- **WHEN** a view calls any of its public methods, such as `setActiveObject`, `fetchRelatedData`, `fetchSettings`, `createObject`, `updateObject`, `saveObject`, `deleteObject`, `lockObject`, `unlockObject`, `copyObject`, `loadMore`, `preloadCollections`, `massDeleteObjects`, `publishAttachment`, `registerObjectType`, `fetchCollection` or `setPagination`
- **THEN** the method **MUST** exist and resolve (not throw `is not a function`)

#### Scenario: The retired publish actions are gone
<!-- @e2e exclude covered by src/store/modules/object.actions.spec.js "has no publish or depublish action: OpenRegister retired them, the dialogs write the publication dates" and src/store/modules/object.storeShape.spec.js "no longer has the publish and depublish actions the dialogs replaced" -->
- **GIVEN** the outer store instance
- **WHEN** `publishObject`, `depublishObject`, `massPublishObjects` or `massDepublishObjects` is read
- **THEN** each **MUST** be undefined, so no view can call a publish action the backend no longer has

### Requirement: The catalogue store keeps its public endpoint (REQ-OSM-4)
The catalogue store (`catalog.js`) **MUST** read a catalogue's publications from the catalogue's own public endpoint, `/index.php/apps/opencatalogi/api/{catalogSlug}`, and not through the object store.

#### Scenario: catalog.js calls the same `/api/{catalogSlug}` endpoint
<!-- @e2e exclude covered by src/store/modules/catalog.spec.js "builds the page query from params and pagination" -->
- **GIVEN** the catalog store is constructed
- **WHEN** `fetchPublications` is invoked with a catalogue slug
- **THEN** the URL **MUST** start with `/index.php/apps/opencatalogi/api/{catalogSlug}?`

### Requirement: Lock and unlock keep their object-shaped signature (REQ-OSM-5)
`lockObject` and `unlockObject` keep the signature `(objectItem)` that the views call, though the library's `lifecyclePlugin` expects `(type, id, options)`. The wrapper **MUST** translate between the two shapes.

#### Scenario: lockObject(objectItem) posts to the object's lock endpoint
<!-- @e2e exclude covered by src/store/modules/object.actions.spec.js "locks with a JSON body when a process or duration is given, and keeps the selection" -->
- **GIVEN** an object with `'@self'.register` and `'@self'.schema` and an `id`
- **WHEN** `objectStore.lockObject(objectItem, process, duration)` is called
- **THEN** the wrapper **MUST** read the register and schema from the object and `POST` to `/{register}/{schema}/{id}/lock`
- **AND** the body **MUST** carry the `process` and `duration` that were given

### Requirement: Cross-schema copyObject (REQ-OSM-6)
`copyObject(type, id)` **MUST** create the copy in the register and schema the source object belongs to, not in the type's default.

#### Scenario: copyObject preserves source schema
<!-- @e2e exclude covered by src/store/modules/object.registry.spec.js "copies the title with \"Kopie van\", without the id, to the source register and schema" -->
- **GIVEN** a publication object whose `'@self'.schema` differs from the publication type's default schema
- **WHEN** `objectStore.copyObject('publication', sourceId)` is called
- **THEN** the new object **MUST** be created against `'@self'.register / '@self'.schema` from the source, not the type's default
