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
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/specs/harvest-observability/spec.md#requirement-dcat-datasets-are-validated-before-they-are-harvested-req-hob-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use RuntimeException;

/**
 * SHACL Core over an RDF index, for one focus node at a time.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
 */
final class ShaclValidator {

	/**
	 * The DCAT dataset class.
	 */
	public const DATASET = 'http://www.w3.org/ns/dcat#Dataset';

	/**
	 * How deep `sh:node` and the logical constraints nest before they stop.
	 */
	private const MAX_DEPTH = 6;

	/**
	 * The value checks over the same shapes.
	 *
	 * @var ShaclTermChecks
	 */
	private readonly ShaclTermChecks $terms;

	/**
	 * The data graph of the node being validated.
	 *
	 * @var array<string, array<string, array<int, array<string, mixed>>>>
	 */
	private array $data = [];

	/**
	 * How deep `sh:node` and the logical constraints are nested now.
	 *
	 * @var integer
	 */
	private int $depth = 0;

	/**
	 * Constructor.
	 *
	 * @param ShaclShapes $shapes The shapes; the bundled ones by default.
	 */
	public function __construct(
		private readonly ShaclShapes $shapes = new ShaclShapes(),
	) {
		$this->terms = new ShaclTermChecks(shapes: $shapes);
	}//end __construct()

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
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function withShapes(string $turtle, string $name): self {
		return new self(shapes: $this->shapes->with(turtle: $turtle, name: $name));
	}//end withShapes()

	/**
	 * The violations of one node against every shape that targets `dcat:Dataset`.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 * @param string                                                         $focus The node's IRI or blank node id.
	 *
	 * @return array<int, string> One "<path>: <message>" per violation; empty when it conforms.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function violations(array $index, string $focus): array {
		$term = ['type' => 'uri', 'value' => $focus];
		if (str_starts_with($focus, '_:') === true) {
			$term['type'] = 'bnode';
		}

		$this->data  = $index;
		$this->depth = 0;
		$messages    = [];
		foreach ($this->shapes->targeting(class: self::DATASET) as $shape) {
			array_push($messages, ...$this->nodeViolations(shape: $shape, term: $term));
		}

		return array_values(array_unique($messages));
	}//end violations()

	/**
	 * The violations of a focus node against a node shape: its own value
	 * constraints and its property shapes.
	 *
	 * @param string               $shape The node shape.
	 * @param array<string, mixed> $term  The focus node.
	 *
	 * @return array<int, string> The messages.
	 */
	private function nodeViolations(string $shape, array $term): array {
		if ($this->shapes->blocks(shape: $shape) === false) {
			return [];
		}

		$messages = [];
		foreach ($this->valueFailures(shape: $shape, term: $term) as $failure) {
			$messages[] = $this->shapes->label(shape: $shape) . ': ' . $this->shapes->messageOf(shape: $shape, fallback: $failure);
		}

		foreach ($this->shapes->objects(shape: $shape, predicate: 'property') as $property) {
			array_push($messages, ...$this->propertyViolations(shape: (string) $property['value'], term: $term));
		}

		return $messages;
	}//end nodeViolations()

	/**
	 * The violations of a focus node against a property shape.
	 *
	 * @param string               $shape The property shape.
	 * @param array<string, mixed> $term  The focus node.
	 *
	 * @return array<int, string> The messages.
	 */
	private function propertyViolations(string $shape, array $term): array {
		$path = ($this->shapes->objects(shape: $shape, predicate: 'path')[0] ?? null);
		if ($this->shapes->blocks(shape: $shape) === false || ($path['type'] ?? null) !== 'uri') {
			return [];
		}

		$values   = $this->valuesOf(term: $term, path: (string) $path['value']);
		$failures = $this->countFailures(shape: $shape, count: count($values));
		foreach ($values as $value) {
			array_push($failures, ...$this->valueFailures(shape: $shape, term: $value));
		}

		return $this->messagesFor(property: ['shape' => $shape, 'pathIri' => (string) $path['value']], failures: $failures);
	}//end propertyViolations()

	/**
	 * One message per distinct failure of a property shape, prefixed with its compacted path.
	 *
	 * @param array{shape: string, pathIri: string} $property The property shape and the shape's path.
	 * @param array<int, string>                    $failures The failures found.
	 *
	 * @return array<int, string> The messages.
	 */
	private function messagesFor(array $property, array $failures): array {
		$messages = [];
		foreach (array_unique($failures) as $failure) {
			$messages[] = $this->shapes->compact(iri: $property['pathIri']) . ': '
				. $this->shapes->messageOf(shape: $property['shape'], fallback: $failure);
		}

		return $messages;
	}//end messagesFor()

