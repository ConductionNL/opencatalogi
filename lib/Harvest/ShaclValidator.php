<?php

/**
 * Validates a harvested dataset node against SHACL shapes.
 *
 * No maintained SHACL engine exists for PHP, so this evaluates the SHACL Core
 * constraints the DCAT-AP 3.0.0 and DCAT-AP-NL 3.0 shapes use, over an RDF
 * index read with EasyRdf (already pinned by this app): `sh:minCount`,
 * `sh:maxCount`, `sh:nodeKind`, `sh:datatype`, `sh:in`, `sh:pattern`,
 * `sh:minLength`, `sh:maxLength`, `sh:node`, `sh:or`, `sh:xone`, `sh:and`,
 * `sh:not`, and `sh:severity` / `sh:deactivated` on any shape. A path is a
 * single predicate IRI; a shape with another path is not judged. `sh:class`
 * (a range constraint) is not judged: a harvested catalogue rarely describes
 * the vocabulary IRIs it points at, so every theme or publisher IRI would read
 * as a violation.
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
 * @spec openspec/changes/harvest-observability/specs/harvest-observability/spec.md#requirement-dcat-datasets-are-validated-before-they-are-harvested-req-hob-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use EasyRdf\Graph;
use RuntimeException;
use Throwable;

/**
 * SHACL Core over an RDF index, for one focus node at a time.
 *
 * @spec openspec/changes/harvest-observability/tasks.md#task-1.1
 */
final class ShaclValidator {

	/**
	 * The shapes this app bundles: DCAT-AP 3.0.0 and the DCAT-AP-NL 3.0 additions.
	 *
	 * @var array<int, string>
	 */
	public const BUNDLED = [
		__DIR__ . '/shapes/dcat-ap-3.0.0.ttl',
		__DIR__ . '/shapes/dcat-ap-nl-3.0.ttl',
	];

	/**
	 * The DCAT dataset class.
	 */
	public const DATASET = 'http://www.w3.org/ns/dcat#Dataset';

	/**
	 * The SHACL namespace.
	 */
	private const SH = 'http://www.w3.org/ns/shacl#';

	/**
	 * The namespace of the message DCAT-AP-NL writes on its shapes.
	 */
	private const EUSH_MESSAGE = 'https://purl.eu/ns/shacl#message';

	/**
	 * The RDF namespace.
	 */
	private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

	/**
	 * The XML Schema namespace.
	 */
	private const XSD = 'http://www.w3.org/2001/XMLSchema#';

	/**
	 * How deep `sh:node` and the logical constraints nest before they stop.
	 */
	private const MAX_DEPTH = 6;

	/**
	 * Prefixes a path or a term is shown with in a message.
	 *
	 * @var array<string, string>
	 */
	private const SHOWN_PREFIXES = [
		'dcatap' => 'http://data.europa.eu/r5r/',
		'sh' => self::SH,
		'xsd' => self::XSD,
		'rdf' => self::RDF,
	];

	/**
	 * The parsed bundled shapes, read once per process.
	 *
	 * @var array<string, array<string, array<int, array<string, mixed>>>>|null
	 */
	private static ?array $bundledIndex = null;

	/**
	 * Constructor.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $shapes The shapes graph as an RDF index.
	 */
	private function __construct(
		private readonly array $shapes,
	) {
	}//end __construct()

	/**
	 * The validator over the bundled shapes.
	 *
	 * @return self The validator.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.1
	 */
	public static function bundled(): self {
		if (self::$bundledIndex === null) {
			$index = [];
			foreach (self::BUNDLED as $file) {
				$index = self::merge(left: $index, right: self::parse(turtle: (string) file_get_contents($file), name: basename($file)));
			}

			self::$bundledIndex = $index;
		}

		return new self(shapes: self::$bundledIndex);
	}//end bundled()

	/**
	 * This validator with one more shapes document, in Turtle.
	 *
	 * @param string $turtle The shapes.
	 * @param string $name   Where they come from, for the error.
	 *
	 * @return self The validator over both.
	 *
	 * @throws RuntimeException When the shapes cannot be read.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.1
	 */
	public function withShapes(string $turtle, string $name): self {
		return new self(shapes: self::merge(left: $this->shapes, right: self::parse(turtle: $turtle, name: $name)));
	}//end withShapes()

