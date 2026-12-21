<?php

/**
 * ValueListChoiceStore test: the stored choices of one list, keyed by entry URI.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\ValueList
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/tasks.md#task-1.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\ValueList;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * OpenRegister's object service is a recording double.
 *
 * @covers \OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore
 */
class ValueListChoiceStoreTest extends TestCase {

	/**
	 * The queries sent to OpenRegister.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $queries = [];

	/**
	 * The saves sent to OpenRegister.
	 *
	 * @var list<array{object: array<string, mixed>, options: mixed}>
	 */
	private array $saves = [];

	/**
	 * The store over a configured register and an object service answering the rows.
	 *
	 * @param list<mixed> $rows      The stored rows.
	 * @param bool        $installed Whether OpenRegister is installed.
	 * @param string      $schema    The configured schema id.
	 *
	 * @return ValueListChoiceStore
	 */
	private function store(array $rows, bool $installed = true, string $schema = '41'): ValueListChoiceStore {
		$test = $this;
		$objects = new class($rows, $test) {
			/**
			 * @param list<mixed>            $rows The rows.
			 * @param ValueListChoiceStoreTest $test The test, which records the queries.
			 */
			public function __construct(private array $rows, private ValueListChoiceStoreTest $test) {
			}

			/**
			 * @param array<string, mixed> $query The query.
			 * @param bool $_rbac Whether RBAC applies.
			 * @param bool $_multitenancy Whether multitenancy applies.
			 * @return array<string, mixed>
			 */
			public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
				// The choices are installation-wide configuration: read as the system.
				if ($_rbac === true || $_multitenancy === true) {
					throw new \LogicException('the stored choices are read without RBAC and multitenancy');
				}

				$this->test->record(query: $query);
				return ['results' => $this->rows];
			}

			/**
			 * @param array<string, mixed> $object The object.
			 * @param mixed $options The save options.
			 * @param bool $_rbac Whether RBAC applies.
			 * @param bool $_multitenancy Whether multitenancy applies.
			 * @return array<string, mixed>
			 */
			public function saveObject(array $object, mixed $options = null, bool $_rbac = true, bool $_multitenancy = true): array {
				$this->test->recordSave(object: $object, options: $options);
				return $object;
			}
		};

		$openRegister = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$openRegister->method('isInstalled')->willReturn($installed);
		$openRegister->method('objectService')->willReturn($objects);
		$openRegister->method('registerConfiguration')->willReturnCallback(
			static function (string $registerKey, string $schemaKey) use ($schema): array {
				if ($registerKey !== 'publication_register' || $schemaKey !== ValueListChoiceStore::SCHEMA_KEY || $schema === '') {
					throw new RuntimeException('not configured');
				}

				return ['register' => '7', 'schema' => $schema];
			}
		);

