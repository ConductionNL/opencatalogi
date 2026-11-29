<?php

/**
 * Tests for the seeded mapping a DCAT harvest feed writes its datasets through.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.4
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use OCA\OpenCatalogi\Harvest\DcatDatasetReader;
use OCA\OpenCatalogi\Harvest\JsonLdNodeIndex;
use OCA\OpenCatalogi\Harvest\RdfDatasetNodes;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedService;
use OCA\OpenRegister\Db\Mapping;
use OCA\OpenRegister\Db\MappingMapper;
use OCA\OpenRegister\Service\MappingService;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The fixture's datasets, run through OpenRegister's real MappingService, become drafts.
 */
class DcatDatasetMappingTest extends TestCase {

	/**
	 * The real mapping engine.
	 *
	 * @var MappingService
	 */
	private MappingService $mappingService;

	/**
	 * The seeded mapping.
	 *
	 * @var Mapping
	 */
	private Mapping $mapping;

	/**
	 * Build the engine and load the seeded mapping, or skip when OpenRegister is absent.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if (class_exists(MappingService::class) === false || class_exists(Mapping::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister source is not next to this app, so its MappingService cannot run here.');
		}

		$fragment   = $this->json(path: '/lib/Settings/register.d/harvest-dcat-mapping.json');
		$definition = $fragment['components']['mappings']['dcat-dataset-to-publication'];

		$this->mapping = new Mapping();
		$this->mapping->setName($definition['name']);
		$this->mapping->setSlug($definition['slug']);
		$this->mapping->setMapping($definition['mapping']);
		$this->mapping->setCast($definition['cast']);
		$this->mapping->setUnset($definition['unset']);
		$this->mapping->setPassThrough($definition['passThrough']);

		$this->mappingService = new MappingService(
			mappingMapper: $this->createMock(originalClassName: MappingMapper::class),
			cacheFactory: $this->createMock(originalClassName: ICacheFactory::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

	}//end setUp()

	/**
	 * Read a JSON file from the app root.
	 *
	 * @param string $path Path relative to the app root.
	 *
	 * @return array<string, mixed>
	 */
	private function json(string $path): array {
		return (array) json_decode((string) file_get_contents(__DIR__.'/../../..'.$path), true, 512, JSON_THROW_ON_ERROR);

	}//end json()

	/**
	 * The fixture's datasets as the DCAT JSON-LD fetcher hands them over, by @id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function datasets(): array {
		$document = $this->json(path: '/tests/fixtures/harvest/dcat-catalog.jsonld');
		return (new DcatDatasetReader())->batchOf(document: $document)->items;

	}//end datasets()

	/**
	 * Every fixture dataset maps to its title, description, keywords and source
	 * date, and to no protected field.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.4
	 */
	public function testTheDatasetsBecomeDraftsWithTheirTitleAndDescription(): void {
		$mapped = [];
		foreach ($this->datasets() as $externalId => $dataset) {
			$mapped[$externalId] = $this->mappingService->executeMapping(mapping: $this->mapping, input: $dataset);
		}

		$this->assertCount(expectedCount: 3, haystack: $mapped);
		$this->assertSame(
			expected: [
				'title'          => 'Afvalinzameling',
				'description'    => 'Ophaaldagen per wijk.',
				'keywords'       => ['afval', 'wijken'],
				'sourceModified' => '2026-09-01T00:00:00+00:00',
			],
			actual: $mapped['https://data.example.nl/dataset/afvalinzameling']
		);
		foreach ($mapped as $externalId => $publication) {
			foreach (HarvestFeedService::PROTECTED_FIELDS as $protected) {
				$this->assertArrayNotHasKey(key: $protected, array: $publication, message: $externalId);
			}

			$this->assertSame(
				expected: ['title', 'description', 'keywords', 'sourceModified'],
				actual: array_keys($publication),
				message: $externalId
			);
		}

	}//end testTheDatasetsBecomeDraftsWithTheirTitleAndDescription()

	/**
	 * A dataset without a description gets none, not the name of the key it lacks.
	 *
	 * @return void
	 */
	public function testAMissingValueIsLeftOut(): void {
		$publication = $this->mappingService->executeMapping(
			mapping: $this->mapping,
			input: ['@id' => 'https://data.example.nl/dataset/bomen', '@type' => 'dcat:Dataset', 'dct:title' => 'Bomen', 'dct:publisher' => 'x']
		);

		$this->assertSame(expected: ['title' => 'Bomen'], actual: $publication);

	}//end testAMissingValueIsLeftOut()

	/**
	 * A dataset from an expanded JSON-LD catalogue, in the compact form the
	 * fetcher hands over with it, maps to its title and description.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-5.3
	 */
	public function testAnExpandedDatasetMapsToItsTitle(): void {
		$document = $this->json(path: '/tests/fixtures/harvest/dcat-catalog-expanded.jsonld');
		$dataset  = (new DcatDatasetReader())->batchOf(document: $document)->items['https://data.example.ie/dataset/office-areas'];
		[$index, $focus] = (new JsonLdNodeIndex())->indexOf(node: $dataset, context: null);
		$item            = array_merge((new RdfDatasetNodes())->compactNode(index: $index, subject: $focus), $dataset);

		$this->assertSame(
			expected: [
				'title'          => 'Main Office Areas',
				'description'    => 'Areas served by each main office.',
				'keywords'       => ['offices', 'areas'],
				'sourceModified' => '2026-11-28T15:11:20+00:00',
			],
			actual: $this->mappingService->executeMapping(mapping: $this->mapping, input: $item)
		);

	}//end testAnExpandedDatasetMapsToItsTitle()

	/**
	 * One keyword becomes a list of one, and a date with an offset is the same instant in UTC.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.4
	 */
	public function testOneKeywordIsAListAndTheDateIsInUtc(): void {
		$publication = $this->mappingService->executeMapping(
			mapping: $this->mapping,
			input: [
				'@id'           => 'https://data.example.nl/dataset/bomen',
				'dct:title'     => 'Bomen',
				'dcat:keyword'  => 'groen',
				'dct:modified'  => '2026-10-05T08:30:00+02:00',
			]
		);

		$this->assertSame(
			expected: ['title' => 'Bomen', 'keywords' => ['groen'], 'sourceModified' => '2026-10-05T06:30:00+00:00'],
			actual: $publication
		);

	}//end testOneKeywordIsAListAndTheDateIsInUtc()

	/**
	 * A modified value that is not a date is left out; the dataset still maps.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.4
	 */
	public function testAModifiedValueThatIsNotADateIsLeftOut(): void {
		foreach (['unknown', '2026', '01-09-2026', ['2026-09-01', '2026-09-02']] as $modified) {
			$publication = $this->mappingService->executeMapping(
				mapping: $this->mapping,
				input: ['@id' => 'https://data.example.nl/dataset/bomen', 'dct:title' => 'Bomen', 'dct:modified' => $modified]
			);

			$this->assertSame(expected: ['title' => 'Bomen'], actual: $publication, message: json_encode($modified));
		}

	}//end testAModifiedValueThatIsNotADateIsLeftOut()
}//end class
