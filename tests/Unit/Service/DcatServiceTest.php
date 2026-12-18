<?php

/**
 * Unit tests for DcatService (the methods that do not require OpenRegister).
 *
 * Covers DCAT enablement, default resolution (catalog override → app-config),
 * stable IRI/endpoint construction (harvester dedup), and the mandatory-property
 * validation checklist. The OR-backed document builders are exercised through the
 * Newman API collection against a live instance.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatAssurance;
use OCA\OpenCatalogi\Service\DcatMappingService;
use OCA\OpenCatalogi\Service\DcatSerializer;
use OCA\OpenCatalogi\Service\DcatService;
use OCA\OpenCatalogi\Service\InstanceSettings;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCA\OpenCatalogi\Contract\PublishedTableServiceInterface;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for DcatService.
 */
class DcatServiceTest extends TestCase {

	private ContainerInterface|MockObject $container;
	private IAppManager|MockObject $appManager;
	private IURLGenerator|MockObject $urlGenerator;
	private IAppConfig|MockObject $appConfig;
	private StandardsVersionService|MockObject $standardsVersions;
	private DcatService $service;

	protected function setUp(): void {
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->urlGenerator->method('getBaseUrl')->willReturn('https://host');

		$this->standardsVersions = $this->createMock(StandardsVersionService::class);
		$this->standardsVersions->method('dcatApNlVersion')->willReturn(
			[
				'declared' => StandardsVersionService::DCAT_AP_NL_VERSION,
				'published' => StandardsVersionService::DCAT_AP_NL_VERSION,
				'status' => StandardsVersionService::STATUS_CURRENT,
				'profile' => StandardsVersionService::DCAT_AP_NL_PROFILE,
			]
		);

		$this->service = new DcatService(
			new OpenRegisterLookup($this->container, $this->appManager),
			new DcatMappingService(new \OCA\OpenCatalogi\Service\DcatVocabularyService()),
			new DcatSerializer(),
			new InstanceSettings($this->urlGenerator, $this->appConfig),
			$this->createMock(LoggerInterface::class),
			new DcatAssurance($this->standardsVersions)
		);
	}

	public function testIsDcatEnabled(): void {
		$this->assertTrue($this->service->isDcatEnabled(['hasDcat' => true]));
		$this->assertTrue($this->service->isDcatEnabled(['hasDcat' => 'true']));
		$this->assertFalse($this->service->isDcatEnabled(['hasDcat' => false]));
		$this->assertFalse($this->service->isDcatEnabled([]));
	}

	public function testCatalogEndpointUrlIsAbsoluteAndStable(): void {
		$a = $this->service->catalogEndpointUrl('woo-besluiten');
		$b = $this->service->catalogEndpointUrl('woo-besluiten');
		$this->assertSame('https://host/apps/opencatalogi/api/catalogs/woo-besluiten/dcat', $a);
		$this->assertSame($a, $b);
	}

	public function testDatasetIriIsStable(): void {
		$a = $this->service->datasetIri('woo', 'uuid-1');
		$b = $this->service->datasetIri('woo', 'uuid-1');
		$this->assertSame('https://host/apps/opencatalogi/api/woo/uuid-1', $a);
		$this->assertSame($a, $b);
	}

	public function testResolveDefaultsPrefersCatalogOverrideOverAppConfig(): void {
		$this->appConfig->method('getValueString')->willReturnCallback(
			static function ($app, $key, $default = '') {
				return $default;
			}
		);

		$defaults = $this->service->resolveDefaults(
			[
				'dcatPublisherName' => 'Gemeente Tilburg',
				'dcatLicense' => 'https://custom-license',
			]
		);

		$this->assertSame('Gemeente Tilburg', $defaults['publisherName']);
		$this->assertSame('https://custom-license', $defaults['license']);
	}

	/**
	 * A catalogue whose licence picker was left empty takes the instance default.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/tasks.md#task-1.4
	 *
	 * @return void
	 */
	public function testAnEmptyCatalogueLicenceFallsBackToTheInstanceDefault(): void {
		$this->appConfig->method('getValueString')->willReturnCallback(
			static function ($app, $key, $default = '') {
				$stored = ['dcat_default_license' => 'https://cc0'];
				return ($stored[$key] ?? $default);
			}
		);

		foreach (['', '  ', null] as $empty) {
			$this->assertSame(expected: 'https://cc0', actual: $this->service->resolveDefaults(catalog: ['dcatLicense' => $empty])['license']);
		}
	}

	public function testResolveDefaultsFallsBackToAppConfig(): void {
		$this->appConfig->method('getValueString')->willReturnCallback(
			static function ($app, $key, $default = '') {
				$map = [
					'dcat_publisher_name' => 'Instance Org',
					'dcat_default_license' => 'https://cc0',
				];
				return ($map[$key] ?? $default);
			}
		);

		$defaults = $this->service->resolveDefaults([]);
		$this->assertSame('Instance Org', $defaults['publisherName']);
		$this->assertSame('https://cc0', $defaults['license']);
	}

