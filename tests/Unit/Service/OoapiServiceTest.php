<?php

/**
 * Unit tests for OoapiService.
 *
 * Covers OOAPI enablement, endpoint URL construction, the OOAPI-008
 * consumer-credential allowlist, and the catalog-scoped course/organization
 * lookups against a mocked OpenRegister ObjectService/SchemaMapper.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Contract\OoapiPage;
use OCA\OpenCatalogi\Contract\OoapiScope;
use OCA\OpenCatalogi\Service\OoapiMappingService;
use OCA\OpenCatalogi\Service\OoapiService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;

/**
 * Unit tests for OoapiService.
 */
class OoapiServiceTest extends TestCase {

	private ContainerInterface|MockObject $container;
	private IAppManager|MockObject $appManager;
	private IURLGenerator|MockObject $urlGenerator;
	private IAppConfig|MockObject $appConfig;
	private LoggerInterface|MockObject $logger;
	private OoapiService $service;

	protected function setUp(): void {
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->urlGenerator->method('getBaseUrl')->willReturn('https://host');

		$this->service = new OoapiService(
			$this->container,
			$this->appManager,
			new OoapiMappingService(),
			$this->urlGenerator,
			$this->appConfig,
			$this->logger = $this->createMock(LoggerInterface::class)
		);
	}

	public function testIsOoapiEnabled(): void {
		$this->assertTrue($this->service->isOoapiEnabled(['hasOoapi' => true]));
		$this->assertTrue($this->service->isOoapiEnabled(['hasOoapi' => 'true']));
		$this->assertFalse($this->service->isOoapiEnabled(['hasOoapi' => false]));
		$this->assertFalse($this->service->isOoapiEnabled([]));
	}

	public function testEndpointUrlIsAbsoluteAndStable(): void {
		$a = $this->service->endpointUrl('hva-onderwijs');
		$b = $this->service->endpointUrl('hva-onderwijs');
		$this->assertSame('https://host/apps/opencatalogi/api/catalogs/hva-onderwijs/ooapi/v5', $a);
		$this->assertSame($a, $b);
	}

	public function testIsConsumerAllowedTrueWhenAllowlistEmpty(): void {
		$this->appConfig->method('getValueString')->willReturn('');
		$this->assertTrue($this->service->isConsumerAllowed('any-user'));
	}

	public function testIsConsumerAllowedRestrictsToAllowlist(): void {
		$this->appConfig->method('getValueString')->willReturn('surf-consumer, hva-sync');
		$this->assertTrue($this->service->isConsumerAllowed('surf-consumer'));
		$this->assertTrue($this->service->isConsumerAllowed('hva-sync'));
		$this->assertFalse($this->service->isConsumerAllowed('random-user'));
	}

	/**
	 * Configure the container so ResolvesRegisterConfiguration-style lookups and
	 * OoapiService's own container calls resolve to a mocked ObjectService/SchemaMapper.
	 *
	 * @param \OCA\OpenRegister\Service\ObjectService|MockObject $objectService The mocked ObjectService.
	 * @param mixed $schemaMapper The mocked SchemaMapper (or null to skip).
	 *
	 * @return void
	 */
	private function wireOpenRegister($objectService, $schemaMapper = null): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			function (string $id) use ($objectService, $schemaMapper) {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}

				if ($id === 'OCA\OpenRegister\Db\SchemaMapper' && $schemaMapper !== null) {
					return $schemaMapper;
				}

