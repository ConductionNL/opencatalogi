<?php

/**
 * OpenCatalogi published table listing.
 *
 * The tables of a publication: for its editors with their dictionaries and the
 * column titles they write, for the public answer and DCAT with the URLs of
 * their rows and dictionary (REQ-ODT-003).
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
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Table;

use Closure;
use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\PublishedTableListingInterface;
use OCP\IURLGenerator;

/**
 * Lists a publication's tables and writes their column titles.
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
 */
class PublishedTableListing implements PublishedTableListingInterface {

	/**
	 * Constructor.
	 *
	 * @param PublishedTableRecords $records The table records.
	 * @param Closure $dictionary A ready table's dictionary, from its record.
	 * @param Closure $schemaMapper Gives OpenRegister's SchemaMapper when it is needed.
	 * @param IURLGenerator|null $urls Builds the rows and dictionary URLs; without it they are empty.
	 */
	public function __construct(
		private readonly PublishedTableRecords $records,
		private readonly Closure $dictionary,
		private readonly Closure $schemaMapper,
		private readonly ?IURLGenerator $urls = null,
	) {
	}//end __construct()

	/**
	 * Every table of a publication, whatever its status, for its editors.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return array<int, array<string, mixed>> The table records, each with its `dictionary` when it is ready.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	public function tablesFor(string $publicationId): array {
		if ($publicationId === '') {
			return [];
		}

		$found = $this->records->tables()->search(filters: ['publication' => $publicationId, '_limit' => 100]);
		$tables = [];
		foreach ((array)($this->records->plain(value: $found)['results'] ?? []) as $record) {
			$table = $this->records->plain(value: $record);
			if (is_array($table) === false) {
				continue;
			}

			$tables[] = $this->withDictionary(table: $table);
		}

		return $tables;
	}//end tablesFor()

	/**
	 * A table with its data dictionary added once it is ready.
	 *
	 * @param array $table The table record.
	 *
	 * @return array The table.
	 */
	private function withDictionary(array $table): array {
		if (($table['status'] ?? null) === PublishedTableService::STATUS_READY) {
			$table['dictionary'] = ($this->dictionary)($table);
		}

		return $table;
	}//end withDictionary()

	/**
	 * Write the titles and descriptions an editor gave a table's columns (REQ-ODT-003).
	 *
	 * Only columns the table declares are written, and only their title and
	 * description; the names and types stay as the import made them.
	 *
	 * @param array<string, mixed>            $table   The table record.
	 * @param array<int, array<string,mixed>> $columns Each `{name, title?, description?}`.
	 *
	 * @return array<int, array<string, string>> The dictionary after the change.
	 *
	 * @throws InvalidArgumentException When a column is not one the table declares.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	public function updateDictionary(array $table, array $columns): array {
		$mapper = ($this->schemaMapper)();
		$schema = $mapper->find((string)($table['schema'] ?? ''));
		$properties = (array)$schema->getProperties();
		foreach ($columns as $column) {
			$name = self::columnName(column: $column);
			if (is_array($properties[$name] ?? null) === false) {
				throw new InvalidArgumentException('This table has no column named '.$name.'.');
			}

			$properties[$name] = array_merge($properties[$name], $this->describedColumn(column: $column));
		}

		$schema->setProperties($properties);
		$mapper->update($schema);

		return ($this->dictionary)($table);
	}//end updateDictionary()

	/**
	 * The name a dictionary entry gives its column; '' when the entry is no array.
	 *
	 * @param mixed $column The dictionary entry.
	 *
	 * @return string The column name.
	 */
	private static function columnName(mixed $column): string {
		if (is_array($column) === true) {
			return (string)($column['name'] ?? '');
		}

		return '';
	}//end columnName()

	/**
	 * The title and description an editor gave one column, trimmed and capped; an empty title is left out.
	 *
	 * @param array<string, mixed> $column The column as the editor sent it.
	 *
	 * @return array<string, string> The `title` and `description` it carries.
	 */
	private function describedColumn(array $column): array {
		$described = [];
		foreach (['title', 'description'] as $field) {
			$text = $this->cappedText(column: $column, field: $field);

			// A column always keeps a title; an empty one leaves the current title.
			if ($text !== null && ($text !== '' || $field === 'description')) {
				$described[$field] = $text;
			}
		}

		return $described;
	}//end describedColumn()