	public function testMandatoryViolationsDetectsMissingPublisher(): void {
		$node = [
			'@id' => 'https://host/api/woo/u1',
			'@type' => 'dcat:Dataset',
			'dct:title' => 'Has a title',
			'dcat:landingPage' => ['@id' => 'https://host/api/woo/u1'],
		];
		$this->assertSame(['dct:publisher'], $this->service->mandatoryViolations($node));
	}

	public function testMandatoryViolationsEmptyForCompliantDataset(): void {
		$node = [
			'@id' => 'https://host/api/woo/u1',
			'@type' => 'dcat:Dataset',
			'dct:title' => 'Title',
			'dct:publisher' => ['@type' => 'foaf:Agent', 'foaf:name' => 'Org'],
			'dcat:landingPage' => ['@id' => 'https://host/api/woo/u1'],
		];
		$this->assertSame([], $this->service->mandatoryViolations($node));
	}

	/**
	 * Wire OpenRegister's ObjectService, FileService and SchemaMapper into the
	 * container, and return the ObjectService mock so a test can pin the search.
	 *
	 * @return ObjectService|MockObject The ObjectService mock.
	 */
	private function wireOpenRegister(): ObjectService|MockObject {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn ($app, $key, $default = '') => $default
		);

		$objectService = $this->createMock(ObjectService::class);
		$fileService = $this->createMock(FileService::class);
		$fileService->method('getFiles')->willReturn([]);
		$fileService->method('formatFiles')->willReturn(['results' => []]);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willThrowException(new \RuntimeException('not needed'));

		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				'OCA\\OpenRegister\\Service\\ObjectService' => $objectService,
				'OCA\\OpenRegister\\Service\\FileService' => $fileService,
				'OCA\\OpenRegister\\Db\\SchemaMapper' => $schemaMapper,
			}
		);

		return $objectService;
	}//end wireOpenRegister()

	public function testTheCatalogNodeDeclaresTheProfileItTargets(): void {
		$this->wireOpenRegister();

		$document = $this->service->buildCatalogDocument(
			catalog: ['id' => 'c1', 'title' => 'WOO', 'registers' => [20], 'schemas' => []],
			catalogSlug: 'woo'
		);

		$this->assertSame(
			['@id' => StandardsVersionService::DCAT_AP_NL_PROFILE],
			$document['@graph'][0]['dct:conformsTo']
		);
	}//end testTheCatalogNodeDeclaresTheProfileItTargets()

	public function testADeclaredProfileBehindThePublishedOneIsAViolation(): void {
		$versions = $this->createMock(StandardsVersionService::class);
		$versions->method('dcatApNlVersion')->willReturn(
			[
				'declared' => '3.0',
				'published' => '3.1',
				'status' => StandardsVersionService::STATUS_BEHIND,
				'profile' => StandardsVersionService::DCAT_AP_NL_PROFILE,
			]
		);

		$service = new DcatService(
			new OpenRegisterLookup($this->container, $this->appManager),
			new DcatMappingService(new \OCA\OpenCatalogi\Service\DcatVocabularyService()),
			new DcatSerializer(),
			new InstanceSettings($this->urlGenerator, $this->appConfig),
			$this->createMock(LoggerInterface::class),
			new DcatAssurance($versions)
		);

		$this->wireOpenRegister();

		// A feed with zero datasets has nothing to be missing, so the only violation
		// left is the one the profile comparison reports.
		$violations = $service->validateCatalog(
			['id' => 'c1', 'title' => 'WOO', 'registers' => [20], 'schemas' => []],
			'woo'
		);

		$this->assertSame(
			[['axis' => 'profile-version', 'declared' => '3.0', 'published' => '3.1']],
			$violations
		);
	}//end testADeclaredProfileBehindThePublishedOneIsAViolation()

	/**
	 * WOO-581: a catalog whose schema list is empty — nothing configured, or all
	 * of it dropped by the SCH-PFTS-CAT-002 guard in DcatController — renders a
	 * VALID catalog with zero datasets and never searches. An empty
	 * `@self.schema` must not be read as "every schema in the register".
	 *
	 * @return void
	 */
	public function testBuildCatalogDocumentWithAnEmptySchemaScopeIsAnEmptyCatalogWithoutSearching(): void {
		$objectService = $this->wireOpenRegister();
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$document = $this->service->buildCatalogDocument(
			catalog: ['id' => 'c1', 'title' => 'WOO', 'registers' => [20], 'schemas' => []],
			catalogSlug: 'woo'
		);

		$this->assertSame(0, $document['_meta']['count']);
		$this->assertFalse($document['_meta']['hasNext']);
		$this->assertSame('dcat:Catalog', $document['@graph'][0]['@type']);
		$this->assertSame([], $document['@graph'][0]['dcat:dataset']);
		$this->assertCount(1, $document['@graph'], 'alleen de catalogus-node, geen datasets');
	}//end testBuildCatalogDocumentWithAnEmptySchemaScopeIsAnEmptyCatalogWithoutSearching()

	/**
	 * Negative control: a non-empty scope still searches exactly those schemas,
	 * with RBAC on, so the fail-closed branch cannot be why a working feed goes
	 * quiet.
	 *
	 * @return void
	 */
	public function testBuildCatalogDocumentSearchesExactlyTheCatalogSchemaScope(): void {
		$objectService = $this->wireOpenRegister();
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with(
				$this->callback(static fn (array $q): bool => $q['@self']['schema'] === [28, 29] && $q['@self']['register'] === 20),
				true
			)
			->willReturn([
				'results' => [['@self' => ['uuid' => 'u1', 'schema' => 28, 'updated' => '2026-01-01T00:00:00+00:00'], 'id' => 'u1', 'title' => 'Besluit']],
				'next' => null,
			]);

		$document = $this->service->buildCatalogDocument(
			catalog: ['id' => 'c1', 'title' => 'WOO', 'registers' => [20], 'schemas' => [28, 29]],
			catalogSlug: 'woo'
		);

		$this->assertSame(1, $document['_meta']['count']);
		$this->assertSame([['@id' => 'https://host/apps/opencatalogi/api/woo/u1']], $document['@graph'][0]['dcat:dataset']);
	}//end testBuildCatalogDocumentSearchesExactlyTheCatalogSchemaScope()

	/**
	 * WOO-581 review round 3 (f1): one schema over two registers. A scalar
	 * `@self.schema` next to the register list sent OR to `find((int) [20, 21])`
	 * — register 1. The schema stays a list, and both lists reach OR's routers as
	 * the top-level `_schemas` / `_registers` (round 4: `@self.registers` is a
	 * column filter OR rejects).
	 *
	 * @return void
	 */
	public function testBuildCatalogDocumentKeepsTheSchemaAListOverSeveralRegisters(): void {
		$objectService = $this->wireOpenRegister();
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with(
				$this->callback(static fn (array $q): bool => $q['@self']['schema'] === [28] && $q['_schemas'] === [28] && $q['_registers'] === [20, 21] && isset($q['@self']['registers']) === false),
				true
			)
			->willReturn(['results' => [], 'next' => null]);

		$this->service->buildCatalogDocument(
			catalog: ['id' => 'c1', 'title' => 'WOO', 'registers' => [20, 21], 'schemas' => [28]],
			catalogSlug: 'woo'
		);
	}//end testBuildCatalogDocumentKeepsTheSchemaAListOverSeveralRegisters()

	/**
	 * WOO-581 review round 4 (f3): no register is an empty scope too — an empty
	 * catalog, no search.
	 *
	 * @return void
	 */
	public function testBuildCatalogDocumentWithoutARegisterScopeDoesNotSearch(): void {
		$objectService = $this->wireOpenRegister();
		$objectService->expects($this->never())->method('searchObjectsPaginated');

		$document = $this->service->buildCatalogDocument(
			catalog: ['id' => 'c1', 'title' => 'WOO', 'registers' => [], 'schemas' => [28]],
			catalogSlug: 'woo'
		);

		$this->assertSame([], $document['@graph'][0]['dcat:dataset']);
	}//end testBuildCatalogDocumentWithoutARegisterScopeDoesNotSearch()

	/**
	 * Without OpenRegister each OpenRegister dependency refuses with its own message.
	 *
	 * @return void
	 */
	public function testOpenRegisterDependenciesRefuseWithTheirOwnMessage(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['files']);

		$expected = [
			'getObjectService' => 'OpenRegister service is not available.',
			'getFileService' => 'OpenRegister FileService is not available.',
			'getSchemaMapper' => 'OpenRegister SchemaMapper is not available.',
		];
		foreach ($expected as $method => $message) {
			try {
				(new \ReflectionMethod(DcatService::class, $method))->invoke($this->service);
				$this->fail($method . ' did not refuse');
			} catch (\RuntimeException $e) {
				$this->assertSame($message, $e->getMessage(), $method);
			}
		}

	}//end testOpenRegisterDependenciesRefuseWithTheirOwnMessage()

	/**
	 * A CSV published as a table is handed to the table service, and its
	 * distribution in the feed conforms to the table's data dictionary (REQ-ODT-003).
	 *
	 * @return void
	 */
	public function testATableCsvDistributionConformsToItsDictionary(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->appConfig->method('getValueString')->willReturnCallback(static fn ($app, $key, $default = '') => $default);

		$csv = ['id' => 77, 'title' => 'speeltuinen.csv', 'accessUrl' => 'https://host/f/77', 'downloadUrl' => 'https://host/f/77/download', 'type' => 'text/csv', 'published' => '2026-01-01T00:00:00+00:00'];
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(
			[
				'results' => [['@self' => ['uuid' => 'u1', 'schema' => 28, 'updated' => '2026-01-01T00:00:00+00:00'], 'id' => 'u1', 'title' => 'Speeltuinen']],
				'next' => null,
			]
		);
		$fileService = $this->createMock(FileService::class);
		$fileService->method('getFiles')->willReturn([]);
		$fileService->method('formatFiles')->willReturn(['results' => [$csv]]);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willThrowException(new \RuntimeException('not needed'));
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				'OCA\\OpenRegister\\Service\\ObjectService' => $objectService,
				'OCA\\OpenRegister\\Service\\FileService' => $fileService,
				'OCA\\OpenRegister\\Db\\SchemaMapper' => $schemaMapper,
			}
		);

		$tables = $this->createMock(PublishedTableServiceInterface::class);
		$listing = $this->createMock(\OCA\OpenCatalogi\Service\Table\PublishedTableListing::class);
		$tables->method('getListing')->willReturn($listing);
		$listing->expects($this->once())
			->method('withDictionaryUrls')
			->with([$csv], 'u1', 'woo')
			->willReturn([$csv + ['dataDictionaryUrl' => 'https://host/apps/opencatalogi/api/woo/u1/tables/t1/dictionary']]);

		$service = new DcatService(
			new OpenRegisterLookup($this->container, $this->appManager),
			new DcatMappingService(new \OCA\OpenCatalogi\Service\DcatVocabularyService()),
			new DcatSerializer(),
			new InstanceSettings($this->urlGenerator, $this->appConfig),
			$this->createMock(LoggerInterface::class),
			new DcatAssurance($this->standardsVersions),
			tables: $tables
		);

		$document = $service->buildCatalogDocument(
			catalog: ['id' => 'c1', 'title' => 'WOO', 'registers' => [20], 'schemas' => [28]],
			catalogSlug: 'woo'
		);

		$conforms = [];
		array_walk_recursive(
			$document,
			static function (mixed $value, mixed $key) use (&$conforms): void {
				if ($key === '@id' && is_string($value) === true && str_ends_with($value, '/dictionary') === true) {
					$conforms[] = $value;
				}
			}
		);
		$this->assertSame(['https://host/apps/opencatalogi/api/woo/u1/tables/t1/dictionary'], $conforms);
	}//end testATableCsvDistributionConformsToItsDictionary()

	/**
	 * The feed reads publications with all their translations and resets that
	 * afterwards, so each language becomes its own literal and later reads in
	 * the request are not affected (publication-translations REQ-PTR-002).
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testTheFeedReadsEveryTranslationAndResetsItAfter(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn ($app, $key, $default = '') => $default
		);
		$languageService = new class {
			/** @var list<bool> */
			public array $calls = [];

			public function setReturnAllTranslations(bool $returnAll): void {
				$this->calls[] = $returnAll;
			}
		};
		$seenDuringSearch = null;
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjectsPaginated')
			->willReturnCallback(static function () use ($languageService, &$seenDuringSearch): array {
				$seenDuringSearch = $languageService->calls;
				return [
					'results' => [[
						'@self' => ['uuid' => 'u1', 'schema' => 28],
						'id' => 'u1',
						'title' => ['nl' => 'Besluit', 'en' => 'Decision'],
					]],
					'next' => null,
				];
			});
		$fileService = $this->createMock(FileService::class);
		$fileService->method('getFiles')->willReturn([]);
		$fileService->method('formatFiles')->willReturn(['results' => []]);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willThrowException(new \RuntimeException('not needed'));
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				'OCA\\OpenRegister\\Service\\ObjectService' => $objectService,
				'OCA\\OpenRegister\\Service\\FileService' => $fileService,
				'OCA\\OpenRegister\\Db\\SchemaMapper' => $schemaMapper,
				'OCA\\OpenRegister\\Service\\LanguageService' => $languageService,
			}
		);

		$document = $this->service->buildCatalogDocument(
			catalog: ['id' => 'c1', 'title' => 'WOO', 'registers' => [20], 'schemas' => [28]],
			catalogSlug: 'woo'
		);

		$this->assertSame([true], $seenDuringSearch);
		$this->assertSame([true, false], $languageService->calls);
		$this->assertSame(
			[['@value' => 'Besluit', '@language' => 'nl'], ['@value' => 'Decision', '@language' => 'en']],
			$document['@graph'][1]['dct:title']
		);
	}//end testTheFeedReadsEveryTranslationAndResetsItAfter()
}//end class
