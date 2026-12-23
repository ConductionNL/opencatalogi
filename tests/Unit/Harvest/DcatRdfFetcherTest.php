<?php

/**
 * Tests for the DCAT catalogue fetcher of Turtle and RDF/XML.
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
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use OCA\OpenCatalogi\Harvest\DcatRdfFetcher;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/RecordedSourceHttp.php';

/**
 * A catalogue in Turtle and the same catalogue in RDF/XML give the same dataset nodes.
 */
class DcatRdfFetcherTest extends TestCase {

	/**
	 * The catalogue.
	 */
	private const URL = 'https://data.example.nl/catalog';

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
	 * A feed on the catalogue, validation off unless the config switches it on.
	 *
	 * @param array<string, mixed> $config Extra config.
	 *
	 * @return Source
	 */
	private static function source(array $config=[]): Source {
		$source = new Source();
		$source->setConfig(
			array_merge(['sourceUrl' => self::URL, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001', 'validate' => false], $config)
		);
		return $source;

	}//end source()

	/**
	 * The batch the fetcher gives for one recorded answer.
	 *
	 * @param string               $fixture     The fixture file, or a body.
	 * @param string               $contentType The answer's media type.
	 * @param array<string, mixed> $config      Extra feed config.
	 *
	 * @return \OCA\OpenRegister\Service\Sync\HarvestBatch
	 */
	private function batch(string $fixture, string $contentType, array $config=[]): object {
		$recorded = new RecordedSourceHttp(pages: [self::URL => [200, ['Content-Type' => $contentType], $fixture]]);
		$fetcher  = new DcatRdfFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class));

		return $fetcher->gatherItems(source: self::source(config: $config), since: null, http: $recorded->client(test: $this));

	}//end batch()

