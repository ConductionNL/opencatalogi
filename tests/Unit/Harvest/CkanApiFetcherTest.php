<?php

/**
 * Tests for the CKAN portal fetcher.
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
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.4
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use OCA\OpenCatalogi\Harvest\CkanApiFetcher;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

require_once __DIR__.'/RecordedSourceHttp.php';

/**
 * The fetcher pages package_search to the portal's count and keys packages by id.
 */
class CkanApiFetcherTest extends TestCase {

	/**
	 * The portal.
	 */
	private const BASE = 'https://data.example.nl';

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
	 * The address of one page.
	 *
	 * @param int    $start  The first row.
	 * @param string $filter The fq filter.
	 *
	 * @return string
	 */
	private static function page(int $start, string $filter=''): string {
		$query = ['rows' => 100, 'start' => $start];
		if ($filter !== '') {
			$query['fq'] = $filter;
		}

		return self::BASE.'/api/3/action/package_search?'.http_build_query($query);

	}//end page()

	/**
	 * A feed on the portal.
	 *
	 * @param array<string, mixed> $config Extra config.
	 *
	 * @return Source
	 */
	private static function source(array $config=[]): Source {
		$source = new Source();
		$source->setConfig(array_merge(['sourceUrl' => self::BASE.'/', 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001'], $config));
		return $source;

	}//end source()

	/**
	 * The fetcher under test.
	 *
	 * @return CkanApiFetcher
	 */
	private function fetcher(): CkanApiFetcher {
		return new CkanApiFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class));

	}//end fetcher()

	/**
	 * The type, name and config schema forms list.
	 *
	 * @return void
	 */
	public function testTheTypeNameAndConfigAreListed(): void {
		$fetcher = $this->fetcher();

		$this->assertSame(expected: 'opencatalogi.ckan-api', actual: $fetcher->getType());
		$this->assertTrue(condition: $fetcher->supports(type: 'opencatalogi.ckan-api'));
		$this->assertFalse(condition: $fetcher->supports(type: 'opencatalogi.dcat-jsonld'));
		$this->assertSame(expected: 'CKAN portal (package_search)', actual: $fetcher->getDisplayName());
		$this->assertSame(expected: ['sourceUrl', 'targetCatalog'], actual: $fetcher->getConfigSchema()['required']);
		$this->assertArrayHasKey(key: 'filterQuery', array: $fetcher->getConfigSchema()['properties']);

	}//end testTheTypeNameAndConfigAreListed()

	/**
	 * Every page up to the count is read, each package keyed by its id; one without an id is an error.
	 *
	 * @return void
	 */
	public function testEveryPageIsReadAndPackagesAreKeyedById(): void {
		$recorded = new RecordedSourceHttp(
			pages: [
				self::page(start: 0) => [200, [], 'ckan-page-1.json'],
				self::page(start: 100) => [200, [], 'ckan-page-2.json'],
			]
		);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: '2026-11-01', http: $recorded->client(test: $this));

		$this->assertTrue(condition: $batch->complete);
		$this->assertCount(expectedCount: 149, haystack: $batch->items);
		$this->assertSame(expected: 'Dataset p1', actual: $batch->items['p1']['title']);
		$this->assertArrayHasKey(key: 'p149', array: $batch->items);
		$this->assertSame(expected: [['externalId' => null, 'message' => 'An item without id was skipped.']], actual: $batch->errors);
		$this->assertSame(expected: [self::page(start: 0), self::page(start: 100)], actual: $recorded->asked);
		$this->assertNull(actual: $batch->checkpoint);

	}//end testEveryPageIsReadAndPackagesAreKeyedById()

	/**
	 * A failed second page keeps the first page's packages and makes the batch incomplete.
	 *
	 * @return void
	 */
	public function testAFailedPageMakesTheBatchIncomplete(): void {
		$recorded = new RecordedSourceHttp(
			pages: [
				self::page(start: 0) => [200, [], 'ckan-page-1.json'],
				self::page(start: 100) => [500, [], 'Internal Server Error'],
			]
		);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertCount(expectedCount: 100, haystack: $batch->items);
		$this->assertNull(actual: $batch->errors[0]['externalId']);
		$this->assertStringContainsString(needle: 'status 500', haystack: $batch->errors[0]['message']);

	}//end testAFailedPageMakesTheBatchIncomplete()

