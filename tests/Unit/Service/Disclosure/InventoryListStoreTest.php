<?php

/**
 * The inventarislijst is stored as the next version only when its rows changed.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\BatchObjectStore;
use OCA\OpenCatalogi\Service\Disclosure\BatchRecords;
use OCA\OpenCatalogi\Service\Disclosure\InventoryListStore;
use OCA\OpenCatalogi\Service\RegisterBindings;
use OCP\Defaults;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(InventoryListStore::class)]
#[UsesClass(BatchRecords::class)]
final class InventoryListStoreTest extends TestCase {

	private function names(?object $defaults, bool $throws=false): string {
		$bindings = $this->createMock(RegisterBindings::class);
		if ($throws === true) {
			$bindings->method('service')->willThrowException(new RuntimeException('gone'));
		} else {
			$bindings->method('service')->with(Defaults::class)->willReturn($defaults);
		}

		$objects = new BatchObjectStore(bindings: $bindings, logger: $this->createMock(LoggerInterface::class));

		return (new InventoryListStore(bindings: $bindings, store: $objects, records: new BatchRecords()))->instanceName();
	}//end names()

	public function testTheInstanceNameIsTheThemingName(): void {
		$defaults = $this->createMock(Defaults::class);
		$defaults->method('getName')->willReturn('Gemeente Test');

		self::assertSame('Gemeente Test', $this->names(defaults: $defaults));
	}//end testTheInstanceNameIsTheThemingName()

	public function testWithoutThemingDefaultsTheNameIsEmpty(): void {
		self::assertSame('', $this->names(defaults: null, throws: true));
		self::assertSame('', $this->names(defaults: new \stdClass()));
	}//end testWithoutThemingDefaultsTheNameIsEmpty()

	/**
	 * A store over a batch with the given stored list, read through a fake object service.
	 *
	 * @param array<string, mixed> $batch The batch as stored.
	 * @param object               $fake  The fake object service that records saves.
	 *
	 * @return InventoryListStore
	 */
	private function storeOver(array $batch, object $fake): InventoryListStore {
		$fake->batch = $batch;
		$bindings    = $this->createMock(RegisterBindings::class);
		$bindings->method('service')->willReturn($fake);
		$bindings->method('configuredId')->willReturn('configured');
		$objects = new BatchObjectStore(bindings: $bindings, logger: $this->createMock(LoggerInterface::class));

		return new InventoryListStore(bindings: $bindings, store: $objects, records: new BatchRecords());
	}//end storeOver()

	/**
	 * A fake OpenRegister object service that answers the batch and counts saves.
	 *
	 * @return object
	 */
	private function fakeObjectService(): object {
		return new class {
			/** @var array<string, mixed> */
			public array $batch = [];

			/** @var int */
			public int $saves = 0;

			/**
			 * The batch.
			 *
			 * @param string $id The id.
			 *
			 * @return array The batch.
			 */
			public function find(string $id): array {
				return $this->batch;
			}

			/**
			 * Count a save.
			 *
			 * @return null Nothing.
			 */
			public function saveObject(): null {
				$this->saves++;
				return null;
			}
		};
	}//end fakeObjectService()

	public function testRowsEqualToTheStoredListWriteNothing(): void {
		$fake   = $this->fakeObjectService();
		$stored = ['version' => 3, 'rows' => [['a']], 'generatedAt' => 't1'];

		$result = $this->storeOver(batch: ['inventoryList' => $stored], fake: $fake)->save(batchId: 'b', payload: ['rows' => [['a']], 'generatedAt' => 't2']);

		self::assertSame($stored, $result);
		self::assertSame(0, $fake->saves);
	}//end testRowsEqualToTheStoredListWriteNothing()
}//end class
