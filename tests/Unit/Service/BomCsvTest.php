<?php

/**
 * The inventory list CSV: BOM, header row and one line per row.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\BomCsv;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\BomCsv
 */
class BomCsvTest extends TestCase {

	/**
	 * The document opens with the UTF-8 BOM and the header row.
	 *
	 * @return void
	 */
	public function testStartsWithBomAndHeaderRow(): void {
		$csv = (new BomCsv(columns: ['title' => 'Title', 'status' => 'Status']))->render([]);

		$this->assertSame("\xEF\xBB\xBFTitle,Status\n", $csv);
	}//end testStartsWithBomAndHeaderRow()

	/**
	 * Cells follow the column order, not the order of the row's keys.
	 *
	 * @return void
	 */
	public function testCellsFollowColumnOrder(): void {
		$csv = (new BomCsv(columns: ['title' => 'Title', 'status' => 'Status']))->render(
			[['status' => 'published', 'title' => 'Report', 'ignored' => 'x']]
		);

		$this->assertSame("\xEF\xBB\xBFTitle,Status\nReport,published\n", $csv);
	}//end testCellsFollowColumnOrder()

	/**
	 * A missing value is an empty cell, and a comma in a value is quoted.
	 *
	 * @return void
	 */
	public function testMissingValueIsEmptyAndCommasAreQuoted(): void {
		$csv = (new BomCsv(columns: ['title' => 'Title', 'status' => 'Status']))->render(
			(static function () {
				yield ['title' => 'Plan, 2026'];
			})()
		);

		$this->assertSame("\xEF\xBB\xBFTitle,Status\n\"Plan, 2026\",\n", $csv);
	}//end testMissingValueIsEmptyAndCommasAreQuoted()
}//end class
