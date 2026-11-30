<?php

/**
 * Unit tests for StatutoryTerm.
 *
 * Nothing here recomputes a deadline, and the tests are written so they cannot
 * pretend to. What they assert is the handover: that the configuration this app
 * hands the engine declares the Woo term, that the bound on the extension is
 * DECLARED TO the engine rather than counted alongside it, and that a refusal
 * from the engine arrives at the caller as a refusal and not as a success.
 *
 * The engine is faked as a duck-typed object, the same way the consumed
 * ObjectService is faked elsewhere in this suite. The fake reproduces exactly two
 * behaviours of the real one, both read out of
 * `OCA\OpenRegister\Service\Flow\Timer\FlowTimerService`: `extend()` refuses once
 * `extension_count >= extension_max`, and `suspend()` leaves the term with no
 * fire moment.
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

namespace Unit\Service\Disclosure;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Disclosure\StatutoryTerm;
use OCA\OpenCatalogi\Service\Disclosure\TermEngineUnavailableException;
use OCA\OpenCatalogi\Service\Disclosure\TermRefusedException;
use OCA\OpenRegister\Db\FlowTimer\TimerSubject;
use OCA\OpenRegister\Service\Flow\Timer\FlowTimerAct;
use OCA\OpenRegister\Service\Flow\Timer\TimerDecision;
use OCA\OpenRegister\Service\Flow\Timer\TimerExtensionRequest;
use OCA\OpenRegister\Service\Flow\Timer\TimerSuspension;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * A duck-typed stand-in for one of the engine's terms.
 */
class FakeFlowTimer {

	public function __construct(
		private string $uuid,
		private ?string $fireAt,
		private string $state,
		private int $extensionCount,
		private int $extensionMax,
	) {
	}//end __construct()

	public function getUuid(): string {
		return $this->uuid;
	}//end getUuid()

	public function getFireAt(): ?string {
		return $this->fireAt;
	}//end getFireAt()

	public function getState(): string {
		return $this->state;
	}//end getState()

	public function getExtensionCount(): int {
		return $this->extensionCount;
	}//end getExtensionCount()

	public function getExtensionMax(): int {
		return $this->extensionMax;
	}//end getExtensionMax()

	public function withExtension(string $fireAt): self {
		return new self($this->uuid, $fireAt, 'armed', ($this->extensionCount + 1), $this->extensionMax);
	}//end withExtension()

	public function suspended(): self {
		// The real engine sets fire_at to NULL on suspend, which is the whole
		// point of a suspension holding elapsed time rather than a moment.
		return new self($this->uuid, null, 'suspended', $this->extensionCount, $this->extensionMax);
	}//end suspended()

	public function resumed(string $fireAt): self {
		return new self($this->uuid, $fireAt, 'armed', $this->extensionCount, $this->extensionMax);
	}//end resumed()
}//end class

/**
 * A term that answers only through magic getters, as OpenRegister's FlowTimer
 * entity does: method_exists() is false for every one of them.
 */
class MagicFlowTimer {

	/**
	 * @param array<string, mixed> $fields The term's fields by name.
	 */
	public function __construct(
		private array $fields,
	) {
	}//end __construct()

	/**
	 * Answer getX() from the field x, as an OCP entity does.
	 *
	 * @param string $name The method.
	 * @param array<int, mixed> $arguments Unused.
	 *
	 * @return mixed
	 */
	public function __call(string $name, array $arguments): mixed {
		if (str_starts_with($name, 'get') === false) {
			throw new \BadFunctionCallException($name);
		}

		return ($this->fields[lcfirst(substr($name, 3))] ?? null);
	}//end __call()
}//end class

/**
 * A duck-typed stand-in for the engine, reproducing its extension bound and its
 * suspension semantics.
 */
class FakeTermEngine {

	/** @var array<string, FakeFlowTimer> */
	public array $terms = [];

