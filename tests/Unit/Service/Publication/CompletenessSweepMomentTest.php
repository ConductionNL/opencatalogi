<?php

/**
 * Unit tests for the date window of CompletenessSweepService.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Publication\CompletenessSweepService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A stored date counts when it lies after the previous pass and not after this one.
 */
#[CoversClass(CompletenessSweepService::class)]
final class CompletenessSweepMomentTest extends TestCase {

	/**
	 * The dates and whether they fall in (2026-11-01, 2026-11-10].
	 *
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public static function dates(): array {
		return [
			'inside the window'         => ['2026-11-05T00:00:00Z', true],
			'exactly the last pass'     => ['2026-11-01T00:00:00Z', false],
			'exactly this pass'         => ['2026-11-10T00:00:00Z', true],
			'after this pass'           => ['2026-11-10T00:00:01Z', false],
			'before the last pass'      => ['2026-10-31T23:59:59Z', false],
			'blank'                     => ['   ', false],
			'not a date'                => ['soon', false],
			'not a string'              => [20261105, false],
			'missing'                   => [null, false],
		];
	}//end dates()

	/**
	 * A date is read against the window; unreadable and blank values never count.
	 *
	 * @param mixed $value    The stored date.
	 * @param bool  $expected Whether it counts.
	 *
	 * @return void
	 */
	#[DataProvider('dates')]
	public function testADateCountsOnlyInsideTheWindow(mixed $value, bool $expected): void {
		$scope  = ['since' => new DateTimeImmutable('2026-11-01T00:00:00Z'), 'now' => new DateTimeImmutable('2026-11-10T00:00:00Z')];
		$method = new ReflectionMethod(CompletenessSweepService::class, 'momentPassed');

		$this->assertSame($expected, $method->invoke(null, $value, $scope));
	}//end testADateCountsOnlyInsideTheWindow()

	/**
	 * A blank date is no date, even when "now" would fall inside the window.
	 *
	 * @return void
	 */
	public function testABlankDateNeverCountsEvenInAnOpenWindow(): void {
		$scope  = ['since' => new DateTimeImmutable('2000-01-01T00:00:00Z'), 'now' => new DateTimeImmutable('2100-01-01T00:00:00Z')];
		$method = new ReflectionMethod(CompletenessSweepService::class, 'momentPassed');

		$this->assertFalse($method->invoke(null, '   ', $scope));
		$this->assertTrue($method->invoke(null, '2026-11-05', $scope));
	}//end testABlankDateNeverCountsEvenInAnOpenWindow()
}//end class
