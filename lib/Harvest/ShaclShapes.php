<?php

/**
 * A SHACL shapes graph, and what the validator reads from it.
 *
 * The bundled shapes are DCAT-AP 3.0.0 and the DCAT-AP-NL 3.0 additions, as
 * Geonovum publishes them (CC-BY-4.0, see the header of each file).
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

use EasyRdf\Graph;
use RuntimeException;
use Throwable;

/**
 * Shapes as an RDF index: subject => predicate => objects.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
 */
final class ShaclShapes {

	/**
	 * The shapes this app bundles.
	 *
	 * @var array<int, string>
	 */
	public const BUNDLED = [
		__DIR__ . '/shapes/dcat-ap-3.0.0.ttl',
		__DIR__ . '/shapes/dcat-ap-nl-3.0.ttl',
	];

	/**
	 * The SHACL namespace.
	 */
	public const SH = 'http://www.w3.org/ns/shacl#';

	/**
	 * The predicate DCAT-AP-NL writes its messages with.
	 */
	private const EUSH_MESSAGE = 'https://purl.eu/ns/shacl#message';

	/**
	 * The RDF namespace.
	 */
	private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

	/**
	 * Prefixes a path or a term is shown with, beside the DCAT ones.
	 *
	 * @var array<string, string>
	 */
	private const SHOWN_PREFIXES = [
		'dcatap' => 'http://data.europa.eu/r5r/',
		'sh' => self::SH,
		'xsd' => 'http://www.w3.org/2001/XMLSchema#',
		'rdf' => self::RDF,
	];

	/**
	 * The parsed bundled shapes, read once per process.
	 *
	 * @var array<string, array<string, array<int, array<string, mixed>>>>|null
	 */
	private static ?array $bundledIndex = null;

	/**
	 * The shapes.
	 *
	 * @var array<string, array<string, array<int, array<string, mixed>>>>
	 */
	private readonly array $index;

	/**
	 * Constructor.
	 *
	 * @param array<string, array<string, array<int, array<string, mixed>>>>|null $index The shapes, or null for the bundled ones.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function __construct(?array $index = null) {
		if ($index === null) {
			$index = $this->bundledIndex();
		}

		$this->index = $index;
	}//end __construct()

	/**
	 * These shapes with one more shapes document, in Turtle.
	 *
	 * @param string $turtle The shapes.
	 * @param string $name   Where they come from, for the error.
	 *
	 * @return self Both.
	 *
	 * @throws RuntimeException When the shapes cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function with(string $turtle, string $name): self {
		$index = $this->index;
		// EasyRdf numbers blank nodes _:genid1.. per parse, so each document's
		// blank nodes get a label of their own before they are merged.
		$prefix = '_:' . substr(sha1($name . "\0" . $turtle), 0, 12) . '-';
		foreach ($this->parse(turtle: $turtle, name: $name) as $subject => $predicates) {
			$subject = $this->ownBlankNode(label: (string) $subject, prefix: $prefix);
			foreach ($predicates as $predicate => $objects) {
				$objects = $this->withOwnBlankNodes(objects: $objects, prefix: $prefix);
				$index[$subject][$predicate] = array_merge(($index[$subject][$predicate] ?? []), $objects);
			}
		}

		return new self(index: $index);
	}//end with()

	/**
	 * The objects with every blank node relabelled under this document's prefix.
	 *
	 * @param array<int, array<string, mixed>> $objects The objects of one predicate.
	 * @param string                           $prefix  The document's blank-node prefix.
	 *
	 * @return array<int, array<string, mixed>> The objects.
	 */
	private function withOwnBlankNodes(array $objects, string $prefix): array {
		foreach ($objects as $key => $object) {
			if (($object['type'] ?? null) === 'bnode') {
				$objects[$key]['value'] = $this->ownBlankNode(label: (string) $object['value'], prefix: $prefix);
			}
		}

		return $objects;
	}//end withOwnBlankNodes()

