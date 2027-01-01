<?php

/**
 * PublishedTableRecordsTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Table
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service\Table;

use InvalidArgumentException;
use JsonSerializable;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\Table\PublishedTableRecords;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Reading a published table's records: system reads that skip access control, the
 * quiet answers for a table that is gone, and the one read that keeps access control on.
 */
#[CoversClass(PublishedTableRecords::class)]
final class PublishedTableRecordsTest extends TestCase {

	/**
	 * A store double that records its finds and answers, or throws, as given.
	 *
	 * @param mixed $answer What a find returns, or a throwable it throws.
	 *
	 * @return object
	 */
	private function store(mixed $answer): object {
		return new class($answer) {

			/**
			 * The finds made: the id and the options of each.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $finds = [];

			/**
			 * Build the store.
			 *
			 * @param mixed $answer What a find returns, or a throwable it throws.
			 */
			public function __construct(private readonly mixed $answer) {
			}

			/**
			 * Find an object, recording the call.
			 *
			 * @param mixed $id           The object id.
			 * @param mixed $options      The find options, if any.
			 * @param bool  $_rbac        Whether access control applies.
			 * @param bool  $_multitenancy Whether the tenant applies.
			 *
			 * @return mixed
			 */
			public function find(mixed $id, mixed $options=null, bool $_rbac=true, bool $_multitenancy=true): mixed {
				$this->finds[] = ['id' => $id, 'options' => $options, 'rbac' => $_rbac, 'tenancy' => $_multitenancy];
				if ($this->answer instanceof \Throwable) {
					throw $this->answer;
				}

				return $this->answer;
			}
		};
	}//end store()

	/**
	 * The records over a lookup that resolves register keys to a fixed pair and hands out this store.
	 *
	 * @param object $store The store double.
	 *
	 * @return PublishedTableRecords
	 */
	private function records(object $store): PublishedTableRecords {
		$registers = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$registers->method('objectService')->willReturn($store);
		$registers->method('registerConfiguration')->willReturnCallback(
			callback: static fn (string $registerKey, string $schemaKey): array => ['register' => 'reg-'.$schemaKey, 'schema' => 'sch-'.$schemaKey]
		);

		return new PublishedTableRecords(registers: $registers);
	}//end records()

	/**
	 * A system read looks the object up in the register of its schema with access control and tenancy off.
	 *
	 * @return void
	 */
	public function testFindAsSystemSkipsAccessControl(): void {
		$store = $this->store(answer: ['id' => 't1']);

		$found = $this->records(store: $store)->findAsSystem(id: 't1', schemaKey: 'published_table_schema');

		$this->assertSame(expected: ['id' => 't1'], actual: $found);
		$this->assertCount(expectedCount: 1, haystack: $store->finds);
		$this->assertSame(expected: 't1', actual: $store->finds[0]['id']);
		$this->assertFalse(condition: $store->finds[0]['rbac']);
		$this->assertFalse(condition: $store->finds[0]['tenancy']);
		$this->assertSame(expected: 'reg-published_table_schema', actual: $store->finds[0]['options']->register);
		$this->assertSame(expected: 'sch-published_table_schema', actual: $store->finds[0]['options']->schema);
	}//end testFindAsSystemSkipsAccessControl()

	/**
	 * A table comes back as a plain array, and a serialisable record is turned into one.
	 *
	 * @return void
	 */
	public function testTableReturnsAPlainArray(): void {
		$record = new class implements JsonSerializable {

			/**
			 * The record as a plain array.
			 *
			 * @return array<string, string>
			 */
			public function jsonSerialize(): array {
				return ['id' => 't1', 'title' => 'Playgrounds'];
			}
		};

		$this->assertSame(
			expected: ['id' => 't1', 'title' => 'Playgrounds'],
			actual: $this->records(store: $this->store(answer: $record))->table(tableId: 't1')
		);
	}//end testTableReturnsAPlainArray()

	/**
	 * A table that is missing, not an object or unreadable is null, never an exception.
	 *
	 * @return void
	 */
	public function testAMissingOrUnreadableTableIsNull(): void {
		$this->assertNull(actual: $this->records(store: $this->store(answer: null))->table(tableId: 't1'));
		$this->assertNull(actual: $this->records(store: $this->store(answer: 'text'))->table(tableId: 't1'));
		$this->assertNull(actual: $this->records(store: $this->store(answer: new RuntimeException('down')))->table(tableId: 't1'));
	}//end testAMissingOrUnreadableTableIsNull()

	/**
	 * The publication of a table is read from the publication schema by the id the table names.
	 *
	 * @return void
	 */
	public function testPublicationOfReadsThePublicationTheTableNames(): void {
		$store = $this->store(answer: ['id' => 'p9']);

		$publication = $this->records(store: $store)->publicationOf(table: ['publication' => 'p9']);

		$this->assertSame(expected: ['id' => 'p9'], actual: $publication);
		$this->assertSame(expected: 'p9', actual: $store->finds[0]['id']);
		$this->assertSame(expected: 'sch-publication_schema', actual: $store->finds[0]['options']->schema);
	}//end testPublicationOfReadsThePublicationTheTableNames()

	/**
	 * A publication that cannot be read is reported as gone, without the underlying error.
	 *
	 * @return void
	 */
	public function testAGonePublicationIsReported(): void {
		$records = $this->records(store: $this->store(answer: new RuntimeException('SQLSTATE secret')));

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'The publication of this table is gone.');

		$records->publicationOf(table: ['publication' => 'p9']);
	}//end testAGonePublicationIsReported()

	/**
	 * Reading a publication as the caller keeps access control on and tenancy off, and answers by whether it was found.
	 *
	 * @return void
	 */
	public function testCanReadKeepsAccessControlOn(): void {
		$found = $this->store(answer: ['id' => 'p9']);
		$none  = $this->store(answer: null);
		$denied = $this->store(answer: new RuntimeException('forbidden'));

		$this->assertTrue(condition: $this->records(store: $found)->canRead(publicationId: 'p9'));
		$this->assertTrue(condition: $found->finds[0]['rbac']);
		$this->assertFalse(condition: $found->finds[0]['tenancy']);
		$this->assertFalse(condition: $this->records(store: $none)->canRead(publicationId: 'p9'));
		$this->assertFalse(condition: $this->records(store: $denied)->canRead(publicationId: 'p9'));
	}//end testCanReadKeepsAccessControlOn()

	/**
	 * Plain turns a serialisable object into its array and leaves everything else as it is.
	 *
	 * @return void
	 */
	public function testPlainOnlyUnwrapsSerialisableObjects(): void {
		$records = $this->records(store: $this->store(answer: null));
		$object  = new \stdClass();

		$this->assertSame(expected: ['a' => 1], actual: $records->plain(value: ['a' => 1]));
		$this->assertSame(expected: 'x', actual: $records->plain(value: 'x'));
		$this->assertNull(actual: $records->plain(value: null));
		$this->assertSame(expected: $object, actual: $records->plain(value: $object));
	}//end testPlainOnlyUnwrapsSerialisableObjects()
}//end class
