<?php

/**
 * Reads ids out of the result of a register configuration import.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec exclude internal helper split out of SettingsService (reads an import result).
 */

namespace OCA\OpenCatalogi\Service;

/**
 * Turns the schemas and registers an OpenRegister import returns, entities or arrays, into ids.
 */
final class ImportedEntities {

	/**
	 * Map schema slugs to ids from an import result, in the entity or the array shape.
	 *
	 * An entity counts only with both slug and id; an array row needs a slug and
	 * falls back from id to uuid.
	 *
	 * @param iterable $schemas The imported schemas.
	 *
	 * @return array<string, mixed> Schema id by slug.
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	public function schemaIds(iterable $schemas): array {
		$schemaMap = [];
		foreach ($schemas as $schema) {
			$data = $this->schemaData(schema: $schema);
			if ($data !== null) {
				$schemaMap[$data['slug']] = ($data['id'] ?? $data['uuid'] ?? null);
			}
		}

		return $schemaMap;
	}//end schemaIds()

	/**
	 * An imported schema as an array when it can be mapped: it has a slug, and an entity also has an id.
	 *
	 * @param mixed $schema The imported schema.
	 *
	 * @return array|null Null when the schema cannot be mapped.
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	private function schemaData($schema): ?array {
		$data = $this->entityData(entity: $schema);
		if ($data === null || isset($data['slug']) === false) {
			return null;
		}

		if (is_object($schema) === true && isset($data['id']) === false) {
			return null;
		}

		return $data;
	}//end schemaData()

	/**
	 * The id of the `publication` register in an import result, or null.
	 *
	 * @param iterable $registers The imported registers.
	 *
	 * @return mixed
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	public function publicationRegisterId(iterable $registers) {
		foreach ($registers as $register) {
			$data = $this->entityData(entity: $register);
			if (isset($data['slug']) === true && $data['slug'] === 'publication') {
				return ($data['id'] ?? $data['uuid'] ?? null);
			}
		}

		return null;
	}//end publicationRegisterId()

	/**
	 * An imported register or schema as an array: entities through jsonSerialize(), arrays as they are.
	 *
	 * @param mixed $entity The imported row.
	 *
	 * @return array|null Null when the row has neither shape.
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	private function entityData($entity): ?array {
		if (is_object($entity) === true) {
			if (method_exists($entity, 'jsonSerialize') === false) {
				return null;
			}

			$entity = $entity->jsonSerialize();
		}

		if (is_array($entity) === false) {
			return null;
		}

		return $entity;
	}//end entityData()
}//end class
