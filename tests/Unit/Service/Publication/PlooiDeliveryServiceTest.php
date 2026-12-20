<?php

/**
 * Tests for the PLOOI delivery of a publication that turned public.
 *
 * The fields written back onto the publication are validated against the real
 * `publication` fragment in lib/Settings/publication_register.json, so a value
 * the schema refuses fails here and not only on a live instance.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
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

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\DryRunRecorder;
use OCA\OpenCatalogi\Service\Publication\IndexUnreachableException;
use OCA\OpenCatalogi\Service\Publication\NationalIndexService;
use OCA\OpenCatalogi\Service\Publication\PlooiDeliveryService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\PlooiDeliveryService
 * @uses \OCA\OpenCatalogi\Service\Publication\UnlistedPublications
 */
class PlooiDeliveryServiceTest extends TestCase {

	private MockObject&SettingsService $settings;

	private MockObject&ObjectService $objects;

	private MockObject&NationalIndexService $index;

	/** @var array<string, mixed>|null */
	private ?array $saved = null;

	/** The options of the last save. */
	private mixed $savedOptions = null;

	private ObjectEntity $publication;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = $this->createMock(SettingsService::class);
		$this->objects = $this->getMockBuilder(ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['find', 'saveObject', 'searchObjectsPaginated'])
			->getMock();
		$this->index = $this->getMockBuilder(NationalIndexService::class)
			->disableOriginalConstructor()
			->onlyMethods(['deliverToPlooi', 'withdraw'])
			->getMock();
		$this->settings->method('getObjectService')->willReturn($this->objects);
		$this->settings->method('getSettings')->willReturn(
			['configuration' => ['catalog_register' => '7', 'catalog_schema' => '3']]
		);

