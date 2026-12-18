<?php

/**
 * Tests for the seeded mappings of the harvest protocols.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Settings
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
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use OCA\OpenCatalogi\Harvest\CkanApiFetcher;
use OCA\OpenCatalogi\Harvest\OaiPmhFetcher;
use OCA\OpenCatalogi\Harvest\PagedBatchFetcher;
use OCA\OpenCatalogi\Harvest\WebsiteSitemapFetcher;
use OCA\OpenCatalogi\Harvest\WordpressRestFetcher;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedService;
use OCA\OpenCatalogi\Tests\Unit\Harvest\RecordedSourceHttp;
use OCA\OpenRegister\Db\Mapping;
use OCA\OpenRegister\Db\MappingMapper;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\MappingService;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/../Harvest/RecordedSourceHttp.php';

/**
 * Each protocol's fixture items, as its fetcher hands them over, become drafts through the real MappingService.
 */
class HarvestProtocolMappingsTest extends TestCase {

	/**
	 * The real mapping engine.
	 *
	 * @var MappingService
	 */
	private MappingService $mappingService;

	/**
	 * Build the engine, or skip when OpenRegister is absent.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if (class_exists(MappingService::class) === false || class_exists(Mapping::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister source is not next to this app, so its MappingService cannot run here.');
		}

		$this->mappingService = new MappingService(
			mappingMapper: $this->createMock(originalClassName: MappingMapper::class),
			cacheFactory: $this->createMock(originalClassName: ICacheFactory::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

	}//end setUp()

	/**
	 * One seeded mapping, as OpenRegister imports it.
	 *
	 * @param string $slug The mapping.
	 *
	 * @return Mapping
	 */
	private static function mapping(string $slug): Mapping {
		$fragment   = json_decode(
			(string) file_get_contents(__DIR__.'/../../../lib/Settings/register.d/harvest-protocol-mappings.json'),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$definition = $fragment['components']['mappings'][$slug];

		$mapping = new Mapping();
		$mapping->setName($definition['name']);
		$mapping->setSlug($definition['slug']);
		$mapping->setMapping($definition['mapping']);
		$mapping->setCast($definition['cast']);
		$mapping->setUnset($definition['unset']);
		$mapping->setPassThrough($definition['passThrough']);
		return $mapping;

	}//end mapping()

	/**
	 * The items a fetcher hands over for recorded pages.
	 *
	 * @param PagedBatchFetcher                                                  $fetcher   The fetcher.
	 * @param string                                                             $sourceUrl The feed's source URL.
	 * @param array<string, array{0: int, 1: array<string, string>, 2: string}> $pages     The recorded pages.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function items(PagedBatchFetcher $fetcher, string $sourceUrl, array $pages): array {
		$source = new Source();
		$source->setConfig(['sourceUrl' => $sourceUrl, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001']);

		return $fetcher->gatherItems(source: $source, since: null, http: (new RecordedSourceHttp(pages: $pages))->client(test: $this))->items;

	}//end items()

	/**
	 * Map items and check none carries a protected field or anything beyond title and description.
	 *
	 * @param string                               $slug  The mapping.
	 * @param array<string, array<string, mixed>> $items The items.
	 *
	 * @return array<string, array<string, mixed>> The publications, by external id.
	 */
	private function mapAll(string $slug, array $items): array {
		$this->assertNotSame(expected: [], actual: $items, message: $slug.' has fixture items');

		$mapping      = self::mapping(slug: $slug);
		$publications = [];
		foreach ($items as $externalId => $item) {
			$publication = $this->mappingService->executeMapping(mapping: $mapping, input: $item);
			foreach (HarvestFeedService::PROTECTED_FIELDS as $protected) {
				$this->assertArrayNotHasKey(key: $protected, array: $publication, message: $slug.' '.$externalId);
			}

			$this->assertSame(expected: [], actual: array_diff(array_keys($publication), ['title', 'description']), message: $slug);
			$publications[$externalId] = $publication;
		}

		return $publications;

	}//end mapAll()

	/**
	 * A logger double.
	 *
	 * @return LoggerInterface
	 */
	private function logger(): LoggerInterface {
		return $this->createMock(originalClassName: LoggerInterface::class);

	}//end logger()

	/**
	 * CKAN packages map their title; a package without notes gets no description.
	 *
	 * @return void
	 */
	public function testACkanPackageBecomesADraft(): void {
		$base  = 'https://data.example.nl';
		$items = $this->items(
			fetcher: new CkanApiFetcher(logger: $this->logger()),
			sourceUrl: $base,
			pages: [
				$base.'/api/3/action/package_search?rows=100&start=0' => [200, [], 'ckan-page-1.json'],
				$base.'/api/3/action/package_search?rows=100&start=100' => [200, [], 'ckan-page-2.json'],
			]
		);

		$publications = $this->mapAll(slug: 'ckan-package-to-publication', items: $items);
		$this->assertSame(expected: ['title' => 'Dataset p1'], actual: $publications['p1']);

		$withNotes = $this->mappingService->executeMapping(
			mapping: self::mapping(slug: 'ckan-package-to-publication'),
			input: ['id' => 'p9', 'name' => 'bomen', 'notes' => ' Alle bomen. ']
		);
		$this->assertSame(expected: ['title' => 'bomen', 'description' => 'Alle bomen.'], actual: $withNotes);

	}//end testACkanPackageBecomesADraft()

	/**
	 * OAI-PMH Dublin Core records map their first title.
	 *
	 * @return void
	 */
	public function testAnOaiDcRecordBecomesADraft(): void {
		$base  = 'https://repo.example.nl/oai';
		$items = $this->items(
			fetcher: new OaiPmhFetcher(logger: $this->logger()),
			sourceUrl: $base,
			pages: [
				$base.'?verb=ListRecords&metadataPrefix=oai_dc' => [200, [], 'oai-pmh-page-1.xml'],
				$base.'?verb=ListRecords&resumptionToken=page-2' => [200, [], 'oai-pmh-page-2.xml'],
				$base.'?verb=ListRecords&resumptionToken=page-3' => [200, [], 'oai-pmh-page-3.xml'],
			]
		);

		$publications = $this->mapAll(slug: 'oai-dc-to-publication', items: $items);
		$this->assertSame(expected: ['title' => 'Besluit over de begroting'], actual: $publications['oai:repo.example.nl:1']);

	}//end testAnOaiDcRecordBecomesADraft()

	/**
	 * WordPress posts map their rendered title and excerpt without HTML.
	 *
	 * @return void
	 */
	public function testAWordpressPostBecomesADraft(): void {
		$base  = 'https://site.example.nl';
		$items = $this->items(
			fetcher: new WordpressRestFetcher(logger: $this->logger()),
			sourceUrl: $base,
			pages: [
				$base.'/wp-json/wp/v2/posts?per_page=100&page=1' => [200, ['X-WP-TotalPages' => '1'], 'wordpress-posts-1.json'],
				$base.'/wp-json/wp/v2/pages?per_page=100&page=1' => [200, ['X-WP-TotalPages' => '1'], 'wordpress-pages-1.json'],
			]
		);

		$publications = $this->mapAll(slug: 'wordpress-post-to-publication', items: $items);
		$this->assertSame(
			expected: ['title' => 'Verkiezingen', 'description' => 'Uitslag'],
			actual: $publications['https://site.example.nl/nieuws/verkiezingen/']
		);
		$this->assertSame(expected: ['title' => 'Contact'], actual: $publications['https://site.example.nl/contact/']);

	}//end testAWordpressPostBecomesADraft()

	/**
	 * Website pages map their schema.org name and description.
	 *
	 * @return void
	 */
	public function testASchemaOrgNodeBecomesADraft(): void {
		$base  = 'https://www.example.nl/';
		$items = $this->items(
			fetcher: new WebsiteSitemapFetcher(logger: $this->logger()),
			sourceUrl: $base.'sitemap.xml',
			pages: [
				$base.'sitemap.xml' => [200, [], 'sitemap-pages.xml'],
				$base.'paspoort' => [200, [], 'page-paspoort.html'],
				$base.'rijbewijs' => [200, [], 'page-rijbewijs.html'],
				$base.'parkeervergunning' => [200, [], 'page-parkeervergunning.html'],
				$base.'over-ons' => [200, [], 'page-over-ons.html'],
			]
		);

		$publications = $this->mapAll(slug: 'schema-org-to-publication', items: $items);
		$this->assertSame(
			expected: ['title' => 'Paspoort aanvragen', 'description' => 'Een paspoort vraagt u aan bij de gemeente.'],
			actual: $publications['https://www.example.nl/producten/paspoort']
		);

		$article = $this->mappingService->executeMapping(
			mapping: self::mapping(slug: 'schema-org-to-publication'),
			input: ['@type' => 'NewsArticle', 'headline' => 'Nieuwe brug']
		);
		$this->assertSame(expected: ['title' => 'Nieuwe brug'], actual: $article);

	}//end testASchemaOrgNodeBecomesADraft()
}//end class
