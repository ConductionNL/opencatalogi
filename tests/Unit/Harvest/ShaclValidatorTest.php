<?php

/**
 * Tests for the SHACL validator and the JSON-LD index it reads.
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
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use EasyRdf\Graph;
use OCA\OpenCatalogi\Harvest\JsonLdNodeIndex;
use OCA\OpenCatalogi\Harvest\ShaclValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A valid and an invalid dataset against the bundled shapes, the SHACL Core
 * constraints one by one on a small shape, and the JSON-LD index.
 */
class ShaclValidatorTest extends TestCase {

	/**
	 * The RDF namespace, for lists written out with IRIs.
	 */
	private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

	/**
	 * The prefixes the Turtle in these tests uses.
	 */
	private const PREFIXES = '@prefix sh: <http://www.w3.org/ns/shacl#> . @prefix dcat: <http://www.w3.org/ns/dcat#> .'
		.' @prefix dct: <http://purl.org/dc/terms/> . @prefix xsd: <http://www.w3.org/2001/XMLSchema#> .'
		.' @prefix vcard: <http://www.w3.org/2006/vcard/ns#> . ';

	/**
	 * A dataset that meets DCAT-AP 3.0.0 and DCAT-AP-NL 3.0.
	 */
	private const VALID = '<https://data.example.nl/d/1> a dcat:Dataset ; dct:title "Bomen"@nl ; dct:description "Alle bomen." ;'
		.' dct:identifier "bomen" ; dct:accessRights <http://publications.europa.eu/resource/authority/access-right/PUBLIC> ;'
		.' dcat:contactPoint [ a vcard:Organization ; vcard:fn "Team open data" ] ; dct:creator <https://data.example.nl/org> ;'
		.' dct:publisher <https://data.example.nl/org> ; dcat:theme <http://standaarden.overheid.nl/owms/terms/Natuur_(thema)> ;'
		.' dct:modified "2026-09-01"^^xsd:date . ';

	/**
	 * An RDF index of Turtle.
	 *
	 * @param string $turtle The data, after the prefixes.
	 *
	 * @return array<string, array<string, array<int, array<string, mixed>>>>
	 */
	private static function index(string $turtle): array {
		$graph = new Graph();
		$graph->parse(self::PREFIXES.$turtle, 'turtle');
		return $graph->toRdfPhp();

	}//end index()

	/**
	 * The bundled validator with one more shape on dcat:Dataset.
	 *
	 * @param string $property The property shape's body.
	 *
	 * @return ShaclValidator
	 */
	private static function withProperty(string $property): ShaclValidator {
		return (new ShaclValidator())->withShapes(
			turtle: self::PREFIXES.'<urn:test:shape> a sh:NodeShape ; sh:targetClass dcat:Dataset ; sh:property [ '.$property.' ] .',
			name: 'test'
		);

	}//end withProperty()

	/**
	 * A complete dataset conforms to the bundled shapes.
	 *
	 * @return void
	 */
	public function testACompleteDatasetConforms(): void {
		$violations = (new ShaclValidator())->violations(index: self::index(turtle: self::VALID), focus: 'https://data.example.nl/d/1');

		$this->assertSame(expected: [], actual: $violations);

	}//end testACompleteDatasetConforms()

	/**
	 * A dataset without a title and with two publishers names both, by path.
	 *
	 * @return void
	 */
	public function testAnIncompleteDatasetNamesEachPathAndMessage(): void {
		$turtle = str_replace(
			['dct:title "Bomen"@nl ;', 'dct:publisher <https://data.example.nl/org> ;'],
			['', 'dct:publisher <https://data.example.nl/org>, <https://data.example.nl/org2> ;'],
			self::VALID
		);

		$violations = (new ShaclValidator())->violations(index: self::index(turtle: $turtle), focus: 'https://data.example.nl/d/1');

		$this->assertSame(expected: ['dct:publisher: More than 1 values', 'dct:title: Less than 1 values'], actual: $violations);

	}//end testAnIncompleteDatasetNamesEachPathAndMessage()

