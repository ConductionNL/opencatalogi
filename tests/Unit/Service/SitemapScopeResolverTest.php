<?php

/**
 * Unit tests for SitemapScopeResolver.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\SitemapRequest;
use OCA\OpenCatalogi\Service\SitemapScopeResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests how a sitemap request is resolved to a catalogue, a register and a schema scope.
 */
class SitemapScopeResolverTest extends TestCase {

	private SettingsService&MockObject $settings;

	private PublicationQueryService&MockObject $queryService;

	private WooCategoryRegistry&MockObject $categories;

	private SitemapScopeResolver $resolver;

	/**
	 * Build the resolver over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->settings     = $this->createMock(SettingsService::class);
		$this->queryService = $this->createMock(PublicationQueryService::class);
		$this->categories   = $this->createMock(WooCategoryRegistry::class);
		$this->resolver     = new SitemapScopeResolver($this->settings, $this->queryService, $this->categories);
	}//end setUp()

	/**
	 * Answer settings with a Woo register holding the given schemas.
	 *
	 * @param array<int,array<string,mixed>> $schemas The schemas of the Woo register.
	 *
	 * @return void
	 */
	private function givenWooRegister(array $schemas): void {
		$this->settings->method('getSettings')->willReturn(
			[
				'availableRegisters' => [
					['id' => 'other', 'title' => 'Other', 'schemas' => []],
					['id' => 'woo-register', 'title' => 'WOO', 'schemas' => $schemas],
				],
				'configuration'      => ['catalog_register' => 'r1', 'catalog_schema' => 's1'],
			]
		);
	}//end givenWooRegister()

	/**
	 * A catalogue object that exposes a scope the way an OpenRegister object does.
	 *
	 * @param array<string,mixed> $object The catalogue's stored object.
	 *
	 * @return object The catalogue.
	 */
	private function catalog(array $object): object {
		return new class($object) {

			/**
			 * Keep the stored object.
			 *
			 * @param array<string,mixed> $object The object.
			 */
			public function __construct(private readonly array $object) {
			}//end __construct()

			/**
			 * The stored object.
			 *
			 * @return array<string,mixed>
			 */
			public function getObject(): array {
				return $this->object;
			}//end getObject()
		};
	}//end catalog()

	/**
	 * Answer a search with the given first result.
	 *
	 * @param mixed $first The first search result, or null for none.
	 *
	 * @return object The object service double.
	 */
	private function objectService(mixed $first): object {
		return new class($first) {

			/**
			 * Keep the first result.
			 *
			 * @param mixed $first The first result.
			 */
			public function __construct(private readonly mixed $first) {
			}//end __construct()

			/**
			 * Answer a paginated search.
			 *
			 * @param array<string,mixed> $query The query.
			 * @param bool $_rbac Whether RBAC applies.
			 * @param bool $_multitenancy Whether multitenancy applies.
			 *
			 * @return array<string,mixed>
			 */
			public function searchObjectsPaginated(array $query, bool $_rbac, bool $_multitenancy): array {
				return ['results' => ($this->first === null) ? [] : [$this->first]];
			}//end searchObjectsPaginated()
		};
	}//end objectService()

	/**
	 * Without registers in the settings the request fails with a 500.
	 *
	 * @return void
	 */
	public function testMissingRegistersIsAServerError(): void {
		$this->settings->method('getSettings')->willReturn([]);

		$response = $this->resolver->resolveSitemapRequest(
			new SitemapRequest('catalog', WooCategoryRegistry::sitemapFileFor('infocat001')),
			$this->objectService(null)
		);

		$this->assertSame(500, $response?->getStatus());
	}//end testMissingRegistersIsAServerError()

	/**
	 * A file name that serves no category is a 400.
	 *
	 * @return void
	 */
	public function testUnknownCategoryFileIsRefused(): void {
		$this->givenWooRegister([]);
		$this->categories->method('findBySitemapFile')->with('nonsense.xml')->willReturn(null);

		$response = $this->resolver->resolveSitemapRequest(
			new SitemapRequest('catalog', 'nonsense.xml'),
			$this->objectService(null)
		);

		$this->assertSame(400, $response?->getStatus());
	}//end testUnknownCategoryFileIsRefused()

