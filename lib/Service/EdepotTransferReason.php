<?php

/**
 * Names why an e-Depot transfer list did not succeed.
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
 * @spec openspec/changes/archive/2026-11-24-capability-rows-get-requirements/specs/publication-retention-lifecycle/spec.md#requirement-an-archive-decision-hands-the-publication-to-the-e-depot-req-crr-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

/**
 * Reads the reason out of an OpenRegister transfer list.
 *
 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-an-archive-decision-hands-the-publication-to-the-e-depot-req-crr-003
 */
class EdepotTransferReason {

	/**
	 * Why a transfer list did not succeed: the archivist's rejection, the transfer error, the first object error, or the status.
	 *
	 * @param array<string, mixed> $list OpenRegister's transfer list.
	 *
	 * @return string The reason.
	 *
	 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-an-archive-decision-hands-the-publication-to-the-e-depot-req-crr-003
	 */
	public function reasonFor(array $list): string {
		$result = $this->transferResult(list: $list);
		$candidates = [
			$list['approvalMetadata']['rejectionReason'] ?? null,
			$result['error'] ?? null,
			$this->firstObjectError(result: $result),
		];
		foreach ($candidates as $candidate) {
			if (is_string($candidate) === true && trim($candidate) !== '') {
				return $candidate;
			}
		}

		return 'The e-depot transfer ended with status ' . (string)($list['status'] ?? '');
	}//end reasonFor()

	/**
	 * A transfer list's result block; an empty one when it carries none.
	 *
	 * @param array<string, mixed> $list The transfer list.
	 *
	 * @return array<string, mixed> The result.
	 */
	private function transferResult(array $list): array {
		$result = ($list['transferResult'] ?? []);
		if (is_array($result) === false) {
			return [];
		}

		return $result;
	}//end transferResult()

	/**
	 * The first error among the per-object results of a transfer.
	 *
	 * @param array<string, mixed> $result The transfer result.
	 *
	 * @return string|null The error, or null when none is given.
	 */
	private function firstObjectError(array $result): ?string {
		foreach (($result['objectResults'] ?? []) as $objectResult) {
			if (is_array($objectResult) === true && is_string($objectResult['error'] ?? null) === true && $objectResult['error'] !== '') {
				return $objectResult['error'];
			}
		}

		return null;
	}//end firstObjectError()
}//end class
