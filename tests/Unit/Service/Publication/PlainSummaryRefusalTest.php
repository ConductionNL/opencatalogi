<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Contract\PlainSummaryRefused;
use OCA\OpenCatalogi\Service\Publication\PlainSummaryRefusal;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for the plain summary refusal (REQ-PPL-002).
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\PlainSummaryRefusal
 */
class PlainSummaryRefusalTest extends TestCase {

	/**
	 * The refusal answers with the reason, status and text it was thrown with.
	 *
	 * @return void
	 */
	public function testRefusalCarriesReasonStatusAndMessage(): void {
		$refusal = new PlainSummaryRefusal('no-provider', 409, 'No text assistant is installed.');

		$this->assertSame('no-provider', $refusal->reason());
		$this->assertSame(409, $refusal->status());
		$this->assertSame('No text assistant is installed.', $refusal->getMessage());
	}

	/**
	 * Without a text the message stays empty.
	 *
	 * @return void
	 */
	public function testMessageDefaultsToEmpty(): void {
		$refusal = new PlainSummaryRefusal('not-found', 404);

		$this->assertSame('', $refusal->getMessage());
		$this->assertSame('not-found', $refusal->reason);
		$this->assertSame(404, $refusal->status);
	}

	/**
	 * Callers catch it as a runtime exception and read it through the contract.
	 *
	 * @return void
	 */
	public function testRefusalIsAThrowableThatImplementsTheContract(): void {
		try {
			throw new PlainSummaryRefusal('provider-failed', 502, 'The provider did not take it.');
		} catch (RuntimeException $caught) {
			$this->assertInstanceOf(PlainSummaryRefused::class, $caught);
			$this->assertSame(502, $caught->status());
		}
	}
}
