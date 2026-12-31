<?php

/**
 * ReviewNotRequiredGuardTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Lifecycle
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-the-publication-declares-one-lifecycle-with-named-transitions-req-plc-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Lifecycle;

use OCA\OpenCatalogi\Lifecycle\ReviewNotRequiredGuard;
use OCA\OpenCatalogi\Service\Publication\PublicationReviewPolicy;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The guard on `publishWithoutReview` allows the move only while review is off, and fails closed.
 *
 * @covers \OCA\OpenCatalogi\Lifecycle\ReviewNotRequiredGuard
 */
final class ReviewNotRequiredGuardTest extends TestCase {

	/**
	 * A guard over a policy that answers, or throws, as given.
	 *
	 * @param bool|\Throwable $setting Whether review is required, or what reading the setting throws.
	 *
	 * @return ReviewNotRequiredGuard
	 */
	private function guard(bool|\Throwable $setting): ReviewNotRequiredGuard {
		$policy = $this->createMock(originalClassName: PublicationReviewPolicy::class);
		$answer = $policy->method('isReviewRequired');
		if ($setting instanceof \Throwable) {
			$answer->willThrowException(exception: $setting);
		} else {
			$answer->willReturn(value: $setting);
		}

		return new ReviewNotRequiredGuard(policy: $policy);
	}//end guard()

	/**
	 * With review off the move is allowed.
	 *
	 * @return void
	 */
	public function testTheMoveIsAllowedWhileReviewIsOff(): void {
		$result = $this->guard(setting: false)->check(object: ['id' => 'pub-1'], action: 'publishWithoutReview', userId: 'rita');

		$this->assertTrue(condition: $result->isAllowed());
	}//end testTheMoveIsAllowedWhileReviewIsOff()

	/**
	 * With review on the move is refused, and the refusal names the transition.
	 *
	 * @return void
	 */
	public function testTheMoveIsRefusedWhileReviewIsRequired(): void {
		$result = $this->guard(setting: true)->check(object: ['id' => 'pub-1'], action: 'publishWithoutReview', userId: 'rita');

		$this->assertFalse(condition: $result->isAllowed());
		$this->assertSame(
			expected: 'Transition "publishWithoutReview" refused: publications have to be reviewed before they are published',
			actual: $result->getMessage()
		);
	}//end testTheMoveIsRefusedWhileReviewIsRequired()

	/**
	 * A setting that cannot be read counts as review required, so the guard fails closed.
	 *
	 * @return void
	 */
	public function testAnUnreadableSettingRefusesTheMove(): void {
		$result = $this->guard(setting: new RuntimeException(message: 'register down'))->check(object: [], action: 'publishWithoutReview', userId: '');

		$this->assertFalse(condition: $result->isAllowed());
	}//end testAnUnreadableSettingRefusesTheMove()
}//end class
