<?php

/**
 * Tests units slice twenty-nine of the maintainability change narrowed to one bundle of arguments.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\EdepotHandover;
use OCA\OpenCatalogi\Service\Publication\EmbargoGuard;
use OCA\OpenCatalogi\Service\Publication\ReadyPublicationsService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * An embargo released early, a publication ready for a filter, and a transfer state after the list.
 */
class BundledArgumentsTest extends TestCase {

	/**
	 * Call a private static helper.
	 *
	 * @param string               $class  The class.
	 * @param string               $method The helper.
	 * @param array<string, mixed> $args   Its named arguments.
	 *
	 * @return mixed What it answers.
	 */
	private static function call(string $class, string $method, array $args): mixed {
		$helper = new ReflectionMethod($class, $method);
		return $helper->invokeArgs(null, $args);
	}

	/**
	 * Moving a running embargo earlier releases early; later, unchanged or after it ended does not.
	 *
	 * @return void
	 */
	public function testAnEmbargoMovedEarlierWhileItRunsIsReleasedEarly(): void {
		$now = new DateTimeImmutable('2026-12-06T09:00:00+00:00');
		$old = [EmbargoGuard::PROPERTY => '2026-12-20T00:00:00+00:00'];
		$early = function (array $new, array $stored) use ($now): bool {
			return self::call(
				class: EmbargoGuard::class,
				method: 'releasesEarly',
				args: ['versions' => ['old' => $stored, 'new' => $new], 'now' => $now]
			);
		};

		$this->assertTrue(condition: $early([EmbargoGuard::PROPERTY => '2026-12-10T00:00:00+00:00'], $old));
		$this->assertTrue(condition: $early([EmbargoGuard::PROPERTY => 'not a date'], $old));
		$this->assertFalse(condition: $early([EmbargoGuard::PROPERTY => '2026-12-30T00:00:00+00:00'], $old));
		$this->assertFalse(condition: $early($old, $old));
		$this->assertFalse(
			condition: $early([EmbargoGuard::PROPERTY => '2026-11-01T00:00:00+00:00'], [EmbargoGuard::PROPERTY => '2026-12-01T00:00:00+00:00'])
		);
	}

	/**
	 * An approved publication is ready for its case reference and when approved since the moment.
	 *
	 * @return void
	 */
	public function testAPublicationIsReadyForTheFilterItMeets(): void {
		$publication = ['status' => 'approved', 'caseReference' => 'Z-1', 'approvedAt' => '2026-12-05T10:00:00+00:00'];
		$ready = fn (array $filter, array $row = []): bool => self::call(
			class: ReadyPublicationsService::class,
			method: 'isReady',
			args: ['publication' => ($row + $publication), 'filter' => $filter]
		);

		$this->assertTrue(condition: $ready(['since' => null, 'caseReference' => null]));
		$this->assertTrue(condition: $ready(['since' => new DateTimeImmutable('2026-12-01'), 'caseReference' => 'Z-1']));
		$this->assertFalse(condition: $ready(['since' => null, 'caseReference' => 'Z-2']));
		$this->assertFalse(condition: $ready(['since' => new DateTimeImmutable('2026-12-06'), 'caseReference' => null]));
		$this->assertFalse(condition: $ready(['since' => null, 'caseReference' => null], ['status' => 'draft']));
	}

	/**
	 * A running transfer is left as it is; a finished one is stamped, a failed one with its reason.
	 *
	 * @return void
	 */
	public function testATransferEndsAfterTheListSaysSo(): void {
		$transfer = ['status' => 'running', 'reason' => 'old'];
		$after = fn (array $list): array => self::call(
			class: EdepotHandover::class,
			method: 'afterList',
			args: ['transfer' => $transfer, 'check' => ['list' => $list, 'moment' => '2026-12-06T09:00:00+00:00']]
		);

		$this->assertSame(expected: $transfer, actual: $after(['status' => 'running']));

		$done = $after(['status' => 'completed']);
		$this->assertSame(expected: EdepotHandover::STATUS_TRANSFERRED, actual: $done['status']);
		$this->assertSame(expected: '2026-12-06T09:00:00+00:00', actual: $done['updatedAt']);
		$this->assertArrayNotHasKey(key: 'reason', array: $done);

		$failed = $after(['status' => 'rejected']);
		$this->assertSame(expected: EdepotHandover::STATUS_FAILED, actual: $failed['status']);
		$this->assertArrayHasKey(key: 'reason', array: $failed);
	}
}