	/** @var array<int, array<string, mixed>> */
	public array $armedConfigs = [];

	/** @var array<int, array<string, mixed>> */
	public array $calls = [];

	public function arm(array $config, ?string $actor): FakeFlowTimer {
		$this->armedConfigs[] = $config;
		$timer = new FakeFlowTimer(
			'timer-1',
			'2026-03-30T09:00:00+00:00',
			'armed',
			0,
			(int)($config['extensionMax'] ?? 1)
		);
		$this->terms[$timer->getUuid()] = $timer;

		return $timer;
	}//end arm()

	public function extend(TimerExtensionRequest $request, FlowTimerAct $act): FakeFlowTimer {
		$uuid = $request->uuid;
		$this->calls[] = ['op' => 'extend', 'amount' => $request->amount, 'unit' => $request->unit, 'rationale' => $request->rationale, 'actor' => $act->actor];
		$timer = $this->terms[$uuid];

		// The real refusal, from FlowTimerService::extend().
		if ($timer->getExtensionCount() >= $timer->getExtensionMax()) {
			throw new \RuntimeException(
				sprintf(
					"Timer '%s' has reached its extension bound of %d; a further extension requires the separately authorized override.",
					$uuid,
					$timer->getExtensionMax()
				)
			);
		}

		$this->terms[$uuid] = $timer->withExtension('2026-04-13T09:00:00+00:00');

		return $this->terms[$uuid];
	}//end extend()

	public function suspend(TimerSuspension $suspension, FlowTimerAct $act): FakeFlowTimer {
		$uuid = $suspension->uuid;
		$this->calls[] = ['op' => 'suspend', 'reason' => $suspension->reason, 'basis' => $suspension->basis, 'actor' => $act->actor];
		if (trim($suspension->reason) === '') {
			throw new \RuntimeException('Suspending a term requires a non-empty reason.');
		}

		$this->terms[$uuid] = $this->terms[$uuid]->suspended();

		return $this->terms[$uuid];
	}//end suspend()

	public function resume(TimerDecision $decision, FlowTimerAct $act): FakeFlowTimer {
		$uuid = $decision->uuid;
		$this->calls[] = ['op' => 'resume', 'reason' => $decision->reason, 'actor' => $act->actor];
		if ($this->terms[$uuid]->getState() !== 'suspended') {
			throw new \RuntimeException('Timer cannot be resumed: its state is not suspended.');
		}

		$this->terms[$uuid] = $this->terms[$uuid]->resumed('2026-04-02T09:00:00+00:00');

		return $this->terms[$uuid];
	}//end resume()

	public function describe(object $timer, mixed $now = null): array {
		return [
			'overdue' => false,
			'remaining' => 10.0,
			'unit' => 'calendarDays',
			'overdueBy' => null,
			'fireAt' => $timer->getFireAt(),
			'state' => $timer->getState(),
			'unrolledAt' => null,
			'rolledBy' => null,
		];
	}//end describe()
}//end class

/**
 * A duck-typed stand-in for the engine's store.
 */
class FakeTermStore {

	public function __construct(
		private FakeTermEngine $engine,
	) {
	}//end __construct()

	public function findByUuid(string $uuid): FakeFlowTimer {
		if (isset($this->engine->terms[$uuid]) === false) {
			throw new \RuntimeException('not found');
		}

		return $this->engine->terms[$uuid];
	}//end findByUuid()

	/**
	 * The subjects the store was asked for.
	 *
	 * @var array<int, object>
	 */
	public array $subjects = [];

	public function findBySubject(object $subject, array $states = []): array {
		$this->subjects[] = $subject;
		return array_values($this->engine->terms);
	}//end findBySubject()
}//end class

/**
 * Unit tests for StatutoryTerm.
 */
class StatutoryTermTest extends TestCase {

	private FakeTermEngine $engine;

