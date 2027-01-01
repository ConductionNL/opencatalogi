# Declarative pages: the federated publication

## Why
`FederatedPublicationView` is a hand-written page that reads a publication another instance holds and its attachments, and links to the source's own page. The record read, the three facts and the attachments list fit the shared detail page over the endpoint source, so the page becomes manifest configuration.

## What changes
- The `FederatedPublication` page in `src/manifest.json` is `type: "detail"` over `entitySource: "endpoint"` (`/apps/opencatalogi/api/federation/publications/{id}`), with a facts card (organisation, publication date, source) and a record list of the attachments over `.../attachments` (`responsePath: "results"`), each linked to the source's download URL.
- "Open at the source" becomes a header action with an `href` built from the record. The old view took the catalogue slug from the route query first; a header link only reads the record, so the federation endpoint must answer the source's page address (`@self.sourceUrl`, built as `sourceUrl()` in `src/services/federationResultTarget.js` does today, with the slug from a `catalog` request parameter the page forwards) or the link changes when the record names no catalogue.
- The custom `FederatedPublicationView`, its spec and the registry entry are removed once the page shows the same things.
- `@conduction/nextcloud-vue` is bumped to a build carrying the endpoint detail page and the header link from record fields (nextcloud-vue#3766, #3903 merged as #3912).
