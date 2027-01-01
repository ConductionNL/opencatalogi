<?php

/**
 * Stores a generated inventarislijst on its WOO batch.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Service
 * @package   OCA\OpenCatalogi\Service\Disclosure
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://github.com/ConductionNL/opencatalogi
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\RegisterBindings;
use OCP\Defaults;
use RuntimeException;

/**
 * Writes the inventarislijst onto a batch and names the instance it is issued by.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */
final class InventoryListStore {

	/**
	 * Constructor.
	 *
	 * @param RegisterBindings $bindings The container lookups.
	 * @param BatchObjectStore $store    Reads and saves the batch objects.
	 * @param BatchRecords     $records  Builds the batch records.
	 */
	public function __construct(
		private readonly RegisterBindings $bindings,
		private readonly BatchObjectStore $store,
		private readonly BatchRecords $records,
	) {
	}//end __construct()

	/**
	 * The instance's theming name; empty when the theming defaults are unavailable.
	 *
	 * @return string The bestuursorgaan name
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	public function instanceName(): string {
		try {
			$defaults = $this->bindings->service(Defaults::class);
		} catch (\Throwable $e) {
			return '';
		}

		if (($defaults instanceof Defaults) === false) {
			return '';
		}

		return (string)$defaults->getName();
	}//end instanceName()

	/**
	 * Store a generated inventarislijst on its batch (`inventoryList`, JSON).
	 *
	 * Rows equal to the stored list keep its version and write nothing; changed rows
	 * are saved as the next version, and the batch's earlier state, with the earlier
	 * list, stays in OpenRegister's audit trail of the batch.
	 *
	 * @param string               $batchId The batch uuid.
	 * @param array<string, mixed> $payload The generated list: generatedAt, documentCount, rows.
	 *
	 * @return array<string, mixed> The stored list, with its version.
	 *
	 * @throws RuntimeException When OpenRegister or the batch is unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function save(string $batchId, array $payload): array {
		[$objectService, $register, $batchSchema] = $this->store->batchStore();
		$batch  = $this->store->findBatch(objectService: $objectService, batchId: $batchId);
		$stored = $this->records->storedInventory(batch: $batch);
		if ($stored !== null && ($stored['rows'] ?? null) === $payload['rows']) {
			return $stored;
		}

		$list = ['version' => $this->records->nextInventoryVersion(stored: $stored)] + $payload;
		$batch['inventoryList'] = (string)json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$batch['updatedAt']     = (string)$payload['generatedAt'];
		unset($batch['documentSummary']);

		$this->store->save(objectService: $objectService, register: $register, schema: $batchSchema, data: $batch);

		return $list;
	}//end save()
}//end class