	/**
	 * The fake store, to read the subjects it was asked for.
	 *
	 * @var FakeTermStore
	 */
	private FakeTermStore $store;
	private StatutoryTerm $terms;

	/**
	 * Wire the service onto the fake engine, through the container, exactly as
	 * it resolves it in production.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->engine = new FakeTermEngine();
		$store = new FakeTermStore($this->engine);
		$this->store = $store;

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($store) {
				if ($id === 'OCA\OpenRegister\Service\Flow\Timer\FlowTimerService') {
					return $this->engine;
				}

				if ($id === 'OCA\OpenRegister\Db\FlowTimerMapper') {
					return $store;
				}

				throw new \RuntimeException('not bound: ' . $id);
			}
		);

		$this->terms = new StatutoryTerm(
			$container,
			$this->createMock(LoggerInterface::class),
			$this->appManager(installed: true)
		);

	}//end setUp()

	/**
	 * An app manager that answers whether OpenRegister is installed.
	 *
	 * @param bool $installed What it answers.
	 *
	 * @return IAppManager The app manager.
	 */
	private function appManager(bool $installed): IAppManager {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn($installed);

		return $appManager;
	}//end appManager()

	/**
	 * The configuration handed to the engine IS the Dutch Woo term.
	 *
	 * Every value here is load-bearing and every one of them is a value the
	 * engine refuses or silently reads differently if it is wrong: `calendarDays`
	 * is one of three accepted units, `next` is one of three accepted rolls and an
	 * unknown one is refused rather than read as `none`, `wettelijk` is what makes
	 * a missed term a recorded breach, and `object` is one of the three subject
	 * types the engine accepts at all.
	 *
	 * @return void
	 */
	public function testTheTermConfigurationDeclaresTheDutchWooTerm(): void {
		$config = $this->terms->termConfig(
			requestUuid: 'req-1',
			reference: 'WOO-2026-ABCDEF',
			receivedAt: new DateTimeImmutable('2026-03-02T09:00:00+00:00')
		);

		$this->assertSame('object', $config['subjectType']);
		$this->assertSame('req-1', $config['subjectUuid']);
		$this->assertSame('expiry', $config['purpose']);
		$this->assertSame('wettelijk', $config['legalEffect']);
		$this->assertSame(28, $config['sla']['value'], 'The Woo decision term is four weeks.');
		$this->assertSame('calendarDays', $config['sla']['unit']);
		$this->assertSame('next', $config['sla']['rollToWorkingDay'], 'Algemene termijnenwet: roll off a non-working day.');
		$this->assertSame('woo-request-received', $config['anchorEvent']);
		$this->assertSame('Woo art. 4.4 lid 1', $config['metadata']['basis']);
		$this->assertSame('woo-request-decision-term', $config['metadata']['kind']);

	}//end testTheTermConfigurationDeclaresTheDutchWooTerm()

	/**
	 * The BOUND is declared to the engine, and the engine is what holds it.
	 *
	 * This is the assertion that matters more than the refusal test below: a
	 * count kept in this app can disagree with the engine's, and the engine's is
	 * the one that decides.
	 *
	 * @return void
	 */
	public function testTheExtensionBoundIsDeclaredToTheEngine(): void {
		$this->terms->arm(
			requestUuid: 'req-1',
			reference: 'WOO-2026-ABCDEF',
			receivedAt: new DateTimeImmutable('2026-03-02T09:00:00+00:00'),
			actor: 'alice'
		);

		$this->assertCount(1, $this->engine->armedConfigs);
		$this->assertSame(1, $this->engine->armedConfigs[0]['extensionMax'], 'The engine must be told the bound is one.');

	}//end testTheExtensionBoundIsDeclaredToTheEngine()

