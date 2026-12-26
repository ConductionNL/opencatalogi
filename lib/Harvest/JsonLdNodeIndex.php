<?php

/**
 * Turns one JSON-LD dataset node into an RDF index the SHACL validator reads.
 *
 * This is not a JSON-LD processor: no remote context is fetched. A key is
 * expanded from the document's inline `@context` (prefixes and term
 * definitions, with `"@type": "@id"` coercion), from the prefixes the DCAT
 * catalogues use (`dct:title`), as a full IRI, or from the plain DCAT terms a
 * catalogue writes against the DCAT-AP context (`title`, `contactPoint`). A key
 * none of these expand is left out.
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
 * A JSON-LD node and the nodes it holds inline, as subject => predicate => objects.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
 */
final class JsonLdNodeIndex {

	/**
	 * The rdf:type predicate.
	 */
	private const RDF_TYPE = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#type';

	/**
	 * The XML Schema namespace.
	 */
	private const XSD = 'http://www.w3.org/2001/XMLSchema#';

	/**
	 * How deep inline nodes are read.
	 */
	private const MAX_DEPTH = 4;

	/**
	 * The XML Schema datatype of a JSON scalar, by PHP type.
	 *
	 * @var array<string, string>
	 */
	private const SCALAR_DATATYPES = [
		'boolean' => 'boolean',
		'integer' => 'integer',
		'double' => 'decimal',
	];

	/**
	 * The document's terms.
	 *
	 * @var JsonLdTerms
	 */
	private JsonLdTerms $terms;

	/**
	 * The index being built.
	 *
	 * @var array<string, array<string, array<int, array<string, mixed>>>>
	 */
	private array $index = [];

	/**
	 * How deep the node being added is.
	 *
	 * @var integer
	 */
	private int $depth = 0;

	/**
	 * The count of blank nodes handed out.
	 *
	 * @var integer
	 */
	private int $blank = 0;

	/**
	 * The index of one node.
	 *
	 * @param array<string, mixed> $node    The dataset node.
	 * @param mixed                $context The document's `@context`.
	 *
	 * @return array{0: array<string, array<string, array<int, array<string, mixed>>>>, 1: string} The index and the node's id in it.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
	 */
	public function indexOf(array $node, mixed $context): array {
		$this->index = [];
		$this->blank = 0;
		$this->terms = new JsonLdTerms(context: [$context, ($node['@context'] ?? null)]);

		$this->depth = 0;
		$focus       = $this->addNode(node: $node);
		return [$this->index, $focus['value']];
	}//end indexOf()

	/**
	 * Add a node object to the index, and the nodes it holds inline.
	 *
	 * @param array<string, mixed> $node The node.
	 *
	 * @return array<string, mixed> The node's term (uri or bnode).
	 */
	private function addNode(array $node): array {
		$term = $this->nodeTerm(node: $node);
		$this->index[$term['value']] ??= [];
		if ($this->depth > self::MAX_DEPTH) {
			return $term;
		}

		$this->depth++;
		$this->addTypes(subject: $term['value'], types: $this->listed(value: ($node['@type'] ?? [])));
		foreach ($this->propertiesOf(node: $node) as $predicate => [$values, $isIri]) {
			$objects = $this->objectsOf(values: $values, isIri: $isIri);
			$this->index[$term['value']][$predicate] = array_merge(($this->index[$term['value']][$predicate] ?? []), $objects);
		}

		$this->depth--;
		return $term;
	}//end addNode()

	/**
	 * The RDF objects of a property's values; a value that is no object is left out.
	 *
	 * @param array<int, mixed> $values The property's values.
	 * @param bool              $isIri  Whether plain strings are IRIs.
	 *
	 * @return array<int, array<string, mixed>> The objects.
	 */
	private function objectsOf(array $values, bool $isIri): array {
		$objects = array_map(fn(mixed $value): ?array => $this->objectOf(value: $value, isIri: $isIri), $values);
		return array_values(array_filter($objects, 'is_array'));
	}//end objectsOf()

	/**
	 * A node's properties this index can expand: predicate => [values, string values are IRIs].
	 *
	 * @param array<string, mixed> $node The node.
	 *
	 * @return array<string, array{0: array<int, mixed>, 1: bool}> The properties.
	 */
	private function propertiesOf(array $node): array {
		$properties = [];
		foreach ($node as $key => $value) {
			$expanded = $this->terms->expandKey(key: (string) $key);
			if ($expanded !== null) {
				$properties[$expanded[0]] = [array_merge(($properties[$expanded[0]][0] ?? []), $this->listed(value: $value)), $expanded[1]];
			}
		}

		return $properties;
	}//end propertiesOf()

