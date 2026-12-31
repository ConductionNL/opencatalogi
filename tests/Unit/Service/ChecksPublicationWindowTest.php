<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\ChecksPublicationWindow;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the publication window an object is published in.
 *
 * @covers \OCA\OpenCatalogi\Service\ChecksPublicationWindow
 */
class ChecksPublicationWindowTest extends TestCase {

	/**
	 * A class that uses the trait and exposes its checks.
	 *
	 * @return object
	 */
	private function window(): object {
		return new class {
			use ChecksPublicationWindow;

			/**
			 * @param array $data The object data.
			 *
			 * @return bool
			 */
			public function published(array $data): bool {
				return $this->isObjectPublished($data);
			}

			/**
			 * @param mixed $date The publication date.
			 * @param int   $now  The moment to judge at.
			 *
			 * @return bool
			 */
			public function started(mixed $date, int $now): bool {
				return $this->hasPublicationStarted($date, $now);
			}

			/**
			 * @param mixed $date The depublication date.
			 * @param int   $now  The moment to judge at.
			 *
			 * @return bool
			 */
			public function notEnded(mixed $date, int $now): bool {
				return $this->hasPublicationNotEnded($date, $now);
			}
		};
	}

	/**
	 * A publication has started at its date and not before; no date means not started.
	 *
	 * @return void
	 */
	public function testPublicationStartsAtItsDate(): void {
		$window = $this->window();
		$now = strtotime('2026-12-29T12:00:00+00:00');

		$this->assertTrue($window->started('2026-12-29T12:00:00+00:00', $now));
		$this->assertTrue($window->started('2026-01-01', $now));
		$this->assertFalse($window->started('2026-12-30', $now));
		$this->assertFalse($window->started(null, $now));
		$this->assertFalse($window->started('', $now));
		$this->assertFalse($window->started('not a date', $now));
	}

	/**
	 * A publication has not ended before its depublication date; no date, or one that cannot be read, never ends it.
	 *
	 * @return void
	 */
	public function testPublicationEndsAtItsDepublicationDate(): void {
		$window = $this->window();
		$now = strtotime('2026-12-29T12:00:00+00:00');

		$this->assertTrue($window->notEnded('2026-12-30', $now));
		$this->assertFalse($window->notEnded('2026-12-29T12:00:00+00:00', $now));
		$this->assertFalse($window->notEnded('2026-01-01', $now));
		$this->assertTrue($window->notEnded(null, $now));
		$this->assertTrue($window->notEnded('', $now));
		$this->assertTrue($window->notEnded('not a date', $now));
	}

	/**
	 * An object is published only inside its window.
	 *
	 * @return void
	 */
	public function testObjectIsPublishedInsideItsWindow(): void {
		$window = $this->window();
		$yesterday = date('Y-m-d', strtotime('-1 day'));
		$tomorrow = date('Y-m-d', strtotime('+1 day'));

		$this->assertTrue($window->published(['publicationDate' => $yesterday]));
		$this->assertTrue($window->published(['publicationDate' => $yesterday, 'depublicationDate' => $tomorrow]));
		$this->assertFalse($window->published(['publicationDate' => $yesterday, 'depublicationDate' => $yesterday]));
		$this->assertFalse($window->published(['publicationDate' => $tomorrow]));
		$this->assertFalse($window->published([]));
	}
}
