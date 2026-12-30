<?php

/**
 * The read side of retention: the review-queue summary and the annual report.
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
 * @spec exclude internal helper split out of RetentionService (queue summary and report).
 */

namespace OCA\OpenCatalogi\Service;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;

/**
 * Reads publications for the dashboard queue summary and the retention report.
 * It changes nothing; the configured run (OpenRegister, register, schema) and
 * the warning window come from the service that owns the configuration.
 */
final class RetentionReader {

	use ReadsObjectProperties;

	/**
	 * Constructor.
	 *
	 * @param Closure $run Returns the configured RetentionRun, or null when OpenRegister or its config is missing.
	 * @param Closure $windowDays Returns the warning window in days.
	 * @param RetentionHotspotHold $hotspots Names the archive hotspot keeping a publication.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly Closure $run,
		private readonly Closure $windowDays,
		private readonly RetentionHotspotHold $hotspots,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Counts of publications by review-queue bucket.
	 *
	 * @return array<string, int> Counts keyed expiringSoon, reviewRequired, archived.
	 *
	 * @spec exclude internal helper split out of RetentionService::getQueueSummary().
	 */
	public function queueSummary(): array {
		$summary = ['expiringSoon' => 0, 'reviewRequired' => 0, 'archived' => 0];

		$queue = new RetentionQueue(now: new DateTimeImmutable('now', new DateTimeZone('UTC')));
		$summaryQuery = fn (RetentionRun $run): array => $queue->query(
			scope: ['register' => $run->register, 'schema' => $run->schema],
			windowDays: ($this->windowDays)()
		);
		foreach ($this->search(failure: 'queue summary', query: $summaryQuery) as $object) {
			$bucket = $queue->bucket(data: $this->plainArray(object: $object));
			if ($bucket !== null) {
				$summary[$bucket]++;
			}
		}

		return $summary;
	}//end queueSummary()

	/**
	 * The report rows for the publications that pass the filter.
	 *
	 * @param string|null $catalogSlug Optional catalog slug filter.
	 * @param string|null $from Optional ISO date lower bound (publication date).
	 * @param string|null $to Optional ISO date upper bound (publication date).
	 *
	 * @return array<int, array<string, mixed>> Report rows.
	 *
	 * @spec exclude internal helper split out of RetentionService::buildReport().
	 */
	public function report(?string $catalogSlug, ?string $from, ?string $to): array {
		$report = new RetentionReport(filter: ['catalog' => $catalogSlug, 'from' => $from, 'to' => $to]);
		$rows = [];
		$reportQuery = fn (RetentionRun $run): array => [
			'@self'  => ['register' => $run->register, 'schema' => $run->schema],
			'_limit' => 10000,
		];
		foreach ($this->search(failure: 'report build', query: $reportQuery) as $object) {
			$data = $this->plainArray(object: $object);
			if ($report->includes(data: $data) === true) {
				$rows[] = $this->withHotspot(row: $report->row(data: $data), data: $data);
			}
		}

		return $rows;
	}//end report()

	/**
	 * The stored publications a query finds, or none when OpenRegister, its config or the search is unavailable.
	 *
	 * @param string $failure What the search was for, named in the log when it fails.
	 * @param Closure $query Builds the query from the configured run.
	 *
	 * @return iterable<mixed> The stored publications.
	 */
	private function search(string $failure, Closure $query): iterable {
		$run = ($this->run)();
		if ($run === null) {
			return [];
		}

		try {
			$result = $run->objectService->searchObjectsPaginated(query: $query($run), _rbac: true, _multitenancy: false);
		} catch (\Throwable $e) {
			$this->logger->warning('[RetentionService] ' . $failure . ' failed: ' . $e->getMessage());
			return [];
		}

		return ($result['results'] ?? []);
	}//end search()

	/**
	 * A report row that names the archive hotspot keeping the publication, when one does (REQ-THA-003).
	 *
	 * @param array<string, string> $row The report row.
	 * @param array<string, mixed> $data The publication.
	 *
	 * @return array<string, string> The row.
	 */
	private function withHotspot(array $row, array $data): array {
		$run = ($this->run)();
		if ($run === null) {
			return $row;
		}

		$hold = $this->hotspots->holdOf(objectService: $run->objectService, publication: $data);
		if (($hold['outcome'] ?? null) === RetentionHotspotHold::BY_HOTSPOT) {
			$row['actionTaken'] = RetentionHotspotHold::KEPT . $hold['subject'];
		}

		return $row;
	}//end withHotspot()

}//end class
