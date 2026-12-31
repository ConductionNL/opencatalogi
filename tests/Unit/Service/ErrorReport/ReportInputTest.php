<?php

/**
 * Unit tests for ReportInput: what a visitor's error report must carry to be taken.
 *
 * @category Test
 * @package  Unit\Service\ErrorReport
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
 */

declare(strict_types=1);

namespace Unit\Service\ErrorReport;

use OCA\OpenCatalogi\Service\ErrorReport\ErrorReportIntake;
use OCA\OpenCatalogi\Service\ErrorReport\ReportInput;
use PHPUnit\Framework\TestCase;

/**
 * A report needs a text within the limit; a contact is optional but must be an e-mail address.
 */
class ReportInputTest extends TestCase {
	/**
	 * The intake's limit is the input's limit.
	 *
	 * @return void
	 */
	public function testTheIntakeSharesTheMessageLimit(): void {
		$this->assertSame(expected: ReportInput::MAX_MESSAGE, actual: ErrorReportIntake::MAX_MESSAGE);
	}//end testTheIntakeSharesTheMessageLimit()

	/**
	 * A missing, blank or non-text message, and one over the limit, are refused with their code.
	 *
	 * @return void
	 */
	public function testAMessageIsRequiredAndLimited(): void {
		$input = new ReportInput();

		$this->assertSame(expected: 'message-required', actual: $input->refusal(message: null, contact: null));
		$this->assertSame(expected: 'message-required', actual: $input->refusal(message: "  \n", contact: null));
		$this->assertSame(expected: 'message-required', actual: $input->refusal(message: ['x'], contact: null));
		$this->assertSame(expected: 'message-too-long', actual: $input->refusal(message: str_repeat('é', (ReportInput::MAX_MESSAGE + 1)), contact: null));
		$this->assertNull(actual: $input->refusal(message: str_repeat('é', ReportInput::MAX_MESSAGE), contact: null));
	}//end testAMessageIsRequiredAndLimited()

	/**
	 * A contact may be absent or empty, otherwise it must be an e-mail address.
	 *
	 * @return void
	 */
	public function testAContactIsOptionalButMustBeAnEmailAddress(): void {
		$input = new ReportInput();

		$this->assertNull(actual: $input->refusal(message: 'x', contact: null));
		$this->assertNull(actual: $input->refusal(message: 'x', contact: ''));
		$this->assertNull(actual: $input->refusal(message: 'x', contact: ' a@b.nl '));
		$this->assertSame(expected: 'invalid-contact', actual: $input->refusal(message: 'x', contact: 'not-an-address'));
		$this->assertSame(expected: 'invalid-contact', actual: $input->refusal(message: 'x', contact: 5));
	}//end testAContactIsOptionalButMustBeAnEmailAddress()

	/**
	 * The contact is written on the report trimmed, and left off when absent.
	 *
	 * @return void
	 */
	public function testTheContactIsWrittenTrimmedOrLeftOff(): void {
		$input = new ReportInput();

		$this->assertSame(expected: ['message' => 'x', 'contact' => 'a@b.nl'], actual: $input->withContact(report: ['message' => 'x'], contact: ' a@b.nl '));
		$this->assertSame(expected: ['message' => 'x'], actual: $input->withContact(report: ['message' => 'x'], contact: null));
		$this->assertSame(expected: ['message' => 'x'], actual: $input->withContact(report: ['message' => 'x'], contact: ''));
	}//end testTheContactIsWrittenTrimmedOrLeftOff()
}//end class