	/**
	 * A catalogue that is not visible to the caller is a 400.
	 *
	 * @return void
	 */
	public function testUnknownCatalogIsRefused(): void {
		$this->givenWooRegister([]);
		$this->categories->method('findBySitemapFile')->willReturn(['label' => 'Wetten', 'schemas' => []]);

		$response = $this->resolver->resolveSitemapRequest(
			new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml'),
			$this->objectService(null)
		);

		$this->assertSame(400, $response?->getStatus());
	}//end testUnknownCatalogIsRefused()

	/**
	 * A category whose title matches no schema, in a catalogue with no scope, is a 400.
	 *
	 * @return void
	 */
	public function testCatalogWithoutScopeAndWithoutTitleMatchIsRefused(): void {
		$this->givenWooRegister([['id' => 'sch-1', 'title' => 'Something else']]);
		$this->categories->method('findBySitemapFile')->willReturn(['label' => 'Wetten', 'schemas' => []]);

		$response = $this->resolver->resolveSitemapRequest(
			new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml'),
			$this->objectService($this->catalog(['registers' => [], 'schemas' => []]))
		);

		$this->assertSame(400, $response?->getStatus());
		$this->assertStringContainsString('Schema not configured', (string) ($response?->render() ?? ''));
	}//end testCatalogWithoutScopeAndWithoutTitleMatchIsRefused()

	/**
	 * A schema whose title is the category label, and that the catalogue lists, becomes the title match.
	 *
	 * @return void
	 */
	public function testTitleMatchedSchemaInsideTheCatalogScopeIsKept(): void {
		$this->givenWooRegister([['id' => 'sch-1', 'title' => ' Wetten '], ['id' => 'sch-2', 'title' => 'Besluiten']]);
		$this->categories->method('findBySitemapFile')->willReturn(['label' => 'Besluiten', 'schemas' => []]);
		$request = new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml');

		$response = $this->resolver->resolveSitemapRequest(
			$request,
			$this->objectService($this->catalog(['registers' => ['woo-register'], 'schemas' => ['sch-2']]))
		);

		$this->assertNull($response);
		$this->assertSame('sch-2', $request->schemaId);
		$this->assertSame('woo-register', $request->registerId);
	}//end testTitleMatchedSchemaInsideTheCatalogScopeIsKept()

	/**
	 * A title-matched schema the catalogue does not list is dropped, and with it the register.
	 *
	 * @return void
	 */
	public function testTitleMatchedSchemaOutsideTheCatalogScopeIsDropped(): void {
		$this->givenWooRegister([['id' => 'sch-2', 'title' => 'Besluiten']]);
		$this->categories->method('findBySitemapFile')->willReturn(['label' => 'Besluiten', 'schemas' => []]);
		$request = new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml');

		$response = $this->resolver->resolveSitemapRequest(
			$request,
			$this->objectService($this->catalog(['registers' => ['woo-register'], 'schemas' => ['sch-9']]))
		);

		// The catalogue still has a filed-category source, so the request is served without a title match.
		$this->assertNull($response);
		$this->assertNull($request->schemaId);
		$this->assertNull($request->registerId);
	}//end testTitleMatchedSchemaOutsideTheCatalogScopeIsDropped()

	/**
	 * The renamed annual-plan schema matches the category label "Jaarplannen en jaarverslagen".
	 *
	 * @return void
	 */
	public function testAnnualPlanSchemaTitleIsAliased(): void {
		$this->givenWooRegister([['id' => 'sch-7', 'title' => 'Jaarplan of jaarverslag']]);
		$this->categories->method('findBySitemapFile')->willReturn(['label' => 'Jaarplannen en jaarverslagen', 'schemas' => []]);
		$request = new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml');

		$response = $this->resolver->resolveSitemapRequest(
			$request,
			$this->objectService($this->catalog(['registers' => ['woo-register'], 'schemas' => ['sch-7']]))
		);

		$this->assertNull($response);
		$this->assertSame('sch-7', $request->schemaId);
	}//end testAnnualPlanSchemaTitleIsAliased()

