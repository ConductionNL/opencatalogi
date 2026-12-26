<?php

/**
 * Characterization test for DcatService::buildCatalogDocument().
 *
 * Compares the whole document of a busy page (an opted-out schema, attachments,
 * a failing attachment lookup, HVD, DQV, paging both ways) with a snapshot taken
 * from the implementation before it was split.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatAssurance;
use OCA\OpenCatalogi\Service\DcatMappingService;
use OCA\OpenCatalogi\Service\DcatSerializer;
use OCA\OpenCatalogi\Service\DcatService;
use OCA\OpenCatalogi\Service\DcatVocabularyService;
use OCA\OpenCatalogi\Service\InstanceSettings;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\QualityService;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class DcatCatalogDocumentTest extends TestCase {
	private const SNAPSHOT = __DIR__ . '/../../fixtures/dcat/catalog-document-page-2.json';

	/**
	 * Build the service around fixed OpenRegister answers.
	 *
	 * @param array $searched Receives the search query.
	 *
	 * @return DcatService
	 */
	private function service(array &$searched): DcatService {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getInstalledApps')->willReturn(['openregister']);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getBaseUrl')->willReturn('https://host');
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn ($app, $key, $default = '') => match ($key) {
				'dcat_default_publisher_name' => 'Gemeente Voorbeeld',
				'dcat_default_license' => 'http://creativecommons.org/publicdomain/zero/1.0/deed.nl',
				default => $default,
			}
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturnCallback(
			static function (...$args) use (&$searched): array {
				$searched = self::releaseSearchArgs(args: $args);
				return [
					'results' => [
						['@self' => ['uuid' => 'u1', 'schema' => 28, 'updated' => '2026-02-03T04:05:06+00:00'], 'id' => 'u1', 'title' => 'Besluit een', 'summary' => 'Kort'],
						['@self' => ['uuid' => 'u2', 'schema' => 30], 'id' => 'u2', 'title' => 'Uitgezonderd'],
						['@self' => ['uuid' => 'u3', 'schema' => 29], 'id' => 'u3', 'title' => 'Besluit drie', 'publicationDate' => '2025-12-01'],
						['@self' => ['uuid' => 'u4', 'schema' => 99], 'title' => 'Zonder id'],
					],
					'next' => 'yes',
				];
			}
		);
		$fileService = $this->createMock(FileService::class);
		$fileService->method('getFiles')->willReturnCallback(
			static function ($object) {
				if ($object === 'u3') {
					throw new RuntimeException('files down');
				}

				return ['f-' . $object];
			}
		);
		$fileService->method('formatFiles')->willReturnCallback(
			static fn (array $files) => ['results' => [[
				'title' => $files[0] . '.pdf',
				'downloadUrl' => 'https://host/download/' . $files[0],
				'type' => 'application/pdf',
				'size' => 42,
				'published' => '2026-01-01T00:00:00+00:00',
			]]]
		);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturnCallback(
			function (int $id) {
				if ($id === 29) {
					throw new RuntimeException('no schema');
				}

				$schema = $this->getMockBuilder(\OCA\OpenRegister\Db\Schema::class)
					->disableOriginalConstructor()
					->onlyMethods(['jsonSerialize'])
					->getMock();
				$schema->method('jsonSerialize')->willReturn(match ($id) {
					30 => ['x-dcat' => false],
					default => ['x-dcat' => ['hvd' => ['category' => 'http://data.europa.eu/bna/c_ac64a52d']]],
				});
				return $schema;
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				'OCA\\OpenRegister\\Service\\ObjectService' => $objectService,
				'OCA\\OpenRegister\\Service\\FileService' => $fileService,
				'OCA\\OpenRegister\\Db\\SchemaMapper' => $schemaMapper,
			}
		);

		$quality = $this->createMock(QualityService::class);
		$quality->method('scoreDataset')->willReturnCallback(static fn (array $node) => ['score' => count($node)]);
		$quality->method('dqvMeasurements')->willReturnCallback(static fn (array $score) => [['dqv:value' => $score['score']]]);

		return new DcatService(
			new OpenRegisterLookup($container, $appManager),
			new DcatMappingService(new DcatVocabularyService()),
			new DcatSerializer(),
			new InstanceSettings($urlGenerator, $appConfig),
			$this->createMock(LoggerInterface::class),
			new DcatAssurance($this->createMock(StandardsVersionService::class), $quality)
		);
	}

	public function testABusyPageMatchesTheSnapshot(): void {
		$searched = [];
		$violations = [['earlier' => true]];
		$document = $this->service($searched)->buildCatalogDocument(
			catalog: [
				'id' => 'c1',
				'title' => 'WOO',
				'description' => 'Besluiten',
				'registers' => ['20'],
				'schemas' => '[28, 29, 30, "x"]',
				'dcatHvdCategory' => 'http://data.europa.eu/bna/c_dd313021',
				'dqvExposure' => 'true',
			],
			catalogSlug: 'woo',
			page: 2,
			violations: $violations
		);

		$actual = ['document' => $document, 'violations' => $violations, 'searched' => $searched];
		if (getenv('DCAT_SNAPSHOT_WRITE') === '1') {
			file_put_contents(self::SNAPSHOT, json_encode($actual, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n");
		}

		$this->assertSame(
			json_decode((string)file_get_contents(self::SNAPSHOT), true),
			json_decode((string)json_encode($actual), true)
		);
	}

	/**
	 * mapDatasets() renders the same dataset nodes the catalog feed renders for the same publications.
	 *
	 * @return void
	 */
	public function testMapDatasetsRendersTheFeedsDatasets(): void {
		$catalog = [
			'id' => 'c1',
			'registers' => ['20'],
			'schemas' => '[28, 29, 30, "x"]',
			'dcatHvdCategory' => 'http://data.europa.eu/bna/c_dd313021',
			'dqvExposure' => 'true',
		];
		$searched = [];
		$service = $this->service($searched);
		$document = $service->buildCatalogDocument(catalog: $catalog, catalogSlug: 'woo');
		$feedDatasets = array_values(
			array_filter(
				$document['@graph'],
				static fn (array $node): bool => in_array('dcat:Dataset', (array)($node['@type'] ?? []), true)
			)
		);

		$mapped = $service->mapDatasets(
			catalog: $catalog + ['slug' => 'woo'],
			publications: [
				['@self' => ['uuid' => 'u1', 'schema' => 28, 'updated' => '2026-02-03T04:05:06+00:00'], 'id' => 'u1', 'title' => 'Besluit een', 'summary' => 'Kort'],
				['@self' => ['uuid' => 'u2', 'schema' => 30], 'id' => 'u2', 'title' => 'Uitgezonderd'],
				['@self' => ['uuid' => 'u3', 'schema' => 29], 'id' => 'u3', 'title' => 'Besluit drie', 'publicationDate' => '2025-12-01'],
				['@self' => ['uuid' => 'u4', 'schema' => 99], 'title' => 'Zonder id'],
			]
		);

		$this->assertCount(3, $mapped);
		$this->assertNotEmpty($feedDatasets);
		$this->assertSame($feedDatasets, $mapped);
	}

	/**
	 * mapDatasets() of nothing maps nothing.
	 *
	 * @return void
	 */
	public function testMapDatasetsOfNothingIsEmpty(): void {
		$searched = [];
		$this->assertSame([], $this->service($searched)->mapDatasets(catalog: ['slug' => 'woo', 'schemas' => [28]], publications: []));
		$this->assertSame([], $searched);
	}

	/**
	 * One publication renders as the same dataset node the catalogue feed holds, without DQV.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.5
	 */
	public function testOnePublicationRendersAsItsNodeInTheCatalogueFeed(): void {
		$searched = [];
		$catalog = ['id' => 'c1', 'title' => 'WOO', 'registers' => ['20'], 'schemas' => '[28, 29, 30]', 'dqvExposure' => 'true'];
		$service = $this->service($searched);
		$publication = ['@self' => ['uuid' => 'u1', 'schema' => 28, 'updated' => '2026-02-03T04:05:06+00:00'], 'id' => 'u1', 'title' => 'Besluit een', 'summary' => 'Kort'];

		$node = $service->buildPublicationDataset(catalog: $catalog, catalogSlug: 'woo', publication: $publication);

		$catalog['dqvExposure'] = 'false';
		$feed = array_values(array_filter(
			$service->buildCatalogDocument(catalog: $catalog, catalogSlug: 'woo')['@graph'],
			static fn (array $item): bool => ($item['@type'] ?? '') === 'dcat:Dataset' && str_ends_with((string)($item['@id'] ?? ''), 'u1')
		));
		$this->assertCount(1, $feed);
		$this->assertSame($feed[0], $node);
		$this->assertSame('Besluit een', $node['dct:title']);
		$this->assertArrayNotHasKey('dqv:hasQualityMeasurement', $node);
	}

	/**
	 * The feed carries DQV measurements on each dataset only when the catalog opts in, and nothing else changes.
	 *
	 * @return void
	 */
	public function testTheFeedCarriesQualityMeasurementsOnlyWhenTheCatalogOptsIn(): void {
		$searched = [];
		$service = $this->service($searched);
		$datasets = static fn (array $document): array => array_values(array_filter(
			$document['@graph'],
			static fn (array $node): bool => in_array('dcat:Dataset', (array)($node['@type'] ?? []), true)
		));
		$catalog = ['id' => 'c1', 'title' => 'WOO', 'registers' => ['20'], 'schemas' => '[28, 29, 30]'];

		$default = $datasets($service->buildCatalogDocument(catalog: $catalog, catalogSlug: 'woo'));
		$off = $datasets($service->buildCatalogDocument(catalog: $catalog + ['dqvExposure' => 'false'], catalogSlug: 'woo'));
		$on = $datasets($service->buildCatalogDocument(catalog: $catalog + ['dqvExposure' => 'true'], catalogSlug: 'woo'));

		$this->assertNotEmpty($default);
		$this->assertCount(count($default), $on);
		foreach ($default as $node) {
			$this->assertArrayNotHasKey('dqv:hasQualityMeasurement', $node);
		}

		$this->assertSame($default, $off);
		foreach ($on as $index => $node) {
			$this->assertArrayHasKey('dqv:hasQualityMeasurement', $node);
			unset($node['dqv:hasQualityMeasurement']);
			$this->assertSame($default[$index], $node);
		}
	}

	public function testWithoutOpenRegisterTheDocumentIsRefused(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getInstalledApps')->willReturn([]);
		$service = new DcatService(
			new OpenRegisterLookup($this->createMock(ContainerInterface::class), $appManager),
			new DcatMappingService(new DcatVocabularyService()),
			new DcatSerializer(),
			new InstanceSettings($this->createMock(IURLGenerator::class), $this->createMock(IAppConfig::class)),
			$this->createMock(LoggerInterface::class),
			new DcatAssurance($this->createMock(StandardsVersionService::class))
		);

		$this->expectException(RuntimeException::class);
		$service->buildCatalogDocument(catalog: ['schemas' => []], catalogSlug: 'leeg');
	}

	/**
	 * A paginated search's arguments in the release's positional form the snapshot keeps.
	 *
	 * OpenRegister main passes `deleted`, `ids`, `uses` and `views` inside one
	 * SearchOptions; the release passes them one by one.
	 *
	 * @param array<int, mixed> $args The arguments the mock received.
	 *
	 * @return array<int, mixed> The arguments in the release's order.
	 */
	private static function releaseSearchArgs(array $args): array {
		$options = ($args[3] ?? null);
		if (is_object(value: $options) === false) {
			return $args;
		}

		return [$args[0], $args[1], $args[2], $options->deleted, $options->selection->ids, $options->selection->uses, $options->views];
	}//end releaseSearchArgs()
}
