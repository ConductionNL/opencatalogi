<?php

/**
 * Unit tests for CompletenessObjects.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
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

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\CompletenessObjects;
use PHPUnit\Framework\TestCase;

/**
 * Covers the two OpenRegister calls of the completeness sweep.
 */
class CompletenessObjectsTest extends TestCase {

	/**
	 * A result that is not an object entity gives null.
	 *
	 * @return void
	 */
	public function testFindGivesNullForAnythingButAnEntity(): void {
		$objects = new class {
			public function find(string $id, object $options, bool $_rbac, bool $_multitenancy): ?array {
				return ['id' => $id];
			}
		};

		$this->assertNull((new CompletenessObjects())->find(scope: ['objects' => $objects, 'register' => 'r', 'schema' => 's'], id: 'u1'));
	}//end testFindGivesNullForAnythingButAnEntity()

	/**
	 * Save passes the data and the target outside RBAC and multitenancy.
	 *
	 * @return void
	 */
	public function testSaveWritesTheDataToTheTargetOutsideRbac(): void {
		$objects = new class {
			public array $call = [];

			public function saveObject(array $object, object $options, bool $_rbac, bool $_multitenancy): void {
				$this->call = [$object, $options, $_rbac, $_multitenancy];
			}
		};

		(new CompletenessObjects())->save(scope: ['objects' => $objects, 'register' => 'r', 'schema' => 's', 'id' => 'u1'], data: ['title' => 'T']);

		$this->assertSame(['title' => 'T'], $objects->call[0]);
		$this->assertFalse($objects->call[2]);
		$this->assertFalse($objects->call[3]);
		$this->assertSame('u1', $objects->call[1]->uuid);
	}//end testSaveWritesTheDataToTheTargetOutsideRbac()

}//end class
