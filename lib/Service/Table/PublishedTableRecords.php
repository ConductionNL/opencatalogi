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

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\SchemaObjects;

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
