<?php

/**
 * Unit tests for the ResolvesMoment trait: a given moment comes back as the same
 * instant in an immutable, and no moment means now in UTC.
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

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\OpenCatalogi\Service\ResolvesMoment;
use PHPUnit\Framework\TestCase;

/**
 * Exposes the trait's private static helper.
 */
final class ResolvesMomentProbe {
	use ResolvesMoment;

	/**
	 * Call momentOf().
	 *
	 * @param DateTimeInterface|null $now The moment, or null.
	 *
	 * @return DateTimeImmutable
	 */
	public static function of(?DateTimeInterface $now): DateTimeImmutable {
		return self::momentOf(now: $now);
	}//end of()
}//end class

/**
 * Tests for ResolvesMoment.
 */
final class ResolvesMomentTest extends TestCase {
	/**
	 * A mutable moment comes back as the same instant, with its offset and microseconds, and later
	 * changes to the original do not reach the copy.
	 *
	 * @return void
	 */
	public function testGivenMomentIsKeptAsAnImmutableCopy(): void {
		$given  = new DateTime('2026-03-29 01:30:15.123456', new DateTimeZone('+02:00'));
		$moment = ResolvesMomentProbe::of(now: $given);

		$this->assertSame('2026-03-29T01:30:15.123456+02:00', $moment->format('Y-m-d\TH:i:s.uP'));
		$given->modify('+1 day');
		$this->assertSame('2026-03-29T01:30:15.123456+02:00', $moment->format('Y-m-d\TH:i:s.uP'));
	}//end testGivenMomentIsKeptAsAnImmutableCopy()

	/**
	 * No moment means now, in UTC.
	 *
	 * @return void
	 */
	public function testNoMomentIsNowInUtc(): void {
		$before = time();
		$moment = ResolvesMomentProbe::of(now: null);
		$after  = time();

		$this->assertSame('UTC', $moment->getTimezone()->getName());
		$this->assertGreaterThanOrEqual($before, $moment->getTimestamp());
		$this->assertLessThanOrEqual($after, $moment->getTimestamp());
	}//end testNoMomentIsNowInUtc()
}//end class
