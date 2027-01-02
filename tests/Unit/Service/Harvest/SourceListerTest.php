<?php

/**
 * Tests for reading an application's sources on the current and on an older OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Harvest
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Harvest;

use OCA\OpenCatalogi\Service\Harvest\SourceLister;
use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use PHPUnit\Framework\TestCase;

/**
 * The sources come through findList when the mapper has it, and through findAll when it does not.
 */
class SourceListerTest extends TestCase {

	/**
	 * A mapper as OpenRegister has it from 22 December 2026: findList and no findAll.
	 *
	 * @param array<int, string> $sources The sources it returns.
	 *
	 * @return object The mapper.
	 */
	private function currentMapper(array $sources): object {
		return new class($sources) {

			/**
			 * The listing the mapper was asked for.
			 *
			 * @var ListQuery|null
			 */
			public ?ListQuery $query = null;

			/**
			 * Constructor.
			 *
			 * @param array<int, string> $sources The sources to return.
			 */
			public function __construct(private array $sources) {
			}//end __construct()

			/**
			 * The listed sources.
			 *
			 * @param ListQuery $query The listing.
			 *
			 * @return array<int, string>
			 */
			public function findList(ListQuery $query): array {
				$this->query = $query;
				return $this->sources;
			}//end findList()
		};
	}//end currentMapper()

	/**
	 * A current mapper is read through findList with the application filter and no limit.
	 *
	 * @return void
	 */
	public function testACurrentMapperIsReadThroughFindListWithoutALimit(): void {
		$mapper = $this->currentMapper(sources: ['a', 'b']);

		$sources = (new SourceLister())->list(mapper: $mapper, application: 'opencatalogi');

		$this->assertSame(expected: ['a', 'b'], actual: $sources);
		$this->assertSame(expected: ['application' => 'opencatalogi'], actual: $mapper->query->filters);
		$this->assertTrue(condition: $mapper->query->isUnbounded());
	}//end testACurrentMapperIsReadThroughFindListWithoutALimit()

	/**
	 * A mapper with findAll and no findList is still read through findAll.
	 *
	 * @return void
	 */
	public function testAnOlderMapperIsStillReadThroughFindAll(): void {
		$mapper = new class {

			/**
			 * The arguments findAll was called with.
			 *
			 * @var array<int, mixed>|null
			 */
			public ?array $arguments = null;

			/**
			 * All sources.
			 *
			 * @param int|null                  $limit   The limit.
			 * @param int|null                  $offset  The offset.
			 * @param array<string, mixed>|null $filters The filters.
			 *
			 * @return array<string, string> Keyed, as some mappers answer.
			 */
			public function findAll(?int $limit = null, ?int $offset = null, ?array $filters = []): array {
				$this->arguments = [$limit, $offset, $filters];
				return ['x' => 'a', 'y' => 'b'];
			}//end findAll()
		};

		$sources = (new SourceLister())->list(mapper: $mapper, application: 'opencatalogi');

		$this->assertSame(expected: ['a', 'b'], actual: $sources);
		$this->assertSame(expected: [null, null, ['application' => 'opencatalogi']], actual: $mapper->arguments);
	}//end testAnOlderMapperIsStillReadThroughFindAll()

	/**
	 * A mapper that has both is read through findList, the current way.
	 *
	 * @return void
	 */
	public function testAMapperWithBothIsReadThroughFindList(): void {
		$mapper = new class {

			/**
			 * The listing.
			 *
			 * @param ListQuery $query The listing.
			 *
			 * @return array<int, string>
			 */
			public function findList(ListQuery $query): array {
				return ['from-find-list'];
			}//end findList()

			/**
			 * All sources.
			 *
			 * @return array<int, string>
			 */
			public function findAll(): array {
				return ['from-find-all'];
			}//end findAll()
		};

		$this->assertSame(
			expected: ['from-find-list'],
			actual: (new SourceLister())->list(mapper: $mapper, application: 'opencatalogi')
		);
	}//end testAMapperWithBothIsReadThroughFindList()
}//end class
