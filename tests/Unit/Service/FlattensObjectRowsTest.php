<?php

/**
 * An OpenRegister row flattened into a field map with its uuid resolved.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/portal-content/spec.md#requirement-a-page-becomes-a-portal-page-req-cms-101
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\FlattensObjectRows;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\FlattensObjectRows
 */
class FlattensObjectRowsTest extends TestCase {

	/**
	 * An object that uses the trait.
	 *
	 * @return object
	 */
	private function flattener(): object {
		return new class () {
			use FlattensObjectRows;
		};
	}//end flattener()

	/**
	 * The uuid in the @self block wins over the row's own uuid.
	 *
	 * @return void
	 */
	public function testSelfUuidWins(): void {
		$fields = $this->flattener()->toFields(['@self' => ['uuid' => 'self-uuid', 'id' => 'self-id'], 'uuid' => 'row-uuid', 'title' => 'A']);

		$this->assertSame('self-uuid', $fields['uuid']);
		$this->assertSame('A', $fields['title']);
	}//end testSelfUuidWins()

	/**
	 * The order is @self uuid, @self id, row uuid, row id.
	 *
	 * @return void
	 */
	public function testFallbackOrder(): void {
		$flattener = $this->flattener();

		$this->assertSame('self-id', $flattener->toFields(['@self' => ['id' => 'self-id'], 'uuid' => 'row-uuid'])['uuid']);
		$this->assertSame('row-uuid', $flattener->toFields(['uuid' => 'row-uuid', 'id' => 'row-id'])['uuid']);
		$this->assertSame('row-id', $flattener->toFields(['id' => 'row-id'])['uuid']);
		$this->assertSame('', $flattener->toFields(['title' => 'A'])['uuid']);
	}//end testFallbackOrder()

	/**
	 * A serialisable object is read through its serialisation; anything else is empty.
	 *
	 * @return void
	 */
	public function testObjectsAreSerialisedAndOtherValuesAreEmpty(): void {
		$flattener = $this->flattener();
		$entity    = new class () implements \JsonSerializable {

			/**
			 * @return array<string, string>
			 */
			public function jsonSerialize(): array {
				return ['id' => 'e-1', 'title' => 'Entity'];
			}//end jsonSerialize()
		};

		$this->assertSame(['id' => 'e-1', 'title' => 'Entity', 'uuid' => 'e-1'], $flattener->toFields($entity));
		$this->assertSame([], $flattener->toFields('text'));
		$this->assertSame([], $flattener->toFields(null));
	}//end testObjectsAreSerialisedAndOtherValuesAreEmpty()
}//end class