	/**
	 * Add a node's `@type`s as `rdf:type`.
	 *
	 * @param string            $subject The node.
	 * @param array<int, mixed> $types   The types as written.
	 *
	 * @return void
	 */
	private function addTypes(string $subject, array $types): void {
		foreach (array_filter($types, 'is_string') as $type) {
			$iri = ($this->terms->expand(name: $type)[0] ?? null);
			if ($iri !== null) {
				$this->index[$subject][self::RDF_TYPE][] = ['type' => 'uri', 'value' => $iri];
			}
		}
	}//end addTypes()

	/**
	 * A node's term: its `@id`, else a new blank node.
	 *
	 * @param array<string, mixed> $node The node.
	 *
	 * @return array<string, mixed> The term.
	 */
	private function nodeTerm(array $node): array {
		$id = $node['@id'] ?? null;
		if (is_string($id) === false || $id === '') {
			$this->blank++;
			$id = '_:jsonld' . $this->blank;
		}

		if (str_starts_with($id, '_:') === true) {
			return ['type' => 'bnode', 'value' => $id];
		}

		return ['type' => 'uri', 'value' => ($this->terms->expand(name: $id)[0] ?? $id)];
	}//end nodeTerm()

	/**
	 * One JSON-LD value as an RDF object.
	 *
	 * @param mixed $value The value.
	 * @param bool  $isIri Whether the term coerces a string to an IRI.
	 *
	 * @return array<string, mixed>|null The object, or null for a null value.
	 */
	private function objectOf(mixed $value, bool $isIri): ?array {
		if (is_array($value) === false) {
			return $this->scalarOf(value: $value, isIri: $isIri);
		}

		if (array_key_exists('@value', $value) === true) {
			return $this->literalOf(value: $value);
		}

		return $this->addNode(node: $value);
	}//end objectOf()

	/**
	 * A plain JSON value as an RDF term: a string (an IRI where the term
	 * coerces it), a boolean or a number as a typed literal.
	 *
	 * @param mixed $value The value.
	 * @param bool  $isIri Whether the term coerces a string to an IRI.
	 *
	 * @return array<string, mixed>|null The term, or null for null.
	 */
	private function scalarOf(mixed $value, bool $isIri): ?array {
		if (is_string($value) === true) {
			return self::stringTerm(value: $value, isIri: $isIri);
		}

		$datatype = (self::SCALAR_DATATYPES[gettype($value)] ?? null);
		if ($datatype === null) {
			return null;
		}

		return ['type' => 'literal', 'value' => (string) json_encode($value), 'datatype' => self::XSD . $datatype];
	}//end scalarOf()

	/**
	 * The term for a string value: an IRI when the term is typed `@id`, else a plain literal.
	 *
	 * @param string $value The value.
	 * @param bool   $isIri Whether the term is typed `@id`.
	 *
	 * @return array<string, string> The term.
	 */
	private static function stringTerm(string $value, bool $isIri): array {
		if ($isIri === true) {
			return ['type' => 'uri', 'value' => $value];
		}

		return ['type' => 'literal', 'value' => $value];
	}//end stringTerm()

	/**
	 * A value object (`@value` with `@type` or `@language`) as a literal.
	 *
	 * @param array<string, mixed> $value The value object.
	 *
	 * @return array<string, mixed>|null The literal.
	 */
	private function literalOf(array $value): ?array {
		$literal = $this->scalarOf(value: $value['@value'], isIri: false);
		if ($literal === null) {
			return null;
		}

		unset($literal['datatype']);
		if (is_string($value['@type'] ?? null) === true) {
			$literal['datatype'] = ($this->terms->expand(name: $value['@type'])[0] ?? $value['@type']);
			return $literal;
		}

		if (is_string($value['@language'] ?? null) === true) {
			$literal['lang'] = $value['@language'];
		}

		return $literal;
	}//end literalOf()

	/**
	 * A value as a list: a list as is, `@list` / `@set` unwrapped, anything else alone.
	 *
	 * @param mixed $value The value.
	 *
	 * @return array<int, mixed> The entries.
	 */
	private function listed(mixed $value): array {
		if (is_array($value) === true && array_is_list($value) === true) {
			return $value;
		}

		if (is_array($value) === true && is_array($value['@list'] ?? ($value['@set'] ?? null)) === true) {
			return array_values($value['@list'] ?? $value['@set']);
		}

		return [$value];
	}//end listed()

}//end class
