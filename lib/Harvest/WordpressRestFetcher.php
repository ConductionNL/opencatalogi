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
use OCA\OpenRegister\Service\Sync\HarvestBatch;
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
	 * The source type.
	 *
	 * @return string The type.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	public function getType(): string {
		return self::TYPE;
	}//end getType()

	/**
	 * The name forms show for the type.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	public function getDisplayName(): string {
		return self::DISPLAY_NAME;
	}//end getDisplayName()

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
	 * @param Source            $source The feed.
	 * @param string|null       $since  The checkpoint: only what changed after it is read.
	 * @param HarvestHttpClient $http   The guarded client.
	 *
	 * @return HarvestBatch The items; complete only on a full read of every page.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	public function gatherItems(Source $source, ?string $since, HarvestHttpClient $http): HarvestBatch {
		$startedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s');
		$since     = $this->checkpointOf(since: $since);
		$items     = [];
		$errors    = [];
		try {
			$base = $this->sourceUrl(source: $source) . '/wp-json/wp/v2/';
			foreach (self::COLLECTIONS as $collection) {
				$this->readCollection(http: $http, url: $base . $collection, since: $since, items: $items, errors: $errors);
			}
		} catch (RuntimeException $e) {
			return $this->stoppedBatch(items: $items, errors: $errors, e: $e);
		}

		return new HarvestBatch(items: $items, complete: ($since === null), checkpoint: $startedAt, errors: $errors);
	}//end gatherItems()

	/**
	 * The checkpoint as WordPress reads `modified_after`, or null for a full read.
	 *
	 * @param string|null $since The stored checkpoint.
	 *
	 * @return string|null The checkpoint.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	private function checkpointOf(?string $since): ?string {
		if ($since === null || trim($since) === '') {
			return null;
		}

		return trim($since);
	}//end checkpointOf()

	/**
	 * Read every page of one collection.
	 *
	 * @param HarvestHttpClient                                    $http   The guarded client.
	 * @param string                                               $url    The collection.
	 * @param string|null                                          $since  The checkpoint.
	 * @param array<string, array<string, mixed>>                  $items  The items so far.
	 * @param list<array{externalId: string|null, message: string}> $errors The errors so far.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When a page fails.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
	 */
	private function readCollection(HarvestHttpClient $http, string $url, ?string $since, array &$items, array &$errors): void {
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$query = ['per_page' => self::PER_PAGE, 'page' => $page];
			if ($since !== null) {
				$query['modified_after'] = $since;
			}

			[$posts, $response] = $this->readJsonPage(http: $http, url: $url . '?' . http_build_query($query));
			foreach ($posts as $post) {
				$this->collect(post: $post, items: $items, errors: $errors);
			}

			$totalPages = (int) $response->getHeaderLine('X-WP-TotalPages');
			if ($posts === [] || $page >= $totalPages) {
				return;
			}
		}

		throw new RuntimeException('The site still had pages after ' . self::MAX_PAGES . ' pages of ' . $url . '; the run stopped there.');
	}//end readCollection()

	/**
	 * Add one post or page to the items, or to the errors when it has no link.
	 *
	 * @param mixed                                                $post   The post.
	 * @param array<string, array<string, mixed>>                  $items  The items so far.
	 * @param list<array{externalId: string|null, message: string}> $errors The errors so far.
	 *
	 * @return void
	 */
	private function collect(mixed $post, array &$items, array &$errors): void {
		$link = null;
		if (is_array($post) === true) {
			$link = ($post['link'] ?? null);
		}

		if (is_string($link) === false || $link === '') {
			$errors[] = ['externalId' => null, 'message' => 'A post without a link was skipped.'];
			return;
		}

		$items[$link] = $post;
	}//end collect()
}//end class
