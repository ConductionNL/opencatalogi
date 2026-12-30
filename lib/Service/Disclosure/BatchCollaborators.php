<?php

/**
 * The collaborators of the disclosure batch workflow, wired together.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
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
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\RegisterBindings;
use Psr\Log\LoggerInterface;

/**
 * Builds the record shaper, object store, inventory store and workflow leaves
 * of a disclosure batch, so the store and the inventory share one set of records.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
final class BatchCollaborators {

	/**
	 * Constructor.
	 *
	 * @param RegisterBindings $bindings The configured register ids and the OpenRegister services.
	 * @param LoggerInterface  $logger   Logger.
	 */
	public function __construct(
		private readonly RegisterBindings $bindings,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The record shaper, object store, inventory store and workflow leaves of the batch workflow.
	 *
	 * @return array{0: BatchRecords, 1: BatchObjectStore, 2: InventoryListStore, 3: BatchWorkflowLeaves}
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function build(): array {
		$records = new BatchRecords();
		$store   = new BatchObjectStore(bindings: $this->bindings, logger: $this->logger);

		return [
			$records,
			$store,
			new InventoryListStore(bindings: $this->bindings, store: $store, records: $records),
			new BatchWorkflowLeaves(bindings: $this->bindings, logger: $this->logger),
		];
	}//end build()
}//end class
