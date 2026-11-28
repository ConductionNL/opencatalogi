<?php

/**
 * The terms of a JSON-LD document, as far as this app expands them.
 *
 * From the inline `@context` (prefixes and term definitions, with
 * `"@type": "@id"` coercion), the prefixes the DCAT catalogues use, full
 * IRIs, and the plain DCAT-AP terms a catalogue writes against the DCAT-AP
 * context. A remote context (a string) is not fetched.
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
 * Expands JSON-LD keys and types to IRIs.
 *
 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
 */
final class JsonLdTerms {

	/**
	 * The plain DCAT-AP terms a catalogue writes without a prefix, and the
	 * ones whose string value is an IRI.
	 *
	 * @var array<string, array{0: string, 1: bool}>
	 */
	private const TERMS = [
		'Dataset' => ['dcat:Dataset', false],
		'Catalog' => ['dcat:Catalog', false],
		'Distribution' => ['dcat:Distribution', false],
		'title' => ['dct:title', false],
		'description' => ['dct:description', false],
		'identifier' => ['dct:identifier', false],
		'issued' => ['dct:issued', false],
		'modified' => ['dct:modified', false],
		'keyword' => ['dcat:keyword', false],
		'version' => ['dcat:version', false],
		'publisher' => ['dct:publisher', true],
		'creator' => ['dct:creator', true],
		'contactPoint' => ['dcat:contactPoint', true],
		'theme' => ['dcat:theme', true],
		'accessRights' => ['dct:accessRights', true],
		'license' => ['dct:license', true],
		'language' => ['dct:language', true],
		'landingPage' => ['dcat:landingPage', true],
		'distribution' => ['dcat:distribution', true],
		'accrualPeriodicity' => ['dct:accrualPeriodicity', true],
		'spatial' => ['dct:spatial', true],
		'temporal' => ['dct:temporal', true],
		'conformsTo' => ['dct:conformsTo', true],
		'status' => ['adms:status', true],
		'accessURL' => ['dcat:accessURL', true],
		'downloadURL' => ['dcat:downloadURL', true],
		'format' => ['dct:format', true],
		'mediaType' => ['dcat:mediaType', true],
	];

	/**
	 * The document's prefixes and terms: name => [IRI, value is an IRI].
	 *
	 * @var array<string, array{0: string, 1: bool}>
	 */
	private readonly array $context;

	/**
	 * Constructor.
	 *
	 * @param mixed $context A `@context`: an object, a list of them, or anything else for none.
	 */
	public function __construct(mixed $context) {
		$this->context = $this->contextOf(context: $context);
	}//end __construct()

	/**
	 * The prefixes and terms of a `@context`: an object, or a list of them.
	 * A remote context (a string) is not fetched.
	 *
	 * @param mixed $context The context.
	 *
	 * @return array<string, array{0: string, 1: bool}> The definitions.
	 */
	private function contextOf(mixed $context): array {
		if (is_array($context) === false) {
			return [];
		}

		if (array_is_list($context) === true) {
			$merged = [];
			foreach ($context as $part) {
				$merged = array_merge($merged, $this->contextOf(context: $part));
			}

			return $merged;
		}

		$definitions = [];
		foreach ($context as $name => $definition) {
			if (is_string($definition) === true) {
				$definitions[(string) $name] = [$definition, false];
			} else if (is_array($definition) === true && is_string($definition['@id'] ?? null) === true) {
				$definitions[(string) $name] = [$definition['@id'], ($definition['@type'] ?? null) === '@id'];
			}
		}

		return $definitions;
	}//end contextOf()

	/**
	 * Expand a key or type to an IRI.
	 *
	 * @param string $name The key.
	 *
	 * @return array{0: string, 1: bool}|null The IRI and whether its string values are IRIs; null when it cannot be expanded.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-1.2
	 */
	public function expand(string $name): ?array {
		if (isset($this->context[$name]) === true) {
			[$iri, $isIri] = $this->context[$name];
			return [($this->expandPrefixed(name: $iri) ?? $iri), $isIri];
		}

		if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $name) === 1) {
			return [$name, false];
		}

		$prefixed = $this->expandPrefixed(name: $name);
		if ($prefixed !== null) {
			return [$prefixed, $this->isIriTerm(iri: $prefixed)];
		}

		if (isset(self::TERMS[$name]) === true) {
			return [(string) $this->expandPrefixed(name: self::TERMS[$name][0]), self::TERMS[$name][1]];
		}

		return null;
	}//end expand()

	/**
	 * Expand `prefix:local` from the document's prefixes or the DCAT ones.
	 *
	 * @param string $name The compact name.
	 *
	 * @return string|null The IRI, or null when the prefix is unknown.
	 */
	private function expandPrefixed(string $name): ?string {
		$colon = strpos($name, ':');
		if ($colon === false || str_starts_with(substr($name, $colon), '://') === true) {
			return null;
		}

		$prefix = substr($name, 0, $colon);
		$local  = substr($name, $colon + 1);
		if (isset($this->context[$prefix]) === true) {
			return $this->context[$prefix][0] . $local;
		}

		if (isset(RdfDatasetNodes::PREFIXES[$prefix]) === true) {
			return RdfDatasetNodes::PREFIXES[$prefix] . $local;
		}

		return null;
	}//end expandPrefixed()

	/**
	 * Whether a prefixed DCAT term's string value names an IRI.
	 *
	 * @param string $iri The expanded term.
	 *
	 * @return bool True for the DCAT terms that point at a resource.
	 */
	private function isIriTerm(string $iri): bool {
		foreach (self::TERMS as $term) {
			if ($term[1] === true && $this->expandPrefixed(name: $term[0]) === $iri) {
				return true;
			}
		}

		return false;
	}//end isIriTerm()
}//end class
