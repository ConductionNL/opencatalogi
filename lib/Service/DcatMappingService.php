<?php

/**
 * OpenCatalogi DCAT mapping service.
 *
 * Pure, dependency-free mapping layer that turns OpenCatalogi publication
 * objects into DCAT-AP-NL graph fragments. The property mapping is declared on
 * the OpenRegister schema via an `x-dcat` extension (mirroring how
 * `x-openregister-lifecycle` and `x-openregister-notifications` declare
 * behaviour on schemas); schemas without an annotation fall back to a
 * conservative built-in default, and a schema MAY opt out entirely with
 * `"x-dcat": false`.
 *
 * This class has NO Nextcloud dependencies so the mapping and mandatory-property
 * completion chain are fully unit-testable in isolation.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;

/**
 * Maps OpenCatalogi publications to DCAT-AP-NL dataset/distribution fragments.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 *
 * @spec openspec/changes/dcat-ap-harvest/tasks.md#task-2-dcat-mapping-layer-x-dcat-defaults
 */
class DcatMappingService {

	/**
	 * The conservative default property map used when a schema carries no
	 * `x-dcat` annotation. Keys are DCAT-AP-NL property IRIs (CURIE form),
	 * values are dot/bracket paths into the publication object.
	 *
	 * @var array<string, string>
	 */
	public const DEFAULT_MAPPING = [
		'dct:title' => 'title',
		'dct:description' => 'description',
		'dcat:keyword' => 'tags[]',
		'dcat:theme' => 'category',
		'dct:license' => 'license',
		'dct:source' => 'source',
	];

	/**
	 * The DCAT properties whose value may be language-keyed (`{nl: ..., en: ...}`,
	 * as OpenRegister returns a translatable field with all its translations).
	 * Each language present becomes its own language-tagged literal
	 * (publication-translations REQ-PTR-002).
	 *
	 * @var array<int, string>
	 */
	public const LANGUAGE_TAGGED = ['dct:title', 'dct:description'];

	/**
	 * Constructor.
	 *
	 * @param DcatVocabularyService $vocabulary The HVD-category / data-theme resolver.
	 * @param DcatDistributionMapper $distributions The file-to-distribution mapper.
	 */
	public function __construct(
		private readonly DcatVocabularyService $vocabulary,
		private readonly DcatDistributionMapper $distributions = new DcatDistributionMapper(),
	) {

	}//end __construct()

	/**
	 * Build the DCAT-AP-NL JSON-LD `@context` shared by every emitted document.
	 *
	 * @return array<string, string> The JSON-LD context prefixes.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-per-catalog-dcat-ap-nl-document-endpoint-dcat-001
	 */
	public function context(): array {
		return [
			'dcat' => 'http://www.w3.org/ns/dcat#',
			'dcatap' => 'http://data.europa.eu/r5r/',
			'dct' => 'http://purl.org/dc/terms/',
			'dqv' => 'http://www.w3.org/ns/dqv#',
			'foaf' => 'http://xmlns.com/foaf/0.1/',
			'vcard' => 'http://www.w3.org/2006/vcard/ns#',
			'hydra' => 'http://www.w3.org/ns/hydra/core#',
			'profile' => 'https://data.overheid.nl/dcat-ap-nl/3.0',
			'spdx' => 'http://spdx.org/rdf/terms#',
		];

	}//end context()

