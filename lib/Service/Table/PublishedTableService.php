<?php

/**
 * Published tables: a CSV attachment's rows as OpenRegister objects, and their dictionary.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Table
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Table;

use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Contract\PublishedTableServiceInterface;
use OCA\OpenCatalogi\Contract\TableFile;
use OCA\OpenCatalogi\Contract\TableImportQueueInterface;
use OCP\IURLGenerator;
use OCP\IUser;
use Psr\Container\ContainerInterface;

/**
 * Turns a CSV attachment into a table through OpenRegister's own import, and
 * answers a table's rows and its data dictionary.
 *
 * The rows are imported by OpenRegister's import preview and commit, never by
 * code here: this class only builds the schema from the header and decides
 * whether the preview may be committed.
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
 */
class PublishedTableService implements PublishedTableServiceInterface {

	/**
	 * {@see TableImport::ROWS_REGISTER}, for the callers of this service.
	 */
	public const ROWS_REGISTER = TableImport::ROWS_REGISTER;

	/**
	 * {@see TableImport::LARGE_FILE_ROWS}, for the callers of this service.
	 */
	public const LARGE_FILE_ROWS = TableImport::LARGE_FILE_ROWS;

	/**
	 * {@see TableImport::STATUS_IMPORTING}, for the callers of this service.
	 */
	public const STATUS_IMPORTING = TableImport::STATUS_IMPORTING;

	/**
	 * {@see TableImport::STATUS_READY}, for the callers of this service.
	 */
	public const STATUS_READY = TableImport::STATUS_READY;

	/**
	 * {@see TableImport::STATUS_FAILED}, for the callers of this service.
	 */
	public const STATUS_FAILED = TableImport::STATUS_FAILED;

	/**
	 * The largest page of rows one request answers.
	 *
	 * @var integer
	 */
	public const MAX_LIMIT = 1000;

	/**
	 * The longest column title or description an editor can store.
	 */
	public const MAX_TEXT = 2000;

	/**
	 * Query parameters that are not a filter on a column.
	 *
	 * @var array<int, string>
	 */
	private const CONTROL_PARAMETERS = ['_search', '_order', '_limit', '_page', 'catalogSlug', 'publicationId', 'tableId', '_route'];

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookupInterface $registers The OpenRegister ObjectService and register configuration.
	 * @param ContainerInterface $container Resolves OpenRegister's schema, register and import services.
	 * @param IURLGenerator|null $urls The URL generator for the rows and dictionary URLs; null leaves them empty.
	 * @param TableImportQueueInterface|null $queue Queues the import of a large file; null imports every file in the request.
	 */
	public function __construct(
		private readonly OpenRegisterLookupInterface $registers,
		private readonly ContainerInterface $container,
		private readonly ?IURLGenerator $urls = null,
		private readonly ?TableImportQueueInterface $queue = null,
	) {
	}//end __construct()

	/**
	 * Publish a CSV attachment of a publication as a table.
	 *
	 * Builds the schema from the header and the first rows, previews the import
	 * of the whole file into it, and commits only when the preview refuses no row.
	 * The table record says `ready` with its row count, or `failed` with the
	 * first refused row.
	 *
	 * @param array<string, mixed> $publication The publication the file belongs to.
	 * @param TableFile $file The CSV on disk and its identity.
	 * @param IUser|null $user The editor.
	 *
	 * @return array<string, mixed> The stored table record.
	 *
	 * @throws InvalidArgumentException When the file has no rows.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
	 */
	public function createFromFile(array $publication, TableFile $file, ?IUser $user = null): array {
		return $this->importer()->create(publication: $publication, file: $file, user: $user);
	}//end createFromFile()

	/**
	 * Import a stored table again from its publication's attachment.
	 *
	 * Used by the queued import of a large file, a retry and a replaced file.
	 * The table goes through importing to ready or failed like a first import.
	 *
	 * @param array<string, mixed> $table      The stored table record.
	 * @param string|null          $importedBy Who started it.
	 *
	 * @return array<string, mixed> The stored table record.
	 *
	 * @throws InvalidArgumentException When the publication or its attachment is gone.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
	 */
	public function reimport(array $table, ?string $importedBy = null): array {
		$publication = $this->getRecords()->publicationOf(table: $table);
		$file = $this->attachmentFile(publication: $publication, fileId: (string)($table['file'] ?? ''));

		return $this->importer()->again(table: $table, file: $file, importedBy: $importedBy);
	}//end reimport()

