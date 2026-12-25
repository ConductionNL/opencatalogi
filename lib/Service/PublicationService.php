<?php

/**
 * Service for handling publication-related operations.
 *
 * Provides functionality for retrieving, saving, updating, and deleting publications,
 * as well as managing publication-related data and filters.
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
 *
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 */

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Publication\CumulativeOrdering;
use OCA\OpenCatalogi\Service\Publication\PublicReadShape;
use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;
use Exception;
use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\PublicationServiceInterface;
use OCA\OpenCatalogi\Service\Publication\AgentToolAnswer;
use OCA\OpenCatalogi\Service\Publication\AttachmentOrder;
use OCA\OpenRegister\Exception\RegisterNotFoundException;
use OCA\OpenRegister\Exception\SchemaNotFoundException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Mcp\Attribute\McpTool;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Common\Exception\NotFoundException;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;
use ZipArchive;

/**
 * Service for handling publication-related operations.
 *
 * Provides functionality for retrieving, saving, updating, and deleting publications,
 * as well as managing publication-related data and filters.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyMethods) Listing paths are split into small private steps to stay under the unit size and complexity limits.
 *
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md
 */
class PublicationService implements PublicationServiceInterface {

	/**
	 * The virtual facet for filtering by directory or catalog source.
	 *
	 * @var array<string, mixed>
	 */
	private const array DIRECTORY_FACET = [
		'type' => 'categorical',
		'description' => 'Directory/catalog source of the publication',
		'facet_types' => ['terms'],
		'has_labels' => true,
		'sample_values' => [
			[
				'value' => 'local',
				'label' => 'Local OpenCatalogi',
				'count' => 1,
			],
			[
				'value' => 'directory.opencatalogi.nl',
				'label' => 'OpenCatalogi Directory',
				'count' => 1,
			],
			[
				'value' => 'dimpact.commonground.nu',
				'label' => 'Dimpact',
				'count' => 1,
			],
		],
	];

	/**
	 * The virtual facet for filtering by catalog.
	 *
	 * @var array<string, mixed>
	 */
	private const array CATALOGS_FACET = [
		'type' => 'categorical',
		'description' => 'Catalog that contains the publication',
		'facet_types' => ['terms'],
		'has_labels' => true,
		'sample_values' => [
			[
				'value' => 'default',
				'label' => 'Default Catalog',
				'count' => 1,
			],
			[
				'value' => 'test-catalog',
				'label' => 'Test Catalog',
				'count' => 1,
			],
		],
	];

	/**
	 * The result of a single-publication lookup that found nothing.
	 *
	 * @var array{success: false, error: string, status: int}
	 */
	private const PUBLICATION_NOT_FOUND = [
		'success' => false,
		'error' => 'Publication not found',
		'status' => 404,
	];

	/**
	 * The folder of a download archive that holds the attachments (REQ-DWN-006).
	 */
	private const ATTACHMENTS_FOLDER = 'Bijlagen/';

	/**
	 * The object service instance.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

	/**
	 * The name of the app.
	 *
	 * @var string $appName The name of the app
	 */
	private string $appName = 'opencatalogi';

	/**
	 * List of available registers from catalogs.
	 *
	 * @var array<string>
	 */
	private array $availableRegisters = [];

	/**
	 * List of available schemas from catalogs.
	 *
	 * @var array<string>
	 */
	private array $availableSchemas = [];

	/**
	 * Cached local catalogs to avoid repeated database queries.
	 *
	 * @var array|null
	 */
	private ?array $cachedLocalCatalogs = null;

	/**
	 * Cached catalog filters by catalog ID to avoid repeated database queries.
	 *
	 * @var array
	 */
	private array $cachedCatalogFilters = [];

	/**
	 * Constructor for PublicationService.
	 *
	 * @param IAppConfig $config App configuration interface
	 * @param IRequest $request Request interface
	 * @param ContainerInterface $container Server container for dependency injection
	 * @param IAppManager $appManager App manager for checking installed apps
	 * @param DirectoryService $directoryService Directory service for federation
	 * @param DownloadService $downloadService Renders the publication metadata PDF that is
	 *                                         piped into the download ZIP (DWN-OR-001 /
	 *                                         DWN-OR-003).
	 * @param IUserSession|null $userSession User session used to decide whether the
	 *                                       anonymous `@self` strip list applies
	 *                                       (authenticated-read-parity, CAT-AUTH-001).
	 *                                       Nullable/optional so existing call sites and
	 *                                       tests keep working unmodified; a null session
	 *                                       fails closed to the anonymous (stripped) envelope.
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly IRequest $request,
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
		private readonly DirectoryService $directoryService,
		private readonly DownloadService $downloadService,
		private readonly ?IUserSession $userSession = null,
	) {

	}//end __construct()

	/**
	 * Attempts to retrieve the OpenRegister service from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The OpenRegister service if available, null otherwise.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       ObjectService from the container; pure framework plumbing, no domain behavior.
	 */
	public function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			$this->objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');

			return $this->objectService;
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getObjectService()

	/**
	 * Resolve the PublicationQueryService for shared visibility enforcement.
	 *
	 * @return PublicationQueryService The query/visibility helper service.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the shared
	 *       PublicationQueryService from the container; pure framework plumbing.
	 */
	private function getQueryService(): PublicationQueryService {
		return $this->container->get(PublicationQueryService::class);
	}//end getQueryService()

	/**
	 * Hold a catalog-union schema scope to the SCH-PFTS-CAT-002 read-rule guard.
	 *
	 * The union built here serves `#[PublicPage]` routes — `/api/federation/
	 * publications` and its fast paths — and used to reach
	 * `searchObjects(_rbac: true)` unguarded, so an anonymous caller read the full
	 * record of any schema without an `authorization` block in any catalog, listed
	 * or not (WOO-581). The rule itself lives in
	 * {@see PublicationQueryService::applySchemaScopeReadRuleGuard()}; this only
	 * routes both union builders (getCatalogFilters() and the ultra-fast path)
	 * through it. Anonymous-only: signed-in callers get the union back untouched.
	 *
	 * The single-object family follows automatically: isObjectInCatalogScope()
	 * and setObjectServiceContext() build their allowed set from
	 * getCatalogFilters(), so `/api/federation/publications/{id}` and its
	 * `/uses`, `/used`, `/attachments` and `/download` siblings (all
	 * `#[PublicPage]`) answer 404 for an object in a dropped schema.
	 *
	 * @param array $schemas The de-duplicated schema union.
	 *
	 * @return array The union, filtered for an anonymous caller.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	private function guardSchemaScope(array $schemas): array {
		return $this->getQueryService()->applySchemaScopeReadRuleGuard(schemaIds: $schemas);
	}//end guardSchemaScope()

	/**
	 * Set register/schema context on the ObjectService for a given object UUID.
	 *
	 * Locates which register/schema an object belongs to — scoped to the catalogs
	 * configured on this instance — then sets that context on the ObjectService so
	 * subsequent operations can find the object.
	 *
	 * The previous implementation issued a platform-wide DBMS-catalog probe (no scope
	 * restriction) and was reachable from anonymous @PublicPage endpoints — a DoS
	 * vector and a cross-catalog information-disclosure risk (C-2 / wave-7). The
	 * current implementation derives the allowed (register × schema) pairs from the
	 * catalogs configured on this instance and delegates to
	 * PublicationQueryService::findObjectLocation(), which routes the lookup through
	 * OpenRegister's ObjectService within that scope.
	 *
	 * @param \OCA\OpenRegister\Service\ObjectService $objectService The object service instance
	 * @param string $objectId The UUID of the object to locate
	 *
	 * @return void
	 */
	private function setObjectServiceContext($objectService, string $objectId): void {
		try {
			// Derive allowed registers/schemas from the catalogs configured on this
			// instance. getCatalogFilters() returns the union of all catalog scopes,
			// which is the safe upper-bound for any request that reaches this path.
			$location = $this->locationInCatalogScope(objectId: $objectId);

			if ($location !== null) {
				$objectService->setRegister(register: (string)$location['register']);
				$objectService->setSchema(schema: (string)$location['schema']);
			}
		} catch (\Exception $e) {
			// Silently fail — worst case we fall back to the old behavior.
		}//end try
	}//end setObjectServiceContext()

