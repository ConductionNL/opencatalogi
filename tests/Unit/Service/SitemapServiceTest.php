<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

require_once __DIR__ . '/Support/FileFactsByExtension.php';

use OCA\OpenCatalogi\Http\XMLResponse;
use OCA\OpenCatalogi\Service\InstanceSettings;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\SitemapRequest;
use OCA\OpenCatalogi\Service\SitemapService;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Unit tests for SitemapService.
 */
class SitemapServiceTest extends TestCase {

	/**
	 * Double a class whose method set differs between this tree and CI.
	 *
	 * `Schema::getId()` is a magic `Entity` accessor in the real OpenRegister, so
	 * `createMock()` cannot configure it and PHPUnit raises
	 * MethodCannotBeConfiguredException. The local stub under tests/Stubs declares
	 * it as a real method, so the same call succeeds here and fails in CI. Splitting
	 * the list by `method_exists` at run time satisfies both: `onlyMethods` for what
	 * the class really declares, `addMethods` for what it resolves magically.
	 *
	 * Same helper as RegisterSchemaLinkServiceTest::environmentAwareDouble().
	 *
	 * @param class-string $class The class to double.
	 * @param array<int, string> $methods The methods to configure.
	 *
	 * @return MockObject The double.
	 */
	private function environmentAwareDouble(string $class, array $methods): MockObject {
		$existing = [];
		$absent = [];
		foreach ($methods as $method) {
			if (method_exists($class, $method) === true) {
				$existing[] = $method;
			} else {
				$absent[] = $method;
			}
		}

		$builder = $this->getMockBuilder($class)->disableOriginalConstructor();
		if ($existing !== []) {
			$builder->onlyMethods($existing);
		}

		if ($absent !== []) {
			$builder->addMethods($absent);
		}

		return $builder->getMock();
	}//end environmentAwareDouble()

	private ContainerInterface|MockObject $container;
	private IAppManager|MockObject $appManager;
	private SettingsService|MockObject $settingsService;
	private IURLGenerator|MockObject $urlGenerator;
	private IAppConfig|MockObject $config;
	private PublicationQueryService|MockObject $queryService;
	/**
	 * The category registry the service maps categories through.
	 *
	 * @var \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry
	 */
	private \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry $wooCategories;

	/** @var \Closure(array): array What the read-rule guard returns; pass-through by default. */
	private \Closure $guard;
	private SitemapService $service;

