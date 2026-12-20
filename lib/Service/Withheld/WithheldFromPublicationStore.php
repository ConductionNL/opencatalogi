<?php

/**
 * The OpenRegister reads behind the public `withheld` list.
 *
 * Three reads, all on the server's behalf because the rows they read are
 * admin-only: the `withheldDocument` rows dossiq recorded for a publication
 * (REQ-WDW-002), the assessments of the `wooBatch` a publication was made from
 * (REQ-PDP-004), and the catalogues that hold a publication's register and
 * schema. Only `WithheldFromPublication` calls these, and it returns a fixed subset of
 * keys; nothing read here reaches a response as it is.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Withheld
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-the-public-read-of-a-woo-decision-names-what-was-withheld-and-why-req-wdw-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Withheld;

use OCA\OpenCatalogi\Service\JsonList;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenCatalogi\Service\WooService;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCP\IAppConfig;
use RuntimeException;
use Throwable;

/**
 * Reads the stored withheld entries, a publication's batch assessments and the catalogues holding it.
 *
 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-the-public-read-of-a-woo-decision-names-what-was-withheld-and-why-req-wdw-003
 */
class WithheldFromPublicationStore {
	use ReadsObjectProperties;

	/**
	 * Rows read per OpenRegister search.
	 */
	private const SEARCH_LIMIT = 1000;

