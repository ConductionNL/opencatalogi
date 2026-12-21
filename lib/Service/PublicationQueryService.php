<?php

/**
 * Service for publication query building and response shaping.
 *
 * Encapsulates the query-building, object-location, and response-shaping logic
 * extracted from PublicationsController to keep the controller thin.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 */

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;
use DateTimeImmutable;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Exception\MalformedSearchParameterException;
use OCA\OpenCatalogi\Service\Publication\SourceIdentifierFilter;
use OCA\OpenCatalogi\Service\Subject\SubjectSearch;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Query-building and response-shaping helpers for publications.
 *
 * All methods in this service are pure-logic helpers with no side-effects on
 * routing, authentication, or HTTP response codes. They exist solely to reduce
 * the size of PublicationsController.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 * @SuppressWarnings(PHPMD.TooManyMethods) Small private steps keep each unit short; they are not a public surface.
 */
class PublicationQueryService implements PublicationQueryServiceInterface {

	/**
	 * The `resultType` of a publication result (REQ-SUB-004).
	 *
	 * @var string
	 */
	public const RESULT_TYPE_PUBLICATION = 'publication';

	/**
	 * The `resultType` of a document result (REQ-SUB-004).
	 *
	 * @var string
	 */
	public const RESULT_TYPE_DOCUMENT = 'document';

	/**
	 * Order fields that exist in every magic-mapper table.
	 *
	 * Used when filtering _order for multi-register searches.
	 *
	 * @var array<string>
	 */
	private const UNIVERSAL_ORDER_FIELDS = [
		'_uuid',
		'_created',
		'_updated',
		'_name',
		'_description',
		'_summary',
		'_relevance',
	];

	/**
	 * Hard cap on `_limit` for the anonymous public FTS surface.
	 *
	 * Review #147 🟡 (unauthenticated DoS): without a cap, an anonymous
	 * `?_limit=1000000&_content=true` fanned out unbounded into OR's
	 * chunk-search path, giving a public CPU/memory amplifier. 100 rows
	 * per page matches typical faceted-search UI needs; callers with a
	 * legitimate higher-throughput need MUST paginate.
	 *
	 * @var integer
	 */
	public const PUBLIC_LIMIT_MAX = 100;

	/**
	 * The language publications are written in, and the one a visitor gets when
	 * they ask for none or for one that is not a valid tag (publication-translations
	 * REQ-PTR-002).
	 *
	 * @var string
	 */
	public const SOURCE_LANGUAGE = 'nl';

	/**
	 * The error logged once when OpenRegister cannot evaluate a search as anonymous (WOO-578).
	 */
	private const MISSING_ANONYMOUS_SCOPE = 'WOO-578: this OpenRegister has no ObjectService::runAsAnonymous(), so /api/search '
		. 'evaluates with the caller session and signed-in users may see more than anonymous '
		. 'callers (the WOO-551 behaviour). Upgrade OpenRegister to a build that carries the '
		. 'anonymous evaluation scope to restore uniform visibility.';

	/**
	 * Raw chunk-search fields a search row must never carry, as array keys.
	 *
	 * @var array<string, true>
	 */
	private const CHUNK_FIELDS = [
		'_snippet' => true,
		'snippet' => true,
		'chunk' => true,
		'chunk_id' => true,
		'chunkId' => true,
		'score' => true,
		'_score' => true,
	];

