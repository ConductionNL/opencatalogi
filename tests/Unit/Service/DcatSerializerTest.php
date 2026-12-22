<?php

/**
 * Unit tests for DcatSerializer.
 *
 * Pure serialization tests: content negotiation (Accept + ?format=), 406 on
 * unsupported formats, and identical graph across JSON-LD / Turtle / RDF-XML.
 * No Nextcloud bootstrap required.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatSerializer;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DcatSerializer.
 */
class DcatSerializerTest extends TestCase {

	private DcatSerializer $serializer;

	protected function setUp(): void {
		$this->serializer = new DcatSerializer();
	}

	private function sampleDocument(): array {
		return [
			'@context' => [
				'dcat' => 'http://www.w3.org/ns/dcat#',
				'dct' => 'http://purl.org/dc/terms/',
				'foaf' => 'http://xmlns.com/foaf/0.1/',
			],
			'@graph' => [
				[
					'@id' => 'https://host/api/catalogs/woo/dcat',
					'@type' => 'dcat:Catalog',
					'dct:title' => 'WOO besluiten',
					'dcat:dataset' => [['@id' => 'https://host/api/woo/u1'], ['@id' => 'https://host/api/woo/u2']],
				],
				[
					'@id' => 'https://host/api/woo/u1',
					'@type' => 'dcat:Dataset',
					'dct:title' => 'Dataset one',
					'dct:publisher' => ['@type' => 'foaf:Agent', 'foaf:name' => 'Gemeente Tilburg'],
					'dcat:keyword' => ['a', 'b'],
				],
				[
					'@id' => 'https://host/api/woo/u2',
					'@type' => 'dcat:Dataset',
					'dct:title' => 'Dataset two',
				],
			],
		];
	}

	public function testNegotiateDefaultsToJsonLd(): void {
		$this->assertSame('jsonld', $this->serializer->negotiate(null, null));
		$this->assertSame('jsonld', $this->serializer->negotiate(null, '*/*'));
		$this->assertSame('jsonld', $this->serializer->negotiate(null, 'application/ld+json'));
	}

	public function testNegotiateTurtleViaAccept(): void {
		$this->assertSame('turtle', $this->serializer->negotiate(null, 'text/turtle'));
	}

	public function testNegotiateRdfXmlViaAccept(): void {
		$this->assertSame('rdfxml', $this->serializer->negotiate(null, 'application/rdf+xml'));
	}

	public function testFormatQueryParameterOverridesAccept(): void {
		$this->assertSame('rdfxml', $this->serializer->negotiate('rdfxml', '*/*'));
		$this->assertSame('turtle', $this->serializer->negotiate('ttl', 'application/ld+json'));
	}

	public function testUnsupportedFormatReturnsNull(): void {
		$this->assertNull($this->serializer->negotiate('excel', '*/*'));
		$this->assertNull($this->serializer->negotiate(null, 'application/vnd.ms-excel'));
	}

	public function testJsonLdRoundTrips(): void {
		$json = $this->serializer->serialize($this->sampleDocument(), 'jsonld');
		$decoded = json_decode($json, true);
		$this->assertSame($this->sampleDocument(), $decoded);
		$this->assertCount(3, $decoded['@graph']);
	}

	public function testTurtleContainsSameDatasetCount(): void {
		$turtle = $this->serializer->serialize($this->sampleDocument(), 'turtle');
		$this->assertStringContainsString('@prefix dcat: <http://www.w3.org/ns/dcat#> .', $turtle);
		$this->assertSame(2, substr_count($turtle, 'dcat:Dataset'));
		$this->assertSame(1, substr_count($turtle, 'dcat:Catalog'));
		$this->assertStringContainsString('"Gemeente Tilburg"', $turtle);
	}

	public function testRdfXmlContainsSameDatasetCount(): void {
		$xml = $this->serializer->serialize($this->sampleDocument(), 'rdfxml');
		$this->assertStringContainsString('<?xml version="1.0"', $xml);
		$this->assertSame(2, substr_count($xml, '>dcat:Dataset<'));
		// RDF/XML must be well-formed.
		$loaded = simplexml_load_string($xml);
		$this->assertNotFalse($loaded);
	}

	public function testAllSerializationsExpressSameNodes(): void {
		$document = $this->sampleDocument();
		$nodes = $this->serializer->graphNodes($document);
		$this->assertCount(3, $nodes);

		$jsonld = $this->serializer->serialize($document, 'jsonld');
		$turtle = $this->serializer->serialize($document, 'turtle');
		$rdfxml = $this->serializer->serialize($document, 'rdfxml');

		foreach (['https://host/api/woo/u1', 'https://host/api/woo/u2', 'https://host/api/catalogs/woo/dcat'] as $iri) {
			$this->assertStringContainsString($iri, $jsonld);
			$this->assertStringContainsString($iri, $turtle);
			$this->assertStringContainsString($iri, $rdfxml);
		}
	}

	public function testFormatsConstantListsThreeSerializations(): void {
		$this->assertSame(['jsonld', 'turtle', 'rdfxml'], array_keys(DcatSerializer::FORMATS));
		$this->assertSame('application/ld+json', DcatSerializer::FORMATS['jsonld']);
	}

