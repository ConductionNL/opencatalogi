<?php

/**
 * Unit tests for RetentionReader and RetentionReportCsv.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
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
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\RetentionHotspotHold;
use OCA\OpenCatalogi\Service\RetentionReader;
use OCA\OpenCatalogi\Service\RetentionReportCsv;
use OCA\OpenCatalogi\Service\RetentionRun;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers the queue summary, the report rows and the CSV.
 */
class RetentionReaderTest extends TestCase {

	/**
	 * Build a reader over a fake object service that returns the given results (or throws).
	 *
	 * @param array|\Throwable|null $results The search results, a failure, or null for no configured run.
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return RetentionReader The reader.
	 */
	private function reader(array|\Throwable|null $results, ?LoggerInterface $logger=null): RetentionReader {
		$service = new class ($results) {
			public array $queries = [];

			public function __construct(private readonly array|\Throwable|null $results) {
			}

			public function searchObjectsPaginated(array $query, bool $_rbac, bool $_multitenancy): array {
				$this->queries[] = $query;
				if ($this->results instanceof \Throwable) {
					throw $this->results;
				}

				return ['results' => $this->results];
			}
		};
		$run = null;
		if ($results !== null) {
			$run = new RetentionRun(objectService: $service, register: 'r', schema: 's');
		}

		return new RetentionReader(
			run: static fn (): ?RetentionRun => $run,
			windowDays: static fn (): int => 30,
			hotspots: new RetentionHotspotHold(config: $this->createMock(IAppConfig::class)),
			logger: ($logger ?? $this->createMock(LoggerInterface::class))
		);
	}//end reader()

	/**
	 * Without a configured run there is nothing to count or report.
	 *
	 * @return void
	 */
	public function testNothingWithoutAConfiguredRun(): void {
		$reader = $this->reader(results: null);

		$this->assertSame(['expiringSoon' => 0, 'reviewRequired' => 0, 'archived' => 0], $reader->queueSummary());
		$this->assertSame([], $reader->report(filter: ['catalog' => null, 'from' => null, 'to' => null]));
	}//end testNothingWithoutAConfiguredRun()

	/**
	 * A failing search is logged and gives an empty report.
	 *
	 * @return void
	 */
	public function testAFailingSearchIsLoggedAndGivesNothing(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('report build failed: down'));

		$reader = $this->reader(results: new \RuntimeException('down'), logger: $logger);

		$this->assertSame([], $reader->report(filter: ['catalog' => null, 'from' => null, 'to' => null]));
	}//end testAFailingSearchIsLoggedAndGivesNothing()

	/**
	 * The report lists the publications that pass the catalog filter, as rows.
	 *
	 * @return void
	 */
	public function testTheReportKeepsOnlyThePublicationsOfTheCatalog(): void {
		$reader = $this->reader(
			results: [
				['id' => 'a', 'title' => 'A', 'catalog' => 'x', 'publicationDate' => '2026-01-05'],
				['id' => 'b', 'title' => 'B', 'catalog' => 'y', 'publicationDate' => '2026-01-05'],
			]
		);

		$rows = $reader->report(filter: ['catalog' => 'x', 'from' => null, 'to' => null]);

		$this->assertCount(1, $rows);
		$this->assertSame('a', $rows[0]['id']);
		$this->assertSame('A', $rows[0]['title']);
	}//end testTheReportKeepsOnlyThePublicationsOfTheCatalog()

	/**
	 * Publications outside the date bounds are left out of the report.
	 *
	 * @return void
	 */
	public function testTheReportHonoursTheDateBounds(): void {
		$reader = $this->reader(
			results: [
				['id' => 'a', 'publicationDate' => '2025-12-31'],
				['id' => 'b', 'publicationDate' => '2026-02-01'],
			]
		);

		$rows = $reader->report(filter: ['catalog' => null, 'from' => '2026-01-01', 'to' => '2026-12-31']);

		$this->assertSame(['b'], array_column($rows, 'id'));
	}//end testTheReportHonoursTheDateBounds()

	/**
	 * The CSV starts with a BOM and the header row in the report's column order.
	 *
	 * @return void
	 */
	public function testTheCsvHasABomAndTheReportColumns(): void {
		$csv = (new RetentionReportCsv())->render(rows: [['id' => 'a', 'title' => 'A']]);

		$this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
		$this->assertStringContainsString('id,title,publicationDate,retentionCategory', $csv);
	}//end testTheCsvHasABomAndTheReportColumns()

}//end class
