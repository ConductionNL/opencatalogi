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
 * @spec openspec/changes/harvest-observability/specs/harvest-observability/spec.md#requirement-dcat-datasets-are-validated-before-they-are-harvested-req-hob-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

/**
 * A JSON-LD node and the nodes it holds inline, as subject => predicate => objects.
 *
 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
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
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
	 */
	public function indexOf(array $node, mixed $context): array {
		$this->index = [];
		$this->blank = 0;
		$this->terms = new JsonLdTerms(context: [$context, ($node['@context'] ?? null)]);

		$focus = $this->addNode(node: $node, depth: 0);
		return [$this->index, $focus['value']];
	}//end indexOf()

	/**
	 * Add a node object to the index.
	 *
	 * @param array<string, mixed> $node  The node.
	 * @param int                  $depth How deep it is.
	 *
	 * @return array<string, mixed> The node's term (uri or bnode).
	 */
	private function addNode(array $node, int $depth): array {
		$term = $this->nodeTerm(node: $node);
		if ($depth > self::MAX_DEPTH) {
			return $term;
		}

		foreach ($node as $key => $value) {
			$key = (string) $key;
			if ($key === '@type') {
				$this->addTypes(subject: $term['value'], types: $this->listed(value: $value));
				continue;
			}

			$expanded = null;
			if (str_starts_with($key, '@') === false) {
				$expanded = $this->terms->expand(name: $key);
			}

			if ($expanded === null) {
				continue;
			}

			foreach ($this->listed(value: $value) as $entry) {
				$object = $this->objectOf(value: $entry, isIri: $expanded[1], depth: $depth);
				if ($object !== null) {
					$this->index[$term['value']][$expanded[0]][] = $object;
				}
			}
		}

		if (isset($this->index[$term['value']]) === false) {
			$this->index[$term['value']] = [];
		}

		return $term;
	}//end addNode()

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
		if (is_string($id) === true && $id !== '') {
			if (str_starts_with($id, '_:') === true) {
				return ['type' => 'bnode', 'value' => $id];
			}

			return ['type' => 'uri', 'value' => ($this->terms->expand(name: $id)[0] ?? $id)];
		}

		$this->blank++;
		return ['type' => 'bnode', 'value' => '_:jsonld' . $this->blank];
	}//end nodeTerm()

	/**
	 * One JSON-LD value as an RDF object.
	 *
	 * @param mixed $value The value.
	 * @param bool  $isIri Whether the term coerces a string to an IRI.
	 * @param int   $depth How deep the holding node is.
	 *
	 * @return array<string, mixed>|null The object, or null for a null value.
	 */
	private function objectOf(mixed $value, bool $isIri, int $depth): ?array {
		if (is_string($value) === true) {
			if ($isIri === true) {
				return ['type' => 'uri', 'value' => $value];
			}

			return ['type' => 'literal', 'value' => $value];
		}

		if (is_bool($value) === true) {
			return ['type' => 'literal', 'value' => json_encode($value), 'datatype' => self::XSD . 'boolean'];
		}

		if (is_int($value) === true) {
			return ['type' => 'literal', 'value' => (string) $value, 'datatype' => self::XSD . 'integer'];
		}

		if (is_float($value) === true) {
			return ['type' => 'literal', 'value' => (string) $value, 'datatype' => self::XSD . 'decimal'];
		}

		if (is_array($value) === false) {
			return null;
		}

		if (array_key_exists('@value', $value) === true) {
			return $this->literalOf(value: $value);
		}

		return $this->addNode(node: $value, depth: $depth + 1);
	}//end objectOf()

	/**
	 * A value object (`@value` with `@type` or `@language`) as a literal.
	 *
	 * @param array<string, mixed> $value The value object.
	 *
	 * @return array<string, mixed>|null The literal.
	 */
	private function literalOf(array $value): ?array {
		if ($value['@value'] === null) {
			return null;
		}

		$lexical = $value['@value'];
		if (is_bool($lexical) === true) {
			$lexical = json_encode($lexical);
		}

		$literal = ['type' => 'literal', 'value' => (string) $lexical];
		if (is_string($value['@type'] ?? null) === true) {
			$literal['datatype'] = ($this->terms->expand(name: $value['@type'])[0] ?? $value['@type']);
		} else if (is_string($value['@language'] ?? null) === true) {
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
