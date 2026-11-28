<?php

/**
 * Reads a CKAN portal's packages for OpenRegister's harvest.
 *
 * Pages `{sourceUrl}/api/3/action/package_search` with `rows` and `start`
 * until the portal's `count` is reached, and keys each package by its `id`.
 * A CKAN portal is always read whole: `since` is not used, so a run that read
 * every page is complete. A page that fails ends the run incomplete, keeping
 * the packages read so far, so OpenRegister tombstones nothing.
 *
 * @category Harvest
 * @package  OCA\OpenCatalogi\Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use RuntimeException;

/**
 * The `opencatalogi.ckan-api` source fetcher.
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */
class CkanApiFetcher extends PagedBatchFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.ckan-api';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'CKAN portal (package_search)';

	/**
	 * The packages one page asks for.
	 */
	public const ROWS = 100;

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The base address of the CKAN portal, without /api/3.';
	}//end sourceUrlDescription()

	/**
	 * The optional Solr filter a feed narrows the packages with.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 */
	protected function extraConfigProperties(): array {
		return [
			'filterQuery' => [
				'type' => 'string',
				'title' => 'Filter',
				'description' => 'A CKAN fq filter, such as organization:zuiddrecht.',
			],
		];
	}//end extraConfigProperties()

	/**
	 * Read every page of the portal's packages, keyed by package id.
	 *
	 * A CKAN portal is always read whole, so the run's checkpoint is not used.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return bool True: reading every page reads the whole portal.
	 *
	 * @throws RuntimeException When a page fails, or the portal never stops paging.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.4
	 */
	protected function readSource(HarvestRead $read): bool {
		for ($page = 0, $start = 0; $page < self::MAX_PAGES; $page++, $start += self::ROWS) {
			$result   = $this->resultOf(read: $read, url: $this->pageUrl(read: $read, start: $start));
			$packages = $result['results'];
			foreach ($packages as $package) {
				$read->collected->addKeyed(item: $package, key: 'id');
			}

			if ($packages === [] || ($start + self::ROWS) >= (int) ($result['count'] ?? 0)) {
				return true;
			}
		}

		throw new RuntimeException('The portal still had packages after ' . self::MAX_PAGES . ' pages; the run stopped there.');
	}//end readSource()

	/**
	 * The address of one page, with the feed's filter.
	 *
	 * @param HarvestRead $read  The run.
	 * @param int         $start The first row.
	 *
	 * @return string The address.
	 *
	 * @throws RuntimeException When the feed names no source URL.
	 */
	private function pageUrl(HarvestRead $read, int $start): string {
		$query  = ['rows' => self::ROWS, 'start' => $start];
		$filter = $read->config(key: 'filterQuery');
		if ($filter !== '') {
			$query['fq'] = $filter;
		}

		return $read->sourceUrl() . '/api/3/action/package_search?' . http_build_query($query);
	}//end pageUrl()

	/**
	 * The `result` of one page.
	 *
	 * @param HarvestRead $read The run.
	 * @param string      $url  The page.
	 *
	 * @return array<string, mixed> The result, with `count` and `results`.
	 *
	 * @throws RuntimeException When the page fails or the portal reports no success.
	 */
	private function resultOf(HarvestRead $read, string $url): array {
		[$body] = $read->json(url: $url);
		if (($body['success'] ?? false) !== true || is_array($body['result'] ?? null) === false) {
			throw new RuntimeException('The portal did not answer ' . $url . ' with a package_search result.');
		}

		$result = $body['result'];
		if (is_array($result['results'] ?? null) === false) {
			$result['results'] = [];
		}

		return $result;
	}//end resultOf()
}//end class
