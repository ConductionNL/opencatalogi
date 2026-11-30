<?php

/**
 * OpenCatalogi publication dates under either property name.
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

/**
 * A publication's publication and depublication date, read under the English
 * name (`publicationDate`, `depublicationDate`) or else the Dutch one
 * (`publicatiedatum`, `depublicatiedatum`).
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
 */
final class PublicationDates {
	/**
	 * The names of the publication date, the English one first.
	 */
	public const PUBLICATION = ['publicationDate', 'publicatiedatum'];

	/**
	 * The names of the depublication date, the English one first.
	 */
	public const DEPUBLICATION = ['depublicationDate', 'depublicatiedatum'];

	/**
	 * The publication date of a record, or null when it has none.
	 *
	 * @param array<string, mixed> $data The record.
	 *
	 * @return mixed The stored value.
	 *
	 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
	 */
	public static function publication(array $data): mixed {
		return self::read(data: $data, names: self::PUBLICATION);
	}//end publication()

	/**
	 * The depublication date of a record, or null when it has none.
	 *
	 * @param array<string, mixed> $data The record.
	 *
	 * @return mixed The stored value.
	 *
	 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
	 */
	public static function depublication(array $data): mixed {
		return self::read(data: $data, names: self::DEPUBLICATION);
	}//end depublication()

	/**
	 * The first non-empty value under the names.
	 *
	 * @param array<string, mixed> $data  The record.
	 * @param array<int, string>   $names The names, in order.
	 *
	 * @return mixed The value, or null.
	 */
	private static function read(array $data, array $names): mixed {
		foreach ($names as $name) {
			$value = ($data[$name] ?? null);
			if ($value !== null && $value !== '') {
				return $value;
			}
		}

		return null;
	}//end read()
}//end class
