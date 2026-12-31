<?php

/**
 * Unit tests for the auto-publish listener helpers: the event object data and the outcome log.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters -- PHPUnit assertion and mock helpers take positional arguments.

namespace Unit\Listener;

use OCA\OpenCatalogi\Listener\ReportsAutoPublishOutcome;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The trait names an object's identity in `@self` and logs what EventService did.
 *
 * @covers \OCA\OpenCatalogi\Listener\ReportsAutoPublishOutcome
 *
 * @spec openspec/specs/auto-publishing/spec.md
 */
class ReportsAutoPublishOutcomeTest extends TestCase {

	/**
	 * An object entity serialising to the given data.
	 *
	 * @param array<string, mixed> $data The serialised data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $data): ObjectEntity {
		$entity = $this->getMockBuilder(ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['jsonSerialize', 'getUuid', 'getRegister', 'getSchema'])
			->getMock();
		$entity->method('jsonSerialize')->willReturn($data);
		$entity->method('getUuid')->willReturn('uuid-1');
		$entity->method('getRegister')->willReturn('reg-1');
		$entity->method('getSchema')->willReturn('sch-1');

		return $entity;
	}//end entity()

	/**
	 * A user of the trait, exposing its two private methods and a logger.
	 *
	 * @param LoggerInterface $logger The logger.
	 *
	 * @return object
	 */
	private function user(LoggerInterface $logger): object {
		return new class($logger) {
			use ReportsAutoPublishOutcome;

			/**
			 * Constructor.
			 *
			 * @param LoggerInterface $logger The logger the trait writes to.
			 */
			public function __construct(private readonly LoggerInterface $logger) {
			}

			/**
			 * The object data for an event.
			 *
			 * @param ObjectEntity $entity The entity.
			 *
			 * @return array
			 */
			public function data(ObjectEntity $entity): array {
				return $this->eventObjectData(objectEntity: $entity);
			}

			/**
			 * Log a result.
			 *
			 * @param array $result The EventService result.
			 * @param array $about  The event name and object id.
			 *
			 * @return void
			 */
			public function report(array $result, array $about): void {
				$this->logAutoPublishOutcome(result: $result, about: $about);
			}
		};
	}//end user()

	/**
	 * The object's own data is kept and its identity is written into `@self`, over what was there.
	 *
	 * @return void
	 */
	public function testTheObjectDataGetsItsIdentityInSelf(): void {
		$user = $this->user(logger: $this->createMock(LoggerInterface::class));

		$data = $user->data($this->entity(['title' => 'Rapport', '@self' => ['id' => 'old', 'owner' => 'alice']]));

		$this->assertSame('Rapport', $data['title']);
		$this->assertSame(
			['id' => 'uuid-1', 'owner' => 'alice', 'uuid' => 'uuid-1', 'register' => 'reg-1', 'schema' => 'sch-1'],
			$data['@self']
		);
	}//end testTheObjectDataGetsItsIdentityInSelf()

	/**
	 * An object that serialised without `@self` gets one.
	 *
	 * @return void
	 */
	public function testAMissingSelfBlockIsCreated(): void {
		$user = $this->user(logger: $this->createMock(LoggerInterface::class));

		$data = $user->data($this->entity(['title' => 'Rapport']));

		$this->assertSame(['id' => 'uuid-1', 'uuid' => 'uuid-1', 'register' => 'reg-1', 'schema' => 'sch-1'], $data['@self']);
	}//end testAMissingSelfBlockIsCreated()

	/**
	 * A processed event is logged once with what was published; nothing else is logged.
	 *
	 * @return void
	 */
	public function testAProcessedEventIsLoggedWithWhatWasPublished(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with(
			'OpenCatalogi: Processed object creation event',
			['objectId' => 'o-1', 'published' => 2, 'attachmentsPublished' => 3]
		);
		$logger->expects($this->never())->method('error');

		$this->user(logger: $logger)->report(
			['processed' => 1, 'published' => 2, 'attachmentsPublished' => 3, 'errors' => []],
			['event' => 'creation', 'objectId' => 'o-1']
		);
	}//end testAProcessedEventIsLoggedWithWhatWasPublished()

	/**
	 * Every reported error is logged on its own; an event that processed nothing is not logged as processed.
	 *
	 * @return void
	 */
	public function testEachErrorIsLoggedAndAnIdleEventIsNot(): void {
		$logged = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		$logger->expects($this->exactly(2))->method('error')->willReturnCallback(
			function (string $message, array $context) use (&$logged): void {
				$logged[] = [$message, $context];
			}
		);

		$this->user(logger: $logger)->report(
			['processed' => 0, 'published' => 0, 'attachmentsPublished' => 0, 'errors' => ['first', 'second']],
			['event' => 'update', 'objectId' => 'o-2']
		);

		$this->assertSame(
			[
				['OpenCatalogi: Error processing object update event', ['error' => 'first', 'objectId' => 'o-2']],
				['OpenCatalogi: Error processing object update event', ['error' => 'second', 'objectId' => 'o-2']],
			],
			$logged
		);
	}//end testEachErrorIsLoggedAndAnIdleEventIsNot()
}//end class
