<?php

/**
 * OpenCatalogi DCAT-AP-NL harvest controller.
 *
 * Public, CORS-enabled, content-negotiated DCAT-AP-NL endpoints over the existing
 * published-object set. A thin rendering layer (hydra ADR-022): all selection,
 * mapping, serialization, pagination and caching live in DcatService /
 * DcatMappingService / DcatSerializer. Plus an admin-gated feed-validation action.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\DcatSerializerInterface;
use OCA\OpenCatalogi\Contract\DcatServiceInterface;
use OCA\OpenCatalogi\Contract\DonlRegistrationServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Contract\StandardsVersionServiceInterface;
use OCA\OpenCatalogi\Http\DcatResponse;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Controller for the public DCAT-AP-NL harvest surface.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/changes/dcat-ap-harvest/tasks.md#task-3-serializer-public-endpoints
 */
class DcatController extends Controller {
	use AnswersCrossOriginReadRequests;

	/**
	 * DcatController constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request object.
	 * @param DcatServiceInterface $dcatService The DCAT orchestration service.
	 * @param DcatSerializerInterface $serializer The DCAT serializer.
	 * @param CatalogiServiceInterface $catalogiService Catalog resolution (slug → catalog).
	 * @param PublicationQueryServiceInterface $queryService SCH-PFTS-CAT-002 read-rule guard (WOO-581).
	 * @param IL10N $l10n Localization service.
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param StandardsVersionServiceInterface $standardsVersions The declared DCAT-AP-NL profile version, and the published one.
	 * @param IAppConfig|null $appConfig App config for the CORS allowlist.
	 * @param DonlRegistrationServiceInterface|null $donl The data.overheid.nl registration and its harvest evidence.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly DcatServiceInterface $dcatService,
		private readonly DcatSerializerInterface $serializer,
		private readonly CatalogiServiceInterface $catalogiService,
		private readonly PublicationQueryServiceInterface $queryService,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly StandardsVersionServiceInterface $standardsVersions,
		private readonly ?IAppConfig $appConfig = null,
		private readonly ?DonlRegistrationServiceInterface $donl = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Preflighted CORS response for the public DCAT OPTIONS routes.
	 *
	 * @return Response The CORS preflight response.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-per-catalog-dcat-ap-nl-document-endpoint-dcat-001
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		return $this->readOnlyPreflight();
	}//end preflightedCors()

	/**
	 * Serve the instance-level DCAT-AP-NL document listing every enabled catalog.
	 *
	 * @return Response The serialized DCAT document (or 406 on unsupported format).
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-instance-level-dcat-catalog-document-dcat-002
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function instance(): Response {
		try {
			$format = $this->serializer->negotiate($this->request->getParam('format'), $this->request->getHeader('Accept'));
			if ($format === null) {
				return $this->unsupportedFormat();
			}

			$this->recordHarvesterFetch();
			$document = $this->dcatService->buildInstanceDocument();
			return $this->respond(document: $document, format: $format);
		} catch (\Throwable $e) {
			$this->logger->error('[DcatController::instance] Failed to build instance DCAT document', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Internal server error')], 500);
		}

	}//end instance()

	/**
	 * Serve the per-catalog DCAT-AP-NL document.
	 *
	 * @param string $catalogSlug The catalog slug.
	 *
	 * @return Response The serialized DCAT document (404 when unknown/disabled,
	 *                  406 on unsupported format, 304 on conditional GET).
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity) Lookup, visibility, format and conditional GET are each one guard.
	 * @SuppressWarnings(PHPMD.NPathComplexity) Same guards as above.
	 *
	 * @spec openspec/changes/archive/2026-11-28-file-management/tasks.md#task-6.5
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-per-catalog-dcat-ap-nl-document-endpoint-dcat-001
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-only-publicly-visible-objects-appear-in-the-feed-dcat-003
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-content-negotiation-across-rdf-serializations-dcat-007
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-harvester-grade-pagination-and-caching-dcat-008
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function catalog(string $catalogSlug): Response {
		try {
			$format = $this->serializer->negotiate(
				$this->request->getParam('format'),
				$this->request->getHeader('Accept')
			);
			if ($format === null) {
				return $this->unsupportedFormat();
			}

			return $this->harvestedCatalog(catalogSlug: $catalogSlug, format: $format);
		} catch (\Throwable $e) {
			return $this->catalogFailed(catalogSlug: $catalogSlug, exception: $e);
		}

	}//end catalog()

	/**
	 * Log a catalog document that could not be built and answer 500.
	 *
	 * @param string     $catalogSlug The catalog slug.
	 * @param \Throwable $exception   What failed.
	 *
	 * @return JSONResponse The 500.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function catalogFailed(string $catalogSlug, \Throwable $exception): JSONResponse {
		$this->logger->error(
			'[DcatController::catalog] Failed to build catalog DCAT document',
			['catalogSlug' => $catalogSlug, 'error' => $exception->getMessage()]
		);
		return new JSONResponse(['error' => $this->l10n->t('Internal server error')], 500);
	}//end catalogFailed()

	/**
	 * The DCAT document of a harvestable catalog, in the negotiated format.
	 *
	 * SCH-PFTS-CAT-002 (WOO-581): an anonymous harvester must not reach a schema
	 * without `authorization.read` rules through this feed, the same guard
	 * `/api/{catalogSlug}` applies since WOO-580. A harvest feed is the worst
	 * place to leak: it is crawled and cached by third parties.
	 *
	 * @param string $catalogSlug The catalog slug.
	 * @param string $format      The negotiated serialization.
	 *
	 * @return Response The document, or the harvest refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-only-publicly-visible-objects-appear-in-the-feed-dcat-003
	 */
	private function harvestedCatalog(string $catalogSlug, string $format): Response {
		$catalog = $this->catalogiService->getCatalogBySlug($catalogSlug);
		$refusal = $this->harvestRefusal(catalog: $catalog);
		if ($refusal !== null) {
			return $refusal;
		}

		$catalog = $this->queryService->applyCatalogReadRuleGuard(catalog: $catalog);
		$this->recordHarvesterFetch();
		$page = max(1, (int)$this->request->getParam('page', 1));
		$document = $this->dcatService->buildCatalogDocument(catalog: $catalog, catalogSlug: $catalogSlug, page: $page);

		return $this->catalogResponse(document: $document, format: $format);
	}//end harvestedCatalog()

