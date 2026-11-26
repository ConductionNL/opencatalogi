<?php

/**
 * OpenCatalogi sitemap elements.
 *
 * The DiWoo elements of a publication that need no activation check: its
 * information category (declared, or the type-level default the category
 * mapping gives its schema), its handling and its title.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Woo\WooCategoryRegistry;

/**
 * Builds the category, handling and title elements of a DiWoo document.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
final class SitemapElements {

	/**
	 * The register the type-level category defaults live in.
	 *
	 * @var string
	 */
	private const MAPPING_REGISTER = 'publication';

	/**
	 * The schema of the type-level category defaults.
	 *
	 * @var string
	 */
	private const MAPPING_SCHEMA = 'wooCategoryMapping';

	/**
	 * The app key under which opencatalogi's own publication schemas are mapped.
	 *
	 * @var string
	 */
	private const MAPPING_APP = 'opencatalogi';

	/**
	 * The type-level default category per schema id, so each schema is looked up once per sitemap.
	 *
	 * @var array<string, array{uri: string, label: string}|null>
	 */
	private array $typeDefaultCache = [];

	/**
	 * Constructor.
	 *
	 * @param TooiVocabularyService $tooiVocabulary Resolves handling types and category terms.
	 * @param WooCategoryRegistry $categories Resolves a publication's category.
	 * @param OpenRegisterLookup $openRegister Reaches OpenRegister for the category mapping.
	 * @param SitemapValues $values The value shapes.
	 */
	public function __construct(
		private readonly TooiVocabularyService $tooiVocabulary,
		private readonly WooCategoryRegistry $categories,
		private readonly OpenRegisterLookup $openRegister,
		private readonly SitemapValues $values,
	) {
	}//end __construct()

	/**
	 * The informatiecategorie element, bound to an official TOOI category URI,
	 * or null when the publication's category resolves to none.
	 *
	 * @param array $publication The publication as returned from ObjectService
	 * @param string|null $mappedCategory The category integriq's mapping gave; it replaces the built-in read.
	 *
	 * @return array|null The classificatiecollectie element, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 */
	public function categoryElement(array $publication, ?string $mappedCategory = null): ?array {
		$categoryRaw = ($mappedCategory ?? $publication['wooCategory'] ?? $publication['category'] ?? $publication['tooiCategorieUri']
			?? $publication['tooiCategorieNaam'] ?? null);
		$declared = $this->values->stringOrNull(value: $categoryRaw);
		$category = $this->declaredOrDefaultCategory(publication: $publication, declared: $declared);

		if ($category === null) {
			return null;
		}

		return [
			'diwoo:informatiecategorieen' => [
				'diwoo:informatiecategorie' => [
					'#text' => $category['label'],
					'@resource' => $category['uri'],
				],
			],
		];
	}//end categoryElement()

	/**
	 * The publication's own category, resolved or not (WOO-CAT-003), or else the default of its type.
	 *
	 * @param array       $publication The publication as returned from ObjectService.
	 * @param string|null $declared    The category the publication or the mapping names.
	 *
	 * @return array|null The category, or null when none resolves.
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 */
	private function declaredOrDefaultCategory(array $publication, ?string $declared): ?array {
		if ($declared !== null && trim($declared) !== '') {
			return $this->categories->resolveForDocument($declared);
		}

		return $this->typeDefaultCategory(publication: $publication);
	}//end declaredOrDefaultCategory()

	/**
	 * The type-level default category of a publication that declares none.
	 *
	 * Reads the active `wooCategoryMapping` row keyed by
	 * `(app: opencatalogi, objectType: <the publication's schema slug>)` through
	 * an ordinary OpenRegister object query, the same path any other app uses.
	 * The row's URI is resolved against the value list again, so a row that names
	 * no member is never emitted (WOO-CAT-002). No row, or OpenRegister not
	 * reachable, is no default: the axis stays unresolved and reported.
	 *
	 * @param array<string, mixed> $publication The publication as returned from ObjectService.
	 *
	 * @return array{uri: string, label: string}|null The default, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 */
	private function typeDefaultCategory(array $publication): ?array {
		$schema = ($publication['@self']['schema'] ?? null);
		if ((is_string($schema) === false && is_int($schema) === false) || (string)$schema === '') {
			return null;
		}

		$schemaId = (string)$schema;

		if (array_key_exists($schemaId, $this->typeDefaultCache) === false) {
			$this->typeDefaultCache[$schemaId] = $this->lookupTypeDefault(schemaId: $schemaId);
		}

		return $this->typeDefaultCache[$schemaId];
	}//end typeDefaultCategory()

	/**
	 * Look up the default of one publication schema, resolved against the value list.
	 *
	 * @param string $schemaId The publication schema's id.
	 *
	 * @return array{uri: string, label: string}|null The default, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 */
	private function lookupTypeDefault(string $schemaId): ?array {
		try {
			$slug = $this->openRegister
				->installedService('OCA\OpenRegister\Db\SchemaMapper', 'OpenRegister schemas are not available.')
				->find($schemaId)
				->getSlug();
			$result = $this->openRegister->installedObjectService()->searchObjectsPaginated(
				query: [
					'@self' => ['register' => self::MAPPING_REGISTER, 'schema' => self::MAPPING_SCHEMA],
					'app' => self::MAPPING_APP,
					'objectType' => (string)$slug,
					'_limit' => 10,
				],
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			return null;
		}

		foreach (($result['results'] ?? []) as $row) {
			$category = $this->activeMappingCategory(row: $this->values->rowArray(row: $row), slug: (string)$slug);
			if ($category !== null) {
				return $category;
			}
		}

		return null;
	}//end lookupTypeDefault()

	/**
	 * The value-list member an active mapping row for this app and slug names, or null.
	 *
	 * The key is checked again rather than trusted to the query filter.
	 *
	 * @param array<string, mixed> $row  The mapping row.
	 * @param string               $slug The publication schema's slug.
	 *
	 * @return array{uri: string, label: string}|null The member, or null.
	 */
	private function activeMappingCategory(array $row, string $slug): ?array {
		if (($row['active'] ?? false) !== true
			|| ($row['app'] ?? null) !== self::MAPPING_APP
			|| ($row['objectType'] ?? null) !== $slug
		) {
			return null;
		}

		return $this->tooiVocabulary->resolveInformatiecategorie($this->values->stringOrNull(value: ($row['informatiecategorie'] ?? null)));
	}//end activeMappingCategory()

	/**
	 * The documenthandeling element, resolved through the DiWoo value list
	 * (default: ontvangst), or null when the handling type resolves to none.
	 *
	 * @param array $publication The publication as returned from ObjectService
	 * @param string $handlingTime The moment the document was made public, as an xs:dateTime.
	 *
	 * @return array|null The documenthandelingen element, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function handlingElement(array $publication, string $handlingTime): ?array {
		$handling = $this->tooiVocabulary->resolveSoortHandeling($this->values->stringOrNull(value: $publication['soortHandeling'] ?? null));
		if ($handling === null) {
			return null;
		}

		return [
			'diwoo:documenthandeling' => [
				'diwoo:soortHandeling' => [
					'#text' => $handling['label'],
					'@resource' => $handling['uri'],
				],
				'diwoo:atTime' => $handlingTime,
			],
		];
	}//end handlingElement()

	/**
	 * The titelcollectie element with the publication's title as officieleTitel, or null without a title.
	 *
	 * The title is translatable, so OpenRegister may hand it over as a language map
	 * (`{nl: ..., en: ...}`); the Dutch title is the official one.
	 *
	 * @param array $publication The publication as returned from ObjectService
	 *
	 * @return array|null The titelcollectie element, or null.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function titleElement(array $publication): ?array {
		$title = $publication['title'] ?? null;
		if (is_array($title) === true) {
			$title = ($this->values->stringOrNull(value: ($title['nl'] ?? null)) ?? $this->values->firstString(values: $title));
		}

		$title = $this->values->stringOrNull(value: $title);
		if ($title === null) {
			return null;
		}

		return ['diwoo:officieleTitel' => trim($title)];
	}//end titleElement()
}//end class
