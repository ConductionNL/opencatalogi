<?php

/**
 * Tests for the DCAT catalogue (JSON-LD) source fetcher and its dataset reader.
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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use GuzzleHttp\Psr7\Response;
use OCA\OpenCatalogi\Harvest\DcatDatasetReader;
use OCA\OpenCatalogi\Harvest\DcatJsonLdFetcher;
use OCA\OpenCatalogi\Harvest\HarvestRead;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use OCA\OpenRegister\Service\Sync\SourceFetcherRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

require_once __DIR__.'/IntegriqDoubles.php';
require_once __DIR__.'/RecordedSourceHttp.php';

/**
 * The fetcher reads the whole catalogue; the reader keys every dataset by its `@id`.
 */
class DcatJsonLdFetcherTest extends TestCase {

	/**
	 * The feed's address.
	 */
	private const URL = 'https://data.example.nl/catalog.jsonld';

	/**
	 * Skip where OpenRegister's harvest classes are not next to the app.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(SourceFetcherRegistry::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s harvest classes are not next to the app.');
		}

	}//end setUp()

	/**
	 * A container that has none of the asked services.
	 *
	 * @return ContainerInterface
	 */
	private function emptyContainer(): ContainerInterface {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(self::notFound());
		return $container;

	}//end emptyContainer()

	/**
	 * The container's answer for a service that is not installed.
	 *
	 * @return RuntimeException
	 */
	private static function notFound(): RuntimeException {
		return new class('not installed') extends RuntimeException implements NotFoundExceptionInterface {
		};

	}//end notFound()

