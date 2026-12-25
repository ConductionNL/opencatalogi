<?php

/**
 * OpenCatalogi Publications Controller.
 *
 * Controller for handling publication-related operations in the OpenCatalogi app.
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
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;
use OCA\OpenCatalogi\Http\TombstoneResponse;
use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\DcatDereferenceInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Contract\PublishedRecordViewInterface;
use OCA\OpenCatalogi\Contract\PublicationUsage;
use OCA\OpenCatalogi\Contract\PublishedTableServiceInterface;
use OCA\OpenCatalogi\Contract\DatasetViewServiceInterface;
use OCA\OpenCatalogi\Contract\SchemaOrgServiceInterface;
use OCA\OpenCatalogi\Contract\UsageCounterServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationCommentPeriodInterface;
use OCA\OpenCatalogi\Contract\PublicDocumentsInterface;
use OCA\OpenCatalogi\Contract\WithheldFromPublicationInterface;
use OCA\OpenCatalogi\Http\DcatNegotiation;
use OCA\OpenCatalogi\Service\Publication\SignedInReadService;
use OCA\OpenCatalogi\Service\AppliedFilters;
use OCA\OpenCatalogi\Service\CatalogScopeIds;
use OCA\OpenCatalogi\Service\Publication\PublicationLinkRules;
use OCA\OpenCatalogi\Service\Publication\PublicationLinks;
use OCA\OpenCatalogi\Service\Publication\PublicationRelations;
use OCA\OpenRegister\Kernel\Contracts\RenderSelection;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Class PublicationsController.
 *
 * Controller for handling publication-related operations in the OpenCatalogi app.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 * @SuppressWarnings(PHPMD.TooManyMethods) The public read helpers stay private to this controller.
 *
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md
 */
class PublicationsController extends Controller {
	use AnswersCacheably;
	use ResolvesAllowedOrigin;

	/**
	 * Maximum number of extend entries accepted on public read endpoints.
	 *
	 * Caps the breadth of relation traversal triggered by a single anonymous request
	 * to prevent N+1 amplification (#732). Five is generous for legitimate '@self.'
	 * extends while keeping per-request OR query count bounded.
	 *
	 * @var integer
	 */
	private const MAX_PUBLIC_EXTEND = 5;

	/**
	 * PublicationsController constructor.
	 *
	 * @param string $appName The name of the app
	 * @param IRequest $request The request object
	 * @param PublicationServiceInterface $publicationService The publication service
	 * @param CatalogiServiceInterface $catalogiService The catalogi service
	 * @param PublicationQueryServiceInterface $queryService Query-building/shaping helpers
	 * @param ContainerInterface $container The container for dependency injection
	 * @param IAppManager $appManager The app manager
	 * @param LoggerInterface $logger PSR-3 logger
	 * @param IL10N $l10n Localization service
	 * @param UsageCounterServiceInterface $usageCounterService Privacy-safe usage counter (fire-and-forget)
	 * @param IAppConfig|null $appConfig App config for CORS allowlist (optional)
	 * @param CorsSettings $cors Allowed CORS methods, headers and max age.
	 * @param AppliedFilters|null $appliedFilters The request's collector of applied filters (REQ-ASF-001).
	 * @param PublishedTableServiceInterface|null $tables The published tables listed on the publication answer (REQ-ODT-003); null lists none.
	 * @param DatasetViewServiceInterface|null $views The views listed under each table on the publication answer (REQ-DSV-002); null lists none.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly PublicationServiceInterface $publicationService,
		private readonly CatalogiServiceInterface $catalogiService,
		private readonly PublicationQueryServiceInterface $queryService,
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly IL10N $l10n,
		private readonly UsageCounterServiceInterface $usageCounterService,
		private readonly ?IAppConfig $appConfig = null,
		private readonly CorsSettings $cors = new CorsSettings(),
		private readonly ?AppliedFilters $appliedFilters = null,
		private readonly ?PublishedTableServiceInterface $tables = null,
		private readonly ?DatasetViewServiceInterface $views = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Whether the caller requested a schema.org JSON-LD representation.
	 *
	 * True when `?format=schema` / `?format=jsonld` / `?format=schema.org` is set,
	 * the requested id carries a `.jsonld` suffix, or the `Accept` header prefers
	 * `application/ld+json` (SDD-001/SDD-004 content negotiation).
	 *
	 * @return boolean True when schema.org JSON-LD is requested.
	 *
	 * @spec openspec/specs/structured-data-discoverability/spec.md
	 */
	private function wantsSchemaOrg(): bool {
		$format = strtolower((string)$this->request->getParam('format', ''));
		if (in_array($format, ['schema', 'jsonld', 'schema.org', 'schemaorg'], true) === true) {
			return true;
		}

		$accept = strtolower((string)$this->request->getHeader('Accept'));
		return str_contains($accept, 'application/ld+json');
	}//end wantsSchemaOrg()

	/**
	 * Resolve the schema.org rendering service from the container.
	 *
	 * @return SchemaOrgServiceInterface The schema.org JSON-LD service.
	 *
	 * @spec exclude Lazy DI accessor for the schema.org renderer; pure plumbing.
	 */
	private function getSchemaOrgService(): SchemaOrgServiceInterface {
		return $this->container->get(SchemaOrgServiceInterface::class);
	}//end getSchemaOrgService()

	/**
	 * Attempts to retrieve the OpenRegister ObjectService from the container.
	 *
	 * @return object|null The OpenRegister ObjectService if available, null otherwise.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function getObjectService() {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return $this->container->get('OCA\OpenRegister\Service\ObjectService');
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getObjectService()

	/**
	 * Record a privacy-safe reach signal, fire-and-forget (ANA-001).
	 *
	 * Wraps UsageCounterService::increment so that any counting failure can
	 * NEVER break or slow the public read. The request User-Agent is passed for
	 * in-memory crawler evaluation only; UsageCounterService discards it and
	 * never stores it (ANA-003). HEAD requests are skipped here as a guard.
	 *
	 * @param PublicationUsage $usage The publication UUID just served, the kind (UsageCounterServiceInterface::KIND_VIEW
	 *                                or KIND_DOWNLOAD) and the catalog slug for roll-up labelling.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function countReach(PublicationUsage $usage): void {
		if (strtoupper((string)$this->request->getMethod()) === 'HEAD') {
			return;
		}

		try {
			$this->usageCounterService->increment(usage: $usage, userAgent: $this->request->getHeader('User-Agent'));
		} catch (\Throwable $e) {
			// Never propagate — a broken counter must not affect the public read.
			$this->logger->warning('[PublicationsController] usage count failed (swallowed)', ['error' => $e->getMessage()]);
		}

	}//end countReach()

	/**
	 * Apply the cache headers to a detail answer, then count it as a view when it is still a 200.
	 *
	 * The cache decision comes first because a matching `If-None-Match` turns the
	 * answer into a 304, and ANA-001 says a `304 Not Modified` MUST NOT be counted.
	 * Counted before it, every revalidation by a browser or CDN was a view.
	 *
	 * @param JSONResponse $response The detail answer.
	 * @param PublicationUsage $usage The view to count: the publication and the catalogue it was read through.
	 *
	 * @return JSONResponse The answer with its cache headers, or the 304 that replaces it.
	 */
	private function countedView(JSONResponse $response, PublicationUsage $usage): JSONResponse {
		$response = $this->cacheableForCaller(response: $response);
		if ($response->getStatus() === Http::STATUS_OK) {
			$this->countReach(usage: $usage);
		}

		return $response;
	}//end countedView()

	/**
	 * The `cors_allowed_origins` setting for ResolvesAllowedOrigin; '*' without an app config.
	 *
	 * Called by ResolvesAllowedOrigin::resolveAllowedOrigin(), which PHPMD does not follow.
	 *
	 * @return string The setting.
	 *
	 * @SuppressWarnings(PHPMD.UnusedPrivateMethod)
	 */
	private function allowedOriginsSetting(): string {
		return ($this->appConfig?->getValueString($this->appName, 'cors_allowed_origins', '*') ?? '*');
	}//end allowedOriginsSetting()

	/**
	 * Add the CORS headers to an answer of a public publication endpoint, whatever its status.
	 *
	 * A browser on another origin drops a 404, 410 or 500 without
	 * `Access-Control-Allow-Origin` as a network error, so the portal could not
	 * tell "not found" from "unreachable". The headers are set by name, so an
	 * answer that already carries them is unchanged.
	 *
	 * @param T $response The answer.
	 *
	 * @return T The same answer, with the CORS headers.
	 *
	 * @template T of Response
	 *
	 * @spec openspec/changes/archive/2026-12-06-publications/specs/publications/spec.md#req-pub-010-all-public-endpoints-include-cors-headers
	 */
	private function withCors(Response $response): Response {
		$this->addCorsHeaders(response: $response);
		return $response;

	}//end withCors()

	/**
	 * Add standard CORS headers to a response.
	 *
	 * @param Response $response The response to add headers to.
	 *
	 * @return void
	 */
	private function addCorsHeaders(Response $response): void {
		$this->addAllowedOriginHeaders(response: $response);
		$response->addHeader('Access-Control-Allow-Methods', $this->cors->methods);
		$response->addHeader('Access-Control-Allow-Headers', $this->cors->allowedHeaders);

	}//end addCorsHeaders()

