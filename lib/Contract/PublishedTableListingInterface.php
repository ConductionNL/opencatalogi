<?php

/**
 * OpenCatalogi published table listing interface.
 *
 * The tables of a publication: for its editors with their dictionaries and the
 * column titles they write, for the public answer and DCAT with the URLs of
 * their rows and dictionary (REQ-ODT-003).
 *
 * @category Contract
 * @package  OCA\OpenCatalogi\Contract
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

namespace OCA\OpenCatalogi\Contract;

use InvalidArgumentException;

/**
 * A publication's tables, listed for its editors and for the public.
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
 */
interface PublishedTableListingInterface {

	/**
	 * Every table of a publication, whatever its status, for its editors.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return array<int, array<string, mixed>> The table records, each with its `dictionary` when it is ready.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	public function tablesFor(string $publicationId): array;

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
	public function updateDictionary(array $table, array $columns): array;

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
	public function tablesOf(string $publicationId, string $catalogSlug): array;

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
	public function withDictionaryUrls(array $files, string $publicationId, string $catalogSlug): array;
}//end interface
