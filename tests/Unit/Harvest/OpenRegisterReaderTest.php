<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Harvest;

use OCA\OpenCatalogi\Harvest\OpenRegisterReader;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * How the reader lists an application's harvest sources from OpenRegister's SourceMapper.
 *
 * @covers \OCA\OpenCatalogi\Harvest\OpenRegisterReader
 */
class OpenRegisterReaderTest extends TestCase {

	/**
	 * A mapper with findList (OpenRegister since December 2026) is asked for every source of the application.
	 *
	 * @return void
	 */
	public function testSourcesAreReadThroughFindList(): void {
		$mapper = new class {
			public ?object $query = null;
			public function findList(object $query): array {
				$this->query = $query;
				return [new ReaderTestSource(app: 'opencatalogi'), new ReaderTestSource(app: 'other')];
			}
		};

		$sources = $this->reader(mapper: $mapper)->sourcesOf(application: 'opencatalogi');

		$this->assertCount(1, $sources, 'A source of another application is left out.');
		$this->assertSame(['application' => 'opencatalogi'], $mapper->query->filters);
		$this->assertSame(PHP_INT_MAX, $mapper->query->limit, 'Every source is read, not the first page.');
	}

	/**
	 * A mapper that only has findAll (an older OpenRegister) is still read.
	 *
	 * @return void
	 */
	public function testAnOlderMapperIsReadThroughFindAll(): void {
		$mapper = new class {
			public array $filters = [];
			public function findAll($limit, $offset, array $filters): array {
				$this->filters = $filters;
				return [new ReaderTestSource(app: 'opencatalogi')];
			}
		};

		$this->assertCount(1, $this->reader(mapper: $mapper)->sourcesOf(application: 'opencatalogi'));
		$this->assertSame(['application' => 'opencatalogi'], $mapper->filters);
	}

	/**
	 * The reader over a container that answers the given mapper.
	 *
	 * @param object $mapper The SourceMapper double.
	 *
	 * @return OpenRegisterReader The reader.
	 */
	private function reader(object $mapper): OpenRegisterReader {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($mapper);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(['openregister']);

		return new OpenRegisterReader($container, $apps);
	}
}

/**
 * A source row with only the application it belongs to.
 */
class ReaderTestSource {

	/**
	 * @param string $app The application.
	 */
	public function __construct(private string $app) {
	}

	/**
	 * @return string The application.
	 */
	public function getApplication(): string {
		return $this->app;
	}
}