	/**
	 * A category that declares its own schemas never takes a title match.
	 *
	 * @return void
	 */
	public function testCategoryWithDeclaredSchemasSkipsTheTitleMatch(): void {
		$this->givenWooRegister([['id' => 'sch-2', 'title' => 'Besluiten']]);
		$this->categories->method('findBySitemapFile')->willReturn(['label' => 'Besluiten', 'schemas' => ['besluit']]);
		$request = new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml');

		$response = $this->resolver->resolveSitemapRequest(
			$request,
			$this->objectService($this->catalog(['registers' => ['woo-register'], 'schemas' => ['sch-2']]))
		);

		$this->assertNull($response);
		$this->assertNull($request->schemaId);
	}//end testCategoryWithDeclaredSchemasSkipsTheTitleMatch()

	/**
	 * A request with no title match and no filed-category scope lists nothing.
	 *
	 * @return void
	 */
	public function testSitemapQueriesAreEmptyWithoutAnyScope(): void {
		$request          = new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml');
		$request->catalog = $this->catalog(['registers' => [], 'schemas' => []]);

		$this->assertSame([], $this->resolver->sitemapQueries($request));
	}//end testSitemapQueriesAreEmptyWithoutAnyScope()

	/**
	 * A title-matched schema yields one query on its register and schema.
	 *
	 * @return void
	 */
	public function testSitemapQueriesListTheTitleMatchedSchema(): void {
		$this->queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$request           = new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml');
		$request->catalog  = $this->catalog(['registers' => [], 'schemas' => []]);
		$request->registerId = 'woo-register';
		$request->schemaId   = 'sch-2';

		$this->assertSame(
			[['@self' => ['register' => 'woo-register', 'schema' => 'sch-2']]],
			$this->resolver->sitemapQueries($request)
		);
	}//end testSitemapQueriesListTheTitleMatchedSchema()

	/**
	 * A schema the read-rule guard drops is never listed.
	 *
	 * @return void
	 */
	public function testSitemapQueriesDropASchemaTheReadRuleGuardRefuses(): void {
		$this->queryService->method('applySchemaScopeReadRuleGuard')->willReturn([]);
		$request           = new SitemapRequest('catalog', 'sitemapindex-diwoo-infocat001.xml');
		$request->catalog  = $this->catalog(['registers' => [], 'schemas' => []]);
		$request->registerId = 'woo-register';
		$request->schemaId   = 'sch-2';

		$this->assertSame([], $this->resolver->sitemapQueries($request));
	}//end testSitemapQueriesDropASchemaTheReadRuleGuardRefuses()

	/**
	 * A filed-category source is restricted to the schemas the category declares.
	 *
	 * @return void
	 */
	public function testSitemapQueriesRestrictACategoryToItsDeclaredSchemas(): void {
		$this->settings->method('getSettings')->willReturn(
			[
				'availableRegisters' => [
					['id' => 'woo-register', 'title' => 'WOO', 'schemas' => [
						['id' => 11, 'slug' => 'Besluit'],
						['id' => 12, 'slug' => 'other'],
					]],
				],
			]
		);
		$this->categories->method('schemasFor')->with('infocat001')->willReturn(['besluit']);
		$this->queryService->method('applySchemaScopeReadRuleGuard')->willReturnArgument(0);
		$request          = new SitemapRequest('catalog', WooCategoryRegistry::sitemapFileFor('infocat001'));
		$request->catalog = $this->catalog(['registers' => ['woo-register'], 'schemas' => [11, 12]]);

		$queries = $this->resolver->sitemapQueries($request);

		$this->assertCount(1, $queries);
		$this->assertSame(
			[['wooCategory' => 'infocat001', '@self' => ['register' => 'woo-register', 'schema' => 11]]],
			$queries
		);
	}//end testSitemapQueriesRestrictACategoryToItsDeclaredSchemas()
}//end class