	/**
	 * Find a table record.
	 *
	 * @param string $tableId The table id.
	 *
	 * @return array<string, mixed>|null The record, or null when there is none.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	public function findTable(string $tableId): ?array {
		return $this->getRecords()->table(tableId: $tableId);
	}//end findTable()

	/**
	 * Whether the caller may read a publication: OpenRegister finds it with RBAC on.
	 *
	 * @param string $publicationId The publication id.
	 *
	 * @return boolean True when the caller can read it.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	public function canReadPublication(string $publicationId): bool {
		return $this->getRecords()->canRead(publicationId: $publicationId);
	}//end canReadPublication()

	/**
	 * The data dictionary of a table: each column's name, title, description and type.
	 *
	 * @param array<string, mixed> $table The table record.
	 *
	 * @return array<int, array<string, string>> The columns, in schema order.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	public function dictionary(array $table): array {
		$columns = [];
		foreach ($this->columns(table: $table) as $name => $property) {
			$columns[] = [
				'name' => (string)$name,
				'title' => (string)($property['title'] ?? $name),
				'description' => (string)($property['description'] ?? ''),
				'type' => (string)($property['format'] ?? $property['type'] ?? 'string'),
			];
		}

		return $columns;
	}//end dictionary()

	/**
	 * The query parameters that filter on a column the table does not declare.
	 *
	 * @param array<string, mixed> $query The request's query parameters.
	 * @param array<string, mixed> $table The table record.
	 *
	 * @return array<int, string> The unknown column names.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	public function undeclaredFilters(array $query, array $table): array {
		$declared = array_keys($this->columns(table: $table));
		$filters = array_diff(array_map('strval', array_keys($query)), self::CONTROL_PARAMETERS);

		return array_values(array_diff($filters, $declared));
	}//end undeclaredFilters()

	/**
	 * One page of a table's rows.
	 *
	 * The caller has already checked that the publication is readable, so the
	 * rows are read as the system. Only filters on declared columns, `_search`,
	 * `_order`, `_limit` (at most {@see MAX_LIMIT}) and `_page` pass through.
	 *
	 * @param array<string, mixed> $table The table record.
	 * @param array<string, mixed> $query The request's query parameters.
	 *
	 * @return array<string, mixed> The rows with `total`, `page` and `pages`.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	public function rows(array $table, array $query): array {
		$declared = array_keys($this->columns(table: $table));
		$search = array_intersect_key($query, array_flip(array_merge($declared, ['_search', '_order', '_page'])));
		$search['_limit'] = max(1, min(self::MAX_LIMIT, (int)($query['_limit'] ?? 20)));
		$search['@self'] = ['register' => $this->rowsRegisterId(), 'schema' => (string)$table['schema']];

		$found = $this->registers->objectService()->searchObjectsPaginated(query: $search, _rbac: false, _multitenancy: false);
		$results = array_map(
			fn (mixed $row): mixed => $this->getRecords()->plain(value: $row),
			(array)($found['results'] ?? [])
		);

		return [
			'results' => $results,
			'total' => (int)($found['total'] ?? count($results)),
			'page' => (int)($found['page'] ?? ($query['_page'] ?? 1)),
			'pages' => (int)($found['pages'] ?? 1),
		];
	}//end rows()

	/**
	 * Run a read over a table's rows the way rows() reads them: without the
	 * caller's read rule and organisation, in OpenRegister's system context.
	 *
	 * An anonymous reader of a public table otherwise gets an empty chart:
	 * OpenRegister's ad-hoc aggregation skips the read rule for an internal
	 * caller but still narrows to the caller's organisation, and an anonymous
	 * caller has none. rows() reads the same rows with `_multitenancy: false`.
	 *
	 * @param callable $read The read.
	 *
	 * @return mixed What the read returns.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-anyone-reads-a-view-s-data-while-the-publication-is-public-req-dsv-002
	 */
	public function overAllRows(callable $read): mixed {
		$objects = $this->registers->objectService();
		if (is_object($objects) === false || method_exists($objects, 'runAsSystem') === false) {
			return $read();
		}

		return $objects->runAsSystem($read);
	}//end overAllRows()

