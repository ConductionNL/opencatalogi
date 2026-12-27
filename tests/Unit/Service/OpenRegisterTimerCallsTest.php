<?php

/**
 * Tests for OpenRegisterTimerCalls
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\OpenCatalogi\Service\OpenRegisterTimerCalls;
use PHPUnit\Framework\TestCase;

/**
 * Each call reaches OpenRegister 2.1 with its separate arguments and 2.2
 * with its value objects, decided by the signature of the object called.
 */
final class OpenRegisterTimerCallsTest extends TestCase {
	/**
	 * Skip a 2.2 test when OpenRegister 2.2's value objects are not on the path.
	 *
	 * @param string $class A value object the test builds.
	 *
	 * @return void
	 */
	private function needs(string $class): void {
		if (class_exists($class) === false) {
			$this->markTestSkipped('OpenRegister 2.2 is not on the autoload path: ' . $class);
		}
	}//end needs()

	/**
	 * A 2.1 timer engine and mapper, recording every call with its arguments.
	 *
	 * @return object
	 */
	private function release21(): object {
		return new class {
			/** @var array<int, array<mixed>> */
			public array $calls = [];

			public function extend(string $uuid, int $amount, string $unit, string $rationale, ?string $actor=null): string {
				$this->calls[] = ['extend', $uuid, $amount, $unit, $rationale, $actor];
				return 'extended';
			}

			public function suspend(string $uuid, string $reason, ?DateTimeInterface $until=null, ?string $actor=null, ?string $basis=null): string {
				$this->calls[] = ['suspend', $uuid, $reason, $until, $actor, $basis];
				return 'suspended';
			}

			public function resume(string $uuid, string $reason, ?string $actor=null): string {
				$this->calls[] = ['resume', $uuid, $reason, $actor];
				return 'resumed';
			}

			public function findBySubject(string $subjectType, string $subjectUuid, array $states=[]): array {
				$this->calls[] = ['findBySubject', $subjectType, $subjectUuid, $states];
				return ['t1'];
			}

			public function add(DateTimeInterface $start, float $value, string $unit, mixed $calendar=null): string {
				$this->calls[] = ['add', $start->format('Y-m-d'), $value, $unit, $calendar];
				return 'added';
			}

			public function roll(DateTimeInterface $moment, string $roll, mixed $calendar=null): array {
				$this->calls[] = ['roll', $moment->format('Y-m-d'), $roll, $calendar];
				return ['at' => $moment, 'rolledBy' => 'none'];
			}

			public function findAllRuns(?string $flowId=null, int $limit=50): array {
				$this->calls[] = ['findAllRuns', $flowId, $limit];
				return ['run'];
			}
		};
	}//end release21()

	/**
	 * OpenRegister 2.1 gets its separate arguments, unchanged.
	 *
	 * @return void
	 */
	public function testRelease21GetsItsSeparateArguments(): void {
		$or    = $this->release21();
		$start = new DateTimeImmutable('2026-12-24');

		$this->assertSame('extended', OpenRegisterTimerCalls::extend(engine: $or, uuid: 't1', amount: 14, unit: 'calendarDays', rationale: 'complex', actor: 'ann'));
		$this->assertSame('suspended', OpenRegisterTimerCalls::suspend(engine: $or, uuid: 't1', reason: 'clarify', until: null, actor: 'ann', basis: 'clarification'));
		$this->assertSame('resumed', OpenRegisterTimerCalls::resume(engine: $or, uuid: 't1', reason: 'answered', actor: 'ann'));
		$this->assertSame(['t1'], OpenRegisterTimerCalls::timersOf(mapper: $or, type: 'wooRequest', uuid: 'r1'));
		$this->assertSame('added', OpenRegisterTimerCalls::add(calculator: $or, start: $start, value: 42.0, unit: 'calendarDays', calendar: 'nl'));
		$this->assertSame('none', OpenRegisterTimerCalls::roll(calculator: $or, moment: $start, roll: 'next', calendar: 'nl')['rolledBy']);
		$this->assertSame(['run'], OpenRegisterTimerCalls::latestRuns(mapper: $or, flowId: 'f1', limit: 1));

		$this->assertSame(
			[
				['extend', 't1', 14, 'calendarDays', 'complex', 'ann'],
				['suspend', 't1', 'clarify', null, 'ann', 'clarification'],
				['resume', 't1', 'answered', 'ann'],
				['findBySubject', 'wooRequest', 'r1', []],
				['add', '2026-12-24', 42.0, 'calendarDays', 'nl'],
				['roll', '2026-12-24', 'next', 'nl'],
				['findAllRuns', 'f1', 1],
			],
			$or->calls
		);
	}//end testRelease21GetsItsSeparateArguments()

