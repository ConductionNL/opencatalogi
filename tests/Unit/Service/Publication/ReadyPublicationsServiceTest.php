<?php

/**
 * Unit tests for ReadyPublicationsService.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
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

namespace Unit\Service\Publication;

use DateTimeImmutable;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\Publication\ReadyPublicationsService;
use PHPUnit\Framework\TestCase;

/**
 * Only an approved publication is listed, for the case reference and since the moment asked for.
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
 */
final class ReadyPublicationsServiceTest extends TestCase {
	/**
	 * A service whose register answers the given rows.
	 *
	 * @param array<int, array<string, mixed>> $rows The rows the register returns.
	 *
	 * @return ReadyPublicationsService
	 */
	private function service(array $rows): ReadyPublicationsService {
		$objects = new class ($rows) {
			/** @param array<int, array<string, mixed>> $rows The rows. */
			public function __construct(private array $rows) {
			}

			/** @return array{results: array<int, array<string, mixed>>} */
			public function searchObjectsPaginated(array $query, bool $_rbac): array {
				return ['results' => $this->rows];
			}
		};
		$lookup = $this->createMock(OpenRegisterLookupInterface::class);
		$lookup->method('objectService')->willReturn($objects);
		$lookup->method('registerConfiguration')->willReturn(['register' => 1, 'schema' => 2]);

		return new ReadyPublicationsService(openRegister: $lookup);
	}

	/**
	 * A row that is not approved is left out, and the case reference narrows the list.
	 *
	 * @return void
	 */
	public function testListsOnlyApprovedPublicationsOfTheAskedCase(): void {
		$service = $this->service(
			rows: [
				['id' => 'a', 'status' => 'approved', 'caseReference' => 'Z-1', 'approvedAt' => '2026-12-01T10:00:00+00:00'],
				['id' => 'b', 'status' => 'draft', 'caseReference' => 'Z-1'],
				['id' => 'c', 'status' => 'approved', 'caseReference' => 'Z-2', 'approvedAt' => '2026-12-02T10:00:00+00:00'],
			]
		);

		$all = $service->ready();
		$this->assertSame(['a', 'c'], array_column($all['results'], 'id'));
		$this->assertSame(2, $all['total']);

		$case = $service->ready(caseReference: 'Z-2');
		$this->assertSame(['c'], array_column($case['results'], 'id'));

		$blank = $service->ready(caseReference: '');
		$this->assertSame(['a', 'c'], array_column($blank['results'], 'id'));
	}

	/**
	 * Since a moment, an approval before it or with no readable moment is left out.
	 *
	 * @return void
	 */
	public function testSinceKeepsApprovalsAtOrAfterTheMoment(): void {
		$service = $this->service(
			rows: [
				['id' => 'early', 'status' => 'approved', 'approvedAt' => '2026-12-01T10:00:00+00:00'],
				['id' => 'late', 'status' => 'approved', 'approvedAt' => '2026-12-03T10:00:00+00:00'],
				['id' => 'unreadable', 'status' => 'approved', 'approvedAt' => 'not a date'],
			]
		);

		$result = $service->ready(since: new DateTimeImmutable('2026-12-02T00:00:00+00:00'));

		$this->assertSame(['late'], array_column($result['results'], 'id'));
		$this->assertSame('2026-12-02T00:00:00+00:00', $result['since']);
	}
}//end class
