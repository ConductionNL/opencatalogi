<?php

/**
 * Unit tests for UsageAggregation: the pure arithmetic over usage counter rows.
 *
 * @category Test
 * @package  Unit\Service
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
 * @spec openspec/specs/publication-usage-analytics/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\UsageAggregation;
use OCA\OpenCatalogi\Service\UsageCounterService;
use PHPUnit\Framework\TestCase;

/**
 * Rows are summed per day or per publication, filtered to a day window and read from arrays or objects.
 */
class UsageAggregationTest extends TestCase {
	/**
	 * A counter row.
	 *
	 * @param string $date        The day.
	 * @param string $kind        The kind counted.
	 * @param int    $count       The count.
	 * @param string $publication The publication.
	 *
	 * @return array<string, mixed>
	 */
	private function row(string $date, string $kind, int $count, string $publication = 'p1'): array {
		return ['date' => $date, 'kind' => $kind, 'count' => $count, 'publication' => $publication];
	}//end row()

	/**
	 * Views and downloads are summed per day, in date order, with the first counted day as the counting start.
	 *
	 * @return void
	 */
	public function testTheSeriesSumsPerDayInDateOrder(): void {
		$rows = [
			$this->row('2026-12-02', UsageCounterService::KIND_VIEW, 3),
			$this->row('2026-12-01', UsageCounterService::KIND_DOWNLOAD, 2),
			$this->row('2026-12-02', UsageCounterService::KIND_DOWNLOAD, -5),
			$this->row('2026-12-01', 'other', 9),
		];

		$series = (new UsageAggregation())->aggregateSeries(rows: $rows);

		$this->assertSame(expected: 3, actual: $series['views']);
		$this->assertSame(expected: 2, actual: $series['downloads']);
		$this->assertSame(expected: '2026-12-01', actual: $series['countingStart']);
		$this->assertSame(expected: ['2026-12-01', '2026-12-02'], actual: array_column($series['series'], 'date'));
		$this->assertNull(actual: (new UsageAggregation())->aggregateSeries(rows: [])['countingStart']);
	}//end testTheSeriesSumsPerDayInDateOrder()

	/**
	 * The catalogue roll-up ranks publications by views and by downloads, and at least one is kept.
	 *
	 * @return void
	 */
	public function testTheCatalogueRanksPublications(): void {
		$rows = [
			$this->row('2026-12-01', UsageCounterService::KIND_VIEW, 5, 'a'),
			$this->row('2026-12-01', UsageCounterService::KIND_VIEW, 9, 'b'),
			$this->row('2026-12-01', UsageCounterService::KIND_DOWNLOAD, 4, 'a'),
		];

		$catalog = (new UsageAggregation())->aggregateCatalog(rows: $rows, top: 0);

		$this->assertSame(expected: 14, actual: $catalog['views']);
		$this->assertSame(expected: ['b'], actual: array_column($catalog['topViewed'], 'publication'));
		$this->assertSame(expected: ['a'], actual: array_column($catalog['topDownloaded'], 'publication'));
	}//end testTheCatalogueRanksPublications()

	/**
	 * Rows outside an inclusive window, or without a day, are dropped; objects are read through jsonSerialize.
	 *
	 * @return void
	 */
	public function testRowsAreFilteredToTheWindow(): void {
		$object = new class implements \JsonSerializable {
			/**
			 * The object as OpenRegister returns it.
			 *
			 * @return array<string, string>
			 */
			public function jsonSerialize(): array {
				return ['date' => '2026-12-03', 'kind' => 'view', 'count' => 1];
			}//end jsonSerialize()
		};
		$rows = [$this->row('2026-11-30', 'view', 1), $this->row('2026-12-01', 'view', 1), ['kind' => 'view'], $object, 'text'];
		$aggregation = new UsageAggregation();

		$this->assertSame(expected: 2, actual: count($aggregation->filterByRange(rows: $rows, from: '2026-12-01', to: '2026-12-03')));
		$this->assertSame(expected: 1, actual: count($aggregation->filterByRange(rows: $rows, from: '2026-12-02', to: null)));
		$this->assertSame(expected: [], actual: $aggregation->normaliseCounter(row: 'text'));
	}//end testRowsAreFilteredToTheWindow()

	/**
	 * A well-formed calendar day is kept; a malformed or overflowing one is replaced by the fallback.
	 *
	 * @return void
	 */
	public function testADayIsKeptOnlyWhenItExists(): void {
		$aggregation = new UsageAggregation();

		$this->assertSame(expected: '2026-12-01', actual: $aggregation->dayOr(value: '2026-12-01', fallback: 'x'));
		$this->assertSame(expected: 'x', actual: $aggregation->dayOr(value: '2026-02-30', fallback: 'x'));
		$this->assertSame(expected: 'x', actual: $aggregation->dayOr(value: 'yesterday', fallback: 'x'));
		$this->assertSame(expected: 'x', actual: $aggregation->dayOr(value: null, fallback: 'x'));
	}//end testADayIsKeptOnlyWhenItExists()
}//end class
