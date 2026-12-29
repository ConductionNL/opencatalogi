<?php

/**
 * Unit tests for the grouped aggregation a chart view asks OpenRegister for.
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
 */

declare(strict_types=1);

namespace Unit\Service\Table;

use OCA\OpenCatalogi\Contract\PublishedTableServiceInterface;
use OCA\OpenCatalogi\Service\Table\DatasetViewData;
use OCA\OpenRegister\Search\Service\Aggregation\AggregationQuery;
use OCA\OpenRegister\Service\Aggregation\AggregationRunnerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A chart groups through OpenRegister's grouped() query only.
 *
 * @covers \OCA\OpenCatalogi\Service\Table\DatasetViewData
 */
class DatasetViewDataChartTest extends TestCase {

	/**
	 * A bar view sums its `y` per group of `x`, asks for one group more than the cap, and maps the groups to points.
	 *
	 * @return void
	 */
	public function testAChartAsksForAGroupedQuery(): void {
		$tables = $this->createMock(PublishedTableServiceInterface::class);
		$tables->method('overAllRows')->willReturnCallback(static fn (callable $read): mixed => $read());

		$asked       = null;
		$aggregation = $this->createMock(AggregationRunnerInterface::class);
		$aggregation->expects($this->once())->method('runAdhocByRef')->willReturnCallback(
			static function (string $registerRef, string $schemaRef, AggregationQuery $query) use (&$asked): array {
				$asked = $query;
				return ['groups' => [['key' => 'Utrecht', 'value' => 3]]];
			}
		);

		$chart = (new DatasetViewData(tables: $tables, aggregation: $aggregation))->chart(
			view: ['kind' => 'bar', 'x' => 'gemeente', 'y' => 'inwoners', 'aggregate' => 'sum'],
			table: ['schema' => 'tv']
		);

		$this->assertInstanceOf(AggregationQuery::class, $asked);
		$this->assertSame(['field' => 'gemeente', 'limit' => (DatasetViewData::MAX_GROUPS + 1)], $asked->layout()->groupBy);
		$this->assertSame([['x' => 'Utrecht', 'value' => 3]], $chart['points']);
		$this->assertFalse($chart['truncated']);
	}//end testAChartAsksForAGroupedQuery()
}//end class
