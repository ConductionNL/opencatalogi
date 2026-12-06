<?php

/**
 * Shapes the data of a table, chart or map view (design D3).
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Table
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
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Table;

use OCA\OpenCatalogi\Contract\PublishedTableServiceInterface;
use OCA\OpenRegister\Search\Service\Aggregation\AggregationQuery;
use OCA\OpenRegister\Service\Aggregation\AggregationRunnerInterface;

/**
 * A table view answers the rows endpoint's own first page with only its columns;
 * a chart answers OpenRegister's grouped aggregation (at most 200 groups); a map
 * answers a GeoJSON FeatureCollection of at most 5,000 points.
 *
 * Every read runs as the system: the caller has checked that the publication is readable.
 *
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
 */
class DatasetViewData {

	/**
	 * The most groups a chart answers.
	 *
	 * @var integer
	 */
	public const MAX_GROUPS = 200;

	/**
	 * The most points a map answers.
	 *
	 * @var integer
	 */
	public const MAX_POINTS = 5000;

	/**
	 * Rows read per page while a map is built.
	 *
	 * @var integer
	 */
	private const MAP_PAGE = 1000;

	/**
	 * Constructor.
	 *
	 * @param PublishedTableServiceInterface $tables      The rows of a published table.
	 * @param AggregationRunnerInterface     $aggregation OpenRegister's in-process aggregation.
	 */
	public function __construct(
		private readonly PublishedTableServiceInterface $tables,
		private readonly AggregationRunnerInterface $aggregation,
	) {
	}//end __construct()

	/**
	 * A table view: the first page of rows, with only the view's columns.
	 *
	 * @param array<string, mixed> $view  The view.
	 * @param array<string, mixed> $table The table.
	 *
	 * @return array<string, mixed> `kind`, `columns`, `results`, `total`, `page` and `pages`.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
	 */
	public function table(array $view, array $table): array {
		$columns = array_values(array_map('strval', (array)($view['columns'] ?? [])));
		$rows = $this->tables->rows(table: $table, query: ['_limit' => 20, '_page' => 1]);
		$keep = array_flip($columns);

		$rows['results'] = array_map(
			static fn (mixed $row): array => array_intersect_key((array)$row, $keep),
			(array)($rows['results'] ?? [])
		);

		return ['kind' => 'table', 'columns' => $columns] + $rows;
	}//end table()

	/**
	 * A bar or line chart: one value per group of `x`, at most {@see MAX_GROUPS}.
	 *
	 * @param array<string, mixed> $view  The view.
	 * @param array<string, mixed> $table The table.
	 *
	 * @return array<string, mixed> `kind`, `x`, `y`, `aggregate`, `points` and `truncated`.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function chart(array $view, array $table): array {
		$query = self::aggregationQuery(view: $view);
		// Over every row of the table, as rows() reads them; an anonymous reader has no organisation.
		$result = $this->tables->overAllRows(
			read: fn (): array => $this->aggregation->runAdhocByRef(
				registerRef: PublishedTableService::ROWS_REGISTER,
				schemaRef: (string)$table['schema'],
				query: $query,
				bypassRbac: true
			)
		);

		return self::chartOf(view: $view, groups: array_values((array)($result['groups'] ?? [])));
	}//end chart()

	/**
	 * The grouped aggregation a chart view asks for: its metric over its `y`
	 * (none for a count), grouped by its `x`, one group more than the cap so a
	 * truncation shows.
	 *
	 * @param array<string, mixed> $view The view.
	 *
	 * @return AggregationQuery The query.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AggregationQuery::grouped() and ::create() are OpenRegister's value factories.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function aggregationQuery(array $view): AggregationQuery {
		$aggregate = (string)($view['aggregate'] ?? 'count');
		$measure   = (string)($view['y'] ?? '');
		$field     = null;
		if ($aggregate !== 'count' && $measure !== '') {
			$field = $measure;
		}

		$groupBy = ['field' => (string)$view['x'], 'limit' => (self::MAX_GROUPS + 1)];
		// OpenRegister main moved the grouping into an AggregationLayout behind grouped();
		// the release takes it as create()'s own argument.
		// The analysed OpenRegister is the release, which has no grouped(); the installed one may be main.
		// @phpstan-ignore function.impossibleType
		if (method_exists(AggregationQuery::class, 'grouped') === true) {
			return AggregationQuery::grouped(metric: $aggregate, field: $field, groupBy: $groupBy);
		}

		return AggregationQuery::create(metric: $aggregate, field: $field, groupBy: $groupBy);
	}//end aggregationQuery()

	/**
	 * A chart view's answer: its points, at most the cap, and whether there were more.
	 *
	 * @param array<string, mixed> $view   The view.
	 * @param array<int, mixed>    $groups The aggregation's groups.
	 *
	 * @return array<string, mixed> The chart.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function chartOf(array $view, array $groups): array {
		$points = array_map(
			static fn (mixed $group): array => ['x' => ($group['key'] ?? null), 'value' => ($group['value'] ?? null)],
			$groups
		);

		return [
			'kind' => (string)$view['kind'],
			'x' => (string)$view['x'],
			'y' => (string)($view['y'] ?? ''),
			'aggregate' => (string)($view['aggregate'] ?? 'count'),
			'points' => array_slice($points, 0, self::MAX_GROUPS),
			'truncated' => count($points) > self::MAX_GROUPS,
		];
	}//end chartOf()

	/**
	 * A map: a GeoJSON FeatureCollection of the rows with valid WGS84 coordinates,
	 * at most {@see MAX_POINTS}; rows without them are counted in `skipped`.
	 *
	 * @param array<string, mixed> $view  The view.
	 * @param array<string, mixed> $table The table.
	 *
	 * @return array<string, mixed> The FeatureCollection with `skipped` and `truncated`.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
	 */
	public function map(array $view, array $table): array {
		$map = new MapPoints(view: $view, limit: self::MAX_POINTS);
		$page = 1;
		do {
			$rows = $this->tables->rows(table: $table, query: ['_limit' => self::MAP_PAGE, '_page' => $page]);
			$more = $map->addAll(rows: (array)($rows['results'] ?? []));
			$page++;
		} while ($more === true && $page <= (int)($rows['pages'] ?? 1));

		return $map->collection();
	}//end map()
}//end class
