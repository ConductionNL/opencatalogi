<?php

/**
 * Unit tests for DcatInstanceDocument.
 *
 * Covers the instance-level DCAT document: one catalog node per slugged catalog,
 * the root node that lists them, the DONL harvest-source terms and the meta block.
 *
 * @category Test
 * @package  Unit\Service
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
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatInstanceDocument;
use OCA\OpenCatalogi\Service\DcatMappingService;
use OCA\OpenCatalogi\Service\InstanceSettings;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DcatInstanceDocument.
 */
class DcatInstanceDocumentTest extends TestCase {

	private DcatMappingService|MockObject $mapping;

	private InstanceSettings|MockObject $instance;

	/**
	 * Build the document with a mapping service and settings that answer from `$config`.
	 *
	 * @param array<string,string> $config Configured values by key.
	 *
	 * @return DcatInstanceDocument
	 */
	private function document(array $config=[]): DcatInstanceDocument {
		$this->mapping  = $this->createMock(DcatMappingService::class);
		$this->instance = $this->createMock(InstanceSettings::class);
		$this->instance->method('baseUrl')->willReturn('https://cloud.example.nl');
		$this->instance->method('stringValue')->willReturnCallback(
			static fn (string $key, string $default): string => ($config[$key] ?? $default)
		);
		$this->mapping->method('context')->willReturn(['dcat' => 'http://www.w3.org/ns/dcat#']);

		return new DcatInstanceDocument(mappingService: $this->mapping, instance: $this->instance);
	}//end document()

	/**
	 * The endpoint closure used by the tests.
	 *
	 * @return \Closure
	 */
	private function endpoint(): \Closure {
		return static fn (string $slug): string => 'https://cloud.example.nl/dcat/'.$slug;
	}//end endpoint()

	/**
	 * Every slugged catalog becomes a node and is listed on the root node.
	 *
	 * @return void
	 */
	public function testListsEverySluggedCatalogOnTheRootNode(): void {
		$document = $this->document();
		$this->mapping->method('licenceNode')->willReturn(null);
		$this->mapping->method('buildPublisher')->willReturn(null);

		$result = $document->build(
			[
				'catalogs'     => [['slug' => 'a', 'title' => 'Alpha'], ['slug' => 'b']],
				'organisation' => null,
				'endpointUrl'  => $this->endpoint(),
			]
		);

		$this->assertSame(['dcat' => 'http://www.w3.org/ns/dcat#'], $result['@context']);
		$this->assertCount(3, $result['@graph']);
		$root = $result['@graph'][0];
		$this->assertSame('https://cloud.example.nl/apps/opencatalogi/api/dcat', $root['@id']);
		$this->assertSame('dcat:Catalog', $root['@type']);
		$this->assertSame('OpenCatalogi', $root['dct:title']);
		$this->assertSame(['@id' => 'https://cloud.example.nl'], $root['foaf:homepage']);
		$this->assertSame(
			[['@id' => 'https://cloud.example.nl/dcat/a'], ['@id' => 'https://cloud.example.nl/dcat/b']],
			$root['dcat:catalog']
		);
		$this->assertSame('Alpha', $result['@graph'][1]['dct:title']);
		$this->assertSame('b', $result['@graph'][2]['dct:title'], 'a catalog without a title is titled by its slug');
		$this->assertSame(['@id' => 'https://cloud.example.nl/dcat/a'], $result['@graph'][1]['foaf:homepage']);
	}//end testListsEverySluggedCatalogOnTheRootNode()

	/**
	 * A catalog without a slug has no endpoint, so it gets no node.
	 *
	 * @return void
	 */
	public function testSkipsCatalogsWithoutSlug(): void {
		$document = $this->document();
		$this->mapping->method('licenceNode')->willReturn(null);
		$this->mapping->method('buildPublisher')->willReturn(null);

		$result = $document->build(
			['catalogs' => [['title' => 'No slug'], ['slug' => '']], 'organisation' => null, 'endpointUrl' => $this->endpoint()]
		);

		$this->assertCount(1, $result['@graph']);
		$this->assertSame([], $result['@graph'][0]['dcat:catalog']);
		$this->assertSame(0, $result['_meta']['count']);
	}//end testSkipsCatalogsWithoutSlug()

