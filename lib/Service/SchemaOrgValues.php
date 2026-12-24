<?php

/**
 * OpenCatalogi schema.org value helpers.
 *
 * Pure value normalisers used by {@see SchemaOrgService}: keyword lists,
 * catalog ID lists and ISO-8601 dates. No state, no collaborators.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

namespace OCA\OpenCatalogi\Service;

/**
 * Pure value normalisers for the schema.org JSON-LD nodes.
 *
 * @spec openspec/specs/structured-data-discoverability/spec.md
 */
final class SchemaOrgValues {

	/**
	 * Reduce a publication's tags to a list of non-empty strings.
	 *
	 * @param array<int|string, mixed> $keywords The publication's tags.
	 *
	 * @return list<string> The keywords.
	 *
	 * @spec openspec/specs/structured-data-discoverability/spec.md
	 */
	public static function keywordStrings(array $keywords): array {
		$strings = [];
		foreach ($keywords as $keyword) {
			if (is_scalar($keyword) === true && (string)$keyword !== '') {
				$strings[] = (string)$keyword;
			}
		}

		return $strings;
	}//end keywordStrings()

	/**
	 * Normalise a catalog register/schema list (array or JSON string) to integer IDs.
	 *
	 * @param array<mixed>|string|null $raw The catalog field value.
	 *
	 * @return array<int, int> The integer ID list.
	 *
	 * @spec exclude ID-list normalisation plumbing.
	 */
	public static function normaliseIdList(array|string|null $raw): array {
		if (is_string($raw) === true) {
			$raw = json_decode($raw, true);
		}

		if (is_array($raw) === false) {
			return [];
		}

		return array_map('intval', array_values(array_filter($raw, 'is_numeric')));
	}//end normaliseIdList()

	/**
	 * Format a date value as an ISO-8601 string.
	 *
	 * @param string $value The raw date value.
	 *
	 * @return string The ISO-8601 date, or the original value when unparseable.
	 *
	 * @spec exclude Date-format plumbing.
	 */
	public static function isoDate(string $value): string {
		$timestamp = strtotime($value);
		if ($timestamp === false) {
			return $value;
		}

		return gmdate('c', $timestamp);
	}//end isoDate()
}//end class
