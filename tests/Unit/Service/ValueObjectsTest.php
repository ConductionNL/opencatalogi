<?php

/**
 * Unit test for the small value objects of the publication and connection services.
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

namespace Unit\Service;

use OCA\OpenCatalogi\Service\Connection\StatusReport;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRequest;
use OCA\OpenCatalogi\Service\Publication\WithdrawalReason;
use OCA\OpenCatalogi\Service\WooCategory;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the value objects carry exactly what they were built with.
 *
 * @covers \OCA\OpenCatalogi\Service\WooCategory
 * @covers \OCA\OpenCatalogi\Service\Connection\StatusReport
 * @covers \OCA\OpenCatalogi\Service\Publication\WithdrawalReason
 * @covers \OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRequest
 */
class ValueObjectsTest extends TestCase {

	/**
	 * The Woo request category keeps its information category code.
	 *
	 * @return void
	 */
	public function testWooRequestCategoryCode(): void {
		$this->assertSame('infocat014', WooCategory::WOO_REQUEST);
	}//end testWooRequestCategoryCode()

	/**
	 * A status report exposes its key and status.
	 *
	 * @return void
	 */
	public function testStatusReportCarriesKeyAndStatus(): void {
		$report = new StatusReport('catalogue', 'ok');

		$this->assertSame('catalogue', $report->key);
		$this->assertSame('ok', $report->status);
	}//end testStatusReportCarriesKeyAndStatus()

	/**
	 * A withdrawal reason defaults to an empty tombstone.
	 *
	 * @return void
	 */
	public function testWithdrawalReasonDefaultsToEmptyTombstone(): void {
		$reason = new WithdrawalReason('duplicate', 'alice');

		$this->assertSame('duplicate', $reason->reason);
		$this->assertSame('alice', $reason->actor);
		$this->assertSame([], $reason->tombstone);
	}//end testWithdrawalReasonDefaultsToEmptyTombstone()

	/**
	 * A take-down request keeps its id, properties and withdrawal reason.
	 *
	 * @return void
	 */
	public function testTakeDownRequestCarriesItsParts(): void {
		$why     = new WithdrawalReason('error', 'bob', ['title' => 'Withdrawn']);
		$request = new PublicationTakeDownRequest('p-1', ['title' => 'Home'], $why);

		$this->assertSame('p-1', $request->id);
		$this->assertSame(['title' => 'Home'], $request->properties);
		$this->assertSame($why, $request->why);
		$this->assertSame(['title' => 'Withdrawn'], $request->why->tombstone);
	}//end testTakeDownRequestCarriesItsParts()
}//end class
