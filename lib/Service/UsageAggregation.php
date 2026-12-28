<?php

/**
 * The pure arithmetic over usage counter rows: day windows, daily series and catalogue rankings.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publication-usage-analytics/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Aggregates counter rows without any OpenRegister dependency, so the maths is unit-testable on its own.
 */
final class UsageAggregation {
	/**
	 * The series column each counted kind adds to.
	 *
	 * @var array<string, string>
	 */
	private const KIND_COLUMNS = [
		UsageCounterService::KIND_VIEW => 'views',
		UsageCounterService::KIND_DOWNLOAD => 'downloads',
	];

	/**
	 * The value when it is a well-formed calendar day, otherwise the fallback.
	 *
	 * @param string|null $value The candidate day.
	 * @param string $fallback The day to use instead.
	 *
	 * @return string The day.
	 *
	 * @spec exclude Input-shape guard for aggregateInstanceSeries(); the window
	 *       contract is asserted through that method.
	 */
	public function dayOr(?string $value, string $fallback): string {
		if ($value === null || $this->isDay(value: $value) === false) {
			return $fallback;
		}

		return $value;
	}//end dayOr()

	/**
	 * Whether a string is a well-formed calendar day (Y-m-d).
	 *
	 * @param string $value The candidate.
	 *
	 * @return boolean True for a valid Y-m-d day.
	 *
	 * @spec exclude Input-shape guard for aggregateInstanceSeries(); the window
	 *       contract is asserted through that method.
	 */
	private function isDay(string $value): bool {
		if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value) !== 1) {
			return false;
		}

		try {
			// Round-trip so an overflowing day (2026-02-30) is refused too.
			$parsed = new DateTimeImmutable($value, new DateTimeZone('UTC'));
		} catch (Exception) {
			return false;
		}

		return $parsed->format('Y-m-d') === $value;
	}//end isDay()

	/**
	 * Aggregate counter rows into totals and a sorted daily series.
	 *
	 * Exposed as a pure function (no OR dependency) so the aggregation maths is
	 * independently unit-testable.
	 *
	 * @param array<int, array<string, mixed>> $rows Counter rows.
	 *
	 * @return array{views:int,downloads:int,series:array<int,array{date:string,views:int,downloads:int}>,countingStart:?string}
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function aggregateSeries(array $rows): array {
		$byDate = $this->tally(rows: $rows, key: 'date');
		$countingStart = null;
		if ($byDate !== []) {
			$countingStart = min(array_column($byDate, 'date'));
		}

		ksort($byDate);

		return [
			'views' => array_sum(array_column($byDate, 'views')),
			'downloads' => array_sum(array_column($byDate, 'downloads')),
			'series' => array_values($byDate),
			'countingStart' => $countingStart,
		];

	}//end aggregateSeries()

	/**
	 * Sum the view and download counts of the rows per value of one field.
	 *
	 * Rows without a value for the field are skipped; a row of another kind
	 * still opens its bucket. Negative and non-numeric counts count as 0.
	 *
	 * @param array<int, mixed> $rows Counter rows (arrays or ObjectEntity).
	 * @param string $key The field to group by (`date`, `publication`).
	 *
	 * @return array<string, array<string, mixed>> One bucket per value, in first-seen order.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function tally(array $rows, string $key): array {
		$buckets = [];
		foreach ($rows as $row) {
			$row = $this->normaliseCounter(row: $row);
			$value = (string)($row[$key] ?? '');
			if ($value !== '') {
				$bucket = ($buckets[$value] ?? [$key => $value, 'views' => 0, 'downloads' => 0]);
				$buckets[$value] = $this->addCount(bucket: $bucket, row: $row);
			}
		}

		return $buckets;
	}//end tally()

	/**
	 * Add a row's count to the bucket column of its kind; other kinds add nothing.
	 *
	 * @param array<string, mixed> $bucket The bucket with `views` and `downloads`.
	 * @param array<string, mixed> $row The normalised counter row.
	 *
	 * @return array<string, mixed> The bucket.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function addCount(array $bucket, array $row): array {
		$column = (self::KIND_COLUMNS[(string)($row['kind'] ?? '')] ?? null);
		if ($column !== null) {
			$bucket[$column] += max(0, (int)($row['count'] ?? 0));
		}

		return $bucket;
	}//end addCount()

	/**
	 * Aggregate catalog counter rows into totals and top-N rankings.
	 *
	 * Pure function (no OR dependency) for independent unit testing of the
	 * roll-up and ranking maths (ANA-005).
	 *
	 * @param array<int, array<string, mixed>> $rows Counter rows.
	 * @param integer $top Number of top entries (>= 1).
	 *
	 * @return array{views:int,downloads:int,topViewed:array<int,array{publication:string,views:int,downloads:int}>,topDownloaded:array<int,array{publication:string,views:int,downloads:int}>}
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function aggregateCatalog(array $rows, int $top = 10): array {
		$top = max(1, $top);
		$entries = array_values($this->tally(rows: $rows, key: 'publication'));

		$byViews = $entries;
		usort($byViews, static fn (array $a, array $b): int => ($b['views'] <=> $a['views']));

		$byDownloads = $entries;
		usort($byDownloads, static fn (array $a, array $b): int => ($b['downloads'] <=> $a['downloads']));

		return [
			'views' => array_sum(array_column($entries, 'views')),
			'downloads' => array_sum(array_column($entries, 'downloads')),
			'topViewed' => array_slice($byViews, 0, $top),
			'topDownloaded' => array_slice($byDownloads, 0, $top),
		];

	}//end aggregateCatalog()

	/**
	 * Filter counter rows to those whose `date` falls within [from, to].
	 *
	 * @param array<int, mixed> $rows Counter rows (arrays or ObjectEntity).
	 * @param string|null $from Inclusive start day, or null for open start.
	 * @param string|null $to Inclusive end day, or null for open end.
	 *
	 * @return array<int, array<string, mixed>> Normalised, in-range rows.
	 *
	 * @spec exclude Pure date-range filter helper for the aggregation queries; the
	 *       range contract is asserted through getPublicationStats()/getCatalogStats().
	 */
	public function filterByRange(array $rows, ?string $from, ?string $to): array {
		$out = [];
		foreach ($rows as $row) {
			$row = $this->normaliseCounter(row: $row);
			if ($this->inDayRange(date: (string)($row['date'] ?? ''), range: [$from, $to]) === true) {
				$out[] = $row;
			}
		}

		return $out;
	}//end filterByRange()

	/**
	 * Whether a day lies within an inclusive range whose ends may be open.
	 *
	 * @param string $date The row's day; '' is never in range.
	 * @param array{0: ?string, 1: ?string} $range The start and end day, null for an open end.
	 *
	 * @return boolean True when the day is set and inside the range.
	 *
	 * @spec exclude Pure date-range predicate for filterByRange(); the range contract is
	 *       asserted through getPublicationStats()/getCatalogStats().
	 */
	private function inDayRange(string $date, array $range): bool {
		return $date !== ''
			&& ($range[0] === null || $date >= $range[0])
			&& ($range[1] === null || $date <= $range[1]);
	}//end inDayRange()

	/**
	 * Normalise an OR object (ObjectEntity or array) to a flat counter array.
	 *
	 * @param mixed $row The counter object as returned by OR search.
	 *
	 * @return array<string, mixed> Flat counter data.
	 *
	 * @spec exclude Shape-normalisation plumbing — flattens an OR ObjectEntity/array into
	 *       a plain counter array; no domain behaviour.
	 */
	public function normaliseCounter(mixed $row): array {
		if (is_array($row) === true) {
			return $row;
		}

		if (is_object($row) === true) {
			if (method_exists($row, 'jsonSerialize') === true) {
				$data = $row->jsonSerialize();
				if (is_array($data) === true) {
					return $data;
				}
			}

			return (array)$row;
		}

		return [];
	}//end normaliseCounter()
}//end class
