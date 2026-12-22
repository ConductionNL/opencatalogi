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
 * A publication's publication and depublication date, read and written under
 * the English name (`publicationDate`, `depublicationDate`) or the Dutch one
 * (`publicatiedatum`, `depublicatiedatum`).
 *
 * A read takes the English value, else the Dutch one. A write sets every name
 * the record carries, so a stale value under the other name cannot win a
 * later read. A date the record does not carry yet follows the naming of its
 * other date: Dutch for a record that only uses Dutch names, else English.
 *
 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-the-server-reads-and-writes-the-publication-dates-under-either-name-psa-006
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
	 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-the-server-reads-and-writes-the-publication-dates-under-either-name-psa-006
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
	 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-the-server-reads-and-writes-the-publication-dates-under-either-name-psa-006
	 */
	public static function depublication(array $data): mixed {
		return self::read(data: $data, names: self::DEPUBLICATION);
	}//end depublication()

	/**
	 * The record with its publication date set.
	 *
	 * @param array<string, mixed> $data  The record.
	 * @param string|null          $value The date, or null to clear it.
	 *
	 * @return array<string, mixed> The record.
	 *
	 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-the-server-reads-and-writes-the-publication-dates-under-either-name-psa-006
	 */
	public static function withPublication(array $data, ?string $value): array {
		return self::write(data: $data, names: self::PUBLICATION, value: $value);
	}//end withPublication()

	/**
	 * The record with its depublication date set.
	 *
	 * @param array<string, mixed> $data  The record.
	 * @param string|null          $value The date, or null to clear it.
	 *
	 * @return array<string, mixed> The record.
	 *
	 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-the-server-reads-and-writes-the-publication-dates-under-either-name-psa-006
	 */
	public static function withDepublication(array $data, ?string $value): array {
		return self::write(data: $data, names: self::DEPUBLICATION, value: $value);
	}//end withDepublication()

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

	/**
	 * The record with the value under every name it carries, or under the name
	 * its naming calls for when it carries neither.
	 *
	 * @param array<string, mixed> $data  The record.
	 * @param array<int, string>   $names The names, English first.
	 * @param string|null          $value The value.
	 *
	 * @return array<string, mixed> The record.
	 */
	private static function write(array $data, array $names, ?string $value): array {
		$carried = array_values(array_filter($names, static fn (string $name): bool => array_key_exists($name, $data)));
		if ($carried === []) {
			$carried = [$names[0]];
			if (self::usesDutchNames(data: $data) === true) {
				$carried = [$names[1]];
			}
		}

		foreach ($carried as $name) {
			$data[$name] = $value;
		}

		return $data;
	}//end write()

	/**
	 * Whether the record carries a Dutch date name and no English one.
	 *
	 * @param array<string, mixed> $data The record.
	 *
	 * @return bool
	 */
	private static function usesDutchNames(array $data): bool {
		$dutch = array_key_exists(self::PUBLICATION[1], $data) || array_key_exists(self::DEPUBLICATION[1], $data);
		$english = array_key_exists(self::PUBLICATION[0], $data) || array_key_exists(self::DEPUBLICATION[0], $data);

		return $dutch === true && $english === false;
	}//end usesDutchNames()
}//end class
