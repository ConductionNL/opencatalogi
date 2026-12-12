<?php

/**
 * Unit tests for BatchPublishGate's approval-sequence lookup: an approval
 * workflow that cannot be consulted refuses, a sequence's status is read
 * through a magic getter, and anything without one reads as no status.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Disclosure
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
 */

declare(strict_types=1);

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\BatchPublishGate;
use OCA\OpenCatalogi\Service\WooService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;
use stdClass;

/**
 * @covers \OCA\OpenCatalogi\Service\Disclosure\BatchPublishGate
 */
final class BatchPublishGateSequenceTest extends TestCase {

	/**
	 * Without OpenRegister's task-sequence mapper, or with one that cannot look up an anchor, the chain cannot be verified.
	 *
	 * @return void
	 */
	public function testAnApprovalWorkflowThatCannotBeConsultedRefuses(): void {
		foreach ([null, new stdClass()] as $mapper) {
			try {
				$this->call(gate: $this->gate(mapper: $mapper), method: 'newestSequence', args: ['batch-1', 'chain-1']);
				self::fail(message: 'a missing approval workflow must refuse');
			} catch (RuntimeException $e) {
				self::assertStringContainsString(needle: 'approval chain "chain-1" cannot be verified', haystack: $e->getMessage());
			}
		}
	}//end testAnApprovalWorkflowThatCannotBeConsultedRefuses()

	/**
	 * The newest sequence anchored on the batch is returned as the mapper answers it.
	 *
	 * @return void
	 */
	public function testTheNewestSequenceOfTheChainIsReturned(): void {
		$sequence = new stdClass();
		$mapper   = new class ($sequence) {
			/**
			 * @param object $sequence The sequence to answer.
			 */
			public function __construct(private readonly object $sequence) {
			}

			/**
			 * @param string $anchorObjectUuid The anchor.
			 * @param string $templateId       The chain.
			 *
			 * @return object|null The sequence.
			 */
			public function findNewestForAnchor(string $anchorObjectUuid, string $templateId): ?object {
				if ($anchorObjectUuid !== 'batch-1' || $templateId !== 'chain-1') {
					return null;
				}

				return $this->sequence;
			}
		};

		$gate = $this->gate(mapper: $mapper);
		self::assertSame(expected: $sequence, actual: $this->call(gate: $gate, method: 'newestSequence', args: ['batch-1', 'chain-1']));
		self::assertNull(actual: $this->call(gate: $gate, method: 'newestSequence', args: ['batch-2', 'chain-1']));
	}//end testTheNewestSequenceOfTheChainIsReturned()

	/**
	 * A status is read through a magic getter; no sequence, or one without a getter, has none.
	 *
	 * @return void
	 */
	public function testAStatusIsReadThroughAMagicGetter(): void {
		$magic = new class {
			/**
			 * @param string       $name      The method.
			 * @param array<mixed> $arguments Its arguments.
			 *
			 * @return string|null The status.
			 */
			public function __call(string $name, array $arguments): ?string {
				if ($name !== 'getStatus') {
					return null;
				}

				return 'completed';
			}
		};

		$gate = $this->gate(mapper: null);
		self::assertSame(expected: 'completed', actual: $this->call(gate: $gate, method: 'statusOf', args: [$magic]));
		self::assertSame(expected: '', actual: $this->call(gate: $gate, method: 'statusOf', args: [null]));
		self::assertSame(expected: '', actual: $this->call(gate: $gate, method: 'statusOf', args: [new stdClass()]));
	}//end testAStatusIsReadThroughAMagicGetter()

	/**
	 * A gate over a Woo service that hands out this task-sequence mapper.
	 *
	 * @param object|null $mapper The mapper.
	 *
	 * @return BatchPublishGate The gate.
	 */
	private function gate(?object $mapper): BatchPublishGate {
		$woo = $this->createMock(originalClassName: WooService::class);
		$woo->method('getTaskSequenceMapper')->willReturn($mapper);
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		return new BatchPublishGate(woo: $woo, l10n: $l10n, logger: $this->createMock(originalClassName: LoggerInterface::class));
	}//end gate()

	/**
	 * Call a private method of the gate.
	 *
	 * @param BatchPublishGate $gate   The gate.
	 * @param string           $method The method.
	 * @param array<mixed>     $args   Its arguments.
	 *
	 * @return mixed What it answers.
	 */
	private function call(BatchPublishGate $gate, string $method, array $args): mixed {
		return (new ReflectionMethod(objectOrMethod: $gate, method: $method))->invokeArgs($gate, $args);
	}//end call()

	/**
	 * A refusal that names no field is passed on with the refusal's own message.
	 *
	 * @return void
	 */
	public function testARefusalWithoutFieldsCarriesItsOwnMessage(): void {
		$refusal = new \OCA\OpenRegister\Exception\HookStoppedException('the hook said no', ['message' => 'the hook said no']);
		try {
			$this->gate(mapper: null)->unlessRefused(publish: static function () use ($refusal): never {
				throw $refusal;
			});
			self::fail(message: 'a refused publication must throw');
		} catch (RuntimeException $e) {
			self::assertSame(expected: 'The batch was not published: the hook said no', actual: $e->getMessage());
			self::assertSame(expected: $refusal, actual: $e->getPrevious());
		}
	}//end testARefusalWithoutFieldsCarriesItsOwnMessage()
}//end class
