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

		$index = $this->parseIndex(body: $body, format: $format, url: $url);

		return ($this->collectDatasets(read: $read, index: $index) === false);
	}//end readSource()

	/**
	 * Parse the answer into EasyRdf's plain-array graph index.
	 *
	 * @param string $body   The response body.
	 * @param string $format The detected RDF format.
	 * @param string $url    The source URL, the base for relative IRIs.
	 *
	 * @return array<string, mixed> The graph as an RDF/PHP index.
	 *
	 * @throws RuntimeException When the body is not readable in that format.
	 */
	private function parseIndex(string $body, string $format, string $url): array {
		$graph = new Graph();
		try {
			$this->parseInto(graph: $graph, body: $body, format: $format, url: $url);
		} catch (\Throwable $e) {
			throw new RuntimeException('The source did not answer ' . $url . ' with readable ' . $format . ': ' . $e->getMessage(), 0, $e);
		}

		return $graph->toRdfPhp();
	}//end parseIndex()

	/**
	 * Parse the body into the graph with the parser for its format.
	 *
	 * @param Graph  $graph  The graph to fill.
	 * @param string $body   The response body.
	 * @param string $format The detected RDF format.
	 * @param string $url    The source URL, the base for relative IRIs.
	 *
	 * @return void
	 */
	private function parseInto(Graph $graph, string $body, string $format, string $url): void {
		if ($format === 'rdfxml') {
			// EasyRdf's own RDF/XML parser fails on PHP 8.4; see RdfXmlParser.
			(new RdfXmlParser())->parse($graph, $body, $format, $url);
			return;
		}

		$graph->parse($body, $format, $url);
	}//end parseInto()

	/**
	 * Collect every dataset that passes the shape check; skip the ones without an IRI.
	 *
	 * @param HarvestRead         $read  The read in progress.
	 * @param array<string,mixed> $index The graph index.
	 *
	 * @return bool True when at least one dataset was refused.
	 */
	private function collectDatasets(HarvestRead $read, array $index): bool {
		$found   = (new RdfDatasetNodes())->datasetsOf(index: $index);
		$check   = (new DatasetShapeCheck())->forRead(read: $read);
		$refused = false;
		foreach ($found['datasets'] as $iri => $dataset) {
			if ($check->refuses(externalId: (string) $iri, violations: $check->violationsOf(index: $index, focus: (string) $iri)) === true) {
				$refused = true;
				continue;
			}

			$read->collected->add(externalId: (string) $iri, item: $dataset);
		}

		$this->skipBlankDatasets(read: $read, count: $found['withoutIri']);

		return $refused;
	}//end collectDatasets()

	/**
	 * Record one skip per dataset that has no IRI to collect it under.
	 *
	 * @param HarvestRead $read  The read in progress.
	 * @param int         $count How many datasets had no IRI.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function skipBlankDatasets(HarvestRead $read, int $count): void {
		for ($blank = 0; $blank < $count; $blank++) {
			$read->collected->skip(externalId: null, message: 'A dataset without an IRI was skipped.');
		}
	}//end skipBlankDatasets()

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
		$format = $read->config(key: 'format');
		if (in_array($format, self::FORMATS, true) === true) {
			return $format;
		}

		if (str_contains(strtolower($answer['contentType']), 'rdf+xml') === true) {
			return 'rdfxml';
		}

		if (str_contains(strtolower($answer['contentType']), 'turtle') === false
			&& str_starts_with(ltrim($answer['body']), '<') === true && str_starts_with(ltrim($answer['body']), '<http') === false
		) {
			return 'rdfxml';
		}

		return 'turtle';
	}//end formatOf()
}//end class
