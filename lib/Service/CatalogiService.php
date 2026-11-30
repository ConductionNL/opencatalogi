<?php

/**
 * Service for handling catalog-related operations.
 *
 * Provides functionality for retrieving, saving, updating, and deleting catalogs,
 * as well as managing catalog-related data, filters, and caching.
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
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 */

namespace OCA\OpenCatalogi\Service;

use Exception;
use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Common\Exception\NotFoundException;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Service for handling catalog-related operations.
 *
 * Provides functionality for retrieving, saving, updating, and deleting catalogs,
 * as well as managing catalog-related data, filters, and caching.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
 */
class CatalogiService implements CatalogiServiceInterface {

	/**
	 * Properties stripped from the `@self` envelope for anonymous (logged-out)
	 * callers on public read endpoints.
	 *
	 * Single source of truth for the anonymous strip list (authenticated-read-parity,
	 * CAT-AUTH-001): OpenRegister RBAC (`_rbac: true`) already decides WHICH objects
	 * a caller may read; this list only governs envelope metadata richness for
	 * callers with no authenticated Nextcloud session. Authenticated callers OR RBAC
	 * already lets read the object receive every one of these properties unmodified.
	 * Referenced by {@see PublicationService::filterUnwantedProperties()} so the
	 * anonymous envelope cannot fork between the catalogs and publications endpoints.
	 *
	 * @var array<int, string>
	 */
	public const UNWANTED_SELF_PROPERTIES = [
		'schemaVersion',
		'relations',
		'locked',
		'owner',
		'folder',
		'application',
		'validation',
		'retention',
		'size',
		'deleted',
	];

	/**
	 * Request config keys index() copies into the search query, with the query key each one becomes.
	 */
	private const INDEX_PAGING_PARAMETERS = [
		'limit' => '_limit',
		'offset' => '_offset',
		'page' => '_page',
		'queries' => '_queries',
		'order' => '_order',
	];

	/**
	 * The cached object service instance.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

	/**
	 * The name of the app.
	 *
	 * @var string $appName The name of the app
	 */
	private string $appName;

	/**
	 * List of available registers from catalogs.
	 *
	 * @var array<string> List of available registers from catalogs
	 */
	private array $availableRegisters = [];

	/**
	 * List of available schemas from catalogs.
	 *
	 * @var array<string> List of available schemas from catalogs
	 */
	private array $availableSchemas = [];

	/**
	 * Whether the last getCatalogFilters() search found a catalogue; null when no scope is configured.
	 *
	 * @var boolean|null
	 */
	private ?bool $catalogFound = null;

	/**
	 * Cache instance for storing catalog data.
	 *
	 * @var ICache Cache instance for storing catalog data
	 */
	private ICache $cache;

	/**
	 * Constructor for CatalogiService.
	 *
	 * @param IAppConfig $config App configuration interface
	 * @param IRequest $request Request interface
	 * @param ContainerInterface $container Server container for dependency injection
	 * @param IAppManager $appManager App manager for checking installed apps
	 * @param ICacheFactory $cacheFactory Cache factory for creating cache instances
	 * @param LoggerInterface $logger Logger for logging errors and debug information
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
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		private readonly ?IUserSession $userSession = null,
	) {
		$this->appName = 'opencatalogi';
		$this->cache = $cacheFactory->createDistributed('opencatalogi_catalogs');

	}//end __construct()

	/**
	 * Attempts to retrieve the OpenRegister service from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The OpenRegister service if available, null otherwise.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       service from the container; pure framework plumbing, no domain behavior.
	 */
	public function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			$this->objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');

			return $this->objectService;
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getObjectService()

