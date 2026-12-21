<?php

/**
 * Reads a WordPress site's posts and pages for OpenRegister's harvest.
 *
 * Reads `{sourceUrl}/wp-json/wp/v2/posts` and `/pages` page by page, following
 * the `X-WP-TotalPages` header, and keys each item by its `link`. From a
 * checkpoint it asks only what changed (`modified_after`), so such a run is
 * never complete; a full read of every page is. Each run hands back the moment
 * it started as the next checkpoint.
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-a-website-or-cms-is-a-standing-harvest-source-req-hpp-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * The `opencatalogi.wordpress-rest` source fetcher.
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-a-website-or-cms-is-a-standing-harvest-source-req-hpp-002
 */
class WordpressRestFetcher extends PagedBatchFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.wordpress-rest';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'WordPress site (REST API)';

	/**
	 * The WordPress collections a feed reads, in order.
	 *
	 * @var array<int, string>
	 */
	public const COLLECTIONS = ['posts', 'pages'];

	/**
	 * The items one page asks for (WordPress allows at most 100).
	 */
	public const PER_PAGE = 100;

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The address of the WordPress site, without /wp-json.';
	}//end sourceUrlDescription()

	/**
	 * Read the site's posts and pages, keyed by link.
	 *
	 * @param HarvestRead $read The run; from a checkpoint only what changed after it is read.
	 *
	 * @return bool Whether this was a full read.
	 *
	 * @throws RuntimeException When a page fails.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	protected function readSource(HarvestRead $read): bool {
		$startedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s');
		foreach (self::COLLECTIONS as $collection) {
			$this->readCollection(read: $read, collection: $collection);
		}

		$read->collected->checkpoint = $startedAt;

		return $read->isFull();
	}//end readSource()

	/**
	 * Read every page of one collection, following X-WP-TotalPages.
	 *
	 * @param HarvestRead $read       The run.
	 * @param string      $collection posts or pages.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When a page fails.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	private function readCollection(HarvestRead $read, string $collection): void {
		$url   = $read->sourceUrl() . '/wp-json/wp/v2/' . $collection;
		$query = $this->firstQuery(read: $read);
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$query['page']      = $page;
			[$posts, $response] = $read->json(url: $url . '?' . http_build_query($query));
			foreach ($posts as $post) {
				$read->collected->addKeyed(item: $post, key: 'link');
			}

			if ($posts === [] || $page >= (int) $response->getHeaderLine('X-WP-TotalPages')) {
				return;
			}
		}

		throw new RuntimeException('The site still had pages after ' . self::MAX_PAGES . ' pages of ' . $url . '; the run stopped there.');
	}//end readCollection()

	/**
	 * The query of a collection read before its page number: the page size, and on a delta run the moment to read from.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return array<string, mixed> The query.
	 */
	private function firstQuery(HarvestRead $read): array {
		$query = ['per_page' => self::PER_PAGE];
		if ($read->isFull() === false) {
			$query['modified_after'] = $read->since;
		}

		return $query;
	}//end firstQuery()
}//end class
