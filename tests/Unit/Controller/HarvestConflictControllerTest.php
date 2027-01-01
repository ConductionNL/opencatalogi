<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\HarvestConflictController;
use OCA\OpenCatalogi\Harvest\HarvestConflictList;
use OCA\OpenCatalogi\Harvest\HarvestConflictResolver;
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
			new HarvestConflictList(new OpenRegisterReader($this->createMock(ContainerInterface::class), $apps), new HarvestConflictRow(), $this->createMock(\Psr\Log\LoggerInterface::class)),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new HarvestConflictResolver(new OpenRegisterReader($this->createMock(ContainerInterface::class), $apps))
		);

		$response = $controller->index();

		$this->assertSame(503, $response->getStatus());
		$this->assertSame('The harvest conflicts cannot be read right now.', $response->getData()['error']);
	}

	/**
	 * The resolve route answers what the resolver settled and failed.
	 *
	 * @return void
	 */
	public function testResolveAnswersTheSettledAndFailedKeys(): void {
		$reader = $this->createMock(OpenRegisterReader::class);
		$reader->method('resolveRecord')->willReturn(['ok' => false, 'error' => 'Refused']);
		$controller = new HarvestConflictController(
			'opencatalogi',
			$this->createMock(IRequest::class),
			new HarvestConflictList($reader, new HarvestConflictRow(), $this->createMock(\Psr\Log\LoggerInterface::class)),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new HarvestConflictResolver($reader)
		);

		$response = $controller->resolve(['3:11'], 'keep-local');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['settled' => [], 'failed' => [['key' => '3:11', 'error' => 'Refused']]], $response->getData());
	}

	/**
	 * A selection with a merge action or no keys is a 422.
	 *
	 * @return void
	 */
	public function testResolveAnswers422ForABadSelection(): void {
		$reader     = $this->createMock(OpenRegisterReader::class);
		$controller = new HarvestConflictController(
			'opencatalogi',
			$this->createMock(IRequest::class),
			new HarvestConflictList($reader, new HarvestConflictRow(), $this->createMock(\Psr\Log\LoggerInterface::class)),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new HarvestConflictResolver($reader)
		);

		$this->assertSame(422, $controller->resolve(['3:11'], 'merge')->getStatus());
		$this->assertSame(422, $controller->resolve([], 'discard')->getStatus());
	}
}
