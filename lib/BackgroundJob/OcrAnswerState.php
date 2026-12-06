<?php

/**
 * OpenCatalogi OCR answer state.
 *
 * The reading state filinq's OCR fallback answer means, for the attachment
 * reading job.
 *
 * @category BackgroundJob
 * @package  OCA\OpenCatalogi\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

/**
 * Turns the fallback's answer into a reading state and its reason.
 *
 * @spec openspec/changes/scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
 */
final class OcrAnswerState {

	/**
	 * The state for the fallback's answer.
	 *
	 * An `ocrSkipped` answer failed with its reason; `ocrDetectionPending` true
	 * ran OCR but OpenRegister did not take the text yet; an ingested run with
	 * text was read by OCR; an empty answer, or a run that found no text, is none.
	 *
	 * @param mixed $answer What afterExtraction() returned.
	 *
	 * @return array{0: string, 1: string} The state and the reason.
	 *
	 * @spec openspec/changes/scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function stateOf(mixed $answer): array {
		if (is_array($answer) === false || $answer === []) {
			return [AttachmentReadingJob::STATE_NONE, 'No text found'];
		}

		if (array_key_exists('ocrSkipped', $answer) === true) {
			return [AttachmentReadingJob::STATE_FAILED, self::skipReason(skipped: $answer['ocrSkipped'])];
		}

		if (($answer['ocrDetectionPending'] ?? false) === true) {
			return [AttachmentReadingJob::STATE_WAITING, ''];
		}

		return $this->ofRun(ocr: ($answer['ocr'] ?? []));

	}//end stateOf()

	/**
	 * Why OCR was skipped, with a plain default when the fallback gave no reason.
	 *
	 * @param mixed $skipped The answer's `ocrSkipped`.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function skipReason(mixed $skipped): string {
		$reason = trim((string)$skipped);
		if ($reason === '') {
			return 'OCR was skipped';
		}

		return $reason;
	}//end skipReason()

	/**
	 * The state for the `ocr` summary of a run OpenRegister took.
	 *
	 * @param mixed $ocr The `ocr` field of the answer.
	 *
	 * @return array{0: string, 1: string} The state and the reason.
	 *
	 * @spec openspec/changes/scanned-attachments-become-searchable/specs/search/spec.md#requirement-without-filinq-the-state-says-so-and-nothing-breaks-req-socr-002
	 */
	private function ofRun(mixed $ocr): array {
		if (is_array($ocr) === false || ($ocr['ran'] ?? false) !== true || ($ocr['ingested'] ?? false) !== true) {
			return [AttachmentReadingJob::STATE_FAILED, 'OCR did not complete'];
		}

		if (isset($ocr['textLength']) === true && (int)$ocr['textLength'] === 0) {
			return [AttachmentReadingJob::STATE_NONE, 'No text found'];
		}

		return [AttachmentReadingJob::STATE_OCR, ''];

	}//end ofRun()
}//end class
