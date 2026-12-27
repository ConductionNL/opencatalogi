# Proposal: woo-request-date

## Why
The woo-transparency spec promises `wooRequestDate` in a publication's WOO metadata, the day the request was received. `BatchRecords::publicationMeta()` wrote the decision date and the request reference but never the request date.

## What changes
- A batch stores the optional `caseReceivedDate`, filled when it is created from the stored Woo request's `receivedAt`.
- `publicationMeta()` writes `wooRequestDate` from it, as a date. When the request is not known the field is left out.

## Impact
`wooBatch` gains one optional property. Batches without a stored request behave as before. Story: opencatalogi#3986.