		// The files a publication carries under `@self.files`, as the delivery reads them.
		$publication = new class extends ObjectEntity {
			/** @var list<array<string, string>> */
			public array $publicFiles = [];

			public function jsonSerialize(): array {
				$data = parent::jsonSerialize();
				if ($this->publicFiles !== []) {
					$data['@self']['files'] = $this->publicFiles;
				}

				return $data;
			}
		};
		$publication->setUuid('pub-1');
		$publication->setRegister('7');
		$publication->setSchema('12');
		$publication->setObject(['title' => 'Besluit', 'summary' => 'Kort', 'publicationDate' => '2026-09-01T00:00:00+00:00']);
		$this->publication = $publication;
		$this->objects->method('find')->willReturn($publication);
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object, mixed $options = null) use ($publication): ObjectEntity {
				$this->saved = $object;
				$this->savedOptions = $options;
				return $publication;
			}
		);
	}

	private function catalogs(array $catalogs): void {
		$this->objects->method('searchObjectsPaginated')->willReturnCallback(
			function (array $query, bool $_rbac = true, bool $_multitenancy = true) use ($catalogs): array {
				$this->assertTrue($query['plooiDelivery']);
				// Which catalogues deliver to PLOOI is configuration, read as the system.
				$this->assertSame([false, false], [$_rbac, $_multitenancy]);
				return ['results' => $catalogs, 'total' => count($catalogs)];
			}
		);
	}

	private function service(): PlooiDeliveryService {
		return new PlooiDeliveryService(
			settingsService: $this->settings,
			indexService: $this->index,
			logger: $this->createMock(LoggerInterface::class)
		);
	}

	/**
	 * Validate the written PLOOI fields against the real publication fragment.
	 *
	 * @param array<string, mixed> $fields The fields.
	 */
	private function assertTheSchemaAccepts(array $fields): void {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../../lib/Settings/publication_register.json'), true);
		$properties = $register['components']['schemas']['publication']['properties'];
		$schema = ['type' => 'object', 'properties' => []];
		foreach (array_keys($fields) as $key) {
			$this->assertArrayHasKey($key, $properties, 'The publication schema declares no "' . $key . '".');
			$schema['properties'][$key] = $properties[$key];
		}

		$result = (new Validator())->validate(json_decode((string)json_encode($fields)), (string)json_encode($schema));
		$this->assertTrue($result->isValid(), 'The publication schema refuses the PLOOI fields.');
	}

	/** REQ-WND-003: a publication is delivered and its identifier stored. */
	public function testAPublicationIsDeliveredAndTheIdentifierStored(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['12'], 'plooiDelivery' => true]]);
		$this->index->expects($this->once())->method('deliverToPlooi')
			->with($this->callback(fn (array $document): bool => $document['identifier'] === 'pub-1' && $document['title'] === 'Besluit' && $document['publicationDate'] === '2026-09-01T00:00:00+00:00'))
			->willReturn(['answer' => '{"id":"plooi-42"}', 'identifier' => 'plooi-42']);

		$result = $this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame('delivered', $result['plooiStatus']);
		$this->assertSame('plooi-42', $this->saved['plooiIdentifier']);
		$this->assertSame('Besluit', $this->saved['title']);
		$this->assertTheSchemaAccepts(array_intersect_key($this->saved, array_flip(PlooiDeliveryService::FIELDS)));
	}

	/** REQ-WND-003: PLOOI refuses; the publication records the failure with the reason. */
	public function testARefusalIsStoredAsFailedWithTheReason(): void {
		$this->catalogs([['registers' => [7], 'schemas' => [12], 'plooiDelivery' => true]]);
		$this->index->method('deliverToPlooi')->willThrowException(new IndexUnreachableException('The channel "plooi" answered HTTP 422.'));

		$result = $this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame('failed', $result['plooiStatus']);
		$this->assertStringContainsString('422', $this->saved['plooiReason']);
		$this->assertTheSchemaAccepts(array_intersect_key($this->saved, array_flip(PlooiDeliveryService::FIELDS)));
	}

	/** Publication-lifecycle-on-or REQ-PLC-006: an unlisted publication is not delivered, and the reason `unlisted` is recorded. */
	public function testAnUnlistedPublicationIsNotDelivered(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['12'], 'plooiDelivery' => true]]);
		$entity = $this->objects->find(id: 'pub-1');
		$entity->setObject(['title' => 'Besluit', 'publicationDate' => '2026-09-01T00:00:00+00:00', 'unlisted' => true]);
		$this->index->expects($this->never())->method('deliverToPlooi');

		$result = $this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame('failed', $result['plooiStatus']);
		$this->assertSame('unlisted', $result['plooiReason']);
		$this->assertSame('unlisted', $this->saved['plooiReason']);
		$this->assertTrue($this->saved['unlisted']);
		$this->assertTheSchemaAccepts(array_intersect_key($this->saved, array_flip(PlooiDeliveryService::FIELDS)));
	}

	/** A publication in no catalogue with PLOOI delivery on is left alone. */
	/**
	 * Without OpenRegister nothing is read, delivered or stored.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	public function testWithoutOpenRegisterNothingIsDelivered(): void {
		$settings = $this->createMock(originalClassName: SettingsService::class);
		$settings->method('getObjectService')->willReturn(value: null);
		$settings->method('getSettings')->willReturn(
			value: ['configuration' => ['catalog_register' => '7', 'catalog_schema' => '3']]
		);
		$this->index->expects($this->never())->method('deliverToPlooi');
		$service = new PlooiDeliveryService(
			settingsService: $settings,
			indexService: $this->index,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		$this->assertNull(actual: $service->deliver(uuid: 'pub-1', register: '7', schema: '12'));
	}

	/**
	 * The stored publication carries the PLOOI fields and never its `@self` metadata.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	public function testTheStoredPublicationCarriesNoSelfMetadata(): void {
		$this->catalogs(catalogs: [['id' => 'c1', 'plooiDelivery' => true, 'registers' => ['7'], 'schemas' => ['12']]]);
		$this->index->method('deliverToPlooi')->willReturn(value: ['identifier' => 'plooi-9']);

		$this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertIsArray(actual: $this->saved);
		$this->assertArrayNotHasKey(key: '@self', array: $this->saved);
		$this->assertSame(expected: 'plooi-9', actual: $this->saved['plooiIdentifier']);
		$this->assertSame(expected: 'Besluit', actual: $this->saved['title']);
	}

	/**
	 * The PLOOI fields are stored on the publication that was delivered, in its register and schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function testTheFieldsAreStoredOnTheDeliveredPublication(): void {
		$this->catalogs(catalogs: [['id' => 'c1', 'plooiDelivery' => true, 'registers' => ['7'], 'schemas' => ['12']]]);
		$this->index->method('deliverToPlooi')->willReturn(value: ['identifier' => 'plooi-9']);

		$this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame(expected: 'pub-1', actual: $this->savedOptions->uuid);
		$this->assertSame(expected: ['7', '12'], actual: [$this->savedOptions->target->register, $this->savedOptions->target->schema]);
	}

	/**
	 * In staging the document is held as a dry run: PLOOI is not called and nothing is stored.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function testInStagingTheDocumentIsHeldAndNothingIsStored(): void {
		$this->catalogs(catalogs: [['id' => 'c1', 'plooiDelivery' => true, 'registers' => ['7'], 'schemas' => ['12']]]);
		$this->index->expects(self::never())->method('deliverToPlooi');
		$dryRuns = $this->createMock(DryRunRecorder::class);
		$dryRuns->method('hold')->willReturn(['dryRun' => true, 'channel' => 'plooi']);
		$service = new PlooiDeliveryService(
			settingsService: $this->settings,
			indexService: $this->index,
			logger: $this->createMock(LoggerInterface::class),
			dryRuns: $dryRuns
		);

		$this->assertSame(expected: ['dryRun' => true, 'channel' => 'plooi'], actual: $service->deliver(uuid: 'pub-1', register: '7', schema: '12'));
		$this->assertNull(actual: $this->saved);
	}

	public function testAPublicationOutsideAPlooiCatalogueIsNotDelivered(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['99'], 'plooiDelivery' => true]]);
		$this->index->expects($this->never())->method('deliverToPlooi');

		$this->assertNull($this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12'));
		$this->assertNull($this->saved);
	}

	/** The catalogue flag exists in the real catalog fragment and is off by default. */
	public function testTheCatalogueFlagIsOffByDefault(): void {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../../lib/Settings/publication_register.json'), true);
		$flag = $register['components']['schemas']['catalog']['properties']['plooiDelivery'] ?? null;
		$this->assertSame('boolean', $flag['type'] ?? null);
		$this->assertFalse($flag['default'] ?? null);
	}
	/**
	 * A delivered publication with the given public files, as PLOOI last received the given links.
	 *
	 * @param list<string> $files     The download links public now.
	 * @param list<string> $delivered The links PLOOI received last time.
	 *
	 * @return void
	 */
	private function delivered(array $files, array $delivered): void {
		$this->publication->setObject(
			[
				'title' => 'Besluit',
				'publicationDate' => '2026-09-01T00:00:00+00:00',
				'plooiStatus' => 'delivered',
				'plooiIdentifier' => 'plooi-42',
				'plooiDocuments' => $delivered,
			]
		);
		$this->publication->publicFiles = array_map(static fn (string $url): array => ['title' => basename($url), 'downloadUrl' => $url], $files);
	}

	/** REQ-WNO-001: a document no longer public is withdrawn with the next delivery. */
	public function testADocumentNoLongerPublicIsWithdrawn(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['12'], 'plooiDelivery' => true]]);
		$this->delivered(files: ['https://example.test/besluit.pdf'], delivered: ['https://example.test/besluit.pdf', 'https://example.test/bijlage.pdf']);
		$sent = null;
		$this->index->expects($this->once())->method('deliverToPlooi')->willReturnCallback(
			function (array $document) use (&$sent): array {
				$sent = $document;
				return ['answer' => '{"id":"plooi-42"}', 'identifier' => 'plooi-42'];
			}
		);
		$this->index->expects($this->never())->method('withdraw');

		$result = $this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame(['https://example.test/bijlage.pdf'], $sent['withdrawnDocuments']);
		$this->assertSame([['title' => 'besluit.pdf', 'url' => 'https://example.test/besluit.pdf']], $sent['documents']);
		$this->assertSame('delivered', $result['plooiStatus']);
		$this->assertSame(['https://example.test/besluit.pdf'], $this->saved['plooiDocuments']);
		$this->assertTheSchemaAccepts(array_intersect_key($this->saved, array_flip(PlooiDeliveryService::FIELDS)));
	}

	/** REQ-WNO-001: a delivery that withdraws nothing carries no withdrawal. */
	public function testAnUnchangedDocumentSetWithdrawsNothing(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['12'], 'plooiDelivery' => true]]);
		$this->delivered(files: ['https://example.test/besluit.pdf'], delivered: ['https://example.test/besluit.pdf']);
		$this->index->expects($this->once())->method('deliverToPlooi')
			->with($this->callback(fn (array $document): bool => array_key_exists('withdrawnDocuments', $document) === false))
			->willReturn(['answer' => '{}', 'identifier' => 'plooi-42']);

		$this->service()->deliver(uuid: 'pub-1', register: '7', schema: '12');
	}

	/** REQ-WNO-001: a publication that stops being public is withdrawn as a whole. */
	public function testAWithdrawalWithdrawsTheWholeRecord(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['12'], 'plooiDelivery' => true]]);
		$this->delivered(files: [], delivered: ['https://example.test/besluit.pdf']);
		$this->index->expects($this->never())->method('deliverToPlooi');
		$this->index->expects($this->once())->method('withdraw')
			->with(NationalIndexService::CHANNEL_PLOOI, 'plooi-42', $this->isType('string'))
			->willReturn(['channel' => 'plooi']);

		$result = $this->service()->withdraw(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame('withdrawn', $result['plooiStatus']);
		$this->assertSame([], $this->saved['plooiDocuments']);
		$this->assertSame('', $this->saved['plooiReason']);
		$this->assertTheSchemaAccepts(array_intersect_key($this->saved, array_flip(PlooiDeliveryService::FIELDS)));
	}

	/** REQ-WNO-001: a refused withdrawal is stored as failed, with the reason. */
	public function testARefusedWithdrawalIsStoredAsFailed(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['12'], 'plooiDelivery' => true]]);
		$this->delivered(files: [], delivered: []);
		$this->index->method('withdraw')->willThrowException(new IndexUnreachableException('The channel "plooi" answered HTTP 503.'));

		$result = $this->service()->withdraw(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame('failed', $result['plooiStatus']);
		$this->assertStringContainsString('503', $this->saved['plooiReason']);
	}

	/** REQ-WNO-001: a publication PLOOI gave no identifier is withdrawn under its own uuid. */
	public function testAWithdrawalWithoutAPlooiIdentifierUsesTheUuid(): void {
		$this->catalogs([['registers' => ['7'], 'schemas' => ['12'], 'plooiDelivery' => true]]);
		$this->delivered(files: [], delivered: []);
		$this->publication->setObject(array_merge($this->publication->getObject(), ['plooiIdentifier' => '']));
		$this->index->expects($this->once())->method('withdraw')
			->with(NationalIndexService::CHANNEL_PLOOI, 'pub-1', 'The publication is no longer public.')
			->willReturn(['channel' => 'plooi']);

		$result = $this->service()->withdraw(uuid: 'pub-1', register: '7', schema: '12');

		$this->assertSame('withdrawn', $result['plooiStatus']);
	}
}
