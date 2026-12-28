<?php

/**
 * Unit tests for RetentionDefaults.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\RetentionDefaults;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers how a decision table's outputs land on a publication.
 */
class RetentionDefaultsTest extends TestCase {

	/**
	 * Build the unit with an evaluator that returns the given object.
	 *
	 * @param object|null $evaluator The evaluator, or null for unavailable.
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return RetentionDefaults The unit.
	 */
	private function unit(?object $evaluator, ?LoggerInterface $logger=null): RetentionDefaults {
		return new RetentionDefaults(
			evaluator: static fn (): ?object => $evaluator,
			logger: ($logger ?? $this->createMock(LoggerInterface::class))
		);
	}//end unit()

	/**
	 * An unavailable evaluator gives no outputs.
	 *
	 * @return void
	 */
	public function testNoEvaluatorGivesNoOutputs(): void {
		$this->assertNull($this->unit(evaluator: null)->outputs(decisionTable: [], category: 'a'));
	}//end testNoEvaluatorGivesNoOutputs()

	/**
	 * The evaluator's outputs are returned for the category.
	 *
	 * @return void
	 */
	public function testOutputsComeFromTheEvaluatorForTheCategory(): void {
		$evaluator = new class {
			public function evaluate(array $table, array $input): array {
				return ['outputs' => ['termMonths' => 12, 'category' => $input['category']]];
			}
		};

		$this->assertSame(
			['termMonths' => 12, 'category' => 'A'],
			$this->unit(evaluator: $evaluator)->outputs(decisionTable: [], category: 'A')
		);
	}//end testOutputsComeFromTheEvaluatorForTheCategory()

	/**
	 * A failing evaluation is logged and gives no outputs, but "no rule matched" is silent.
	 *
	 * @return void
	 */
	public function testFailuresAreLoggedExceptNoRuleMatched(): void {
		$failing = new class {
			public function evaluate(array $table, array $input): array {
				throw new \RuntimeException('boom');
			}
		};
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('boom'));
		$this->assertNull($this->unit(evaluator: $failing, logger: $logger)->outputs(decisionTable: [], category: 'A'));

		$noRule = new class {
			public function evaluate(array $table, array $input): array {
				throw new class ('none') extends \RuntimeException {
					public function getErrorCode(): string {
						return 'no_rule_matched';
					}
				};
			}
		};
		$silent = $this->createMock(LoggerInterface::class);
		$silent->expects($this->never())->method('warning');
		$this->assertNull($this->unit(evaluator: $noRule, logger: $silent)->outputs(decisionTable: [], category: 'A'));
	}//end testFailuresAreLoggedExceptNoRuleMatched()

	/**
	 * Outputs that are not an array give no outputs.
	 *
	 * @return void
	 */
	public function testNonArrayOutputsGiveNone(): void {
		$evaluator = new class {
			public function evaluate(array $table, array $input): array {
				return ['outputs' => 'x'];
			}
		};

		$this->assertNull($this->unit(evaluator: $evaluator)->outputs(decisionTable: [], category: 'A'));
	}//end testNonArrayOutputsGiveNone()

	/**
	 * Outputs fill only the fields the publication has not set, and the expiry follows the term.
	 *
	 * @return void
	 */
	public function testAppliedFillsUnsetFieldsAndComputesExpiry(): void {
		$result = $this->unit(evaluator: null)->applied(
			publication: ['publicationDate' => '2026-01-31'],
			outputs: ['termMonths' => 12, 'action' => 'archive']
		);

		$this->assertSame(12, $result['retentionTermMonths']);
		$this->assertSame('archive', $result['retentionAction']);
		$this->assertNotEmpty($result['retentionExpiresAt']);

		$kept = $this->unit(evaluator: null)->applied(
			publication: ['retentionTermMonths' => 6, 'retentionAction' => 'review', 'retentionExpiresAt' => 'X'],
			outputs: ['termMonths' => 12, 'action' => 'archive']
		);
		$this->assertSame(['retentionTermMonths' => 6, 'retentionAction' => 'review', 'retentionExpiresAt' => 'X'], $kept);

		$unknown = $this->unit(evaluator: null)->applied(publication: [], outputs: ['action' => 'shred']);
		$this->assertArrayNotHasKey('retentionAction', $unknown);
	}//end testAppliedFillsUnsetFieldsAndComputesExpiry()

}//end class
