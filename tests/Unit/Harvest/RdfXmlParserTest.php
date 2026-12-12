<?php

/**
 * Unit tests for RdfXmlParser: RDF/XML parses on PHP 8.3 and 8.4.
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

use EasyRdf\Graph;
use OCA\OpenCatalogi\Harvest\RdfXmlParser;
use PHPUnit\Framework\TestCase;

/**
 * RDF/XML parses on every supported PHP version (EasyRdf's own parser fails on 8.4).
 */
class RdfXmlParserTest extends TestCase {

	/**
	 * A dataset with a title and a nested blank node is read whole.
	 *
	 * @return void
	 */
	public function testReadsADatasetFromRdfXml(): void {
		$xml = '<?xml version="1.0"?>'
			. '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:dcat="http://www.w3.org/ns/dcat#" xmlns:dct="http://purl.org/dc/terms/">'
			. '<dcat:Dataset rdf:about="https://example.org/ds/1"><dct:title xml:lang="nl">Bomen</dct:title>'
			. '<dcat:contactPoint><rdf:Description><dct:title>Team</dct:title></rdf:Description></dcat:contactPoint>'
			. '</dcat:Dataset></rdf:RDF>';

		$graph = new Graph();
		$count = (new RdfXmlParser())->parse($graph, $xml, 'rdfxml', 'https://example.org/');

		$this->assertSame(expected: 4, actual: $count);
		$index   = $graph->toRdfPhp();
		$dataset = $index['https://example.org/ds/1'];
		$this->assertSame(
			expected: [['type' => 'literal', 'value' => 'Bomen', 'lang' => 'nl']],
			actual: $dataset['http://purl.org/dc/terms/title']
		);
		$this->assertSame(expected: 'http://www.w3.org/ns/dcat#Dataset', actual: $dataset['http://www.w3.org/1999/02/22-rdf-syntax-ns#type'][0]['value']);
		$this->assertSame(expected: 'bnode', actual: $dataset['http://www.w3.org/ns/dcat#contactPoint'][0]['type']);

	}//end testReadsADatasetFromRdfXml()
}//end class
