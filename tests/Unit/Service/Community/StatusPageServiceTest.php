<?php

/**
 * Unit tests for StatusPageService.
 *
 * @category Test
 * @package  Unit\Service\Community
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
 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-public-status-page-says-what-is-running-req-pcs-101
 */

declare(strict_types=1);

namespace Unit\Service\Community;

use DateTimeImmutable;
use DomainException;
use OCA\OpenCatalogi\Contract\StatusChange;
use OCA\OpenCatalogi\Service\Community\StatusPageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The status page records the state an administrator sets and renders it with
 * a staleness mark, without probing anything.
 *
 * @covers \OCA\OpenCatalogi\Service\Community\StatusPageService
 * @uses \OCA\OpenCatalogi\Contract\StatusChange
 */
class StatusPageServiceTest extends TestCase {

	/**
	 * The service under test.
	 *
	 * @var StatusPageService
	 */
	private StatusPageService $service;

	/**
	 * The moment the tests render at.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $now;

	/**
	 * Build the service and fix the clock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = new StatusPageService();
		$this->now     = new DateTimeImmutable('2026-12-29T12:00:00+00:00');
	}//end setUp()

	/**
	 * Build a status change.
	 *
	 * @param string $component The component.
	 * @param string $state     The state.
	 *
	 * @return StatusChange
	 */
	private function change(string $component, string $state): StatusChange {
		$change            = new StatusChange();
		$change->component = $component;
		$change->state     = $state;
		$change->message   = 'Back at 14:00';
		$change->setBy     = 'alice';

		return $change;
	}//end change()

	/**
	 * Setting a known state records who set it and when, with the component trimmed.
	 *
	 * @return void
	 */
	public function testSetStateRecordsTheStateTheSetterAndTheMoment(): void {
		$saved = $this->service->setState(change: $this->change(component: '  Search  ', state: 'maintenance'), now: $this->now);

		$this->assertSame(
			expected: [
				'component'  => 'Search',
				'state'      => 'maintenance',
				'message'    => 'Back at 14:00',
				'stateSetAt' => '2026-12-29T12:00:00+00:00',
				'stateSetBy' => 'alice',
			],
			actual: $saved
		);
	}//end testSetStateRecordsTheStateTheSetterAndTheMoment()

	/**
	 * Every state of STATES is accepted.
	 *
	 * @param string $state A known state.
	 *
	 * @return void
	 */
	#[DataProvider('knownStates')]
	public function testEveryKnownStateIsAccepted(string $state): void {
		$saved = $this->service->setState(change: $this->change(component: 'API', state: $state), now: $this->now);

		$this->assertSame(expected: $state, actual: $saved['state']);
	}//end testEveryKnownStateIsAccepted()

	/**
	 * The states a component may be in.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function knownStates(): array {
		return [
			'available'   => ['available'],
			'degraded'    => ['degraded'],
			'unavailable' => ['unavailable'],
			'maintenance' => ['maintenance'],
		];
	}//end knownStates()

	/**
	 * A state the page does not know is refused with the list of known ones.
	 *
	 * @return void
	 */
	public function testAnUnknownStateIsRefused(): void {
		$this->expectException(exception: DomainException::class);
		$this->expectExceptionMessage(
			message: 'A component cannot be set to "broken": the status page knows only available, degraded, unavailable, maintenance.'
		);

		$this->service->setState(change: $this->change(component: 'API', state: 'broken'), now: $this->now);
	}//end testAnUnknownStateIsRefused()

	/**
	 * A blank component is refused.
	 *
	 * @return void
	 */
	public function testABlankComponentIsRefused(): void {
		$this->expectException(exception: DomainException::class);
		$this->expectExceptionMessage(message: 'A status needs the component it is about.');

		$this->service->setState(change: $this->change(component: "  \t", state: 'available'), now: $this->now);
	}//end testABlankComponentIsRefused()