	/**
	 * The type and name forms list.
	 *
	 * @return void
	 */
	public function testTheTypeAndNameAreListed(): void {
		$fetcher = new DcatRdfFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class));

		$this->assertSame(expected: 'opencatalogi.dcat-rdf', actual: $fetcher->getType());
		$this->assertSame(expected: ['turtle', 'rdfxml'], actual: $fetcher->getConfigSchema()['properties']['format']['enum']);

	}//end testTheTypeAndNameAreListed()

	/**
	 * Turtle and RDF/XML give the same three datasets, keyed by IRI, in the JSON-LD fetcher's node shape.
	 *
	 * @return void
	 */
	public function testTurtleAndRdfXmlGiveTheSameItems(): void {
		$turtle = $this->batch(fixture: 'dcat-catalog.ttl', contentType: 'text/turtle');
		$rdfXml = $this->batch(fixture: 'dcat-catalog.rdf', contentType: 'application/rdf+xml');

		$expected = [
			'https://data.example.nl/dataset/afvalinzameling',
			'https://data.example.nl/dataset/speelplaatsen',
			'https://data.example.nl/dataset/parkeerzones',
		];
		$turtleIds = array_keys($turtle->items);
		$rdfXmlIds = array_keys($rdfXml->items);
		sort($turtleIds);
		sort($rdfXmlIds);
		sort($expected);
		$this->assertSame(expected: $expected, actual: $turtleIds);
		$this->assertSame(expected: $expected, actual: $rdfXmlIds);
		foreach ($expected as $iri) {
			$this->assertEquals(expected: $turtle->items[$iri], actual: $rdfXml->items[$iri], message: $iri);
		}

		$waste = $turtle->items['https://data.example.nl/dataset/afvalinzameling'];
		$this->assertSame(expected: 'https://data.example.nl/dataset/afvalinzameling', actual: $waste['@id']);
		$this->assertSame(expected: 'dcat:Dataset', actual: $waste['@type']);
		$this->assertSame(expected: 'Afvalinzameling', actual: $waste['dct:title']);
		$this->assertSame(expected: 'Ophaaldagen per wijk.', actual: $waste['dct:description']);
		$this->assertEqualsCanonicalizing(expected: ['afval', 'wijken'], actual: $waste['dcat:keyword']);
		$this->assertSame(expected: '2026-09-01', actual: $waste['dct:modified']);
		$this->assertSame(expected: 'Gemeente Zuiddrecht', actual: $waste['dct:publisher']['foaf:name']);

		foreach ([$turtle, $rdfXml] as $batch) {
			$this->assertTrue(condition: $batch->complete);
			$this->assertSame(expected: [['externalId' => null, 'message' => 'A dataset without an IRI was skipped.']], actual: $batch->errors);
		}

	}//end testTurtleAndRdfXmlGiveTheSameItems()

	/**
	 * Without a telling media type the first character decides, and the feed's format wins over both.
	 *
	 * @return void
	 */
	public function testTheSerialisationIsReadFromTheAnswerOrTheFeed(): void {
		$this->assertCount(expectedCount: 3, haystack: $this->batch(fixture: 'dcat-catalog.rdf', contentType: 'text/plain')->items);
		$this->assertCount(expectedCount: 3, haystack: $this->batch(fixture: 'dcat-catalog.ttl', contentType: 'application/octet-stream')->items);

		$forced = $this->batch(fixture: 'dcat-catalog.ttl', contentType: 'application/rdf+xml', config: ['format' => 'turtle']);
		$this->assertCount(expectedCount: 3, haystack: $forced->items);

	}//end testTheSerialisationIsReadFromTheAnswerOrTheFeed()

	/**
	 * A Turtle document that opens with an IRI: a Turtle media type says Turtle although
	 * the first character is '<', and without one an opening '<http' still reads as Turtle.
	 *
	 * @return void
	 */
	public function testATurtleDocumentOpeningWithAnIriIsReadAsTurtle(): void {
		$turtle = (string) file_get_contents(filename: __DIR__.'/../../fixtures/harvest/dcat-catalog.ttl');

		$urnFirst = $this->batch(fixture: "<urn:x:note> <urn:x:says> \"first\" .\n".$turtle, contentType: 'text/turtle; charset=utf-8');
		$this->assertCount(expectedCount: 3, haystack: $urnFirst->items);

		$opening   = "<https://data.example.nl/note> <https://data.example.nl/says> \"first\" .\n";
		$httpFirst = $this->batch(fixture: $opening.$turtle, contentType: 'text/plain');
		$this->assertCount(expectedCount: 3, haystack: $httpFirst->items);

	}//end testATurtleDocumentOpeningWithAnIriIsReadAsTurtle()

	/**
	 * A document that does not parse is an incomplete run that says so.
	 *
	 * @return void
	 */
	public function testAnUnparseableDocumentIsIncomplete(): void {
		$batch = $this->batch(fixture: '@prefix dcat: <http://www.w3.org/ns/dcat#> . <a> dcat:x "unterminated', contentType: 'text/turtle');

		$this->assertFalse(condition: $batch->complete);
		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertStringContainsString(needle: 'readable turtle', haystack: $batch->errors[0]['message']);

	}//end testAnUnparseableDocumentIsIncomplete()

	/**
	 * With validation on, the Turtle fixture's datasets miss DCAT-AP-NL's
	 * mandatory properties: none is an item, each is an error by IRI, and the
	 * run is incomplete. `shapeUrl` and `validate` are in the config schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function testAViolatingDatasetIsRefusedByIri(): void {
		$batch = $this->batch(fixture: 'dcat-catalog.ttl', contentType: 'text/turtle', config: ['validate' => true]);

		$this->assertSame(expected: [], actual: $batch->items);
		$this->assertFalse(condition: $batch->complete);
		$this->assertContains(
			needle: [
				'externalId' => 'https://data.example.nl/dataset/parkeerzones',
				'message' => 'dct:publisher: Minimally 1 values are expected for publisher',
			],
			haystack: $batch->errors
		);
		$this->assertNotContains(
			needle: [
				'externalId' => 'https://data.example.nl/dataset/afvalinzameling',
				'message' => 'dct:publisher: Minimally 1 values are expected for publisher',
			],
			haystack: $batch->errors
		);

		$schema = (new DcatRdfFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class)))->getConfigSchema();
		$this->assertArrayHasKey(key: 'shapeUrl', array: $schema['properties']);
		$this->assertArrayHasKey(key: 'validate', array: $schema['properties']);

	}//end testAViolatingDatasetIsRefusedByIri()
}//end class
