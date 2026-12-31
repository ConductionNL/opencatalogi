<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use Error;
use OCA\OpenCatalogi\Service\PublicSearchAssembly;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Unit tests for the holder of one page of public search results.
 *
 * @covers \OCA\OpenCatalogi\Service\PublicSearchAssembly
 */
class PublicSearchAssemblyTest extends TestCase {

	/**
	 * A new assembly keeps the object service and scope it was given and starts with nothing gathered.
	 *
	 * @return void
	 */
	public function testANewAssemblyStartsEmpty(): void {
		$service = new stdClass();
		$scope = ['registers' => [1], 'schemas' => [2, 3]];

		$assembly = new PublicSearchAssembly(objectService: $service, scope: $scope);

		$this->assertSame($service, $assembly->objectService);
		$this->assertSame($scope, $assembly->scope);
		$this->assertSame([], $assembly->searchQuery);
		$this->assertFalse($assembly->contentSearch);
		$this->assertNull($assembly->schemaMapper);
		$this->assertNull($assembly->publicationSchemaId);
		$this->assertNull($assembly->refinementRegisterId);
		$this->assertSame([], $assembly->schemaSlugById);
		$this->assertSame([], $assembly->publicationCache);
		$this->assertSame([], $assembly->slugCache);
		$this->assertSame([], $assembly->seenObjectIds);
		$this->assertSame([], $assembly->rows);
		$this->assertSame(0, $assembly->droppedCount);
	}//end testANewAssemblyStartsEmpty()

	/**
	 * The gathered state can be changed while a page is shaped, and two assemblies do not share it.
	 *
	 * @return void
	 */
	public function testTheGatheredStateIsPerAssembly(): void {
		$first = new PublicSearchAssembly(objectService: new stdClass(), scope: ['registers' => [], 'schemas' => []]);
		$second = new PublicSearchAssembly(objectService: new stdClass(), scope: ['registers' => [], 'schemas' => []]);

		$first->rows[] = ['id' => 7];
		$first->seenObjectIds[7] = true;
		$first->droppedCount++;
		$first->contentSearch = true;

		$this->assertSame([['id' => 7]], $first->rows);
		$this->assertSame([7 => true], $first->seenObjectIds);
		$this->assertSame(1, $first->droppedCount);
		$this->assertTrue($first->contentSearch);
		$this->assertSame([], $second->rows);
		$this->assertSame([], $second->seenObjectIds);
		$this->assertSame(0, $second->droppedCount);
		$this->assertFalse($second->contentSearch);
	}//end testTheGatheredStateIsPerAssembly()

	/**
	 * The object service and the scope cannot be replaced once the assembly exists.
	 *
	 * @return void
	 */
	public function testTheServiceAndScopeAreReadOnly(): void {
		$assembly = new PublicSearchAssembly(objectService: new stdClass(), scope: ['registers' => [1], 'schemas' => [2]]);

		$this->expectException(Error::class);
		$assembly->scope = ['registers' => [], 'schemas' => []];
	}//end testTheServiceAndScopeAreReadOnly()
}//end class
