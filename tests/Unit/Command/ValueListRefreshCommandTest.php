<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Command;

use OCA\OpenCatalogi\Command\ValueListRefreshCommand;
use OCA\OpenCatalogi\Contract\ValueListRefreshInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `occ opencatalogi:value-lists:refresh` refreshes every value list now (REQ-IMC-004).
 *
 * @covers \OCA\OpenCatalogi\Command\ValueListRefreshCommand
 * @covers \OCA\OpenCatalogi\Command\MaintenanceCommand
 *
 * @spec openspec/changes/archive/2026-12-03-value-lists-refresh-from-the-command-line/specs/maintenance-commands/spec.md#requirement-the-value-lists-are-refreshed-from-the-command-line-req-imc-004
 */
class ValueListRefreshCommandTest extends TestCase {

	/**
	 * Each list is printed with its counts or its error; one failed list exits 1.
	 *
	 * @return void
	 */
	public function testRefreshesEveryListAndExitsOneOnAFailure(): void {
		$refresh = $this->createMock(ValueListRefreshInterface::class);
		$refresh->expects($this->once())->method('refreshAll')->willReturn([
			'informatiecategorieen' => ['lastRefreshAt' => 'x', 'created' => 17, 'updated' => 0, 'deprecated' => 0, 'error' => null],
			'talen'                 => ['lastRefreshAt' => 'x', 'created' => 0, 'updated' => 0, 'deprecated' => 0, 'error' => 'HTTP 503'],
		]);

		$tester = new CommandTester(new ValueListRefreshCommand($refresh));

		$this->assertSame(1, $tester->execute([]));
		$this->assertSame(
			"OK informatiecategorieen: 17 created, 0 updated, 0 deprecated\nFAILED talen: HTTP 503\nRefreshed 2 value lists, 1 failed.\n",
			$tester->getDisplay()
		);
	}//end testRefreshesEveryListAndExitsOneOnAFailure()

	/**
	 * All refreshed exits 0, and --output=json prints the per-list results.
	 *
	 * @return void
	 */
	public function testAllRefreshedExitsZeroAndJsonIsTheResults(): void {
		$results = ['soortHandeling' => ['lastRefreshAt' => 'x', 'created' => 0, 'updated' => 3, 'deprecated' => 1, 'error' => null]];
		$refresh = $this->createMock(ValueListRefreshInterface::class);
		$refresh->method('refreshAll')->willReturn($results);

		$tester = new CommandTester(new ValueListRefreshCommand($refresh));

		$this->assertSame(0, $tester->execute(['--output' => 'json']));
		$this->assertSame($results, json_decode($tester->getDisplay(), true));
	}//end testAllRefreshedExitsZeroAndJsonIsTheResults()

	/**
	 * An unknown --output format is wrong usage and refreshes nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownOutputFormatExitsTwo(): void {
		$refresh = $this->createMock(ValueListRefreshInterface::class);
		$refresh->expects($this->never())->method('refreshAll');
		$tester = new CommandTester(new ValueListRefreshCommand($refresh));

		$this->assertSame(2, $tester->execute(['--output' => 'yaml']));
		$this->assertSame("Error: --output must be plain or json, not yaml.\n", $tester->getDisplay());
	}//end testAnUnknownOutputFormatExitsTwo()

}//end class
