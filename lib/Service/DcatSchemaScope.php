<?php

/**
 * OpenCatalogi DCAT schema scope.
 *
 * What the schemas of a catalog bring to its DCAT document: each schema's
 * x-dcat mapping and HVD block, read from OpenRegister, and the catalog's
 * register and schema lists as ids.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use Closure;
use Psr\Log\LoggerInterface;

/**
 * Resolves the schema mappings and HVD blocks of a catalog's schemas.
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
 */
final class DcatSchemaScope {

	/**
	 * Constructor.
	 *
	 * @param Closure $schemaMapper Gives OpenRegister's SchemaMapper when it is first needed.
	 * @param DcatMappingService $mappingService Reads a schema's x-dcat mapping and HVD block.
	 * @param LoggerInterface $logger The logger.
	 */
	public function __construct(
		private readonly Closure $schemaMapper,
		private readonly DcatMappingService $mappingService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Resolve per-schema DCAT mappings (or null for opted-out schemas).
	 *
	 * @param array<int, int> $schemaIds The catalog's configured schema IDs.
	 *
	 * @return array<int, array<string, string>|null> Map schemaId => mapping|null.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	public function resolveSchemaMappings(array $schemaIds): array {
		$mappings = [];
		$schemaMapper = ($this->schemaMapper)();
		foreach ($schemaIds as $schemaId) {
			try {
				$schema = $schemaMapper->find((int)$schemaId);
				$schemaData = $schema->jsonSerialize();
				$mappings[(int)$schemaId] = $this->mappingService->resolveMapping($schemaData);
			} catch (\Throwable $e) {
				$this->logger->debug('[DcatService] Could not resolve schema mapping', ['schema' => $schemaId, 'error' => $e->getMessage()]);
				$mappings[(int)$schemaId] = DcatMappingService::DEFAULT_MAPPING;
			}
		}

		return $mappings;
	}//end resolveSchemaMappings()

	/**
	 * Resolve the optional `x-dcat.hvd` block for each schema.
	 *
	 * @param array<int, int> $schemaIds The catalog's schema IDs.
	 *
	 * @return array<int, array<string, mixed>|null> Schema ID → HVD config (or null).
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	public function resolveSchemaHvds(array $schemaIds): array {
		$hvds = [];
		$schemaMapper = ($this->schemaMapper)();
		foreach ($schemaIds as $schemaId) {
			try {
				$schema = $schemaMapper->find((int)$schemaId);
				$schemaData = $schema->jsonSerialize();
				$hvds[(int)$schemaId] = $this->mappingService->resolveHvd($schemaData);
			} catch (\Throwable $e) {
				$hvds[(int)$schemaId] = null;
			}
		}

		return $hvds;
	}//end resolveSchemaHvds()

	/**
	 * Normalise a catalog register/schema list (array or JSON string) to integer IDs.
	 *
	 * @param array<mixed>|string|null $raw The catalog field value.
	 *
	 * @return array<int, int> The integer ID list.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) JsonList::fromField() is a pure static function.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	public function idList(array|string|null $raw): array {
		$ids = [];
		foreach (JsonList::fromField(raw: $raw) as $value) {
			if (is_numeric($value) === true) {
				$ids[] = (int)$value;
			}
		}

		return $ids;
	}//end idList()

	/**
	 * The value when it is a string, otherwise null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	public function stringOrNull(mixed $value): ?string {
		if (is_string($value) === true) {
			return $value;
		}

		return null;
	}//end stringOrNull()
}//end class