	/**
	 * A blank node label made unique to one shapes document; other labels unchanged.
	 *
	 * @param string $label  The label as parsed.
	 * @param string $prefix The document's blank node prefix.
	 *
	 * @return string The label.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	private function ownBlankNode(string $label, string $prefix): string {
		if (str_starts_with($label, '_:') === false) {
			return $label;
		}

		return $prefix . substr($label, 2);
	}//end ownBlankNode()

	/**
	 * The shapes with `sh:targetClass` the class.
	 *
	 * @param string $class The class IRI.
	 *
	 * @return array<int, string> The shape ids.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function targeting(string $class): array {
		$shapes = [];
		foreach ($this->index as $shape => $predicates) {
			foreach (($predicates[self::SH . 'targetClass'] ?? []) as $target) {
				if (($target['value'] ?? null) === $class) {
					$shapes[] = $shape;
				}
			}
		}

		return $shapes;
	}//end targeting()

	/**
	 * The objects of a shape's `sh:` predicate.
	 *
	 * @param string $shape     The shape.
	 * @param string $predicate The local name in the SHACL namespace.
	 *
	 * @return array<int, array<string, mixed>> The objects.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function objects(string $shape, string $predicate): array {
		return ($this->index[$shape][self::SH . $predicate] ?? []);
	}//end objects()

	/**
	 * The first object's value of a shape's `sh:` predicate.
	 *
	 * @param string $shape     The shape.
	 * @param string $predicate The local name.
	 *
	 * @return string|null The value, or null when the shape has none.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function value(string $shape, string $predicate): ?string {
		$value = ($this->objects(shape: $shape, predicate: $predicate)[0]['value'] ?? null);
		if ($value === null) {
			return null;
		}

		return (string) $value;
	}//end value()

	/**
	 * A shape's whole-number constraint.
	 *
	 * @param string $shape     The shape.
	 * @param string $predicate The `sh:` local name.
	 *
	 * @return int|null The number, or null when the shape has none.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function number(string $shape, string $predicate): ?int {
		$value = $this->value(shape: $shape, predicate: $predicate);
		if (is_numeric($value) === false) {
			return null;
		}

		return (int) $value;
	}//end number()

	/**
	 * Whether a shape is switched on and reports violations (the default severity).
	 *
	 * @param string $shape The shape.
	 *
	 * @return bool True when its findings block.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function blocks(string $shape): bool {
		if ($this->value(shape: $shape, predicate: 'deactivated') === 'true') {
			return false;
		}

		return ($this->value(shape: $shape, predicate: 'severity') ?? (self::SH . 'Violation')) === self::SH . 'Violation';
	}//end blocks()

	/**
	 * The members of an RDF list.
	 *
	 * @param array<string, mixed> $head The list's first node.
	 *
	 * @return array<int, array<string, mixed>> The members.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function listOf(array $head): array {
		$members = [];
		$node    = ($head['value'] ?? null);
		$seen    = [];
		while (is_string($node) === true && $node !== self::RDF . 'nil' && isset($seen[$node]) === false) {
			$seen[$node] = true;
			if (isset($this->index[$node][self::RDF . 'first'][0]) === true) {
				$members[] = $this->index[$node][self::RDF . 'first'][0];
			}

			$node = ($this->index[$node][self::RDF . 'rest'][0]['value'] ?? null);
		}

		return $members;
	}//end listOf()

	/**
	 * The message a shape carries (`sh:message`, or DCAT-AP-NL's
	 * `eush:message`), English or untagged first, else the fallback.
	 *
	 * @param string $shape    The shape.
	 * @param string $fallback The constraint's own message.
	 *
	 * @return string The message.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function messageOf(string $shape, string $fallback): string {
		$messages = array_merge(
			($this->index[$shape][self::SH . 'message'] ?? []),
			($this->index[$shape][self::EUSH_MESSAGE] ?? [])
		);
		$chosen   = null;
		foreach ($messages as $message) {
			if (in_array(($message['lang'] ?? ''), ['en', ''], true) === true) {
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
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function label(string $shape): string {
		$name = $this->value(shape: $shape, predicate: 'name');
		if ($name !== null && $name !== '') {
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
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.1
	 */
	public function compact(string $iri): string {
		$fitting = array_filter(
			array_merge(RdfDatasetNodes::PREFIXES, self::SHOWN_PREFIXES),
			static fn(string $namespace): bool => str_starts_with($iri, $namespace) === true && $iri !== $namespace
		);
		$prefix  = array_key_first($fitting);
		if ($prefix === null) {
			return $iri;
		}

		return $prefix . ':' . substr($iri, strlen($fitting[$prefix]));
	}//end compact()

	/**
	 * The bundled shapes, parsed once.
	 *
	 * @return array<string, array<string, array<int, array<string, mixed>>>> The index.
	 */
	private function bundledIndex(): array {
		if (self::$bundledIndex === null) {
			$shapes = new self(index: []);
			foreach (self::BUNDLED as $file) {
				$shapes = $shapes->with(turtle: (string) file_get_contents($file), name: basename($file));
			}

			self::$bundledIndex = $shapes->index;
		}

		return self::$bundledIndex;
	}//end bundledIndex()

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
	private function parse(string $turtle, string $name): array {
		$graph = new Graph();
		try {
			$graph->parse((string) preg_replace('/\b(true|false)([;,.])/', '$1 $2', $turtle), 'turtle');
		} catch (Throwable $e) {
			throw new RuntimeException('The shapes in ' . $name . ' could not be read: ' . $e->getMessage(), 0, $e);
		}

		return $graph->toRdfPhp();
	}//end parse()
}//end class
