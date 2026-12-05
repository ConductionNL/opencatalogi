<?php

/**
 * OpenCatalogi Federation Controller.
 *
 * Controller for handling federation endpoints that provide access to publication data
 * for internal views like SearchIndex without access control restrictions.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Contract\LocalPublicationStateInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Controller for handling federation endpoints.
 *
 * @spec openspec/specs/federation/spec.md
 */
class FederationController extends Controller {
	use AnswersCacheably;
	use AnswersInTheVisitorsLanguage;
	use AnswersCrossOriginSearchRequests;

	/**
	 * App config holding the CORS allowlist; null allows every origin.
	 *
	 * @var IAppConfig|null
	 */
	private readonly ?IAppConfig $appConfig;

	/**
	 * The container AnswersCacheably reads the session and app config from; null caches nothing.
	 *
	 * @var ContainerInterface|null
	 */
	private readonly ?ContainerInterface $container;

	/**
	 * The optional collaborators and the extras of a publication of this instance.
	 *
	 * @var FederationReads
	 */
	private readonly FederationReads $reads;

	/**
	 * FederationController constructor.
	 *
	 * @param IRequest $request The request object.
	 * @param PublicationServiceInterface $publicationService The publication service.
	 * @param IL10N $l10n The localization service.
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param LocalPublicationStateInterface|null $localState Adds the withheld list (REQ-WDW-003) and the comment period state (REQ-PDP-003).
	 * @param ContainerInterface|null $container DI container for the optional collaborators: the app config
	 *                                           holding the CORS allowlist (without it every origin is allowed),
	 *                                           the request's collector of applied filters (REQ-ASF-001),
	 *                                           the usage counter of served local publications (ANA-001)
	 *                                           and the query service negotiating the visitor's language (REQ-PTR-002);
	 *                                           the cache headers read the session and app config from it.
	 */
	public function __construct(
		IRequest $request,
		private readonly PublicationServiceInterface $publicationService,
		private readonly IL10N $l10n,
		private readonly ?LoggerInterface $logger = null,
		?LocalPublicationStateInterface $localState = null,
		?ContainerInterface $container = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
		$this->container = $container;
		$this->reads = new FederationReads(
			publicationService: $publicationService,
			logger: $logger,
			localState: $localState,
			container: $container
		);
		$appConfig = $this->reads->optional(class: IAppConfig::class);
		if ($appConfig instanceof IAppConfig === false) {
			$appConfig = null;
		}

		$this->appConfig = $appConfig;

	}//end __construct()

	/**
	 * Retrieve all publications from local and federated sources.
	 *
	 * @return JSONResponse JSON response containing publications.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function publications(): JSONResponse {
		$queryService = $this->reads->queryService();
		$this->negotiateVisitorLanguage(queryService: $queryService);

		// Get all current query parameters.
		$queryParams = $this->request->getParams();
		$baseUrl = $this->paginationBaseUrl();

		try {
			// Use the service method to get aggregated publications.
			$responseData = $this->publicationService->getAggregatedPublications(
				queryParams: $queryParams,
				requestParams: $this->request->getParams(),
				baseUrl: $baseUrl
			);
			$responseData['appliedFilters'] = $this->reads->appliedFilters();

			return $this->withVisitorLanguageHeaders(
				response: $this->withSearchCorsHeaders(response: new JSONResponse($responseData)),
				queryService: $queryService
			);
		} catch (\Exception $e) {
			return $this->withSearchCorsHeaders(response: $this->publicationsFailed(exception: $e));
		}

	}//end publications()

	/**
	 * The base URL for pagination links: the request's scheme, host and path without its query.
	 *
	 * @return string The base URL.
	 *
	 * @SuppressWarnings(PHPMD.Superglobals)
	 */
	private function paginationBaseUrl(): string {
		$protocol = 'http';
		if (empty($_SERVER['HTTPS']) === false && $_SERVER['HTTPS'] !== 'off') {
			$protocol = 'https';
		}

		$host = ($_SERVER['HTTP_HOST'] ?? 'localhost');
		$uri = ($_SERVER['REQUEST_URI'] ?? '/');

		return $protocol . '://' . $host . strtok($uri, '?');
	}//end paginationBaseUrl()

	/**
	 * Log a failed aggregation and answer 500.
	 *
	 * @param \Exception $exception Why the aggregation failed.
	 *
	 * @return JSONResponse The 500 answer.
	 */
	private function publicationsFailed(\Exception $exception): JSONResponse {
		$this->logger?->error(
			'[FederationController::publications] Failed to retrieve publications',
			[
				'error' => $exception->getMessage(),
				'trace' => $exception->getTraceAsString(),
			]
		);
		return new JSONResponse(
			data: ['error' => $this->l10n->t('Failed to retrieve publications')],
			statusCode: 500
		);
	}//end publicationsFailed()

