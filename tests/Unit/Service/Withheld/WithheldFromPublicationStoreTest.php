<?php

/**
 * The OpenRegister reads behind the public withheld list.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-the-public-read-of-a-woo-decision-names-what-was-withheld-and-why-req-wdw-003
 */

declare(strict_types=1);

namespace Unit\Service\Withheld;

require_once __DIR__ . '/../WithheldOnThePublicReadTest.php';

use OCA\OpenCatalogi\Service\Withheld\WithheldFromPublicationStore;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Unit\Service\PublicReadObjectService;

/**
 * One publication's rows, its batch's assessments in order, and the catalogues holding it.
 *
 * @covers \OCA\OpenCatalogi\Service\Withheld\WithheldFromPublicationStore
 * @uses \OCA\OpenCatalogi\Service\JsonList
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 */
class WithheldFromPublicationStoreTest extends TestCase {

	private PublicReadObjectService $objects;

	protected function setUp(): void {
		$this->objects = new PublicReadObjectService();
	}//end setUp()

	/**
	 * @param array<string, string> $config The app config.
	 * @param bool $installed Whether OpenRegister is installed.
	 */
	private function store(array $config = ['publication_register' => 'r', 'withheld_document_schema' => 'w', 'catalog_register' => 'r', 'catalog_schema' => 'c', 'woo_register' => 'wr', 'woo_batch_schema' => 'b'], bool $installed = true): WithheldFromPublicationStore {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => ($config[$key] ?? $default));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->objects);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn($installed);

		return new WithheldFromPublicationStore(config: $appConfig, openRegister: new \OCA\OpenCatalogi\Service\OpenRegisterLookup($container, $appManager));
	}//end store()

	public function testStoredEntriesAreThisPublicationsOnly(): void {
		$this->objects->rows['w'] = [['id' => '1', 'publication' => 'pub-1'], ['id' => '2', 'publication' => 'pub-2']];

		$this->assertSame(['1'], array_column($this->store()->storedEntries(publicationId: 'pub-1'), 'id'));
	}//end testStoredEntriesAreThisPublicationsOnly()

	public function testBatchAssessmentsKeepTheBatchOrder(): void {
		$this->objects->rows['b'] = [['id' => 'b-1', 'documents' => ['a-2', 'a-1'], 'wooPublication' => ['publication' => 'pub-1']]];
		$this->objects->objects = ['a-1' => ['id' => 'a-1'], 'a-2' => ['id' => 'a-2']];

		$this->assertSame(['a-2', 'a-1'], array_column($this->store()->batchAssessments(publicationId: 'pub-1'), 'id'));
		$this->assertSame([], $this->store()->batchAssessments(publicationId: 'pub-2'));
	}//end testBatchAssessmentsKeepTheBatchOrder()

	public function testAnAssessmentThatCannotBeReadMakesTheBatchReadFailRatherThanShortenTheList(): void {
		$this->objects->rows['b'] = [['id' => 'b-1', 'documents' => ['a-2', 'gone', 'a-1'], 'wooPublication' => ['publication' => 'pub-1']]];
		$this->objects->objects = ['a-1' => ['id' => 'a-1'], 'a-2' => ['id' => 'a-2']];

		$this->expectException(RuntimeException::class);
		$this->store()->batchAssessments(publicationId: 'pub-1');
	}//end testAnAssessmentThatCannotBeReadMakesTheBatchReadFailRatherThanShortenTheList()

	public function testAnAssessmentReadAsNoRecordMakesTheBatchReadFailRatherThanReadAsNotWithheld(): void {
		$objects = new class {
			/**
			 * One batch listing one document.
			 *
			 * @return array<string, mixed>
			 */
			public function searchObjectsPaginated(mixed ...$args): array {
				return ['results' => [['id' => 'b-1', 'documents' => ['a-1'], 'wooPublication' => ['publication' => 'pub-1']]]];
			}

			/**
			 * An answer that is no record.
			 *
			 * @return object
			 */
			public function find(mixed ...$args): object {
				return new \stdClass();
			}
		};
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => (['woo_register' => 'wr', 'woo_batch_schema' => 'b'][$key] ?? $default));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($objects);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn(true);
		$store = new WithheldFromPublicationStore(config: $appConfig, openRegister: new \OCA\OpenCatalogi\Service\OpenRegisterLookup($container, $appManager));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('An assessment of the batch could not be read.');
		$store->batchAssessments(publicationId: 'pub-1');
	}//end testAnAssessmentReadAsNoRecordMakesTheBatchReadFailRatherThanReadAsNotWithheld()

	public function testTheBatchOfAPublicationIsFoundBeyondTheFirstThousandBatches(): void {
		$rows = [];
		for ($index = 1; $index <= 1500; $index++) {
			$rows[] = ['id' => 'b-' . $index, 'documents' => [], 'wooPublication' => ['publication' => 'other-' . $index]];
		}

		$rows[] = ['id' => 'b-mine', 'documents' => ['a-1'], 'wooPublication' => ['publication' => 'pub-1']];
		$this->objects->rows['b'] = $rows;
		$this->objects->objects = ['a-1' => ['id' => 'a-1']];

		$this->assertSame(['a-1'], array_column($this->store()->batchAssessments(publicationId: 'pub-1'), 'id'));
	}//end testTheBatchOfAPublicationIsFoundBeyondTheFirstThousandBatches()

	public function testABatchRegisterBeyondTheScanCapRefusesRatherThanReportNoBatch(): void {
		$rows = [];
		for ($index = 1; $index <= 20001; $index++) {
			$rows[] = ['id' => 'b-' . $index, 'documents' => [], 'wooPublication' => ['publication' => 'other']];
		}

		$this->objects->rows['b'] = $rows;

		$this->expectException(RuntimeException::class);
		$this->store()->batchAssessments(publicationId: 'pub-1');
	}//end testABatchRegisterBeyondTheScanCapRefusesRatherThanReportNoBatch()

	public function testTheBatchScanIsOrderedSoPagesCannotShift(): void {
		$this->objects->rows['b'] = [['id' => 'b-1', 'documents' => [], 'wooPublication' => ['publication' => 'pub-1']]];

		$this->store()->batchAssessments(publicationId: 'pub-1');

		$this->assertSame(['@self.created' => 'asc', '_uuid' => 'asc'], $this->objects->queries[0]['_order'] ?? null);
	}//end testTheBatchScanIsOrderedSoPagesCannotShift()

	public function testWithoutAWooRegisterThereIsNoBatch(): void {
		$this->assertSame([], $this->store(config: ['publication_register' => 'r'])->batchAssessments(publicationId: 'pub-1'));
	}//end testWithoutAWooRegisterThereIsNoBatch()

	public function testTheCataloguesHoldingARegisterAndSchemaAreFound(): void {
		$this->objects->rows['c'] = [
			['id' => 'c-1', 'registers' => [1], 'schemas' => [5]],
			['id' => 'c-2', 'registers' => '["1"]', 'schemas' => '["6"]'],
			['id' => 'c-3', 'registers' => null, 'schemas' => [5]],
		];

		$this->assertSame(['c-1'], array_column($this->store()->catalogsHolding(register: '1', schema: '5'), 'id'));
		$this->assertSame(['c-2'], array_column($this->store()->catalogsHolding(register: '1', schema: '6'), 'id'));
	}//end testTheCataloguesHoldingARegisterAndSchemaAreFound()

	public function testAMissingOpenRegisterOrConfigurationIsSaid(): void {
		try {
			$this->store(installed: false)->storedEntries(publicationId: 'pub-1');
			$this->fail('no refusal');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('OpenRegister is not available', $e->getMessage());
		}

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('withheld_document_schema');
		$this->store(config: ['publication_register' => 'r'])->storedEntries(publicationId: 'pub-1');
	}//end testAMissingOpenRegisterOrConfigurationIsSaid()


	/**
	 * OpenRegister installed but without an object service is refused the same way as OpenRegister absent.
	 *
	 * @return void
	 */
	public function testAnInstalledOpenRegisterWithoutAnObjectServiceIsRefused(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'withheld_document_schema' ? 'w' : 'r')
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn(null);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn(true);
		$store = new WithheldFromPublicationStore(
			config: $appConfig,
			openRegister: new \OCA\OpenCatalogi\Service\OpenRegisterLookup($container, $appManager)
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister is not available, so the withheld documents cannot be read.');
		$store->storedEntries(publicationId: 'pub-1');
	}//end testAnInstalledOpenRegisterWithoutAnObjectServiceIsRefused()
}//end class
