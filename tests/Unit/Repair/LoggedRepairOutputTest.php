<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Repair\LoggedRepairOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(LoggedRepairOutput::class)]
class LoggedRepairOutputTest extends TestCase {
	public function testDebugGoesToTheLoggerTaggedWithTheApp(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with('step one', ['app' => 'opencatalogi']);

		(new LoggedRepairOutput($logger))->debug('step one');
	}

	public function testInfoAndWarningAreLoggedAsStrings(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with('7', ['app' => 'opencatalogi']);
		$logger->expects($this->once())->method('warning')->with('careful', ['app' => 'opencatalogi']);

		$out = new LoggedRepairOutput($logger);
		$out->info(7);
		$out->warning('careful');
	}
}
