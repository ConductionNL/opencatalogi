<?php

/**
 * The batch workflow's collaborators are built once each, in the order WooService stores them.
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
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\BatchCollaborators;
use OCA\OpenCatalogi\Service\Disclosure\BatchObjectStore;
use OCA\OpenCatalogi\Service\Disclosure\BatchRecords;
use OCA\OpenCatalogi\Service\Disclosure\BatchWorkflowLeaves;
use OCA\OpenCatalogi\Service\Disclosure\InventoryListStore;
use OCA\OpenCatalogi\Service\RegisterBindings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for BatchCollaborators.
 */
#[CoversClass(BatchCollaborators::class)]
class BatchCollaboratorsTest extends TestCase {

	/**
	 * It returns the records, store, inventory and leaves, in that order.
	 *
	 * @return void
	 */
	public function testBuildReturnsTheFourCollaboratorsInOrder(): void {
		$collaborators = new BatchCollaborators(
			bindings: $this->createMock(originalClassName: RegisterBindings::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		[$records, $store, $inventory, $leaves] = $collaborators->build();

		self::assertInstanceOf(expected: BatchRecords::class, actual: $records);
		self::assertInstanceOf(expected: BatchObjectStore::class, actual: $store);
		self::assertInstanceOf(expected: InventoryListStore::class, actual: $inventory);
		self::assertInstanceOf(expected: BatchWorkflowLeaves::class, actual: $leaves);
	}//end testBuildReturnsTheFourCollaboratorsInOrder()

	/**
	 * Every call builds a fresh set, so two workflows never share state.
	 *
	 * @return void
	 */
	public function testEveryBuildIsAFreshSet(): void {
		$collaborators = new BatchCollaborators(
			bindings: $this->createMock(originalClassName: RegisterBindings::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		self::assertNotSame(expected: $collaborators->build()[1], actual: $collaborators->build()[1]);
	}//end testEveryBuildIsAFreshSet()
}//end class
