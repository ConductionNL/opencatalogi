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
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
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
	 * @param Source            $source    The feed.
	 * @param string|null       $since     The checkpoint: only what changed after it is read.
	 * @param HarvestHttpClient $http      The guarded client.
	 * @param HarvestItems      $collected The items so far.
	 *
	 * @return bool Whether this was a full read.
	 *
	 * @throws RuntimeException When a page fails.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	protected function readSource(Source $source, ?string $since, HarvestHttpClient $http, HarvestItems $collected): bool {
		$startedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s');
		$base      = $this->sourceUrl(source: $source) . '/wp-json/wp/v2/';
		foreach (self::COLLECTIONS as $collection) {
			$query = ['per_page' => self::PER_PAGE];
			if ($since !== null) {
				$query['modified_after'] = $since;
			}

			$this->readCollection(http: $http, url: $base . $collection, query: $query, collected: $collected);
		}

		$collected->checkpoint = $startedAt;

		return ($since === null);
	}//end readSource()

	/**
	 * Read every page of one collection.
	 *
	 * @param HarvestHttpClient    $http      The guarded client.
	 * @param string               $url       The collection.
	 * @param array<string, mixed> $query     The query of every page, without `page`.
	 * @param HarvestItems         $collected The items so far.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When a page fails.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	private function readCollection(HarvestHttpClient $http, string $url, array $query, HarvestItems $collected): void {
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			[$posts, $response] = $this->readJsonPage(http: $http, url: $url . '?' . http_build_query(array_merge($query, ['page' => $page])));
			foreach ($posts as $post) {
				$collected->addKeyed(item: $post, key: 'link', missing: 'A post without a link was skipped.');
			}

			if ($posts === [] || $page >= (int) $response->getHeaderLine('X-WP-TotalPages')) {
				return;
			}
		}

		throw new RuntimeException('The site still had pages after ' . self::MAX_PAGES . ' pages of ' . $url . '; the run stopped there.');
	}//end readCollection()
}//end class
