<?php

/**
 * Tests for the reading state an OCR answer from OpenRegister's text extraction maps to.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use OCA\OpenCatalogi\BackgroundJob\AttachmentReadingJob;
use OCA\OpenCatalogi\BackgroundJob\OcrAnswerState;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\BackgroundJob\OcrAnswerState
 */
class OcrAnswerStateTest extends TestCase {

	/**
	 * No answer, or an empty one, means no text was found.
	 *
	 * @return void
	 */
	public function testNoAnswerIsNoText(): void {
		$state = new OcrAnswerState();

		$this->assertSame([AttachmentReadingJob::STATE_NONE, 'No text found'], $state->stateOf(null));
		$this->assertSame([AttachmentReadingJob::STATE_NONE, 'No text found'], $state->stateOf([]));
	}//end testNoAnswerIsNoText()

	/**
	 * A skipped OCR failed with its reason, or a default reason when it gave none.
	 *
	 * @return void
	 */
	public function testASkippedOcrFailedWithItsReason(): void {
		$state = new OcrAnswerState();

		$this->assertSame([AttachmentReadingJob::STATE_FAILED, 'no OCR engine'], $state->stateOf(['ocrSkipped' => '  no OCR engine ']));
		$this->assertSame([AttachmentReadingJob::STATE_FAILED, 'OCR was skipped'], $state->stateOf(['ocrSkipped' => ' ']));
		$this->assertSame([AttachmentReadingJob::STATE_FAILED, 'OCR was skipped'], $state->stateOf(['ocrSkipped' => null, 'ocrDetectionPending' => true]));
	}//end testASkippedOcrFailedWithItsReason()

	/**
	 * A pending detection is waiting.
	 *
	 * @return void
	 */
	public function testAPendingDetectionIsWaiting(): void {
		$this->assertSame([AttachmentReadingJob::STATE_WAITING, ''], (new OcrAnswerState())->stateOf(['ocrDetectionPending' => true]));
	}//end testAPendingDetectionIsWaiting()

	/**
	 * A run that ran and was ingested is read by OCR, unless it found no text; anything less did not complete.
	 *
	 * @return void
	 */
	public function testARunIsReadByOcrOnlyWhenItRanAndWasIngested(): void {
		$state = new OcrAnswerState();

		$this->assertSame([AttachmentReadingJob::STATE_OCR, ''], $state->stateOf(['ocr' => ['ran' => true, 'ingested' => true, 'textLength' => 120]]));
		$this->assertSame([AttachmentReadingJob::STATE_OCR, ''], $state->stateOf(['ocr' => ['ran' => true, 'ingested' => true]]));
		$this->assertSame([AttachmentReadingJob::STATE_NONE, 'No text found'], $state->stateOf(['ocr' => ['ran' => true, 'ingested' => true, 'textLength' => '0']]));
		$this->assertSame([AttachmentReadingJob::STATE_FAILED, 'OCR did not complete'], $state->stateOf(['ocr' => ['ran' => true, 'ingested' => false]]));
		$this->assertSame([AttachmentReadingJob::STATE_FAILED, 'OCR did not complete'], $state->stateOf(['ocr' => ['ran' => 'yes', 'ingested' => true]]));
		$this->assertSame([AttachmentReadingJob::STATE_FAILED, 'OCR did not complete'], $state->stateOf(['ocr' => 'done']));
		$this->assertSame([AttachmentReadingJob::STATE_FAILED, 'OCR did not complete'], $state->stateOf(['other' => 1]));
	}//end testARunIsReadByOcrOnlyWhenItRanAndWasIngested()
}//end class
