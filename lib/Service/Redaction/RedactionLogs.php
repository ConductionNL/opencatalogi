<?php

/**
 * OpenCatalogi redaction logs.
 *
 * The redaction log of a partly public document: OpenRegister's anonymised
 * relation rows as log entries, and whether a stored log may carry a publish.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Redaction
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
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;

/**
 * Reads redaction logs: what was removed, and on which ground.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
 */
final class RedactionLogs {

	/**
	 * OpenRegister's anonymised relation rows as redaction log entries.
	 *
	 * @param mixed $rows The rows of `findAnonymisedEntitiesWithBasesForFile`.
	 *
	 * @return array<int, array{relationId: int, entityType: string, positionStart: int, positionEnd: int, value: string, grounds: array<int, mixed>}>
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function entries(mixed $rows): array {
		$log = [];
		foreach ((array)$rows as $row) {
			if (is_array($row) === true) {
				$log[] = $this->entry(row: $row);
			}
		}

		return $log;
	}//end entries()

	/**
	 * One anonymised relation row as a redaction log entry.
	 *
	 * @param array<string, mixed> $row The relation row.
	 *
	 * @return array{relationId: int, entityType: string, positionStart: int, positionEnd: int, value: string, grounds: array<int, mixed>}
	 */
	private function entry(array $row): array {
		$bases = ($row['bases'] ?? null);
		$grounds = [];
		if (is_array($bases) === true) {
			$grounds = array_values(array_filter($bases, static fn (mixed $ground): bool => $ground !== null && $ground !== '' && $ground !== []));
		}

		return [
			'relationId' => (int)($row['relation_id'] ?? 0),
			'entityType' => (string)($row['entity_type'] ?? ''),
			'positionStart' => (int)($row['position_start'] ?? 0),
			'positionEnd' => (int)($row['position_end'] ?? 0),
			'value' => (string)($row['entity_value'] ?? ''),
			'grounds' => $grounds,
		];
	}//end entry()

	/**
	 * Whether a stored redaction log may carry a publish: it is a list, not
	 * empty, and every entry names a ground.
	 *
	 * @param mixed $log The assessment's `redactionLog`.
	 *
	 * @return string One of DocumentRedactor's LOG_* states.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function state(mixed $log): string {
		if (is_array($log) === false || array_is_list($log) === false) {
			return DocumentRedactor::LOG_UNREADABLE;
		}

		if ($log === []) {
			return DocumentRedactor::LOG_EMPTY;
		}

		if (self::allGrounded(log: $log) === false) {
			return DocumentRedactor::LOG_UNGROUNDED;
		}

		return DocumentRedactor::LOG_GROUNDED;
	}//end state()

	/**
	 * Whether every entry of the log names a ground.
	 *
	 * @param array<mixed> $log The redaction log.
	 *
	 * @return bool
	 */
	private static function allGrounded(array $log): bool {
		foreach ($log as $entry) {
			if (self::isGrounded(entry: $entry) === false) {
				return false;
			}
		}

		return true;
	}//end allGrounded()

	/**
	 * Whether a log entry names at least one ground.
	 *
	 * @param mixed $entry One entry of the redaction log.
	 *
	 * @return bool
	 */
	private static function isGrounded(mixed $entry): bool {
		return is_array($entry) === true && is_array($entry['grounds'] ?? null) === true && $entry['grounds'] !== [];
	}//end isGrounded()
}//end class