	/**
	 * The meta block counts the catalog nodes and carries an etag derived from that count.
	 *
	 * @return void
	 */
	public function testMetaBlockCountsCatalogNodes(): void {
		$document = $this->document();
		$this->mapping->method('licenceNode')->willReturn(null);
		$this->mapping->method('buildPublisher')->willReturn(null);

		$result = $document->build(
			['catalogs' => [['slug' => 'a'], ['slug' => 'b']], 'organisation' => null, 'endpointUrl' => $this->endpoint()]
		);

		$this->assertSame(2, $result['_meta']['count']);
		$this->assertFalse($result['_meta']['hasNext']);
		$this->assertSame('"'.md5('instance:2').'"', $result['_meta']['etag']);
		$this->assertStringEndsWith(' GMT', $result['_meta']['lastModified']);
	}//end testMetaBlockCountsCatalogNodes()

	/**
	 * Configured title, homepage, publisher, licence and contact point reach the root node.
	 *
	 * @return void
	 */
	public function testRootNodeCarriesConfiguredTerms(): void {
		$document = $this->document(
			[
				'dcat_instance_title'    => 'Catalogus Baarn',
				'dcat_instance_homepage' => 'https://baarn.example.nl',
				'dcat_contact_point'     => 'Team Open Data',
				'dcat_publisher_name'    => 'Gemeente Baarn',
				'dcat_publisher_uri'     => 'https://baarn.example.nl/org',
				'dcat_default_license'   => 'https://licence.example/x',
			]
		);
		$organisation = ['name' => 'Org'];
		$publisher    = ['@type' => 'foaf:Agent', 'foaf:name' => 'Gemeente Baarn'];

		$this->mapping->expects($this->once())->method('buildPublisher')->with(
			$organisation,
			['publisherName' => 'Gemeente Baarn', 'publisherUri' => 'https://baarn.example.nl/org']
		)->willReturn($publisher);
		$this->mapping->expects($this->once())->method('licenceNode')->with(value: 'https://licence.example/x')
			->willReturn(['@id' => 'https://licence.example/x']);

		$root = $document->build(['catalogs' => [], 'organisation' => $organisation, 'endpointUrl' => $this->endpoint()])['@graph'][0];

		$this->assertSame('Catalogus Baarn', $root['dct:title']);
		$this->assertSame(['@id' => 'https://baarn.example.nl'], $root['foaf:homepage']);
		$this->assertSame($publisher, $root['dct:publisher']);
		$this->assertSame(['@id' => 'https://licence.example/x'], $root['dct:license']);
		$this->assertSame(['@type' => 'vcard:Organization', 'vcard:fn' => 'Team Open Data'], $root['dcat:contactPoint']);
	}//end testRootNodeCarriesConfiguredTerms()

	/**
	 * A term that resolves to null (no publisher, unknown licence, no contact point) is left off the root node.
	 *
	 * @return void
	 */
	public function testOmitsTermsThatResolveToNothing(): void {
		$document = $this->document();
		$this->mapping->method('licenceNode')->willReturn(null);
		$this->mapping->method('buildPublisher')->willReturn(null);

		$root = $document->build(['catalogs' => [], 'organisation' => null, 'endpointUrl' => $this->endpoint()])['@graph'][0];

		$this->assertArrayNotHasKey('dct:publisher', $root);
		$this->assertArrayNotHasKey('dct:license', $root);
		$this->assertArrayNotHasKey('dcat:contactPoint', $root);
	}//end testOmitsTermsThatResolveToNothing()

	/**
	 * Without configuration the licence defaults to the CC0 public domain dedication.
	 *
	 * @return void
	 */
	public function testLicenceDefaultsToPublicDomain(): void {
		$document = $this->document();
		$this->mapping->method('buildPublisher')->willReturn(null);
		$this->mapping->expects($this->once())->method('licenceNode')
			->with(value: 'http://creativecommons.org/publicdomain/zero/1.0/')->willReturn(null);

		$document->build(['catalogs' => [], 'organisation' => null, 'endpointUrl' => $this->endpoint()]);
	}//end testLicenceDefaultsToPublicDomain()
}//end class
