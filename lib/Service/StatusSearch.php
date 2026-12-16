<?php
/**
 * What one status lookup of the catalogue search works with.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */

namespace OCA\OpenCatalogi\Service;

/**
 * The date properties of a group of schemas, OpenRegister's ObjectService, the
 * current moment and the date range: what {@see PublicationStatusFilter} hands
 * each of its lookups.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
final class StatusSearch {

	/**
	 * Constructor.
	 *
	 * @param array{0: string, 1: string|null}  $fields        The publication date property, and the depublication date property or null.
	 * @param object                            $objectService OpenRegister's ObjectService.
	 * @param string                            $now           The current moment, ISO 8601 in UTC.
	 * @param array{gte?: string, lte?: string} $range         The date range, possibly empty.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function __construct(
		public readonly array $fields,
		public readonly object $objectService,
		public readonly string $now,
		public readonly array $range=[]
	) {

	}//end __construct()
}//end class