	/**
	 * The 2.2 timer engine gets its requests, each with the actor and a clock.
	 *
	 * @return void
	 */
	public function testRelease22TimerEngineGetsItsValueObjects(): void {
		$this->needs(class: 'OCA\\OpenRegister\\Service\\Flow\\Timer\\TimerExtensionRequest');
		$engine = new class {
			/** @var array<int, array<mixed>> */
			public array $calls = [];

			public function extend(\OCA\OpenRegister\Service\Flow\Timer\TimerExtensionRequest $request, \OCA\OpenRegister\Service\Flow\Timer\FlowTimerAct $act): string {
				$this->calls[] = ['extend', $request->uuid, $request->amount, $request->unit, $request->rationale, $act->actor];
				return 'extended';
			}

			public function suspend(\OCA\OpenRegister\Service\Flow\Timer\TimerSuspension $suspension, \OCA\OpenRegister\Service\Flow\Timer\FlowTimerAct $act): string {
				$this->calls[] = ['suspend', $suspension->uuid, $suspension->reason, $suspension->until, $suspension->basis, $act->actor];
				return 'suspended';
			}

			public function resume(\OCA\OpenRegister\Service\Flow\Timer\TimerDecision $decision, \OCA\OpenRegister\Service\Flow\Timer\FlowTimerAct $act): string {
				$this->calls[] = ['resume', $decision->uuid, $decision->reason, $act->actor];
				return 'resumed';
			}
		};

		$this->assertSame('extended', OpenRegisterTimerCalls::extend(engine: $engine, uuid: 't1', amount: 14, unit: 'calendarDays', rationale: 'complex', actor: 'ann'));
		$this->assertSame('suspended', OpenRegisterTimerCalls::suspend(engine: $engine, uuid: 't1', reason: 'clarify', until: null, actor: null, basis: 'clarification'));
		$this->assertSame('resumed', OpenRegisterTimerCalls::resume(engine: $engine, uuid: 't1', reason: 'answered', actor: 'ann'));

		$this->assertSame(
			[
				['extend', 't1', 14, 'calendarDays', 'complex', 'ann'],
				['suspend', 't1', 'clarify', null, 'clarification', null],
				['resume', 't1', 'answered', 'ann'],
			],
			$engine->calls
		);
	}//end testRelease22TimerEngineGetsItsValueObjects()

	/**
	 * The 2.2 mappers and calculator get their subject, addition, rule and listing.
	 *
	 * @return void
	 */
	public function testRelease22MappersAndCalculatorGetTheirValueObjects(): void {
		$this->needs(class: 'OCA\\OpenRegister\\Db\\FlowRunListing');
		$this->needs(class: 'OCA\\OpenRegister\\Service\\Flow\\Timer\\RollRule');
		$or = new class {
			/** @var array<int, array<mixed>> */
			public array $calls = [];

			public function findBySubject(\OCA\OpenRegister\Db\FlowTimer\TimerSubject $subject, array $states=[]): array {
				$this->calls[] = ['findBySubject', $subject->type, $subject->uuid, $states];
				return ['t1'];
			}

			public function add(\OCA\OpenRegister\Service\Flow\Timer\SlaAddition $addition): string {
				$this->calls[] = ['add', $addition->start->format('Y-m-d'), $addition->value, $addition->unit];
				return 'added';
			}

			public function roll(DateTimeInterface $moment, \OCA\OpenRegister\Service\Flow\Timer\RollRule $rule): array {
				$this->calls[] = ['roll', $moment->format('Y-m-d'), $rule->roll, $rule->calendar];
				return ['at' => $moment, 'rolledBy' => 'none'];
			}

			public function findAllRuns(\OCA\OpenRegister\Db\FlowRunListing $listing, \OCA\OpenRegister\Db\FlowRunViewer $viewer): array {
				$this->calls[] = ['findAllRuns', $listing->filter->flowId, $listing->limit, $viewer->requesterUid];
				return ['run'];
			}
		};
		$start = new DateTimeImmutable('2026-12-24');

		$this->assertSame(['t1'], OpenRegisterTimerCalls::timersOf(mapper: $or, type: 'wooRequest', uuid: 'r1'));
		$this->assertSame('added', OpenRegisterTimerCalls::add(calculator: $or, start: $start, value: 42.0, unit: 'calendarDays', calendar: null));
		$this->assertSame('none', OpenRegisterTimerCalls::roll(calculator: $or, moment: $start, roll: 'next', calendar: null)['rolledBy']);
		$this->assertSame(['run'], OpenRegisterTimerCalls::latestRuns(mapper: $or, flowId: 'f1', limit: 1));

		$this->assertSame(
			[
				['findBySubject', 'wooRequest', 'r1', []],
				['add', '2026-12-24', 42.0, 'calendarDays'],
				['roll', '2026-12-24', 'next', null],
				['findAllRuns', 'f1', 1, null],
			],
			$or->calls
		);
	}//end testRelease22MappersAndCalculatorGetTheirValueObjects()

	/**
	 * A method that does not exist, or takes nothing, is never read as 2.2.
	 *
	 * @return void
	 */
	public function testAMissingOrEmptyMethodIsNotAValueObjectCall(): void {
		$target = new class {
			public function none(): void {
			}
		};

		$this->assertFalse(OpenRegisterTimerCalls::takesValueObject(target: $target, method: 'missing'));
		$this->assertFalse(OpenRegisterTimerCalls::takesValueObject(target: $target, method: 'none'));
		$this->assertFalse(OpenRegisterTimerCalls::secondTakesValueObject(target: $target, method: 'missing'));
	}//end testAMissingOrEmptyMethodIsNotAValueObjectCall()
}//end class
