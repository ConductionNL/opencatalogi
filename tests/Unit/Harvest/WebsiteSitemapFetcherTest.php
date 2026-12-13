<?php

/**
 * Tests for the website and schema.org dataset fetchers.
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
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.5
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OCA\OpenCatalogi\Harvest\SchemaOrgDatasetFetcher;
use OCA\OpenCatalogi\Harvest\WebsiteSitemapFetcher;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Http\OutboundUrlGuard;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/RecordedSourceHttp.php';

/**
 * The website fetcher reads the pages its sitemap lists for their schema.org JSON-LD.
 */
class WebsiteSitemapFetcherTest extends TestCase {

	/**
	 * The site.
	 */
	private const SITE = 'https://www.example.nl/';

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
	 * The recorded site, its index naming one sitemap of four pages.
	 *
	 * @param array<string, array{0: int, 1: array<string, string>, 2: string}> $override Pages to answer differently.
	 *
	 * @return RecordedSourceHttp
	 */
	private static function site(array $override=[]): RecordedSourceHttp {
		return new RecordedSourceHttp(
			pages: array_merge(
				[
					self::SITE.'sitemap.xml' => [200, [], 'sitemap-index.xml'],
					self::SITE.'sitemap-pages.xml' => [200, [], 'sitemap-pages.xml'],
					self::SITE.'paspoort' => [200, [], 'page-paspoort.html'],
					self::SITE.'rijbewijs' => [200, [], 'page-rijbewijs.html'],
					self::SITE.'parkeervergunning' => [200, [], 'page-parkeervergunning.html'],
					self::SITE.'over-ons' => [200, [], 'page-over-ons.html'],
				],
				$override
			)
		);

	}//end site()

	/**
	 * A feed on a sitemap.
	 *
	 * @param string               $sitemap The sitemap.
	 * @param array<string, mixed> $config  Extra config.
	 *
	 * @return Source
	 */
	private static function source(string $sitemap=self::SITE.'sitemap.xml', array $config=[]): Source {
		$source = new Source();
		$source->setConfig(array_merge(['sourceUrl' => $sitemap, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001'], $config));
		return $source;

	}//end source()

	/**
	 * The website fetcher under test.
	 *
	 * @return WebsiteSitemapFetcher
	 */
	private function fetcher(): WebsiteSitemapFetcher {
		return new WebsiteSitemapFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class));

	}//end fetcher()

	/**
	 * The types, names and config forms list.
	 *
	 * @return void
	 */
	public function testTheTypesNamesAndConfigAreListed(): void {
		$dataset = new SchemaOrgDatasetFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class));

