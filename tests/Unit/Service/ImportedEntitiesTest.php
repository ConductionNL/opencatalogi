<?php

/**
 * Unit tests for ImportedEntities.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use JsonSerializable;
use OCA\OpenCatalogi\Service\ImportedEntities;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Imported rows give their ids by slug, whether they arrive as entities or as arrays.
 */
#[CoversClass(ImportedEntities::class)]
final class ImportedEntitiesTest extends TestCase {

	/**
	 * An entity that serialises to the given row.
	 *
	 * @param array<string, mixed> $row The row.
	 *
	 * @return JsonSerializable The entity.
	 */
	private function entity(array $row): JsonSerializable {
		return new class ($row) implements JsonSerializable {

			/**
			 * @param array<string, mixed> $row The row.
			 */
			public function __construct(private array $row) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return $this->row;
			}
		};
	}//end entity()

	/**
	 * Entities and arrays map by slug; an entity without an id and a row without a slug are left out.
	 *
	 * @return void
	 */
	public function testSchemaIdsMapEntitiesAndArraysBySlug(): void {
		$schemas = [
			$this->entity(row: ['slug' => 'publication', 'id' => 7]),
			['slug' => 'catalog', 'uuid' => 'uuid-9'],
			$this->entity(row: ['slug' => 'theme', 'uuid' => 'uuid-3']),
			['id' => 4],
			'not a row',
			new \stdClass(),
		];

		$this->assertSame(
			expected: ['publication' => 7, 'catalog' => 'uuid-9'],
			actual: (new ImportedEntities())->schemaIds(schemas: $schemas)
		);
	}//end testSchemaIdsMapEntitiesAndArraysBySlug()

	/**
	 * The publication register is found by its slug, with its id or else its uuid.
	 *
	 * @return void
	 */
	public function testThePublicationRegisterIsFoundBySlug(): void {
		$registers = [['slug' => 'other', 'id' => 1], $this->entity(row: ['slug' => 'publication', 'uuid' => 'reg-uuid'])];

		$this->assertSame(expected: 'reg-uuid', actual: (new ImportedEntities())->publicationRegisterId(registers: $registers));
		$this->assertNull(actual: (new ImportedEntities())->publicationRegisterId(registers: [['slug' => 'other', 'id' => 1]]));
		$this->assertNull(actual: (new ImportedEntities())->publicationRegisterId(registers: []));
	}//end testThePublicationRegisterIsFoundBySlug()
}//end class
