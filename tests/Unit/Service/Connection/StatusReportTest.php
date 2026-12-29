<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Connection;

use OCA\OpenCatalogi\Service\Connection\StatusReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StatusReport::class)]
class StatusReportTest extends TestCase {
	public function testHoldsTheConnectionKeyAndTheStatus(): void {
		$report = new StatusReport(key: 'sync', status: 'degraded');

		$this->assertSame('sync', $report->key);
		$this->assertSame('degraded', $report->status);
	}

	public function testTwoReportsKeepTheirOwnValues(): void {
		$first = new StatusReport(key: 'sync', status: 'ok');
		$second = new StatusReport(key: 'broadcast', status: 'failed');

		$this->assertSame('ok', $first->status);
		$this->assertSame('broadcast', $second->key);
		$this->assertNotSame($first->key, $second->key);
	}
}