	/**
	 * The violations of one node against every shape that targets a class.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index       The data graph.
	 * @param string                                                         $focus       The node's IRI or blank node id.
	 * @param string                                                         $targetClass The class whose shapes apply.
	 *
	 * @return array<int, string> One "<path>: <message>" per violation; empty when it conforms.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.1
	 */
	public function violations(array $index, string $focus, string $targetClass = self::DATASET): array {
		$term = ['type' => 'uri', 'value' => $focus];
		if (str_starts_with($focus, '_:') === true) {
			$term['type'] = 'bnode';
		}

		$messages = [];
		foreach ($this->shapesTargeting(class: $targetClass) as $shape) {
			array_push($messages, ...$this->nodeViolations(shape: $shape, term: $term, index: $index, depth: 0));
		}

		return array_values(array_unique($messages));
	}//end violations()

	/**
	 * Parse Turtle into an RDF index.
	 *
	 * EasyRdf's Turtle reader refuses a boolean followed directly by `;`
	 * (`sh:closed false;`, as the DCAT-AP shapes write it), so a space is
	 * put in front of it first.
	 *
	 * @param string $turtle The shapes.
	 * @param string $name   Where they come from.
	 *
	 * @return array<string, array<string, array<int, array<string, mixed>>>> The index.
	 *
	 * @throws RuntimeException When the shapes cannot be read.
	 */
	private static function parse(string $turtle, string $name): array {
		$graph = new Graph();
		try {
			$graph->parse((string) preg_replace('/\b(true|false)([;,.])/', '$1 $2', $turtle), 'turtle');
		} catch (Throwable $e) {
			throw new RuntimeException('The shapes in ' . $name . ' could not be read: ' . $e->getMessage(), 0, $e);
		}

		return $graph->toRdfPhp();
	}//end parse()

	/**
	 * Two RDF indexes as one.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $left  The first.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $right The second.
	 *
	 * @return array<string, array<string, array<int, array<string, mixed>>>> Both.
	 */
	private static function merge(array $left, array $right): array {
		foreach ($right as $subject => $predicates) {
			foreach ($predicates as $predicate => $objects) {
				$left[$subject][$predicate] = array_merge(($left[$subject][$predicate] ?? []), $objects);
			}
		}

		return $left;
	}//end merge()

	/**
	 * The shapes with `sh:targetClass` the class.
	 *
	 * @param string $class The class IRI.
	 *
	 * @return array<int, string> The shape ids.
	 */
	private function shapesTargeting(string $class): array {
		$shapes = [];
		foreach ($this->shapes as $shape => $predicates) {
			foreach (($predicates[self::SH . 'targetClass'] ?? []) as $target) {
				if (($target['value'] ?? null) === $class) {
					$shapes[] = $shape;
				}
			}
		}

		return $shapes;
	}//end shapesTargeting()

	/**
	 * The violations of a value node against a node shape: its own value
	 * constraints, its logical constraints and its property shapes.
	 *
	 * @param string                                                         $shape The node shape.
	 * @param array<string, mixed>                                           $term  The value node.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 * @param int                                                            $depth How deep this is nested.
	 *
	 * @return array<int, string> The messages.
	 */
	private function nodeViolations(string $shape, array $term, array $index, int $depth): array {
		if ($depth > self::MAX_DEPTH || $this->isActiveViolation(shape: $shape) === false) {
			return [];
		}

		$messages = [];
		foreach ($this->valueFailures(shape: $shape, term: $term, index: $index, depth: $depth) as $failure) {
			$messages[] = $this->label(shape: $shape) . ': ' . $this->messageOf(shape: $shape, fallback: $failure);
		}

		foreach ($this->objects(subject: $shape, predicate: 'property') as $property) {
			if (isset($property['value']) === true) {
				array_push($messages, ...$this->propertyViolations(shape: (string) $property['value'], term: $term, index: $index, depth: $depth));
			}
		}

		return $messages;
	}//end nodeViolations()

