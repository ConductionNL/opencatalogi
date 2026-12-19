<?php

/**
 * Scenario tests for the obligation overview of the national-index publication spec.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Publication\ObligationOverviewService;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ObligationOverviewService::assemble().
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\ObligationOverviewService
 */
class ObligationOverviewScenariosTest extends TestCase {

	private const NOW = '2026-11-03T10:00:00+00:00';

	/**
	 * Assemble the overview for sources and their answers at the fixed moment.
	 *
	 * @param array<int, array<string, mixed>> $sources The registered sources.
	 * @param array<string, mixed> $answers The obligations each source answered, by app id.
	 *
	 * @return array<string, mixed> The overview.
	 */
	private function overview(array $sources, array $answers): array {
		return (new ObligationOverviewService())->assemble($sources, $answers, new DateTimeImmutable(self::NOW));
	}//end overview()

	public function testASecondApplicationsObligationsAreListedBesideTheFirstOnes(): void {
		$overview = $this->overview(
			[['appId' => 'filinq'], ['appId' => 'dossiq']],
			[
				'filinq' => [['id' => 'a', 'dueDate' => '2027-01-01']],
				'dossiq' => [['id' => 'b', 'dueDate' => '2027-02-01']],
			]
		);

		$this->assertSame(['filinq', 'dossiq'], array_column($overview['obligations'], 'source'));
		$this->assertSame(['a', 'b'], array_column($overview['obligations'], 'id'));
		$this->assertSame(2, $overview['sourcesRead']);
		$this->assertSame(2, $overview['total']);
	}//end testASecondApplicationsObligationsAreListedBesideTheFirstOnes()

	public function testAnObligationWhosePublicationDatePassedUnpublishedIsListedAsLate(): void {
		$overview = $this->overview(
			[['appId' => 'filinq']],
			['filinq' => [
				['id' => 'late-one', 'dueDate' => '2026-01-01'],
				['id' => 'on-time', 'dueDate' => '2026-01-01', 'publishedAt' => '2025-12-30'],
				['id' => 'not-yet-due', 'dueDate' => '2027-01-01'],
			]]
		);

		$states = array_column($overview['obligations'], 'state', 'id');
		$this->assertSame('late', $states['late-one']);
		$this->assertSame('due', $states['not-yet-due']);
		$this->assertNotSame('late', $states['on-time']);
		$this->assertSame(1, $overview['late']);
	}//end testAnObligationWhosePublicationDatePassedUnpublishedIsListedAsLate()
}//end class
