<?php

/**
 * The SHACL Core checks on one value that need no other shape: node kind,
 * datatype, `sh:in`, pattern and length.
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

/**
 * Checks a value (an RDF term) against one shape's value constraints.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
 */
final class ShaclTermChecks {

	/**
	 * The term types each `sh:nodeKind` allows.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const NODE_KINDS = [
		ShaclShapes::SH . 'IRI' => ['uri'],
		ShaclShapes::SH . 'BlankNode' => ['bnode'],
		ShaclShapes::SH . 'Literal' => ['literal'],
		ShaclShapes::SH . 'BlankNodeOrIRI' => ['uri', 'bnode'],
		ShaclShapes::SH . 'BlankNodeOrLiteral' => ['bnode', 'literal'],
		ShaclShapes::SH . 'IRIOrLiteral' => ['uri', 'literal'],
	];

	/**
	 * Constructor.
	 *
	 * @param ShaclShapes $shapes The shapes graph.
	 */
	public function __construct(
		private readonly ShaclShapes $shapes,
	) {
	}//end __construct()

	/**
	 * What a value fails of a shape's node kind, datatype, `sh:in`, pattern and lengths.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> One default message per failed constraint.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function failures(string $shape, array $term): array {
		return array_merge(
			$this->kindFailures(shape: $shape, term: $term),
			$this->datatypeFailures(shape: $shape, term: $term),
			$this->inFailures(shape: $shape, term: $term),
			$this->patternFailures(shape: $shape, term: $term),
			$this->lengthFailures(shape: $shape, text: (string) ($term['value'] ?? ''))
		);
	}//end failures()

	/**
	 * What a value fails of `sh:nodeKind`.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failure, or none.
	 */
	private function kindFailures(string $shape, array $term): array {
		$kind = $this->shapes->value(shape: $shape, predicate: 'nodeKind');
		if ($kind === null || in_array(($term['type'] ?? null), (self::NODE_KINDS[$kind] ?? ['uri', 'bnode', 'literal']), true) === true) {
			return [];
		}

		return ['Value does not have node kind ' . $this->shapes->compact(iri: $kind)];
	}//end kindFailures()

	/**
	 * What a value fails of `sh:datatype`.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failure, or none.
	 */
	private function datatypeFailures(string $shape, array $term): array {
		$datatype = $this->shapes->value(shape: $shape, predicate: 'datatype');
		if ($datatype === null || $this->datatypeOf(term: $term) === $datatype) {
			return [];
		}

		return ['Value does not have datatype ' . $this->shapes->compact(iri: $datatype)];
	}//end datatypeFailures()

	/**
	 * What a value fails of `sh:in`.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failures.
	 */
	private function inFailures(string $shape, array $term): array {
		$failures = [];
		foreach ($this->shapes->objects(shape: $shape, predicate: 'in') as $list) {
			if ($this->isIn(term: $term, list: $this->shapes->listOf(head: $list)) === false) {
				$failures[] = 'Value is not in the allowed list';
			}
		}

		return $failures;
	}//end inFailures()

	/**
	 * What a value fails of `sh:pattern`; a blank node never matches.
	 *
	 * @param string               $shape The shape.
	 * @param array<string, mixed> $term  The value.
	 *
	 * @return array<int, string> The failure, or none.
	 */
	private function patternFailures(string $shape, array $term): array {
		$pattern = $this->shapes->value(shape: $shape, predicate: 'pattern');
		if ($pattern === null) {
			return [];
		}

		if ($term['type'] !== 'bnode' && $this->matches(pattern: $pattern, text: (string) $term['value']) === true) {
			return [];
		}

		return ['Value does not match the pattern ' . $pattern];
	}//end patternFailures()

	/**
	 * What a value's text fails of `sh:minLength` and `sh:maxLength`.
	 *
	 * @param string $shape The shape.
	 * @param string $text  The value's text.
	 *
	 * @return array<int, string> The failures.
	 */
	private function lengthFailures(string $shape, string $text): array {
		$failures  = [];
		$minLength = $this->shapes->number(shape: $shape, predicate: 'minLength');
		if ($minLength !== null && mb_strlen($text) < $minLength) {
			$failures[] = 'Value is shorter than ' . $minLength . ' characters';
		}

		$maxLength = $this->shapes->number(shape: $shape, predicate: 'maxLength');
		if ($maxLength !== null && mb_strlen($text) > $maxLength) {
			$failures[] = 'Value is longer than ' . $maxLength . ' characters';
		}

		return $failures;
	}//end lengthFailures()

	/**
	 * Whether text matches a SHACL (XPath) pattern; a pattern PHP cannot read matches nothing.
	 *
	 * @param string $pattern The pattern.
	 * @param string $text    The text.
	 *
	 * @return bool True when it matches.
	 */
	private function matches(string $pattern, string $text): bool {
		set_error_handler(static fn(): bool => true);
		try {
			$matched = preg_match('/' . str_replace('/', '\/', $pattern) . '/u', $text);
		} finally {
			restore_error_handler();
		}

		return $matched === 1;
	}//end matches()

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

		if (($term['datatype'] ?? '') !== '') {
			return (string) $term['datatype'];
		}

		if (($term['lang'] ?? '') !== '') {
			return 'http://www.w3.org/1999/02/22-rdf-syntax-ns#langString';
		}

		return 'http://www.w3.org/2001/XMLSchema#string';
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
}//end class
