<?php

/**
 * The record of which documents of a batch a reviewer opened as the public will see them.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Review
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
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Review;

/**
 * Reads and extends the batch's `previewsSeen` record and tells which assessments need a preview.
 */
final class PreviewsSeen {
	/**
	 * The documents a reviewer has opened, with one more when it is new to the list.
	 *
	 * @param array<int, string> $seen       The document ids already opened.
	 * @param string             $documentId The document opened now.
	 *
	 * @return array<int, string> The ids, the document last when it was added.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	public function including(array $seen, string $documentId): array {
		if (in_array($documentId, $seen, true) === false) {
			$seen[] = $documentId;
		}

		return $seen;
	}//end including()

	/**
	 * The batch's record of which documents each reviewer opened; empty when it holds none or something else.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<string, mixed> The documents opened, by user id.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	public function recordOf(array $batch): array {
		$previewsSeen = ($batch['previewsSeen'] ?? []);
		if (is_array($previewsSeen) === false) {
			return [];
		}

		return $previewsSeen;
	}//end recordOf()

	/**
	 * Whether an assessment is of a kind the public never sees, so it needs no preview.
	 *
	 * @param array<string, mixed>|null $assessment The assessment, or null when the batch holds none.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	public function hiddenFromPublic(?array $assessment): bool {
		return $assessment !== null && in_array((string)($assessment['assessment'] ?? ''), PublicView::PREVIEWED, true) === false;
	}//end hiddenFromPublic()
}//end class
