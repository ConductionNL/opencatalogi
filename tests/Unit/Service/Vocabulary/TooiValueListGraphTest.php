<?php

/**
 * Tests for the TOOI download to import-graph rewrite (REQ-WVC-002).
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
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

namespace Unit\Service\Vocabulary;

use InvalidArgumentException;
use OCA\OpenCatalogi\Service\Vocabulary\TooiValueListGraph;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The rewrite on the four recorded TOOI downloads.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
 */
#[CoversClass(TooiValueListGraph::class)]
class TooiValueListGraphTest extends TestCase {

	/**
	 * A recorded download, decoded.
	 *
	 * @param string $file The fixture name.
	 *
	 * @return mixed
	 */
	private static function recorded(string $file): mixed {
		return json_decode((string)file_get_contents(__DIR__ . '/../../../fixtures/tooi/' . $file), true);
	}//end recorded()

	/**
	 * A schema-based list keeps its own scheme node, retyped to a single type.
	 *
	 * @return void
	 */
	public function testASchemeBasedListKeepsItsScheme(): void {
		$scheme = 'https://identifier.overheid.nl/tooi/def/thes/xtrn/taal';
		$built = (new TooiValueListGraph())->build(decoded: self::recorded(file: 'scw_talen_1.json'), schemeUri: $scheme);

		$graph = $built['jsonLd']['@graph'];
		$this->assertSame(expected: $scheme, actual: $graph[0]['@id']);
		$this->assertSame(expected: 'http://www.w3.org/2004/02/skos/core#ConceptScheme', actual: $graph[0]['@type']);
		$this->assertCount(expectedCount: 27, haystack: $built['conceptUris']);
		foreach (array_slice($graph, 1) as $node) {
			$this->assertSame(expected: 'http://www.w3.org/2004/02/skos/core#Concept', actual: $node['@type']);
			$this->assertSame(expected: [['@id' => $scheme]], actual: $node['http://www.w3.org/2004/02/skos/core#inScheme']);
		}
	}//end testASchemeBasedListKeepsItsScheme()

	/**
	 * A collection-based list has its list node as the scheme and drops grouping concepts.
	 *
	 * @return void
	 */
	public function testACollectionBasedListBecomesAScheme(): void {
		$scheme = 'https://identifier.overheid.nl/tooi/set/ccw_plooi_documentsoorten';
		$built = (new TooiValueListGraph())->build(decoded: self::recorded(file: 'ccw_plooi_documentsoorten_7.json'), schemeUri: $scheme);

		$graph = $built['jsonLd']['@graph'];
		$this->assertSame(expected: $scheme, actual: $graph[0]['@id']);
		$this->assertSame(expected: 'http://www.w3.org/2004/02/skos/core#ConceptScheme', actual: $graph[0]['@type']);
		$this->assertCount(expectedCount: 91, haystack: $built['conceptUris']);
		foreach ($built['conceptUris'] as $uri) {
			$this->assertStringStartsWith(prefix: 'https://identifier.overheid.nl/tooi/def/thes/kern/c_', string: $uri, message: 'no grouping concept');
		}

		$handelingen = (new TooiValueListGraph())->build(
			decoded: self::recorded(file: 'ccw_plooi_documenthandelingen_2.json'),
			schemeUri: 'https://identifier.overheid.nl/tooi/set/ccw_plooi_documenthandelingen'
		);
		$this->assertCount(expectedCount: 3, haystack: $handelingen['conceptUris'], message: 'ontvangst, vaststelling, ondertekening');
		$this->assertSame(
			expected: [['@value' => '2']],
			actual: $handelingen['jsonLd']['@graph'][0]['http://www.w3.org/2002/07/owl#versionInfo'],
			message: 'a change note in versionInfo is not a version: the list number is'
		);
	}//end testACollectionBasedListBecomesAScheme()

	/**
	 * OpenRegister's own node reader sees one scheme and concepts in the rewritten graph.
	 *
	 * @return void
	 */
	public function testOpenRegistersReaderSeesTheSchemeAndTheConcepts(): void {
		$reader = 'OCA\\OpenRegister\\Service\\SkosNodeReader';
		if (class_exists($reader) === false) {
			$this->markTestSkipped(message: 'OpenRegister is not beside the app, so its SkosNodeReader cannot be loaded.');
		}

		$built = (new TooiValueListGraph())->build(
			decoded: self::recorded(file: 'scw_woo_informatiecategorieen_4.json'),
			schemeUri: 'https://identifier.overheid.nl/tooi/def/thes/kern/wooInformatiecategorieen'
		);
		$skos = new $reader();
		$types = array_map(static fn (array $node): string => $skos->localName(iriOrPrefixed: (string)$node['@type']), $built['jsonLd']['@graph']);
		$this->assertSame(expected: ['ConceptScheme'], actual: array_values(array_unique(array_slice($types, 0, 1))));
		$this->assertSame(expected: ['Concept'], actual: array_values(array_unique(array_slice($types, 1))));
		$advies = $this->nodeOf(graph: $built['jsonLd']['@graph'], id: 'c_99a836c7');
		$labels = $skos->langMap(value: $skos->findPredicate(node: $advies, localName: 'prefLabel'));
		$this->assertSame(expected: 'advies', actual: $labels['nl'], message: 'the Dutch label reads through the expanded literal');
	}//end testOpenRegistersReaderSeesTheSchemeAndTheConcepts()

