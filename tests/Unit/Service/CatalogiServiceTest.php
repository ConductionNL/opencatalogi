<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Common\Exception\NotFoundException;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;

/**
 * Unit tests for CatalogiService.
 */
class CatalogiServiceTest extends TestCase {

	private IAppConfig|MockObject $config;

	private IRequest|MockObject $request;

	private ContainerInterface|MockObject $container;

	private IAppManager|MockObject $appManager;

	private ICacheFactory|MockObject $cacheFactory;

	private LoggerInterface|MockObject $logger;

	private ICache|MockObject $cache;

	private IUserSession|MockObject $userSession;

	private CatalogiService $service;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->request = $this->createMock(IRequest::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cache = $this->createMock(ICache::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$this->cacheFactory->method('createDistributed')
			->with('opencatalogi_catalogs')
			->willReturn($this->cache);

		// Default to an anonymous (logged-out) session so every pre-existing test in
		// this file keeps asserting the historical stripped envelope without change.
		$this->userSession->method('getUser')->willReturn(null);

		$this->service = new CatalogiService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->cacheFactory,
			$this->logger,
			$this->userSession,
		);
	}//end setUp()

	// ──────────────────────────────────────────────────────────
	// listCatalogs (catalogs task 3)
	// ──────────────────────────────────────────────────────────

	/**
	 * The catalog list drops the caller's own scope keys (WOO-581), pins the configured
	 * register and schema on both the routing keys and `@self`, keeps a non-scope
	 * `@self` filter, and searches with RBAC on and deleted objects left out.
	 *
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-3
	 */
	public function testListCatalogsPinsTheConfiguredScopeOverTheCallers(): void {
		$caller = [
			'_schemas' => [56],
			'_registers' => [99],
			'_schema' => 56,
			'schema' => 56,
			'@self' => ['schemas' => [56], 'registers' => [99], 'owner' => 'alice'],
		];
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('buildSearchQuery')
			->with(['_search' => 'x'])
			->willReturn($caller);
		$objectService->expects($this->once())->method('searchObjectsPaginated')
			->with(
				$this->callback(static fn (array $q): bool => array_intersect(['_schemas', '_registers', 'schema', 'register'], array_keys($q)) === []
					&& isset($q['@self']['schemas'], $q['@self']['registers']) === false
					&& $q['@self']['owner'] === 'alice'
					&& $q['@self']['schema'] === '5'
					&& $q['@self']['register'] === '3'
					&& $q['_schema'] === '5'
					&& $q['_register'] === '3'),
				true,
				true
			)
			->willReturn(['results' => [['id' => 1]], 'total' => 1]);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturn($objectService);

		$result = $this->service->listCatalogs(requestParams: ['_search' => 'x'], catalogConfig: ['register' => '3', 'schema' => '5']);

		$this->assertSame(['results' => [['id' => 1]], 'total' => 1], $result);
	}//end testListCatalogsPinsTheConfiguredScopeOverTheCallers()

	/**
	 * An empty configured register or schema pins nothing for that key; the query
	 * from buildSearchQuery() reaches the search unchanged.
	 *
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-3
	 */
	public function testListCatalogsPinsNothingForAnEmptyConfiguredKey(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('buildSearchQuery')->willReturn(['_limit' => 10]);
		$objectService->expects($this->once())->method('searchObjectsPaginated')
			->with(['_limit' => 10], true, true)
			->willReturn(['results' => [], 'total' => 0]);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturn($objectService);

		$this->assertSame(
			['results' => [], 'total' => 0],
			$this->service->listCatalogs(requestParams: [], catalogConfig: ['register' => '', 'schema' => ''])
		);
	}//end testListCatalogsPinsNothingForAnEmptyConfiguredKey()

	/**
	 * Without OpenRegister installed the list cannot be read and says so.
	 *
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-3
	 */
	public function testListCatalogsThrowsWithoutOpenRegister(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->service->listCatalogs(requestParams: [], catalogConfig: ['register' => '3', 'schema' => '5']);
	}//end testListCatalogsThrowsWithoutOpenRegister()

	// ──────────────────────────────────────────────────────────
	// getCatalogSlugs (integration-maintenance-commands)
	// ──────────────────────────────────────────────────────────

	/**
	 * Every catalogue's slug in the configured register and schema, each once,
	 * read outside RBAC; rows without a slug are left out.
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	public function testGetCatalogSlugsListsEveryCatalogueOnce(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'catalog_schema' => '5',
				'catalog_register' => '2',
				default => $default,
			}
		);
		$entity = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn(['slug' => 'open-data']);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('searchObjects')
			->with(['@self' => ['register' => '2', 'schema' => '5']], false, false)
			->willReturn([['slug' => 'woo'], $entity, ['slug' => 'woo'], ['title' => 'no slug'], ['slug' => '']]);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturn($objectService);

		$this->assertSame(['woo', 'open-data'], $this->service->getCatalogSlugs());
	}//end testGetCatalogSlugsListsEveryCatalogueOnce()

	/**
	 * Without a configured catalogue register or schema there is nothing to list, and nothing is searched.
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	public function testGetCatalogSlugsIsEmptyWhenUnconfigured(): void {
		$this->config->method('getValueString')->willReturn('');
		$this->container->expects($this->never())->method('get');
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$this->assertSame([], $this->service->getCatalogSlugs());
	}//end testGetCatalogSlugsIsEmptyWhenUnconfigured()

	/**
	 * The slug of the first catalogue whose schemas include the schema, read outside RBAC.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function testGetCatalogSlugForSchemaFindsTheFirstListingCatalogue(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'catalog_schema' => '5',
				'catalog_register' => '2',
				default => $default,
			}
		);
		$entity = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn(['slug' => 'woo', 'schemas' => ['12', 7]]);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->with(['@self' => ['register' => '2', 'schema' => '5']], false, false)
			->willReturn([['slug' => 'open-data', 'schemas' => [3]], ['slug' => '', 'schemas' => [12]], $entity, ['slug' => 'later', 'schemas' => [12]]]);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturn($objectService);

		$this->assertSame('woo', $this->service->getCatalogSlugForSchema(schemaId: '12'));
		$this->assertSame('woo', $this->service->getCatalogSlugForSchema(schemaId: '7'));
		$this->assertNull($this->service->getCatalogSlugForSchema(schemaId: '99'));
		$this->assertNull($this->service->getCatalogSlugForSchema(schemaId: ''));
	}//end testGetCatalogSlugForSchemaFindsTheFirstListingCatalogue()

	/**
	 * The catalogue-to-schemas list is read from the cache when it is there: no catalogue is searched.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function testGetCatalogSlugForSchemaReadsTheCachedList(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'catalog_schema' => '5',
				'catalog_register' => '2',
				default => $default,
			}
		);
		$this->cache->method('get')->with('catalog_schemas_2_5')->willReturn([['open-data', ['3']], ['woo', ['12', '7']]]);
		$this->cache->expects($this->never())->method('set');
		$this->container->expects($this->never())->method('get');

		$this->assertSame('woo', $this->service->getCatalogSlugForSchema(schemaId: '7'));
		$this->assertSame('open-data', $this->service->getCatalogSlugForSchema(schemaId: '3'));
		$this->assertNull($this->service->getCatalogSlugForSchema(schemaId: '99'));
	}//end testGetCatalogSlugForSchemaReadsTheCachedList()

	/**
	 * On a miss the catalogues are searched once and the list (slugged catalogues only, in order) is stored.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function testGetCatalogSlugForSchemaStoresTheListOnAMiss(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'catalog_schema' => '5',
				'catalog_register' => '2',
				default => $default,
			}
		);
		$this->cache->method('get')->willReturn(null);
		$this->cache->expects($this->once())->method('set')
			->with('catalog_schemas_2_5', [['open-data', ['3']], ['woo', ['12', '7']]], 300);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('searchObjects')
			->willReturn([['slug' => 'open-data', 'schemas' => [3]], ['slug' => '', 'schemas' => [12]], ['slug' => 'woo', 'schemas' => ['12', 7, ['x']]]]);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturn($objectService);

		$this->assertSame('woo', $this->service->getCatalogSlugForSchema(schemaId: '12'));
	}//end testGetCatalogSlugForSchemaStoresTheListOnAMiss()

	/**
	 * Forgetting removes the list for the configured catalogue register and schema.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function testForgetCatalogSchemasRemovesTheList(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'catalog_schema' => '5',
				'catalog_register' => '2',
				default => $default,
			}
		);
		$this->cache->expects($this->once())->method('remove')->with('catalog_schemas_2_5');

		$this->service->forgetCatalogSchemas();
	}//end testForgetCatalogSchemasRemovesTheList()

	// ──────────────────────────────────────────────────────────
	// getObjectService
	// ──────────────────────────────────────────────────────────
	public function testGetObjectServiceAvailable(): void {
		$objectService = $this->createMock(ObjectService::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister', 'opencatalogi']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($objectService);

		$result = $this->service->getObjectService();
		$this->assertSame($objectService, $result);
	}//end testGetObjectServiceAvailable()

	public function testGetObjectServiceNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['opencatalogi']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');

		$this->service->getObjectService();
	}//end testGetObjectServiceNotAvailable()

	// ──────────────────────────────────────────────────────────
	// getFileService
	// ──────────────────────────────────────────────────────────
	public function testGetFileServiceAvailable(): void {
		$fileService = $this->createMock(FileService::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\FileService')
			->willReturn($fileService);

		$result = $this->service->getFileService();
		$this->assertSame($fileService, $result);
	}//end testGetFileServiceAvailable()

	public function testGetFileServiceNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');

		$this->service->getFileService();
	}//end testGetFileServiceNotAvailable()

	// ──────────────────────────────────────────────────────────
	// getCatalogFilters
	// ──────────────────────────────────────────────────────────

	/**
	 * An unconfigured catalog register/schema must NOT be turned into an
	 * unscoped search.
	 *
	 * The empty string does not fall through to "no filter" harmlessly: it is
	 * put into the query verbatim, MagicMapper casts it with `(int) ''` = 0,
	 * that resolves no register, and the scoped branch is skipped — so the
	 * search ran across the whole instance with `_rbac: false`. This is the
	 * same degradation shape as #828 on GET /api/listings.
	 *
	 * The assertion is that the ObjectService is NEVER consulted, not merely
	 * that the result is empty: an unscoped search that happens to return
	 * nothing is indistinguishable from a refusal by its return value alone.
	 *
	 * @return void
	 */
	public function testGetCatalogFiltersRefusesWhenRegisterIsUnconfigured(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', ''],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->never())->method('searchObjects');
		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogFilters();

		$this->assertSame(['registers' => [], 'schemas' => []], $result);

	}//end testGetCatalogFiltersRefusesWhenRegisterIsUnconfigured()