	/**
	 * The violations of a focus node against a property shape.
	 *
	 * @param string                                                         $shape The property shape.
	 * @param array<string, mixed>                                           $term  The focus node.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 * @param int                                                            $depth How deep this is nested.
	 *
	 * @return array<int, string> The messages.
	 */
	private function propertyViolations(string $shape, array $term, array $index, int $depth): array {
		$path = $this->objects(subject: $shape, predicate: 'path')[0] ?? null;
		if ($this->isActiveViolation(shape: $shape) === false || ($path['type'] ?? null) !== 'uri') {
			return [];
		}

		$values = [];
		if ($term['type'] !== 'literal') {
			$values = ($index[$term['value']][$path['value']] ?? []);
		}

		$failures = [];
		$min      = $this->number(shape: $shape, predicate: 'minCount');
		if ($min !== null && count($values) < $min) {
			$failures[] = 'Less than ' . $min . ' values';
		}

		$max = $this->number(shape: $shape, predicate: 'maxCount');
		if ($max !== null && count($values) > $max) {
			$failures[] = 'More than ' . $max . ' values';
		}

		foreach ($values as $value) {
			array_push($failures, ...$this->valueFailures(shape: $shape, term: $value, index: $index, depth: $depth));
		}

		$messages = [];
		foreach (array_unique($failures) as $failure) {
			$messages[] = $this->compact(iri: (string) $path['value']) . ': ' . $this->messageOf(shape: $shape, fallback: $failure);
		}

		return $messages;
	}//end propertyViolations()

	/**
	 * What a value fails of a shape's value constraints.
	 *
	 * @param string                                                         $shape The shape.
	 * @param array<string, mixed>                                           $term  The value.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 * @param int                                                            $depth How deep this is nested.
	 *
	 * @return array<int, string> One default message per failed constraint.
	 */
	private function valueFailures(string $shape, array $term, array $index, int $depth): array {
		$failures = [];

		$kind = $this->objects(subject: $shape, predicate: 'nodeKind')[0]['value'] ?? null;
		if (is_string($kind) === true && $this->hasNodeKind(term: $term, kind: $kind) === false) {
			$failures[] = 'Value does not have node kind ' . $this->compact(iri: $kind);
		}

		$datatype = $this->objects(subject: $shape, predicate: 'datatype')[0]['value'] ?? null;
		if (is_string($datatype) === true && $this->datatypeOf(term: $term) !== $datatype) {
			$failures[] = 'Value does not have datatype ' . $this->compact(iri: $datatype);
		}

		array_push($failures, ...$this->lexicalFailures(shape: $shape, term: $term));

		foreach ($this->objects(subject: $shape, predicate: 'in') as $list) {
			if ($this->isIn(term: $term, list: $this->listOf(head: $list)) === false) {
				$failures[] = 'Value is not in the allowed list';
			}
		}

		foreach ($this->objects(subject: $shape, predicate: 'node') as $node) {
			if ($this->conforms(shape: (string) $node['value'], term: $term, index: $index, depth: $depth + 1) === false) {
				$failures[] = 'Value does not conform to ' . $this->label(shape: (string) $node['value']);
			}
		}

		array_push($failures, ...$this->logicalFailures(shape: $shape, term: $term, index: $index, depth: $depth));

		return $failures;
	}//end valueFailures()

	/**
	 * What a value fails of `sh:pattern`, `sh:minLength` and `sh:maxLength`.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failures.
	 */
	private function lexicalFailures(string $shape, array $term): array {
		$failures = [];
		$text     = (string) ($term['value'] ?? '');

		$pattern = $this->objects(subject: $shape, predicate: 'pattern')[0]['value'] ?? null;
		if (is_string($pattern) === true && ($term['type'] === 'bnode' || @preg_match('/' . str_replace('/', '\/', $pattern) . '/u', $text) !== 1)) {
			$failures[] = 'Value does not match the pattern ' . $pattern;
		}

		$minLength = $this->number(shape: $shape, predicate: 'minLength');
		if ($minLength !== null && mb_strlen($text) < $minLength) {
			$failures[] = 'Value is shorter than ' . $minLength . ' characters';
		}

		$maxLength = $this->number(shape: $shape, predicate: 'maxLength');
		if ($maxLength !== null && mb_strlen($text) > $maxLength) {
			$failures[] = 'Value is longer than ' . $maxLength . ' characters';
		}

		return $failures;
	}//end lexicalFailures()

