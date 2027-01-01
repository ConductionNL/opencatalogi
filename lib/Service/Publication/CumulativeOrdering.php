<?php

/**
 * Orders and de-duplicates a dataset merged from the local catalogue and its federated peers.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/federation/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

/**
 * Re-sorts results that came from several sources, each with its own order,
 * by the caller's `_order` parameters: field by field, dates as dates, numbers
 * as numbers, a missing value first.
 *
 * Moved out of PublicationService, which keeps a one-line delegate; the
 * de-duplication by id followed (maintainability-back-to-4.82).
 *
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
 */
final class CumulativeOrdering {
	/**
	 * Apply ordering to the cumulated dataset from multiple sources
	 *
	 * This method handles ordering parameters in the format _order[field]=direction
	 * and applies them to the merged results from local and federated sources.
	 * Since each source may have different ordering, we need to re-sort the combined dataset.
	 *
	 * @param array $results The merged and deduplicated results to order
	 * @param array $queryParams The query parameters containing ordering instructions
	 *
	 * @return array The ordered results
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	public function order(array $results, array $queryParams): array {
		// Extract ordering parameters.
		$orderParams = ($queryParams['_order'] ?? $queryParams['order'] ?? []);

		if (empty($orderParams) === true || is_array($orderParams) === false) {
			return $results;
		}

		// Convert single field ordering to array format for consistency.
		if (isset($orderParams[0]) === false) {
			$orderParams = [$orderParams];
		}

		// Apply multiple field ordering (PHP's usort is stable for equal values).
		usort($results, $this->orderComparator(instructions: $this->orderInstructions(orderParams: $orderParams)));

		return $results;
	}//end order()

	/**
	 * The ordering parameters as a list of field and direction pairs.
	 *
	 * Handles both the associative format `['@self.created' => 'DESC']` and the
	 * indexed format `[0 => ['@self.created' => 'DESC']]`, whose entry orders by
	 * its first field only. A direction that is not a string orders ascending.
	 *
	 * @param array $orderParams The ordering parameters, already wrapped in a list.
	 *
	 * @return array<int, array{field: mixed, direction: string}> The pairs, in order of precedence.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function orderInstructions(array $orderParams): array {
		$instructions = [];
		foreach ($orderParams as $field => $direction) {
			if (is_numeric($field) === true && is_array($direction) === true) {
				$field     = array_key_first($direction);
				$direction = ($direction[$field] ?? 'ASC');
			}

			$sortDirection = 'ASC';
			if (is_string($direction) === true) {
				$sortDirection = strtoupper($direction);
			}

			$instructions[] = ['field' => $field, 'direction' => $sortDirection];
		}

		return $instructions;
	}//end orderInstructions()

	/**
	 * The usort comparator for these instructions: the first field that differs
	 * decides, reversed for `DESC`; equal on every field keeps them in place.
	 *
	 * @param array<int, array{field: mixed, direction: string}> $instructions The field and direction pairs.
	 *
	 * @return \Closure(array, array): int The comparator.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function orderComparator(array $instructions): \Closure {
		return function (array $a, array $b) use ($instructions): int {
			foreach ($instructions as $instruction) {
				$comparison = $this->compareValues(
					a: $this->extractFieldValue(result: $a, fieldPath: $instruction['field']),
					b: $this->extractFieldValue(result: $b, fieldPath: $instruction['field'])
				);
				if ($comparison !== 0) {
					return self::directed(comparison: $comparison, direction: $instruction['direction']);
				}
			}

			return 0;
		};
	}//end orderComparator()

	/**
	 * A comparison in the asked direction: reversed for `DESC`, as is otherwise.
	 *
	 * @param int    $comparison The ascending comparison.
	 * @param string $direction  `ASC` or `DESC`.
	 *
	 * @return int The comparison in that direction.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private static function directed(int $comparison, string $direction): int {
		if ($direction === 'DESC') {
			return -$comparison;
		}

		return $comparison;
	}//end directed()

	/**
	 * Extract field value from a result object using dot notation
	 *
	 * Supports nested field access like '@self.created' or 'data.title'
	 *
	 * @param array $result The result object to extract value from
	 * @param string $fieldPath The field path in dot notation
	 *
	 * @return mixed The extracted value or null if not found
	 */
	private function extractFieldValue(array $result, string $fieldPath) {
		$parts = explode('.', $fieldPath);
		$value = $result;

		foreach ($parts as $part) {
			if (is_array($value) === false || isset($value[$part]) === false) {
				return null;
			}

			$value = $value[$part];
		}

		return $value;
	}//end extractFieldValue()

	/**
	 * Compare two values for sorting
	 *
	 * A null sorts first; two strings that both read as dates compare as dates,
	 * two numbers as numbers, anything else as strings.
	 *
	 * @param mixed $a First value
	 * @param mixed $b Second value
	 *
	 * @return integer -1, 0, or 1 for less than, equal, or greater than
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function compareValues($a, $b): int {
		if ($a === null || $b === null) {
			return ((int)($a !== null) - (int)($b !== null));
		}

		$byDate = $this->compareAsDates(a: $a, b: $b);
		if ($byDate !== null) {
			return $byDate;
		}

		return $this->compareScalars(a: $a, b: $b);
	}//end compareValues()

	/**
	 * Compare two values that are not both dates: as numbers when both are numeric, else as strings.
	 *
	 * @param mixed $a First value
	 * @param mixed $b Second value
	 *
	 * @return integer -1, 0, or 1 for less than, equal, or greater than
	 */
	private function compareScalars($a, $b): int {
		if (is_numeric($a) === true && is_numeric($b) === true) {
			return ($a <=> $b);
		}

		return strcmp((string)$a, (string)$b);
	}//end compareScalars()

	/**
	 * Compare two values as dates, when both are strings that read as one.
	 *
	 * @param mixed $a First value
	 * @param mixed $b Second value
	 *
	 * @return integer|null -1, 0 or 1, or null when either is no date string
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function compareAsDates($a, $b): ?int {
		$dateA = $this->timestampOf(value: $a);
		$dateB = $this->timestampOf(value: $b);
		if ($dateA === null || $dateB === null) {
			return null;
		}

		return ($dateA <=> $dateB);
	}//end compareAsDates()

	/**
	 * The moment a value reads as, or null when it is no string or no date.
	 *
	 * @param mixed $value The value.
	 *
	 * @return integer|null The Unix timestamp.
	 */
	private function timestampOf(mixed $value): ?int {
		if (is_string($value) === false) {
			return null;
		}

		$timestamp = strtotime($value);
		if ($timestamp === false) {
			return null;
		}

		return $timestamp;
	}//end timestampOf()

	/**
	 * The results with each id once, the first occurrence kept; a result
	 * without an id or uuid is always kept.
	 *
	 * @param array<int, array<string, mixed>> $results The merged results.
	 *
	 * @return array<int, array<string, mixed>> The unique results, in order.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function uniqueById(array $results): array {
		$unique  = [];
		$seenIds = [];
		foreach ($results as $result) {
			$id = ($result['id'] ?? $result['uuid'] ?? uniqid());
			if (isset($seenIds[$id]) === false) {
				$unique[] = $result;
				$seenIds[$id] = true;
			}
		}

		return $unique;
	}//end uniqueById()
}//end class
