<?php

/**
 * Reads and saves the objects of a disclosure batch in OpenRegister.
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
 */

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenCatalogi\Service\RegisterBindings;
use OCA\OpenCatalogi\Service\WooService;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The OpenRegister side of a disclosure batch: the object service, the
 * configured register and schemas, and reading and saving the batch and its
 * assessments.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
 */
final class BatchObjectStore {
	use ReadsObjectProperties;

	/**
	 * Cached OpenRegister ObjectService instance.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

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
	 * The day the Woo request of a case was received, empty when no request is stored for it.
	 *
	 * @param string $caseReference The Woo request's case reference.
	 *
	 * @return string The date (Y-m-d), or an empty string.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#scenario-publication-includes-woo-specific-metadata
	 */
	public function receivedDateOf(string $caseReference): string {
		try {
			$requests = $this->bindings->service(WooRequestStore::class);
			$request = $requests->byReference(reference: $caseReference);
		} catch (\Throwable $e) {
			$this->logger->info('[WooService] No stored Woo request for the received date: ' . $e->getMessage());
			return '';
		}

		return substr((string)($request['receivedAt'] ?? ''), 0, 10);
	}//end receivedDateOf()

	/**
	 * Resolve the OpenRegister ObjectService from the container.
	 *
	 * @return object|null The ObjectService, or null when OpenRegister is unavailable.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR ObjectService.
	 */
	public function objectService(): ?object {
		if ($this->objectService === null) {
			try {
				$this->objectService = $this->bindings->service('OCA\OpenRegister\Service\ObjectService');
			} catch (\Throwable $e) {
				$this->logger->warning('[WooService] OpenRegister ObjectService unavailable: ' . $e->getMessage());
				return null;
			}
		}

		return $this->objectService;
	}//end objectService()

	/**
	 * The object service, register and batch schema a batch is published with.
	 *
	 * @param string $unavailable The message of the exception thrown when one of them is unavailable
	 *
	 * @return array{0: object, 1: string, 2: string} Object service, register, batch schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	public function batchStore(string $unavailable = 'OpenRegister WOO register/schema unavailable'): array {
		$objectService = $this->objectService();
		$register = $this->bindings->configuredId(WooService::CONFIG_BATCH_REGISTER);
		$batchSchema = $this->bindings->configuredId(WooService::CONFIG_BATCH_SCHEMA);
		if ($objectService === null || $register === null || $batchSchema === null) {
			throw new RuntimeException($unavailable);
		}

		return [$objectService, $register, $batchSchema];
	}//end batchStore()

	/**
	 * The object service, register and the batch and assessment schemas a batch is stored with.
	 *
	 * @return array{0: object, 1: string, 2: string, 3: string} Object service, register, batch schema, assessment schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable or unconfigured.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function batchAndAssessmentStore(): array {
		$objectService = $this->objectService();
		$register = $this->bindings->configuredId(WooService::CONFIG_BATCH_REGISTER);
		$batchSchema = $this->bindings->configuredId(WooService::CONFIG_BATCH_SCHEMA);
		$assessmentSchema = $this->bindings->configuredId(WooService::CONFIG_ASSESSMENT_SCHEMA);
		if ($objectService === null || $register === null || $batchSchema === null || $assessmentSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable or unconfigured');
		}

		return [$objectService, $register, $batchSchema, $assessmentSchema];
	}//end batchAndAssessmentStore()

	/**
	 * The object service, register and assessment schema an assessment is stored with.
	 *
	 * @return array{0: object, 1: string, 2: string} Object service, register, assessment schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function assessmentStore(): array {
		$objectService = $this->objectService();
		$register = $this->bindings->configuredId(WooService::CONFIG_BATCH_REGISTER);
		$assessmentSchema = $this->bindings->configuredId(WooService::CONFIG_ASSESSMENT_SCHEMA);
		if ($objectService === null || $register === null || $assessmentSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable');
		}

		return [$objectService, $register, $assessmentSchema];
	}//end assessmentStore()

	/**
	 * Persist an object through the consumed OpenRegister ObjectService.
	 *
	 * RBAC/audit are owned by OpenRegister; the immutable audit trail captures the
	 * decision/assessment log on every save (ADR-022).
	 *
	 * @param object $objectService The OR ObjectService.
	 * @param string $register The register id/uuid.
	 * @param string $schema The schema id/uuid.
	 * @param array<string, mixed> $data The object payload.
	 *
	 * @return mixed The saved ObjectEntity (normalise at the call site).
	 *
	 * @spec exclude pure framework plumbing — delegates to OR saveObject.
	 */
	public function save(object $objectService, string $register, string $schema, array $data): mixed {
		return $objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $register, schema: $schema),
				uuid: (string)($data['id'] ?? ($data['uuid'] ?? ''))
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end save()

