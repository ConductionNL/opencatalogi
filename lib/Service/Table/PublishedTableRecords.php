<?php

/**
 * OpenCatalogi published table records.
 *
 * The table records of published CSV attachments, read and written as the
 * system in the configured publication register.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Table
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Table;

use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\SchemaObjects;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;

/**
 * Reads and stores the table records.
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
 */
final class PublishedTableRecords {

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface $registers The configured register pairs and OpenRegister's ObjectService.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $registers,
	) {
	}//end __construct()

	/**
	 * The table records, read and written as the system.
	 *
	 * @return \OCA\OpenCatalogi\Service\SchemaObjects The bound objects.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	public function tables(): \OCA\OpenCatalogi\Service\SchemaObjects {
		$config = $this->registers->registerConfiguration(registerKey: 'publication_register', schemaKey: 'published_table_schema');

		return new SchemaObjects(
			objects: $this->registers->objectService(),
			target: [$config['register'], $config['schema']]
		);
	}//end tables()

	/**
	 * The table records matching filters, read as the system.
	 *
	 * @param array<string, mixed> $filters The filters on the table schema.
	 *
	 * @return array<int, array<string, mixed>> The records.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
	 */
	public function findTables(array $filters): array {
		$found = (array)$this->plain(value: $this->tables()->search(filters: $filters));

		$records = array_map(fn (mixed $record): mixed => $this->plain(value: $record), (array)($found['results'] ?? []));

		return array_values(array_filter($records, 'is_array'));
	}//end findTables()

	/**
	 * Store a table record as the system.
	 *
	 * @param array<string, mixed> $table The record.
	 *
	 * @return array<string, mixed> The stored record.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
	 */
	public function storeTable(array $table): array {
		return (array)$this->plain(value: $this->tables()->save(object: $table));
	}//end storeTable()

	/**
	 * One object of the publication register, found as the system.
	 *
	 * @param string $id        The object id.
	 * @param string $schemaKey The configuration key of its schema.
	 *
	 * @return mixed The object as OpenRegister returns it.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
	 */
	public function findAsSystem(string $id, string $schemaKey): mixed {
		$pair = $this->registers->registerConfiguration(registerKey: 'publication_register', schemaKey: $schemaKey);
		$where = new ObjectFindOptions(register: $pair['register'], schema: $pair['schema']);

		return $this->registers->objectService()->find(id: $id, options: $where, _rbac: false, _multitenancy: false);
	}//end findAsSystem()

	/**
	 * A table record, read as the system, or null when there is none.
	 *
	 * @param string $tableId The table id.
	 *
	 * @return array<string, mixed>|null The record.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	public function table(string $tableId): ?array {
		try {
			$table = $this->plain(value: $this->findAsSystem(id: $tableId, schemaKey: 'published_table_schema'));
		} catch (\Throwable $e) {
			return null;
		}

		if (is_array($table) === false) {
			return null;
		}

		return $table;
	}//end table()

	/**
	 * The publication a table belongs to, read as the system.
	 *
	 * @param array<string, mixed> $table The stored table record.
	 *
	 * @return mixed The publication as OpenRegister returns it.
	 *
	 * @throws InvalidArgumentException When the publication is gone.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
	 */
	public function publicationOf(array $table): mixed {
		try {
			return $this->findAsSystem(id: (string)($table['publication'] ?? ''), schemaKey: 'publication_schema');
		} catch (\Throwable $e) {
			throw new InvalidArgumentException('The publication of this table is gone.');
		}
	}//end publicationOf()

	/**
	 * Whether the caller may read a publication: OpenRegister finds it with RBAC on.
	 *
	 * @param string $publicationId The publication id.
	 *
	 * @return boolean True when the caller can read it.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	public function canRead(string $publicationId): bool {
		try {
			return $this->registers->objectService()->find(id: $publicationId, _rbac: true, _multitenancy: false) !== null;
		} catch (\Throwable $e) {
			return false;
		}
	}//end canRead()

	/**
	 * An OpenRegister entity as its array, anything else as it is.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed The plain value.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	public function plain(mixed $value): mixed {
		if (is_object($value) === true && method_exists($value, 'jsonSerialize') === true) {
			return $value->jsonSerialize();
		}

		return $value;
	}//end plain()
}//end class