	/**
	 * Retrieve a specific publication by its ID.
	 *
	 * @param string $id The ID of the publication to retrieve.
	 *
	 * @return JSONResponse JSON response containing the requested publication.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function publication(string $id): JSONResponse {
		$queryService = $this->reads->queryService();
		$this->negotiateVisitorLanguage(queryService: $queryService);

		try {
			$result    = $this->federatedPublication(id: $id);
			$tombstone = $this->tombstoneOfAMiss(result: $result, id: $id);
			if ($tombstone !== null) {
				return $this->withSearchCorsHeaders(response: $tombstone);
			}

			return $this->publicationAnswer(result: $result, queryService: $queryService);
		} catch (\Exception $e) {
			return $this->publicationFailed(id: $id, exception: $e);
		}

	}//end publication()

	/**
	 * The publication as the federated lookup answers it: a miss carries its
	 * error as the body, and one served here carries this instance's state and
	 * is counted as a view.
	 *
	 * @param string $id The ID of the publication.
	 *
	 * @return array{data: array, status: int} The answer body and status, with the lookup's other keys.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/specs/federation/spec.md
	 */
	private function federatedPublication(string $id): array {
		$result = $this->publicationService->getFederatedPublication($id, $this->request->getParams());
		// A miss carries `error` and no `data`; answer that error as the body.
		$result['data'] = ($result['data'] ?? ['error' => ($result['error'] ?? 'Publication not found')]);

		if (self::isServedHere(result: $result) === true) {
			$result['data'] = $this->reads->withLocalState(publication: $result['data']);
			$this->reads->usage()->countView(publicationId: $id, request: $this->request);
		}

		return $result;
	}//end federatedPublication()

	/**
	 * The lookup's answer with the search CORS, visitor-language and cache headers.
	 *
	 * The same cache headers publications#show sends: the portal reads a
	 * publication with its schema through this route on every page view, and
	 * an unchanged answer comes back as a 304 without a body.
	 *
	 * @param array{data: array, status: int}       $result       The lookup's answer.
	 * @param PublicationQueryServiceInterface|null $queryService The query service that negotiated the language, if any.
	 *
	 * @return JSONResponse The answer, or the 304.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	private function publicationAnswer(array $result, ?PublicationQueryServiceInterface $queryService): JSONResponse {
		$response = new JSONResponse($result['data'], $result['status']);
		$this->withVisitorLanguageHeaders(response: $this->withSearchCorsHeaders(response: $response), queryService: $queryService);
		return $this->cacheableForCaller(response: $response);
	}//end publicationAnswer()

	/**
	 * The tombstone of a withdrawn publication, asked only when the lookup missed.
	 *
	 * @param array{status: int} $result The lookup's answer.
	 * @param string             $id     The ID of the publication.
	 *
	 * @return JSONResponse|null The 410 tombstone, or null when the lookup found it or it was never withdrawn.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
	 */
	private function tombstoneOfAMiss(array $result, string $id): ?JSONResponse {
		if ($result['status'] !== 404) {
			return null;
		}

		return $this->reads->tombstones()->tombstone(id: $id);
	}//end tombstoneOfAMiss()