	/**
	 * A node's values on a path in the data graph; a literal has none.
	 *
	 * @param array<string, mixed> $term The node.
	 * @param string               $path The predicate IRI.
	 *
	 * @return array<int, array<string, mixed>> The values.
	 */
	private function valuesOf(array $term, string $path): array {
		if ($term['type'] === 'literal') {
			return [];
		}

		return ($this->data[$term['value']][$path] ?? []);
	}//end valuesOf()

	/**
	 * What a value count fails of `sh:minCount` and `sh:maxCount`.
	 *
	 * @param string $shape The property shape.
	 * @param int    $count The number of values.
	 *
	 * @return array<int, string> The failures.
	 */
	private function countFailures(string $shape, int $count): array {
		$failures = [];
		$min      = $this->shapes->number(shape: $shape, predicate: 'minCount');
		if ($min !== null && $count < $min) {
			$failures[] = 'Less than ' . $min . ' values';
		}

		$max = $this->shapes->number(shape: $shape, predicate: 'maxCount');
		if ($max !== null && $count > $max) {
			$failures[] = 'More than ' . $max . ' values';
		}

		return $failures;
	}//end countFailures()

	/**
	 * What a value fails of a shape's value constraints, `sh:node` and the logical constraints.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> One default message per failed constraint.
	 */
	private function valueFailures(string $shape, array $term): array {
		return array_merge(
			$this->terms->failures(shape: $shape, term: $term),
			$this->nodeFailures(shape: $shape, term: $term),
			$this->logicFailures(shape: $shape, term: $term),
			$this->notFailures(shape: $shape, term: $term)
		);
	}//end valueFailures()

	/**
	 * What a value fails of `sh:node`.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failures.
	 */
	private function nodeFailures(string $shape, array $term): array {
		$failures = [];
		foreach ($this->shapes->objects(shape: $shape, predicate: 'node') as $node) {
			if ($this->conforms(shape: (string) $node['value'], term: $term) === false) {
				$failures[] = 'Value does not conform to ' . $this->shapes->label(shape: (string) $node['value']);
			}
		}

		return $failures;
	}//end nodeFailures()

	/**
	 * What a value fails of `sh:not`.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failures.
	 */
	private function notFailures(string $shape, array $term): array {
		$failures = [];
		foreach ($this->shapes->objects(shape: $shape, predicate: 'not') as $not) {
			if ($this->conforms(shape: (string) $not['value'], term: $term) === true) {
				$failures[] = 'Value conforms to a shape it must not';
			}
		}

		return $failures;
	}//end notFailures()

	/**
	 * What a value fails of `sh:and`, `sh:or` and `sh:xone`.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failures.
	 */
	private function logicFailures(string $shape, array $term): array {
		$failures = [];
		foreach (['and', 'or', 'xone'] as $logic) {
			foreach ($this->shapes->objects(shape: $shape, predicate: $logic) as $list) {
				$members    = $this->shapes->listOf(head: $list);
				$conforming = $this->conformingCount(members: $members, term: $term);
				if ($this->meets(logic: $logic, counts: [$conforming, count($members)]) === false) {
					$failures[] = 'Value conforms to ' . $conforming . ' of the ' . count($members) . ' shapes of sh:' . $logic;
				}
			}
		}

		return $failures;
	}//end logicFailures()

	/**
	 * How many of a list's shapes a value conforms to.
	 *
	 * @param array<int, array<string, mixed>> $members The shapes.
	 * @param array<string, mixed>             $term    The value.
	 *
	 * @return int The count.
	 */
	private function conformingCount(array $members, array $term): int {
		$conforming = array_filter(
			$members,
			fn(array $member): bool => $this->conforms(shape: (string) $member['value'], term: $term)
		);

		return count($conforming);
	}//end conformingCount()

	/**
	 * Whether a conforming count meets a logical constraint.
	 *
	 * @param string          $logic  The constraint: and, or or xone.
	 * @param array<int, int> $counts The conforming count and the list's size.
	 *
	 * @return bool True when it does.
	 */
	private function meets(string $logic, array $counts): bool {
		[$conforming, $members] = $counts;
		return match ($logic) {
			'and' => $conforming === $members,
			'or' => $conforming > 0,
			default => $conforming === 1,
		};
	}//end meets()

	/**
	 * Whether a value conforms to a shape, whatever the shape's severity.
	 * Nesting stops at MAX_DEPTH, which counts as conforming.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return bool True when nothing fails.
	 */
	private function conforms(string $shape, array $term): bool {
		if ($this->depth >= self::MAX_DEPTH) {
			return true;
		}

		$this->depth++;
		try {
			$properties = array_filter(
				$this->shapes->objects(shape: $shape, predicate: 'property'),
				fn(array $property): bool => $this->propertyViolations(shape: (string) $property['value'], term: $term) !== []
			);

			return $properties === [] && $this->valueFailures(shape: $shape, term: $term) === [];
		} finally {
			$this->depth--;
		}
	}//end conforms()
}//end class