	/**
	 * Whether the missing-runAsAnonymous() warning has been logged this request.
	 *
	 * @var bool
	 */
	private bool $warnedAboutMissingAnonymousScope = false;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container DI container
	 * @param IUserSession|null $userSession User session — consumed by {@see isAnonymous()},
	 *                                       which the public `/publications/{id}/uses` and
	 *                                       `/used-by` endpoints use to gate visibility on
	 *                                       non-public root objects. Auto-wired at runtime.
	 * @param IAppConfig|null $config App config; used by the catalog-enumeration path to locate the catalog register/schema.
	 * @param LoggerInterface|null $logger Logger — surfaces the fail-closed empty-envelope branch so silent
	 *                                     catalog-scope resolution failure is observable in production (WOO-536).
	 * @param AppliedFilters|null $appliedFilters The request's collector; each filter this service applies
	 *                                            records itself there (REQ-ASF-002).
	 * @param SubjectSearch|null $subjects The subjects a search term matches (REQ-SUB-004).
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?IUserSession $userSession = null,
		private readonly ?IAppConfig $config = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?AppliedFilters $appliedFilters = null,
		private readonly ?SubjectSearch $subjects = null,
	) {

	}//end __construct()

	/**
	 * Assemble the public full-text search result envelope (SCH-PFTS-001,
	 * SCH-PFTS-CAT-001..003).
	 *
	 * Delegates entirely to OR's `ObjectService::searchObjectsPaginated` across the
	 * (register × schema) set derived from the catalog scope. Matches from every
	 * schema in every catalog the caller may see are merged into a single flat array
	 * discriminated by `@self.schema` slug, resolved dynamically via SchemaMapper. A
	 * document row's linked publication is embedded via a per-document
	 * `_relations_contains` refinement; documents whose linked publication is not
	 * publicly visible are dropped (transitive visibility).
	 *
	 * Visibility is enforced in SQL by OR's schema-level RBAC, evaluated as an
	 * anonymous caller for every session (SCH-PFTS-001): the read runs inside OR's
	 * `runAsAnonymous()`, so only `public`-group read rules decide what comes back
	 * and a signed-in administrator sees exactly what an anonymous caller sees.
	 * See the Stap 1 comment inside this method (WOO-578; the interim WOO-551
	 * behaviour applies only on an OpenRegister without that primitive).
	 *
	 * Scope resolution:
	 *   1. `_catalog=<slug>` — that catalog's registers + schemas (SCH-PFTS-CAT-001).
	 *   2. `_catalogi[]=…` — union across the resolved catalogs.
	 *   3. no param — union of `listed: true` + `published` catalogs (SCH-PFTS-CAT-002).
	 * A caller's own `_schema`/`_registers`/`fq`/`catalogSlug` cannot widen scope past
	 * the catalog boundary — those are stripped before forwarding to OR.
	 *
	 * Content-search: this ships metadata search across schema properties + `@self`
	 * metadata. When `_content=true` is set, OR's `_content_search` flag is forwarded
	 * to widen matching to document body text (WOO-517 add-on). Extraction is owned
	 * by OR's TextExtractionService + ChunkMapper.
	 *
	 * @param array $queryParams Raw request query parameters from IRequest::getParams().
	 *                           Recognised keys: `_content` (opt-in body-text search),
	 *                           `_catalog` (single catalog slug), `_catalogi[]` (multi
	 *                           catalog union).
	 * @param object $objectService OpenRegister ObjectService instance (already resolved from container).
	 *
	 * @return array{results: array<int, array>, total: int} Flat mixed-type result envelope.
	 *
	 * @spec openspec/changes/fix-fts-catalog-model-alignment/specs/search/spec.md
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
	 * @SuppressWarnings(PHPMD.NPathComplexity)
	 * @SuppressWarnings(PHPMD.StaticAccess) SearchRangeGuard::malformedParameter() is a pure function over the query.
	 */
	public function assemblePublicSearchResults(array $queryParams, object $objectService): array {
		// A range bound that is neither a date nor a number would reach
		// OpenRegister and come back as an empty result that reads as "nothing
		// found". Refuse it by name instead (REQ-SCF-002).
		$malformed = SearchRangeGuard::malformedParameter(queryParams: $queryParams);
		if ($malformed !== null) {
			throw new MalformedSearchParameterException(parameter: $malformed);
		}

		// ONE anonymous scope around the WHOLE assembly, not just the object reads.
		// Scope resolution asks OpenRegister's SchemaMapper and RegisterMapper which
		// schemas and registers exist, and those honour multitenancy by default — so
		// with a session in play they answer from the caller's active organisation.
		// Wrapping only the object reads left that door open: a signed-in caller
		// could resolve a WIDER scope than an anonymous one before the anonymous read
		// ever started, and see rows an anonymous caller does not. That is exactly
		// what SCH-PFTS-001 forbids. One scope over the whole method closes the
		// question for every read on this path, including ones added later.
		//
		// The inner `evaluateAsAnonymous()` calls stay: the scope is a depth counter,
		// so nesting composes, and they keep the guarantee attached to each read for
		// anyone who calls those helpers from somewhere else.
		return $this->evaluateAsAnonymous(
			objectService: $objectService,
			operation: fn (): array => $this->assembleSearchResultsAsAnonymous(
				queryParams: $queryParams,
				objectService: $objectService
			)
		);

	}//end assemblePublicSearchResults()

	/**
	 * The body of {@see assemblePublicSearchResults()}, always run inside the
	 * anonymous evaluation scope that method opens.
	 *
	 * Private on purpose: calling it directly would skip the scope and reinstate
	 * the WOO-551 drift this ticket exists to remove.
	 *
	 * @param array $queryParams Raw request query parameters.
	 * @param object $objectService OpenRegister ObjectService instance.
	 *
	 * @return array{results: array<int, array>, total: int} Flat mixed-type result envelope.
	 *
	 * @psalm-param   array<string, mixed> $queryParams
	 * @phpstan-param array<string, mixed> $queryParams
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function assembleSearchResultsAsAnonymous(array $queryParams, object $objectService): array {
		// REQ-SUB-004: `resultType=subject` asks for subjects only, `resultType=publication`
		// for exactly today's results; anything else gets both.
		$resultType = $this->requestedResultType(queryParams: $queryParams);
		$subjects = $this->subjectsFor(resultType: $resultType, queryParams: $queryParams, objectService: $objectService);
		$scope = null;
		if ($resultType !== SubjectSearch::RESULT_TYPE) {
			$scope = $this->guardedCatalogScope(queryParams: $queryParams);
		}

		if ($scope === null) {
			return $this->withSubjects(envelope: ['results' => [], 'total' => 0], subjects: $subjects);
		}

		return $this->withSubjects(
			envelope: $this->publicationSearchEnvelope(queryParams: $queryParams, run: new PublicSearchAssembly(objectService: $objectService, scope: $scope)),
			subjects: $subjects
		);
	}//end assembleSearchResultsAsAnonymous()

	/**
	 * The matching subjects, unless the request asks for publications only.
	 *
	 * @param string|null $resultType The requested result type
	 * @param array  $queryParams   The request query parameters
	 * @param object $objectService The OpenRegister object service
	 *
	 * @return array The matching subjects
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function subjectsFor(?string $resultType, array $queryParams, object $objectService): array {
		if ($resultType === self::RESULT_TYPE_PUBLICATION) {
			return [];
		}

		return $this->matchingSubjects(queryParams: $queryParams, objectService: $objectService);
	}//end subjectsFor()


	/**
	 * The publication and document half of the public search, as its envelope.
	 *
	 * @param array                $queryParams The caller's query parameters.
	 * @param PublicSearchAssembly $run         The search being assembled over the guarded scope.
	 *
	 * @return array The search envelope (results, total, paging).
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function publicationSearchEnvelope(array $queryParams, PublicSearchAssembly $run): array {
		$objectService = $run->objectService;
		// Opt-in content-search (WOO-517): widen matching to include
		// OR-extracted document body text. Default false — omitted/false is
		// byte-identical to the WOO-506 baseline, so existing consumers see zero
		// drift. Read before buildSearchQuery() so the raw `_content` key can be
		// stripped from the forwarded query below (it is OC's own flag name, not
		// OR's — OR's equivalent is `_content_search`).
		$run->contentSearch = filter_var(value: ($queryParams['_content'] ?? false), filter: FILTER_VALIDATE_BOOLEAN);
		$run->searchQuery = $this->forwardedSearchQuery(queryParams: $queryParams, run: $run);

		// Stap 1 — OR's schema-level RBAC, evaluated AS AN ANONYMOUS CALLER.
		// SCH-PFTS-001 (WOO-536) promises uniform visibility on this public
		// endpoint: a signed-in administrator sees exactly what an anonymous
		// caller sees. The `_rbac_as_public: true` toggle that enforced this was
		// removed on OR (`31687c6f3`) and WOO-551 accepted the drift to keep the
		// endpoint alive. WOO-578 brings the guarantee back through OR's
		// `runAsAnonymous()`: the session subject is cleared for the duration of
		// the call, so the admin bypass, the `_owner` grant and group rules never
		// enter the evaluation and only the `public` read rules decide.
		// `_rbac: true` stays — the public rules ARE the filter.
		$search = static fn (): array => $objectService->searchObjectsPaginated(query: $run->searchQuery, _rbac: true, _multitenancy: false);
		$candidateResult = $this->evaluateAsAnonymous(objectService: $objectService, operation: $search);

		$this->prepareRowShaping(run: $run);

		foreach (($candidateResult['results'] ?? []) as $candidate) {
			$this->collectCandidateRow(candidate: $candidate, run: $run);
		}

		return $this->searchEnvelope(candidateResult: $candidateResult, run: $run);

	}//end publicationSearchEnvelope()

	/**
	 * The `resultType` the caller asked for, or null for every type.
	 *
	 * @param array $queryParams Raw request query parameters.
	 *
	 * @return string|null `publication`, `subject`, or null.
	 *
	 * @psalm-param   array<string, mixed> $queryParams
	 * @phpstan-param array<string, mixed> $queryParams
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-public-search-returns-subjects-as-their-own-result-type-req-sub-004
	 */
	private function requestedResultType(array $queryParams): ?string {
		$requested = ($queryParams['resultType'] ?? null);
		if ($requested === self::RESULT_TYPE_PUBLICATION || $requested === SubjectSearch::RESULT_TYPE) {
			return $requested;
		}

		return null;
	}//end requestedResultType()

	/**
	 * The subjects the search term matches, read in the anonymous scope; none
	 * without a term, without the subject search, or when the read fails.
	 *
	 * @param array  $queryParams   Raw request query parameters.
	 * @param object $objectService OpenRegister ObjectService instance.
	 *
	 * @return array<int, array<string, mixed>> The subject results.
	 *
	 * @psalm-param   array<string, mixed> $queryParams
	 * @phpstan-param array<string, mixed> $queryParams
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-public-search-returns-subjects-as-their-own-result-type-req-sub-004
	 */
	private function matchingSubjects(array $queryParams, object $objectService): array {
		$term = ($queryParams['_search'] ?? '');
		if ($this->subjects === null || is_string($term) === false || trim($term) === '') {
			return [];
		}

		try {
			return $this->evaluateAsAnonymous(
				objectService: $objectService,
				operation: fn (): array => $this->subjects->search(objectService: $objectService, term: $term)
			);
		} catch (\Throwable $e) {
			// The publication results still answer; a failed subject read only drops the subjects.
			$this->logger?->warning('Public search: the subject read failed', ['error' => $e->getMessage()]);
			return [];
		}
	}//end matchingSubjects()

	/**
	 * The envelope with `resultType` on every row, the subjects appended, the
	 * total raised by their count and a `resultType` facet counting this answer.
	 *
	 * @param array $envelope The publication and document envelope.
	 * @param array $subjects The subject results.
	 *
	 * @return array<string, mixed> The envelope.
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-public-search-returns-subjects-as-their-own-result-type-req-sub-004
	 */
	private function withSubjects(array $envelope, array $subjects): array {
		$counts = [self::RESULT_TYPE_PUBLICATION => 0, self::RESULT_TYPE_DOCUMENT => 0, SubjectSearch::RESULT_TYPE => count($subjects)];
		foreach ($envelope['results'] as $index => $row) {
			$type = self::RESULT_TYPE_PUBLICATION;
			if (($row['@self']['schema'] ?? null) === 'document') {
				$type = self::RESULT_TYPE_DOCUMENT;
			}

			$envelope['results'][$index]['resultType'] = $type;
			$counts[$type]++;
		}

		$envelope['results'] = array_merge($envelope['results'], $subjects);
		$envelope['total'] += count($subjects);
		// This answer's counts win over a resultType facet OpenRegister answered: no
		// stored object holds resultType, so that one is always empty.
		$envelope['facets'] = array_merge(($envelope['facets'] ?? []), ['resultType' => $counts]);

		return $envelope;
	}//end withSubjects()

	/**
	 * The catalogue scope of the search with the read-rule guard applied, or null
	 * when the search must answer with the empty envelope.
	 *
	 * @param array $queryParams Raw request query parameters.
	 *
	 * @return array{registers: array<int>, schemas: array<int>}|null The guarded scope, or null.
	 *
	 * @psalm-param   array<string, mixed> $queryParams
	 * @phpstan-param array<string, mixed> $queryParams
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function guardedCatalogScope(array $queryParams): ?array {
		// Stap 2 — Catalog-derived scope (SCH-PFTS-CAT-001..003).
		// Replaces the pre-WOO-536 app-config-derived scope (publication_register /
		// publication_schema / document_schema) with a catalog-model union so
		// /api/search covers every (register × schema) the caller may see.
		$scope = $this->resolveCatalogScope(queryParams: $queryParams);

		// SCH-PFTS-CAT-002 guard (WOO-574, tasks.md 3.5 of the WOO-536 change):
		// a schema whose `authorization` block is EMPTY is filtered by
		// MagicRbacHandler down to owner-admits OR not-private only, so on this
		// surface every non-private row of it would be exposed. (A non-empty block
		// that merely omits `read` already fails closed there — it is dropped too,
		// for a uniform scope, not because it leaks. Full account on
		// {@see dropSchemasWithoutReadRules()}.) Drop those schemas from the scope
		// and warn the operator. The guard used to apply to anonymous callers only,
		// with signed-in callers left to OR's session RBAC (WOO-551 semantics).
		// Since WOO-578 every read on this endpoint is evaluated as an anonymous
		// caller, so the guard holds for every caller: a schema that is open for
		// want of rules is open for nobody here.
		//
		// THE SIBLING GAPS. `/api/{catalogSlug}` and its five sibling routes
		// (PublicationsController) used to build their scope from
		// `$catalog['schemas']` without this guard; WOO-580 routed them through
		// `applyCatalogReadRuleGuard()`. WOO-581 did the same for
		// `/api/catalogs/{slug}/dcat` and `/schema`, and routed the two readers
		// that build a UNION over all catalogs — `/api/federation/publications`
		// and `/api/catalogi/{id}` — through `applySchemaScopeReadRuleGuard()`,
		// as it did the WOO sitemap: that picks its schema by woo-register
		// category but admits it on `$catalog['schemas']` membership, so it is a
		// reader of the same source. OOAPI is not guarded here and needs no guard:
		// `requireAuthenticatedConsumer()` refuses anonymous callers, and this
		// guard is anonymous-only.
		//
		// A GUARDED SCOPE IS ONLY A GUARD IF IT IS THE SCOPE OR SEARCHES. A
		// caller's `schema=` / `register=` / `@self[schema]=` used to reach OR as
		// `@self.schema`, which wins over the guarded `_schemas`; every public list
		// route now runs the request query through `CallerScope::strip()` first.
		if (empty($scope['schemas']) === false) {
			$scope['schemas'] = $this->dropSchemasWithoutReadRules(schemaIds: $scope['schemas']);
		}

		if (empty($scope['schemas']) === true) {
			// Fail-closed: no schemas in scope — either an explicit _catalog / _catalogi[]
			// resolved to nothing, or the deployment has no listed+published catalogs.
			$this->warnEmptyScope(queryParams: $queryParams);
			return null;
		}

		// ADR-083 preflight: OR is an optional dependency for this path. Establish
		// that SchemaMapper is loadable BEFORE we touch $objectService — every OR
		// call downstream ($objectService->buildSearchQuery, ->searchObjectsPaginated,
		// and the container->get(SchemaMapper) below) assumes the package is present.
		// If it isn't, return the same empty envelope shape as the no-scope branch
		// so the endpoint stays uniform for the anonymous caller.
		if ($this->schemaMapperAvailable() === false) {
			return null;
		}

		$this->recordCatalogScope(schemaIds: $scope['schemas'], registerIds: $scope['registers']);

		return $scope;
	}//end guardedCatalogScope()

	/**
	 * Log that the resolved catalogue scope holds no schemas, so the search answers empty.
	 *
	 * @param array $queryParams Raw request query parameters.
	 *
	 * @return void
	 *
	 * @psalm-param   array<string, mixed> $queryParams
	 * @phpstan-param array<string, mixed> $queryParams
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function warnEmptyScope(array $queryParams): void {
		$this->logger?->warning(
			'PublicationQueryService::assemblePublicSearchResults returning empty envelope — no schemas in resolved catalog scope',
			[
				'_catalog' => ($queryParams['_catalog'] ?? null),
				'_catalogi' => ($queryParams['_catalogi'] ?? null),
			]
		);
	}//end warnEmptyScope()

	/**
	 * Whether OpenRegister's SchemaMapper can be loaded; logs a warning when it cannot.
	 *
	 * @return bool True when the optional OpenRegister dependency is present.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function schemaMapperAvailable(): bool {
		if (class_exists('OCA\\OpenRegister\\Db\\SchemaMapper') === true) {
			return true;
		}

		$this->logger?->warning(
			'PublicationQueryService: OpenRegister SchemaMapper unavailable — returning empty envelope',
			[]
		);
		return false;
	}//end schemaMapperAvailable()

	/**
	 * The search query forwarded to OpenRegister: the caller's query with every
	 * scope-widening parameter stripped and the guarded catalogue scope applied.
	 *
	 * @param array $queryParams Raw request query parameters.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array<string, mixed> The forwarded query.
	 *
	 * @psalm-param   array<string, mixed> $queryParams
	 * @phpstan-param array<string, mixed> $queryParams
	 *
	 * @spec openspec/specs/search/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::strip() is a pure function over the query (WOO-581)
	 */
	private function forwardedSearchQuery(array $queryParams, PublicSearchAssembly $run): array {
		$searchQuery = $run->objectService->buildSearchQuery($queryParams);
		// Q7 Interpretation A: strip any client-supplied scope-widening params so a
		// request cannot bypass the catalog-derived scope. This preserves the
		// pre-WOO-536 discipline that clients cannot inject their own register/schema
		// set past the resolved catalog boundary. This used to strip only `_schema` and
		// `_registers`; `?schema=<S>&register=<R>` reached OR as `@self.schema`, won the
		// precedence chain and bypassed the SCH-PFTS-CAT-002 guard (WOO-581 review).
		$searchQuery = CallerScope::strip(query: $searchQuery, appliedFilters: $this->appliedFilters);
		unset($searchQuery['catalogSlug'], $searchQuery['fq']);
		unset($searchQuery['_content'], $searchQuery['resultType']);
		// REQ-PRS-003: `sourceIdentifier` matches public entries only.
		$searchQuery = SourceIdentifierFilter::forPublicQuery(query: $searchQuery, params: $queryParams);
		// OC-level params consumed by resolveCatalogScope — strip before forwarding to OR.
		unset($searchQuery['_catalog'], $searchQuery['_catalogi']);

		$searchQuery = $this->applyResolvedScope(searchQuery: $searchQuery, scope: $run->scope);

		if ($run->contentSearch === true) {
			$searchQuery = $this->widenForContentSearch(searchQuery: $searchQuery);
		}

		return $searchQuery;
	}//end forwardedSearchQuery()

	/**
	 * Apply the resolved catalogue scope and the public `_limit` cap to a forwarded query.
	 *
	 * @param array $searchQuery The forwarded query.
	 * @param array $scope The guarded catalogue scope.
	 *
	 * @return array<string, mixed> The query with scope and cap applied.
	 *
	 * @psalm-param   array<string, mixed> $searchQuery
	 * @phpstan-param array<string, mixed> $searchQuery
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function applyResolvedScope(array $searchQuery, array $scope): array {
		// Apply the resolved scope. Single-register: use `_register` for the magic-mapper
		// fast path. Multi-register: pass `_registers[]` and explicitly nullify `_register`
		// to prevent ObjectService from auto-setting it.
		$searchQuery['_schemas'] = $scope['schemas'];
		if (count($scope['registers']) === 1) {
			$searchQuery['_register'] = $scope['registers'][0];
		} elseif (empty($scope['registers']) === false) {
			$searchQuery['_registers'] = $scope['registers'];
			$searchQuery['_register'] = null;
		}
		$searchQuery['_includeDeleted'] = false;

		// Clamp `_limit` to a hard maximum (review #147 🟡 unauthenticated DoS —
		// no cap allowed anonymous `?_limit=1000000&_content=true` to fan out
		// unbounded into OR's chunk-search path). The cap is enforced HERE, not
		// in the controller, so every entry point that reaches this assembler
		// is covered (`SearchController::index()` is the only one today, but
		// any future entrypoint automatically inherits the cap). 100 mirrors
		// typical faceted-search page sizes; callers wanting more MUST paginate.
		$requestedLimit = ($searchQuery['_limit'] ?? null);
		if (is_numeric($requestedLimit) === true && (int)$requestedLimit > self::PUBLIC_LIMIT_MAX) {
			$searchQuery['_limit'] = self::PUBLIC_LIMIT_MAX;
		}

		return $searchQuery;
	}//end applyResolvedScope()

	/**
	 * Turn on OpenRegister's body-text search (WOO-517).
	 *
	 * @param array $searchQuery The forwarded query, already scoped.
	 *
	 * @return array<string, mixed> The query with content search on.
	 *
	 * @psalm-param   array<string, mixed> $searchQuery
	 * @phpstan-param array<string, mixed> $searchQuery
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function widenForContentSearch(array $searchQuery): array {
		// Forward to OR's opt-in chunk-search fan-out (expose-content-search-in
		// -object-service). OR already dedupes its own metadata-match + chunk-match
		// union on object id before returning; the `@self.id` dedup below is an
		// additional guarantee at the OC assembly layer.
		$searchQuery['_content_search'] = true;

		// The scope stays the catalog's: attachments are files on the
		// publication (attachments-are-files), so a body-text chunk belongs to the
		// publication itself. The widening to the retired `document` schema went
		// once the fleet had migrated (attachments-are-files 4.3).
		return $searchQuery;
	}//end widenForContentSearch()

	/**
	 * Resolve what the row loop needs once the candidates are in: the SchemaMapper,
	 * the publication schema in scope and the register document refinements run in.
	 *
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function prepareRowShaping(PublicSearchAssembly $run): void {
		// Stap 3 — Dynamic schema-discriminator via SchemaMapper. Replaces the pre-WOO-536
		// two-element hardcoded map; per-request cache so multi-schema search doesn't hit
		// the DB per row. Availability preflight for OR ran at the top of this method.
		$run->schemaMapper = $this->container->get('OCA\\OpenRegister\\Db\\SchemaMapper');

		// Track the publication schema for document→publication refinement (Stap 5a).
		// Shares the outer $schemaSlugById cache so the pre-loop scan doubles as a
		// warm-up for the row-loop lookups (M3 — no duplicate mapper hits).
		$run->publicationSchemaId = $this->resolvePublicationSchemaId(
			schemaMapper: $run->schemaMapper,
			scopeSchemas: $run->scope['schemas'],
			schemaSlugById: $run->schemaSlugById
		);
		// Track a single register for per-document refinement queries. Falls back to null
		// when the scope spans multiple registers — refinement then goes through the
		// multi-schema path via the query dict.
		if (count($run->scope['registers']) === 1) {
			$run->refinementRegisterId = $run->scope['registers'][0];
		}

	}//end prepareRowShaping()

	/**
	 * Keep one candidate row, or count it as dropped.
	 *
	 * Stap 4 — Removed the isObjectPublic() PHP post-filter. Visibility is now
	 * enforced in SQL by OR's schema authorization (RBA-PUBLIC-001..004). OR's
	 * `total` and `facets` therefore reflect visible-only counts by construction —
	 * no undercount workaround, no facet stripping.
	 *
	 * @param mixed $candidate The candidate as OpenRegister returned it.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function collectCandidateRow(mixed $candidate, PublicSearchAssembly $run): void {
		$rowArray = $this->candidateArray(candidate: $candidate);

		// Dedup on @self.id: a document matching on BOTH metadata and body text must
		// appear exactly once. Rows without a resolvable id (defensive — should not
		// occur) are never deduped. Marker is stamped AFTER per-row validation so a
		// first candidate that fails validation cannot silently suppress a later
		// same-id candidate that would have passed. Dedup drops do NOT count against
		// `total` — they collapse a single logical hit that OR double-counted, so
		// OR's total remains the correct upper bound.
		$objectId = ($rowArray['@self']['id'] ?? ($rowArray['id'] ?? null));
		if ($objectId !== null && isset($run->seenObjectIds[$objectId]) === true) {
			return;
		}

		$rowArray = $this->shapeCandidateRow(rowArray: $rowArray, run: $run);
		if ($rowArray === null) {
			$run->droppedCount++;
			return;
		}

		if ($objectId !== null) {
			$run->seenObjectIds[$objectId] = true;
		}

		$run->rows[] = $rowArray;

	}//end collectCandidateRow()

	/**
	 * A search candidate as an array.
	 *
	 * @param mixed $candidate An array or a serialisable object
	 *
	 * @return array The candidate row
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function candidateArray(mixed $candidate): array {
		if (is_array($candidate) === true) {
			return $candidate;
		}

		return $candidate->jsonSerialize();
	}//end candidateArray()


	/**
	 * Shape one candidate row for the public envelope, or return null to drop it.
	 *
	 * @param array $rowArray The candidate row.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array|null The shaped row, or null when it must be dropped.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function shapeCandidateRow(array $rowArray, PublicSearchAssembly $run): ?array {
		$schemaSlug = $this->slugOfRow(rowArray: $rowArray, run: $run);
		if ($schemaSlug === null) {
			return null;
		}

		$rowArray['@self']['schema'] = $schemaSlug;

		if ($this->isHiddenFromPublicLists(rowArray: $rowArray) === true) {
			return null;
		}

		// Strip any raw chunk-search fields OR might have attached to the row.
		// Defence-in-depth: OR already resolves each chunk hit to its owning
		// ObjectEntity, so these fields should never be present.
		$rowArray = array_diff_key($rowArray, self::CHUNK_FIELDS);

		if ($schemaSlug === 'document') {
			return $this->withLinkedPublication(rowArray: $rowArray, run: $run);
		}

		return $rowArray;
	}//end shapeCandidateRow()

	/**
	 * The schema slug of a candidate row, null when its schema cannot be resolved.
	 *
	 * @param array                $rowArray The candidate row
	 * @param PublicSearchAssembly $run      The search run (schema slug cache)
	 *
	 * @return string|null The schema slug
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function slugOfRow(array $rowArray, PublicSearchAssembly $run): ?string {
		$schemaId = $this->extractSchemaId(rowArray: $rowArray);
		if ($schemaId === null) {
			return null;
		}

		return $this->cachedSchemaSlug(schemaId: $schemaId, run: $run);
	}//end slugOfRow()


	/**
	 * Whether a row never shows on a public list: archived, or unlisted.
	 *
	 * RET-006 belt-and-braces: `status: 'archived'` is a terminal-hidden state
	 * that MUST NOT appear on any public surface, regardless of publish/depublish
	 * dates. The schema-level SQL RBAC does not include a status-check (would need
	 * a `status: {$ne: archived}` clause on the read-rules; that clause interacts
	 * badly with legacy rows where `status` is NULL — SQL treats `NULL != x` as
	 * unknown, which would silently drop pre-status-migration rows). Enforcing here
	 * in PHP is deterministic and safe for legacy data. REQ-PLC-006: an unlisted
	 * publication is reachable at its own link, never found by search.
	 *
	 * @param array $rowArray The candidate row.
	 *
	 * @return bool True when the row is left out.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 * @SuppressWarnings(PHPMD.StaticAccess) UnlistedPublications::isUnlisted() is a pure predicate.
	 */
	private function isHiddenFromPublicLists(array $rowArray): bool {
		if (($rowArray['status'] ?? null) === 'archived') {
			$this->appliedFilters?->increment(
				name: AppliedFilters::ARCHIVED_EXCLUDED,
				reason: 'Archived publications are never shown on a public list.'
			);
			return true;
		}

		return UnlistedPublications::isUnlisted(row: $rowArray);

	}//end isHiddenFromPublicLists()

	/**
	 * The slug of a schema, looked up through the SchemaMapper once per request.
	 *
	 * @param int $schemaId The schema id.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return string|null The slug, or null when the lookup failed.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function cachedSchemaSlug(int $schemaId, PublicSearchAssembly $run): ?string {
		if (isset($run->schemaSlugById[$schemaId]) === false) {
			try {
				$run->schemaSlugById[$schemaId] = $run->schemaMapper->find($schemaId)->getSlug();
			} catch (\Throwable $e) {
				$this->logger?->warning('WOO-536: schema slug lookup failed', ['schemaId' => $schemaId, 'error' => $e->getMessage()]);
				$run->schemaSlugById[$schemaId] = null;
			}
		}

		return $run->schemaSlugById[$schemaId];
	}//end cachedSchemaSlug()

	/**
	 * Embed a document row's linked publication, or return null when that
	 * publication is missing or not publicly visible (transitive visibility).
	 *
	 * Without a publication schema in scope the row is returned unchanged.
	 *
	 * @param array $rowArray The document row.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array|null The row with its publication, or null to drop it.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function withLinkedPublication(array $rowArray, PublicSearchAssembly $run): ?array {
		if ($run->publicationSchemaId === null) {
			return $rowArray;
		}

		$publicationSummary = $this->resolveDocumentPublicationSummary(documentRow: $rowArray, run: $run);

		if ($publicationSummary === null || $publicationSummary['public'] !== true) {
			// No linked publication OR linked publication is not publicly
			// visible under schema-level RBAC — drop the document row
			// (transitive visibility).
			return null;
		}

		$rowArray['publication'] = $publicationSummary['summary'];
		return $rowArray;
	}//end withLinkedPublication()

	/**
	 * The result envelope: the rows kept, the reconciled total, and OpenRegister's
	 * facets when it returned them.
	 *
	 * @param array $candidateResult OpenRegister's paginated search result.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array{results: array<int, array>, total: int} Flat mixed-type result envelope.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function searchEnvelope(array $candidateResult, PublicSearchAssembly $run): array {
		$envelope = [
			'results' => $run->rows,
			'total' => $this->reconciledTotal(candidateResult: $candidateResult, run: $run),
		];

		if (isset($candidateResult['facets']) === true) {
			$envelope['facets'] = $candidateResult['facets'];
		}
		if (isset($candidateResult['facetable']) === true) {
			$envelope['facetable'] = $candidateResult['facetable'];
		}
		return $envelope;
	}//end searchEnvelope()

	/**
	 * The envelope `total`: OpenRegister's global count reconciled with the rows
	 * this page dropped.
	 *
	 * @param array $candidateResult OpenRegister's paginated search result.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return int The total to report.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function reconciledTotal(array $candidateResult, PublicSearchAssembly $run): int {
		// Stap 4 — Envelope `total` reconciles OR's global count with the PHP drops.
		//
		// OR's `total` is the GLOBAL count of candidate rows matching the query
		// across every page (needed so paginated consumers can compute `has_more`).
		// Most drops are already applied at the SQL layer via OR's schema-level
		// RBAC — but the row-loop still filters two classes OR cannot see:
		//   1. `status: 'archived'` (belt-and-braces RET-006, no schema-side rule)
		//   2. Transitive visibility on documents whose linked publication is not
		//      publicly visible (N4a — `_content=true` chunk-hits are the common
		//      trigger; OR's schema RBAC gates the document but not its parent
		//      publication).
		// Both drops leak "invisible" rows into OR's `total`. Sending OR's raw
		// total when we dropped rows on THIS page would ship `total > count(rows)`
		// with no way for the caller to reconcile — the SCH-PFTS-004 bug pattern.
		//
		// Compromise without an OR schema change: subtract per-page drops from
		// OR's total, floored at `count($rows)` so the envelope never claims
		// fewer visible items than it actually shipped. This preserves the
		// pagination signal (total > count(rows) still means "more pages") while
		// guaranteeing total ≥ count(rows) on every page. It is a per-page
		// approximation: later pages may drop more rows and shrink `total`
		// further, so a UI polling forward will see `total` decrease monotonically
		// as invisible candidates are filtered out — acceptable for a public
		// FTS surface where the exact global count is not a hard requirement.
		//
		// The architecturally clean fix (push transitive visibility down to
		// OR's schema RBAC) needs an OR schema change and cross-schema `read`
		// rules; tracked as follow-up.
		$orTotal = (int)($candidateResult['total'] ?? count($run->rows));
		$adjustedTotal = max(count($run->rows), ($orTotal - $run->droppedCount));

		// WOO-577: OR's count query and its row stream can disagree. OR dedupes
		// the metadata-match + chunk-match union on object id before returning
		// `results`, but `total` stays the undeduplicated chunk-join count, so a
		// `_content=true` query can answer `total: 8` while handing back NOTHING.
		// Measured on acato and reproduced on the NC 32 rig (OpenCatalogi
		// 1.0.9-woo-2 + OpenRegister 1.1.5): `_search=Nextcloud&_content=true`
		// → `{"total": 8, "results": []}`.
		//
		// Only the FIRST page's "no rows at all" case is corrected here, and
		// deliberately so. On page one, `results: []` with `total > 0` and no local
		// drops is impossible for an honest backend — there is no offset that could
		// explain it — so it is the `total: X, results: []` shape the envelope
		// comment above already calls out as the SCH-PFTS-004 bug pattern, and
		// reporting 0 is the truthful answer.
		//
		// ON ANY LATER PAGE THE SAME SHAPE IS ORDINARY. A caller that asks for
		// `_offset=40` of 31 real matches gets `{results: [], total: 31}` from a
		// perfectly healthy search — that is what running out of rows looks like.
		// Zeroing there would make `total` collapse from 31 to 0 on the last page
		// of every paginated query, and a UI that redraws its count from each
		// response would show "0 results" at the end of a search that found 31.
		// The observed WOO-577 desync reproduced on the default first page, so
		// scoping the correction there loses nothing and costs no honest caller.
		//
		// Pages that DO carry rows keep OR's total untouched, so the "more pages"
		// signal survives; whether that number itself should be deduplicated is
		// answered in OR's count (openregister#3856), not in a per-page guess here.
		if ($run->rows === [] && $run->droppedCount === 0 && $orTotal > 0 && $this->isFirstPage(searchQuery: $run->searchQuery) === true) {
			$this->warnPhantomTotal(orTotal: $orTotal, run: $run);
			$adjustedTotal = 0;
		}

		return $adjustedTotal;
	}//end reconciledTotal()

	/**
	 * Log that OpenRegister reported a total on the first page without returning any rows (WOO-577).
	 *
	 * @param int                  $orTotal The total OpenRegister reported
	 * @param PublicSearchAssembly $run     The search run
	 *
	 * @return void
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function warnPhantomTotal(int $orTotal, PublicSearchAssembly $run): void {
		$this->logger?->warning(
			'WOO-577: OpenRegister reported a total without returning any rows on the first page; '
			. 'reporting 0 so the envelope does not advertise unreachable results',
			[
				'orTotal' => $orTotal,
				'search' => ($run->searchQuery['_search'] ?? null),
				'contentSearch' => $run->contentSearch,
				'schemas' => $run->searchQuery['_schemas'],
			]
		);
	}//end warnPhantomTotal()


	/**
	 * Whether the request addresses the first page of the result set.
	 *
	 * Absent pagination params, `_offset: 0`, or `_page: 1` all mean "start at the
	 * beginning". Anything else may legitimately land past the end of the results,
	 * where an empty page with a non-zero total is ordinary rather than a backend
	 * disagreement (WOO-577). A `_page` without a `_limit` cannot be resolved to an
	 * offset here, so anything above 1 counts as NOT the first page — the
	 * conservative direction, since the cost of guessing wrong is a wrong `total`.
	 *
	 * @param array $searchQuery The query as forwarded to OpenRegister.
	 *
	 * @return bool True when this is the first page.
	 *
	 * @psalm-param   array<string, mixed> $searchQuery
	 * @phpstan-param array<string, mixed> $searchQuery
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function isFirstPage(array $searchQuery): bool {
		$offset = ($searchQuery['_offset'] ?? null);
		if ($offset !== null && (int)$offset !== 0) {
			return false;
		}

		$page = ($searchQuery['_page'] ?? null);
		if ($page !== null && (int)$page > 1) {
			return false;
		}

		return true;
	}//end isFirstPage()

	/**
	 * Drop every schema that has no `authorization.read` rules from the anonymous scope.
	 *
	 * TWO SHAPES, ONE OF WHICH IS THE LEAK. OpenRegister handles them differently
	 * — see MagicRbacHandler::buildRbacConditionsSql():
	 *   - `authorization` EMPTY or absent: `bypass => false`, but the only
	 *     conditions are owner-admits OR not-private. An anonymous caller
	 *     therefore reads every NON-PRIVATE row of the schema. This is the
	 *     exposure, and it is not an unconditional bypass.
	 *   - `authorization` NON-EMPTY but without a `read` action: OpenRegister
	 *     FAILS CLOSED ("Action not configured on a non-empty authorization
	 *     block"), so an anonymous caller already gets nothing.
	 * Both are dropped here — the first because it leaks, the second so the
	 * anonymous scope is uniform rather than because it is unsafe — and a
	 * warning names the schema (SCH-PFTS-CAT-002). Fail-closed: when the mapper
	 * cannot be consulted the whole scope collapses to empty, which the caller
	 * turns into the empty envelope.
	 *
	 * Trade-off: OR resolves authorization with a register-level cascade; a
	 * schema that inherits its rules from the register is dropped here too
	 * because only the schema-level block is inspected. Configure the read
	 * rules on the schema itself to include it in anonymous search.
	 *
	 * @param int[] $schemaIds Schema ids in the resolved catalog scope.
	 *
	 * @return int[] The ids whose schema carries non-empty `authorization.read` rules.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	private function dropSchemasWithoutReadRules(array $schemaIds): array {
		try {
			$schemaMapper = $this->container->get('OCA\\OpenRegister\\Db\\SchemaMapper');
		} catch (\Throwable $e) {
			$this->logger?->warning('WOO-574: SchemaMapper unavailable for the read-rule guard — anonymous scope emptied', ['error' => $e->getMessage()]);
			return [];
		}

		$kept = [];
		foreach ($schemaIds as $schemaId) {
			if ($this->schemaHasReadRules(schemaMapper: $schemaMapper, schemaId: $schemaId) === true) {
				$kept[] = (int)$schemaId;
			}
		}

		return $kept;
	}//end dropSchemasWithoutReadRules()

	/**
	 * Whether a schema carries non-empty `authorization.read` rules; a schema that
	 * cannot be read, or has none, is logged and answers false.
	 *
	 * @param object     $schemaMapper OpenRegister's SchemaMapper.
	 * @param int|string $schemaId     The schema id.
	 *
	 * @return bool True when the schema keeps its place in the anonymous scope.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	private function schemaHasReadRules(object $schemaMapper, int|string $schemaId): bool {
		try {
			$schema = $schemaMapper->find((int)$schemaId);
			$authorization = $schema->getAuthorization();
			$slug = (string)$schema->getSlug();
		} catch (\Throwable $e) {
			$this->warnSchemaLookupFailed(schemaId: $schemaId, error: $e);
			return false;
		}

		if (is_array($authorization) === false || empty($authorization['read']) === true) {
			$this->warnNoReadRules(schemaId: $schemaId, slug: $slug);
			return false;
		}

		return true;

	}//end schemaHasReadRules()

	/**
	 * Log that a schema could not be read by the read-rule guard.
	 *
	 * @param int|string $schemaId The schema id.
	 * @param \Throwable $error What the lookup threw.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	private function warnSchemaLookupFailed(int|string $schemaId, \Throwable $error): void {
		$this->logger?->warning(
			'WOO-574: schema lookup failed in the read-rule guard — schema excluded from anonymous scope',
			['schemaId' => $schemaId, 'error' => $error->getMessage()]
		);
	}//end warnSchemaLookupFailed()

	/**
	 * Log that a schema has no read rules, so it is left out of the anonymous scope.
	 *
	 * @param int|string $schemaId The schema id.
	 * @param string $slug The schema slug.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	private function warnNoReadRules(int|string $schemaId, string $slug): void {
		$this->logger?->warning(
			'WOO-574: schema has no authorization.read rules — excluded from anonymous search (SCH-PFTS-CAT-002)',
			['schemaId' => $schemaId, 'schema' => $slug]
		);
	}//end warnNoReadRules()

	/**
	 * Apply the SCH-PFTS-CAT-002 read-rule guard to a catalog's schema scope.
	 *
	 * Same DROP as `/api/search` (WOO-574), on a different surface — but no
	 * longer the same RULE: since WOO-578 that endpoint applies it to every
	 * caller, while this guard is anonymous-only (see ANONYMOUS ONLY below).
	 * Which schemas it removes, and which half of that set is the actual leak
	 * rather than a schema OpenRegister already refuses, is set out on
	 * {@see dropSchemasWithoutReadRules()}.
	 * `assemblePublicSearchResults()` has dropped those schemas since WOO-574,
	 * but that method only serves `/api/search`. The
	 * per-catalog routes (`/api/{catalogSlug}` and its `/{id}`, `/uses`,
	 * `/used`, `/attachments`, `/download` siblings) are `#[PublicPage]` too and
	 * build their scope straight from the catalog, so the guard never reached
	 * them and the leak stayed open there (WOO-580).
	 *
	 * Guarding the CATALOG rather than each query is what makes this one rule
	 * instead of six: every one of those routes reads `$catalog['schemas']`,
	 * directly or through {@see buildCatalogSearchQuery()} /
	 * {@see findObjectInCatalog()}, and each already fails closed on an empty
	 * schema list. Handing them a guarded catalog therefore also keeps the
	 * `@catalog.schemas` block in the response from naming a schema the caller
	 * may not read.
	 *
	 * "THE CATALOG IS GUARDED" IS NOT "EVERY READER OF ITS SCHEMAS IS
	 * GUARDED". This guards the catalog ITS CALLER hands in. Its callers are
	 * the six routes in
	 * {@see \OCA\OpenCatalogi\Controller\PublicationsController} plus, since
	 * WOO-581, `/api/catalogs/{slug}/dcat`
	 * ({@see \OCA\OpenCatalogi\Controller\DcatController::catalog()}) and
	 * `/api/catalogs/{slug}/schema`
	 * ({@see \OCA\OpenCatalogi\Controller\SchemaOrgController::catalog()}).
	 * Readers that build a UNION over every catalog instead of taking one
	 * catalog go through {@see applySchemaScopeReadRuleGuard()}:
	 * `/api/federation/publications` and `/api/catalogi/{id}`. A new reader of
	 * `$catalog['schemas']` on a public route needs one of the two; grep for
	 * the source, not the route family — that is how WOO-580 and WOO-581 were
	 * each found after the previous fix.
	 *
	 * ANONYMOUS ONLY, deliberately — and since WOO-578 that is a DIFFERENCE
	 * from `/api/search`, not a match. That endpoint drops rule-less schemas
	 * unconditionally now, and (where the installed OpenRegister carries the
	 * primitive) evaluates every read inside its `runAsAnonymous()`, so its own
	 * SCH-PFTS-CAT-002 guard holds for signed-in callers too. These per-catalog routes keep session RBAC,
	 * and that is the surface WOO-578 leaves staff when it narrows
	 * `/api/search`; widening the guard here would close that door in the same
	 * move.
	 *
	 * @param array $catalog Catalog data array (keys: schemas, registers).
	 *
	 * @return array The catalog with `schemas` normalised to int[] and, for an
	 *               anonymous caller, filtered to the schemas that carry read rules.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	public function applyCatalogReadRuleGuard(array $catalog): array {
		$schemas = ($catalog['schemas'] ?? []);
		if (is_string($schemas) === true) {
			$schemas = (json_decode($schemas, true) ?? []);
		}

		if (is_array($schemas) === false) {
			$schemas = [];
		}

		$schemas = array_values(array_map('intval', array_filter($schemas, 'is_numeric')));

		$catalog['schemas'] = $this->applySchemaScopeReadRuleGuard(schemaIds: $schemas);

		return $catalog;
	}//end applyCatalogReadRuleGuard()

	/**
	 * Apply the SCH-PFTS-CAT-002 read-rule guard to a bare schema-id scope.
	 *
	 * The same anonymous-only drop as {@see applyCatalogReadRuleGuard()}, for
	 * the readers that do not hold one catalog but a UNION of the schema lists
	 * of every catalog on the instance (WOO-581):
	 * {@see \OCA\OpenCatalogi\Service\PublicationService::getCatalogFilters()}
	 * (and its fast-path twin), which serve `/api/federation/publications`, and
	 * {@see \OCA\OpenCatalogi\Service\CatalogiService::getCatalogFilters()},
	 * which serves `/api/catalogi/{id}`. Both are `#[PublicPage]`, both searched
	 * with `_rbac: true` over an unguarded union, and on both an anonymous
	 * caller read the full record of a schema without an `authorization` block.
	 * The WOO sitemap ({@see \OCA\OpenCatalogi\Service\SitemapService}) runs
	 * its single category schema through it too. Through getCatalogFilters() it
	 * also covers `/api/federation/publications/{id}` and its `/uses`, `/used`,
	 * `/attachments` and `/download` siblings.
	 *
	 * A signed-in caller gets the list back UNTOUCHED — not even normalised —
	 * so session-RBAC behaviour on these paths does not move. An anonymous
	 * caller gets int ids, with every schema lacking read rules removed (see
	 * {@see dropSchemasWithoutReadRules()} for which of those is the actual
	 * leak). The caller MUST treat an empty result as "nothing to search", not
	 * as "no schema filter".
	 *
	 * @param array $schemaIds Schema ids (int or numeric string) in the scope.
	 *
	 * @return array The scope, filtered for an anonymous caller.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	public function applySchemaScopeReadRuleGuard(array $schemaIds): array {
		if ($this->isAnonymous() === false) {
			return $schemaIds;
		}

		// The anonymous caller's scope is the public read rules' scope.
		$this->recordPublicOnly();
		if (empty($schemaIds) === true) {
			return $schemaIds;
		}

		$schemaIds = array_values(array_map('intval', array_filter($schemaIds, 'is_numeric')));

		return $this->dropSchemasWithoutReadRules(schemaIds: $schemaIds);
	}//end applySchemaScopeReadRuleGuard()

	/**
	 * Apply the SCH-PFTS-CAT-002 read-rule guard to the ROWS of a relation result.
	 *
	 * `/api/{catalogSlug}/{id}/uses` and `/used` guard their root object, then hand
	 * off to OpenRegister's relation handler, which loads the related objects from
	 * every register × schema and filters them by schema RBAC only — and RBAC reads
	 * an empty `authorization` block as open (WOO-581 review round 2). Those rows
	 * are legitimately outside the catalog's schema list (a publication's documents
	 * live in the document schema), so catalog membership is the wrong filter; the
	 * leak class is. For an anonymous caller every row whose schema lacks read rules
	 * (or carries no numeric schema id) is dropped. A signed-in caller keeps every
	 * row (and only gets the page cut when `$page` is given).
	 *
	 * `total` needs the whole list. OR's `getUses()` counts every related object and
	 * then slices the page, so lowering `total` by the rows dropped from one page
	 * still counted the hidden rows on the other pages — and walking `_offset`
	 * showed where they sat (WOO-581 review round 3). With `$page` the envelope is
	 * the caller's FULL relation list (fetched with `_offset` 0 and no limit): the
	 * guard runs over all of it, `total` becomes the number of rows kept, and the
	 * page is cut here. Without `$page` — `getUsedBy()`, whose `total` is already
	 * page-local — `total` is lowered by the rows dropped from the page, which is
	 * exact there.
	 *
	 * @param array $result An OpenRegister relation envelope (`results`, `total`, …).
	 * @param array{limit: int, offset: int}|null $page The caller's page when `$result` holds the full list.
	 *
	 * @return array The envelope with the guarded rows.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	public function applyReadRuleGuardToRows(array $result, ?array $page = null): array {
		$rows = ($result['results'] ?? null);
		if (is_array($rows) === false || ($page === null && $this->isAnonymous() === false)) {
			return $result;
		}

		// A signed-in caller keeps every row; only the page is cut (when asked).
		$keptRows = array_values($rows);
		if ($this->isAnonymous() === true) {
			$keptRows = $this->rowsWithReadRules(rows: $keptRows);
		}

		$result['results'] = $keptRows;
		if ($page !== null) {
			return $this->pagedEnvelope(result: $result, page: $page);
		}

		return $this->withPageLocalTotal(result: $result, dropped: (count($rows) - count($keptRows)));
	}//end applyReadRuleGuardToRows()

	/**
	 * An envelope whose `total` is page-local, lowered by the rows the guard dropped from the page.
	 *
	 * @param array   $result  The envelope, `results` holding the rows kept.
	 * @param integer $dropped The number of rows dropped from the page.
	 *
	 * @return array The envelope with its `total` lowered, never below the rows kept.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function withPageLocalTotal(array $result, int $dropped): array {
		if ($dropped > 0 && is_numeric($result['total'] ?? null) === true) {
			$result['total'] = max(count($result['results']), ((int)$result['total'] - $dropped));
		}

		return $result;
	}//end withPageLocalTotal()

	/**
	 * The rows an anonymous reader may see: those whose schema carries read rules.
	 *
	 * A row without a numeric schema id is dropped, as is a row whose schema the
	 * read-rule guard leaves out.
	 *
	 * @param array<int, mixed> $rows The relation rows, as a list.
	 *
	 * @return array<int, mixed> The rows kept, as a list.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function rowsWithReadRules(array $rows): array {
		$rowSchemas = array_map(fn (mixed $row): ?int => $this->rowSchemaId(row: $row), $rows);
		$kept = array_flip(
			$this->applySchemaScopeReadRuleGuard(schemaIds: array_values(array_unique(array_filter($rowSchemas, 'is_int'))))
		);

		return array_values(
			array_filter(
				$rows,
				static fn (int $index): bool => $rowSchemas[$index] !== null && isset($kept[$rowSchemas[$index]]) === true,
				ARRAY_FILTER_USE_KEY
			)
		);
	}//end rowsWithReadRules()

	/**
	 * The caller's page of an envelope whose `results` hold the whole guarded list.
	 *
	 * `total` becomes the number of rows kept, and the page is cut here.
	 *
	 * @param array                       $result The envelope, `results` holding every row kept.
	 * @param array{limit: int, offset: int} $page   The caller's page.
	 *
	 * @return array The envelope with the page's rows, `total`, `limit` and `offset`.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function pagedEnvelope(array $result, array $page): array {
		$result['total'] = count($result['results']);
		$result['results'] = array_slice($result['results'], $page['offset'], $page['limit']);
		$result['limit'] = $page['limit'];
		$result['offset'] = $page['offset'];
		return $result;
	}//end pagedEnvelope()

	/**
	 * The numeric schema id of a result row (array or serialisable entity).
	 *
	 * @param mixed $row A result row.
	 *
	 * @return int|null The schema id, or null when the row carries none.
	 *
	 * @spec exclude Private helper of applyReadRuleGuardToRows(); no behaviour of its own.
	 */
	private function rowSchemaId(mixed $row): ?int {
		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			$row = $row->jsonSerialize();
		}

		$schemaId = null;
		if (is_array($row) === true) {
			$schemaId = ($row['@self']['schema'] ?? null);
		}

		if (is_numeric($schemaId) === false) {
			return null;
		}

		return (int)$schemaId;
	}//end rowSchemaId()

	/**
	 * Resolve the register + schema union that /api/search covers for this request.
	 *
	 * Central discriminator for SCH-PFTS-CAT-001..003:
	 *   1. Explicit `_catalog` (single slug) → that catalog's registers + schemas.
	 *   2. Explicit `_catalogi[]` (array of slugs) → union across the resolved catalogs.
	 *   3. No param → union across every catalog where `listed: true` AND `published`
	 *      is in the past. This is the SCH-PFTS-CAT-002 default that mirrors the
	 *      pre-WOO-536 anon-visible scope discipline (#733 cross-catalog leak,
	 *      #734 anonymous DoS — both stay closed under this rule).
	 *
	 * Unknown slugs are silently dropped from the union so a typo does not fail the
	 * whole request. The caller MUST inspect the returned `schemas` array and
	 * fail-closed if empty (empty envelope).
	 *
	 * @param array $queryParams Raw request query dict.
	 *
	 * @return array{registers: int[], schemas: int[]}
	 *
	 * @spec openspec/specs/search/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CatalogScopeIds::forCatalog() is a pure function over the catalogue.
	 */
	private function resolveCatalogScope(array $queryParams): array {
		$catalogiService = $this->catalogiServiceOrNull();
		if ($catalogiService === null) {
			return ['registers' => [], 'schemas' => []];
		}

		$singleCatalog = ($queryParams['_catalog'] ?? null);
		$multiCatalog = ($queryParams['_catalogi'] ?? []);

		// 1. Explicit single-catalog scope.
		if (is_string($singleCatalog) === true && $singleCatalog !== '') {
			return $this->singleCatalogScope(catalogiService: $catalogiService, slug: $singleCatalog);
		}

		// 2. Explicit multi-catalog union; unknown and unpublished slugs drop out silently.
		if (is_array($multiCatalog) === true && empty($multiCatalog) === false) {
			return $this->unionCatalogScopes(catalogs: $this->publicCatalogsBySlugs(catalogiService: $catalogiService, slugs: $multiCatalog));
		}

		// 3. Default — union of listed+published catalogs.
		return $this->unionCatalogScopes(catalogs: $this->listListedPublishedCatalogs(catalogiService: $catalogiService));
	}//end resolveCatalogScope()

	/**
	 * The scope of one public catalogue by slug; empty when the slug is unknown or unpublished.
	 *
	 * @param object $catalogiService The CatalogiService.
	 * @param string $slug The catalogue slug.
	 *
	 * @return array{registers: int[], schemas: int[]} The catalogue's scope.
	 *
	 * @spec openspec/specs/search/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CatalogScopeIds::forCatalog() is a pure function over the catalogue.
	 */
	private function singleCatalogScope(object $catalogiService, string $slug): array {
		$catalog = $this->publicCatalogBySlug(catalogiService: $catalogiService, slug: $slug);
		if ($catalog === null) {
			return ['registers' => [], 'schemas' => []];
		}

		return CatalogScopeIds::forCatalog(catalog: $catalog);
	}//end singleCatalogScope()

	/**
	 * The CatalogiService from the container, or null (and a warning) when it cannot be resolved.
	 *
	 * @return object|null The service, or null when unavailable.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function catalogiServiceOrNull(): ?object {
		try {
			return $this->container->get('OCA\\OpenCatalogi\\Service\\CatalogiService');
		} catch (\Throwable $e) {
			$this->logger?->warning('WOO-536: CatalogiService unavailable', ['error' => $e->getMessage()]);
			return null;
		}
	}//end catalogiServiceOrNull()

	/**
	 * A catalog by slug, or null when it does not exist or is not published yet.
	 *
	 * C2: an unpublished catalog must be indistinguishable from a non-existent
	 * one on the public endpoint — else anonymous callers could probe for drafts
	 * by slug-guessing. `getCatalogBySlug` uses `_rbac:false`, so the published
	 * predicate is re-applied here.
	 *
	 * @param object $catalogiService The CatalogiService.
	 * @param string $slug The catalog slug.
	 *
	 * @return array|null The catalog, or null.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function publicCatalogBySlug(object $catalogiService, string $slug): ?array {
		$catalog = $catalogiService->getCatalogBySlug($slug);
		if ($catalog === null || $this->isCatalogPubliclyAvailable(catalog: $catalog) === false) {
			return null;
		}

		return $catalog;
	}//end publicCatalogBySlug()

	/**
	 * The published catalogs among the given slugs, in order; other entries drop out.
	 *
	 * @param object $catalogiService The CatalogiService.
	 * @param array $slugs The requested slugs; non-string and empty entries are skipped.
	 *
	 * @return array The catalogs.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function publicCatalogsBySlugs(object $catalogiService, array $slugs): array {
		$catalogs = [];
		foreach ($slugs as $slug) {
			if (is_string($slug) === false || $slug === '') {
				continue;
			}

			$catalog = $this->publicCatalogBySlug(catalogiService: $catalogiService, slug: $slug);
			if ($catalog !== null) {
				$catalogs[] = $catalog;
			}
		}

		return $catalogs;
	}//end publicCatalogsBySlugs()

	/**
	 * The union of the register and schema ids of the given catalogs, without duplicates.
	 *
	 * @param array $catalogs The catalogs.
	 *
	 * @return array{registers: int[], schemas: int[]}
	 *
	 * @spec openspec/specs/search/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CatalogScopeIds::forCatalog() is a pure function over the catalogue.
	 */
	private function unionCatalogScopes(array $catalogs): array {
		$regs = [];
		$schemas = [];
		foreach ($catalogs as $catalog) {
			$scope = CatalogScopeIds::forCatalog(catalog: $catalog);
			$regs = array_merge($regs, $scope['registers']);
			$schemas = array_merge($schemas, $scope['schemas']);
		}

		return [
			'registers' => array_values(array_unique($regs)),
			'schemas' => array_values(array_unique($schemas)),
		];

	}//end unionCatalogScopes()

	/**
	 * Enumerate catalogs eligible for the anonymous default scope: `listed: true`
	 * AND `published` is set to a datetime in the past (or absent — treated as
	 * "not yet published" and excluded).
	 *
	 * Uses `CatalogiService::getObjectService()` to hit the catalog register directly
	 * with `_rbac: false` — the catalog's OWN authorization determines its visibility
	 * via the `listed` + `published` predicate here, not RBAC on the catalog register.
	 *
	 * @param object $catalogiService The OC CatalogiService (resolved via container).
	 *
	 * @return array<int, array> List of catalog jsonSerialize() arrays.
	 */
	private function listListedPublishedCatalogs(object $catalogiService): array {
		$out = [];
		foreach ($this->listedCatalogRows(catalogiService: $catalogiService) as $catalogEntity) {
			$catalog = $this->catalogArray(catalog: $catalogEntity);
			if ($catalog !== null && $this->isCatalogPubliclyAvailable(catalog: $catalog) === true) {
				$out[] = $catalog;
			}
		}

		return $out;
	}//end listListedPublishedCatalogs()

	/**
	 * A catalog row as its jsonSerialize() array.
	 *
	 * @param mixed $catalog The catalog row: an array, or an entity to serialise.
	 *
	 * @return array|null The array; null when the entity cannot be serialised, so the catalog is skipped.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function catalogArray(mixed $catalog): ?array {
		if (is_array($catalog) === true) {
			return $catalog;
		}

		try {
			return $catalog->jsonSerialize();
		} catch (\Throwable $e) {
			return null;
		}

	}//end catalogArray()

	/**
	 * The `listed: true` catalog rows of the catalog register, read outside RBAC and
	 * multitenancy; empty when OpenRegister, the catalog register or schema is missing,
	 * or the search fails.
	 *
	 * `searchObjects` is the non-paginated variant. The `published <= now` check in
	 * {@see listListedPublishedCatalogs()} covers the visibility branch RBAC would
	 * otherwise encode; `listed` is a business-scope filter the schema read rules do
	 * not carry, so the query names it.
	 *
	 * @param object $catalogiService The OC CatalogiService.
	 *
	 * @return iterable<mixed> The catalog rows, arrays or serialisable objects.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function listedCatalogRows(object $catalogiService): iterable {
		try {
			return $this->searchListedCatalogs(catalogiService: $catalogiService);
		} catch (\Throwable $e) {
			$this->logger?->warning('WOO-536: enumerating listed+published catalogs failed', ['error' => $e->getMessage()]);
			return [];
		}
	}//end listedCatalogRows()

	/**
	 * Search the listed catalogs, or nothing when the object service or the scope is missing.
	 *
	 * @param object $catalogiService The catalogi service.
	 *
	 * @return iterable The rows.
	 */
	private function searchListedCatalogs(object $catalogiService): iterable {
		$objectService = $catalogiService->getObjectService();
		$scope = $this->catalogRegisterScope();
		if ($objectService === null || $scope === null) {
			return [];
		}

		return $objectService->searchObjects(query: ['@self' => $scope, 'listed' => true], _rbac: false, _multitenancy: false);
	}//end searchListedCatalogs()

	/**
	 * The configured catalog register and schema, or null (with a warning) when either is not set.
	 *
	 * @return array{register: string, schema: string}|null
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function catalogRegisterScope(): ?array {
		$scope = [
			'register' => ($this->config?->getValueString('opencatalogi', 'catalog_register', '') ?? ''),
			'schema' => ($this->config?->getValueString('opencatalogi', 'catalog_schema', '') ?? ''),
		];
		if ($scope['register'] === '' || $scope['schema'] === '') {
			$this->logger?->warning(
				'WOO-536: catalog_register or catalog_schema app-config is not set — /api/search default scope will be empty',
				['catalog_register' => $scope['register'], 'catalog_schema' => $scope['schema']]
			);
			return null;
		}

		return $scope;
	}//end catalogRegisterScope()

	/**
	 * Predicate: a catalog is publicly available when its `published` field
	 * exists AND parses AND is on or before "now". Extracted so the explicit-slug
	 * paths in {@see resolveCatalogScope()} and the default-scope enumeration in
	 * {@see listListedPublishedCatalogs()} apply the same rule.
	 *
	 * @param array $catalog The catalog jsonSerialize()d array.
	 *
	 * @return bool True when the catalog is publicly available (published in past).
	 */
	private function isCatalogPubliclyAvailable(array $catalog): bool {
		$published = ($catalog['published'] ?? null);
		if (is_string($published) === false || $published === '') {
			return false;
		}
		try {
			return new DateTimeImmutable($published) <= new DateTimeImmutable('now');
		} catch (\Throwable $e) {
			return false;
		}

	}//end isCatalogPubliclyAvailable()

	/**
	 * Whether the current caller is anonymous (no logged-in user).
	 *
	 * Consumed by {@see \OCA\OpenCatalogi\Controller\PublicationsController::getUses}
	 * and `::getUsedBy` to gate anonymous access to relationship endpoints on
	 * non-public root objects. Fail-closed: treats an unavailable session as
	 * anonymous so the stricter visibility rule applies.
	 *
	 * @return boolean True when no user session is available or no user is logged in.
	 *
	 * @spec exclude Visibility helper for the public relation-endpoint published-predicate guard.
	 */
	public function isAnonymous(): bool {
		if ($this->userSession === null) {
			// Fail closed: when the session is unavailable, treat the caller as anonymous
			// so the published-predicate guard applies the stricter visibility rule.
			return true;
		}

		return $this->userSession->getUser() === null;
	}//end isAnonymous()

	/**
	 * Determine whether an object is publicly visible (published and not depublished).
	 *
	 * Mirrors the live OpenRegister RBAC visibility model (APB-006), the same rule
	 * the public publications API and the frontend `publicationStatus` helpers use:
	 * an object is public when its own `publicationDate` field is set and is at or
	 * before "now", and either carries no `depublicationDate` or one still in the
	 * future. The removed object-level `@self.published` predicate is not consulted.
	 *
	 * @param array $objectData The serialized object data (own fields + `@self` envelope).
	 *
	 * A publication limited to signed-in readers (`audience` set to anything but
	 * `public`) is never public, the same check the `group: public` read rule
	 * makes (REQ-PSR-002). An object without `audience` takes the schema default,
	 * `public`.
	 *
	 * @return boolean True when the object is currently published.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-every-public-surface-leaves-a-sign-in-publication-out-req-psr-002
	 */
	public function isObjectPublic(array $objectData): bool {
		if (($objectData['audience'] ?? 'public') !== 'public') {
			return false;
		}

		$now = time();
		return $this->hasStartedPublishing(date: ($objectData['publicationDate'] ?? null), now: $now)
			&& $this->isNotYetDepublished(date: ($objectData['depublicationDate'] ?? null), now: $now);
	}//end isObjectPublic()

	/**
	 * Whether a publication date is set, parses, and lies in the past.
	 *
	 * @param mixed $date The stored publication date.
	 * @param int $now The current Unix time.
	 *
	 * @return bool True when publishing has begun.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function hasStartedPublishing(mixed $date, int $now): bool {
		if ($date === null || $date === '') {
			return false;
		}

		$time = strtotime((string)$date);
		return ($time !== false && $time <= $now);
	}//end hasStartedPublishing()

	/**
	 * Whether a depublication date is absent, unparseable, or still in the future.
	 *
	 * @param mixed $date The stored depublication date.
	 * @param int $now The current Unix time.
	 *
	 * @return bool True when the publication has not been withdrawn yet.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function isNotYetDepublished(mixed $date, int $now): bool {
		if ($date === null || $date === '') {
			return true;
		}

		$time = strtotime((string)$date);
		return ($time === false || $time > $now);
	}//end isNotYetDepublished()

	/**
	 * Find the `publication` schema id inside the resolved scope so document rows can
	 * be enriched with their linked publication summary. When the scope does not
	 * include the publication schema (e.g. a catalog-scoped search across only
	 * `besluit` + `verzoek`), returns null and document→publication refinement is
	 * simply skipped for that request.
	 *
	 * Populates `$schemaSlugById` for every scope schema visited (even after the
	 * `publication` match is found), so the row-loop's later slug lookups reuse
	 * the same per-request cache instead of re-hitting the mapper (M3).
	 *
	 * @param object $schemaMapper OR SchemaMapper.
	 * @param int[] $scopeSchemas Schema ids in the resolved scope.
	 * @param array<int, string|null> $schemaSlugById Per-request slug cache (by reference).
	 *                                                Callers must annotate their local
	 *                                                `[]` with an inline `@var` tag so
	 *                                                phpstan tracks the type across the
	 *                                                pass-by-ref boundary.
	 *
	 * @return int|null Publication schema id when present in scope, null otherwise.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function resolvePublicationSchemaId(object $schemaMapper, array $scopeSchemas, array &$schemaSlugById): ?int {
		$publicationSchemaId = null;
		foreach ($scopeSchemas as $sid) {
			$sidInt = (int)$sid;
			if (array_key_exists($sidInt, $schemaSlugById) === false) {
				$schemaSlugById[$sidInt] = $this->schemaSlugOf(schemaMapper: $schemaMapper, schemaId: $sidInt);
			}

			if ($schemaSlugById[$sidInt] === 'publication') {
				$publicationSchemaId = ($publicationSchemaId ?? $sidInt);
			}
		}

		return $publicationSchemaId;
	}//end resolvePublicationSchemaId()

	/**
	 * The slug of one schema as the SchemaMapper gives it, or null when it has none or the lookup failed.
	 *
	 * $schemaMapper is typed `object` (OR is an optional dependency, resolved via the
	 * container), so phpstan cannot infer getSlug()'s return type: a slug that is not
	 * a string is normalised to null, keeping the slug cache `array<int, string|null>`.
	 *
	 * @param object $schemaMapper OR SchemaMapper.
	 * @param int    $schemaId     The schema id.
	 *
	 * @return string|null The slug.
	 *
	 * @spec openspec/specs/search/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function schemaSlugOf(object $schemaMapper, int $schemaId): ?string {
		try {
			$slug = $schemaMapper->find($schemaId)->getSlug();
		} catch (\Throwable $e) {
			return null;
		}

		if (is_string($slug) === true) {
			return $slug;
		}

		return null;
	}//end schemaSlugOf()

	/**
	 * Extract the numeric schema id from a serialized object row's `@self.schema`.
	 *
	 * @param array $rowArray The serialized object row.
	 *
	 * @return integer|null The schema id, or null when absent/non-numeric.
	 *
	 * @spec exclude Row-shape plumbing; no domain behavior of its own.
	 */
	private function extractSchemaId(array $rowArray): ?int {
		$schema = ($rowArray['@self']['schema'] ?? ($rowArray['schema'] ?? null));
		if (is_array($schema) === true) {
			$schema = ($schema['id'] ?? null);
		}

		if ($schema === null || is_numeric($schema) === false) {
			return null;
		}

		return (int)$schema;
	}//end extractSchemaId()

	/**
	 * Resolve the linked publication's `{id, slug, title}` summary for a document row.
	 *
	 * Looks the linked publication up by slug (denormalised on the document's own
	 * `publication.slug` property) so the response can carry the publication's real
	 * UUID even though the authored document payload only carries `slug` + `title`
	 * (design.md "Seed publications" — the UUID does not exist until import). Results
	 * are cached per request so a page of documents linking the same publication only
	 * issues one lookup per unique slug.
	 *
	 * Stap 5a (WOO-536): replaces the denormalised `publication.slug` string lookup
	 * with a per-document `_relations_contains` query on the publication schema. The
	 * OR-side relation graph is authoritative, so a slug rename no longer detaches
	 * documents from the envelope.
	 *
	 * The query runs under OR's schema-level RBAC. Anonymous callers see only the
	 * public-group-eligible linked publication. If OR returns nothing, the linked
	 * publication either does not exist, is not public under the caller's effective
	 * context, or the document is genuinely unlinked — all three collapse to "drop the
	 * row" (transitive visibility). The read runs as an anonymous caller for every
	 * session (WOO-578), so "the caller's effective context" is always the public one.
	 *
	 * N4b (WOO-536 plan): a document related to multiple publications resolves to the
	 * OLDEST-by-created linked publication (most stable link — does not change as new
	 * publications are added). Documented as a known approximation.
	 *
	 * The run carries the publication register (null when the outer scope spans
	 * multiple registers, so the query falls back to the multi-schema search path),
	 * the publication schema in scope, and two per-request caches: document uuid to
	 * summary, and publication slug to summary. The slug cache prevents an
	 * O(N × 500) scan regression when N documents on one page share the same
	 * `_relations['publication.slug']`.
	 *
	 * @param array $documentRow The document row (post `@self.schema` rewrite).
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array{summary: array{id:string,slug:string,title:string}, public: bool}|null
	 *
	 * @spec openspec/changes/fix-fts-catalog-model-alignment/tasks.md
	 */
	private function resolveDocumentPublicationSummary(array $documentRow, PublicSearchAssembly $run): ?array {
		$documentUuid = ($documentRow['@self']['id'] ?? ($documentRow['id'] ?? null));
		if (is_string($documentUuid) === false || $documentUuid === '') {
			return null;
		}

		if (array_key_exists($documentUuid, $run->publicationCache) === true) {
			return $run->publicationCache[$documentUuid];
		}

		$summary = $this->publicationFromCarriedLinks(documentRow: $documentRow, run: $run);
		if ($summary === null) {
			$summary = $this->publicationFromRefinement(documentUuid: $documentUuid, run: $run);
		}

		$run->publicationCache[$documentUuid] = $summary;
		return $summary;
	}//end resolveDocumentPublicationSummary()

	/**
	 * The first publication a document's carried links resolve to, tried in the
	 * order {@see carriedPublicationLinks()} lists them.
	 *
	 * @param array $documentRow The document row.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array{summary: array{id:string,slug:string,title:string}, public: bool}|null
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function publicationFromCarriedLinks(array $documentRow, PublicSearchAssembly $run): ?array {
		foreach ($this->carriedPublicationLinks(documentRow: $documentRow) as $link) {
			$summary = $this->publicationByLink(link: $link, run: $run);
			if ($summary !== null) {
				return $summary;
			}
		}

		return null;
	}//end publicationFromCarriedLinks()

	/**
	 * The links to its publication a document row carries, in lookup order, as
	 * `[kind, value]` pairs where kind is `id` or `slug`. Empty values are left out.
	 *
	 * @param array $documentRow The document row.
	 *
	 * @return array<int, array{0: string, 1: string}> The links.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function carriedPublicationLinks(array $documentRow): array {
		// M1 fast-path: if the document row already carries a resolvable
		// `publication.id`, verify it points at a publicly-visible publication
		// via a targeted find() rather than fanning out into a relations query
		// per row. This eliminates the N+1 for well-formed documents seeded
		// with a denormalised publication summary. On any miss (missing id,
		// find() fails, or find() returns a non-public row), fall through to
		// the `_relations_contains` path below — the authoritative relation
		// graph remains the source of truth for divergent cases.
		$links = [['id', ($documentRow['publication']['id'] ?? null)]];

		// M1b: the carried summary may name the publication by SLUG and not by
		// id. That is the shape the fleet actually writes — a document is
		// created with `publication: {slug, title}` — and before this branch
		// existed it matched nothing: M1 above reads `publication.id`, M2 below
		// reads the `_relations` array rather than this property, and the
		// refinement query at the end asks the INVERSE question (a publication
		// whose relations contain this document), which document→publication
		// writes never answer.
		//
		// So a well-formed public document dropped out of every content-search
		// result, silently: the row is discarded by the `publicationSummary
		// === null` guard in assemblePublicSearchResults(), and an empty result
		// set is indistinguishable from "nothing matched".
		$links[] = ['slug', ($documentRow['publication']['slug'] ?? null)];

		// M2 fast-path: legacy documents store the linked publication in their
		// OWN `_relations` array — either as `publication` (UUID form, canonical)
		// or `publication.slug` (denormalised form, WOO-506 seed shape). Fase 5
		// Robert-plan assumed publication.documents[] (inverse), but the fleet
		// seed and existing writes point document→publication, not the other
		// way around. Query the publication schema by id or slug and let the
		// schema-level RBAC decide visibility.
		$relations = ($documentRow['@self']['relations'] ?? ($documentRow['_relations'] ?? []));
		if (is_array($relations) === true) {
			$links[] = ['id', ($relations['publication'] ?? null)];
			$links[] = ['slug', ($relations['publication.slug'] ?? null)];
		}

		return array_values(
			array_filter(
				$links,
				static fn (array $link): bool => is_string($link[1]) === true && $link[1] !== ''
			)
		);

	}//end carriedPublicationLinks()

	/**
	 * Resolve one carried link: an id through the fast-path find, a slug through
	 * the per-request slug cache.
	 *
	 * @param array $link The `[kind, value]` pair.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array{summary: array{id:string,slug:string,title:string}, public: bool}|null
	 *
	 * @psalm-param   array{0: string, 1: string} $link
	 * @phpstan-param array{0: string, 1: string} $link
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function publicationByLink(array $link, PublicSearchAssembly $run): ?array {
		if ($link[0] === 'id') {
			return $this->tryFastPathPublicationLookup(publicationId: $link[1], run: $run);
		}

		if (array_key_exists($link[1], $run->slugCache) === false) {
			$run->slugCache[$link[1]] = $this->tryPublicationSlugLookup(publicationSlug: $link[1], run: $run);
		}

		return $run->slugCache[$link[1]];
	}//end publicationByLink()

	/**
	 * The publication whose relations contain the document, oldest first, or null
	 * when the refinement fails or finds none.
	 *
	 * @param string $documentUuid The document's uuid.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array{summary: array{id:string,slug:string,title:string}, public: bool}|null
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function publicationFromRefinement(string $documentUuid, PublicSearchAssembly $run): ?array {
		$rows = $this->refinedPublicationRows(documentUuid: $documentUuid, run: $run);
		if ($rows === null) {
			return null;
		}

		$this->logRefinedRows(documentUuid: $documentUuid, rows: $rows);
		if (empty($rows) === true) {
			return null;
		}

		return $this->refinedPublicationSummary(publication: $rows[0]);
	}//end publicationFromRefinement()

	/**
	 * Log what the refinement found: no visible linked publication (info), or several (debug).
	 *
	 * N4a: no publicly-visible linked publication drops the document. N4b: a multi-linked
	 * document uses the oldest-by-created publication (documented approximation, most stable
	 * link); it fires on every hit-per-page, so debug keeps log volume sane on public deployments.
	 *
	 * @param string $documentUuid The document's uuid.
	 * @param array $rows The refined publication rows.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function logRefinedRows(string $documentUuid, array $rows): void {
		if (empty($rows) === true) {
			$this->logger?->info(
				'WOO-536: document has no publicly-visible linked publication',
				['documentUuid' => $documentUuid]
			);
			return;
		}

		if (count($rows) > 1) {
			$this->logger?->debug(
				'WOO-536: document linked to multiple publications; using oldest-by-created',
				['documentUuid' => $documentUuid, 'count' => count($rows)]
			);
		}
	}//end logRefinedRows()

	/**
	 * The `{id, slug, title}` summary of the publication a refinement returned.
	 *
	 * @param mixed $publication The publication row, as an array or a serialisable entity.
	 *
	 * @return array{summary: array{id:string,slug:string,title:string}, public: bool}
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function refinedPublicationSummary(mixed $publication): array {
		if (is_array($publication) === false) {
			$publication = $publication->jsonSerialize();
		}

		return [
			'summary' => [
				'id' => (string)($publication['@self']['id'] ?? ($publication['id'] ?? '')),
				'slug' => (string)($publication['@self']['slug'] ?? ($publication['slug'] ?? '')),
				'title' => (string)($publication['title'] ?? ''),
			],
			'public' => true,
		];

	}//end refinedPublicationSummary()

	/**
	 * The publication rows whose relations contain the document, or null when the
	 * refinement query failed (logged).
	 *
	 * @param string $documentUuid The document's uuid.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array|null The matching rows, or null on failure.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function refinedPublicationRows(string $documentUuid, PublicSearchAssembly $run): ?array {
		try {
			$matches = $this->searchAsAnonymous(
				objectService: $run->objectService,
				query: $this->refinementQuery(documentUuid: $documentUuid, run: $run)
			);
		} catch (\Throwable $e) {
			$this->logger?->warning(
				'WOO-536: document→publication refinement failed',
				['documentUuid' => $documentUuid, 'error' => $e->getMessage()]
			);
			return null;
		}

		return ($matches['results'] ?? []);
	}//end refinedPublicationRows()

	/**
	 * The per-document refinement query: the publications whose relations
	 * contain the document, oldest first. Under OR's schema-level RBAC,
	 * anonymous callers only see publications the `public` group is allowed to
	 * read — so a non-empty result guarantees the linked pub is public for
	 * every caller, because the read runs as an anonymous caller (WOO-578).
	 *
	 * @param string               $documentUuid The document's uuid.
	 * @param PublicSearchAssembly $run          The search being assembled.
	 *
	 * @return array<string, mixed> The query.
	 */
	private function refinementQuery(string $documentUuid, PublicSearchAssembly $run): array {
		$query = [
			'_schema' => $run->publicationSchemaId,
			'_relations_contains' => $documentUuid,
			'_limit' => 2,
			'_order' => ['@self.created' => 'asc'],
		];
		if ($run->refinementRegisterId !== null) {
			$query['_register'] = $run->refinementRegisterId;
		}

		return $query;
	}//end refinementQuery()

	/**
	 * Run a search as the anonymous caller, the same evaluation as the main
	 * search (WOO-578): the linked publication must be visible to an anonymous
	 * caller, not to the session.
	 *
	 * @param mixed                $objectService OpenRegister's object service.
	 * @param array<string, mixed> $query         The search.
	 *
	 * @return array The paginated answer.
	 */
	private function searchAsAnonymous(mixed $objectService, array $query): array {
		return $this->evaluateAsAnonymous(
			objectService: $objectService,
			operation: static fn (): array => $objectService->searchObjectsPaginated(
				query: $query,
				_rbac: true,
				_multitenancy: false
			)
		);
	}//end searchAsAnonymous()

	/**
	 * Fast-path publication lookup — verify that a carried publication id resolves
	 * to a publicly-visible publication row via a single {@see ObjectService::find()}
	 * call, avoiding the per-row `_relations_contains` fan-out.
	 *
	 * Under `_rbac: true` + `_multitenancy: false`, `find()` returns null when the
	 * publication is not publicly visible to an anonymous caller (draft,
	 * depublished, archived under the schema RBAC), so a non-null return guarantees
	 * the caller may embed the summary. On any failure the method returns null and
	 * the caller falls back to the relations-based path — authoritative but slower.
	 * The read runs as an anonymous caller (WOO-578), so "publicly visible" holds
	 * for every session — see the Stap 1 comment in {@see assemblePublicSearchResults()}.
	 *
	 * @param string $publicationId The UUID from the document row's carried summary.
	 * @param PublicSearchAssembly $run The search being assembled (ObjectService,
	 *                                  register scope hint, publication schema id).
	 *
	 * @return array{summary: array{id:string,slug:string,title:string}, public: bool}|null
	 */
	private function tryFastPathPublicationLookup(string $publicationId, PublicSearchAssembly $run): ?array {
		$publication = $this->anonymousFind(publicationId: $publicationId, run: $run);
		if ($publication === null) {
			return null;
		}

		return $this->publicSummaryOf(publication: $publication);

	}//end tryFastPathPublicationLookup()

	/**
	 * Read one publication by id as an anonymous caller; null when it is not found or the read threw.
	 *
	 * @param string $publicationId The publication id.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return mixed The publication, or null.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function anonymousFind(string $publicationId, PublicSearchAssembly $run): mixed {
		$objectService = $run->objectService;
		$options = new ObjectFindOptions(register: $run->refinementRegisterId, schema: $run->publicationSchemaId);

		try {
			// Same anonymous evaluation as the main search (WOO-578).
			return $this->evaluateAsAnonymous(
				objectService: $objectService,
				operation: static fn (): mixed => $objectService->find(id: $publicationId, options: $options, _rbac: true, _multitenancy: false)
			);
		} catch (\Throwable) {
			return null;
		}
	}//end anonymousFind()

	/**
	 * The embeddable summary of a publication the anonymous read returned, or null when it is archived.
	 *
	 * @param array|object $publication The publication as an array or a serialisable entity.
	 *
	 * @return array{summary: array{id:string,slug:string,title:string}, public: bool}|null
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function publicSummaryOf(array|object $publication): ?array {
		if (is_array($publication) === false) {
			$publication = $publication->jsonSerialize();
		}

		// Guard: RET-006 archived rows must never surface even if RBAC lets them through
		// (see B1 in the row loop above — same rule applies to the linked publication).
		if (($publication['status'] ?? null) === 'archived') {
			return null;
		}

		return $this->refinedPublicationSummary(publication: $publication);

	}//end publicSummaryOf()

	/**
	 * Slug-based fallback lookup for legacy document seeds that carry
	 * `_relations['publication.slug'] = <slug>` rather than a UUID.
	 *
	 * Scans the publication schema for the slug with the same schema-level RBAC
	 * gating as the UUID fast-path — for anonymous callers, a non-empty result
	 * guarantees the linked publication is publicly visible. Returns null on miss
	 * (unknown slug, non-public, archived) so the caller falls through to the
	 * `_relations_contains` path. The read runs as an anonymous caller for every
	 * session (WOO-578).
	 *
	 * @param string $publicationSlug The linked publication's slug.
	 * @param PublicSearchAssembly $run The search being assembled (ObjectService,
	 *                                  publication register id or null, publication
	 *                                  schema id in scope).
	 *
	 * @return array|null The public-visible publication summary + flag, or null on miss.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function tryPublicationSlugLookup(string $publicationSlug, PublicSearchAssembly $run): ?array {
		$rows = $this->scanPublicationSlugs(publicationSlug: $publicationSlug, run: $run);
		if ($rows === null) {
			return null;
		}

		$firstMatch = $this->firstSlugMatch(publicationSlug: $publicationSlug, rows: $rows);
		if ($firstMatch === null || ($firstMatch['status'] ?? null) === 'archived') {
			return null;
		}

		$id = (string)($firstMatch['@self']['id'] ?? ($firstMatch['id'] ?? ''));
		return ['summary' => ['id' => $id, 'slug' => (string)$publicationSlug, 'title' => (string)($firstMatch['title'] ?? '')], 'public' => true];

	}//end tryPublicationSlugLookup()

	/**
	 * The publication rows a slug scan returns, read as an anonymous caller.
	 *
	 * ObjectService::searchObjectsPaginated normalises the query differently
	 * for `@self.<field>` filters than the HTTP query parser does, so the slug
	 * match runs client-side instead of as a pushdown filter. Scope is
	 * `_schemas => [$publicationSchemaId]` (+ `_register` when the outer catalog
	 * scope collapses to one register), capped by `_limit: 500`. Slug collisions
	 * across registers on a multi-register scope are possible. The caller
	 * memoises the result per slug for the request (see $slugCache), so N
	 * documents sharing one slug pay the scan cost once. Legacy slugs beyond row
	 * 500 do not resolve; such fleets should migrate away from the denormalised
	 * `publication.slug` shape (WOO-506 legacy).
	 *
	 * @param string $publicationSlug The linked publication's slug, for the log.
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return mixed The scanned rows, or null when the scan threw.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function scanPublicationSlugs(string $publicationSlug, PublicSearchAssembly $run): mixed {
		$objectService = $run->objectService;
		$slugScanQuery = $this->slugScanQuery(run: $run);

		try {
			// Same anonymous evaluation as the main search (WOO-578).
			$matches = $this->evaluateAsAnonymous(
				objectService: $objectService,
				operation: static fn (): array => $objectService->searchObjectsPaginated(query: $slugScanQuery, _rbac: true, _multitenancy: false)
			);
		} catch (\Throwable $e) {
			$this->warnSlugScanThrew(publicationSlug: $publicationSlug, error: $e);
			return null;
		}

		return ($matches['results'] ?? []);
	}//end scanPublicationSlugs()

	/**
	 * Log that the slug scan threw; the lookup then falls through as unresolved.
	 *
	 * @param string $publicationSlug The linked publication's slug.
	 * @param \Throwable $error What the scan threw.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function warnSlugScanThrew(string $publicationSlug, \Throwable $error): void {
		$this->logger?->warning(
			'WOO-536: slug scan threw',
			['slug' => $publicationSlug, 'error' => $error->getMessage()]
		);
	}//end warnSlugScanThrew()

	/**
	 * The query of the slug scan: the publication schema, capped at 500 rows, in the refinement register when set.
	 *
	 * @param PublicSearchAssembly $run The search being assembled.
	 *
	 * @return array The OpenRegister query.
	 *
	 * @psalm-return   array<string, mixed>
	 * @phpstan-return array<string, mixed>
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function slugScanQuery(PublicSearchAssembly $run): array {
		$query = [
			'_schemas' => [$run->publicationSchemaId],
			'_limit' => 500,
		];
		if ($run->refinementRegisterId !== null) {
			$query['_register'] = $run->refinementRegisterId;
		}

		return $query;
	}//end slugScanQuery()

	/**
	 * The first scanned publication whose `@self.slug` (or else `slug`) is the given slug.
	 *
	 * OR does not SQL-UNIQUE `slug` at the schema layer, so a collision is
	 * logged at debug (parity with N4b in the `_relations_contains` path; debug
	 * keeps log volume sane on hot public endpoints) and the first row wins.
	 *
	 * @param string $publicationSlug The linked publication's slug.
	 * @param mixed $rows The scanned rows, arrays or serialisable objects.
	 *
	 * @return array|null The first match as an array, or null.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function firstSlugMatch(string $publicationSlug, mixed $rows): ?array {
		$firstMatch = null;
		$matchCount = 0;
		foreach ($rows as $publication) {
			$publication = $this->rowAsArray(row: $publication);
			if (($publication['@self']['slug'] ?? ($publication['slug'] ?? '')) !== $publicationSlug) {
				continue;
			}

			$matchCount++;
			$firstMatch = ($firstMatch ?? $publication);
		}

		$this->debugSlugCollision(publicationSlug: $publicationSlug, count: $matchCount);

		return $firstMatch;
	}//end firstSlugMatch()

	/**
	 * A scanned row as an array: arrays pass through, serialisable objects are serialised.
	 *
	 * @param mixed $row The scanned row.
	 *
	 * @return array The row.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function rowAsArray(mixed $row): array {
		if (is_array($row) === true) {
			return $row;
		}

		return $row->jsonSerialize();
	}//end rowAsArray()

	/**
	 * Log at debug when one slug matched several rows; the first scanned wins.
	 *
	 * @param string $publicationSlug The slug.
	 * @param int $count How many rows matched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function debugSlugCollision(string $publicationSlug, int $count): void {
		if ($count < 2) {
			return;
		}

		$this->logger?->debug(
			'WOO-536: publication slug matched multiple rows; using first-scanned',
			['slug' => $publicationSlug, 'count' => $count]
		);
	}//end debugSlugCollision()

	/**
	 * Find the register and schema IDs for an object UUID within a constrained scope.
	 *
	 * Locates which OpenRegister (register × schema) pair holds a given UUID, always
	 * scoped to the caller-supplied register/schema lists. The lookup goes through
	 * OpenRegister's `ObjectService` (ADR-022: consume OR abstractions) rather than
	 * issuing raw SQL against OR's internal per-register/per-schema storage tables or
	 * probing the DBMS catalog for their existence. OR remains free to change its
	 * physical storage layout without breaking opencatalogi.
	 *
	 * The legacy platform-wide search across every magic table is gone (#734) — it was
	 * an anonymous-reachable DoS vector and also leaked cross-catalog objects (#733).
	 * Callers MUST pass non-empty $allowedRegisters and $allowedSchemas; otherwise the
	 * method returns null without touching OpenRegister.
	 *
	 * @param string $uuid The UUID of the object to find.
	 * @param array<int|string>|null $allowedRegisters Register IDs the search may touch.
	 * @param array<int|string>|null $allowedSchemas Schema IDs the search may touch.
	 *
	 * @return array{register: int, schema: int}|null The register/schema IDs, or null.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md
	 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-4
	 */
	public function findObjectLocation(string $uuid, ?array $allowedRegisters = null, ?array $allowedSchemas = null): ?array {
		// Fail closed: without an explicit constraint there is NO platform-wide scan
		// (the post-#734 behaviour).
		$pairs = self::locationPairs(registers: $allowedRegisters, schemas: $allowedSchemas);
		if ($pairs === []) {
			return null;
		}

		$objectService = $this->getObjectService();
		if ($objectService === null) {
			return null;
		}

		// Locate the object by asking OpenRegister to resolve it within each
		// constrained (register × schema) pair. The location lookup is visibility-
		// agnostic (_rbac: false) — it mirrors the previous behaviour of locating an
		// object's home pair; callers re-apply their own RBAC/visibility filter on the
		// subsequent read. No raw SQL and no knowledge of OR's table layout.
		return $this->firstPairHolding(objectService: $objectService, uuid: $uuid, pairs: $pairs);
	}//end findObjectLocation()

	/**
	 * The first (register, schema) pair that holds the object.
	 *
	 * @param object $objectService The OpenRegister object service
	 * @param string $uuid          The object uuid
	 * @param array  $pairs         The (register, schema) pairs to try
	 *
	 * @return array|null The pair, or null when none holds the object
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function firstPairHolding(object $objectService, string $uuid, array $pairs): ?array {
		foreach ($pairs as $pair) {
			if ($this->pairHoldsObject(objectService: $objectService, lookup: ['id' => $uuid] + $pair) === true) {
				return $pair;
			}
		}

		return null;
	}//end firstPairHolding()


	/**
	 * Every (register, schema) pair of the numeric ids of both lists, registers outer;
	 * other entries are skipped, and a missing or empty list gives no pairs.
	 *
	 * @param array<int|string>|null $registers The allowed register ids.
	 * @param array<int|string>|null $schemas The allowed schema ids.
	 *
	 * @return array<int, array{register: int, schema: int}>
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md
	 */
	private static function locationPairs(?array $registers, ?array $schemas): array {
		$pairs = [];
		foreach (array_filter((array)$registers, 'is_numeric') as $register) {
			foreach (array_filter((array)$schemas, 'is_numeric') as $schema) {
				$pairs[] = ['register' => (int)$register, 'schema' => (int)$schema];
			}
		}

		return $pairs;
	}//end locationPairs()

	/**
	 * Whether OpenRegister finds the object in one register and schema, outside RBAC
	 * and multitenancy; a lookup that throws reads as not found.
	 *
	 * @param object $objectService The OpenRegister ObjectService.
	 * @param array{id: string, register: int, schema: int} $lookup The object id and the pair.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md
	 */
	private function pairHoldsObject(object $objectService, array $lookup): bool {
		try {
			$object = $objectService->find(
				id: $lookup['id'],
				options: new ObjectFindOptions(register: $lookup['register'], schema: $lookup['schema']),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Exception $e) {
			return false;
		}

		return $object !== null;
	}//end pairHoldsObject()

	/**
	 * Run an OpenRegister read as an anonymous caller (SCH-PFTS-001 / WOO-578).
	 *
	 * OpenRegister's `ObjectService::runAsAnonymous()` clears the session subject
	 * for the duration of the callable, so admin bypass, owner grants and group
	 * rules stay out of the evaluation and every caller gets the same rows and
	 * the same `total`. It is a server-side primitive: nothing in the request
	 * can switch it on or off.
	 *
	 * The guard exists because this app has been taken down once by a hard
	 * dependency on an OR primitive that was removed (WOO-551, `Unknown named
	 * parameter $_rbacAsPublic`). On an OpenRegister without the method the
	 * read runs with the caller's session — the WOO-551 behaviour — and says
	 * so in the log once per request, so the drift is visible, not silent.
	 *
	 * @param object $objectService The OpenRegister ObjectService.
	 * @param callable $operation The read to perform.
	 *
	 * @return mixed Whatever the read returns.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function evaluateAsAnonymous(object $objectService, callable $operation): mixed {
		if (method_exists($objectService, 'runAsAnonymous') === true) {
			$this->recordPublicOnly();
			return $objectService->runAsAnonymous($operation);
		}

		// Without the primitive the read runs with the caller's session: it is
		// public-only only when that caller is anonymous.
		if ($this->isAnonymous() === true) {
			$this->recordPublicOnly();
		}

		if ($this->warnedAboutMissingAnonymousScope === false) {
			$this->warnedAboutMissingAnonymousScope = true;
			// `error`, not `warning`: the endpoint keeps answering, but its
			// uniform-visibility contract is silently not being kept, and a warning
			// is routinely filtered on a busy public deployment. The message names
			// the fix rather than only the symptom.
			$this->logger?->error(self::MISSING_ANONYMOUS_SCOPE);
		}

		return $operation();
	}//end evaluateAsAnonymous()

	/**
	 * Record that the query ran as the anonymous public reader (REQ-ASF-001).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	private function recordPublicOnly(): void {
		$this->appliedFilters?->record(
			name: AppliedFilters::PUBLIC_ONLY,
			value: true,
			reason: 'Only what an anonymous reader may see is listed.'
		);
	}//end recordPublicOnly()

	/**
	 * Resolve the OpenRegister ObjectService from the container.
	 *
	 * @return object|null The OpenRegister ObjectService, or null when OR is unavailable.
	 *
	 * @spec exclude Lazy dependency-injection accessor for the OR ObjectService; pure
	 *       framework plumbing, no domain behavior.
	 */
	private function getObjectService(): ?object {
		try {
			return $this->container->get('OCA\OpenRegister\Service\ObjectService');
		} catch (\Throwable $e) {
			return null;
		}

	}//end getObjectService()

	/**
	 * Build the ObjectService search query for a catalog index request.
	 *
	 * Merges the incoming request parameters with catalog-level schema/register filters,
	 * handles multi-schema and multi-register cases, and strips non-universal _order fields
	 * when searching across multiple registers.
	 *
	 * @param array $catalog Catalog data array (keys: schemas, registers).
	 * @param array $queryParams Raw request query parameters from IRequest::getParams().
	 * @param object $objectService ObjectService instance (already resolved from container).
	 *
	 * @return array The merged and sanitised search query ready for searchObjectsPaginated().
	 *
	 * @spec exclude Query-assembly plumbing extracted from PublicationsController; translates
	 *       request params into an ObjectService search query, no domain behavior of its own.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CatalogScopeIds::forCatalog() is a pure function
	 */
	public function buildCatalogSearchQuery(array $catalog, array $queryParams, object $objectService): array {
		$searchQuery = $this->requestSearchQuery(queryParams: $queryParams, objectService: $objectService);

		// The scope's ids as the search route reads them: positive ints only, each once,
		// so a word in `registers` never becomes `_register = 0` and a catalog holding
		// ['19', 19] does not list everything twice.
		$scope = CatalogScopeIds::forCatalog(catalog: $catalog);
		$scope = ['schemas' => array_values(array_unique($scope['schemas'])), 'registers' => array_values(array_unique($scope['registers']))];
		$this->recordCatalogScope(schemaIds: $scope['schemas'], registerIds: $scope['registers']);

		return self::withRegisterScope(searchQuery: self::withSchemaScope(searchQuery: $searchQuery, scope: $scope), registers: $scope['registers']);
	}//end buildCatalogSearchQuery()

	/**
	 * The request parameters as an ObjectService query, without the caller's scope.
	 *
	 * OpenRegister's query builder handles the dot-to-underscore conversion. The scope is
	 * the (guarded) catalog's, never the caller's: without the strip a
	 * `?schema=<S>&register=<R>` became `@self.schema`, which OR prefers over `_schemas`
	 * (WOO-581 review). A JSON-encoded `_order` (as nextcloud-vue's buildQueryString
	 * sends it) becomes an array.
	 *
	 * @param array $queryParams Raw request query parameters.
	 * @param object $objectService The OpenRegister ObjectService.
	 *
	 * @return array
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::strip() is a pure function
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private function requestSearchQuery(array $queryParams, object $objectService): array {
		$searchQuery = CallerScope::strip(
			query: array_merge($objectService->buildSearchQuery($queryParams), ['_includeDeleted' => false]),
			appliedFilters: $this->appliedFilters
		);
		unset($searchQuery['catalogSlug'], $searchQuery['fq']);
		// REQ-PRS-003: `sourceIdentifier` matches public entries only.
		$searchQuery = SourceIdentifierFilter::forPublicQuery(query: $searchQuery, params: $queryParams);

		if (isset($searchQuery['_order']) === true && is_string($searchQuery['_order']) === true) {
			$decodedOrder = json_decode($searchQuery['_order'], true);
			if (is_array($decodedOrder) === true) {
				$searchQuery['_order'] = $decodedOrder;
			}
		}

		return $searchQuery;
	}//end requestSearchQuery()

	/**
	 * The query with the catalog's schemas as `_schemas`, and `_schema` only for one schema in one register.
	 *
	 * Only the magic-mapper fast path gets a scalar `_schema`. A scalar schema without a
	 * scalar register takes neither OR's multi-schema route nor its single-schema route,
	 * and falls through to the all-tables `_ids` lookup, outside the guarded scope
	 * (WOO-581 review round 2). The guard itself produces that shape: [S_ok, S_open] ×
	 * [R1, R2] becomes [S_ok] × [R1, R2].
	 *
	 * @param array $searchQuery The query.
	 * @param array{schemas: array<int, int>, registers: array<int, int>} $scope The catalog's ids.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private static function withSchemaScope(array $searchQuery, array $scope): array {
		if ($scope['schemas'] === []) {
			return $searchQuery;
		}

		$searchQuery['_schemas'] = $scope['schemas'];
		unset($searchQuery['_schema']);
		if (count($scope['schemas']) === 1 && count($scope['registers']) === 1) {
			$searchQuery['_schema'] = $scope['schemas'][0];
		}

		return $searchQuery;
	}//end withSchemaScope()

	/**
	 * The query with the catalog's registers: `_register` for one, `_registers` for more.
	 *
	 * Across registers, schemas may name their properties differently (`name`, `naam`),
	 * so `_order` keeps only the metadata fields every magic table has.
	 *
	 * @param array $searchQuery The query.
	 * @param array<int, int> $registers The catalog's register ids.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private static function withRegisterScope(array $searchQuery, array $registers): array {
		if ($registers === []) {
			return $searchQuery;
		}

		if (count($registers) === 1) {
			$searchQuery['_register'] = $registers[0];
			return $searchQuery;
		}

		$searchQuery['_registers'] = $registers;
		$searchQuery['_register'] = null;

		return self::withUniversalOrder(searchQuery: $searchQuery);
	}//end withRegisterScope()

	/**
	 * The search query with its ordering narrowed to the fields every register has.
	 *
	 * @param array $searchQuery The search query
	 *
	 * @return array The query; without `_order` when no universal field is left
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private static function withUniversalOrder(array $searchQuery): array {
		if (empty($searchQuery['_order']) === false && is_array($searchQuery['_order']) === true) {
			$searchQuery['_order'] = array_filter($searchQuery['_order'], self::isUniversalOrderField(...), ARRAY_FILTER_USE_KEY);
			if ($searchQuery['_order'] === []) {
				unset($searchQuery['_order']);
			}
		}

		return $searchQuery;
	}//end withUniversalOrder()


	/**
	 * Whether an order field names a metadata column every magic table has; `@self.created` names `_created`.
	 *
	 * @param int|string $orderField The order field.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private static function isUniversalOrderField(int|string $orderField): bool {
		$columnField = (string)$orderField;
		if (str_starts_with($columnField, '@self.') === true) {
			$columnField = '_' . substr($columnField, strlen('@self.'));
		}

		return in_array($columnField, self::UNIVERSAL_ORDER_FIELDS, true);
	}//end isUniversalOrderField()

	/**
	 * Resolve schema and register objects from OpenRegister mappers for catalog enrichment.
	 *
	 * Returns an array with keys 'schemas' (id → {id, slug, title}) and
	 * 'registers' (id → {id, slug, title}). Missing entries are silently skipped.
	 *
	 * @param array $catalog Catalog data array (keys: schemas, registers).
	 *
	 * @return array{schemas: array<int|string, array>, registers: array<int|string, array>}
	 *
	 * @spec exclude Metadata-resolution plumbing extracted from PublicationsController; looks up
	 *       schema/register labels via OR mappers for response enrichment, no domain behavior.
	 */
	public function resolveSchemaAndRegisterObjects(array $catalog): array {
		try {
			$schemaMapper = $this->container->get('OCA\OpenRegister\Db\SchemaMapper');
			$registerMapper = $this->container->get('OCA\OpenRegister\Db\RegisterMapper');
		} catch (\Exception $e) {
			// OpenRegister not available, return empty sets.
			return ['schemas' => [], 'registers' => []];
		}

		return [
			'schemas' => self::labelsOf(mapper: $schemaMapper, ids: self::catalogIdList(catalog: $catalog, key: 'schemas')),
			'registers' => self::labelsOf(mapper: $registerMapper, ids: self::catalogIdList(catalog: $catalog, key: 'registers')),
		];

	}//end resolveSchemaAndRegisterObjects()

	/**
	 * The id list a catalogue stores under a key, decoded when it was stored as JSON.
	 *
	 * @param array  $catalog Catalog data array.
	 * @param string $key     `schemas` or `registers`.
	 *
	 * @return array The ids as stored; empty when absent or unreadable.
	 *
	 * @spec exclude Metadata-resolution plumbing (maintainability-back-to-4.82 3.2); reads a catalogue field, no domain behavior.
	 */
	private static function catalogIdList(array $catalog, string $key): array {
		$ids = ($catalog[$key] ?? []);
		if (is_string($ids) === true) {
			$ids = json_decode($ids, true);
		}

		if (is_array($ids) === false) {
			return [];
		}

		return $ids;

	}//end catalogIdList()

	/**
	 * Each id the mapper finds as {id, slug, title}, keyed by the id as given; unknown ids are left out.
	 *
	 * @param object $mapper OpenRegister's SchemaMapper or RegisterMapper.
	 * @param array  $ids    The ids to look up.
	 *
	 * @return array<int|string, array> The found labels.
	 *
	 * @spec exclude Metadata-resolution plumbing (maintainability-back-to-4.82 3.2); label lookup, no domain behavior.
	 */
	private static function labelsOf(object $mapper, array $ids): array {
		$labels = [];
		foreach ($ids as $id) {
			try {
				$entity = $mapper->find((int)$id);
			} catch (\Exception $e) {
				// Not found, skip.
				continue;
			}

			$labels[$id] = ['id' => $entity->getId(), 'slug' => $entity->getSlug(), 'title' => $entity->getTitle()];
		}

		return $labels;

	}//end labelsOf()

	/**
	 * Find an object within a catalog's registers/schemas using ObjectService.
	 *
	 * Iterates over each (register, schema) combination in the catalog.
	 * Returns the first matching object entity, or null if not found.
	 *
	 * @param array $catalog Catalog data array (keys: schemas, registers).
	 * @param string $id The UUID of the object to find.
	 * @param object $objectService ObjectService instance (already resolved from container).
	 *
	 * @return object|null The found object entity, or null.
	 *
	 * @spec exclude Lookup plumbing extracted from PublicationsController; iterates a catalog's
	 *       (register, schema) pairs and delegates the actual read to ObjectService::find().
	 */
	public function findObjectInCatalog(array $catalog, string $id, object $objectService): ?object {
		// WF4 / wave-12: iterate ALL (register × schema) pairs, not just the first register.
		// Previously the code only tried the first register in the list, so objects in
		// register #2+ were unreachable via this path and returned spurious 404s.
		$registersToTry = self::registersToTry(catalog: $catalog);
		$schemasToTry = array_map('intval', self::catalogIdList(catalog: $catalog, key: 'schemas'));
		foreach ($registersToTry as $register) {
			$object = self::findInRegister(objectService: $objectService, id: $id, scope: ['register' => $register, 'schemas' => $schemasToTry]);
			if ($object !== null) {
				return $object;
			}
		}

		return null;
	}//end findObjectInCatalog()

	/**
	 * Find the object in one register, trying each schema in turn.
	 *
	 * @param object $objectService The OpenRegister object service
	 * @param string $id            The object id
	 * @param array  $scope         The register (`register`) and the schema ids to try (`schemas`)
	 *
	 * @return object|null The object, or null when no schema holds it
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private static function findInRegister(object $objectService, string $id, array $scope): ?object {
		foreach ($scope['schemas'] as $schemaId) {
			$object = self::findInPair(
				objectService: $objectService,
				id: $id,
				options: new ObjectFindOptions(register: $scope['register'], schema: $schemaId)
			);
			if ($object !== null) {
				return $object;
			}
		}

		return null;
	}//end findInRegister()

	/**
	 * The registers of a catalogue to look an object up in; a single unscoped try when it lists none.
	 *
	 * @param array $catalog The catalogue
	 *
	 * @return array<int, int|null> The register ids, or [null]
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	private static function registersToTry(array $catalog): array {
		$registers = array_map('intval', self::catalogIdList(catalog: $catalog, key: 'registers'));
		if (empty($registers) === true) {
			return [null];
		}

		return $registers;
	}//end registersToTry()


	/**
	 * The object in one (register, schema) pair, or null when it is not there.
	 *
	 * @param object            $objectService ObjectService instance.
	 * @param string            $id            The UUID of the object to find.
	 * @param ObjectFindOptions $options       The register and schema to look in.
	 *
	 * @return object|null The found object entity, or null.
	 *
	 * @spec exclude Lookup plumbing (maintainability-back-to-4.82 3.2); delegates the read to ObjectService::find().
	 */
	private static function findInPair(object $objectService, string $id, ObjectFindOptions $options): ?object {
		try {
			return $objectService->find(id: $id, options: $options, _rbac: true, _multitenancy: false);
		} catch (DoesNotExistException $e) {
			// Object not found in this (register, schema) pair — try the next.
			return null;
		}

	}//end findInPair()

	/**
	 * The visitor's language, negotiated with OpenRegister.
	 *
	 * @return VisitorLanguage The visitor language.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function getVisitorLanguage(): VisitorLanguage {
		return new VisitorLanguage(container: $this->container);
	}//end getVisitorLanguage()

	/**
	 * The pruner of an answer's empty values.
	 *
	 * @return EmptyValuePruner The pruner.
	 *
	 * @spec exclude Response-shaping plumbing; hands out the pruner of an answer's empty values.
	 */
	public function getEmptyValuePruner(): EmptyValuePruner {
		return new EmptyValuePruner();
	}//end getEmptyValuePruner()

	/**
	 * Record the catalogue scope that narrowed a query, as schema and register slugs
	 * (REQ-ASF-001). An id whose slug cannot be resolved is reported as the id.
	 *
	 * @param array<int|string> $schemaIds The schema ids of the scope.
	 * @param array<int|string> $registerIds The register ids of the scope.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function recordCatalogScope(array $schemaIds, array $registerIds): void {
		(new CatalogScopeRecorder(resolve: $this->resolveSchemaAndRegisterObjects(...), appliedFilters: $this->appliedFilters))
			->recordCatalogScope(schemaIds: $schemaIds, registerIds: $registerIds);
	}//end recordCatalogScope()
}//end class