	/**
	 * Hand the visitor's language (`_lang`, `language` or `Accept-Language`) to
	 * OpenRegister before a public read (publication-translations REQ-PTR-002).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function negotiateLanguage(): void {
		$this->queryService->getVisitorLanguage()->applyVisitorLanguage(
			queryParams: $this->request->getParams(),
			acceptLanguage: (string)($this->request->server['HTTP_ACCEPT_LANGUAGE'] ?? '')
		);

	}//end negotiateLanguage()

	/**
	 * Add the language headers of the read: Content-Language, X-Source-Language
	 * and, when a field fell back to Dutch, X-Content-Language-Fallback.
	 *
	 * @param JSONResponse $response The response to add headers to.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function addLanguageHeaders(JSONResponse $response): void {
		foreach ($this->queryService->getVisitorLanguage()->languageHeaders() as $name => $value) {
			$response->addHeader($name, $value);
		}

	}//end addLanguageHeaders()

	/**
	 * Sanitise a public extend list to the '@self.'-prefix allowlist with a max breadth.
	 *
	 * Public read endpoints accept extend/_extend, but allowing arbitrary extend targets
	 * lets an anonymous caller traverse to unrelated objects and amplify a single
	 * request into many OR queries (#732). This filter restricts entries to those
	 * beginning with '@self.' (mirroring PublicationService::show) and caps the list
	 * at MAX_PUBLIC_EXTEND entries. The shorthand `_files` is read as `@self.files`,
	 * the spelling OpenRegister treats as its equal.
	 *
	 * @param array $extend The raw extend list from the request.
	 *
	 * @return array<string> The sanitised extend list (deduplicated, capped).
	 *
	 * @spec exclude Input-shaping plumbing extracted from PublicationsController::show;
	 *       enforces the public extend allowlist and breadth cap, no domain behaviour.
	 */
	private function sanitizePublicExtend(array $extend): array {
		$filtered = [];
		foreach ($extend as $entry) {
			$allowed = $this->allowedExtendEntry(entry: $entry);
			if ($allowed !== null) {
				$filtered[$allowed] = true;
			}
		}

		$sanitised = array_keys($filtered);
		if (count($sanitised) > self::MAX_PUBLIC_EXTEND) {
			$sanitised = array_slice($sanitised, 0, self::MAX_PUBLIC_EXTEND);
		}

		return $sanitised;
	}//end sanitizePublicExtend()

	/**
	 * One extend entry when the public allowlist lets it through.
	 *
	 * @param mixed $entry The raw entry from the request.
	 *
	 * @return string|null The trimmed `@self.` entry, or null when it is refused.
	 *
	 * @spec exclude Input-shaping plumbing for sanitizePublicExtend; no domain behaviour.
	 */
	private function allowedExtendEntry(mixed $entry): ?string {
		if (is_string($entry) === false) {
			return null;
		}

		$trimmed = trim($entry);
		// `_files` is OpenRegister's shorthand for `@self.files` (opt-in-files-extend).
		if ($trimmed === '_files') {
			$trimmed = '@self.files';
		}

		if ($trimmed === '' || str_starts_with($trimmed, '@self.') === false) {
			return null;
		}

		return $trimmed;
	}//end allowedExtendEntry()

	/**
	 * Normalise a register/schema identifier list from a catalog field.
	 *
	 * Catalog 'registers' and 'schemas' may arrive as a native array or as a JSON
	 * string. This helper resolves either shape to a list of integer IDs.
	 *
	 * @param array|string|null $raw The catalog field value.
	 *
	 * @return array<int> Integer ID list (empty when nothing usable).
	 *
	 * @spec exclude Catalog-shape normalisation plumbing used by the show fast path,
	 *       fallback, and membership validation; no domain behaviour.
	 */
	private function normaliseIdList(array|string|null $raw): array {
		if ($raw === null) {
			return [];
		}

		if (is_string($raw) === true) {
			$raw = (array_filter([json_decode($raw, true)], 'is_array')[0] ?? []);
		}

		return array_map('intval', array_values(array_filter($raw, 'is_numeric')));
	}//end normaliseIdList()

	/**
	 * Determine whether an object's register/schema belongs to the catalog scope.
	 *
	 * When either scope list is empty the object is treated as outside scope —
	 * unscoped catalogs are not allowed to disclose individual objects (#733).
	 *
	 * @param object $object ObjectEntity exposing getRegister()/getSchema().
	 * @param object $query The catalog query: `registers` and `schemas` hold the allowed IDs.
	 *
	 * @return bool True when the object's register AND schema are both allowed.
	 *
	 * @spec exclude Catalog-membership predicate extracted from show; pure check, no
	 *       domain behaviour.
	 */
	private function objectMatchesCatalogScope(object $object, object $query): bool {
		$allowedRegisters = $query->registers;
		$allowedSchemas   = $query->schemas;
		if (empty($allowedRegisters) === true || empty($allowedSchemas) === true) {
			return false;
		}

		$objectRegister = (int)$object->getRegister();
		$objectSchema = (int)$object->getSchema();

		return (in_array($objectRegister, $allowedRegisters, true) === true
			&& in_array($objectSchema, $allowedSchemas, true) === true);

	}//end objectMatchesCatalogScope()

	/**
	 * Resolve a publication by its slug across every register × schema of a catalogue.
	 *
	 * OpenRegister keeps a slug unique per register and schema only, and a
	 * catalogue spans several schemas, so the same slug can occur more than once
	 * here. All combinations are searched before deciding: exactly one match is
	 * returned; more than one is refused (logged with the matching UUIDs, the
	 * caller gets the plain 404) so the endpoint never returns the wrong
	 * publication. The lookup filters on `@self.slug` explicitly, so a numeric
	 * slug is never read as an object id.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param CatalogSlugQuery $query The identifier from the URL and the catalogue scope.
	 *
	 * @return object|null The one matching publication, or null.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-retrieve-a-single-publication-by-catalog-slug-and-object-uuid-or-slug-pub-002
	 * @spec openspec/specs/publications/spec.md#requirement-a-slug-held-by-more-than-one-publication-in-a-catalogue-must-be-refused-pub-019
	 */
	private function findBySlugInCatalogScope(object $objectService, CatalogSlugQuery $query): ?object {
		$matches = $this->slugMatches(objectService: $objectService, query: $query);
		if (count($matches) === 1) {
			return $matches[0];
		}

		if (count($matches) > 1) {
			$this->logAmbiguousSlug(query: $query, matches: $matches);
		}

		return null;
	}//end findBySlugInCatalogScope()

	/**
	 * Search every register x schema of the catalogue for the slug, stopping at two matches.
	 *
	 * OpenRegister stores slugs normalised, so the URL id is normalised the same
	 * way before the lookup (`Zaak_2026-0042` finds `zaak-2026-0042`). An id with
	 * nothing left after normalising matches no stored slug.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param CatalogSlugQuery $query The identifier from the URL and the catalogue scope.
	 *
	 * @return list<object> The matches found, at most the first two searches' worth past one.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-slug-held-by-more-than-one-publication-in-a-catalogue-must-be-refused-pub-019
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function slugMatches(object $objectService, CatalogSlugQuery $query): array {
		$searchSlug = $this->normaliseSlug(text: $query->slug);
		if ($searchSlug === '') {
			return [];
		}

		$matches = [];
		foreach (self::slugScopes(query: $query, slug: $searchSlug) as $self) {
			array_push($matches, ...$this->slugMatchesIn(objectService: $objectService, self: $self));

			// Two matches already make the slug ambiguous: skip the remaining
			// register x schema searches.
			if (count($matches) > 1) {
				return $matches;
			}
		}

		return $matches;
	}//end slugMatches()

	/**
	 * The slug searches to make: one per register and schema of the catalogue, in that order.
	 *
	 * @param CatalogSlugQuery $query The identifier from the URL and the catalogue scope.
	 * @param string           $slug  The normalised slug.
	 *
	 * @return list<array{slug: string, register: mixed, schema: mixed}> The `@self` filters to search with.
	 */
	private static function slugScopes(CatalogSlugQuery $query, string $slug): array {
		$scopes = [];
		foreach ($query->registers as $register) {
			foreach ($query->schemas as $schema) {
				$scopes[] = ['slug' => $slug, 'register' => $register, 'schema' => $schema];
			}
		}

		return $scopes;
	}//end slugScopes()

	/**
	 * The objects with this slug in one register and schema, at most two (only 0 / 1 / more is needed to decide).
	 *
	 * @param object                                              $objectService OpenRegister's object service.
	 * @param array{slug: string, register: mixed, schema: mixed} $self          The slug, register and schema.
	 *
	 * @return array<int, mixed> The matches.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function slugMatchesIn(object $objectService, array $self): array {
		$found = $objectService->searchObjects(
			query: ['@self' => $self, '_limit' => 2],
			_rbac: true,
			_multitenancy: false,
		);
		if (is_array($found) === false) {
			return [];
		}

		return array_values($found);
	}//end slugMatchesIn()

	/**
	 * Log the publications an ambiguous slug matched.
	 *
	 * @param CatalogSlugQuery $query The identifier from the URL and the catalogue scope.
	 * @param list<object> $matches The publications it matched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-slug-held-by-more-than-one-publication-in-a-catalogue-must-be-refused-pub-019
	 */
	private function logAmbiguousSlug(CatalogSlugQuery $query, array $matches): void {
		$uuids = array_map(
			static fn ($match): string => (string)$match->getUuid(),
			$matches
		);
		$this->logger->warning(
			sprintf(
				'[PublicationsController] Slug "%s" is ambiguous in catalog %s: matches publications %s',
				$query->slug,
				$query->catalogSlug,
				implode(', ', $uuids)
			),
			['slug' => $query->slug, 'catalogSlug' => $query->catalogSlug, 'uuids' => $uuids]
		);
	}//end logAmbiguousSlug()

	/**
	 * Normalise a URL id the way OpenRegister normalises a stored slug.
	 *
	 * Mirrors OpenRegister's `MetadataHydrationHandler::createSlug()` plus the
	 * 255-character column cut of `ObjectSlugHandler::candidate()`: lowercase,
	 * spaces and underscores to hyphens, everything outside a-z, 0-9 and hyphen
	 * dropped, hyphen runs collapsed, edge hyphens trimmed.
	 *
	 * @param string $text The identifier from the URL.
	 *
	 * @return string The normalised slug, empty when nothing is left.
	 */
	private function normaliseSlug(string $text): string {
		$slug = strtolower(trim($text));
		$slug = str_replace([' ', '_'], '-', $slug);
		$slug = (string)preg_replace('/[^a-z0-9\-]/', '', $slug);
		$slug = (string)preg_replace('/-+/', '-', $slug);
		$slug = trim($slug, '-');

		return substr($slug, 0, 255);
	}//end normaliseSlug()

