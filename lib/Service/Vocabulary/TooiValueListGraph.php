<?php

/**
 * OpenCatalogi TOOI value-list graph: a TOOI download as the graph OpenRegister imports.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Vocabulary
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
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Vocabulary;

use InvalidArgumentException;

/**
 * Turns the JSON download of a TOOI value list into the `{"@graph": [...]}`
 * document OpenRegister's `importJsonLd()` reads.
 *
 * The TOOI repository serves expanded JSON-LD: a top-level LIST of nodes whose
 * `@type` is a list of IRIs. OpenRegister reads a `@graph` envelope and a
 * single `@type`, so both are rewritten here. A collection-based list (`ccw_`)
 * carries no `skos:ConceptScheme` at all: its concepts live in the TOOI core
 * thesaurus, and the list node itself is what groups them, so that node
 * becomes the scheme. Grouping concepts (`Groeperingsconcept`) only structure
 * the TOOI page and are left out.
 *
 * A TOOI organisation register (`rwc_`, a `RegisterwaardelijstCompleet`) holds
 * no SKOS at all: each organisation is a node of its own type (Gemeente,
 * Waterschap, ...) with an `organisatiecode` and a preferred name. Every
 * current organisation becomes a concept with that name as its Dutch
 * `prefLabel` and its code as `notation`. A historical version, and an
 * organisation with an end date, are left out, so the import deprecates an
 * organisation once it ends instead of offering it for activation.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
 */
class TooiValueListGraph {

	/**
	 * The SKOS namespace.
	 *
	 * @var string
	 */
	private const SKOS = 'http://www.w3.org/2004/02/skos/core#';

	/**
	 * The local type name of a TOOI value-list node.
	 *
	 * @var string
	 */
	private const VALUE_LIST_SUFFIX = 'Conceptwaardelijst';

	/**
	 * The local type name of a TOOI organisation register node.
	 *
	 * @var string
	 */
	private const REGISTER_LIST_SUFFIX = 'RegisterwaardelijstCompleet';

	/**
	 * The TOOI ontology namespace the organisation registers use.
	 *
	 * @var string
	 */
	private const TOOI_ONT = 'https://identifier.overheid.nl/tooi/def/ont/';

	/**
	 * The PROV predicate a historical version of an organisation carries.
	 *
	 * @var string
	 */
	private const SPECIALIZATION_OF = 'http://www.w3.org/ns/prov#specializationOf';

	/**
	 * The local type name of a TOOI grouping concept.
	 *
	 * @var string
	 */
	private const GROUPING = 'Groeperingsconcept';

	/**
	 * The OWL version predicate OpenRegister stores as the scheme's version.
	 *
	 * @var string
	 */
	private const VERSION_INFO = 'http://www.w3.org/2002/07/owl#versionInfo';

	/**
	 * The longest version OpenRegister's scheme column holds.
	 *
	 * @var integer
	 */
	private const VERSION_MAX = 100;

	/**
	 * The import document and the concept uris of one download.
	 *
	 * @param mixed  $decoded   The decoded download.
	 * @param string $schemeUri The uri the scheme is stored under.
	 *
	 * @return array{jsonLd: array{"@graph": array<int, array<string, mixed>>}, conceptUris: array<int, string>}
	 *
	 * @throws InvalidArgumentException When the download holds no scheme or no concept.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
	 */
	public function build(mixed $decoded, string $schemeUri): array {
		$nodes = $this->nodesOf(decoded: $decoded);
		$scheme = $this->schemeNode(nodes: $nodes, schemeUri: $schemeUri);

		[$concepts, $uris] = $this->conceptsOf(nodes: $nodes, schemeUri: $schemeUri);
		if ($uris === []) {
			throw new InvalidArgumentException('The download of ' . $schemeUri . ' holds no concept.');
		}

		return ['jsonLd' => ['@graph' => array_merge([$scheme], $concepts)], 'conceptUris' => $uris];
	}//end build()

	/**
	 * The concept nodes of the download, tied to the scheme, with their URIs.
	 *
	 * @param array<int, array<string, mixed>> $nodes     The download's nodes.
	 * @param string                           $schemeUri The scheme they belong to.
	 *
	 * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>} The concept nodes and their URIs.
	 */
	private function conceptsOf(array $nodes, string $schemeUri): array {
		$concepts = [];
		$uris = [];
		foreach ($nodes as $node) {
			$concept = $this->conceptFor(node: $node, schemeUri: $schemeUri);
			if ($concept !== null) {
				$concepts[] = $concept;
				$uris[] = (string)$concept['@id'];
			}
		}

		return [$concepts, $uris];
	}//end conceptsOf()

