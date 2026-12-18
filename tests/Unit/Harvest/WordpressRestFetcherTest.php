<?php

/**
 * Tests for the WordPress site fetcher.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.6
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use OCA\OpenCatalogi\Harvest\WordpressRestFetcher;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/RecordedSourceHttp.php';

/**
 * The fetcher reads posts and pages, follows X-WP-TotalPages and keys items by link.
 */
class WordpressRestFetcherTest extends TestCase {

	/**
	 * The site.
	 */
	private const BASE = 'https://site.example.nl';

	/**
	 * Skip where OpenRegister's harvest classes are not next to the app.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(HarvestHttpClient::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s harvest classes are not next to the app.');
		}

	}//end setUp()

	/**
	 * The address of one page of a collection.
	 *
	 * @param string      $collection posts or pages.
	 * @param int         $page       The page.
	 * @param string|null $since      The modified_after.
	 *
	 * @return string
	 */
	private static function page(string $collection, int $page, ?string $since=null): string {
		$query = ['per_page' => 100];
		if ($since !== null) {
			$query['modified_after'] = $since;
		}

		$query['page'] = $page;

		return self::BASE.'/wp-json/wp/v2/'.$collection.'?'.http_build_query($query);

	}//end page()

	/**
	 * The recorded site: two pages of posts, one page of pages.
	 *
	 * @param string|null $since The modified_after the run asks with.
	 *
	 * @return RecordedSourceHttp
	 */
	private static function site(?string $since=null): RecordedSourceHttp {
		return new RecordedSourceHttp(
			pages: [
				self::page(collection: 'posts', page: 1, since: $since) => [200, ['X-WP-TotalPages' => '2'], 'wordpress-posts-1.json'],
				self::page(collection: 'posts', page: 2, since: $since) => [200, ['X-WP-TotalPages' => '2'], 'wordpress-posts-2.json'],
				self::page(collection: 'pages', page: 1, since: $since) => [200, ['X-WP-TotalPages' => '1'], 'wordpress-pages-1.json'],
			]
		);

	}//end site()

	/**
	 * A feed on the site.
	 *
	 * @return Source
	 */
	private static function source(): Source {
		$source = new Source();
		$source->setConfig(['sourceUrl' => self::BASE, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001']);
		return $source;

	}//end source()

	/**
	 * The fetcher under test.
	 *
	 * @return WordpressRestFetcher
	 */
	private function fetcher(): WordpressRestFetcher {
		return new WordpressRestFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class));

	}//end fetcher()

	/**
	 * The type and name forms list.
	 *
	 * @return void
	 */
	public function testTheTypeAndNameAreListed(): void {
		$this->assertSame(expected: 'opencatalogi.wordpress-rest', actual: $this->fetcher()->getType());
		$this->assertSame(expected: 'WordPress site (REST API)', actual: $this->fetcher()->getDisplayName());
		$this->assertTrue(condition: $this->fetcher()->supports(type: 'opencatalogi.wordpress-rest'));

	}//end testTheTypeAndNameAreListed()

	/**
	 * Posts and pages become items keyed by their link; one without a link is an error.
	 *
	 * @return void
	 */
	public function testPostsBecomeItemsKeyedByLink(): void {
		$site  = self::site();
		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $site->client(test: $this));

		$this->assertSame(
			expected: [
				'https://site.example.nl/nieuws/verkiezingen/',
				'https://site.example.nl/nieuws/afval/',
				'https://site.example.nl/nieuws/haven/',
				'https://site.example.nl/contact/',
			],
			actual: array_keys($batch->items)
		);
		$this->assertSame(expected: 'Verkiezingen', actual: $batch->items['https://site.example.nl/nieuws/verkiezingen/']['title']['rendered']);
		$this->assertSame(expected: [['externalId' => null, 'message' => 'An item without link was skipped.']], actual: $batch->errors);
		$this->assertTrue(condition: $batch->complete);

	}//end testPostsBecomeItemsKeyedByLink()

	/**
	 * Paging stops at X-WP-TotalPages for each collection.
	 *
	 * @return void
	 */
	public function testPagingFollowsTheTotalPagesHeader(): void {
		$site = self::site();
		$this->fetcher()->gatherItems(source: self::source(), since: null, http: $site->client(test: $this));

		$this->assertSame(
			expected: [self::page(collection: 'posts', page: 1), self::page(collection: 'posts', page: 2), self::page(collection: 'pages', page: 1)],
			actual: $site->asked
		);

	}//end testPagingFollowsTheTotalPagesHeader()

	/**
	 * A run from a checkpoint asks modified_after, is not complete, and hands back when it started.
	 *
	 * @return void
	 */
	public function testModifiedAfterComesFromSince(): void {
		$since  = '2026-11-15T00:00:00';
		$site   = self::site(since: $since);
		$before = gmdate('Y-m-d\TH:i:s');

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: $since, http: $site->client(test: $this));

		$this->assertSame(expected: self::page(collection: 'posts', page: 1, since: $since), actual: $site->asked[0]);
		$this->assertCount(expectedCount: 4, haystack: $batch->items);
		$this->assertFalse(condition: $batch->complete);
		$this->assertGreaterThanOrEqual(expected: $before, actual: $batch->checkpoint);
		$this->assertMatchesRegularExpression(pattern: '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', string: (string) $batch->checkpoint);

	}//end testModifiedAfterComesFromSince()

	/**
	 * A failed page keeps what was read and makes the batch incomplete.
	 *
	 * @return void
	 */
	public function testAFailedPageMakesTheBatchIncomplete(): void {
		$site = new RecordedSourceHttp(
			pages: [
				self::page(collection: 'posts', page: 1) => [200, ['X-WP-TotalPages' => '2'], 'wordpress-posts-1.json'],
				self::page(collection: 'posts', page: 2) => [503, [], 'Service Unavailable'],
			]
		);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $site->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertCount(expectedCount: 2, haystack: $batch->items);
		$this->assertStringContainsString(needle: 'status 503', haystack: $batch->errors[array_key_last($batch->errors)]['message']);
		$this->assertNotContains(needle: self::page(collection: 'pages', page: 1), haystack: $site->asked);
		// No checkpoint: the next run reads again from where this one started.
		$this->assertNull(actual: $batch->checkpoint);

	}//end testAFailedPageMakesTheBatchIncomplete()

	/**
	 * A site that keeps reporting more pages stops the run after the page limit.
	 *
	 * @return void
	 */
	public function testASiteThatNeverStopsPagingIsAFailedRun(): void {
		$pages = [];
		for ($page = 1; $page <= WordpressRestFetcher::MAX_PAGES; $page++) {
			$pages[self::page(collection: 'posts', page: $page)] = [200, ['X-WP-TotalPages' => '999999'], '[{"link": "https://site.example.nl/p' . $page . '"}]'];
		}

		$recorded = new RecordedSourceHttp(pages: $pages);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertCount(expectedCount: WordpressRestFetcher::MAX_PAGES, haystack: $recorded->asked);
		$this->assertStringContainsString(
			needle: 'The site still had pages after 1000 pages of https://site.example.nl/wp-json/wp/v2/posts',
			haystack: $batch->errors[0]['message']
		);

	}//end testASiteThatNeverStopsPagingIsAFailedRun()
}//end class
