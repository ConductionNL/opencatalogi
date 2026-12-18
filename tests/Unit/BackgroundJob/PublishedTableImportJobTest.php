<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use InvalidArgumentException;
use OCA\OpenCatalogi\BackgroundJob\PublishedTableImportJob;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Contract\TableImportQueueInterface;
use OCA\OpenCatalogi\Service\Table\PublishedTableService;
use OCA\OpenCatalogi\Service\Table\TableImportFollowUp;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;

/**
 * A stand-in for OpenRegister's ObjectService: answers one search and records saves.
 */
class ImportJobObjects {

	/**
	 * The saved objects.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $saved = [];

	/**
	 * The search queries.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $queries = [];

	/**
	 * Constructor.
	 *
	 * @param array<int, array<string, mixed>> $results What a search answers.
	 */
	public function __construct(public array $results = []) {
	}//end __construct()

	/**
	 * ObjectService search.
	 *
	 * @param array<string, mixed> $query   The query.
	 * @param mixed                ...$rest The options.
	 *
	 * @return array<string, mixed> The page.
	 */
	public function searchObjectsPaginated(array $query, mixed ...$rest): array {
		$this->queries[] = $query;

		return ['results' => $this->results, 'total' => count($this->results)];
	}//end searchObjectsPaginated()

	/**
	 * ObjectService save.
	 *
	 * @param array<string, mixed> $object  The object.
	 * @param mixed                ...$rest The options.
	 *
	 * @return array<string, mixed> The stored object.
	 */
	public function saveObject(array $object, mixed ...$rest): array {
		$this->saved[] = $object;

		return $object;
	}//end saveObject()
}//end class

/**
 * The background import of a published table ends `ready` or `failed`, never `importing` (REQ-DFA-002).
 *
 * @covers \OCA\OpenCatalogi\BackgroundJob\PublishedTableImportJob
 * @covers \OCA\OpenCatalogi\Service\Table\TableImportFollowUp
 * @covers \OCA\OpenCatalogi\Service\Table\PublishedTableRecords
 * @uses \OCA\OpenCatalogi\Service\SchemaObjects
 * @uses \OCA\OpenCatalogi\Service\Table\PublishedTableService
 *
 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
 */
class PublishedTableImportJobTest extends TestCase {

	/**
	 * The stored table the job imports.
	 *
	 * @var array<string, mixed>
	 */
	private const TABLE = [
		'id' => 't1',
		'publication' => 'p1',
		'file' => '77',
		'title' => 'speeltuinen.csv',
		'status' => 'importing',
		'importedBy' => 'anna',
	];

	/**
	 * The table service double.
	 *
	 * @var PublishedTableService&MockObject
	 */
	private PublishedTableService $tables;

