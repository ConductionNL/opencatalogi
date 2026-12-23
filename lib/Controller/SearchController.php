<?php

/**
 * OpenCatalogi Search Controller.
 *
 * Controller for handling search-related operations in the OpenCatalogi app.
 * `index()` is the public, anonymous-reachable full-text search endpoint (WOO-506);
 * the remaining methods are internal/admin-use endpoints for testing purposes.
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
 * @spec openspec/changes/archive/2026-11-24-search/tasks.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationServiceInterface;
use OCA\OpenCatalogi\Exception\MalformedSearchParameterException;
use OCA\OpenCatalogi\Service\AppliedFilters;
use OCA\OpenCatalogi\Service\Publication\PublicationLinkRules;
use OCA\OpenCatalogi\Service\SearchQueryTranslator;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Controller for the OpenCatalogi search surface.
 *
 * `index()` is the public, anonymous-reachable full-text search endpoint
 * (WOO-506 / SCH-PFTS-001..007). It absorbs the previous admin-only
 * `/api/search` route into a `#[PublicPage]` + `#[NoCSRFRequired]` handler
 * that returns publications AND documents in a flat envelope discriminated
 * by `@self.schema`. Visibility filtering is applied post-scoring by
 * `PublicationQueryService::assemblePublicSearchResults()`; see
 * SCH-PFTS-004 for the ordering invariant.
 *
 * The remaining methods on this controller are internal/admin-use only
 * (testing + administrative introspection); they retain their original
 * `#[NoAdminRequired]` posture and do not participate in the public surface.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class SearchController extends Controller {
	use AnswersCacheably;
	use AnswersCrossOriginSearchRequests;

	/**
	 * SearchController constructor.
	 *
	 * @param string $appName The name of the app.
	 * @param IRequest $request The request object.
	 * @param PublicationServiceInterface $publicationService The publication service.
	 * @param IUserSession $userSession The user session.
	 * @param IL10N $l10n The localization service.
	 * @param PublicationQueryServiceInterface $queryService Public search assembly helper (WOO-506).
	 * @param ContainerInterface $container DI container, to resolve OpenRegister's ObjectService.
	 * @param IAppManager $appManager The app manager.
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param IAppConfig|null $appConfig App config holding the CORS allowlist (without it every origin is allowed).
	 * @param AppliedFilters|null $appliedFilters The request's collector of applied filters (REQ-ASF-001).
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly PublicationServiceInterface $publicationService,
		private readonly IUserSession $userSession,
		private readonly IL10N $l10n,
		private readonly PublicationQueryServiceInterface $queryService,
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly ?IAppConfig $appConfig = null,
		private readonly ?AppliedFilters $appliedFilters = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Attempts to retrieve the OpenRegister ObjectService from the container.
	 *
	 * @return object The OpenRegister ObjectService.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws RuntimeException When OpenRegister is not installed.
	 *
	 * @spec exclude Lazy dependency-injection accessor; pure framework plumbing.
	 */
	private function getObjectService(): object {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return $this->container->get('OCA\OpenRegister\Service\ObjectService');
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getObjectService()

	// Lower than a plain read: search is the most expensive query this app
	// serves anonymously.
	/**
	 * Public, RBAC-filtered full-text search across publications and documents (WOO-506).
	 *
	 * Absorbs the previous admin-only search into a public, anonymous-reachable
	 * endpoint. Delegates entirely to OR's zoeken-filteren via
	 * {@see PublicationQueryService::assemblePublicSearchResults()} (SCH-OR-003,
	 * SCH-PFTS-001, SCH-PFTS-002, SCH-PFTS-006, SCH-PFTS-007) — this controller
	 * performs no bespoke query building or scoring of its own.
	 *
	 * Dual-path (design.md "Dual-path design"): metadata-only matching (Path B) plus
	 * the opt-in `_content` query parameter (Path A, WOO-517,
	 * {@see PublicationQueryService::assemblePublicSearchResults()}), which widens
	 * matching to OR-extracted document body text via OR's TextExtractionService +
	 * ChunkMapper pipeline (SCH-PFTS-006, SCH-PFTS-CONTENT-001). This controller
	 * itself performs no bespoke handling of `_content` — it flows through via the
	 * existing `IRequest::getParams()` passthrough like every other query parameter;
	 * OpenCatalogi does not add a parallel extraction pipeline here.
	 *
	 * @return JSONResponse JSON response containing the mixed publication/document result envelope.
	 *
	 * @spec openspec/changes/add-public-fulltext-search/tasks.md#task-3
	 * @spec openspec/changes/archive/2026-11-24-search/tasks.md#task-2.2
	 * @spec openspec/changes/archive/2026-11-30-add-document-content-search/tasks.md#task-3
	 * @spec openspec/changes/woo-dossier-publication/specs/publications/spec.md#requirement-public-search-takes-the-portals-filter-names-req-wdp-002
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SearchQueryTranslator is a pure function over the query.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function index(): JSONResponse {
		try {
			$objectService = $this->getObjectService();

			$result = $this->queryService->assemblePublicSearchResults(
				queryParams: SearchQueryTranslator::translateSearchParams(params: $this->request->getParams()),
				objectService: $objectService
			);
			$result['results'] = $this->withPublicSourceIdentifiers(rows: ($result['results'] ?? []));
			$result['appliedFilters'] = AppliedFilters::forResponse(appliedFilters: $this->appliedFilters);

			// REQ-PAC-001/002: public cache headers for an anonymous caller only.
			return $this->withSearchCorsHeaders(response: $this->cacheableForCaller(response: new JSONResponse(data: $result, statusCode: Http::STATUS_OK)));
		} catch (\Exception $e) {
			return $this->withSearchCorsHeaders(response: $this->failedSearch(exception: $e));
		}//end try

	}//end index()

	/**
	 * The answer for a failed search: 400 for a malformed parameter, 503 when the backend is unavailable, 500 otherwise.
	 *
	 * @param \Exception $exception What the search threw.
	 *
	 * @return JSONResponse The answer, without CORS headers.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	private function failedSearch(\Exception $exception): JSONResponse {
		if ($exception instanceof MalformedSearchParameterException) {
			return $this->malformedParameterAnswer(exception: $exception);
		}

		if ($exception instanceof RuntimeException) {
			return $this->backendUnavailableAnswer(exception: $exception);
		}

		return $this->searchFailedAnswer(exception: $exception);
	}//end failedSearch()

	/**
	 * The search rows with only their public source identifiers (REQ-PRS-003).
	 *
	 * A row that is not an array is serialised first; anything else is kept as it is.
	 *
	 * @param mixed $rows The search rows.
	 *
	 * @return array<int|string, mixed> The rows for the public answer.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	private function withPublicSourceIdentifiers(mixed $rows): array {
		if (is_array($rows) === false) {
			return [];
		}

		$rules = new PublicationLinkRules();
		return array_map(fn (mixed $row): mixed => $this->publicSourceRow(rules: $rules, row: $row), $rows);
	}//end withPublicSourceIdentifiers()

	/**
	 * One search row with only its public source identifiers (REQ-PRS-003).
	 *
	 * @param PublicationLinkRules $rules The link rules that strip internal identifiers.
	 * @param mixed $row The search row, an array or a serialisable entity.
	 *
	 * @return mixed The row as an array without internal identifiers, or the row as it is when it is no array.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	private function publicSourceRow(PublicationLinkRules $rules, mixed $row): mixed {
		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			$row = $row->jsonSerialize();
		}

		if (is_array($row) === false) {
			return $row;
		}

		return $rules->withPublicSourceIdentifiers(publication: $row);
	}//end publicSourceRow()

	/**
	 * The 400 for a range bound that is not a date or a number (REQ-SCF-002).
	 *
	 * @param MalformedSearchParameterException $exception The refusal.
	 *
	 * @return JSONResponse The answer.
	 */
	private function malformedParameterAnswer(MalformedSearchParameterException $exception): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => $this->l10n->t('%s must be a date, such as 2026-04-01, or a number.', [$exception->getParameter()]),
				'parameter' => $exception->getParameter(),
			],
			statusCode: Http::STATUS_BAD_REQUEST
		);
	}//end malformedParameterAnswer()

	/**
	 * The 503 when OpenRegister is not installed.
	 *
	 * This is a deploy issue, not a code bug. Callers (and operators) benefit
	 * from a 503 that distinguishes "backend not ready" from "backend crashed";
	 * the generic 500 stays for truly unexpected errors. Log-level `warning`
	 * because the app can't do its job right now but nothing is broken in this
	 * code path.
	 *
	 * @param RuntimeException $exception Why OpenRegister cannot be reached.
	 *
	 * @return JSONResponse The answer.
	 */
	private function backendUnavailableAnswer(RuntimeException $exception): JSONResponse {
		$this->logger->warning(
			'[SearchController::index] OpenRegister not installed — public search unavailable',
			['error' => $exception->getMessage()]
		);

		return new JSONResponse(
			data: ['error' => $this->l10n->t('Search backend is not available.')],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end backendUnavailableAnswer()

	/**
	 * The 500 for an unexpected failure. Public endpoint: the exception details
	 * are logged server-side only and the caller gets a generic error body;
	 * never leak the raw message.
	 *
	 * @param \Exception $exception The failure.
	 *
	 * @return JSONResponse The answer.
	 */
	private function searchFailedAnswer(\Exception $exception): JSONResponse {
		$this->logger->error(
			'[SearchController::index] Failed to execute public search',
			['error' => $exception->getMessage()]
		);

		return new JSONResponse(
			data: ['error' => $this->l10n->t('Internal server error')],
			statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end searchFailedAnswer()

	/**
	 * Retrieve a specific publication by its ID.
	 *
	 * This is an internal endpoint for testing and administrative purposes.
	 *
	 * @param string $id The ID of the publication to retrieve.
	 *
	 * @return JSONResponse JSON response containing the requested publication.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @no-admin-idor-exempt requires a session user. PublicationService::show() refuses an
	 *   id outside the configured catalog scope (isObjectInCatalogScope()), and
	 *   the object is read with OpenRegister find() (RBAC on), so the caller gets only
	 *   what its own read rule allows.
	 *
	 * @spec openspec/specs/federation/spec.md#requirement-retrieve-a-single-publication-by-id-from-local-or-federated-sources-fed-002
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(string $id): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return $this->notLoggedIn();
		}

		return $this->withSearchCorsHeaders(response: $this->cacheableForCaller(response: $this->publicationService->show(id: $id)));
	}//end show()

	/**
	 * Retrieve attachments/files of a publication.
	 *
	 * This is an internal endpoint for testing and administrative purposes.
	 *
	 * @param string $id Id of publication.
	 *
	 * @return JSONResponse JSON response containing the requested attachments.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @no-admin-idor-exempt requires a session user. PublicationService::attachments()
	 *   refuses an id outside the catalog scope, lists shared files only, and
	 *   the object is read with OpenRegister find() (RBAC on), so the caller gets only
	 *   what its own read rule allows.
	 *
	 * @spec openspec/specs/federation/spec.md#requirement-retrieve-publication-attachments-from-local-or-federated-sources-fed-005
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function attachments(string $id): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return $this->notLoggedIn();
		}

		return $this->withSearchCorsHeaders(response: $this->publicationService->attachments(id: $id));
	}//end attachments()

	/**
	 * Download files of a publication.
	 *
	 * This is an internal endpoint for testing and administrative purposes.
	 *
	 * @param string $id Id of publication.
	 *
	 * @return DataDownloadResponse|JSONResponse The download response.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @no-admin-idor-exempt requires a session user. PublicationService::download() refuses
	 *   an id outside the catalog scope, drops restricted files (FileRestrictionGuard), and
	 *   the object is read with OpenRegister find() (RBAC on), so the caller gets only
	 *   what its own read rule allows.
	 *
	 * @spec openspec/specs/federation/spec.md#requirement-download-publication-files-from-local-or-federated-sources-fed-006
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function download(string $id): DataDownloadResponse|JSONResponse {
		if ($this->userSession->getUser() === null) {
			return $this->notLoggedIn();
		}

		return $this->withSearchCorsHeaders(response: $this->publicationService->download(id: $id));
	}//end download()

	/**
	 * Retrieves all objects that this publication references.
	 *
	 * This method returns all objects that this publication uses/references.
	 * A -> B means that A (This publication) references B (Another object).
	 *
	 * @param string $id The ID of the publication to retrieve relations for.
	 *
	 * @return JSONResponse A JSON response containing the related objects.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @no-admin-idor-exempt requires a session user. PublicationService::uses() refuses an
	 *   id outside the catalog scope and resolves related objects with RBAC on, and
	 *   the object is read with OpenRegister find() (RBAC on), so the caller gets only
	 *   what its own read rule allows.
	 *
	 * @spec openspec/specs/federation/spec.md#requirement-retrieve-outgoing-relations-uses-with-federation-support-fed-003
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function uses(string $id): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return $this->notLoggedIn();
		}

		return $this->withSearchCorsHeaders(response: $this->publicationService->uses(id: $id));
	}//end uses()

	/**
	 * Retrieves all objects that use this publication.
	 *
	 * This method returns all objects that reference (use) this publication.
	 * B -> A means that B (Another object) references A (This publication).
	 *
	 * @param string $id The ID of the publication to retrieve uses for.
	 *
	 * @return JSONResponse A JSON response containing the referenced objects.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @no-admin-idor-exempt requires a session user. PublicationService::used() refuses an
	 *   id outside the catalog scope and resolves related objects with RBAC on, and
	 *   the object is read with OpenRegister find() (RBAC on), so the caller gets only
	 *   what its own read rule allows.
	 *
	 * @spec openspec/specs/federation/spec.md#requirement-retrieve-incoming-relations-used-by-with-federation-support-fed-004
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function used(string $id): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return $this->notLoggedIn();
		}

		return $this->withSearchCorsHeaders(response: $this->publicationService->used(id: $id));
	}//end used()

	/**
	 * The 401 answer of the session-only search actions, with the CORS headers.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
	 */
	private function notLoggedIn(): JSONResponse {
		return $this->withSearchCorsHeaders(
			response: new JSONResponse(data: ['message' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED)
		);
	}//end notLoggedIn()

	/**
	 * Answer a CORS preflight on the search routes.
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
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		return $this->searchPreflight();
	}//end preflightedCors()
}//end class