		$this->assertSame(expected: 'opencatalogi.website-sitemap', actual: $this->fetcher()->getType());
		$this->assertArrayHasKey(key: 'types', array: $this->fetcher()->getConfigSchema()['properties']);
		$this->assertSame(expected: 'opencatalogi.schema-org-dataset', actual: $dataset->getType());
		$this->assertTrue(condition: $dataset->supports(type: 'opencatalogi.schema-org-dataset'));
		$this->assertFalse(condition: $dataset->supports(type: 'opencatalogi.website-sitemap'));
		$this->assertArrayNotHasKey(key: 'types', array: $dataset->getConfigSchema()['properties']);

	}//end testTheTypesNamesAndConfigAreListed()

	/**
	 * Three of four pages carry GovernmentService JSON-LD: three items by canonical URL, one page skipped.
	 *
	 * @return void
	 */
	public function testPagesWithJsonLdBecomeItemsAndPagesWithoutAreSkipped(): void {
		$site  = self::site();
		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $site->client(test: $this));

		$this->assertSame(
			expected: ['https://www.example.nl/producten/paspoort', self::SITE.'rijbewijs', self::SITE.'parkeervergunning'],
			actual: array_keys($batch->items)
		);
		$this->assertSame(expected: 'Paspoort aanvragen', actual: $batch->items['https://www.example.nl/producten/paspoort']['name']);
		$this->assertSame(expected: 'Rijbewijs verlengen', actual: $batch->items[self::SITE.'rijbewijs']['name']);
		$this->assertCount(expectedCount: 1, haystack: $batch->errors);
		$this->assertSame(expected: self::SITE.'over-ons', actual: $batch->errors[0]['externalId']);
		$this->assertStringStartsWith(prefix: 'Skipped: the page has no schema.org JSON-LD', string: $batch->errors[0]['message']);
		$this->assertTrue(condition: $batch->complete);
		$this->assertCount(expectedCount: 6, haystack: $site->asked);

	}//end testPagesWithJsonLdBecomeItemsAndPagesWithoutAreSkipped()

	/**
	 * The feed's own types replace the defaults.
	 *
	 * @return void
	 */
	public function testTheFeedsTypesAreRead(): void {
		$batch = $this->fetcher()->gatherItems(
			source: self::source(config: ['types' => ['Organization', '']]),
			since: null,
			http: self::site()->client(test: $this)
		);

		$this->assertSame(expected: [self::SITE.'over-ons'], actual: array_keys($batch->items));
		$this->assertCount(expectedCount: 3, haystack: $batch->errors);

	}//end testTheFeedsTypesAreRead()

	/**
	 * A types list without one usable type falls back to the defaults.
	 *
	 * @return void
	 */
	public function testATypesListWithoutAUsableTypeKeepsTheDefaults(): void {
		$defaults = $this->fetcher()->gatherItems(source: self::source(), since: null, http: self::site()->client(test: $this));
		$batch    = $this->fetcher()->gatherItems(
			source: self::source(config: ['types' => ['', '  ', 7]]),
			since: null,
			http: self::site()->client(test: $this)
		);

		$this->assertSame(expected: array_keys($defaults->items), actual: array_keys($batch->items));
		$this->assertCount(expectedCount: 3, haystack: $batch->items);

	}//end testATypesListWithoutAUsableTypeKeepsTheDefaults()

	/**
	 * A page that fails is named in the errors and makes the run incomplete; the other pages are kept.
	 *
	 * @return void
	 */
	public function testAFailedPageIsNamedAndTheRunIsIncomplete(): void {
		$site  = self::site(override: [self::SITE.'rijbewijs' => [500, [], 'Internal Server Error']]);
		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $site->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertCount(expectedCount: 2, haystack: $batch->items);
		$this->assertSame(expected: self::SITE.'rijbewijs', actual: $batch->errors[0]['externalId']);
		$this->assertStringContainsString(needle: 'status 500', haystack: $batch->errors[0]['message']);

	}//end testAFailedPageIsNamedAndTheRunIsIncomplete()

	/**
	 * A sitemap that cannot be read gives an empty, incomplete run.
	 *
	 * @return void
	 */
	public function testAnUnreadableSitemapIsAFailedRun(): void {
		$site  = self::site(override: [self::SITE.'sitemap.xml' => [200, [], '<html>not a sitemap']]);
		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $site->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertStringContainsString(needle: 'readable sitemap', haystack: $batch->errors[0]['message']);

	}//end testAnUnreadableSitemapIsAFailedRun()

	/**
	 * A sitemap index that names itself stops at the depth limit instead of looping.
	 *
	 * @return void
	 */
	public function testASelfReferringIndexStops(): void {
		$site  = self::site(override: [self::SITE.'sitemap-pages.xml' => [200, [], 'sitemap-index.xml']]);
		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $site->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertStringContainsString(needle: 'nests deeper than 2 levels', haystack: $batch->errors[0]['message']);

	}//end testASelfReferringIndexStops()

	/**
	 * The schema.org dataset fetcher reads Dataset only.
	 *
	 * @return void
	 */
	public function testTheDatasetFetcherReadsDatasetsOnly(): void {
		$site = self::site(override: [self::SITE.'over-ons' => [200, [], 'page-dataset.html']]);

		$batch = (new SchemaOrgDatasetFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class)))->gatherItems(
			source: self::source(config: ['types' => ['GovernmentService']]),
			since: null,
			http: $site->client(test: $this)
		);

		$this->assertSame(expected: [self::SITE.'over-ons'], actual: array_keys($batch->items));
		$this->assertSame(expected: 'Bomenregister', actual: $batch->items[self::SITE.'over-ons']['name']);

	}//end testTheDatasetFetcherReadsDatasetsOnly()

	/**
	 * OpenRegister's real guard refuses a page on a private address, and the run summary names it.
	 *
	 * @return void
	 */
	public function testAPrivateAddressIsRefusedByTheGuard(): void {
		if (class_exists(OutboundUrlGuard::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s OutboundUrlGuard is not next to the app.');
		}

		$sitemap = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
			.'<url><loc>https://93.184.216.34/paspoort</loc></url><url><loc>http://10.0.0.5/intern</loc></url></urlset>';
		$page    = (string) file_get_contents(__DIR__.'/../../fixtures/harvest/page-paspoort.html');
		$handler = new MockHandler([new Response(200, [], $sitemap), new Response(200, [], $page)]);
		$http    = new HarvestHttpClient(client: new Client(['handler' => HandlerStack::create($handler)]), guard: new OutboundUrlGuard());

		$batch = $this->fetcher()->gatherItems(source: self::source(sitemap: 'https://93.184.216.34/sitemap.xml'), since: null, http: $http);

		$this->assertSame(expected: ['https://www.example.nl/producten/paspoort'], actual: array_keys($batch->items));
		$this->assertSame(expected: 'http://10.0.0.5/intern', actual: $batch->errors[0]['externalId']);
		$this->assertStringContainsString(needle: 'blocked IP range', haystack: $batch->errors[0]['message']);
		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: 0, actual: $handler->count());

	}//end testAPrivateAddressIsRefusedByTheGuard()
}//end class
