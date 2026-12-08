<?php

/**
 * Tests how one peer's publications answer is read.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/federation/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DirectoryService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * A peer answers with a search result or a bare list; both give results, facets and a numeric total.
 */
class DirectoryParsePeerPublicationsTest extends TestCase {

	/**
	 * Read this decoded peer answer.
	 *
	 * @param mixed $data The decoded answer.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function parse(mixed $data): ?array {
		$service = (new ReflectionClass(objectOrClass: DirectoryService::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(objectOrMethod: DirectoryService::class, method: 'parsePeerPublications');

		return $method->invoke($service, $data);
	}

	/**
	 * A search result keeps its own total and facets.
	 *
	 * @return void
	 */
	public function testSearchResultKeepsItsTotal(): void {
		$parsed = self::parse(data: ['results' => [['id' => 'p1']], 'facets' => ['type' => []], 'total' => 40]);

		self::assertSame(expected: ['results' => [['id' => 'p1']], 'facets' => ['type' => []], 'total' => 40], actual: $parsed);
	}

	/**
	 * A search result without a total counts its results.
	 *
	 * @return void
	 */
	public function testSearchResultWithoutTotalCountsItsResults(): void {
		$parsed = self::parse(data: ['results' => [['id' => 'p1'], ['id' => 'p2']]]);

		self::assertSame(expected: ['results' => [['id' => 'p1'], ['id' => 'p2']], 'facets' => [], 'total' => 2], actual: $parsed);
	}

	/**
	 * A search result whose total is not a number counts its results.
	 *
	 * @return void
	 */
	public function testSearchResultWithNonNumericTotalCountsItsResults(): void {
		$parsed = self::parse(data: ['results' => [['id' => 'p1']], 'total' => 'many']);

		self::assertSame(expected: 1, actual: $parsed['total']);
	}

	/**
	 * A bare list is the results, with no facets, and counts itself (it has no total key).
	 *
	 * @return void
	 */
	public function testBareListCountsItself(): void {
		$parsed = self::parse(data: [['id' => 'p1'], ['id' => 'p2'], ['id' => 'p3']]);

		self::assertSame(expected: ['results' => [['id' => 'p1'], ['id' => 'p2'], ['id' => 'p3']], 'facets' => [], 'total' => 3], actual: $parsed);
	}

	/**
	 * An empty list is an empty answer with total zero.
	 *
	 * @return void
	 */
	public function testEmptyListIsZero(): void {
		self::assertSame(expected: ['results' => [], 'facets' => [], 'total' => 0], actual: self::parse(data: []));
	}

	/**
	 * Anything else is unusable.
	 *
	 * @return void
	 */
	public function testNonArrayIsUnusable(): void {
		self::assertNull(actual: self::parse(data: 'not json'));
		self::assertNull(actual: self::parse(data: null));
	}
}
