<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use DateTime;
use DateTimeImmutable;
use OCA\OpenCatalogi\BackgroundJob\CompletenessSweep;
use OCA\OpenCatalogi\BackgroundJob\DiwooStandardCheck;
use OCA\OpenCatalogi\Listener\CatalogAccessListener;
use OCA\OpenCatalogi\Service\Publication\CompletenessSweepService;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Pins the edge paths of the helpers that slice twenty-five split out of longer units.
 *
 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#task-3.2
 */
final class SplitStepHelpersTest extends TestCase {

	/**
	 * The moment of the sweep.
	 *
	 * @var string
	 */
	private const NOW = '2026-11-14T10:00:00+00:00';

	/**
	 * A stored mark is where the sweep's window starts.
	 *
	 * @return void
	 */
	public function testAStoredMarkStartsTheWindow(): void {
		self::assertSame('2026-11-14T09:30:00+00:00', $this->windowStart(mark: '2026-11-14T09:30:00+00:00'));
	}//end testAStoredMarkStartsTheWindow()

	/**
	 * Without a mark, and with an unreadable one, the window is the first fifteen minutes back.
	 *
	 * @return void
	 */
	public function testNoOrAnUnreadableMarkSweepsTheFirstWindow(): void {
		self::assertSame('2026-11-14T09:45:00+00:00', $this->windowStart(mark: ''));
		self::assertSame('2026-11-14T09:45:00+00:00', $this->windowStart(mark: 'not a date'));
	}//end testNoOrAnUnreadableMarkSweepsTheFirstWindow()

	/**
	 * The verdict is ready only for the current version, names both versions when behind, and admits an unknown.
	 *
	 * @return void
	 */
	public function testTheDiwooVerdictPerStatus(): void {
		$verdict = new ReflectionMethod(DiwooStandardCheck::class, 'verdict');

		self::assertSame(
			[true, 'DiWoo 1.2 is current'],
			$verdict->invoke(null, ['declared' => '1.2', 'published' => '1.2', 'status' => StandardsVersionService::STATUS_CURRENT])
		);
		self::assertSame(
			[false, 'DiWoo 1.3 is current; this instance emits 1.2'],
			$verdict->invoke(null, ['declared' => '1.2', 'published' => '1.3', 'status' => StandardsVersionService::STATUS_BEHIND])
		);
		self::assertSame(
			[false, 'could not verify'],
			$verdict->invoke(null, ['declared' => '1.2', 'published' => null, 'status' => 'unknown'])
		);
	}//end testTheDiwooVerdictPerStatus()

	/**
	 * A stored group list becomes sorted strings; anything else is no groups.
	 *
	 * @return void
	 */
	public function testStoredGroupsAreSortedStrings(): void {
		$sorted = new ReflectionMethod(CatalogAccessListener::class, 'sortedGroups');

		self::assertSame(['admin', 'b', 'editors'], $sorted->invoke(null, ['editors', 'b', 'admin']));
		self::assertSame(['1', '2'], $sorted->invoke(null, [2, 1]));
		self::assertSame([], $sorted->invoke(null, 'editors'));
		self::assertSame([], $sorted->invoke(null, null));
	}//end testStoredGroupsAreSortedStrings()

	/**
	 * Where the completeness sweep's window starts with this stored mark, as ATOM.
	 *
	 * @param string $mark The stored mark, '' for none.
	 *
	 * @return string
	 */
	private function windowStart(string $mark): string {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime(self::NOW));
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn($mark);

		$job = new CompletenessSweep(
			time: $time,
			sweeps: $this->createMock(CompletenessSweepService::class),
			config: $config,
			logger: $this->createMock(LoggerInterface::class)
		);

		$start = (new ReflectionMethod($job, 'windowStart'))->invoke($job, new DateTimeImmutable(self::NOW));

		return $start->format(DATE_ATOM);
	}//end windowStart()
}//end class