	/**
	 * A page without a successful result, or not JSON, is a failed page.
	 *
	 * @return void
	 */
	public function testAnUnsuccessfulAnswerIsAFailedPage(): void {
		foreach (['{"success": false, "error": {"message": "Bad request"}}', 'not json'] as $body) {
			$recorded = new RecordedSourceHttp(pages: [self::page(start: 0) => [200, [], $body]]);

			$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

			$this->assertFalse(condition: $batch->complete, message: $body);
			$this->assertSame(expected: [], actual: $batch->items);
		}

	}//end testAnUnsuccessfulAnswerIsAFailedPage()

	/**
	 * The feed's filter is passed as fq; a feed without a URL is a failed run.
	 *
	 * @return void
	 */
	public function testTheFilterIsPassedAndAMissingUrlFails(): void {
		$filter   = 'organization:zuiddrecht';
		$empty    = '{"success": true, "result": {"count": 0, "results": []}}';
		$recorded = new RecordedSourceHttp(pages: [self::page(start: 0, filter: $filter) => [200, [], $empty]]);
		$source   = self::source(config: ['filterQuery' => $filter]);

		$batch = $this->fetcher()->gatherItems(source: $source, since: null, http: $recorded->client(test: $this));
		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(expected: [self::page(start: 0, filter: $filter)], actual: $recorded->asked);

		$noUrl = new Source();
		$noUrl->setConfig(['targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001']);
		$failed = $this->fetcher()->gatherItems(source: $noUrl, since: null, http: (new RecordedSourceHttp(pages: []))->client(test: $this));
		$this->assertFalse(condition: $failed->complete);
		$this->assertSame(expected: 'The feed names no source URL.', actual: $failed->errors[0]['message']);

	}//end testTheFilterIsPassedAndAMissingUrlFails()

	/**
	 * A batch fetcher is never asked for ids or single items.
	 *
	 * @return void
	 */
	public function testGatherAndFetchAreNeverAsked(): void {
		$calls = [
			fn () => $this->fetcher()->gather(source: self::source()),
			fn () => $this->fetcher()->fetch(source: self::source(), externalId: 'p1'),
		];
		foreach ($calls as $call) {
			try {
				$call();
				$this->fail(message: 'Expected a refusal');
			} catch (RuntimeException $e) {
				$this->assertStringContainsString(needle: 'CKAN portal', haystack: $e->getMessage());
			}
		}

	}//end testGatherAndFetchAreNeverAsked()

	/**
	 * A result without a package list is an empty, complete page.
	 *
	 * @return void
	 */
	public function testAResultWithoutPackagesIsAnEmptyCompleteRead(): void {
		$recorded = new RecordedSourceHttp(pages: [self::page(start: 0) => [200, [], '{"success": true, "result": {"count": 0, "results": null}}']]);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertSame(expected: [self::page(start: 0)], actual: $recorded->asked);

	}//end testAResultWithoutPackagesIsAnEmptyCompleteRead()

	/**
	 * A portal that keeps reporting more packages stops the run after the page limit.
	 *
	 * @return void
	 */
	public function testAPortalThatNeverStopsPagingIsAFailedRun(): void {
		$pages = [];
		for ($page = 0; $page < CkanApiFetcher::MAX_PAGES; $page++) {
			$pages[self::page(start: ($page * CkanApiFetcher::ROWS))] = [200, [], '{"success": true, "result": {"count": 999999999, "results": [{"id": "p' . $page . '"}]}}'];
		}

		$recorded = new RecordedSourceHttp(pages: $pages);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertCount(expectedCount: CkanApiFetcher::MAX_PAGES, haystack: $recorded->asked);
		$this->assertStringContainsString(needle: 'The portal still had packages after 1000 pages', haystack: $batch->errors[0]['message']);

	}//end testAPortalThatNeverStopsPagingIsAFailedRun()
}//end class
