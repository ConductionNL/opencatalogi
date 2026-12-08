<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use InvalidArgumentException;
use OCA\OpenCatalogi\Service\InstanceModeSwitch;
use OCA\OpenCatalogi\Service\OutsideReach;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for InstanceModeSwitch (instance-staging-mode REQ-STG-001).
 */
#[CoversClass(InstanceModeSwitch::class)]
final class InstanceModeSwitchTest extends TestCase {

	private IAppConfig|MockObject $appConfig;

	private IEventDispatcher|MockObject $dispatcher;

	private OutsideReach|MockObject $outside;

	protected function setUp(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->outside = $this->createMock(OutsideReach::class);
	}

	private function switch(): InstanceModeSwitch {
		return new InstanceModeSwitch($this->appConfig, $this->dispatcher, $this->outside);
	}

	public function testCurrentReportsTheStoredModeAndWhatLeavesOutside(): void {
		$outside = ['webhooks' => ['hook'], 'synchronisations' => []];
		$this->appConfig->method('getValueString')->with('opencatalogi', 'instance_mode', 'production')->willReturn('staging');
		$this->outside->method('list')->willReturn($outside);

		$this->assertSame(['mode' => 'staging', 'outside' => $outside], $this->switch()->current());
	}

	public function testAnUnreadableStoredModeReadsAsUnreadable(): void {
		$this->appConfig->method('getValueString')->willThrowException(new RuntimeException('broken'));
		$this->outside->method('list')->willReturn(['webhooks' => [], 'synchronisations' => []]);

		$this->assertSame('unreadable', $this->switch()->current()['mode']);
	}

	public function testAnUnknownModeIsRefused(): void {
		$this->appConfig->expects($this->never())->method('setValueString');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The instance mode must be production or staging.');
		$this->switch()->change(mode: 'testing', confirmed: true, userId: 'admin');
	}

	public function testTheSameModeChangesNothing(): void {
		$this->appConfig->method('getValueString')->willReturn('production');
		$this->appConfig->expects($this->never())->method('setValueString');
		$this->dispatcher->expects($this->never())->method('dispatchTyped');

		$this->assertSame(
			['mode' => 'production', 'previous' => 'production', 'changed' => false],
			$this->switch()->change(mode: 'production', confirmed: false, userId: 'admin')
		);
	}

	public function testAnUnconfirmedChangeIsRefused(): void {
		$this->appConfig->method('getValueString')->willReturn('production');
		$this->appConfig->expects($this->never())->method('setValueString');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Changing the instance mode needs a confirmation.');
		$this->switch()->change(mode: 'staging', confirmed: false, userId: 'admin');
	}

	public function testAConfirmedChangeIsStoredAndAudited(): void {
		$this->appConfig->method('getValueString')->willReturn('production');
		$this->appConfig->expects($this->once())->method('setValueString')->with('opencatalogi', 'instance_mode', 'staging');
		$audited = null;
		$this->dispatcher->expects($this->once())->method('dispatchTyped')->willReturnCallback(
			function ($event) use (&$audited): void {
				$audited = $event;
			}
		);

		$this->assertSame(
			['mode' => 'staging', 'previous' => 'production', 'changed' => true],
			$this->switch()->change(mode: 'staging', confirmed: true, userId: 'admin')
		);
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $audited);
		$this->assertSame('OpenCatalogi instance mode changed from %s to %s by %s', $audited->getLogMessage());
		$this->assertSame(['production', 'staging', 'admin'], $audited->getParameters());
	}
}
