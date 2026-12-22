<?php

/**
 * The import of a CSV file into a published table's row schema.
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
use OCA\OpenCatalogi\Contract\TableFile;
use OCA\OpenCatalogi\Contract\TableImportQueueInterface;
use OCA\OpenRegister\Service\Import\ImportCommit;
use OCP\IUser;
use Psr\Container\ContainerInterface;

/**
 * Builds a table's row schema from the file's header and imports the rows
 * through OpenRegister's import preview and commit, never by code here.
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
 */
final class TableImport {

	/**
	 * The slug of the register that holds every table's rows.
	 *
	 * @var string
	 */
	public const ROWS_REGISTER = 'open-data-tables';

	/**
	 * A file with more rows than this is imported by a queued job, not in the request.
	 *
	 * @var integer
	 */
	public const LARGE_FILE_ROWS = 5000;

	/**
	 * A table whose rows are being imported.
	 *
	 * @var string
	 */
	public const STATUS_IMPORTING = 'importing';

	/**
	 * A table whose rows are all imported.
	 *
	 * @var string
	 */
	public const STATUS_READY = 'ready';

	/**
	 * A table whose import was refused; no row was written.
	 *
	 * @var string
	 */
	public const STATUS_FAILED = 'failed';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's schema, register and import services.
	 * @param PublishedTableRecords $records The table records, written as the system.
	 * @param TableImportQueueInterface|null $queue Queues the import of a large file; null imports every file in the request.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly PublishedTableRecords $records,
		private readonly ?TableImportQueueInterface $queue = null,
	) {
	}//end __construct()

	/**
	 * Create the table of a CSV file: its row schema, then its rows, in the request or queued.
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
	public function create(array $publication, TableFile $file, ?IUser $user = null): array {
		$rows = $this->rowsOf(file: $file);
		$sample = array_slice($rows, 0, ColumnTypes::SAMPLE_SIZE);
		$register = $this->service(class: 'OCA\OpenRegister\Db\RegisterMapper')->find(self::ROWS_REGISTER);
		$schema = $this->createRowSchema(register: $register, publication: $publication, file: $file, sample: $sample);

		$table = self::tableRecord(publication: $publication, file: $file, schemaId: (string)$schema->getId());

		if ($this->queue !== null && count($rows) > self::LARGE_FILE_ROWS) {
			return $this->queued(table: $table, importedBy: (string)$user?->getUID());
		}

		return $this->lifecycle(table: $table, run: new TableImportRun(file: $file, user: $user, schema: $schema));
	}//end create()

	/**
	 * The new table's record, before any row is imported.
	 *
	 * @param array<string, mixed> $publication The publication the table belongs to.
	 * @param TableFile            $file        The CSV.
	 * @param string               $schemaId    The row schema's id.
	 *
	 * @return array<string, mixed> The table record.
	 */
	private static function tableRecord(array $publication, TableFile $file, string $schemaId): array {
		return [
			'publication' => (string)($publication['id'] ?? ''),
			'file' => $file->id,
			'title' => $file->name,
			'schema' => $schemaId,
			'rowCount' => 0,
		];
	}//end tableRecord()

	/**
	 * Import a stored table's file again, from importing to ready or failed.
	 *
	 * @param array<string, mixed> $table The stored table record.
	 * @param TableFile $file The CSV on disk and its identity.
	 * @param string|null $importedBy Who started it.
	 *
	 * @return array<string, mixed> The stored table record.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/specs/open-data-tables/spec.md
	 */
	public function again(array $table, TableFile $file, ?string $importedBy): array {
		return $this->lifecycle(table: $table, run: new TableImportRun(file: $file, importedBy: $importedBy));
	}//end again()

	/**
	 * Store a table importing and hand its import to the queue (REQ-DFA-002).
	 *
	 * @param array<string, mixed> $table      The table record.
	 * @param string               $importedBy Who started it.
	 *
	 * @return array<string, mixed> The stored table record, `importing`.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.3
	 */
	private function queued(array $table, string $importedBy): array {
		$table['status'] = self::STATUS_IMPORTING;
		$table['importedBy'] = $importedBy;
		$stored = (array)$this->records->plain(value: $this->records->tables()->save(object: $table));
		$this->queue?->queue(tableId: (string)($stored['id'] ?? ''), importedBy: $importedBy);

		return $stored;
	}//end queued()

	/**
	 * The rows of a CSV file; the first ones give the row schema's column types.
	 *
	 * @param TableFile $file The CSV on disk and its identity.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 *
	 * @throws InvalidArgumentException When the file has no rows.
	 */
	private function rowsOf(TableFile $file): array {
		$rows = array_map(
			static fn (array $row): array => (array)($row['data'] ?? []),
			$this->service(class: 'OCA\OpenRegister\Service\Import\SourceRowReader')->read($file->path, 'csv')
		);
		if ($rows === []) {
			throw new InvalidArgumentException('The file "'.$file->name.'" holds no rows.');
		}

		return $rows;
	}//end rowsOf()

	/**
	 * Store the table importing, import, and store it ready or failed.
	 *
	 * The table is stored as `importing` first, with the user who started it in
	 * `importedBy`, and then updated to `ready` or `failed`: the failed-import
	 * notification fires on an update to `failed`, so a table is never created
	 * as `failed`. An exception during the import ends the table `failed` with
	 * its message instead of leaving it `importing`. A failed import records
	 * when it failed in `failedAt`, which the Tables section shows next to the
	 * error (REQ-DFA-004).
	 *
	 * @param array<string, mixed> $table The table record.
	 * @param TableImportRun       $run   The CSV, the editor, who started it when not the editor, and
	 *                                    the row schema when just created (else looked up from the table).
	 *
	 * @return array<string, mixed> The stored table record.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/specs/open-data-tables/spec.md#requirement-the-publication-page-shows-a-failed-table-req-dfa-004
	 */
	private function lifecycle(array $table, TableImportRun $run): array {
		$table['status'] = self::STATUS_IMPORTING;
		$table['importedBy'] = ($run->importedBy ?? ($run->user?->getUID() ?? (string)($table['importedBy'] ?? '')));
		unset($table['lastError'], $table['failedAt']);
		$stored = (array)$this->records->plain(value: $this->records->tables()->save(object: $table));

		try {
			$outcome = $this->import(table: $table, run: $run);
		} catch (\Throwable $e) {
			$outcome = ['status' => self::STATUS_FAILED, 'lastError' => $this->messages()->errorText(message: $e->getMessage())];
		}

		if ($outcome['status'] === self::STATUS_FAILED) {
			$outcome['failedAt'] = gmdate('c');
		}

		return (array)$this->records->plain(value: $this->records->tables()->save(object: array_merge($stored, $outcome)));
	}//end lifecycle()

	/**
	 * Create the schema that holds one table's rows and attach it to the rows register.
	 *
	 * @param mixed $register The rows register.
	 * @param array<string, mixed> $publication The publication.
	 * @param TableFile $file The CSV.
	 * @param array<int, array<string, mixed>> $sample The first rows.
	 *
	 * @return mixed The created schema.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ColumnTypes::properties() is a pure inference over the sample rows.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	private function createRowSchema(mixed $register, array $publication, TableFile $file, array $sample): mixed {
		$publicationSlug = (string)($publication['slug'] ?? $publication['id'] ?? 'publication');
		$schema = $this->service(class: 'OCA\OpenRegister\Db\SchemaMapper')->createFromArray(
			[
				'title' => $file->name,
				'slug' => 'table-'.$publicationSlug.'-'.$file->id,
				'description' => 'The rows of '.$file->name.'.',
				'properties' => ColumnTypes::properties(header: array_keys($sample[0]), rows: $sample),
				// Rows are served by the public rows endpoint, which checks that the
				// publication is readable first; direct reads stay with signed-in users.
				'authorization' => ['read' => ['authenticated'], 'create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			]
		);

		$register->setSchemas(array_values(array_unique(array_merge((array)$register->getSchemas(), [$schema->getId()]))));
		$this->service(class: 'OCA\OpenRegister\Db\RegisterMapper')->update($register);

		return $schema;
	}//end createRowSchema()

	/**
	 * Preview the import of the whole file and commit it when no row is refused.
	 *
	 * @param array<string, mixed> $table The table record; its schema is read when the run has none.
	 * @param TableImportRun       $run   The CSV, the editor and the row schema when just created.
	 *
	 * @return array<string, mixed> The status fields of the table record.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	private function import(array $table, TableImportRun $run): array {
		[$importer, $preview] = $this->previewed(table: $table, run: $run);
		$user = $run->user;

		$refusal = $this->messages()->firstFailure(preview: $preview);
		if ($refusal !== null) {
			return ['status' => self::STATUS_FAILED, 'lastError' => $refusal];
		}

		$committed = $importer->commit($preview, new ImportCommit(sourceHash: $preview->getSourceHash(), currentUser: $user));
		$failure = $this->messages()->firstFailure(preview: $committed);
		if ($failure !== null) {
			return ['status' => self::STATUS_FAILED, 'lastError' => $failure];
		}

		return ['status' => self::STATUS_READY, 'rowCount' => (int)$committed->getApplied(), 'importedAt' => gmdate('c')];
	}//end import()

	/**
	 * OpenRegister's importer and its preview of the whole CSV into the table's row schema.
	 *
	 * @param array<string, mixed> $table The table record; its schema is read when the run has none.
	 * @param TableImportRun       $run   The CSV, the editor and the row schema when just created.
	 *
	 * @return array{0: mixed, 1: mixed} The importer and the preview.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	private function previewed(array $table, TableImportRun $run): array {
		$register = $this->service(class: 'OCA\OpenRegister\Db\RegisterMapper')->find(self::ROWS_REGISTER);
		$schema = ($run->schema ?? $this->service(class: 'OCA\OpenRegister\Db\SchemaMapper')->find((string)$table['schema']));
		$importer = $this->service(class: 'OCA\OpenRegister\Service\Import\ImportPreviewServiceInterface');
		$target = ['register' => $register->getId(), 'schema' => $schema->getId()];
		$file = ['filePath' => $run->file->path, 'sourceName' => $run->file->name];
		$preview = $importer->preview($target + $file + ['format' => 'csv'], $run->user);

		return [$importer, $preview];
	}//end previewed()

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
	 * The wording of a failed import.
	 *
	 * @return TableImportMessages The helper.
	 */
	private function messages(): TableImportMessages {
		return new TableImportMessages();
	}//end messages()
}//end class
