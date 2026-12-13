<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\SearchRangeGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SearchRangeGuard::class)]
final class SearchRangeGuardTest extends TestCase {

	public function testNumericBoundsAreComparable(): void {
		self::assertNull(SearchRangeGuard::malformedParameter(['size' => ['gte' => 3, 'lt' => 4.5]]));
	}

	public function testANonScalarBoundIsNamedWithItsOperator(): void {
		self::assertSame('meetingDate[lte]', SearchRangeGuard::malformedParameter(['meetingDate' => ['gte' => 1, 'lte' => ['x']]]));
		self::assertSame('size[gt]', SearchRangeGuard::malformedParameter(['size' => ['gt' => null]]));
	}

	public function testUnderscoreAndScalarParametersAreIgnored(): void {
		self::assertNull(SearchRangeGuard::malformedParameter(['_order' => ['gte' => []], 'q' => 'x']));
	}
}