	/**
	 * One download node as a concept of the scheme, null when it is none.
	 *
	 * @param array<string, mixed> $node      The node.
	 * @param string               $schemeUri The scheme it belongs to.
	 *
	 * @return array<string, mixed>|null
	 */
	private function conceptFor(array $node, string $schemeUri): ?array {
		if ($this->isOrganisation(node: $node) === true) {
			$node = $this->organisationConcept(node: $node);
		}

		if ($this->isConcept(node: $node) === false) {
			return null;
		}

		$node['@type'] = self::SKOS . 'Concept';
		$node[self::SKOS . 'inScheme'] = [['@id' => $schemeUri]];

		return $node;
	}//end conceptFor()

	/**
	 * Whether a node is a current organisation of a TOOI organisation register.
	 *
	 * @param array<string, mixed> $node The node.
	 *
	 * @return bool True for an organisation with a code and a name, not ended and not a historical version.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	private function isOrganisation(array $node): bool {
		return self::literal(node: $node, predicate: self::TOOI_ONT . 'organisatiecode') !== ''
			&& $this->organisationName(node: $node) !== ''
			&& isset($node[self::SPECIALIZATION_OF]) === false
			&& isset($node[self::TOOI_ONT . 'einddatum']) === false;
	}//end isOrganisation()

	/**
	 * An organisation node as a SKOS concept: its preferred name as the Dutch label, its code as notation.
	 *
	 * @param array<string, mixed> $node The organisation node.
	 *
	 * @return array<string, mixed> The node typed as a concept.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	private function organisationConcept(array $node): array {
		$node['@type'] = [self::SKOS . 'Concept'];
		$node[self::SKOS . 'prefLabel'] = [['@value' => $this->organisationName(node: $node), '@language' => 'nl']];
		$node[self::SKOS . 'notation'] = [['@value' => self::literal(node: $node, predicate: self::TOOI_ONT . 'organisatiecode')]];

		return $node;
	}//end organisationConcept()

	/**
	 * The name an organisation is known by: the preferred name with its kind, else its label.
	 *
	 * @param array<string, mixed> $node The organisation node.
	 *
	 * @return string The name, or '' when it has none.
	 */
	private function organisationName(array $node): string {
		$name = self::literal(node: $node, predicate: self::TOOI_ONT . 'voorkeursnaamInclSoort');
		if ($name !== '') {
			return $name;
		}

		return self::literal(node: $node, predicate: 'http://www.w3.org/2000/01/rdf-schema#label');
	}//end organisationName()

	/**
	 * The first literal value of a predicate, trimmed.
	 *
	 * @param array<string, mixed> $node      The node.
	 * @param string               $predicate The predicate IRI.
	 *
	 * @return string The value, or ''.
	 */
	private static function literal(array $node, string $predicate): string {
		$value = ($node[$predicate][0]['@value'] ?? '');
		if (is_scalar($value) === false) {
			return '';
		}

		return trim((string)$value);
	}//end literal()

	/**
	 * The node list of a download: a top-level list, or a `@graph` envelope.
	 *
	 * @param mixed $decoded The decoded download.
	 *
	 * @return array<int, array<string, mixed>> The nodes with an `@id`.
	 *
	 * @throws InvalidArgumentException When it is neither.
	 */
	private function nodesOf(mixed $decoded): array {
		$decoded = $this->unwrapped(decoded: $decoded);
		if (is_array($decoded) === false || array_is_list($decoded) === false) {
			throw new InvalidArgumentException('The download is not a JSON-LD node list.');
		}

		return array_values(
			array_filter(
				$decoded,
				static fn (mixed $node): bool => is_array($node) === true && is_string($node['@id'] ?? null) === true
			)
		);
	}//end nodesOf()

	/**
	 * The `@graph` list of an envelope, or the download itself when it has none.
	 *
	 * @param mixed $decoded The decoded download.
	 *
	 * @return mixed The graph list, or the download as given.
	 */
	private function unwrapped(mixed $decoded): mixed {
		if (is_array($decoded) === true && is_array($decoded['@graph'] ?? null) === true) {
			return $decoded['@graph'];
		}

		return $decoded;
	}//end unwrapped()

