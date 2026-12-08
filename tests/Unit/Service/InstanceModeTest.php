<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\InstanceMode;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(InstanceMode::class)]
final class InstanceModeTest extends TestCase {

	private function mode(string|\Throwable $stored): InstanceMode {
		$config = $this->createMock(IAppConfig::class);
		$call = $config->method('getValueString')->with('opencatalogi', InstanceMode::KEY, InstanceMode::PRODUCTION);
		if ($stored instanceof \Throwable) {
			$call->willThrowException($stored);
		} else {
			$call->willReturn($stored);
		}

		return new InstanceMode($config);
	}

	public function testProductionIsNotStaging(): void {
		$mode = $this->mode('production');
		self::assertNull($mode->stagingReason());
		self::assertFalse($mode->isStaging());
	}

	public function testAnythingElseIsStaging(): void {
		$mode = $this->mode('acceptatie');
		self::assertSame('staging', $mode->stagingReason());
		self::assertTrue($mode->isStaging());
	}

	public function testAnUnreadableModeIsStagingWithTheReason(): void {
		$mode = $this->mode(new RuntimeException('db gone'));
		self::assertSame('unreadable: db gone', $mode->stagingReason());
		self::assertTrue($mode->isStaging());
	}
}