	/**
	 * The page lists components by their order, marks stale ones and says nothing was probed.
	 *
	 * @return void
	 */
	public function testRenderOrdersComponentsAndCountsStaleOnes(): void {
		$page = $this->service->render(
			components: [
				['component' => 'Search', 'state' => 'available', 'message' => '', 'stateSetAt' => '2026-12-29T11:00:00+00:00', 'order' => 2],
				['component' => 'API', 'state' => 'degraded', 'message' => 'Slow', 'stateSetAt' => '2026-12-20T11:00:00+00:00', 'order' => 1],
			],
			stalenessHours: 24,
			now: $this->now
		);

		$this->assertSame(expected: ['API', 'Search'], actual: array_column($page['components'], 'component'));
		$this->assertSame(expected: [true, false], actual: array_column($page['components'], 'stale'));
		$this->assertSame(expected: 1, actual: $page['stale']);
		$this->assertFalse(condition: $page['probed']);
		$this->assertSame(expected: 'Slow', actual: $page['components'][0]['message']);
	}//end testRenderOrdersComponentsAndCountsStaleOnes()

	/**
	 * A state with no date, or a date nobody can read, counts as stale.
	 *
	 * @param string $setAt The stored moment.
	 *
	 * @return void
	 */
	#[DataProvider('unreadableMoments')]
	public function testAMissingOrUnreadableDateIsStale(string $setAt): void {
		$components = [['component' => 'API', 'state' => 'available', 'stateSetAt' => $setAt]];
		$page       = $this->service->render(components: $components, stalenessHours: 24, now: $this->now);

		$this->assertTrue(condition: $page['components'][0]['stale']);
		$this->assertSame(expected: 1, actual: $page['stale']);
	}//end testAMissingOrUnreadableDateIsStale()

	/**
	 * Moments that are no evidence of freshness.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unreadableMoments(): array {
		return [
			'empty'      => [''],
			'blank'      => ['   '],
			'not a date' => ['yesterday-ish?!'],
		];
	}//end unreadableMoments()

	/**
	 * A missing date is shown as null, and entries that are not arrays are skipped.
	 *
	 * @return void
	 */
	public function testMissingDateShowsAsNullAndNonArraysAreSkipped(): void {
		$page = $this->service->render(components: [['component' => 'API'], 'junk', 7], stalenessHours: 24, now: $this->now);

		$this->assertCount(expectedCount: 1, haystack: $page['components']);
		$this->assertNull(actual: $page['components'][0]['stateSetAt']);
		$this->assertSame(expected: 0, actual: $page['components'][0]['order']);
		$this->assertSame(expected: '', actual: $page['components'][0]['state']);
	}//end testMissingDateShowsAsNullAndNonArraysAreSkipped()

	/**
	 * A state exactly at the window is still current; one second past it is stale.
	 *
	 * @return void
	 */
	public function testTheStalenessWindowBoundary(): void {
		$page = $this->service->render(
			components: [
				['component' => 'A', 'stateSetAt' => '2026-12-28T12:00:00+00:00', 'order' => 1],
				['component' => 'B', 'stateSetAt' => '2026-12-28T11:59:59+00:00', 'order' => 2],
			],
			stalenessHours: 24,
			now: $this->now
		);

		$this->assertSame(expected: [false, true], actual: array_column($page['components'], 'stale'));
	}//end testTheStalenessWindowBoundary()

	/**
	 * Without a given moment the service works at the current time.
	 *
	 * @return void
	 */
	public function testSetStateDefaultsToTheCurrentMoment(): void {
		$before = time();
		$saved  = $this->service->setState(change: $this->change(component: 'API', state: 'available'));

		$this->assertGreaterThanOrEqual(expected: $before, actual: (new DateTimeImmutable($saved['stateSetAt']))->getTimestamp());
	}//end testSetStateDefaultsToTheCurrentMoment()
}//end class
