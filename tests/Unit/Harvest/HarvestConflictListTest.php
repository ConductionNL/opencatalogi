<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Harvest;

use OCA\OpenCatalogi\Harvest\HarvestConflictEntries;
use OCA\OpenCatalogi\Harvest\HarvestConflictList;
use OCA\OpenCatalogi\Harvest\HarvestConflictRow;
use OCA\OpenCatalogi\Harvest\OpenRegisterReader;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Unit tests for the list of harvest conflicts over every source.
 *
 * @covers \OCA\OpenCatalogi\Harvest\HarvestConflictEntries
 * @covers \OCA\OpenCatalogi\Harvest\HarvestConflictList
 * @covers \OCA\OpenCatalogi\Harvest\HarvestConflictRow
 * @covers \OCA\OpenCatalogi\Harvest\OpenRegisterReader
 */
class HarvestConflictListTest extends TestCase {

	/**
	 * A title in the mapped data wins; else the raw data; else the external id.
	 *
	 * @return void
	 */
	public function testDatasetTitleFallsBackFromMappedToRawToExternalId(): void {
		$this->assertSame('Mapped', (new HarvestConflictRow())->datasetTitle(['mappedData' => ['title' => 'Mapped'], 'rawData' => ['title' => 'Raw']]));
		$this->assertSame('Raw', (new HarvestConflictRow())->datasetTitle(['rawData' => ['title' => 'Raw']]));
		$this->assertSame('Dct', (new HarvestConflictRow())->datasetTitle(['rawData' => ['dct:title' => ['@value' => 'Dct']]]));
		$this->assertSame('ext-1', (new HarvestConflictRow())->datasetTitle(['externalId' => 'ext-1', 'mappedData' => ['title' => '']]));
	}

	/**
	 * A route needs both the slug and the uuid.
	 *
	 * @return void
	 */
	public function testRouteNeedsSlugAndUuid(): void {
		$this->assertSame(
			['name' => 'PublicationDetail', 'params' => ['catalogSlug' => 'cat', 'id' => 'u1']],
			(new HarvestConflictRow())->route('cat', 'u1')
		);
		$this->assertNull((new HarvestConflictRow())->route(null, 'u1'));
		$this->assertNull((new HarvestConflictRow())->route('cat', ''));
	}

	/**
	 * One row per conflict over every source, the local title first, with the catalogue slug in the route.
	 *
	 * @return void
	 */
	public function testListJoinsConflictsOfEverySourceWithTheirPublication(): void {
		$list = $this->list(
			[
				$this->source(1, 'Feed A', ['targetCatalog' => 7]),
				$this->source(2, 'Feed B', []),
			],
			[
				1 => [
					['id' => 10, 'status' => 'conflict', 'objectUuid' => 'u1', 'conflictReason' => 'local-edited', 'updated' => '2027-01-01', 'mappedData' => ['title' => 'Harvested']],
					['id' => 11, 'status' => 'imported', 'objectUuid' => 'u2'],
				],
				2 => [
					['id' => 20, 'status' => 'conflict', 'objectUuid' => 'u3', 'conflictReason' => 'pre-existing-claim', 'created' => '2026-12-01', 'externalId' => 'ext-3'],
				],
			],
			['u1' => ['title' => 'Local title'], '7' => ['slug' => 'cat']]
		);

		$page = $list->list();

		$this->assertSame(2, $page['total']);
		$this->assertSame([], $page['failed']);
		$this->assertSame('1:10', $page['results'][0]['key']);
		$this->assertSame('Local title', $page['results'][0]['title']);
		$this->assertSame('Harvested', $page['results'][0]['dataset']);
		$this->assertSame('Feed A', $page['results'][0]['feed']);
		$this->assertSame('local-edited', $page['results'][0]['reason']);
		$this->assertSame('2027-01-01', $page['results'][0]['since']);
		$this->assertSame(['catalogSlug' => 'cat', 'id' => 'u1'], $page['results'][0]['route']['params']);
		$this->assertSame('2:20', $page['results'][1]['key']);
		$this->assertSame('ext-3', $page['results'][1]['title']);
		$this->assertNull($page['results'][1]['route']);
		$this->assertSame('2026-12-01', $page['results'][1]['since']);
	}

	/**
	 * A source whose records cannot be read is named and the others still return.
	 *
	 * @return void
	 */
	public function testAFailingSourceIsNamedAndTheRestStillReturns(): void {
		$list = $this->list(
			[$this->source(1, 'Broken', []), $this->source(2, 'Fine', [])],
			[2 => [['id' => 5, 'status' => 'conflict', 'objectUuid' => 'u1']]],
			[],
			[1]
		);

		$page = $list->list();

		$this->assertCount(1, $page['results']);
		$this->assertSame('2:5', $page['results'][0]['key']);
		$this->assertCount(1, $page['failed']);
		$this->assertSame('1', $page['failed'][0]['sourceId']);
		$this->assertSame('Broken', $page['failed'][0]['feed']);
		$this->assertArrayNotHasKey('error', $page['failed'][0]);
	}

