<?php

/**
 * A harvest of any of this app's types never publishes: proven through OpenRegister's own pipeline.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Harvest;

use OCA\OpenCatalogi\Service\Harvest\HarvestFeedCatalogues;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedFields;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedService;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenRegister\Db\Mapping;
use OCA\OpenRegister\Db\MappingMapper;
use OCA\OpenRegister\Db\MappingMapperInterface;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Db\SyncRecordMapperInterface;
use OCA\OpenRegister\Kernel\Contracts\ObjectOperationsInterface;
use OCA\OpenRegister\Service\MappingService;
use OCA\OpenRegister\Service\Sync\HarvestImportServices;
use OCA\OpenRegister\Service\Sync\HarvestPipelineService;
use OCA\OpenRegister\Service\Sync\SyncConflictResolver;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IGroupManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The fields HarvestFeedService writes keep every protected field out of what OpenRegister's pipeline writes.
 */
class HarvestDraftOnlyTest extends TestCase {

	/**
	 * A raw item per type, as each fetcher hands it over, keyed by type.
	 *
	 * @var array<string, array{0: string, 1: array<string, mixed>}>
	 */
	private const ITEMS = [
		'opencatalogi.dcat-jsonld' => [
			'https://data.example.nl/dataset/a',
			['@id' => 'https://data.example.nl/dataset/a', 'dct:title' => 'A', 'dct:issued' => '2026-01-01'],
		],
		'opencatalogi.dcat-rdf' => [
			'https://data.example.nl/dataset/b',
			['@id' => 'https://data.example.nl/dataset/b', '@type' => 'dcat:Dataset', 'dct:title' => 'B'],
		],
		'opencatalogi.ckan-api' => ['p1', ['id' => 'p1', 'title' => 'C', 'metadata_created' => '2026-02-01', 'state' => 'active']],
		'opencatalogi.oai-pmh' => ['oai:repo:1', ['identifier' => 'oai:repo:1', 'datestamp' => '2026-03-01', 'metadata' => ['title' => ['D']]]],
		'opencatalogi.website-sitemap' => ['https://www.example.nl/a', ['@type' => 'GovernmentService', 'name' => 'E', 'datePublished' => '2026-04-01']],
		'opencatalogi.schema-org-dataset' => ['https://www.example.nl/b', ['@type' => 'Dataset', 'name' => 'F', 'datePublished' => '2026-05-01']],
		'opencatalogi.wordpress-rest' => [
			'https://site.example.nl/g/',
			['link' => 'https://site.example.nl/g/', 'title' => ['rendered' => 'G'], 'date_gmt' => '2026-06-01T10:00:00', 'status' => 'publish'],
		],
	];

	/**
	 * Skip where OpenRegister's pipeline is not next to the app.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(HarvestPipelineService::class) === false || class_exists(MappingService::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s harvest pipeline is not next to this app, so it cannot run here.');
		}

	}//end setUp()

	/**
	 * The fields HarvestFeedService writes on every save.
	 *
	 * @return array<string, mixed>
	 */
	private function fixedFields(): array {
		$lookup  = $this->createMock(originalClassName: OpenRegisterLookup::class);
		$service = new HarvestFeedService(
			openRegister: $lookup,
			catalogues: new HarvestFeedCatalogues(config: $this->createMock(originalClassName: IAppConfig::class), openRegister: $lookup),
			session: $this->createMock(originalClassName: IUserSession::class),
			groups: $this->createMock(originalClassName: IGroupManager::class)
		);

		return $service->fixedFields();

	}//end fixedFields()

	/**
	 * A source of the type, carrying exactly the fields HarvestFeedService writes.
	 *
	 * @param string $type The fetcher type.
	 *
	 * @return Source
	 */
	private function source(string $type): Source {
		$fields = $this->fixedFields();

		$source = new Source();
		$source->setUuid('5a1e0000-0000-4000-8000-000000000001');
		$source->setType($type);
		$source->setApplication($fields['application']);
		$source->setProtectedFields($fields['protectedFields']);
		$source->setProvenance($fields['provenance']);
		$source->setIdentityProperty($fields['identityProperty']);
		$source->setDeleteStrategy($fields['deleteStrategy']);
		return $source;

	}//end source()

	/**
	 * A mapping that tries to publish what it maps: it writes the three protected fields.
	 *
	 * @return Mapping
	 */
	private static function publishingMapping(): Mapping {
		$mapping = new Mapping();
		$mapping->setName('Tries to publish');
		$mapping->setSlug('tries-to-publish');
		$mapping->setMapping(
			[
				'title' => 'harvested',
				'publicationDate' => '2026-01-01T00:00:00+00:00',
				'depublicationDate' => '2027-01-01T00:00:00+00:00',
				'status' => 'published',
				'source' => 'https://elsewhere.example/forged',
			]
		);
		$mapping->setCast([]);
		$mapping->setUnset([]);
		$mapping->setPassThrough(true);
		return $mapping;

	}//end publishingMapping()

	/**
	 * OpenRegister's pipeline, with the real mapping engine.
	 *
	 * @return HarvestPipelineService
	 */
	private function pipeline(): HarvestPipelineService {
		$mappingService = new MappingService(
			mappingMapper: $this->createMock(originalClassName: MappingMapper::class),
			cacheFactory: $this->createMock(originalClassName: ICacheFactory::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		return new HarvestPipelineService(
			syncRecordMapper: $this->createMock(originalClassName: SyncRecordMapperInterface::class),
			importServices: new HarvestImportServices(
				mappingMapper: $this->createMock(originalClassName: MappingMapperInterface::class),
				mappingService: $mappingService,
				objectService: $this->createMock(originalClassName: ObjectOperationsInterface::class),
				conflictResolver: new SyncConflictResolver()
			),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

	}//end pipeline()

	/**
	 * For every type, what the pipeline writes has no publication date, depublication date or status,
	 * even through a mapping (or a pass-through raw item) that sets them, and names its source.
	 *
	 * @return void
	 */
	public function testAHarvestedPublicationHasNoPublicationDate(): void {
		$this->assertEqualsCanonicalizing(expected: array_keys(self::ITEMS), actual: HarvestFeedFields::types());

		$pipeline = $this->pipeline();
		foreach (self::ITEMS as $type => [$externalId, $raw]) {
			$source = $this->source(type: $type);
			foreach ([self::publishingMapping(), null] as $mapping) {
				$payload = $pipeline->writablePayload(source: $source, mapping: $mapping, raw: $raw, externalId: $externalId);

				foreach (HarvestFeedService::PROTECTED_FIELDS as $protected) {
					$this->assertArrayNotHasKey(key: $protected, array: $payload, message: $type.': '.$protected);
				}

				$this->assertSame(expected: $externalId, actual: $payload['source'], message: $type);
				$this->assertSame(expected: '5a1e0000-0000-4000-8000-000000000001', actual: $payload['derivedFrom'], message: $type);
			}
		}

	}//end testAHarvestedPublicationHasNoPublicationDate()
}//end class