	/**
	 * Why a catalog cannot be harvested, or null when it can.
	 *
	 * @param array<string, mixed>|null $catalog The catalog, or null when the slug is unknown.
	 *
	 * @return JSONResponse|null 404 for an unknown catalog or one without DCAT harvesting.
	 */
	private function harvestRefusal(?array $catalog): ?JSONResponse {
		if ($catalog === null) {
			return new JSONResponse(['error' => $this->l10n->t('Catalog not found')], 404);
		}

		if ($this->dcatService->isDcatEnabled($catalog) === false) {
			return new JSONResponse(['error' => $this->l10n->t('DCAT harvesting is not enabled for this catalog')], 404);
		}

		return null;

	}//end harvestRefusal()

	/**
	 * Answer a catalog document, or 304 when the harvester's ETag still matches.
	 *
	 * @param array<string, mixed> $document The DCAT document with its `_meta`.
	 * @param string $format The negotiated format.
	 *
	 * @return DcatResponse The feed or the empty 304.
	 */
	private function catalogResponse(array $document, string $format): DcatResponse {
		if ($this->etagStillMatches(document: $document) === true) {
			return new DcatResponse(
				body: '',
				contentType: DcatSerializerInterface::FORMATS[$format],
				status: 304,
				headers: $this->cachingHeaders(document: $document)
			);
		}

		return $this->respond(document: $document, format: $format);

	}//end catalogResponse()

