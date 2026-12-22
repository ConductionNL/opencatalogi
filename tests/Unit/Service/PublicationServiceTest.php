<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DirectoryService;
use OCA\OpenCatalogi\Service\DownloadService;
use OCA\OpenCatalogi\Service\Publication\CumulativeOrdering;
use OCA\OpenCatalogi\Service\PublicationService;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;

class PublicationServiceTest extends TestCase {
	private IAppConfig|MockObject $config;
	private IRequest|MockObject $request;
	private ContainerInterface|MockObject $container;
	private IAppManager|MockObject $appManager;
	private DirectoryService|MockObject $directoryService;

	private DownloadService|MockObject $downloadService;
	private IURLGenerator|MockObject $urlGenerator;
	private IUserSession|MockObject $userSession;
	private PublicationService $service;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->request = $this->createMock(IRequest::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->directoryService = $this->createMock(DirectoryService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->userSession = $this->createMock(IUserSession::class);

		// Default to an anonymous (logged-out) session so every pre-existing test in
		// this file keeps asserting the historical stripped envelope without change.
		$this->userSession->method('getUser')->willReturn(null);

		$this->downloadService = $this->createMock(DownloadService::class);

		$this->service = new PublicationService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->directoryService,
			$this->downloadService,
			$this->userSession,
		);
	}

	/**
	 * Stub a CONFIGURED catalog scope — the normal state of a live instance.
	 *
	 * PublicationService now refuses to query when `catalog_register` or
	 * `catalog_schema` is empty (hydra gate-50, fail closed). A fixture that
	 * left both at '' while also stubbing searchObjects() to return a catalog
	 * described a state OpenRegister cannot produce: an empty register/schema
	 * is captured by `??` as a *present* filter, `find((int) '')` resolves
	 * nothing, and MagicMapper returns an empty result — so the catalog those
	 * fixtures handed back could never have been found. Configuring the scope
	 * makes them model a reachable state instead.
	 *
	 * MUST be the FIRST getValueString stub registered on $this->config:
	 * PHPUnit evaluates matchers in registration order and the first match
	 * wins, so a later stub on the same method never fires.
	 *
	 * @return void
	 */
	private function mockConfiguredCatalogScope(): void {
		$this->config->method('getValueString')
			->willReturnCallback(
				static function (string $app, string $key, string $default = ''): string {
					return match ($key) {
						'catalog_register' => 'catalog-register-1',
						'catalog_schema' => 'catalog-schema-1',
						default => '',
					};
				}
			);
	}

	// -----------------------------------------------------------------------
	// Helper: create a mock ObjectService
	// -----------------------------------------------------------------------

	private function createObjectServiceMock(): MockObject {
		return $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
	}