	/**
	 * The scheme node, stored under the configured uri.
	 *
	 * The download's own `skos:ConceptScheme` when it has one, else its value-list node.
	 *
	 * @param array<int, array<string, mixed>> $nodes     The nodes.
	 * @param string                           $schemeUri The uri the scheme is stored under.
	 *
	 * @return array<string, mixed> The scheme node.
	 *
	 * @throws InvalidArgumentException When neither is there.
	 */
	private function schemeNode(array $nodes, string $schemeUri): array {
		foreach ($nodes as $node) {
			if (in_array(self::SKOS . 'ConceptScheme', $this->typesOf(node: $node), true) === true) {
				return $this->asScheme(node: $node, schemeUri: $schemeUri);
			}
		}

		$listNode = $this->firstListNode(nodes: $nodes);
		if ($listNode === null) {
			throw new InvalidArgumentException('The download of ' . $schemeUri . ' holds no scheme or value-list node.');
		}

		return $this->asScheme(node: $listNode, schemeUri: $schemeUri);
	}//end schemeNode()

	/**
	 * The first node that marks a value list or a register list, or null when there is none.
	 *
	 * @param array<int, array<string, mixed>> $nodes The nodes.
	 *
	 * @return array<string, mixed>|null The node, or null.
	 */
	private function firstListNode(array $nodes): ?array {
		foreach ($nodes as $node) {
			if ($this->isListNode(types: $this->typesOf(node: $node)) === true) {
				return $node;
			}
		}

		return null;
	}//end firstListNode()

	/**
	 * Whether a node's types mark it as a value list or a register list.
	 *
	 * @param array<int, string> $types The node's types.
	 *
	 * @return bool
	 */
	private function isListNode(array $types): bool {
		return $this->hasLocalType(types: $types, suffix: self::VALUE_LIST_SUFFIX) === true
			|| $this->hasLocalType(types: $types, suffix: self::REGISTER_LIST_SUFFIX) === true;
	}//end isListNode()

	/**
	 * A node retyped as the scheme under the configured uri, keeping its labels.
	 *
	 * @param array<string, mixed> $node      The node.
	 * @param string               $schemeUri The uri the scheme is stored under.
	 *
	 * @return array<string, mixed> The scheme node.
	 */
	private function asScheme(array $node, string $schemeUri): array {
		$node[self::VERSION_INFO] = $this->versionOf(node: $node);
		if ($node[self::VERSION_INFO] === []) {
			unset($node[self::VERSION_INFO]);
		}

		$node['@id'] = $schemeUri;
		$node['@type'] = self::SKOS . 'ConceptScheme';

		return $node;
	}//end asScheme()

	/**
	 * The scheme's version: its `owl:versionInfo` when that is a version, else the list's number.
	 *
	 * TOOI writes a change note into `owl:versionInfo` on some lists ("Vereenvoudigde
	 * structuur, ..."); the version itself is the last segment of the list's id
	 * (`.../ccw_plooi_documenthandelingen/2`).
	 *
	 * @param array<string, mixed> $node The scheme or value-list node.
	 *
	 * @return array<int, array{"@value": string}> The literal, or none.
	 */
	private function versionOf(array $node): array {
		$info = ($node[self::VERSION_INFO][0]['@value'] ?? null);
		if (is_string($info) === true && $info !== '' && mb_strlen($info) <= self::VERSION_MAX) {
			return [['@value' => $info]];
		}

		$last = substr((string)strrchr('/' . (string)$node['@id'], '/'), 1);
		if (ctype_digit($last) === true) {
			return [['@value' => $last]];
		}

		return [];
	}//end versionOf()

	/**
	 * Whether a node is a concept of the list (not a grouping concept).
	 *
	 * @param array<string, mixed> $node The node.
	 *
	 * @return bool
	 */
	private function isConcept(array $node): bool {
		$types = $this->typesOf(node: $node);

		return in_array(self::SKOS . 'Concept', $types, true) === true
			&& $this->hasLocalType(types: $types, suffix: self::GROUPING) === false;
	}//end isConcept()

	/**
	 * The `@type` of a node as a list of strings.
	 *
	 * @param array<string, mixed> $node The node.
	 *
	 * @return array<int, string>
	 */
	private function typesOf(array $node): array {
		$types = ($node['@type'] ?? []);
		if (is_string($types) === true) {
			return [$types];
		}

		if (is_array($types) === false) {
			return [];
		}

		return array_values(array_filter($types, 'is_string'));
	}//end typesOf()

	/**
	 * Whether one of the types ends in the given local name.
	 *
	 * @param array<int, string> $types  The types.
	 * @param string             $suffix The local name.
	 *
	 * @return bool
	 */
	private function hasLocalType(array $types, string $suffix): bool {
		foreach ($types as $type) {
			if (str_ends_with($type, $suffix) === true) {
				return true;
			}
		}

		return false;
	}//end hasLocalType()
}//end class
