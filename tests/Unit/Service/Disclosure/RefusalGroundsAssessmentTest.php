<?php

/**
 * An assessment is accepted only when it exists and a refusal comes with grounds.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(RefusalGrounds::class)]
final class RefusalGroundsAssessmentTest extends TestCase {

	private const ALLOWED = ['te_beoordelen', 'openbaar', 'deels_openbaar', 'niet_openbaar'];

	public function testAKnownAssessmentWithoutGroundsIsAccepted(): void {
		(new RefusalGrounds())->assertValidAssessment(verdict: ['assessment' => 'openbaar', 'grounds' => []], allowed: self::ALLOWED);

		$this->addToAssertionCount(1);
	}//end testAKnownAssessmentWithoutGroundsIsAccepted()

	public function testAnUnknownAssessmentIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Unknown assessment: halfopen');

		(new RefusalGrounds())->assertValidAssessment(verdict: ['assessment' => 'halfopen', 'grounds' => []], allowed: self::ALLOWED);
	}//end testAnUnknownAssessmentIsRefused()

	public function testNotPublicNeedsAtLeastOneGround(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('At least one weigeringsgrond is required');

		(new RefusalGrounds())->assertValidAssessment(verdict: ['assessment' => 'niet_openbaar', 'grounds' => []], allowed: self::ALLOWED);
	}//end testNotPublicNeedsAtLeastOneGround()
}//end class
