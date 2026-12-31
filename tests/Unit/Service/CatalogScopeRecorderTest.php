<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\AppliedFilters;
use OCA\OpenCatalogi\Service\CatalogScopeRecorder;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the recorder that notes a catalogue's scope as an applied filter.
 *
 * @covers \OCA\OpenCatalogi\Service\CatalogScopeRecorder
 */
class CatalogScopeRecorderTest extends TestCase {

	/**
	 * The scope is recorded with slugs, and an id that has no slug stays as it is.
	 *
	 * @return void
	 */
	public function testScopeIsRecordedAsSlugsWithTheIdAsFallback(): void {
		$filters = new AppliedFilters();
		$given = null;
		$recorder = new CatalogScopeRecorder(
			static function (array $scope) use (&$given): array {
				$given = $scope;

				return [
					'schemas' => [5 => ['slug' => 'publication'], 6 => ['slug' => '']],
					'registers' => [1 => ['slug' => 'publications']],
				];
			},
			$filters
		);

		$recorder->recordCatalogScope([5, 6, 7], [1, 2]);

		$this->assertSame(['schemas' => [5, 6, 7], 'registers' => [1, 2]], $given);
		$recorded = $filters->all();
		$this->assertCount(1, $recorded);
		$this->assertSame(AppliedFilters::CATALOG_SCOPE, $recorded[0]['name']);
		$this->assertSame(
			['schemas' => ['publication', '6', '7'], 'registers' => ['publications', '2']],
			$recorded[0]['value']
		);
		$this->assertSame('The list is limited to the schemas and registers of the catalogue.', $recorded[0]['reason']);
	}

	/**
	 * Without a collector nothing is resolved and nothing is recorded.
	 *
	 * @return void
	 */
	public function testNothingHappensWithoutACollector(): void {
		$called = false;
		$recorder = new CatalogScopeRecorder(
			static function (array $scope) use (&$called): array {
				$called = true;

				return ['schemas' => [], 'registers' => []];
			}
		);

		$recorder->recordCatalogScope([1], [1]);

		$this->assertFalse($called);
	}
}