	/**
	 * Pages of the batch register scanned before the scan refuses (20 000 batches).
	 */
	private const MAX_BATCH_PAGES = 20;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config Holds the register and schema ids.
	 * @param OpenRegisterLookup $openRegister Whether OpenRegister is installed, and its ObjectService.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly OpenRegisterLookup $openRegister,
	) {
	}//end __construct()

	/**
	 * The `withheldDocument` rows of one publication.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws RuntimeException When OpenRegister or the configuration is not there.
	 *
	 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-the-public-read-of-a-woo-decision-names-what-was-withheld-and-why-req-wdw-003
	 */
	public function storedEntries(string $publicationId): array {
		$register = $this->configured(key: 'publication_register');
		$schema = $this->configured(key: 'withheld_document_schema');

		return array_values(
			array_filter(
				$this->search(target: new ObjectFindTarget(register: $register, schema: $schema), filters: ['publication' => $publicationId]),
				static fn (array $row): bool => (string)($row['publication'] ?? '') === $publicationId
			)
		);
	}//end storedEntries()

	/**
	 * The assessments of the batch a publication was made from, in the batch's document order.
	 *
	 * An empty list when no batch names the publication or the Woo register is not configured:
	 * a publication from dossiq has no batch. An assessment that cannot be read, or a batch
	 * register too large to scan, is an error: the list is then left out, never shortened.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws RuntimeException When OpenRegister is not there, an assessment cannot be read, or the batch register is too large to scan.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-catalogue-may-show-that-documents-were-withheld-and-why-req-pdp-004
	 */
	public function batchAssessments(string $publicationId): array {
		$register = $this->optional(key: WooService::CONFIG_BATCH_REGISTER);
		$schema = $this->optional(key: WooService::CONFIG_BATCH_SCHEMA);
		if ($register === '' || $schema === '') {
			return [];
		}

		$batch = $this->findBatch(target: new ObjectFindTarget(register: $register, schema: $schema), publicationId: $publicationId);
		if ($batch === null) {
			return [];
		}

		return $this->assessmentsOf(batch: $batch);
	}//end batchAssessments()

	/**
	 * The assessment of every document a batch lists, in the batch's order.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws RuntimeException When an assessment cannot be read.
	 */
	private function assessmentsOf(array $batch): array {
		$assessments = [];
		foreach (array_values((array)($batch['documents'] ?? [])) as $ref) {
			$assessments[] = $this->assessment(id: (string)$ref);
		}

		return $assessments;
	}//end assessmentsOf()

	/**
	 * The batch a publication was made from, scanning the batch register page by page.
	 *
	 * Not finding the batch in a register that was read to its end means there is none. A register
	 * larger than the scan cap is not read to its end, so the answer is unknown and the scan
	 * refuses rather than report a missing batch. The pages are ordered by creation, oldest
	 * first, so a batch created while the scan runs lands after the pages already read and
	 * cannot shift a batch past the scan.
	 *
	 * @param ObjectFindTarget $target        The batch register and schema.
	 * @param string           $publicationId The publication.
	 *
	 * @return array<string, mixed>|null The batch, or null when none names the publication.
	 *
	 * @throws RuntimeException When OpenRegister is not there, or the register is larger than the scan cap.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function findBatch(ObjectFindTarget $target, string $publicationId): ?array {
		for ($page = 1; $page <= self::MAX_BATCH_PAGES; $page++) {
			$filters = ['_page' => $page, '_order' => ['@self.created' => 'asc', '_uuid' => 'asc']];
			$batches = $this->search(target: $target, filters: $filters);
			$batch = $this->batchIn(batches: $batches, publicationId: $publicationId);
			if ($batch !== null) {
				return $batch;
			}

			if (count($batches) < self::SEARCH_LIMIT) {
				return null;
			}
		}

		throw new RuntimeException('The batch register is larger than the scan cap, so the batch of a publication cannot be told.');
	}//end findBatch()

	/**
	 * The first batch of a page that names the publication, or null.
	 *
	 * @param list<array<string, mixed>> $batches One page of batches.
	 * @param string $publicationId The publication.
	 *
	 * @return array<string, mixed>|null
	 */
	private function batchIn(array $batches, string $publicationId): ?array {
		foreach ($batches as $batch) {
			if ((string)($batch['wooPublication']['publication'] ?? '') === $publicationId) {
				return $batch;
			}
		}

		return null;
	}//end batchIn()

	/**
	 * The catalogues whose registers and schemas hold the given register and schema.
	 *
	 * @param string $register The publication's register.
	 * @param string $schema The publication's schema.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws RuntimeException When OpenRegister or the catalogue configuration is not there.
	 *
	 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-the-public-read-of-a-woo-decision-names-what-was-withheld-and-why-req-wdw-003
	 */
	public function catalogsHolding(string $register, string $schema): array {
		$catalogs = $this->search(
			target: new ObjectFindTarget(register: $this->configured(key: 'catalog_register'), schema: $this->configured(key: 'catalog_schema')),
			filters: []
		);

		return array_values(
			array_filter(
				$catalogs,
				fn (array $catalog): bool => in_array($register, $this->ids(raw: $catalog['registers'] ?? []), true) === true
					&& in_array($schema, $this->ids(raw: $catalog['schemas'] ?? []), true) === true
			)
		);
	}//end catalogsHolding()

	/**
	 * Search one register and schema on the server's behalf.
	 *
	 * @param ObjectFindTarget     $target  The register and schema.
	 * @param array<string, mixed> $filters Property filters.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws RuntimeException When OpenRegister is not there.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function search(ObjectFindTarget $target, array $filters): array {
		$result = $this->objects()->searchObjectsPaginated(
			query: array_merge(['@self' => ['register' => $target->register, 'schema' => $target->schema], '_limit' => self::SEARCH_LIMIT], $filters),
			_rbac: false,
			_multitenancy: false
		);

		return array_map(fn (mixed $row): array => $this->asRecord(object: $row), array_values((array)($result['results'] ?? [])));
	}//end search()

	/**
	 * One assessment by id. An assessment that cannot be read is an error, not an empty one:
	 * an empty one reads as "not withheld", and the list must then be left out, never shortened.
	 *
	 * @param string $id The object id.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When the assessment cannot be read.
	 */
	private function assessment(string $id): array {
		try {
			$assessment = $this->asRecord(object: $this->objects()->find(id: $id, _rbac: false, _multitenancy: false));
		} catch (Throwable $e) {
			throw new RuntimeException('An assessment of the batch could not be read: ' . $e->getMessage(), 0, $e);
		}

		if ($assessment === []) {
			throw new RuntimeException('An assessment of the batch could not be read.');
		}

		return $assessment;
	}//end assessment()

	/**
	 * OpenRegister's ObjectService, or a refusal naming why it is not there.
	 *
	 * @return object
	 *
	 * @throws RuntimeException When OpenRegister is not available.
	 */
	private function objects(): object {
		if ($this->openRegister->isInstalled() === false) {
			throw new RuntimeException('OpenRegister is not available, so the withheld documents cannot be read.');
		}

		$objects = $this->openRegister->objectService();
		if (is_object($objects) === false) {
			throw new RuntimeException('OpenRegister is not available, so the withheld documents cannot be read.');
		}

		return $objects;
	}//end objects()

	/**
	 * A configured id, or a refusal naming the key.
	 *
	 * @param string $key The app config key.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When the key is empty.
	 */
	private function configured(string $key): string {
		$value = $this->optional(key: $key);
		if ($value === '') {
			throw new RuntimeException('Register configuration is not set for ' . $key . '.');
		}

		return $value;
	}//end configured()

	/**
	 * A configured id, or an empty string.
	 *
	 * @param string $key The app config key.
	 *
	 * @return string
	 */
	private function optional(string $key): string {
		return trim($this->config->getValueString('opencatalogi', $key, ''));
	}//end optional()

	/**
	 * A list of ids from a catalogue field, as strings.
	 *
	 * @param mixed $raw The field: a list, or a JSON string of one.
	 *
	 * @return list<string>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) JsonList::fromField() is a pure static function.
	 */
	private function ids(mixed $raw): array {
		return array_values(array_map(static fn (mixed $id): string => (string)$id, JsonList::fromField(raw: $raw)));
	}//end ids()
}//end class