	/**
	 * Read one batch from the object service.
	 *
	 * @param object $objectService The OpenRegister object service.
	 * @param string $batchId       The batch id.
	 *
	 * @return array<string, mixed> The batch.
	 *
	 * @throws RuntimeException When the batch cannot be read.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 */
	public function findBatch(object $objectService, string $batchId): array {
		try {
			return $this->plainArray(object: $objectService->find($batchId));
		} catch (\Throwable $e) {
			throw new RuntimeException('Batch not found: ' . $batchId);
		}
	}//end findBatch()

	/**
	 * Load the document-assessment objects referenced by a batch.
	 *
	 * @param array<string, mixed> $batch The batch object.
	 *
	 * @return array<int, array<string, mixed>> The assessment objects.
	 *
	 * @spec exclude internal helper — object hydration via the consumed OR ObjectService.
	 */
	public function loadAssessments(array $batch): array {
		$objectService = $this->objectService();
		$refs = ($batch['documents'] ?? []);
		if ($objectService === null || is_array($refs) === false) {
			return [];
		}

		$loaded = array_map(fn ($ref) => $this->loadAssessment(objectService: $objectService, ref: $ref), $refs);

		return array_values(array_filter($loaded, static fn ($one) => $one !== null));
	}//end loadAssessments()

	/**
	 * One assessment as a plain array, or null when it cannot be loaded.
	 *
	 * @param object $objectService The OR ObjectService.
	 * @param mixed  $ref           The assessment reference.
	 *
	 * @return array<string, mixed>|null The assessment.
	 *
	 * @spec exclude internal helper — object hydration via the consumed OR ObjectService.
	 */
	private function loadAssessment(object $objectService, mixed $ref): ?array {
		try {
			return $this->plainArray(object: $objectService->find((string)$ref));
		} catch (\Throwable $e) {
			$this->logger->info('[WooService] assessment ' . $ref . ' not loadable: ' . $e->getMessage());
			return null;
		}
	}//end loadAssessment()

	/**
	 * An assessment of this batch, so a path cannot reach another batch's document.
	 *
	 * @param object                                     $objectService The OR ObjectService.
	 * @param array{batch: string, assessment: string} $ids           The batch uuid and the assessment uuid.
	 *
	 * @return array<string, mixed> The assessment.
	 *
	 * @throws RuntimeException When either is missing, or the assessment is not the batch's.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function batchAssessment(object $objectService, array $ids): array {
		['batch' => $batchId, 'assessment' => $assessmentId] = $ids;
		try {
			$batch = $this->plainArray(object: $objectService->find($batchId));
			$data = $this->plainArray(object: $objectService->find($assessmentId));
		} catch (\Throwable $e) {
			throw new RuntimeException('Assessment not found: ' . $assessmentId);
		}

		if (in_array($assessmentId, array_map('strval', (array)($batch['documents'] ?? [])), true) === false) {
			throw new RuntimeException('Assessment not found: ' . $assessmentId);
		}

		return $data;
	}//end batchAssessment()
}//end class
