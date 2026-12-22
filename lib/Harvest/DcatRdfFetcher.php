<?php

/**
 * Reads a DCAT catalogue published as Turtle or RDF/XML for OpenRegister's harvest.
 *
 * Reads the document a feed points at in one request, parses it with EasyRdf
 * (Turtle or RDF/XML, by the answer's media type, the feed's `format`, or
 * the document's first character), and hands back every `dcat:Dataset` as
 * the same compact node the JSON-LD fetcher returns, keyed by its IRI. A
 * dataset without an IRI is reported and left out. A catalogue is always
 * read whole; a document that cannot be fetched or parsed is an incomplete
 * run, so OpenRegister tombstones nothing.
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use EasyRdf\Graph;
use RuntimeException;

/**
 * The `opencatalogi.dcat-rdf` source fetcher.
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */
class DcatRdfFetcher extends PagedBatchFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.dcat-rdf';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'DCAT catalogue (Turtle or RDF/XML)';

	/**
	 * The serialisations a feed may name, as EasyRdf calls them.
	 *
	 * @var array<int, string>
	 */
	public const FORMATS = ['turtle', 'rdfxml'];

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The address of the DCAT catalogue in Turtle or RDF/XML.';
	}//end sourceUrlDescription()

	/**
	 * The serialisation a feed may fix when its source labels it wrongly, and
	 * the SHACL check's switch and extra shape.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	protected function extraConfigProperties(): array {
		return [
			'format' => [
				'type' => 'string',
				'enum' => self::FORMATS,
				'title' => 'Serialisation',
				'description' => 'turtle or rdfxml; read from the answer when left empty.',
			],
			...(new DatasetShapeCheck())->configProperties(),
		];
	}//end extraConfigProperties()

	/**
	 * Read and parse the catalogue, and collect its datasets by IRI. Each
	 * dataset is checked against the SHACL shapes first; a refused one is an
	 * error on the run, which is then incomplete, so OpenRegister tombstones
	 * nothing it did not see.
	 *
	 * @param HarvestRead $read The run; a catalogue is always read whole.
	 *
	 * @return bool True when the whole catalogue was read and no dataset was refused.
	 *
	 * @throws RuntimeException When the document cannot be read or parsed.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.2
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	protected function readSource(HarvestRead $read): bool {
		$url      = $read->sourceUrl();
		$response = $read->page(url: $url, accept: 'text/turtle, application/rdf+xml;q=0.9');
		$body     = (string) $response->getBody();
		$format   = $this->formatOf(read: $read, answer: ['contentType' => $response->getHeaderLine('Content-Type'), 'body' => $body]);

		$graph = $this->parseGraph(body: $body, format: $format, url: $url);

		$index   = $graph->toRdfPhp();
		$found   = (new RdfDatasetNodes())->datasetsOf(index: $index);
		$refused = $this->collectDatasets(read: $read, index: $index, found: $found);

		for ($blank = 0; $blank < $found['withoutIri']; $blank++) {
			$read->collected->skip(externalId: null, message: 'A dataset without an IRI was skipped.');
		}

		return ($refused === false);
	}//end readSource()

	/**
	 * Parse the body of an answer into a graph.
	 *
	 * @param string $body   The answer body.
	 * @param string $format The RDF format of the body.
	 * @param string $url    The source URL, as the base of relative IRIs.
	 *
	 * @return Graph The parsed graph.
	 *
	 * @throws RuntimeException When the body is not readable in its format.
	 */
	private function parseGraph(string $body, string $format, string $url): Graph {
		$graph = new Graph();
		try {
			if ($format === 'rdfxml') {
				// EasyRdf's own RDF/XML parser fails on PHP 8.4; see RdfXmlParser.
				(new RdfXmlParser())->parse($graph, $body, $format, $url);
			}

			if ($format !== 'rdfxml') {
				$graph->parse($body, $format, $url);
			}
		} catch (\Throwable $e) {
			throw new RuntimeException('The source did not answer ' . $url . ' with readable ' . $format . ': ' . $e->getMessage(), 0, $e);
		}

		return $graph;
	}//end parseGraph()

	/**
	 * Add the datasets of a graph that pass the shape check to the read.
	 *
	 * @param HarvestRead $read  The read collecting the datasets.
	 * @param array       $index The graph as an RDF/PHP index.
	 * @param array       $found The datasets found in the index.
	 *
	 * @return bool True when the shape check refused at least one dataset.
	 */
	private function collectDatasets(HarvestRead $read, array $index, array $found): bool {
		$check   = (new DatasetShapeCheck())->forRead(read: $read);
		$refused = false;
		foreach ($found['datasets'] as $iri => $dataset) {
			if ($check->refuses(externalId: (string) $iri, violations: $check->violationsOf(index: $index, focus: (string) $iri)) === true) {
				$refused = true;
				continue;
			}

			$read->collected->add(externalId: (string) $iri, item: $dataset);
		}

		return $refused;
	}//end collectDatasets()


	/**
	 * The serialisation to parse: the feed's, else the answer's media type, else the first character.
	 *
	 * @param HarvestRead                              $read   The run.
	 * @param array{contentType: string, body: string} $answer The answer's Content-Type and the document.
	 *
	 * @return string turtle or rdfxml.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.2
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function formatOf(HarvestRead $read, array $answer): string {
		['contentType' => $contentType, 'body' => $body] = $answer;
		$format = $read->config(key: 'format');
		if (in_array($format, self::FORMATS, true) === true) {
			return $format;
		}

		return ($this->formatOfMediaType(contentType: $contentType) ?? $this->formatOfBody(body: $body));
	}//end formatOf()

	/**
	 * The serialisation the answer's media type names, if it names one.
	 *
	 * @param string $contentType The answer's Content-Type.
	 *
	 * @return string|null rdfxml, turtle, or null when the media type names neither.
	 */
	private function formatOfMediaType(string $contentType): ?string {
		$type = strtolower($contentType);
		if (str_contains($type, 'rdf+xml') === true) {
			return 'rdfxml';
		}

		if (str_contains($type, 'turtle') === true) {
			return 'turtle';
		}

		return null;
	}//end formatOfMediaType()

	/**
	 * The serialisation guessed from the first character: an XML tag is RDF/XML, anything else Turtle.
	 *
	 * @param string $body The document.
	 *
	 * @return string rdfxml or turtle.
	 */
	private function formatOfBody(string $body): string {
		$start = ltrim($body);
		if (str_starts_with($start, '<') === true && str_starts_with($start, '<http') === false) {
			return 'rdfxml';
		}

		return 'turtle';
	}//end formatOfBody()
}//end class