	/**
	 * Implements a preflighted CORS response for OPTIONS requests.
	 *
	 * @return Response The CORS response
	 *
	 * @spec openspec/specs/cross-origin-api-access/spec.md#requirement-answer-cors-preflight-requests-on-public-api-controllers-cor-001
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		// Determine the origin via the same allowlist-aware resolver used elsewhere
		// so we never reflect an arbitrary caller-supplied Origin (#735).
		$response = new Response();
		$this->addAllowedOriginHeaders(response: $response);
		$response->addHeader('Access-Control-Allow-Methods', $this->cors->methods);
		$response->addHeader('Access-Control-Max-Age', (string)$this->cors->maxAge);
		$response->addHeader('Access-Control-Allow-Headers', $this->cors->allowedHeaders);
		$response->addHeader('Access-Control-Allow-Credentials', 'false');

		return $response;
	}//end preflightedCors()

	/**
	 * Retrieve all publications from this catalog with catalog filtering.
	 *
	 * This method bypasses ALL middleware and calls ObjectService directly for maximum performance.
	 * Filters by catalog's schemas and registers as well as published=true.
	 *
	 * @param string $catalogSlug The slug of the catalog to retrieve publications from
	 *
	 * @return JSONResponse JSON response containing publications, pagination info, and optionally facets
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-2
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function index(string $catalogSlug): JSONResponse {
		try {
			$this->negotiateLanguage();
			return $this->withCors(response: $this->catalogIndex(catalogSlug: $catalogSlug));
		} catch (\Exception $e) {
			// Public endpoint — log exception details server-side only and return a
			// generic error body to the caller (#735); never leak raw $e->getMessage().
			$this->logger->error(
				'[PublicationsController::index] Failed to retrieve publications',
				['catalogSlug' => $catalogSlug, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]
			);
			return $this->withCors(response: new JSONResponse(['error' => $this->l10n->t('Internal server error')], 500));
		}//end try

	}//end index()

	/**
	 * The publications of one catalogue, without the CORS headers.
	 *
	 * @param string $catalogSlug The catalogue slug.
	 *
	 * @return JSONResponse The publications, the empty envelope, or a 404.
	 *
	 * @throws \Exception When the catalogue or its publications cannot be read.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CatalogScopeIds::forCatalog() is a pure function over the catalog.
	 * @spec openspec/specs/publications/spec.md
	 */
	private function catalogIndex(string $catalogSlug): JSONResponse {
		$catalog = $this->catalogiService->getCatalogBySlug($catalogSlug);
		if ($catalog === null) {
			return new JSONResponse(['error' => $this->l10n->t('Catalog not found')], 404);
		}

		// WOO-580: keep a schema without `authorization.read` rules out of the
		// ANONYMOUS scope (SCH-PFTS-CAT-002). `/api/search` drops the same
		// schemas but, since WOO-578, for every caller; here it is
		// anonymous-only by design. What that keeps out — and why it is not
		// the `bypass => true` case it is easy to mistake it for — is spelled
		// out on {@see PublicationQueryService::dropSchemasWithoutReadRules()}.
		// Guarding the catalog covers this route and the scope it hands to the
		// query builder and the object lookups.
		$catalog = $this->queryService->applyCatalogReadRuleGuard(catalog: $catalog);

		// No schema left means nothing an anonymous caller may read here. An
		// unset scope would make OpenRegister search every magic table, so the
		// empty envelope is answered instead of falling through.
		if (CatalogScopeIds::forCatalog(catalog: $catalog)['schemas'] === []) {
			return $this->emptyCatalogEnvelope(catalog: $catalog, catalogSlug: $catalogSlug);
		}

		return $this->catalogPublications(catalog: $catalog, catalogSlug: $catalogSlug);
	}//end catalogIndex()

	/**
	 * The empty list answer for a catalogue whose read-rule guard left no schema.
	 *
	 * @param array<string, mixed> $catalog The guarded catalogue.
	 * @param string $catalogSlug The slug from the URL.
	 *
	 * @return JSONResponse The empty envelope, with CORS and cache headers.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppliedFilters::forResponse() is a pure fail-closed reader.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	private function emptyCatalogEnvelope(array $catalog, string $catalogSlug): JSONResponse {
		$this->logger->warning(
			'[PublicationsController::index] Empty catalog scope after the read-rule guard — returning an empty envelope',
			['catalogSlug' => $catalogSlug]
		);

		$about = $this->catalogAbout(catalog: $catalog, catalogSlug: $catalogSlug);
		$about['schemas'] = [];
		$filters = AppliedFilters::forResponse(appliedFilters: $this->appliedFilters);
		$response = new JSONResponse(['results' => [], 'total' => 0, '@catalog' => $about, 'appliedFilters' => $filters], 200);
		$this->addCorsHeaders(response: $response);

		return $this->cacheableForCaller(response: $response);
	}//end emptyCatalogEnvelope()

	/**
	 * The `@catalog` block of a list answer: slug, title, schemas and registers.
	 *
	 * @param array<string, mixed> $catalog The guarded catalogue.
	 * @param string $catalogSlug The slug from the URL.
	 *
	 * @return array<string, mixed> The block.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function catalogAbout(array $catalog, string $catalogSlug): array {
		return [
			'slug' => $catalogSlug,
			'title' => ($catalog['title'] ?? ''),
			'schemas' => ($catalog['schemas'] ?? []),
			'registers' => ($catalog['registers'] ?? []),
		];

	}//end catalogAbout()

	/**
	 * Search a catalogue's publications under the caller's read rules and answer the page.
	 *
	 * Visibility is governed by OpenRegister RBAC (`_rbac: true`): the
	 * publication schema grants the public group read only when
	 * publicationDate <= now, so anonymous callers see only live publications.
	 *
	 * @param array<string, mixed> $catalog The guarded catalogue.
	 * @param string $catalogSlug The slug from the URL.
	 *
	 * @return JSONResponse The page, with the catalogue, its resolved schemas and registers, CORS and cache headers.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppliedFilters::forResponse() is a pure fail-closed reader.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	private function catalogPublications(array $catalog, string $catalogSlug): JSONResponse {
		$objectService = $this->getObjectService();
		$params = $this->publicListParams();
		$searchQuery = $this->queryService->buildCatalogSearchQuery(catalog: $catalog, queryParams: $params, objectService: $objectService);
		$found = $objectService->searchObjectsPaginated(query: $searchQuery, _rbac: true, _multitenancy: false);
		$result = $this->withStates(result: $this->publicPage(result: $found));

		$result['@catalog'] = $this->catalogAbout(catalog: $catalog, catalogSlug: $catalogSlug);
		$resolved = $this->queryService->resolveSchemaAndRegisterObjects($catalog);
		$result['@self'] = array_merge(($result['@self'] ?? []), ['schemas' => $resolved['schemas'], 'registers' => $resolved['registers']]);
		$result['appliedFilters'] = AppliedFilters::forResponse(appliedFilters: $this->appliedFilters);

		$response = new JSONResponse($result, 200);
		$this->addCorsHeaders(response: $response);
		$this->addLanguageHeaders(response: $response);

		return $this->cacheableForCaller(response: $response);
	}//end catalogPublications()

	/**
	 * The request parameters of a list read, with any extend narrowed to the public allowlist.
	 *
	 * Anonymous callers cannot traverse to unrelated objects through arbitrary
	 * extend targets (#732): a given `extend` or `_extend` is replaced by the
	 * sanitised `_extend`.
	 *
	 * @return array<string, mixed> The parameters for the query builder.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function publicListParams(): array {
		$requestParams = $this->request->getParams();
		if (empty($requestParams['extend']) === true && empty($requestParams['_extend']) === true) {
			return $requestParams;
		}

		$safeExtend = $this->publicExtendFromRequest();
		unset($requestParams['extend'], $requestParams['_extend']);
		$requestParams['_extend'] = $safeExtend;

		return $requestParams;
	}//end publicListParams()

	/**
	 * A search page with empty values stripped from each result, unless `_empty=true` asks to keep them.
	 *
	 * @param array<string, mixed> $result The search page.
	 *
	 * @return array<string, mixed> The page.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function withoutEmptyValues(array $result): array {
		$includeEmpty = filter_var(
			value: $this->request->getParam(key: '_empty', default: false),
			filter: FILTER_VALIDATE_BOOLEAN
		);
		if ($includeEmpty === true || is_array($result['results'] ?? null) === false) {
			return $result;
		}

		$result['results'] = array_map(
			callback: fn ($item) => $this->withoutEmptyItemValues(item: $item),
			array: $result['results']
		);

		return $result;
	}//end withoutEmptyValues()

	/**
	 * An anonymous caller's view of one rendered publication under the configured published collections.
	 *
	 * A signed-in caller, or a type no published collection covers, gets the
	 * rendered publication unchanged. A covered record that fails its
	 * collection's conditions is not public (null); otherwise only its
	 * collection's anonymous set is present, beside `id` and `@self`.
	 *
	 * @param mixed $result The rendered publication.
	 *
	 * @return mixed The view, or null when the record is not public.
	 *
	 * @throws \OCA\OpenCatalogi\Service\Publication\UnreadableRuleException When the configuration cannot be read; the read
	 *                                                                     then fails rather than serving the record.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
	 */
	private function anonymousView(mixed $result): mixed {
		if (is_array($result) === false || $this->queryService->isAnonymous() === false) {
			return $result;
		}

		return $this->container->get(PublishedRecordViewInterface::class)->view(record: $result);

	}//end anonymousView()

	/**
	 * Add the one server-computed `state` to every row for a signed-in caller (REQ-PLC-002).
	 *
	 * The editor list shows draft, in review, approved, scheduled, public, withdrawn or
	 * archived from this value and never computes it in the browser. An anonymous caller
	 * only ever sees public rows, so its page is left exactly as it was.
	 *
	 * @param array<string, mixed> $result The page.
	 *
	 * @return array<string, mixed> The page, each row with its `state`.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-the-state-of-a-publication-is-one-value-the-server-computes-req-plc-002
	 */
	private function withStates(array $result): array {
		$states = $this->pageStates(result: $result);
		if ($states === null) {
			return $result;
		}

		foreach ($result['results'] as $index => $row) {
			if (is_array($row) === true) {
				$result['results'][$index]['state'] = $states->stateOf(publication: $row);
			}
		}

		return $result;
	}//end withStates()

