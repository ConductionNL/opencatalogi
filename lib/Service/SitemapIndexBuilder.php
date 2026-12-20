<?php

/**
 * The paged searches behind a sitemap and the sitemap index over them.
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
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Http\XMLResponse;

/**
 * Searches a sitemap's sources page by page and builds the sitemap index.
 *
 * Visibility is governed by RBAC in every search (_rbac: true): sitemaps
 * expose only the published objects the public group may read.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
final class SitemapIndexBuilder {

	/**
	 * Constructor.
	 *
	 * @param object $objectService The OpenRegister ObjectService.
	 * @param int $perPage The publications per sitemap page.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function __construct(
		private readonly object $objectService,
		private readonly int $perPage,
	) {
	}//end __construct()

	/**
	 * Page N of every sitemap source, merged and listed once per publication.
	 *
	 * The answer holds the rows, the newest update among them, and the sources that have a next page.
	 *
	 * @param array<int, array<string, mixed>> $queries The sources.
	 * @param int $page The page.
	 *
	 * @return array{results: array<int, object>, lastMod: string|null, continuing: array<int, array<string, mixed>>}
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-category-sitemap-lists-the-publications-filed-under-it-req-wpc-002
	 */
	public function page(array $queries, int $page): array {
		$founds = array_map(fn (array $query): array => $this->searchPage(query: $query, page: $page), $queries);
		$rows = array_merge([], ...array_map(static fn (array $found): array => ($found['results'] ?? []), $founds));
		$results = self::distinct(rows: $rows);

		$later = fn (?string $lastMod, object $row): ?string => self::laterOf(lastMod: $lastMod, updated: self::updatedOf(row: $row));
		$goesOn = static fn (int|string $key): bool => self::continues(found: $founds[$key]);

		return [
			'results' => $results,
			'lastMod' => array_reduce($results, $later),
			'continuing' => array_values(array_filter($queries, $goesOn, ARRAY_FILTER_USE_KEY)),
		];
	}//end page()

	/**
	 * The update moment of a row, when it has one.
	 *
	 * @param object $row The row.
	 *
	 * @return mixed The moment.
	 */
	private static function updatedOf(object $row): mixed {
		return ($row->jsonSerialize()['@self']['updated'] ?? null);
	}//end updatedOf()

	/**
	 * Whether a source has rows and a next page.
	 *
	 * @param array<string, mixed> $found One page of one source.
	 *
	 * @return boolean True when the source goes on.
	 */
	private static function continues(array $found): bool {
		return (($found['results'] ?? []) !== [] && ($found['next'] ?? null) !== null);
	}//end continues()

	/**
	 * The rows with the same publication left out, first one kept.
	 *
	 * @param array<int, object> $rows The rows.
	 *
	 * @return array<int, object> The distinct rows.
	 */
	private static function distinct(array $rows): array {
		$seen = [];
		foreach ($rows as $row) {
			$seen[(string)($row->jsonSerialize()['id'] ?? spl_object_id($row))] ??= $row;
		}

		return array_values($seen);
	}//end distinct()

	/**
	 * One page of one query, newest first, as the anonymous reader may see it.
	 *
	 * @param array<string, mixed> $query The query.
	 * @param int $page The 1-based page.
	 *
	 * @return array<string, mixed> The paginated answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function searchPage(array $query, int $page): array {
		$query['_order']['updated'] = 'desc';
		$query['_limit'] = $this->perPage;
		$query['_page']  = $page;

		return $this->objectService->searchObjectsPaginated(
			query: $query,
			_rbac: true,
			_multitenancy: false
		);

	}//end searchPage()

	/**
	 * The later of the last modification so far and a row's update moment; a non-string moment is ignored.
	 *
	 * @param string|null $lastMod The latest moment so far.
	 * @param mixed $updated The row's `@self.updated`.
	 *
	 * @return string|null The later moment.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private static function laterOf(?string $lastMod, mixed $updated): ?string {
		if (is_string($updated) === false) {
			return $lastMod;
		}

		if ($lastMod === null || strcmp($updated, $lastMod) > 0) {
			return $updated;
		}

		return $lastMod;

	}//end laterOf()

	/**
	 * One index entry per sitemap page, with the newest update on that page.
	 *
	 * Page N holds page N of every source, so the index runs until no source
	 * has a further page.
	 *
	 * @param array<int, array<string, mixed>> $queries The sources.
	 * @param string $baseUri The sitemap pages' URI, without the page.
	 *
	 * @return array<int, array{loc: string, lastmod: string|null}>
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function entries(array $queries, string $baseUri): array {
		$sitemaps = [];
		$page = 1;
		while ($queries !== []) {
			$batch = $this->page(queries: $queries, page: $page);
			if ($batch['results'] === []) {
				break;
			}

			$sitemaps[] = ['loc' => "$baseUri?page=$page", 'lastmod' => $batch['lastMod']];
			$queries = $batch['continuing'];
			$page++;
		}

		return $sitemaps;
	}//end entries()

	/**
	 * A sitemap index document over the given entries.
	 *
	 * An index without entries is a `sitemapindex` without children, not one
	 * with an empty `sitemap` element, which the sitemap schema refuses
	 * (REQ-WOO-001-B).
	 *
	 * @param array<int, array{loc: string, lastmod: string|null}> $sitemaps The entries.
	 *
	 * @return XMLResponse
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-11-20-woo-compliance/specs/woo-compliance/spec.md
	 */
	public function response(array $sitemaps): XMLResponse {
		$index = [
			'@root' => 'sitemapindex',
			'@attributes' => ['xmlns' => 'http://www.sitemaps.org/schemas/sitemap/0.9'],
		];
		if ($sitemaps !== []) {
			$index['sitemap'] = $sitemaps;
		}

		return new XMLResponse(data: $index);
	}//end response()
}//end class
