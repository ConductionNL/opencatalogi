<?php

/**
 * SitemapScopeResolver
 *
 * Resolves which catalogue, register and schemas feed one category sitemap, and
 * builds the searches that read them (REQ-WPC-002). Split out of SitemapService
 * so that class stays under the phpmd length limit.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Http\XMLResponse;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;

/**
 * Resolves the scope of a sitemap request and the searches that feed it.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope and WooCategoryRegistry expose pure static helpers.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
class SitemapScopeResolver {
	/**
	 * Constructor for SitemapScopeResolver.
	 *
	 * @param SettingsService $settingsService The settings service
	 * @param PublicationQueryService $queryService The SCH-PFTS-CAT-002 read-rule guard
	 * @param WooCategoryRegistry $categories The information categories, bundled plus local
	 */
	public function __construct(
		private readonly SettingsService $settingsService,
		private readonly PublicationQueryService $queryService,
		private readonly WooCategoryRegistry $categories,
	) {
	}//end __construct()

	/**
	 * The searches that feed one category sitemap (REQ-WPC-002).
	 *
	 * First the publications of the catalogue filed under the category: every
	 * register and schema of the catalogue, filtered on `wooCategory`. Then, on
	 * an instance that still runs a register titled `woo`, the schema whose title
	 * names the category, as before. Each schema passes the read-rule guard
	 * first; a source with nothing left is not searched.
	 *
	 * @param SitemapRequest $request The resolved request: the `woo` register and the title-matched
	 *                                schema in it (or null), the catalogue, and the sitemap file name.
	 *
	 * @return array<int, array<string, mixed>> The search queries, without paging.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::writeScope() is a pure static function.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-category-sitemap-lists-the-publications-filed-under-it-req-wpc-002
	 */
	public function sitemapQueries(SitemapRequest $request): array {
		$queries = [];
		$scope = $this->catalogScope(catalog: $request->catalog);
		$code = WooCategoryRegistry::codeOf(sitemapFile: $request->categoryCode);
		$schemas = $this->categorySchemas(schemaIds: $scope['schemas'], code: $code);
		if ($code !== null && $scope['registers'] !== [] && $schemas !== []) {
			$queries[] = CallerScope::writeScope(query: ['wooCategory' => $code], registers: $scope['registers'], schemas: $schemas);
		}

		return array_merge($queries, $this->titleMatchedQueries(request: $request));
	}//end sitemapQueries()

	/**
	 * The search of the schema whose title names the category, in a register titled `woo`,
	 * when the instance still runs one and the read-rule guard lets the schema through.
	 *
	 * @param SitemapRequest $request The resolved request.
	 *
	 * @return array<int, array<string, mixed>> That one search, or none.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-category-sitemap-lists-the-publications-filed-under-it-req-wpc-002
	 */
	private function titleMatchedQueries(SitemapRequest $request): array {
		if ($request->registerId === null || $this->isDroppedByReadRuleGuard(schemaId: $request->schemaId) === true) {
			return [];
		}

		return [['@self' => ['register' => $request->registerId, 'schema' => $request->schemaId]]];
	}//end titleMatchedQueries()

	/**
	 * The catalog schemas a category's sitemap may list: the read-rule guard's survivors,
	 * narrowed to the schemas the category names when it names any.
	 *
	 * Whether a named slug RESOLVES is not the test: the test is whether the category
	 * named any. A slug no register declares resolves to no id and leaves the list
	 * empty, because reading "resolved to nothing" as "names nothing" would widen the
	 * sitemap back to the whole catalogue (REQ-WIC-003).
	 *
	 * @param array $schemaIds The catalog's schema ids.
	 * @param string|null $code The category code, or null for no known category.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function categorySchemas(array $schemaIds, ?string $code): array {
		$schemas = [];
		if ($schemaIds !== []) {
			$schemas = array_values($this->queryService->applySchemaScopeReadRuleGuard(schemaIds: $schemaIds));
		}

		if ($code !== null && $this->categories->schemasFor(code: $code) !== []) {
			$schemas = array_values(array_intersect($schemas, $this->declaredSchemaIds(code: $code)));
		}

		return $schemas;
	}//end categorySchemas()

	/**
	 * The schema ids a category names for its own sitemap (REQ-WIC-003).
	 *
	 * The category stores schema slugs, because a slug is what an operator writes
	 * and what survives a reinstall; the search needs ids. Every register in the
	 * settings carries its schemas as full objects, so the slugs resolve from data
	 * already loaded. A slug no register declares resolves to nothing and is
	 * therefore absent from the result. The caller asks this only of a category that
	 * named slugs, and treats an empty answer as "no schema to search", never as
	 * "every schema".
	 *
	 * @param string $code The category code.
	 *
	 * @return array<int, mixed> The schema ids the named slugs resolved to.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	private function declaredSchemaIds(string $code): array {
		$wanted = array_map('strtolower', $this->categories->schemasFor(code: $code));
		$ids = [];
		foreach (($this->settingsService->getSettings()['availableRegisters'] ?? []) as $register) {
			foreach (($register['schemas'] ?? []) as $schema) {
				$ids[] = self::wantedSchemaId(schema: $schema, wanted: $wanted);
			}
		}

		return array_values(array_filter($ids, static fn (mixed $id): bool => $id !== null));
	}//end declaredSchemaIds()

	/**
	 * The id of a register schema whose slug is one of the wanted slugs, or null.
	 *
	 * @param mixed $schema The register's schema entry.
	 * @param array<string> $wanted The lower-case slugs a category names.
	 *
	 * @return mixed
	 */
	private static function wantedSchemaId(mixed $schema, array $wanted): mixed {
		if (is_array($schema) === false) {
			return null;
		}

		$slug = strtolower(trim((string)($schema['slug'] ?? '')));
		if ($slug === '' || in_array($slug, $wanted, true) === false) {
			return null;
		}

		return ($schema['id'] ?? null);
	}//end wantedSchemaId()

	/**
	 * The registers and schemas a catalogue publishes from.
	 *
	 * @param object $catalog The catalogue object.
	 *
	 * @return array{registers: array<int, mixed>, schemas: array<int, mixed>}
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-category-sitemap-lists-the-publications-filed-under-it-req-wpc-002
	 */
	private function catalogScope(object $catalog): array {
		$object = [];
		if (method_exists($catalog, 'getObject') === true) {
			$object = $catalog->getObject();
		}

		$clean = static fn (mixed $ids): array => array_values(
			array_filter((array)$ids, static fn (mixed $id): bool => $id !== null && $id !== '')
		);

		return [
			'registers' => $clean($object['registers'] ?? []),
			'schemas' => $clean($object['schemas'] ?? []),
		];
	}//end catalogScope()

	/**
	 * Whether the SCH-PFTS-CAT-002 read-rule guard drops the sitemap's schema.
	 *
	 * The sitemap picks its schema by woo-register category, but admits it on
	 * membership of the catalog's `schemas` list ({@see resolveSitemapRequest()})
	 * — the same scope source as every other public catalog reader — and then
	 * searches it with `_rbac: true`. A schema without an `authorization` block
	 * is open to every non-private row there, and the sitemap also emits each
	 * row's document URLs to the national Woo index. So it gets the same
	 * anonymous-only guard as `/api/{catalogSlug}` (WOO-581 review). A signed-in
	 * caller is untouched; the admin-only diwooReport keeps session RBAC.
	 *
	 * @param int|string|null $schemaId The schema the request resolved to.
	 *
	 * @return bool True when the caller must get an empty sitemap.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	private function isDroppedByReadRuleGuard(int|string|null $schemaId): bool {
		if ($schemaId === null) {
			return true;
		}

		return $this->queryService->applySchemaScopeReadRuleGuard(schemaIds: [$schemaId]) === [];
	}//end isDroppedByReadRuleGuard()

	/**
	 * Validates a sitemap request and resolves its catalog, schema and register.
	 *
	 * Ensures the requested category and catalog exist, resolves the Woo catalog
	 * and verifies the schema belongs to it. The catalog, register and schema are
	 * set on the request.
	 *
	 * @param SitemapRequest $request The request; receives the resolved catalog, register and schema.
	 * @param object $objectService The OpenRegister ObjectService
	 *
	 * @return XMLResponse|null Null when the request is valid, otherwise the error response.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function resolveSitemapRequest(SitemapRequest $request, $objectService): ?XMLResponse {
		$settings = $this->settingsService->getSettings();

		if (isset($settings['availableRegisters']) === false) {
			return new XMLResponse(data: 'Could net fetch settings', status: 500);
		}

		$wooRegister = $this->wooRegister(registers: $settings['availableRegisters']);
		$request->registerId = ($wooRegister['id'] ?? null);

		// The categories are data (REQ-WIC-001): a file name nothing is served at,
		// and a local category the registry refused for want of a waardelijst
		// member, are the same 400 here. That is the guarantee an unmapped local
		// category cannot reach a sitemap: it has no record, so it has no route.
		$category = $this->categories->findBySitemapFile(sitemapFile: $request->categoryCode);
		if ($category === null) {
			return new XMLResponse(data: 'Invalid category code', status: 400);
		}

		$request->schemaId = $this->titleMatchedSchemaId(schemas: ($wooRegister['schemas'] ?? []), category: $category);

		$request->catalog = self::firstVisible(objectService: $objectService, query: $request->catalogQuery(configuration: $settings['configuration']));

		return $this->catalogScopeError(request: $request);
	}//end resolveSitemapRequest()

	/**
	 * The first object a search finds, or an empty array; visibility is governed by RBAC on the search.
	 *
	 * @param mixed $objectService The OpenRegister ObjectService.
	 * @param array $query The search.
	 *
	 * @return mixed
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private static function firstVisible(mixed $objectService, array $query): mixed {
		$result = $objectService->searchObjectsPaginated(query: $query, _rbac: true, _multitenancy: false);
		return ($result['results'][0] ?? []);
	}//end firstVisible()

	/**
	 * Check the resolved catalog and keep the title-matched schema only inside it.
	 *
	 * @param SitemapRequest $request The request with its catalog; loses its schema
	 *                                and register when the schema lies outside the catalog.
	 *
	 * @return XMLResponse|null Null when the catalog can list the category, otherwise the error response.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function catalogScopeError(SitemapRequest $request): ?XMLResponse {
		if (empty($request->catalog) === true) {
			return new XMLResponse(data: 'Invalid Woo catalog', status: 400);
		}

		$scope = $this->catalogScope(catalog: $request->catalog);
		self::dropSchemaOutside(request: $request, scope: $scope);

		// With neither a filed-category source nor a title-matched schema there
		// is nothing this catalogue can list for the category.
		if ($request->schemaId === null && ($scope['registers'] === [] || $scope['schemas'] === [])) {
			return new XMLResponse(data: 'Schema not configured in catalog', status: 400);
		}

		return null;
	}//end catalogScopeError()

	/**
	 * Forget a title-matched schema (and its register) outside the catalogue: it contributes nothing.
	 *
	 * @param SitemapRequest $request The request.
	 * @param array $scope The catalogue's registers and schemas.
	 *
	 * @return void
	 */
	private static function dropSchemaOutside(SitemapRequest $request, array $scope): void {
		if (in_array(needle: $request->schemaId, haystack: $scope['schemas']) === false) {
			$request->schemaId = null;
			$request->registerId = null;
		}
	}//end dropSchemaOutside()

	/**
	 * The register titled `woo` (any case); the last one when there are several.
	 *
	 * @param array<int, array<string, mixed>> $registers The available registers.
	 *
	 * @return array<string, mixed>|null The register, or null when there is none.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function wooRegister(array $registers): ?array {
		$wooRegister = null;
		foreach ($registers as $register) {
			if (strcasecmp(($register['title'] ?? ''), 'woo') === 0) {
				$wooRegister = $register;
			}
		}

		return $wooRegister;
	}//end wooRegister()

	/**
	 * The `woo` register schema whose title matches the category label.
	 *
	 * Titles and label are compared trimmed, with `Jaarplan of jaarverslag` read as
	 * `Jaarplannen en jaarverslagen` because the schema does not follow the Woo
	 * category name. A category that names its own schemas (REQ-WIC-003) does not
	 * also get a title-matched schema: the named list is the whole answer.
	 *
	 * @param array<int, array<string, mixed>> $schemas The `woo` register schemas.
	 * @param array<string, mixed> $category The category.
	 *
	 * @return mixed The schema id, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function titleMatchedSchemaId(array $schemas, array $category): mixed {
		$haystack = array_map(self::schemaTitle(...), $schemas);

		$index = array_search(needle: trim($category['label']), haystack: $haystack);
		if ($index !== false && isset($schemas[$index]) === true && $category['schemas'] === []) {
			return $schemas[$index]['id'];
		}

		return null;
	}//end titleMatchedSchemaId()

	/**
	 * A schema's title as the category label it matches; one schema title differs from its label.
	 *
	 * @param mixed $schema The schema entry.
	 *
	 * @return string
	 */
	private static function schemaTitle(mixed $schema): string {
		$title = trim($schema['title']);
		if ($title === 'Jaarplan of jaarverslag') {
			return 'Jaarplannen en jaarverslagen';
		}

		return $title;
	}//end schemaTitle()
}//end class
