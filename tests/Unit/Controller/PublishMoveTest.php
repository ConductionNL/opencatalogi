<?php

/**
 * Tests for the one-action publish: the checks it makes, in order, before the lifecycle publishes.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\DepublicationServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Controller\PublicationGuard;
use OCA\OpenCatalogi\Controller\PublicationTransitions;
use OCA\OpenCatalogi\Controller\PublishMove;
use OCA\OpenCatalogi\Service\Publication\PublishRefusedException;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Controller\PublishMove
 * @uses \OCA\OpenCatalogi\Controller\PublicationGuard
 * @uses \OCA\OpenCatalogi\Controller\PublicationRefusals
 * @uses \OCA\OpenCatalogi\Service\Publication\PublishRefusedException
 * @uses \OCA\OpenCatalogi\Service\Publication\PublishTransition
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 */
class PublishMoveTest extends TestCase {

	private PublishTransition|MockObject $publisher;

	private DepublicationServiceInterface|MockObject $depublisher;

	/**
	 * The request parameters.
	 *
	 * @var array<string, mixed>
	 */
	private array $params = [];

	/**
	 * The publishes the lifecycle was asked for.
	 *
	 * @var array<int, array<int, string>>
	 */
	private array $published = [];

	protected function setUp(): void {
		$this->publisher = $this->createMock(PublishTransition::class);
		$this->publisher->method('publish')->willReturnCallback(
			function (string $id, string $stored, string $publicationDate): object {
				$this->published[] = [$id, $stored, $publicationDate];
				return new \stdClass();
			}
		);
		$this->depublisher = $this->createMock(DepublicationServiceInterface::class);
	}//end setUp()

	/**
	 * The publish move for a publication in the given state.
	 *
	 * @param string $state The state the publication is in.
	 *
	 * @return PublishMove
	 */
	private function move(string $state): PublishMove {
		$states = $this->createMock(PublicationStateServiceInterface::class);
		$states->method('stateOf')->willReturn($state);
		$states->method('publishedRecord')->willReturn(['publicationDate' => '2026-12-20T10:00:00+00:00']);
		$registers = $this->createMock(PublicationTransitions::class);
		$registers->method('states')->willReturn($states);
		$registers->method('depublisher')->willReturn($this->depublisher);

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			fn (string $name, mixed $default = null): mixed => ($this->params[$name] ?? $default)
		);
		$guard = new PublicationGuard(
			$this->createMock(IUserSession::class),
			$this->createMock(PublicationRightsInterface::class),
			$registers,
			$this->createMock(IL10N::class)
		);