	/**
	 * The fetcher under test.
	 *
	 * @param ContainerInterface|null $container The container, or one without integriq.
	 *
	 * @return DcatJsonLdFetcher
	 */
	private function fetcher(?ContainerInterface $container=null): DcatJsonLdFetcher {
		return new DcatJsonLdFetcher(
			container: ($container ?? $this->emptyContainer()),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

	}//end fetcher()

	/**
	 * A feed source with the given config.
	 *
	 * @param array<string, mixed> $config The config.
	 *
	 * @return Source
	 */
	private function source(array $config): Source {
		$source = new Source();
		$source->setConfig($config);
		return $source;

	}//end source()

	/**
	 * A feed with a source URL. Validation is off: these tests are about
	 * reading the document; the SHACL check has its own tests below.
	 *
	 * @return Source
	 */
	private function urlSource(): Source {
		return $this->source(config: ['sourceUrl' => self::URL, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001', 'validate' => false]);

	}//end urlSource()

	/**
	 * A feed with a source slug.
	 *
	 * @param string $slug The integriq source.
	 *
	 * @return Source
	 */
	private function slugSource(string $slug='data-overheid'): Source {
		return $this->source(config: ['sourceSlug' => $slug, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001', 'validate' => false]);

	}//end slugSource()

	/**
	 * A guarded client that answers the feed URL once.
	 *
	 * @param string $body   The body.
	 * @param int    $status The status.
	 *
	 * @return HarvestHttpClient
	 */
	private function http(string $body, int $status=200): HarvestHttpClient {
		$http = $this->createMock(originalClassName: HarvestHttpClient::class);
		$http->expects($this->once())->method('get')
			->with(self::URL, $this->arrayHasKey(key: 'Accept'))
			->willReturn(new Response(status: $status, headers: [], body: $body));
		return $http;

	}//end http()

	/**
	 * A guarded client that must not be asked.
	 *
	 * @return HarvestHttpClient
	 */
	private function unusedHttp(): HarvestHttpClient {
		$http = $this->createMock(originalClassName: HarvestHttpClient::class);
		$http->expects($this->never())->method('get');
		return $http;

	}//end unusedHttp()

	/**
	 * A fixture document.
	 *
	 * @param string $name The fixture file.
	 *
	 * @return string
	 */
	private function fixture(string $name): string {
		return (string) file_get_contents(__DIR__.'/../../fixtures/harvest/'.$name);

	}//end fixture()

	/**
	 * A container that answers integriq's connection store and call service with the given doubles.
	 *
	 * @param object $callService The call service double.
	 * @param object|null $store  The connection store double; by default one that knows every slug.
	 *
	 * @return ContainerInterface
	 */
	private function integriq(object $callService, ?object $store=null): ContainerInterface {
		$store     = ($store ?? new IntegriqStoreDouble());
		$notFound  = self::notFound();
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($callService, $store, $notFound): object {
				if ($id === 'OCA\Integriq\Service\CallService') {
					return $callService;
				}

				if ($id === 'OCA\Integriq\Service\ConnectionStore') {
					return $store;
				}

				throw $notFound;
			}
		);
		return $container;

	}//end integriq()

	/**
	 * The type and name are the ones forms list.
	 *
	 * @return void
	 */
	public function testTheTypeAndNameAreTheOnesFormsList(): void {
		$fetcher = $this->fetcher();

		$this->assertSame(expected: 'opencatalogi.dcat-jsonld', actual: $fetcher->getType());
		$this->assertSame(expected: 'DCAT catalogue (JSON-LD)', actual: $fetcher->getDisplayName());
		$this->assertTrue(condition: $fetcher->supports(type: 'opencatalogi.dcat-jsonld'));
		$this->assertFalse(condition: $fetcher->supports(type: 'rest-api'));

	}//end testTheTypeAndNameAreTheOnesFormsList()

	/**
	 * The config needs a catalogue and exactly one of URL and slug.
	 *
	 * @return void
	 */
	public function testTheConfigNeedsACatalogueAndExactlyOneSource(): void {
		$schema = $this->fetcher()->getConfigSchema();

		$this->assertSame(expected: ['targetCatalog'], actual: $schema['required']);
		$this->assertSame(expected: [['required' => ['sourceUrl']], ['required' => ['sourceSlug']]], actual: $schema['oneOf']);
		$this->assertSame(expected: 'uri', actual: $schema['properties']['sourceUrl']['format']);

	}//end testTheConfigNeedsACatalogueAndExactlyOneSource()

	/**
	 * Datasets typed in a graph are items keyed by their `@id`.
	 *
	 * @return void
	 */
	public function testDatasetsInAGraphAreItems(): void {
		$document = (string) json_encode(
			[
				'@graph' => [
					['@id' => 'https://data.example.nl/catalog', '@type' => 'dcat:Catalog'],
					['@id' => 'https://data.example.nl/a', '@type' => 'dcat:Dataset', 'dct:title' => 'A'],
					['@id' => 'https://data.example.nl/b', '@type' => ['dcat:Dataset'], 'dct:title' => 'B'],
					['@id' => 'https://data.example.nl/c', '@type' => 'http://www.w3.org/ns/dcat#Dataset'],
				],
			]
		);

		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $this->http(body: $document));

		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(
			expected: ['https://data.example.nl/a', 'https://data.example.nl/b', 'https://data.example.nl/c'],
			actual: array_keys($batch->items)
		);
		$this->assertSame(expected: 'A', actual: $batch->items['https://data.example.nl/a']['dct:title']);
		$this->assertSame(expected: [], actual: $batch->errors);

	}//end testDatasetsInAGraphAreItems()

	/**
	 * Datasets a catalogue lists are items, typed or not.
	 *
	 * @return void
	 */
	public function testDatasetsUnderTheCatalogueAreItems(): void {
		$document = (string) json_encode(
			[
				'@id' => 'https://data.example.nl/catalog',
				'@type' => 'dcat:Catalog',
				'dcat:dataset' => [
					['@id' => 'https://data.example.nl/a', 'dct:title' => 'A'],
					['@id' => 'https://data.example.nl/b', 'dct:title' => 'B'],
				],
			]
		);

		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $this->http(body: $document));

		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(expected: ['https://data.example.nl/a', 'https://data.example.nl/b'], actual: array_keys($batch->items));

	}//end testDatasetsUnderTheCatalogueAreItems()

	/**
	 * One dataset listed as an object, not a list, is an item.
	 *
	 * @return void
	 */
	public function testASingleListedDatasetIsAnItem(): void {
		$batch = (new DcatDatasetReader())->batchOf(
			document: [
				'@type' => 'Catalog',
				'dataset' => ['@id' => 'https://data.example.nl/only', 'title' => 'Only'],
			]
		);

		$this->assertSame(expected: ['https://data.example.nl/only'], actual: array_keys($batch->items));

	}//end testASingleListedDatasetIsAnItem()

	/**
	 * A catalogue's bare reference to a dataset in the graph counts once.
	 *
	 * @return void
	 */
	public function testABareReferenceIsNotCountedTwice(): void {
		$batch = (new DcatDatasetReader())->batchOf(
			document: [
				'@graph' => [
					['@type' => 'dcat:Catalog', 'dcat:dataset' => [['@id' => 'https://data.example.nl/a']]],
					['@id' => 'https://data.example.nl/a', '@type' => 'dcat:Dataset', 'dct:title' => 'A'],
				],
			]
		);

		$this->assertSame(expected: ['https://data.example.nl/a'], actual: array_keys($batch->items));
		$this->assertSame(expected: 'A', actual: $batch->items['https://data.example.nl/a']['dct:title']);
		$this->assertSame(expected: [], actual: $batch->errors);

	}//end testABareReferenceIsNotCountedTwice()

	/**
	 * A dataset without `@id` is an error naming its title, not an item.
	 *
	 * @return void
	 */
	public function testADatasetWithoutIdIsAnError(): void {
		$batch = (new DcatDatasetReader())->batchOf(
			document: [
				'@type' => 'dcat:Catalog',
				'dcat:dataset' => [
					['@id' => 'https://data.example.nl/a', 'dct:title' => 'A'],
					['@id' => 'https://data.example.nl/b', 'dct:title' => 'B'],
					['dct:title' => ['@value' => 'Zonder id', '@language' => 'nl']],
					['@id' => 'https://data.example.nl/c', 'dct:title' => 'C'],
				],
			]
		);

		$this->assertTrue(condition: $batch->complete);
		$this->assertCount(expectedCount: 3, haystack: $batch->items);
		$this->assertCount(expectedCount: 1, haystack: $batch->errors);
		$this->assertNull(actual: $batch->errors[0]['externalId']);
		$this->assertStringContainsString(needle: '"Zonder id"', haystack: $batch->errors[0]['message']);

	}//end testADatasetWithoutIdIsAnError()

	/**
	 * An untitled dataset without `@id` still says what it is.
	 *
	 * @return void
	 */
	public function testAnUntitledDatasetWithoutIdIsNamedUntitled(): void {
		$batch = (new DcatDatasetReader())->batchOf(document: [['@type' => 'dcat:Dataset', '@id' => '  ']]);

		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertStringContainsString(needle: '(untitled)', haystack: $batch->errors[0]['message']);

	}//end testAnUntitledDatasetWithoutIdIsNamedUntitled()

	/**
	 * The fixture catalogue holds three datasets.
	 *
	 * @return void
	 */
	public function testTheFixtureCatalogueHoldsThreeDatasets(): void {
		$http  = $this->http(body: $this->fixture(name: 'dcat-catalog.jsonld'));
		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $http);

		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(
			expected: [
				'https://data.example.nl/dataset/afvalinzameling',
				'https://data.example.nl/dataset/speelplaatsen',
				'https://data.example.nl/dataset/parkeerzones',
			],
			actual: array_keys($batch->items)
		);
		$this->assertSame(expected: [], actual: $batch->errors);

	}//end testTheFixtureCatalogueHoldsThreeDatasets()

	/**
	 * The second fixture changes one, removes one and has one without `@id`.
	 *
	 * @return void
	 */
	public function testTheSecondFixtureChangesOneRemovesOneAndHasOneWithoutId(): void {
		$http  = $this->http(body: $this->fixture(name: 'dcat-catalog-v2.jsonld'));
		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $http);

		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(
			expected: ['https://data.example.nl/dataset/afvalinzameling', 'https://data.example.nl/dataset/parkeerzones'],
			actual: array_keys($batch->items)
		);
		$this->assertSame(expected: '2026-11-20', actual: $batch->items['https://data.example.nl/dataset/afvalinzameling']['dct:modified']);
		$this->assertCount(expectedCount: 1, haystack: $batch->errors);
		$this->assertStringContainsString(needle: 'Bomenregister', haystack: $batch->errors[0]['message']);

	}//end testTheSecondFixtureChangesOneRemovesOneAndHasOneWithoutId()