	/**
	 * What a value fails of `sh:and`, `sh:or`, `sh:xone` and `sh:not`.
	 *
	 * @param string                                                         $shape The shape.
	 * @param array<string, mixed>                                           $term  The value.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 * @param int                                                            $depth How deep this is nested.
	 *
	 * @return array<int, string> The failures.
	 */
	private function logicalFailures(string $shape, array $term, array $index, int $depth): array {
		$failures = [];
		foreach (['and', 'or', 'xone'] as $logic) {
			foreach ($this->objects(subject: $shape, predicate: $logic) as $list) {
				$members    = $this->listOf(head: $list);
				$conforming = 0;
				foreach ($members as $member) {
					if ($this->conforms(shape: (string) $member['value'], term: $term, index: $index, depth: $depth + 1) === true) {
						$conforming++;
					}
				}

				$ok = match ($logic) {
					'and' => $conforming === count($members),
					'or' => $conforming > 0,
					default => $conforming === 1,
				};
				if ($ok === false) {
					$failures[] = 'Value conforms to ' . $conforming . ' of the ' . count($members) . ' shapes of sh:' . $logic;
				}
			}
		}

		foreach ($this->objects(subject: $shape, predicate: 'not') as $not) {
			if ($this->conforms(shape: (string) $not['value'], term: $term, index: $index, depth: $depth + 1) === true) {
				$failures[] = 'Value conforms to a shape it must not';
			}
		}

		return $failures;
	}//end logicalFailures()

	/**
	 * Whether a value conforms to a shape, whatever the shape's severity.
	 *
	 * @param string                                                         $shape The shape.
	 * @param array<string, mixed>                                           $term  The value.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 * @param int                                                            $depth How deep this is nested.
	 *
	 * @return bool True when nothing fails.
	 */
	private function conforms(string $shape, array $term, array $index, int $depth): bool {
		if ($depth > self::MAX_DEPTH) {
			return true;
		}

		if ($this->valueFailures(shape: $shape, term: $term, index: $index, depth: $depth) !== []) {
			return false;
		}

		foreach ($this->objects(subject: $shape, predicate: 'property') as $property) {
			if ($this->propertyViolations(shape: (string) $property['value'], term: $term, index: $index, depth: $depth) !== []) {
				return false;
			}
		}

		return true;
	}//end conforms()

	/**
	 * Whether a shape is switched on and reports violations (the default severity).
	 *
	 * @param string $shape The shape.
	 *
	 * @return bool True when its findings block.
	 */
	private function isActiveViolation(string $shape): bool {
		$deactivated = $this->objects(subject: $shape, predicate: 'deactivated')[0]['value'] ?? null;
		if ($deactivated === true || $deactivated === 'true') {
			return false;
		}

		$severity = $this->objects(subject: $shape, predicate: 'severity')[0]['value'] ?? (self::SH . 'Violation');
		return $severity === self::SH . 'Violation';
	}//end isActiveViolation()

	/**
	 * Whether a value has a node kind.
	 *
	 * @param array<string, mixed> $term The value.
	 * @param string               $kind The `sh:` node kind IRI.
	 *
	 * @return bool True when it has.
	 */
	private function hasNodeKind(array $term, string $kind): bool {
		$allowed = [
			self::SH . 'IRI' => ['uri'],
			self::SH . 'BlankNode' => ['bnode'],
			self::SH . 'Literal' => ['literal'],
			self::SH . 'BlankNodeOrIRI' => ['uri', 'bnode'],
			self::SH . 'BlankNodeOrLiteral' => ['bnode', 'literal'],
			self::SH . 'IRIOrLiteral' => ['uri', 'literal'],
		];

		return in_array(($term['type'] ?? null), ($allowed[$kind] ?? ['uri', 'bnode', 'literal']), true);
	}//end hasNodeKind()

	/**
	 * A value's datatype: its own, `rdf:langString` for a tagged literal,
	 * `xsd:string` for a plain one, none for a node.
	 *
	 * @param array<string, mixed> $term The value.
	 *
	 * @return string|null The datatype IRI.
	 */
	private function datatypeOf(array $term): ?string {
		if (($term['type'] ?? null) !== 'literal') {
			return null;
		}

		if (isset($term['datatype']) === true && $term['datatype'] !== '') {
			return (string) $term['datatype'];
		}

		if (isset($term['lang']) === true && $term['lang'] !== '') {
			return self::RDF . 'langString';
		}

		return self::XSD . 'string';
	}//end datatypeOf()

