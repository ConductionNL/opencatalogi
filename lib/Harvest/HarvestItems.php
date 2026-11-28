<?php

/**
 * The items and item errors one harvest run collects.
 *
 * A paged fetcher adds each item under its external id, or reports it as
 * skipped, and finally turns what it collected into OpenRegister's batch.
 *
 * @category Harvest
 * @package  OCA\OpenCatalogi\Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-one-fetcher-per-protocol-req-hpp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use OCA\OpenRegister\Service\Sync\HarvestBatch;

/**
 * Collects items by external id and item errors, then builds the batch.
 *
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
 */
final class HarvestItems {

	/**
	 * The items by external id.
	 *
	 * @var array<string, array<mixed>>
	 */
	private array $items = [];

	/**
	 * The item errors, in the order they were met.
	 *
	 * @var list<array{externalId: string|null, message: string}>
	 */
	private array $errors = [];

	/**
	 * The checkpoint the next run starts from, if this run hands one back.
	 *
	 * @var string|null
	 */
	public ?string $checkpoint = null;

	/**
	 * Add an item under its external id.
	 *
	 * @param string       $externalId The id.
	 * @param array<mixed> $item       The raw payload.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function add(string $externalId, array $item): void {
		$this->items[$externalId] = $item;
	}//end add()

	/**
	 * Add an item keyed by one of its own fields, or report it skipped when that field is empty.
	 *
	 * @param mixed  $item    The raw payload.
	 * @param string $key     The field holding the external id.
	 * @param string $missing The message when it has none.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function addKeyed(mixed $item, string $key, string $missing): void {
		$externalId = null;
		if (is_array($item) === true) {
			$externalId = ($item[$key] ?? null);
		}

		if (is_string($externalId) === false || $externalId === '' || is_array($item) === false) {
			$this->skip(externalId: null, message: $missing);
			return;
		}

		$this->add(externalId: $externalId, item: $item);
	}//end addKeyed()

	/**
	 * Report an item, or a page when there is no id, as not taken.
	 *
	 * @param string|null $externalId The id, if known.
	 * @param string      $message    Why.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function skip(?string $externalId, string $message): void {
		$this->errors[] = ['externalId' => $externalId, 'message' => $message];
	}//end skip()

	/**
	 * What was collected, as OpenRegister's batch.
	 *
	 * @param bool $complete Whether the whole source was read.
	 *
	 * @return HarvestBatch The batch.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function batch(bool $complete): HarvestBatch {
		return new HarvestBatch(items: $this->items, complete: $complete, checkpoint: $this->checkpoint, errors: $this->errors);
	}//end batch()
}//end class