	/**
	 * Whether the request's If-None-Match names the document's ETag (conditional GET).
	 *
	 * @param array<string, mixed> $document The DCAT document with its `_meta`.
	 *
	 * @return bool
	 */
	private function etagStillMatches(array $document): bool {
		$ifNoneMatch = $this->request->getHeader('If-None-Match');
		$etag = ($document['_meta']['etag'] ?? '');

		return $ifNoneMatch !== '' && $etag !== '' && trim($ifNoneMatch) === $etag;

	}//end etagStillMatches()

	/**
	 * The validation report of a catalog: whether it is valid, its violations, the profile and what was checked.
	 *
	 * @param string $catalogSlug The catalog slug.
	 * @param array  $violations  The violations found.
	 *
	 * @return array<string, mixed> The report.
	 */
	private function validationReport(string $catalogSlug, array $violations): array {
		return [
			'catalogSlug' => $catalogSlug,
			'valid' => empty($violations),
			'violations' => $violations,
			'profile' => $this->standardsVersions->dcatApNlVersion(),
			'checked' => DcatServiceInterface::MANDATORY_DATASET_PROPERTIES,
		];
	}//end validationReport()

	/**
	 * Validate a catalog's DCAT feed against the DCAT-AP-NL mandatory-property checklist.
	 *
	 * Admin-only (no @NoAdminRequired → NC SecurityMiddleware default enforces the admin
	 * gate). Advisory only — never alters serving. Reports violations per dataset IRI.
	 *
	 * @param string $catalogSlug The catalog slug.
	 *
	 * @return JSONResponse The violations (empty when compliant) plus the declared profile version.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-admin-configuration-and-feed-validation-dcat-010
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function validate(string $catalogSlug): JSONResponse {
		try {
			$catalog = $this->catalogiService->getCatalogBySlug($catalogSlug);
			if ($catalog === null) {
				return new JSONResponse(['error' => $this->l10n->t('Catalog not found')], 404);
			}

			$violations = $this->dcatService->validateCatalog($catalog, $catalogSlug);
			return new JSONResponse($this->validationReport(catalogSlug: $catalogSlug, violations: $violations), 200);
		} catch (\Throwable $e) {
			$this->logger->error('[DcatController::validate] Validation failed', ['catalogSlug' => $catalogSlug, 'error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Internal server error')], 500);
		}

	}//end validate()

	/**
	 * Validate a catalog's feed for data.overheid.nl (DONL) harvesting.
	 *
	 * Admin-only. Runs the DONL rule-set over the DCAT feed and returns the
	 * canonical harvest-source URL plus per-dataset source/theme/mandatory
	 * violations. Advisory — never alters serving (DCAT-NPF-001).
	 *
	 * @param string $catalogSlug The catalog slug.
	 *
	 * @return JSONResponse The DONL validation report (with the harvest-source URL).
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function donlReport(string $catalogSlug): JSONResponse {
		try {
			$catalog = $this->catalogiService->getCatalogBySlug($catalogSlug);
			if ($catalog === null) {
				return new JSONResponse(['error' => $this->l10n->t('Catalog not found')], 404);
			}

			$report = $this->dcatService->validateForDonl($catalog, $catalogSlug);
			$report['catalogSlug'] = $catalogSlug;
			return new JSONResponse($report, 200);
		} catch (\Throwable $e) {
			$this->logger->error('[DcatController::donlReport] Validation failed', ['catalogSlug' => $catalogSlug, 'error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Internal server error')], 500);
		}

	}//end donlReport()

	/**
	 * The licences the licence pickers offer: the EU licences authority list.
	 *
	 * Read-only for any signed-in user (the catalogue form and the admin
	 * settings read it); the same list a save is held to (REQ-DCC-001).
	 *
	 * @return JSONResponse The licences, their count, and where the list comes from.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/tasks.md#task-1.4
	 *
	 * @no-admin-idor-exempt Returns the EU licences authority list bundled with
	 *   the app, the same rows for every caller. The endpoint takes no
	 *   parameter, so there is no object id to scope.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function licences(): JSONResponse {
		return new JSONResponse(data: $this->dcatService->licences());
	}//end licences()

	/**
	 * The data.overheid.nl registration, its harvest evidence and whether it reads harvested.
	 *
	 * Admin-only.
	 *
	 * @return JSONResponse The status.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-data-overheid-nl-registration-and-its-harvest-are-tracked-req-dcc-002
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function donlRegistration(): JSONResponse {
		if ($this->donl === null) {
			return new JSONResponse(['error' => $this->l10n->t('Internal server error')], 500);
		}

		return new JSONResponse($this->donl->status());
	}//end donlRegistration()

	/**
	 * Record the operator's data.overheid.nl registration status and settings.
	 *
	 * Admin-only. DCAT-NPF-001: the registration itself stays operator-driven.
	 *
	 * @return JSONResponse The status after recording, or 400 on a value it refuses.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-data-overheid-nl-registration-and-its-harvest-are-tracked-req-dcc-002
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function recordDonlRegistration(): JSONResponse {
		if ($this->donl === null) {
			return new JSONResponse(['error' => $this->l10n->t('Internal server error')], 500);
		}

		try {
			return new JSONResponse($this->donl->record(input: $this->request->getParams()));
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $this->l10n->t('The data.overheid.nl registration could not be saved: %s', [$e->getMessage()])], 400);
		}
	}//end recordDonlRegistration()

	/**
	 * Record this feed request when it comes from the data.overheid.nl harvester; never fails the feed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-data-overheid-nl-registration-and-its-harvest-are-tracked-req-dcc-002
	 */
	private function recordHarvesterFetch(): void {
		try {
			$this->donl?->recordFetch(userAgent: $this->request->getHeader('User-Agent'));
		} catch (\Throwable $e) {
			$this->logger->warning('[DcatController] the harvester fetch was not recorded', ['error' => $e->getMessage()]);
		}
	}//end recordHarvesterFetch()