	/**
	 * Resolve the optional `x-dcat.hvd` block from a schema annotation.
	 *
	 * @param array<string, mixed>|null $schema The OpenRegister schema array.
	 *
	 * @return array{categoryProperty?: string, legislation?: string}|null The HVD config, or null.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	public function resolveHvd(?array $schema): ?array {
		return $this->annotationBlock(annotation: ($schema['x-dcat'] ?? null), key: 'hvd');
	}//end resolveHvd()

	/**
	 * Resolve the effective DCAT mapping for a schema.
	 *
	 * Reads the schema's `x-dcat` annotation. When the annotation is the literal
	 * boolean `false` the schema is opted out (returns null). When absent or
	 * lacking a `mapping` key the built-in default mapping is returned.
	 *
	 * @param array<string, mixed>|null $schema The OpenRegister schema array (jsonSerialize shape).
	 *
	 * @return array<string, string>|null The property map (DCAT CURIE => object path),
	 *                                    or null when the schema opted out.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	public function resolveMapping(?array $schema): ?array {
		$annotation = ($schema['x-dcat'] ?? null);

		// Explicit opt-out.
		if ($annotation === false) {
			return null;
		}

		// Unannotated (or malformed) schema → conservative default.
		return ($this->annotationBlock(annotation: $annotation, key: 'mapping') ?? self::DEFAULT_MAPPING);
	}//end resolveMapping()

	/**
	 * A non-empty array under one key of an `x-dcat` annotation.
	 *
	 * @param mixed $annotation The schema's `x-dcat` value.
	 * @param string $key The block to read (`mapping`, `hvd`).
	 *
	 * @return array<string, mixed>|null The block, or null when the annotation or block is not a non-empty array.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	private function annotationBlock(mixed $annotation, string $key): ?array {
		if (is_array($annotation) === false) {
			return null;
		}

		$block = ($annotation[$key] ?? null);
		if (is_array($block) === false || $block === []) {
			return null;
		}

		return $block;
	}//end annotationBlock()

	/**
	 * Map a single publication object to a `dcat:Dataset` graph fragment.
	 *
	 * Applies the resolved mapping, then completes DCAT-AP-NL mandatory
	 * properties from the catalog-level defaults and finally the owning
	 * Organisation. Distributions are derived from the publication's published
	 * file attachments. IRIs are taken verbatim from the supplied canonical
	 * URLs so harvesters dedupe on a stable identifier across runs. Theme
	 * violations are collected on the source.
	 *
	 * @param DcatDatasetSource $source The publication, its dataset IRI and attachments.
	 * @param DcatMappingProfile $profile The property map, catalog defaults and HVD settings.
	 *
	 * @return array<string, mixed> The `dcat:Dataset` node.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	public function mapDataset(DcatDatasetSource $source, DcatMappingProfile $profile): array {
		// Later fragments overwrite earlier keys in place, so a mapped property
		// keeps its position when completion fills it.
		return array_replace(
			[
				'@id' => $source->datasetIri,
				'@type' => 'dcat:Dataset',
			],
			$this->mapProperties(source: $source, mapping: $profile->mapping),
			$this->hvdProperties(publication: $source->publication, profile: $profile),
			$this->plainSummaryProperties(publication: $source->publication),
			$this->mandatoryProperties(source: $source),
			$this->completionProperties(source: $source, profile: $profile)
		);
	}//end mapDataset()

	/**
	 * Apply the property map to the publication.
	 *
	 * `tags[]`-style paths emit each scalar element; `dcat:theme` binds to a
	 * controlled authority URI or is omitted and reported (DCAT-NPF-003).
	 *
	 * @param DcatDatasetSource $source The publication being mapped.
	 * @param array<string, string> $mapping The resolved DCAT property map.
	 *
	 * @return array<string, mixed> The mapped properties, in mapping order.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.3
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function mapProperties(DcatDatasetSource $source, array $mapping): array {
		$values = $this->values()->mappedValues(publication: $source->publication, mapping: $mapping);
		$lists = $this->values()->listValues(values: $values, mapping: $mapping);
		$properties = $this->controlledNodes(source: $source, values: $values, properties: array_replace($values, $lists), listed: $lists);

		return array_filter($this->withLanguageTags(properties: $properties), static fn ($value) => $value !== null);
	}//end mapProperties()

	/**
	 * The properties with the theme, licence and source values written as nodes.
	 *
	 * @param DcatDatasetSource    $source     The publication being mapped.
	 * @param array<string, mixed> $values     The mapped scalar values.
	 * @param array<string, mixed> $properties The values with the list values laid over them.
	 * @param array<string, mixed> $listed     The mapped list values.
	 *
	 * @return array<string, mixed> The properties.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.3
	 */
	private function controlledNodes(DcatDatasetSource $source, array $values, array $properties, array $listed): array {
		if (isset($values['dcat:theme']) === true && isset($listed['dcat:theme']) === false) {
			$properties['dcat:theme'] = $this->themeNode(source: $source, value: $values['dcat:theme']);
		}

		if (isset($values['dct:license']) === true) {
			$properties['dct:license'] = $this->datasetLicenceNode(source: $source, value: $values['dct:license']);
		}

		// A harvested publication names the dataset it came from (harvest-feed-intake, REQ-HFI-005).
		if (isset($values['dct:source']) === true) {
			$properties['dct:source'] = null;
			if ($this->values()->isHttpUri(value: $values['dct:source']) === true) {
				$properties['dct:source'] = ['@id' => $values['dct:source']];
			}
		}

		return $properties;
	}//end controlledNodes()