	/**
	 * Set up the container to return the given mock when ObjectService is requested.
	 *
	 * Also sets up a PublicationQueryService stub that confirms any UUID is in catalog
	 * scope (findObjectLocation returns a valid location). Object visibility itself is
	 * enforced by OpenRegister RBAC, not by this service, so there is no published
	 * predicate to stub. This lets these tests focus on their domain behaviour.
	 */
	private function mockObjectServiceAvailable(MockObject $objectService): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		// The index/search/aggregate paths resolve PublicationQueryService from the
		// container as a collaborator. Visibility is enforced by OpenRegister RBAC, not by
		// an app-side predicate, so only the catalog-scope helper needs stubbing here.
		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);

		// isObjectInCatalogScope() calls findObjectLocation() on the QueryService.
		// Return a valid location so the scope check passes for all UUIDs in these tests.
		$queryService->method('findObjectLocation')
			->willReturn(['register' => 1, 'schema' => 1]);

		// setObjectServiceContext() now also calls getCatalogFilters() (via getObjectService())
		// and findObjectLocation() on the QueryService. The getCatalogFilters path calls
		// searchObjects(); that return value is set per-test, but if it returns empty the
		// scope check falls back to findObjectLocation (mocked above). The IDBConnection
		// mock is kept for any legacy code paths that might still reach it.
		$emptyResult = $this->createMock(\OCP\DB\IResult::class);
		$emptyResult->method('fetch')->willReturn(false);
		$emptyResult->method('closeCursor')->willReturn(true);
		$db = $this->createMock(\OCP\IDBConnection::class);
		$db->method('executeQuery')->willReturn($emptyResult);
		$db->method('quote')->willReturn("''");

		$this->container->method('get')
			->willReturnCallback(
				function (string $id) use ($objectService, $queryService, $db) {
					if ($id === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
						return $queryService;
					}

					if ($id === \OCP\IDBConnection::class) {
						return $db;
					}

					return $objectService;
				}
			);
	}

	/**
	 * Set up the container to return the given mock when FileService is requested.
	 */
	private function mockFileServiceAvailable(MockObject $fileService): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);
		$this->container->method('get')
			->with('OCA\OpenRegister\Service\FileService')
			->willReturn($fileService);
	}

	/**
	 * Helper to make OpenRegister not installed.
	 */
	private function mockOpenRegisterNotInstalled(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['files', 'activity']);
	}

	/**
	 * Helper to create a mock file service.
	 */
	private function createFileServiceMock(): MockObject {
		return $this->createMock(\OCA\OpenRegister\Service\FileService::class);
	}

	/**
	 * Helper to create a serializable mock object for catalog/publication results.
	 *
	 * Uses a real ObjectEntity partial mock so that:
	 * - jsonSerialize() returns the given data
	 * - __call magic (getRelations, getUuid, etc.) works via setters
	 * - instanceof Entity checks pass
	 */
	private function createSerializableObject(array $data): \OCA\OpenRegister\Db\ObjectEntity {
		$obj = $this->getMockBuilder(\OCA\OpenRegister\Db\ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['jsonSerialize'])
			->getMock();
		$obj->method('jsonSerialize')->willReturn($data);
		if (isset($data['uuid'])) {
			$obj->setUuid($data['uuid']);
		}
		if (isset($data['relations'])) {
			$obj->setRelations($data['relations']);
		}
		return $obj;
	}

	// =======================================================================
	// getObjectService()
	// =======================================================================

	public function testGetObjectServiceWhenAvailable(): void {
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);
		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($objectService);

		$result = $this->service->getObjectService();
		$this->assertSame($objectService, $result);
	}

	public function testGetObjectServiceThrowsWhenNotInstalled(): void {
		$this->mockOpenRegisterNotInstalled();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');
		$this->service->getObjectService();
	}

	// =======================================================================
	// getFileService()
	// =======================================================================

	public function testGetFileServiceWhenAvailable(): void {
		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);
		$this->container->method('get')
			->with('OCA\OpenRegister\Service\FileService')
			->willReturn($fileService);

		$result = $this->service->getFileService();
		$this->assertSame($fileService, $result);
	}

	public function testGetFileServiceThrowsWhenNotInstalled(): void {
		$this->mockOpenRegisterNotInstalled();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');
		$this->service->getFileService();
	}

	// =======================================================================
	// getAvailableRegisters() / getAvailableSchemas()
	// =======================================================================

	public function testGetAvailableRegistersDefaultEmpty(): void {
		$this->assertSame([], $this->service->getAvailableRegisters());
	}

	public function testGetAvailableSchemasDefaultEmpty(): void {
		$this->assertSame([], $this->service->getAvailableSchemas());
	}

	// =======================================================================
	// getCatalogFilters()
	// =======================================================================

	public function testGetCatalogFiltersExtractsRegistersAndSchemas(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog1 = $this->createSerializableObject([
			'registers' => ['reg-a', 'reg-b'],
			'schemas' => ['sch-x', 'sch-y'],
		]);
		$catalog2 = $this->createSerializableObject([
			'registers' => ['reg-b', 'reg-c'],
			'schemas' => ['sch-y', 'sch-z'],
		]);

		$objectService->method('searchObjects')->willReturn([$catalog1, $catalog2]);

		$result = $this->service->getCatalogFilters();

		$this->assertArrayHasKey('registers', $result);
		$this->assertArrayHasKey('schemas', $result);
		// Should deduplicate
		$this->assertContains('reg-a', $result['registers']);
		$this->assertContains('reg-b', $result['registers']);
		$this->assertContains('reg-c', $result['registers']);
		$this->assertContains('sch-x', $result['schemas']);
		$this->assertContains('sch-y', $result['schemas']);
		$this->assertContains('sch-z', $result['schemas']);
	}

	/**
	 * The catalog register/schema pair scopes every publication query, so an
	 * unconfigured instance must REFUSE rather than search.
	 *
	 * These three tests are the load-bearing proof for hydra gate-50: they set
	 * the restrictive value and watch the restrictive branch be taken. The
	 * assertion that carries the weight is `never()` on searchObjects() —
	 * the permissive path reaches the object service, the refusing path
	 * cannot. Asserting only the empty return would pass either way, because a
	 * search that resolves nothing also returns empty.
	 *
	 * @dataProvider provideUnconfiguredCatalogScopes
	 *
	 * @param string $schema The configured catalog_schema value.
	 * @param string $register The configured catalog_register value.
	 *
	 * @return void
	 */
	public function testGetCatalogFiltersRefusesWhenScopeUnconfigured(string $schema, string $register): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', $schema],
				['opencatalogi', 'catalog_register', '', $register],
			]);

		// The refusal is the point: no query may be issued at all.
		$objectService->expects($this->never())->method('searchObjects');
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$result = $this->service->getCatalogFilters();

		$this->assertSame(['registers' => [], 'schemas' => []], $result);
		$this->assertSame([], $this->service->getAvailableRegisters());
		$this->assertSame([], $this->service->getAvailableSchemas());
	}

	/**
	 * Every way the catalog scope can be incomplete.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provideUnconfiguredCatalogScopes(): array {
		return [
			'neither configured' => ['', ''],
			'register missing' => ['schema-1', ''],
			'schema missing' => ['', 'register-1'],
		];
	}

	public function testGetCatalogFiltersBySpecificCatalogId(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-specific'],
			'schemas' => ['sch-specific'],
		]);
		$catalog->setRegister('register-1');
		$catalog->setSchema('schema-1');

		// searchObjects returns all, but find returns the specific one
		$objectService->method('searchObjects')->willReturn([]);
		$objectService->expects($this->once())->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'catalog-42',
				'_extend' => [],
				'files' => false,
				'register' => 'register-1',
				'schema' => 'schema-1',
			]))
			->willReturn($catalog);

		$result = $this->service->getCatalogFilters('catalog-42');

		$this->assertSame(['reg-specific'], $result['registers']);
		$this->assertSame(['sch-specific'], $result['schemas']);
	}

	/**
	 * An object outside the catalog register or schema does not act as a catalog.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provideObjectsOutsideTheCatalogSchema(): array {
		return [
			'other schema' => ['register-1', 'schema-2'],
			'other register' => ['register-2', 'schema-1'],
			'other register and schema' => ['register-2', 'schema-2'],
		];
	}

	/**
	 * @dataProvider provideObjectsOutsideTheCatalogSchema
	 */
	public function testGetCatalogFiltersIgnoresAnObjectOutsideTheCatalogSchema(string $register, string $schema): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$other = $this->createSerializableObject([
			'registers' => ['reg-other'],
			'schemas' => ['sch-other'],
		]);
		$other->setRegister($register);
		$other->setSchema($schema);

		$objectService->method('searchObjects')->willReturn([]);
		$objectService->method('find')->willReturn($other);

		$result = $this->service->getCatalogFilters('not-a-catalog');

		$this->assertSame(['registers' => [], 'schemas' => []], $result);
		$this->assertSame([], $this->service->getAvailableRegisters());
		$this->assertSame([], $this->service->getAvailableSchemas());
	}

	public function testGetCatalogFiltersIsEmptyWhenTheCatalogIsNotFound(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$objectService->method('searchObjects')->willReturn([]);
		$objectService->method('find')->willReturn(null);

		$this->assertSame(['registers' => [], 'schemas' => []], $this->service->getCatalogFilters('missing'));
	}

	public function testIndexWithAnObjectOutsideTheCatalogSchemaFindsNothing(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$other = $this->createSerializableObject([
			'registers' => ['reg-other'],
			'schemas' => ['sch-other'],
		]);
		$other->setRegister('register-9');
		$other->setSchema('schema-9');

		$objectService->method('searchObjects')->willReturn([]);
		$objectService->method('find')->willReturn($other);
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->index('not-a-catalog');
		$this->assertSame(['results' => [], 'facets' => [], 'total' => 0], $response->getData());
	}

	public function testGetCatalogFiltersCachesResults(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-cached'],
			'schemas' => ['sch-cached'],
		]);
		$objectService->expects($this->once())
			->method('searchObjects')
			->willReturn([$catalog]);

		// Call twice — searchObjects should only be called once
		$result1 = $this->service->getCatalogFilters();
		$result2 = $this->service->getCatalogFilters();

		$this->assertSame($result1, $result2);
	}

	public function testGetCatalogFiltersUpdatesAvailableRegistersAndSchemas(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1', 'reg-2'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->service->getCatalogFilters();

		$this->assertSame(['reg-1', 'reg-2'], array_values($this->service->getAvailableRegisters()));
		$this->assertSame(['sch-1'], array_values($this->service->getAvailableSchemas()));
	}

	public function testGetCatalogFiltersHandlesEmptyCatalogs(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')->willReturn('');
		$objectService->method('searchObjects')->willReturn([]);

		$result = $this->service->getCatalogFilters();

		$this->assertSame([], $result['registers']);
		$this->assertSame([], $result['schemas']);
	}

	public function testGetCatalogFiltersHandlesCatalogWithoutRegistersOrSchemas(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')->willReturn('');

		$catalog = $this->createSerializableObject([
			'title' => 'Empty catalog',
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$result = $this->service->getCatalogFilters();

		$this->assertSame([], $result['registers']);
		$this->assertSame([], $result['schemas']);
	}

	// =======================================================================
	// index()
	// =======================================================================

	public function testIndexReturnsJsonResponse(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-1', 'title' => 'Test'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$resultObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->index();
		$this->assertInstanceOf(JSONResponse::class, $response);

		$data = json_decode($response->render(), true);
		$this->assertArrayHasKey('results', $data);
		$this->assertCount(1, $data['results']);
	}

	public function testIndexWithCatalogId(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$catalog->setRegister('register-1');
		$catalog->setSchema('schema-1');
		$objectService->method('searchObjects')->willReturn([]);
		$objectService->method('find')
			->willReturn($catalog);

		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->index('catalog-99');
		$this->assertInstanceOf(JSONResponse::class, $response);
	}

	public function testIndexWithCustomParams(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() fails closed
		// before any parameter reaches the search (WOO-581), and this test would
		// assert nothing.
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => ($q['_limit'] ?? null) === 5 && ($q['_page'] ?? null) === 2))
			->willReturn([
				'results' => [],
				'total' => 0,
			]);

		$customParams = ['_limit' => 5, '_page' => 2];
		$response = $this->service->index(null, $customParams);

		$this->assertInstanceOf(JSONResponse::class, $response);
	}

	public function testIndexReturns400OnInvalidArgument(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		// Request asks for a register not in the catalog context
		$this->request->method('getParams')->willReturn([
			'@self' => ['register' => 'invalid-register'],
		]);

		$response = $this->service->index();
		$this->assertInstanceOf(JSONResponse::class, $response);

		$data = json_decode($response->render(), true);
		$this->assertArrayHasKey('error', $data);
		$this->assertSame(400, $response->getStatus());
	}

	public function testIndexReturns400OnInvalidSchema(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->request->method('getParams')->willReturn([
			'@self' => ['schema' => 'invalid-schema'],
		]);

		$response = $this->service->index();
		$this->assertSame(400, $response->getStatus());
	}

	// =======================================================================
	// show()
	// =======================================================================

	public function testShowReturnsObjectWhenFound(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// Provide a minimal catalog so getCatalogFilters() resolves a non-empty scope and
		// the #855 catalog-scope gate in show() passes.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectEntity = $this->createSerializableObject(['id' => 'pub-1', 'title' => 'Found Publication']);
		$objectService->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'pub-1',
				'_extend' => [],
			]))
			->willReturn($objectEntity);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->show('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);

		$data = json_decode($response->render(), true);
		$this->assertSame('pub-1', $data['id']);
		$this->assertSame('Found Publication', $data['title']);
	}

	public function testShowReturns404WhenNotFound(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// In catalog scope, so the 404 asserted below is the one raised by find() and not
		// the #855 scope refusal — the two are deliberately indistinguishable to a caller,
		// which means a fixture without this stub would pass for the wrong reason.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectService->expects($this->once())
			->method('find')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->show('nonexistent');
		$this->assertSame(404, $response->getStatus());

		$data = json_decode($response->render(), true);
		$this->assertSame('Not Found', $data['error']);
	}

	public function testShowWithExtendParameter(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// In catalog scope, so show() reaches the extend handling under test.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectEntity = $this->createSerializableObject(['id' => 'pub-1']);
		$objectService->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'pub-1',
				'_extend' => ['@self.files'],
			]))
			->willReturn($objectEntity);

		$this->request->method('getParams')->willReturn([
			'extend' => ['@self.files', 'invalid_no_prefix', '@selfish'],
		]);

		$response = $this->service->show('pub-1');
		// Asserting the status, not merely the response class: a 404 is also a
		// JSONResponse, so the class assertion alone cannot tell a served object from a
		// refusal and would keep passing if this test stopped reaching show()'s body.
		$this->assertSame(200, $response->getStatus());
	}

	public function testShowWithExtendAsString(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// In catalog scope, so show() reaches the string-to-array normalisation under test.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectEntity = $this->createSerializableObject(['id' => 'pub-1']);
		$objectService->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'pub-1',
				'_extend' => ['@self.metadata'],
			]))
			->willReturn($objectEntity);

		$this->request->method('getParams')->willReturn([
			'extend' => '@self.metadata',
		]);

		$response = $this->service->show('pub-1');
		$this->assertSame(200, $response->getStatus());
	}

	public function testShowCapsTheExtendListAtFiveDistinctEntries(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);

		$objectService->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'pub-1',
				'_extend' => ['@self.a', '@self.b', '@self.c', '@self.d', '@self.e'],
			]))
			->willReturn($this->createSerializableObject(['id' => 'pub-1']));

		$this->request->method('getParams')->willReturn([
			'extend' => ['@self.a', '@self.a', '@self.b', '@self.c', '@self.d', '@self.e', '@self.f'],
		]);

		$this->assertSame(200, $this->service->show('pub-1')->getStatus());
	}

	public function testShowFiltersNonSelfExtend(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// In catalog scope, so show() reaches the '@self.' allowlist under test.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		// After filtering, only @self.files should remain; 'other.field' is stripped
		$objectEntity = $this->createSerializableObject(['id' => 'pub-1']);
		$objectService->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'pub-1',
				'_extend' => ['@self.files'],
			]))
			->willReturn($objectEntity);

		$this->request->method('getParams')->willReturn([
			'extend' => ['@self.files', 'other.field'],
		]);

		$response = $this->service->show('pub-1');
		$this->assertSame(200, $response->getStatus());
	}

	/**
	 * Build a service whose catalog scope is configured but does NOT contain the object.
	 *
	 * This is the shape of the #855 exposure: a UUID that exists somewhere on the
	 * instance (another app's register) while the configured catalogs cover a different
	 * (register x schema) set, so findObjectLocation() cannot place it.
	 *
	 * @param MockObject $objectService The ObjectService mock to wire into the container.
	 *
	 * @return void
	 */
	private function mockObjectOutsideCatalogScope(MockObject $objectService): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		// A real, non-empty catalog scope — so the refusal cannot be attributed to an
		// unconfigured instance.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		// The UUID cannot be located within that scope.
		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(null);

		$this->container->method('get')
			->willReturnCallback(
				function (string $id) use ($objectService, $queryService) {
					if ($id === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
						return $queryService;
					}

					return $objectService;
				}
			);
	}

	/**
	 * show() must refuse a UUID outside the configured catalog scope (#855).
	 *
	 * find() is called with no register and no schema, so OpenRegister falls back to
	 * findAcrossAllMagicTables() and resolves the UUID in any register on the instance.
	 * The assertion that find() is never reached is the load-bearing one: a 404 produced
	 * after the lookup would still have read the foreign object.
	 */
	public function testShowRefusesObjectOutsideCatalogScope(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectOutsideCatalogScope($objectService);

		// Registered before the call, so it observes it (an expectation set afterwards
		// counts zero invocations and passes vacuously).
		$objectService->expects($this->never())->method('find');

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->show('foreign-object-uuid');

		$this->assertSame(404, $response->getStatus());
		$data = json_decode($response->render(), true);
		$this->assertSame('Not Found', $data['error']);
	}

	// =======================================================================
	// attachments()
	// =======================================================================

	public function testAttachmentsReturnsFormattedFiles(): void {
		$this->mockConfiguredCatalogScope();
		// Need to set up both ObjectService and FileService via container
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		// QueryService mock: confirm the object is in catalog scope so the C-1/C-3 scope
		// gate passes. Object visibility is enforced by OpenRegister RBAC, not here.
		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);

		// Provide a minimal catalog so getCatalogFilters() resolves a non-empty scope.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}
				return null;
			});

		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));

		$formattedData = [
			'results' => [['name' => 'file1.pdf']],
			'total' => 1,
		];
		$fileService->method('getFiles')->willReturn([['raw-file']]);
		$fileService->method('formatFiles')->willReturn($formattedData);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->attachments('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);

		$data = json_decode($response->render(), true);
		$this->assertArrayHasKey('results', $data);
	}

	/**
	 * A publication held here answers with its own attachments and no peer is asked.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testFederatedAttachmentsOfALocalPublicationStayLocal(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);
		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				return match ($class) {
					'OCA\OpenRegister\Service\ObjectService' => $objectService,
					'OCA\OpenRegister\Service\FileService' => $fileService,
					\OCA\OpenCatalogi\Service\PublicationQueryService::class => $queryService,
					default => null,
				};
			});
		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));
		$fileService->method('getFiles')->willReturn([['raw-file']]);
		$fileService->method('formatFiles')->willReturn(['results' => [['name' => 'local.pdf']], 'total' => 1]);
		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->expects($this->never())->method('getRemoteAttachments');

		$response = $this->service->getFederatedAttachments('pub-1');

		$this->assertSame(200, $response->getStatus());
		// Each attachment carries its position (REQ-PDP-001).
		$this->assertSame(['results' => [['name' => 'local.pdf', 'position' => 1]], 'total' => 1], $response->getData());
	}

	/**
	 * The public and the federation attachment lists answer in the officer's order, with positions.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-an-officer-orders-a-publication-s-documents-and-the-public-list-keeps-that-order-req-pdp-001
	 */
	public function testAttachmentsFollowTheStoredOrderOnBothRoutes(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);
		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				return match ($class) {
					'OCA\OpenRegister\Service\ObjectService' => $objectService,
					'OCA\OpenRegister\Service\FileService' => $fileService,
					\OCA\OpenCatalogi\Service\PublicationQueryService::class => $queryService,
					default => null,
				};
			});
		$objectService->method('find')->willReturn(
			$this->createSerializableObject(['id' => 'pub-1', 'attachmentOrder' => ['12', '13', '11']])
		);

		$files = [];
		foreach ([[11, 'Bijlage 2', 100], [12, 'Besluit', 200], [13, 'Bijlage 1', 300]] as [$id, $name, $uploaded]) {
			$file = $this->createMock(\OCP\Files\File::class);
			$file->method('getId')->willReturn($id);
			$file->method('getName')->willReturn($name);
			$file->method('getUploadTime')->willReturn($uploaded);
			$files[] = $file;
		}
		$fileService->method('getFiles')->willReturn($files);
		// The formatter keeps the order it is given, as OpenRegister's does, and pages from offset 0.
		$fileService->method('formatFiles')->willReturnCallback(
			static fn (array $nodes): array => [
				'results' => array_map(static fn ($node): array => ['title' => $node->getName()], $nodes),
				'total' => count($nodes),
				'offset' => 0,
			]
		);
		$this->request->method('getParams')->willReturn([]);

		foreach ([$this->service->attachments('pub-1'), $this->service->getFederatedAttachments('pub-1')] as $response) {
			$this->assertSame(200, $response->getStatus());
			$results = $response->getData()['results'];
			$this->assertSame(['Besluit', 'Bijlage 1', 'Bijlage 2'], array_column($results, 'title'));
			$this->assertSame([1, 2, 3], array_column($results, 'position'));
		}
	}

	/**
	 * A publication not held here is read from the instance that holds it.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testFederatedAttachmentsOfARemotePublicationComeFromItsSource(): void {
		$files = [
			['id' => 'f1', 'downloadUrl' => 'https://peer.example.org/dav/f1', 'source' => ['instance' => 'https://peer.example.org']],
			['id' => 'f2', 'downloadUrl' => 'https://peer.example.org/dav/f2', 'source' => ['instance' => 'https://peer.example.org']],
		];
		$this->directoryService->expects($this->once())
			->method('getRemoteAttachments')
			->with('remote-1', ['timeout' => 10, 'query_params' => ['timeout' => '10']])
			->willReturn(['results' => $files, 'source' => ['peer.example.org' => 'https://peer.example.org/x']]);

		$response = $this->service->getFederatedAttachments('remote-1', ['timeout' => '10']);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(
			['results' => $files, 'total' => 2, 'page' => 1, 'pages' => 1, 'sources' => ['peer.example.org' => 'https://peer.example.org/x']],
			$response->getData()
		);
	}

	/**
	 * Without a reachable source the answer is a 404 that says so.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testFederatedAttachmentsWithoutAReachableSourceAre404(): void {
		$this->directoryService->method('getRemoteAttachments')->willReturn(null);

		$response = $this->service->getFederatedAttachments('remote-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Not Found: no reachable source holds this publication'], $response->getData());
	}

	/**
	 * A failing peer lookup is a 404 too, not an error page.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testFederatedAttachmentsTreatAFailingLookupAsUnreachable(): void {
		$this->directoryService->method('getRemoteAttachments')->willThrowException(new RuntimeException('directory down'));

		$this->assertSame(404, $this->service->getFederatedAttachments('remote-1')->getStatus());
	}

	/**
	 * A peer asking with _aggregate=false gets the local answer and no fan-out.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testFederatedAttachmentsWithoutAggregationNeverAskPeers(): void {
		$this->directoryService->expects($this->never())->method('getRemoteAttachments');

		$this->assertSame(404, $this->service->getFederatedAttachments('remote-1', ['_aggregate' => 'false'])->getStatus());
		$this->assertSame(404, $this->service->getFederatedAttachments('remote-1', ['_aggregate' => '0'])->getStatus());
	}

	/**
	 * Wire a scoped object service whose find() answers null (the caller may not read the object).
	 *
	 * @param MockObject $fileService The file service the container answers.
	 *
	 * @return void
	 */
	private function wireUnreadableObject(MockObject $fileService): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);
		$objectService->method('find')->willReturn(null);
		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}

				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}

				return $fileService;
			});
		$this->request->method('getParams')->willReturn([]);
	}

	public function testAttachmentsOfAnObjectTheCallerMayNotReadAre404AndListNoFiles(): void {
		$fileService = $this->createFileServiceMock();
		$fileService->expects($this->never())->method('getFiles');
		$this->wireUnreadableObject($fileService);

		$response = $this->service->attachments('pub-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Not Found'], $response->getData());
	}

	public function testDownloadOfAnObjectTheCallerMayNotReadIs404AndBuildsNoZip(): void {
		$fileService = $this->createFileServiceMock();
		$fileService->expects($this->never())->method('createObjectFilesZip');
		$this->wireUnreadableObject($fileService);

		$response = $this->service->download('pub-1');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Not Found'], $response->getData());
	}

	public function testAttachmentsReturns404OnDoesNotExist(): void {
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}
				return null;
			});

		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));
		$fileService->method('getFiles')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->attachments('pub-1');
		$this->assertSame(404, $response->getStatus());
	}

	public function testAttachmentsReturns500OnGenericException(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}
				return null;
			});

		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));
		$fileService->method('getFiles')
			->willThrowException(new \Exception('Something broke'));

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->attachments('pub-1');
		$this->assertSame(500, $response->getStatus());
	}

	// =======================================================================
	// download()
	// =======================================================================

	public function testDownloadReturns404OnDoesNotExist(): void {
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}

				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}

				return $fileService;
			});

		$fileService->method('createObjectFilesZip')
			->willThrowException(new DoesNotExistException('Not found'));

		$response = $this->service->download('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(404, $response->getStatus());
	}

	public function testDownloadReturns500OnGenericException(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}

				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}

				return $fileService;
			});

		$fileService->method('createObjectFilesZip')
			->willThrowException(new \Exception('ZIP creation failed'));

		$response = $this->service->download('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(500, $response->getStatus());

		$data = json_decode($response->render(), true);
		$this->assertArrayHasKey('error', $data);
	}

	// =======================================================================
	// uses()
	// =======================================================================

	public function testUsesReturnsEmptyWhenNoRelations(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// Provide a minimal catalog so getCatalogFilters() resolves a non-empty scope and
		// the #855 catalog-scope gate in uses() passes.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$pubObj = $this->createSerializableObject([
			'id' => 'pub-1',
			'relations' => [],
		]);
		$objectService->method('find')->willReturn($pubObj);

		$response = $this->service->uses('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);

		$data = json_decode($response->render(), true);
		$this->assertSame([], $data['results']);
		$this->assertSame(0, $data['total']);
		$this->assertSame(1, $data['page']);
		$this->assertSame(1, $data['pages']);
		$this->assertSame(['results' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'facets' => []], $data);
	}

	/**
	 * An object returned as an array has its relations read from `@self` first, then from the top level.
	 */
	public function testRelationsOfReadsAnArrayObjectFromSelfThenTheTopLevel(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'relationsOf');
		$method->setAccessible(true);

		$this->assertSame(['a'], $method->invoke($this->service, ['@self' => ['relations' => ['a']], 'relations' => ['b']]));
		$this->assertSame(['b'], $method->invoke($this->service, ['relations' => ['b']]));
		$this->assertSame([], $method->invoke($this->service, []));
		$this->assertSame(['c'], $method->invoke($this->service, $this->createSerializableObject(['relations' => ['c']])));
	}

	public function testUsesReturnsRelatedObjects(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$pubObj = $this->createSerializableObject([
			'id' => 'pub-1',
			'relations' => ['rel-1', 'rel-2'],
		]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);

		$relatedObj = $this->createSerializableObject([
			'@self' => ['id' => 'rel-1', 'title' => 'Related'],
		]);

		$objectService->method('find')->willReturn($pubObj);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$relatedObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->uses('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);
	}

	/**
	 * uses() answers 404 when an in-scope identifier resolves to nothing.
	 *
	 * The scope gate and this branch return the same body on purpose, so this test pins
	 * the branch that runs when the object really is inside the configured catalogs.
	 */
	public function testUsesReturns404WhenObjectNotFound(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectService->expects($this->once())->method('find')->willReturn(null);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->uses('pub-1');

		$this->assertSame(404, $response->getStatus());
		$data = json_decode($response->render(), true);
		$this->assertSame('Not Found', $data['error']);
	}

	/**
	 * uses() must refuse a UUID outside the configured catalog scope (#855).
	 *
	 * Unguarded, an existing foreign object answers 200 with an empty result set while a
	 * non-existent UUID answers 500 — a cross-register existence oracle.
	 */
	public function testUsesRefusesObjectOutsideCatalogScope(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectOutsideCatalogScope($objectService);

		$objectService->expects($this->never())->method('find');

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->uses('foreign-object-uuid');

		$this->assertSame(404, $response->getStatus());
		$data = json_decode($response->render(), true);
		$this->assertSame('Not Found', $data['error']);
	}

	// =======================================================================
	// used()
	// =======================================================================

	public function testUsedReturnsEmptyWhenNoRelations(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// Provide a minimal catalog so getCatalogFilters() resolves a non-empty scope and
		// the #855 catalog-scope gate in used() passes.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		// used() now calls find() first to enforce the published predicate. Return a
		// published object so the predicate check does not short-circuit the test.
		$pubObj = $this->createSerializableObject(['id' => 'pub-1']);
		$objectService->method('find')->willReturn($pubObj);
		$objectService->method('findByRelations')->willReturn([]);

		$response = $this->service->used('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);

		$data = json_decode($response->render(), true);
		$this->assertSame([], $data['results']);
		$this->assertSame(0, $data['total']);
		$this->assertSame(['results' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'facets' => []], $data);
	}

	public function testUsedReturnsReferencingObjects(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		// used() now calls find() first to enforce the published predicate. Return a
		// published object so the predicate check does not short-circuit the test.
		$pubObj = $this->createSerializableObject(['id' => 'pub-1']);
		$objectService->method('find')->willReturn($pubObj);

		$relObj = $this->createSerializableObject([
			'uuid' => 'ref-obj-1',
		]);
		$objectService->method('findByRelations')->willReturn([$relObj]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'ref-obj-1'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$resultObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->used('pub-1');
		$this->assertInstanceOf(JSONResponse::class, $response);
	}

	/**
	 * used() answers 404 when an in-scope identifier resolves to nothing.
	 */
	public function testUsedReturns404WhenObjectNotFound(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectService->expects($this->once())->method('find')->willReturn(null);
		$objectService->expects($this->never())->method('findByRelations');

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->used('pub-1');

		$this->assertSame(404, $response->getStatus());
		$data = json_decode($response->render(), true);
		$this->assertSame('Not Found', $data['error']);
	}

	/**
	 * used() must refuse a UUID outside the configured catalog scope (#855).
	 */
	public function testUsedRefusesObjectOutsideCatalogScope(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectOutsideCatalogScope($objectService);

		$objectService->expects($this->never())->method('find');
		$objectService->expects($this->never())->method('findByRelations');

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->used('foreign-object-uuid');

		$this->assertSame(404, $response->getStatus());
		$data = json_decode($response->render(), true);
		$this->assertSame('Not Found', $data['error']);
	}

	// =======================================================================
	// getAggregatedPublications() — non-aggregate / ultra-fast path
	// =======================================================================

	public function testGetAggregatedPublicationsNoAggregation(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-1', 'title' => 'Test'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$resultObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getAggregatedPublications(
			['_aggregate' => 'false'],
			[],
			'http://example.com/api'
		);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('total', $result);
		$this->assertArrayHasKey('page', $result);
		$this->assertArrayHasKey('pages', $result);
		$this->assertArrayHasKey('_performance', $result);
	}

	public function testGetAggregatedPublicationsDefaultPagination(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')->willReturn('');

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getAggregatedPublications(
			['_aggregate' => 'false'],
			[],
			''
		);

		$this->assertSame(1, $result['page']);
		$this->assertSame(20, $result['limit']);
		$this->assertSame(0, $result['offset']);
	}

	public function testGetAggregatedPublicationsCustomPagination(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')->willReturn('');

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 50,
		]);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getAggregatedPublications(
			['_aggregate' => 'false', '_limit' => 10, '_page' => 3],
			[],
			'http://example.com/api'
		);

		$this->assertSame(3, $result['page']);
		$this->assertSame(10, $result['limit']);
	}

	public function testGetAggregatedPublicationsNextPrevLinks(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 30,
		]);

		$this->request->method('getParams')->willReturn([]);

		// Page 2 of 3 should have both next and prev
		$result = $this->service->getAggregatedPublications(
			['_aggregate' => 'false', '_limit' => 10, '_page' => 2],
			['_page' => 2],
			'http://example.com/api'
		);

		$this->assertArrayHasKey('next', $result);
		$this->assertArrayHasKey('prev', $result);
		$this->assertStringContainsString('_page=3', $result['next']);
		$this->assertStringContainsString('_page=1', $result['prev']);
	}

	public function testGetAggregatedPublicationsNoFederatedDirectories(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		// Aggregation enabled but no federated directories
		$this->directoryService->method('getUniqueDirectories')->willReturn([]);

		$result = $this->service->getAggregatedPublications([], [], '');

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('_performance', $result);
		$this->assertTrue($result['_performance']['ultra_fast_path']);
	}

	public function testGetAggregatedPublicationsDirectoryExceptionFallsBackToLocal(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')->willReturn('');

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willThrowException(new \Exception('Directory unavailable'));

		$result = $this->service->getAggregatedPublications([], [], '');

		$this->assertArrayHasKey('results', $result);
	}

	// =======================================================================
	// A seeded catalogue whose scope OpenRegister refuses (WOO-585)
	// =======================================================================

	/**
	 * Two catalogues: Componenten with ids, and the Applicatielandschap seed still on
	 * slugs because stackiq is not installed. OpenRegister refuses the slug
	 * (openregister#3996); the search runs again over the ids alone.
	 */
	public function testAnUnresolvedSeedSlugLeavesTheScopeWhenOpenRegisterRefusesIt(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$this->mockConfiguredCatalogScope();
		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => ['21'], 'schemas' => ['122']]),
			$this->createSerializableObject(['registers' => ['stackiq'], 'schemas' => ['module', 'suite']]),
		]);
		$queries = [];
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(static function (array $query) use (&$queries): array {
				$queries[] = $query;
				if (count($queries) === 1) {
					throw new \OCA\OpenRegister\Exception\RegisterNotFoundException(registerSlugOrId: 'stackiq');
				}

				return ['results' => [], 'total' => 0];
			});
		$this->request->method('getParams')->willReturn([]);
		$this->directoryService->method('getUniqueDirectories')->willReturn([]);

		$result = $this->service->getAggregatedPublications([], [], '');

		$this->assertCount(2, $queries);
		$this->assertSame(['21', 'stackiq'], $queries[0]['@self']['register']);
		$this->assertSame('21', $queries[1]['@self']['register']);
		$this->assertSame('122', $queries[1]['@self']['schema']);
		$this->assertArrayNotHasKey('_registers', $queries[1]);
		$this->assertArrayNotHasKey('_schemas', $queries[1]);
		$this->assertSame(0, $result['total']);
		$this->assertTrue($result['_performance']['ultra_fast_path']);
	}

	/**
	 * The same refusal on the Fast path, where index() → searchPublications() searches
	 * (`_include_catalogs` keeps a request off the ultra-fast path): the search runs
	 * again over the ids there too.
	 */
	public function testTheFastPathAlsoRunsAgainWithoutTheRefusedSlug(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$this->mockConfiguredCatalogScope();
		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => ['21'], 'schemas' => ['122']]),
			$this->createSerializableObject(['registers' => ['stackiq'], 'schemas' => ['module']]),
		]);
		$queries = [];
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(static function (array $query) use (&$queries): array {
				$queries[] = $query;
				if (count($queries) === 1) {
					throw new \OCA\OpenRegister\Exception\SchemaNotFoundException(schemaSlugOrId: 'module');
				}

				return ['results' => [], 'total' => 0, 'facets' => []];
			});
		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getAggregatedPublications(
			['_aggregate' => 'false', '_include_catalogs' => 'true'],
			[],
			''
		);

		$this->assertFalse($result['_performance']['ultra_fast_path']);
		$this->assertCount(2, $queries);
		$this->assertSame(['21', 'stackiq'], $queries[0]['@self']['register']);
		$this->assertSame('21', $queries[1]['@self']['register']);
		$this->assertSame('122', $queries[1]['@self']['schema']);
		$this->assertArrayNotHasKey('_registers', $queries[1]);
		$this->assertArrayNotHasKey('_schemas', $queries[1]);
		$this->assertSame(0, $result['total']);
	}

	/**
	 * Only the seed is there and it is still on slugs: the empty page, not a 500
	 * (WOO-581, fail closed), and OpenRegister is not asked a second time.
	 */
	public function testASeedOnlyScopeAnswersTheEmptyPage(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$this->mockConfiguredCatalogScope();
		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => ['stackiq'], 'schemas' => ['module']]),
		]);
		$objectService->expects($this->once())->method('searchObjectsPaginated')
			->willThrowException(new \OCA\OpenRegister\Exception\RegisterNotFoundException(registerSlugOrId: 'stackiq'));
		$this->request->method('getParams')->willReturn([]);
		$this->directoryService->method('getUniqueDirectories')->willReturn([]);

		$result = $this->service->getAggregatedPublications([], [], '');

		$this->assertSame([], $result['results']);
		$this->assertSame(0, $result['total']);
	}

	/**
	 * A slug in the register list alone is enough to run the search again over the ids.
	 */
	public function testASlugInTheRegisterListAloneRunsTheSearchAgain(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$this->mockConfiguredCatalogScope();
		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => ['21', 'stackiq'], 'schemas' => ['122']]),
		]);
		$queries = [];
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(static function (array $query) use (&$queries): array {
				$queries[] = $query;
				if (count($queries) === 1) {
					throw new \OCA\OpenRegister\Exception\RegisterNotFoundException(registerSlugOrId: 'stackiq');
				}

				return ['results' => [], 'total' => 0];
			});
		$this->request->method('getParams')->willReturn([]);
		$this->directoryService->method('getUniqueDirectories')->willReturn([]);

		$this->service->getAggregatedPublications([], [], '');

		$this->assertCount(2, $queries);
		$this->assertSame('21', $queries[1]['@self']['register']);
		$this->assertSame('122', $queries[1]['@self']['schema']);
	}

	/**
	 * A schema list that holds only slugs leaves nothing to search: the empty page,
	 * and OpenRegister is not asked a second time, although the registers are ids.
	 */
	public function testASchemaListOfOnlySlugsAnswersTheEmptyPage(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$this->mockConfiguredCatalogScope();
		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => ['21'], 'schemas' => ['module']]),
		]);
		$objectService->expects($this->once())->method('searchObjectsPaginated')
			->willThrowException(new \OCA\OpenRegister\Exception\SchemaNotFoundException(schemaSlugOrId: 'module'));
		$this->request->method('getParams')->willReturn([]);
		$this->directoryService->method('getUniqueDirectories')->willReturn([]);

		$result = $this->service->getAggregatedPublications([], [], '');

		$this->assertSame([], $result['results']);
		$this->assertSame(0, $result['total']);
	}

	/**
	 * A scope of ids that OpenRegister refuses is not a pending seed; the refusal travels
	 * on, and OpenRegister is not asked a second time. With `_aggregate=false` the
	 * ultra-fast path runs once, so a second call here means the rethrow is gone.
	 */
	public function testARefusedIdScopeIsNotHidden(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$this->mockConfiguredCatalogScope();
		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => ['21'], 'schemas' => ['122']]),
		]);
		$objectService->expects($this->once())->method('searchObjectsPaginated')
			->willThrowException(new \OCA\OpenRegister\Exception\RegisterNotFoundException(registerSlugOrId: '21'));
		$this->request->method('getParams')->willReturn([]);

		$this->expectException(\OCA\OpenRegister\Exception\RegisterNotFoundException::class);

		$this->service->getAggregatedPublications(['_aggregate' => 'false'], [], '');
	}

	public function testGetAggregatedPublicationsWithFederatedDirectories(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$localObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-local'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$localObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$this->directoryService->method('getPublications')->willReturn([
			'results' => [
				['id' => 'pub-federated', 'title' => 'Federated Pub'],
			],
			'total' => 1,
		]);

		$result = $this->service->getAggregatedPublications([], [], 'http://example.com/api');

		$this->assertArrayHasKey('results', $result);
		// Should include both local and federated
		$this->assertSame(2, $result['total']);
	}

	/**
	 * A federated page searches the local publications once: the first-page search
	 * that feeds the merge also gives the local total (PERF-HANDOFF lever g).
	 *
	 * @spec openspec/specs/federation/spec.md
	 *
	 * @return void
	 */
	public function testAFederatedPageSearchesTheLocalPublicationsOnce(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable(objectService: $objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(data: ['registers' => ['reg-1'], 'schemas' => ['sch-1']]),
		]);

		$localSearches = [];
		$localObj      = $this->createSerializableObject(data: ['@self' => ['id' => 'pub-local'], 'id' => 'pub-local']);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(static function (array $query) use (&$localSearches, $localObj): array {
				$localSearches[] = $query;

				return ['results' => [$localObj], 'total' => 7];
			});

		$this->request->method('getParams')->willReturn([]);
		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);
		$this->directoryService->method('getPublications')->willReturn([
			'results' => [['id' => 'pub-federated', 'title' => 'Federated Pub']],
			'total' => 3,
		]);

		$result = $this->service->getAggregatedPublications(['_page' => 2, '_limit' => 5], [], '');

		$this->assertCount(expectedCount: 1, haystack: $localSearches);
		$this->assertSame(expected: 10, actual: $result['total']);
		$this->assertTrue(condition: $result['_performance']['federation']);
	}

	/**
	 * When the federated sources fail, the local page is searched for and served.
	 *
	 * @spec openspec/specs/federation/spec.md
	 *
	 * @return void
	 */
	public function testAFailedFederationServesTheLocalPageWithItsTotal(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable(objectService: $objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(data: ['registers' => ['reg-1'], 'schemas' => ['sch-1']]),
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$this->createSerializableObject(data: ['@self' => ['id' => 'pub-local'], 'id' => 'pub-local'])],
			'total' => 4,
		]);

		$this->request->method('getParams')->willReturn([]);
		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);
		$this->directoryService->method('getPublications')
			->willThrowException(new \Exception('Network error'));

		$result = $this->service->getAggregatedPublications([], [], '');

		$this->assertSame(expected: 4, actual: $result['total']);
		$this->assertCount(expectedCount: 1, haystack: $result['results']);
		$this->assertFalse(condition: $result['_performance']['federation']);
	}

	public function testGetAggregatedPublicationsDeduplicatesResults(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$localObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-1'],
			'id' => 'shared-id',
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$localObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		// Federated returns same ID — should be deduplicated
		$this->directoryService->method('getPublications')->willReturn([
			'results' => [
				['id' => 'shared-id', 'title' => 'Duplicate'],
			],
			'total' => 1,
		]);

		$result = $this->service->getAggregatedPublications([], [], '');

		// Results should be deduplicated by ID
		$ids = array_column($result['results'], 'id');
		$this->assertCount(count(array_unique($ids)), $ids);
	}

	public function testGetAggregatedPublicationsFederationFailureFallsBack(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$localObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-local'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$localObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$this->directoryService->method('getPublications')
			->willThrowException(new \Exception('Network error'));

		$result = $this->service->getAggregatedPublications([], [], '');

		// Should still return local results
		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('_performance', $result);
		$this->assertSame('Federation failed, returned local only', $result['_performance']['error']);
	}

	// =======================================================================
	// getFederatedPublication()
	// =======================================================================

	public function testGetFederatedPublicationFoundLocally(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// getFederatedPublication() resolves the local copy through show(), which now
		// applies the #855 catalog-scope gate — a local publication is by definition
		// inside a configured catalog, so the fixture must express that.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectService->method('find')
			->willReturn($this->createSerializableObject(['id' => 'pub-1', '@self' => ['title' => 'Local Pub']]));

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getFederatedPublication('pub-1', ['_aggregate' => 'false']);

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
		$this->assertSame('pub-1', $result['data']['id']);
	}

	public function testGetFederatedPublicationFoundLocallyWithAggregation(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->mockConfiguredCatalogScope();

		$objectService->method('find')
			->willReturn($this->createSerializableObject(['id' => 'pub-1', '@self' => ['title' => 'Local Pub']]));

		// A configured catalog, not an empty list: the local lookup runs through show(),
		// which applies the #855 catalog-scope gate, and an instance with no catalog
		// configured deliberately serves nothing (the same C-1 policy attachments() and
		// download() have shipped with since wave-7).
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getFederatedPublication('pub-1');

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
	}

	/**
	 * A withdrawn publication is not served to a federated peer: the local read runs under RBAC (RET-006).
	 *
	 * The double answers like OpenRegister's public read rules: under RBAC the withdrawn publication does not
	 * exist, without RBAC it is found. So the test fails when the federated read turns RBAC off.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-2.3
	 */
	public function testAWithdrawnPublicationIsNotServedToTheFederation(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable(objectService: $objectService);
		$catalog = $this->createSerializableObject(data: ['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$reads = [];
		$objectService->method('find')->willReturnCallback(
			function (int|string $id, mixed $options = null, bool $_rbac = true) use (&$reads): object {
				$reads[] = $_rbac;
				if ($_rbac === true) {
					throw new DoesNotExistException('Not found');
				}

				return $this->createSerializableObject(
					data: ['id' => (string)$id, 'title' => 'Besluit ingetrokken', 'depublicationDate' => '2026-11-22T09:00:00+00:00']
				);
			}
		);
		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getFederatedPublication(id: 'pub-withdrawn', queryParams: ['_aggregate' => 'false']);

		$this->assertSame(expected: 404, actual: $result['status']);
		$this->assertStringNotContainsString(needle: 'Besluit ingetrokken', haystack: (string)json_encode($result));
		$this->assertSame(expected: [true], actual: $reads);
	}//end testAWithdrawnPublicationIsNotServedToTheFederation()

	public function testGetFederatedPublicationNotFoundLocallyNoAggregation(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('find')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getFederatedPublication('missing', ['_aggregate' => 'false']);

		$this->assertFalse($result['success']);
		$this->assertSame(404, $result['status']);
	}

	public function testGetFederatedPublicationNotFoundLocallySearchesFederated(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('find')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getPublication')
			->willReturn([
				'result' => ['id' => 'fed-1', 'title' => 'Federated Pub'],
				'source' => ['url' => 'https://external.example.com'],
			]);

		$result = $this->service->getFederatedPublication('fed-1');

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
		$this->assertSame('fed-1', $result['data']['id']);
		$this->assertArrayHasKey('sources', $result['data']);
	}

	public function testGetFederatedPublicationNotFoundAnywhere(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('find')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getPublication')
			->willReturn([]);

		$result = $this->service->getFederatedPublication('nonexistent');

		$this->assertFalse($result['success']);
		$this->assertSame(404, $result['status']);
	}

	public function testGetFederatedPublicationFederationException(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('find')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getPublication')
			->willThrowException(new \Exception('Network error'));

		$result = $this->service->getFederatedPublication('pub-1');

		$this->assertFalse($result['success']);
		$this->assertSame(404, $result['status']);
	}

	public function testGetFederatedPublicationWithTimeoutParams(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('find')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->expects($this->once())
			->method('getPublication')
			->with(
				'pub-1',
				$this->callback(function ($config) {
					return $config['timeout'] === 10
						&& $config['connect_timeout'] === 5;
				})
			)
			->willReturn([]);

		$this->service->getFederatedPublication('pub-1', [
			'timeout' => '10',
			'connect_timeout' => '5',
		]);
	}

	// =======================================================================
	// getFederatedUsed()
	// =======================================================================

	public function testGetFederatedUsedNoAggregation(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('findByRelations')->willReturn([]);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getFederatedUsed('pub-1', ['_aggregate' => 'false']);

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
	}

	public function testGetFederatedUsedWithAggregation(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('findByRelations')->willReturn([]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUsed')->willReturn([
			'results' => [['id' => 'fed-used-1']],
			'sources' => ['external' => 'https://external.example.com'],
		]);

		$result = $this->service->getFederatedUsed('pub-1');

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
		$this->assertNotEmpty($result['data']['results']);
	}

	public function testGetFederatedUsedFederationFailure(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('findByRelations')->willReturn([]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUsed')
			->willThrowException(new \Exception('Network error'));

		$result = $this->service->getFederatedUsed('pub-1');

		// Should return local results gracefully
		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
	}

	// =======================================================================
	// getFederatedUses()
	// =======================================================================

	public function testGetFederatedUsesNoAggregation(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$pubObj = $this->createSerializableObject([
			'id' => 'pub-1',
			'relations' => [],
		]);
		$objectService->method('find')->willReturn($pubObj);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getFederatedUses('pub-1', ['_aggregate' => 'false']);

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
	}

	public function testGetFederatedUsesWithAggregation(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$pubObj = $this->createSerializableObject([
			'id' => 'pub-1',
			'relations' => [],
		]);
		$objectService->method('find')->willReturn($pubObj);

		$this->request->method('getParams')->willReturn([]);

		// getFederatedUses currently returns local results only
		$result = $this->service->getFederatedUses('pub-1');

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
	}

	// =======================================================================
	// Private method: filterUnwantedProperties (via reflection)
	// =======================================================================

	public function testFilterUnwantedPropertiesRemovesBlacklisted(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		$obj = $this->createSerializableObject([
			'@self' => [
				'id' => 'pub-1',
				'title' => 'Keep me',
				'schemaVersion' => 'remove',
				'relations' => 'remove',
				'locked' => 'remove',
				'owner' => 'remove',
				'folder' => 'remove',
				'application' => 'remove',
				'validation' => 'remove',
				'retention' => 'remove',
				'size' => 'remove',
				'deleted' => 'remove',
			],
		]);

		$result = $method->invoke($this->service, [$obj]);

		$this->assertCount(1, $result);
		$self = $result[0]['@self'];
		$this->assertSame('pub-1', $self['id']);
		$this->assertSame('Keep me', $self['title']);
		$this->assertArrayNotHasKey('schemaVersion', $self);
		$this->assertArrayNotHasKey('relations', $self);
		$this->assertArrayNotHasKey('locked', $self);
		$this->assertArrayNotHasKey('owner', $self);
		$this->assertArrayNotHasKey('folder', $self);
		$this->assertArrayNotHasKey('application', $self);
		$this->assertArrayNotHasKey('validation', $self);
		$this->assertArrayNotHasKey('retention', $self);
		$this->assertArrayNotHasKey('size', $self);
		$this->assertArrayNotHasKey('deleted', $self);
	}

	/**
	 * The results a search hands back are shaped for the caller: blacklisted @self keys are gone.
	 */
	public function testSearchedResultsShapeEveryResultForTheCaller(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'searchedResults');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$this->createSerializableObject(['@self' => ['id' => 'pub-1', 'owner' => 'remove', 'locked' => 'remove']])],
			'facets' => ['theme' => []],
		]);

		$result = $method->invoke($this->service, $objectService, [], ['register' => [1], 'schema' => [1]]);

		$this->assertSame('pub-1', $result['results'][0]['@self']['id']);
		$this->assertArrayNotHasKey('owner', $result['results'][0]['@self']);
		$this->assertArrayNotHasKey('locked', $result['results'][0]['@self']);
	}

	/**
	 * REQ-PRS-003: the federation and catalogue reads keep only public source identifiers.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	public function testFilterUnwantedPropertiesKeepsOnlyPublicSourceIdentifiers(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		$obj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-1'],
			'sourceIdentifiers' => [
				['system' => 'case', 'identifier' => 'c-1', 'public' => false],
				['system' => 'raad', 'identifier' => 'RB-2026-17', 'public' => true],
			],
		]);

		$result = $method->invoke($this->service, [$obj]);

		$this->assertSame([['system' => 'raad', 'identifier' => 'RB-2026-17', 'public' => true]], $result[0]['sourceIdentifiers']);
	}

	public function testFilterUnwantedPropertiesFiltersFilesWithoutPublished(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		$obj = $this->createSerializableObject([
			'@self' => [
				'id' => 'pub-1',
				'files' => [
					['name' => 'published.pdf', 'published' => true],
					['name' => 'unpublished.pdf'],
					['name' => 'also-published.pdf', 'published' => false],
				],
			],
		]);

		$result = $method->invoke($this->service, [$obj]);

		$files = array_values($result[0]['@self']['files']);
		$this->assertCount(2, $files);
		$this->assertSame('published.pdf', $files[0]['name']);
		$this->assertSame('also-published.pdf', $files[1]['name']);
	}

	public function testFilterUnwantedPropertiesHandlesNoSelfKey(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		$obj = $this->createSerializableObject([
			'title' => 'No @self key',
		]);

		$result = $method->invoke($this->service, [$obj]);
		$this->assertCount(1, $result);
		$this->assertSame('No @self key', $result[0]['title']);
	}

	public function testFilterUnwantedPropertiesHandlesEmptyArray(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, []);
		$this->assertSame([], $result);
	}

	/**
	 * Robustness (#736): under the SOLR backend, searchObjectsPaginated returns
	 * array shapes (not ObjectEntity instances). filterUnwantedProperties MUST
	 * accept arrays without fataling with "Call to a member function jsonSerialize()
	 * on array".
	 */
	public function testFilterUnwantedPropertiesAcceptsArrayShape(): void {
		// #736 regression: filterUnwantedProperties() now checks is_array() BEFORE
		// calling jsonSerialize(), so the SOLR array shape this test feeds is handled
		// without fataling. Asserts the real array-shape path.
		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		// SOLR-shape: plain associative array, no jsonSerialize().
		$solrShape = [
			'@self' => [
				'id' => 'pub-solr-1',
				'title' => 'Keep',
				'schemaVersion' => 'remove',
			],
			'extra' => 'kept',
		];

		$result = $method->invoke($this->service, [$solrShape]);

		$this->assertCount(1, $result);
		$self = $result[0]['@self'];
		$this->assertSame('pub-solr-1', $self['id']);
		$this->assertSame('Keep', $self['title']);
		$this->assertArrayNotHasKey('schemaVersion', $self);
		$this->assertSame('kept', $result[0]['extra']);
	}

	// =======================================================================
	// authenticated-read-parity (CAT-AUTH-001)
	// =======================================================================

	/**
	 * Golden fixture: the full set of properties `filterUnwantedProperties()` may
	 * see on an object's `@self` envelope, covering every stripped property plus a
	 * few kept ones. Frozen here so the anonymous-envelope assertion below is a
	 * byte-parity guard, not just a "some keys are missing" check (design.md D3).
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
	}

	/**
	 * Build a PublicationService instance wired to the given (mocked) user session,
	 * reusing the shared config/request/container/appManager/directoryService mocks.
	 */
	private function serviceWithSession(IUserSession|MockObject $userSession): PublicationService {
		return new PublicationService(
			$this->config,
			$this->request,
			$this->container,
			$this->appManager,
			$this->directoryService,
			$this->downloadService,
			$userSession,
		);
	}

	/**
	 * Scenario: anonymous envelope is unchanged (CAT-AUTH-001).
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 */
	public function testFilterUnwantedPropertiesAnonymousEnvelopeIsByteIdenticalToGoldenFixture(): void {
		$anonymousSession = $this->createMock(IUserSession::class);
		$anonymousSession->method('getUser')->willReturn(null);
		$service = $this->serviceWithSession($anonymousSession);

		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		$obj = $this->createSerializableObject(['@self' => $this->goldenSelfFixture()]);
		$result = $method->invoke($service, [$obj]);

		$this->assertSame(
			[
				'id' => 'golden-1',
				'register' => 'reg-1',
				'schema' => 'sch-1',
			],
			$result[0]['@self']
		);
	}

	/**
	 * Scenario: authenticated caller sees full metadata (CAT-AUTH-001).
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 */
	public function testFilterUnwantedPropertiesAuthenticatedEnvelopeCarriesFullMetadata(): void {
		$user = $this->createMock(IUser::class);
		$authenticatedSession = $this->createMock(IUserSession::class);
		$authenticatedSession->method('getUser')->willReturn($user);
		$service = $this->serviceWithSession($authenticatedSession);

		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		$goldenSelf = $this->goldenSelfFixture();
		$obj = $this->createSerializableObject(['@self' => $goldenSelf]);
		$result = $method->invoke($service, [$obj]);

		// Every previously stripped property is present, unmodified.
		$this->assertSame($goldenSelf, $result[0]['@self']);
		$this->assertArrayHasKey('owner', $result[0]['@self']);
		$this->assertArrayHasKey('locked', $result[0]['@self']);
		$this->assertArrayHasKey('retention', $result[0]['@self']);
		$this->assertSame('admin', $result[0]['@self']['owner']);
	}

	/**
	 * Scenario: session changes metadata richness, never the object set (CAT-AUTH-001).
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 */
	public function testFilterUnwantedPropertiesObjectSetParityBetweenAudiences(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'filterUnwantedProperties');
		$method->setAccessible(true);

		// Identical RBAC-governed result set for both audiences — the object set
		// (ids + order) MUST be identical regardless of session.
		$objects = [
			$this->createSerializableObject(['@self' => ['id' => 'obj-a'] + $this->goldenSelfFixture()]),
			$this->createSerializableObject(['@self' => ['id' => 'obj-b'] + $this->goldenSelfFixture()]),
		];

		$anonymousSession = $this->createMock(IUserSession::class);
		$anonymousSession->method('getUser')->willReturn(null);
		$anonymousResult = $method->invoke($this->serviceWithSession($anonymousSession), $objects);

		$user = $this->createMock(IUser::class);
		$authenticatedSession = $this->createMock(IUserSession::class);
		$authenticatedSession->method('getUser')->willReturn($user);
		$authenticatedResult = $method->invoke($this->serviceWithSession($authenticatedSession), $objects);

		$anonymousIds = array_column(array_column($anonymousResult, '@self'), 'id');
		$authenticatedIds = array_column(array_column($authenticatedResult, '@self'), 'id');

		$this->assertSame(['obj-a', 'obj-b'], $anonymousIds);
		$this->assertSame(['obj-a', 'obj-b'], $authenticatedIds);
		$this->assertSame($anonymousIds, $authenticatedIds);

		// Only the metadata richness differs.
		$this->assertArrayNotHasKey('owner', $anonymousResult[0]['@self']);
		$this->assertArrayHasKey('owner', $authenticatedResult[0]['@self']);
	}

	// =======================================================================
	// Private method: extractFieldValue (via reflection)
	// =======================================================================

	public function testExtractFieldValueSimplePath(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'extractFieldValue');
		$method->setAccessible(true);

		$result = ['title' => 'Hello'];
		$this->assertSame(expected: 'Hello', actual: $method->invoke(new CumulativeOrdering(), $result, 'title'));
	}

	public function testExtractFieldValueNestedPath(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'extractFieldValue');
		$method->setAccessible(true);

		$result = ['@self' => ['published' => '2024-01-01']];
		$this->assertSame(expected: '2024-01-01', actual: $method->invoke(new CumulativeOrdering(), $result, '@self.published'));
	}

	public function testExtractFieldValueMissingPath(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'extractFieldValue');
		$method->setAccessible(true);

		$result = ['title' => 'Hello'];
		$this->assertNull(actual: $method->invoke(new CumulativeOrdering(), $result, 'nonexistent.path'));
	}

	public function testExtractFieldValueDeeplyNested(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'extractFieldValue');
		$method->setAccessible(true);

		$result = ['a' => ['b' => ['c' => 'deep']]];
		$this->assertSame(expected: 'deep', actual: $method->invoke(new CumulativeOrdering(), $result, 'a.b.c'));
	}

	// =======================================================================
	// Private method: compareValues (via reflection)
	// =======================================================================

	public function testCompareValuesBothNull(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'compareValues');
		$method->setAccessible(true);

		$this->assertSame(expected: 0, actual: $method->invoke(new CumulativeOrdering(), null, null));
	}

	public function testCompareValuesFirstNull(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'compareValues');
		$method->setAccessible(true);

		$this->assertSame(expected: -1, actual: $method->invoke(new CumulativeOrdering(), null, 'value'));
	}

	public function testCompareValuesSecondNull(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'compareValues');
		$method->setAccessible(true);

		$this->assertSame(expected: 1, actual: $method->invoke(new CumulativeOrdering(), 'value', null));
	}

	public function testCompareValuesDateStrings(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'compareValues');
		$method->setAccessible(true);

		$result = $method->invoke(new CumulativeOrdering(), '2024-01-01', '2024-06-01');
		$this->assertLessThan(0, $result);

		$result = $method->invoke(new CumulativeOrdering(), '2024-06-01', '2024-01-01');
		$this->assertGreaterThan(0, $result);

		$result = $method->invoke(new CumulativeOrdering(), '2024-01-01', '2024-01-01');
		$this->assertSame(0, $result);
	}

	public function testCompareValuesNumeric(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'compareValues');
		$method->setAccessible(true);

		$this->assertLessThan(expected: 0, actual: $method->invoke(new CumulativeOrdering(), 1, 2));
		$this->assertGreaterThan(expected: 0, actual: $method->invoke(new CumulativeOrdering(), 10, 5));
		$this->assertSame(expected: 0, actual: $method->invoke(new CumulativeOrdering(), 42, 42));
	}

	public function testCompareValuesStrings(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'compareValues');
		$method->setAccessible(true);

		$this->assertLessThan(expected: 0, actual: $method->invoke(new CumulativeOrdering(), 'apple', 'banana'));
		$this->assertGreaterThan(expected: 0, actual: $method->invoke(new CumulativeOrdering(), 'zebra', 'aardvark'));
		$this->assertSame(expected: 0, actual: $method->invoke(new CumulativeOrdering(), 'same', 'same'));
	}

	// =======================================================================
	// Private method: applyCumulativeOrdering (via reflection)
	// =======================================================================

	public function testApplyCumulativeOrderingNoOrderParams(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'applyCumulativeOrdering');
		$method->setAccessible(true);

		$results = [['title' => 'B'], ['title' => 'A']];
		$ordered = $method->invoke($this->service, $results, []);

		// Should remain unchanged
		$this->assertSame('B', $ordered[0]['title']);
		$this->assertSame('A', $ordered[1]['title']);
	}

	public function testApplyCumulativeOrderingAscending(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'applyCumulativeOrdering');
		$method->setAccessible(true);

		$results = [
			['title' => 'Banana'],
			['title' => 'Apple'],
			['title' => 'Cherry'],
		];

		$ordered = $method->invoke($this->service, $results, [
			'_order' => ['title' => 'ASC'],
		]);

		$this->assertSame('Apple', $ordered[0]['title']);
		$this->assertSame('Banana', $ordered[1]['title']);
		$this->assertSame('Cherry', $ordered[2]['title']);
	}

	public function testApplyCumulativeOrderingDescending(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'applyCumulativeOrdering');
		$method->setAccessible(true);

		$results = [
			['@self' => ['published' => '2024-01-01']],
			['@self' => ['published' => '2024-06-01']],
			['@self' => ['published' => '2024-03-01']],
		];

		$ordered = $method->invoke($this->service, $results, [
			'_order' => ['@self.published' => 'DESC'],
		]);

		$this->assertSame('2024-06-01', $ordered[0]['@self']['published']);
		$this->assertSame('2024-03-01', $ordered[1]['@self']['published']);
		$this->assertSame('2024-01-01', $ordered[2]['@self']['published']);
	}

	// =======================================================================
	// Private method: mergeFacetsData (via reflection)
	// =======================================================================

	public function testMergeFacetsDataReturnsLocalWhenAvailable(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'mergeFacetsData');
		$method->setAccessible(true);

		$local = ['@self' => ['status' => ['type' => 'terms']]];
		$federated = ['@self' => ['other' => ['type' => 'terms']]];

		$result = $method->invoke($this->service, $local, $federated);
		$this->assertSame($local, $result);
	}

	public function testMergeFacetsDataReturnsFederatedWhenLocalEmpty(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'mergeFacetsData');
		$method->setAccessible(true);

		$federated = ['@self' => ['status' => ['type' => 'terms']]];
		$result = $method->invoke($this->service, [], $federated);
		$this->assertSame($federated, $result);
	}

	public function testMergeFacetsDataBothEmpty(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'mergeFacetsData');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, [], []);
		$this->assertSame([], $result);
	}

	// =======================================================================
	// Private method: mergeFacetableData (via reflection)
	// =======================================================================

	public function testMergeFacetableDataAddsVirtualFields(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'mergeFacetableData');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, [], []);

		$this->assertArrayHasKey('@self', $result);
		$this->assertArrayHasKey('directory', $result['@self']);
		$this->assertArrayHasKey('catalogs', $result['@self']);
		$this->assertSame('categorical', $result['@self']['directory']['type']);
		$this->assertSame('categorical', $result['@self']['catalogs']['type']);
	}

	public function testMergeFacetableDataPreservesLocalData(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'mergeFacetableData');
		$method->setAccessible(true);

		$local = [
			'@self' => ['status' => ['type' => 'categorical']],
			'custom' => ['field' => 'data'],
		];

		$result = $method->invoke($this->service, $local, []);

		$this->assertArrayHasKey('status', $result['@self']);
		$this->assertArrayHasKey('directory', $result['@self']);
		$this->assertArrayHasKey('catalogs', $result['@self']);
		$this->assertArrayHasKey('custom', $result);
	}

	// =======================================================================
	// Private method: searchPublications (via reflection) — parameter mapping
	// =======================================================================

	public function testSearchPublicationsValidatesRegisters(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid register(s) requested');

		$method->invoke($this->service, null, null, [
			'@self' => ['register' => 'invalid-reg'],
		]);
	}

	public function testSearchPublicationsValidatesSchemas(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid schema(s) requested');

		$method->invoke($this->service, null, null, [
			'@self' => ['schema' => 'invalid-sch'],
		]);
	}

	public function testSearchPublicationsPassesIdsFilter(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'obj-1'],
		]);

		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(function ($query) {
				return isset($query['_ids']) && $query['_ids'] === ['id-1', 'id-2'];
			}))
			->willReturn(['results' => [$resultObj], 'total' => 1]);

		$this->request->method('getParams')->willReturn([]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		$method->invoke($this->service, null, ['id-1', 'id-2']);
	}

	public function testSearchPublicationsRemovesVirtualFacetParams(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'obj-1'],
		]);

		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(function ($query) {
				// Virtual facets should be stripped
				return !isset($query['_facets']['@self']['directory'])
					&& !isset($query['_facets']['@self']['catalogs']);
			}))
			->willReturn(['results' => [$resultObj], 'total' => 1]);

		$this->request->method('getParams')->willReturn([
			'_facets' => [
				'@self' => [
					'directory' => true,
					'catalogs' => true,
					'status' => true,
				],
			],
		]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		$method->invoke($this->service, null, null);
	}

	public function testSearchPublicationsAcceptsValidRegisters(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1', 'reg-2'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'obj-1'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$resultObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([
			'@self' => ['register' => 'reg-1'],
		]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		// Should not throw
		$result = $method->invoke($this->service, null, null);
		$this->assertArrayHasKey('results', $result);
	}

	// =======================================================================
	// Edge case: parameter mapping in searchPublications
	// =======================================================================

	public function testSearchPublicationsMapsExtendParameter(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// Configured scope, or the WOO-581 fail-closed returns before the mapping runs.
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'obj-1'],
		]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => ($q['_extend'] ?? null) === '@self.files' && isset($q['extend']) === false))
			->willReturn([
				'results' => [$resultObj],
				'total' => 1,
			]);

		// 'extend' should be mapped to '_extend'
		$this->request->method('getParams')->willReturn([
			'extend' => '@self.files',
		]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, null, null);
		$this->assertArrayHasKey('results', $result);
	}

	// =======================================================================
	// Private method: getLocalCatalogs (via reflection)
	// =======================================================================

	public function testGetLocalCatalogsReturnsEmptyWhenConfigMissing(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalCatalogs');
		$method->setAccessible(true);

		$this->config->method('getValueString')->willReturn('');

		$result = $method->invoke($this->service);
		$this->assertSame([], $result);
	}

	public function testGetLocalCatalogsCachesResults(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalCatalogs');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-1',
			'title' => 'Test Catalog',
		]);
		$objectService->expects($this->once())
			->method('searchObjects')
			->willReturn([$catalog]);

		// Call twice — searchObjects should only be called once
		$result1 = $method->invoke($this->service);
		$result2 = $method->invoke($this->service);

		$this->assertSame($result1, $result2);
	}

	public function testGetLocalCatalogsHandlesException(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalCatalogs');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$objectService->method('searchObjects')
			->willThrowException(new \Exception('DB error'));

		$result = $method->invoke($this->service);
		$this->assertSame([], $result);
	}

	// =======================================================================
	// Private method: getExternalCatalogsFromListings (via reflection)
	// =======================================================================

	public function testGetExternalCatalogsFromListings(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getExternalCatalogsFromListings');
		$method->setAccessible(true);

		$this->directoryService->method('getDirectory')->willReturn([
			'results' => [
				['id' => 'listing-1', 'catalog' => 'cat-ext-1', 'title' => 'External Catalog 1'],
				['id' => 'listing-2', 'catalog' => 'cat-ext-2', 'title' => 'External Catalog 2'],
				['id' => 'listing-3', 'catalog' => 'cat-ext-1', 'title' => 'Duplicate'],
			],
		]);

		$result = $method->invoke($this->service);

		$this->assertCount(2, $result);
		$this->assertSame('cat-ext-1', $result[0]['key']);
		$this->assertSame('External Catalog 1', $result[0]['label']);
		$this->assertSame('cat-ext-2', $result[1]['key']);
	}

	public function testGetExternalCatalogsFromListingsHandlesException(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getExternalCatalogsFromListings');
		$method->setAccessible(true);

		$this->directoryService->method('getDirectory')
			->willThrowException(new \Exception('Directory error'));

		$result = $method->invoke($this->service);
		$this->assertSame([], $result);
	}

	public function testGetExternalCatalogsFromListingsHandlesEmptyListings(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getExternalCatalogsFromListings');
		$method->setAccessible(true);

		$this->directoryService->method('getDirectory')->willReturn([
			'results' => [],
		]);

		$result = $method->invoke($this->service);
		$this->assertSame([], $result);
	}

	// =======================================================================
	// Constructor / appName
	// =======================================================================

	public function testAppNameIsSetCorrectly(): void {
		$property = new \ReflectionProperty(PublicationService::class, 'appName');
		$property->setAccessible(true);

		$this->assertSame('opencatalogi', $property->getValue($this->service));
	}

	public function testObjectServicePropertyDefaultNull(): void {
		$property = new \ReflectionProperty(PublicationService::class, 'objectService');
		$property->setAccessible(true);

		$this->assertNull($property->getValue($this->service));
	}

	// =======================================================================
	// getAggregatedPublications — limit=0 edge case
	// =======================================================================

	public function testGetAggregatedPublicationsLimitZero(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')->willReturn('');

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 5,
		]);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getAggregatedPublications(
			['_aggregate' => 'false', '_limit' => 0],
			[],
			''
		);

		$this->assertSame(0, $result['limit']);
		$this->assertSame(1, $result['pages']);
	}

	// =======================================================================
	// getAggregatedPublications — negative values clamped
	// =======================================================================

	public function testGetAggregatedPublicationsNegativeValuesClampedToZero(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')->willReturn('');

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getAggregatedPublications(
			['_aggregate' => 'false', '_limit' => -5, '_page' => -1],
			[],
			''
		);

		$this->assertSame(0, $result['limit']);
		$this->assertSame(1, $result['page']);
	}

	// =======================================================================
	// show() with _extend fallback parameter name
	// =======================================================================

	public function testShowWithUnderscoreExtendParameter(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// In catalog scope, so show() reaches the '_extend' fallback under test.
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectEntity = $this->createSerializableObject(['id' => 'pub-1']);
		$objectService->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'pub-1',
				'_extend' => ['@self.attachments'],
			]))
			->willReturn($objectEntity);

		$this->request->method('getParams')->willReturn([
			'_extend' => '@self.attachments',
		]);

		$response = $this->service->show('pub-1');
		$this->assertSame(200, $response->getStatus());
	}

	// =======================================================================
	// addVirtualFieldFacets (via reflection)
	// =======================================================================

	public function testAddVirtualFieldFacetsKeepsWhatTheSelfSectionAlreadyHolds(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		$this->directoryService->method('getUniqueDirectories')->willReturn([]);

		$existing = ['@self' => ['register' => ['type' => 'terms', 'buckets' => []]], 'title' => ['x']];
		$result = $method->invoke($this->service, $existing, true, false);

		$this->assertSame($existing['@self']['register'], $result['@self']['register']);
		$this->assertArrayHasKey('directory', $result['@self']);
		$this->assertSame(['x'], $result['title']);
	}

	public function testAddVirtualFieldFacetsDirectoryOnly(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$result = $method->invoke($this->service, [], true, false);

		$this->assertArrayHasKey('@self', $result);
		$this->assertArrayHasKey('directory', $result['@self']);
		$this->assertArrayNotHasKey('catalogs', $result['@self']);

		$buckets = $result['@self']['directory']['buckets'];
		$this->assertCount(2, $buckets);
		$this->assertSame('local', $buckets[0]['key']);
	}

	public function testAddVirtualFieldFacetsCatalogsOnly(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		// Need ObjectService for getLocalCatalogs
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-1',
			'title' => 'My Catalog',
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke($this->service, [], false, true);

		$this->assertArrayHasKey('@self', $result);
		$this->assertArrayNotHasKey('directory', $result['@self']);
		$this->assertArrayHasKey('catalogs', $result['@self']);
	}

	public function testAddVirtualFieldFacetsDefaultCatalogWhenNoneFound(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		// Empty config = no catalogs
		$this->config->method('getValueString')->willReturn('');
		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke($this->service, [], false, true);

		$catalogs = $result['@self']['catalogs']['buckets'];
		$this->assertCount(1, $catalogs);
		$this->assertSame('default', $catalogs[0]['key']);
		$this->assertSame('Default Catalog', $catalogs[0]['label']);
	}

	public function testAddVirtualFieldFacetsHandlesException(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		$this->directoryService->method('getUniqueDirectories')
			->willThrowException(new \Exception('Failed'));

		$existing = ['@self' => ['status' => ['type' => 'terms']]];
		$result = $method->invoke($this->service, $existing, true, true);

		// Should return existing facets unchanged on exception
		$this->assertSame($existing, $result);
	}

	// =======================================================================
	// uses() — InvalidArgumentException handling
	// =======================================================================

	public function testUsesReturns400OnInvalidArgument(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->mockConfiguredCatalogScope();

		$pubObj = $this->createSerializableObject([
			'id' => 'pub-1',
			'relations' => ['rel-1'],
		]);
		$objectService->method('find')->willReturn($pubObj);

		// getCatalogFilters will return empty, making any register/schema "invalid"
		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		// Pass invalid register via request params
		$this->request->method('getParams')->willReturn([
			'@self' => ['register' => 'nonexistent-register'],
		]);

		$response = $this->service->uses('pub-1');
		$this->assertSame(400, $response->getStatus());
	}

	// =======================================================================
	// used() — InvalidArgumentException handling
	// =======================================================================

	public function testUsedReturns400OnInvalidArgument(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->mockConfiguredCatalogScope();

		// used() now calls find() first to enforce the published predicate. Return a
		// published object so the predicate check does not short-circuit the test.
		$pubObj = $this->createSerializableObject(['id' => 'pub-1']);
		$objectService->method('find')->willReturn($pubObj);

		$relObj = $this->createSerializableObject(['uuid' => 'ref-1']);
		$objectService->method('findByRelations')->willReturn([$relObj]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->request->method('getParams')->willReturn([
			'@self' => ['register' => 'nonexistent-register'],
		]);

		$response = $this->service->used('pub-1');
		$this->assertSame(400, $response->getStatus());
	}

	// =======================================================================
	// searchPublications — single vs multi register/schema
	// =======================================================================

	public function testSearchPublicationsUsesSingleRegisterScalar(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['single-reg'],
			'schemas' => ['single-sch'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject(['@self' => ['id' => 'x']]);

		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(function ($query) {
				// Single register/schema should be scalar, not array
				return $query['@self']['register'] === 'single-reg'
					&& $query['@self']['schema'] === 'single-sch';
			}))
			->willReturn(['results' => [$resultObj], 'total' => 1]);

		$this->request->method('getParams')->willReturn([]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);
		$method->invoke($this->service, null, null);
	}

	public function testSearchPublicationsUsesMultiRegisterArray(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1', 'reg-2'],
			'schemas' => ['sch-1', 'sch-2'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject(['@self' => ['id' => 'x']]);

		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(function ($query) {
				return is_array($query['@self']['register'])
					&& is_array($query['@self']['schema']);
			}))
			->willReturn(['results' => [$resultObj], 'total' => 1]);

		$this->request->method('getParams')->willReturn([]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);
		$method->invoke($this->service, null, null);
	}

	// =======================================================================
	// searchPublications — includeDeleted always false
	// =======================================================================

	public function testSearchPublicationsSetsIncludeDeletedFalse(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject(['@self' => ['id' => 'x']]);

		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(function ($query) {
				return $query['_includeDeleted'] === false;
			}))
			->willReturn(['results' => [$resultObj], 'total' => 1]);

		$this->request->method('getParams')->willReturn([]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);
		$method->invoke($this->service, null, null);
	}

	// =======================================================================
	// getLocalPublicationsFast (via reflection)
	// =======================================================================

	public function testGetLocalPublicationsFastWithCatalogAndDirectoryFacets(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-1', 'title' => 'Test'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$resultObj],
			'total' => 1,
			'facets' => ['@self' => ['status' => ['type' => 'terms']]],
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 1],
			[
				'requestParams' => ['_page' => 1],
				'baseUrl' => 'http://example.com/api',
				'includeCatalogs' => true,
				'reqDirFacets' => true,
				'reqCatFacets' => true,
			]
		);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('_performance', $result);
		$this->assertTrue($result['_performance']['fast_path']);
		$this->assertFalse($result['_performance']['ultra_fast_path']);
		$this->assertTrue($result['_performance']['include_catalogs']);
		$this->assertArrayHasKey('facets', $result);
	}

	public function testGetLocalPublicationsFastDelegatesToUltraFastWhenNoCatalogOrFacets(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 1],
			[
				'requestParams' => [],
				'baseUrl' => '',
				'includeCatalogs' => false,
				'reqDirFacets' => false,
				'reqCatFacets' => false,
			]
		);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('_performance', $result);
		// Should delegate to ultra-fast path
		$this->assertTrue($result['_performance']['ultra_fast_path']);
	}

	public function testGetLocalPublicationsFastWithPaginationLinks(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-1',
			'title' => 'Test Catalog',
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-1'],
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$resultObj],
			'total' => 30,
			'facets' => ['@self' => ['status' => ['type' => 'terms']]],
			'facetable' => ['@self' => ['status' => ['type' => 'categorical']]],
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 2],
			[
				'requestParams' => ['_page' => 2],
				'baseUrl' => 'http://example.com/api',
				'includeCatalogs' => true,
				'reqDirFacets' => false,
				'reqCatFacets' => false,
			]
		);

		$this->assertArrayHasKey('next', $result);
		$this->assertArrayHasKey('prev', $result);
		$this->assertSame(30, $result['total']);
		$this->assertSame(2, $result['page']);
		$this->assertEquals(3, $result['pages']);
		$this->assertArrayHasKey('facetable', $result);
	}

	public function testGetLocalPublicationsFastLimitZero(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 5,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke(
			$this->service,
			['_limit' => 0, '_page' => 1],
			[
				'requestParams' => [],
				'baseUrl' => '',
				'includeCatalogs' => true,
				'reqDirFacets' => false,
				'reqCatFacets' => true,
			]
		);

		$this->assertSame(0, $result['limit']);
		$this->assertSame(1, $result['pages']);
	}

	public function testGetLocalPublicationsFastNoFacetsButDirFacetsRequested(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn([]);

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 1],
			[
				'requestParams' => [],
				'baseUrl' => '',
				'includeCatalogs' => false,
				'reqDirFacets' => true,
				'reqCatFacets' => false,
			]
		);

		$this->assertArrayHasKey('facets', $result);
	}

	public function testGetLocalPublicationsFastNestedFacetsUnwrapped(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		// Return nested facets (facets inside facets)
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
			'facets' => ['facets' => ['@self' => ['status' => ['type' => 'terms']]]],
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 1],
			[
				'requestParams' => [],
				'baseUrl' => '',
				'includeCatalogs' => true,
				'reqDirFacets' => true,
				'reqCatFacets' => false,
			]
		);

		$this->assertArrayHasKey('facets', $result);
	}

	// =======================================================================
	// getAggregatedPublications — with _include_catalogs & facets
	// =======================================================================

	public function testGetAggregatedPublicationsWithIncludeCatalogs(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-1',
			'title' => 'Test Catalog',
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')->willReturn([]);
		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $this->service->getAggregatedPublications(
			[
				'_aggregate' => 'false',
				'_include_catalogs' => 'true',
				'_facets' => ['@self' => ['directory' => true, 'catalogs' => true]],
			],
			[],
			'http://example.com/api'
		);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('_performance', $result);
	}

	public function testGetAggregatedPublicationsUltraFastExplicitlyDisabled(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-1',
			'title' => 'Test Catalog',
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')->willReturn([]);
		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $this->service->getAggregatedPublications(
			[
				'_aggregate' => 'false',
				'_ultra_fast' => 'false',
				'_include_catalogs' => 'true',
			],
			[],
			''
		);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('_performance', $result);
		$this->assertFalse($result['_performance']['ultra_fast_path']);
	}

	// =======================================================================
	// getAggregatedPublications — with federation, facets and ordering
	// =======================================================================

	public function testGetAggregatedPublicationsWithFederationFacetsAndOrdering(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-1',
			'title' => 'Test',
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$localObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-local', 'published' => '2024-06-01'],
			'id' => 'pub-local',
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$localObj],
			'total' => 1,
			'facets' => ['@self' => ['status' => ['type' => 'terms']]],
			'facetable' => ['@self' => ['status' => ['type' => 'categorical']]],
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);
		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$this->directoryService->method('getPublications')->willReturn([
			'results' => [
				['id' => 'pub-fed', '@self' => ['published' => '2024-01-01']],
			],
			'total' => 1,
			'facets' => ['@self' => ['type' => ['type' => 'terms']]],
			'facetable' => ['@self' => ['type' => ['type' => 'categorical']]],
		]);

		$result = $this->service->getAggregatedPublications(
			[
				'_order' => ['@self.published' => 'DESC'],
				'_facets' => ['@self' => ['directory' => true, 'catalogs' => true]],
				'_facetable' => 'true',
			],
			['_page' => 1],
			'http://example.com/api'
		);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('facets', $result);
		$this->assertArrayHasKey('facetable', $result);
		$this->assertSame(2, $result['total']);
	}

	public function testGetAggregatedPublicationsWithFederationNoFacets(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$localObj = $this->createSerializableObject([
			'@self' => ['id' => 'pub-local'],
			'id' => 'pub-local',
		]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$localObj],
			'total' => 1,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$this->directoryService->method('getPublications')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$result = $this->service->getAggregatedPublications(
			[
				'_facets' => ['@self' => ['directory' => true]],
				'_facetable' => 'true',
			],
			[],
			''
		);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('facets', $result);
		$this->assertArrayHasKey('facetable', $result);
	}

	// =======================================================================
	// getLocalPublicationsUltraFast — catalog context fallback
	// =======================================================================

	/**
	 * WOO-581 review f5: a failing catalog lookup used to fall back to the
	 * configured catalog register/schema, unguarded, and search the CATALOG
	 * schema on a public route. It now fails closed: an empty page, no search.
	 */
	public function testGetLocalPublicationsUltraFastFailsClosedWhenTheCatalogLookupThrows(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsUltraFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		// searchObjects throws: no fallback scope any more.
		$objectService->method('searchObjects')
			->willThrowException(new \Exception('DB unavailable'));
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 1],
			[],
			'',
			microtime(true)
		);

		$this->assertSame([], $result['results']);
		$this->assertSame(0, $result['total']);
	}

	/**
	 * An unconfigured catalog scope (no catalog schema or register key) answers the
	 * empty first page without any search: the ultra-fast path refuses like the full search.
	 */
	public function testGetLocalPublicationsUltraFastRefusesAnUnconfiguredCatalogScope(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsUltraFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);
		$this->config->method('getValueString')->willReturn('');
		$objectService->expects($this->never())->method('searchObjects');
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$result = $method->invoke($this->service, ['_limit' => 7, '_page' => 2], [], '', microtime(true));

		$this->assertSame([], $result['results']);
		$this->assertSame(0, $result['total']);
		$this->assertSame(7, $result['limit']);
		$this->assertSame(2, $result['page']);
		$this->assertSame(1, $result['pages']);
	}

	public function testGetLocalPublicationsUltraFastSkipFiltering(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsUltraFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 1, '_skip_filtering' => 'true'],
			[],
			'',
			microtime(true)
		);

		$this->assertTrue($result['_performance']['skipped_filtering']);
	}

	public function testGetLocalPublicationsUltraFastWithVirtualFacets(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsUltraFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
			'facets' => ['@self' => ['status' => ['type' => 'terms']]],
			'facetable' => ['@self' => ['status' => ['type' => 'categorical']]],
		]);

		$this->directoryService->method('getUniqueDirectories')->willReturn([]);
		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke(
			$this->service,
			[
				'_limit' => 10,
				'_page' => 1,
				'_facets' => ['@self' => ['directory' => true, 'catalogs' => true]],
			],
			[],
			'',
			microtime(true)
		);

		$this->assertArrayHasKey('facets', $result);
		$this->assertTrue($result['_performance']['processed_virtual_facets']);
	}

	public function testGetLocalPublicationsUltraFastWithMultiRegisterSchema(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalPublicationsUltraFast');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1', 'reg-2'],
			'schemas' => ['sch-1', 'sch-2'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(function ($query) {
				return is_array($query['@self']['register'])
					&& is_array($query['@self']['schema']);
			}))
			->willReturn([
				'results' => [],
				'total' => 0,
			]);

		$result = $method->invoke(
			$this->service,
			['_limit' => 10, '_page' => 1],
			[],
			'',
			microtime(true)
		);

		$this->assertArrayHasKey('results', $result);
	}

	// =======================================================================
	// getLocalCatalogs — with non-Entity catalog
	// =======================================================================

	public function testGetLocalCatalogsWithNonEntityCatalog(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalCatalogs');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		// Return a plain array (not an Entity object)
		$objectService->method('searchObjects')->willReturn([
			['id' => 'cat-array', 'title' => 'Array Catalog'],
		]);

		$result = $method->invoke($this->service);
		$this->assertCount(1, $result);
		$this->assertSame('cat-array', $result[0]['id']);
	}

	public function testGetLocalCatalogsSkipsEmptyId(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getLocalCatalogs');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'title' => 'No ID Catalog',
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$result = $method->invoke($this->service);
		$this->assertSame([], $result);
	}

	// =======================================================================
	// getExternalCatalogsFromListings — fallback labels
	// =======================================================================

	public function testGetExternalCatalogsFromListingsFallbackLabel(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'getExternalCatalogsFromListings');
		$method->setAccessible(true);

		$this->directoryService->method('getDirectory')->willReturn([
			'results' => [
				// Listing with id only (no catalog, no title)
				['id' => 'listing-no-title'],
			],
		]);

		$result = $method->invoke($this->service);
		$this->assertCount(1, $result);
		$this->assertSame('listing-no-title', $result[0]['key']);
		// Label falls back to catalogId which falls back to id
		$this->assertSame('listing-no-title', $result[0]['label']);
	}

	// =======================================================================
	// addVirtualFieldFacets — catalogs with both id and title
	// =======================================================================

	public function testAddVirtualFieldFacetsCatalogWithIdNoTitle(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-no-title',
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke($this->service, [], false, true);

		$buckets = $result['@self']['catalogs']['buckets'];
		$this->assertCount(1, $buckets);
		$this->assertSame('cat-no-title', $buckets[0]['key']);
		// getLocalCatalogs defaults title to 'Local Catalog' when missing
		$this->assertSame('Local Catalog', $buckets[0]['label']);
	}

	public function testAddVirtualFieldFacetsCatalogWithNoIdNoTitle(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'description' => 'no id, no title',
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$result = $method->invoke($this->service, [], false, true);

		$buckets = $result['@self']['catalogs']['buckets'];
		// getLocalCatalogs skips catalogs with empty id, so no local catalogs found
		// Default bucket is added when catalogBuckets is empty
		$this->assertSame('default', $buckets[0]['key']);
		$this->assertSame('Default Catalog', $buckets[0]['label']);
	}

	public function testAddVirtualFieldFacetsExternalCatalogsDeduplication(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'id' => 'cat-1',
			'title' => 'Test Catalog',
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		// External catalog has same key as local — should be deduplicated
		$this->directoryService->method('getDirectory')->willReturn([
			'results' => [
				['catalog' => 'cat-1', 'title' => 'Duplicate Catalog'],
			],
		]);

		$result = $method->invoke($this->service, [], false, true);

		$buckets = $result['@self']['catalogs']['buckets'];
		$this->assertCount(1, $buckets);
	}

	// =======================================================================
	// applyCumulativeOrdering — indexed array format
	// =======================================================================

	public function testApplyCumulativeOrderingIndexedArrayFormat(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'applyCumulativeOrdering');
		$method->setAccessible(true);

		$results = [
			['title' => 'B', 'score' => 1],
			['title' => 'A', 'score' => 2],
			['title' => 'C', 'score' => 3],
		];

		// Indexed format: [0 => ['field' => 'direction']]
		$ordered = $method->invoke($this->service, $results, [
			'_order' => [0 => ['score' => 'DESC']],
		]);

		$this->assertSame(3, $ordered[0]['score']);
		$this->assertSame(2, $ordered[1]['score']);
		$this->assertSame(1, $ordered[2]['score']);
	}

	public function testApplyCumulativeOrderingNonArrayDirection(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'applyCumulativeOrdering');
		$method->setAccessible(true);

		$results = [
			['title' => 'B'],
			['title' => 'A'],
		];

		// Non-string direction defaults to ASC — verify no crash and ordering is applied
		$ordered = $method->invoke($this->service, $results, [
			'_order' => ['title' => 123],
		]);

		// Should contain both results regardless of actual order
		$titles = array_column($ordered, 'title');
		$this->assertCount(2, $titles);
		$this->assertContains('A', $titles);
		$this->assertContains('B', $titles);
	}

	public function testApplyCumulativeOrderingKeepsEqualRowsInPlace(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'applyCumulativeOrdering');
		$method->setAccessible(true);

		$results = [
			['title' => 'B', 'score' => 1],
			['title' => 'A', 'score' => 1],
			['title' => 'C', 'score' => 1],
		];

		$ordered = $method->invoke($this->service, $results, [
			'_order' => ['score' => 'DESC'],
		]);

		$this->assertSame(['B', 'A', 'C'], array_column($ordered, 'title'));
	}

	/**
	 * Both ordering formats become field and direction pairs; an indexed entry
	 * orders by its first field, and a non-string direction orders ascending.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 *
	 * @return void
	 */
	public function testOrderInstructionsReadBothFormats(): void {
		$method = new \ReflectionMethod(objectOrMethod: CumulativeOrdering::class, method: 'orderInstructions');

		$this->assertSame(
			expected: [['field' => 'score', 'direction' => 'DESC'], ['field' => 'title', 'direction' => 'ASC']],
			actual: $method->invoke(new CumulativeOrdering(), [0 => ['score' => 'desc', 'title' => 'ASC'], 1 => ['title' => 'asc']])
		);
		$this->assertSame(
			expected: [['field' => 'title', 'direction' => 'ASC']],
			actual: $method->invoke(new CumulativeOrdering(), ['title' => 123])
		);
		$this->assertSame(
			expected: [['field' => 'score', 'direction' => 'ASC']],
			actual: $method->invoke(new CumulativeOrdering(), [0 => ['score' => 5]])
		);
	}

	/**
	 * `DESC` reverses a comparison; any other direction keeps it.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 *
	 * @return void
	 */
	public function testADescendingDirectionReversesTheComparison(): void {
		$method = new \ReflectionMethod(objectOrMethod: CumulativeOrdering::class, method: 'directed');

		$this->assertSame(expected: -1, actual: $method->invoke(null, 1, 'DESC'));
		$this->assertSame(expected: 1, actual: $method->invoke(null, 1, 'ASC'));
	}

	/**
	 * The first field that differs decides; a tie falls through to the next field.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 *
	 * @return void
	 */
	public function testTheOrderComparatorFallsThroughToTheNextField(): void {
		$method  = new \ReflectionMethod(objectOrMethod: CumulativeOrdering::class, method: 'orderComparator');
		$compare = $method->invoke(new CumulativeOrdering(), [['field' => 'score', 'direction' => 'DESC'], ['field' => 'title', 'direction' => 'ASC']]);

		$this->assertLessThan(expected: 0, actual: $compare(['score' => 2, 'title' => 'Banana'], ['score' => 1, 'title' => 'Apple']));
		$this->assertLessThan(expected: 0, actual: $compare(['score' => 1, 'title' => 'Apple'], ['score' => 1, 'title' => 'Banana']));
		$this->assertSame(expected: 0, actual: $compare(['score' => 1, 'title' => 'Apple'], ['score' => 1, 'title' => 'Apple']));
	}

	// =======================================================================
	// download — success path
	// =======================================================================

	public function testDownloadReturnsZipOnSuccess(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}

				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}

				return $fileService;
			});

		// A real ZIP in OpenRegister's shape, files at the root, so the metadata PDF can be piped into it (DWN-OR-001).
		$tmpFile = tempnam(sys_get_temp_dir(), 'test_zip_');
		$fixture = new \ZipArchive();
		$fixture->open($tmpFile, \ZipArchive::OVERWRITE);
		$fixture->addFromString('attachment1.txt', 'attachment content');
		$fixture->close();

		$sharedNode = $this->createMock(\OCP\Files\File::class);
		$sharedNode->method('getName')->willReturn('attachment1.txt');
		$fileService->method('getFiles')->willReturn([$sharedNode]);

		$fileService->method('createObjectFilesZip')
			->willReturn([
				'path' => $tmpFile,
				'filename' => 'test-files.zip',
				'mimeType' => 'application/zip',
			]);

		$this->downloadService->expects($this->once())
			->method('createPublicationFile')
			->with(
				$this->anything(),
				'pub-1',
				$this->callback(static fn (array $options): bool => $options['download'] === true && $options['publication'] === ['id' => 'pub-1'])
			)
			->willReturn(['filename' => 'pub-1.pdf', 'content' => '%PDF-1.4 metadata']);

		$response = $this->service->download('pub-1');
		$this->assertInstanceOf(DataDownloadResponse::class, $response);

		// The archive handed to the caller must carry the metadata PDF next to the
		// attachments streamed from OR's file service.
		$returnedPath = tempnam(sys_get_temp_dir(), 'returned_zip_');
		file_put_contents($returnedPath, $response->render());

		$returned = new \ZipArchive();
		$this->assertTrue($returned->open($returnedPath) === true);
		$entries = [];
		for ($i = 0; $i < $returned->numFiles; $i++) {
			$entries[] = $returned->getNameIndex($i);
		}

		$pdfBytes = $returned->getFromName('pub-1.pdf');
		$returned->close();
		unlink($returnedPath);

		$this->assertContains('pub-1.pdf', $entries, 'The metadata PDF must be present in the download ZIP.');
		$this->assertContains('Bijlagen/attachment1.txt', $entries);
		$this->assertSame('%PDF-1.4 metadata', $pdfBytes);
		// The temp ZIP is gone once read (readAndRemoveZip, maintainability-back-to-4.82 3.1).
		$this->assertFileDoesNotExist(filename: $tmpFile, message: 'The ZIP temp file must be removed after it is read.');
	}

	public function testDownloadPropagatesMetadataPdfError(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}

				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}

				return $fileService;
			});

		$tmpFile = tempnam(sys_get_temp_dir(), 'test_zip_');
		$fixture = new \ZipArchive();
		$fixture->open($tmpFile, \ZipArchive::OVERWRITE);
		$fixture->addFromString('Bijlagen/attachment1.txt', 'attachment content');
		$fixture->close();

		$fileService->method('createObjectFilesZip')
			->willReturn([
				'path' => $tmpFile,
				'filename' => 'test-files.zip',
				'mimeType' => 'application/zip',
			]);

		$this->downloadService->method('createPublicationFile')
			->willReturn(new \OCP\AppFramework\Http\JSONResponse(['error' => 'render failed'], 500));

		$response = $this->service->download('pub-1');

		$this->assertInstanceOf(\OCP\AppFramework\Http\JSONResponse::class, $response);
		$this->assertSame(500, $response->getStatus());
		$this->assertFileDoesNotExist($tmpFile, 'The ZIP temp file must be cleaned up on the error path.');
	}

	// =======================================================================
	// download — shared files only for anonymous callers
	// =======================================================================

	public function testDownloadGivesAnAnonymousCallerOnlySharedFiles(): void {
		$entries = $this->downloadEntriesFor($this->service, ['shared.pdf']);

		$this->assertContains('Bijlagen/shared.pdf', $entries);
		$this->assertContains('pub-1.pdf', $entries, 'The metadata PDF must stay in the download ZIP.');
		$this->assertNotContains('Bijlagen/unshared.pdf', $entries, 'An anonymous caller must not receive unshared files.');
	}

	public function testDownloadGivesASignedInCallerEveryReadableFile(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));

		$entries = $this->downloadEntriesFor($this->serviceWithSession($session), ['shared.pdf']);

		$this->assertContains('Bijlagen/shared.pdf', $entries);
		$this->assertContains('Bijlagen/unshared.pdf', $entries);
		$this->assertContains('pub-1.pdf', $entries);
	}

	public function testDownloadGivesAnAnonymousCallerOnlyTheMetadataWhenNoFileIsShared(): void {
		$entries = $this->downloadEntriesFor($this->service, []);

		$this->assertSame(['pub-1.pdf'], $entries);
	}

	/**
	 * Run download() on an object whose files folder holds `shared.pdf` and
	 * `unshared.pdf`, and return the entry names of the ZIP it hands back.
	 *
	 * @param PublicationService $service     The service under test.
	 * @param list<string>       $sharedNames Names of the files that carry a share.
	 *
	 * @return list<string> Entry names of the returned archive.
	 */
	private function downloadEntriesFor(PublicationService $service, array $sharedNames): array {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);
		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));

		$this->container->method('get')
			->willReturnCallback(fn (string $class) => match ($class) {
				\OCA\OpenCatalogi\Service\PublicationQueryService::class => $queryService,
				'OCA\OpenRegister\Service\ObjectService' => $objectService,
				default => $fileService,
			});

		$sharedNodes = [];
		foreach ($sharedNames as $sharedName) {
			$node = $this->createMock(\OCP\Files\File::class);
			$node->method('getName')->willReturn($sharedName);
			$sharedNodes[] = $node;
		}

		$fileService->method('getFiles')
			->willReturnCallback(fn ($object, ?bool $sharedFilesOnly = false): array => ($sharedFilesOnly === true) ? $sharedNodes : []);

		$tmpFile = tempnam(sys_get_temp_dir(), 'test_zip_');
		$fixture = new \ZipArchive();
		$fixture->open($tmpFile, \ZipArchive::OVERWRITE);
		$fixture->addFromString('shared.pdf', 'shared content');
		$fixture->addFromString('unshared.pdf', 'unshared content');
		$fixture->close();

		$fileService->method('createObjectFilesZip')
			->willReturn(['path' => $tmpFile, 'filename' => 'pub-1.zip', 'mimeType' => 'application/zip']);
		$this->downloadService->method('createPublicationFile')
			->willReturn(['filename' => 'pub-1.pdf', 'content' => '%PDF-1.4 metadata']);

		$response = $service->download('pub-1');
		$this->assertInstanceOf(DataDownloadResponse::class, $response);

		$returnedPath = tempnam(sys_get_temp_dir(), 'returned_zip_');
		file_put_contents($returnedPath, $response->render());
		$returned = new \ZipArchive();
		$this->assertTrue($returned->open($returnedPath) === true);
		$entries = [];
		for ($i = 0; $i < $returned->numFiles; $i++) {
			$entries[] = $returned->getNameIndex($i);
		}

		$returned->close();
		unlink($returnedPath);

		return $entries;
	}

	// =======================================================================
	// attachments — NotFoundException handling
	// =======================================================================

	public function testAttachmentsReturns404OnNotFoundException(): void {
		$this->mockConfiguredCatalogScope();
		$objectService = $this->createObjectServiceMock();
		$fileService = $this->createFileServiceMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		// The SCH-PFTS-CAT-002 read-rule guard (WOO-581) is not what these tests
		// are about: pass the schema scope through. The guard has its own tests.
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturn(['register' => 1, 'schema' => 1]);
		$catalog = $this->createSerializableObject(['registers' => [1], 'schemas' => [1]]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService, $fileService, $queryService) {
				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
					return $queryService;
				}
				return null;
			});

		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));
		$fileService->method('getFiles')
			->willThrowException(new \OCP\Common\Exception\NotFoundException('Folder not found'));

		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->attachments('pub-1');
		$this->assertSame(404, $response->getStatus());
		$data = json_decode($response->render(), true);
		$this->assertSame('Files folder not found', $data['error']);
	}

	// =======================================================================
	// getFederatedUsed — with timeout params
	// =======================================================================

	public function testGetFederatedUsedWithTimeoutParams(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('findByRelations')->willReturn([]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->expects($this->once())
			->method('getUsed')
			->with(
				'pub-1',
				$this->callback(function ($config) {
					return $config['timeout'] === 10
						&& $config['connect_timeout'] === 5;
				})
			)
			->willReturn(['results' => [], 'sources' => []]);

		$this->service->getFederatedUsed('pub-1', [
			'timeout' => '10',
			'connect_timeout' => '5',
		]);
	}

	// =======================================================================
	// getFederatedUses — with timeout params (code path)
	// =======================================================================

	public function testGetFederatedUsesWithTimeoutParams(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$pubObj = $this->createSerializableObject([
			'id' => 'pub-1',
			'relations' => [],
		]);
		$objectService->method('find')->willReturn($pubObj);

		$this->request->method('getParams')->willReturn([]);

		$result = $this->service->getFederatedUses('pub-1', [
			'timeout' => '10',
			'connect_timeout' => '5',
		]);

		$this->assertTrue($result['success']);
		$this->assertSame(200, $result['status']);
	}

	// =======================================================================
	// getFederatedPublication — timeout boundary values
	// =======================================================================

	public function testGetFederatedPublicationInvalidTimeoutIgnored(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$objectService->method('find')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->expects($this->once())
			->method('getPublication')
			->with(
				'pub-1',
				$this->callback(function ($config) {
					// Invalid timeout values (over max) should not be set
					return !isset($config['timeout']) && !isset($config['connect_timeout']);
				})
			)
			->willReturn([]);

		$this->service->getFederatedPublication('pub-1', [
			'timeout' => '999',
			'connect_timeout' => '999',
		]);
	}

	// =======================================================================
	// searchPublications — request param mapping
	// =======================================================================

	public function testSearchPublicationsMapsMultipleParameters(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// Configured scope, or the WOO-581 fail-closed returns before the mapping runs.
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject(['@self' => ['id' => 'obj-1']]);
		// Every mapped original is gone from the query and `_extend` is set. Which
		// value `_extend` ends up with is the mapping's own (known-odd) business.
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => isset($q['_extend']) === true
				&& array_intersect(['fields', 'facets', 'order', 'page', 'limit'], array_keys($q)) === []))
			->willReturn([
				'results' => [$resultObj],
				'total' => 1,
			]);

		// Multiple parameters that need mapping
		$this->request->method('getParams')->willReturn([
			'fields' => ['title'],
			'facets' => ['status'],
			'order' => ['title' => 'ASC'],
			'page' => 1,
			'limit' => 10,
		]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, null, null);
		$this->assertArrayHasKey('results', $result);
	}

	// =======================================================================
	// searchPublications — virtual facets with results
	// =======================================================================

	public function testSearchPublicationsAddsVirtualFacetsWhenRequested(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		// A configured catalog scope: with none, searchPublications() now fails closed (WOO-581).
		$this->mockConfiguredCatalogScope();

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);

		$resultObj = $this->createSerializableObject(['@self' => ['id' => 'obj-1']]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [$resultObj],
			'total' => 1,
			'facets' => ['@self' => ['status' => ['type' => 'terms']]],
		]);

		$this->directoryService->method('getUniqueDirectories')->willReturn([]);
		$this->directoryService->method('getDirectory')->willReturn(['results' => []]);

		$this->request->method('getParams')->willReturn([
			'_facets' => [
				'@self' => [
					'directory' => true,
					'catalogs' => true,
					'status' => true,
				],
			],
		]);

		$method = new \ReflectionMethod(PublicationService::class, 'searchPublications');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, null, null);
		$this->assertArrayHasKey('facets', $result);
		$this->assertArrayHasKey('directory', $result['facets']['@self']);
		$this->assertArrayHasKey('catalogs', $result['facets']['@self']);
	}

	// =======================================================================
	// addVirtualFieldFacets — directory without host
	// =======================================================================

	public function testAddVirtualFieldFacetsDirectoryWithoutHost(): void {
		$method = new \ReflectionMethod(PublicationService::class, 'addVirtualFieldFacets');
		$method->setAccessible(true);

		// Return a URL-like string that has no parseable host
		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['/just-a-path']);

		$result = $method->invoke($this->service, [], true, false);

		$buckets = $result['@self']['directory']['buckets'];
		$this->assertCount(2, $buckets);
		// Second bucket should use the raw URL as name since parse_url returns empty host
		$this->assertSame('/just-a-path', $buckets[1]['key']);
	}

	// =======================================================================
	// getAggregatedPublications — facetable requested but not in response
	// =======================================================================

	public function testGetAggregatedPublicationsWithFacetableRequested(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$this->directoryService->method('getPublications')->willReturn([
			'results' => [],
			'total' => 0,
		]);

		$result = $this->service->getAggregatedPublications(
			['_facetable' => 'true'],
			[],
			''
		);

		$this->assertArrayHasKey('facetable', $result);
	}

	// =======================================================================
	// getAggregatedPublications — nested facets unwrapping in federation
	// =======================================================================

	public function testGetAggregatedPublicationsNestedFacetsUnwrapped(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceAvailable($objectService);

		$this->config->method('getValueString')
			->willReturnMap([
				['opencatalogi', 'catalog_schema', '', 'schema-1'],
				['opencatalogi', 'catalog_register', '', 'register-1'],
			]);

		$catalog = $this->createSerializableObject([
			'registers' => ['reg-1'],
			'schemas' => ['sch-1'],
		]);
		$objectService->method('searchObjects')->willReturn([$catalog]);
		$objectService->method('searchObjectsPaginated')->willReturn([
			'results' => [],
			'total' => 0,
			'facets' => ['facets' => ['@self' => ['status' => ['type' => 'terms']]]],
		]);

		$this->request->method('getParams')->willReturn([]);

		$this->directoryService->method('getUniqueDirectories')
			->willReturn(['https://external.example.com']);

		$this->directoryService->method('getPublications')->willReturn([
			'results' => [],
			'total' => 0,
			'facets' => ['facets' => ['@self' => ['type' => ['type' => 'terms']]]],
		]);

		$result = $this->service->getAggregatedPublications([], [], '');

		$this->assertArrayHasKey('facets', $result);
	}

	// =======================================================================
	// compareValues — non-date string comparison
	// =======================================================================

	public function testCompareValuesNonDateStrings(): void {
		$method = new \ReflectionMethod(CumulativeOrdering::class, 'compareValues');
		$method->setAccessible(true);

		// Strings that cannot be parsed as dates
		$result = $method->invoke(new CumulativeOrdering(), 'abc', 'xyz');
		$this->assertLessThan(0, $result);
	}

	// =======================================================================
	// WOO-581 — the catalog-union scope is held to the read-rule guard
	// =======================================================================

	/**
	 * Wire the container like mockObjectServiceAvailable(), but with a
	 * query-service mock whose read-rule guard the test decides.
	 *
	 * @param MockObject $objectService The ObjectService mock.
	 * @param \Closure $guard What applySchemaScopeReadRuleGuard() returns for its input.
	 *
	 * @return MockObject The query-service mock, for further expectations.
	 */
	private function mockObjectServiceWithGuard(MockObject $objectService, \Closure $guard): MockObject {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnCallback($guard);

		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => $id === \OCA\OpenCatalogi\Service\PublicationQueryService::class ? $queryService : $objectService
		);

		return $queryService;
	}//end mockObjectServiceWithGuard()

	/**
	 * The union over every catalog — what `/api/federation/publications` searches
	 * — goes through the SCH-PFTS-CAT-002 guard. Before WOO-581 an anonymous
	 * caller read the full record of a schema without an `authorization` block
	 * in ANY catalog, listed or not.
	 *
	 * @return void
	 */
	public function testGetCatalogFiltersRoutesTheSchemaUnionThroughTheReadRuleGuard(): void {
		$objectService = $this->createObjectServiceMock();
		$received = null;
		$this->mockObjectServiceWithGuard(
			$objectService,
			static function (array $schemas) use (&$received): array {
				$received = $schemas;
				return array_values(array_diff($schemas, [56]));
			}
		);
		$this->mockConfiguredCatalogScope();

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => [20], 'schemas' => [28]]),
			$this->createSerializableObject(['registers' => [20], 'schemas' => [56]]),
		]);

		$result = $this->service->getCatalogFilters();

		$this->assertSame([28, 56], array_values($received), 'de guard krijgt de volledige unie');
		$this->assertSame([28], $result['schemas']);
		$this->assertSame([28], array_values($this->service->getAvailableSchemas()));
	}//end testGetCatalogFiltersRoutesTheSchemaUnionThroughTheReadRuleGuard()

	/**
	 * The ultra-fast federation path builds its own copy of the union. When the
	 * guard drops every schema it answers with an EMPTY page and never searches
	 * — an empty `@self.schema` is not "no schema filter".
	 *
	 * @return void
	 */
	public function testUltraFastPathFailsClosedWhenTheGuardEmptiesTheScope(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceWithGuard($objectService, static fn (array $schemas): array => []);
		$this->mockConfiguredCatalogScope();

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => [20], 'schemas' => [56]]),
		]);
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$result = $this->service->getAggregatedPublications(queryParams: ['_aggregate' => 'false', '_limit' => 10]);

		$this->assertSame([], $result['results']);
		$this->assertSame(0, $result['total']);
	}//end testUltraFastPathFailsClosedWhenTheGuardEmptiesTheScope()

	/**
	 * `_include_catalogs` sends federation through index() → searchPublications()
	 * instead of the ultra-fast path (which every request without it takes, even
	 * with `_ultra_fast=false`); same fail-closed on an emptied scope. That branch
	 * also serves `uses()` / `used()` and the MCP tool.
	 *
	 * @return void
	 */
	public function testSearchPublicationsFailsClosedWhenTheGuardEmptiesTheScope(): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceWithGuard($objectService, static fn (array $schemas): array => []);
		$this->mockConfiguredCatalogScope();
		$this->request->method('getParams')->willReturn([]);

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => [20], 'schemas' => [56]]),
		]);
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$result = $this->service->getAggregatedPublications(queryParams: ['_aggregate' => 'false', '_include_catalogs' => 'true', '_limit' => 10]);

		$this->assertSame([], $result['results']);
		$this->assertSame(0, $result['total'] ?? 0);
	}//end testSearchPublicationsFailsClosedWhenTheGuardEmptiesTheScope()

	/**
	 * WOO-581 review f7: the single-object federation routes (`/{id}`, `/uses`,
	 * `/used`, `/attachments`, `/download`) build their allowed set from
	 * getCatalogFilters(), so the guard reaches them too: an object in a dropped
	 * schema is a 404, and its location is never even looked up.
	 *
	 * @return void
	 */
	public function testShowIsA404WhenTheGuardDropsEverySchema(): void {
		$objectService = $this->createObjectServiceMock();
		$queryService = $this->mockObjectServiceWithGuard($objectService, static fn (array $schemas): array => []);
		$this->mockConfiguredCatalogScope();
		$this->request->method('getParams')->willReturn([]);

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => [20], 'schemas' => [56]]),
		]);
		$queryService->expects($this->never())->method('findObjectLocation');
		$objectService->expects($this->never())->method('find');

		$this->assertSame(404, $this->service->show('secret-object-uuid')->getStatus());
	}//end testShowIsA404WhenTheGuardDropsEverySchema()

	/**
	 * Both federation list paths for {@see testFederationListStripsTheCallersScopeKeys()}.
	 *
	 * @return array<string, array{0: array<string, string>}>
	 */
	public static function federationListPaths(): array {
		return [
			'ultra-fast path' => [[]],
			'searchPublications()' => [['_include_catalogs' => 'true']],
		];
	}

	/**
	 * WOO-581 review round 2 (f2): the rows followed the server's `@self.schema`,
	 * but OR's facet path reads `@self.schemas ?? _schemas` first, so a caller's
	 * `_schemas` / `@self[schemas]` (and `_registers`) steered the facets of
	 * `/api/federation/publications` to any schema. None of them reaches OR now,
	 * on either path; the guarded union does.
	 *
	 * @dataProvider federationListPaths
	 *
	 * @param array<string, string> $pathParams What selects the path.
	 *
	 * @return void
	 */
	public function testFederationListStripsTheCallersScopeKeys(array $pathParams): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceWithGuard($objectService, static fn (array $schemas): array => $schemas);
		$this->mockConfiguredCatalogScope();
		$callerScope = [
			'_schemas' => [56],
			'_registers' => [99],
			'_schema' => 56,
			'@self' => ['schemas' => [56], 'registers' => [99]],
		];
		$this->request->method('getParams')->willReturn($callerScope);

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => [20], 'schemas' => [28]]),
		]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => array_intersect(['_schemas', '_registers', '_schema'], array_keys($q)) === []
				&& ($q['@self']['schema'] ?? null) === 28
				&& ($q['@self']['register'] ?? null) === 20
				&& isset($q['@self']['schemas'], $q['@self']['registers']) === false))
			->willReturn(['results' => [], 'total' => 0]);

		$this->service->getAggregatedPublications(queryParams: $callerScope + $pathParams + ['_aggregate' => 'false', '_limit' => 10]);
	}//end testFederationListStripsTheCallersScopeKeys()

	/**
	 * WOO-581 review round 3 (f1): one guarded schema over two registers. Both
	 * federation paths wrote a scalar `@self.schema` next to the register list,
	 * which sent OR to `find((int) [20, 21])` — register 1 — or past the scope to
	 * the all-tables `_ids` lookup that uses()/used() rely on. The schema stays a
	 * list, and both lists reach OR's routers as the top-level `_schemas` /
	 * `_registers` (round 4: `@self.registers` is a column filter OR rejects).
	 *
	 * @dataProvider federationListPaths
	 *
	 * @param array<string, string> $pathParams What selects the path.
	 *
	 * @return void
	 */
	public function testFederationListKeepsTheSchemaAListOverSeveralRegisters(array $pathParams): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceWithGuard($objectService, static fn (array $schemas): array => array_values(array_diff($schemas, [56])));
		$this->mockConfiguredCatalogScope();
		$this->request->method('getParams')->willReturn([]);

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => [20, 21], 'schemas' => [28, 56]]),
		]);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with($this->callback(static fn (array $q): bool => $q['@self']['schema'] === [28]
				&& $q['_schemas'] === [28]
				&& $q['_registers'] === [20, 21]
				&& isset($q['@self']['registers']) === false))
			->willReturn(['results' => [], 'total' => 0]);

		$this->service->getAggregatedPublications(queryParams: $pathParams + ['_aggregate' => 'false', '_limit' => 10]);
	}//end testFederationListKeepsTheSchemaAListOverSeveralRegisters()

	/**
	 * WOO-581 review round 4 (f3): a union without registers is an empty scope on
	 * both paths — no search, which OR would otherwise run over every register
	 * that owns one of the schemas.
	 *
	 * @dataProvider federationListPaths
	 *
	 * @param array<string, string> $pathParams What selects the path.
	 *
	 * @return void
	 */
	public function testFederationListFailsClosedWithoutARegisterScope(array $pathParams): void {
		$objectService = $this->createObjectServiceMock();
		$this->mockObjectServiceWithGuard($objectService, static fn (array $schemas): array => $schemas);
		$this->mockConfiguredCatalogScope();
		$this->request->method('getParams')->willReturn([]);

		$objectService->method('searchObjects')->willReturn([
			$this->createSerializableObject(['registers' => [], 'schemas' => [28]]),
		]);
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$result = $this->service->getAggregatedPublications(queryParams: $pathParams + ['_aggregate' => 'false', '_limit' => 10]);
		$this->assertSame(0, $result['total']);
	}//end testFederationListFailsClosedWithoutARegisterScope()
	// =======================================================================
	// Catch branches and the SOLR-array root (coverage tail)
	// =======================================================================

	/**
	 * Wire a configured scope, one catalog, the given query service and the given services.
	 *
	 * @param object $objectService The ObjectService the container answers.
	 * @param object $queryService The PublicationQueryService the container answers.
	 * @param object|null $fileService The FileService the container answers, if any.
	 *
	 * @return void
	 */
	private function wireScopedServices(object $objectService, object $queryService, ?object $fileService = null): void {
		$this->mockConfiguredCatalogScope();
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')
			->willReturnCallback(
				static function (string $class) use ($objectService, $fileService, $queryService) {
					if ($class === \OCA\OpenCatalogi\Service\PublicationQueryService::class) {
						return $queryService;
					}

					if ($class === 'OCA\OpenRegister\Service\FileService') {
						return $fileService;
					}

					return $objectService;
				}
			);
	}

	/**
	 * A query service whose catalog-scope lookup is the given callback.
	 *
	 * @param \Closure $findObjectLocation Answers findObjectLocation().
	 *
	 * @return MockObject The double.
	 */
	private function queryServiceLocating(\Closure $findObjectLocation): MockObject {
		$queryService = $this->createMock(\OCA\OpenCatalogi\Service\PublicationQueryService::class);
		$queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$queryService->method('findObjectLocation')->willReturnCallback($findObjectLocation);

		return $queryService;
	}

	/**
	 * A scope lookup that throws fails closed: attachments() answers 404 and lists no files.
	 *
	 * @return void
	 */
	public function testAttachmentsFailClosedWhenTheScopeLookupThrows(): void {
		$objectService = $this->createObjectServiceMock();
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);
		$objectService->expects($this->never())->method('find');
		$fileService = $this->createFileServiceMock();
		$fileService->expects($this->never())->method('getFiles');

		$this->wireScopedServices(
			objectService: $objectService,
			queryService: $this->queryServiceLocating(static fn (): ?array => throw new RuntimeException('index unreachable')),
			fileService: $fileService
		);

		$response = $this->service->attachments('pub-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Not Found'], $response->getData());
	}

	/**
	 * A context lookup that throws after the scope check passed is swallowed: find() still
	 * runs without a register or schema, and a vanished files folder reads as "Object not found".
	 *
	 * @return void
	 */
	public function testAttachmentsKeepGoingWhenTheContextLookupThrowsAndAnswer404OnDoesNotExist(): void {
		$lookups = 0;
		$objectService = $this->createObjectServiceMock();
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);
		$objectService->expects($this->never())->method('setRegister');
		$objectService->expects($this->never())->method('setSchema');
		$objectService->expects($this->once())->method('find')->with('pub-1')
			->willReturn($this->createSerializableObject(['id' => 'pub-1']));
		$fileService = $this->createFileServiceMock();
		$fileService->expects($this->once())->method('getFiles')->with('pub-1', true)
			->willThrowException(new DoesNotExistException('gone'));
		$fileService->expects($this->never())->method('formatFiles');

		$this->wireScopedServices(
			objectService: $objectService,
			queryService: $this->queryServiceLocating(
				static function () use (&$lookups): ?array {
					$lookups++;
					if ($lookups === 1) {
						return ['register' => 1, 'schema' => 1];
					}

					throw new RuntimeException('index unreachable');
				}
			),
			fileService: $fileService
		);
		$this->request->method('getParams')->willReturn([]);

		$response = $this->service->attachments('pub-1');

		$this->assertSame(2, $lookups, 'The scope gate and the context lookup each ask once.');
		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Object not found'], $response->getData());
	}

	/**
	 * A ZIP the file service cannot build for a vanished object answers "Object not found",
	 * and no metadata PDF is rendered.
	 *
	 * @return void
	 */
	public function testDownloadAnswers404WhenTheZipFindsNoObject(): void {
		$objectService = $this->createObjectServiceMock();
		$objectService->method('searchObjects')->willReturn([$this->createSerializableObject(['registers' => [1], 'schemas' => [1]])]);
		$objectService->method('find')->willReturn($this->createSerializableObject(['id' => 'pub-1']));
		$fileService = $this->createFileServiceMock();
		$fileService->method('getFiles')->willReturn([]);
		$fileService->expects($this->once())->method('createObjectFilesZip')->with('pub-1')
			->willThrowException(new DoesNotExistException('gone'));
		$this->downloadService->expects($this->never())->method('createPublicationFile');

		$this->wireScopedServices(
			objectService: $objectService,
			queryService: $this->queryServiceLocating(static fn (): array => ['register' => 1, 'schema' => 1]),
			fileService: $fileService
		);

		$response = $this->service->download('pub-1');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Object not found'], $response->getData());
	}

	/**
	 * Run a private ZIP helper of the service.
	 *
	 * @param string $method The helper.
	 * @param array<string, mixed> $args Its arguments by name.
	 *
	 * @return mixed What it returns.
	 */
	private function zipHelper(string $method, array $args): mixed {
		return (new \ReflectionMethod(PublicationService::class, $method))->invokeArgs($this->service, $args);
	}

	/**
	 * A ZIP that cannot be read is refused, and the temporary path is still cleaned up.
	 *
	 * @return void
	 */
	public function testReadingAZipThatIsGoneThrows(): void {
		$missing = sys_get_temp_dir() . '/oc-zip-missing-' . uniqid() . '.zip';
		set_error_handler(static fn (): bool => true);
		try {
			$this->zipHelper(method: 'readAndRemoveZip', args: ['zipPath' => $missing]);
			$this->fail('A missing ZIP must not read as empty.');
		} catch (\Exception $e) {
			$this->assertSame('Failed to read ZIP file content', $e->getMessage());
		} finally {
			restore_error_handler();
		}

		$this->assertFileDoesNotExist($missing);
	}

	/**
	 * A file that is not a ZIP archive cannot take the metadata PDF.
	 *
	 * @return void
	 */
	public function testAddingToAFileThatIsNotAZipThrows(): void {
		$path = tempnam(sys_get_temp_dir(), 'oc-notzip-');
		file_put_contents($path, 'plain text, not an archive');
		try {
			$this->zipHelper(method: 'addFileToZip', args: ['zipPath' => $path, 'entryName' => 'pub.pdf', 'content' => '%PDF']);
			$this->fail('A non-ZIP must be refused.');
		} catch (\Exception $e) {
			$this->assertSame('Failed to open ZIP archive to add the publication metadata PDF', $e->getMessage());
		} finally {
			unlink($path);
		}
	}

	/**
	 * Only the entries whose file name is not on the keep list are named for removal.
	 *
	 * @return void
	 */
	public function testZipEntriesNotOnTheKeepListAreNamedForRemoval(): void {
		$path = tempnam(sys_get_temp_dir(), 'oc-zip-');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('a/keep.pdf', 'x');
		$zip->addFromString('b/drop.pdf', 'y');
		$zip->close();
		$zip->open($path);
		try {
			$names = $this->zipHelper(method: 'zipEntriesNotIn', args: ['zip' => $zip, 'keepNames' => ['keep.pdf']]);
		} finally {
			$zip->close();
			unlink($path);
		}

		$this->assertSame(['b/drop.pdf'], $names);
	}

	/**
	 * Filtering the unshared files of an archive that is not there is refused.
	 *
	 * @return void
	 */
	public function testRemovingEntriesFromAMissingZipThrows(): void {
		$this->expectExceptionMessage('Failed to open ZIP archive to remove unshared files');

		$this->zipHelper(method: 'removeZipEntriesNotIn', args: ['zipPath' => sys_get_temp_dir() . '/oc-zip-missing-' . uniqid() . '.zip', 'keepNames' => []]);
	}

	/**
	 * An entry whose Bijlagen/ name is already taken cannot be moved, and that is refused.
	 *
	 * @return void
	 */
	public function testMovingAnEntryOntoATakenAttachmentNameThrows(): void {
		$path = tempnam(sys_get_temp_dir(), 'oc-zip-');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('besluit.pdf', 'root copy');
		$zip->addFromString('Bijlagen/besluit.pdf', 'folder copy');
		$zip->close();

		try {
			$this->zipHelper(method: 'moveZipEntriesIntoAttachmentsFolder', args: ['zipPath' => $path]);
			$this->fail('A rename onto a taken name must be refused.');
		} catch (\Exception $e) {
			$this->assertSame('Failed to move an attachment into the Bijlagen folder of the ZIP archive', $e->getMessage());
		} finally {
			unlink($path);
		}
	}
}