	/**
	 * The armed term reports the due date, the count and whether it can still be
	 * extended.
	 *
	 * @return void
	 */
	public function testAnArmedTermReportsItsDueDateAndItsHeadroom(): void {
		$term = $this->terms->arm(
			requestUuid: 'req-1',
			reference: 'WOO-2026-ABCDEF',
			receivedAt: new DateTimeImmutable('2026-03-02T09:00:00+00:00'),
			actor: 'alice'
		);

		$this->assertSame('timer-1', $term['timer']);
		$this->assertSame('2026-03-30T09:00:00+00:00', $term['dueAt']);
		$this->assertSame('armed', $term['state']);
		$this->assertSame(0, $term['extensionCount']);
		$this->assertSame(1, $term['extensionMax']);
		$this->assertTrue($term['extendable']);

	}//end testAnArmedTermReportsItsDueDateAndItsHeadroom()

	/**
	 * The first extension is granted, for the two weeks the law allows.
	 *
	 * @return void
	 */
	public function testTheFirstExtensionIsGrantedForTwoWeeks(): void {
		$this->arm();

		$term = $this->terms->extendOnce(timerUuid: 'timer-1', rationale: 'The set is large.', actor: 'alice');

		$this->assertSame(14, $this->engine->calls[0]['amount'], 'The Woo extension is two weeks.');
		$this->assertSame('calendarDays', $this->engine->calls[0]['unit']);
		$this->assertSame('alice', $this->engine->calls[0]['actor'], 'The acting user reaches the engine on its act.');
		$this->assertSame(1, $term['extensionCount']);
		$this->assertFalse($term['extendable'], 'After the one extension the term must report no headroom left.');

	}//end testTheFirstExtensionIsGrantedForTwoWeeks()

	/**
	 * 🔴 The SECOND extension is REFUSED, and arrives as a refusal.
	 *
	 * @return void
	 */
	public function testTheSecondExtensionIsRefused(): void {
		$this->arm();
		$this->terms->extendOnce(timerUuid: 'timer-1', rationale: 'The set is large.', actor: 'alice');

		$this->expectException(TermRefusedException::class);
		$this->expectExceptionMessageMatches('/extension bound of 1/');
		$this->terms->extendOnce(timerUuid: 'timer-1', rationale: 'Still large.', actor: 'alice');

	}//end testTheSecondExtensionIsRefused()

	/**
	 * A refused second extension leaves the term exactly as it was.
	 *
	 * @return void
	 */
	public function testARefusedSecondExtensionChangesNothing(): void {
		$this->arm();
		$this->terms->extendOnce(timerUuid: 'timer-1', rationale: 'The set is large.', actor: 'alice');
		$before = $this->terms->describe(timerUuid: 'timer-1');

		try {
			$this->terms->extendOnce(timerUuid: 'timer-1', rationale: 'Still large.', actor: 'alice');
			$this->fail('The second extension must be refused.');
		} catch (TermRefusedException $e) {
			$after = $this->terms->describe(timerUuid: 'timer-1');
			$this->assertSame($before['dueAt'], $after['dueAt']);
			$this->assertSame(1, $after['extensionCount']);
		}

	}//end testARefusedSecondExtensionChangesNothing()

	/**
	 * A pause suspends the term, cites the clarification ground, and leaves it
	 * with no due moment while it is held.
	 *
	 * @return void
	 */
	public function testAPauseSuspendsTheTermAndLeavesNoDueMoment(): void {
		$this->arm();

		$term = $this->terms->pause(timerUuid: 'timer-1', reason: 'The request is too general.', actor: 'alice');

		$this->assertSame('suspended', $term['state']);
		$this->assertNull($term['dueAt'], 'A suspended term holds elapsed time, so it has no due moment.');
		$this->assertSame('Woo art. 4.1 lid 4', $this->engine->calls[0]['basis']);

	}//end testAPauseSuspendsTheTermAndLeavesNoDueMoment()

