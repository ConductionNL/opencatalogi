<?php

/**
 * The removal step of a retention run.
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

namespace Unit\Service;

use OCA\OpenCatalogi\Service\RetentionRun;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for RetentionRun::remove().
 */
#[CoversClass(RetentionRun::class)]
class RetentionRunTest extends TestCase {

	/**
	 * Skip where OpenRegister's deletion value is not on the autoload path.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(ObjectDeletion::class) === false) {
			$this->markTestSkipped('OpenRegister ObjectDeletion is not available.');
		}
	}

	/**
	 * An object service that records each deletion and answers $answer.
	 *
	 * @param mixed $answer What deleteObject returns.
	 *
	 * @return object
	 */
	private static function objectService(mixed $answer): object {
		return new class($answer) {
			/**
			 * The recorded deletions.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $deletions = [];

			/**
			 * Build the double.
			 *
			 * @param mixed $answer What deleteObject returns.
			 */
			public function __construct(private readonly mixed $answer) {
			}

			/**
			 * Record a deletion.
			 *
			 * @param ObjectDeletion $deletion The deletion.
			 * @param bool $_rbac Apply RBAC.
			 * @param bool $_multitenancy Apply multitenancy.
			 *
			 * @return mixed
			 */
			public function deleteObject(ObjectDeletion $deletion, bool $_rbac = true, bool $_multitenancy = true): mixed {
				$this->deletions[] = ['deletion' => $deletion, 'rbac' => $_rbac, 'multitenancy' => $_multitenancy];
				return $this->answer;
			}
		};
	}

	/**
	 * The publication is removed from the run's register and schema, outside RBAC and multitenancy.
	 *
	 * @return void
	 */
	public function testRemoveDeletesFromTheRunsRegisterAndSchemaOutsideRbac(): void {
		$objectService = self::objectService(answer: true);
		$run = new RetentionRun(objectService: $objectService, register: 'publication', schema: 'publicatie');

		$this->assertTrue($run->remove(id: 'pub-1'));

		$this->assertCount(1, $objectService->deletions);
		$recorded = $objectService->deletions[0];
		$this->assertSame('pub-1', $recorded['deletion']->uuid);
		$this->assertSame('publication', $recorded['deletion']->target->register);
		$this->assertSame('publicatie', $recorded['deletion']->target->schema);
		$this->assertFalse($recorded['rbac']);
		$this->assertFalse($recorded['multitenancy']);
	}

	/**
	 * A falsy answer from OpenRegister reads as not removed.
	 *
	 * @return void
	 */
	public function testAFalsyAnswerReadsAsNotRemoved(): void {
		$run = new RetentionRun(objectService: self::objectService(answer: null), register: 'publication', schema: 'publicatie');

		$this->assertFalse($run->remove(id: 'pub-2'));
	}
}//end class
