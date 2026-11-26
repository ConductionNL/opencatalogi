<?php

/**
 * OpenCatalogi redaction logs.
 *
 * Reads what a redaction left: the entities its findings name, the log of what
 * was redacted on which ground, and whether that log may carry a publish.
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
 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCA\OpenCatalogi\Service\Woo\DocumentRedactor;

/**
 * Reads redaction findings and logs, without state.
 *
 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
 */
final class RedactionLogs {

	/**
	 * OpenRegister's anonymised relation rows as redaction log entries.
	 *
	 * @param mixed $rows The rows of `findAnonymisedEntitiesWithBasesForFile`.
	 *
	 * @return array<int, array{relationId: int, entityType: string, positionStart: int, positionEnd: int, value: string, grounds: array<int, mixed>}>
	 *
	 * @spec openspec/changes/woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function redactionLog(mixed $rows): array {
		$log = [];
		foreach ((array)$rows as $row) {
			if (is_array($row) === false) {
				continue;
			}

			$bases = ($row['bases'] ?? null);
			$grounds = [];
			if (is_array($bases) === true) {
				$grounds = array_values(array_filter($bases, static fn (mixed $ground): bool => $ground !== null && $ground !== '' && $ground !== []));
			}

			$log[] = [
				'relationId' => (int)($row['relation_id'] ?? 0),
				'entityType' => (string)($row['entity_type'] ?? ''),
				'positionStart' => (int)($row['position_start'] ?? 0),
				'positionEnd' => (int)($row['position_end'] ?? 0),
				'value' => (string)($row['entity_value'] ?? ''),
				'grounds' => $grounds,
			];
		}

		return $log;
	}//end redactionLog()

	/**
	 * Whether a stored redaction log may carry a publish: it is a list, not
	 * empty, and every entry names a ground.
	 *
	 * @param mixed $log The assessment's `redactionLog`.
	 *
	 * @return string One of the LOG_* states.
	 *
	 * @spec openspec/changes/woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function redactionLogState(mixed $log): string {
		if (is_array($log) === false || array_is_list($log) === false) {
			return DocumentRedactor::LOG_UNREADABLE;
		}

		if ($log === []) {
			return DocumentRedactor::LOG_EMPTY;
		}

		foreach ($log as $entry) {
			if (is_array($entry) === false || is_array($entry['grounds'] ?? null) === false || $entry['grounds'] === []) {
				return DocumentRedactor::LOG_UNGROUNDED;
			}
		}

		return DocumentRedactor::LOG_GROUNDED;
	}//end redactionLogState()

	/**
	 * OpenRegister's finding rows as the entity list `anonymizeDocument`
	 * takes, one per distinct value, exactly as its own endpoint builds it.
	 *
	 * @param mixed $rows The rows of `findEntitiesForAnonymization`.
	 *
	 * @return array<int, array{text: string, entityType: string, key: string}>
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function entities(mixed $rows): array {
		$entities = [];
		$seen = [];
		foreach ((array)$rows as $row) {
			$value = (string)($row['entity_value'] ?? '');
			if ($value === '' || isset($seen[$value]) === true) {
				continue;
			}

			$seen[$value] = true;
			$type = (string)($row['entity_type'] ?? '');
			$entities[] = [
				'text' => $value,
				'entityType' => $type,
				'key' => substr(md5($value . $type), 0, 8),
			];
		}

		return $entities;
	}//end entities()
}//end class