	/**
	 * The properties with every language-tagged property written as language-tagged literals.
	 *
	 * @param array<string, mixed> $properties The mapped properties.
	 *
	 * @return array<string, mixed> The properties.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function withLanguageTags(array $properties): array {
		foreach (self::LANGUAGE_TAGGED as $dcatProperty) {
			if (isset($properties[$dcatProperty]) === true && is_array($properties[$dcatProperty]) === true) {
				$properties[$dcatProperty] = $this->values()->languageTaggedLiterals(value: $properties[$dcatProperty]);
			}
		}

		return $properties;
	}//end withLanguageTags()

	/**
	 * The `dcat:theme` node, or null after reporting a violation on the source.
	 *
	 * @param DcatDatasetSource $source The publication being mapped.
	 * @param mixed $value The mapped source theme value.
	 *
	 * @return array{'@id': string}|null The theme node, or null when it does not resolve.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	private function themeNode(DcatDatasetSource $source, mixed $value): ?array {
		$themeUri = $this->resolveThemeUri(publication: $source->publication, sourceValue: $value);
		if ($themeUri !== null) {
			return ['@id' => $themeUri];
		}

		$source->violations[] = [
			'iri' => $source->datasetIri,
			'axis' => 'dcat:theme',
			'reason' => 'theme does not resolve to a controlled data-theme authority URI',
		];
		return null;
	}//end themeNode()

	/**
	 * The `dct:license` node of a resolved licence, or null when it is not on the
	 * EU licences authority list.
	 *
	 * @param mixed $value The declared licence: an IRI, code or label.
	 *
	 * @return array{'@id': string}|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 */
	public function licenceNode(mixed $value): ?array {
		if (is_string($value) === false) {
			return null;
		}

		$iri = $this->vocabulary->resolveLicence(value: $value);
		if ($iri === null) {
			return null;
		}

		return ['@id' => $iri];
	}//end licenceNode()

	/**
	 * The dataset's `dct:license` node, or null after reporting the unresolved value on the source.
	 *
	 * @param DcatDatasetSource $source The publication being mapped.
	 * @param mixed $value The mapped licence value.
	 *
	 * @return array{'@id': string}|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 */
	private function datasetLicenceNode(DcatDatasetSource $source, mixed $value): ?array {
		$node = $this->licenceNode(value: $value);
		if ($node === null) {
			$this->reportUnresolvedLicence(source: $source, value: $value);
		}

		return $node;
	}//end datasetLicenceNode()

	/**
	 * Report a licence that is not on the list, once per dataset.
	 *
	 * @param DcatDatasetSource $source The publication being mapped.
	 * @param mixed $value The unresolved licence value.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 */
	private function reportUnresolvedLicence(DcatDatasetSource $source, mixed $value): void {
		if (self::hasLicenceViolation(source: $source) === true) {
			return;
		}

		$shown = '';
		if (is_scalar($value) === true) {
			$shown = (string)$value;
		}

		$source->violations[] = [
			'iri' => $source->datasetIri,
			'axis' => 'dct:license',
			'value' => $shown,
			'reason' => 'licence is not on the EU licences authority list',
		];
	}//end reportUnresolvedLicence()

