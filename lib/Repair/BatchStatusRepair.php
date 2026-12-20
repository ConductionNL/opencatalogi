<?php

/**
 * BatchStatusRepair
 *
 * Maps the stored `status` of every Woo batch onto the states the declared
 * `wooBatch` lifecycle knows (woo-review-surface REQ-WRV-002). A value the
 * lifecycle does not know, or none, becomes `in_progress`, the initial state,
 * so the batch goes through review again instead of standing in a state no
 * transition leaves.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenCatalogi\Contract\TransparencyWorkflowServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Puts every Woo batch in a state of the declared lifecycle.
 *
 * Idempotent: a batch already in a known state is not written, so a second
 * run writes nothing. Without OpenRegister or the configured batch schema
 * there is nothing to map and the step says so.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.1
 */
class BatchStatusRepair implements IRepairStep {

	/**
	 * The states the declared `wooBatch` lifecycle knows.
	 *
	 * @var array<int, string>
	 */
	public const STATUSES = ['in_progress', 'ready_for_review', 'approved', 'published'];

	/**
	 * The most batches read in one run.
	 *
	 * @var int
	 */
	private const LIMIT = 10000;

	/**
	 * Constructor.
	 *
	 * @param TransparencyWorkflowServiceInterface $woo    Resolves OpenRegister and the batch schema.
	 * @param LoggerInterface $logger For a batch that could not be written.
	 */
	public function __construct(
		private readonly TransparencyWorkflowServiceInterface $woo,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step's name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.1
	 */
	public function getName(): string {
		return 'Map stored Woo batch statuses onto the batch lifecycle';
	}//end getName()

	/**
	 * Map every batch with an unknown status to `in_progress`.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	public function run(IOutput $output): void {
		$objectService = $this->woo->getObjectService();
		$register      = $this->woo->getRegister();
		$schema        = $this->woo->getBatchSchema();
		if ($objectService === null || $register === null || $schema === null) {
			$output->info('Woo batch statuses: OpenRegister or the batch schema is not configured, nothing to map.');
			return;
		}

		$target = new ObjectFindTarget(register: $register, schema: $schema);
		$mapped = $this->mapBatches(objectService: $objectService, target: $target);

		$output->info(sprintf('Woo batch statuses: %d batch(es) set to in_progress.', $mapped));
	}//end run()

	/**
	 * Save every unmapped batch with its mapped status.
	 *
	 * @param object           $objectService OpenRegister's object service.
	 * @param ObjectFindTarget $target        The batch register and schema.
	 *
	 * @return int How many batches were saved.
	 */
	private function mapBatches(object $objectService, ObjectFindTarget $target): int {
		$mapped = 0;
		foreach ($this->unmappedBatches(objectService: $objectService, target: $target) as $batch) {
			try {
				$options = new ObjectSaveOptions(target: $target, uuid: (string)($batch['id'] ?? ''));
				$objectService->saveObject(object: $batch, options: $options, _rbac: false, _multitenancy: false);
				$mapped++;
			} catch (Throwable $e) {
				$this->logger->warning('[BatchStatusRepair] Could not map the status of batch ' . (string)($batch['id'] ?? '') . ': ' . $e->getMessage());
			}
		}

		return $mapped;
	}//end mapBatches()

	/**
	 * The batches whose stored status is not a lifecycle status, each set to `in_progress`.
	 *
	 * @param object           $objectService OpenRegister's ObjectService.
	 * @param ObjectFindTarget $target        The register and the batch schema.
	 *
	 * @return array<int, array<string, mixed>> The batches to save.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function unmappedBatches(object $objectService, ObjectFindTarget $target): array {
		$unmapped = [];
		foreach ($this->batches(objectService: $objectService, target: $target) as $batch) {
			if (in_array((string)($batch['status'] ?? ''), self::STATUSES, true) === false) {
				$batch['status'] = 'in_progress';
				$unmapped[]      = $batch;
			}
		}

		return $unmapped;
	}//end unmappedBatches()

	/**
	 * Every batch in the register, as plain arrays with their id.
	 *
	 * @param object           $objectService OpenRegister's ObjectService.
	 * @param ObjectFindTarget $target        The register and the batch schema.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function batches(object $objectService, ObjectFindTarget $target): array {
		$batches = [];
		foreach ($this->readAll(objectService: $objectService, target: $target) as $candidate) {
			$batches[] = $this->withId(candidate: $candidate);
		}

		return array_values(array_filter($batches, 'is_array'));
	}//end batches()

	/**
	 * Read the batches off OpenRegister, or none when the read fails.
	 *
	 * @param object           $objectService OpenRegister's ObjectService.
	 * @param ObjectFindTarget $target        The register and the batch schema.
	 *
	 * @return iterable<mixed>
	 */
	private function readAll(object $objectService, ObjectFindTarget $target): iterable {
		try {
			return $objectService->setRegister($target->register)->setSchema($target->schema)->findAll(
				config: ['limit' => self::LIMIT],
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->warning('[BatchStatusRepair] Could not read the batches: ' . $e->getMessage());
			return [];
		}

	}//end readAll()

	/**
	 * A found batch as an array with its id, or null when it is no array.
	 *
	 * @param mixed $candidate An ObjectEntity or an array.
	 *
	 * @return array<string, mixed>|null
	 */
	private function withId(mixed $candidate): ?array {
		if (is_object($candidate) === true && method_exists($candidate, 'jsonSerialize') === true) {
			$candidate = $candidate->jsonSerialize();
		}

		if (is_array($candidate) === false) {
			return null;
		}

		$candidate['id'] = (string)($candidate['id'] ?? ($candidate['@self']['id'] ?? ''));
		return $candidate;

	}//end withId()
}//end class
