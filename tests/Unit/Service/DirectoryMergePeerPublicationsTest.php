<?php

/**
 * Tests how the peers' publications are combined into one federated answer.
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DirectoryService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The peers' answers are combined: deduplicated by id, tagged with their directory, totals summed, facets merged.
 */
class DirectoryMergePeerPublicationsTest extends TestCase {

	/**
	 * Combine these answers for these peers.
	 *
	 * @param array<int, array<string, string>>     $targets The peer requests.
	 * @param array<int, array<string, mixed>|null> $answers The parsed answers.
	 *
	 * @return array<string, mixed>
	 */
	private static function merge(array $targets, array $answers): array {
		$service = (new ReflectionClass(objectOrClass: DirectoryService::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(objectOrMethod: DirectoryService::class, method: 'mergePeerPublications');

		return $method->invoke($service, $targets, $answers);
	}

	/**
	 * A publication seen before, at this peer or an earlier one, is left out; one without an id is always kept.
	 *
	 * @return void
	 */
	public function testPublicationsAreDeduplicatedAcrossAndWithinPeers(): void {
		$combined = self::merge(
			targets: [
				['name' => 'a.example.org', 'url' => 'https://a.example.org/api'],
				['name' => 'b.example.org', 'url' => 'https://b.example.org/api'],
				['name' => 'c.example.org', 'url' => 'https://c.example.org/api'],
			],
			answers: [
				['results' => [['id' => 'p1', 'title' => 'One'], ['uuid' => 'p2'], ['id' => 'p1', 'title' => 'One again']], 'total' => 3, 'facets' => []],
				null,
				['results' => [['id' => 'p2'], ['id' => 'p3', '@self' => ['owner' => 'x']], ['title' => 'No id']], 'total' => 3, 'facets' => []],
			]
		);

		self::assertSame(expected: ['results', 'sources', 'facets', 'total'], actual: array_keys($combined));
		self::assertSame(
			expected: ['a.example.org' => 'https://a.example.org/api', 'c.example.org' => 'https://c.example.org/api'],
			actual: $combined['sources']
		);
		self::assertSame(expected: 6, actual: $combined['total']);
		self::assertSame(
			expected: [
				['id' => 'p1', 'title' => 'One', '@self' => ['directory' => 'a.example.org']],
				['uuid' => 'p2', '@self' => ['directory' => 'a.example.org']],
				['id' => 'p3', '@self' => ['owner' => 'x', 'directory' => 'c.example.org']],
				['title' => 'No id', '@self' => ['directory' => 'c.example.org']],
			],
			actual: $combined['results']
		);
	}

	/**
	 * A peer that answered without publications adds no source, total or facets.
	 *
	 * @return void
	 */
	public function testAPeerWithoutResultsAddsNothingAndFacetsAreMerged(): void {
		$combined = self::merge(
			targets: [
				['name' => 'a.example.org', 'url' => 'https://a.example.org/api'],
				['name' => 'b.example.org', 'url' => 'https://b.example.org/api'],
			],
			answers: [
				['results' => [], 'total' => 9, 'facets' => ['type' => ['x']]],
				['results' => [['id' => 'p1']], 'total' => 1, 'facets' => ['type' => [['_id' => 'besluit', 'count' => 1]]]],
			]
		);

		self::assertSame(expected: ['b.example.org' => 'https://b.example.org/api'], actual: $combined['sources']);
		self::assertSame(expected: 1, actual: $combined['total']);
		self::assertSame(expected: ['type' => [['_id' => 'besluit', 'count' => 1]]], actual: $combined['facets']);
	}

	/**
	 * Without answers the combination is empty.
	 *
	 * @return void
	 */
	public function testNoAnswersGiveAnEmptyCombination(): void {
		self::assertSame(
			expected: ['results' => [], 'sources' => [], 'facets' => [], 'total' => 0],
			actual: self::merge(targets: [], answers: [])
		);
	}
}