	/**
	 * Attempts to retrieve the OpenRegister service from the container.
	 *
	 * @return \OCA\OpenRegister\Service\FileService|null The OpenRegister service if available, null otherwise.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       FileService from the container; pure framework plumbing, no domain behavior.
	 */
	public function getFileService(): ?\OCA\OpenRegister\Service\FileService {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			$this->objectService = $this->container->get('OCA\OpenRegister\Service\FileService');

			return $this->objectService;
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getFileService()

	/**
	 * Resolve the configured catalog register/schema pair, failing CLOSED.
	 *
	 * Both callers below derive the instance's entire publication visibility
	 * scope from these two keys, so an unconfigured instance must refuse rather
	 * than search. The read and the check that makes it safe sit adjacent on
	 * purpose: separating them is what let both a reviewer and hydra gate-50
	 * read the site as unguarded.
	 *
	 * WHY THE EMPTY DEFAULT IS NOT SELF-CORRECTING. `''` is not the same as
	 * "absent". `MagicMapper` reads the pair with `??`, which only falls through
	 * on null, so `''` is captured as a *present* filter, passes the
	 * `!== null` guard, and is then cast — `find((int) '')` is `find(0)`, which
	 * resolves nothing. Today that happens to bail out to an empty result, so
	 * this is not a live data leak. But the refusal is BORROWED from another
	 * app's mapper rather than stated here, and an empty string is strictly
	 * worse than null on the paginated path, where the global-search fallbacks
	 * are gated on `register === null && schema === null` and so are silently
	 * suppressed by `''`. This method states the refusal locally instead.
	 *
	 * Empty arrays are the correct refusal rather than an exception, because
	 * that is already the contract callers handle: setObjectServiceContext()
	 * checks `empty($allowedRegisters) || empty($allowedSchemas)` and returns
	 * without querying, explicitly to refuse a platform-wide scan.
	 *
	 * @return array{register: string, schema: string}|null The configured pair,
	 *                                                      or null when either key is unset — the caller must then refuse.
	 *
	 * @spec exclude Configuration plumbing — resolves and validates the two
	 *       app-config keys that scope every publication query.
	 */
	private function resolveCatalogScope(): ?array {
		$schema = $this->config->getValueString($this->appName, 'catalog_schema', '');
		$register = $this->config->getValueString($this->appName, 'catalog_register', '');
		if ($schema === '' || $register === '') {
			return null;
		}

		return [
			'register' => $register,
			'schema' => $schema,
		];
	}//end resolveCatalogScope()

	/**
	 * Collect the unique values of one array-valued property across catalogs.
	 *
	 * Extracted from getCatalogFilters() so the fail-closed guard added there
	 * does not push that method over PHPMD's NPath threshold (measured: 320
	 * against a limit of 200). Mirrors CatalogiService::collectUnique(), which
	 * was extracted for the same reason when the same guard landed there.
	 *
	 * A baseline entry would have been the wrong repair: it is scoped to
	 * (rule, file) and would licence every future violation of that rule in
	 * this file, including ones nobody has looked at.
	 *
	 * @param array<int, mixed> $catalogs The catalog objects returned by the search.
	 * @param string $property The array-valued property to collect ('registers' | 'schemas').
	 *
	 * @return array<int, mixed> The de-duplicated union of that property's values.
	 *
	 * @spec exclude Pure collection helper extracted from getCatalogFilters();
	 *       carries no behaviour of its own.
	 */
	private function collectUnique(array $catalogs, string $property): array {
		$collected = [];

		foreach ($catalogs as $catalog) {
			$catalog = $catalog->jsonSerialize();
			if (isset($catalog[$property]) === true && is_array($catalog[$property]) === true) {
				$collected = array_merge($collected, $catalog[$property]);
			}
		}

		return array_unique($collected);
	}//end collectUnique()

	/**
	 * Get register and schema combinations from catalogs.
	 *
	 * This method retrieves all catalogs (or a specific one if ID is provided),
	 * extracts their registers and schemas, and stores them as general variables.
	 *
	 * When the catalog register/schema pair is unconfigured this returns empty
	 * arrays without querying — see resolveCatalogScope() for why that refusal
	 * is stated here rather than left to the mapper.
	 *
	 * @param string|integer|null $catalogId Optional ID of a specific catalog to filter by
	 *
	 * @return array<string, array<string>> Array containing available registers and schemas
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function getCatalogFilters(null|string|int $catalogId = null): array {
		// Create cache key based on catalog ID.
		$cacheKey = (string)($catalogId ?? 'all');
		if (isset($this->cachedCatalogFilters[$cacheKey]) === true) {
			return $this->restoredCatalogFilters(cached: $this->cachedCatalogFilters[$cacheKey]);
		}

		// FAIL CLOSED on an unconfigured catalog scope. See resolveCatalogScope().
		$scope = $this->resolveCatalogScope();
		if ($scope === null) {
			return $this->noCatalogFilters();
		}

		$catalogs = $this->scopeCatalogs(scope: $scope, catalogId: $catalogId);

		// Remove duplicate values and assign to class properties.
		$this->availableRegisters = $this->collectUnique(catalogs: $catalogs, property: 'registers');
		$this->availableSchemas = $this->guardSchemaScope(schemas: $this->collectUnique(catalogs: $catalogs, property: 'schemas'));

		return $this->cachedCatalogFilters(cacheKey: $cacheKey);
	}//end getCatalogFilters()

	/**
	 * The filters of an unconfigured catalogue scope: nothing, and nothing available.
	 *
	 * @return array{registers: array<string>, schemas: array<string>} No registers and no schemas.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function noCatalogFilters(): array {
		$this->availableRegisters = [];
		$this->availableSchemas   = [];

		return [
			'registers' => [],
			'schemas' => [],
		];
	}//end noCatalogFilters()

	/**
	 * The available registers and schemas as filters, cached under the key with the class properties.
	 *
	 * @param string $cacheKey The catalogue id, or `all`.
	 *
	 * @return array{registers: array<string>, schemas: array<string>} The filters.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function cachedCatalogFilters(string $cacheKey): array {
		$result = [
			'registers' => array_values($this->availableRegisters),
			'schemas' => array_values($this->availableSchemas),
		];

		$this->cachedCatalogFilters[$cacheKey] = [
			'result' => $result,
			'availableRegisters' => $this->availableRegisters,
			'availableSchemas' => $this->availableSchemas,
		];

		return $result;
	}//end cachedCatalogFilters()

	/**
	 * Restore the scope properties from a cached lookup and return its result.
	 *
	 * @param array $cached The cached `result`, `availableRegisters` and `availableSchemas`.
	 *
	 * @return array The cached result.
	 */
	private function restoredCatalogFilters(array $cached): array {
		$this->availableRegisters = $cached['availableRegisters'];
		$this->availableSchemas = $cached['availableSchemas'];
		return $cached['result'];
	}//end restoredCatalogFilters()

	/**
	 * The catalogs that make up the scope: all catalogs in the configured
	 * register and schema, or only the given catalog.
	 *
	 * The search runs even when a catalog id is given. Its declared return type is
	 * `array|int` (an int for a count query); a count-shaped result reads as no catalogs.
	 *
	 * @param array{register: string, schema: string} $scope The configured catalog register and schema.
	 * @param string|int|null $catalogId The catalog to narrow to, or null for all.
	 *
	 * @return array The catalog objects.
	 */
	private function scopeCatalogs(array $scope, null|string|int $catalogId): array {
		$catalogs = $this->getObjectService()->searchObjects(['@self' => ['register' => $scope['register'], 'schema' => $scope['schema']]]);
		if (is_array($catalogs) === false) {
			$catalogs = [];
		}

		if ($catalogId !== null) {
			$catalogs = $this->findCatalogInScope(catalogId: $catalogId, scope: $scope);
		}

		return $catalogs;
	}//end scopeCatalogs()

	/**
	 * Find one catalog, but only when it lives in the configured catalog register and schema.
	 *
	 * OpenRegister's find() falls back to a cross-table lookup for a UUID it cannot
	 * place in the given schema, so the hint alone does not bound the result: the
	 * found object's own register and schema are checked as well.
	 *
	 * @param string|integer $catalogId The catalog id, UUID or slug.
	 * @param array{register: string, schema: string} $scope The configured catalog register and schema.
	 *
	 * @return array<int, \OCA\OpenRegister\Db\ObjectEntity> The catalog, or an empty list when it is not a catalog.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function findCatalogInScope(string|int $catalogId, array $scope): array {
		$catalog = $this->getObjectService()->find(
			id: $catalogId,
			options: new ObjectFindOptions(register: $scope['register'], schema: $scope['schema'])
		);

		if ($catalog === null
			|| (string)$catalog->getRegister() !== $scope['register']
			|| (string)$catalog->getSchema() !== $scope['schema']
		) {
			return [];
		}

		return [$catalog];
	}//end findCatalogInScope()

	/**
	 * Get the list of available registers.
	 *
	 * @return array<string> List of available registers
	 */
	public function getAvailableRegisters(): array {
		return $this->availableRegisters;
	}//end getAvailableRegisters()

	/**
	 * Get the list of available schemas.
	 *
	 * @return array<string> List of available schemas
	 */
	public function getAvailableSchemas(): array {
		return $this->availableSchemas;
	}//end getAvailableSchemas()

	/**
	 * The search query with only the validated narrowing left: caller scope keys stripped,
	 * deleted objects excluded, and the uses/used ids filter applied.
	 *
	 * Only the (validated) narrowing survives; every other scope key the caller sent goes,
	 * or OR's facet path follows it (WOO-581 review round 2). writeScope() keeps the schema
	 * a list unless the scope is one schema in one register: a scalar schema next to a
	 * register list sends OR to register 1, or past the scope to the all-tables `_ids`
	 * lookup (WOO-581 review round 3).
	 *
	 * @param array      $query The normalised search query
	 * @param array|null $ids   The ids filter for the uses/used lookups
	 *
	 * @return array The query to search with
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function scopedSearchQuery(array $query, ?array $ids): array {
		$query = CallerScope::strip(query: $query);
		$query['_includeDeleted'] = false;

		// IDs filter for the uses/used lookups.
		if ($ids !== null && empty($ids) === false) {
			$query['_ids'] = $ids;
		}

		return $query;
	}//end scopedSearchQuery()

	/**
	 * Search within the scope and drop the unwanted properties from the results.
	 *
	 * _rbac: true applies the schema authorization rules; _multitenancy: false allows
	 * cross-org access for public search results (RBAC rules determine what each
	 * user/anonymous can see). Visibility is governed entirely by OpenRegister RBAC
	 * (the schemas' conditional public-read rules with the $now variable).
	 *
	 * @param array $query The query to search with
	 * @param array $scope The narrowed scope (register, schema)
	 *
	 * @return array The results and facets
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function searchedResults(array $query, array $scope): array {
		$result = array_merge(
			['results' => [], 'facets' => []],
			$this->searchObjectsWithinScope(
				objectService: $this->getObjectService(),
				query: $query,
				registers: $scope['register'],
				schemas: $scope['schema']
			)
		);
		$result['results'] = $this->filterUnwantedProperties(objects: $result['results']);

		return $result;
	}//end searchedResults()

	/**
	 * Generic method to search publications with catalog filtering and security
	 *
	 * This method provides a common interface for searching publications across all endpoints.
	 * It handles catalog context validation, security parameters, and consistent filtering.
	 *
	 * @param null|string|integer $catalogId Optional catalog ID to filter objects by
	 * @param array|null $ids Optional array of specific IDs to filter by
	 * @param array|null $customParams Optional custom parameters to use instead of request params
	 *
	 * @return array Array containing search results with pagination and facets
	 *
	 * @throws \InvalidArgumentException When invalid registers or schemas are requested
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::strip() is a pure function over the query (WOO-581)
	 */
	private function searchPublications(null|string|int $catalogId = null, ?array $ids = null, ?array $customParams = null): array {
		$searchQuery = $this->normaliseSearchQuery(query: ($customParams ?? $this->request->getParams()));

		// Directory and catalogs are virtual fields injected at runtime, not database
		// columns, so their facet requests never reach OpenRegister.
		$virtualFacets = $this->virtualFacetRequests(query: $searchQuery);
		$searchQuery = $this->withoutVirtualFacetRequests(query: $searchQuery);

		$context = $this->getCatalogFilters(catalogId: $catalogId);

		// FAIL CLOSED on an empty schema or register scope (WOO-581): an empty
		// `@self.schema` must never be read as "no schema filter", and no register
		// must never be read as "every register" (review round 4).
		if (empty($context['schemas']) === true || empty($context['registers']) === true) {
			return ['results' => [], 'facets' => [], 'total' => 0];
		}

		$scope = $this->narrowedSearchScope(context: $context, query: $searchQuery);

		$searchQuery = $this->scopedSearchQuery(query: $searchQuery, ids: $ids);
		$result = $this->searchedResults(query: $searchQuery, scope: $scope);

		return $this->withVirtualFacets(result: $result, requested: $virtualFacets);
	}//end searchPublications()

	/**
	 * Map the legacy parameters to `_extend` and drop the route keys.
	 *
	 * Each of `extend`, `fields`, `facets`, `order`, `page` and `limit` that is set
	 * moves to `_extend`, the last one winning.
	 *
	 * @param array $query The request or custom parameters.
	 *
	 * @return array The normalised query.
	 *
	 * @todo this is a temporary fix to map the parameters to _extend format.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function normaliseSearchQuery(array $query): array {
		foreach (['extend', 'fields', 'facets', 'order', 'page', 'limit'] as $param) {
			if (isset($query[$param]) === true) {
				$query['_extend'] = $query[$param];
				unset($query[$param]);
			}
		}

		unset($query['id']);
		unset($query['_route']);

		return $query;
	}//end normaliseSearchQuery()

	/**
	 * Which virtual-field facets (directory, catalogs) the query asks for.
	 *
	 * @param array $query The search query.
	 *
	 * @return array{directory: bool, catalogs: bool} The requested virtual facets.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function virtualFacetRequests(array $query): array {
		return [
			'directory' => isset($query['_facets']['@self']['directory']),
			'catalogs' => isset($query['_facets']['@self']['catalogs']),
		];
	}//end virtualFacetRequests()

	/**
	 * The query without its virtual-field facet requests.
	 *
	 * @param array $query The search query.
	 *
	 * @return array The query OpenRegister can answer.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function withoutVirtualFacetRequests(array $query): array {
		foreach (['directory', 'catalogs'] as $virtualField) {
			if (isset($query['_facets']['@self'][$virtualField]) === true) {
				unset($query['_facets']['@self'][$virtualField]);
			}
		}

		return $query;
	}//end withoutVirtualFacetRequests()

	/**
	 * The register and schema scope of a search, narrowed to what the caller asked for.
	 *
	 * A requested register or schema (one value or a list) must lie inside the
	 * catalog context; an empty request keeps the whole context.
	 *
	 * @param array $context The catalog context (`registers`, `schemas`).
	 * @param array $query The search query.
	 *
	 * @return array{register: array, schema: array} The scope to search.
	 *
	 * @throws InvalidArgumentException When a requested register or schema lies outside the context.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function narrowedSearchScope(array $context, array $query): array {
		$scope = [
			'register' => $context['registers'],
			'schema' => $context['schemas'],
		];

		foreach ($scope as $key => $allowed) {
			$scope[$key] = $this->requestedWithin(requested: ($query['@self'][$key] ?? []), limit: ['allowed' => $allowed, 'key' => $key]);
		}

		return $scope;
	}//end narrowedSearchScope()

	/**
	 * The requested registers or schemas, when each is allowed; the allowed ones when none are requested.
	 *
	 * @param mixed $requested What the query asked for.
	 * @param array{allowed: array, key: string} $limit What the catalog allows, and `register` or `schema` for the refusal.
	 *
	 * @return array The ids to search.
	 *
	 * @throws InvalidArgumentException When something outside the allowed set is requested.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function requestedWithin(mixed $requested, array $limit): array {
		if (empty($requested) === true) {
			return $limit['allowed'];
		}

		if (is_array($requested) === false) {
			$requested = [$requested];
		}

		if (count(array_diff($requested, $limit['allowed'])) > 0) {
			throw new InvalidArgumentException('Invalid ' . $limit['key'] . '(s) requested');
		}

		return $requested;
	}//end requestedWithin()

	/**
	 * Add the requested virtual-field facets to a search result.
	 *
	 * @param array $result The search result.
	 * @param array{directory: bool, catalogs: bool} $requested The requested virtual facets.
	 *
	 * @return array The result, with the virtual facets when any were requested.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function withVirtualFacets(array $result, array $requested): array {
		if (($requested['directory'] === true || $requested['catalogs'] === true) && isset($result['facets']) === true) {
			$result['facets'] = $this->addVirtualFieldFacets(
				existingFacets: $result['facets'],
				inclDirFacets: $requested['directory'],
				inclCatFacets: $requested['catalogs']
			);
		}

		return $result;
	}//end withVirtualFacets()

	/**
	 * Search OpenRegister within the catalogue scope, leaving out the slugs it refuses.
	 *
	 * A seeded catalogue names its register and schemas by slug until the import
	 * that owns them has run; CatalogScopeSlugResolver keeps an unresolved slug
	 * so a later import can finish the scope. Such an entry matches nothing (the
	 * scope check reads it through intval), and since openregister#3996
	 * OpenRegister refuses an unknown register or schema reference on the read
	 * path instead of answering an empty page. So one unresolved catalogue — the
	 * Applicatielandschap seed on an instance without stackiq — turned every
	 * federated search into a 500 (WOO-585). On that refusal the slugs leave the
	 * scope for this search and it runs once more over the ids; the catalogue
	 * keeps its slugs for the next import. A scope with nothing left is the empty
	 * page, as everywhere else here (WOO-581, fail closed). A refusal of a scope
	 * that holds ids only travels on: OpenRegister searches an unknown id and
	 * finds nothing, so what it refuses in such a scope (a `'0'`, a negative
	 * number) is not a pending seed. The per-catalogue readers of the same stored
	 * scope — CatalogiService::index(), and buildCatalogSearchQuery() in
	 * PublicationQueryService and CatalogScopeIds::normalizeIds() — do not have this yet
	 * (ConductionNL/opencatalogi#1783).
	 *
	 * @param \OCA\OpenRegister\Service\ObjectService $objectService The object service.
	 * @param array<string, mixed> $query The query, stripped of the caller's scope keys.
	 * @param array<int, mixed> $registers The register scope.
	 * @param array<int, mixed> $schemas The schema scope.
	 *
	 * @return array<string, mixed> The paginated result.
	 *
	 * @throws RegisterNotFoundException When OpenRegister refuses a non-slug register entry (such as `'0'`);
	 *                                   a plain unknown id is searched, not refused.
	 * @throws SchemaNotFoundException When OpenRegister refuses a non-slug schema entry the same way.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::writeScope() is a pure function over the query (WOO-581)
	 */
	private function searchObjectsWithinScope($objectService, array $query, array $registers, array $schemas): array {
		// The list is narrowed to the catalogue union; say so in the response (REQ-ASF-001).
		$this->getQueryService()->recordCatalogScope(schemaIds: $schemas, registerIds: $registers);

		try {
			return $objectService->searchObjectsPaginated(
				query: CallerScope::writeScope(query: $query, registers: $registers, schemas: $schemas),
				_rbac: true,
				_multitenancy: false
			);
		} catch (RegisterNotFoundException|SchemaNotFoundException $e) {
			$ids = $this->idsOfScope(registers: $registers, schemas: $schemas);
			if ($ids === null) {
				throw $e;
			}

			return $this->searchWithIds(objectService: $objectService, scoped: ['query' => $query] + $ids);
		}//end try
	}//end searchObjectsWithinScope()

	/**
	 * The scope lists without their slugs, or null when none of them held a slug.
	 *
	 * @param array<int, mixed> $registers The register scope as stored on the catalogues.
	 * @param array<int, mixed> $schemas   The schema scope as stored on the catalogues.
	 *
	 * @return array{registers: array<int, mixed>, schemas: array<int, mixed>}|null The id-only scope, or null.
	 */
	private function idsOfScope(array $registers, array $schemas): ?array {
		$registerIds = $this->withoutSlugs(entries: $registers);
		$schemaIds = $this->withoutSlugs(entries: $schemas);
		if (count($registerIds) === count($registers) && count($schemaIds) === count($schemas)) {
			return null;
		}

		return ['registers' => $registerIds, 'schemas' => $schemaIds];
	}//end idsOfScope()

	/**
	 * Search again on the id-only scope; an empty scope finds nothing.
	 *
	 * @param object                                                                       $objectService The OpenRegister ObjectService.
	 * @param array{query: array, registers: array<int, mixed>, schemas: array<int, mixed>} $scoped        The search query and the id-only scope.
	 *
	 * @return array The search result.
	 */
	private function searchWithIds(object $objectService, array $scoped): array {
		if ($scoped['registers'] === [] || $scoped['schemas'] === []) {
			return ['results' => [], 'facets' => [], 'total' => 0];
		}

		return $objectService->searchObjectsPaginated(
			query: CallerScope::writeScope(query: $scoped['query'], registers: $scoped['registers'], schemas: $scoped['schemas']),
			_rbac: true,
			_multitenancy: false
		);
	}//end searchWithIds()

	/**
	 * The entries of a scope list that are ids: ints and numeric strings.
	 *
	 * A non-numeric string is a slug, as {@see CatalogScopeSlugResolver::hasSlug()}
	 * reads it. An empty string goes too: OpenRegister reads `''` as "no register
	 * filter", and the retry has to stay a list of ids.
	 *
	 * @param array<int, mixed> $entries The scope list as stored on the catalogues.
	 *
	 * @return array<int, mixed> The list without its slugs, re-indexed.
	 *
	 * @spec exclude Pure list filter for searchObjectsWithinScope(); carries no behaviour of its own.
	 */
	private function withoutSlugs(array $entries): array {
		return array_values(
			array_filter(
				$entries,
				static fn (mixed $entry): bool => is_string($entry) === false || is_numeric($entry) === true
			)
		);
	}//end withoutSlugs()

	/**
	 * The distinct catalogs the listings belong to, as facet entries with a key and a label.
	 *
	 * @param iterable $listings The listings of the directory.
	 *
	 * @return array The catalogs, each once.
	 */
	private function externalCatalogsOf(iterable $listings): array {
			$externalCatalogs = [];

			foreach ($listings as $listing) {
				// Extract catalog information from listing; the first listing of a catalog wins.
				$catalogId = ($listing['catalog'] ?? $listing['id'] ?? null);
				if ($catalogId === null) {
					continue;
				}

				$externalCatalogs[$catalogId] ??= [
					'key' => $catalogId,
					'label' => ($listing['title'] ?? $catalogId),
				];
			}

		return array_values($externalCatalogs);
	}//end externalCatalogsOf()

	/**
	 * Get external catalogs from listings stored in the directory service
	 *
	 * This method retrieves all listings and extracts catalog information from them
	 * to provide catalog facets that include external/federated catalogs.
	 *
	 * @return array Array of catalog objects with 'key' and 'label' fields
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function getExternalCatalogsFromListings(): array {
		try {
			// Get the directory (which includes listings).
			$directoryResult = $this->directoryService->getDirectory();
			$listings = ($directoryResult['results'] ?? []);

			$externalCatalogs = $this->externalCatalogsOf(listings: $listings);

			return $externalCatalogs;
		} catch (\Exception $e) {
			// If we can't get external catalog information, return empty array.
			return [];
		}//end try

	}//end getExternalCatalogsFromListings()

	/**
	 * Add virtual field facets manually (directory and catalog facets)
	 *
	 * This method handles faceting for virtual fields that are injected at runtime
	 * rather than stored as real database columns. It supports directory and catalog facets.
	 *
	 * @param array $existingFacets The existing facets from the search result
	 * @param boolean $inclDirFacets Whether to include directory facets
	 * @param boolean $inclCatFacets Whether to include catalog facets
	 *
	 * @return array The facets with virtual field facets added
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function addVirtualFieldFacets(
		array $existingFacets,
		bool $inclDirFacets = false,
		bool $inclCatFacets = false,
	): array {
		try {
			$this->fillVirtualFacets(facets: $existingFacets, requested: ['directory' => $inclDirFacets, 'catalogs' => $inclCatFacets]);
			return $existingFacets;
		} catch (\Exception $e) {
			// If we can't get virtual field information, return what was filled so far.
			return $existingFacets;
		}//end try

	}//end addVirtualFieldFacets()

	/**
	 * Set the requested virtual `@self` facets on the given facets, in place.
	 *
	 * It works by reference on purpose: when a lookup throws part-way, the caller
	 * keeps the `@self` section and whatever was filled before the failure.
	 *
	 * @param array<array-key, mixed>                      $facets    The facets, extended in place.
	 * @param array{directory: bool, catalogs: bool} $requested Whether to add the directory and the catalogs facet.
	 *
	 * @return void
	 */
	private function fillVirtualFacets(array &$facets, array $requested): void {
		if (isset($facets['@self']) === false) {
			$facets['@self'] = [];
		}

		if ($requested['directory'] === true) {
			$facets['@self']['directory'] = ['type' => 'terms', 'buckets' => $this->directoryFacetBuckets()];
		}

		if ($requested['catalogs'] === true) {
			$facets['@self']['catalogs'] = ['type' => 'terms', 'buckets' => $this->catalogFacetBuckets()];
		}
	}//end fillVirtualFacets()

	/**
	 * The directory facet buckets: the local directory, then each federated
	 * directory by host name.
	 *
	 * @return array<int, array{key: string, label: string, results: int}> The buckets.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function directoryFacetBuckets(): array {
		// Add local directory.
		$directoryBuckets = [['key' => 'local', 'label' => 'local', 'results' => 1]];

		// Add federated directories.
		foreach ($this->directoryService->getUniqueDirectories(availableOnly: true) as $directoryUrl) {
			$directoryName = parse_url($directoryUrl, PHP_URL_HOST);
			if (empty($directoryName) === true) {
				$directoryName = $directoryUrl;
			}

			$directoryBuckets[] = ['key' => $directoryName, 'label' => $directoryName, 'results' => 1];
		}

		return $directoryBuckets;
	}//end directoryFacetBuckets()

	/**
	 * The catalog facet buckets: the local catalogs, then the external catalogs
	 * from the directory listings that are not local, or one default bucket when
	 * there are none.
	 *
	 * @return array<int, array{key: mixed, label: mixed, results: int}> The buckets.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function catalogFacetBuckets(): array {
		$catalogBuckets = array_map(fn ($catalog): array => $this->localCatalogBucket(catalog: $catalog), $this->getLocalCatalogs());

		foreach ($this->getExternalCatalogsFromListings() as $catalog) {
			// Skip a catalog that is already in the list.
			if (in_array($catalog['key'], array_column($catalogBuckets, 'key'), true) === false) {
				$catalogBuckets[] = ['key' => $catalog['key'], 'label' => $catalog['label'], 'results' => 1];
			}
		}

		// If no catalogs found, add a default entry.
		if (empty($catalogBuckets) === true) {
			$catalogBuckets[] = ['key' => 'default', 'label' => 'Default Catalog', 'results' => 1];
		}

		return $catalogBuckets;
	}//end catalogFacetBuckets()

	/**
	 * The facet bucket of one local catalog: keyed by id (else title), labelled
	 * by title (else id), `unknown` when it has neither.
	 *
	 * @param mixed $catalog The local catalog.
	 *
	 * @return array{key: mixed, label: mixed, results: int} The bucket.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function localCatalogBucket(mixed $catalog): array {
		$catalogKey = 'unknown';
		if (empty($catalog['id']) === false) {
			$catalogKey = $catalog['id'];
		} elseif (empty($catalog['title']) === false) {
			$catalogKey = $catalog['title'];
		}

		$catalogLabel = 'unknown';
		if (empty($catalog['title']) === false) {
			$catalogLabel = $catalog['title'];
		} elseif (empty($catalog['id']) === false) {
			$catalogLabel = $catalog['id'];
		}

		return ['key' => $catalogKey, 'label' => $catalogLabel, 'results' => 1];

	}//end localCatalogBucket()

	/**
	 * Retrieves a list of all objects for a specific register and schema
	 *
	 * This method returns a paginated list of objects that match the specified register and schema.
	 * It supports filtering, sorting, and pagination through query parameters using the new search structure.
	 *
	 * @param null|string|integer $catalogId Optional catalog ID to filter objects by
	 * @param array|null $customParams Optional custom parameters to use instead of request params
	 *
	 * @return JSONResponse A JSON response containing the list of objects
	 *
	 * @spec openspec/changes/archive/2026-11-24-search/tasks.md#task-2.3
	 * @spec openspec/specs/publications/spec.md
	 */
	public function index(null|string|int $catalogId = null, ?array $customParams = null): JSONResponse {
		try {
			$result = $this->searchPublications(catalogId: $catalogId, ids: null, customParams: $customParams);
			return new JSONResponse($result);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], 400);
		}

	}//end index()

	/**
	 * Shows a specific object from a register and schema
	 *
	 * Retrieves and returns a single object from the specified register and schema,
	 * with support for field filtering and related object extension.
	 *
	 * @param string $id The object ID
	 *
	 * @return JSONResponse A JSON response containing the object
	 *
	 * @NoAdminRequired
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	public function show(string $id): JSONResponse {
		// Catalog-scope gate (#855): verify the requested object belongs to one of the
		// catalogs configured on this instance before rendering it.
		//
		// The catalog-scoped PublicationsController::show() applies its own check (#733),
		// but this method is also reached from the generic /api/search/{id} route and from
		// the MCP tool provider, neither of which passes through that controller. Without
		// this gate, find() below is called with no register and no schema, so
		// OpenRegister falls back to findAcrossAllMagicTables() and resolves the UUID in
		// ANY register on the instance — and OpenRegister grants read by default to any
		// authenticated user on a schema that declares no `authorization` block.
		// Measured on a live instance: a plain account in no groups read objects from the
		// OpenConnector, LarpingApp and Portaliq registers through this endpoint.
		if ($this->isObjectInCatalogScope(objectId: $id) === false) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		// Get request parameters for filtering and searching.
		$requestParams = $this->request->getParams();

		$extend = $this->boundedExtend(requestParams: $requestParams);

		try {
			// Render the object with requested extensions and filters.
			// Use positional parameters for compatibility with different ObjectService versions.
			// find() enforces OpenRegister RBAC: anonymous callers only receive objects the
			// public group may read (e.g. published publications via the $now conditional rule).
			$object = $this->getObjectService()->find($id, new ObjectFindOptions(extend: $extend));

			return new JSONResponse($object);
		} catch (DoesNotExistException $exception) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}//end try

	}//end show()

	/**
	 * Determine whether an object (by ID) belongs to any catalog scope configured on
	 * this instance.
	 *
	 * Objects that are not in the register/schema of any configured catalog must not be
	 * served via the public-facing publication endpoints (C-1 / wave-7). When no catalog
	 * scope is configured (empty registers/schemas), the method returns false — an
	 * unconfigured instance may not serve arbitrary objects.
	 *
	 * @param string $objectId UUID of the object to check.
	 *
	 * @return bool True when the object's register/schema is covered by a local catalog.
	 */
	private function isObjectInCatalogScope(string $objectId): bool {
		try {
			return $this->locationInCatalogScope(objectId: $objectId) !== null;
		} catch (\Exception $e) {
			// Fail closed — if we cannot verify scope, deny.
			return false;
		}//end try

	}//end isObjectInCatalogScope()

	/**
	 * Where an object lives, looked up only within the (register × schema) pairs
	 * of the catalogs configured on this instance.
	 *
	 * Delegates to the scoped helper that routes the lookup through OpenRegister's
	 * ObjectService, never a raw DBMS-catalog probe. With no catalog scope
	 * configured there is no lookup at all: no platform-wide scan.
	 *
	 * @param string $objectId The UUID of the object to locate
	 *
	 * @return array|null The register and schema of the object, or null when it is not in scope.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function locationInCatalogScope(string $objectId): ?array {
		$context = $this->getCatalogFilters();
		$allowedRegisters = array_map('intval', $context['registers']);
		$allowedSchemas = array_map('intval', $context['schemas']);

		if (empty($allowedRegisters) === true || empty($allowedSchemas) === true) {
			return null;
		}

		return $this->getQueryService()->findObjectLocation(
			uuid: $objectId,
			allowedRegisters: $allowedRegisters,
			allowedSchemas: $allowedSchemas
		);

	}//end locationInCatalogScope()

	/**
	 * The publication whose files are listed, or the 404 answer when it is out of scope or the caller may not read it.
	 *
	 * @param string $id The publication id.
	 *
	 * @return mixed|JSONResponse The publication, or the 404 answer.
	 */
	private function readableAttachmentObject(string $id): mixed {
		// Catalog-scope gate (C-1 / wave-7): verify the requested object belongs to one
		// of the catalogs configured on this instance before serving any file list.
		// This prevents anonymous callers from retrieving attachments of objects that are
		// outside this OpenCatalogi installation's configured namespace.
		if ($this->isObjectInCatalogScope(objectId: $id) === false) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		// Set register/schema context so find() can locate the object in its magic table.
		$objectService = $this->getObjectService();
		$this->setObjectServiceContext(objectService: $objectService, objectId: $id);

		// Validate existence and enforce RBAC: find() denies objects the caller may not read
		// (anonymous callers are limited to public-group reads).
		$object = $objectService->find(id: $id);
		if ($object === null) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		return $object;
	}//end readableAttachmentObject()

	/**
	 * Shows attachments of a publication
	 *
	 * Retrieves and returns attachments of a publication using code from OpenRegister.
	 *
	 * @param string $id The object ID
	 *
	 * @return JSONResponse A JSON response containing attachments
	 *
	 * @NoAdminRequired
	 *
	 * @NoCSRFRequired
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AttachmentOrder is a set of pure functions over the publication's files.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-an-officer-orders-a-publication-s-documents-and-the-public-list-keeps-that-order-req-pdp-001
	 */
	public function attachments(string $id): JSONResponse {
		$object = $this->readableAttachmentObject(id: $id);
		if ($object instanceof JSONResponse) {
			return $object;
		}

		$fileService = $this->getFileService();

		try {
			$formattedFiles = $this->attachmentPage(fileService: $fileService, publication: ['id' => $id, 'object' => $object]);

			return new JSONResponse($this->withReferences(formatted: AttachmentOrder::withPositions(page: $formattedFiles), publicationId: $id));
		} catch (Exception $e) {
			return $this->attachmentFailure(exception: $e);
		}//end try

	}//end attachments()

	/**
	 * The answer to a failed attachment listing: 404 for a missing object or files folder, otherwise 500.
	 *
	 * @param Exception $exception What went wrong.
	 *
	 * @return JSONResponse The error answer.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-an-officer-orders-a-publication-s-documents-and-the-public-list-keeps-that-order-req-pdp-001
	 */
	private function attachmentFailure(Exception $exception): JSONResponse {
		if ($exception instanceof DoesNotExistException) {
			return new JSONResponse(['error' => 'Object not found'], 404);
		}

		if ($exception instanceof NotFoundException) {
			return new JSONResponse(['error' => 'Files folder not found'], 404);
		}

		return new JSONResponse(['error' => $exception->getMessage()], 500);
	}//end attachmentFailure()

	/**
	 * Agent tool: search the publications inside one catalog.
	 *
	 * A catalog spans a set of registers, schemas and filters, so no schema
	 * filter can express "inside catalog X"; this delegates to index(), which
	 * resolves the catalog's scope and searches with OpenRegister RBAC on every
	 * row. The catalog is required, so the tool never duplicates the derived
	 * `opencatalogi.publication.search`.
	 *
	 * @param string  $catalog The catalog's id, uuid or slug.
	 * @param string  $query   The full-text query.
	 * @param integer $limit   How many publications to answer, 1 to 50.
	 *
	 * @return array<string, mixed> The publications and their total, or an `error` envelope.
	 *
	 * @spec openspec/changes/opencatalogi-mcp-adoption/specs/mcp-tool-surface/spec.md#requirement-catalog-scoped-search-survives-as-a-curated-service-tool-req-004
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AgentToolAnswer is a set of pure answer shapers.
	 */
	#[McpTool(
		name: 'searchCatalogPublications',
		description: 'Search publications inside one catalog. A catalog spans a set of registers and schemas, so this searches '
			. 'across all of them; use it when the question names a catalog. The catalog is required. For a plain '
			. 'publication search, use opencatalogi.publication.search.',
		readOnlyHint: true,
		destructiveHint: false,
		idempotentHint: true,
		scope: 'read',
		subject: 'publication',
		action: 'search',
		reach: 'user',
	)]
	public function searchCatalogPublications(string $catalog, string $query, int $limit = 20): array {
		$request = AgentToolAnswer::searchRequest(asked: ['catalog' => $catalog, 'query' => $query, 'limit' => $limit]);
		if (isset($request['refusal']) === true) {
			return $request['refusal'];
		}

		$search = $request['search'];
		try {
			$response = $this->index(catalogId: $search['catalog'], customParams: AgentToolAnswer::searchParams(search: $search));
		} catch (\Throwable) {
			return AgentToolAnswer::searchFailed();
		}

		return AgentToolAnswer::searchAnswer(search: $search, response: $response);
	}//end searchCatalogPublications()

	/**
	 * Agent tool: the Nextcloud file attachments stored on a publication.
	 *
	 * Delegates to attachments(), so the catalog-scope gate and the RBAC read
	 * check on the publication both run before any file is listed. These are
	 * the files in Nextcloud, not the document objects of a publication.
	 *
	 * @param string $id The publication's id or uuid.
	 *
	 * @return array<string, mixed> The files and their total, or an `error` envelope.
	 *
	 * @spec openspec/changes/opencatalogi-mcp-adoption/specs/mcp-tool-surface/spec.md#requirement-the-publication-file-attachment-list-survives-as-a-curated-service-tool-req-005
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AgentToolAnswer is a set of pure answer shapers.
	 */
	#[McpTool(
		name: 'listPublicationFiles',
		description: 'List the Nextcloud file attachments stored on one publication (name, type, size, download link). '
			. 'These are files in Nextcloud, not structured document objects; a publication outside this instance\'s '
			. 'catalogs, or one the caller may not read, answers not_found.',
		readOnlyHint: true,
		destructiveHint: false,
		idempotentHint: true,
		scope: 'read',
		subject: 'publication',
		action: 'listFiles',
		reach: 'user',
	)]
	public function listPublicationFiles(string $id): array {
		$publication = AgentToolAnswer::text(value: $id);
		if ($publication === null) {
			return AgentToolAnswer::missingArgument(name: 'id');
		}

		try {
			$response = $this->attachments(id: $publication);
		} catch (\Throwable) {
			return AgentToolAnswer::filesFailed();
		}

		return AgentToolAnswer::filesAnswer(publication: $publication, response: $response);
	}//end listPublicationFiles()

	/**
	 * The formatted files with the publication's public document references after them (REQ-PBR-002).
	 *
	 * Each reference carries `kind: reference` and its source URL. The
	 * references are listed once, after the files on the first page, and
	 * counted in `total`.
	 *
	 * @param array<string, mixed> $formatted The formatFiles result.
	 * @param string $publicationId The publication.
	 *
	 * @return array<string, mixed> The result with the references.
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-a-reference-is-published-like-a-file-pointing-at-its-source-req-pbr-002
	 */
	public function withReferences(array $formatted, string $publicationId): array {
		if ((int)($formatted['page'] ?? 1) > 1) {
			return $formatted;
		}

		$references = $this->publishedReferences(publicationId: $publicationId);
		if ($references === []) {
			return $formatted;
		}

		$formatted['results'] = array_merge(array_values((array)($formatted['results'] ?? [])), $references);
		if (isset($formatted['total']) === true) {
			$formatted['total'] = ((int)$formatted['total'] + count($references));
		}

		return $formatted;
	}//end withReferences()

	/**
	 * The published document references of a publication, as file entries.
	 *
	 * @param string $publicationId The publication uuid.
	 *
	 * @return array<int, array<string, mixed>> The entries; none when the references cannot be read.
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-a-reference-is-published-like-a-file-pointing-at-its-source-req-pbr-002
	 */
	private function publishedReferences(string $publicationId): array {
		try {
			return $this->container->get(DocumentReferences::class)->publishedFileEntries(publicationId: $publicationId);
		} catch (\Throwable $e) {
			return [];
		}

	}//end publishedReferences()

	/**
	 * Download all files of an object as a ZIP archive
	 *
	 * This method creates a ZIP file containing the files of a specific object and returns
	 * it as a downloadable file. A signed-in caller gets every file OpenRegister admits them
	 * to; an anonymous caller gets the shared files only.
	 *
	 * @param string $id The identifier of the object to download files for
	 *
	 * @return DataDownloadResponse|JSONResponse ZIP file download response or error response
	 *
	 * @throws ContainerExceptionInterface If there's an issue with dependency injection
	 * @throws NotFoundExceptionInterface If the FileService dependency is not found
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	public function download(string $id): DataDownloadResponse|JSONResponse {
		// Catalog-scope gate (C-1 / wave-7): verify the requested object belongs to one
		// of the catalogs configured on this instance before serving any file content.
		// This prevents anonymous callers from downloading files for objects outside
		// this OpenCatalogi installation's configured namespace.
		if ($this->isObjectInCatalogScope(objectId: $id) === false) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		try {
			return $this->zipDownloadResponse(id: $id);
		} catch (DoesNotExistException $exception) {
			return new JSONResponse(['error' => 'Object not found'], 404);
		} catch (\Exception $exception) {
			// Log the exception server-side but return a generic body to the caller
			// so that internal stack traces and file paths are never exposed (#735, H3).
			return new JSONResponse(['error' => 'Failed to create download archive'], 500);
		}//end try

	}//end download()

	/**
	 * The download response of an object the caller may read: its ZIP, or the error response.
	 *
	 * @param string $id The object identifier
	 *
	 * @return DataDownloadResponse|JSONResponse The ZIP download, or the 404 / metadata error
	 *
	 * @throws Exception When the ZIP cannot be built or read
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function zipDownloadResponse(string $id): DataDownloadResponse|JSONResponse
	{
		// Set register/schema context so find() can locate the object in its magic table.
		$objectService = $this->getObjectService();
		$this->setObjectServiceContext(objectService: $objectService, objectId: $id);

		$zipInfo = $this->buildDownloadZip(objectService: $objectService, id: $id);
		if ($zipInfo instanceof JSONResponse) {
			return $zipInfo;
		}

		// Return the ZIP file as a download response.
		return new DataDownloadResponse(
			$this->readAndRemoveZip(zipPath: $zipInfo['path']),
			$zipInfo['filename'],
			$zipInfo['mimeType']
		);
	}//end zipDownloadResponse()

	/**
	 * Build the download ZIP of an object the caller may read: its files (shared ones
	 * only for an anonymous caller) in the attachments folder, plus the rendered
	 * publication metadata PDF.
	 *
	 * @param mixed  $objectService The OpenRegister object service, context already set
	 * @param string $id            The object identifier
	 *
	 * @return array|JSONResponse The ZIP info (path, filename, mimeType); a 404 when the
	 *                            caller may not read the object; or the error the metadata
	 *                            renderer answered (the ZIP is then removed)
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function buildDownloadZip(mixed $objectService, string $id): array|JSONResponse
	{
		// Validate existence and enforce RBAC before serving any file content: find()
		// denies objects the caller may not read (anonymous → public-group reads only).
		$object = $objectService->find(id: $id);
		if ($object === null) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		$zipInfo = $this->createAttachmentsZip(id: $id);

		$metadataPdf = $this->metadataPdfOf(objectService: $objectService, publication: ['id' => $id, 'object' => $object]);
		if ($metadataPdf instanceof JSONResponse) {
			$this->removeTemporaryFile(path: $zipInfo['path']);
			return $metadataPdf;
		}

		$this->addFileToZip(zipPath: $zipInfo['path'], entryName: $metadataPdf['filename'], content: $metadataPdf['content']);

		return $zipInfo;
	}//end buildDownloadZip()

	/**
	 * Render the publication metadata PDF of an object.
	 *
	 * @param mixed                             $objectService The OpenRegister object service, context already set
	 * @param array{id: string, object: object} $publication   The object identifier and the object the caller may read
	 *
	 * @return array|JSONResponse The PDF (filename, content), or the error the renderer answered
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function metadataPdfOf(mixed $objectService, array $publication): array|JSONResponse
	{
		return $this->downloadService->createPublicationFile(
			objectService: $objectService,
			id: $publication['id'],
			options: ['download' => true, 'publication' => $publication['object']->jsonSerialize()]
		);
	}//end metadataPdfOf()

	/**
	 * Create the ZIP of an object's files: shared ones only for an anonymous caller,
	 * all of them inside the attachments folder.
	 *
	 * @param string $id The object identifier
	 *
	 * @return array The ZIP info (path, filename, mimeType)
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function createAttachmentsZip(string $id): array
	{
		$sharedNames = $this->sharedFileNamesForAnonymousCaller(id: $id);

		$zipInfo = $this->getFileService()->createObjectFilesZip($id);
		if ($sharedNames !== null) {
			$this->removeZipEntriesNotIn(zipPath: $zipInfo['path'], keepNames: $sharedNames);
		}

		$this->moveZipEntriesIntoAttachmentsFolder(zipPath: $zipInfo['path']);

		return $zipInfo;
	}//end createAttachmentsZip()

	/**
	 * Read a temporary ZIP file and remove it, whether the read worked or not.
	 *
	 * @param string $zipPath The temporary ZIP path
	 *
	 * @return string The ZIP content
	 *
	 * @throws Exception When the file cannot be read
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function readAndRemoveZip(string $zipPath): string
	{
		$zipContent = file_get_contents($zipPath);
		$this->removeTemporaryFile(path: $zipPath);
		if ($zipContent === false) {
			throw new Exception('Failed to read ZIP file content');
		}

		return $zipContent;
	}//end readAndRemoveZip()

	/**
	 * Remove a temporary file when it exists.
	 *
	 * @param string $path The file path
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function removeTemporaryFile(string $path): void
	{
		if (file_exists($path) === true) {
			unlink($path);
		}
	}//end removeTemporaryFile()

	/**
	 * Add an in-memory artefact to an existing ZIP archive.
	 *
	 * Used to pipe the rendered publication metadata PDF into the attachment ZIP
	 * produced by OpenRegister's file service, so the archive matches the structure
	 * required by DWN-OR-001 (metadata PDF at the root, attachments under Bijlagen/).
	 *
	 * @param string $zipPath Absolute path of the ZIP archive to add to.
	 * @param string $entryName The entry name to write inside the archive.
	 * @param string $content The raw bytes to store under that entry.
	 *
	 * @return void
	 *
	 * @throws Exception When the archive cannot be opened or the entry cannot be added.
	 *
	 * @spec openspec/specs/download-service/spec.md
	 */
	private function addFileToZip(string $zipPath, string $entryName, string $content): void {
		// CREATE: an archive whose every entry was removed no longer exists on disk.
		$zip = new ZipArchive();
		if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
			throw new Exception('Failed to open ZIP archive to add the publication metadata PDF');
		}

		if ($zip->addFromString($entryName, $content) === false) {
			$zip->close();
			throw new Exception('Failed to add the publication metadata PDF to the ZIP archive');
		}

		$zip->close();

	}//end addFileToZip()

	/**
	 * Names of the shared files of an object when the caller is anonymous.
	 *
	 * Anonymous callers may only receive shared files, as in attachments() and
	 * OpenRegister's own file listing. Signed-in callers get null: their archive keeps
	 * every file OpenRegister admits them to.
	 *
	 * @param string $id The object identifier.
	 *
	 * @return list<string>|null File names to keep, or null when nothing is filtered.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function sharedFileNamesForAnonymousCaller(string $id): ?array {
		if ($this->isAnonymousCaller() === false) {
			return null;
		}

		$sharedFiles = $this->getFileService()->getFiles(object: $id, sharedFilesOnly: true);

		return array_values(array_map(static fn ($file): string => $file->getName(), $sharedFiles));

	}//end sharedFileNamesForAnonymousCaller()

	/**
	 * Remove every entry from a ZIP archive whose file name is not in the keep list.
	 *
	 * Entries are matched on their base name, so files placed in a sub folder of the
	 * archive are matched as well.
	 *
	 * @param string       $zipPath   Absolute path of the ZIP archive.
	 * @param list<string> $keepNames File names that may stay in the archive.
	 *
	 * @return void
	 *
	 * @throws Exception When the archive cannot be opened or an entry cannot be removed.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function removeZipEntriesNotIn(string $zipPath, array $keepNames): void {
		$zip = new ZipArchive();
		if ($zip->open($zipPath) !== true) {
			throw new Exception('Failed to open ZIP archive to remove unshared files');
		}

		foreach ($this->zipEntriesNotIn(zip: $zip, keepNames: $keepNames) as $entryName) {
			if ($zip->deleteName($entryName) === false) {
				$zip->close();
				throw new Exception('Failed to remove an unshared file from the ZIP archive');
			}
		}

		$zip->close();

	}//end removeZipEntriesNotIn()

	/**
	 * Name the entries of an open ZIP archive whose file name is not in the keep list.
	 *
	 * @param ZipArchive    $zip       The open archive
	 * @param array<string> $keepNames File names that stay
	 *
	 * @return array<string> Entry names to remove
	 */
	private function zipEntriesNotIn(ZipArchive $zip, array $keepNames): array {
		$removeNames = [];
		for ($index = 0; $index < $zip->numFiles; $index++) {
			$entryName = (string) $zip->getNameIndex($index);
			if (in_array(basename($entryName), $keepNames, true) === false) {
				$removeNames[] = $entryName;
			}
		}

		return $removeNames;

	}//end zipEntriesNotIn()

	/**
	 * Move every entry of the archive under `Bijlagen/`.
	 *
	 * OpenRegister writes an object's files at the root of the archive; the download
	 * puts the metadata PDF there and the attachments in `Bijlagen/` (REQ-DWN-006).
	 *
	 * @param string $zipPath Path of the ZIP archive to rewrite in place.
	 *
	 * @return void
	 *
	 * @throws Exception When the archive cannot be opened or an entry cannot be renamed.
	 *
	 * @spec openspec/specs/download-service/spec.md
	 */
	private function moveZipEntriesIntoAttachmentsFolder(string $zipPath): void {
		$zip = new ZipArchive();
		if ($zip->open($zipPath) !== true) {
			// An archive whose every entry was removed no longer exists on disk.
			return;
		}

		foreach ($this->renamesIntoAttachments(zip: $zip) as $index => $newName) {
			if ($zip->renameIndex($index, $newName) === false) {
				$zip->close();
				throw new Exception('Failed to move an attachment into the Bijlagen folder of the ZIP archive');
			}
		}

		$zip->close();

	}//end moveZipEntriesIntoAttachmentsFolder()

	/**
	 * The new names of the ZIP entries that are not yet inside the attachments folder, by entry index.
	 *
	 * @param ZipArchive $zip The open archive.
	 *
	 * @return array<int, string> The new name per entry index.
	 *
	 * @spec openspec/specs/download-service/spec.md
	 */
	private function renamesIntoAttachments(ZipArchive $zip): array {
		$renames = [];
		for ($index = 0; $index < $zip->numFiles; $index++) {
			$entryName = (string) $zip->getNameIndex($index);
			if (str_starts_with($entryName, self::ATTACHMENTS_FOLDER) === false) {
				$renames[$index] = self::ATTACHMENTS_FOLDER . $entryName;
			}
		}

		return $renames;
	}//end renamesIntoAttachments()

	/**
	 * Whether the current request has no signed-in user.
	 *
	 * @return bool True for an anonymous caller.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function isAnonymousCaller(): bool {
		return $this->userSession === null || $this->userSession->getUser() === null;

	}//end isAnonymousCaller()

	/**
	 * Filter out unwanted properties from objects
	 *
	 * This method removes unwanted properties from the '@self' array in each object.
	 * It ensures consistent object structure across all endpoints. Additionally, it checks
	 * for a 'files' property within '@self' and ensures each file has a 'published' property.
	 * Files without a 'published' property are removed.
	 *
	 * Authenticated-read-parity (CAT-AUTH-001): the strip only applies to anonymous
	 * (logged-out) callers. OpenRegister RBAC already decided which objects the caller
	 * may read (via `_rbac: true` on the delegated search); this method only governs
	 * envelope metadata richness. Authenticated callers receive every `@self` property
	 * OpenRegister provides, unmodified.
	 *
	 * @param array $objects Array of objects to filter
	 *
	 * @return array Filtered array of objects
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function filterUnwantedProperties(array $objects): array {
		$isAnonymous = $this->isAnonymousCaller();
		$shape       = new PublicReadShape();

		return array_map(
			fn ($object) => $shape->shape(object: $object, isAnonymous: $isAnonymous),
			$objects
		);

	}//end filterUnwantedProperties()

	/**
	 * Retrieves all objects that this publication references
	 *
	 * This method returns all objects that this publication
	 * uses/references. A -> B means that A (This publication)
	 * references B (Another object).
	 *
	 * @param string $id The ID of the publication to retrieve
	 *                   relations for
	 *
	 * @return JSONResponse A JSON response containing the related objects
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	public function uses(string $id): JSONResponse {
		// Catalog-scope gate (#855): the relation traversal below reads the root object
		// itself, so an out-of-scope UUID must be refused here rather than distinguished
		// by its response. Without this gate an existing foreign object answers 200 and a
		// non-existent one answers 500, which is a cross-register existence oracle.
		if ($this->isObjectInCatalogScope(objectId: $id) === false) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		try {
			// Get the object service.
			$objectService = $this->getObjectService();

			// Set register/schema context so the object can be found in magic tables.
			$this->setObjectServiceContext(objectService: $objectService, objectId: $id);

			// The find() call enforces OpenRegister RBAC: an anonymous caller can only
			// traverse the relation graph of objects the public group may read (C-3 / wave-7).
			$rootObject = $objectService->find(id: $id);

			// Object not found or not readable by the caller — return 404 before traversal.
			if ($rootObject === null) {
				return new JSONResponse(['error' => 'Not Found'], 404);
			}

			// Get the relations for the object.
			// $rootObject may be an array (SOLR backend) or an entity (magic-mapper).
			// getRelations() is only available on entity objects.
			return $this->relatedPublications(relations: array_values($this->relationsOf(rootObject: $rootObject)));
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], 400);
		}//end try

	}//end uses()

	/**
	 * The relations of an object read as an array (SOLR backend) or as an entity (magic-mapper).
	 *
	 * @param array|object $rootObject The object as the backend returned it.
	 *
	 * @return array The relations.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function relationsOf(array|object $rootObject): array {
		if (is_array($rootObject) === true) {
			return ($rootObject['@self']['relations'] ?? $rootObject['relations'] ?? []);
		}

		return $rootObject->getRelations();
	}//end relationsOf()

	/**
	 * Retrieves all objects that use this publication
	 *
	 * This method returns all objects that reference (use) this
	 * publication. B -> A means that B (Another object) references
	 * A (This publication).
	 *
	 * @param string $id The ID of the publication to retrieve
	 *                   uses for
	 *
	 * @return JSONResponse A JSON response containing the referenced objects
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	public function used(string $id): JSONResponse {
		// Catalog-scope gate (#855): same reasoning as uses() — refuse an out-of-scope
		// UUID before the root object is read, so that "exists elsewhere on this
		// instance" and "does not exist" are indistinguishable to the caller.
		if ($this->isObjectInCatalogScope(objectId: $id) === false) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		try {
			$objectService = $this->getObjectService();
			if ($this->isReadableRoot(objectService: $objectService, id: $id) === false) {
				return new JSONResponse(['error' => 'Not Found'], 404);
			}

			return $this->relatedPublications(relations: $this->relationIdsOf(objectService: $objectService, id: $id));
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], 400);
		}//end try

	}//end used()

	/**
	 * Whether the caller can read the object a traversal starts from.
	 *
	 * The context is set so the object can be found in magic tables. The find() call enforces
	 * OpenRegister RBAC: an anonymous caller can only traverse the relation graph of objects the
	 * public group may read (C-3 / wave-7). An object not found or not readable is answered 404
	 * before the traversal.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param string $id            The object's id or uuid.
	 *
	 * @return bool
	 */
	private function isReadableRoot(object $objectService, string $id): bool {
		$this->setObjectServiceContext(objectService: $objectService, objectId: $id);
		return $objectService->find(id: $id) !== null;
	}//end isReadableRoot()

	/**
	 * The uuids of the objects related to an object.
	 *
	 * @param object $objectService OpenRegister's ObjectService.
	 * @param string $id            The object's id or uuid.
	 *
	 * @return array<int, string> The related uuids.
	 */
	private function relationIdsOf(object $objectService, string $id): array {
		return array_map(static fn ($relation) => $relation->getUuid(), $objectService->findByRelations($id));
	}//end relationIdsOf()

	/**
	 * The publications among the given related object ids, as one page.
	 *
	 * @param array<int, string> $relations The related object ids.
	 *
	 * @return JSONResponse The search result, or an empty page when there are no relations.
	 *
	 * @throws \InvalidArgumentException When the search refuses its arguments.
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function relatedPublications(array $relations): JSONResponse {
		if (empty($relations) === true) {
			return new JSONResponse(['results' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'facets' => []]);
		}

		return new JSONResponse($this->searchPublications(catalogId: null, ids: $relations));
	}//end relatedPublications()

	/**
	 * Get aggregated publications from local and federated sources
	 *
	 * This method handles both local and aggregated search results when the _aggregate
	 * parameter is not set to false. It supports faceting when _facetable parameter is provided.
	 *
	 * PERFORMANCE OPTIMIZATIONS:
	 * - Fast path for single catalog scenarios (no federation overhead)
	 * - Optional catalog information via _include_catalogs parameter
	 * - Cached expensive operations to reduce database queries
	 * - Optimized timeouts for better responsiveness
	 *
	 * AGGREGATION FEATURES:
	 * - Proper pagination: Collects sufficient data from all sources, merges and deduplicates,
	 *   then applies pagination to ensure consistent totals and page counts
	 * - Ordering: Supports _order parameters like _order[@self.created]=DESC to sort the
	 *   combined dataset from all sources according to specified criteria
	 * - Deduplication: Removes duplicate entries based on object ID across all sources
	 * - Faceting: Merges facet data from multiple sources when _facetable=true
	 *
	 * @param array $queryParams Query parameters for filtering, pagination, ordering, etc.
	 * @param array $requestParams Original request parameters for building pagination links
	 * @param string $baseUrl Base URL for building pagination links
	 *
	 * @return array Response data containing publications, pagination info, and optionally facets
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/changes/archive/2026-11-24-search/tasks.md#task-2.4
	 * @spec openspec/specs/federation/spec.md
	 */
	public function getAggregatedPublications(array $queryParams = [], array $requestParams = [], string $baseUrl = ''): array {
		$startTime = microtime(true);
		$context = $this->buildListingContext(queryParams: $queryParams, links: ['requestParams' => $requestParams, 'baseUrl' => $baseUrl]);
		$context['startTime'] = $startTime;
		$queryParams = $this->withPagination(queryParams: $queryParams, pagination: $context);

		if ($this->hasFederatedSources(aggregate: $context['aggregate']) === false) {
			return $this->getLocalPublications(queryParams: $queryParams, context: $context);
		}

		return $this->federatedOrLocalListing(queryParams: $queryParams, context: $context);
	}//end getAggregatedPublications()

	/**
	 * The federated listing, or the local-only page when the federated sources fail.
	 *
	 * The local page is only searched for on failure, so a federated request runs one local search.
	 *
	 * @param array $queryParams The request query, paginated.
	 * @param array $context     The listing context, with `startTime` (when the aggregation started).
	 *
	 * @return array The listing, with its performance block.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function federatedOrLocalListing(array $queryParams, array $context): array {
		$startTime = $context['startTime'];
		try {
			$responseData = $this->buildFederatedListing(queryParams: $queryParams, context: $context);
			$responseData['_performance'] = $this->aggregationPerformance(startTime: $startTime, federated: true);
		} catch (\Exception $e) {
			$localData = $this->fetchLocalPublicationData(queryParams: $queryParams);
			$responseData = $this->buildLocalAggregateListing(localData: $localData, context: $context);
			$responseData['_performance'] = $this->aggregationPerformance(startTime: $startTime, federated: false);
		}

		return $responseData;
	}//end federatedOrLocalListing()

	/**
	 * Resolve the clamped pagination and the switches of a listing request.
	 *
	 * @param array $queryParams The request query.
	 * @param array{requestParams: array, baseUrl: string} $links The original request parameters and the base URL, for the pagination links.
	 *
	 * @return array Limit, page, offset, the listing switches, requestParams and baseUrl.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function buildListingContext(array $queryParams, array $links): array {
		$pagination = $this->readPagination(queryParams: $queryParams);

		return [
			'limit' => max(0, $pagination['limit']),
			'page' => max(1, $pagination['page']),
			'offset' => max(0, $pagination['offset']),
			'requestParams' => $links['requestParams'],
			'baseUrl' => $links['baseUrl'],
		] + $this->readListingOptions(queryParams: $queryParams);
	}//end buildListingContext()

	/**
	 * The local page of an aggregated listing, its results stamped as local.
	 *
	 * @param array $localData The decoded local index response.
	 * @param array $context Pagination, listing switches, request params and base URL.
	 *
	 * @return array The listing response.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function buildLocalAggregateListing(array $localData, array $context): array {
		$responseData = $this->buildListingPage(
			results: $this->tagLocalResults(results: ($localData['results'] ?? []), markDirectory: true, withCatalogs: true),
			total: ($localData['total'] ?? 0),
			offset: $context['offset'],
			context: $context
		);
		$responseData = array_merge($responseData, $this->listingFacets(facets: $this->unwrapFacetsOf(data: $localData), context: $context));

		return array_merge($responseData, $this->mergedFacetable(sources: [$localData, []], include: $context['includeFacets']));
	}//end buildLocalAggregateListing()

	/**
	 * Read the limit, page and offset of a listing request, unclamped.
	 *
	 * @param array $queryParams The request query.
	 *
	 * @return array{limit: int, page: int, offset: int}
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function readPagination(array $queryParams): array {
		$limit = (int)($queryParams['_limit'] ?? $queryParams['limit'] ?? 20);
		$page = (int)($queryParams['_page'] ?? $queryParams['page'] ?? 1);

		return [
			'limit' => $limit,
			'page' => $page,
			'offset' => (int)($queryParams['offset'] ?? (($page - 1) * $limit)),
		];
	}//end readPagination()

	/**
	 * Write the resolved pagination back into the query as `_limit`, `_page` and `_offset`.
	 *
	 * @param array $queryParams The request query.
	 * @param array $pagination The resolved limit, page and offset.
	 *
	 * @return array The query with its pagination keys set.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function withPagination(array $queryParams, array $pagination): array {
		$queryParams['_limit'] = $pagination['limit'];
		$queryParams['_page'] = $pagination['page'];
		if ($pagination['offset'] > 0) {
			$queryParams['_offset'] = $pagination['offset'];
		}

		return $queryParams;
	}//end withPagination()

	/**
	 * Read the switches of a listing request: aggregation, catalog info, facets and the ultra-fast path.
	 *
	 * @param array $queryParams The request query.
	 *
	 * @return array<string, bool>
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function readListingOptions(array $queryParams): array {
		$aggregate = (string)($queryParams['_aggregate'] ?? 'true');
		$facetable = $queryParams['_facetable'] ?? null;
		$options = [
			'aggregate' => $aggregate !== 'false' && $aggregate !== '0',
			'includeCatalogs' => isset($queryParams['_include_catalogs']) && $queryParams['_include_catalogs'] !== 'false',
			'includeFacets' => ($facetable === 'true' || $facetable === true),
			'reqDirFacets' => isset($queryParams['_facets']['@self']['directory']),
			'reqCatFacets' => isset($queryParams['_facets']['@self']['catalogs']),
		];
		$options['useUltraFast'] = $this->readUltraFastSwitch(queryParams: $queryParams, options: $options);

		return $options;
	}//end readListingOptions()

	/**
	 * Decide the ultra-fast path: on when nothing needs local enrichment, unless `_ultra_fast` says otherwise.
	 *
	 * @param array $queryParams The request query.
	 * @param array $options The other listing switches.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function readUltraFastSwitch(array $queryParams, array $options): bool {
		if (isset($queryParams['_ultra_fast']) === true) {
			return $queryParams['_ultra_fast'] !== 'false' && $queryParams['_ultra_fast'] !== '0';
		}

		return !$options['includeCatalogs'] && !$options['reqDirFacets'] && !$options['reqCatFacets'];
	}//end readUltraFastSwitch()

	/**
	 * Whether a listing should aggregate: asked for, and at least one federated directory is available.
	 *
	 * A failing directory lookup counts as no directories.
	 *
	 * @param bool $aggregate Whether the request asked for aggregation.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function hasFederatedSources(bool $aggregate): bool {
		if ($aggregate === false) {
			return false;
		}

		try {
			return empty($this->directoryService->getUniqueDirectories(availableOnly: true)) === false;
		} catch (\Exception $e) {
			return false;
		}
	}//end hasFederatedSources()

	/**
	 * Serve a listing from local publications only, on the ultra-fast or the fast path.
	 *
	 * @param array $queryParams The paginated request query.
	 * @param array $context Pagination, listing switches, request params and base URL.
	 *
	 * @return array The listing response.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function getLocalPublications(array $queryParams, array $context): array {
		if ($context['useUltraFast'] === true) {
			return $this->getLocalPublicationsUltraFast(
				queryParams: $queryParams,
				requestParams: $context['requestParams'],
				baseUrl: $context['baseUrl'],
				startTime: microtime(true)
			);
		}

		return $this->getLocalPublicationsFast(queryParams: $queryParams, context: $context);
	}//end getLocalPublications()

	/**
	 * Run the local index for a query and decode its response.
	 *
	 * @param array $queryParams The query to pass to index().
	 *
	 * @return array The decoded response data.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) UnlistedPublications::withoutUnlisted() is a pure filter.
	 */
	private function fetchLocalPublicationData(array $queryParams): array {
		$response = $this->index(catalogId: null, customParams: $queryParams);

		// REQ-PLC-006: the federation list never carries an unlisted publication.
		return UnlistedPublications::withoutUnlisted(page: (json_decode($response->render(), true) ?? []));
	}//end fetchLocalPublicationData()

	/**
	 * Stamp local results with their origin: `@self.directory = local` and the local catalogs.
	 *
	 * @param array $results The local results.
	 * @param bool $markDirectory Whether to set `@self.directory`.
	 * @param bool $withCatalogs Whether to set `@self.catalogs` (only when there are local catalogs).
	 *
	 * @return array The stamped results.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function tagLocalResults(array $results, bool $markDirectory, bool $withCatalogs): array {
		if (empty($results) === true) {
			return $results;
		}

		$stamp = [];
		if ($markDirectory === true) {
			$stamp['directory'] = 'local';
		}

		if ($withCatalogs === true) {
			$stamp['catalogs'] = $this->getLocalCatalogs();
		}

		// Local catalogs are stamped only when there are some.
		return self::withSelfStamp(results: $results, stamp: array_filter($stamp));
	}//end tagLocalResults()

	/**
	 * Each result with the stamp's keys set on its `@self` (created when missing or not an array).
	 *
	 * @param array                $results The results.
	 * @param array<string, mixed> $stamp   The `@self` keys to set.
	 *
	 * @return array The stamped results.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function withSelfStamp(array $results, array $stamp): array {
		foreach ($results as &$publication) {
			if (isset($publication['@self']) === false || is_array($publication['@self']) === false) {
				$publication['@self'] = [];
			}

			foreach ($stamp as $key => $value) {
				$publication['@self'][$key] = $value;
			}
		}

		unset($publication);

		return $results;
	}//end withSelfStamp()

	/**
	 * Build the paginated envelope of a listing: results, totals and next/prev links.
	 *
	 * @param array $results The results of this page.
	 * @param int|float $total The total number of results.
	 * @param int $offset The offset reported for this page.
	 * @param array $context Holds limit, page, requestParams and baseUrl.
	 *
	 * @return array The envelope.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function buildListingPage(array $results, $total, int $offset, array $context): array {
		$totalPages = 1;
		if ($context['limit'] > 0) {
			$totalPages = max(1, ceil($total / $context['limit']));
		}

		$responseData = [
			'results' => $results,
			'total' => $total,
			'limit' => $context['limit'],
			'offset' => $offset,
			'page' => $context['page'],
			'pages' => $totalPages,
		];

		return $responseData + self::pageLinks(totalPages: (int)$totalPages, context: $context);
	}//end buildListingPage()

	/**
	 * The next and previous links of one listing page, each only when that page exists.
	 *
	 * @param int   $totalPages The number of pages, at least 1.
	 * @param array $context    Holds page, requestParams and baseUrl.
	 *
	 * @return array<string, string> `next` and/or `prev`, as URLs on the base URL with the request parameters.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function pageLinks(int $totalPages, array $context): array {
		$links = [];
		if ($context['page'] < $totalPages) {
			$links['next'] = ($context['page'] + 1);
		}

		if ($context['page'] > 1) {
			$links['prev'] = ($context['page'] - 1);
		}

		foreach ($links as $rel => $targetPage) {
			$linkParams = $context['requestParams'];
			$linkParams['_page'] = $targetPage;
			$links[$rel] = $context['baseUrl'] . '?' . http_build_query($linkParams);
		}

		return $links;
	}//end pageLinks()

	/**
	 * The facets of a search response, unwrapped from a nested `facets.facets`, or null when absent.
	 *
	 * @param array $data A search response.
	 *
	 * @return mixed
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function unwrapFacetsOf(array $data) {
		if (isset($data['facets']) === false) {
			return null;
		}

		return $this->unwrapFacets(facets: $data['facets']);
	}//end unwrapFacetsOf()

	/**
	 * Unwrap facets nested as `facets.facets`.
	 *
	 * @param mixed $facets Facets as returned by a search.
	 *
	 * @return mixed
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function unwrapFacets($facets) {
		if (isset($facets['facets']) === true && is_array($facets['facets']) === true) {
			return $facets['facets'];
		}

		return $facets;
	}//end unwrapFacets()

	/**
	 * The response facets, adding the virtual directory and catalog facets when requested.
	 *
	 * @param mixed|null $facets The facets to set, or null when the sources had none.
	 * @param array $context Holds reqDirFacets and reqCatFacets.
	 *
	 * @return array `facets` to merge into the response, or nothing when there are none.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function listingFacets($facets, array $context): array {
		$virtual = ($context['reqDirFacets'] === true || $context['reqCatFacets'] === true);
		if ($facets === null && $virtual === false) {
			return [];
		}

		if ($virtual === true) {
			$facets = $this->addVirtualFieldFacets(
				existingFacets: ($facets ?? []),
				inclDirFacets: $context['reqDirFacets'],
				inclCatFacets: $context['reqCatFacets']
			);
		}

		return ['facets' => $facets];
	}//end listingFacets()

	/**
	 * The merged facetable metadata of a local and a federated source.
	 *
	 * @param array $sources The local and the federated search response, in that order.
	 * @param bool $include Whether facetable metadata was requested.
	 *
	 * @return array `facetable` to merge into the response, or nothing when there is none.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function mergedFacetable(array $sources, bool $include): array {
		$local = ($sources[0]['facetable'] ?? null);
		$federated = ($sources[1]['facetable'] ?? null);
		if ($local === null && $federated === null && $include === false) {
			return [];
		}

		return ['facetable' => $this->mergeFacetableData(localFacetable: ($local ?? []), federatedFacetable: ($federated ?? []))];
	}//end mergedFacetable()

	/**
	 * Merge the local and federated results into the requested page, with its facets.
	 *
	 * @param array $listing The request query parameters ('queryParams') and the listing context
	 *                       ('context': page, limit, includeFacets, ...)
	 * @param array $sources The local data ('local') and the directory result ('federation')
	 *
	 * @return array The listing page
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function federatedListingPage(array $listing, array $sources): array {
		['queryParams' => $queryParams, 'context' => $context] = $listing;
		['local' => $allLocalData, 'federation' => $federationResult] = $sources;
		$localResults = $this->tagLocalResults(results: ($allLocalData['results'] ?? []), markDirectory: true, withCatalogs: true);

		$merged = $this->applyCumulativeOrdering(
			results: (new CumulativeOrdering())->uniqueById(results: array_merge($localResults, ($federationResult['results'] ?? []))),
			queryParams: $queryParams
		);
		$responseData = $this->mergedListingPage(parts: ['merged' => $merged, 'sources' => [$allLocalData, $federationResult]], context: $context);

		return $this->withListingFacets(parts: ['responseData' => $responseData, 'sources' => [$allLocalData, $federationResult]], context: $context);
	}//end federatedListingPage()

	/**
	 * The requested page of the merged results, counting both sources.
	 *
	 * @param array{merged: array, sources: array} $parts The merged, ordered results, and the local data and the federation result in that order
	 * @param array $context Pagination and listing switches
	 *
	 * @return array The listing page
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function mergedListingPage(array $parts, array $context): array {
		[$allLocalData, $federationResult] = $parts['sources'];
		$startIndex = (($context['page'] - 1) * $context['limit']);
		return $this->buildListingPage(
			results: array_slice($parts['merged'], $startIndex, $context['limit']),
			total: ((int)($federationResult['total'] ?? 0) + (int)($allLocalData['total'] ?? 0)),
			offset: $startIndex,
			context: $context
		);
	}//end mergedListingPage()

	/**
	 * The listing page with the merged facets and the facetable fields of both sources.
	 *
	 * @param array{responseData: array, sources: array} $parts The listing page, and the local data and the federation result in that order.
	 * @param array $context Pagination, listing switches, request params and base URL.
	 *
	 * @return array The listing response.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function withListingFacets(array $parts, array $context): array {
		[$allLocalData, $federationResult] = $parts['sources'];
		$facets = $this->listingFacets(facets: $this->mergeSourceFacets(localData: $allLocalData, federationResult: $federationResult), context: $context);

		return array_merge($parts['responseData'], $facets, $this->mergedFacetable(sources: $parts['sources'], include: $context['includeFacets']));
	}//end withListingFacets()

	/**
	 * Build one page of the merged local and federated listing.
	 *
	 * Every source is asked for page one with page × limit items, the merged set is
	 * de-duplicated and re-ordered, and then the requested page is sliced out. Asking
	 * each source for the same page would give totals and pages that do not add up.
	 *
	 * The local total is the total of that first-page local search: a total does not
	 * depend on the page or the limit, so no second local search is needed for it.
	 *
	 * @param array $queryParams The paginated request query.
	 * @param array $context Pagination, listing switches, request params and base URL.
	 *
	 * @return array The listing response.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function buildFederatedListing(array $queryParams, array $context): array {
		$sourceParams = $queryParams;
		$sourceParams['_page'] = 1;
		$sourceParams['_limit'] = ($context['page'] * $context['limit']);
		unset($sourceParams['_offset']);

		$allLocalData = $this->fetchLocalPublicationData(queryParams: $sourceParams);
		$federationResult = $this->directoryService->getPublications(
			guzzleConfig: ['query_params' => $this->buildFederatedQueryParams(queryParams: $sourceParams)]
		);

		return $this->federatedListingPage(
			listing: ['queryParams' => $queryParams, 'context' => $context],
			sources: ['local' => $allLocalData, 'federation' => $federationResult]
		);
	}//end buildFederatedListing()

	/**
	 * The merged facets of the local and the federated source, or null when neither has facets.
	 *
	 * @param array $localData The local search response.
	 * @param array $federationResult The federated search response.
	 *
	 * @return mixed
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function mergeSourceFacets(array $localData, array $federationResult) {
		if (isset($localData['facets']) === false && isset($federationResult['facets']) === false) {
			return null;
		}

		return $this->mergeFacetsData(
			localFacets: $this->unwrapFacets(facets: ($localData['facets'] ?? [])),
			federatedFacets: $this->unwrapFacets(facets: ($federationResult['facets'] ?? []))
		);
	}//end mergeSourceFacets()

	/**
	 * The query for federated directories: without pagination and without the virtual facet filters.
	 *
	 * Aggregation paginates itself, and the directory and catalog facets are computed locally.
	 *
	 * @param array $queryParams The source query.
	 *
	 * @return array The query to send to the directories.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function buildFederatedQueryParams(array $queryParams): array {
		$federated = array_filter(
			$queryParams,
			function ($key) {
				return $this->isFederatedQueryKey(key: $key);
			},
			ARRAY_FILTER_USE_KEY
		);

		foreach (['directory', 'catalogs'] as $virtualFacet) {
			if (isset($federated['_facets']['@self'][$virtualFacet]) === true) {
				unset($federated['_facets']['@self'][$virtualFacet]);
			}
		}

		return $federated;
	}//end buildFederatedQueryParams()

	/**
	 * Whether a query key is passed on to federated directories.
	 *
	 * @param int|string $key The query key.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function isFederatedQueryKey($key): bool {
		if (in_array($key, ['_limit', '_page', '_offset', 'offset']) === true) {
			return false;
		}

		foreach (['_facets[@self][directory]', '_facets[directory]', '_facets[@self][catalogs]', '_facets[catalogs]'] as $virtualFacet) {
			if (strpos((string)$key, $virtualFacet) !== false) {
				return false;
			}
		}

		return true;
	}//end isFederatedQueryKey()

	/**
	 * The `_performance` block of an aggregated listing.
	 *
	 * @param float $startTime The request start time.
	 * @param bool $federated Whether the federated sources answered.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function aggregationPerformance(float $startTime, bool $federated): array {
		$performance = [
			'execution_time_ms' => round(((microtime(true) - $startTime) * 1000.0), 2),
			'fast_path' => false,
			'federation' => $federated,
		];
		if ($federated === false) {
			$performance['error'] = 'Federation failed, returned local only';
		}

		$performance['cached_catalogs'] = $this->cachedLocalCatalogs !== null;
		$performance['cached_filters'] = !empty($this->cachedCatalogFilters);

		return $performance;
	}//end aggregationPerformance()

	/**
	 * The _performance block of a fast-path (non ultra-fast) listing.
	 *
	 * @param array                    $context The listing context (includeCatalogs, startTime (the request start, microtime), ...)
	 * @param array<string, int|float> $timings The measured phase timings
	 *
	 * @return array The performance block
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function fastPerformance(array $context, array $timings): array {
		return [
			'execution_time_ms' => round($this->elapsedMs(since: $context['startTime']), 2),
			'fast_path' => true,
			'ultra_fast_path' => false,
			'include_catalogs' => $context['includeCatalogs'],
			'cached_catalogs' => $this->cachedLocalCatalogs !== null,
			'timings' => $timings,
		];
	}//end fastPerformance()

	/**
	 * The fast-path listing of a request that needs the catalogs or the directory/catalog facets.
	 *
	 * @param array $queryParams The request query parameters
	 * @param array $context     The listing context (includeCatalogs, startTime (the request start, microtime), ...)
	 *
	 * @return array The listing page with its _performance block
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function enrichedFastListing(array $queryParams, array $context): array {
		$timings = ['setup' => $this->elapsedMs(since: $context['startTime']), 'query' => 0, 'processing' => 0];
		$queryStart = microtime(true);
		$localData = $this->fetchLocalPublicationData(queryParams: $queryParams);
		$timings['query'] = $this->elapsedMs(since: $queryStart);

		$responseData = $this->buildFastListing(localData: $localData, queryParams: $queryParams, context: $context);

		$timings['processing'] = $this->elapsedMs(since: microtime(true));
		$responseData['_performance'] = $this->fastPerformance(context: $context, timings: $timings);

		return $responseData;
	}//end enrichedFastListing()

	/**
	 * Get local publications without federation overhead.
	 *
	 * Used when aggregation is off or no federated directory is available, and the
	 * request needs catalog information or the virtual facets. Without either it
	 * hands over to the ultra-fast path.
	 *
	 * @param array $queryParams The paginated request query.
	 * @param array $context Listing switches, request params and base URL.
	 *
	 * @return array Response data containing publications, pagination info, and optionally facets
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function getLocalPublicationsFast(array $queryParams, array $context): array {
		$context['startTime'] = microtime(true);
		$enrich = ($context['includeCatalogs'] === true || $context['reqDirFacets'] === true || $context['reqCatFacets'] === true);
		if ($enrich === false) {
			return $this->getLocalPublicationsUltraFast(
				queryParams: $queryParams,
				requestParams: $context['requestParams'],
				baseUrl: $context['baseUrl'],
				startTime: $context['startTime']
			);
		}

		return $this->enrichedFastListing(queryParams: $queryParams, context: $context);
	}//end getLocalPublicationsFast()

	/**
	 * The fast-path listing envelope of a local index response.
	 *
	 * @param array $localData The decoded local index response.
	 * @param array $queryParams The paginated request query.
	 * @param array $context Listing switches, request params and base URL.
	 *
	 * @return array
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function buildFastListing(array $localData, array $queryParams, array $context): array {
		$pageContext = $this->readPagination(queryParams: $queryParams) + $context;
		$rows = ($localData['results'] ?? []);
		$results = $this->tagLocalResults(results: $rows, markDirectory: $context['reqDirFacets'], withCatalogs: $context['includeCatalogs']);
		$total = ($localData['total'] ?? 0);
		$responseData = $this->buildListingPage(results: $results, total: $total, offset: $pageContext['offset'], context: $pageContext);
		$responseData = array_merge($responseData, $this->listingFacets(facets: $this->unwrapFacetsOf(data: $localData), context: $context));
		if (isset($localData['facetable']) === true) {
			$responseData['facetable'] = $localData['facetable'];
		}

		return $responseData;
	}//end buildFastListing()

	/**
	 * Milliseconds elapsed since a microtime(true) timestamp.
	 *
	 * @param float $since The start timestamp.
	 *
	 * @return float
	 *
	 * @spec exclude Timing helper for the `_performance` blocks; carries no behaviour of its own.
	 */
	private function elapsedMs(float $since): float {
		return ((microtime(true) - $since) * 1000.0);
	}//end elapsedMs()

	/**
	 * Get local publications with ultra-fast path (minimal overhead)
	 *
	 * This method bypasses ALL middleware overhead and calls ObjectService directly.
	 * Use when no catalog info, facets, or additional processing is needed.
	 *
	 * @param array $queryParams Query parameters
	 * @param array $requestParams Original request parameters for pagination links
	 * @param string $baseUrl Base URL for building pagination links
	 * @param float $startTime Start time for performance monitoring
	 *
	 * @return array Minimal response with publications and pagination
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function getLocalPublicationsUltraFast(array $queryParams, array $requestParams, string $baseUrl, float $startTime): array {
		$timings = ['setup' => 0, 'objectservice' => 0, 'response' => 0];
		$setupStart = microtime(true);
		$pageContext = $this->readPagination(queryParams: $queryParams) + ['requestParams' => $requestParams, 'baseUrl' => $baseUrl];

		$timings['setup'] = $this->elapsedMs(since: $setupStart);
		$contextStart = microtime(true);
		$catalogContext = $this->scopedUltraFastCatalogContext();
		if ($catalogContext === null) {
			return $this->emptyListingPage(pagination: $pageContext);
		}

		$timings['catalog_context'] = $this->elapsedMs(since: $contextStart);
		$request = ['queryParams' => $queryParams, 'catalogContext' => $catalogContext, 'pageContext' => $pageContext, 'startTime' => $startTime];

		return $this->ultraFastAnswer(request: $request, timings: $timings);
	}//end getLocalPublicationsUltraFast()

	/**
	 * The catalog register/schema union for the ultra-fast path, or null when either is empty.
	 *
	 * FAIL CLOSED on an empty schema or register scope (WOO-581): an empty
	 * `@self.schema` must never be read as "no schema filter", nor an empty
	 * register list as "every register".
	 *
	 * @return array{registers: array, schemas: array}|null The context; null when the scope is unconfigured or empty.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function scopedUltraFastCatalogContext(): ?array {
		// FAIL CLOSED on an unconfigured catalog scope, as getCatalogFilters() does: this
		// path bypasses the full search, so it has to carry the same refusal.
		if ($this->resolveCatalogScope() === null) {
			return null;
		}

		$catalogContext = $this->readUltraFastCatalogContext();
		if (empty($catalogContext['schemas']) === true || empty($catalogContext['registers']) === true) {
			return null;
		}

		return $catalogContext;
	}//end scopedUltraFastCatalogContext()

	/**
	 * Search the ultra-fast path, shape the response and attach its timings.
	 *
	 * @param array<string, mixed>     $request The queryParams, catalogContext, pageContext and startTime.
	 * @param array<string, int|float> $timings The timings measured so far.
	 *
	 * @return array The listing response with its _performance block.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function ultraFastAnswer(array $request, array $timings): array {
		$queryParams = $request['queryParams'];
		$searchStart = microtime(true);
		$result = $this->searchUltraFast(queryParams: $queryParams, catalogContext: $request['catalogContext']);
		$timings['objectservice'] = $this->elapsedMs(since: $searchStart);

		$responseStart = microtime(true);
		$responseData = $this->buildUltraFastResponse(result: $result, queryParams: $queryParams, pageContext: $request['pageContext']);
		$timings['response'] = $this->elapsedMs(since: $responseStart);

		$responseData['_performance'] = $this->ultraFastPerformance(queryParams: $queryParams, startTime: $request['startTime'], timings: $timings);

		return $responseData;
	}//end ultraFastAnswer()

	/**
	 * The empty first-page answer of a listing that refuses to search.
	 *
	 * @param array $pagination The limit, page and offset of the request.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function emptyListingPage(array $pagination): array {
		return [
			'results' => [],
			'total' => 0,
			'limit' => $pagination['limit'],
			'offset' => $pagination['offset'],
			'page' => $pagination['page'],
			'pages' => 1,
		];
	}//end emptyListingPage()

	/**
	 * The catalog register/schema union for the ultra-fast path, failing closed on a lookup error.
	 *
	 * A failing catalog lookup must not fall back to the configured catalog
	 * register/schema (WOO-581): that would search the catalog schema itself.
	 *
	 * @return array{registers: array, schemas: array}
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function readUltraFastCatalogContext(): array {
		try {
			return $this->getCatalogFilters();
		} catch (\Exception $e) {
			$this->availableRegisters = [];
			$this->availableSchemas = [];

			return [
				'registers' => [],
				'schemas' => [],
			];
		}
	}//end readUltraFastCatalogContext()

	/**
	 * Search the catalog union directly on ObjectService, bypassing searchPublications().
	 *
	 * @param array $queryParams The request query.
	 * @param array $catalogContext The guarded catalog register/schema union.
	 *
	 * @return array The ObjectService result.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function searchUltraFast(array $queryParams, array $catalogContext): array {
		return $this->searchObjectsWithinScope(
			objectService: $this->getObjectService(),
			query: $this->buildUltraFastQuery(queryParams: $queryParams),
			registers: $catalogContext['registers'],
			schemas: $catalogContext['schemas']
		);
	}//end searchUltraFast()

	/**
	 * The ObjectService query of the ultra-fast path.
	 *
	 * The scope is the guarded catalog union, never the caller's (WOO-581): OR's facet
	 * path reads `@self.schemas ?? _schemas` first, so caller keys are stripped.
	 *
	 * @param array $queryParams The request query.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::strip() is a pure function over the query (WOO-581)
	 */
	private function buildUltraFastQuery(array $queryParams): array {
		$searchQuery = CallerScope::strip(query: $queryParams);
		$searchQuery['_includeDeleted'] = false;
		unset($searchQuery['id'], $searchQuery['_route']);

		return $searchQuery;
	}//end buildUltraFastQuery()

	/**
	 * Read the ultra-fast switches: skip result filtering, and the requested virtual facets.
	 *
	 * @param array $queryParams The request query.
	 *
	 * @return array{skipFiltering: bool, reqDirFacets: bool, reqCatFacets: bool}
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function readUltraFastSwitches(array $queryParams): array {
		return [
			'skipFiltering' => isset($queryParams['_skip_filtering']) && $queryParams['_skip_filtering'] !== 'false',
			'reqDirFacets' => isset($queryParams['_facets']['@self']['directory']),
			'reqCatFacets' => isset($queryParams['_facets']['@self']['catalogs']),
		];
	}//end readUltraFastSwitches()

	/**
	 * Build the ultra-fast listing envelope from an ObjectService result.
	 *
	 * @param array $result The ObjectService result.
	 * @param array $queryParams The request query.
	 * @param array $pageContext Pagination, request params and base URL.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function buildUltraFastResponse(array $result, array $queryParams, array $pageContext): array {
		$switches = $this->readUltraFastSwitches(queryParams: $queryParams);

		$results = ($result['results'] ?? []);
		if ($switches['skipFiltering'] === false) {
			$results = $this->filterUnwantedProperties(objects: $results);
		}

		$responseData = $this->buildListingPage(results: $results, total: ($result['total'] ?? 0), offset: $pageContext['offset'], context: $pageContext);
		if (isset($result['facets']) === true) {
			$responseData = array_merge($responseData, $this->listingFacets(facets: $this->unwrapFacets(facets: $result['facets']), context: $switches));
		}

		if (isset($result['facetable']) === true) {
			$responseData['facetable'] = $result['facetable'];
		}

		return $responseData;
	}//end buildUltraFastResponse()

	/**
	 * The `_performance` block of the ultra-fast path.
	 *
	 * @param array $queryParams The request query.
	 * @param float $startTime The request start time.
	 * @param array $timings The measured phase timings.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function ultraFastPerformance(array $queryParams, float $startTime, array $timings): array {
		$switches = $this->readUltraFastSwitches(queryParams: $queryParams);

		return [
			'execution_time_ms' => round($this->elapsedMs(since: $startTime), 2),
			'fast_path' => true,
			'ultra_fast_path' => true,
			'include_catalogs' => false,
			'cached_catalogs' => false,
			'bypassed_middleware' => true,
			'skipped_filtering' => $switches['skipFiltering'],
			'processed_virtual_facets' => $switches['reqDirFacets'] || $switches['reqCatFacets'],
			'cached_catalog_filters' => isset($this->cachedCatalogFilters['all']),
			'timings' => $timings,
		];
	}//end ultraFastPerformance()

	/**
	 * The `@self.` extensions the request asks for, deduplicated and capped at five (#732).
	 *
	 * @param array<string, mixed> $requestParams The request parameters.
	 *
	 * @return array<int, string> The extensions to render.
	 */
	private function boundedExtend(array $requestParams): array {
		$extend = ($requestParams['extend'] ?? $requestParams['_extend'] ?? []);
		// Normalize to array.
		if (is_array($extend) === false) {
			$extend = [$extend];
		}

		// Filter only values that start with '@self.' and cap breadth (#732).
		$filtered = array_filter(
			$extend,
			static fn ($val) => is_string($val) === true && str_starts_with($val, '@self.') === true
		);
		// Deduplicate before capping so duplicate entries cannot inflate the cap.
		$extend = array_values(array_unique($filtered));
		if (count($extend) > 5) {
			$extend = array_slice($extend, 0, 5);
		}

		return $extend;
	}//end boundedExtend()

	/**
	 * The shared files of a publication in the officer's order, cut to the requested page.
	 *
	 * @param object                           $fileService The file service.
	 * @param array{id: string, object: mixed} $publication The publication id and the publication.
	 *
	 * @return array The formatted page of files.
	 */
	private function attachmentPage(object $fileService, array $publication): array {
		['id' => $id, 'object' => $object] = $publication;
			// Get the raw files from the file service.
			$files = $fileService->getFiles(object: $id, sharedFilesOnly: true);

			// The officer's order first, then the rest by upload time (REQ-PDP-001),
			// before paging so every page continues the same sequence.
			$files = AttachmentOrder::sort(files: $files, order: AttachmentOrder::storedOrder(publication: $object));

			// Format the files with pagination using request parameters.
			$formattedFiles = $fileService->formatFiles($files, $this->request->getParams());

		return $formattedFiles;
	}//end attachmentPage()

	/**
	 * The info of every local catalog the query finds that has an id.
	 *
	 * @param array $query The catalog search query.
	 *
	 * @return array The catalog infos.
	 */
	private function localCatalogInfos(array $query): array {
		$catalogArray = [];
		foreach ($this->getObjectService()->searchObjects($query) as $catalog) {
			$catalogInfo = $this->localCatalogInfo(catalog: $catalog);
			if (empty($catalogInfo['id']) === false) {
				$catalogArray[] = $catalogInfo;
			}
		}

		return $catalogArray;
	}//end localCatalogInfos()

	/**
	 * Get local catalog information for adding to publication @self.catalogs property.
	 *
	 * This method retrieves all local catalogs that are available in the current instance.
	 * It returns an array of catalog objects with their basic information.
	 *
	 * PERFORMANCE OPTIMIZATION: Results are cached to avoid repeated database queries
	 * that were adding ~200ms overhead per call. Cache is invalidated on object destruction.
	 *
	 * @return array Array of catalog objects with id, title, summary, description, etc.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function getLocalCatalogs(): array {
		if ($this->cachedLocalCatalogs !== null) {
			return $this->cachedLocalCatalogs;
		}

		try {
			$query = $this->localCatalogQuery();
			if ($query === null) {
				return [];
			}

			return $this->cachedLocalCatalogs = $this->localCatalogInfos(query: $query);
		} catch (\Exception $e) {
			// If we can't get catalog information, return empty array and cache it.
			$this->cachedLocalCatalogs = [];
			return [];
		}//end try

	}//end getLocalCatalogs()

	/**
	 * The search query for this instance's catalogs.
	 *
	 * @return array|null The query, or null when the catalog schema or register is not configured.
	 */
	private function localCatalogQuery(): ?array {
		$catalogSchema = $this->config->getValueString($this->appName, 'catalog_schema', '');
		$catalogRegister = $this->config->getValueString($this->appName, 'catalog_register', '');
		if (empty($catalogSchema) === true || empty($catalogRegister) === true) {
			return null;
		}

		return [
			'@self' => [
				'schema' => $catalogSchema,
				'register' => $catalogRegister,
			],
		];
	}//end localCatalogQuery()

	/**
	 * The public summary of one local catalog.
	 *
	 * `slug` is authoritative for URL routing on both sides of the federation
	 * (see FederationSearch.onResultClick: `#/publications/<slug>/<id>`); a peer
	 * without it falls back to the app root instead of the publication (WOO-522).
	 *
	 * @param mixed $catalog The catalog entity or its data.
	 *
	 * @return array The catalog's id, slug, title, summary, description, organization and listed flag.
	 */
	private function localCatalogInfo(mixed $catalog): array {
		$catalogData = $catalog;
		if ($catalog instanceof \OCP\AppFramework\Db\Entity) {
			$catalogData = $catalog->jsonSerialize();
		}

		return [
			'id' => ($catalogData['id'] ?? ''),
			'slug' => ($catalogData['slug'] ?? $catalogData['@self']['slug'] ?? ''),
			'title' => ($catalogData['title'] ?? 'Local Catalog'),
			'summary' => ($catalogData['summary'] ?? 'Local catalog instance'),
			'description' => $catalogData['description'] ?? null,
			'organization' => $catalogData['organization'] ?? null,
			'listed' => $catalogData['listed'] ?? false,
		];
	}//end localCatalogInfo()

	/**
	 * Simple merge function for facets data from multiple sources.
	 *
	 * @param array $localFacets Facets from local source
	 * @param array $federatedFacets Facets from federated sources
	 *
	 * @return array Merged facets data
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function mergeFacetsData(array $localFacets, array $federatedFacets): array {
		// For now, just return local facets as they're more reliable
		// In the future, we could implement more sophisticated merging.
		if (empty($localFacets) === false) {
			return $localFacets;
		}

		return $federatedFacets;
	}//end mergeFacetsData()

	/**
	 * Simple merge function for facetable metadata from multiple sources.
	 *
	 * @param array $localFacetable Facetable metadata from local source
	 * @param array $federatedFacetable Facetable metadata from federated sources
	 *
	 * @return array Merged facetable metadata
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function mergeFacetableData(array $localFacetable, array $federatedFacetable): array {
		// Start with local facetable as base; fall back to federated.
		$mergedFacetable = $federatedFacetable;
		if (empty($localFacetable) === false) {
			$mergedFacetable = $localFacetable;
		}

		// Ensure @self section exists.
		if (isset($mergedFacetable['@self']) === false) {
			$mergedFacetable['@self'] = [];
		}

		// Add directory facet for filtering by catalog source
		// This will be populated dynamically based on available directories.
		$mergedFacetable['@self']['directory'] = self::DIRECTORY_FACET;

		// Add catalogs facet for filtering by catalog
		// This will be populated dynamically based on available catalogs.
		$mergedFacetable['@self']['catalogs'] = self::CATALOGS_FACET;

		return $mergedFacetable;
	}//end mergeFacetableData()

	/**
	 * Apply ordering to the cumulated dataset from multiple sources.
	 *
	 * Each source may have its own ordering, so the combined dataset is
	 * re-sorted by the `_order[field]=direction` parameters.
	 *
	 * @param array $results     The merged and deduplicated results to order
	 * @param array $queryParams The query parameters containing ordering instructions
	 *
	 * @return array The ordered results
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function applyCumulativeOrdering(array $results, array $queryParams): array {
		return (new CumulativeOrdering())->order(results: $results, queryParams: $queryParams);
	}//end applyCumulativeOrdering()

	/**
	 * Get a single publication with optional federation support
	 *
	 * This method searches for a publication in the local catalog first,
	 * and optionally in federated catalogs if _aggregate parameter is not
	 * set to false and the publication is not found locally.
	 *
	 * @param string $id The ID of the publication to retrieve
	 * @param array $queryParams Query parameters including aggregation settings
	 *
	 * @return array Response data containing the publication or error information
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function getFederatedPublication(string $id, array $queryParams = []): array {
		$localResponse = $this->show(id: $id);
		$localData = json_decode($localResponse->render(), true);

		$shouldAggregate = self::aggregates(queryParams: $queryParams);

		if ($localResponse->getStatus() === 200 && empty($localData) === false) {
			return $this->foundLocally(publication: $localData, shouldAggregate: $shouldAggregate);
		}

		if ($shouldAggregate === false) {
			return self::PUBLICATION_NOT_FOUND;
		}

		return $this->fetchFederatedPublication(id: $id, queryParams: $queryParams);
	}//end getFederatedPublication()

	/**
	 * Whether the request lets the lookup go on to the federated catalogs; `_aggregate` of `false` or `0` stops it.
	 *
	 * @param array $queryParams The request query parameters.
	 *
	 * @return bool True when aggregation is on.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private static function aggregates(array $queryParams): bool {
		$aggregate = ($queryParams['_aggregate'] ?? 'true');

		return $aggregate !== 'false' && $aggregate !== '0';
	}//end aggregates()

	/**
	 * The answer for a publication found locally, with its catalogs added when aggregating.
	 *
	 * @param array $publication     The local publication.
	 * @param bool  $shouldAggregate Whether the local catalogs are added.
	 *
	 * @return array The success answer.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function foundLocally(array $publication, bool $shouldAggregate): array {
		if ($shouldAggregate === true) {
			$publication = $this->withLocalCatalogs(publication: $publication);
		}

		return [
			'success' => true,
			'data' => $publication,
			'status' => 200,
		];
	}//end foundLocally()

	/**
	 * The attachments of a publication, local first and otherwise read from the
	 * instance that holds it.
	 *
	 * A local publication answers with its own attachments, exactly as
	 * attachments() does. When it is not held here and `_aggregate` is not
	 * false, the instance that holds it is asked through
	 * DirectoryService::getRemoteAttachments(); each attachment keeps that
	 * instance's download URL. With `_aggregate=false` (a peer asking us) the
	 * local answer stands, so a lookup never fans out twice.
	 *
	 * @param string $id The ID of the publication
	 * @param array $queryParams Query parameters including aggregation settings
	 *
	 * @return JSONResponse The attachments, or a 404 when no reachable source holds the publication
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function getFederatedAttachments(string $id, array $queryParams = []): JSONResponse {
		$local = $this->attachments(id: $id);
		if ($local->getStatus() !== 404) {
			return $local;
		}

		$aggregate = ($queryParams['_aggregate'] ?? 'true');
		if ($aggregate === 'false' || $aggregate === '0') {
			return $local;
		}

		return $this->remoteAttachmentsResponse(id: $id, queryParams: $queryParams);
	}//end getFederatedAttachments()

	/**
	 * The attachments of a publication a peer holds, as one page with the
	 * peer that answered; 404 when no reachable peer holds it.
	 *
	 * @param string $id          The publication id.
	 * @param array  $queryParams The request's query parameters.
	 *
	 * @return JSONResponse The attachments, or 404.
	 */
	private function remoteAttachmentsResponse(string $id, array $queryParams): JSONResponse {
		try {
			$remote = $this->directoryService->getRemoteAttachments($id, $this->federationRequestConfig(queryParams: $queryParams));
		} catch (\Exception $e) {
			$remote = null;
		}

		if ($remote === null) {
			return new JSONResponse(['error' => 'Not Found: no reachable source holds this publication'], 404);
		}

		$results = $remote['results'];
		return new JSONResponse(['results' => $results, 'total' => count($results), 'page' => 1, 'pages' => 1, 'sources' => $remote['source']]);
	}//end remoteAttachmentsResponse()

	/**
	 * Add this instance's catalogs to the `@self.catalogs` of a local publication.
	 *
	 * @param array $publication The local publication.
	 *
	 * @return array The publication, with its catalogs when it has an `@self` and any catalog exists.
	 *
	 * @todo This adds ~200ms overhead - consider making optional via query parameter.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function withLocalCatalogs(array $publication): array {
		if (isset($publication['@self']) === false || is_array($publication['@self']) === false) {
			return $publication;
		}

		$localCatalogs = $this->getLocalCatalogs();
		if (empty($localCatalogs) === false) {
			$publication['@self']['catalogs'] = $localCatalogs;
		}

		return $publication;
	}//end withLocalCatalogs()

	/**
	 * Look a publication up in the federated catalogs.
	 *
	 * A failing lookup reads as not found.
	 *
	 * @param string $id The ID of the publication.
	 * @param array $queryParams The caller's query parameters.
	 *
	 * @return array The peer's publication with its sources, marked `federated`, or the not-found result.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function fetchFederatedPublication(string $id, array $queryParams): array {
		try {
			$federatedResult = $this->directoryService->getPublication($id, $this->federationRequestConfig(queryParams: $queryParams));
		} catch (\Exception $e) {
			return self::PUBLICATION_NOT_FOUND;
		}

		if (empty($federatedResult) === true || isset($federatedResult['result']) === false) {
			return self::PUBLICATION_NOT_FOUND;
		}

		$responseData = $federatedResult['result'];
		$responseData['sources'] = ($federatedResult['source'] ?? []);

		// `federated` marks a peer's publication: it is not this instance's to describe.
		return ['success' => true, 'data' => $responseData, 'status' => 200, 'federated' => true];
	}//end fetchFederatedPublication()

	/**
	 * The request config for a federated lookup.
	 *
	 * `timeout` (at most 120 s) and `connect_timeout` (at most 30 s) are taken from
	 * the query when positive and in bounds; the query itself is passed through for
	 * DirectoryService to read `_aggregate` and `_extend` from.
	 *
	 * @param array $queryParams The caller's query parameters.
	 *
	 * @return array The Guzzle config.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function federationRequestConfig(array $queryParams): array {
		$guzzleConfig = [];
		foreach (['timeout' => 120, 'connect_timeout' => 30] as $option => $maximum) {
			if (isset($queryParams[$option]) === true) {
				$seconds = (int)$queryParams[$option];
				if ($seconds > 0 && $seconds <= $maximum) {
					$guzzleConfig[$option] = $seconds;
				}
			}
		}

		$guzzleConfig['query_params'] = $queryParams;

		return $guzzleConfig;
	}//end federationRequestConfig()

	/**
	 * Get publications that use this publication with federation support
	 *
	 * This method returns all objects that reference (use) this
	 * publication. B -> A means that B (Another object) references
	 * A (This publication).
	 * When aggregation is enabled, it also searches federated
	 * catalogs.
	 *
	 * @param string $id The ID of the publication to retrieve uses for
	 * @param array $queryParams Query parameters including aggregation settings
	 *
	 * @return array Response data containing the referenced objects
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function getFederatedUsed(string $id, array $queryParams = []): array {
		$localData = json_decode($this->used(id: $id)->render(), true);
		if ($this->aggregationRequested(queryParams: $queryParams) === false) {
			return $this->successResult(data: $localData);
		}

		try {
			$federatedResults = $this->directoryService->getUsed($id, $this->federationRequestConfig(queryParams: $queryParams));
		} catch (\Exception $e) {
			// If federation fails, return local results.
			return $this->successResult(data: $localData);
		}

		$results = array_merge(($localData['results'] ?? []), ($federatedResults['results'] ?? []));
		$sources = array_merge(['local' => 'Local OpenCatalogi instance'], ($federatedResults['sources'] ?? []));

		return $this->successResult(data: ['results' => $results, 'sources' => $sources]);

	}//end getFederatedUsed()

	/**
	 * Whether the query asks for federated results: `_aggregate` is on unless it is `false` or `0`.
	 *
	 * @param array $queryParams The caller's query parameters.
	 *
	 * @return bool True when peers should be asked too.
	 */
	private function aggregationRequested(array $queryParams): bool {
		$aggregate = ($queryParams['_aggregate'] ?? 'true');
		return $aggregate !== 'false' && $aggregate !== '0';
	}//end aggregationRequested()

	/**
	 * The successful result shape of a federated lookup.
	 *
	 * @param mixed $data The response data.
	 *
	 * @return array The result with status 200.
	 */
	private function successResult(mixed $data): array {
		return [
			'success' => true,
			'data' => $data,
			'status' => 200,
		];
	}//end successResult()

	/**
	 * Get publications that this publication uses with federation support
	 *
	 * This method returns all objects that this publication
	 * uses/references. A -> B means that A (This publication)
	 * references B (Another object).
	 * When aggregation is enabled, it also searches federated
	 * catalogs.
	 *
	 * @param string $id The ID of the publication to retrieve relations for
	 * @param array $queryParams Query parameters including aggregation settings
	 *
	 * @return array Response data containing the related objects
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The query parameters stay in the signature, as in getFederatedUsed().
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function getFederatedUses(string $id, array $queryParams = []): array {
		// The local results, with or without `_aggregate`: for 'uses' there is no
		// DirectoryService method yet (getUsed() is the model if one is needed),
		// so an aggregated request answers exactly what a local one does.
		$localData = json_decode($this->uses(id: $id)->render(), true);

		return ['success' => true, 'data' => $localData, 'status' => 200];

	}//end getFederatedUses()
}//end class
