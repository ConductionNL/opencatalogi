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

use RuntimeException;

/**
 * SHACL Core over an RDF index, for one focus node at a time.
 *
 * @spec openspec/changes/harvest-observability/tasks.md#task-1.1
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
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.1
	 */
	public function withShapes(string $turtle, string $name): self {
		return new self(shapes: $this->shapes->with(turtle: $turtle, name: $name));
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
		foreach ($this->shapes->targeting(class: $targetClass) as $shape) {
			array_push($messages, ...$this->nodeViolations(shape: $shape, term: $term, index: $index));
		}

		return array_values(array_unique($messages));
	}//end violations()

	/**
	 * The violations of a focus node against a node shape: its own value
	 * constraints and its property shapes.
	 *
	 * @param string                                                         $shape The node shape.
	 * @param array<string, mixed>                                           $term  The focus node.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 *
	 * @return array<int, string> The messages.
	 */
	private function nodeViolations(string $shape, array $term, array $index): array {
		if ($this->shapes->blocks(shape: $shape) === false) {
			return [];
		}

		$messages = [];
		foreach ($this->valueFailures(shape: $shape, term: $term, index: $index, depth: 0) as $failure) {
			$messages[] = $this->shapes->label(shape: $shape) . ': ' . $this->shapes->messageOf(shape: $shape, fallback: $failure);
		}

		foreach ($this->shapes->objects(shape: $shape, predicate: 'property') as $property) {
			array_push($messages, ...$this->propertyViolations(shape: (string) $property['value'], term: $term, index: $index, depth: 0));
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
		$path = ($this->shapes->objects(shape: $shape, predicate: 'path')[0] ?? null);
		if ($this->shapes->blocks(shape: $shape) === false || ($path['type'] ?? null) !== 'uri') {
			return [];
		}

		$values = [];
		if ($term['type'] !== 'literal') {
			$values = ($index[$term['value']][$path['value']] ?? []);
		}

		$failures = $this->countFailures(shape: $shape, count: count($values));
		foreach ($values as $value) {
			array_push($failures, ...$this->valueFailures(shape: $shape, term: $value, index: $index, depth: $depth));
		}

		$messages = [];
		foreach (array_unique($failures) as $failure) {
			$messages[] = $this->shapes->compact(iri: (string) $path['value']) . ': ' . $this->shapes->messageOf(shape: $shape, fallback: $failure);
		}

		return $messages;
	}//end propertyViolations()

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
	 * @param string                                                         $shape The shape.
	 * @param array<string, mixed>                                           $term  The value.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index The data graph.
	 * @param int                                                            $depth How deep this is nested.
	 *
	 * @return array<int, string> One default message per failed constraint.
	 */
	private function valueFailures(string $shape, array $term, array $index, int $depth): array {
		$failures = $this->terms->failures(shape: $shape, term: $term);

		foreach ($this->shapes->objects(shape: $shape, predicate: 'node') as $node) {
			if ($this->conforms(shape: (string) $node['value'], term: $term, index: $index, depth: $depth + 1) === false) {
				$failures[] = 'Value does not conform to ' . $this->shapes->label(shape: (string) $node['value']);
			}
		}

		foreach (['and', 'or', 'xone'] as $logic) {
			foreach ($this->shapes->objects(shape: $shape, predicate: $logic) as $list) {
				$members = $this->shapes->listOf(head: $list);
				array_push($failures, ...$this->listFailures(logic: $logic, members: $members, term: $term, index: $index, depth: $depth));
			}
		}

		foreach ($this->shapes->objects(shape: $shape, predicate: 'not') as $not) {
			if ($this->conforms(shape: (string) $not['value'], term: $term, index: $index, depth: $depth + 1) === true) {
				$failures[] = 'Value conforms to a shape it must not';
			}
		}

		return $failures;
	}//end valueFailures()

	/**
	 * What a value fails of one `sh:and`, `sh:or` or `sh:xone` list.
	 *
	 * @param string                                                         $logic   The constraint: and, or or xone.
	 * @param array<int, array<string, mixed>>                               $members The list's shapes.
	 * @param array<string, mixed>                                           $term    The value.
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index   The data graph.
	 * @param int                                                            $depth   How deep this is nested.
	 *
	 * @return array<int, string> The failure, or none.
	 */
	private function listFailures(string $logic, array $members, array $term, array $index, int $depth): array {
		$conforming = 0;
		foreach ($members as $member) {
			if ($this->conforms(shape: (string) $member['value'], term: $term, index: $index, depth: $depth + 1) === true) {
				$conforming++;
			}
		}

		$expected = match ($logic) {
			'and' => $conforming === count($members),
			'or' => $conforming > 0,
			default => $conforming === 1,
		};
		if ($expected === true) {
			return [];
		}

		return ['Value conforms to ' . $conforming . ' of the ' . count($members) . ' shapes of sh:' . $logic];
	}//end listFailures()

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

		foreach ($this->shapes->objects(shape: $shape, predicate: 'property') as $property) {
			if ($this->propertyViolations(shape: (string) $property['value'], term: $term, index: $index, depth: $depth) !== []) {
				return false;
			}
		}

		return true;
	}//end conforms()
}//end class
