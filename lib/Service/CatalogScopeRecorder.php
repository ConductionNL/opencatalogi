<?php

/**
 * OpenCatalogi catalog scope recorder.
 *
 * Records the catalogue scope that narrowed a query as an applied filter, as
 * schema and register slugs (REQ-ASF-001).
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use Closure;

/**
 * Records the catalogue scope a query was narrowed to.
 *
 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
 */
final class CatalogScopeRecorder {

	/**
	 * Constructor.
	 *
	 * @param Closure $resolve Resolves a catalog's schema and register ids to their objects.
	 * @param AppliedFilters|null $appliedFilters Collects the filters of this request; null records nothing.
	 */
	public function __construct(
		private readonly Closure $resolve,
		private readonly ?AppliedFilters $appliedFilters = null,
	) {
	}//end __construct()

	/**
	 * Record the catalogue scope that narrowed a query, as schema and register slugs
	 * (REQ-ASF-001). An id whose slug cannot be resolved is reported as the id.
	 *
	 * @param array<int|string> $schemaIds The schema ids of the scope.
	 * @param array<int|string> $registerIds The register ids of the scope.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function recordCatalogScope(array $schemaIds, array $registerIds): void {
		if ($this->appliedFilters === null) {
			return;
		}

		$resolved = ($this->resolve)(['schemas' => $schemaIds, 'registers' => $registerIds]);
		$this->appliedFilters->record(
			name: AppliedFilters::CATALOG_SCOPE,
			value: [
				'schemas' => $this->slugsOf(ids: $schemaIds, resolved: $resolved['schemas']),
				'registers' => $this->slugsOf(ids: $registerIds, resolved: $resolved['registers']),
			],
			reason: 'The list is limited to the schemas and registers of the catalogue.'
		);
	}//end recordCatalogScope()

	/**
	 * The slug of each id, or the id itself when it did not resolve.
	 *
	 * @param array<int|string> $ids The ids.
	 * @param array<int|string, array> $resolved The resolved objects, keyed by id.
	 *
	 * @return array<int, string> The slugs, in the order of the ids.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	private function slugsOf(array $ids, array $resolved): array {
		$slugs = [];
		foreach (array_values($ids) as $id) {
			$slug = ($resolved[$id]['slug'] ?? null);
			if (is_string($slug) === false || $slug === '') {
				$slug = (string) $id;
			}

			$slugs[] = $slug;
		}

		return $slugs;
	}//end slugsOf()
}//end class