	/**
	 * Publish a CSV attachment of a publication as a table (REQ-ODT-001).
	 *
	 * The caller has checked that the user may update the publication. The file
	 * is read from the publication's own attachments, copied to a temporary file
	 * OpenRegister's reader can open, and imported through createFromFile().
	 *
	 * @param object     $publication The publication as OpenRegister returned it.
	 * @param string     $fileId      The attachment's file id.
	 * @param IUser|null $user        The editor.
	 *
	 * @return array<string, mixed> The stored table record.
	 *
	 * @throws InvalidArgumentException When the publication has no such attachment, or it is not a CSV.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	public function publishAttachment(object $publication, string $fileId, ?IUser $user = null): array {
		$file = $this->attachmentFile(publication: $publication, fileId: $fileId);
		$record = $this->getRecords()->plain(value: $publication);

		if (is_array($record) === false) {
			$record = ['id' => (string)$publication->getUuid()];
		}

		return $this->createFromFile(
			publication: $record,
			file: $file,
			user: $user
		);
	}//end publishAttachment()

	/**
	 * A CSV attachment of the publication, copied to a temporary file OpenRegister's reader can open.
	 *
	 * @param object $publication The publication as OpenRegister returned it.
	 * @param string $fileId      The attachment's file id.
	 *
	 * @return TableFile The copy on disk and the attachment's identity.
	 *
	 * @throws InvalidArgumentException When the publication has no such attachment, or it is not a CSV.
	 */
	private function attachmentFile(object $publication, string $fileId): TableFile {
		$file = $this->service(class: 'OCA\OpenRegister\Service\FileService')->getFile(object: $publication, file: (int)$fileId);
		if ($file === null) {
			throw new InvalidArgumentException('The publication has no attachment '.$fileId.'.');
		}

		$name = (string)$file->getName();
		if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') {
			throw new InvalidArgumentException('Only a CSV attachment can be published as a table; "'.$name.'" is not one.');
		}

		$path = (string)$this->service(class: 'OCP\ITempManager')->getTemporaryFile('.csv');
		file_put_contents($path, (string)$file->getContent());

		return new TableFile(path: $path, id: (string)$file->getId(), name: $name);
	}//end attachmentFile()

	/**
	 * The declared columns of a table's schema.
	 *
	 * @param array<string, mixed> $table The table record.
	 *
	 * @return array<string, array<string, mixed>> The properties, keyed by column name.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	private function columns(array $table): array {
		$schema = $this->service(class: 'OCA\OpenRegister\Db\SchemaMapper')->find((string)($table['schema'] ?? ''));

		return array_filter((array)$schema->getProperties(), 'is_array');
	}//end columns()

	/**
	 * The id of the rows register.
	 *
	 * @return string The id.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-anyone-queries-the-rows-of-a-public-table-req-odt-002
	 */
	private function rowsRegisterId(): string {
		return (string)$this->service(class: 'OCA\OpenRegister\Db\RegisterMapper')->find(self::ROWS_REGISTER)->getId();
	}//end rowsRegisterId()

	/**
	 * An OpenRegister service from the container.
	 *
	 * @param string $class The service class.
	 *
	 * @return mixed The service.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
	 */
	private function service(string $class): mixed {
		return $this->container->get($class);
	}//end service()

	/**
	 * The table records, read and written as the system.
	 *
	 * @return PublishedTableRecords The table records.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	public function getRecords(): PublishedTableRecords {
		return new PublishedTableRecords(registers: $this->registers);
	}//end getRecords()

	/**
	 * The import of a CSV file into a table's row schema.
	 *
	 * @return TableImport The import.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	private function importer(): TableImport {
		return new TableImport(container: $this->container, records: $this->getRecords(), queue: $this->queue);
	}//end importer()

	/**
	 * A publication's tables, listed for its editors and the public.
	 *
	 * @return PublishedTableListing The listing.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	public function getListing(): PublishedTableListing {
		return new PublishedTableListing(
			records: $this->getRecords(),
			dictionary: $this->dictionary(...),
			schemaMapper: fn () => $this->service(class: 'OCA\OpenRegister\Db\SchemaMapper'),
			urls: $this->urls
		);
	}//end getListing()
}//end class
