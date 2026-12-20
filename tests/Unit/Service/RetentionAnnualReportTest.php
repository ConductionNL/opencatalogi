<?php

/**
 * Scenario test for the annual retention report (RET-009).
 *
 * A catalog holds publications that expired, were extended and were
 * archived during 2026, next to one of another catalog and one of 2025.
 * The report for the catalog and the year has one row per publication of
 * that catalog and year, with the report's columns, and each extension or
 * disposal row names the decision recorded in the publication's decision log.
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
 *
 * @spec openspec/specs/publication-retention-lifecycle/spec.md#scenario-annual-retention-report
 *
 * @covers \OCA\OpenCatalogi\Service\RetentionService
 * @uses \OCA\OpenCatalogi\Service\RetentionRun
 * @uses \OCA\OpenCatalogi\Service\RetentionRules
 * @uses \OCA\OpenCatalogi\Service\RetentionHotspotHold
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 * @uses \OCA\OpenCatalogi\Service\BomCsv
 * @uses \OCA\OpenCatalogi\Service\RetentionReport
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\RetentionService;
use OCP\IAppConfig;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The annual retention report of one catalog.
 */
class RetentionAnnualReportTest extends TestCase {

	/**
	 * The columns the report requirement names, in export order.
	 */
	private const COLUMNS = [
		'id',
		'title',
		'publicationDate',
		'retentionCategory',
		'retentionTermMonths',
		'retentionExpiresAt',
		'status',
		'actionTaken',
		'decisionBy',
		'decisionAt',
		'decisionNote',
	];

	/**
	 * The stored publications: three of woo-besluiten in 2026, one of another catalog, one of 2025.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function publications(): array {
		$base = ['catalog' => 'woo-besluiten', 'retentionCategory' => 'B', 'retentionTermMonths' => 12];

		return [
			$base + [
				'id' => 'expired',
				'title' => 'Expired decision',
				'publicationDate' => '2026-01-10',
				'retentionExpiresAt' => '2026-06-01',
				'status' => 'depublished',
				'retentionDecisionLog' => [
					['decision' => 'auto-depublish', 'by' => 'system', 'at' => '2026-06-02T01:00:00+00:00', 'note' => 'retention term expired'],
				],
			],
			$base + [
				'id' => 'extended',
				'title' => 'Extended decision',
				'publicationDate' => '2026-03-05',
				'retentionExpiresAt' => '2027-09-05',
				'status' => 'published',
				'retentionDecisionLog' => [
					['decision' => 'extend', 'by' => 'officer-a', 'at' => '2026-09-01T10:00:00+00:00', 'note' => 'appeal pending'],
				],
			],
			$base + [
				'id' => 'archived',
				'title' => 'Archived decision',
				'publicationDate' => '2026-04-20',
				'retentionExpiresAt' => '2026-10-20',
				'status' => 'archived',
				'retentionDecisionLog' => [
					['decision' => 'extend', 'by' => 'officer-a', 'at' => '2026-07-01T09:00:00+00:00', 'note' => 'first look'],
					['decision' => 'archive', 'by' => 'officer-b', 'at' => '2026-10-21T11:30:00+00:00', 'note' => 'transfer to e-depot'],
				],
			],
			['id' => 'other-catalog', 'catalog' => 'open-data', 'publicationDate' => '2026-05-01', 'status' => 'published'],
			$base + ['id' => 'last-year', 'publicationDate' => '2025-12-31', 'status' => 'published'],
		];
	}//end publications()

	/**
	 * The 2026 report of woo-besluiten has one row per publication, with the columns, and names each decision.
	 *
	 * @return void
	 */
	public function testTheAnnualReportListsEachPublicationWithItsDecision(): void {
		$service = $this->service();

		$rows = $service->buildReport('woo-besluiten', '2026-01-01', '2026-12-31');

		$this->assertSame(['expired', 'extended', 'archived'], array_column($rows, 'id'));
		foreach ($rows as $row) {
			$this->assertSame(self::COLUMNS, array_keys($row));
		}

		[$expired, $extended, $archived] = $rows;
		$this->assertSame(['2026-01-10', 'B', '12', '2026-06-01', 'depublished'], [$expired['publicationDate'], $expired['retentionCategory'], $expired['retentionTermMonths'], $expired['retentionExpiresAt'], $expired['status']]);
		$this->assertSame(['auto-depublish', 'system', '2026-06-02T01:00:00+00:00', 'retention term expired'], [$expired['actionTaken'], $expired['decisionBy'], $expired['decisionAt'], $expired['decisionNote']]);
		$this->assertSame(['extend', 'officer-a', '2026-09-01T10:00:00+00:00', 'appeal pending'], [$extended['actionTaken'], $extended['decisionBy'], $extended['decisionAt'], $extended['decisionNote']]);
		$this->assertSame(['archive', 'officer-b', '2026-10-21T11:30:00+00:00', 'transfer to e-depot'], [$archived['actionTaken'], $archived['decisionBy'], $archived['decisionAt'], $archived['decisionNote']]);
	}//end testTheAnnualReportListsEachPublicationWithItsDecision()

	/**
	 * The exported CSV carries a BOM, the column header and one line per publication.
	 *
	 * @return void
	 */
	public function testTheExportedCsvHasOneLinePerPublication(): void {
		$service = $this->service();

		$csv = $service->renderReportCsv($service->buildReport('woo-besluiten', '2026-01-01', '2026-12-31'));

		$this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
		$lines = array_values(array_filter(explode("\n", substr($csv, 3)), static fn (string $line): bool => $line !== ''));
		$this->assertCount(4, $lines);
		$this->assertSame(self::COLUMNS, str_getcsv($lines[0], ',', '"', '\\'));
		$this->assertSame(
			['extended', 'Extended decision', '2026-03-05', 'B', '12', '2027-09-05', 'published', 'extend', 'officer-a', '2026-09-01T10:00:00+00:00', 'appeal pending'],
			str_getcsv($lines[2], ',', '"', '\\')
		);
	}//end testTheExportedCsvHasOneLinePerPublication()

	/**
	 * The retention service over a store that answers the stored publications.
	 *
	 * @return RetentionService The service.
	 */
	private function service(): RetentionService {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => (['publication_register' => 'pub-reg', 'publication_schema' => 'pub-sch'][$key] ?? $default)
		);

		$store = new class(self::publications()) {
			/**
			 * @param list<array<string, mixed>> $rows The stored publications.
			 */
			public function __construct(
				private array $rows,
			) {
			}

			/**
			 * @param array<string, mixed> $query The query.
			 * @param bool $_rbac Whether RBAC applies.
			 * @param bool $_multitenancy Whether multitenancy applies.
			 *
			 * @return array<string, mixed>
			 */
			public function searchObjectsPaginated(array $query = [], bool $_rbac = true, bool $_multitenancy = true): array {
				return ['results' => $this->rows, 'total' => count($this->rows)];
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($store);

		return new RetentionService($config, $container, $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class));
	}//end service()
}//end class