	/**
	 * The same refusal when the SCHEMA half is missing.
	 *
	 * @return void
	 */
	public function testGetCatalogFiltersRefusesWhenSchemaIsUnconfigured(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', ''],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->never())->method('searchObjects');
		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogFilters();

		$this->assertSame(['registers' => [], 'schemas' => []], $result);

	}//end testGetCatalogFiltersRefusesWhenSchemaIsUnconfigured()

	public function testGetCatalogFiltersWithoutCatalogId(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-a', 'reg-b'],
				'schemas' => ['sch-x', 'sch-y'],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);

		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogFilters();

		$this->assertArrayHasKey('registers', $result);
		$this->assertArrayHasKey('schemas', $result);
		$this->assertEquals(['reg-a', 'reg-b'], $result['registers']);
		$this->assertEquals(['sch-x', 'sch-y'], $result['schemas']);
	}//end testGetCatalogFiltersWithoutCatalogId()

	public function testGetCatalogFiltersWithCatalogId(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-c'],
				'schemas' => ['sch-z'],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);

		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogFilters('catalog-uuid-123');

		$this->assertEquals(['reg-c'], $result['registers']);
		$this->assertEquals(['sch-z'], $result['schemas']);
	}//end testGetCatalogFiltersWithCatalogId()

	public function testGetCatalogFiltersWithMultipleCatalogsDeduplicated(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$cat1 = $this->createMockCatalogObject(
			[
				'registers' => ['reg-a', 'reg-b'],
				'schemas' => ['sch-x'],
			]
		);
		$cat2 = $this->createMockCatalogObject(
			[
				'registers' => ['reg-b', 'reg-c'],
				'schemas' => ['sch-x', 'sch-y'],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$cat1, $cat2]);

		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogFilters();

		$this->assertCount(3, $result['registers']);
		$this->assertContains('reg-a', $result['registers']);
		$this->assertContains('reg-b', $result['registers']);
		$this->assertContains('reg-c', $result['registers']);
		$this->assertCount(2, $result['schemas']);
	}//end testGetCatalogFiltersWithMultipleCatalogsDeduplicated()

	public function testGetCatalogFiltersEmptyResults(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([]);

		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogFilters();

		$this->assertEquals([], $result['registers']);
		$this->assertEquals([], $result['schemas']);
	}//end testGetCatalogFiltersEmptyResults()

	// ──────────────────────────────────────────────────────────
	// getAvailableRegisters / getAvailableSchemas
	// ──────────────────────────────────────────────────────────
	public function testGetAvailableRegistersReturnsStoredValues(): void {
		$reflection = new \ReflectionClass($this->service);
		$prop = $reflection->getProperty('availableRegisters');
		$prop->setAccessible(true);
		$prop->setValue($this->service, ['reg-1', 'reg-2']);

		$this->assertEquals(['reg-1', 'reg-2'], $this->service->getAvailableRegisters());
	}//end testGetAvailableRegistersReturnsStoredValues()

	public function testGetAvailableRegistersDefaultEmpty(): void {
		$this->assertEquals([], $this->service->getAvailableRegisters());
	}//end testGetAvailableRegistersDefaultEmpty()

	public function testGetAvailableSchemasReturnsStoredValues(): void {
		$reflection = new \ReflectionClass($this->service);
		$prop = $reflection->getProperty('availableSchemas');
		$prop->setAccessible(true);
		$prop->setValue($this->service, ['sch-a', 'sch-b']);

		$this->assertEquals(['sch-a', 'sch-b'], $this->service->getAvailableSchemas());
	}//end testGetAvailableSchemasReturnsStoredValues()

	public function testGetAvailableSchemasDefaultEmpty(): void {
		$this->assertEquals([], $this->service->getAvailableSchemas());
	}//end testGetAvailableSchemasDefaultEmpty()

	// ──────────────────────────────────────────────────────────
	// getCatalogBySlug
	// ──────────────────────────────────────────────────────────
	public function testGetCatalogBySlugCacheHit(): void {
		$cachedData = ['id' => '1', 'slug' => 'test-catalog', 'title' => 'Test'];

		$this->cache->method('get')
			->with('catalog_public_slug_test-catalog')
			->willReturn($cachedData);

		$result = $this->service->getCatalogBySlug('test-catalog');

		$this->assertEquals($cachedData, $result);
	}//end testGetCatalogBySlugCacheHit()

	public function testGetCatalogBySlugCacheMissWithDbResult(): void {
		$catalogData = ['id' => '2', 'slug' => 'my-catalog', 'title' => 'My Catalog'];

		$this->cache->method('get')
			->with('catalog_public_slug_my-catalog')
			->willReturn(null);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject($catalogData);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);

		$this->cache->expects($this->once())
			->method('set')
			->with('catalog_public_slug_my-catalog', $catalogData, 3600);

		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogBySlug('my-catalog');

		$this->assertEquals($catalogData, $result);
	}//end testGetCatalogBySlugCacheMissWithDbResult()

	public function testGetCatalogBySlugNotFound(): void {
		$this->cache->method('get')
			->willReturn(null);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([]);

		$this->injectObjectService($objectService);

		$this->logger->expects($this->atLeastOnce())
			->method('error');

		$result = $this->service->getCatalogBySlug('nonexistent');

		$this->assertNull($result);
	}//end testGetCatalogBySlugNotFound()

	public function testGetCatalogBySlugEmptyConfig(): void {
		$this->cache->method('get')
			->willReturn(null);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', ''],
					['opencatalogi', 'catalog_register', '', ''],
				]
			);

		$this->logger->expects($this->atLeastOnce())
			->method('error');

		$result = $this->service->getCatalogBySlug('some-slug');

		$this->assertNull($result);
	}//end testGetCatalogBySlugEmptyConfig()

	public function testGetCatalogBySlugExceptionReturnsNull(): void {
		$this->cache->method('get')
			->willReturn(null);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willThrowException(new \Exception('DB error'));

		$this->injectObjectService($objectService);

		$result = $this->service->getCatalogBySlug('broken');

		$this->assertNull($result);
	}//end testGetCatalogBySlugExceptionReturnsNull()

	public function testGetCatalogBySlugDoesNotServeAnAnonymousCallerWhatASignedInCallerLoaded(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		// RBAC admits the signed-in caller (first search) and refuses the anonymous one.
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturnOnConsecutiveCalls([$this->createMockCatalogObject(['slug' => 'draft'])], []);
		$this->injectObjectService($objectService);

		$cacheFactory = $this->arrayBackedCacheFactory();
		$signedIn = $this->createMock(IUserSession::class);
		$signedIn->method('getUser')->willReturn($this->createMock(IUser::class));

		$this->assertSame(['slug' => 'draft'], $this->catalogiServiceFor($cacheFactory, $signedIn)->getCatalogBySlug('draft'));
		$this->assertNull($this->catalogiServiceFor($cacheFactory, $this->userSession)->getCatalogBySlug('draft'));
	}//end testGetCatalogBySlugDoesNotServeAnAnonymousCallerWhatASignedInCallerLoaded()

	public function testGetCatalogBySlugDoesNotServeASignedInCallerWhatAnotherSignedInCallerLoaded(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturnOnConsecutiveCalls([$this->createMockCatalogObject(['slug' => 'draft'])], []);
		$this->injectObjectService($objectService);

		$cacheFactory = $this->arrayBackedCacheFactory();
		$admin = $this->createMock(IUserSession::class);
		$admin->method('getUser')->willReturn($this->createMock(IUser::class));
		$reader = $this->createMock(IUserSession::class);
		$reader->method('getUser')->willReturn($this->createMock(IUser::class));

		$this->assertSame(['slug' => 'draft'], $this->catalogiServiceFor($cacheFactory, $admin)->getCatalogBySlug('draft'));
		$this->assertNull($this->catalogiServiceFor($cacheFactory, $reader)->getCatalogBySlug('draft'));
	}//end testGetCatalogBySlugDoesNotServeASignedInCallerWhatAnotherSignedInCallerLoaded()

	/**
	 * A cache factory whose distributed cache keeps values in memory, shared by every
	 * service built from it.
	 *
	 * @return ICacheFactory&MockObject
	 */
	private function arrayBackedCacheFactory(): ICacheFactory {
		$store = new \ArrayObject();
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static fn (string $key) => $store[$key] ?? null);
		$cache->method('set')->willReturnCallback(
			static function (string $key, $value) use ($store): bool {
				$store[$key] = $value;
				return true;
			}
		);

		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		return $factory;
	}//end arrayBackedCacheFactory()

	/**
	 * Build a CatalogiService on the shared mocks with its own cache factory and session.
	 *
	 * @param ICacheFactory $cacheFactory The cache factory to use.
	 * @param IUserSession  $userSession  The caller's session.
	 *
	 * @return CatalogiService
	 */
	private function catalogiServiceFor(ICacheFactory $cacheFactory, IUserSession $userSession): CatalogiService {
		return new CatalogiService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$cacheFactory,
			$this->logger,
			$userSession,
		);
	}//end catalogiServiceFor()

	// ──────────────────────────────────────────────────────────
	// invalidateCatalogCache
	// ──────────────────────────────────────────────────────────
	public function testInvalidateCatalogCache(): void {
		$this->cache->expects($this->once())
			->method('remove')
			->with('catalog_public_slug_test-slug');

		$this->service->invalidateCatalogCache('test-slug');
	}//end testInvalidateCatalogCache()

	// ──────────────────────────────────────────────────────────
	// invalidateCatalogCacheById
	// ──────────────────────────────────────────────────────────
	/**
	 * Both by-id cache operations fail closed: an unset catalog register or
	 * schema means nothing is looked up, cached, removed or logged.
	 *
	 * @return void
	 */
	public function testCacheByIdFailsClosedWithoutCatalogConfiguration(): void {
		foreach ([['', 'register-1'], ['schema-1', '']] as [$schema, $register]) {
			$config = $this->createMock(\OCP\IAppConfig::class);
			$config->method('getValueString')->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', $schema],
					['opencatalogi', 'catalog_register', '', $register],
				]
			);
			$objectService = $this->createMock(ObjectService::class);
			$objectService->expects($this->never())->method('find');
			$this->cache->expects($this->never())->method('remove');
			$this->cache->expects($this->never())->method('set');
			$this->logger->expects($this->never())->method('error');
			$service = $this->serviceWithConfig($config);
			$this->injectObjectService($objectService);

			$service->invalidateCatalogCacheById(42);
			$service->warmupCatalogCacheById(42);
		}
	}//end testCacheByIdFailsClosedWithoutCatalogConfiguration()

	/**
	 * Both by-id cache operations look the catalog up in the configured register and schema.
	 *
	 * @return void
	 */
	public function testCacheByIdLooksUpInTheConfiguredScope(): void {
		$this->config->method('getValueString')->willReturnMap(
			[
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]
		);
		$catalogEntity = new \OCA\OpenRegister\Db\ObjectEntity();
		$catalogEntity->setObject(['title' => 'No Slug']);
		$objectService = $this->createMock(ObjectService::class);
		$finds = [];
		$objectService->method('find')->willReturnCallback(
			static function (...$args) use (&$finds, $catalogEntity) {
				$args = LegacyObjectArgs::positional(method: 'find', args: $args);
				$named = [];
				foreach (LegacyObjectArgs::parameters(ObjectService::class, 'find') as $i => $param) {
					$named[$param->getName()] = ($args[$param->getName()] ?? $args[$i] ?? null);
				}

				$finds[] = [$named['id'], $named['register'], $named['schema']];
				return $catalogEntity;
			}
		);
		$this->injectObjectService($objectService);
		$this->cache->expects($this->never())->method('remove');
		$this->cache->expects($this->never())->method('set');

		$this->service->invalidateCatalogCacheById(42);
		$this->service->warmupCatalogCacheById(42);
		$this->assertSame([[42, 'register-1', 'schema-1'], [42, 'register-1', 'schema-1']], $finds);
	}//end testCacheByIdLooksUpInTheConfiguredScope()

	/**
	 * A CatalogiService over the given app config and this test's other doubles.
	 *
	 * @param \OCP\IAppConfig $config The app config.
	 *
	 * @return CatalogiService
	 */
	private function serviceWithConfig(\OCP\IAppConfig $config): CatalogiService {
		return new CatalogiService(
			$config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->cacheFactory,
			$this->logger,
			$this->userSession,
		);
	}//end serviceWithConfig()

	public function testInvalidateCatalogCacheByIdSuccess(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogEntity = new \OCA\OpenRegister\Db\ObjectEntity();
		$catalogEntity->setObject(['slug' => 'found-slug']);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')
			->willReturn($catalogEntity);

		$this->injectObjectService($objectService);

		$this->cache->expects($this->once())
			->method('remove')
			->with('catalog_public_slug_found-slug');

		$this->service->invalidateCatalogCacheById(42);
	}//end testInvalidateCatalogCacheByIdSuccess()

	public function testInvalidateCatalogCacheByIdExceptionLogsError(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')
			->willThrowException(new \Exception('Not found'));

		$this->injectObjectService($objectService);

		$this->logger->expects($this->once())
			->method('error');

		$this->service->invalidateCatalogCacheById(999);
	}//end testInvalidateCatalogCacheByIdExceptionLogsError()

	public function testInvalidateCatalogCacheByIdNoSlug(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogEntity = new \OCA\OpenRegister\Db\ObjectEntity();
		$catalogEntity->setObject(['title' => 'No Slug']);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')
			->willReturn($catalogEntity);

		$this->injectObjectService($objectService);

		// Cache remove should not be called since there is no slug.
		$this->cache->expects($this->never())
			->method('remove');

		$this->service->invalidateCatalogCacheById(42);
	}//end testInvalidateCatalogCacheByIdNoSlug()

	// ──────────────────────────────────────────────────────────
	// warmupCatalogCache
	// ──────────────────────────────────────────────────────────
	public function testWarmupCatalogCache(): void {
		// warmupCatalogCache invalidates, then calls getCatalogBySlug.
		$this->cache->expects($this->once())
			->method('remove')
			->with('catalog_public_slug_warm-slug');

		// getCatalogBySlug will try cache first (returns null after invalidation),
		// then query the DB.
		$this->cache->method('get')
			->willReturn(null);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogData = ['slug' => 'warm-slug', 'title' => 'Warmed'];
		$catalogObject = $this->createMockCatalogObject($catalogData);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);

		$this->injectObjectService($objectService);

		$this->service->warmupCatalogCache('warm-slug');
	}//end testWarmupCatalogCache()

	// ──────────────────────────────────────────────────────────
	// warmupCatalogCacheById
	// ──────────────────────────────────────────────────────────
	public function testWarmupCatalogCacheByIdSuccess(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogData = ['slug' => 'warmup-by-id'];
		$catalogEntity = new \OCA\OpenRegister\Db\ObjectEntity();
		$catalogEntity->setObject($catalogData);

		$catalogSearchResult = $this->createMockCatalogObject($catalogData);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')
			->willReturn($catalogEntity);
		$objectService->method('searchObjects')
			->willReturn([$catalogSearchResult]);

		$this->injectObjectService($objectService);

		// Should call invalidateCatalogCache (remove) then getCatalogBySlug.
		$this->cache->expects($this->once())
			->method('remove')
			->with('catalog_public_slug_warmup-by-id');

		$this->cache->method('get')
			->willReturn(null);

		$this->service->warmupCatalogCacheById(10);
	}//end testWarmupCatalogCacheByIdSuccess()

	public function testWarmupCatalogCacheByIdExceptionLogsError(): void {
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')
			->willThrowException(new \Exception('Connection lost'));

		$this->injectObjectService($objectService);

		$this->logger->expects($this->once())
			->method('error');

		$this->service->warmupCatalogCacheById(999);
	}//end testWarmupCatalogCacheByIdExceptionLogsError()

	// ──────────────────────────────────────────────────────────
	// getConfig (private, via reflection)
	// ──────────────────────────────────────────────────────────
	public function testGetConfigDefaults(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$method = $this->getPrivateMethod('getConfig');
		$result = $method->invoke($this->service);

		$this->assertEquals(20, $result['limit']);
		$this->assertNull($result['offset']);
		$this->assertNull($result['page']);
		$this->assertNull($result['search']);
		$this->assertNull($result['extend']);
		$this->assertNull($result['fields']);
		$this->assertNull($result['unset']);
		$this->assertEquals([], $result['queries']);
		$this->assertNull($result['ids']);
	}//end testGetConfigDefaults()

	public function testGetConfigWithLimitAndOffset(): void {
		$this->request->method('getParams')
			->willReturn(
				[
					'limit' => '50',
					'offset' => '100',
				]
			);

		$method = $this->getPrivateMethod('getConfig');
		$result = $method->invoke($this->service);

		$this->assertEquals(50, $result['limit']);
		$this->assertEquals(100, $result['offset']);
	}//end testGetConfigWithLimitAndOffset()

	public function testGetConfigWithUnderscorePrefixedParams(): void {
		$this->request->method('getParams')
			->willReturn(
				[
					'_limit' => '30',
					'_offset' => '60',
					'_page' => '3',
					'_search' => 'test query',
					'_extend' => ['relation1'],
					'_fields' => ['title', 'description'],
					'_unset' => ['internal'],
					'_queries' => 'some-query',
				]
			);

		$method = $this->getPrivateMethod('getConfig');
		$result = $method->invoke($this->service);

		$this->assertEquals(30, $result['limit']);
		$this->assertEquals(60, $result['offset']);
		$this->assertEquals(3, $result['page']);
		$this->assertEquals('test query', $result['search']);
		$this->assertEquals(['relation1'], $result['extend']);
		$this->assertEquals(['title', 'description'], $result['fields']);
		$this->assertEquals(['internal'], $result['unset']);
		$this->assertEquals(['some-query'], $result['queries']);
	}//end testGetConfigWithUnderscorePrefixedParams()

	public function testGetConfigPageCalculatesOffset(): void {
		$this->request->method('getParams')
			->willReturn(
				[
					'page' => '3',
					'limit' => '10',
				]
			);

		$method = $this->getPrivateMethod('getConfig');
		$result = $method->invoke($this->service);

		$this->assertEquals(3, $result['page']);
		// offset = (3 - 1) * 10 = 20
		$this->assertEquals(20, $result['offset']);
	}//end testGetConfigPageCalculatesOffset()

	public function testGetConfigPageDoesNotOverrideExplicitOffset(): void {
		$this->request->method('getParams')
			->willReturn(
				[
					'page' => '5',
					'offset' => '10',
					'limit' => '20',
				]
			);

		$method = $this->getPrivateMethod('getConfig');
		$result = $method->invoke($this->service);

		// Explicit offset takes precedence.
		$this->assertEquals(10, $result['offset']);
	}//end testGetConfigPageDoesNotOverrideExplicitOffset()

	public function testGetConfigStripsIdAndRoute(): void {
		$this->request->method('getParams')
			->willReturn(
				[
					'id' => '123',
					'_route' => 'some.route',
					'title' => 'Test',
				]
			);

		$method = $this->getPrivateMethod('getConfig');
		$result = $method->invoke($this->service);

		$this->assertArrayNotHasKey('id', $result['filters']);
		$this->assertArrayNotHasKey('_route', $result['filters']);
		$this->assertEquals('Test', $result['filters']['title']);
	}//end testGetConfigStripsIdAndRoute()

	public function testGetConfigQueriesArrayPassthrough(): void {
		$this->request->method('getParams')
			->willReturn(
				[
					'queries' => ['q1', 'q2'],
				]
			);

		$method = $this->getPrivateMethod('getConfig');
		$result = $method->invoke($this->service);

		$this->assertEquals(['q1', 'q2'], $result['queries']);
	}//end testGetConfigQueriesArrayPassthrough()

	// ──────────────────────────────────────────────────────────
	// index
	// ──────────────────────────────────────────────────────────
	public function testIndexWithFilters(): void {
		$this->request->method('getParams')
			->willReturn(['limit' => '10']);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-1'],
				'schemas' => ['sch-1'],
			]
		);

		$resultObject = $this->createMockResultObject(
			[
				'id' => 'obj-1',
				'title' => 'Test',
				'@self' => [
					'register' => 'reg-1',
					'schema' => 'sch-1',
					'owner' => 'admin',
					'deleted' => false,
					'schemaVersion' => '1.0',
				],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn(
				[
					'results' => [$resultObject],
					'total' => 1,
					'page' => 1,
					'pages' => 1,
				]
			);

		$this->injectObjectService($objectService);

		$response = $this->service->index();

		$this->assertInstanceOf(JSONResponse::class, $response);

		$data = $response->getData();
		$this->assertCount(1, $data['results']);
		// Verify unwanted properties stripped from @self.
		$firstResult = $data['results'][0];
		$this->assertArrayNotHasKey('owner', $firstResult['@self']);
		$this->assertArrayNotHasKey('deleted', $firstResult['@self']);
		$this->assertArrayNotHasKey('schemaVersion', $firstResult['@self']);
		// Verify kept properties.
		$this->assertArrayHasKey('register', $firstResult['@self']);
		$this->assertArrayHasKey('schema', $firstResult['@self']);
	}//end testIndexWithFilters()

	public function testIndexWithMultipleRegistersAndSchemas(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-1', 'reg-2'],
				'schemas' => ['sch-1', 'sch-2'],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn(
				[
					'results' => [],
					'total' => 0,
					'page' => 1,
					'pages' => 0,
				]
			);

		$this->injectObjectService($objectService);

		$response = $this->service->index();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$data = $response->getData();
		$this->assertCount(0, $data['results']);
	}//end testIndexWithMultipleRegistersAndSchemas()

	public function testIndexWithCatalogId(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-1'],
				'schemas' => ['sch-1'],
			]
		);

		$resultObject = $this->createMockResultObject(
			[
				'id' => 'obj-1',
				'title' => 'Filtered',
				'@self' => ['register' => 'reg-1', 'schema' => 'sch-1'],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn(
				[
					'results' => [$resultObject],
					'total' => 1,
				]
			);

		$this->injectObjectService($objectService);

		$response = $this->service->index('catalog-uuid');

		$this->assertInstanceOf(JSONResponse::class, $response);
	}//end testIndexWithCatalogId()

	public function testIndexPagination(): void {
		$this->request->method('getParams')
			->willReturn(
				[
					'limit' => '5',
					'page' => '2',
				]
			);

		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-1'],
				'schemas' => [],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')
			->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn(
				[
					'results' => [],
					'total' => 0,
					'page' => 2,
					'pages' => 2,
				]
			);

		$this->injectObjectService($objectService);

		$response = $this->service->index();

		$this->assertInstanceOf(JSONResponse::class, $response);
	}//end testIndexPagination()

	// ──────────────────────────────────────────────────────────
	// authenticated-read-parity (CAT-AUTH-001)
	// ──────────────────────────────────────────────────────────

	/**
	 * Golden fixture: the full set of properties `index()` may see on an object's
	 * `@self` envelope, covering every stripped property plus a few kept ones.
	 * Frozen here so the anonymous-envelope assertion below is a byte-parity guard,
	 * not just a "some keys are missing" check (design.md D3).
	 *
	 * @return array<string, mixed>
	 */
	private function goldenSelfFixture(): array {
		return [
			'id' => 'golden-1',
			'register' => 'reg-1',
			'schema' => 'sch-1',
			'schemaVersion' => '1.2.3',
			'relations' => ['related-1'],
			'locked' => true,
			'owner' => 'admin',
			'folder' => '/files/golden',
			'application' => 'opencatalogi',
			'validation' => ['valid' => true],
			'retention' => ['period' => 'P1Y'],
			'size' => 1024,
			'deleted' => false,
		];
	}//end goldenSelfFixture()

	/**
	 * Scenario: anonymous envelope is unchanged (CAT-AUTH-001).
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 */
	public function testIndexAnonymousEnvelopeIsByteIdenticalToGoldenFixture(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-1'],
				'schemas' => ['sch-1'],
			]
		);

		$resultObject = $this->createMockResultObject(['@self' => $this->goldenSelfFixture()]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn(
				[
					'results' => [$resultObject],
					'total' => 1,
				]
			);

		$this->injectObjectService($objectService);

		// Explicit anonymous session (no user on it).
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$this->service = new CatalogiService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->cacheFactory,
			$this->logger,
			$this->userSession,
		);

		$response = $this->service->index();
		$data = $response->getData();

		// Byte-identical golden envelope: exactly the pre-change stripped shape,
		// same keys, same order, same values.
		$this->assertSame(
			[
				'id' => 'golden-1',
				'register' => 'reg-1',
				'schema' => 'sch-1',
			],
			$data['results'][0]['@self']
		);
	}//end testIndexAnonymousEnvelopeIsByteIdenticalToGoldenFixture()

	/**
	 * Scenario: authenticated caller sees full metadata (CAT-AUTH-001).
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 */
	public function testIndexAuthenticatedEnvelopeCarriesFullMetadata(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-1'],
				'schemas' => ['sch-1'],
			]
		);

		$goldenSelf = $this->goldenSelfFixture();
		$resultObject = $this->createMockResultObject(['@self' => $goldenSelf]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn(
				[
					'results' => [$resultObject],
					'total' => 1,
				]
			);

		$this->injectObjectService($objectService);

		// Authenticated session: OR RBAC already decided this caller may read the object.
		$user = $this->createMock(IUser::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->service = new CatalogiService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->cacheFactory,
			$this->logger,
			$this->userSession,
		);

		$response = $this->service->index();
		$data = $response->getData();

		// Every previously stripped property is present, unmodified.
		$this->assertSame($goldenSelf, $data['results'][0]['@self']);
		$this->assertArrayHasKey('owner', $data['results'][0]['@self']);
		$this->assertArrayHasKey('locked', $data['results'][0]['@self']);
		$this->assertArrayHasKey('retention', $data['results'][0]['@self']);
		$this->assertSame('admin', $data['results'][0]['@self']['owner']);
	}//end testIndexAuthenticatedEnvelopeCarriesFullMetadata()

	/**
	 * Scenario: session changes metadata richness, never the object set (CAT-AUTH-001).
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 */
	public function testIndexObjectSetParityBetweenAnonymousAndAuthenticated(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$catalogObject = $this->createMockCatalogObject(
			[
				'registers' => ['reg-1'],
				'schemas' => ['sch-1'],
			]
		);

		// Identical RBAC-governed result set for both audiences — the object set
		// (ids + order) MUST be identical regardless of session.
		$rbacResults = [
			$this->createMockResultObject(['@self' => ['id' => 'obj-a'] + $this->goldenSelfFixture()]),
			$this->createMockResultObject(['@self' => ['id' => 'obj-b'] + $this->goldenSelfFixture()]),
		];

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn(
				[
					'results' => $rbacResults,
					'total' => 2,
				]
			);

		$this->injectObjectService($objectService);

		// Anonymous run.
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$this->service = new CatalogiService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->cacheFactory,
			$this->logger,
			$this->userSession,
		);
		$anonymousData = $this->service->index()->getData();

		// Authenticated run — same mocked RBAC context (same $objectService, same results).
		$user = $this->createMock(IUser::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->service = new CatalogiService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->cacheFactory,
			$this->logger,
			$this->userSession,
		);
		$authenticatedData = $this->service->index()->getData();

		$anonymousIds = array_column(array_column($anonymousData['results'], '@self'), 'id');
		$authenticatedIds = array_column(array_column($authenticatedData['results'], '@self'), 'id');

		// Same ids, same order, both audiences.
		$this->assertSame(['obj-a', 'obj-b'], $anonymousIds);
		$this->assertSame(['obj-a', 'obj-b'], $authenticatedIds);
		$this->assertSame($anonymousIds, $authenticatedIds);

		// Only the metadata richness differs.
		$this->assertArrayNotHasKey('owner', $anonymousData['results'][0]['@self']);
		$this->assertArrayHasKey('owner', $authenticatedData['results'][0]['@self']);
	}//end testIndexObjectSetParityBetweenAnonymousAndAuthenticated()

	// ──────────────────────────────────────────────────────────
	// computeRewrittenRegistersAndSchemas
	//
	// Regression guards for the catalog-update infinite-loop fix: this method
	// MUST be a pure function returning only the changed keys, so the
	// pre-save listener can hand the result to `setModifiedData(...)` without
	// triggering a second save.
	// ──────────────────────────────────────────────────────────
	public function testComputeRewrittenRegistersAndSchemasResolvesSlugsToIds(): void {
		$register = new Register();
		$register->setId(42);
		$register->setSlug('my-register');
		$register->setSchemas([7]);

		$schema = new Schema();
		$schema->setId(7);
		$schema->setSlug('my-schema');

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')
			->willReturnCallback(
				static fn (string|int $id): Register => ((string)$id === 'my-register' || (string)$id === '42') ? $register : throw new DoesNotExistException('no register ' . $id)
			);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')
			->willReturnCallback(
				static fn (string|int $id): Schema => ((string)$id === '7') ? $schema : throw new DoesNotExistException('no schema ' . $id)
			);

		$this->injectMappers($registerMapper, $schemaMapper);

		$result = $this->service->computeRewrittenRegistersAndSchemas(
			[
				'registers' => ['my-register'],
				'schemas' => ['my-schema'],
			]
		);

		$this->assertSame(['registers' => [42], 'schemas' => [7]], $result);
	}//end testComputeRewrittenRegistersAndSchemasResolvesSlugsToIds()

	/**
	 * A schema slug only resolves to a schema the catalogue's own register lists (REQ-PFS-002).
	 *
	 * Register `stackiq` (20) lists schema 33 `organization`. Schema 9 carries the
	 * same slug but belongs to another register, and a global lookup would return
	 * it first (lower id). The rewrite must take 33, and must never ask the
	 * schema mapper for the bare slug.
	 *
	 * @return void
	 */
	public function testComputeRewrittenSchemasStayInsideTheCataloguesRegisters(): void {
		$stackiq = new Register();
		$stackiq->setId(20);
		$stackiq->setSlug('stackiq');
		$stackiq->setSchemas([33]);

		$theirs = new Schema();
		$theirs->setId(9);
		$theirs->setSlug('organization');
		$ours = new Schema();
		$ours->setId(33);
		$ours->setSlug('organization');

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')
			->willReturnCallback(
				static fn (string|int $id): Register => ((string)$id === 'stackiq' || (string)$id === '20') ? $stackiq : throw new DoesNotExistException('no register ' . $id)
			);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')
			->willReturnCallback(
				static function (string|int $id) use ($theirs, $ours): Schema {
					if ((string)$id === 'organization') {
						// What a global slug lookup answers: the lowest id.
						return $theirs;
					}

					if ((string)$id === '33') {
						return $ours;
					}

					throw new DoesNotExistException('no schema ' . $id);
				}
			);

		$this->injectMappers($registerMapper, $schemaMapper);

		$result = $this->service->computeRewrittenRegistersAndSchemas(
			[
				'registers' => ['stackiq'],
				'schemas' => ['organization'],
			]
		);

		$this->assertSame(['registers' => [20], 'schemas' => [33]], $result);
	}//end testComputeRewrittenSchemasStayInsideTheCataloguesRegisters()

	/**
	 * A catalogue without a register keeps the global schema lookup: nothing to scope it to.
	 *
	 * @return void
	 */
	public function testComputeRewrittenSchemasWithoutARegisterLookUpGlobally(): void {
		$schema = new Schema();
		$schema->setId(7);
		$schema->setSlug('my-schema');

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->once())->method('find')->with('my-schema')->willReturn($schema);

		$this->injectMappers($registerMapper, $schemaMapper);

		$this->assertSame(['schemas' => [7]], $this->service->computeRewrittenRegistersAndSchemas(['schemas' => ['my-schema']]));
	}//end testComputeRewrittenSchemasWithoutARegisterLookUpGlobally()

	/**
	 * A schema slug the catalogue's register does not list throws, so the listener keeps the slug for the backfill.
	 *
	 * @return void
	 */
	public function testComputeRewrittenSchemasThrowsOnASlugOutsideTheRegisters(): void {
		$stackiq = new Register();
		$stackiq->setId(20);
		$stackiq->setSchemas([]);

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($stackiq);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');

		$this->injectMappers($registerMapper, $schemaMapper);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Schema usage not found.');

		$this->service->computeRewrittenRegistersAndSchemas(
			[
				'registers' => ['20'],
				'schemas' => ['usage'],
			]
		);
	}//end testComputeRewrittenSchemasThrowsOnASlugOutsideTheRegisters()

	public function testComputeRewrittenRegistersAndSchemasIsIdempotentOnIntegerIds(): void {
		// No mapper lookups should happen when everything is already an integer id.
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');

		$this->injectMappers($registerMapper, $schemaMapper);

		$result = $this->service->computeRewrittenRegistersAndSchemas(
			[
				'registers' => ['1', '2'],
				'schemas' => ['3'],
			]
		);

		// No changes -> empty diff. This is what stops the listener loop.
		$this->assertSame([], $result);
	}//end testComputeRewrittenRegistersAndSchemasIsIdempotentOnIntegerIds()

	public function testComputeRewrittenRegistersAndSchemasReturnsOnlyChangedKey(): void {
		$register = $this->createEntityMock(Register::class, 99);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->once())
			->method('find')
			->with('publication')
			->willReturn($register);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');

		$this->injectMappers($registerMapper, $schemaMapper);

		$result = $this->service->computeRewrittenRegistersAndSchemas(
			[
				'registers' => ['publication'],
				'schemas' => ['12'],
			]
		);

		// Only the registers key was rewritten; schemas was already numeric.
		$this->assertSame(['registers' => [99]], $result);
	}//end testComputeRewrittenRegistersAndSchemasReturnsOnlyChangedKey()

	public function testComputeRewrittenRegistersAndSchemasThrowsOnUnresolvableRegister(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')
			->willThrowException(new NotFoundException('nope'));
		$schemaMapper = $this->createMock(SchemaMapper::class);

		$this->injectMappers($registerMapper, $schemaMapper);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Register ghost not found.');

		$this->service->computeRewrittenRegistersAndSchemas(
			[
				'registers' => ['ghost'],
				'schemas' => [],
			]
		);
	}//end testComputeRewrittenRegistersAndSchemasThrowsOnUnresolvableRegister()

	public function testComputeRewrittenRegistersAndSchemasTolerateMissingKeys(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');

		$this->injectMappers($registerMapper, $schemaMapper);

		$this->assertSame([], $this->service->computeRewrittenRegistersAndSchemas([]));
	}//end testComputeRewrittenRegistersAndSchemasTolerateMissingKeys()

	// ──────────────────────────────────────────────────────────
	// rewriteSchemasAndRegisters (deprecated wrapper)
	// ──────────────────────────────────────────────────────────
	public function testRewriteSchemasAndRegistersSkipsSaveWhenNothingChanged(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');

		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->never())->method('saveObject');

		$this->injectAll($registerMapper, $schemaMapper, $objectService);

		$entity = $this->createMockObjectEntity(['registers' => ['1'], 'schemas' => ['2']]);

		$this->assertFalse($this->service->rewriteSchemasAndRegisters($entity));
	}//end testRewriteSchemasAndRegistersSkipsSaveWhenNothingChanged()

	public function testRewriteSchemasAndRegistersSavesTheResolvedIds(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->with('woo')->willReturn($this->createEntityMock(Register::class, 21));
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->expects($this->never())->method('find');

		$entity = $this->createMockObjectEntity(['title' => 'C', 'registers' => ['woo'], 'schemas' => ['7']]);
		$entity->expects($this->once())->method('setObject')
			->with(['title' => 'C', 'registers' => [21], 'schemas' => ['7']]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('saveObject')->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
				'object' => $entity,
			]));

		$this->injectAll($registerMapper, $schemaMapper, $objectService);

		$this->assertTrue($this->service->rewriteSchemasAndRegisters($entity));
	}//end testRewriteSchemasAndRegistersSavesTheResolvedIds()

	public function testMappersAreRefusedWithoutOpenRegister(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['opencatalogi']);
		$this->container->expects($this->never())->method('get');

		foreach (['getSchemaMapper', 'getRegisterMapper'] as $getter) {
			try {
				$this->service->$getter();
				$this->fail($getter . ' answered without OpenRegister');
			} catch (\RuntimeException $e) {
				$this->assertSame('OpenRegister service is not available.', $e->getMessage());
			}
		}
	}//end testMappersAreRefusedWithoutOpenRegister()

	// ──────────────────────────────────────────────────────────
	// Helper methods
	// ──────────────────────────────────────────────────────────

	/**
	 * Inject RegisterMapper + SchemaMapper into the container so
	 * computeRewrittenRegistersAndSchemas can resolve slugs.
	 */
	private function injectMappers(RegisterMapper $registerMapper, SchemaMapper $schemaMapper): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($registerMapper, $schemaMapper) {
					return match ($class) {
						'OCA\OpenRegister\Db\RegisterMapper' => $registerMapper,
						'OCA\OpenRegister\Db\SchemaMapper' => $schemaMapper,
						default => null,
					};
				}
			);
	}//end injectMappers()

	/**
	 * Inject mappers + ObjectService into the container.
	 */
	private function injectAll(
		RegisterMapper $registerMapper,
		SchemaMapper $schemaMapper,
		ObjectService $objectService,
	): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($registerMapper, $schemaMapper, $objectService) {
					return match ($class) {
						'OCA\OpenRegister\Db\RegisterMapper' => $registerMapper,
						'OCA\OpenRegister\Db\SchemaMapper' => $schemaMapper,
						'OCA\OpenRegister\Service\ObjectService' => $objectService,
						default => null,
					};
				}
			);
	}//end injectAll()

	/**
	 * Build a NextCloud Entity mock that responds to the magic `getId()` accessor.
	 *
	 * @template T of object
	 * @param class-string<T> $class The Entity subclass to mock.
	 * @param int $id The id to return from the magic `getId()`.
	 *
	 * @return T&MockObject
	 */
	private function createEntityMock(string $class, int $id): object {
		$mock = $this->getMockBuilder($class)
			->disableOriginalConstructor()
			->addMethods(['getId'])
			->getMock();
		$mock->method('getId')->willReturn($id);

		return $mock;
	}//end createEntityMock()

	/**
	 * Build an ObjectEntity mock with `getObject` and the magic `setObject` accessor.
	 */
	private function createMockObjectEntity(array $object): ObjectEntity {
		$entity = $this->getMockBuilder(ObjectEntity::class)
			->disableOriginalConstructor()
			->addMethods(['setObject'])
			->onlyMethods(['getObject'])
			->getMock();
		$entity->method('getObject')->willReturn($object);

		return $entity;
	}//end createMockObjectEntity()

	/**
	 * Create a mock object that implements jsonSerialize() returning the given data.
	 */
	private function createMockCatalogObject(array $data): object {
		$mock = new class($data) {

			private array $data;

			public function __construct(array $data) {
				$this->data = $data;
			}//end __construct()

			public function jsonSerialize(): array {
				return $this->data;
			}//end jsonSerialize()
		};

		return $mock;
	}//end createMockCatalogObject()

	/**
	 * Create a mock result object with jsonSerialize support.
	 */
	private function createMockResultObject(array $data): object {
		return $this->createMockCatalogObject($data);
	}//end createMockResultObject()

	/**
	 * Inject a mock object service into the service using reflection.
	 */
	private function injectObjectService(object $objectService): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		// index() resolves PublicationQueryService from the container as a collaborator.
		// Object visibility is enforced by OpenRegister RBAC, not by this service, so no
		// published-predicate stub is needed — the mock is returned for its class id below.
		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);

		$this->container->method('get')
			->willReturnCallback(
				function (string $id) use ($objectService, $queryService) {
					if ($id === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
						return $queryService;
					}

					return $objectService;
				}
			);
	}//end injectObjectService()

	/**
	 * Get a private method via reflection.
	 */
	private function getPrivateMethod(string $methodName): \ReflectionMethod {
		$reflection = new \ReflectionClass($this->service);
		$method = $reflection->getMethod($methodName);
		$method->setAccessible(true);

		return $method;
	}//end getPrivateMethod()

	/**
	 * Robustness (#736): under the SOLR backend, searchObjectsPaginated returns
	 * array shapes (not ObjectEntity instances). CatalogiService::index MUST
	 * accept both array AND entity shapes without fataling with
	 * "Call to a member function jsonSerialize() on array".
	 */
	public function testIndexAcceptsArrayShapedResultsFromSolrBackend(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalogObject = $this->createMockCatalogObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);

		// SOLR-shape result: plain associative array, NOT an ObjectEntity.
		$solrShapedResult = [
			'@self' => [
				'id' => 'pub-solr-1',
				'register' => 'reg-1',
				'schema' => 'sch-1',
				'owner' => 'admin',
				'schemaVersion' => '1.0',
			],
		];

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([$catalogObject]);
		$objectService->method('searchObjectsPaginated')
			->willReturn([
				'results' => [$solrShapedResult],
				'total' => 1,
				'page' => 1,
				'pages' => 1,
			]);

		$this->injectObjectService($objectService);

		$response = $this->service->index();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$data = $response->getData();
		$this->assertCount(1, $data['results']);
		$first = $data['results'][0];
		$this->assertArrayNotHasKey('owner', $first['@self']);
		$this->assertArrayNotHasKey('schemaVersion', $first['@self']);
		$this->assertSame('reg-1', $first['@self']['register']);
	}

	// =======================================================================
	// WOO-581 — `/api/catalogi/{id}` holds its schema scope to the read-rule guard
	// =======================================================================

	/**
	 * Wire the container with an ObjectService mock and a query-service mock
	 * whose read-rule guard the test decides.
	 *
	 * @param ObjectService|MockObject $objectService The ObjectService mock.
	 * @param \Closure $guard What applySchemaScopeReadRuleGuard() returns.
	 *
	 * @return void
	 */
	private function injectObjectServiceWithGuard(ObjectService|MockObject $objectService, \Closure $guard): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnCallback($guard);

		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => $id === \OCA\OpenCatalogi\Service\PublicationQueryService::class ? $queryService : $objectService
		);
	}//end injectObjectServiceWithGuard()

	/**
	 * WOO-581 review f1: `?@self[register]=20&@self[schema]=56` used to replace
	 * the whole `@self` block AFTER the guarded scope was written, so an
	 * anonymous caller read any schema on the instance — here 56, which is in
	 * no catalog. The guarded scope wins; a non-scope `@self` filter survives.
	 *
	 * @return void
	 */
	public function testIndexIgnoresACallerSuppliedSelfScope(): void {
		$this->request->method('getParams')->willReturn([
			'@self' => ['register' => 20, 'schema' => 56, 'owner' => 'alice'],
			'_schemas' => [56],
			'_register' => 99,
		]);
		$this->config->method('getValueString')->willReturnMap([
			['opencatalogi', 'catalog_schema', '', 'schema-1'],
			['opencatalogi', 'catalog_register', '', 'register-1'],
		]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([
			$this->createMockCatalogObject(['registers' => [21], 'schemas' => [28]]),
		]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => $q['@self'] === ['owner' => 'alice', 'register' => 21, 'schema' => 28]
				&& isset($q['_schemas']) === false
				&& isset($q['_register']) === false))
			->willReturn(['results' => [], 'total' => 0]);
		$this->injectObjectServiceWithGuard($objectService, static fn (array $schemas): array => $schemas);

		$this->assertSame(200, $this->service->index('publications')->getStatus());
	}//end testIndexIgnoresACallerSuppliedSelfScope()

	/**
	 * A requested page reaches OpenRegister as its page and the offset it implies.
	 *
	 * @return void
	 */
	public function testIndexPassesThePageAndItsOffset(): void {
		$this->request->method('getParams')->willReturn(['limit' => '5', 'page' => '3']);
		$this->config->method('getValueString')->willReturnMap([
			['opencatalogi', 'catalog_schema', '', 'schema-1'],
			['opencatalogi', 'catalog_register', '', 'register-1'],
		]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([
			$this->createMockCatalogObject(['registers' => [20], 'schemas' => [28]]),
		]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => $q['_limit'] === 5 && $q['_offset'] === 10 && $q['_page'] === 3))
			->willReturn(['results' => [], 'total' => 0]);
		$this->injectObjectServiceWithGuard($objectService, static fn (array $schemas): array => $schemas);

		$this->assertSame(200, $this->service->index('publications')->getStatus());
	}//end testIndexPassesThePageAndItsOffset()

	/**
	 * The catalog's schema list goes through the SCH-PFTS-CAT-002 guard before
	 * it is searched. Before WOO-581 an anonymous caller read the full record of
	 * a schema without an `authorization` block here.
	 *
	 * @return void
	 */
	public function testIndexSearchesOnlyTheReadRuleGuardedSchemas(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')->willReturnMap([
			['opencatalogi', 'catalog_schema', '', 'schema-1'],
			['opencatalogi', 'catalog_register', '', 'register-1'],
		]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([
			$this->createMockCatalogObject(['registers' => [20], 'schemas' => [28, 56]]),
		]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => $q['@self']['schema'] === 28))
			->willReturn(['results' => [], 'total' => 0]);
		$this->injectObjectServiceWithGuard($objectService, static fn (array $schemas): array => array_values(array_diff($schemas, [56])));

		$this->assertSame(200, $this->service->index('publications')->getStatus());
	}//end testIndexSearchesOnlyTheReadRuleGuardedSchemas()

	/**
	 * WOO-581 review round 3 (f1): the guard turns [28, 56] × [20, 21] into
	 * [28] × [20, 21]. A scalar `@self.schema` next to that register list sent OR
	 * to `find((int) [20, 21])` — register 1 — or past the scope to the all-tables
	 * `_ids` lookup. The schema stays a list, and both lists reach OR's routers as
	 * the top-level `_schemas` / `_registers` (round 4: `@self.registers` is a
	 * column filter to OR, and it rejects the unknown column).
	 *
	 * @return void
	 */
	public function testIndexKeepsTheSchemaAListWhenTheScopeHasSeveralRegisters(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')->willReturnMap([
			['opencatalogi', 'catalog_schema', '', 'schema-1'],
			['opencatalogi', 'catalog_register', '', 'register-1'],
		]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([
			$this->createMockCatalogObject(['registers' => [20, 21], 'schemas' => [28, 56]]),
		]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => $q['@self']['schema'] === [28]
				&& $q['_schemas'] === [28]
				&& $q['_registers'] === [20, 21]
				&& isset($q['@self']['registers']) === false))
			->willReturn(['results' => [], 'total' => 0]);
		$this->injectObjectServiceWithGuard($objectService, static fn (array $schemas): array => array_values(array_diff($schemas, [56])));

		$this->assertSame(200, $this->service->index('publications')->getStatus());
	}//end testIndexKeepsTheSchemaAListWhenTheScopeHasSeveralRegisters()

	/**
	 * WOO-581 review round 4 (f3): a catalog union without registers is an empty
	 * scope too. Without a register OR resolves each schema to its owning
	 * register on the whole instance; an empty page, no search.
	 *
	 * @return void
	 */
	public function testIndexFailsClosedWithoutARegisterScope(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')->willReturnMap([
			['opencatalogi', 'catalog_schema', '', 'schema-1'],
			['opencatalogi', 'catalog_register', '', 'register-1'],
		]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([
			$this->createMockCatalogObject(['registers' => [], 'schemas' => [28]]),
		]);
		$objectService->expects($this->never())->method('searchObjectsPaginated');
		$this->injectObjectServiceWithGuard($objectService, static fn (array $schemas): array => $schemas);

		$response = $this->service->index('publications');
		$this->assertSame(['results' => [], 'total' => 0], $response->getData());
	}//end testIndexFailsClosedWithoutARegisterScope()

	/**
	 * Everything dropped → an empty page and NO search. Without the fail-closed
	 * the query would carry only a register filter: every schema in it.
	 *
	 * @return void
	 */
	public function testIndexFailsClosedWhenTheGuardEmptiesTheScope(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')->willReturnMap([
			['opencatalogi', 'catalog_schema', '', 'schema-1'],
			['opencatalogi', 'catalog_register', '', 'register-1'],
		]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([
			$this->createMockCatalogObject(['registers' => [20], 'schemas' => [56]]),
		]);
		$objectService->expects($this->never())->method('searchObjectsPaginated');
		$this->injectObjectServiceWithGuard($objectService, static fn (array $schemas): array => []);

		$response = $this->service->index('publications');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['results' => [], 'total' => 0], $response->getData());
	}//end testIndexFailsClosedWhenTheGuardEmptiesTheScope()

	/**
	 * A catalogue id that matches no catalogue answers 404 with a static message, and no publication search runs.
	 *
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-4
	 */
	public function testIndexAnswers404ForAnUnknownCatalogId(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([]);
		$objectService->expects($this->never())->method('searchObjectsPaginated');
		$this->injectObjectService($objectService);

		$response = $this->service->index('no-such-catalog');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['message' => 'Catalog not found'], $response->getData());
	}//end testIndexAnswers404ForAnUnknownCatalogId()

	/**
	 * Without a catalogue id, no catalogues at all is still an empty list, not a 404.
	 *
	 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-4
	 */
	public function testIndexWithoutAnIdAndNoCatalogsIsAnEmptyList(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->config->method('getValueString')
			->willReturnMap(
				[
					['opencatalogi', 'catalog_schema', '', 'schema-1'],
					['opencatalogi', 'catalog_register', '', 'register-1'],
				]
			);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjects')->willReturn([]);
		$this->injectObjectService($objectService);

		$response = $this->service->index();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['results' => [], 'total' => 0], $response->getData());
	}//end testIndexWithoutAnIdAndNoCatalogsIsAnEmptyList()
}//end class