	/**
	 * Whether a value is one of a list's members.
	 *
	 * @param array<string, mixed>             $term The value.
	 * @param array<int, array<string, mixed>> $list The members.
	 *
	 * @return bool True when it is.
	 */
	private function isIn(array $term, array $list): bool {
		foreach ($list as $member) {
			if (($member['type'] ?? null) === ($term['type'] ?? null) && (string) ($member['value'] ?? '') === (string) ($term['value'] ?? '')) {
				return true;
			}
		}

		return false;
	}//end isIn()

	/**
	 * The members of an RDF list in the shapes graph.
	 *
	 * @param array<string, mixed> $head The list's first node.
	 *
	 * @return array<int, array<string, mixed>> The members.
	 */
	private function listOf(array $head): array {
		$members = [];
		$node    = ($head['value'] ?? null);
		$seen    = [];
		while (is_string($node) === true && $node !== self::RDF . 'nil' && isset($seen[$node]) === false) {
			$seen[$node] = true;
			$first       = $this->shapes[$node][self::RDF . 'first'][0] ?? null;
			if ($first !== null) {
				$members[] = $first;
			}

			$node = ($this->shapes[$node][self::RDF . 'rest'][0]['value'] ?? null);
		}

		return $members;
	}//end listOf()

	/**
	 * The objects of a shape's `sh:` predicate.
	 *
	 * @param string $subject   The shape.
	 * @param string $predicate The local name in the SHACL namespace.
	 *
	 * @return array<int, array<string, mixed>> The objects.
	 */
	private function objects(string $subject, string $predicate): array {
		return ($this->shapes[$subject][self::SH . $predicate] ?? []);
	}//end objects()

	/**
	 * A shape's whole-number constraint.
	 *
	 * @param string $shape     The shape.
	 * @param string $predicate The `sh:` local name.
	 *
	 * @return int|null The number, or null when the shape has none.
	 */
	private function number(string $shape, string $predicate): ?int {
		$value = $this->objects(subject: $shape, predicate: $predicate)[0]['value'] ?? null;
		if (is_numeric($value) === false) {
			return null;
		}

		return (int) $value;
	}//end number()

	/**
	 * The message a shape carries (`sh:message`, or DCAT-AP-NL's
	 * `eush:message`), English or untagged first, else the fallback.
	 *
	 * @param string $shape    The shape.
	 * @param string $fallback The constraint's own message.
	 *
	 * @return string The message.
	 */
	private function messageOf(string $shape, string $fallback): string {
		$messages = array_merge(
			($this->shapes[$shape][self::SH . 'message'] ?? []),
			($this->shapes[$shape][self::EUSH_MESSAGE] ?? [])
		);
		$chosen   = null;
		foreach ($messages as $message) {
			$lang = ($message['lang'] ?? '');
			if ($lang === 'en' || $lang === '') {
				return (string) $message['value'];
			}

			$chosen = ($chosen ?? (string) $message['value']);
		}

		return ($chosen ?? $fallback);
	}//end messageOf()

	/**
	 * A node shape as a message names it: its `sh:name`, else its id.
	 *
	 * @param string $shape The shape.
	 *
	 * @return string The label.
	 */
	private function label(string $shape): string {
		$name = $this->objects(subject: $shape, predicate: 'name')[0]['value'] ?? null;
		if (is_string($name) === true && $name !== '') {
			return $name;
		}

		return $this->compact(iri: $shape);
	}//end label()

	/**
	 * An IRI written with a known prefix where one fits.
	 *
	 * @param string $iri The IRI.
	 *
	 * @return string The compact name, or the IRI.
	 */
	private function compact(string $iri): string {
		foreach (array_merge(RdfDatasetNodes::PREFIXES, self::SHOWN_PREFIXES) as $prefix => $namespace) {
			if (str_starts_with($iri, $namespace) === true && strlen($iri) > strlen($namespace)) {
				return $prefix . ':' . substr($iri, strlen($namespace));
			}
		}

		return $iri;
	}//end compact()
}//end class