	/**
	 * A download without a scheme or a concept is refused.
	 *
	 * @return void
	 */
	public function testADownloadWithoutSchemeOrConceptIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$thing = ['@id' => 'https://example.test/x', '@type' => ['https://example.test/Thing']];
		(new TooiValueListGraph())->build(decoded: [$thing], schemeUri: 'https://example.test/s');
	}//end testADownloadWithoutSchemeOrConceptIsRefused()

	/**
	 * A download that is no node list is refused.
	 *
	 * @return void
	 */
	public function testADownloadThatIsNoNodeListIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		(new TooiValueListGraph())->build(decoded: ['title' => 'maintenance'], schemeUri: 'https://example.test/s');
	}//end testADownloadThatIsNoNodeListIsRefused()

	/**
	 * A node of the graph by its local id.
	 *
	 * @param array<int, array<string, mixed>> $graph The graph.
	 * @param string                           $id    The local id.
	 *
	 * @return array<string, mixed>
	 */
	private function nodeOf(array $graph, string $id): array {
		foreach ($graph as $node) {
			if (str_ends_with((string)$node['@id'], $id) === true) {
				return $node;
			}
		}

		$this->fail(message: 'no node ' . $id);
	}//end nodeOf()

	/**
	 * An organisation register becomes a scheme of its current organisations, named and coded.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function testAnOrganisationRegisterBecomesASchemeOfCurrentOrganisations(): void {
		$scheme = 'https://identifier.overheid.nl/tooi/set/rwc_waterschappen_compleet';
		$built = (new TooiValueListGraph())->build(decoded: self::recorded(file: 'rwc_waterschappen_compleet_2.json'), schemeUri: $scheme);

		$graph = $built['jsonLd']['@graph'];
		$this->assertSame(expected: $scheme, actual: $graph[0]['@id']);
		$this->assertSame(expected: 'http://www.w3.org/2004/02/skos/core#ConceptScheme', actual: $graph[0]['@type']);
		$this->assertCount(expectedCount: 21, haystack: $built['conceptUris']);
		$this->assertContains(needle: 'https://identifier.overheid.nl/tooi/id/waterschap/ws0152', haystack: $built['conceptUris']);
		$ended = 'https://identifier.overheid.nl/tooi/id/waterschap/ws0151';
		$this->assertNotContains(needle: $ended, haystack: $built['conceptUris'], message: 'An organisation with an end date is left out.');

		$byId = array_column(array_slice($graph, 1), null, '@id');
		$rijnEnIJssel = $byId['https://identifier.overheid.nl/tooi/id/waterschap/ws0152'];
		$this->assertSame(expected: 'http://www.w3.org/2004/02/skos/core#Concept', actual: $rijnEnIJssel['@type']);
		$label = $rijnEnIJssel['http://www.w3.org/2004/02/skos/core#prefLabel'];
		$this->assertSame(expected: [['@value' => 'waterschap Rijn en IJssel', '@language' => 'nl']], actual: $label);
		$this->assertSame(expected: [['@value' => 'ws0152']], actual: $rijnEnIJssel['http://www.w3.org/2004/02/skos/core#notation']);
		$this->assertSame(expected: [['@id' => $scheme]], actual: $rijnEnIJssel['http://www.w3.org/2004/02/skos/core#inScheme']);
	}//end testAnOrganisationRegisterBecomesASchemeOfCurrentOrganisations()

	/**
	 * A wrapped graph with a single-string scheme type; an organisation without a preferred name takes its label.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function testAWrappedGraphAndAnOrganisationKnownByItsLabel(): void {
		$ont = 'https://identifier.overheid.nl/tooi/def/ont/';
		$decoded = ['@graph' => [
			['@id' => 'https://example.test/list/4', '@type' => 'http://www.w3.org/2004/02/skos/core#ConceptScheme'],
			['@id' => 'https://example.test/org/1', $ont.'organisatiecode' => [['@value' => 'gm0001']], 'http://www.w3.org/2000/01/rdf-schema#label' => [['@value' => ' Gemeente Een ']]],
			['@id' => 'https://example.test/org/2', '@type' => 42, $ont.'organisatiecode' => [['@value' => ['gm0002']]], 'http://www.w3.org/2000/01/rdf-schema#label' => [['@value' => 'Gemeente Twee']]],
		]];

		$built = (new TooiValueListGraph())->build(decoded: $decoded, schemeUri: 'https://example.test/s');

		$this->assertSame(expected: ['https://example.test/org/1'], actual: $built['conceptUris']);
		$graph = $built['jsonLd']['@graph'];
		$this->assertSame(expected: [['@value' => '4']], actual: $graph[0]['http://www.w3.org/2002/07/owl#versionInfo']);
		$this->assertSame(expected: [['@value' => 'Gemeente Een', '@language' => 'nl']], actual: $graph[1]['http://www.w3.org/2004/02/skos/core#prefLabel']);
		$this->assertSame(expected: [['@value' => 'gm0001']], actual: $graph[1]['http://www.w3.org/2004/02/skos/core#notation']);
	}//end testAWrappedGraphAndAnOrganisationKnownByItsLabel()

	/**
	 * A download with a scheme but no concept is refused, naming the scheme.
	 *
	 * @return void
	 */
	public function testADownloadWithASchemeButNoConceptIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'The download of https://example.test/s holds no concept.');

		(new TooiValueListGraph())->build(decoded: [['@id' => 'https://example.test/list', '@type' => ['http://www.w3.org/2004/02/skos/core#ConceptScheme']]], schemeUri: 'https://example.test/s');
	}//end testADownloadWithASchemeButNoConceptIsRefused()
}//end class