	/**
	 * Attempts to retrieve the OpenRegister FileService from the container.
	 *
	 * @return \OCA\OpenRegister\Service\FileService|null The OpenRegister service if available, null otherwise.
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
	 * Attempts to retrieve the SchemaMapper from the Container
	 *
	 * @return \OCA\OpenRegister\Db\SchemaMapper|null
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       SchemaMapper from the container; pure framework plumbing, no domain behavior.
	 */
	public function getSchemaMapper(): ?\OCA\OpenRegister\Db\SchemaMapper {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			$schemaMapper = $this->container->get('OCA\OpenRegister\Db\SchemaMapper');

			return $schemaMapper;
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getSchemaMapper()

	/**
	 * Attempts to retrieve the RegisterMapper from the Container
	 *
	 * @return \OCA\OpenRegister\Db\RegisterMapper|null
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       RegisterMapper from the container; pure framework plumbing, no domain behavior.
	 */
	public function getRegisterMapper(): ?\OCA\OpenRegister\Db\RegisterMapper {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			$registerMapper = $this->container->get('OCA\OpenRegister\Db\RegisterMapper');

			return $registerMapper;
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getRegisterMapper()

	/**
	 * Compute rewritten register and schema arrays for a catalog object.
	 *
	 * Resolves slug-or-id values in `registers` and `schemas` to integer ids. Returns
	 * only the keys that actually changed, so callers can pass the result straight
	 * into a pre-save hook's `setModifiedData(...)` without overwriting unrelated fields.
	 *
	 * @param array<string, mixed> $object The decoded catalog object payload.
	 *
	 * @return array<string, array<int|string>> Map containing only the changed keys
	 *                                          (`registers` and/or `schemas`). Empty
	 *                                          when nothing needs rewriting.
	 *
	 * @throws \RuntimeException When a slug cannot be resolved to a register/schema.
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function computeRewrittenRegistersAndSchemas(array $object): array {
		$modified = [];

		$registers = $this->rewrittenIds(
			values: ($object['registers'] ?? null),
			resolve: fn (mixed $register): mixed => $this->registerIdOf(register: $register)
		);
		if ($registers !== null) {
			$modified['registers'] = $registers;
		}

		$schemas = $this->rewrittenSchemaIds(object: $object, modified: $modified);
		if ($schemas !== null) {
			$modified['schemas'] = $schemas;
		}

		return $modified;
	}//end computeRewrittenRegistersAndSchemas()

	/**
	 * Resolve every value of a register or schema list, and report the list only when it changed.
	 *
	 * @param mixed $values The list from the catalogue payload, or anything else.
	 * @param callable $resolve Maps one value to its id; throws when it cannot.
	 *
	 * @return array<int|string, mixed>|null The rewritten list, or null when the
	 *                                       value is not a list or nothing changed.
	 */
	private function rewrittenIds(mixed $values, callable $resolve): ?array {
		if (is_array($values) === false) {
			return null;
		}

		$rewritten = array_map($resolve, $values);
		if ($rewritten === $values) {
			return null;
		}

		return $rewritten;
	}//end rewrittenIds()

	/**
	 * Rewrite the payload's schema list, scoped to the registers after their own rewrite.
	 *
	 * @param array<string, mixed> $object The catalogue payload.
	 * @param array<string, mixed> $modified The keys rewritten so far (`registers` when it changed).
	 *
	 * @return array<int|string, mixed>|null The rewritten schemas, or null when unchanged or absent.
	 */
	private function rewrittenSchemaIds(array $object, array $modified): ?array {
		if (isset($object['schemas']) === false || is_array($object['schemas']) === false) {
			return null;
		}

		$schemaLookup = $this->schemaLookupFor(registers: ($modified['registers'] ?? ($object['registers'] ?? [])));

		return $this->rewrittenIds(
			values: $object['schemas'],
			resolve: fn (mixed $schema): mixed => $this->schemaIdOf(schema: $schema, lookup: $schemaLookup)
		);
	}//end rewrittenSchemaIds()

	/**
	 * Resolve one register slug or id to its id.
	 *
	 * @param mixed $register A register id or slug.
	 *
	 * @return mixed The value itself when it is already an id, otherwise the register's id.
	 *
	 * @throws \RuntimeException When no register has that slug.
	 */
	private function registerIdOf(mixed $register): mixed {
		if ($this->isNumericId(value: $register) === true) {
			return $register;
		}

		try {
			return $this->getRegisterMapper()->find($register)->getId();
		} catch (NotFoundException $e) {
			throw new RuntimeException('Register ' . $register . ' not found.');
		}
	}//end registerIdOf()

	/**
	 * Resolve one schema slug or id to its id through the catalogue's schema lookup.
	 *
	 * @param mixed $schema A schema id or slug.
	 * @param callable $lookup Slug to schema id, null when not found (see schemaLookupFor()).
	 *
	 * @return mixed The value itself when it is already an id, otherwise the schema's id.
	 *
	 * @throws \RuntimeException When the lookup finds no schema for the slug.
	 */
	private function schemaIdOf(mixed $schema, callable $lookup): mixed {
		if ($this->isNumericId(value: $schema) === true) {
			return $schema;
		}

		$schemaId = $lookup((string)$schema);
		if ($schemaId === null) {
			throw new RuntimeException('Schema ' . $schema . ' not found.');
		}

		return $schemaId;
	}//end schemaIdOf()

	/**
	 * Build the schema slug lookup for one catalogue.
	 *
	 * When the catalogue names at least one register by id, a schema slug only
	 * resolves to a schema one of those registers lists. A bare slug such as
	 * `module` can name a schema of another app, and the catalogue would then
	 * publish that app's objects. A catalogue without a register keeps the old
	 * global lookup, because there is nothing to scope it to.
	 *
	 * @param array<int, mixed> $registers The catalogue's registers, after rewriting.
	 *
	 * @return callable(string): (int|null) Slug to schema id, null when not found.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function schemaLookupFor(array $registers): callable {
		$registerIds = $this->numericRegisterIds(registers: $registers);
		if ($registerIds === []) {
			return $this->globalSchemaId(...);
		}

		$slugMap = null;
		return function (string $slug) use (&$slugMap, $registerIds): ?int {
			$slugMap ??= $this->scopedSchemaSlugMap(registerIds: $registerIds);
			return ($slugMap[strtolower($slug)] ?? null);
		};
	}//end schemaLookupFor()

	/**
	 * The registers of a catalogue that are given by id, as integers.
	 *
	 * @param array<int, mixed> $registers The catalogue's registers, after rewriting.
	 *
	 * @return array<int, int> The register ids, in list order.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function numericRegisterIds(array $registers): array {
		$registerIds = [];
		foreach ($registers as $register) {
			if ($this->isNumericId(value: $register) === true) {
				$registerIds[] = (int)$register;
			}
		}

		return $registerIds;
	}//end numericRegisterIds()

	/**
	 * The id of the schema with this slug anywhere, for a catalogue without registers.
	 *
	 * @param string $slug The schema slug.
	 *
	 * @return int|null The schema id, or null when no schema has the slug.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function globalSchemaId(string $slug): ?int {
		try {
			return $this->getSchemaMapper()->find($slug)->getId();
		} catch (\Exception) {
			return null;
		}
	}//end globalSchemaId()

	/**
	 * Schema id by lower-cased slug, for the schemas the given registers list.
	 *
	 * @param array<int, int> $registerIds The catalogue's register ids.
	 *
	 * @return array<string, int> The slug map.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function scopedSchemaSlugMap(array $registerIds): array {
		$registerMapper = $this->getRegisterMapper();
		$schemaMapper = $this->getSchemaMapper();
		return (new CatalogScopeSlugResolver())->schemaSlugMap(
			registerIds: $registerIds,
			schemaIdsOfRegister: static fn (int $registerId): array => $registerMapper->find($registerId, _rbac: false, _multitenancy: false)->getSchemas(),
			schemaSlugOf: static fn (int $schemaId): ?string => $schemaMapper->find($schemaId, _rbac: false, _multitenancy: false)->getSlug()
		);
	}//end scopedSchemaSlugMap()

	/**
	 * Determine whether a value is already a numeric integer ID (not a slug).
	 *
	 * Used inside computeRewrittenRegistersAndSchemas() to short-circuit
	 * mapper lookups when the value is already a resolved integer ID.
	 *
	 * @param mixed $value The register or schema value to test.
	 *
	 * @return bool True when the value consists entirely of digits.
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function isNumericId($value): bool {
		return preg_match("/^\d+$/", (string)$value) === 1;
	}//end isNumericId()

	/**
	 * Rewrite slugs and uuids in register and schema fields of a Catalog to actual ids.
	 *
	 * @param ObjectEntity $objectEntity The catalog object to rewrite.
	 *
	 * @return bool Whether the object has been updated.
	 *
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 *
	 * @deprecated Calling this from a post-save event handler causes an infinite loop
	 *             because the inner `saveObject(...)` re-emits `ObjectUpdatedEvent`. Subscribe
	 *             to the pre-save events (`ObjectCreatingEvent` / `ObjectUpdatingEvent`) and use
	 *             {@see self::computeRewrittenRegistersAndSchemas()} together with
	 *             `$event->setModifiedData(...)` instead.
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function rewriteSchemasAndRegisters(ObjectEntity $objectEntity): bool {
		$object = $objectEntity->getObject() ?? [];
		$modified = $this->computeRewrittenRegistersAndSchemas(object: $object);

		if ($modified === []) {
			return false;
		}

		$objectEntity->setObject(array_merge($object, $modified));
		$this->getObjectService()->saveObject($objectEntity);

		return true;
	}//end rewriteSchemasAndRegisters()

	/**
	 * Get register and schema combinations from catalogs.
	 *
	 * This method retrieves all catalogs (or a specific one if ID is provided),
	 * extracts their registers and schemas, and stores them as general variables.
	 *
	 * @param string|integer|null $catalogId Optional ID of a specific catalog to filter by
	 *
	 * @return array<string, array<string>> Array containing available registers and schemas
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function getCatalogFilters(null|string|int $catalogId = null): array {
		$resolver = new CatalogScopeResolver(config: $this->config, logger: $this->logger);
		$scope = $resolver->configuredScope();
		$this->catalogFound = null;
		if ($scope === null) {
			return $this->storeCatalogFilters(registers: [], schemas: []);
		}

		// Get catalogs using searchObjects (handles deleted field correctly).
		$query = $resolver->searchQuery(scope: $scope, catalogId: $catalogId);
		$catalogs = $this->getObjectService()->searchObjects(query: $query, _rbac: false, _multitenancy: false);
		$this->catalogFound = (empty($catalogs) === false);

		// SCH-PFTS-CAT-002 (WOO-581): this scope serves `#[PublicPage]`
		// `/api/catalogi/{id}`, which searched it with `_rbac: true` unguarded, so an
		// anonymous caller read the full record of a schema without an
		// `authorization` block. Same anonymous-only rule as every other public
		// catalog reader; signed-in callers get the list back untouched.
		return $this->storeCatalogFilters(
			registers: $resolver->collectUnique(catalogs: $catalogs, property: 'registers'),
			schemas: $this->container->get(PublicationQueryService::class)
				->applySchemaScopeReadRuleGuard(schemaIds: $resolver->collectUnique(catalogs: $catalogs, property: 'schemas'))
		);

	}//end getCatalogFilters()

	/**
	 * Store the catalog scope as the available registers and schemas.
	 *
	 * @param array $registers The de-duplicated registers.
	 * @param array $schemas The de-duplicated schemas the caller may see.
	 *
	 * @return array{registers: array, schemas: array} The scope as lists.
	 */
	private function storeCatalogFilters(array $registers, array $schemas): array {
		$this->availableRegisters = $registers;
		$this->availableSchemas = $schemas;

		return [
			'registers' => array_values($this->availableRegisters),
			'schemas' => array_values($this->availableSchemas),
		];

	}//end storeCatalogFilters()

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
	 * Helper method to get configuration array from the current request.
	 *
	 * @return array Configuration array with limit, offset, page,
	 *               filters, sort, search, extend, fields, unset,
	 *               queries, ids (always null).
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function getConfig(): array {
		$params = $this->request->getParams();

		unset($params['id']);
		unset($params['_route']);

		return array_merge($this->pagingOptions(params: $params), $this->requestOptions(params: $params));
	}//end getConfig()

	/**
	 * The paging part of the request config: limit, offset and page.
	 *
	 * @param array<string, mixed> $params The request parameters.
	 *
	 * @return array{limit: int, offset: int|null, page: int|null} The paging options.
	 */
	private function pagingOptions(array $params): array {
		$limit = (int)($params['limit'] ?? $params['_limit'] ?? 20);
		$offset = $this->intParam(params: $params, name: 'offset');
		$page = $this->intParam(params: $params, name: 'page');

		// If we have a page but no offset, calculate the offset.
		if ($page !== null && $offset === null) {
			$offset = (($page - 1) * $limit);
		}

		return [
			'limit' => $limit,
			'offset' => $offset,
			'page' => $page,
		];
	}//end pagingOptions()

	/**
	 * The non-paging part of the request config: filters, sort, search and the field options.
	 *
	 * @param array<string, mixed> $params The request parameters, without `id` and `_route`.
	 *
	 * @return array<string, mixed> The options, in the order getConfig() returns them.
	 */
	private function requestOptions(array $params): array {
		return [
			'filters' => $params,
			'sort' => ($params['order'] ?? $params['_order'] ?? []),
			'search' => ($params['_search'] ?? null),
			'extend' => ($params['extend'] ?? $params['_extend'] ?? null),
			'fields' => ($params['fields'] ?? $params['_fields'] ?? null),
			'unset' => ($params['unset'] ?? $params['_unset'] ?? null),
			'queries' => $this->queriesParam(params: $params),
			'ids' => null,
		];
	}//end requestOptions()

	/**
	 * Read the `queries` request parameter, turning a single query text into a list.
	 *
	 * @param array<string, mixed> $params The request parameters.
	 *
	 * @return mixed The queries; an empty list when none are given.
	 */
	private function queriesParam(array $params): mixed {
		$queries = ($params['queries'] ?? $params['_queries'] ?? []);
		if (is_string($queries) === true) {
			return [$queries];
		}

		return $queries;
	}//end queriesParam()

	/**
	 * Read an integer request parameter under its plain name or its underscored alias.
	 *
	 * @param array<string, mixed> $params The request parameters.
	 * @param string $name The plain name, such as `offset`.
	 *
	 * @return int|null The value of the plain name when set, else of `_<name>`, else null.
	 */
	private function intParam(array $params, string $name): ?int {
		foreach ([$name, '_' . $name] as $key) {
			if (isset($params[$key]) === true) {
				return (int)$params[$key];
			}
		}

		return null;
	}//end intParam()

	/**
	 * The slug of the first catalogue whose `schemas` include this schema, read outside RBAC.
	 *
	 * @param string $schemaId The schema id.
	 *
	 * @return string|null The slug, or null when no catalogue lists the schema.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function getCatalogSlugForSchema(string $schemaId): ?string {
		if ($schemaId === '') {
			return null;
		}

		foreach ($this->allCatalogs() as $catalog) {
			if (is_object($catalog) === true && method_exists($catalog, 'jsonSerialize') === true) {
				$catalog = $catalog->jsonSerialize();
			}

			$schemas = [];
			if (is_array($catalog) === true && is_array($catalog['schemas'] ?? null) === true) {
				$schemas = array_map('strval', array_filter($catalog['schemas'], 'is_scalar'));
			}

			$slug = self::catalogSlugOf(catalog: $catalog);
			if ($slug !== null && in_array($schemaId, $schemas, true) === true) {
				return $slug;
			}
		}

		return null;
	}//end getCatalogSlugForSchema()

	/**
	 * The slugs of every catalogue in the configured catalogue register and schema.
	 *
	 * Read outside RBAC: the maintenance command that asks acts for the operator on
	 * every catalogue, not for a caller.
	 *
	 * @return array<int, string> The slugs, each once, in the order found; empty when unconfigured.
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	public function getCatalogSlugs(): array {
		$slugs = [];
		foreach ($this->allCatalogs() as $catalog) {
			$slug = self::catalogSlugOf(catalog: $catalog);
			if ($slug !== null) {
				$slugs[$slug] = $slug;
			}
		}

		return array_values($slugs);
	}//end getCatalogSlugs()

	/**
	 * Every catalogue in the configured register and schema; none when unconfigured.
	 *
	 * @return iterable<mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	private function allCatalogs(): iterable {
		$schema = $this->config->getValueString($this->appName, 'catalog_schema', '');
		$register = $this->config->getValueString($this->appName, 'catalog_register', '');
		$objectService = null;
		if ($schema !== '' && $register !== '') {
			$objectService = $this->getObjectService();
		}

		if ($objectService === null) {
			return [];
		}

		return $objectService->searchObjects(query: ['@self' => ['register' => $register, 'schema' => $schema]], _rbac: false, _multitenancy: false);
	}//end allCatalogs()

	/**
	 * A catalogue's slug, or null when it has none.
	 *
	 * @param mixed $catalog The catalogue object or array.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	private static function catalogSlugOf(mixed $catalog): ?string {
		if (is_object($catalog) === true && method_exists($catalog, 'jsonSerialize') === true) {
			$catalog = $catalog->jsonSerialize();
		}

		$slug = null;
		if (is_array($catalog) === true) {
			$slug = ($catalog['slug'] ?? null);
		}

		if (is_string($slug) === true && $slug !== '') {
			return $slug;
		}

		return null;
	}//end catalogSlugOf()

	/**
	 * Get a catalog by its slug from cache or database.
	 *
	 * The lookup runs with RBAC, so its result depends on the caller. Only the anonymous
	 * view is cached, because it is the same for every anonymous caller; a signed-in
	 * caller always queries the database.
	 *
	 * @param string $slug The slug of the catalog to retrieve
	 *
	 * @return array|null The catalog data as an array, or null if not found
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	public function getCatalogBySlug(string $slug): ?array {
		$cacheKey = $this->publicCatalogCacheKey(slug: $slug);
		$useCache = $this->isAnonymousCaller();
		$cachedCatalog = null;
		if ($useCache === true) {
			$cachedCatalog = $this->cache->get($cacheKey);
		}

		if ($cachedCatalog !== null) {
			$this->logger->debug('Catalog retrieved from cache', ['slug' => $slug]);
			return $cachedCatalog;
		}

		$this->logger->debug('Catalog not in cache, querying database', ['slug' => $slug]);

		try {
			$catalog = $this->queryCatalogBySlug(slug: $slug);
			if ($catalog !== null && $useCache === true) {
				$this->cache->set($cacheKey, $catalog, 3600);
				$this->logger->debug('Catalog stored in cache', ['slug' => $slug]);
			}

			return $catalog;
		} catch (Exception $e) {
			$this->logger->error(
				'Error retrieving catalog',
				[
					'slug' => $slug,
					'error' => $e->getMessage(),
				]
			);
			return null;
		}//end try

	}//end getCatalogBySlug()

	/**
	 * Query the catalog with this slug in the configured catalog register and schema,
	 * with RBAC, so an anonymous caller only finds a published catalog.
	 *
	 * @param string $slug The slug of the catalog
	 *
	 * @return array|null The catalog data, or null when the config is incomplete or no
	 *                    catalog matches (both logged)
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function queryCatalogBySlug(string $slug): ?array {
		// Get catalog schema and register from config.
		$schema = $this->config->getValueString($this->appName, 'catalog_schema', '');
		$register = $this->config->getValueString($this->appName, 'catalog_register', '');
		$context = [
			'slug' => $slug,
			'schema' => $schema,
			'register' => $register,
		];

		if (empty($schema) === true || empty($register) === true) {
			$this->logger->error('Catalog schema or register not found in config', $context);
			return null;
		}

		$query = [
			'_register' => $register,
			'_schema' => $schema,
			'slug' => $slug,
			'_limit' => 1,
		];

		$catalogs = $this->getObjectService()->searchObjects(query: $query, _rbac: true, _multitenancy: false);

		if (empty($catalogs) === true) {
			$this->logger->error('Catalog not found', $context);
			return null;
		}

		// RBAC already filtered unpublished catalogs for anonymous callers above
		// (catalog schema grants public read only when published <= $now).
		return $catalogs[0]->jsonSerialize();

	}//end queryCatalogBySlug()

	/**
	 * Invalidate the cache for a specific catalog.
	 *
	 * This method removes the catalog from cache, forcing the next request
	 * to fetch fresh data from the database.
	 *
	 * @param string $slug The slug of the catalog to invalidate
	 *
	 * @return void
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function invalidateCatalogCache(string $slug): void {
		$this->cache->remove($this->publicCatalogCacheKey(slug: $slug));
		$this->logger->debug('Catalog cache invalidated', ['slug' => $slug]);

	}//end invalidateCatalogCache()

	/**
	 * Cache key of the anonymous view of a catalog.
	 *
	 * @param string $slug The catalog slug.
	 *
	 * @return string The cache key.
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function publicCatalogCacheKey(string $slug): string {
		return 'catalog_public_slug_' . $slug;

	}//end publicCatalogCacheKey()

	/**
	 * Whether the current request has no signed-in user.
	 *
	 * @return bool True for an anonymous caller.
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function isAnonymousCaller(): bool {
		return $this->userSession === null || $this->userSession->getUser() === null;

	}//end isAnonymousCaller()

	/**
	 * Invalidate cache for a catalog by its ID.
	 *
	 * This method retrieves the catalog by ID to get its slug, then invalidates the cache.
	 *
	 * @param integer|string $catalogId The ID of the catalog
	 *
	 * @return void
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function invalidateCatalogCacheById(int|string $catalogId): void {
		try {
			$slug = $this->catalogSlugById(catalogId: $catalogId);
			if ($slug !== null) {
				$this->invalidateCatalogCache(slug: $slug);
			}
		} catch (Exception $e) {
			$this->logger->error(
				'Error invalidating catalog cache',
				[
					'catalogId' => $catalogId,
					'error' => $e->getMessage(),
				]
			);
		}//end try

	}//end invalidateCatalogCacheById()

	/**
	 * Warm up the cache for a specific catalog.
	 *
	 * This method pre-loads the catalog into cache to improve performance
	 * for subsequent requests.
	 *
	 * @param string $slug The slug of the catalog to warm up
	 *
	 * @return void
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function warmupCatalogCache(string $slug): void {
		// Force a fresh load from database and store in cache.
		$this->invalidateCatalogCache(slug: $slug);
		$this->getCatalogBySlug(slug: $slug);
		$this->logger->debug('Catalog cache warmed up', ['slug' => $slug]);

	}//end warmupCatalogCache()

	/**
	 * Warm up cache for a catalog by its ID.
	 *
	 * @param integer|string $catalogId The ID of the catalog
	 *
	 * @return void
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function warmupCatalogCacheById(int|string $catalogId): void {
		try {
			$slug = $this->catalogSlugById(catalogId: $catalogId);
			if ($slug !== null) {
				$this->warmupCatalogCache(slug: $slug);
			}
		} catch (Exception $e) {
			$this->logger->error(
				'Error warming up catalog cache',
				[
					'catalogId' => $catalogId,
					'error' => $e->getMessage(),
				]
			);
		}//end try

	}//end warmupCatalogCacheById()

	/**
	 * The slug of a catalog, looked up by id in the configured catalog register and schema.
	 *
	 * FAIL CLOSED: an unset register or schema is not "no scope". It would resolve
	 * the id in ANY register on the instance and drive a cache operation from a
	 * foreign object, and because that path succeeds, no exception would stop it.
	 * So an unset key answers null without a lookup.
	 *
	 * @param integer|string $catalogId The ID of the catalog.
	 *
	 * @return mixed The slug, or null when unconfigured or the catalog has none.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function catalogSlugById(int|string $catalogId): mixed {
		$schema = $this->config->getValueString($this->appName, 'catalog_schema', '');
		$register = $this->config->getValueString($this->appName, 'catalog_register', '');
		if ($schema === '' || $register === '') {
			return null;
		}

		$catalog = $this->getObjectService()->find(
			id: $catalogId,
			options: new ObjectFindOptions(register: $register, schema: $schema)
		);

		return ($catalog->jsonSerialize()['slug'] ?? null);
	}//end catalogSlugById()

	/**
	 * Retrieves a list of all objects for a specific register and schema.
	 *
	 * This method returns a paginated list of objects that match the specified register and schema.
	 * It supports filtering, sorting, and pagination through query parameters.
	 *
	 * @param string|integer|null $catalogId Optional catalog ID to filter by
	 *
	 * @return JSONResponse A JSON response containing the list of objects
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-4
	 */
	public function index(null|string|int $catalogId = null): JSONResponse {
		// Get config and fetch objects.
		$config = $this->getConfig();

		// Get the context for the catalog.
		$context = $this->getCatalogFilters(catalogId: $catalogId);

		// CAT-002: a named catalogue that does not exist is a 404 with a static message.
		if ($catalogId !== null && $this->catalogFound === false) {
			return $this->catalogNotFound();
		}

		// FAIL CLOSED on an empty schema or register scope (WOO-581): nothing
		// configured, or every schema dropped by the read-rule guard. Without this the
		// query below carries only a register filter — a search across every schema in
		// it — or no register at all, which OR reads as "every register" (round 4).
		if (empty($context['schemas']) === true || empty($context['registers']) === true) {
			return new JSONResponse(['results' => [], 'total' => 0]);
		}

		$objectService = $this->getObjectService();

		// Use searchObjectsPaginated which handles pagination internally. RBAC governs
		// visibility (_rbac: true); _multitenancy: false so cross-org public reads resolve.
		// The catalog schema's conditional public-read rule (published <= $now) already
		// gates published-vs-draft for anonymous callers — no extra filtering needed.
		$result = $objectService->searchObjectsPaginated(
			query: $this->buildIndexQuery(config: $config, context: $context),
			_rbac: true,
			_multitenancy: false
		);

		$result['results'] = $this->envelopeResults(results: $result['results']);

		// Return paginated results.
		return new JSONResponse($result);
	}//end index()

	/**
	 * Lists the catalog objects themselves for the public `GET /api/catalogi`.
	 *
	 * The caller's own register/schema scope keys are dropped first (WOO-581) and
	 * the configured catalog register/schema is pinned on both the top-level
	 * magic-mapper routing keys (`_register`/`_schema`) and the `@self` filter, so
	 * a query parameter can never widen the scope. RBAC decides which catalogs the
	 * caller may read (the catalog schema grants the public group read only when
	 * `published <= $now`); multitenancy stays enabled and deleted objects are left out.
	 *
	 * @param array<string, mixed>  $requestParams The request parameters.
	 * @param array<string, string> $catalogConfig The resolved `register`/`schema` pair.
	 *
	 * @return array<string, mixed> The paginated result of searchObjectsPaginated().
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::strip() is a pure function over the query (WOO-581)
	 *
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-3
	 */
	public function listCatalogs(array $requestParams, array $catalogConfig): array {
		$objectService = $this->getObjectService();

		// The configured scope below wins for the rows, but OR's facet path reads
		// `@self.schemas ?? _schemas` first; drop every caller scope key (WOO-581).
		$searchQuery = CallerScope::strip(query: $objectService->buildSearchQuery($requestParams));

		// The @self keys produced by buildSearchQuery are normalised downstream, so the
		// configured scope is pinned via the magic-mapper routing keys as well.
		if (empty($catalogConfig['schema']) === false) {
			$searchQuery['_schema'] = $catalogConfig['schema'];
			$searchQuery['@self']['schema'] = $catalogConfig['schema'];
		}

		if (empty($catalogConfig['register']) === false) {
			$searchQuery['_register'] = $catalogConfig['register'];
			$searchQuery['@self']['register'] = $catalogConfig['register'];
		}

		return $objectService->searchObjectsPaginated(
			query: $searchQuery,
			_rbac: true
		);
	}//end listCatalogs()

	/**
	 * The answer for a catalogue id that matches no catalogue.
	 *
	 * The message is static: no id, query or internal detail is echoed back.
	 *
	 * @return JSONResponse A 404 with a `message` field.
	 *
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-4
	 */
	private function catalogNotFound(): JSONResponse {
		return new JSONResponse(['message' => 'Catalog not found'], Http::STATUS_NOT_FOUND);
	}//end catalogNotFound()

	/**
	 * Build the search query for index() from the request config and the catalogue scope.
	 *
	 * The request filters are stripped of every register/schema key BEFORE the
	 * guarded scope is written, so `?@self[register]=R&@self[schema]=S` can never
	 * replace that scope (WOO-581 review). Non-scope `@self` filters survive the strip.
	 *
	 * Both scopes must be non-empty: index() fails closed before calling this.
	 * writeScope() keeps the schema a list unless the scope is one schema in one
	 * register (WOO-581 review rounds 3 and 4).
	 *
	 * @param array<string, mixed> $config The request config from getConfig().
	 * @param array<string, array<mixed>> $context The catalogue scope from getCatalogFilters().
	 *
	 * @return array<string, mixed> The query for searchObjectsPaginated().
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope is a set of pure functions over the query (WOO-581)
	 */
	private function buildIndexQuery(array $config, array $context): array {
		$query = CallerScope::strip(query: $config['filters']);
		$query = CallerScope::writeScope(query: $query, registers: $context['registers'], schemas: $context['schemas']);

		foreach (self::INDEX_PAGING_PARAMETERS as $configKey => $queryKey) {
			if (isset($config[$configKey]) === true) {
				$query[$queryKey] = $config[$configKey];
			}
		}

		return $query;
	}//end buildIndexQuery()

	/**
	 * Shape every search result into the envelope index() returns.
	 *
	 * Authenticated-read-parity (CAT-AUTH-001): OpenRegister RBAC already decided
	 * (via _rbac: true) that this caller may read every object in the results;
	 * this only governs how much `@self` metadata the envelope carries. Anonymous
	 * callers keep the minimal envelope; authenticated callers see the full
	 * `@self` metadata OR already lets them read.
	 *
	 * @param array<int, mixed> $results The search results, entities or arrays.
	 *
	 * @return array<int, array<string, mixed>> The result rows as arrays.
	 */
	private function envelopeResults(array $results): array {
		$isAnonymous = $this->isAnonymousCaller();

		return array_map(
			fn ($object): array => $this->envelopeOf(object: $object, isAnonymous: $isAnonymous),
			$results
		);
	}//end envelopeResults()

	/**
	 * Turn one search result into an array, without the hidden `@self` keys for anonymous callers.
	 *
	 * The OR SOLR backend returns array shapes (not ObjectEntity instances) from
	 * searchObjectsPaginated; the magic-mapper backend returns entities. Both are
	 * accepted so SOLR does not fatal with "Call to a member function jsonSerialize()
	 * on array" (#736).
	 *
	 * @param mixed $object One search result.
	 * @param bool $isAnonymous Whether the caller has no session user.
	 *
	 * @return array<string, mixed> The result as an array.
	 */
	private function envelopeOf(mixed $object, bool $isAnonymous): array {
		$objectArray = $object;
		if (is_array($object) === false) {
			$objectArray = $object->jsonSerialize();
		}

		if ($isAnonymous === true && isset($objectArray['@self']) === true && is_array($objectArray['@self']) === true) {
			$objectArray['@self'] = array_diff_key($objectArray['@self'], array_flip(self::UNWANTED_SELF_PROPERTIES));
		}

		return $objectArray;
	}//end envelopeOf()
}//end class
