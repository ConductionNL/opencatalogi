<?php

/**
 * OpenCatalogi empty value pruner.
 *
 * Removes null and empty-string values, recursively, from an API answer to slim
 * its payload; 0, false and "0" are kept because they mean something.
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
 * @spec exclude Response-shaping plumbing; recursively prunes empty values to slim the payload, no domain behavior.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\EmptyValuePrunerInterface;

/**
 * Prunes the empty values of an API answer.
 *
 * @spec exclude Response-shaping plumbing; recursively prunes empty values to slim the payload, no domain behavior.
 */
class EmptyValuePruner implements EmptyValuePrunerInterface {

	/**
	 * Recursively strips empty values (null, empty string, empty array) from an array.
	 *
	 * Used to reduce API response payload by omitting properties that have no value.
	 * Values of 0, false, and "0" are preserved as they are meaningful, and so is
	 * an empty `@self.files`: a publication without files answers `files: []`.
	 *
	 * @param array $data The data array to strip empty values from.
	 *
	 * @return array The data with empty values removed.
	 *
	 * @spec exclude Response-shaping plumbing extracted from PublicationsController; recursively
	 *       prunes empty values to slim the payload, no domain behavior.
	 */
	public function stripEmptyValues(array $data): array {
		$result = [];
		foreach ($data as $key => $value) {
			$pruned = $this->prunedValue(key: $key, value: $value);
			if ($pruned !== null) {
				$result[$key] = $pruned;
			}
		}

		return $result;
	}//end stripEmptyValues()

	/**
	 * One value, pruned; null when it is empty (null, empty string, or an array that prunes to nothing).
	 *
	 * @param int|string $key   The value's key.
	 * @param mixed      $value The value.
	 *
	 * @return mixed The pruned value, or null to leave it out.
	 *
	 * @spec exclude Response-shaping plumbing extracted from PublicationsController; no domain behavior.
	 */
	private function prunedValue(int|string $key, mixed $value): mixed {
		if (is_array($value) === true) {
			$stripped = $this->prunedEntry(key: $key, value: $value);
			if ($stripped === []) {
				return null;
			}

			return $stripped;
		}

		if ($value === '') {
			return null;
		}

		return $value;
	}//end prunedValue()

	/**
	 * One array entry, pruned; a publication's `@self.files` stays a list, `[]` without files (opt-in-files-extend).
	 *
	 * @param int|string              $key   The entry's key.
	 * @param array<array-key, mixed> $value The entry.
	 *
	 * @return array<array-key, mixed> The pruned entry.
	 *
	 * @spec exclude Response-shaping plumbing extracted from PublicationsController; no domain behavior.
	 */
	private function prunedEntry(int|string $key, array $value): array {
		$stripped = $this->prunedArray(value: $value);
		if ($key === '@self' && ($value['files'] ?? null) === []) {
			$stripped['files'] = [];
		}

		return $stripped;
	}//end prunedEntry()

	/**
	 * One array value with its empty values stripped; the caller drops it when nothing is left.
	 *
	 * Handles both sequential (list) and associative arrays, recursing into nested arrays.
	 *
	 * @param array $value The array value to process.
	 *
	 * @return array The stripped value.
	 */
	private function prunedArray(array $value): array {
		if (array_is_list($value) === false) {
			return $this->stripEmptyValues(data: $value);
		}

		$stripped = [];
		foreach ($value as $item) {
			if (is_array($item) === true) {
				$item = $this->stripEmptyValues(data: $item);
			}

			$stripped[] = $item;
		}

		return $stripped;

	}//end prunedArray()
}//end class