	/**
	 * Serialize a document and wrap it in a CORS- and cache-headed DcatResponse.
	 *
	 * @param array<string, mixed> $document The JSON-LD document (with `_meta`).
	 * @param string $format The negotiated format name.
	 *
	 * @return DcatResponse The serialized response.
	 */
	private function respond(array $document, string $format): DcatResponse {
		$meta = ($document['_meta'] ?? []);
		unset($document['_meta']);

		$body = $this->serializer->serialize($document, $format);
		$headers = array_merge($this->corsHeaders(), $this->cachingHeaders(document: ['_meta' => $meta]));

		return new DcatResponse(
			body: $body,
			contentType: DcatSerializerInterface::FORMATS[$format],
			status: 200,
			headers: $headers
		);

	}//end respond()

	/**
	 * Build the Last-Modified/ETag caching headers from a document's `_meta`.
	 *
	 * @param array<string, mixed> $document The document carrying `_meta`.
	 *
	 * @return array<string, string> The caching headers.
	 */
	private function cachingHeaders(array $document): array {
		$meta = ($document['_meta'] ?? []);
		$headers = [];
		if (($meta['lastModified'] ?? '') !== '') {
			$headers['Last-Modified'] = $meta['lastModified'];
		}

		if (($meta['etag'] ?? '') !== '') {
			$headers['ETag'] = $meta['etag'];
		}

		return $headers;
	}//end cachingHeaders()

	/**
	 * Build a 406 response listing the supported serializations.
	 *
	 * @return JSONResponse The 406 response.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-content-negotiation-across-rdf-serializations-dcat-007
	 */
	private function unsupportedFormat(): JSONResponse {
		return new JSONResponse(
			[
				'error' => $this->l10n->t('Unsupported serialization format'),
				'supported' => array_keys(DcatSerializerInterface::FORMATS),
			],
			406
		);

	}//end unsupportedFormat()
}//end class