		return new ValueListChoiceStore(openRegister: $openRegister);
	}//end store()

	/**
	 * Record one query.
	 *
	 * @param array<string, mixed> $query The query.
	 *
	 * @return void
	 */
	public function record(array $query): void {
		$this->queries[] = $query;
	}//end record()

	/**
	 * Record one save.
	 *
	 * @param array<string, mixed> $object  The object.
	 * @param mixed                $options The save options.
	 *
	 * @return void
	 */
	public function recordSave(array $object, mixed $options): void {
		$this->saves[] = ['object' => $object, 'options' => $options];
	}//end recordSave()

	/**
	 * A new choice is created in the configured register and schema.
	 *
	 * @return void
	 */
	public function testANewChoiceIsCreated(): void {
		$this->store(rows: [])->save(choice: ['explanation' => 'Uitleg', 'scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/c1']);

		$this->assertCount(expectedCount: 1, haystack: $this->saves);
		$this->assertSame(
			expected: ['explanation' => 'Uitleg', 'scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/c1'],
			actual: $this->saves[0]['object']
		);
		$this->assertInstanceOf(expected: ObjectSaveOptions::class, actual: $this->saves[0]['options']);
		$this->assertNull(actual: $this->saves[0]['options']->uuid);
		$this->assertSame(expected: '41', actual: $this->saves[0]['options']->target->schema);
	}//end testANewChoiceIsCreated()

	/**
	 * Saving onto an existing choice updates it and keeps the fields not changed.
	 *
	 * @return void
	 */
	public function testAnExistingChoiceKeepsWhatIsNotChanged(): void {
		$this->store(rows: [
			[
				'id' => 'choice-9',
				'uuid' => 'choice-9-uuid',
				'@self' => ['id' => 'choice-9'],
				'scheme' => 'informatiecategorieen',
				'entry' => 'https://example.org/c1',
				'order' => 3,
				'localLabel' => 'Eigen',
				'explanation' => 'Oud',
			],
		])->save(choice: ['explanation' => 'Nieuw', 'scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/c1']);

		$this->assertSame(expected: 'choice-9', actual: $this->saves[0]['options']->uuid);
		$this->assertSame(expected: 3, actual: $this->saves[0]['object']['order']);
		$this->assertSame(expected: 'Eigen', actual: $this->saves[0]['object']['localLabel']);
		$this->assertSame(expected: 'Nieuw', actual: $this->saves[0]['object']['explanation']);
		$this->assertArrayNotHasKey(key: 'id', array: $this->saves[0]['object']);
		$this->assertArrayNotHasKey(key: 'uuid', array: $this->saves[0]['object']);
		$this->assertArrayNotHasKey(key: '@self', array: $this->saves[0]['object']);
	}//end testAnExistingChoiceKeepsWhatIsNotChanged()

	/**
	 * Saving an order writes each entry whose position changed, and only those.
	 *
	 * @return void
	 */
	public function testSavingAnOrderWritesOnlyWhatMoved(): void {
		$written = $this->store(rows: [
			['id' => 'c-a', 'scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/a', 'order' => 0],
			['id' => 'c-b', 'scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/b', 'order' => 1, 'explanation' => 'Uitleg'],
		])->saveOrder(scheme: 'informatiecategorieen', entries: ['https://example.org/b', 'https://example.org/a', 'https://example.org/c']);

		$this->assertSame(expected: 3, actual: $written);
		$this->assertSame(expected: [0, 1, 2], actual: array_map(static fn (array $save): int => $save['object']['order'], $this->saves));
		$this->assertSame(expected: 'Uitleg', actual: $this->saves[0]['object']['explanation']);
		$this->assertSame(expected: 'c-b', actual: $this->saves[0]['options']->uuid);
		$this->assertNull(actual: $this->saves[2]['options']->uuid);
	}//end testSavingAnOrderWritesOnlyWhatMoved()

	/**
	 * An order that is already stored writes nothing.
	 *
	 * @return void
	 */
	public function testAnUnchangedOrderWritesNothing(): void {
		$written = $this->store(rows: [
			['id' => 'c-a', 'scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/a', 'order' => 0],
		])->saveOrder(scheme: 'informatiecategorieen', entries: ['https://example.org/a']);

		$this->assertSame(expected: 0, actual: $written);
		$this->assertSame(expected: [], actual: $this->saves);
	}//end testAnUnchangedOrderWritesNothing()

	/**
	 * The choices of a list are keyed by entry, in a fixed shape; rows of another list are left out.
	 *
	 * @return void
	 */
	public function testTheChoicesOfAListAreKeyedByEntry(): void {
		$choices = $this->store(rows: [
			[
				'scheme' => 'informatiecategorieen',
				'entry' => 'https://example.org/c1',
				'order' => '2',
				'localLabel' => ' Eigen naam ',
				'explanation' => 'Uitleg',
				'hidden' => true,
			],
			['scheme' => 'documentsoorten', 'entry' => 'https://example.org/d1', 'order' => 1],
			['scheme' => 'informatiecategorieen', 'entry' => ''],
		])->forScheme(scheme: 'informatiecategorieen');

		$this->assertSame(
			expected: [
				'https://example.org/c1' => ['order' => 2, 'localLabel' => 'Eigen naam', 'explanation' => 'Uitleg', 'hidden' => true, 'active' => false],
			],
			actual: $choices
		);
		$this->assertSame(expected: ['register' => '7', 'schema' => '41'], actual: $this->queries[0]['@self']);
		$this->assertSame(expected: 'informatiecategorieen', actual: $this->queries[0]['scheme']);
	}//end testTheChoicesOfAListAreKeyedByEntry()

	/**
	 * Without OpenRegister the read fails loudly, so the view can say the choices are unavailable.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterTheReadFails(): void {
		$this->expectException(exception: RuntimeException::class);
		$this->store(rows: [], installed: false)->forScheme(scheme: 'informatiecategorieen');
	}//end testWithoutOpenRegisterTheReadFails()

	/**
	 * Without the schema configured the read fails loudly.
	 *
	 * @return void
	 */
	public function testWithoutTheSchemaConfiguredTheReadFails(): void {
		$this->expectException(exception: RuntimeException::class);
		$this->store(rows: [], schema: '')->forScheme(scheme: 'informatiecategorieen');
	}//end testWithoutTheSchemaConfiguredTheReadFails()

	/**
	 * A stored choice without an id is merged onto but saved without a uuid, rather than with an empty one.
	 *
	 * @return void
	 */
	public function testAStoredChoiceWithoutAnIdIsSavedWithoutAUuid(): void {
		$this->store(rows: [
			['scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/c1', 'order' => 2],
		])->save(choice: ['explanation' => 'Nieuw', 'scheme' => 'informatiecategorieen', 'entry' => 'https://example.org/c1']);

		$this->assertNull(actual: $this->saves[0]['options']->uuid);
		$this->assertSame(expected: 2, actual: $this->saves[0]['object']['order']);
		$this->assertSame(expected: 'Nieuw', actual: $this->saves[0]['object']['explanation']);
	}//end testAStoredChoiceWithoutAnIdIsSavedWithoutAUuid()
}//end class
