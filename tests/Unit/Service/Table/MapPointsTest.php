<?php

/**
 * Unit tests for MapPoints.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
 */

declare(strict_types=1);

namespace Unit\Service\Table;

use OCA\OpenCatalogi\Service\Table\MapPoints;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Rows become GeoJSON points until the limit; rows without valid coordinates are counted as skipped.
 */
#[CoversClass(MapPoints::class)]
final class MapPointsTest extends TestCase {

	/**
	 * Valid rows become points in longitude, latitude order with their label; invalid rows are skipped.
	 *
	 * @return void
	 */
	public function testRowsBecomePointsAndInvalidOnesAreSkipped(): void {
		$points = new MapPoints(view: ['latitude' => 'lat', 'longitude' => 'lon', 'label' => 'name'], limit: 10);

		$more = $points->addAll(rows: [
			['lat' => '52.1', 'lon' => 5, 'name' => 'Utrecht'],
			(object)['lat' => 91, 'lon' => 5, 'name' => 'Too far north'],
			['lat' => 52, 'lon' => -181, 'name' => 'Too far west'],
			['lat' => 'x', 'lon' => 5],
			['lon' => 5],
		]);

		$this->assertTrue($more);
		$this->assertSame(
			expected: [
				'kind' => 'map',
				'type' => 'FeatureCollection',
				'features' => [[
					'type' => 'Feature',
					'geometry' => ['type' => 'Point', 'coordinates' => [5.0, 52.1]],
					'properties' => ['label' => 'Utrecht'],
				]],
				'skipped' => 4,
				'truncated' => false,
			],
			actual: $points->collection()
		);
	}//end testRowsBecomePointsAndInvalidOnesAreSkipped()

	/**
	 * Without a label column a point has empty properties, an object so it serialises as {}.
	 *
	 * @return void
	 */
	public function testWithoutALabelPropertiesAreAnEmptyObject(): void {
		$points = new MapPoints(view: ['latitude' => 'lat', 'longitude' => 'lon'], limit: 10);
		$points->addAll(rows: [['lat' => -90, 'lon' => 180]]);

		$feature = $points->collection()['features'][0];
		$this->assertInstanceOf(expected: stdClass::class, actual: $feature['properties']);
		$this->assertSame(expected: [180.0, -90.0], actual: $feature['geometry']['coordinates']);
	}//end testWithoutALabelPropertiesAreAnEmptyObject()

	/**
	 * Reaching the limit stops adding, marks the map truncated, and asks for no more rows.
	 *
	 * @return void
	 */
	public function testTheLimitTruncatesTheMap(): void {
		$points = new MapPoints(view: ['latitude' => 'lat', 'longitude' => 'lon'], limit: 2);

		$more = $points->addAll(rows: [['lat' => 1, 'lon' => 1], ['lat' => 2, 'lon' => 2], ['lat' => 3, 'lon' => 3]]);

		$collection = $points->collection();
		$this->assertFalse($more);
		$this->assertCount(expectedCount: 2, haystack: $collection['features']);
		$this->assertTrue($collection['truncated']);
	}//end testTheLimitTruncatesTheMap()

	/**
	 * An empty page asks for no more rows.
	 *
	 * @return void
	 */
	public function testAnEmptyPageEndsTheMap(): void {
		$points = new MapPoints(view: ['latitude' => 'lat', 'longitude' => 'lon'], limit: 2);

		$this->assertFalse($points->addAll(rows: []));
		$this->assertSame(expected: 0, actual: $points->collection()['skipped']);
	}//end testAnEmptyPageEndsTheMap()
}//end class