	/**
	 * Log a failed publication read and answer 500 with the search CORS headers.
	 *
	 * @param string     $id        The ID of the publication.
	 * @param \Exception $exception What failed.
	 *
	 * @return JSONResponse The 500 answer.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publicationFailed(string $id, \Exception $exception): JSONResponse {
		$this->logger?->error(
			'[FederationController::publication] Failed to retrieve publication',
			[
				'id' => $id,
				'error' => $exception->getMessage(),
				'trace' => $exception->getTraceAsString(),
			]
		);
		return $this->withSearchCorsHeaders(response: new JSONResponse(
			data: ['error' => $this->l10n->t('Failed to retrieve publication')],
			statusCode: 500
		));
	}//end publicationFailed()

	/**
	 * Whether the service found a publication of this instance, not one a peer answered.
	 *
	 * REQ-WDW-003: a publication a peer answered (marked `federated`, carrying
	 * `sources`) is never described from this instance's catalogues: its register
	 * and schema ids are the peer's.
	 *
	 * @param array<string, mixed> $result The service's answer.
	 *
	 * @return bool True for a publication found here.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private static function isServedHere(array $result): bool {
		return $result['status'] === 200
			&& ($result['federated'] ?? false) !== true
			&& is_array($result['data']) === true
			&& array_key_exists('sources', $result['data']) === false;

	}//end isServedHere()

	/**
	 * Retrieve objects that this publication references.
	 *
	 * This method returns all objects that this publication uses/references.
	 * When aggregation is enabled, it also searches federated catalogs.
	 *
	 * @param string $id The ID of the publication to retrieve relations for.
	 *
	 * @return JSONResponse A JSON response containing the related objects.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function publicationUses(string $id): JSONResponse {
		try {
			// Use the service method to get the publication uses with federation support.
			$result = $this->publicationService->getFederatedUses($id, $this->request->getParams());

			return $this->withSearchCorsHeaders(response: new JSONResponse($result['data'], $result['status']));
		} catch (\Exception $e) {
			$this->logger?->error(
				'[FederationController::publicationUses] Failed to retrieve publication uses',
				[
					'id' => $id,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);
			return $this->withSearchCorsHeaders(response: new JSONResponse(
				data: ['error' => $this->l10n->t('Failed to retrieve publication uses')],
				statusCode: 500
			));
		}

	}//end publicationUses()

	/**
	 * Retrieve objects that use this publication.
	 *
	 * This method returns all objects that reference (use) this publication.
	 * When aggregation is enabled, it also searches federated catalogs.
	 *
	 * @param string $id The ID of the publication to retrieve uses for.
	 *
	 * @return JSONResponse A JSON response containing the referenced objects.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function publicationUsed(string $id): JSONResponse {
		try {
			// Use the service method to get the publication used with federation support.
			$result = $this->publicationService->getFederatedUsed($id, $this->request->getParams());

			return $this->withSearchCorsHeaders(response: new JSONResponse($result['data'], $result['status']));
		} catch (\Exception $e) {
			$this->logger?->error(
				'[FederationController::publicationUsed] Failed to retrieve publication used',
				[
					'id' => $id,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);
			return $this->withSearchCorsHeaders(response: new JSONResponse(
				data: ['error' => $this->l10n->t('Failed to retrieve publication used')],
				statusCode: 500
			));
		}

	}//end publicationUsed()

	/**
	 * Retrieve attachments/files of a publication.
	 *
	 * @param string $id Id of publication.
	 *
	 * @return JSONResponse JSON response containing the requested attachments/files.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @no-admin-idor-exempt PublicationService::attachments() refuses an id outside the configured
	 *   catalog scope (isObjectInCatalogScope()), reads the object with OpenRegister find() (RBAC on,
	 *   anonymous callers get public-group reads only) and lists shared files only (sharedFilesOnly).
	 *   An id not held here is only answered with what the public federation endpoint of the
	 *   instance that holds it returns (getFederatedAttachments()).
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/tasks.md#2.1
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function publicationAttachments(string $id): JSONResponse {
		$response = $this->publicationService->getFederatedAttachments(id: $id, queryParams: $this->request->getParams());
		$response = $this->reads->describedDocuments(response: $response, id: $id);

		$this->withSearchCorsHeaders(response: $response);
		return $this->cacheableForCaller(response: $response);
	}//end publicationAttachments()

	// Lower than the sibling reads: a download moves file bytes, so the cost of
	// one call is materially higher than a metadata lookup.
	/**
	 * Download all files of a publication as ZIP.
	 *
	 * @param string $id Id of publication.
	 *
	 * @return Response The ZIP download, or the JSON error response.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @no-admin-idor-exempt PublicationService::download() refuses an id outside the configured
	 *   catalog scope (isObjectInCatalogScope()), reads the object with OpenRegister find() (RBAC on,
	 *   anonymous callers get public-group reads only) before any file is zipped, and OpenRegister's
	 *   createObjectFilesZip() drops restricted files (FileRestrictionGuard).
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	#[AnonRateLimit(limit: 60, period: 60)]
	public function publicationDownload(string $id): Response {
		$response = $this->withSearchCorsHeaders(response: $this->publicationService->download(id: $id));
		$this->reads->usage()->countDownload(response: $response, publicationId: $id, request: $this->request);

		return $response;
	}//end publicationDownload()

	/**
	 * Answer a CORS preflight on the federation routes.
	 *
	 * The preflight carries no resource data; the allowed origin comes from the
	 * shared allowlist rule.
	 *
	 * @return Response The preflight answer.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		return $this->searchPreflight();
	}//end preflightedCors()
}//end class