	/**
	 * The state service for a page of rows, or null when the page is not one or the caller is anonymous.
	 *
	 * @param array<string, mixed> $result The page.
	 *
	 * @return PublicationStateServiceInterface|null The service, if the page needs states and it is available
	 */
	private function pageStates(array $result): ?PublicationStateServiceInterface {
		if (is_array($result['results'] ?? null) === false || $this->queryService->isAnonymous() === true) {
			return null;
		}

		return $this->publicationStateService();
	}//end pageStates()

	/**
	 * The publication state service, or null when the container cannot provide it.
	 *
	 * @return PublicationStateServiceInterface|null The service, if available
	 */
	private function publicationStateService(): ?PublicationStateServiceInterface {
		try {
			$states = $this->container->get(PublicationStateServiceInterface::class);
		} catch (\Throwable $e) {
			return null;
		}

		if ($states instanceof PublicationStateServiceInterface) {
			return $states;
		}

		return null;
	}//end publicationStateService()

	/**
	 * A page of publications as the caller may read it: without empty values, then under the published collections.
	 *
	 * @param array<string, mixed> $result The search result.
	 *
	 * @return array<string, mixed> The page.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
	 */
	private function publicPage(array $result): array {
		return $this->anonymousResults(result: $this->withoutEmptyValues(result: $result));

	}//end publicPage()

	/**
	 * An anonymous caller's view of a page of publications under the configured published collections.
	 *
	 * Records a covering collection does not publish leave the page, and the
	 * total drops by as many; the rest carry only their collection's anonymous
	 * set. A signed-in caller gets the page unchanged.
	 *
	 * @param array<string, mixed> $result The search result, with `results` and `total`.
	 *
	 * @return array<string, mixed> The result as an anonymous reader may read it.
	 *
	 * @throws \OCA\OpenCatalogi\Service\Publication\UnreadableRuleException When the configuration cannot be read.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
	 * @SuppressWarnings(PHPMD.StaticAccess) UnlistedPublications::withoutUnlisted() is a pure filter.
	 */
	private function anonymousResults(array $result): array {
		if (is_array($result['results'] ?? null) === false || $this->queryService->isAnonymous() === false) {
			return $result;
		}

		// REQ-PLC-006: an anonymous list never carries an unlisted publication; its own link still opens it.
		$result = UnlistedPublications::withoutUnlisted(page: $result);

		$views = $this->container->get(PublishedRecordViewInterface::class)->viewList(records: array_values($result['results']));
		if (is_numeric($result['total'] ?? null) === true) {
			$result['total'] = max(0, ((int)$result['total'] - (count($result['results']) - count($views))));
		}

		$result['results'] = $views;

		return $result;

	}//end anonymousResults()

	/**
	 * One search result as an array without empty values; anything else unchanged.
	 *
	 * An entity is serialised before its empty values are stripped.
	 *
	 * @param mixed $item The result.
	 *
	 * @return mixed The stripped result.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function withoutEmptyItemValues(mixed $item): mixed {
		if (is_array($item) === false && method_exists(object_or_class: $item, method: 'jsonSerialize') === true) {
			$item = $item->jsonSerialize();
		}

		if (is_array($item) === true) {
			// REQ-PRS-003: only public source identifiers on the public list.
			$item = (new PublicationLinkRules())->withPublicSourceIdentifiers(publication: $item);
			return $this->queryService->getEmptyValuePruner()->stripEmptyValues(data: $item);
		}

		return $item;
	}//end withoutEmptyItemValues()

	/**
	 * Retrieve a specific publication by its ID with catalog validation.
	 *
	 * This method bypasses ALL middleware and calls ObjectService directly for maximum performance.
	 * Validates that the object belongs to the specified catalog's schemas and registers.
	 *
	 * @param string $catalogSlug The slug of the catalog
	 * @param string $id The ID of the publication to retrieve
	 *
	 * @return Response The publication as JSON, or for a dataset IRI asked for RDF or HTML its graph or a redirect
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/specs/publications/spec.md#requirement-slug-resolution-must-be-backwards-compatible-pub-020
	 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-4
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function show(string $catalogSlug, string $id): Response {
		try {
			$this->negotiateLanguage();
			$catalog = $this->guardedCatalog(catalogSlug: $catalogSlug);
			if ($catalog === null) {
				return $this->withCors(response: $this->catalogNotFound(catalogSlug: $catalogSlug));
			}

			return $this->withCors(response: $this->showGuardedCatalog(catalog: $catalog, request: ['catalogSlug' => $catalogSlug, 'id' => $id]));
		} catch (\Exception $e) {
			return $this->withCors(response: $this->showFailed(exception: $e, context: ['id' => $id, 'catalogSlug' => $catalogSlug]));
		}//end try

	}//end show()

	/**
	 * The answer for one publication of a guarded catalog: a dereferenced dataset, or the publication read.
	 *
	 * @param array                                  $catalog The guarded catalog
	 * @param array{catalogSlug: string, id: string} $request The catalog slug and the publication id or slug
	 *
	 * @return Response The answer
	 */
	private function showGuardedCatalog(array $catalog, array $request): Response {
		$dereferenced = $this->dereferencedDataset(catalog: $catalog, request: $request);
		if ($dereferenced !== null) {
			return $dereferenced;
		}

		$read = $this->publicationRead(catalog: $catalog, request: $request);

		return $this->showPublication(read: $read);
	}//end showGuardedCatalog()

	/**
	 * The read of one publication of a guarded catalog: its id inside the
	 * catalog's registers and schemas, with the object service and the
	 * public extends the request asks for.
	 *
	 * @param array<string, mixed>                   $catalog The guarded catalog.
	 * @param array{catalogSlug: string, id: string} $request The catalog slug and the publication id.
	 *
	 * @return PublicationRead The read.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publicationRead(array $catalog, array $request): PublicationRead {
		$query = new CatalogSlugQuery(
			slug: $request['id'],
			catalogSlug: $request['catalogSlug'],
			registers: $this->normaliseIdList(raw: $catalog['registers'] ?? []),
			schemas: $this->normaliseIdList(raw: $catalog['schemas'] ?? [])
		);

		return new PublicationRead(
			catalog: $catalog,
			query: $query,
			objectService: $this->getObjectService(),
			extend: $this->publicExtendFromRequest()
		);
	}//end publicationRead()

	/**
	 * The dataset IRI's own answer when the Accept header asks for RDF or HTML (REQ-DCC-003).
	 *
	 * The dataset IRI of the DCAT feed is this route. Turtle and RDF/XML answer the
	 * DCAT graph, HTML redirects to the publication page. An explicit `?format=`
	 * and every other Accept header, JSON-LD included (schema.org, SDD-001), keep
	 * the publication answer.
	 *
	 * @param array<string, mixed> $catalog The guarded catalogue.
	 * @param array{catalogSlug: string, id: string} $request The catalogue slug and the publication id from the URL.
	 *
	 * @return Response|null The answer, or null to answer the publication as before.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) DcatNegotiation::preferred() is a pure reading of the Accept header.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
	 */
	private function dereferencedDataset(array $catalog, array $request): ?Response {
		$kind = DcatNegotiation::preferred(accept: $this->request->getHeader('Accept'));
		if ($kind === null || (string)$this->request->getParam('format', '') !== '') {
			return null;
		}

		$response = $this->container->get(DcatDereferenceInterface::class)->answer(catalog: $catalog, catalogSlug: $request['catalogSlug'], id: $request['id'], kind: $kind);
		$this->addCorsHeaders(response: $response);

		return $response;
	}//end dereferencedDataset()

	/**
	 * The catalog of a slug with the anonymous read-rule guard applied.
	 *
	 * @param string $catalogSlug The catalog slug
	 *
	 * @return array|null The guarded catalog, or null when the slug names none
	 */
	private function guardedCatalog(string $catalogSlug): ?array {
		$catalog = $this->catalogiService->getCatalogBySlug($catalogSlug);
		if ($catalog === null) {
			return null;
		}

		// WOO-580: keep a schema without `authorization.read` rules out of the
		// ANONYMOUS scope (SCH-PFTS-CAT-002). `/api/search` drops the same
		// schemas but, since WOO-578, for every caller; here it is
		// anonymous-only by design. What that keeps out — and why it is not
		// the `bypass => true` case it is easy to mistake it for — is spelled
		// out on {@see PublicationQueryService::dropSchemasWithoutReadRules()}.
		// Guarding the catalog covers this route and the scope it hands to the
		// query builder and the object lookups.
		return $this->queryService->applyCatalogReadRuleGuard(catalog: $catalog);
	}//end guardedCatalog()