	/**
	 * Whether the dataset already carries a licence violation.
	 *
	 * @param DcatDatasetSource $source The dataset being mapped.
	 *
	 * @return bool True when a `dct:license` violation is recorded.
	 */
	private static function hasLicenceViolation(DcatDatasetSource $source): bool {
		foreach ($source->violations as $violation) {
			if (($violation['axis'] ?? '') === 'dct:license') {
				return true;
			}
		}

		return false;
	}//end hasLicenceViolation()

	/**
	 * The two HVD triples (DCAT-NPF-002), or none when no HVD category resolves.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 * @param DcatMappingProfile $profile The schema HVD block and catalog default.
	 *
	 * @return array<string, mixed> The HVD properties, possibly empty.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-schema-driven-dcat-mapping-via-x-dcat-annotation-dcat-004
	 */
	private function hvdProperties(array $publication, DcatMappingProfile $profile): array {
		$hvdCategory = $this->resolveHvdCategory(publication: $publication, profile: $profile);
		if ($hvdCategory === null) {
			return [];
		}

		return [
			'dcatap:hvdCategory' => ['@id' => $hvdCategory['uri']],
			'dcatap:applicableLegislation' => ['@id' => ($profile->hvd['legislation'] ?? DcatVocabularyService::HVD_LEGISLATION)],
		];
	}//end hvdProperties()

	/**
	 * The mandatory `dct:modified`, `dcat:landingPage` and `dct:identifier`.
	 *
	 * `dct:modified` comes from `@self.updated`, falling back to the object's own
	 * publicationDate, and is left out when neither is set.
	 *
	 * @param DcatDatasetSource $source The publication being mapped.
	 *
	 * @return array<string, mixed> The mandatory properties.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 */
	private function mandatoryProperties(DcatDatasetSource $source): array {
		$publication = $source->publication;
		$properties = [];

		$modified = ($publication['@self']['updated'] ?? $publication['publicationDate'] ?? null);
		if ($modified !== null) {
			$properties['dct:modified'] = $this->values()->isoDate(value: (string)$modified);
		}

		$properties['dcat:landingPage'] = ['@id' => $source->datasetIri];
		$properties['dct:identifier'] = ($publication['id'] ?? $source->datasetIri);

		return $properties;
	}//end mandatoryProperties()

	/**
	 * The plain language summary as `dct:abstract`, tagged with the publication's language.
	 *
	 * The language is the publication's own `language` when it carries one, and
	 * `nl` otherwise.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 *
	 * @return array<string, mixed> The abstract, or nothing without a plain summary.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
	 */
	private function plainSummaryProperties(array $publication): array {
		$text = ($publication['plainSummary'] ?? null);
		if (is_string($text) === false || trim($text) === '') {
			return [];
		}

		$language = ($publication['language'] ?? null);
		if (is_string($language) === false || preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/', $language) !== 1) {
			$language = 'nl';
		}

		return ['dct:abstract' => ['@value' => trim($text), '@language' => strtolower($language)]];
	}//end plainSummaryProperties()

	/**
	 * Publisher, contact point and distributions, each only when it resolves.
	 *
	 * The publisher chain runs object, then catalog defaults, then Organisation.
	 *
	 * @param DcatDatasetSource $source The publication being mapped.
	 * @param DcatMappingProfile $profile The catalog defaults.
	 *
	 * @return array<string, mixed> The completed properties.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	private function completionProperties(DcatDatasetSource $source, DcatMappingProfile $profile): array {
		$completed = [
			'dct:publisher' => $this->resolvePublisher(publication: $source->publication, defaults: $profile->defaults),
			'dcat:contactPoint' => $this->contactPoint(publication: $source->publication, defaults: $profile->defaults),
			'dcat:distribution' => $this->mapDistributions(source: $source, defaults: $profile->defaults),
		];

		return array_filter($completed, static fn ($value) => $value !== null && $value !== []);
	}//end completionProperties()

	/**
	 * Map the published attachments to distributions, skipping files without a URL.
	 *
	 * @param DcatDatasetSource $source The publication and its attachments.
	 * @param array<string, mixed> $defaults Catalog-level defaults (fallback license).
	 *
	 * @return array<int, array<string, mixed>> The distribution nodes.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 */
	private function mapDistributions(DcatDatasetSource $source, array $defaults): array {
		$defaultLicense = $this->defaultLicense(source: $source, defaults: $defaults);
		$distributions = [];
		foreach ($source->files as $file) {
			// REQ-ATT-103: a file whose own publication window has ended is withdrawn.
			if (self::windowEnded(file: $file) === true) {
				continue;
			}

			$distribution = $this->mapDistribution(file: $file, defaultLicense: $defaultLicense);
			if ($distribution !== null) {
				$distributions[] = $distribution;
			}
		}

		return $distributions;
	}//end mapDistributions()