	/**
	 * A page is a slice of the rows; the total stays the full count.
	 *
	 * @return void
	 */
	public function testListPaginates(): void {
		$records = [];
		for ($i = 1; $i <= 5; $i++) {
			$records[] = ['id' => $i, 'status' => 'conflict', 'objectUuid' => 'u' . $i];
		}

		$page = $this->list([$this->source(1, 'A', [])], [1 => $records], [])->list(2, 2);

		$this->assertSame(5, $page['total']);
		$this->assertSame(['1:3', '1:4'], array_column($page['results'], 'key'));
		$this->assertSame(2, $page['offset']);
	}

	/**
	 * Collecting keeps only the conflict records, each with its source, and names a failing source.
	 *
	 * @return void
	 */
	public function testEntriesCollectKeepsOnlyConflictsAndNamesAFailingSource(): void {
		$fine    = $this->source(2, 'Fine', []);
		$entries = $this->entries(
			[$this->source(1, 'Broken', []), $fine],
			[2 => [['id' => 5, 'status' => 'conflict'], ['id' => 6, 'status' => 'synced'], 'not a record']],
			[],
			[1]
		);

		$found = $entries->collect();

		$this->assertCount(1, $found['entries']);
		$this->assertSame($fine, $found['entries'][0]['source']);
		$this->assertSame(5, $found['entries'][0]['record']['id']);
		$this->assertSame([['sourceId' => '1', 'feed' => 'Broken']], $found['failed']);
	}

	/**
	 * Rows of an empty page read nothing and are empty; a row names its feed by id when it has no title.
	 *
	 * @return void
	 */
	public function testEntriesRowsOfAPage(): void {
		$entries = $this->entries([], [], []);
		$this->assertSame([], $entries->rowsOf(entries: []));

		$source = $this->source(7, '', []);
		$rows   = $entries->rowsOf(entries: [['source' => $source, 'record' => ['id' => 3, 'status' => 'conflict']]]);

		$this->assertCount(1, $rows);
		$this->assertSame('7:3', $rows[0]['key']);
		$this->assertSame('7', $rows[0]['feed']);
	}

	/**
	 * Without OpenRegister the list refuses.
	 *
	 * @return void
	 */
	public function testListRefusesWithoutOpenRegister(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn([]);
		$list = new HarvestConflictList(new HarvestConflictEntries(new OpenRegisterReader($this->createMock(ContainerInterface::class), $apps), new HarvestConflictRow(), $this->createMock(\Psr\Log\LoggerInterface::class)));

		$this->expectException(RuntimeException::class);
		$list->list();
	}

	/**
	 * A list over doubles of OpenRegister's services.
	 *
	 * @param array<int, object>              $sources The sources.
	 * @param array<int, array<int, mixed>>   $records Sync records by source id.
	 * @param array<string, array>            $objects Objects by id.
	 * @param array<int, int>                 $failing Source ids whose route answers 500.
	 *
	 * @return HarvestConflictList The list.
	 */
	private function list(array $sources, array $records, array $objects, array $failing=[]): HarvestConflictList {
		return new HarvestConflictList($this->entries($sources, $records, $objects, $failing));
	}

	/**
	 * The entries reader over doubles of OpenRegister's services.
	 *
	 * @param array<int, object>            $sources The sources.
	 * @param array<int, array<int, mixed>> $records Sync records by source id.
	 * @param array<string, array>          $objects Objects by id.
	 * @param array<int, int>               $failing Source ids whose route answers 500.
	 *
	 * @return HarvestConflictEntries The entries reader.
	 */
	private function entries(array $sources, array $records, array $objects, array $failing=[]): HarvestConflictEntries {
		$mapper = new class($sources) {
			public function __construct(private array $sources) {
			}
			public function findAll($a, $b, array $filters): array {
				return $this->sources;
			}
		};
		$controller = new class($records, $failing) {
			public function __construct(private array $records, private array $failing) {
			}
			public function index(int $id): JSONResponse {
				if (in_array($id, $this->failing, true) === true) {
					return new JSONResponse(['error' => 'boom'], 500);
				}
				return new JSONResponse(['results' => ($this->records[$id] ?? [])]);
			}
		};
		$objectService = new class($objects) {
			public function __construct(private array $objects) {
			}
			public function find(string $id, bool $_rbac = true, bool $_multitenancy = true): ?object {
				if (isset($this->objects[$id]) === false) {
					throw new RuntimeException('gone');
				}
				return new class($this->objects[$id]) {
					public function __construct(private array $data) {
					}
					public function jsonSerialize(): array {
						return $this->data;
					}
				};
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				['OCA\OpenRegister\Db\SourceMapper', $mapper],
				['OCA\OpenRegister\Controller\SyncRecordsController', $controller],
				['OCA\OpenRegister\Service\ObjectService', $objectService],
			]
		);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(['openregister']);

		return new HarvestConflictEntries(new OpenRegisterReader($container, $apps), new HarvestConflictRow(), $this->createMock(\Psr\Log\LoggerInterface::class));
	}

	/**
	 * A source double.
	 *
	 * @param int                  $id     The id.
	 * @param string               $title  The title.
	 * @param array<string, mixed> $config The config.
	 *
	 * @return object The source.
	 */
	private function source(int $id, string $title, array $config): object {
		return new class($id, $title, $config) {
			public function __construct(private int $id, private string $title, private array $config) {
			}
			public function getId(): int {
				return $this->id;
			}
			public function getTitle(): string {
				return $this->title;
			}
			public function getConfig(): array {
				return $this->config;
			}
			public function getApplication(): string {
				return 'opencatalogi';
			}
		};
	}
}