	/**
	 * The 404 answer for a catalogue slug that resolves to no catalogue.
	 *
	 * @param string $catalogSlug The slug from the URL.
	 *
	 * @return JSONResponse The 404 answer.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function catalogNotFound(string $catalogSlug): JSONResponse {
		return new JSONResponse(
			[
				'error' => $this->l10n->t('Catalog not found'),
				'message' => $this->l10n->t('The catalog "%s" does not exist.', [$catalogSlug]),
				'catalogSlug' => $catalogSlug,
			],
			404
		);

	}//end catalogNotFound()

	/**
	 * The 404 answer for a publication that is missing or not accessible in the catalogue.
	 *
	 * @param CatalogSlugQuery $query The id from the URL and the catalogue.
	 *
	 * @return JSONResponse The 404 answer.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function publicationNotAccessible(CatalogSlugQuery $query): JSONResponse {
		return new JSONResponse(
			[
				'error' => $this->l10n->t('Publication not found'),
				'message' => $this->l10n->t(
					'The publication with ID "%s" does not exist or is not accessible.',
					[$query->slug]
				),
				'id' => $query->slug,
				'catalogSlug' => $query->catalogSlug,
			],
			404
		);

	}//end publicationNotAccessible()

	/**
	 * The answer for a detail read that threw: a 404 for a missing row, else a logged 500.
	 *
	 * The 500 body is generic; the exception details go to the server log only (#735).
	 *
	 * @param \Exception $exception The exception.
	 * @param array{id: string, catalogSlug: string} $context The id and the catalogue slug from the URL.
	 *
	 * @return JSONResponse The 404 or 500 answer.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function showFailed(\Exception $exception, array $context): JSONResponse {
		if ($exception instanceof DoesNotExistException) {
			return new JSONResponse($this->publicationNotFound(context: $context) + ['exception' => 'DoesNotExistException'], 404);
		}

		$this->logger->error(
			'[PublicationsController::show] Failed to retrieve publication',
			$context + ['error' => $exception->getMessage(), 'trace' => $exception->getTraceAsString()]
		);
		return new JSONResponse(
			['error' => $this->l10n->t('Internal server error'), 'hint' => $this->l10n->t('Check server logs for more details.')],
			500
		);

	}//end showFailed()

	/**
	 * The sanitised public extend list from the `extend` or `_extend` request parameter.
	 *
	 * A comma-separated string is split and any other non-list value is wrapped,
	 * then the '@self.' allowlist and the breadth cap apply (#732).
	 *
	 * @return array<string> The sanitised extend list.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function publicExtendFromRequest(): array {
		$requestParams = $this->request->getParams();
		$extend = ($requestParams['extend'] ?? $requestParams['_extend'] ?? []);
		if (is_string($extend) === true) {
			$extend = array_map('trim', explode(',', $extend));
		} elseif (is_array($extend) === false) {
			$extend = [$extend];
		}

		return $this->sanitizePublicExtend(extend: $extend);
	}//end publicExtendFromRequest()

	/**
	 * Find the publication of a detail read and answer with it, with the tombstone of a withdrawn one (410), or with the 404.
	 *
	 * @param PublicationRead $read The detail read.
	 *
	 * @return JSONResponse The publication, the tombstone, or the 404.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-2.2
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function showPublication(PublicationRead $read): JSONResponse {
		$this->logLookup(read: $read);
		$found = $this->findPublication(read: $read);
		if ($found === null) {
			return $this->unfoundAnswer(read: $read);
		}

		return $this->answerFound(read: $read, found: $found);
	}//end showPublication()

	/**
	 * Log, at debug level, the publication lookup about to run.
	 *
	 * @param PublicationRead $read The read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function logLookup(PublicationRead $read): void {
		$this->logger->debug(
			'[PublicationsController::show] Attempting to find publication',
			[
				'id' => $read->query->slug,
				'catalogSlug' => $read->query->catalogSlug,
				'catalog' => $read->catalog,
				'extend' => $read->extend,
				'rbac' => false,
				'multi' => false,
			]
		);
	}//end logLookup()

	/**
	 * The answer when the public lookup found nothing: a signed-in reader's own
	 * read, else the tombstone of a withdrawn publication, else the 404.
	 *
	 * @param PublicationRead $read The read.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function unfoundAnswer(PublicationRead $read): JSONResponse {
		$trusted = $this->signedInRead(read: $read);
		if ($trusted !== null) {
			return $trusted;
		}

		$tombstone = $this->tombstoneRead(read: $read);
		if ($tombstone !== null) {
			return $tombstone;
		}

		$this->logger->warning(
			'[PublicationsController::show] Object not found in any register/schema',
			['id' => $read->query->slug, 'catalogSlug' => $read->query->catalogSlug]
		);
		return $this->publicationNotAccessible(query: $read->query);
	}//end unfoundAnswer()

	/**
	 * The tombstone of a withdrawn publication, answered 410, or null for the 404 (REQ-PWA-002).
	 *
	 * Asked only on a miss. {@see PublicationTombstone::tombstone()} reads as the
	 * system whether the publication was withdrawn and answers only the
	 * withdrawal; anything that fails keeps the 404, so a lookup error never
	 * reveals more than the plain miss.
	 *
	 * @param PublicationRead $read The detail read.
	 *
	 * @return JSONResponse|null The 410 answer, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-2.2
	 */
	private function tombstoneRead(PublicationRead $read): ?JSONResponse {
		$tombstone = null;
		try {
			$tombstones = $this->container->get(PublicationTombstone::class);
			if ($tombstones instanceof PublicationTombstone === true) {
				$tombstone = $tombstones->tombstone(query: $read->query);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('[PublicationsController::show] The tombstone lookup failed: ' . $e->getMessage());
		}

		if ($tombstone === null) {
			return null;
		}

		return new TombstoneResponse(tombstone: $tombstone);
	}//end tombstoneRead()

	/**
	 * The trusted read of a publication for signed-in readers (REQ-PSR-003).
	 *
	 * Only on a miss, and only for a request that carries a feed consumer key
	 * (`Authorization: Bearer oc_...`): {@see SignedInReadService::read()} checks
	 * the key, its catalogue, `actForSignedInReaders` and the reader's level in
	 * `X-Reader-Assurance`, reads the one object with RBAC off and audits the
	 * read. The answer carries `Cache-Control: private, no-store`, so no shared
	 * cache serves it to an anonymous reader. Any refusal returns null, and the
	 * caller answers the same 404 as for a missing publication.
	 *
	 * @param PublicationRead $read The detail read.
	 *
	 * @return JSONResponse|null The publication, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
	 */
	private function signedInRead(PublicationRead $read): ?JSONResponse {
		if (preg_match('/^Bearer\s+(oc_\S+)$/i', trim($this->request->getHeader('Authorization')), $match) !== 1) {
			return null;
		}

		$object = $this->signedInObject(read: $read, key: $match[1]);
		if ($object === null) {
			return null;
		}

		$response = $this->answerFound(read: $read, found: new FoundPublication(object: $object, publicationId: (string)$object->getUuid()));
		$response->addHeader('Cache-Control', 'private, no-store');

		return $response;
	}//end signedInRead()

	/**
	 * The publication a signed-in key may read, or null when it may read none.
	 *
	 * @param PublicationRead $read The publication read
	 * @param string          $key  The signed-in key from the Authorization header
	 *
	 * @return mixed The object, or null
	 */
	private function signedInObject(PublicationRead $read, string $key): mixed {
		$catalogId = (string)($read->catalog['id'] ?? ($read->catalog['@self']['id'] ?? ''));

		return $this->container->get(SignedInReadService::class)->read(
			catalogId: $catalogId,
			registers: $read->query->registers,
			schemas: $read->query->schemas,
			id: $read->query->slug,
			key: $key,
			level: $this->request->getHeader(SignedInReadService::ASSURANCE_HEADER)
		);
	}//end signedInObject()

	/**
	 * Find a publication by UUID, then by slug, inside the catalogue scope.
	 *
	 * A catalogue without registers or schemas has no safe namespace to search,
	 * so nothing is found in it (#733, #734). The slug lookup (#1592) runs only
	 * when the UUID lookup found nothing, so a UUID URL is answered as before.
	 *
	 * @param PublicationRead $read The detail read.
	 *
	 * @return FoundPublication|null The publication, or null.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-slug-resolution-must-be-backwards-compatible-pub-020
	 */
	private function findPublication(PublicationRead $read): ?FoundPublication {
		$query = $read->query;
		if (empty($query->registers) === true || empty($query->schemas) === true) {
			return null;
		}

		$object = $this->findByUuidInCatalogScope(objectService: $read->objectService, query: $query);
		if ($object !== null) {
			return new FoundPublication(object: $object, publicationId: $query->slug);
		}

		$object = $this->findBySlugInCatalogScope(objectService: $read->objectService, query: $query);
		if ($object === null) {
			return null;
		}

		// Everything downstream (withheld list, view counter) keys on the
		// publication UUID, not on the slug the URL carried.
		return new FoundPublication(object: $object, publicationId: (string)$object->getUuid());
	}//end findPublication()

	/**
	 * Find a publication by UUID in each register × schema of the catalogue, then by its location.
	 *
	 * The lookup searches with a UUID filter instead of find(), because find()
	 * has a `deleted IS NULL` condition that fails on objects with `deleted: []`.
	 * The location fallback is constrained to the catalogue's registers and
	 * schemas, so it never scans every magic table on the platform (#733, #734).
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param CatalogSlugQuery $query The UUID from the URL and the catalogue scope.
	 *
	 * @return object|null The publication, or null.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function findByUuidInCatalogScope(object $objectService, CatalogSlugQuery $query): ?object {
		foreach ($query->registers as $register) {
			foreach ($query->schemas as $schema) {
				$objects = $this->searchByUuid(
					objectService: $objectService,
					self: ['uuid' => $query->slug, 'register' => $register, 'schema' => $schema]
				);
				if (empty($objects) === false) {
					return $objects[0];
				}
			}
		}

		return $this->findByUuidAtLocation(objectService: $objectService, query: $query);
	}//end findByUuidInCatalogScope()

	/**
	 * Find a publication by UUID in the register and schema its location lookup names.
	 *
	 * The location lookup only considers the catalogue's registers and schemas.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param CatalogSlugQuery $query The UUID from the URL and the catalogue scope.
	 *
	 * @return object|null The publication, or null.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function findByUuidAtLocation(object $objectService, CatalogSlugQuery $query): ?object {
		$location = $this->queryService->findObjectLocation(uuid: $query->slug, allowedRegisters: $query->registers, allowedSchemas: $query->schemas);
		if ($location === null) {
			return null;
		}

		$objects = $this->searchByUuid(
			objectService: $objectService,
			self: ['uuid' => $query->slug, 'register' => $location['register'], 'schema' => $location['schema']]
		);
		if (empty($objects) === true) {
			return null;
		}

		return $objects[0];
	}//end findByUuidAtLocation()

	/**
	 * Search one register and schema for a UUID, under the caller's read rules.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param array<string, mixed> $self The `@self` filter: uuid, register and schema.
	 *
	 * @return mixed What the search answered.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function searchByUuid(object $objectService, array $self): mixed {
		return $objectService->searchObjects(
			query: ['@self' => $self],
			_rbac: true,
			_multitenancy: false,
		);

	}//end searchByUuid()

	/**
	 * Answer with a found publication once it is proven to sit in the catalogue scope.
	 *
	 * Visibility is governed by OpenRegister RBAC: the searches run with
	 * `_rbac: true`, so an anonymous caller never receives an unpublished
	 * publication. The resolved object's register and schema MUST belong to the
	 * catalogue's scope (#733), or `/api/{anyCatalogSlug}/{anyUuid}` would
	 * answer objects of unrelated catalogues.
	 *
	 * @param PublicationRead $read The detail read.
	 * @param FoundPublication $found The publication found.
	 *
	 * @return JSONResponse The publication, or the 404.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function answerFound(PublicationRead $read, FoundPublication $found): JSONResponse {
		$object = $found->object;
		$this->logger->debug(
			'[PublicationsController::show] Object found successfully',
			['id' => $read->query->slug, 'objectId' => $object->getId(), 'schema' => $object->getSchema(), 'register' => $object->getRegister()]
		);

		if ($this->inCatalogScope(read: $read, object: $object) === false) {
			return $this->publicationNotAccessible(query: $read->query);
		}

		return $this->renderedPublication(read: $read, found: $found);
	}//end answerFound()

	/**
	 * Whether a found object's register and schema belong to the catalogue scope, logging a miss.
	 *
	 * @param PublicationRead $read The detail read.
	 * @param object $object The found object.
	 *
	 * @return bool True when the object sits in the catalogue scope.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function inCatalogScope(PublicationRead $read, object $object): bool {
		if ($this->objectMatchesCatalogScope(object: $object, query: $read->query) === true) {
			return true;
		}

		$context = ['id' => $read->query->slug, 'catalogSlug' => $read->query->catalogSlug];
		$context += ['objectRegister' => $object->getRegister(), 'objectSchema' => $object->getSchema()];
		$this->logger->warning('[PublicationsController::show] Object outside catalog scope', $context);
		return false;
	}//end inCatalogScope()

	/**
	 * A rendered publication with its public and officer pages computed now.
	 *
	 * The stored values were computed when it was created; a setting changed
	 * since then shows here at once (REQ-PTS-001). Only an object of the
	 * publication schema carries them. When they cannot be computed the stored
	 * values are answered.
	 *
	 * @param array<string, mixed> $result The rendered publication.
	 * @param object               $object The publication entity.
	 *
	 * @return array<string, mixed> The publication.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	private function withFreshLinks(array $result, object $object): array {
		$schema = (string)($this->appConfig?->getValueString('opencatalogi', 'publication_schema', '') ?? '');
		if ($schema === '' || (string)$object->getSchema() !== $schema) {
			return $result;
		}

		try {
			$links = $this->container->get(PublicationLinks::class)->for(uuid: (string)$object->getUuid(), schema: $schema);
		} catch (\Throwable $e) {
			$this->logger->warning('[PublicationsController::show] The publication pages could not be computed: ' . $e->getMessage());
			return $result;
		}

		return array_merge($result, $links);
	}//end withFreshLinks()

	/**
	 * Render a publication with the sanitised extend list and answer it as JSON or schema.org JSON-LD.
	 *
	 * A catalogue that opted in shows what was withheld and why
	 * (REQ-PDP-004 / REQ-WDW-003). The answer carries the CORS headers and is
	 * counted as a view (ANA-001).
	 *
	 * @param PublicationRead $read The detail read.
	 * @param FoundPublication $found The publication found.
	 *
	 * @return JSONResponse The publication.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/specs/structured-data-discoverability/spec.md
	 */
	private function renderedPublication(PublicationRead $read, FoundPublication $found): JSONResponse {
		$result = $this->rendered(read: $read, found: $found);
		if ($result === null) {
			return $this->publicationNotAccessible(query: $read->query);
		}

		// REQ-PRS-003: an internal source identifier never leaves on the public API.
		if (is_array($result) === true) {
			$result = (new PublicationLinkRules())->withPublicSourceIdentifiers(publication: $result);
		}

		$response = $this->publicationResponse(read: $read, rendered: ['found' => $found, 'result' => $result]);
		$this->addCorsHeaders(response: $response);
		$this->addLanguageHeaders(response: $response);

		$usage = new PublicationUsage(publicationId: $found->publicationId, kind: UsageCounterServiceInterface::KIND_VIEW, catalog: $read->query->catalogSlug);

		return $this->countedView(response: $response, usage: $usage);
	}//end renderedPublication()

	/**
	 * Answer a rendered publication as schema.org JSON-LD when the caller asks for it, else as plain JSON.
	 *
	 * @param PublicationRead                              $read     The detail read.
	 * @param array{found: FoundPublication, result: mixed} $rendered The publication found and the rendered publication.
	 *
	 * @return JSONResponse The response, without CORS or language headers yet.
	 *
	 * @spec openspec/specs/structured-data-discoverability/spec.md
	 */
	private function publicationResponse(PublicationRead $read, array $rendered): JSONResponse {
		if ($this->wantsSchemaOrg() === true) {
			return $this->schemaOrgResponse(read: $read, result: $rendered['result']);
		}

		return new JSONResponse($this->jsonPublication(read: $read, rendered: $rendered), 200);
	}//end publicationResponse()

	/**
	 * The JSON body of a rendered publication: fresh page links, what was
	 * withheld (when the catalogue opted in), its tables, relations and
	 * comment period.
	 *
	 * @param PublicationRead                               $read     The detail read.
	 * @param array{found: FoundPublication, result: mixed} $rendered The publication found and the rendered publication.
	 *
	 * @return mixed The body to answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/specs/publications/spec.md
	 */
	private function jsonPublication(PublicationRead $read, array $rendered): mixed {
		$found  = $rendered['found'];
		$result = $this->withFreshLinksAndWithheld(read: $read, rendered: $rendered);

		$result = $this->withTables(result: $result, where: ['catalogSlug' => $read->query->catalogSlug, 'publicationId' => $found->publicationId]);
		if (is_array($result) === true) {
			$result['relations'] = $this->relationsOf(read: $read, found: $found);
			$result = $this->withCommentPeriod(publication: $result);
		}

		return $result;
	}//end jsonPublication()

	/**
	 * A rendered publication with fresh page links and, when the catalogue opted in, what was withheld.
	 *
	 * @param PublicationRead                               $read     The detail read.
	 * @param array{found: FoundPublication, result: mixed} $rendered The publication found and the rendered publication.
	 *
	 * @return mixed The rendered publication.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function withFreshLinksAndWithheld(PublicationRead $read, array $rendered): mixed {
		$found  = $rendered['found'];
		$result = $rendered['result'];
		if (is_array($result) === true) {
			$result = $this->withFreshLinks(result: $result, object: $found->object);
		}

		if (($read->catalog['showWithheld'] ?? false) === true && is_array($result) === true) {
			$withheld = $this->container->get(WithheldFromPublicationInterface::class);
			$result = $withheld->addForCatalog(response: $result, catalog: $read->catalog, publicationId: $found->publicationId);
		}

		return $result;
	}//end withFreshLinksAndWithheld()

	/**
	 * The relations of a shown publication a reader may see (REQ-PRS-002).
	 *
	 * Without the relations reader the answer carries none, never an unguarded list.
	 *
	 * @param PublicationRead $read The detail read.
	 * @param FoundPublication $found The publication found.
	 *
	 * @return array<int, array<string, mixed>> The relations.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-the-public-response-carries-the-relations-a-reader-may-see-req-prs-002
	 */
	private function relationsOf(PublicationRead $read, FoundPublication $found): array {
		try {
			$relations = $this->container->get(PublicationRelations::class);
		} catch (\Throwable $e) {
			return [];
		}

		if ($relations instanceof PublicationRelations === false) {
			return [];
		}

		return $relations->forPublication(
			objectService: $read->objectService,
			publicationId: $found->publicationId,
			catalog: ['registers' => $read->query->registers, 'schemas' => $read->query->schemas, 'catalogSlug' => $read->query->catalogSlug]
		);
	}//end relationsOf()

	/**
	 * Add the publication's published tables, with their rows and dictionary URLs (REQ-ODT-003).
	 *
	 * A publication without tables, or a failing lookup, answers as before.
	 *
	 * @param mixed                                             $result The rendered publication.
	 * @param array{catalogSlug: string, publicationId: string} $where  The catalogue slug from the URL and the publication UUID.
	 *
	 * @return mixed The publication, with `tables` when it has any.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function withTables(mixed $result, array $where): mixed {
		if (is_array($result) === false || $this->tables === null) {
			return $result;
		}

		$tables = $this->publishedTables(tables: $this->tables, where: $where);
		if ($tables !== []) {
			$result['tables'] = $this->withViews(tables: $tables, where: $where);
		}

		return $result;
	}//end withTables()

	/**
	 * The published tables of a publication; none when the lookup fails, which is logged.
	 *
	 * @param PublishedTableServiceInterface                      $tables The published tables service.
	 * @param array{catalogSlug: string, publicationId: string} $where  The catalogue slug from the URL and the publication UUID.
	 *
	 * @return array<int, mixed> The tables, empty when there are none or the lookup failed.
	 */
	private function publishedTables(PublishedTableServiceInterface $tables, array $where): array {
		['catalogSlug' => $catalogSlug, 'publicationId' => $publicationId] = $where;
		try {
			return $tables->getListing()->tablesOf(publicationId: $publicationId, catalogSlug: $catalogSlug);
		} catch (\Throwable $e) {
			$this->logger->debug('[PublicationsController::show] Could not list the published tables', ['id' => $publicationId, 'error' => $e->getMessage()]);
			return [];
		}
	}//end publishedTables()

	/**
	 * The tables, each with its views and their data URLs (REQ-DSV-002).
	 *
	 * A view list that cannot be read leaves the tables as they are.
	 *
	 * @param array<int, array<string, mixed>>                  $tables The tables.
	 * @param array{catalogSlug: string, publicationId: string} $where  The catalogue and the publication.
	 *
	 * @return array<int, array<string, mixed>> The tables.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
	 */
	private function withViews(array $tables, array $where): array {
		if ($this->views === null) {
			return $tables;
		}

		try {
			return $this->views->withViews(tables: $tables, where: $where);
		} catch (\Throwable $e) {
			$this->logger->debug(
				'[PublicationsController::show] Could not list the dataset views',
				['id' => $where['publicationId'], 'error' => $e->getMessage()]
			);
			return $tables;
		}
	}//end withViews()

	/**
	 * The publication with the state of its comment period (REQ-PDP-003).
	 *
	 * @param array<string, mixed> $publication The rendered publication.
	 *
	 * @return array<string, mixed> The publication, unchanged when the period cannot be added.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-the-publication-carries-its-comment-period-s-state-req-pdp-003
	 */
	private function withCommentPeriod(array $publication): array {
		try {
			$periods = $this->container->get(PublicationCommentPeriodInterface::class);
		} catch (\Throwable $e) {
			return $publication;
		}

		if (($periods instanceof PublicationCommentPeriodInterface) === false) {
			return $publication;
		}

		return $periods->addTo(publication: $publication);
	}//end withCommentPeriod()

	/**
	 * The found publication rendered by OpenRegister, as the caller may read it.
	 *
	 * @param PublicationRead $read The detail read.
	 * @param FoundPublication $found The resolved publication.
	 *
	 * @return mixed The rendered publication, or null when an anonymous reader may not read it.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
	 */
	private function rendered(PublicationRead $read, FoundPublication $found): mixed {
		return $this->anonymousView(
			result: $read->objectService->renderEntity(
				entity: $found->object,
				selection: new RenderSelection(extend: $read->extend, filter: [], fields: [], unset: []),
				_rbac: true,
				_multitenancy: false,
			)
		);

	}//end rendered()

	/**
	 * The schema.org JSON-LD answer for a rendered publication (SDD-001/SDD-003).
	 *
	 * @param PublicationRead $read The detail read.
	 * @param array<string, mixed> $result The rendered publication.
	 *
	 * @return JSONResponse The JSON-LD answer.
	 *
	 * @spec openspec/specs/structured-data-discoverability/spec.md
	 */
	private function schemaOrgResponse(PublicationRead $read, array $result): JSONResponse {
		$node = $this->getSchemaOrgService()->buildPublicationNode(
			object: $result,
			catalog: $read->catalog,
			catalogSlug: $read->query->catalogSlug
		);
		$response = new JSONResponse($node, 200);
		$response->addHeader('Content-Type', 'application/ld+json');

		return $response;
	}//end schemaOrgResponse()

	/**
	 * Retrieve attachments/files of a publication.
	 *
	 * The recommended path for full attachment metadata. A publication's
	 * `@self.files` holds only file IDs unless the read asks for
	 * `_extend[]=@self.files`, and on a list that opt-in costs one file lookup
	 * per row; a consumer that needs the files of many publications reads this
	 * endpoint for the ones it shows (docs/features/public-api-files-extend.md).
	 *
	 * @param string $catalogSlug The slug of the catalog
	 * @param string $id Id of publication
	 *
	 * @return JSONResponse JSON response containing the requested attachments/files.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function attachments(string $catalogSlug, string $id): JSONResponse {

		try {
			$refusal = $this->refuseFileRead(catalogSlug: $catalogSlug, id: $id);
			if ($refusal !== null) {
				return $this->withCors(response: $refusal);
			}

			return $this->withCors(response: $this->cacheableForCaller(response: $this->describedAttachments(catalogSlug: $catalogSlug, id: $id)));
		} catch (\Exception $e) {
			$context = ['id' => $id, 'catalogSlug' => $catalogSlug, 'log' => '[PublicationsController::attachments] Failed to retrieve attachments'];
			return $this->withCors(response: $this->fileReadFailed(exception: $e, context: $context));
		}//end try

	}//end attachments()

	/**
	 * The attachment list with each document's id, metadata and links (REQ-PDP-002).
	 *
	 * Without the documents service the list is answered as the publication service gives it.
	 *
	 * @param string $catalogSlug The catalogue the list is read through.
	 * @param string $id The publication.
	 *
	 * @return JSONResponse The list.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/tasks.md#2.1
	 */
	private function describedAttachments(string $catalogSlug, string $id): JSONResponse {
		$response = $this->publicationService->attachments(id: $id);
		try {
			$documents = $this->container->get(PublicDocumentsInterface::class);
		} catch (\Throwable) {
			return $response;
		}

		if (($documents instanceof PublicDocumentsInterface) === false) {
			return $response;
		}

		return $documents->describe(response: $response, catalogSlug: $catalogSlug, publicationId: $id);
	}//end describedAttachments()

	/**
	 * The 404 answer that names the publication and the catalogue that do not match.
	 *
	 * @param string $catalogSlug The slug of the catalog.
	 * @param string $id          The publication id.
	 *
	 * @return JSONResponse The 404 answer.
	 */
	private function publicationNotFoundAnswer(string $catalogSlug, string $id): JSONResponse {
		return new JSONResponse(
			[
				'error' => $this->l10n->t('Publication not found'),
				'message' => $this->l10n->t('The publication with ID "%s" does not exist.', [$id]),
				'id' => $id,
				'catalogSlug' => $catalogSlug,
			],
			404
		);
	}//end publicationNotFoundAnswer()

	/**
	 * The 404 answer when the catalogue or the publication of a file read does
	 * not exist, else null.
	 *
	 * @param string $catalogSlug The slug of the catalog
	 * @param string $id Id of publication
	 *
	 * @return JSONResponse|null The 404 answer, or null when both exist.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function refuseFileRead(string $catalogSlug, string $id): ?JSONResponse {
		$catalog = $this->guardedCatalog(catalogSlug: $catalogSlug);
		if ($catalog === null) {
			return $this->catalogNotFound(catalogSlug: $catalogSlug);
		}

		// First verify the object exists in this catalog register and schema.
		$objectService = $this->getObjectService();
		$object = $this->queryService->findObjectInCatalog(catalog: $catalog, id: $id, objectService: $objectService);
		if ($object === null) {
			return $this->publicationNotFoundAnswer(catalogSlug: $catalogSlug, id: $id);
		}

		return null;
	}//end refuseFileRead()

	/**
	 * The answer for a file read that threw: a 404 for a missing row, else a logged 500.
	 *
	 * Public endpoint — log details server-side, return generic body (#735).
	 *
	 * @param \Exception $exception The exception.
	 * @param array{id: string, catalogSlug: string, log: string} $context The id and the catalogue slug from the URL, and the log message.
	 *
	 * @return JSONResponse The 404 or 500 answer.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function fileReadFailed(\Exception $exception, array $context): JSONResponse {
		if ($exception instanceof DoesNotExistException) {
			return new JSONResponse($this->publicationNotFound(context: $context), 404);
		}

		$this->logger->error(
			$context['log'],
			['id' => $context['id'], 'catalogSlug' => $context['catalogSlug'], 'error' => $exception->getMessage(), 'trace' => $exception->getTraceAsString()]
		);
		return new JSONResponse(
			['error' => $this->l10n->t('Internal server error')],
			500
		);

	}//end fileReadFailed()

	/**
	 * The body of a 404 for a publication id the database does not hold.
	 *
	 * @param array{id: string, catalogSlug: string} $context The requested id and catalog.
	 *
	 * @return array<string, string> The body.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publicationNotFound(array $context): array {
		return [
			'error' => $this->l10n->t('Publication not found'),
			'message' => $this->l10n->t('The publication with ID "%s" does not exist in the database.', [$context['id']]),
			'id' => $context['id'],
			'catalogSlug' => $context['catalogSlug'],
		];
	}//end publicationNotFound()

	// Lower than the sibling reads: a download moves file bytes, so the cost of
	// one call is materially higher than a metadata lookup.
	/**
	 * Download a publication file.
	 *
	 * @param string $catalogSlug The slug of the catalog
	 * @param string $id Id of publication
	 *
	 * @return DataDownloadResponse|JSONResponse JSON response containing the requested attachments/files.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function download(string $catalogSlug, string $id): DataDownloadResponse|JSONResponse {
		try {
			$refusal = $this->refuseFileRead(catalogSlug: $catalogSlug, id: $id);
			if ($refusal !== null) {
				return $this->withCors(response: $refusal);
			}

			$downloadResponse = $this->publicationService->download(id: $id);
			$this->countSuccessfulDownload(response: $downloadResponse, publication: ['catalogSlug' => $catalogSlug, 'id' => $id]);

			return $this->withCors(response: $downloadResponse);
		} catch (\Exception $e) {
			return $this->withCors(response: $this->downloadFailed(exception: $e, publication: ['catalogSlug' => $catalogSlug, 'id' => $id]));
		}//end try

	}//end download()

	/**
	 * The answer for a download that threw.
	 *
	 * @param \Exception                             $exception   The failure
	 * @param array{catalogSlug: string, id: string} $publication The catalog slug and the publication id
	 *
	 * @return JSONResponse The failure answer
	 */
	private function downloadFailed(\Exception $exception, array $publication): JSONResponse {
		return $this->fileReadFailed(
			exception: $exception,
			context: [
				'id' => $publication['id'],
				'catalogSlug' => $publication['catalogSlug'],
				'log' => '[PublicationsController::download] Failed to download publication',
			]
		);
	}//end downloadFailed()

	/**
	 * Count a successful public download only.
	 *
	 * ANA-001: a DataDownloadResponse is the success shape; a JSONResponse is an
	 * error (e.g. no file) and is not counted. The increment runs after the
	 * response is assembled and neither buffers nor delays the streamed payload
	 * (DWN-OR-001).
	 *
	 * @param DataDownloadResponse|JSONResponse        $response    The download answer.
	 * @param array{catalogSlug: string, id: string} $publication The slug of the catalog and the publication id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function countSuccessfulDownload(DataDownloadResponse|JSONResponse $response, array $publication): void {
		if ($response instanceof DataDownloadResponse) {
			$this->countReach(
				usage: new PublicationUsage(
					publicationId: $publication['id'],
					kind: UsageCounterServiceInterface::KIND_DOWNLOAD,
					catalog: $publication['catalogSlug']
				)
			);
		}

	}//end countSuccessfulDownload()

	/**
	 * Retrieves all objects that this publication references (outgoing relations).
	 *
	 * Delegates to OpenRegister's ObjectService::getObjectUses(); for an anonymous caller
	 * the returned rows go through the SCH-PFTS-CAT-002 read-rule guard (WOO-581).
	 *
	 * @param string $catalogSlug The slug of the catalog (unused, kept for route compatibility)
	 * @param string $id The ID of the publication to retrieve relations for
	 *
	 * @return JSONResponse A JSON response containing the related objects
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) catalogSlug required by route pattern.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function uses(string $catalogSlug, string $id): JSONResponse {
		return $this->publicRelations(
			address: ['catalogSlug' => $catalogSlug, 'id' => $id, 'log' => '[PublicationsController::uses] Failed to retrieve publication uses'],
			rows: fn (object $objectService): mixed => $this->usesRows(objectService: $objectService, id: $id)
		);

	}//end uses()

	/**
	 * Retrieves all objects that use this publication (incoming relations).
	 *
	 * Delegates to OpenRegister's ObjectService::getObjectUsedBy(); for an anonymous caller
	 * the returned rows go through the SCH-PFTS-CAT-002 read-rule guard (WOO-581).
	 *
	 * @param string $catalogSlug The slug of the catalog (unused, kept for route compatibility)
	 * @param string $id The ID of the publication to retrieve uses for
	 *
	 * @return JSONResponse A JSON response containing the referenced objects
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) catalogSlug required by route pattern.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function used(string $catalogSlug, string $id): JSONResponse {
		return $this->publicRelations(
			address: ['catalogSlug' => $catalogSlug, 'id' => $id, 'log' => '[PublicationsController::used] Failed to retrieve publication used'],
			rows: fn (object $objectService): mixed => $this->usedByRows(objectService: $objectService, id: $id)
		);

	}//end used()

	/**
	 * Answer a public relations read for a publication: place its public root, read the rows, wrap them.
	 *
	 * @param array{catalogSlug: string, id: string, log: string} $address The `catalogSlug` and `id` the request names, and the `log` line used when the read fails
	 * @param \Closure                                           $rows    Reads the relation rows from the object service
	 *
	 * @return JSONResponse The relations, or the refusal or failure answer
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function publicRelations(array $address, \Closure $rows): JSONResponse {
		try {
			$objectService = $this->getObjectService();

			$refusal = $this->placePublicRoot(objectService: $objectService, address: $address);
			if ($refusal !== null) {
				return $this->withCors(response: $refusal);
			}

			return $this->withCors(response: $this->relationsAnswer(result: $rows($objectService)));
		} catch (\Exception $e) {
			return $this->withCors(response: $this->relationReadFailed(
				exception: $e,
				context: ['id' => $address['id'], 'log' => $address['log']]
			));
		}//end try

	}//end publicRelations()

	/**
	 * The rows this publication references, cut to the caller's page by the
	 * read-rule guard.
	 *
	 * @param object $objectService The OpenRegister ObjectService.
	 * @param string $id            The publication id.
	 *
	 * @return array The guarded relation rows.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function usesRows(object $objectService, string $id): array {
			$queryParams = $this->relationQueryParams();

			// The root is guarded above; the related rows come from every register × schema
			// under schema RBAC only, which reads an empty `authorization` block as open, so
			// they get the read-rule guard too (WOO-581 review round 2). OR counts every
			// related object before it cuts the page: fetch the whole list and let the guard
			// cut the caller's page after filtering, for an exact `total` (round 3).
			$page = $this->callerPage(queryParams: $queryParams);
			$queryParams = array_merge($queryParams, ['_limit' => PHP_INT_MAX, '_offset' => 0]);
			$result = $objectService->getObjectUses(
				objectId: $id,
				query: $queryParams,
				_rbac: true,
				_multitenancy: true
			);
			$result = $this->queryService->applyReadRuleGuardToRows(result: $result, page: $page);

		return $result;

	}//end usesRows()

	/**
	 * The rows that use this publication, passed through the read-rule guard.
	 *
	 * @param object $objectService The OpenRegister ObjectService.
	 * @param string $id            The publication id.
	 *
	 * @return array The guarded relation rows.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function usedByRows(object $objectService, string $id): array {
			$queryParams = $this->relationQueryParams();

			$result = $objectService->getObjectUsedBy(
				objectId: $id,
				query: $queryParams,
				_rbac: true,
				_multitenancy: true
			);

			// The root is guarded above; the related rows come from every register
			// × schema under schema RBAC only, which reads an empty `authorization`
			// block as open. Same read-rule guard on the rows (WOO-581 review round 2).
			$result = $this->queryService->applyReadRuleGuardToRows(result: $result);

		return $result;

	}//end usedByRows()

	/**
	 * Place the root object of a relation read inside the catalogue's scope and
	 * point the object service at its register and schema; the 404 answer when
	 * it is not there or not public to an anonymous caller, else null.
	 *
	 * @param object                                $objectService The OpenRegister ObjectService.
	 * @param array{catalogSlug: string, id: string} $address       The slug of the catalog and the ID of the publication.
	 *
	 * @return JSONResponse|null The 404 answer, or null when the root may be read.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function placePublicRoot(object $objectService, array $address): ?JSONResponse {
		['catalogSlug' => $catalogSlug, 'id' => $id] = $address;
		$location = $this->catalogLocation(catalogSlug: $catalogSlug, id: $id);
		if ($location === null) {
			return new JSONResponse(['error' => $this->l10n->t('Not Found')], 404);
		}

		$objectService->setRegister(register: (string)$location['register']);
		$objectService->setSchema(schema: (string)$location['schema']);
		if ($this->isReadableRoot(objectService: $objectService, id: $id) === false) {
			return new JSONResponse(['error' => $this->l10n->t('Not Found')], 404);
		}

		return null;

	}//end placePublicRoot()

	/**
	 * Where an object sits inside a catalog's guarded scope, or null.
	 *
	 * Constrain the lookup to this catalog's configured scope (#734): a
	 * platform-wide scan would reveal arbitrary cross-catalog objects (#733).
	 * Failing to place the object inside the catalog is a refusal, not a reason
	 * to continue unscoped (#857): find() with no register and no schema falls
	 * back to OpenRegister's every-magic-table path, and the routes are
	 * #[PublicPage]. A catalog with no configured scope has no namespace to
	 * serve from, the same C-1 policy attachments() and download() carry.
	 *
	 * WOO-580: the same read-rule guard as the sibling routes. A missing catalog
	 * is cast to an empty one, guards to an empty scope and answers null.
	 *
	 * @param string $catalogSlug The catalog slug.
	 * @param string $id          The object id.
	 *
	 * @return array{register: mixed, schema: mixed}|null The object's register and schema, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function catalogLocation(string $catalogSlug, string $id): ?array {
		$catalog = $this->queryService->applyCatalogReadRuleGuard(
			catalog: (array)$this->catalogiService->getCatalogBySlug($catalogSlug)
		);
		$catalogRegisters = $this->normaliseIdList(raw: ($catalog['registers'] ?? []));
		$catalogSchemas = $this->normaliseIdList(raw: ($catalog['schemas'] ?? []));
		if (empty($catalogRegisters) === true || empty($catalogSchemas) === true) {
			return null;
		}

		return $this->queryService->findObjectLocation(uuid: $id, allowedRegisters: $catalogRegisters, allowedSchemas: $catalogSchemas);
	}//end catalogLocation()

	/**
	 * Whether the placed object exists and this caller may read its relations.
	 *
	 * Published-predicate guard (WF2 / wave-12), as on the federation path
	 * (PublicationService::uses and ::used, wave-9 C-3): an anonymous caller must
	 * not enumerate the relation graphs of an unpublished object by guessing its
	 * UUID. The caller answers 404 (not 401) so existence does not leak.
	 *
	 * @param object $objectService The object service, set to the object's register and schema.
	 * @param string $id            The object id.
	 *
	 * @return bool False when the object is missing, or not public to an anonymous caller.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function isReadableRoot(object $objectService, string $id): bool {
		$rootObject = $objectService->find(id: $id);
		if ($rootObject === null) {
			return false;
		}

		$rootObjectArray = $rootObject;
		if (is_array($rootObject) === false) {
			$rootObjectArray = $rootObject->jsonSerialize();
		}

		return $this->queryService->isAnonymous() === false || $this->queryService->isObjectPublic($rootObjectArray) === true;
	}//end isReadableRoot()

	/**
	 * The request's query parameters without the routing keys.
	 *
	 * @return array<string, mixed> The caller's own query.
	 */
	private function relationQueryParams(): array {
		$queryParams = $this->request->getParams();
		unset($queryParams['id'], $queryParams['_route'], $queryParams['catalogSlug']);

		return $queryParams;
	}//end relationQueryParams()

	/**
	 * The page the caller asked for: `_limit` (default 30) and `_offset`, never negative.
	 *
	 * @param array<string, mixed> $queryParams The caller's query.
	 *
	 * @return array{limit: int, offset: int} The requested page.
	 */
	private function callerPage(array $queryParams): array {
		return ['limit' => max(0, (int)($queryParams['_limit'] ?? 30)), 'offset' => max(0, (int)($queryParams['_offset'] ?? 0))];
	}//end callerPage()

	/**
	 * The answer for a relation read: the rows, each with only its public
	 * source identifiers, with CORS headers for public API access.
	 *
	 * @param array<string, mixed> $result The guarded rows.
	 *
	 * @return JSONResponse The 200 answer.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	private function relationsAnswer(array $result): JSONResponse {
		if (is_array(($result['results'] ?? null)) === true) {
			$rules = new PublicationLinkRules();
			$result['results'] = array_map(
				static fn (mixed $row): mixed => self::publicRelationRow(row: $row, rules: $rules),
				$result['results']
			);
		}

		$response = new JSONResponse($result, 200);
		$this->addCorsHeaders(response: $response);

		return $response;

	}//end relationsAnswer()

	/**
	 * One relation row with its source identifiers made public.
	 *
	 * @param mixed                $row   The row, an object or an array
	 * @param PublicationLinkRules $rules The link rules
	 *
	 * @return mixed The row, rewritten when it is a publication array
	 */
	private static function publicRelationRow(mixed $row, PublicationLinkRules $rules): mixed {
		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			$row = $row->jsonSerialize();
		}

		if (is_array($row) === false) {
			return $row;
		}

		return $rules->withPublicSourceIdentifiers(publication: $row);
	}//end publicRelationRow()

	/**
	 * The answer for a relation read that threw: a logged 500 with a generic
	 * body, since this is a public endpoint (#735).
	 *
	 * @param \Exception $exception The exception.
	 * @param array{id: string, log: string} $context The id from the URL and the log message.
	 *
	 * @return JSONResponse The 500 answer.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function relationReadFailed(\Exception $exception, array $context): JSONResponse {
		$this->logger->error(
			$context['log'],
			[
				'id' => $context['id'],
				'error' => $exception->getMessage(),
			]
		);
		return new JSONResponse(
			['error' => $this->l10n->t('Internal server error')],
			500
		);

	}//end relationReadFailed()
}//end class
