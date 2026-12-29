<?php

/**
 * Unit tests for DatasetViewReader.
 *
 * @category Test
 * @package  Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\DatasetViewServiceInterface;
use OCA\OpenCatalogi\Contract\PublishedTableServiceInterface;
use OCA\OpenCatalogi\Controller\DatasetViewReader;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * What a public view read may see: a table only when the catalogue exists, the
 * table is the publication's and ready, and the publication is readable; a view
 * only when it shows that table.
 *
 * @covers \OCA\OpenCatalogi\Controller\DatasetViewReader
 */
class DatasetViewReaderTest extends TestCase {

	private const WHERE = ['catalogSlug' => 'cat', 'publicationId' => 'pub-1', 'tableId' => 'tab-1'];

	/**
	 * @var CatalogiServiceInterface&MockObject
	 */
	private CatalogiServiceInterface&MockObject $catalogs;

	/**
	 * @var PublishedTableServiceInterface&MockObject
	 */
	private PublishedTableServiceInterface&MockObject $tables;

	/**
	 * @var DatasetViewServiceInterface&MockObject
	 */
	private DatasetViewServiceInterface&MockObject $views;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var DatasetViewReader
	 */
	private DatasetViewReader $reader;

	/**
	 * Build the reader over mocked services.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->catalogs = $this->createMock(originalClassName: CatalogiServiceInterface::class);
		$this->tables   = $this->createMock(originalClassName: PublishedTableServiceInterface::class);
		$this->views    = $this->createMock(originalClassName: DatasetViewServiceInterface::class);
		$this->logger   = $this->createMock(originalClassName: LoggerInterface::class);
		$this->reader   = new DatasetViewReader($this->catalogs, $this->tables, $this->views, $this->logger);
	}//end setUp()

	/**
	 * A ready table of a readable publication in a known catalogue is returned.
	 *
	 * @return void
	 */
	public function testReadableTableReturnsTheTable(): void {
		$table = ['id' => 'tab-1', 'publication' => 'pub-1', 'status' => 'ready'];
		$this->catalogs->method('getCatalogBySlug')->with('cat')->willReturn(['slug' => 'cat']);
		$this->tables->method('findTable')->with(tableId: 'tab-1')->willReturn($table);
		$this->tables->method('canReadPublication')->with(publicationId: 'pub-1')->willReturn(true);

		$this->assertSame(expected: $table, actual: $this->reader->readableTable(self::WHERE));
	}//end testReadableTableReturnsTheTable()

	/**
	 * An unknown catalogue stops the read before the table is looked up.
	 *
	 * @return void
	 */
	public function testUnknownCatalogueIsRefusedWithoutReadingTheTable(): void {
		$this->catalogs->method('getCatalogBySlug')->willReturn(null);
		$this->tables->expects($this->never())->method('findTable');

		$this->assertNull(actual: $this->reader->readableTable(self::WHERE));
	}//end testUnknownCatalogueIsRefusedWithoutReadingTheTable()

	/**
	 * A missing, foreign or not-ready table is refused before the publication check.
	 *
	 * @param array<string, mixed>|null $table The table record the service returns.
	 *
	 * @return void
	 * @dataProvider unreadableTables
	 */
	public function testMissingForeignOrUnreadyTableIsRefused(?array $table): void {
		$this->catalogs->method('getCatalogBySlug')->willReturn(['slug' => 'cat']);
		$this->tables->method('findTable')->willReturn($table);
		$this->tables->expects($this->never())->method('canReadPublication');

		$this->assertNull(actual: $this->reader->readableTable(self::WHERE));
	}//end testMissingForeignOrUnreadyTableIsRefused()

	/**
	 * Tables that may not be read through this route.
	 *
	 * @return array<string, array{0: array<string, mixed>|null}>
	 */
	public static function unreadableTables(): array {
		return [
			'no table'          => [null],
			'other publication' => [['publication' => 'pub-2', 'status' => 'ready']],
			'not ready'         => [['publication' => 'pub-1', 'status' => 'importing']],
			'no status'         => [['publication' => 'pub-1']],
		];
	}//end unreadableTables()

	/**
	 * A publication the caller may not read hides its table.
	 *
	 * @return void
	 */
	public function testUnreadablePublicationHidesTheTable(): void {
		$this->catalogs->method('getCatalogBySlug')->willReturn(['slug' => 'cat']);
		$this->tables->method('findTable')->willReturn(['publication' => 'pub-1', 'status' => 'ready']);
		$this->tables->method('canReadPublication')->willReturn(false);

		$this->assertNull(actual: $this->reader->readableTable(self::WHERE));
	}//end testUnreadablePublicationHidesTheTable()

	/**
	 * A view of the table is returned; a missing view or one of another table is not.
	 *
	 * @return void
	 */
	public function testViewOfOnlyReturnsAViewThatShowsTheTable(): void {
		$this->views->method('findView')->willReturnMap(
			[
				['v-1', ['id' => 'v-1', 'table' => 'tab-1']],
				['v-2', ['id' => 'v-2', 'table' => 'tab-9']],
				['v-3', null],
			]
		);

		$this->assertSame(expected: ['id' => 'v-1', 'table' => 'tab-1'], actual: $this->reader->viewOf('v-1', 'tab-1'));
		$this->assertNull(actual: $this->reader->viewOf('v-2', 'tab-1'));
		$this->assertNull(actual: $this->reader->viewOf('v-3', 'tab-1'));
	}//end testViewOfOnlyReturnsAViewThatShowsTheTable()

	/**
	 * The data of a view is passed through from the view service.
	 *
	 * @return void
	 */
	public function testDataOfReturnsTheViewData(): void {
		$view  = ['id' => 'v-1'];
		$table = ['id' => 'tab-1'];
		$this->views->method('data')->with(view: $view, table: $table)->willReturn(['rows' => [1, 2]]);
		$this->logger->expects($this->never())->method('error');

		$this->assertSame(expected: ['rows' => [1, 2]], actual: $this->reader->dataOf($view, $table));
	}//end testDataOfReturnsTheViewData()

	/**
	 * A view whose data cannot be read gives null and is logged with its id.
	 *
	 * @return void
	 */
	public function testDataOfLogsAndReturnsNullWhenTheReadFails(): void {
		$this->views->method('data')->willThrowException(new RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains(string: 'could not be read'),
			['view' => 'v-1', 'error' => 'boom']
		);

		$this->assertNull(actual: $this->reader->dataOf(['id' => 'v-1'], ['id' => 'tab-1']));
	}//end testDataOfLogsAndReturnsNullWhenTheReadFails()
}//end class
