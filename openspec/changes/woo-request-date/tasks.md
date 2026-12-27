# Tasks: woo-request-date

- [x] 1.1 `wooBatch` schema gains the optional `caseReceivedDate`
- [x] 1.2 `WooService::createBatch()` fills it from the stored request's `receivedAt`
- [x] 1.3 `BatchRecords::newBatch()` stores it and `publicationMeta()` writes `wooRequestDate`, left out when empty
- [x] 1.4 Unit tests with and without a received date
