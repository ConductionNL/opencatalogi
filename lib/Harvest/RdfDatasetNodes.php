<?php

/**
 * Turns a parsed RDF graph into the dataset nodes the DCAT JSON-LD fetcher hands over.
 *
 * Works on the plain index RDF parsers produce (subject, predicate, list of
 * objects). Every subject typed `dcat:Dataset` becomes a node keyed by its
 * IRI: `@id`, `@type`, and each property under its compact name (`dct:title`,
 * `dcat:keyword`), so one mapping serves a catalogue in any serialisation. A
 * literal is its lexical value, an IRI is `{"@id": ...}`, a blank node is
 * nested (two levels deep), and a property with several values is a list.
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

/**
 * Dataset nodes, by IRI, from an RDF index.
 *
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.2
 */
final class RdfDatasetNodes {

	/**
	 * The prefixes a compact name is written with, as the JSON-LD catalogues use them.
	 *
	 * @var array<string, string>
	 */
	public const PREFIXES = [
		'dcat' => 'http://www.w3.org/ns/dcat#',
		'dct' => 'http://purl.org/dc/terms/',
		'foaf' => 'http://xmlns.com/foaf/0.1/',
		'vcard' => 'http://www.w3.org/2006/vcard/ns#',
		'adms' => 'http://www.w3.org/ns/adms#',
		'skos' => 'http://www.w3.org/2004/02/skos/core#',
		'schema' => 'http://schema.org/',
		'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
		'owl' => 'http://www.w3.org/2002/07/owl#',
		'locn' => 'http://www.w3.org/ns/locn#',
		'prov' => 'http://www.w3.org/ns/prov#',
		'spdx' => 'http://spdx.org/rdf/terms#',
	];

	/**
	 * The rdf:type predicate.
	 */
	private const RDF_TYPE = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#type';

	/**
	 * The DCAT dataset class.
	 */
	private const DATASET = 'http://www.w3.org/ns/dcat#Dataset';

	/**
	 * How deep blank nodes are nested into a dataset.
	 */
	private const MAX_DEPTH = 2;

	/**
	 * The datasets of an RDF index, keyed by IRI, and a count of those without one.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index Subject => predicate => objects.
	 *
	 * @return array{datasets: array<string, array<string, mixed>>, withoutIri: int} The nodes, and the blank datasets skipped.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.2
	 */
	public function datasetsOf(array $index): array {
		$datasets   = [];
		$withoutIri = 0;
		foreach ($index as $subject => $properties) {
			if ($this->isDataset(properties: $properties) === false) {
				continue;
			}

			if (str_starts_with((string) $subject, '_:') === true) {
				$withoutIri++;
				continue;
			}

			$datasets[(string) $subject] = $this->datasetNode(subject: (string) $subject, properties: $properties, index: $index);
		}

		return ['datasets' => $datasets, 'withoutIri' => $withoutIri];
	}//end datasetsOf()

	/**
	 * One dataset as a JSON-LD node with its IRI.
	 *
	 * @param string               $subject    The dataset's IRI.
	 * @param array<string, mixed> $properties The dataset's properties in the index.
	 * @param array<string, mixed> $index      The whole RDF index.
	 *
	 * @return array<string, mixed> The node.
	 */
	private function datasetNode(string $subject, array $properties, array $index): array {
		return array_merge(['@id' => $subject], $this->nodeOf(properties: $properties, walk: ['index' => $index, 'depth' => 0]));
	}//end datasetNode()

	/**
	 * One node of an RDF index in the compact form a mapping reads: keys as
	 * `prefix:local`, one value as itself, several as a list, a blank node
	 * inline.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index   Subject => predicate => objects.
	 * @param string                                                         $subject The node.
	 *
	 * @return array<string, mixed> The node, with its `@id`.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-5.3
	 */
	public function compactNode(array $index, string $subject): array {
		return array_merge(['@id' => $subject], $this->nodeOf(properties: ($index[$subject] ?? []), walk: ['index' => $index, 'depth' => 0]));
	}//end compactNode()

	/**
	 * Whether a subject is typed dcat:Dataset.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $properties The subject's properties.
	 *
	 * @return bool
	 */
	private function isDataset(array $properties): bool {
		foreach (($properties[self::RDF_TYPE] ?? []) as $type) {
			if (($type['value'] ?? null) === self::DATASET) {
				return true;
			}
		}

		return false;
	}//end isDataset()

	/**
	 * One subject's properties as a compact node.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $properties The subject's properties.
	 * @param array{index: array<string, mixed>, depth: int}  $walk       The whole index, for blank nodes, and how deep this node is nested.
	 *
	 * @return array<string, mixed> The node, without `@id`.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function nodeOf(array $properties, array $walk): array {
		$index = $walk['index'];
		$depth = $walk['depth'];
		$node = [];
		foreach ($properties as $predicate => $objects) {
			$values = array_values(
				array_map(fn (array $object): mixed => $this->valueOf(index: $index, object: $object, predicate: (string) $predicate, depth: $depth), $objects)
			);
			$node[self::keyOf(predicate: (string) $predicate)] = self::oneOrMany(values: $values);
		}

		return $node;
	}//end nodeOf()

	/**
	 * The node key of a predicate: `@type` for rdf:type, else its compact form.
	 *
	 * @param string $predicate The predicate IRI.
	 *
	 * @return string The key.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function keyOf(string $predicate): string {
		if ($predicate === self::RDF_TYPE) {
			return '@type';
		}

		return self::compact(iri: $predicate);
	}//end keyOf()

	/**
	 * A single value as itself, more (or none) as the list.
	 *
	 * @param list<mixed> $values The predicate's values.
	 *
	 * @return mixed The value or the list.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function oneOrMany(array $values): mixed {
		if (count($values) === 1) {
			return $values[0];
		}

		return $values;
	}//end oneOrMany()

	/**
	 * One object: a literal's lexical value, an IRI, or a nested blank node.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>> $index     The whole index.
	 * @param array<string, mixed>                                           $object    The object.
	 * @param string                                                         $predicate The predicate it is the object of.
	 * @param int                                                            $depth     How deep its subject is nested.
	 *
	 * @return mixed The value.
	 */
	private function valueOf(array $index, array $object, string $predicate, int $depth): mixed {
		$value = (string) ($object['value'] ?? '');
		if (($object['type'] ?? null) === 'literal') {
			return $value;
		}

		if ($predicate === self::RDF_TYPE) {
			return self::compact(iri: $value);
		}

		if (($object['type'] ?? null) === 'bnode' && $depth < self::MAX_DEPTH && isset($index[$value]) === true) {
			return $this->nodeOf(properties: $index[$value], walk: ['index' => $index, 'depth' => ($depth + 1)]);
		}

		return ['@id' => $value];
	}//end valueOf()

	/**
	 * An IRI's compact name under the known prefixes, or the IRI itself.
	 *
	 * @param string $iri The IRI.
	 *
	 * @return string The compact name.
	 */
	private static function compact(string $iri): string {
		foreach (self::PREFIXES as $prefix => $namespace) {
			if (str_starts_with($iri, $namespace) === true && strlen($iri) > strlen($namespace)) {
				return $prefix . ':' . substr($iri, strlen($namespace));
			}
		}

		return $iri;
	}//end compact()
}//end class