	/**
	 * The licence IRI the distributions fall back to; an unresolvable declared licence is reported.
	 *
	 * @param DcatDatasetSource    $source   The publication being mapped.
	 * @param array<string, mixed> $defaults Catalog-level defaults (fallback license).
	 *
	 * @return string|null The licence IRI, or null.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 */
	private function defaultLicense(DcatDatasetSource $source, array $defaults): ?string {
		$declaredLicence = ($source->publication['license'] ?? $defaults['license'] ?? null);
		$defaultLicense = ($this->licenceNode(value: $declaredLicence)['@id'] ?? null);
		if ($defaultLicense === null && in_array($declaredLicence, [null, ''], true) === false && $source->files !== []) {
			$this->reportUnresolvedLicence(source: $source, value: $declaredLicence);
		}

		return $defaultLicense;
	}//end defaultLicense()

	/**
	 * Resolve a controlled `dcat:theme` authority URI for a publication.
	 *
	 * Accepts an authority URI already carried on the object (`tooiThemaUri` /
	 * `themeUri`) verbatim, otherwise resolves the mapped source value through the
	 * EU MDR data-theme value list. Returns null when nothing resolves.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 * @param mixed $sourceValue The mapped source theme value.
	 *
	 * @return string|null The controlled authority URI, or null.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	private function resolveThemeUri(array $publication, mixed $sourceValue): ?string {
		$onObject = ($publication['tooiThemaUri'] ?? $publication['themeUri'] ?? null);
		if ($this->values()->isHttpUri(value: $onObject) === true) {
			return $onObject;
		}

		$candidate = null;
		if (is_scalar($sourceValue) === true) {
			$candidate = (string)$sourceValue;
		}

		return $this->vocabulary->resolveDataTheme($candidate);
	}//end resolveThemeUri()

	/**
	 * Resolve the HVD category for a publication from its schema `x-dcat.hvd` block
	 * or the catalog default.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 * @param DcatMappingProfile $profile The schema HVD config and catalog default.
	 *
	 * @return array{uri: string, label: string}|null The resolved category, or null.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	private function resolveHvdCategory(array $publication, DcatMappingProfile $profile): ?array {
		$categoryValue = $this->hvdPropertyValue(publication: $publication, profile: $profile);
		if ($this->values()->filled(value: $categoryValue) === false) {
			$categoryValue = $profile->catalogHvdDefault;
		}

		if ($this->values()->filled(value: $categoryValue) === false) {
			return null;
		}

		return $this->vocabulary->resolveHvdCategory($categoryValue);
	}//end resolveHvdCategory()

	/**
	 * The publication's value at the schema's HVD category property, as a string.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 * @param DcatMappingProfile $profile The schema HVD config.
	 *
	 * @return string|null The scalar value, or null when no property is set or the value is not scalar.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	private function hvdPropertyValue(array $publication, DcatMappingProfile $profile): ?string {
		$property = ($profile->hvd['categoryProperty'] ?? null);
		if ($property === null) {
			return null;
		}

		$extracted = $this->values()->extractValue(object: $publication, path: (string)$property);
		if (is_scalar($extracted) === false) {
			return null;
		}

		return (string)$extracted;
	}//end hvdPropertyValue()

	/**
	 * Whether a file's own publication window has ended: its `depublished` moment is now or past.
	 *
	 * A file without a window, or with an end that cannot be read, has not ended.
	 *
	 * @param array<string, mixed> $file A formatFiles-shape file entry.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
	 */
	public static function windowEnded(array $file): bool {
		$end = ($file['depublished'] ?? null);
		if (is_string($end) === false || trim($end) === '') {
			return false;
		}

		try {
			return new DateTimeImmutable($end) <= new DateTimeImmutable();
		} catch (\Throwable) {
			return false;
		}
	}//end windowEnded()