	/**
	 * A node kind and a datatype are judged per value.
	 *
	 * @return void
	 */
	public function testNodeKindAndDatatypeAreJudgedPerValue(): void {
		$turtle = str_replace('dct:identifier "bomen" ;', 'dct:identifier <https://data.example.nl/id/bomen> ;', self::VALID);
		$this->assertSame(
			expected: ['dct:identifier: Value does not have node kind sh:Literal'],
			actual: (new ShaclValidator())->violations(index: self::index(turtle: $turtle), focus: 'https://data.example.nl/d/1')
		);

		$validator = self::withProperty(property: 'sh:path dct:modified ; sh:datatype xsd:dateTime');
		$this->assertSame(
			expected: ['dct:modified: Value does not have datatype xsd:dateTime'],
			actual: $validator->violations(index: self::index(turtle: self::VALID), focus: 'https://data.example.nl/d/1')
		);

	}//end testNodeKindAndDatatypeAreJudgedPerValue()

	/**
	 * `sh:node` over a shape with `sh:xone`, as DCAT-AP-NL's temporal literal is written.
	 *
	 * @return void
	 */
	public function testANodeShapeWithExactlyOneOfIsFollowed(): void {
		$validator = (new ShaclValidator())->withShapes(
			turtle: self::PREFIXES.'<urn:test:temporal> a sh:NodeShape ; sh:xone ( [ sh:datatype xsd:date ] [ sh:datatype xsd:dateTime ] ) .'
				.' <urn:test:shape> a sh:NodeShape ; sh:targetClass dcat:Dataset ;'
				.' sh:property [ sh:path dct:modified ; sh:node <urn:test:temporal> ; sh:message "A date is expected"@en, "Een datum"@nl ] .',
			name: 'test'
		);

		$this->assertSame(expected: [], actual: $validator->violations(index: self::index(turtle: self::VALID), focus: 'https://data.example.nl/d/1'));

		$turtle = str_replace('"2026-09-01"^^xsd:date', '"september"', self::VALID);
		$this->assertSame(
			expected: ['dct:modified: A date is expected'],
			actual: $validator->violations(index: self::index(turtle: $turtle), focus: 'https://data.example.nl/d/1')
		);

	}//end testANodeShapeWithExactlyOneOfIsFollowed()

	/**
	 * `sh:in`, `sh:pattern` and the lengths.
	 *
	 * @return void
	 */
	public function testListPatternAndLengthAreJudged(): void {
		$index = self::index(turtle: self::VALID);
		$focus = 'https://data.example.nl/d/1';

		$this->assertSame(
			expected: ['dct:identifier: Value is not in the allowed list'],
			actual: self::withProperty(property: 'sh:path dct:identifier ; sh:in ( "bomen-1" "bomen-2" )')->violations(index: $index, focus: $focus)
		);
		$allowed = self::withProperty(property: 'sh:path dct:identifier ; sh:in ( "bomen" )');
		$this->assertSame(expected: [], actual: $allowed->violations(index: $index, focus: $focus));
		$this->assertSame(
			expected: ['dct:identifier: Value does not match the pattern ^[0-9]+$'],
			actual: self::withProperty(property: 'sh:path dct:identifier ; sh:pattern "^[0-9]+$"')->violations(index: $index, focus: $focus)
		);
		$this->assertSame(
			expected: ['dct:identifier: Value is shorter than 6 characters', 'dct:identifier: Value is longer than 2 characters'],
			actual: self::withProperty(property: 'sh:path dct:identifier ; sh:minLength 6 ; sh:maxLength 2')->violations(index: $index, focus: $focus)
		);

	}//end testListPatternAndLengthAreJudged()

	/**
	 * A warning, a deactivated shape and a complex path do not refuse a dataset.
	 *
	 * @return void
	 */
	public function testWarningsDeactivatedShapesAndComplexPathsDoNotBlock(): void {
		$index = self::index(turtle: self::VALID);
		$focus = 'https://data.example.nl/d/1';

		$properties = [
			'sh:path dcat:keyword ; sh:minCount 1 ; sh:severity sh:Warning',
			'sh:path dcat:keyword ; sh:minCount 1 ; sh:deactivated true',
			'sh:path ( dcat:distribution dcat:accessURL ) ; sh:minCount 1',
		];
		foreach ($properties as $property) {
			$this->assertSame(expected: [], actual: self::withProperty(property: $property)->violations(index: $index, focus: $focus));
		}

	}//end testWarningsDeactivatedShapesAndComplexPathsDoNotBlock()

