<?php

/**
 * Reads the fields of a publication row for the changes feed.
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;

/**
 * Reads a publication row's last change, its id, and turns an object into an array.
 *
 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
 */
final class ChangeRows {

	/**
	 * A row's last change, or null when it has none.
	 *
	 * @param array<string, mixed> $row The publication.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
	 */
	public function updatedAt(array $row): ?DateTimeImmutable {
		return (new UtcMoments())->parse(value: ($row['@self']['updated'] ?? null));
	}//end updatedAt()

	/**
	 * A row's id: its uuid, else its id.
	 *
	 * @param array<string, mixed> $row The object.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
	 */
	public function rowId(array $row): string {
		return (string)($row['@self']['uuid'] ?? $row['id'] ?? '');
	}//end rowId()

	/**
	 * An object as an array.
	 *
	 * @param mixed $item An array or an entity with jsonSerialize().
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
	 */
	public function toArray(mixed $item): array {
		if (is_array($item) === true) {
			return $item;
		}

		if (is_object($item) === true && method_exists($item, 'jsonSerialize') === true) {
			return (array)$item->jsonSerialize();
		}

		return [];
	}//end toArray()
}//end class