	protected function setUp(): void {
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->settingsService = $this->createMock(SettingsService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->config = $this->createMock(IAppConfig::class);

		// The page-size limit is now operator-tunable via the `sitemap_max_per_page`
		// app-config key; honour the default the production code passes.
		$this->config->method('getValueInt')
			->willReturnCallback(
				static fn (string $app, string $key, int $default = 0): int => $default
			);

		// Object visibility is enforced by OpenRegister RBAC inside the _rbac: true
		// searches. The query service is back as a dep for ONE thing: the
		// SCH-PFTS-CAT-002 read-rule guard (WOO-581 review). Pass-through here; the
		// WOO-581 tests below swap $this->guard.
		$this->guard = static fn (array $schemaIds): array => $schemaIds;
		$this->queryService = $this->createMock(PublicationQueryService::class);
		$this->queryService->method('applySchemaScopeReadRuleGuard')
			->willReturnCallback(fn (array $schemaIds): array => ($this->guard)($schemaIds));

		// A real registry over a mocked SettingsService: getObjectService() returns
		// null on the mock, so no local category is read and the registry serves the
		// 18 waardelijst members, which is what the two constants used to hold.
		$this->wooCategories = new \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry(
			\Unit\Support\RecordedTooiRegister::service(),
			$this->settingsService,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new \OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission(\Unit\Support\RecordedTooiRegister::service()),
		);

		$instance = new InstanceSettings($this->urlGenerator, $this->config);
		$this->service = new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			$instance,
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				\Unit\Support\RecordedTooiRegister::service(),
				$this->wooCategories,
				new OpenRegisterLookup($this->container, $this->appManager),
				\OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this),
				$instance
			),
			$this->queryService,
			$this->wooCategories
		);
	}

	// ──────────────────────────────────────────────────────────
	// The sitemap files the category registry serves
	// ──────────────────────────────────────────────────────────

	public function testTheRegistryServesOneSitemapPerWaardelijstMember(): void {
		$this->assertCount(18, $this->wooCategories->sitemapFiles());
	}

	public function testEveryWaardelijstMemberHasItsSitemapFile(): void {
		$files = $this->wooCategories->sitemapFiles();
		for ($i = 1; $i <= 18; $i++) {
			$key = sprintf('sitemapindex-diwoo-infocat%03d.xml', $i);
			$this->assertArrayHasKey($key, $files, "Missing key: $key");
		}
	}

	public function testTheFirstSitemapFileCarriesTheFirstCategoryTitle(): void {
		$this->assertEquals(
			'Wetten en algemeen verbindende voorschriften',
			$this->wooCategories->sitemapFiles()['sitemapindex-diwoo-infocat001.xml']
		);
	}

	public function testTheArt31CategoryIsTheEighteenthSitemapFile(): void {
		$this->assertEquals(
			'Inspanningsverplichting art 3.1 Woo',
			$this->wooCategories->sitemapFiles()['sitemapindex-diwoo-infocat018.xml']
		);
	}

	// ──────────────────────────────────────────────────────────
	// getObjectService (private, via reflection)
	// ──────────────────────────────────────────────────────────

	public function testGetObjectServiceAvailable(): void {
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($objectService);

		$method = $this->getPrivateMethod('getObjectService');
		$result = $method->invoke($this->service);

		$this->assertSame($objectService, $result);
	}

	public function testGetObjectServiceNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');

		$method = $this->getPrivateMethod('getObjectService');
		$method->invoke($this->service);
	}

	// ──────────────────────────────────────────────────────────
	// getFileService (private, via reflection)
	// ──────────────────────────────────────────────────────────

	public function testGetFileServiceAvailable(): void {
		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\FileService')
			->willReturn($fileService);

		$method = $this->getPrivateMethod('getFileService');
		$result = $method->invoke($this->service);

		$this->assertSame($fileService, $result);
	}

	public function testGetFileServiceNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister FileService is not available.');

		$method = $this->getPrivateMethod('getFileService');
		$method->invoke($this->service);
	}

	// ──────────────────────────────────────────────────────────
	// resolveSitemapRequest (private, via reflection)
	// ──────────────────────────────────────────────────────────

	public function testIsValidSitemapRequestNoSettings(): void {
		$this->settingsService->method('getSettings')
			->willReturn([]);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);

		$method = $this->getPrivateMethod('resolveSitemapRequest');
		$result = $method->invoke($this->service, new SitemapRequest('test-catalog', 'sitemapindex-diwoo-infocat001.xml'), $objectService);

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	public function testIsValidSitemapRequestInvalidCategoryCode(): void {
		$this->settingsService->method('getSettings')
			->willReturn([
				'availableRegisters' => [
					['title' => 'woo', 'id' => 'reg-1', 'schemas' => []],
				],
			]);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);

		$method = $this->getPrivateMethod('resolveSitemapRequest');
		$result = $method->invoke($this->service, new SitemapRequest('test-catalog', 'invalid-category.xml'), $objectService);

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	public function testIsValidSitemapRequestValidRequest(): void {
		$schemaTitle = 'Wetten en algemeen verbindende voorschriften';

		$this->settingsService->method('getSettings')
			->willReturn([
				'availableRegisters' => [
					[
						'title' => 'Woo',
						'id' => 'reg-woo',
						'schemas' => [
							['id' => 'sch-1', 'title' => $schemaTitle],
						],
					],
				],
				'configuration' => [
					'catalog_register' => 'cat-reg',
					'catalog_schema' => 'cat-sch',
				],
			]);

		// Mock catalog object with getObject() and getSlug().
		$catalogObj = new class {
			public function getObject(): array {
				return ['schemas' => ['sch-1', 'sch-2']];
			}

			public function getSlug(): string {
				return 'my-catalog';
			}

			public function jsonSerialize(): array {
				return ['slug' => 'my-catalog'];
			}
		};

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturn(['results' => [$catalogObj]]);

		$method = $this->getPrivateMethod('resolveSitemapRequest');

		$request = new SitemapRequest('my-catalog', 'sitemapindex-diwoo-infocat001.xml');
		$result = $method->invoke($this->service, $request, $objectService);
		$schemaId = $request->schemaId;
		$registerId = $request->registerId;

		$this->assertNull($result);
		$this->assertEquals('sch-1', $schemaId);
		$this->assertEquals('reg-woo', $registerId);
	}

	/**
	 * Every one of the 18 category codes resolves, given a catalogue whose
	 * register holds the schema titled after that category (woo-compliance
	 * task 7.2, REQ-WOO-003).
	 *
	 * @param int $number The category number, 1 to 18.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('everyCategoryNumber')]
	public function testEveryCategoryCodeResolvesForAConfiguredCatalogue(int $number): void {
		$code = sprintf('sitemapindex-diwoo-infocat%03d.xml', $number);
		$schemas = [];
		foreach (array_values($this->wooCategories->sitemapFiles()) as $index => $title) {
			$schemas[] = ['id' => 'sch-' . ($index + 1), 'title' => $title];
		}

		$this->settingsService->method('getSettings')->willReturn(
			[
				'availableRegisters' => [['title' => 'Woo', 'id' => 'reg-woo', 'schemas' => $schemas]],
				'configuration' => ['catalog_register' => 'cat-reg', 'catalog_schema' => 'cat-sch'],
			]
		);
		$catalogue = new class {
			public function getObject(): array {
				return ['schemas' => array_map(static fn (int $n): string => 'sch-' . $n, range(1, 18)), 'hasWooSitemap' => true];
			}

			public function getSlug(): string {
				return 'woo-catalogus';
			}

			public function jsonSerialize(): array {
				return ['slug' => 'woo-catalogus'];
			}
		};
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(['results' => [$catalogue]]);

		$request = new SitemapRequest('woo-catalogus', $code);
		$result = $this->getPrivateMethod('resolveSitemapRequest')->invoke($this->service, $request, $objectService);

		$this->assertNull($result, $code . ' must resolve');
		$this->assertSame('sch-' . $number, $request->schemaId);
		$this->assertSame('reg-woo', $request->registerId);
	}

	/**
	 * The category numbers 1 to 18.
	 *
	 * @return array<string, array{0: int}>
	 */
	public static function everyCategoryNumber(): array {
		$cases = [];
		for ($number = 1; $number <= 18; $number++) {
			$cases['infocat' . sprintf('%03d', $number)] = [$number];
		}

		return $cases;
	}

	/**
	 * A code outside 1 to 18 is refused with a 400, before any catalogue is read
	 * (woo-compliance task 7.3, REQ-WOO-007).
	 *
	 * @param string $code The out-of-range file name.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('outOfRangeCodes')]
	public function testAnOutOfRangeCategoryCodeIsRefused(string $code): void {
		$this->settingsService->method('getSettings')->willReturn(
			['availableRegisters' => [['title' => 'Woo', 'id' => 'reg-woo', 'schemas' => []]], 'configuration' => []]
		);
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$result = $this->getPrivateMethod('resolveSitemapRequest')->invoke($this->service, new SitemapRequest('woo-catalogus', $code), $objectService);

		$this->assertInstanceOf(XMLResponse::class, $result);
		$this->assertSame(400, $result->getStatus());
	}

	/**
	 * File names next to the 18 that are served.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function outOfRangeCodes(): array {
		return [
			'zero' => ['sitemapindex-diwoo-infocat000.xml'],
			'nineteen' => ['sitemapindex-diwoo-infocat019.xml'],
			'unpadded' => ['sitemapindex-diwoo-infocat1.xml'],
		];
	}

	public function testIsValidSitemapRequestEmptyCatalog(): void {
		$this->settingsService->method('getSettings')
			->willReturn([
				'availableRegisters' => [
					[
						'title' => 'Woo',
						'id' => 'reg-woo',
						'schemas' => [
							['id' => 'sch-1', 'title' => 'Wetten en algemeen verbindende voorschriften'],
						],
					],
				],
				'configuration' => [
					'catalog_register' => 'cat-reg',
					'catalog_schema' => 'cat-sch',
				],
			]);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturn(['results' => []]);

		$method = $this->getPrivateMethod('resolveSitemapRequest');
		$result = $method->invoke($this->service, new SitemapRequest('nonexistent-catalog', 'sitemapindex-diwoo-infocat001.xml'), $objectService);

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	public function testIsValidSitemapRequestSchemaNotInCatalog(): void {
		$this->settingsService->method('getSettings')
			->willReturn([
				'availableRegisters' => [
					[
						'title' => 'Woo',
						'id' => 'reg-woo',
						'schemas' => [
							['id' => 'sch-99', 'title' => 'Wetten en algemeen verbindende voorschriften'],
						],
					],
				],
				'configuration' => [
					'catalog_register' => 'cat-reg',
					'catalog_schema' => 'cat-sch',
				],
			]);

		// Catalog that does not contain sch-99 in its schemas.
		$catalogObj = new class {
			public function getObject(): array {
				return ['schemas' => ['sch-1', 'sch-2']];
			}
		};

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturn(['results' => [$catalogObj]]);

		$method = $this->getPrivateMethod('resolveSitemapRequest');
		$result = $method->invoke($this->service, new SitemapRequest('my-catalog', 'sitemapindex-diwoo-infocat001.xml'), $objectService);

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	public function testIsValidSitemapRequestJaarplanTitleMapping(): void {
		// Category 012 = 'Jaarplannen en jaarverslagen'
		// The code maps 'Jaarplan of jaarverslag' to 'Jaarplannen en jaarverslagen'.
		$this->settingsService->method('getSettings')
			->willReturn([
				'availableRegisters' => [
					[
						'title' => 'woo',
						'id' => 'reg-woo',
						'schemas' => [
							['id' => 'sch-12', 'title' => 'Jaarplan of jaarverslag'],
						],
					],
				],
				'configuration' => [
					'catalog_register' => 'cat-reg',
					'catalog_schema' => 'cat-sch',
				],
			]);

		$catalogObj = new class {
			public function getObject(): array {
				return ['schemas' => ['sch-12']];
			}

			public function getSlug(): string {
				return 'test-slug';
			}
		};

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturn(['results' => [$catalogObj]]);

		$method = $this->getPrivateMethod('resolveSitemapRequest');

		$request = new SitemapRequest('test-slug', 'sitemapindex-diwoo-infocat012.xml');
		$result = $method->invoke($this->service, $request, $objectService);
		$schemaId = $request->schemaId;
		$registerId = $request->registerId;

		$this->assertNull($result);
		$this->assertEquals('sch-12', $schemaId);
	}

	// ──────────────────────────────────────────────────────────
	// mapDiwooDocument (private, via reflection)
	// ──────────────────────────────────────────────────────────

	/**
	 * A sitemap service whose Woo-index fields come from a listener answering
	 * on integriq's event class (REQ-WIM-001).
	 *
	 * @param callable(\OCA\Integriq\Event\MappingExecutionRequestedEvent): void $answer How integriq answers.
	 * @param string $eventClass The event class the mapper dispatches.
	 *
	 * @return SitemapService
	 */
	private function mappedService(
		callable $answer,
		string $eventClass = \OCA\OpenCatalogi\Service\Disclosure\PublicationIndexFieldMapper::EVENT_CLASS
	): SitemapService {
		$dispatcher = $this->createMock(\OCP\EventDispatcher\IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(static function (object $event) use ($answer): void {
			$answer($event);
		});

		$instance = new InstanceSettings($this->urlGenerator, $this->config);

		return new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			$instance,
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				tooiVocabulary: \Unit\Support\RecordedTooiRegister::service(),
				categories: $this->wooCategories,
				openRegister: new OpenRegisterLookup($this->container, $this->appManager),
				fileFacts: \OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this),
				instance: $instance,
				fieldMapper: new \OCA\OpenCatalogi\Service\Disclosure\PublicationIndexFieldMapper($dispatcher, $eventClass)
			),
			$this->queryService,
			$this->wooCategories
		);
	}

	/**
	 * The publication and file the mapping tests share.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private static function mappedPublicationAndFile(): array {
		return [
			[
				'id' => 'pub-9',
				'title' => 'Besluit',
				'summary' => 'Besluit windpark Oostpolder',
				'category' => 'infocat014',
				'soortHandeling' => 'vaststelling',
				'tooiIdentifier' => 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855',
				'@self' => ['id' => 'pub-9', 'created' => '2024-01-15 10:00:00', 'updated' => '2024-06-20 14:30:00'],
			],
			['downloadUrl' => 'https://example.com/files/doc.pdf', 'extension' => 'pdf', 'published' => '2024-05-10 12:00:00'],
		];
	}

	/**
	 * When the mapping takes officieleTitel from the summary, the sitemap carries it (REQ-WIM-001).
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-index-fields-from-the-mapping/specs/woo-compliance/spec.md#requirement-woo-index-fields-come-from-the-editable-mapping-when-integriq-answers-req-wim-001
	 */
	public function testAMappedOfficialTitleIsInTheSitemap(): void {
		[$publication, $file] = self::mappedPublicationAndFile();
		$service = $this->mappedService(static function (\OCA\Integriq\Event\MappingExecutionRequestedEvent $event): void {
			$event->setOutput(['officieleTitel' => $event->getInput()['summary']]);
		});

		$doc = $this->getPrivateMethod('mapDiwooDocument')->invoke($service, $publication, $file)['diwoo:Document']['diwoo:DiWoo'];

		$this->assertSame(['diwoo:officieleTitel' => 'Besluit windpark Oostpolder'], $doc['diwoo:titelcollectie']);
		$this->assertSame('vaststelling', $doc['diwoo:documenthandelingen']['diwoo:documenthandeling']['diwoo:soortHandeling']['#text'], 'unmapped fields keep their built-in read');
	}

	/**
	 * Without integriq, or with a refused mapping, the document is exactly
	 * what it was before this change (REQ-WIM-002).
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-index-fields-from-the-mapping/specs/woo-compliance/spec.md#requirement-the-sitemap-never-depends-on-the-mapping-answering-req-wim-002
	 */
	public function testWithoutIntegriqTheSitemapIsUnchanged(): void {
		[$publication, $file] = self::mappedPublicationAndFile();
		$method = $this->getPrivateMethod('mapDiwooDocument');
		$before = json_encode($method->invoke($this->service, $publication, $file));

		$absent = $this->mappedService(static function (): void {
			self::fail('nothing is dispatched without integriq');
		}, 'OCA\\Missing\\MappingExecutionRequestedEvent');
		$refused = $this->mappedService(static function (\OCA\Integriq\Event\MappingExecutionRequestedEvent $event): void {
			$event->refuse('not on the list', 'not-allowed');
		});

		$this->assertSame($before, json_encode($method->invoke($absent, $publication, $file)));
		$this->assertSame($before, json_encode($method->invoke($refused, $publication, $file)));
	}

	public function testMapDiwooDocument(): void {
		// Fully value-list-bindable publication: category resolves to infocat014,
		// organisation carries a valid TOOI organisatie identifier, declared
		// handling type resolves through the DiWoo value list.
		$publication = [
			'id' => 'pub-1',
			'title' => '  Besluit op het Woo-verzoek  ',
			'category' => 'infocat014',
			'soortHandeling' => 'vaststelling',
			'tooiIdentifier' => 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855',
			'@self' => [
				'created' => '2024-01-15 10:00:00',
				'updated' => '2024-06-20 14:30:00',
				'owner' => 'admin',
				'organisation' => 'org-uuid-123',
				'published' => '2024-03-01 08:00:00',
			],
		];

		$file = [
			'downloadUrl' => 'https://example.com/files/doc.pdf',
			'extension' => 'pdf',
			'published' => '2024-05-10 12:00:00',
			'owner' => 'file-owner',
		];

		$method = $this->getPrivateMethod('mapDiwooDocument');
		$result = $method->invoke($this->service, $publication, $file);

		$this->assertSame(['loc', 'lastmod', 'diwoo:Document'], array_keys($result));
		$this->assertSame('https://example.com/files/doc.pdf', $result['loc']);
		// REQ-WSD-001: the publication was updated after the file was published,
		// so the document's lastmod is the publication's update.
		$this->assertSame('2024-06-20T14:30:00+00:00', $result['lastmod']);

		$doc = $result['diwoo:Document']['diwoo:DiWoo'];

		$this->assertArrayNotHasKey('loc', $doc);
		$this->assertArrayNotHasKey('lastmod', $doc);
		$this->assertEquals('2024-01-15', $doc['diwoo:creatiedatum']);
		$this->assertSame(['diwoo:officieleTitel' => 'Besluit op het Woo-verzoek'], $doc['diwoo:titelcollectie']);

		// Publisher @resource is bound to the TOOI organisatie identifier (WOO-TOOI-002).
		$this->assertEquals('https://identifier.overheid.nl/tooi/id/gemeente/gm0855', $doc['diwoo:publisher']['@resource']);
		$this->assertSame('', $doc['diwoo:publisher']['#text'], 'A user id is never the publisher.');

		// Format.
		$this->assertStringContainsString('PDF', $doc['diwoo:format']['@resource']);
		$this->assertEquals('pdf', $doc['diwoo:format']['#text']);

		// Classification bound to the official TOOI category URI (WOO-TOOI-001).
		$classification = $doc['diwoo:classificatiecollectie']['diwoo:informatiecategorieen']['diwoo:informatiecategorie'];
		$this->assertEquals('Woo-verzoeken en -besluiten', $classification['#text']);
		$this->assertEquals('https://identifier.overheid.nl/tooi/def/thes/kern/c_3baef532', $classification['@resource']);

		// Document handling — declared handling type resolves through the value list (WOO-TOOI-003).
		$handling = $doc['diwoo:documenthandelingen']['diwoo:documenthandeling'];
		$this->assertEquals('vaststelling', $handling['diwoo:soortHandeling']['#text']);
		$this->assertEquals('https://identifier.overheid.nl/tooi/def/thes/kern/c_641ecd76', $handling['diwoo:soortHandeling']['@resource']);
		$this->assertSame('2024-05-10T12:00:00+00:00', $handling['diwoo:atTime']);
	}

	/**
	 * A publication that names its organisation only by UUID gets the
	 * organisation's own tooiIdentifier as publisher, looked up once per
	 * organisation for the whole request (WOO-TOOI-002).
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testThePublisherIsLookedUpOncePerOrganisation(): void {
		$tooi = 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855';
		$organisations = $this->environmentAwareDouble(\OCA\OpenRegister\Db\OrganisationMapper::class, ['findByUuidFollowingMerge']);
		$organisations->expects($this->once())
			->method('findByUuidFollowingMerge')
			->with('org-uuid-123')
			->willReturn($this->organisation(name: 'Gemeente Zuiddrecht', tooi: $tooi));
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id): mixed => ($id === 'OCA\OpenRegister\Db\OrganisationMapper' ? $organisations : null)
		);

		$file = ['downloadUrl' => 'https://example.com/files/doc.pdf', 'extension' => 'pdf', 'owner' => 'file-owner'];
		$method = $this->getPrivateMethod('mapDiwooDocument');
		foreach (['pub-a', 'pub-b'] as $id) {
			$publication = ['id' => $id, 'category' => 'infocat014', '@self' => ['created' => '2024-01-15 10:00:00', 'organisation' => 'org-uuid-123']];
			$doc = $method->invoke($this->service, $publication, $file)['diwoo:Document']['diwoo:DiWoo'];
			$this->assertSame($tooi, $doc['diwoo:publisher']['@resource'], $id);
		}
	}

	/**
	 * A publication stamped with an organisation that was merged names the surviving organisation.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testAMergedOrganisationPublishesUnderTheOneItMergedInto(): void {
		$organisations = $this->environmentAwareDouble(\OCA\OpenRegister\Db\OrganisationMapper::class, ['findByUuid', 'findByUuidFollowingMerge']);
		$organisations->method('findByUuid')->willReturn($this->organisation(name: 'Gemeente Oud', tooi: null));
		$organisations->method('findByUuidFollowingMerge')->with('org-merged')->willReturn($this->organisation(name: 'Gemeente Samengevoegd', tooi: null));
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id): mixed => ($id === 'OCA\OpenRegister\Db\OrganisationMapper' ? $organisations : null)
		);

		$file = ['downloadUrl' => 'https://example.com/files/doc.pdf', 'extension' => 'pdf', 'owner' => 'file-owner'];
		$publication = ['id' => 'pub-m', 'category' => 'infocat014', '@self' => ['created' => '2024-01-15 10:00:00', 'organisation' => 'org-merged']];
		$doc = $this->getPrivateMethod('mapDiwooDocument')->invoke($this->service, $publication, $file)['diwoo:Document']['diwoo:DiWoo'];

		$this->assertSame('Gemeente Samengevoegd', $doc['diwoo:publisher']['#text']);
	}

	/**
	 * diwoo:atTime falls back to the publication's own publicationDate (RBAC model)
	 * when the file has no published timestamp. The removed object-level
	 * @self.published predicate is always empty for magic-mapped publications and
	 * MUST NOT be used.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testMapDiwooDocumentAtTimeFallsBackToPublicatiedatum(): void {
		$publication = [
			'id' => 'pub-3',
			'publicationDate' => '2024-04-02 09:30:00',
			// A leftover (dead) @self.published MUST be ignored.
			'@self' => ['published' => '2099-01-01 00:00:00'],
		];

		$file = [
			'downloadUrl' => 'https://example.com/files/besluit.pdf',
			'extension' => 'pdf',
			// No 'published' key on the file -> must fall back to publicationDate.
		];

		$method = $this->getPrivateMethod('mapDiwooDocument');
		$result = $method->invoke($this->service, $publication, $file);

		$handling = $result['diwoo:Document']['diwoo:DiWoo']['diwoo:documenthandelingen']['diwoo:documenthandeling'];
		$this->assertSame('2024-04-02T09:30:00+00:00', $handling['diwoo:atTime']);
	}

	public function testMapDiwooDocumentOmitsUnresolvedAxesAndReports(): void {
		// No organisation TOOI identifier, no resolvable category → both axes are
		// OMITTED (never leaked as a literal @resource) and reported (WOO-TOOI-004).
		$publication = [
			'id' => 'pub-2',
			'@self' => [],
		];

		$file = [
			'downloadUrl' => 'https://example.com/files/report.docx',
			'extension' => 'docx',
		];

		$violations = [];
		$method = $this->getPrivateMethod('mapDiwooDocument');
		$result = $method->invokeArgs($this->service, [$publication, $file, &$violations]);

		$doc = $result['diwoo:Document']['diwoo:DiWoo'];

		// Publisher @resource omitted (no TOOI id); human-readable #text still present.
		$this->assertArrayNotHasKey('@resource', $doc['diwoo:publisher']);

		// Unresolved informatiecategorie omitted entirely — no free-text @resource.
		$this->assertArrayNotHasKey('diwoo:classificatiecollectie', $doc);

		// soortHandeling still binds to the default value-list member.
		$handling = $doc['diwoo:documenthandelingen']['diwoo:documenthandeling'];
		$this->assertEquals('ontvangst', $handling['diwoo:soortHandeling']['#text']);
		$this->assertEquals('https://identifier.overheid.nl/tooi/def/thes/kern/c_dfcee535', $handling['diwoo:soortHandeling']['@resource']);

		// Format should be uppercase extension in URI.
		$this->assertStringContainsString('DOCX', $doc['diwoo:format']['@resource']);
		$this->assertEquals('docx', $doc['diwoo:format']['#text']);

		// Both unresolved axes reported by the validator.
		$axes = array_column($violations, 'axis');
		$this->assertContains('publisher', $axes);
		$this->assertContains('informatiecategorie', $axes);
		$this->assertContains('officieleTitel', $axes);
		$this->assertArrayNotHasKey('diwoo:titelcollectie', $doc);
	}

	/**
	 * Woo-compliance 4.3: a file with neither a modified nor a published time
	 * takes the publication's update as its lastmod.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-compliance/specs/woo-compliance/spec.md
	 */
	public function testAFileWithoutTimesTakesThePublicationsUpdateAsLastmod(): void {
		$publication = ['id' => 'pub-4', 'title' => 'Besluit', '@self' => ['updated' => '2024-07-01 09:00:00']];
		$file = ['downloadUrl' => 'https://example.com/files/b.pdf', 'extension' => 'pdf'];

		$result = $this->getPrivateMethod(methodName: 'mapDiwooDocument')->invoke($this->service, $publication, $file);

		$this->assertSame(expected: '2024-07-01T09:00:00+00:00', actual: $result['lastmod']);
	}

	/**
	 * Woo-compliance 4.4, as the publisher is now drawn: the publication's owner
	 * and the file's owner never become the publisher; without an organisation the
	 * publisher text is empty and the gap is reported.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-compliance/specs/woo-compliance/spec.md
	 */
	public function testNoOwnerEverBecomesThePublisher(): void {
		$publication = ['id' => 'pub-5', 'title' => 'Besluit', '@self' => ['owner' => 'alice']];
		$file = ['downloadUrl' => 'https://example.com/files/c.pdf', 'extension' => 'pdf', 'owner' => 'bob'];

		$violations = [];
		$result = $this->getPrivateMethod(methodName: 'mapDiwooDocument')->invokeArgs($this->service, [$publication, $file, &$violations]);

		$publisher = $result['diwoo:Document']['diwoo:DiWoo']['diwoo:publisher'];
		$this->assertSame(expected: '', actual: $publisher['#text']);
		$this->assertArrayNotHasKey(key: '@resource', array: $publisher);
		$this->assertContains(
			needle: ['documentLoc' => 'https://example.com/files/c.pdf', 'axis' => 'publisher', 'reason' => 'organisation has no name'],
			haystack: $violations
		);
	}

	/**
	 * Woo-compliance 4.5: a file without a download URL maps to an empty loc
	 * rather than throwing; the sitemap page itself lists only files that have one.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-compliance/specs/woo-compliance/spec.md
	 */
	public function testAFileWithoutADownloadUrlMapsToAnEmptyLoc(): void {
		$publication = ['id' => 'pub-6', 'title' => 'Besluit', '@self' => ['updated' => '2024-07-01 09:00:00']];

		$result = $this->getPrivateMethod(methodName: 'mapDiwooDocument')->invoke($this->service, $publication, ['extension' => 'pdf']);

		$this->assertSame(expected: '', actual: $result['loc']);
		$this->assertSame(expected: ['loc', 'lastmod', 'diwoo:Document'], actual: array_keys($result));
	}

	/**
	 * Woo-compliance 4.7: the format text is the lowercase extension and its
	 * resource the uppercase EU file type, whatever case the file carries.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-compliance/specs/woo-compliance/spec.md
	 */
	public function testTheFormatTextIsTheLowercaseExtension(): void {
		$publication = ['id' => 'pub-7', 'title' => 'Besluit', '@self' => []];
		$file = ['downloadUrl' => 'https://example.com/files/D.PDF', 'extension' => 'PDF'];

		$document = $this->getPrivateMethod(methodName: 'mapDiwooDocument')->invoke($this->service, $publication, $file);
		$format = $document['diwoo:Document']['diwoo:DiWoo']['diwoo:format'];

		$this->assertSame(expected: 'pdf', actual: $format['#text']);
		$this->assertSame(expected: 'http://publications.europa.eu/resource/authority/file-type/PDF', actual: $format['@resource']);
	}

	/**
	 * Woo-compliance 4.8: a publication with three downloadable files gives three
	 * documents on its sitemap page, one per file, in file order.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-compliance/specs/woo-compliance/spec.md
	 */
	public function testEachFileOfAPublicationIsOneDocument(): void {
		$this->setupValidSitemapContext(registerId: 'reg-woo', schemaId: 'sch-1');
		$catalogObj = $this->createCatalogObj(schemas: ['sch-1']);
		$pubObject = $this->createSerializableObject(data: [
			'id' => 'pub-8',
			'title' => 'Besluit met bijlagen',
			// A category and a publisher with a TOOI identifier, or every document is held back (REQ-DWP-004).
			'wooCategory' => 'infocat001',
			'@self' => ['created' => '2024-01-01', 'updated' => '2024-06-01', 'organisation' => 'org-uuid-1'],
		]);

		$files = [];
		foreach (['besluit', 'bijlage-1', 'bijlage-2'] as $name) {
			$files[] = ['downloadUrl' => "https://example.com/files/$name.pdf", 'extension' => 'pdf', 'published' => '2024-03-01'];
		}

		$fileService = $this->createMock(originalClassName: \OCA\OpenRegister\Service\FileService::class);
		$fileService->method('getFiles')->willReturn(['some-file-data']);
		$fileService->method('formatFiles')->willReturn(['results' => $files]);

		$objectService = $this->createMock(originalClassName: \OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(static function (array $query = []) use ($pubObject, $catalogObj): array {
				if (isset($query['slug']) === true) {
					return ['results' => [$catalogObj]];
				}

				return ['results' => [$pubObject]];
			});

		$organisations = $this->environmentAwareDouble(class: \OCA\OpenRegister\Db\OrganisationMapper::class, methods: ['findByUuidFollowingMerge']);
		$organisations->method('findByUuidFollowingMerge')->willReturn(
			$this->organisation(name: 'Gemeente Voorbeeld', tooi: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855')
		);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')
			->willReturnCallback(static function ($id) use ($objectService, $fileService, $organisations) {
				return match ($id) {
					'OCA\OpenRegister\Service\ObjectService' => $objectService,
					'OCA\OpenRegister\Service\FileService' => $fileService,
					'OCA\OpenRegister\Db\OrganisationMapper' => $organisations,
					default => null,
				};
			});

		$result = $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1);

		$dom = new \DOMDocument();
		$dom->loadXML($result->render());
		$locs = [];
		foreach ($dom->getElementsByTagNameNS(StandardsVersionService::SITEMAP_NAMESPACE, 'url') as $url) {
			$locs[] = $url->getElementsByTagNameNS(StandardsVersionService::SITEMAP_NAMESPACE, 'loc')->item(0)->textContent;
		}

		$this->assertSame(
			expected: ['https://example.com/files/besluit.pdf', 'https://example.com/files/bijlage-1.pdf', 'https://example.com/files/bijlage-2.pdf'],
			actual: $locs
		);
		$this->assertSame(expected: 3, actual: $dom->getElementsByTagName('DiWoo')->length);
	}

	/**
	 * A withdrawn publication stays out of the sitemap: every publication read runs under RBAC (RET-006).
	 *
	 * The double answers like OpenRegister's public read rules: under RBAC it drops the publication whose
	 * depublication date has passed, without RBAC it would hand both over. So the test fails when the
	 * sitemap reads publications with RBAC off.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-2.3
	 */
	public function testAWithdrawnPublicationIsNotInTheSitemap(): void {
		$this->setupValidSitemapContext(registerId: 'reg-woo', schemaId: 'sch-1');
		$catalogObj = $this->createCatalogObj(schemas: ['sch-1']);
		$public = $this->createSerializableObject(data: [
			'id' => 'pub-public',
			'title' => 'Besluit parkeren',
			'wooCategory' => 'infocat001',
			'@self' => ['created' => '2026-01-01', 'updated' => '2026-06-01', 'organisation' => 'org-uuid-1'],
		]);
		$withdrawn = $this->createSerializableObject(data: [
			'id' => 'pub-withdrawn',
			'title' => 'Besluit ingetrokken',
			'wooCategory' => 'infocat001',
			'depublicationDate' => '2026-11-22T09:00:00+00:00',
			'@self' => ['created' => '2026-01-01', 'updated' => '2026-11-22', 'organisation' => 'org-uuid-1'],
		]);

		$fileService = $this->createMock(originalClassName: \OCA\OpenRegister\Service\FileService::class);
		$fileService->method('getFiles')->willReturnCallback(static fn (string $object): array => [$object]);
		$fileService->method('formatFiles')->willReturnCallback(
			static fn (array $files): array => [
				'results' => [['downloadUrl' => 'https://example.com/files/' . $files[0] . '.pdf', 'extension' => 'pdf', 'published' => '2026-03-01']],
			]
		);

		$reads = [];
		$objectService = $this->createMock(originalClassName: \OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(static function (array $query = [], bool $_rbac = true) use ($public, $withdrawn, $catalogObj, &$reads): array {
				if (isset($query['slug']) === true) {
					return ['results' => [$catalogObj]];
				}

				$reads[] = $_rbac;
				if ($_rbac === true) {
					return ['results' => [$public]];
				}

				return ['results' => [$public, $withdrawn]];
			});

		$organisations = $this->environmentAwareDouble(class: \OCA\OpenRegister\Db\OrganisationMapper::class, methods: ['findByUuidFollowingMerge']);
		$organisations->method('findByUuidFollowingMerge')->willReturn(
			$this->organisation(name: 'Gemeente Voorbeeld', tooi: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855')
		);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')
			->willReturnCallback(static function ($id) use ($objectService, $fileService, $organisations) {
				return match ($id) {
					'OCA\OpenRegister\Service\ObjectService' => $objectService,
					'OCA\OpenRegister\Service\FileService' => $fileService,
					'OCA\OpenRegister\Db\OrganisationMapper' => $organisations,
					default => null,
				};
			});

		$xml = $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1)->render();

		$this->assertStringContainsString(needle: 'https://example.com/files/pub-public.pdf', haystack: $xml);
		$this->assertStringNotContainsString(needle: 'pub-withdrawn', haystack: $xml);
		$this->assertStringNotContainsString(needle: 'Besluit ingetrokken', haystack: $xml);
		$this->assertNotEmpty(actual: $reads);
		$this->assertSame(expected: array_fill(0, count($reads), true), actual: $reads);
	}//end testAWithdrawnPublicationIsNotInTheSitemap()

	// ──────────────────────────────────────────────────────────
	// buildSitemapIndex
	// ──────────────────────────────────────────────────────────

	public function testBuildSitemapIndexInvalidCategory(): void {
		$this->setupAppManagerAndContainer();

		$this->settingsService->method('getSettings')
			->willReturn([
				'availableRegisters' => [
					['title' => 'Woo', 'id' => 'reg-1', 'schemas' => []],
				],
			]);

		$result = $this->service->buildSitemapIndex('catalog-slug', 'invalid-category.xml');

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	public function testBuildSitemapIndexEmptyResults(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) {
				// Catalog search.
				if (isset($query['slug'])) {
					return ['results' => [$this->createCatalogObj(['sch-1'])]];
				}
				// Publications search - empty.
				return ['results' => [], 'total' => 0];
			});

		$this->setupAppManagerAndContainer($objectService);

		$result = $this->service->buildSitemapIndex('my-catalog', 'sitemapindex-diwoo-infocat001.xml');

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	/**
	 * A hidden category keeps its sitemap index: served, well formed, in the sitemaps.org namespace, with no entries.
	 *
	 * Hiding only takes a category out of the officer's pick lists and the public
	 * filter; the registry the sitemaps read still serves it, and a category with
	 * publications cannot be hidden, so its index lists nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-categories-that-do-not-apply-are-hidden-and-their-sitemap-stays-valid-req-wvl-004
	 */
	public function testAHiddenCategoryServesAnEmptyValidIndex(): void {
		$store = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore::class);
		$store->method('forScheme')->willReturn(['https://identifier.overheid.nl/tooi/def/thes/kern/c_c76862ab' => ['hidden' => true, 'order' => null]]);
		$curated = new \OCA\OpenCatalogi\Service\ValueList\CuratedCategoryRegistry(registry: $this->wooCategories, choices: $store);
		$this->assertTrue(condition: $curated->all()['infocat007']['hidden'], message: 'the administrator hid it');
		$this->assertArrayHasKey(key: 'sitemapindex-diwoo-infocat007.xml', array: $curated->sitemapFiles(), message: 'its sitemap stays');

		$this->settingsService->method('getSettings')->willReturn([
			'availableRegisters' => [['title' => 'Woo', 'id' => 'reg-woo', 'schemas' => [['id' => 'sch-7', 'title' => 'Vergaderstukken Staten-Generaal']]]],
			'configuration' => ['catalog_register' => 'cat-reg', 'catalog_schema' => 'cat-sch'],
		]);
		$catalog = ['results' => [$this->createCatalogObj(schemas: ['sch-7'])]];
		$objectService = $this->createMock(originalClassName: \OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturnCallback(
			static function (array $query = []) use ($catalog): array {
				if (isset($query['slug']) === true) {
					return $catalog;
				}

				return ['results' => [], 'total' => 0];
			}
		);
		$this->setupAppManagerAndContainer(objectService: $objectService);
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://example.com');

		$result = $this->service->buildSitemapIndex('my-catalog', 'sitemapindex-diwoo-infocat007.xml');

		$this->assertSame(expected: 200, actual: $result->getStatus());
		$dom = new \DOMDocument();
		$this->assertTrue(condition: $dom->loadXML($result->render()), message: 'well formed');
		$this->assertSame(expected: 'sitemapindex', actual: $dom->documentElement->localName);
		$this->assertSame(expected: 'http://www.sitemaps.org/schemas/sitemap/0.9', actual: $dom->documentElement->namespaceURI);
		$this->assertSame(expected: 0, actual: $dom->getElementsByTagNameNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'sitemap')->length);
	}//end testAHiddenCategoryServesAnEmptyValidIndex()

	public function testBuildSitemapIndexValidRequest(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');

		$pubObject = $this->createSerializableObject([
			'@self' => ['updated' => '2024-06-15 10:00:00'],
		]);

		$catalogObj = $this->createCatalogObj(['sch-1']);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$callCount = 0;
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) use ($pubObject, $catalogObj, &$callCount) {
				$callCount++;
				// Catalog search.
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}
				// Publications search.
				return [
					'results' => [$pubObject],
					'total' => 1,
					'next' => null,
				];
				return null;
			});

		$this->setupAppManagerAndContainer($objectService);

		$this->urlGenerator->method('getBaseUrl')
			->willReturn('https://example.com');

		$result = $this->service->buildSitemapIndex('my-catalog', 'sitemapindex-diwoo-infocat001.xml');

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	public function testBuildSitemapIndexWithPagination(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');

		$pubObject1 = $this->createSerializableObject([
			'@self' => ['updated' => '2024-06-15 10:00:00'],
		]);
		$pubObject2 = $this->createSerializableObject([
			'@self' => ['updated' => '2024-05-10 08:00:00'],
		]);

		$catalogObj = $this->createCatalogObj(['sch-1']);

		$pageCallCount = 0;
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) use ($pubObject1, $pubObject2, $catalogObj, &$pageCallCount) {
				// Catalog search.
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}

				// Publications search with pagination.
				$pageCallCount++;
				if ($pageCallCount === 1) {
					return [
						'results' => [$pubObject1],
						'total' => 2,
						'next' => 'page2-cursor',
					];
				}

				// Second page.
				return [
					'results' => [$pubObject2],
					'total' => 2,
					'next' => null,
				];
			});

		$this->setupAppManagerAndContainer($objectService);

		$this->urlGenerator->method('getBaseUrl')
			->willReturn('https://example.com');

		$result = $this->service->buildSitemapIndex('my-catalog', 'sitemapindex-diwoo-infocat001.xml');

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	// ──────────────────────────────────────────────────────────
	// buildSitemap
	// ──────────────────────────────────────────────────────────

	public function testBuildSitemapValidRequest(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');

		$catalogObj = $this->createCatalogObj(['sch-1']);

		$pubObject = $this->createSerializableObject([
			'id' => 'pub-1',
			'tooiCategorieNaam' => 'Test Category',
			'tooiCategorieUri' => 'https://tooi/cat',
			'@self' => [
				'created' => '2024-01-01',
				'updated' => '2024-06-01',
				'owner' => 'admin',
				'organisation' => 'https://org',
			],
		]);

		$fileData = [
			'results' => [
				[
					'downloadUrl' => 'https://example.com/file.pdf',
					'extension' => 'pdf',
					'published' => '2024-03-01',
				],
			],
		];

		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$fileService->method('getFiles')
			->willReturn(['some-file-data']);
		$fileService->method('formatFiles')
			->willReturn($fileData);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) use ($pubObject, $catalogObj) {
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}
				return ['results' => [$pubObject]];
			});

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(function ($id) use ($objectService, $fileService) {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($id === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				return null;
			});

		$result = $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1);

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	/**
	 * An OpenRegister organisation: the real entity when OpenRegister is loaded, otherwise a double with its getters.
	 *
	 * @param string|null $name The name.
	 * @param string|null $tooi The TOOI identifier.
	 *
	 * @return object The organisation.
	 */
	private function organisation(?string $name, ?string $tooi): object {
		if (class_exists('OCA\OpenRegister\Db\Organisation') === true) {
			$organisation = new \OCA\OpenRegister\Db\Organisation();
			$organisation->setName($name);
			$organisation->setTooi($tooi);

			return $organisation;
		}

		return new class($name, $tooi) {
			public function __construct(
				private ?string $name,
				private ?string $tooi,
			) {
			}

			public function getName(): ?string {
				return $this->name;
			}

			public function getTooi(): ?string {
				return $this->tooi;
			}
		};
	}//end organisation()

	/**
	 * The documents XML of one page with three files, the organisation looked up by uuid.
	 *
	 * @param array<int, mixed> $calls The organisation lookups, recorded by parameter name.
	 * @param array<int, array<string, mixed>> $extra Extra fields per file position, such as labels.
	 * @param object|null $references The document references the container hands out, or none.
	 *
	 * @return string
	 */
	private function documentsPage(array &$calls, array $extra = [], ?object $references = null): string {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');
		$catalogObj = $this->createCatalogObj(['sch-1']);
		$pubObject = $this->createSerializableObject([
			'id' => 'pub-1',
			'title' => 'Besluit & bijlagen <2024>',
			'publicationDate' => '2024-02-02 08:00:00',
			'category' => 'infocat014',
			'soortHandeling' => 'vaststelling',
			'@self' => ['created' => '2024-01-01', 'updated' => '2024-06-01', 'owner' => 'admin', 'organisation' => 'org-uuid-1'],
		]);
		$files = ['results' => [
			['downloadUrl' => 'https://example.com/a.pdf', 'extension' => 'pdf', 'published' => '2024-03-01'],
			['extension' => 'txt'],
			['downloadUrl' => 'https://example.com/b.odt', 'extension' => 'odt', 'owner' => 'file-owner'],
		]];
		foreach ($extra as $position => $fields) {
			$files['results'][$position] = array_merge($files['results'][$position], $fields);
		}
		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$fileService->method('getFiles')->willReturn(['some-file-data']);
		$fileService->method('formatFiles')->willReturn($files);

		$objectService = $this->environmentAwareDouble(\OCA\OpenRegister\Service\ObjectService::class, ['searchObjectsPaginated', 'searchObjects']);
		$objectService->method('searchObjectsPaginated')->willReturnCallback(
			static function (array $query = []) use ($pubObject, $catalogObj): array {
				if (isset($query['slug']) === true) {
					return ['results' => [$catalogObj]];
				}

				return ['results' => [$pubObject]];
			}
		);
		$objectService->method('searchObjects')->willReturnCallback(
			static function () use (&$calls): array {
				// OpenRegister answers nothing to a query without a register and schema.
				$calls[] = 'searchObjects';
				return [];
			}
		);
		$organisations = $this->environmentAwareDouble(\OCA\OpenRegister\Db\OrganisationMapper::class, ['findByUuidFollowingMerge']);
		$organisations->method('findByUuidFollowingMerge')->willReturnCallback(
			function (string $uuid) use (&$calls): object {
				$calls[] = ['findByUuidFollowingMerge' => $uuid];
				return $this->organisation(name: 'Gemeente Voorbeeld & Omstreken', tooi: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855');
			}
		);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn ($id) => match ($id) {
				'OCA\OpenRegister\Service\ObjectService' => $objectService,
				'OCA\OpenRegister\Service\FileService' => $fileService,
				'OCA\OpenRegister\Db\OrganisationMapper' => $organisations,
				\OCA\OpenCatalogi\Service\DocumentReferences::class => $references,
				default => null,
			}
		);

		return $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1)->render();
	}

	/**
	 * The full documents XML of a page matches the recording: the root attributes,
	 * one document per downloadable file, and the publisher looked up by
	 * organisation uuid through OpenRegister's OrganisationMapper.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testBuildSitemapDocumentsMatchTheRecording(): void {
		$calls = [];
		$xml = $this->documentsPage(calls: $calls);
		$actual = json_decode((string)json_encode(['data' => $xml, 'lookups' => $calls]), true);
		$fixture = __DIR__ . '/fixtures/sitemap-documents-golden.json';
		if (getenv('GOLDEN_RECORD') === '1') {
			file_put_contents($fixture, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}

		$this->assertSame(json_decode((string)file_get_contents($fixture), true), $actual);
	}

	/**
	 * The XSD errors of every diwoo:Document in a sitemap, one list per document,
	 * validated against the vendored official DiWoo 0.9.8 XSD (fixtures/diwoo-0.9.8/SOURCE.md).
	 *
	 * @param string $xml The sitemap XML.
	 *
	 * @return array<int, array<int, string>>
	 */
	private static function diwooXsdErrors(string $xml): array {
		$dir = __DIR__ . '/fixtures/diwoo-0.9.8';
		$dom = new \DOMDocument();
		$dom->loadXML($xml);
		libxml_set_external_entity_loader(
			static fn (?string $public, string $system): ?string => match ($system) {
				'https://www.nationaalarchief.nl/mdto/MDTO-XML1.0.1.xsd' => $dir . '/MDTO-XML1.0.1.xsd',
				default => $system,
			}
		);
		$previous = libxml_use_internal_errors(true);
		$errors = [];
		try {
			foreach ($dom->getElementsByTagNameNS(StandardsVersionService::DIWOO_NAMESPACE, 'Document') as $index => $document) {
				$one = new \DOMDocument();
				$one->appendChild($one->importNode($document, true));
				$one->loadXML((string)$one->saveXML());
				$one->schemaValidate($dir . '/diwoo-metadata.xsd');
				$errors[$index] = array_map(static fn (\LibXMLError $error): string => trim($error->message), libxml_get_errors());
				libxml_clear_errors();
			}
		} finally {
			libxml_use_internal_errors($previous);
			libxml_set_external_entity_loader(null);
		}

		return $errors;
	}

	/**
	 * Fail unless every file in the fixture directory has its published sha256.
	 *
	 * @param array<string, string> $hashes The file names and their sha256.
	 *
	 * @return void
	 */
	private function assertVerbatimCopies(array $hashes): void {
		foreach ($hashes as $file => $hash) {
			$this->assertSame($hash, hash_file('sha256', __DIR__ . '/fixtures/diwoo-0.9.8/' . $file), $file . ' is not the published file');
		}
	}

	// ──────────────────────────────────────────────────────────
	// The stored DiWoo values (diwoo-metadata-on-the-publication)
	// ──────────────────────────────────────────────────────────

	/**
	 * The page of infocat012 for the given publications, with the DiWoo fields introduced at a moment.
	 *
	 * @param array<int, array<string, mixed>> $publications The publications filed under infocat012.
	 * @param string $introducedAt The moment the repair step recorded, or '' when it has not run.
	 *
	 * @return string The rendered page.
	 */
	private function storedValuesPage(array $publications, string $introducedAt = ''): string {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'diwoo_fields_introduced_at' ? $introducedAt : $default)
		);
		$queries = [];
		$this->wireCategoryCatalog([], ['sch-pub'], static fn (array $query): array => $publications, $queries);

		return $this->service->buildSitemap('woo', 'sitemapindex-diwoo-infocat012.xml', 1)->render();
	}

	/**
	 * An XPath over a rendered page.
	 *
	 * @param string $xml The page.
	 *
	 * @return \DOMXPath The XPath, with `s` for the sitemap and `d` for the DiWoo namespace.
	 */
	private static function documentsOf(string $xml): \DOMXPath {
		$dom = new \DOMDocument();
		$dom->loadXML($xml);
		$xpath = new \DOMXPath($dom);
		$xpath->registerNamespace('s', StandardsVersionService::SITEMAP_NAMESPACE);
		$xpath->registerNamespace('d', StandardsVersionService::DIWOO_NAMESPACE);

		return $xpath;
	}

	/**
	 * REQ-DWP-004: the document carries the title, type, language, creation date and validity the publication stores.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-the-sitemap-emits-the-stored-diwoo-values-req-dwp-004
	 */
	public function testTheDocumentCarriesTheStoredDiwooValues(): void {
		$xml = $this->storedValuesPage(
			[[
				'id' => 'parkeren',
				'title' => 'Besluit parkeerregulering',
				'wooCategory' => 'infocat012',
				'documentsoort' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_465163c9',
				'language' => 'nl',
				'creationDate' => '2026-09-30',
				'validFrom' => '2027-01-01',
				'@self' => ['created' => '2026-11-02T10:00:00+00:00'],
			]],
			'2026-10-01T00:00:00+00:00'
		);
		$xpath = self::documentsOf($xml);
		$doc = '//s:url[s:loc="https://example.com/parkeren.pdf"]/d:Document/d:DiWoo';

		$this->assertSame('Besluit parkeerregulering', $xpath->evaluate('string(' . $doc . '/d:titelcollectie/d:officieleTitel)'));
		$this->assertSame('besluit', $xpath->evaluate('string(' . $doc . '/d:classificatiecollectie/d:documentsoorten/d:documentsoort)'));
		$this->assertSame(
			'https://identifier.overheid.nl/tooi/def/thes/kern/c_465163c9',
			$xpath->evaluate('string(' . $doc . '/d:classificatiecollectie/d:documentsoorten/d:documentsoort/@resource)')
		);
		$this->assertSame('http://publications.europa.eu/resource/authority/language/NLD', $xpath->evaluate('string(' . $doc . '/d:language/@resource)'));
		$this->assertSame('2026-09-30', $xpath->evaluate('string(' . $doc . '/d:creatiedatum)'));
		$this->assertSame('2027-01-01T00:00:00+00:00', $xpath->evaluate('string(' . $doc . '/d:geldigheid/d:begindatum)'));
		$this->assertSame(0.0, $xpath->evaluate('count(' . $doc . '/d:geldigheid/d:einddatum)'));
		$this->assertSame(
			'https://identifier.overheid.nl/tooi/id/gemeente/gm0855',
			$xpath->evaluate('string(' . $doc . '/d:verantwoordelijke/@resource)')
		);
	}

	/**
	 * One stored Woo publication of organisation org-uuid-1 (Gemeente Voorbeeld, gm0855) as its DiWoo document.
	 *
	 * @param array<string, mixed> $fields The publication's own fields.
	 *
	 * @return \DOMXPath The rendered page.
	 */
	private function responsiblePage(array $fields): \DOMXPath {
		$publication = array_merge(['id' => 'besluit', 'title' => 'Besluit', 'wooCategory' => 'infocat012', 'creationDate' => '2026-09-30'], $fields);

		return self::documentsOf(xml: $this->storedValuesPage(publications: [$publication]));
	}

	/**
	 * REQ-PRO-001: a service centre publishes for a municipality; the publisher stays the
	 * service centre and the responsible organisation is the municipality.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function testVerantwoordelijkeComesFromTheResponsibleOrganisation(): void {
		$xpath = $this->responsiblePage(fields: ['responsibleOrganization' => 'org-dordrecht']);
		$doc = '//d:Document/d:DiWoo';

		$this->assertSame(
			expected: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855',
			actual: $xpath->evaluate('string(' . $doc . '/d:publisher/@resource)')
		);
		$this->assertSame(
			expected: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0505',
			actual: $xpath->evaluate('string(' . $doc . '/d:verantwoordelijke/@resource)')
		);
		$this->assertSame(expected: 'Gemeente Dordrecht', actual: $xpath->evaluate('string(' . $doc . '/d:verantwoordelijke)'));
	}

	/**
	 * REQ-PRO-001: without a separate responsible organisation the publisher is responsible.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function testWithoutAResponsibleOrganisationThePublisherIsResponsible(): void {
		foreach (['absent' => [], 'blank' => ['responsibleOrganization' => '  ']] as $case => $fields) {
			$xpath = $this->responsiblePage(fields: $fields);

			$this->assertSame(
				expected: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855',
				actual: $xpath->evaluate('string(//d:Document/d:DiWoo/d:verantwoordelijke/@resource)'),
				message: $case
			);
		}
	}

	/**
	 * REQ-PRO-001: a responsible organisation without a TOOI identifier is left out of the
	 * document, which is still served (the element is optional), and the validator names it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function testAResponsibleOrganisationWithoutTooiIsOmittedAndReported(): void {
		$xpath = $this->responsiblePage(fields: ['responsibleOrganization' => 'org-zonder-tooi']);

		$this->assertSame(expected: 1.0, actual: $xpath->evaluate('count(//d:Document)'), message: 'the document is still served');
		$this->assertSame(expected: 0.0, actual: $xpath->evaluate('count(//d:Document/d:DiWoo/d:verantwoordelijke)'));
		$this->assertSame(
			expected: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855',
			actual: $xpath->evaluate('string(//d:Document/d:DiWoo/d:publisher/@resource)')
		);

		$file = ['downloadUrl' => 'https://example.com/besluit.pdf', 'extension' => 'pdf'];
		$publication = [
			'id' => 'besluit',
			'title' => 'Besluit',
			'category' => 'infocat014',
			'responsibleOrganization' => 'org-zonder-tooi',
			'@self' => ['organisation' => 'org-uuid-1', 'files' => [$file]],
		];
		$noTooi = 'responsible organisation has no TOOI identifier';
		$this->assertContains(
			needle: ['documentLoc' => 'https://example.com/besluit.pdf', 'axis' => 'verantwoordelijke', 'reason' => $noTooi],
			haystack: $this->service->collectDiwooViolations([$publication])
		);

		$publication['responsibleOrganization'] = 'org-zonder-naam';
		$this->assertContains(
			needle: ['documentLoc' => 'https://example.com/besluit.pdf', 'axis' => 'verantwoordelijke', 'reason' => 'responsible organisation has no name'],
			haystack: $this->service->collectDiwooViolations([$publication])
		);

		$publication['responsibleOrganization'] = 'org-dordrecht';
		$this->assertNotContains(
			needle: 'verantwoordelijke',
			haystack: array_column($this->service->collectDiwooViolations([$publication]), 'axis')
		);
	}

	/**
	 * REQ-DWP-004: a record created before the DiWoo fields gets the creation day it was saved and nl.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-the-sitemap-emits-the-stored-diwoo-values-req-dwp-004
	 */
	public function testALegacyRecordFallsBackToTheDerivation(): void {
		$xml = $this->storedValuesPage(
			[['id' => 'oud', 'wooCategory' => 'infocat012', '@self' => ['created' => '2024-01-15 10:00:00']]],
			'2026-10-01T00:00:00+00:00'
		);
		$xpath = self::documentsOf($xml);

		$this->assertSame('2024-01-15', $xpath->evaluate('string(//d:DiWoo/d:creatiedatum)'));
		$this->assertSame('Nederlands', $xpath->evaluate('string(//d:DiWoo/d:language)'));
	}

	/**
	 * REQ-DWP-004: a record created after the DiWoo fields gets no fallback: without its
	 * creation date it is held back and reported, not dated from the moment it was saved.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-the-sitemap-emits-the-stored-diwoo-values-req-dwp-004
	 */
	public function testARecordCreatedAfterTheMigrationGetsNoFallback(): void {
		$publications = [
			['id' => 'nieuw', 'wooCategory' => 'infocat012', '@self' => ['created' => '2026-11-02T10:00:00+00:00']],
			['id' => 'compleet', 'wooCategory' => 'infocat012', 'creationDate' => '2026-10-30', '@self' => ['created' => '2026-11-02T10:00:00+00:00']],
		];
		$xml = $this->storedValuesPage($publications, '2026-10-01T00:00:00+00:00');

		$this->assertStringNotContainsString('nieuw.pdf', $xml);
		$this->assertStringContainsString('compleet.pdf', $xml);
		$this->assertSame(1, substr_count($xml, '<diwoo:Document>'));

		$report = $this->service->collectDiwooViolations(
			[array_merge($publications[0], ['title' => 'nieuw', '@self' => ['created' => '2026-11-02T10:00:00+00:00', 'organisation' => 'org-uuid-1', 'files' => [['downloadUrl' => 'https://example.com/nieuw.pdf', 'extension' => 'pdf']]]])]
		);
		$this->assertContains(['documentLoc' => 'https://example.com/nieuw.pdf', 'axis' => 'creatiedatum', 'reason' => 'publication has no creation date'], $report);
	}

	/**
	 * REQ-DWP-002: one file's own document type wins over the publication's.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-document-type-comes-from-the-national-documentsoorten-list-req-dwp-002
	 */
	public function testAFileOverrideGivesThatDocumentItsOwnType(): void {
		$xml = $this->storedValuesPage([
			['id' => 'besluit', 'wooCategory' => 'infocat012', 'documentsoort' => 'besluit', 'fileDocumentsoorten' => ['file-nota' => 'beslisnota']],
			['id' => 'nota', 'wooCategory' => 'infocat012', 'documentsoort' => 'besluit', 'fileDocumentsoorten' => ['file-nota' => 'beslisnota']],
		]);
		$xpath = self::documentsOf($xml);
		$type = static fn (string $loc): string => $xpath->evaluate(
			'string(//s:url[s:loc="' . $loc . '"]/d:Document/d:DiWoo/d:classificatiecollectie/d:documentsoorten/d:documentsoort)'
		);

		$this->assertSame('besluit', $type('https://example.com/besluit.pdf'));
		$this->assertSame('beslisnota', $type('https://example.com/nota.pdf'));
	}

	/**
	 * REQ-DWP-004: a legacy document whose organisation has no TOOI identifier is held
	 * back from the page and reported by the validator; the complete one is served.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-the-sitemap-emits-the-stored-diwoo-values-req-dwp-004
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-organisation-without-a-tooi-identifier
	 */
	public function testADocumentMissingAMandatoryFieldIsOmittedAndReported(): void {
		$publications = [
			['id' => 'zonder-tooi', 'wooCategory' => 'infocat012', '@self' => ['organisation' => 'org-zonder-tooi']],
			['id' => 'compleet', 'wooCategory' => 'infocat012'],
		];
		$xml = $this->storedValuesPage($publications);

		$this->assertStringNotContainsString('zonder-tooi.pdf', $xml);
		$this->assertStringContainsString('compleet.pdf', $xml);

		$report = $this->service->validateDiwooOutput('woo', 'sitemapindex-diwoo-infocat012.xml');
		$this->assertFalse($report['valid']);
		$this->assertSame([['documentLoc' => 'https://example.com/zonder-tooi.pdf', 'axis' => 'publisher', 'reason' => 'organisation has no TOOI identifier']], $report['violations']);
	}

	/**
	 * REQ-DWP-004: a page carrying every stored DiWoo field validates against the declared DiWoo XSD.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-the-sitemap-emits-the-stored-diwoo-values-req-dwp-004
	 */
	public function testARenderedPageValidatesAgainstTheDeclaredXsd(): void {
		$xml = $this->storedValuesPage([
			[
				'id' => 'volledig',
				'wooCategory' => 'infocat012',
				'documentsoort' => 'besluit',
				'language' => 'en',
				'creationDate' => '2026-09-30',
				'validFrom' => '2027-01-01',
				'validUntil' => '2030-12-31',
			],
		]);

		$this->assertStringContainsString('<diwoo:geldigheid>', $xml);
		$this->assertStringContainsString('<diwoo:documentsoorten>', $xml);
		$this->assertSame([[]], self::diwooXsdErrors($xml));
	}

	/**
	 * REQ-WNO-002: a document the shipped XSD refuses is left out of the page at render
	 * time, the page that remains validates, and the validator lists the document with
	 * `xsd-invalid` and the XSD message.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-diwoo-output-is-validated-as-it-is-generated-against-the-current-standard-req-wno-002
	 */
	public function testAnXsdInvalidDocumentIsLeftOutAndReported(): void {
		$publications = [
			['id' => 'goed', 'wooCategory' => 'infocat012', 'creationDate' => '2026-09-30'],
			// A zero date from an import: the mapper accepts it, xs:date has no year 0000.
			['id' => 'fout', 'wooCategory' => 'infocat012', 'creationDate' => '0000-01-01'],
		];
		$xml = $this->storedValuesPage($publications);

		$this->assertStringContainsString('goed.pdf', $xml);
		$this->assertStringNotContainsString('fout.pdf', $xml);
		$this->assertSame(1, substr_count($xml, '<diwoo:Document>'));
		$this->assertSame([[]], self::diwooXsdErrors($xml));

		$report = $this->service->validateDiwooOutput('woo', 'sitemapindex-diwoo-infocat012.xml');
		$this->assertFalse($report['valid']);
		$xsd = array_values(array_filter($report['violations'], static fn (array $violation): bool => $violation['reason'] === SitemapService::XSD_INVALID));
		$this->assertCount(1, $xsd);
		$this->assertSame('https://example.com/fout.pdf', $xsd[0]['documentLoc']);
		$this->assertStringContainsString('creatiedatum', $xsd[0]['message']);
		$this->assertStringContainsString("'0000-01-01' is not a valid value", $xsd[0]['message']);
	}

	/**
	 * The service as setUp() builds it, with an incident double.
	 *
	 * @param \OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents $incidents The incidents.
	 *
	 * @return SitemapService
	 */
	private function serviceRaisingInto(\OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents $incidents): SitemapService {
		$instance = new InstanceSettings($this->urlGenerator, $this->config);

		return new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			$instance,
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				\Unit\Support\RecordedTooiRegister::service(),
				$this->wooCategories,
				new OpenRegisterLookup($this->container, $this->appManager),
				\OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this),
				$instance
			),
			$this->queryService,
			$this->wooCategories,
			incidents: $incidents
		);
	}

	/**
	 * REQ-WNO-004: a document held back for its XSD errors raises an incident naming it.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 */
	public function testADocumentHeldBackByTheXsdRaisesAnIncident(): void {
		$incidents = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents::class);
		$incidents->expects($this->once())->method('raise')->with(
			SitemapService::XSD_INVALID,
			'https://example.com/fout.pdf',
			$this->stringContains("'0000-01-01' is not a valid value")
		);
		$this->service = $this->serviceRaisingInto($incidents);

		$xml = $this->storedValuesPage([
			['id' => 'goed', 'wooCategory' => 'infocat012', 'creationDate' => '2026-09-30'],
			['id' => 'fout', 'wooCategory' => 'infocat012', 'creationDate' => '0000-01-01'],
		]);

		$this->assertStringNotContainsString('fout.pdf', $xml);
	}

	/**
	 * REQ-WNO-004: a sitemap the instance cannot serve raises an incident; a name nothing is served at does not.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 */
	public function testARefusedSitemapRaisesAndAnUnknownNameDoesNot(): void {
		$raised = [];
		$incidents = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents::class);
		$incidents->method('raise')->willReturnCallback(
			static function (string $kind, string $subject, string $message) use (&$raised): void {
				$raised[] = [$kind, $subject, $message];
			}
		);
		$this->service = $this->serviceRaisingInto($incidents);
		$this->storedValuesPage([]);

		$unknown = $this->service->buildSitemap('woo', 'sitemapindex-diwoo-infocat999.xml', 1);
		$this->assertSame(400, $unknown->getStatus());
		$this->assertSame([], $raised);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getSettings')->willReturn(['configuration' => []]);
		$this->settingsService = $settings;
		$refused = $this->serviceRaisingInto($incidents)->buildSitemapIndex('woo', 'sitemapindex-diwoo-infocat012.xml');

		$this->assertSame(500, $refused->getStatus());
		$this->assertCount(1, $raised);
		$this->assertSame(['sitemap-refused', 'woo/sitemapindex-diwoo-infocat012.xml'], array_slice($raised[0], 0, 2));
		$this->assertStringContainsString('HTTP 500', $raised[0][2]);
	}

	/**
	 * REQ-WNO-003: the register side of the reconciliation lists every public document,
	 * also the one the page holds back, so the difference shows as missing.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 */
	public function testTheRegisterSideListsADocumentThePageHoldsBack(): void {
		$publications = [
			['id' => 'goed', 'wooCategory' => 'infocat012', 'creationDate' => '2026-09-30'],
			['id' => 'fout', 'wooCategory' => 'infocat012', 'creationDate' => '0000-01-01'],
		];
		$xml = $this->storedValuesPage($publications);

		$register = $this->service->publicDocumentLocations('woo', 'sitemapindex-diwoo-infocat012.xml');

		$this->assertSame(2, $register['publications']);
		$this->assertSame(['https://example.com/goed.pdf', 'https://example.com/fout.pdf'], $register['locations']);
		$listed = self::documentsOf($xml)->evaluate('string(//s:url/s:loc)');
		$this->assertSame(['https://example.com/fout.pdf'], array_values(array_diff($register['locations'], [$listed])));
	}

	/**
	 * REQ-WNO-003: a category the registry does not know is a failed read, not an empty one.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 */
	public function testTheRegisterSideRefusesAnUnknownCategory(): void {
		$this->storedValuesPage([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('the category cannot be read: HTTP 400');
		$this->service->publicDocumentLocations('woo', 'sitemapindex-diwoo-infocat999.xml');
	}

	/**
	 * REQ-WNO-002: the XSD the app ships and validates with at render time is the
	 * authority's file, and a rendered page validates against it.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-diwoo-output-is-validated-as-it-is-generated-against-the-current-standard-req-wno-002
	 */
	public function testARenderedPageValidatesAgainstTheShippedXsd(): void {
		$shipped = dirname(__DIR__, 3) . '/lib/Settings/diwoo';
		foreach (['diwoo-metadata.xsd', 'diwoo-metadata-lijsten.xsd', 'MDTO-XML1.0.1.xsd'] as $file) {
			$this->assertSame(
				hash_file('sha256', __DIR__ . '/fixtures/diwoo-0.9.8/' . $file),
				hash_file('sha256', $shipped . '/' . $file),
				$file . ' differs from the authority copy'
			);
		}

		$xml = $this->storedValuesPage([
			['id' => 'een', 'wooCategory' => 'infocat012', 'documentsoort' => 'besluit', 'creationDate' => '2026-09-30'],
			['id' => 'twee', 'wooCategory' => 'infocat012', 'language' => 'en', 'creationDate' => '2026-10-01', 'validFrom' => '2027-01-01'],
		]);

		$this->assertSame(2, substr_count($xml, '<diwoo:Document>'));
		$this->assertSame([[], []], (new \OCA\OpenCatalogi\Service\DiwooXsdValidator($shipped))->documentErrors($xml));
	}

	/**
	 * Every DiWoo document of a rendered page validates against the official DiWoo 0.9.8 XSD.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function testEveryDocumentOfAPageValidatesAgainstTheDiwooXsd(): void {
		$this->assertVerbatimCopies([
			'diwoo-metadata.xsd' => '0a332f65c98f5bb2b4fb64c52c2f72867966a6e5bf1a5a5ea3870716fc6ea212',
			'diwoo-metadata-lijsten.xsd' => 'c17fd0daa9eb37c44c774ac73271679a8fc2189805823dcfba6a86c2fd42b308',
			'MDTO-XML1.0.1.xsd' => 'edad88821a1023a9eafca0fa399ee7735ef03481aa186e07bbdaabdc123def34',
		]);

		$calls = [];
		$this->assertSame([[], []], self::diwooXsdErrors($this->documentsPage(calls: $calls)));
	}

	/**
	 * The harness accepts what the standard accepts: the documents of the standard's
	 * own example sitemaps validate, apart from the fictitious municipalities gm9999
	 * and gm9998 they publish under, which the organisation list does not hold.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function testTheOfficialExampleSitemapsValidate(): void {
		$examples = [
			'sitemap-alleenverplicht.xml' => 'a7a0354d60667de9fc85567d379b67d407ce04a78e44d4107530828e33928b32',
			'sitemap-uitgebreid.xml' => '2224a9d841e54dff52447d9ac9c65c893f70bdb0d5c665dfb675d4c4881c0b61',
		];
		$this->assertVerbatimCopies($examples);
		foreach (array_keys($examples) as $file) {
			$errors = self::diwooXsdErrors((string)file_get_contents(__DIR__ . '/fixtures/diwoo-0.9.8/' . $file));
			$this->assertNotSame([], $errors, $file . ' holds no document');
			$this->assertNotSame([], array_merge(...$errors), $file . ': the fictitious publisher must be refused, or nothing was validated');
			foreach (array_merge(...$errors) as $error) {
				$this->assertMatchesRegularExpression("~attribute 'resource': 'https://identifier\\.overheid\\.nl/tooi/id/gemeente/gm999[89]' is not a valid value~", $error, $file);
			}
		}
	}

	/**
	 * A page is a sitemaps.org urlset; each url holds loc, lastmod and the document, in that order.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function testEachUrlHoldsLocLastmodAndTheDocumentInThatOrder(): void {
		$calls = [];
		$dom = new \DOMDocument();
		$dom->loadXML($this->documentsPage(calls: $calls));
		$root = $dom->documentElement;
		$this->assertSame(['urlset', StandardsVersionService::SITEMAP_NAMESPACE], [$root->localName, $root->namespaceURI]);

		$urls = [];
		foreach ($root->childNodes as $url) {
			if ($url instanceof \DOMElement === false) {
				continue;
			}

			$children = [];
			foreach ($url->childNodes as $child) {
				if ($child instanceof \DOMElement === true) {
					$children[] = [$child->namespaceURI, $child->localName, $child->localName === 'Document' ? '' : $child->textContent];
				}
			}

			$urls[] = [$url->namespaceURI, $url->localName, $children];
		}

		$sitemap = StandardsVersionService::SITEMAP_NAMESPACE;
		$diwoo = StandardsVersionService::DIWOO_NAMESPACE;
		$this->assertSame([
			[$sitemap, 'url', [[$sitemap, 'loc', 'https://example.com/a.pdf'], [$sitemap, 'lastmod', '2024-06-01T00:00:00+00:00'], [$diwoo, 'Document', '']]],
			[$sitemap, 'url', [[$sitemap, 'loc', 'https://example.com/b.odt'], [$sitemap, 'lastmod', '2024-06-01T00:00:00+00:00'], [$diwoo, 'Document', '']]],
		], $urls);
		$this->assertSame(0, $dom->getElementsByTagNameNS($diwoo, 'DiWoo')->item(0)->getElementsByTagNameNS($sitemap, '*')->length, 'diwoo:DiWoo holds no sitemap element');
	}

	/**
	 * Spec scenario "The Woo-index reads a referenced document": a publication with one
	 * file and one reference inside its window lists both, the reference with its source
	 * URL as `loc` (REQ-PBR-002).
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-a-reference-is-published-like-a-file-pointing-at-its-source-req-pbr-002
	 */
	public function testAReferenceIsADocumentWithItsSourceUrlAsLoc(): void {
		$source = 'https://documenten.voorbeeldgemeente.nl/besluit-2026-001.pdf';
		$references = $this->createMock(\OCA\OpenCatalogi\Service\DocumentReferences::class);
		$references->expects($this->once())->method('appendTo')->willReturnCallback(
			static fn (array $files, string $publicationId): array => array_merge(
				$files,
				$publicationId === 'pub-1' ? [(new \OCA\OpenCatalogi\Service\DocumentReferenceMapper())->asFileEntry(reference: ['url' => $source, 'title' => 'Besluit', 'format' => 'pdf', 'publicationDate' => '2024-04-01'])] : []
			)
		);
		$instance = new InstanceSettings($this->urlGenerator, $this->config);
		$this->service = new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			$instance,
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				\Unit\Support\RecordedTooiRegister::service(),
				$this->wooCategories,
				new OpenRegisterLookup($this->container, $this->appManager),
				\OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this),
				$instance
			),
			$this->queryService,
			$this->wooCategories
		);

		$calls = [];
		$dom = new \DOMDocument();
		$dom->loadXML($this->documentsPage(calls: $calls, references: $references));
		$locs = [];
		foreach ($dom->getElementsByTagNameNS(StandardsVersionService::SITEMAP_NAMESPACE, 'loc') as $loc) {
			$locs[] = $loc->textContent;
		}

		$this->assertSame(['https://example.com/a.pdf', 'https://example.com/b.odt', $source], $locs);
	}//end testAReferenceIsADocumentWithItsSourceUrlAsLoc()

	/**
	 * The validator report lists the references whose last check found no answer;
	 * files and answering references are not listed (REQ-PBR-003).
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-broken-references-are-shown-before-readers-find-them-req-pbr-003
	 */
	public function testTheUnreachableReferencesAreListed(): void {
		$mapper = new \OCA\OpenCatalogi\Service\DocumentReferenceMapper();
		$publications = [
			[
				'id' => 'pub-1',
				'@self' => [
					'files' => [
						['downloadUrl' => 'https://example.com/a.pdf', 'extension' => 'pdf', 'reachable' => false],
						$mapper->asFileEntry(reference: ['url' => 'https://dms.example/ok.pdf', 'format' => 'pdf', 'reachable' => true, 'lastStatus' => 200]),
						$mapper->asFileEntry(reference: ['url' => 'https://dms.example/new.pdf', 'format' => 'pdf']),
						$mapper->asFileEntry(reference: ['url' => 'https://dms.example/gone.pdf', 'title' => 'Gone', 'format' => 'pdf', 'reachable' => false, 'lastStatus' => 404, 'lastCheckedAt' => '2026-11-13T03:00:00+00:00']),
					],
				],
			],
		];

		$this->assertSame(
			[['publication' => 'pub-1', 'title' => 'Gone', 'url' => 'https://dms.example/gone.pdf', 'lastStatus' => 404, 'lastCheckedAt' => '2026-11-13T03:00:00+00:00']],
			SitemapService::unreachableReferences(publications: $publications)
		);
	}//end testTheUnreachableReferencesAreListed()

	/**
	 * lastmod and atTime are xs:dateTime values in UTC, the same in every server time zone.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function testDatesAreWrittenAsUtcDateTimes(): void {
		$method = $this->getPrivateMethod('mapDiwooDocument');
		$zone = date_default_timezone_get();
		$cases = [
			'date only' => ['2024-03-01', '2024-03-01T00:00:00+00:00'],
			'local time' => ['2024-02-02 08:00:00', '2024-02-02T08:00:00+00:00'],
			'with offset' => ['2024-03-01T10:00:00+02:00', '2024-03-01T08:00:00+00:00'],
			'unparseable' => ['not a date', '1970-01-01T00:00:00+00:00'],
			'not a string' => [20240301, '1970-01-01T00:00:00+00:00'],
		];
		try {
			foreach (['UTC', 'Europe/Amsterdam', 'Pacific/Kiritimati'] as $serverZone) {
				date_default_timezone_set($serverZone);
				foreach ($cases as $name => [$stored, $expected]) {
					$entry = $method->invoke($this->service, ['id' => 'p', 'soortHandeling' => 'vaststelling'], ['downloadUrl' => 'https://example.com/a.pdf', 'extension' => 'pdf', 'published' => $stored]);
					$this->assertSame($expected, $entry['lastmod'], $serverZone . ' ' . $name);
					$this->assertSame($expected, $entry['diwoo:Document']['diwoo:DiWoo']['diwoo:documenthandelingen']['diwoo:documenthandeling']['diwoo:atTime'], $serverZone . ' ' . $name);
				}
			}
		} finally {
			date_default_timezone_set($zone);
		}
	}

	/**
	 * REQ-WSD-001: a document's lastmod is the latest of the file's modified and
	 * published times and the publication's update.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md#requirement-a-documents-lastmod-follows-its-metadata-as-well-as-its-file-req-wsd-001
	 */
	public function testADocumentsLastmodFollowsItsMetadataAndItsFile(): void {
		$method = $this->getPrivateMethod('mapDiwooDocument');
		$file = ['downloadUrl' => 'https://example.com/a.pdf', 'extension' => 'pdf', 'published' => '2026-03-01T09:00:00+00:00', 'modified' => '2026-03-01T08:00:00+00:00'];

		// An editor corrects the title on 20 March: the document moves with it.
		$edited = ['id' => 'p', 'title' => 'Besluit', '@self' => ['updated' => '2026-03-20T10:00:00+00:00']];
		$this->assertSame('2026-03-20T10:00:00+00:00', $method->invoke($this->service, $edited, $file)['lastmod']);

		// A new file version on 5 March, the publication last edited on 1 March.
		$replaced = array_merge($file, ['modified' => '2026-03-05T11:00:00+00:00']);
		$untouched = ['id' => 'p', 'title' => 'Besluit', '@self' => ['updated' => '2026-03-01T07:00:00+00:00']];
		$this->assertSame('2026-03-05T11:00:00+00:00', $method->invoke($this->service, $untouched, $replaced)['lastmod']);
	}

	/**
	 * REQ-WSD-003: with the decision labelled main-document, it lists the annex as
	 * its part and the annex points at it, and the page still validates against
	 * the official DiWoo XSD.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md#requirement-a-main-document-lists-its-parts-req-wsd-003
	 */
	public function testAMainDocumentListsItsPartsAndThePageValidates(): void {
		$calls = [];
		$xml = $this->documentsPage(calls: $calls, extra: [0 => ['labels' => ['main-document'], 'title' => 'Besluit.pdf'], 2 => ['title' => 'Bijlage.odt']]);

		$dom = new \DOMDocument();
		$dom->loadXML($xml);
		$xpath = new \DOMXPath($dom);
		$xpath->registerNamespace('s', StandardsVersionService::SITEMAP_NAMESPACE);
		$xpath->registerNamespace('d', StandardsVersionService::DIWOO_NAMESPACE);

		$parts = $xpath->query('//s:url[s:loc="https://example.com/a.pdf"]//d:hasParts/d:hasPart');
		$this->assertSame(1, $parts->length);
		$this->assertSame('https://example.com/b.odt', $parts->item(0)->getAttribute('resource'));
		$this->assertSame('Bijlage.odt', $parts->item(0)->textContent);
		$this->assertSame(0, $xpath->query('//s:url[s:loc="https://example.com/a.pdf"]//d:isPartOf')->length);

		$partOf = $xpath->query('//s:url[s:loc="https://example.com/b.odt"]//d:isPartOf');
		$this->assertSame(1, $partOf->length);
		$this->assertSame('https://example.com/a.pdf', $partOf->item(0)->getAttribute('resource'));

		$this->assertSame([[], []], self::diwooXsdErrors($xml));
	}

	/**
	 * REQ-WSD-003: two files marked as the main document are reported once, naming the publication.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md#requirement-a-main-document-lists-its-parts-req-wsd-003
	 */
	public function testValidatorReportsTwoMainDocuments(): void {
		$main = ['labels' => ['main-document']];
		$publication = ['id' => 'p', 'title' => 'Besluit', 'category' => 'infocat014', '@self' => ['files' => [
			array_merge(['downloadUrl' => 'https://example.com/a.pdf', 'extension' => 'pdf'], $main),
			array_merge(['downloadUrl' => 'https://example.com/b.pdf', 'extension' => 'pdf'], $main),
			['downloadUrl' => 'https://example.com/c.pdf', 'extension' => 'pdf'],
		]]];

		$reported = array_values(array_filter($this->service->collectDiwooViolations([$publication]), static fn (array $v): bool => $v['axis'] === 'hasParts'));
		$this->assertSame([['documentLoc' => 'https://example.com/a.pdf', 'axis' => 'hasParts', 'reason' => 'publication Besluit has two or more files marked as the main document']], $reported);

		$publication['@self']['files'][1]['labels'] = [];
		$this->assertNotContains('hasParts', array_column($this->service->collectDiwooViolations([$publication]), 'axis'));
	}

	/**
	 * A publication without a title is reported as officieleTitel, and its document stays on the page.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function testAPublicationWithoutATitleIsReported(): void {
		$file = ['downloadUrl' => 'https://example.com/a.pdf', 'extension' => 'pdf'];
		foreach (['missing' => null, 'blank' => '   ', 'not text' => 42, 'empty language map' => ['nl' => ' ']] as $name => $title) {
			$publication = ['id' => 'p', 'category' => 'infocat014', '@self' => ['files' => [$file]]];
			if ($title !== null) {
				$publication['title'] = $title;
			}

			$violations = $this->service->collectDiwooViolations([$publication]);
			$this->assertContains(['documentLoc' => 'https://example.com/a.pdf', 'axis' => 'officieleTitel', 'reason' => 'publication has no title'], $violations, $name);
		}

		$titled = ['id' => 'p', 'title' => 'Besluit', 'category' => 'infocat014', '@self' => ['files' => [$file]]];
		$this->assertNotContains('officieleTitel', array_column($this->service->collectDiwooViolations([$titled]), 'axis'));

		// The title is translatable: OpenRegister may hand it over as a language map.
		$translated = ['id' => 'p', 'title' => ['nl' => 'Besluit', 'en' => 'Decision'], 'category' => 'infocat014', '@self' => ['files' => [$file]]];
		$this->assertNotContains('officieleTitel', array_column($this->service->collectDiwooViolations([$translated]), 'axis'));
	}

	/**
	 * The requested page reaches the publication search, and of two catalogs found the first is used.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testThePageReachesTheSearchAndTheFirstCatalogIsUsed(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');
		$first = $this->createCatalogObj(['sch-1']);
		$second = $this->createCatalogObj(['sch-other']);
		$queries = [];
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturnCallback(
			static function (array $query = []) use (&$queries, $first, $second): array {
				$queries[] = $query;
				if (isset($query['slug']) === true) {
					return ['results' => [$first, $second]];
				}

				return ['results' => []];
			}
		);
		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn ($id) => match ($id) {
				'OCA\OpenRegister\Service\ObjectService' => $objectService,
				'OCA\OpenRegister\Service\FileService' => $fileService,
				default => null,
			}
		);

		$this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 2);

		$searches = array_values(array_filter($queries, static fn (array $query): bool => isset($query['slug']) === false));
		$this->assertNotSame([], $searches, 'The publications were never searched.');
		foreach ($searches as $query) {
			$this->assertSame(2, $query['_page']);
			$this->assertSame(['register' => 'reg-woo', 'schema' => 'sch-1'], $query['@self'], 'The first catalog scopes the search.');
		}
	}

	/**
	 * A page without downloadable files is a urlset without url entries.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function testAPageWithoutFilesIsAnEmptyUrlset(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');

		$catalogObj = $this->createCatalogObj(['sch-1']);

		$pubObject = $this->createSerializableObject([
			'id' => 'pub-2',
			'@self' => [
				'created' => '2024-01-01',
				'updated' => '2024-06-01',
			],
		]);

		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$fileService->method('getFiles')
			->willReturn([]);
		$fileService->method('formatFiles')
			->willReturn(['results' => []]);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) use ($pubObject, $catalogObj) {
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}
				return ['results' => [$pubObject]];
			});

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(function ($id) use ($objectService, $fileService) {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($id === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				return null;
			});

		$result = $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1);

		$this->assertInstanceOf(XMLResponse::class, $result);
		$dom = new \DOMDocument();
		$dom->loadXML($result->render());
		$this->assertSame(['urlset', StandardsVersionService::SITEMAP_NAMESPACE], [$dom->documentElement->localName, $dom->documentElement->namespaceURI]);
		$this->assertSame(0, $dom->documentElement->getElementsByTagName('*')->length);
	}

	public function testBuildSitemapWithFileMissingDownloadUrl(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');

		$catalogObj = $this->createCatalogObj(['sch-1']);

		$pubObject = $this->createSerializableObject([
			'id' => 'pub-3',
			'@self' => [
				'created' => '2024-01-01',
				'updated' => '2024-06-01',
			],
		]);

		// File without downloadUrl should be skipped.
		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$fileService->method('getFiles')
			->willReturn(['some-file-data']);
		$fileService->method('formatFiles')
			->willReturn([
				'results' => [
					['extension' => 'pdf'],
				],
			]);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) use ($pubObject, $catalogObj) {
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}
				return ['results' => [$pubObject]];
			});

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(function ($id) use ($objectService, $fileService) {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($id === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				return null;
			});

		$result = $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1);

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	public function testBuildSitemapEmptyPublications(): void {
		$this->setupValidSitemapContext('reg-woo', 'sch-1');

		$catalogObj = $this->createCatalogObj(['sch-1']);

		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) use ($catalogObj) {
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}
				return ['results' => []];
			});

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(function ($id) use ($objectService, $fileService) {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($id === 'OCA\OpenRegister\Service\FileService') {
					return $fileService;
				}
				return null;
			});

		$result = $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1);

		$this->assertInstanceOf(XMLResponse::class, $result);
	}

	// ──────────────────────────────────────────────────────────
	// WOO-581 review f3 — the read-rule guard on the sitemap
	// ──────────────────────────────────────────────────────────

	/**
	 * Wire a valid sitemap request whose category schema is `41`, and count the
	 * publication searches (the catalog lookup is not one).
	 *
	 * @param int $publicationSearches Incremented per publication search.
	 *
	 * @return void
	 */
	private function wireGuardedSitemap(int &$publicationSearches): void {
		$this->setupValidSitemapContext('7', '41');
		$catalogObj = $this->createCatalogObj([41]);
		$pubObject = $this->createSerializableObject(['id' => 'pub-1', '@self' => ['updated' => '2024-06-01']]);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(function (array $query = []) use ($catalogObj, $pubObject, &$publicationSearches) {
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}
				$publicationSearches++;
				return ['results' => [$pubObject], 'total' => 1, 'next' => null];
			});

		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$fileService->method('formatFiles')->willReturn(['results' => []]);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn ($id) => $id === 'OCA\OpenRegister\Service\FileService' ? $fileService : $objectService
		);
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://example.com');
	}

	/**
	 * The sitemap admits its category schema on `$catalog['schemas']` membership
	 * and then searched it with `_rbac: true`, unguarded — for a schema without
	 * an `authorization` block that published every non-private row, documents
	 * included, to the national Woo index. A dropped schema is now an empty,
	 * valid sitemap index, and no publication search runs.
	 */
	public function testBuildSitemapIndexIsEmptyWhenTheGuardDropsTheSchema(): void {
		$publicationSearches = 0;
		$this->wireGuardedSitemap($publicationSearches);
		$this->guard = static fn (array $schemaIds): array => [];

		$result = $this->service->buildSitemapIndex('my-catalog', 'sitemapindex-diwoo-infocat001.xml');

		$this->assertSame(200, $result->getStatus());
		$this->assertStringNotContainsString('<sitemap>', $result->render());
		$this->assertSame(0, $publicationSearches);
	}

	public function testBuildSitemapIsEmptyWhenTheGuardDropsTheSchema(): void {
		$publicationSearches = 0;
		$this->wireGuardedSitemap($publicationSearches);
		$this->guard = static fn (array $schemaIds): array => [];

		$result = $this->service->buildSitemap('my-catalog', 'sitemapindex-diwoo-infocat001.xml', 1);

		$this->assertSame(200, $result->getStatus());
		$this->assertStringNotContainsString('<diwoo:Document>', $result->render());
		$this->assertSame(0, $publicationSearches);
	}

	/**
	 * Negative control: the guard keeps the schema → the sitemap is built as
	 * before, so the guard cannot be why a working Woo-index feed goes quiet.
	 */
	public function testBuildSitemapIndexIsUnchangedWhenTheGuardKeepsTheSchema(): void {
		$publicationSearches = 0;
		$this->wireGuardedSitemap($publicationSearches);

		$result = $this->service->buildSitemapIndex('my-catalog', 'sitemapindex-diwoo-infocat001.xml');

		$this->assertStringContainsString('<sitemap>', $result->render());
		$this->assertSame(1, $publicationSearches);
	}

	// ──────────────────────────────────────────────────────────
	// woo-publication-category (REQ-WPC-002)
	// ──────────────────────────────────────────────────────────

	/**
	 * Wire a catalogue that holds register `reg-pub` with the given schemas, the
	 * given settings registers, and a publication store answered by $answer.
	 *
	 * @param array $settingsRegisters The availableRegisters setting.
	 * @param array $catalogSchemas The catalogue's schemas.
	 * @param \Closure $answer fn(array $query): array of publication rows.
	 * @param array $queries Every publication query, collected.
	 */
	private function wireCategoryCatalog(array $settingsRegisters, array $catalogSchemas, \Closure $answer, array &$queries): void {
		$this->settingsService->method('getSettings')->willReturn([
			'availableRegisters' => $settingsRegisters,
			'configuration' => ['catalog_register' => 'cat-reg', 'catalog_schema' => 'cat-sch'],
		]);
		$catalogObj = new class($catalogSchemas) {
			public function __construct(
				private array $schemas,
			) {
			}

			public function getObject(): array {
				return ['registers' => ['reg-pub'], 'schemas' => $this->schemas];
			}

			public function getSlug(): string {
				return 'woo';
			}
		};

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturnCallback(
			function (array $query = []) use ($catalogObj, $answer, &$queries) {
				if (isset($query['slug'])) {
					return ['results' => [$catalogObj]];
				}
				$queries[] = $query;
				// Every row is a complete Woo publication unless the test says otherwise:
				// a document missing a mandatory DiWoo field is held back (REQ-DWP-004).
				$rows = array_map(
					fn (array $row) => $this->createSerializableObject(array_replace_recursive(['title' => $row['id'], '@self' => ['organisation' => 'org-uuid-1']], $row)),
					$answer($query)
				);
				return ['results' => $rows, 'total' => count($rows), 'next' => null];
			}
		);

		$fileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$fileService->method('getFiles')->willReturnCallback(static fn ($object) => [$object]);
		$fileService->method('formatFiles')->willReturnCallback(
			static fn (array $files) => ['results' => [['id' => 'file-' . $files[0], 'downloadUrl' => 'https://example.com/' . $files[0] . '.pdf', 'extension' => 'pdf']]]
		);

		$organisations = $this->environmentAwareDouble(\OCA\OpenRegister\Db\OrganisationMapper::class, ['findByUuidFollowingMerge']);
		$organisations->method('findByUuidFollowingMerge')->willReturnCallback(
			fn (string $uuid): object => match ($uuid) {
				'org-dordrecht' => $this->organisation(name: 'Gemeente Dordrecht', tooi: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0505'),
				'org-zonder-naam' => $this->organisation(name: '', tooi: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0505'),
				'org-zonder-tooi' => $this->organisation(name: 'Gemeente Voorbeeld', tooi: null),
				default => $this->organisation(name: 'Gemeente Voorbeeld', tooi: 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855'),
			}
		);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn ($id) => match ($id) {
				'OCA\OpenRegister\Service\FileService' => $fileService,
				'OCA\OpenRegister\Db\OrganisationMapper' => $organisations,
				default => $objectService,
			}
		);
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://example.com');
	}

	/**
	 * Three publications, two filed under infocat012 and one under infocat004,
	 * in a catalogue on an instance WITHOUT a hand-made `woo` register.
	 *
	 * @return \Closure The store: filters on the query's wooCategory.
	 */
	private function threeFiledPublications(): \Closure {
		$publications = [
			['id' => 'jaarverslag-2024', 'wooCategory' => 'infocat012', '@self' => ['updated' => '2025-01-02']],
			['id' => 'jaarplan-2025', 'wooCategory' => 'infocat012', '@self' => ['updated' => '2025-01-01']],
			['id' => 'organogram', 'wooCategory' => 'infocat004', '@self' => ['updated' => '2025-01-03']],
		];
		return static fn (array $query): array => array_values(array_filter(
			$publications,
			static fn (array $p): bool => isset($query['wooCategory']) === false || $p['wooCategory'] === $query['wooCategory']
		));
	}

	/**
	 * REQ-WPC-002 scenario "The harvester reads one category": the sitemap of
	 * infocat012 lists exactly the two publications filed under it.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testTheCategorySitemapListsExactlyThePublicationsFiledUnderIt(): void {
		$queries = [];
		$this->wireCategoryCatalog([], ['sch-pub'], $this->threeFiledPublications(), $queries);

		$result = $this->service->buildSitemap('woo', 'sitemapindex-diwoo-infocat012.xml', 1);

		$this->assertSame(200, $result->getStatus());
		$xml = $result->render();
		$this->assertSame(2, substr_count($xml, '<diwoo:Document>'));
		$this->assertStringContainsString('jaarverslag-2024.pdf', $xml);
		$this->assertStringContainsString('jaarplan-2025.pdf', $xml);
		$this->assertStringNotContainsString('organogram.pdf', $xml);
		$this->assertStringContainsString('Jaarplannen en jaarverslagen', $xml);

		$this->assertCount(1, $queries);
		$this->assertSame('infocat012', $queries[0]['wooCategory']);
		$this->assertSame('reg-pub', $queries[0]['@self']['register']);
		$this->assertSame('sch-pub', $queries[0]['@self']['schema']);
	}

	/**
	 * The sitemap index of a category is built from the filed publications,
	 * without a `woo` register.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testTheCategorySitemapIndexNeedsNoWooRegister(): void {
		$queries = [];
		$this->wireCategoryCatalog([], ['sch-pub'], $this->threeFiledPublications(), $queries);

		$result = $this->service->buildSitemapIndex('woo', 'sitemapindex-diwoo-infocat004.xml');

		$this->assertSame(200, $result->getStatus());
		$xml = $result->render();
		$this->assertSame(1, substr_count($xml, '<sitemap>'));
		$this->assertStringContainsString('sitemaps/sitemapindex-diwoo-infocat004.xml/publications?page=1', $xml);
	}

	/**
	 * On an instance that still runs a `woo` register, its title-matched schema
	 * contributes its rows as well; a row found both ways is listed once.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testTheLegacyWooRegisterStillContributesItsRows(): void {
		$queries = [];
		$filed = $this->threeFiledPublications();
		$answer = static function (array $query) use ($filed): array {
			if (($query['@self']['schema'] ?? null) === 'sch-12' && isset($query['wooCategory']) === false) {
				return [
					// The legacy register filed its category under `category`.
					['id' => 'oud-jaarverslag', 'category' => 'infocat012', '@self' => ['updated' => '2020-01-01']],
					['id' => 'jaarverslag-2024', 'wooCategory' => 'infocat012', '@self' => ['updated' => '2025-01-02']],
				];
			}
			return $filed($query);
		};
		$this->wireCategoryCatalog(
			[['title' => 'woo', 'id' => 'reg-woo', 'schemas' => [['id' => 'sch-12', 'title' => 'Jaarplan of jaarverslag']]]],
			['sch-pub', 'sch-12'],
			$answer,
			$queries
		);

		$xml = $this->service->buildSitemap('woo', 'sitemapindex-diwoo-infocat012.xml', 1)->render();

		$this->assertSame(3, substr_count($xml, '<diwoo:Document>'));
		$this->assertStringContainsString('oud-jaarverslag.pdf', $xml);
		$this->assertStringNotContainsString('organogram.pdf', $xml);
	}

	/**
	 * The service answers with the file names the registry serves (REQ-WIC-001).
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public function testTheServiceAnswersWithTheRegistrysSitemapFiles(): void {
		$this->assertSame($this->wooCategories->sitemapFiles(), $this->service->sitemapFiles());
	}

	/**
	 * A category that names its schemas restricts its own sitemap to them, and the
	 * waardelijst members, which name none, keep searching the whole catalogue
	 * scope (REQ-WIC-003).
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testACategoryNamingItsSchemasRestrictsItsSitemapToThem(): void {
		$queries = [];
		$this->wireCategoryCatalog(
			[
				[
					'title' => 'publication',
					'id' => 'reg-pub',
					'schemas' => [
						['id' => 'sch-pub', 'slug' => 'publication'],
						['id' => 'sch-tender', 'slug' => 'tender'],
					],
				],
			],
			['sch-pub', 'sch-tender'],
			static fn (array $query): array => [['id' => 'aanbesteding-1', '@self' => ['updated' => '2026-01-01']]],
			$queries
		);

		$service = $this->serviceWithLocalCategory(
			['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat010', 'schemas' => ['tender']]
		);

		$result = $service->buildSitemap('woo', 'sitemapindex-diwoo-aanbestedingen.xml', 1);

		$this->assertSame(200, $result->getStatus());
		$this->assertCount(1, $queries);
		$this->assertSame('aanbestedingen', $queries[0]['wooCategory']);
		$this->assertSame('sch-tender', $queries[0]['@self']['schema'], 'The named schema is not the one searched.');
	}

	/**
	 * A category that names no schemas searches the catalogue's whole scope.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testACategoryNamingNoSchemasSearchesTheWholeScope(): void {
		$queries = [];
		$this->wireCategoryCatalog(
			[
				[
					'title' => 'publication',
					'id' => 'reg-pub',
					'schemas' => [
						['id' => 'sch-pub', 'slug' => 'publication'],
						['id' => 'sch-tender', 'slug' => 'tender'],
					],
				],
			],
			['sch-pub', 'sch-tender'],
			static fn (array $query): array => [],
			$queries
		);

		$service = $this->serviceWithLocalCategory(
			['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat010']
		);

		$service->buildSitemap('woo', 'sitemapindex-diwoo-aanbestedingen.xml', 1);

		$this->assertCount(1, $queries);
		$this->assertSame(['sch-pub', 'sch-tender'], $queries[0]['@self']['schema']);
	}

	/**
	 * A named slug no register declares narrows the search to nothing rather than
	 * widening it back to the whole catalogue.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testASchemaSlugNoRegisterDeclaresListsNothing(): void {
		$queries = [];
		$this->wireCategoryCatalog(
			[['title' => 'publication', 'id' => 'reg-pub', 'schemas' => [['id' => 'sch-pub', 'slug' => 'publication']]]],
			['sch-pub'],
			static fn (array $query): array => [['id' => 'anything', '@self' => ['updated' => '2026-01-01']]],
			$queries
		);

		$service = $this->serviceWithLocalCategory(
			['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat010', 'schemas' => ['tender']]
		);

		$result = $service->buildSitemap('woo', 'sitemapindex-diwoo-aanbestedingen.xml', 1);

		$this->assertSame(200, $result->getStatus());
		$this->assertSame([], $queries, 'A slug nothing declares still produced a search.');
		$this->assertStringNotContainsString('<diwoo:Document>', $result->render());
	}

	/**
	 * A sitemap service whose registry holds one stored local category.
	 *
	 * The row is handed in through a mocked OpenRegister object service, the way the
	 * registry reads it in production.
	 *
	 * @param array<string, mixed> $stored The stored category.
	 *
	 * @return SitemapService The service.
	 */
	private function serviceWithLocalCategory(array $stored): SitemapService {
		$row = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);
		$row->method('jsonSerialize')->willReturn($stored);

		$schema = $this->environmentAwareDouble(\OCA\OpenRegister\Db\Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(['results' => [$row]]);

		$registrySettings = $this->createMock(SettingsService::class);
		$registrySettings->method('getObjectService')->willReturn($objectService);
		$registrySettings->method('getSchemaMapper')->willReturn($schemaMapper);

		$tooi = \Unit\Support\RecordedTooiRegister::service();

		return new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			new InstanceSettings($this->urlGenerator, $this->config),
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper($tooi, new \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry(
				$tooi,
				$registrySettings,
				$this->createMock(\Psr\Log\LoggerInterface::class),
				new \OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission($tooi),
			), new OpenRegisterLookup($this->container, $this->appManager), \OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this)),
			$this->queryService,
			new \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry(
				$tooi,
				$registrySettings,
				$this->createMock(\Psr\Log\LoggerInterface::class),
				new \OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission($tooi),
			)
		);
	}

	/**
	 * mapDiwooDocument() reads wooCategory before the older category fields.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testTheDiwooCategoryComesFromWooCategoryFirst(): void {
		$publication = [
			'id' => 'pub-1',
			'wooCategory' => 'infocat012',
			'category' => 'infocat010',
			'tooiCategorieNaam' => 'Adviezen',
			'@self' => [],
		];
		$file = ['downloadUrl' => 'https://example.com/a.pdf', 'extension' => 'pdf'];

		$result = $this->getPrivateMethod('mapDiwooDocument')->invoke($this->service, $publication, $file);

		$category = $result['diwoo:Document']['diwoo:DiWoo']['diwoo:classificatiecollectie']['diwoo:informatiecategorieen']['diwoo:informatiecategorie'];
		$this->assertSame('Jaarplannen en jaarverslagen', $category['#text']);
	}

	// ──────────────────────────────────────────────────────────
	// Operator-tunable page size
	// ──────────────────────────────────────────────────────────

	/**
	 * Without an operator setting, a sitemap page holds at most 1000 entries.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-sitemap-pagination-caps-page-size
	 *
	 * @return void
	 */
	public function testMaxPerPageDefaultsTo1000(): void {
		// setUp wires getValueInt to return the passed default.
		$method = $this->getPrivateMethod('getMaxPerPage');
		$this->assertSame(1000, $method->invoke($this->service));
	}

	public function testMaxPerPageHonoursConfigOverride(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')
			->willReturnMap([['opencatalogi', 'sitemap_max_per_page', 1000, 250]]);

		$service = new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			new InstanceSettings($this->urlGenerator, $config),
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				\Unit\Support\RecordedTooiRegister::service(),
				$this->wooCategories,
				new OpenRegisterLookup($this->container, $this->appManager),
				\OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this)
			),
			$this->queryService,
			$this->wooCategories
		);

		$reflection = new \ReflectionClass($service);
		$method = $reflection->getMethod('getMaxPerPage');
		$method->setAccessible(true);
		$this->assertSame(250, $method->invoke($service));
	}

	public function testMaxPerPageClampsInvalidValue(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturn(0);

		$service = new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			new InstanceSettings($this->urlGenerator, $config),
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				\Unit\Support\RecordedTooiRegister::service(),
				$this->wooCategories,
				new OpenRegisterLookup($this->container, $this->appManager),
				\OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this)
			),
			$this->queryService,
			$this->wooCategories
		);

		$reflection = new \ReflectionClass($service);
		$method = $reflection->getMethod('getMaxPerPage');
		$method->setAccessible(true);
		$this->assertSame(1, $method->invoke($service));
	}

	// ──────────────────────────────────────────────────────────
	// Helper methods
	// ──────────────────────────────────────────────────────────

	/**
	 * A PDF stored under a .docx name is listed as a PDF and reported as a mismatch (REQ-PFF-001).
	 *
	 * @return void
	 */
	public function testTheFormatComesFromTheBytesNotTheName(): void {
		$service = $this->serviceReadingBytes(bytes: "%PDF-1.7\n%binary", detected: 'application/pdf');
		$file = ['id' => 42, 'downloadUrl' => 'https://example.com/besluit.docx', 'extension' => 'docx'];

		$violations = [];
		$result = (new \ReflectionMethod($service, 'mapDiwooDocument'))->invokeArgs($service, [$this->publicationWithFiles([]), $file, &$violations]);

		$format = $result['diwoo:Document']['diwoo:DiWoo']['diwoo:format'];
		$this->assertSame('http://publications.europa.eu/resource/authority/file-type/PDF', $format['@resource']);
		$this->assertSame('pdf', $format['#text']);
		$this->assertContains(['documentLoc' => 'https://example.com/besluit.docx', 'axis' => 'format', 'reason' => 'type-mismatch'], $violations);
	}

	/**
	 * Unreadable bytes give no format, and the document is reported; the extension is not used (REQ-PFF-001).
	 *
	 * @return void
	 */
	public function testUnreadableBytesOmitTheFormatAndReportIt(): void {
		$service = $this->serviceReadingBytes(bytes: null, detected: 'application/pdf');
		$publication = $this->publicationWithFiles([['id' => 43, 'downloadUrl' => 'https://example.com/besluit.pdf', 'extension' => 'pdf']]);

		$violations = $service->collectDiwooViolations([$publication]);
		$result = (new \ReflectionMethod($service, 'mapDiwooDocument'))->invoke($service, $publication, $publication['@self']['files'][0]);

		$this->assertArrayNotHasKey('diwoo:format', $result['diwoo:Document']['diwoo:DiWoo']);
		$this->assertContains(['documentLoc' => 'https://example.com/besluit.pdf', 'axis' => 'format', 'reason' => 'type-unreadable'], $violations);
	}

	/**
	 * REQ-WVL-005: once an administrator activated organisations, a publisher whose TOOI
	 * identifier is not among them is not emitted and the validator reports it; before
	 * any activation, or when the choices cannot be read, it is emitted as before.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function testAPublisherNotActivatedIsOmittedAndReported(): void {
		$queries = [];
		$this->wireCategoryCatalog(settingsRegisters: [], catalogSchemas: ['sch-pub'], answer: static fn (array $query): array => [], queries: $queries);
		$legacy = 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855';
		$dordrecht = 'https://identifier.overheid.nl/tooi/id/gemeente/gm0505';
		$publication = [
			'id' => 'pub-legacy',
			'title' => 'Besluit',
			'category' => 'infocat014',
			'soortHandeling' => 'vaststelling',
			'tooiIdentifier' => $legacy,
			'@self' => ['created' => '2024-01-15 10:00:00', 'updated' => '2024-06-20 14:30:00', 'published' => '2024-03-01 08:00:00'],
		];
		$file = ['downloadUrl' => 'https://example.com/legacy.pdf', 'extension' => 'pdf'];
		$publisherOf = function (array|\Throwable $activated, array $fields = []) use ($publication, $file): array {
			$activation = $this->createMock(originalClassName: \OCA\OpenCatalogi\Contract\OrganisationActivationInterface::class);
			if ($activated instanceof \Throwable) {
				$activation->method('activeEntries')->willThrowException($activated);
			} else {
				$activation->method('activeEntries')->willReturn($activated);
			}

			$service = new SitemapService(
				new OpenRegisterLookup($this->container, $this->appManager),
				$this->settingsService,
				new InstanceSettings($this->urlGenerator, $this->createMock(originalClassName: IAppConfig::class)),
				new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
					tooiVocabulary: \Unit\Support\RecordedTooiRegister::service(activation: $activation),
					categories: $this->wooCategories,
					openRegister: new OpenRegisterLookup($this->container, $this->appManager),
					fileFacts: \OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this)
				),
				$this->queryService,
				$this->wooCategories
			);
			$violations = [];
			$result = (new \ReflectionMethod($service, 'mapDiwooDocument'))->invokeArgs($service, [array_merge($publication, $fields), $file, &$violations]);
			$diwoo = $result['diwoo:Document']['diwoo:DiWoo'];

			return ['publisher' => $diwoo['diwoo:publisher'], 'diwoo' => $diwoo, 'violations' => $violations];
		};
		$violation = static fn (string $axis, string $reason): array => [
			'documentLoc' => 'https://example.com/legacy.pdf',
			'axis' => $axis,
			'reason' => $reason,
		];

		$notActivated = $publisherOf([$dordrecht]);
		$this->assertArrayNotHasKey(key: '@resource', array: $notActivated['publisher']);
		$this->assertArrayNotHasKey(key: 'diwoo:verantwoordelijke', array: $notActivated['diwoo'], message: 'nor emitted as responsible');
		$this->assertContains(needle: $violation('publisher', 'organisation is not activated'), haystack: $notActivated['violations']);

		$this->assertSame(expected: $legacy, actual: $publisherOf([$legacy, $dordrecht])['publisher']['@resource']);
		$this->assertSame(expected: $legacy, actual: $publisherOf([])['publisher']['@resource'], message: 'nothing activated: every one emitted');
		$unreadable = $publisherOf(new \RuntimeException('choices unreadable'));
		$this->assertSame(expected: $legacy, actual: $unreadable['publisher']['@resource'], message: 'an unreadable choice list withholds nothing');

		// A responsible organisation (Dordrecht, gm0505) that is not activated is left out and reported.
		$responsible = $publisherOf([$legacy], ['responsibleOrganization' => 'org-dordrecht']);
		$this->assertSame(expected: $legacy, actual: $responsible['publisher']['@resource']);
		$this->assertArrayNotHasKey(key: 'diwoo:verantwoordelijke', array: $responsible['diwoo']);
		$responsibleGap = $violation('verantwoordelijke', 'responsible organisation is not activated');
		$this->assertContains(needle: $responsibleGap, haystack: $responsible['violations']);
		$both = $publisherOf([$legacy, $dordrecht], ['responsibleOrganization' => 'org-dordrecht']);
		$this->assertSame(expected: $dordrecht, actual: $both['diwoo']['diwoo:verantwoordelijke']['@resource']);
	}

	/**
	 * A minimal public publication carrying these files.
	 *
	 * @param array<int, array<string, mixed>> $files The files.
	 *
	 * @return array<string, mixed>
	 */
	private function publicationWithFiles(array $files): array {
		return [
			'id' => 'pub-1',
			'title' => 'Besluit',
			'@self' => ['created' => '2024-01-15 10:00:00', 'updated' => '2024-06-20 14:30:00', 'files' => $files],
		];
	}

	/**
	 * This test's service over a real FileFacts whose stored file holds these bytes.
	 *
	 * @param string|null $bytes    The stored bytes, or null when reading them throws.
	 * @param string      $detected What the detector answers for them.
	 *
	 * @return SitemapService
	 */
	private function serviceReadingBytes(?string $bytes, string $detected): SitemapService {
		$stored = $this->createMock(\OCP\Files\File::class);
		if ($bytes === null) {
			$stored->method('fopen')->willThrowException(new \OCP\Files\NotPermittedException('unreadable'));
		} else {
			$stored->method('fopen')->willReturnCallback(static function () use ($bytes) {
				$handle = fopen('php://memory', 'r+');
				fwrite($handle, $bytes);
				rewind($handle);
				return $handle;
			});
		}

		$root = $this->createMock(\OCP\Files\IRootFolder::class);
		$root->method('getFirstNodeById')->willReturn($stored);
		$detector = $this->createMock(\OCP\Files\IMimeTypeDetector::class);
		$detector->method('detectString')->with($bytes ?? '')->willReturn($detected);

		return new SitemapService(
			new OpenRegisterLookup($this->container, $this->appManager),
			$this->settingsService,
			new InstanceSettings($this->urlGenerator, $this->config),
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				\Unit\Support\RecordedTooiRegister::service(),
				$this->wooCategories,
				new OpenRegisterLookup($this->container, $this->appManager),
				new \OCA\OpenCatalogi\Service\FileFacts($detector, $root)
			),
			$this->queryService,
			$this->wooCategories
		);
	}

	/**
	 * Get a private method via reflection.
	 */
	private function getPrivateMethod(string $methodName): \ReflectionMethod {
		$reflection = new \ReflectionClass($this->service);
		$method = $reflection->getMethod($methodName);
		$method->setAccessible(true);

		return $method;
	}

	/**
	 * Create a serializable object mock.
	 */
	private function createSerializableObject(array $data): object {
		return new class($data) {
			private array $data;

			public function __construct(array $data) {
				$this->data = $data;
			}

			public function jsonSerialize(): array {
				return $this->data;
			}
		};
	}

	/**
	 * Create a catalog object mock with getObject() and getSlug().
	 */
	private function createCatalogObj(array $schemas): object {
		return new class($schemas) {
			private array $schemas;

			public function __construct(array $schemas) {
				$this->schemas = $schemas;
			}

			public function getObject(): array {
				return ['schemas' => $this->schemas];
			}

			public function getSlug(): string {
				return 'my-catalog';
			}

			public function jsonSerialize(): array {
				return ['slug' => 'my-catalog', 'schemas' => $this->schemas];
			}
		};
	}

	/**
	 * Setup settings service with valid Woo register and schema.
	 */
	private function setupValidSitemapContext(string $registerId, string $schemaId): void {
		$this->settingsService->method('getSettings')
			->willReturn([
				'availableRegisters' => [
					[
						'title' => 'Woo',
						'id' => $registerId,
						'schemas' => [
							['id' => $schemaId, 'title' => 'Wetten en algemeen verbindende voorschriften'],
						],
					],
				],
				'configuration' => [
					'catalog_register' => 'cat-reg',
					'catalog_schema' => 'cat-sch',
				],
			]);
	}

	/**
	 * Setup app manager and container for object service injection.
	 */
	private function setupAppManagerAndContainer(?object $objectService = null): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		if ($objectService !== null) {
			$this->container->method('get')
				->willReturn($objectService);
		}
	}


	/**
	 * The service again, over a container that answers these ids itself and the test's container otherwise.
	 *
	 * @param array<string, \Closure(): mixed> $overrides What the container answers per id.
	 *
	 * @return SitemapService
	 */
	private function serviceOverridingContainer(array $overrides): SitemapService {
		$container = new class($this->container, $overrides) implements ContainerInterface {
			/**
			 * @param ContainerInterface $inner The test's container.
			 * @param array<string, \Closure(): mixed> $overrides The answers per id.
			 */
			public function __construct(private ContainerInterface $inner, private array $overrides) {
			}

			public function get(string $id): mixed {
				if (isset($this->overrides[$id]) === true) {
					return ($this->overrides[$id])();
				}

				return $this->inner->get($id);
			}

			public function has(string $id): bool {
				return true;
			}
		};
		$instance = new InstanceSettings($this->urlGenerator, $this->config);

		return new SitemapService(
			new OpenRegisterLookup($container, $this->appManager),
			$this->settingsService,
			$instance,
			new \OCA\OpenCatalogi\Service\SitemapDocumentMapper(
				\Unit\Support\RecordedTooiRegister::service(),
				$this->wooCategories,
				new OpenRegisterLookup($container, $this->appManager),
				\OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension::make($this),
				$instance
			),
			$this->queryService,
			$this->wooCategories
		);
	}

	/**
	 * REQ-WNO-003: the register side of an empty category counts nothing.
	 */
	public function testTheRegisterSideOfAnEmptyCategoryIsEmpty(): void {
		$this->storedValuesPage([]);

		$this->assertSame(['publications' => 0, 'locations' => []], $this->service->publicDocumentLocations('woo', 'sitemapindex-diwoo-infocat012.xml'));
	}

	/**
	 * REQ-WNO-003: without an object service the register side cannot be read.
	 */
	public function testTheRegisterSideNeedsTheObjectService(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$service = $this->serviceOverridingContainer(['OCA\OpenRegister\Service\ObjectService' => static fn () => null]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister is not available');
		$service->publicDocumentLocations('woo', 'sitemapindex-diwoo-infocat012.xml');
	}

	/**
	 * REQ-PBR-002: when the document references cannot be resolved the files are listed as they are.
	 */
	public function testUnresolvableReferencesLeaveTheFilesAsTheyAre(): void {
		$queries = [];
		$this->wireCategoryCatalog([], ['sch-pub'], static fn (array $query): array => [['id' => 'besluit', 'wooCategory' => 'infocat012', 'creationDate' => '2026-09-30']], $queries);
		$service = $this->serviceOverridingContainer([
			\OCA\OpenCatalogi\Service\DocumentReferences::class => static fn () => throw new RuntimeException('references unavailable'),
		]);

		$this->assertSame(
			['publications' => 1, 'locations' => ['https://example.com/besluit.pdf']],
			$service->publicDocumentLocations('woo', 'sitemapindex-diwoo-infocat012.xml')
		);
	}

	/**
	 * REQ-PBR-003: the DiWoo validation report lists a reference whose last check found no answer.
	 */
	public function testTheValidationReportListsAnUnreachableReference(): void {
		$queries = [];
		$this->wireCategoryCatalog([], ['sch-pub'], static fn (array $query): array => [['id' => 'besluit', 'wooCategory' => 'infocat012', 'creationDate' => '2026-09-30']], $queries);
		$gone = (new \OCA\OpenCatalogi\Service\DocumentReferenceMapper())->asFileEntry(
			reference: ['url' => 'https://dms.example/gone.pdf', 'title' => 'Gone', 'format' => 'pdf', 'reachable' => false, 'lastStatus' => 404, 'lastCheckedAt' => '2026-11-13T03:00:00+00:00']
		);
		$references = $this->createMock(\OCA\OpenCatalogi\Service\DocumentReferences::class);
		$references->method('appendTo')->willReturnCallback(static fn (array $files, string $publicationId): array => array_merge($files, [$gone]));
		$service = $this->serviceOverridingContainer([\OCA\OpenCatalogi\Service\DocumentReferences::class => static fn () => $references]);

		$report = $service->validateDiwooOutput('woo', 'sitemapindex-diwoo-infocat012.xml');

		$this->assertSame(
			[['publication' => 'besluit', 'title' => 'Gone', 'url' => 'https://dms.example/gone.pdf', 'lastStatus' => 404, 'lastCheckedAt' => '2026-11-13T03:00:00+00:00']],
			$report['unreachableReferences']
		);
	}

	/**
	 * A register schema entry that is not an array names no schema, and an unresolved schema is dropped by the guard.
	 */
	public function testAnUnreadableSchemaEntryAndAnUnresolvedSchema(): void {
		$resolver = new \OCA\OpenCatalogi\Service\SitemapScopeResolver(
			settingsService: $this->settingsService,
			queryService: $this->queryService,
			categories: $this->wooCategories
		);
		$wantedSchemaId = new \ReflectionMethod($resolver, 'wantedSchemaId');
		$wantedSchemaId->setAccessible(true);
		$isDropped = new \ReflectionMethod($resolver, 'isDroppedByReadRuleGuard');
		$isDropped->setAccessible(true);
		$this->assertNull($wantedSchemaId->invoke(null, 'besluit', ['besluit']));
		$this->assertTrue($isDropped->invoke($resolver, null));
	}
}