	/**
	 * A range (`sh:class`) is not judged: the publisher IRI is not described in the document.
	 *
	 * @return void
	 */
	public function testAClassConstraintIsNotJudged(): void {
		$validator = self::withProperty(property: 'sh:path dct:publisher ; sh:class <http://xmlns.com/foaf/0.1/Agent>');

		$this->assertSame(expected: [], actual: $validator->violations(index: self::index(turtle: self::VALID), focus: 'https://data.example.nl/d/1'));

	}//end testAClassConstraintIsNotJudged()

	/**
	 * Shapes that are not Turtle are refused with where they came from.
	 *
	 * @return void
	 */
	public function testUnreadableShapesAreRefused(): void {
		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'The shapes in https://shapes.example.nl/x.ttl could not be read');

		(new ShaclValidator())->withShapes(turtle: '<a> <b> "unterminated', name: 'https://shapes.example.nl/x.ttl');

	}//end testUnreadableShapesAreRefused()

	/**
	 * The JSON-LD index expands inline prefixes, coerced terms, plain DCAT
	 * terms and full IRIs; reads value objects and inline nodes; and leaves
	 * out a key it cannot expand.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function testTheJsonLdIndexExpandsWhatItCan(): void {
		$node = [
			'@id' => 'https://data.example.nl/d/1',
			'@type' => 'Dataset',
			'title' => ['@value' => 'Bomen', '@language' => 'nl'],
			'ex:size' => 12,
			'publisher' => 'https://data.example.nl/org',
			'owner' => 'https://data.example.nl/org',
			'http://purl.org/dc/terms/identifier' => 'bomen',
			'dcat:contactPoint' => ['vcard:fn' => 'Team open data'],
			'unknownKey' => 'dropped',
		];
		$context = [
			['ex' => 'https://example.nl/terms#', 'vcard' => 'http://www.w3.org/2006/vcard/ns#'],
			'https://remote.example.nl/context.jsonld',
			['owner' => ['@id' => 'dct:rightsHolder', '@type' => '@id']],
		];

		[$index, $focus] = (new JsonLdNodeIndex())->indexOf(node: $node, context: $context);
		$dataset         = $index[$focus];

		$this->assertSame(expected: 'https://data.example.nl/d/1', actual: $focus);
		$this->assertSame(
			expected: [['type' => 'uri', 'value' => 'http://www.w3.org/ns/dcat#Dataset']],
			actual: $dataset['http://www.w3.org/1999/02/22-rdf-syntax-ns#type']
		);
		$this->assertSame(expected: [['type' => 'literal', 'value' => 'Bomen', 'lang' => 'nl']], actual: $dataset['http://purl.org/dc/terms/title']);
		$this->assertSame(
			expected: [['type' => 'literal', 'value' => '12', 'datatype' => 'http://www.w3.org/2001/XMLSchema#integer']],
			actual: $dataset['https://example.nl/terms#size']
		);
		$this->assertSame(expected: [['type' => 'uri', 'value' => 'https://data.example.nl/org']], actual: $dataset['http://purl.org/dc/terms/publisher']);
		$this->assertSame(
			expected: [['type' => 'uri', 'value' => 'https://data.example.nl/org']],
			actual: $dataset['http://purl.org/dc/terms/rightsHolder']
		);
		$this->assertSame(expected: [['type' => 'literal', 'value' => 'bomen']], actual: $dataset['http://purl.org/dc/terms/identifier']);

		$contact = $dataset['http://www.w3.org/ns/dcat#contactPoint'][0];
		$this->assertSame(expected: 'bnode', actual: $contact['type']);
		$this->assertSame(
			expected: [['type' => 'literal', 'value' => 'Team open data']],
			actual: $index[$contact['value']]['http://www.w3.org/2006/vcard/ns#fn']
		);
		$this->assertCount(expectedCount: 7, haystack: $dataset);

	}//end testTheJsonLdIndexExpandsWhatItCan()

	/**
	 * A blank node focus is read as a blank node, and a node shape's own constraint names the shape.
	 *
	 * @return void
	 */
	public function testABlankNodeFocusAndANodeShapeConstraint(): void {
		$validator = (new ShaclValidator())->withShapes(
			turtle: self::PREFIXES.'<urn:test:shape> a sh:NodeShape ; sh:targetClass dcat:Dataset ; sh:name "Literal only" ; sh:nodeKind sh:IRI .',
			name: 'test'
		);
		$index = self::index(turtle: '_:d a dcat:Dataset ; dct:title "Bomen" . ');
		$focus = array_key_first($index);

		$this->assertStringStartsWith('_:', $focus);
		$this->assertContains('Literal only: Value does not have node kind sh:IRI', $validator->violations(index: $index, focus: $focus));

	}//end testABlankNodeFocusAndANodeShapeConstraint()

	/**
	 * A node shape with warning severity is not judged at all.
	 *
	 * @return void
	 */
	public function testAWarningNodeShapeIsNotJudged(): void {
		$validator = (new ShaclValidator())->withShapes(
			turtle: self::PREFIXES.'<urn:test:shape> a sh:NodeShape ; sh:targetClass dcat:Dataset ; sh:severity sh:Warning ; sh:nodeKind sh:Literal ;'
				.' sh:property [ sh:path dcat:keyword ; sh:minCount 1 ] .',
			name: 'test'
		);

		$this->assertSame(expected: [], actual: $validator->violations(index: self::index(turtle: self::VALID), focus: 'https://data.example.nl/d/1'));

	}//end testAWarningNodeShapeIsNotJudged()

	/**
	 * The bundled validator with one more shape on dcat:Dataset whose property and nested shapes all have IRIs.
	 *
	 * Blank nodes, RDF lists included, are avoided: each Turtle file numbers its
	 * blank nodes from 1, so they would merge with the bundled shapes' own.
	 *
	 * @param string $property The property shape's body.
	 * @param string $extra    More named shapes.
	 *
	 * @return ShaclValidator
	 */
	private static function withNamedProperty(string $property, string $extra=''): ShaclValidator {
		return (new ShaclValidator())->withShapes(
			turtle: self::PREFIXES.'<urn:test:shape> a sh:NodeShape ; sh:targetClass dcat:Dataset ; sh:property <urn:test:p> .'
				.' <urn:test:p> '.$property.' . <urn:test:literal> sh:nodeKind sh:Literal . <urn:test:iri> sh:nodeKind sh:IRI .'
				.' <urn:test:date> sh:datatype xsd:date . <urn:test:dateTime> sh:datatype xsd:dateTime . <urn:test:integer> sh:datatype xsd:integer .'
				.' <urn:test:dateOrInteger> <'.self::RDF.'first> <urn:test:date> ; <'.self::RDF.'rest> <urn:test:integerOnly> .'
				.' <urn:test:dateTimeOrInteger> <'.self::RDF.'first> <urn:test:dateTime> ; <'.self::RDF.'rest> <urn:test:integerOnly> .'
				.' <urn:test:dateTimeOrDate> <'.self::RDF.'first> <urn:test:dateTime> ; <'.self::RDF.'rest> <urn:test:dateOnly> .'
				.' <urn:test:integerOnly> <'.self::RDF.'first> <urn:test:integer> ; <'.self::RDF.'rest> <'.self::RDF.'nil> .'
				.' <urn:test:dateOnly> <'.self::RDF.'first> <urn:test:date> ; <'.self::RDF.'rest> <'.self::RDF.'nil> . '.$extra,
			name: 'test'
		);

	}//end withNamedProperty()

	/**
	 * `sh:not`, `sh:and` and `sh:or` are judged; a literal has no values on a nested path.
	 *
	 * @return void
	 */
	public function testNotAndOrAndALiteralsNestedPath(): void {
		$index = self::index(turtle: self::VALID);
		$focus = 'https://data.example.nl/d/1';

		$this->assertSame(
			expected: ['dct:identifier: Value conforms to a shape it must not'],
			actual: self::withNamedProperty(property: 'sh:path dct:identifier ; sh:not <urn:test:literal>')->violations(index: $index, focus: $focus)
		);
		$this->assertSame(
			expected: [],
			actual: self::withNamedProperty(property: 'sh:path dct:identifier ; sh:not <urn:test:iri>')->violations(index: $index, focus: $focus)
		);
		$this->assertSame(
			expected: ['dct:modified: Value conforms to 1 of the 2 shapes of sh:and'],
			actual: self::withNamedProperty(property: 'sh:path dct:modified ; sh:and <urn:test:dateOrInteger>')->violations(index: $index, focus: $focus)
		);
		$this->assertSame(
			expected: ['dct:modified: Value conforms to 0 of the 2 shapes of sh:or'],
			actual: self::withNamedProperty(property: 'sh:path dct:modified ; sh:or <urn:test:dateTimeOrInteger>')->violations(index: $index, focus: $focus)
		);
		$this->assertSame(
			expected: [],
			actual: self::withNamedProperty(property: 'sh:path dct:modified ; sh:or <urn:test:dateTimeOrDate>')->violations(index: $index, focus: $focus)
		);
		$this->assertSame(
			expected: ['dct:identifier: Value does not conform to urn:test:nested'],
			actual: self::withNamedProperty(
				property: 'sh:path dct:identifier ; sh:node <urn:test:nested>',
				extra: '<urn:test:nested> sh:property <urn:test:nestedTitle> . <urn:test:nestedTitle> sh:path dct:title ; sh:minCount 1 .'
			)->violations(index: $index, focus: $focus)
		);

	}//end testNotAndOrAndALiteralsNestedPath()

	/**
	 * A shape that follows a cycle in the data stops at the nesting limit and conforms.
	 *
	 * @return void
	 */
	public function testACyclicShapeStopsAtTheNestingLimit(): void {
		$validator = self::withNamedProperty(
			property: 'sh:path dct:relation ; sh:node <urn:test:loop>',
			extra: '<urn:test:loop> sh:property <urn:test:loopStep> . <urn:test:loopStep> sh:path dct:relation ; sh:node <urn:test:loop> .'
		);
		$turtle = str_replace('dct:identifier "bomen" ;', 'dct:identifier "bomen" ; dct:relation <https://data.example.nl/d/1> ;', self::VALID);

		$this->assertSame(expected: [], actual: $validator->violations(index: self::index(turtle: $turtle), focus: 'https://data.example.nl/d/1'));

	}//end testACyclicShapeStopsAtTheNestingLimit()

	/**
	 * The JSON-LD index unwraps `@set`, leaves out null values, and stops nesting at its depth limit.
	 *
	 * @return void
	 */
	public function testTheJsonLdIndexUnwrapsSetsDropsNullsAndStopsDeep(): void {
		$deep = ['vcard:fn' => 'level 7'];
		for ($level = 6; $level >= 1; $level--) {
			$deep = ['vcard:fn' => 'level '.$level, 'dcat:contactPoint' => $deep];
		}

		$node = [
			'@id' => 'https://data.example.nl/d/1',
			'dcat:keyword' => ['@set' => ['bomen', 'groen']],
			'dct:title' => ['@value' => null],
			'dct:description' => null,
			'dcat:contactPoint' => $deep,
		];
		$context = ['vcard' => 'http://www.w3.org/2006/vcard/ns#'];

		[$index, $focus] = (new JsonLdNodeIndex())->indexOf(node: $node, context: $context);
		$dataset         = $index[$focus];

		$this->assertSame(
			expected: [['type' => 'literal', 'value' => 'bomen'], ['type' => 'literal', 'value' => 'groen']],
			actual: $dataset['http://www.w3.org/ns/dcat#keyword']
		);
		$this->assertSame(expected: [], actual: $dataset['http://purl.org/dc/terms/title']);
		$this->assertSame(expected: [], actual: $dataset['http://purl.org/dc/terms/description']);

		$fn    = 'http://www.w3.org/2006/vcard/ns#fn';
		$names = [];
		$empty = 0;
		foreach ($index as $subject => $properties) {
			if ($subject === $focus) {
				continue;
			}

			if ($properties === []) {
				$empty++;
			}

			foreach (($properties[$fn] ?? []) as $name) {
				$names[] = $name['value'];
			}
		}

		$this->assertSame(expected: ['level 1', 'level 2', 'level 3', 'level 4'], actual: $names);
		$this->assertSame(expected: 1, actual: $empty, message: 'The node past the depth limit is indexed without its properties.');

	}//end testTheJsonLdIndexUnwrapsSetsDropsNullsAndStopsDeep()

	/**
	 * A matching pattern passes, a datatype is never met by a node, and a
	 * language-tagged literal has rdf:langString.
	 *
	 * @return void
	 */
	public function testPatternsAndDatatypesOfNodesAndTaggedLiterals(): void {
		$focus = 'https://data.example.nl/d/1';

		$this->assertSame(
			expected: [],
			actual: self::withProperty(property: 'sh:path dct:identifier ; sh:pattern "^bom"')->violations(index: self::index(turtle: self::VALID), focus: $focus)
		);
		$this->assertSame(
			expected: ['dct:publisher: Value does not have datatype xsd:string'],
			actual: self::withProperty(property: 'sh:path dct:publisher ; sh:datatype xsd:string')->violations(index: self::index(turtle: self::VALID), focus: $focus)
		);
		$this->assertSame(
			expected: [],
			actual: self::withProperty(property: 'sh:path dct:title ; sh:datatype <http://www.w3.org/1999/02/22-rdf-syntax-ns#langString>')
				->violations(index: self::index(turtle: self::VALID), focus: $focus)
		);

	}//end testPatternsAndDatatypesOfNodesAndTaggedLiterals()

	/**
	 * A shape is labelled by its sh:name, and a message in another language is
	 * used only when there is no English or untagged one.
	 *
	 * @return void
	 */
	public function testAShapesNameAndAForeignMessageAreUsed(): void {
		$sh     = \OCA\OpenCatalogi\Harvest\ShaclShapes::SH;
		$shapes = new \OCA\OpenCatalogi\Harvest\ShaclShapes(
			index: [
				'urn:test:named' => [
					$sh.'name' => [['type' => 'literal', 'value' => 'Dataset']],
					$sh.'message' => [['type' => 'literal', 'value' => 'Titel ontbreekt', 'lang' => 'nl'], ['type' => 'literal', 'value' => 'Titel fehlt', 'lang' => 'de']],
				],
				'urn:test:both' => [
					$sh.'message' => [['type' => 'literal', 'value' => 'Titel ontbreekt', 'lang' => 'nl'], ['type' => 'literal', 'value' => 'Title missing', 'lang' => 'en']],
				],
			]
		);

		$this->assertSame(expected: 'Dataset', actual: $shapes->label(shape: 'urn:test:named'));
		$this->assertSame(expected: 'Titel ontbreekt', actual: $shapes->messageOf(shape: 'urn:test:named', fallback: 'fallback'));
		$this->assertSame(expected: 'Title missing', actual: $shapes->messageOf(shape: 'urn:test:both', fallback: 'fallback'));
		$this->assertSame(expected: 'fallback', actual: $shapes->messageOf(shape: 'urn:test:none', fallback: 'fallback'));

	}//end testAShapesNameAndAForeignMessageAreUsed()

	/**
	 * Unnamed lists of two documents stay apart (blank nodes are numbered per parse).
	 *
	 * @return void
	 */
	public function testBlankNodesOfTwoShapesDocumentsDoNotMix(): void {
		$doc    = '@prefix sh: <http://www.w3.org/ns/shacl#> . <urn:test:%s> sh:and ( [ sh:minCount 1 ] [ sh:maxCount %d ] ) .';
		$shapes = (new \OCA\OpenCatalogi\Harvest\ShaclShapes(index: []))
			->with(turtle: sprintf($doc, 'first', 2), name: 'first.ttl')
			->with(turtle: sprintf($doc, 'second', 3), name: 'second.ttl');

		foreach (['first' => '2', 'second' => '3'] as $shape => $max) {
			$members = $shapes->listOf(head: $shapes->objects(shape: 'urn:test:'.$shape, predicate: 'and')[0]);
			$this->assertCount(expectedCount: 2, haystack: $members);
			$this->assertSame(expected: $max, actual: $shapes->value(shape: (string) $members[1]['value'], predicate: 'maxCount'));
			$this->assertSame(expected: [], actual: $shapes->objects(shape: (string) $members[0]['value'], predicate: 'maxCount'));
		}

	}//end testBlankNodesOfTwoShapesDocumentsDoNotMix()
}//end class