	/**
	 * A language-tagged literal is written with its tag in Turtle and with
	 * xml:lang in RDF/XML, once per language (publication-translations REQ-PTR-002).
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testALanguageTaggedLiteralKeepsItsLanguage(): void {
		$document = [
			'@context' => ['dct' => 'http://purl.org/dc/terms/', 'dcat' => 'http://www.w3.org/ns/dcat#'],
			'@graph' => [
				[
					'@id' => 'https://host/d/1',
					'@type' => 'dcat:Dataset',
					'dct:title' => [['@value' => 'Jaarverslag', '@language' => 'nl'], ['@value' => 'Annual "report"', '@language' => 'en']],
				],
			],
		];

		$turtle = $this->serializer->toTurtle($document);
		$this->assertStringContainsString('dct:title "Jaarverslag"@nl , "Annual \"report\""@en', $turtle);

		$xml = $this->serializer->toRdfXml($document);
		$this->assertStringContainsString('<dct:title xml:lang="nl">Jaarverslag</dct:title>', $xml);
		$this->assertStringContainsString('<dct:title xml:lang="en">Annual &quot;report&quot;</dct:title>', $xml);
		$this->assertStringNotContainsString('@value', $xml);
	}

	public function testALanguageTaggedLiteralKeepsItsLanguageInEveryFormat(): void {
		$document = [
			'@context' => ['dcat' => 'http://www.w3.org/ns/dcat#', 'dct' => 'http://purl.org/dc/terms/'],
			'@graph' => [
				[
					'@id' => 'https://host/api/woo/u1',
					'@type' => 'dcat:Dataset',
					'dct:abstract' => ['@value' => 'U kreeg "geen" vergunning & bezwaar.', '@language' => 'nl'],
				],
			],
		];

		$this->assertStringContainsString('dct:abstract "U kreeg \\"geen\\" vergunning & bezwaar."@nl', $this->serializer->toTurtle($document));
		$xml = $this->serializer->toRdfXml($document);
		$this->assertStringContainsString('<dct:abstract xml:lang="nl">U kreeg &quot;geen&quot; vergunning &amp; bezwaar.</dct:abstract>', $xml);
		// Every context prefix is declared on the root element.
		$this->assertStringContainsString('xmlns:dcat="http://www.w3.org/ns/dcat#" xmlns:dct="http://purl.org/dc/terms/">', $xml);
		$this->assertStringContainsString('"@language": "nl"', $this->serializer->toJsonLd($document));
	}


	/**
	 * A document json_encode() cannot encode serialises as an empty JSON-LD object.
	 *
	 * @return void
	 */
	public function testUnencodableDocumentSerialisesAsEmptyObject(): void {
		$this->assertSame('{}', $this->serializer->toJsonLd(['title' => "\xB1\x31"]));
	}

	/**
	 * A bare node document (no @graph) is one node, without its @context.
	 *
	 * @return void
	 */
	public function testBareNodeDocumentIsOneNodeWithoutContext(): void {
		$nodes = $this->serializer->graphNodes(['@context' => ['dct' => 'http://purl.org/dc/terms/'], '@id' => 'https://x/1', 'dct:title' => 'T']);

		$this->assertSame([['@id' => 'https://x/1', 'dct:title' => 'T']], $nodes);
	}

	/**
	 * Turtle renders scalars, booleans, lists, empty lists and an id-only node.
	 *
	 * @return void
	 */
	public function testTurtleRendersScalarsListsAndAnIdOnlyNode(): void {
		$turtle = $this->serializer->toTurtle([
			'@context' => ['ex' => 'https://ex/'],
			'@graph' => [
				['@id' => 'https://x/empty'],
				[
					'@id' => 'https://x/full',
					'ex:count' => 3,
					'ex:ratio' => 1.5,
					'ex:open' => true,
					'ex:closed' => false,
					'ex:tags' => ['a', 'b'],
					'ex:none' => [],
					'ex:label' => ['@value' => 'Hallo', '@language' => 'not a tag!'],
				],
			],
		]);

		$this->assertStringContainsString('<https://x/empty> .', $turtle);
		$this->assertStringContainsString('ex:count 3 ;', $turtle);
		$this->assertStringContainsString('ex:ratio 1.5 ;', $turtle);
		$this->assertStringContainsString('ex:open true ;', $turtle);
		$this->assertStringContainsString('ex:closed false ;', $turtle);
		$this->assertStringContainsString('ex:tags "a" , "b" ;', $turtle);
		$this->assertStringContainsString('ex:none  ;', $turtle);
		$this->assertStringContainsString('ex:label "Hallo" .', $turtle);
	}

	/**
	 * RDF/XML renders a value object that is not a strict language literal as a literal element.
	 *
	 * @return void
	 */
	public function testRdfXmlRendersALooseValueObjectAsALiteral(): void {
		$xml = $this->serializer->toRdfXml([
			'@context' => ['ex' => 'https://ex/'],
			'@graph' => [[
				'@id' => 'https://x/1',
				'ex:upper' => ['@value' => 'Hello', '@language' => 'EN'],
				'ex:plain' => ['@value' => 'Bare'],
			]],
		]);

		$this->assertStringContainsString('<ex:upper xml:lang="EN">Hello</ex:upper>', $xml);
		$this->assertStringContainsString('<ex:plain>Bare</ex:plain>', $xml);
	}
}
