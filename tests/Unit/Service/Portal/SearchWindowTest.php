<?php

/**
 * SearchWindowTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Portal
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Portal;

use DateTimeImmutable;
use DateTimeZone;
use OCA\OpenCatalogi\Service\Portal\SearchWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A search window holds the publications published after its start and up to its end,
 * optionally narrowed to a period, and turns itself into the search that finds them.
 */
#[CoversClass(SearchWindow::class)]
final class SearchWindowTest extends TestCase {

	/**
	 * A moment in UTC.
	 *
	 * @param string $moment The moment as text.
	 *
	 * @return DateTimeImmutable
	 */
	private static function at(string $moment): DateTimeImmutable {
		return new DateTimeImmutable($moment, new DateTimeZone('UTC'));
	}//end at()

	/**
	 * The window from 1 December noon up to and including 2 December noon.
	 *
	 * @return SearchWindow
	 */
	private static function window(): SearchWindow {
		return new SearchWindow(from: self::at(moment: '2026-12-01 12:00:00'), until: self::at(moment: '2026-12-02 12:00:00'));
	}//end window()

	/**
	 * The start is excluded and the end is included, so consecutive windows never share a publication.
	 *
	 * @return void
	 */
	public function testTheWindowExcludesItsStartAndIncludesItsEnd(): void {
		$window = self::window();

		$this->assertFalse(condition: $window->contains(date: self::at(moment: '2026-12-01 12:00:00')));
		$this->assertTrue(condition: $window->contains(date: self::at(moment: '2026-12-01 12:00:01')));
		$this->assertTrue(condition: $window->contains(date: self::at(moment: '2026-12-02 12:00:00')));
		$this->assertFalse(condition: $window->contains(date: self::at(moment: '2026-12-02 12:00:01')));
	}//end testTheWindowExcludesItsStartAndIncludesItsEnd()

	/**
	 * A publication without a date is never in the window.
	 *
	 * @return void
	 */
	public function testAPublicationWithoutADateIsNotInTheWindow(): void {
		$this->assertFalse(condition: self::window()->contains(date: null));
	}//end testAPublicationWithoutADateIsNotInTheWindow()

	/**
	 * Narrowing to a period also requires the date to lie in that period, ends included, and leaves the original alone.
	 *
	 * @return void
	 */
	public function testNarrowingAddsAPeriodAndLeavesTheOriginalAlone(): void {
		$window   = self::window();
		$narrowed = $window->narrowedTo(periodFrom: self::at(moment: '2026-12-01 18:00:00'), periodTo: self::at(moment: '2026-12-02 06:00:00'));

		$this->assertNotSame(expected: $window, actual: $narrowed);
		$this->assertTrue(condition: $window->contains(date: self::at(moment: '2026-12-01 13:00:00')));
		$this->assertFalse(condition: $narrowed->contains(date: self::at(moment: '2026-12-01 13:00:00')));
		$this->assertTrue(condition: $narrowed->contains(date: self::at(moment: '2026-12-01 18:00:00')));
		$this->assertTrue(condition: $narrowed->contains(date: self::at(moment: '2026-12-02 06:00:00')));
		$this->assertFalse(condition: $narrowed->contains(date: self::at(moment: '2026-12-02 07:00:00')));
	}//end testNarrowingAddsAPeriodAndLeavesTheOriginalAlone()

	/**
	 * A period open at one end only limits the other end, and the window still applies.
	 *
	 * @return void
	 */
	public function testAHalfOpenPeriodLimitsOneEndOnly(): void {
		$from = self::window()->narrowedTo(periodFrom: self::at(moment: '2026-12-02 00:00:00'), periodTo: null);
		$to   = self::window()->narrowedTo(periodFrom: null, periodTo: self::at(moment: '2026-12-02 00:00:00'));

		$this->assertFalse(condition: $from->contains(date: self::at(moment: '2026-12-01 23:00:00')));
		$this->assertTrue(condition: $from->contains(date: self::at(moment: '2026-12-02 11:00:00')));
		$this->assertFalse(condition: $from->contains(date: self::at(moment: '2026-12-03 00:00:00')));
		$this->assertTrue(condition: $to->contains(date: self::at(moment: '2026-12-01 23:00:00')));
		$this->assertFalse(condition: $to->contains(date: self::at(moment: '2026-12-02 11:00:00')));
	}//end testAHalfOpenPeriodLimitsOneEndOnly()

	/**
	 * The search finds publications after the start up to the end in UTC, oldest first, 100 at a time.
	 *
	 * @return void
	 */
	public function testSearchParamsCarryTheWindowInUtc(): void {
		$amsterdam = new DateTimeZone('Europe/Amsterdam');
		$window    = new SearchWindow(
			from: new DateTimeImmutable('2026-12-01 13:00:00', $amsterdam),
			until: new DateTimeImmutable('2026-12-02 13:00:00', $amsterdam)
		);

		$params = $window->searchParams(query: []);

		$this->assertSame(
			expected: ['gt' => '2026-12-01T12:00:00+00:00', 'lte' => '2026-12-02T12:00:00+00:00'],
			actual: $params['publicationDate']
		);
		$this->assertSame(expected: 100, actual: $params['_limit']);
		$this->assertSame(expected: ['publicationDate' => 'asc'], actual: $params['_order']);
	}//end testSearchParamsCarryTheWindowInUtc()
}//end class