		return new PublishMove(registers: $registers, publisher: $this->publisher, guard: $guard, request: $request);
	}//end move()

	/**
	 * A publication as OpenRegister hands it over.
	 *
	 * @param array<string, mixed> $data The properties.
	 *
	 * @return object
	 */
	private static function publication(array $data): object {
		return new class($data) implements \JsonSerializable {

			/**
			 * @param array<string, mixed> $data The properties.
			 */
			public function __construct(private array $data) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return $this->data;
			}
		};
	}//end publication()

	/**
	 * A draft with documents is published through the lifecycle from its stored state.
	 *
	 * @return void
	 */
	public function testADraftWithDocumentsIsPublished(): void {
		$this->publisher->method('documentCount')->willReturn(2);

		$response = $this->move(state: 'scheduled')->publish('p1', self::publication(['status' => '']));

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['state' => 'public'], $response->getData());
		$this->assertSame([['p1', 'draft', '2026-12-20T10:00:00+00:00']], $this->published);
	}//end testADraftWithDocumentsIsPublished()

	/**
	 * A public or archived publication is a conflict, and nothing else is asked.
	 *
	 * @return void
	 */
	public function testAPublicOrArchivedPublicationIsAConflict(): void {
		$this->publisher->expects($this->never())->method('embargoVeto');

		foreach (['public', 'archived'] as $state) {
			$response = $this->move(state: $state)->publish('p1', self::publication([]));
			$this->assertSame(409, $response->getStatus());
			$this->assertSame(['error' => 'wrong-state', 'state' => $state], $response->getData());
		}

		$this->assertSame([], $this->published);
	}//end testAPublicOrArchivedPublicationIsAConflict()

	/**
	 * An embargo that holds answers 423 with the property and the date.
	 *
	 * @return void
	 */
	public function testAnEmbargoThatHoldsIsLocked(): void {
		$this->publisher->method('embargoVeto')->willReturn(['code' => 'embargo', 'property' => 'embargoUntil', 'embargoUntil' => '2027-01-01']);

		$response = $this->move(state: 'scheduled')->publish('p1', self::publication([]));

		$this->assertSame(423, $response->getStatus());
		$this->assertSame(['error' => 'embargo', 'property' => 'embargoUntil', 'embargoUntil' => '2027-01-01'], $response->getData());
		$this->assertSame([], $this->published);
	}//end testAnEmbargoThatHoldsIsLocked()

	/**
	 * Without documents the publish asks for confirmation; once confirmed it goes ahead.
	 *
	 * @return void
	 */
	public function testWithoutDocumentsThePublishNeedsConfirmation(): void {
		$this->publisher->method('documentCount')->willReturn(0);

		$response = $this->move(state: 'scheduled')->publish('p1', self::publication([]));
		$this->assertSame(409, $response->getStatus());
		$this->assertSame(['error' => 'no-documents', 'documents' => 0], $response->getData());
		$this->assertSame([], $this->published);

		$this->params['confirmNoDocuments'] = 'true';
		$this->assertSame(200, $this->move(state: 'scheduled')->publish('p1', self::publication([]))->getStatus());
		$this->assertCount(1, $this->published);
	}//end testWithoutDocumentsThePublishNeedsConfirmation()

	/**
	 * A frozen withdrawn publication is unfrozen with the given reason, or the default one, before it is published.
	 *
	 * @return void
	 */
	public function testAFrozenWithdrawnPublicationIsUnfrozenFirst(): void {
		$this->publisher->method('documentCount')->willReturn(1);
		$reasons = [];
		$this->depublisher->method('liftWithdrawalFreeze')->willReturnCallback(
			static function (array $publication, string $reason) use (&$reasons): array {
				$reasons[] = $reason;
				return ['unfrozen' => true];
			}
		);
		$frozen = self::publication(['status' => 'withdrawn', '@self' => ['frozen' => true]]);

		$this->move(state: 'withdrawn')->publish('p1', $frozen);
		$this->params['reason'] = '  Besluit herzien ';
		$this->move(state: 'withdrawn')->publish('p1', $frozen);

		$this->assertSame(['Published again', 'Besluit herzien'], $reasons);
		$this->assertCount(2, $this->published);
	}//end testAFrozenWithdrawnPublicationIsUnfrozenFirst()

	/**
	 * A freeze that cannot be lifted answers 409 frozen and publishes nothing.
	 *
	 * @return void
	 */
	public function testAFreezeThatStaysIsAConflict(): void {
		$this->publisher->method('documentCount')->willReturn(1);
		$this->depublisher->method('liftWithdrawalFreeze')->willReturn(['unfrozen' => false, 'unfrozenError' => 'archive hold']);

		$response = $this->move(state: 'withdrawn')->publish('p1', self::publication(['@self' => ['frozen' => true]]));

		$this->assertSame(409, $response->getStatus());
		$this->assertSame(['error' => 'frozen', 'detail' => 'archive hold'], $response->getData());
		$this->assertSame([], $this->published);
	}//end testAFreezeThatStaysIsAConflict()

	/**
	 * A withdrawn publication that is not frozen is published without touching the freeze.
	 *
	 * @return void
	 */
	public function testAnUnfrozenWithdrawnPublicationIsPublishedDirectly(): void {
		$this->publisher->method('documentCount')->willReturn(1);
		$this->depublisher->expects($this->never())->method('liftWithdrawalFreeze');

		$this->assertSame(200, $this->move(state: 'withdrawn')->publish('p1', self::publication(['status' => 'withdrawn']))->getStatus());
		$this->assertSame([['p1', 'withdrawn', '2026-12-20T10:00:00+00:00']], $this->published);
	}//end testAnUnfrozenWithdrawnPublicationIsPublishedDirectly()

	/**
	 * A lifecycle that does not allow the publish answers 422 with the state it refused from.
	 *
	 * @return void
	 */
	public function testARefusedTransitionIsUnprocessable(): void {
		$publisher = $this->createMock(PublishTransition::class);
		$publisher->method('documentCount')->willReturn(1);
		$publisher->method('publish')->willThrowException(new PublishRefusedException('rejected'));
		$this->publisher = $publisher;

		$response = $this->move(state: 'scheduled')->publish('p1', self::publication(['status' => 'rejected']));

		$this->assertSame(422, $response->getStatus());
		$this->assertSame(['error' => 'transition-not-allowed', 'action' => PublishTransition::PUBLISH, 'state' => 'rejected'], $response->getData());
	}//end testARefusedTransitionIsUnprocessable()
}//end class