				throw new \RuntimeException('unexpected container lookup: ' . $id);
			}
		);

	}//end wireOpenRegister()

	/**
	 * Build a real ObjectEntity instance carrying the given object payload.
	 *
	 * ObjectService::find() is typed `?ObjectEntity`, so a plain array cannot stand
	 * in for it under PHPUnit's return-type-checked mocks.
	 *
	 * The `@self` envelope in `$data` describes the *entity metadata*, not object
	 * content: ObjectEntity::jsonSerialize() REBUILDS `@self` from the entity's own
	 * declared properties (uuid/register/schema/...) and discards whatever `@self`
	 * key the object payload happens to carry. Hydrating those properties is
	 * therefore the only way to make the serialized envelope carry the intended
	 * metadata — stuffing `@self` into setObject() alone silently loses it.
	 *
	 * @param array<string, mixed> $data The object payload, with an optional `@self`
	 *                                   entity-metadata envelope.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity The hydrated entity.
	 */
	private function makeObjectEntity(array $data): \OCA\OpenRegister\Db\ObjectEntity {
		$self = ($data['@self'] ?? []);

		$entity = new \OCA\OpenRegister\Db\ObjectEntity();
		$entity->setObject($data);

		if (isset($self['uuid']) === true) {
			$entity->setUuid($self['uuid']);
		}

		if (isset($self['register']) === true) {
			$entity->setRegister($self['register']);
		}

		if (isset($self['schema']) === true) {
			$entity->setSchema($self['schema']);
		}

		return $entity;
	}//end makeObjectEntity()

	public function testListCoursesScopesQueryToCatalogAndAppliesIdentityMapping(): void {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(['x-ooapi' => ['resource' => 'course']]);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with(
				$this->callback(
					static function (array $query): bool {
						return ($query['catalog'] ?? null) === 'catalog-1'
							&& ($query['@self']['register'] ?? null) === 'reg-1'
							&& ($query['@self']['schema'] ?? null) === 'schema-1';
					}
				),
				true,
				true
			)
			->willReturn(
				[
					'results' => [
						['@self' => ['uuid' => 'course-1'], 'catalog' => 'catalog-1', 'code' => 'INF101', 'name' => 'Course 1'],
					],
					'next' => null,
				]
			);

		$this->wireOpenRegister($objectService, $schemaMapper);

		$result = $this->service->listCourses(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), new OoapiPage(1, 50));

		$this->assertCount(1, $result['items']);
		$this->assertSame('course-1', $result['items'][0]['courseId']);
		$this->assertSame('INF101', $result['items'][0]['code']);
		$this->assertFalse($result['hasNext']);
	}

	/**
	 * A mocked OpenRegister that serves the annotated schema and answers each
	 * collection query through $answer.
	 *
	 * @param callable $answer Receives the query and returns the paginated result.
	 *
	 * @return void
	 */
	private function wireCollection(callable $answer): void {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(['x-ooapi' => ['resource' => 'course']]);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturnCallback(
			static fn (array $query): array => $answer($query)
		);

		$this->wireOpenRegister($objectService, $schemaMapper);
	}//end wireCollection()

	/**
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#list-a-courses-offerings
	 *
	 * @return void
	 */
	public function testAListOfOfferingsIsFilteredToTheCourseAndHoldsExactlyItsOfferings(): void {
		$seen = [];
		$this->wireCollection(
			static function (array $query) use (&$seen): array {
				$seen = $query;
				$all = [
					['@self' => ['uuid' => 'o-1'], 'catalog' => 'catalog-1', 'courseId' => 'course-1'],
					['@self' => ['uuid' => 'o-2'], 'catalog' => 'catalog-1', 'courseId' => 'course-1'],
					['@self' => ['uuid' => 'o-3'], 'catalog' => 'catalog-1', 'courseId' => 'course-1'],
					['@self' => ['uuid' => 'o-4'], 'catalog' => 'catalog-1', 'courseId' => 'course-2'],
				];
				$wanted = array_values(array_filter($all, static fn (array $row): bool => $row['courseId'] === ($query['courseId'] ?? $row['courseId'])));

				return ['results' => $wanted, 'next' => null];
			}
		);

		$result = $this->service->listOfferings(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), new OoapiPage(1, 50), 'course-1');

		$this->assertSame('course-1', $seen['courseId']);
		$this->assertSame(['o-1', 'o-2', 'o-3'], array_column($result['items'], 'offeringId'));
	}//end testAListOfOfferingsIsFilteredToTheCourseAndHoldsExactlyItsOfferings()

	/**
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#large-course-list-paginates-without-gaps-or-duplicates
	 *
	 * @return void
	 */
	public function testPagingThroughTwoHundredFiftyCoursesShowsEachOnceAndNoPageIsTooLarge(): void {
		$rows = [];
		for ($i = 1; $i <= 250; $i++) {
			$rows[] = ['@self' => ['uuid' => 'course-' . $i], 'catalog' => 'catalog-1', 'code' => 'C' . $i];
		}

		$limits = [];
		$this->wireCollection(
			static function (array $query) use ($rows, &$limits): array {
				$limits[] = $query['_limit'];
				$slice = array_slice($rows, (($query['_page'] - 1) * $query['_limit']), $query['_limit']);
				$more = (($query['_page'] * $query['_limit']) < count($rows));

				return ['results' => $slice, 'next' => ($more === true) ? 'next' : null];
			}
		);

		$scope = new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1');
		$ids = [];
		$pages = 0;
		$number = 1;
		do {
			$page = $this->service->listCourses($scope, new OoapiPage($number, 100));
			$this->assertLessThanOrEqual(100, count($page['items']));
			array_push($ids, ...array_column($page['items'], 'courseId'));
			$pages++;
			$number++;
		} while ($page['hasNext'] === true && $pages < 10);

		$this->assertSame(3, $pages);
		$this->assertCount(250, $ids);
		$this->assertSame(250, count(array_unique($ids)));
		$this->assertSame('course-1', $ids[0]);
		$this->assertSame('course-250', $ids[249]);
		$this->assertSame([100, 100, 100], $limits);

		$this->service->listCourses($scope, new OoapiPage(1, 100000));
		$this->assertSame(OoapiService::MAX_PAGE_SIZE, end($limits));
	}//end testPagingThroughTwoHundredFiftyCoursesShowsEachOnceAndNoPageIsTooLarge()

	/**
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#offering-detail-carries-its-parent-course-reference
	 *
	 * @return void
	 */
	public function testAnOfferingDetailCarriesItsParentCourseAndProgramReference(): void {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(['x-ooapi' => ['resource' => 'offering']]);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->willReturn(
			$this->makeObjectEntity(['@self' => ['uuid' => 'offering-1', 'register' => 'reg-1', 'schema' => 'schema-1'], 'catalog' => 'catalog-1', 'courseId' => 'course-1', 'programId' => 'program-1'])
		);
		$this->wireOpenRegister($objectService, $schemaMapper);

		$result = $this->service->getResource(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), 'offering-1', 'offeringId');

		$this->assertSame('offering-1', $result['offeringId']);
		$this->assertSame('course-1', $result['courseId']);
		$this->assertSame('program-1', $result['programId']);
	}//end testAnOfferingDetailCarriesItsParentCourseAndProgramReference()

	/**
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#unannotated-schema-is-not-offered-as-an-ooapi-resource
	 *
	 * @return void
	 */
	public function testListCoursesReturnsEmptyWhenSchemaUnannotated(): void {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(['title' => 'course']);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$this->wireOpenRegister($objectService, $schemaMapper);

		$result = $this->service->listCourses(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), new OoapiPage(1, 50));

		$this->assertSame([], $result['items']);
	}

	/**
	 * Serving a course reads only OpenCatalogi's own OpenRegister objects: the
	 * service takes no HTTP client, so it cannot call the scholiq instance.
	 *
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#requirement-course-program-offering-resources-are-materialized-not-rendered-live-from-scholiq-ooapi-003
	 *
	 * @return void
	 */
	public function testTheServiceHasNoWayToCallAnotherInstance(): void {
		$types = [];
		foreach ((new \ReflectionClass(OoapiService::class))->getConstructor()->getParameters() as $parameter) {
			$types[] = (string) $parameter->getType();
		}

		$this->assertNotEmpty($types);
		$this->assertNotContains(\OCP\Http\Client\IClientService::class, $types);
		$this->assertNotContains(\OCP\Http\Client\IClient::class, $types);
	}

	public function testGetResourceReturnsNullWhenObjectBelongsToDifferentCatalog(): void {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(['x-ooapi' => ['resource' => 'course']]);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->willReturn(
			$this->makeObjectEntity(['@self' => ['uuid' => 'course-1', 'schema' => 'schema-1'], 'catalog' => 'catalog-OTHER', 'code' => 'X'])
		);

		$this->wireOpenRegister($objectService, $schemaMapper);

		$result = $this->service->getResource(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), 'course-1', 'courseId');

		$this->assertNull($result);
	}

	public function testGetResourceReturnsResourceWhenScopedToCatalog(): void {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(['x-ooapi' => ['resource' => 'course']]);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->willReturn(
			$this->makeObjectEntity(['@self' => ['uuid' => 'course-1', 'register' => 'reg-1', 'schema' => 'schema-1'], 'catalog' => 'catalog-1', 'code' => 'INF101', 'name' => 'Course'])
		);

		$this->wireOpenRegister($objectService, $schemaMapper);

		$result = $this->service->getResource(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), 'course-1', 'courseId');

		$this->assertNotNull($result);
		$this->assertSame('course-1', $result['courseId']);
		$this->assertSame('INF101', $result['code']);
	}

	/**
	 * A single resource is served only for its own catalog, register and schema,
	 * and never for a scope whose catalog has no id.
	 *
	 * @return void
	 */
	public function testASingleResourceOutsideTheRegisterOrWithoutACatalogIdReadsAsAbsent(): void {
		$cases = [
			'own register' => [['id' => 'catalog-1'], ['catalog' => 'catalog-1', 'register' => 'reg-1'], true],
			'catalog id of another type' => [['id' => 7], ['catalog' => '7', 'register' => 'reg-1'], false],
			'another register' => [['id' => 'catalog-1'], ['catalog' => 'catalog-1', 'register' => 'reg-9'], false],
			'no register on the object' => [['id' => 'catalog-1'], ['catalog' => 'catalog-1', 'register' => null], false],
			'catalog without id, object without catalog' => [['title' => 'x'], ['catalog' => null, 'register' => 'reg-1'], false],
			'empty catalog id, empty object catalog' => [['id' => ''], ['catalog' => '', 'register' => 'reg-1'], false],
			'null catalog id, object catalog null' => [['id' => null], ['catalog' => null, 'register' => 'reg-1'], false],
		];
		foreach ($cases as $name => [$catalog, $object, $served]) {
			$this->setUp();
			$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
			$schema->method('jsonSerialize')->willReturn(['x-ooapi' => ['resource' => 'course']]);
			$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
			$schemaMapper->method('find')->willReturn($schema);
			$data = ['@self' => ['uuid' => 'course-1', 'schema' => 'schema-1'], 'code' => 'INF101'];
			if ($object['register'] !== null) {
				$data['@self']['register'] = $object['register'];
			}

			if ($object['catalog'] !== null) {
				$data['catalog'] = $object['catalog'];
			}

			$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
			$objectService->method('find')->willReturn($this->makeObjectEntity($data));
			$this->wireOpenRegister($objectService, $schemaMapper);

			$result = $this->service->getResource(new OoapiScope($catalog, 'reg-1', 'schema-1'), 'course-1', 'courseId');
			$this->assertSame($served, $result !== null, $name);
		}
	}

	public function testRenderOrganizationReturnsNullWhenCatalogHasNoOrganization(): void {
		$result = $this->service->renderOrganization(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'));
		$this->assertNull($result);
	}

	public function testOrganizationByIdReturnsNullWhenIdDoesNotMatchCatalogsOwnOrganization(): void {
		$result = $this->service->organizationById(new OoapiScope(['id' => 'catalog-1', 'organization' => 'org-1'], 'reg-1', 'schema-1'), 'org-2');
		$this->assertNull($result);
	}

	/**
	 * @spec openspec/specs/ooapi-catalog-publication/spec.md#organisation-rendered-as-an-ooapi-organization
	 *
	 * @return void
	 */
	public function testOrganizationByIdRendersTheCatalogsOwningOrganization(): void {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(
			['x-ooapi' => ['resource' => 'organization', 'mapping' => ['name' => 'name']]]
		);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'org-1',
				'_extend' => [],
			]))->willReturn(
			$this->makeObjectEntity(['@self' => ['uuid' => 'org-1'], 'name' => 'Universiteit van Amsterdam'])
		);

		$this->wireOpenRegister($objectService, $schemaMapper);

		$result = $this->service->organizationById(new OoapiScope(['id' => 'catalog-1', 'organization' => 'org-1'], 'reg-1', 'schema-1'), 'org-1');

		$this->assertNotNull($result);
		$this->assertSame('org-1', $result['organizationId']);
		$this->assertSame('Universiteit van Amsterdam', $result['name']);
	}

	/**
	 * A course schema mapper, for the resource tests below.
	 *
	 * @return \OCA\OpenRegister\Db\SchemaMapper|MockObject
	 */
	private function courseSchemaMapper(): MockObject {
		$schema = $this->createMock(\OCA\OpenRegister\Db\Schema::class);
		$schema->method('jsonSerialize')->willReturn(['x-ooapi' => ['resource' => 'course']]);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		return $schemaMapper;
	}

	/**
	 * The single read asks find() for the id with no extension and every other argument at its default.
	 *
	 * @return void
	 */
	public function testTheSingleReadPassesOnlyTheIdAndNoExtension(): void {
		$calls = [];
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			function (...$arguments) use (&$calls): \OCA\OpenRegister\Db\ObjectEntity {
				$arguments = LegacyObjectArgs::positional(method: 'find', args: $arguments);
				$named = [];
				foreach (LegacyObjectArgs::parameters(\OCA\OpenRegister\Service\ObjectService::class, 'find') as $index => $parameter) {
					$passed = array_key_exists($index, $arguments);
					if ($passed === true && ($parameter->isDefaultValueAvailable() === false || $arguments[$index] !== $parameter->getDefaultValue() || $parameter->getName() === '_extend')) {
						$named[$parameter->getName()] = $arguments[$index];
					}
				}

				$calls[] = $named;
				return $this->makeObjectEntity(['@self' => ['uuid' => 'course-1', 'register' => 'reg-1', 'schema' => 'schema-1'], 'catalog' => 'catalog-1', 'code' => 'INF101']);
			}
		);
		$this->wireOpenRegister($objectService, $this->courseSchemaMapper());

		$this->assertNotNull($this->service->getResource(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), 'course-1', 'courseId'));
		$this->assertSame([['id' => 'course-1', '_extend' => []]], $calls);
	}

	/**
	 * The catalog comparison is strict: an id that only matches after type juggling is another catalog.
	 *
	 * @return void
	 */
	public function testACatalogIdOfAnotherTypeIsAnotherCatalog(): void {
		$cases = [
			'int scope, string object' => [7, '7', false],
			'string scope, int object' => ['7', 7, false],
			'int scope, int object' => [7, 7, true],
			'numeric string with spaces' => ['7', ' 7', false],
		];
		foreach ($cases as $name => [$scopeId, $objectCatalog, $served]) {
			$this->setUp();
			$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
			$objectService->method('find')->willReturn(
				$this->makeObjectEntity(['@self' => ['uuid' => 'course-1', 'register' => 'reg-1', 'schema' => 'schema-1'], 'catalog' => $objectCatalog, 'code' => 'INF101'])
			);
			$this->wireOpenRegister($objectService, $this->courseSchemaMapper());

			$result = $this->service->getResource(new OoapiScope(['id' => $scopeId], 'reg-1', 'schema-1'), 'course-1', 'courseId');
			$this->assertSame($served, $result !== null, $name);
		}
	}

	/**
	 * A failing read is logged with the id and reads as absent.
	 *
	 * @return void
	 */
	public function testAFailingReadIsLoggedAndReadsAsAbsent(): void {
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->willThrowException(new \RuntimeException('store down'));
		$this->wireOpenRegister($objectService, $this->courseSchemaMapper());
		$this->logger->expects($this->once())->method('debug')->with('[OoapiService] Resource not found', ['id' => 'course-1', 'error' => 'store down']);

		$this->assertNull($this->service->getResource(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), 'course-1', 'courseId'));
	}

	/**
	 * Without OpenRegister installed a read is logged and reads as absent, and a
	 * collection reads as empty because no schema mapping resolves.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterReadsAreAbsentAndCollectionsEmpty(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['files']);
		$this->container->expects($this->never())->method('get');
		$logged = [];
		$this->logger->method('debug')->willReturnCallback(
			static function (string $message, array $context) use (&$logged): void {
				$logged[] = [$message, $context['error']];
			}
		);

		$scope = new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1');
		$this->assertNull($this->service->getResource($scope, 'course-1', 'courseId'));
		$this->assertSame(['items' => [], 'pageNumber' => 1, 'pageSize' => 50, 'hasNext' => false], $this->service->listCourses($scope, new OoapiPage(1, 50)));
		$this->assertSame(
			[
				['[OoapiService] Resource not found', 'OpenRegister service is not available.'],
				['[OoapiService] Could not resolve x-ooapi mapping', 'OpenRegister SchemaMapper is not available.'],
			],
			$logged
		);
	}

	/**
	 * A listed row that is neither an array nor a serialisable object maps from an empty object.
	 *
	 * @return void
	 */
	public function testAListedRowThatIsNoObjectMapsFromNothing(): void {
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(['results' => ['not an object', 42], 'next' => null]);
		$this->wireOpenRegister($objectService, $this->courseSchemaMapper());

		$result = $this->service->listCourses(new OoapiScope(['id' => 'catalog-1'], 'reg-1', 'schema-1'), new OoapiPage(1, 50));

		$empty = (new OoapiMappingService())->buildResource(object: [], mapping: null, idField: 'courseId');
		$this->assertSame([$empty, $empty], $result['items']);
	}
}
