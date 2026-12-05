<?php

/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

// Every unversioned API route is also served under /api/v1/; see ApiPathAliases.
return \OCA\OpenCatalogi\Middleware\Support\ApiPathAliases::withVersionedAliases([
	'routes' => [
		/**
		 * Here we have the private endpoints, the part of the API that is used by the backend and not publicly accessible
		 */
		// Dashboard SPA page — served by OpenRegister's AppHost GenericDashboardController
		// (aliased at OCA\OpenCatalogi\AppHost\Controller\GenericDashboardController in
		// Application::register, mirroring the Health/Metrics adoption precedent). The
		// controller portion must be the fully-qualified leaf class name minus the
		// `Controller` suffix: RouteParser::buildControllerName() only appends `Controller`,
		// and App::main() resolves the result through the leaf DI container, which can only
		// reach names under the `OCA\OpenCatalogi\` namespace. A short `AppHost\Controller\…`
		// name resolves to a string outside that namespace and fails with the misleading
		// "App controller is not enabled". URL + auth posture unchanged.
		['name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericDashboard#page', 'url' => '/', 'verb' => 'GET'],

		// Dashboard widgets: unpublished publications and documents the user can read.
		['name' => 'unpublishedOverview#unpublished', 'url' => '/api/dashboard/unpublished', 'verb' => 'GET'],

		// Marketplace (ADR-080, ADR-114 Decision 4), served by OpenRegister's store
		// controller (aliased in Application::register). Before the /api/{catalogSlug}
		// routes: the store path otherwise reaches the catalog route as catalog "store".
		['name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericStore#search', 'url' => '/api/store/items', 'verb' => 'GET'],
		[
			'name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericStore#install',
			'url' => '/api/store/items/{slug}/install',
			'verb' => 'POST',
			'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]'],
		],

		// Catalogi
		['name' => 'catalogi#index', 'url' => '/api/catalogi', 'verb' => 'GET'], // Public endpoint for getting all catalogs
		['name' => 'catalogi#show', 'url' => '/api/catalogi/{id}', 'verb' => 'GET'],
		// Catalogi sitemap
		// Changed-since read of a catalogue (oai-pmh-endpoint, OAI-006/OAI-007). Before the /api/{catalogSlug}/{id} wildcard.
		['name' => 'changes#changes', 'url' => '/api/{catalogSlug}/changes', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'sitemap#index', 'url' => '/api/{catalogSlug}/sitemaps/{categoryCode}', 'verb' => 'GET'],
		['name' => 'sitemap#sitemap', 'url' => '/api/{catalogSlug}/sitemaps/{categoryCode}/publications', 'verb' => 'GET'],
		// DIWOO output validation (admin-only — auditable via AuthorizedAdminSetting)
		['name' => 'sitemap#diwooReport', 'url' => '/api/{catalogSlug}/sitemaps/{categoryCode}/validate', 'verb' => 'GET'],
		// DCAT-AP-NL feed validation (admin-only — auditable via AuthorizedAdminSetting)
		['name' => 'dcat#validate', 'url' => '/api/catalogs/{catalogSlug}/dcat/validate', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'dcat#donlReport', 'url' => '/api/catalogs/{catalogSlug}/dcat/donl-validate', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// OOAPI 5.0 feed validation (admin-only — auditable via AuthorizedAdminSetting)
		['name' => 'ooapi#validate', 'url' => '/api/catalogs/{catalogSlug}/ooapi/validate', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'feedConsumer#index', 'url' => '/api/catalogs/{catalogSlug}/consumers', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'feedConsumer#create', 'url' => '/api/catalogs/{catalogSlug}/consumers', 'verb' => 'POST', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'feedConsumer#generateKey', 'url' => '/api/catalogs/{catalogSlug}/consumers/{id}/keys', 'verb' => 'POST', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'feedConsumer#revokeKey', 'url' => '/api/catalogs/{catalogSlug}/consumers/{id}/keys/{keyId}/revoke', 'verb' => 'POST', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'feedConsumer#disable', 'url' => '/api/catalogs/{catalogSlug}/consumers/{id}/disable', 'verb' => 'POST', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'feedConsumer#signedInReaders', 'url' => '/api/catalogs/{catalogSlug}/consumers/{id}/signed-in-readers', 'verb' => 'PUT', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// Robots
		['name' => 'robots#index', 'url' => '/api/robots.txt', 'verb' => 'GET'],
		// Global Configuration
		['name' => 'settings#index', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'settings#create', 'url' => '/api/settings', 'verb' => 'POST'],
		// Canonical AppHost write verb (OpenRegister\AppHost\Routes): PUT is the canonical
		// settings write and the POST above is the legacy alias. Measured 2026-08-08: without
		// this entry PUT /api/settings returned 405 (no route for the verb).
		['name' => 'settings#update', 'url' => '/api/settings', 'verb' => 'PUT'],
		['name' => 'settings#load', 'url' => '/api/settings/load', 'verb' => 'GET'],
		// Generic per-user preferences (used by shared nextcloud-vue widgets, e.g. CnSupportDialog) —
		// served by OpenRegister's AppHost GenericPreferencesController (aliased in Application::register).
		['name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericPreferences#getPreference', 'url' => '/api/preferences/{key}', 'verb' => 'GET'],
		['name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericPreferences#setPreference', 'url' => '/api/preferences/{key}', 'verb' => 'PUT'],
		['name' => 'settings#getPublishingOptions', 'url' => '/api/settings/publishing', 'verb' => 'GET'],
		['name' => 'settings#updatePublishingOptions', 'url' => '/api/settings/publishing', 'verb' => 'POST'],
		['name' => 'settings#getSyncOptions', 'url' => '/api/settings/sync', 'verb' => 'GET'],
		['name' => 'settings#updateSyncOptions', 'url' => '/api/settings/sync', 'verb' => 'POST'],
		['name' => 'settings#getVersionInfo', 'url' => '/api/settings/version', 'verb' => 'GET'],
		// Instance mode (instance-staging-mode REQ-STG-001): admin only, CSRF enforced on the change.
		['name' => 'instanceMode#getInstanceMode', 'url' => '/api/settings/instance-mode', 'verb' => 'GET'],
		['name' => 'instanceMode#updateInstanceMode', 'url' => '/api/settings/instance-mode', 'verb' => 'POST'],
		['name' => 'settings#manualImport', 'url' => '/api/settings/import', 'verb' => 'POST'],
		// Retention lifecycle (publication-retention-lifecycle)
		['name' => 'retention#queueSummary', 'url' => '/api/retention/queue', 'verb' => 'GET'],
		['name' => 'retention#getDefaults', 'url' => '/api/retention/defaults', 'verb' => 'GET'],
		['name' => 'retention#setDefaults', 'url' => '/api/retention/defaults', 'verb' => 'POST'],
		['name' => 'retention#decide', 'url' => '/api/retention/publications/{id}/decision', 'verb' => 'POST'],
		['name' => 'retention#exportReport', 'url' => '/api/retention/report', 'verb' => 'GET'],
		// WOO transparency (woo-transparency)
		['name' => 'woo#weigeringsgronden', 'url' => '/api/woo/weigeringsgronden', 'verb' => 'GET'],
		['name' => 'woo#categories', 'url' => '/api/woo/categories', 'verb' => 'GET'],
		// The visible categories with the organisation's explanation, public, for a portal filter (woo-value-list-curation, REQ-WVL-003).
		['name' => 'valueListChoices#publicCategories', 'url' => '/api/woo/categories/public', 'verb' => 'GET'],
		// An administrator curates a value list: the list with the organisation's choices, and one choice saved (REQ-WVL-003).
		['name' => 'valueListChoices#index', 'url' => '/api/woo/value-list-choices', 'verb' => 'GET'],
		['name' => 'valueListChoices#update', 'url' => '/api/woo/value-list-choices', 'verb' => 'PUT'],
		['name' => 'valueListChoices#reorder', 'url' => '/api/woo/value-list-choices/order', 'verb' => 'PUT'],
		// The organisation type and the categories proposed for hiding for it, for an administrator (REQ-WVL-004).
		['name' => 'valueListChoices#organisationType', 'url' => '/api/woo/organisation-type', 'verb' => 'GET'],
		['name' => 'valueListChoices#setOrganisationType', 'url' => '/api/woo/organisation-type', 'verb' => 'PUT'],
		// The organisations this installation publishes for, activated out of the TOOI registers (REQ-WVL-005).
		['name' => 'organisationActivation#index', 'url' => '/api/woo/organisations', 'verb' => 'GET'],
		['name' => 'organisationActivation#active', 'url' => '/api/woo/organisations/active', 'verb' => 'GET'],
		// The organisations the publisher and responsible-organisation pickers offer, as OpenRegister organisations (REQ-WVL-005).
		['name' => 'organisationActivation#publishers', 'url' => '/api/woo/organisations/publishers', 'verb' => 'GET'],
		['name' => 'organisationActivation#update', 'url' => '/api/woo/organisations/activation', 'verb' => 'PUT'],
		// The annual report's availability (woo-annual-report, REQ-WAR-002).
		['name' => 'annualReport#availability', 'url' => '/api/reports/annual', 'verb' => 'GET'],
		// Every controlled-list entry, public: declared before `/api/{catalogSlug}`, which would match it.
		['name' => 'valueLists#index', 'url' => '/api/value-lists', 'verb' => 'GET'],
		['name' => 'documentsoorten#index', 'url' => '/api/woo/documentsoorten', 'verb' => 'GET'],
		['name' => 'handlingTypes#index', 'url' => '/api/woo/documenthandelingen', 'verb' => 'GET'],
		['name' => 'dcat#licences', 'url' => '/api/dcat/licences', 'verb' => 'GET'],
		['name' => 'woo#createBatch', 'url' => '/api/woo/batches', 'verb' => 'POST'],
		['name' => 'woo#getBatch', 'url' => '/api/woo/batches/{batchId}', 'verb' => 'GET'],
		['name' => 'woo#updateAssessment', 'url' => '/api/woo/batches/{batchId}/documents/{docId}', 'verb' => 'PUT'],
		['name' => 'woo#verifyRedaction', 'url' => '/api/woo/batches/{batchId}/documents/{docId}/verify-redaction', 'verb' => 'POST'],
		['name' => 'woo#markReadyForReview', 'url' => '/api/woo/batches/{batchId}/ready-for-review', 'verb' => 'POST'],
		['name' => 'woo#inventarislijst', 'url' => '/api/woo/batches/{batchId}/inventarislijst', 'verb' => 'GET'],
		['name' => 'woo#publishBatch', 'url' => '/api/woo/batches/{batchId}/publish', 'verb' => 'POST'],
		// The review of a batch (woo-review-surface): the public view per document, what the
		// reviewer opened, approve and reject, and one document's send-back.
		['name' => 'batchReview#publicPreview', 'url' => '/api/woo/batches/{batchId}/public-preview', 'verb' => 'GET'],
		['name' => 'batchReview#previewSeen', 'url' => '/api/woo/batches/{batchId}/preview-seen', 'verb' => 'POST'],
		['name' => 'batchReview#approve', 'url' => '/api/woo/batches/{batchId}/approve', 'verb' => 'POST'],
		['name' => 'batchReview#reject', 'url' => '/api/woo/batches/{batchId}/reject', 'verb' => 'POST'],
		['name' => 'batchReview#sendBack', 'url' => '/api/woo/assessments/{assessmentId}/send-back', 'verb' => 'POST'],
		// Woo request intake and the statutory term (woo-request-intake). The
		// citizen-facing form is portaliq's; this is the API it calls.
		// terms-report comes BEFORE {requestId} or the wildcard swallows it.
		['name' => 'wooRequest#receive', 'url' => '/api/woo/requests', 'verb' => 'POST'],
		['name' => 'wooRequest#termsReport', 'url' => '/api/woo/requests/terms-report', 'verb' => 'GET'],
		['name' => 'wooRequest#show', 'url' => '/api/woo/requests/{requestId}', 'verb' => 'GET'],
		['name' => 'wooRequest#extend', 'url' => '/api/woo/requests/{requestId}/extend', 'verb' => 'POST'],
		['name' => 'wooRequest#pause', 'url' => '/api/woo/requests/{requestId}/pause', 'verb' => 'POST'],
		['name' => 'wooRequest#resume', 'url' => '/api/woo/requests/{requestId}/resume', 'verb' => 'POST'],
		['name' => 'wooRequest#attachBatch', 'url' => '/api/woo/requests/{requestId}/batch', 'verb' => 'POST'],
		// Woo-index harvester-readiness self-check (woo-index-harvester-readiness)
		['name' => 'wooReadiness#report', 'url' => '/api/woo/readiness', 'verb' => 'GET'],
		['name' => 'wooReadiness#run', 'url' => '/api/woo/readiness/run', 'verb' => 'POST'],
		// Who receives the Woo pipeline incidents, and the open ones (woo-national-output-assurance REQ-WNO-004).
		['name' => 'pipelineIncidents#index', 'url' => '/api/woo/incidents', 'verb' => 'GET'],
		// Where the federation broadcasts stand, from OpenRegister's delivery log (FED-OR-002); admin only.
		['name' => 'federationBroadcasts#index', 'url' => '/api/federation/broadcasts', 'verb' => 'GET'],
		['name' => 'pipelineIncidents#setGroup', 'url' => '/api/woo/incidents/group', 'verb' => 'PUT'],
		// Harvest feeds: OpenRegister sources of type opencatalogi.dcat-jsonld (harvest-feed-intake, REQ-HFI-002). Admin only.
		['name' => 'harvestFeed#index', 'url' => '/api/harvest/feeds', 'verb' => 'GET'],
		['name' => 'harvestFeed#create', 'url' => '/api/harvest/feeds', 'verb' => 'POST'],
		['name' => 'harvestFeed#update', 'url' => '/api/harvest/feeds/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'harvestFeed#destroy', 'url' => '/api/harvest/feeds/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
		// A feed's status: its flow's next firing and latest run (harvest-observability, REQ-HOB-002). Admin only.
		['name' => 'harvestFeed#status', 'url' => '/api/harvest/feeds/{id}/status', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
		// GitHub publiccode harvest (publiccode-github-harvest). Admin only.
		['name' => 'publiccodeHarvest#status', 'url' => '/api/settings/publiccode-harvest', 'verb' => 'GET'],
		['name' => 'publiccodeHarvest#setup', 'url' => '/api/settings/publiccode-harvest/setup', 'verb' => 'POST'],
		['name' => 'publiccodeHarvest#enable', 'url' => '/api/settings/publiccode-harvest/enable', 'verb' => 'POST'],
		['name' => 'publiccodeHarvest#disable', 'url' => '/api/settings/publiccode-harvest/disable', 'verb' => 'POST'],
		['name' => 'publiccodeHarvest#run', 'url' => '/api/settings/publiccode-harvest/run', 'verb' => 'POST'],
		// Council documents harvest (council-documents-from-notubiz-and-ibabs, REQ-CDH-001): admin only.
		['name' => 'councilHarvest#status', 'url' => '/api/settings/council-harvest', 'verb' => 'GET'],
		['name' => 'councilHarvest#setup', 'url' => '/api/settings/council-harvest/setup', 'verb' => 'POST'],
		['name' => 'councilHarvest#enable', 'url' => '/api/settings/council-harvest/enable', 'verb' => 'POST'],
		['name' => 'councilHarvest#disable', 'url' => '/api/settings/council-harvest/disable', 'verb' => 'POST'],
		['name' => 'councilHarvest#publishOnArrival', 'url' => '/api/settings/council-harvest/publish-on-arrival', 'verb' => 'POST'],
		['name' => 'councilHarvest#run', 'url' => '/api/settings/council-harvest/run', 'verb' => 'POST'],
		// Woo-index registration and the root robots.txt rules (woo-index-harvester-connection).
		['name' => 'wooRegistration#show', 'url' => '/api/woo/registration', 'verb' => 'GET'],
		// The publishers group in the admin settings (operations-publish-rights, REQ-OPR-004).
		['name' => 'publishRights#show', 'url' => '/api/settings/publish-rights', 'verb' => 'GET'],
		// The rights table in the admin settings (woo-access-boundary-hardening, REQ-WAB-004); administrators only.
		['name' => 'capabilityRights#index', 'url' => '/api/settings/capability-rights', 'verb' => 'GET'],
		[
			'name' => 'capabilityRights#update', 'url' => '/api/settings/capability-rights/{verb}', 'verb' => 'PUT',
			'requirements' => ['verb' => '[A-Za-z]+'],
		],
		['name' => 'wooRegistration#request', 'url' => '/api/woo/registration', 'verb' => 'POST'],
		['name' => 'wooRegistration#confirm', 'url' => '/api/woo/registration/confirm', 'verb' => 'POST'],
		// The public and community surface: the admin surfaces.
		['name' => 'community#setStatus', 'url' => '/api/status', 'verb' => 'POST'],
		['name' => 'noticeBoard#banners', 'url' => '/api/banners', 'verb' => 'GET'],
		['name' => 'noticeBoard#dismissBanner', 'url' => '/api/banners/dismiss', 'verb' => 'POST'],
		['name' => 'noticeBoard#saveNoticeBoard', 'url' => '/api/notice-boards', 'verb' => 'POST'],
		['name' => 'noticeBoard#saveNotice', 'url' => '/api/notices', 'verb' => 'POST'],
		// Active publication, inspection and the national indexes: the admin surfaces.
		['name' => 'publicationRules#previewRule', 'url' => '/api/publication-rules/preview', 'verb' => 'POST'],
		['name' => 'publicationRules#validateDecision', 'url' => '/api/publication-rules/validate-decision', 'verb' => 'POST'],
		['name' => 'depublication#depublish', 'url' => '/api/publications/depublish', 'verb' => 'POST'],
		['name' => 'depublication#acknowledgeWithdrawal', 'url' => '/api/publications/depublish/acknowledge', 'verb' => 'POST'],
		// Publish now, withdraw with a reason, publish again, withdraw one document
		// (publications-publish-and-withdraw-action, REQ-PPW-001..004).
		// The publication lifecycle (publication-lifecycle-on-or REQ-PLC-001): literal
		// paths, declared before every /api/{catalogSlug}/{id} route so they are not read as an id.
		['name' => 'publicationLifecycle#index', 'url' => '/api/publications/lifecycle', 'verb' => 'GET'],
		// The publications ready to publish, for a calling system to reconcile (REQ-PLC-005).
		['name' => 'readyPublications#index', 'url' => '/api/publications/ready', 'verb' => 'GET'],
		['name' => 'publicationState#visibility', 'url' => '/api/publications/{id}/visibility', 'verb' => 'GET'],
		['name' => 'publicationState#publish', 'url' => '/api/publications/{id}/publish', 'verb' => 'POST'],
		// Lift an embargo with a reason, logged (publication-schedule-guards REQ-PSG-002).
		['name' => 'embargoLift#lift', 'url' => '/api/publications/{id}/lift-embargo', 'verb' => 'POST'],
		// A visitor's error report on a publication (REQ-PDP-005).
		['name' => 'errorReport#create', 'url' => '/api/publications/{id}/error-reports', 'verb' => 'POST'],
		['name' => 'errorReport#preflightedCors', 'url' => '/api/publications/{id}/error-reports', 'verb' => 'OPTIONS'],
		['name' => 'publicationState#withdraw', 'url' => '/api/publications/{id}/withdraw', 'verb' => 'POST'],
		// Permanent delete of a draft that was never released (publication-lifecycle-on-or-draft-purge, REQ-PLC-004).
		['name' => 'draftPurge#destroy', 'url' => '/api/publications/{id}/draft', 'verb' => 'DELETE'],
		// Unlist and list again (publication-lifecycle-on-or REQ-PLC-006): readable by link, off search and feeds.
		['name' => 'publicationState#unlist', 'url' => '/api/publications/{id}/unlist', 'verb' => 'POST'],
		['name' => 'publicationState#relist', 'url' => '/api/publications/{id}/list', 'verb' => 'POST'],
		// Published tables, editor side: list, publish a CSV attachment, edit the dictionary (REQ-ODT-001, REQ-ODT-003).
		['name' => 'publishedTableEdit#index', 'url' => '/api/publications/{id}/tables', 'verb' => 'GET'],
		['name' => 'publishedTableEdit#create', 'url' => '/api/publications/{id}/tables', 'verb' => 'POST'],
		['name' => 'publishedTableEdit#updateDictionary', 'url' => '/api/publications/{id}/tables/{tableId}/dictionary', 'verb' => 'PUT'],
		// Retry a failed table import (data-file-import-failure-alert, REQ-DFA-004).
		['name' => 'publishedTableEdit#retry', 'url' => '/api/publications/{id}/tables/{tableId}/retry', 'verb' => 'POST'],
		// Dataset views, editor side: list, add or change, and remove the views of a published table (REQ-DSV-001).
		['name' => 'datasetViewEdit#index', 'url' => '/api/publications/{id}/tables/{tableId}/views', 'verb' => 'GET'],
		['name' => 'datasetViewEdit#save', 'url' => '/api/publications/{id}/tables/{tableId}/views', 'verb' => 'POST'],
		['name' => 'datasetViewEdit#remove', 'url' => '/api/publications/{id}/tables/{tableId}/views/{viewId}', 'verb' => 'DELETE'],
		['name' => 'publicationState#withdrawFile', 'url' => '/api/publications/{id}/files/{fileId}/withdraw', 'verb' => 'POST', 'requirements' => ['fileId' => '\d+']],
		['name' => 'publicationState#republishFile', 'url' => '/api/publications/{id}/files/{fileId}/republish', 'verb' => 'POST', 'requirements' => ['fileId' => '\d+']],
		// A plain language summary an officer writes, or drafts with a text assistant and accepts
		// (publication-plain-language-and-translation, REQ-PPL-002).
		['name' => 'plainSummary#assistant', 'url' => '/api/plain-summary/assistant', 'verb' => 'GET'],
		['name' => 'plainSummary#draft', 'url' => '/api/publications/{id}/plain-summary-draft', 'verb' => 'POST'],
		['name' => 'plainSummary#poll', 'url' => '/api/publications/{id}/plain-summary-draft/{taskId}', 'verb' => 'GET', 'requirements' => ['taskId' => '\d+']],
		['name' => 'plainSummary#accept', 'url' => '/api/publications/{id}/plain-summary', 'verb' => 'POST'],
		['name' => 'publicationDisclosure#announce', 'url' => '/api/publications/announce', 'verb' => 'POST'],
		// Woo metadata suggestions: list, ask Hermiq, and a person's accept or reject, woo-metadata-suggestions D3 and D4.
		['name' => 'metadataSuggestion#index', 'url' => '/api/publications/{id}/metadata-suggestions', 'verb' => 'GET'],
		['name' => 'metadataSuggestion#create', 'url' => '/api/publications/{id}/metadata-suggestions', 'verb' => 'POST'],
		['name' => 'metadataSuggestion#accept', 'url' => '/api/metadata-suggestions/{id}/accept', 'verb' => 'POST'],
		['name' => 'metadataSuggestion#reject', 'url' => '/api/metadata-suggestions/{id}/reject', 'verb' => 'POST'],
		// Whether search can read each attachment, and a new reading on request (scanned-attachments-become-searchable D4).
		['name' => 'attachmentReading#index', 'url' => '/api/publications/{id}/attachment-readings', 'verb' => 'GET'],
		[
			'name' => 'attachmentReading#readAgain',
			'url' => '/api/publications/{id}/attachment-readings/{fileId}/read-again',
			'verb' => 'POST',
			'requirements' => ['fileId' => '\d+'],
		],
		['name' => 'publicationDisclosure#publishedCollections', 'url' => '/api/published-collections', 'verb' => 'GET'],
		['name' => 'publicationDisclosure#savePublishedCollections', 'url' => '/api/published-collections', 'verb' => 'POST'],
		['name' => 'inspection#open', 'url' => '/api/inspections', 'verb' => 'POST'],
		['name' => 'commentPeriod#open', 'url' => '/api/comment-periods', 'verb' => 'POST'],
		// What must still be published, read from every registered source (woo-obligation-overview).
		['name' => 'obligation#index', 'url' => '/api/obligations', 'verb' => 'GET'],
		// Published service and case type catalogue: the admin surfaces.
		['name' => 'serviceCatalogue#unavailableEntries', 'url' => '/api/service-catalogue/unavailable', 'verb' => 'GET'],
		['name' => 'serviceCatalogue#importCaseType', 'url' => '/api/case-types/import', 'verb' => 'POST'],
		['name' => 'serviceCatalogue#previewResync', 'url' => '/api/case-types/{id}/resync', 'verb' => 'GET'],
		['name' => 'serviceCatalogue#applyResync', 'url' => '/api/case-types/{id}/resync', 'verb' => 'POST'],
		/**
		 * CORS preflight OPTIONS routes for public endpoints
		 */
		
		// DCAT-AP-NL CORS (public harvest endpoints)
		['name' => 'dcat#preflightedCors', 'postfix' => '-dcat', 'url' => '/api/dcat', 'verb' => 'OPTIONS'],
		['name' => 'dcat#preflightedCors', 'postfix' => '-catalogs-catalogslug-dcat', 'url' => '/api/catalogs/{catalogSlug}/dcat', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// OOAPI 5.0 CORS (consumer-credential authenticated endpoints — OOAPI-001/COR-001)
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-organizations', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/organizations', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-organizations-id', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/organizations/{id}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-programs', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/programs', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-programs-id', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/programs/{id}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-courses', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/courses', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-courses-id', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/courses/{id}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-courses-courseid-offerings', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/courses/{courseId}/offerings', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#preflightedCors', 'postfix' => '-catalogs-catalogslug-ooapi-v5-offerings-id', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/offerings/{id}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// Catalogi CORS
		['name' => 'catalogi#preflightedCors', 'postfix' => '-catalogi', 'url' => '/api/catalogi', 'verb' => 'OPTIONS'],
		['name' => 'catalogi#preflightedCors', 'postfix' => '-catalogi-id', 'url' => '/api/catalogi/{id}', 'verb' => 'OPTIONS'],
		// Glossary CORS
		['name' => 'glossary#preflightedCors', 'postfix' => '-glossary', 'url' => '/api/glossary', 'verb' => 'OPTIONS'],
		['name' => 'glossary#preflightedCors', 'postfix' => '-glossary-id', 'url' => '/api/glossary/{id}', 'verb' => 'OPTIONS'],
		// Themes CORS
		['name' => 'themes#preflightedCors', 'postfix' => '-themes', 'url' => '/api/themes', 'verb' => 'OPTIONS'],
		['name' => 'themes#preflightedCors', 'postfix' => '-themes-id', 'url' => '/api/themes/{id}', 'verb' => 'OPTIONS'],
		['name' => 'themes#preflightedCors', 'postfix' => '-themes-id-publications', 'url' => '/api/themes/{id}/publications', 'verb' => 'OPTIONS'],
		// Directory CORS
		['name' => 'directory#preflightedCors', 'url' => '/api/directory', 'verb' => 'OPTIONS'],
		// Community surface CORS (status page, subscriptions, the feed, votes, the renderer)
		['name' => 'community#preflightedCors', 'postfix' => '-status', 'url' => '/api/status', 'verb' => 'OPTIONS'],
		['name' => 'community#preflightedCors', 'postfix' => '-feeds-catalogslug', 'url' => '/api/feeds/{catalogSlug}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'community#preflightedCors', 'postfix' => '-markup-render', 'url' => '/api/markup/render', 'verb' => 'OPTIONS'],
		// Active publication CORS (public search, the stamp, the inspection link)
		['name' => 'publicationRules#preflightedCors', 'postfix' => '-publications-search', 'url' => '/api/publications/search', 'verb' => 'OPTIONS'],
		['name' => 'inspection#preflightedCors', 'url' => '/api/inspections/{id}', 'verb' => 'OPTIONS'],
		// Service catalogue CORS (public request catalogue, published case types, article verdicts)
		['name' => 'serviceCatalogue#preflightedCors', 'postfix' => '-service-catalogue', 'url' => '/api/service-catalogue', 'verb' => 'OPTIONS'],
		['name' => 'serviceCatalogue#preflightedCors', 'postfix' => '-case-types-id', 'url' => '/api/case-types/{id}', 'verb' => 'OPTIONS'],
		// Listings CORS
		['name' => 'listings#preflightedCors', 'postfix' => '-listings', 'url' => '/api/listings', 'verb' => 'OPTIONS'],
		['name' => 'listings#preflightedCors', 'postfix' => '-listings-id', 'url' => '/api/listings/{id}', 'verb' => 'OPTIONS'],
		['name' => 'listings#preflightedCors', 'postfix' => '-listings-sync', 'url' => '/api/listings/sync', 'verb' => 'OPTIONS'],
		['name' => 'listings#preflightedCors', 'postfix' => '-listings-add', 'url' => '/api/listings/add', 'verb' => 'OPTIONS'],
		// Search and federation CORS (REQ-SCO-001), one preflight per GET route.
		['name' => 'search#preflightedCors', 'postfix' => '-search', 'url' => '/api/search', 'verb' => 'OPTIONS'],
		['name' => 'search#preflightedCors', 'postfix' => '-search-id', 'url' => '/api/search/{id}', 'verb' => 'OPTIONS'],
		['name' => 'search#preflightedCors', 'postfix' => '-search-id-attachments', 'url' => '/api/search/{id}/attachments', 'verb' => 'OPTIONS'],
		['name' => 'search#preflightedCors', 'postfix' => '-search-id-download', 'url' => '/api/search/{id}/download', 'verb' => 'OPTIONS'],
		['name' => 'search#preflightedCors', 'postfix' => '-search-id-uses', 'url' => '/api/search/{id}/uses', 'verb' => 'OPTIONS'],
		['name' => 'search#preflightedCors', 'postfix' => '-search-id-used', 'url' => '/api/search/{id}/used', 'verb' => 'OPTIONS'],
		[
			'name' => 'federation#preflightedCors', 'postfix' => '-fed',
			'url' => '/api/federation/publications', 'verb' => 'OPTIONS',
		],
		[
			'name' => 'federation#preflightedCors', 'postfix' => '-fed-id',
			'url' => '/api/federation/publications/{id}', 'verb' => 'OPTIONS',
		],
		[
			'name' => 'federation#preflightedCors', 'postfix' => '-fed-id-attachments',
			'url' => '/api/federation/publications/{id}/attachments', 'verb' => 'OPTIONS',
		],
		[
			'name' => 'federation#preflightedCors', 'postfix' => '-fed-id-download',
			'url' => '/api/federation/publications/{id}/download', 'verb' => 'OPTIONS',
		],
		[
			'name' => 'federation#preflightedCors', 'postfix' => '-fed-id-uses',
			'url' => '/api/federation/publications/{id}/uses', 'verb' => 'OPTIONS',
		],
		[
			'name' => 'federation#preflightedCors', 'postfix' => '-fed-id-used',
			'url' => '/api/federation/publications/{id}/used', 'verb' => 'OPTIONS',
		],
		/**
		 * And here we have the public endpoints, the part of the API that is used by the frontend and publicly accessible
		 * 
		 * IMPORTANT: Routes are matched in order from top to bottom.
		 * Specific routes MUST come BEFORE wildcard routes to avoid incorrect matching.
		 */
		// OpenAPI 3.0 self-documentation (public-api-openapi-document)
		['name' => 'apiDocumentation#index', 'url' => '/api/openapi.json', 'verb' => 'GET'],
		// DCAT-AP-NL harvest endpoints (specific routes - MUST be before wildcard catalog routes)
		['name' => 'dcat#instance', 'url' => '/api/dcat', 'verb' => 'GET'],
		// data.overheid.nl registration and harvest evidence (admin-only, AuthorizedAdminSetting)
		['name' => 'dcat#donlRegistration', 'url' => '/api/dcat/donl-registration', 'verb' => 'GET'],
		['name' => 'dcat#recordDonlRegistration', 'url' => '/api/dcat/donl-registration', 'verb' => 'POST'],
		['name' => 'dcat#catalog', 'url' => '/api/catalogs/{catalogSlug}/dcat', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// schema.org DataCatalog endpoint (specific route - must be before wildcard catalog routes)
		['name' => 'schemaOrg#catalog', 'url' => '/api/catalogs/{catalogSlug}/schema', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'schemaOrg#preflightedCors', 'url' => '/api/catalogs/{catalogSlug}/schema', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// OOAPI 5.0 catalog-publication endpoints (specific routes - MUST be before wildcard
		// catalog routes; consumer-credential authenticated, OOAPI-001/OOAPI-008). The
		// courses/{courseId}/offerings route MUST precede courses/{id} (more specific first).
		['name' => 'ooapi#organizations', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/organizations', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#organization', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/organizations/{id}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#programs', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/programs', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#program', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/programs/{id}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#courseOfferings', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/courses/{courseId}/offerings', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#courses', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/courses', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#course', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/courses/{id}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ooapi#offering', 'url' => '/api/catalogs/{catalogSlug}/ooapi/v5/offerings/{id}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// Glossary (specific route - must be before wildcard catalog routes)
		['name' => 'glossary#index', 'url' => '/api/glossary', 'verb' => 'GET'],
		['name' => 'glossary#show', 'url' => '/api/glossary/{id}', 'verb' => 'GET'],
		// Themes (specific route - must be before wildcard catalog routes)
		['name' => 'themes#index', 'url' => '/api/themes', 'verb' => 'GET'],
		['name' => 'themes#show', 'url' => '/api/themes/{id}', 'verb' => 'GET'],
		['name' => 'themes#publications', 'url' => '/api/themes/{id}/publications', 'verb' => 'GET'],
		// Directory (specific route - must be before wildcard catalog routes)
		['name' => 'directory#index', 'url' => '/api/directory', 'verb' => 'GET'],
		['name' => 'directory#update', 'url' => '/api/directory', 'verb' => 'POST'],
		// Listings (specific route - must be before wildcard catalog routes)
		['name' => 'listings#index', 'url' => '/api/listings', 'verb' => 'GET'],
		['name' => 'listings#create', 'url' => '/api/listings', 'verb' => 'POST'],
		['name' => 'listings#synchronise', 'url' => '/api/listings/sync', 'verb' => 'POST'],
		['name' => 'listings#add', 'url' => '/api/listings/add', 'verb' => 'POST'],
		['name' => 'listings#show', 'url' => '/api/listings/{id}', 'verb' => 'GET'],
		['name' => 'listings#update', 'url' => '/api/listings/{id}', 'verb' => 'PUT'],
		['name' => 'listings#destroy', 'url' => '/api/listings/{id}', 'verb' => 'DELETE'],
		// Prometheus metrics endpoint — served by OpenRegister's AppHost engine
		// (ADR-040 / ADR-006). The canonical /api/metrics URL is aliased at the
		// GenericMetricsController, which reads the `observability.metrics` block
		// of src/manifest.json (and this app's IMetricsProvider escape hatch).
		// URL + Prometheus output contract are unchanged from the deleted
		// MetricsController; the engine owns the admin-only auth posture.
		// (Specific route - must be before wildcard catalog routes.)
		['name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericMetrics#index', 'url' => '/api/metrics', 'verb' => 'GET'],
		// Usage analytics (authenticated; specific routes - MUST be before wildcard catalog routes).
		['name' => 'stats#publication', 'url' => '/api/publications/{id}/stats', 'verb' => 'GET'],
		['name' => 'stats#catalog', 'url' => '/api/catalogs/{slug}/stats', 'verb' => 'GET', 'requirements' => ['slug' => '[A-Za-z0-9-]+']],
		['name' => 'stats#quality', 'url' => '/api/catalogs/{slug}/quality', 'verb' => 'GET', 'requirements' => ['slug' => '[A-Za-z0-9-]+']],
		['name' => 'stats#publicationQuality', 'url' => '/api/catalogs/{slug}/publications/{id}/quality', 'verb' => 'GET', 'requirements' => ['slug' => '[A-Za-z0-9-]+']],
		['name' => 'stats#export', 'url' => '/api/catalogs/{slug}/stats/export', 'verb' => 'GET', 'requirements' => ['slug' => '[A-Za-z0-9-]+']],
		['name' => 'stats#series', 'url' => '/api/stats/series', 'verb' => 'GET'],
		['name' => 'stats#top', 'url' => '/api/stats/top', 'verb' => 'GET'],
		// Health check endpoint — served by the AppHost engine from the
		// `observability.health` block (ADR-040 / ADR-006). The engine adds
		// #[PublicPage] (anonymous health — an intentional improvement over the
		// bespoke login-gated controller) and owns the {status, app, version,
		// checks} contract. URL unchanged. (Specific route - must be before
		// wildcard catalog routes.)
		['name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericHealth#index', 'url' => '/api/health', 'verb' => 'GET'],
		// Community surface public routes (specific routes - must be before wildcard catalog routes)
		['name' => 'community#statusPage', 'url' => '/api/status', 'verb' => 'GET'],
		['name' => 'community#feed', 'url' => '/api/feeds/{catalogSlug}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'community#renderMarkup', 'url' => '/api/markup/render', 'verb' => 'POST'],
		// Active publication public surfaces (specific routes - must be before wildcard catalog routes)
		['name' => 'publicationRules#publicSearch', 'url' => '/api/publications/search', 'verb' => 'POST'],
		['name' => 'inspection#follow', 'url' => '/api/inspections/{id}', 'verb' => 'GET'],
		['name' => 'commentPeriod#show', 'url' => '/api/comment-periods/{id}', 'verb' => 'GET'],
		// Published service catalogue (public; specific routes - must be before wildcard catalog routes)
		['name' => 'serviceCatalogue#index', 'url' => '/api/service-catalogue', 'verb' => 'GET'],
		['name' => 'serviceCatalogue#caseType', 'url' => '/api/case-types/{id}', 'verb' => 'GET'],
		// Search (specific route - must be before wildcard catalog routes)
		['name' => 'search#index', 'url' => '/api/search', 'verb' => 'GET'],
		['name' => 'search#show', 'url' => '/api/search/{id}', 'verb' => 'GET'],
		['name' => 'search#attachments', 'url' => '/api/search/{id}/attachments', 'verb' => 'GET'],
		['name' => 'search#download', 'url' => '/api/search/{id}/download', 'verb' => 'GET'],
		['name' => 'search#uses', 'url' => '/api/search/{id}/uses', 'verb' => 'GET'],
		['name' => 'search#used', 'url' => '/api/search/{id}/used', 'verb' => 'GET'],
		// Federation (specific route - must be before wildcard catalog routes)
		['name' => 'federation#publications', 'url' => '/api/federation/publications', 'verb' => 'GET'],
		['name' => 'federation#publication', 'url' => '/api/federation/publications/{id}', 'verb' => 'GET'],
		['name' => 'federation#publicationUses', 'url' => '/api/federation/publications/{id}/uses', 'verb' => 'GET'],
		['name' => 'federation#publicationUsed', 'url' => '/api/federation/publications/{id}/used', 'verb' => 'GET'],
		['name' => 'federation#publicationAttachments', 'url' => '/api/federation/publications/{id}/attachments', 'verb' => 'GET'],
		['name' => 'federation#publicationDownload', 'url' => '/api/federation/publications/{id}/download', 'verb' => 'GET'],
		// First-time-setup contract (ADR-042). Specific routes — MUST be before the
		// wildcard catalog routes below, otherwise `/api/setup/status` resolves to
		// publications#show with catalogSlug=setup ("catalog 'setup' does not exist").
		['name' => 'setup#status', 'url' => '/api/setup/status', 'verb' => 'GET'],
		['name' => 'setup#config', 'url' => '/api/setup/config', 'verb' => 'POST'],
		['name' => 'setup#action', 'url' => '/api/setup/action/{actionId}', 'verb' => 'POST', 'requirements' => ['actionId' => '[a-z-]+']],
		// Woo citizen journey (citizen-collections, saved-searches-and-alerts): the
		// endpoint actions portaliq forwards with its signed X-Portal-Subject
		// assertion, and the public read of a shared dossier. Before the wildcard
		// catalog routes below.
		['name' => 'portalCollection#addItem', 'url' => '/api/portal/collections/items', 'verb' => 'POST'],
		['name' => 'portalCollection#removeItem', 'url' => '/api/portal/collections/items/remove', 'verb' => 'POST'],
		['name' => 'portalCollection#view', 'url' => '/api/portal/collections/view', 'verb' => 'POST'],
		['name' => 'portalCollection#note', 'url' => '/api/portal/collections/note', 'verb' => 'POST'],
		['name' => 'portalCollection#share', 'url' => '/api/portal/collections/share', 'verb' => 'POST'],
		['name' => 'portalCollection#unshare', 'url' => '/api/portal/collections/unshare', 'verb' => 'POST'],
		['name' => 'portalCollection#delete', 'url' => '/api/portal/collections/delete', 'verb' => 'POST'],
		['name' => 'portalSavedSearch#save', 'url' => '/api/portal/saved-searches', 'verb' => 'POST'],
		['name' => 'portalSavedSearch#pause', 'url' => '/api/portal/saved-searches/pause', 'verb' => 'POST'],
		['name' => 'portalSavedSearch#delete', 'url' => '/api/portal/saved-searches/delete', 'verb' => 'POST'],
		['name' => 'sharedCollection#show', 'url' => '/api/collections/shared/{token}', 'verb' => 'GET', 'requirements' => ['token' => '[0-9a-f-]{36}\.[0-9a-f]{48}']],
		// Publications CORS (wildcard catalog-based endpoints). Declared after every named OPTIONS route, which /api/{catalogSlug} would otherwise answer.
		['name' => 'publications#preflightedCors', 'postfix' => '-catalogslug', 'url' => '/api/{catalogSlug}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'changes#preflightedCors', 'postfix' => '-catalogslug-changes', 'url' => '/api/{catalogSlug}/changes', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#preflightedCors', 'postfix' => '-catalogslug-id', 'url' => '/api/{catalogSlug}/{id}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#preflightedCors', 'postfix' => '-catalogslug-id-uses', 'url' => '/api/{catalogSlug}/{id}/uses', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publishedTable#preflightedCors', 'postfix' => '-table-rows', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/rows', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publishedTable#preflightedCors', 'postfix' => '-table-dictionary', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/dictionary', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'datasetView#preflightedCors', 'postfix' => '-table-views', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/views', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'datasetView#preflightedCors', 'postfix' => '-table-view-data', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/views/{viewId}/data', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#preflightedCors', 'postfix' => '-catalogslug-id-used', 'url' => '/api/{catalogSlug}/{id}/used', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#preflightedCors', 'postfix' => '-catalogslug-id-attachments', 'url' => '/api/{catalogSlug}/{id}/attachments', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#preflightedCors', 'postfix' => '-catalogslug-id-download', 'url' => '/api/{catalogSlug}/{id}/download', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// One public document of a publication and its DiWoo record (REQ-PDP-002).
		['name' => 'publicDocument#preflightedCors', 'postfix' => '-document', 'url' => '/api/{catalogSlug}/{id}/documents/{documentId}', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'documentId' => '[0-9]+']],
		['name' => 'publicDocument#preflightedCors', 'postfix' => '-document-diwoo', 'url' => '/api/{catalogSlug}/{id}/documents/{documentId}/diwoo', 'verb' => 'OPTIONS', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'documentId' => '[0-9]+']],
		// Earlier public versions of a corrected publication (publication-withdrawal-aftercare, REQ-PWA-001).
		[
			'name' => 'publicationVersion#preflightedCors',
			'postfix' => '-catalogslug-id-versions',
			'url' => '/api/{catalogSlug}/{id}/versions',
			'verb' => 'OPTIONS',
			'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+'],
		],
		[
			'name' => 'publicationVersion#preflightedCors',
			'postfix' => '-catalogslug-id-version',
			'url' => '/api/{catalogSlug}/{id}/versions/{version}',
			'verb' => 'OPTIONS',
			'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'version' => '[0-9]+'],
		],
		[
			'name' => 'publicationVersion#preflightedCors',
			'postfix' => '-catalogslug-id-version-document',
			'url' => '/api/{catalogSlug}/{id}/versions/{version}/documents/{fileId}',
			'verb' => 'OPTIONS',
			'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'version' => '[0-9]+', 'fileId' => '[0-9]+'],
		],
		// Publications (wildcard catalog-based endpoints - MUST BE ABSOLUTE LAST to avoid catching any specific routes)
		['name' => 'publications#index', 'url' => '/api/{catalogSlug}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#show', 'url' => '/api/{catalogSlug}/{id}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#uses', 'url' => '/api/{catalogSlug}/{id}/uses', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// Published tables: rows and data dictionary of a CSV published as a table (REQ-ODT-002, REQ-ODT-003).
		['name' => 'publishedTable#rows', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/rows', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publishedTable#dictionary', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/dictionary', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		// Dataset views: the views of a published table and each view's data (REQ-DSV-002).
		['name' => 'datasetView#index', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/views', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'datasetView#data', 'url' => '/api/{catalogSlug}/{publicationId}/tables/{tableId}/views/{viewId}/data', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#used', 'url' => '/api/{catalogSlug}/{id}/used', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#attachments', 'url' => '/api/{catalogSlug}/{id}/attachments', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publications#download', 'url' => '/api/{catalogSlug}/{id}/download', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'publicDocument#show', 'url' => '/api/{catalogSlug}/{id}/documents/{documentId}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'documentId' => '[0-9]+']],
		['name' => 'publicDocument#diwoo', 'url' => '/api/{catalogSlug}/{id}/documents/{documentId}/diwoo', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'documentId' => '[0-9]+']],
		[
			'name' => 'publicationVersion#index',
			'url' => '/api/{catalogSlug}/{id}/versions',
			'verb' => 'GET',
			'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+'],
		],
		[
			'name' => 'publicationVersion#show',
			'url' => '/api/{catalogSlug}/{id}/versions/{version}',
			'verb' => 'GET',
			'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'version' => '[0-9]+'],
		],
		[
			'name' => 'publicationVersion#document',
			'url' => '/api/{catalogSlug}/{id}/versions/{version}/documents/{fileId}',
			'verb' => 'GET',
			'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'version' => '[0-9]+', 'fileId' => '[0-9]+'],
		],

		// UI page routes for SPA deep links
		['name' => 'ui#dashboard', 'url' => '/', 'verb' => 'GET'],
		['name' => 'ui#catalogi', 'url' => '/catalogi', 'verb' => 'GET'],
		['name' => 'ui#publicationsIndex', 'url' => '/publications/{catalogSlug}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+']],
		['name' => 'ui#publicationsPage', 'url' => '/publications/{catalogSlug}/{id}', 'verb' => 'GET', 'requirements' => ['catalogSlug' => '[A-Za-z0-9-]+', 'id' => '[A-Za-z0-9-]+']],
		['name' => 'ui#search', 'url' => '/search', 'verb' => 'GET'],
		['name' => 'ui#federatedPublication', 'url' => '/federation/publications/{id}', 'verb' => 'GET', 'requirements' => ['id' => '[A-Za-z0-9-]+']],
		['name' => 'ui#organizations', 'url' => '/organizations', 'verb' => 'GET'],
		['name' => 'ui#themes', 'url' => '/themes', 'verb' => 'GET'],
		['name' => 'ui#glossary', 'url' => '/glossary', 'verb' => 'GET'],
		['name' => 'ui#directory', 'url' => '/directory', 'verb' => 'GET'],
		// Every controlled-list entry as a public page, the JSON twin is valueLists#index (REQ-WVC-004).
		['name' => 'valueLists#page', 'url' => '/value-lists', 'verb' => 'GET'],
		// SPA catch-all — serves the Vue app for any frontend route (history mode routing).
		// GenericDashboard#catchAll delegates to page() on the AppHost GenericDashboardController
		// (aliased in Application::register); a distinct name keeps it from shadowing the / index route.
		['name' => 'OCA\OpenCatalogi\AppHost\Controller\GenericDashboard#catchAll', 'url' => '/{path}', 'verb' => 'GET', 'requirements' => ['path' => '.+'], 'defaults' => ['path' => '']],
	]
]);