	/**
	 * Map a single published file attachment to a `dcat:Distribution`.
	 *
	 * @param array<string, mixed> $file A formatFiles-shape file entry.
	 * @param string|null $defaultLicense Fallback license URI for the distribution.
	 *
	 * @return array<string, mixed>|null The distribution node, or null when the
	 *                                   file has no public download URL.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	public function mapDistribution(array $file, ?string $defaultLicense): ?array {
		return $this->distributions->map(file: $file, defaultLicense: $defaultLicense);
	}//end mapDistribution()

	/**
	 * Build the publisher `foaf:Agent` for a catalog/instance from an Organisation.
	 *
	 * @param array<string, mixed>|null $organisation The owning Organisation object.
	 * @param array<string, mixed> $defaults Catalog-level defaults (publisher name/uri).
	 *
	 * @return array<string, mixed>|null The `foaf:Agent`, or null when nothing resolves.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-instance-level-dcat-catalog-document-dcat-002
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 */
	public function buildPublisher(?array $organisation, array $defaults): ?array {
		$name = ($organisation['title'] ?? $organisation['name'] ?? $defaults['publisherName'] ?? null);
		$uri = ($organisation['oin'] ?? $organisation['tooiUri'] ?? $organisation['uri'] ?? $defaults['publisherUri'] ?? null);

		$named = array_filter(['@id' => $uri, 'foaf:name' => $name], $this->values()->filled(...));
		if ($named === []) {
			return null;
		}

		return ['@type' => 'foaf:Agent'] + array_map('strval', $named);
	}//end buildPublisher()

	/**
	 * Resolve `dct:publisher` from the object, then catalog defaults, then Organisation.
	 *
	 * @param array<string, mixed> $publication The source publication object.
	 * @param array<string, mixed> $defaults Catalog-level defaults incl. an optional `organisation` object.
	 *
	 * @return array<string, mixed>|null The publisher agent, or null when nothing resolves.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 */
	private function resolvePublisher(array $publication, array $defaults): ?array {
		$objectPublisher = ($publication['publisher'] ?? $publication['organisation'] ?? null);
		if (is_string($objectPublisher) === true && $objectPublisher !== '') {
			return [
				'@type' => 'foaf:Agent',
				'foaf:name' => $objectPublisher,
			];
		}

		$agent = null;
		if (is_array($objectPublisher) === true) {
			$agent = $this->buildPublisher(organisation: $objectPublisher, defaults: $defaults);
		}

		return ($agent ?? $this->buildPublisher(organisation: ($defaults['organisation'] ?? null), defaults: $defaults));
	}//end resolvePublisher()

	/**
	 * The `dcat:contactPoint` from the object's contact email or the catalog default.
	 *
	 * @param array<string, mixed> $publication The source publication object.
	 * @param array<string, mixed> $defaults Catalog-level defaults.
	 *
	 * @return array<string, mixed>|null The contact point, or null when no email is set.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 */
	private function contactPoint(array $publication, array $defaults): ?array {
		$email = ($publication['contactEmail'] ?? $defaults['contactPoint'] ?? null);
		if (is_string($email) === false || $email === '') {
			return null;
		}

		return [
			'@type' => 'vcard:Organization',
			'vcard:hasEmail' => ['@id' => 'mailto:' . ltrim($email, 'mailto:')],
		];
	}//end contactPoint()

	/**
	 * The value shapes the mapping reads.
	 *
	 * @return DcatValues The helper.
	 */
	private function values(): DcatValues {
		return new DcatValues();
	}//end values()
}//end class
