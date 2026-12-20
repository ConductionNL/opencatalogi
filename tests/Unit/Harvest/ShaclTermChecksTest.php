<?php

/**
 * Tests for the SHACL constraints checked on one value: node kind, datatype, sh:in, pattern and length.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use EasyRdf\Graph;
use OCA\OpenCatalogi\Harvest\ShaclShapes;
use OCA\OpenCatalogi\Harvest\ShaclTermChecks;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Harvest\ShaclTermChecks
 * @uses \OCA\OpenCatalogi\Harvest\ShaclShapes
 */
class ShaclTermChecksTest extends TestCase {

	private const SHAPE = 'https://shapes.example.nl/S';

	/**
	 * The checks over one property shape, written as Turtle.
	 *
	 * @param string $body The shape's constraints.
	 *
	 * @return ShaclTermChecks
	 */
	private static function checks(string $body): ShaclTermChecks {
		$graph = new Graph();
		$graph->parse(
			'@prefix sh: <http://www.w3.org/ns/shacl#> . @prefix xsd: <http://www.w3.org/2001/XMLSchema#> . <' . self::SHAPE . '> ' . $body . ' .',
			'turtle'
		);

		return new ShaclTermChecks(shapes: new ShaclShapes(index: $graph->toRdfPhp()));
	}//end checks()

	/**
	 * A literal.
	 *
	 * @param string $value The text.
	 * @param array<string, string> $more A datatype or language.
	 *
	 * @return array<string, string>
	 */
	private static function literal(string $value, array $more = []): array {
		return ['type' => 'literal', 'value' => $value] + $more;
	}//end literal()

	/**
	 * A value of the wrong node kind is named by the compact kind; the right kind passes.
	 *
	 * @return void
	 */
	public function testNodeKind(): void {
		$checks = self::checks('sh:nodeKind sh:IRI');

		$this->assertSame(['Value does not have node kind sh:IRI'], $checks->failures(shape: self::SHAPE, term: self::literal('x')));
		$this->assertSame([], $checks->failures(shape: self::SHAPE, term: ['type' => 'uri', 'value' => 'https://x.nl']));
		$this->assertSame([], self::checks('sh:nodeKind sh:BlankNodeOrIRI')->failures(shape: self::SHAPE, term: ['type' => 'bnode', 'value' => '_:b1']));
	}//end testNodeKind()

	/**
	 * A plain literal is xsd:string, a tagged one rdf:langString, a typed one its datatype; a non-literal has none.
	 *
	 * @return void
	 */
	public function testDatatype(): void {
		$string = self::checks('sh:datatype xsd:string');
		$this->assertSame([], $string->failures(shape: self::SHAPE, term: self::literal('Bomen')));
		$this->assertSame(['Value does not have datatype xsd:string'], $string->failures(shape: self::SHAPE, term: self::literal('Bomen', ['lang' => 'nl'])));
		$this->assertSame(['Value does not have datatype xsd:string'], $string->failures(shape: self::SHAPE, term: ['type' => 'uri', 'value' => 'https://x.nl']));

		$lang = self::checks('sh:datatype <http://www.w3.org/1999/02/22-rdf-syntax-ns#langString>');
		$this->assertSame([], $lang->failures(shape: self::SHAPE, term: self::literal('Bomen', ['lang' => 'nl'])));

		$date = self::checks('sh:datatype xsd:date');
		$this->assertSame([], $date->failures(shape: self::SHAPE, term: self::literal('2026-09-01', ['datatype' => 'http://www.w3.org/2001/XMLSchema#date'])));
	}//end testDatatype()

	/**
	 * A value must equal one list member in both kind and text.
	 *
	 * @return void
	 */
	public function testIn(): void {
		$checks = self::checks('sh:in ( "open" <https://x.nl/closed> )');

		$this->assertSame([], $checks->failures(shape: self::SHAPE, term: self::literal('open')));
		$this->assertSame([], $checks->failures(shape: self::SHAPE, term: ['type' => 'uri', 'value' => 'https://x.nl/closed']));
		$this->assertSame(['Value is not in the allowed list'], $checks->failures(shape: self::SHAPE, term: self::literal('https://x.nl/closed')));
		$this->assertSame(['Value is not in the allowed list'], $checks->failures(shape: self::SHAPE, term: self::literal('shut')));
	}//end testIn()

	/**
	 * A pattern is a Unicode regular expression with slashes allowed; a blank node or a broken pattern never matches.
	 *
	 * @return void
	 */
	public function testPattern(): void {
		$checks = self::checks('sh:pattern "^https://[a-z.]+/ä"');

		$this->assertSame([], $checks->failures(shape: self::SHAPE, term: self::literal('https://data.nl/ä')));
		$this->assertSame(['Value does not match the pattern ^https://[a-z.]+/ä'], $checks->failures(shape: self::SHAPE, term: self::literal('http://data.nl/ä')));
		$this->assertCount(1, $checks->failures(shape: self::SHAPE, term: ['type' => 'bnode', 'value' => 'https://data.nl/ä']));
		$this->assertSame(['Value does not match the pattern ([a-z'], self::checks('sh:pattern "([a-z"')->failures(shape: self::SHAPE, term: self::literal('abc')));
	}//end testPattern()

	/**
	 * Length counts characters, not bytes, and names the bound it breaks.
	 *
	 * @return void
	 */
	public function testLength(): void {
		$checks = self::checks('sh:minLength 2 ; sh:maxLength 4');

		$this->assertSame([], $checks->failures(shape: self::SHAPE, term: self::literal('éé')));
		$this->assertSame([], $checks->failures(shape: self::SHAPE, term: self::literal('éééé')));
		$this->assertSame(['Value is shorter than 2 characters'], $checks->failures(shape: self::SHAPE, term: self::literal('é')));
		$this->assertSame(['Value is longer than 4 characters'], $checks->failures(shape: self::SHAPE, term: self::literal('ééééé')));
	}//end testLength()

	/**
	 * A shape without constraints accepts anything, and failures of several kinds are all reported.
	 *
	 * @return void
	 */
	public function testNoConstraintsAndSeveralFailures(): void {
		$this->assertSame([], self::checks('sh:name "x"')->failures(shape: self::SHAPE, term: ['type' => 'bnode', 'value' => '_:b']));

		$failures = self::checks('sh:nodeKind sh:IRI ; sh:minLength 10')->failures(shape: self::SHAPE, term: self::literal('kort'));
		$this->assertSame(['Value does not have node kind sh:IRI', 'Value is shorter than 10 characters'], $failures);
	}//end testNoConstraintsAndSeveralFailures()
}//end class