	/**
	 * A resume puts the term back on the clock.
	 *
	 * @return void
	 */
	public function testAResumePutsTheTermBackOnTheClock(): void {
		$this->arm();
		$this->terms->pause(timerUuid: 'timer-1', reason: 'The request is too general.', actor: 'alice');

		$term = $this->terms->resume(timerUuid: 'timer-1', reason: 'The requester answered.', actor: 'alice');

		$this->assertSame('armed', $term['state']);
		$this->assertSame('2026-04-02T09:00:00+00:00', $term['dueAt']);

	}//end testAResumePutsTheTermBackOnTheClock()

	/**
	 * Resuming a term that is not suspended is refused.
	 *
	 * @return void
	 */
	public function testResumingARunningTermIsRefused(): void {
		$this->arm();

		$this->expectException(TermRefusedException::class);
		$this->terms->resume(timerUuid: 'timer-1', reason: 'Nothing to resume.', actor: 'alice');

	}//end testResumingARunningTermIsRefused()

	/**
	 * An unavailable engine is told apart from a refusal, because the answers
	 * differ: one is the system working and the other is a term nobody counts.
	 *
	 * @return void
	 */
	public function testAnUnavailableEngineIsNotARefusal(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('not installed'));
		$terms = new StatutoryTerm(
			$container,
			$this->createMock(LoggerInterface::class),
			$this->appManager(installed: true)
		);