	/**
	 * One text field of a column, trimmed and capped, or null when it is not a string.
	 *
	 * @param array<string, mixed> $column The column as the editor sent it.
	 * @param string               $field  The field to read.
	 *
	 * @return string|null The capped text, or null.
	 */
	private function cappedText(array $column, string $field): ?string {
		if (is_string($column[$field] ?? null) === false) {
			return null;
		}

		return mb_substr(trim($column[$field]), 0, PublishedTableService::MAX_TEXT);
	}//end cappedText()

	/**
	 * The ready tables of a publication, each with its rows and dictionary URLs.
	 *
	 * @param string $publicationId The publication.
	 * @param string $catalogSlug   The catalogue the URLs are under.
	 *
	 * @return array<int, array<string, mixed>> The tables: id, title, file, rowCount, rowsUrl, dictionaryUrl.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	public function tablesOf(string $publicationId, string $catalogSlug): array {
		if ($publicationId === '') {
			return [];
		}

		$filters = ['publication' => $publicationId, 'status' => PublishedTableService::STATUS_READY, '_limit' => 100];
		$found = $this->records->tables()->search(filters: $filters);
		$tables = [];
		foreach ((array)($this->records->plain(value: $found)['results'] ?? []) as $record) {
			$table = $this->records->plain(value: $record);
			if (is_array($table) === true && ($table['status'] ?? null) === PublishedTableService::STATUS_READY) {
				$tables[] = $this->tableEntry(table: $table, where: ['catalogSlug' => $catalogSlug, 'publicationId' => $publicationId]);
			}
		}

		return $tables;
	}//end tablesOf()

	/**
	 * Give each file published as a table its `dataDictionaryUrl`, for the DCAT distribution.
	 *
	 * @param array<int, array<string, mixed>> $files         formatFiles-shape file entries.
	 * @param string                           $publicationId The publication the files belong to.
	 * @param string                           $catalogSlug   The catalogue the URLs are under.
	 *
	 * @return array<int, array<string, mixed>> The files, a table's file with its dictionary URL.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	public function withDictionaryUrls(array $files, string $publicationId, string $catalogSlug): array {
		$urls = [];
		foreach ($this->tablesOf(publicationId: $publicationId, catalogSlug: $catalogSlug) as $table) {
			$urls[$table['file']] ??= $table['dictionaryUrl'];
		}

		return $this->withUrls(files: $files, urls: $urls);
	}//end withDictionaryUrls()

	/**
	 * The files, each one whose id has a dictionary URL with its `dataDictionaryUrl`.
	 *
	 * @param array<int, mixed>     $files The file entries.
	 * @param array<string, string> $urls  Dictionary URL by file id.
	 *
	 * @return array<int, mixed> The files; unchanged without URLs.
	 */
	private function withUrls(array $files, array $urls): array {
		if ($urls === []) {
			return $files;
		}

		return array_map(
			static function (mixed $file) use ($urls): mixed {
				if (is_array($file) === false || ($urls[(string)($file['id'] ?? '')] ?? '') === '') {
					return $file;
				}

				return array_merge($file, ['dataDictionaryUrl' => $urls[(string)$file['id']]]);
			},
			$files
		);
	}//end withUrls()

	/**
	 * One table as the public publication answer lists it.
	 *
	 * @param array<string, mixed>                              $table The table record.
	 * @param array{catalogSlug: string, publicationId: string} $where The catalogue and the publication.
	 *
	 * @return array<string, mixed> The entry.
	 */
	private function tableEntry(array $table, array $where): array {
		$id = (string)($table['id'] ?? $table['@self']['id'] ?? '');
		$where['tableId'] = $id;

		return [
			'id' => $id,
			'title' => (string)($table['title'] ?? ''),
			'file' => (string)($table['file'] ?? ''),
			'rowCount' => (int)($table['rowCount'] ?? 0),
			'rowsUrl' => $this->tableUrl(route: 'rows', parameters: $where),
			'dictionaryUrl' => $this->tableUrl(route: 'dictionary', parameters: $where),
		];
	}//end tableEntry()

	/**
	 * The absolute URL of a table's public rows or dictionary endpoint.
	 *
	 * @param string                                                             $route      `rows` or `dictionary`.
	 * @param array{catalogSlug: string, publicationId: string, tableId: string} $parameters The route's parameters.
	 *
	 * @return string The URL; empty without a URL generator.
	 */
	private function tableUrl(string $route, array $parameters): string {
		if ($this->urls === null) {
			return '';
		}

		return $this->urls->linkToRouteAbsolute(
			'opencatalogi.publishedTable.'.$route,
			$parameters
		);
	}//end tableUrl()
}//end class
