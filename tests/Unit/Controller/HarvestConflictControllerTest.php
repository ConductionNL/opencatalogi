<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\HarvestConflictController;
use OCA\OpenCatalogi\Harvest\HarvestConflictEntries;
use OCA\OpenCatalogi\Harvest\HarvestConflictList;
use OCA\OpenCatalogi\Harvest\HarvestConflictRow;
use OCA\OpenCatalogi\Harvest\OpenRegisterReader;
use OCP\App\IAppManager;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Unit tests for the harvest conflict list route.
 *
 * @covers \OCA\OpenCatalogi\Controller\HarvestConflictController
 */
class HarvestConflictControllerTest extends TestCase {

	/**
	 * A list that cannot be read is a 503 with the reason.
	 *
	 * @return void
	 */
	public function testIndexAnswers503WhenOpenRegisterIsMissing(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn([]);
		$controller = new HarvestConflictController(
			'opencatalogi',
			$this->createMock(IRequest::class),
			new HarvestConflictList(new HarvestConflictEntries(new OpenRegisterReader($this->createMock(ContainerInterface::class), $apps), new HarvestConflictRow(), $this->createMock(\Psr\Log\LoggerInterface::class))),
			$this->createMock(\Psr\Log\LoggerInterface::class)
		);

		$response = $controller->index();

		$this->assertSame(503, $response->getStatus());
		$this->assertSame('The harvest conflicts cannot be read right now.', $response->getData()['error']);
	}
}