	/**
	 * The object service double.
	 *
	 * @var ImportJobObjects
	 */
	private ImportJobObjects $objects;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = new ImportJobObjects();
		$this->tables = $this->partialTables();
	}//end setUp()

	/**
	 * The table service with its OpenRegister reads and writes real, over the
	 * fake object service, and its lookup and import doubled.
	 *
	 * @return PublishedTableService&MockObject The service.
	 */
	private function partialTables(): PublishedTableService {
		$registers = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$registers->method('objectService')->willReturnCallback(fn (): ImportJobObjects => $this->objects);
		$registers->method('registerConfiguration')->willReturn(['register' => 'pub', 'schema' => 'tbl']);

		return $this->getMockBuilder(className: PublishedTableService::class)
			->setConstructorArgs(arguments: [$registers, $this->createMock(originalClassName: ContainerInterface::class)])
			->onlyMethods(methods: ['findTable', 'reimport'])
			->getMock();
	}//end partialTables()

	/**
	 * Run the job with an argument.
	 *
	 * @param mixed $argument The job argument.
	 * @param int   $now      The clock's time.
	 *
	 * @return void
	 */
	private function runJob(mixed $argument, int $now = 1_800_000_000): void {
		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('getTime')->willReturn($now);

		$followUp = new TableImportFollowUp(
			tables: $this->tables,
			queue: $this->createMock(originalClassName: TableImportQueueInterface::class),
			time: $time
		);
		$job = new PublishedTableImportJob(time: $time, followUp: $followUp, logger: new NullLogger());

		$run = new ReflectionMethod(objectOrMethod: $job, method: 'run');
		$run->setAccessible(accessible: true);
		$run->invoke($job, $argument);
	}//end runJob()

	/**
	 * A failed import ends the table failed with the user who started it, so the notification reaches them.
	 *
	 * @return void
	 */
	public function testAFailedImportEndsFailedWithImportedBy(): void {
		$this->tables->method('findTable')->with('t1')->willReturn(self::TABLE);
		$this->tables->expects($this->once())->method('reimport')
			->with(self::TABLE, 'bram')
			->willReturn(['status' => 'failed', 'lastError' => 'Row 350: not a number', 'importedBy' => 'bram'] + self::TABLE);

		$this->runJob(argument: ['table' => 't1', 'importedBy' => 'bram']);

		$this->assertSame(expected: [], actual: $this->objects->saved, message: 'the import itself stored the outcome');
	}//end testAFailedImportEndsFailedWithImportedBy()

	/**
	 * Anything thrown outside the import (a publication or attachment that is gone) ends the table failed with its message.
	 *
	 * @return void
	 */
	public function testAThrowableEndsFailed(): void {
		$this->tables->method('findTable')->willReturn(self::TABLE);
		$this->tables->method('reimport')->willThrowException(new InvalidArgumentException('The publication has no attachment 77.'));

		$this->runJob(argument: ['table' => 't1', 'importedBy' => '']);

		$this->assertCount(expectedCount: 1, haystack: $this->objects->saved);
		$saved = $this->objects->saved[0];
		$this->assertSame(expected: 'failed', actual: $saved['status']);
		$this->assertSame(expected: 'The publication has no attachment 77.', actual: $saved['lastError']);
		$this->assertSame(expected: 'anna', actual: $saved['importedBy'], message: 'without a starter the table keeps its last importer');
	}//end testAThrowableEndsFailed()

	/**
	 * A table importing for over an hour is ended failed by the next run; a recent one and the job's own table are left alone.
	 *
	 * @return void
	 */
	public function testAStaleImportIsFailed(): void {
		$now = 1_800_000_000;
		$this->objects->results = [
			['id' => 'old', 'status' => 'importing', '@self' => ['updated' => gmdate('c', $now - 3601)]],
			['id' => 'new', 'status' => 'importing', '@self' => ['updated' => gmdate('c', $now - 60)]],
			['id' => 't1', 'status' => 'importing', '@self' => ['updated' => gmdate('c', $now - 7200)]],
			['id' => 'done', 'status' => 'ready', '@self' => ['updated' => gmdate('c', $now - 7200)]],
			['id' => 'unknown', 'status' => 'importing'],
		];
		$this->tables->method('findTable')->willReturn(null);

		$this->runJob(argument: ['table' => 't1'], now: $now);

		$this->assertSame(expected: ['status' => 'importing', '_limit' => 100], actual: array_diff_key($this->objects->queries[0], ['@self' => 1]));
		$this->assertCount(expectedCount: 1, haystack: $this->objects->saved);
		$this->assertSame(expected: 'old', actual: $this->objects->saved[0]['id']);
		$this->assertSame(expected: 'failed', actual: $this->objects->saved[0]['status']);
		$this->assertSame(expected: TableImportFollowUp::STALE_ERROR, actual: $this->objects->saved[0]['lastError']);
		$this->assertArrayNotHasKey(key: '@self', array: $this->objects->saved[0]);
	}//end testAStaleImportIsFailed()

	/**
	 * A run without a table only sweeps; a sweep that throws does not stop the import.
	 *
	 * @return void
	 */
	public function testASweepThatThrowsDoesNotStopTheImport(): void {
		$this->tables->expects($this->never())->method('findTable');
		$this->runJob(argument: 'not an array');

		$this->objects = new class extends ImportJobObjects {
			/**
			 * A search that fails.
			 *
			 * @param array<string, mixed> $query   The query.
			 * @param mixed                ...$rest The options.
			 *
			 * @return array<string, mixed> Never.
			 */
			public function searchObjectsPaginated(array $query, mixed ...$rest): array {
				throw new RuntimeException('OpenRegister is down');
			}//end searchObjectsPaginated()
		};
		$tables = $this->partialTables();
		$tables->method('findTable')->willReturn(self::TABLE);
		$tables->expects($this->once())->method('reimport')->willReturn(self::TABLE);
		$this->tables = $tables;

		$this->runJob(argument: ['table' => 't1', 'importedBy' => 'anna']);
	}//end testASweepThatThrowsDoesNotStopTheImport()

	/**
	 * A table that is gone is not imported, and the job does not fail.
	 *
	 * @return void
	 */
	public function testAGoneTableIsSkipped(): void {
		$this->tables->method('findTable')->willReturn(null);
		$this->tables->expects($this->never())->method('reimport');

		$this->runJob(argument: ['table' => 'gone', 'importedBy' => 'anna']);

		$this->assertSame(expected: [], actual: $this->objects->saved);
	}//end testAGoneTableIsSkipped()

	/**
	 * A lookup that throws before the import starts is logged as an error, not thrown out of the job.
	 *
	 * @return void
	 */
	public function testALookupFailureIsLoggedNotThrown(): void {
		$this->tables->method('findTable')->willThrowException(new RuntimeException('OpenRegister is down'));
		$this->tables->expects($this->never())->method('reimport');

		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);
		$logger = $this->createMock(originalClassName: \Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[PublishedTableImportJob] the table could not be imported',
			['table' => 't1', 'exception' => 'OpenRegister is down']
		);
		$followUp = new TableImportFollowUp(
			tables: $this->tables,
			queue: $this->createMock(originalClassName: TableImportQueueInterface::class),
			time: $time
		);
		$job = new PublishedTableImportJob(time: $time, followUp: $followUp, logger: $logger);

		$run = new ReflectionMethod(objectOrMethod: $job, method: 'run');
		$run->invoke($job, ['table' => 't1', 'importedBy' => 'anna']);
	}//end testALookupFailureIsLoggedNotThrown()

	/**
	 * The follow-up over the doubles, with a queue double.
	 *
	 * @param TableImportQueueInterface $queue The queue.
	 * @param int                       $now   The clock's time.
	 *
	 * @return TableImportFollowUp
	 */
	private function followUp(TableImportQueueInterface $queue, int $now = 1_800_000_000): TableImportFollowUp {
		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('getTime')->willReturn($now);

		return new TableImportFollowUp(tables: $this->tables, queue: $queue, time: $time);
	}//end followUp()

	/**
	 * A throwable without a message still ends the table failed, with a generic reason.
	 *
	 * @return void
	 */
	public function testAThrowableWithoutAMessageEndsFailedWithAGenericReason(): void {
		$this->tables->method('findTable')->willReturn(self::TABLE);
		$this->tables->method('reimport')->willThrowException(new RuntimeException('   '));

		$stored = $this->followUp(queue: $this->createMock(originalClassName: TableImportQueueInterface::class))->run(tableId: 't1', importedBy: 'bram');

		$this->assertSame(expected: 'failed', actual: $stored['status']);
		$this->assertSame(expected: 'The import failed.', actual: $stored['lastError']);
		$this->assertSame(expected: 'bram', actual: $stored['importedBy']);
	}//end testAThrowableWithoutAMessageEndsFailedWithAGenericReason()

	/**
	 * An importing table whose update time cannot be parsed is not taken for stale.
	 *
	 * @return void
	 */
	public function testAnUnreadableUpdateTimeIsNotStale(): void {
		$this->objects->results = [
			['id' => 'garbled', 'status' => 'importing', '@self' => ['updated' => 'not a date at all']],
			['id' => 'flat', 'status' => 'importing', 'updated' => gmdate('c', 1_800_000_000 - 7200)],
		];

		$ended = $this->followUp(queue: $this->createMock(originalClassName: TableImportQueueInterface::class))->failStaleImports();

		$this->assertSame(expected: 1, actual: $ended);
		$this->assertSame(expected: ['flat'], actual: array_column($this->objects->saved, 'id'));
	}//end testAnUnreadableUpdateTimeIsNotStale()

	/**
	 * No file id queues nothing and does not search.
	 *
	 * @return void
	 */
	public function testNoFileIdQueuesNothing(): void {
		$queue = $this->createMock(originalClassName: TableImportQueueInterface::class);
		$queue->expects($this->never())->method('queue');

		$this->assertSame(expected: 0, actual: $this->followUp(queue: $queue)->queueForFile(fileId: 0, importedBy: 'anna'));
		$this->assertSame(expected: 0, actual: $this->followUp(queue: $queue)->queueForFile(fileId: -3, importedBy: 'anna'));
		$this->assertSame(expected: [], actual: $this->objects->queries);
	}//end testNoFileIdQueuesNothing()
}//end class