		$this->expectException(TermEngineUnavailableException::class);
		$terms->arm(
			requestUuid: 'req-1',
			reference: 'WOO-2026-ABCDEF',
			receivedAt: new DateTimeImmutable('2026-03-02T09:00:00+00:00'),
			actor: 'alice'
		);

	}//end testAnUnavailableEngineIsNotARefusal()

	/**
	 * Arm a term for the tests that work one.
	 *
	 * @return void
	 */
	private function arm(): void {
		$this->terms->arm(
			requestUuid: 'req-1',
			reference: 'WOO-2026-ABCDEF',
			receivedAt: new DateTimeImmutable('2026-03-02T09:00:00+00:00'),
			actor: 'alice'
		);
		$this->engine->calls = [];

	}//end arm()
	/**
	 * Build a term service over a container that answers only what the test asks
	 * it to.
	 *
	 * @param bool $engineBound Whether the FlowTimerService resolves.
	 * @param bool $storeBound Whether the FlowTimerMapper resolves.
	 * @param bool $installed Whether OpenRegister is installed.
	 *
	 * @return StatutoryTerm The service.
	 */
	private function buildTerms(
		bool $engineBound = true,
		bool $storeBound = true,
		bool $installed = true,
	): StatutoryTerm {
		$store = new FakeTermStore($this->engine);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($store, $engineBound, $storeBound) {
				if ($id === 'OCA\OpenRegister\Service\Flow\Timer\FlowTimerService') {
					if ($engineBound === false) {
						throw new \RuntimeException('not bound');
					}

					return $this->engine;
				}

				if ($id === 'OCA\OpenRegister\Db\FlowTimerMapper') {
					if ($storeBound === false) {
						throw new \RuntimeException('not bound');
					}

					return $store;
				}

				throw new \RuntimeException('not bound: ' . $id);
			}
		);

		return new StatutoryTerm(
			$container,
			$this->createMock(LoggerInterface::class),
			$this->appManager(installed: $installed)
		);

	}//end buildTerms()

	/**
	 * ADR-083: without OpenRegister installed the engine refuses by name, so the
	 * refusal reads as a missing app rather than a container key.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterInstalledTheEngineRefusesByName(): void {
		$terms = $this->buildTerms(installed: false);

		$this->expectException(TermEngineUnavailableException::class);
		$this->expectExceptionMessageMatches('/OpenRegister is not installed/');
		$terms->describe(timerUuid: 'timer-1');

	}//end testWithoutOpenRegisterInstalledTheEngineRefusesByName()

	/**
	 * An unreadable term store is unavailability, not a refusal: one is the
	 * system working and the other is a term nobody counts.
	 *
	 * @return void
	 */
	public function testAnUnresolvableTermStoreIsUnavailabilityNotARefusal(): void {
		$terms = $this->buildTerms(storeBound: false);

		$this->expectException(TermEngineUnavailableException::class);
		$this->expectExceptionMessageMatches('/term store is unavailable/');
		$terms->describe(timerUuid: 'timer-1');

	}//end testAnUnresolvableTermStoreIsUnavailabilityNotARefusal()

	/**
	 * A term the store does not hold is a refusal, and the engine's own message
	 * is carried through.
	 *
	 * @return void
	 */
	public function testReadingATermThatIsNotThereIsARefusal(): void {
		$this->expectException(TermRefusedException::class);
		$this->terms->describe(timerUuid: 'timer-nope');

	}//end testReadingATermThatIsNotThereIsARefusal()

	/**
	 * Arming against an engine that refuses is a refusal carrying the engine's
	 * message, not a silent success.
	 *
	 * @return void
	 */
	public function testAnEngineThatRefusesToArmIsReportedAsARefusal(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id): object {
				if ($id === 'OCA\OpenRegister\Service\Flow\Timer\FlowTimerService') {
					return new class {
						public function arm(array $config, ?string $actor): object {
							throw new \RuntimeException('the anchor event is unknown to this engine');
						}
					};
				}

				throw new \RuntimeException('not bound: ' . $id);
			}
		);
		$terms = new StatutoryTerm(
			$container,
			$this->createMock(LoggerInterface::class),
			$this->appManager(installed: true)
		);

		$this->expectException(TermRefusedException::class);
		$this->expectExceptionMessageMatches('/anchor event is unknown/');
		$terms->arm(
			requestUuid: 'req-1',
			reference: 'WOO-2026-ABCDEF',
			receivedAt: new DateTimeImmutable('2026-03-02T09:00:00+00:00'),
			actor: 'alice'
		);

	}//end testAnEngineThatRefusesToArmIsReportedAsARefusal()

	/**
	 * A suspension without a reason is refused by the engine, and the refusal
	 * reaches the caller rather than being swallowed.
	 *
	 * @return void
	 */
	public function testASuspensionWithoutAReasonIsRefused(): void {
		$this->arm();

		$this->expectException(TermRefusedException::class);
		$this->terms->pause(timerUuid: 'timer-1', reason: '   ', actor: 'alice');

	}//end testASuspensionWithoutAReasonIsRefused()

	/**
	 * Every term armed against one request is reported, with the engine's
	 * derivation and the two numbers an officer answers for.
	 *
	 * @return void
	 */
	public function testEveryTermOfOneRequestIsReported(): void {
		$this->arm();

		$rows = $this->terms->forRequest(requestUuid: 'req-1');

		$this->assertCount(1, $rows);
		$this->assertSame('timer-1', $rows[0]['timer']);
		$this->assertSame('2026-03-30T09:00:00+00:00', $rows[0]['dueAt']);
		$this->assertSame(0, $rows[0]['extensionCount']);
		$this->assertSame(1, $rows[0]['extensionMax']);
		$this->assertTrue($rows[0]['extendable']);
		$this->assertCount(expectedCount: 1, haystack: $this->store->subjects);
		$this->assertInstanceOf(
			expected: TimerSubject::class,
			actual: $this->store->subjects[0],
			message: 'The store is asked by the subject openregister main takes.'
		);
		$this->assertSame(expected: 'object', actual: $this->store->subjects[0]->type);
		$this->assertSame(expected: 'req-1', actual: $this->store->subjects[0]->uuid);

	}//end testEveryTermOfOneRequestIsReported()

	/**
	 * OpenRegister's term answers through magic getters; its uuid and its
	 * extensions are still reported, so an extended term is stored as extended
	 * and its timer can be found again.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-request-intake-hands-over-to-dossiq/specs/woo-request-intake/spec.md#requirement-every-stored-request-is-migrated-with-its-term-and-opencatalogis-timer-is-stopped-after-req-whd-003
	 */
	public function testATermWithOnlyMagicGettersReportsItsUuidAndExtensions(): void {
		$this->engine->terms = [
			'timer-9' => new MagicFlowTimer(
				fields: ['uuid' => 'timer-9', 'fireAt' => '2026-12-22T09:00:00+00:00', 'state' => 'armed', 'extensionCount' => 1, 'extensionMax' => 1]
			),
		];

		$rows = $this->terms->forRequest(requestUuid: 'req-1');

		$this->assertSame(expected: 'timer-9', actual: $rows[0]['timer'], message: 'The uuid is read through the magic getter.');
		$this->assertSame(expected: 1, actual: $rows[0]['extensionCount']);
		$this->assertSame(expected: 1, actual: $rows[0]['extensionMax']);
		$this->assertFalse(condition: $rows[0]['extendable'], message: 'A term extended once may not be extended again.');

	}//end testATermWithOnlyMagicGettersReportsItsUuidAndExtensions()

	/**
	 * A request with no term reports no rows rather than a row of zeroes.
	 *
	 * @return void
	 */
	public function testARequestWithNoTermReportsNoRows(): void {
		$this->assertSame([], $this->terms->forRequest(requestUuid: 'req-1'));

	}//end testARequestWithNoTermReportsNoRows()

	/**
	 * A store that answers with something other than terms is skipped rather
	 * than read as a term.
	 *
	 * @return void
	 */
	public function testAStoreRowThatIsNotATermIsSkipped(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if ($id === 'OCA\OpenRegister\Service\Flow\Timer\FlowTimerService') {
					return $this->engine;
				}

				return new class {
					public function findBySubject(object $subject, array $states = []): array {
						return ['not a term at all'];
					}
				};
			}
		);
		$terms = new StatutoryTerm(
			$container,
			$this->createMock(LoggerInterface::class),
			$this->appManager(installed: true)
		);

		$this->assertSame([], $terms->forRequest(requestUuid: 'req-1'));

	}//end testAStoreRowThatIsNotATermIsSkipped()

	/**
	 * A store that answers with something other than a list reports no rows.
	 *
	 * @return void
	 */
	public function testAStoreAnswerThatIsNotAListReportsNoRows(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if ($id === 'OCA\OpenRegister\Service\Flow\Timer\FlowTimerService') {
					return $this->engine;
				}

				return new class {
					public function findBySubject(object $subject, array $states = []): mixed {
						return null;
					}
				};
			}
		);
		$terms = new StatutoryTerm(
			$container,
			$this->createMock(LoggerInterface::class),
			$this->appManager(installed: true)
		);

		$this->assertSame([], $terms->forRequest(requestUuid: 'req-1'));

	}//end testAStoreAnswerThatIsNotAListReportsNoRows()

	/**
	 * An engine that describes a term with something other than an array still
	 * reports the two numbers, rather than failing on the derivation.
	 *
	 * @return void
	 */
	public function testATermIsStillReportedWhenTheEngineDescribesNothing(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id): object {
				if ($id === 'OCA\OpenRegister\Service\Flow\Timer\FlowTimerService') {
					return new class {
						public function describe(object $timer, mixed $now = null): mixed {
							return null;
						}
					};
				}

				return new class {
					public function findByUuid(string $uuid): object {
						return new class {
						};
					}
				};
			}
		);
		$terms = new StatutoryTerm(
			$container,
			$this->createMock(LoggerInterface::class),
			$this->appManager(installed: true)
		);

		$report = $terms->describe(timerUuid: 'timer-1');

		$this->assertSame('', $report['timer']);
		$this->assertNull($report['dueAt']);
		$this->assertSame(0, $report['extensionCount']);
		$this->assertSame(1, $report['extensionMax']);

	}//end testATermIsStillReportedWhenTheEngineDescribesNothing()
}//end class
