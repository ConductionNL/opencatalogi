<?php

/**
 * The OpenRegister services of the batch workflow are resolved once, and again after a failure.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\BatchWorkflowLeaves;
use OCA\OpenCatalogi\Service\RegisterBindings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(BatchWorkflowLeaves::class)]
final class BatchWorkflowLeavesTest extends TestCase {

	public function testAServiceIsResolvedOnceAndKept(): void {
		$deck     = new \stdClass();
		$bindings = $this->createMock(RegisterBindings::class);
		$bindings->expects(self::once())->method('service')->with('OCA\OpenRegister\Service\DeckCardService')->willReturn($deck);
		$leaves = new BatchWorkflowLeaves(bindings: $bindings, logger: $this->createMock(LoggerInterface::class));

		self::assertSame($deck, $leaves->deckCardService());
		self::assertSame($deck, $leaves->deckCardService());
	}//end testAServiceIsResolvedOnceAndKept()

	public function testAnUnavailableServiceIsNullAndWarnedAboutAndTriedAgainNextTime(): void {
		$bindings = $this->createMock(RegisterBindings::class);
		$bindings->expects(self::exactly(2))->method('service')->willThrowException(new RuntimeException('gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::exactly(2))->method('warning')->with(self::stringContains('TaskSequenceMapper unavailable: gone'));
		$leaves = new BatchWorkflowLeaves(bindings: $bindings, logger: $logger);

		self::assertNull($leaves->taskSequenceMapper());
		self::assertNull($leaves->taskSequenceMapper());
	}//end testAnUnavailableServiceIsNullAndWarnedAboutAndTriedAgainNextTime()

	public function testATransitionRunsOnTheEngineAndReturnsTheBatch(): void {
		$engine = new class {
			/**
			 * The engine's transition.
			 *
			 * @param string $id     The batch.
			 * @param string $action The action.
			 * @param array  $data   The inputs.
			 *
			 * @return array The batch after it.
			 */
			public function transition(string $id, string $action, array $data): array {
				return ['id' => $id, 'action' => $action, 'data' => $data];
			}
		};
		$bindings = $this->createMock(RegisterBindings::class);
		$bindings->method('service')->with(BatchWorkflowLeaves::TRANSITION_ENGINE)->willReturn($engine);
		$leaves = new BatchWorkflowLeaves(bindings: $bindings, logger: $this->createMock(LoggerInterface::class));

		self::assertSame(
			['id' => 'b-1', 'action' => 'reject', 'data' => ['reason' => 'no']],
			$leaves->runTransition(batchId: 'b-1', transition: ['action' => 'reject', 'data' => ['reason' => 'no']])
		);
	}//end testATransitionRunsOnTheEngineAndReturnsTheBatch()

	public function testATransitionWithoutAnEngineIsRefused(): void {
		$bindings = $this->createMock(RegisterBindings::class);
		$bindings->method('service')->willThrowException(new RuntimeException('gone'));
		$leaves = new BatchWorkflowLeaves(bindings: $bindings, logger: $this->createMock(LoggerInterface::class));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('lifecycle engine unavailable');
		$leaves->runTransition(batchId: 'b-1', transition: ['action' => 'submit', 'data' => []]);
	}//end testATransitionWithoutAnEngineIsRefused()
}//end class
