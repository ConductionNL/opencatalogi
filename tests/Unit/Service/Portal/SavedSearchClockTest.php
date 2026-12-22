<?php

/**
 * Unit tests for SavedSearchClock::stamp(): every stamp is later than the one before.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
 */

declare(strict_types=1);

namespace Unit\Service\Portal;

use DateTimeImmutable;
use DateTimeZone;
use OCA\OpenCatalogi\Service\Portal\SavedSearchClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tests for SavedSearchClock.
 */
#[CoversClass(SavedSearchClock::class)]
final class SavedSearchClockTest extends TestCase {

	public function testAStampAfterALaterOneIsMovedPastIt(): void {
		$clock = new SavedSearchClock();
		// The previous stamp lies half a second ahead of the wall clock, as after a clock step back.
		$ahead = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+500000 microseconds')->format('Y-m-d\TH:i:s.uP');
		(new ReflectionProperty(SavedSearchClock::class, 'lastStamp'))->setValue($clock, $ahead);

		$stamp = $clock->stamp();

		$this->assertGreaterThan($ahead, $stamp);
		$this->assertSame(
			(new DateTimeImmutable($ahead))->modify('+1 microsecond')->format('Y-m-d\TH:i:s.uP'),
			$stamp,
			'the stamp moves one microsecond past the previous one, no further'
		);
	}

	public function testConsecutiveStampsAreStrictlyIncreasing(): void {
		$clock = new SavedSearchClock();
		$previous = '';
		for ($i = 0; $i < 200; $i++) {
			$stamp = $clock->stamp();
			$this->assertGreaterThan($previous, $stamp);
			$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/', $stamp);
			$previous = $stamp;
		}
	}
}//end class