	/**
	 * A document that is not JSON gives an incomplete batch with no items.
	 *
	 * @return void
	 */
	public function testAParseErrorIsIncomplete(): void {
		$http  = $this->http(body: '{"@graph": [ not json');
		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $http);

		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertSame(expected: 'The source did not answer with a readable JSON-LD document.', actual: $batch->errors[0]['message']);

	}//end testAParseErrorIsIncomplete()

	/**
	 * An error status gives an incomplete batch naming the status.
	 *
	 * @return void
	 */
	public function testAnErrorStatusIsIncomplete(): void {
		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $this->http(body: 'gone', status: 404));

		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertStringContainsString(needle: 'with status 404.', haystack: $batch->errors[0]['message']);

	}//end testAnErrorStatusIsIncomplete()

	/**
	 * A request that fails gives an incomplete batch with the reason.
	 *
	 * @return void
	 */
	public function testAFetchFailureIsIncomplete(): void {
		$http = $this->createMock(originalClassName: HarvestHttpClient::class);
		$http->method('get')->willThrowException(new RuntimeException(message: 'Harvest request failed after 3 attempts: timeout'));

		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $http);

		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertStringContainsString(needle: 'timeout', haystack: $batch->errors[0]['message']);

	}//end testAFetchFailureIsIncomplete()

	/**
	 * A feed with neither URL nor slug asks nothing and says why.
	 *
	 * @return void
	 */
	public function testAFeedWithoutASourceIsIncomplete(): void {
		$source = $this->source(config: ['targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001']);
		$batch  = $this->fetcher()->gatherItems(source: $source, since: null, http: $this->unusedHttp());

		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: 'The feed names neither a source URL nor a source slug.', actual: $batch->errors[0]['message']);

	}//end testAFeedWithoutASourceIsIncomplete()

	/**
	 * A source slug without integriq says what is missing.
	 *
	 * @return void
	 */
	public function testASourceSlugWithoutIntegriqFailsWithAReason(): void {
		$batch = $this->fetcher()->gatherItems(source: $this->slugSource(), since: null, http: $this->unusedHttp());

		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertSame(expected: 'integriq is not installed, so a source slug cannot be read', actual: $batch->errors[0]['message']);

	}//end testASourceSlugWithoutIntegriqFailsWithAReason()

	/**
	 * A source slug is resolved through integriq's connection store and read through its call service.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
	 */
	public function testASourceSlugIsReadThroughIntegriq(): void {
		$store       = new IntegriqStoreDouble();
		$body        = $this->fixture(name: 'dcat-catalog.jsonld');
		$callService = new IntegriqCallDouble(record: ['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => $body]]);

		$fetcher = $this->fetcher(container: $this->integriq(callService: $callService, store: $store));
		$batch   = $fetcher->gatherItems(source: $this->slugSource(), since: null, http: $this->unusedHttp());

		$this->assertTrue(condition: $batch->complete);
		$this->assertCount(expectedCount: 3, haystack: $batch->items);
		$this->assertSame(expected: ['data-overheid'], actual: $store->asked);
		$this->assertSame(expected: [['source' => 'source:data-overheid', 'endpoint' => '', 'method' => 'GET']], actual: $callService->calls);

	}//end testASourceSlugIsReadThroughIntegriq()

	/**
	 * A body integriq already decoded is read as the document.
	 *
	 * @return void
	 */
	public function testAnIntegriqCallLogResponseIsRead(): void {
		$decoded     = ['@graph' => [['@id' => 'https://data.example.nl/a', '@type' => 'dcat:Dataset']]];
		$callService = new IntegriqCallDouble(record: ['statusCode' => 200, 'response' => ['body' => $decoded]]);

		$fetcher = $this->fetcher(container: $this->integriq(callService: $callService));
		$batch   = $fetcher->gatherItems(source: $this->slugSource(slug: 's'), since: null, http: $this->unusedHttp());

		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(expected: ['https://data.example.nl/a'], actual: array_keys($batch->items));

	}//end testAnIntegriqCallLogResponseIsRead()

	/**
	 * An error status, an unknown slug, or a log without a body is an incomplete run that says why.
	 *
	 * @return void
	 */
	public function testAnUnreadableIntegriqAnswerIsIncomplete(): void {
		$cases = [
			'answered with status 502' => [new IntegriqCallDouble(record: ['statusCode' => 502, 'response' => ['body' => 'Bad gateway']]), null],
			'cannot read for source s' => [new IntegriqCallDouble(record: ['statusCode' => 200]), null],
			'integriq has no source "s"' => [new IntegriqCallDouble(record: []), new IntegriqStoreDouble(known: false)],
		];

		foreach ($cases as $reason => [$callService, $store]) {
			$fetcher = $this->fetcher(container: $this->integriq(callService: $callService, store: $store));
			$batch   = $fetcher->gatherItems(source: $this->slugSource(slug: 's'), since: null, http: $this->unusedHttp());

			$this->assertFalse(condition: $batch->complete, message: $reason);
			$this->assertStringContainsString(needle: $reason, haystack: $batch->errors[0]['message']);
		}

	}//end testAnUnreadableIntegriqAnswerIsIncomplete()

	/**
	 * A batch fetcher refuses the per-item questions.
	 *
	 * @return void
	 */
	public function testItIsNeverAskedForAnIdListOrOneItem(): void {
		$fetcher = $this->fetcher();

		try {
			$fetcher->gather(source: $this->urlSource());
			$this->fail(message: 'gather() must refuse');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(needle: 'gatherItems', haystack: $e->getMessage());
		}

		$this->expectException(exception: RuntimeException::class);
		$fetcher->fetch(source: $this->urlSource(), externalId: 'https://data.example.nl/a');

	}//end testItIsNeverAskedForAnIdListOrOneItem()

	/**
	 * A run over the SHACL fixture with validation on (the default), and an extra shape URL when given.
	 *
	 * @param array<string, mixed>                                              $config Extra feed config.
	 * @param array<string, array{0: int, 1: array<string, string>, 2: string}> $pages  Extra recorded pages.
	 *
	 * @return \OCA\OpenRegister\Service\Sync\HarvestBatch
	 */
	private function validatedBatch(array $config=[], array $pages=[]): object {
		$recorded = new RecordedSourceHttp(pages: array_merge([self::URL => [200, [], 'dcat-catalog-shacl.jsonld']], $pages));
		$source   = $this->source(config: array_merge(['sourceUrl' => self::URL, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001'], $config));

		return $this->fetcher()->gatherItems(source: $source, since: null, http: $recorded->client(test: $this));

	}//end validatedBatch()

	/**
	 * Of three datasets one has no `dct:title`: two are items, the third is an
	 * error by its `@id` with the path and the message, and the run is
	 * incomplete so nothing is tombstoned.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function testAViolatingDatasetIsAnErrorAndTheRunIsIncomplete(): void {
		$batch = $this->validatedBatch();

		$this->assertSame(
			expected: ['https://data.example.nl/dataset/afvalinzameling', 'https://data.example.nl/dataset/parkeerzones'],
			actual: array_keys($batch->items)
		);
		$this->assertSame(
			expected: [['externalId' => 'https://data.example.nl/dataset/speelplaatsen', 'message' => 'dct:title: Less than 1 values']],
			actual: $batch->errors
		);
		$this->assertFalse(condition: $batch->complete);

	}//end testAViolatingDatasetIsAnErrorAndTheRunIsIncomplete()

	/**
	 * `validate: false` harvests every dataset and keeps the run complete.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function testValidateFalseSkipsTheShape(): void {
		$batch = $this->validatedBatch(config: ['validate' => false]);

		$this->assertCount(expectedCount: 3, haystack: $batch->items);
		$this->assertSame(expected: [], actual: $batch->errors);
		$this->assertTrue(condition: $batch->complete);

	}//end testValidateFalseSkipsTheShape()

	/**
	 * A shape at `shapeUrl` applies beside DCAT-AP-NL, with its own message.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function testAShapeUrlAddsItsShapes(): void {
		$shape = '@prefix sh: <http://www.w3.org/ns/shacl#> . @prefix dcat: <http://www.w3.org/ns/dcat#> .'
			.' <urn:shape:keywords> a sh:NodeShape ; sh:targetClass dcat:Dataset ;'
			.' sh:property [ sh:path dcat:keyword ; sh:minCount 1 ; sh:message "Every dataset of this municipality has a keyword"@en ] .';
		$batch = $this->validatedBatch(
			config: ['shapeUrl' => 'https://shapes.example.nl/gemeente.ttl'],
			pages: ['https://shapes.example.nl/gemeente.ttl' => [200, ['Content-Type' => 'text/turtle'], $shape]]
		);

		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertContains(
			needle: [
				'externalId' => 'https://data.example.nl/dataset/afvalinzameling',
				'message' => 'dcat:keyword: Every dataset of this municipality has a keyword',
			],
			haystack: $batch->errors
		);
		$this->assertFalse(condition: $batch->complete);

	}//end testAShapeUrlAddsItsShapes()

	/**
	 * A shape URL the guarded client cannot read is one error, and DCAT-AP-NL still applies.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function testAShapeUrlThatCannotBeReadIsAnErrorNotACrash(): void {
		$batch = $this->validatedBatch(config: ['shapeUrl' => 'https://shapes.example.nl/gone.ttl']);

		$this->assertSame(
			expected: ['https://data.example.nl/dataset/afvalinzameling', 'https://data.example.nl/dataset/parkeerzones'],
			actual: array_keys($batch->items)
		);
		$this->assertNull(actual: $batch->errors[0]['externalId']);
		$this->assertStringContainsString(
			needle: 'The shape at https://shapes.example.nl/gone.ttl could not be read',
			haystack: $batch->errors[0]['message']
		);
		$this->assertCount(expectedCount: 2, haystack: $batch->errors);

	}//end testAShapeUrlThatCannotBeReadIsAnErrorNotACrash()

	/**
	 * The config schema offers the extra shape and the switch.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function testTheConfigOffersTheShapeAndTheSwitch(): void {
		$properties = $this->fetcher()->getConfigSchema()['properties'];

		$this->assertSame(expected: 'uri', actual: $properties['shapeUrl']['format']);
		$this->assertSame(
			expected: ['type' => 'boolean', 'default' => true],
			actual: array_intersect_key($properties['validate'], ['type' => 1, 'default' => 1])
		);

	}//end testTheConfigOffersTheShapeAndTheSwitch()

	/**
	 * A catalogue in expanded JSON-LD (full IRIs and `@value` objects, as
	 * CKAN's DCAT plugin writes it) is handed over with its compact form
	 * under its own keys, so the mapping reads `dct:title` as text.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-5.3
	 */
	public function testAnExpandedDocumentIsHandedOverInCompactForm(): void {
		$http  = $this->http(body: $this->fixture(name: 'dcat-catalog-expanded.jsonld'));
		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $http);
		$item  = $batch->items['https://data.example.ie/dataset/office-areas'];

		$this->assertSame(expected: ['https://data.example.ie/dataset/office-areas'], actual: array_keys($batch->items));
		$this->assertSame(expected: 'Main Office Areas', actual: $item['dct:title']);
		$this->assertSame(expected: 'Areas served by each main office.', actual: $item['dct:description']);
		$this->assertSame(expected: ['offices', 'areas'], actual: $item['dcat:keyword']);
		$this->assertSame(expected: ['@id' => 'https://data.example.ie/organization/fisheries'], actual: $item['dct:publisher']);
		$this->assertSame(expected: [['@language' => 'en', '@value' => 'Main Office Areas']], actual: $item['http://purl.org/dc/terms/title']);

	}//end testAnExpandedDocumentIsHandedOverInCompactForm()

	/**
	 * A compact document keeps its own values; the compact form only adds
	 * the keys it lacks.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-5.3
	 */
	public function testACompactDocumentKeepsItsOwnValues(): void {
		$http  = $this->http(body: $this->fixture(name: 'dcat-catalog.jsonld'));
		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $http);
		$item  = $batch->items['https://data.example.nl/dataset/afvalinzameling'];

		$this->assertSame(expected: 'Afvalinzameling', actual: $item['dct:title']);
		$this->assertSame(expected: ['afval', 'wijken'], actual: $item['dcat:keyword']);
		$this->assertSame(expected: 'dcat:Dataset', actual: $item['@type']);

	}//end testACompactDocumentKeepsItsOwnValues()

	/**
	 * Every page is asked for with the harvester's own User-Agent, not
	 * Guzzle's bare default, which some sites refuse with a 403.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-3.1
	 */
	public function testThePageIsAskedForWithTheHarvestersUserAgent(): void {
		$http = $this->createMock(originalClassName: HarvestHttpClient::class);
		$http->expects($this->once())->method('get')
			->with(
				self::URL,
				$this->callback(callback: static fn (array $headers): bool => ($headers['User-Agent'] ?? null) === HarvestRead::USER_AGENT)
			)
			->willReturn(new Response(status: 200, headers: [], body: $this->fixture(name: 'dcat-catalog.jsonld')));

		$batch = $this->fetcher()->gatherItems(source: $this->urlSource(), since: null, http: $http);

		$this->assertCount(expectedCount: 3, haystack: $batch->items);

	}//end testThePageIsAskedForWithTheHarvestersUserAgent()

	/**
	 * The source URL description the paged base would show is the one the config schema shows.
	 *
	 * @return void
	 */
	public function testTheSourceUrlDescriptionMatchesTheConfigSchema(): void {
		$fetcher = $this->fetcher();
		$method  = new \ReflectionMethod(objectOrMethod: $fetcher, method: 'sourceUrlDescription');

		$this->assertSame(
			expected: $fetcher->getConfigSchema()['properties']['sourceUrl']['description'],
			actual: $method->invoke($fetcher)
		);

	}//end testTheSourceUrlDescriptionMatchesTheConfigSchema()
}//end class
