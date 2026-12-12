<?php

/**
 * Tests for CatalogSchemaSlugs.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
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
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenCatalogi\Service\Publication\CatalogSchemaSlugs;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Which catalogue lists a schema is asked once and then read from the cache until a catalogue write forgets it.
 *
 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
 */
#[CoversClass(CatalogSchemaSlugs::class)]
final class CatalogSchemaSlugsTest extends TestCase {

	/**
	 * An in-memory cache, so a set is seen by the next get.
	 *
	 * @return ICache
	 */
	private function memoryCache(): ICache {
		$cache = $this->createMock(ICache::class);
		$store = new \ArrayObject();
		$cache->method('get')->willReturnCallback(static fn (string $key): mixed => $store[$key] ?? null);
		$cache->method('set')->willReturnCallback(
			static function (string $key, mixed $value) use ($store): bool {
				$store[$key] = $value;
				return true;
			}
		);
		$cache->method('remove')->willReturnCallback(
			static function (string $key) use ($store): bool {
				unset($store[$key]);
				return true;
			}
		);

		return $cache;
	}//end memoryCache()

	/**
	 * The service over a catalogue lookup and a cache.
	 *
	 * @param CatalogiService $catalogs The catalogue lookup.
	 * @param ICache          $cache    The cache.
	 * @param string          $register The configured catalogue register.
	 *
	 * @return CatalogSchemaSlugs
	 */
	private function slugs(CatalogiService $catalogs, ICache $cache, string $register = '2'): CatalogSchemaSlugs {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->with('opencatalogi_catalogs')->willReturn($cache);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ['catalog_register' => $register, 'catalog_schema' => '5'][$key] ?? $default
		);

		return new CatalogSchemaSlugs(catalogs: $catalogs, cacheFactory: $factory, config: $config);
	}//end slugs()

	/**
	 * Each schema is looked up once; the answer, a null one too, is then read from the cache.
	 *
	 * @return void
	 */
	public function testEachSchemaIsLookedUpOnce(): void {
		$catalogs = $this->createMock(CatalogiService::class);
		$catalogs->expects($this->exactly(2))->method('getCatalogSlugForSchema')
			->willReturnCallback(static fn (string $schemaId): ?string => ['7' => 'woo'][$schemaId] ?? null);
		$slugs = $this->slugs(catalogs: $catalogs, cache: $this->memoryCache());

		$this->assertSame('woo', $slugs->getCatalogSlugForSchema(schemaId: '7'));
		$this->assertSame('woo', $slugs->getCatalogSlugForSchema(schemaId: '7'));
		$this->assertNull($slugs->getCatalogSlugForSchema(schemaId: '99'));
		$this->assertNull($slugs->getCatalogSlugForSchema(schemaId: '99'));
	}//end testEachSchemaIsLookedUpOnce()

	/**
	 * After forget() the catalogues are asked again.
	 *
	 * @return void
	 */
	public function testForgetAsksTheCataloguesAgain(): void {
		$catalogs = $this->createMock(CatalogiService::class);
		$catalogs->expects($this->exactly(2))->method('getCatalogSlugForSchema')->willReturnOnConsecutiveCalls(null, 'woo');
		$slugs = $this->slugs(catalogs: $catalogs, cache: $this->memoryCache());

		$this->assertNull($slugs->getCatalogSlugForSchema(schemaId: '7'));
		$slugs->forget();
		$this->assertSame('woo', $slugs->getCatalogSlugForSchema(schemaId: '7'));
	}//end testForgetAsksTheCataloguesAgain()

	/**
	 * Another configured catalogue register is another cache entry; an empty schema id asks nothing.
	 *
	 * @return void
	 */
	public function testTheKeyFollowsTheConfiguredCatalogues(): void {
		$cache = $this->memoryCache();
		$catalogs = $this->createMock(CatalogiService::class);
		$catalogs->expects($this->exactly(2))->method('getCatalogSlugForSchema')->willReturnOnConsecutiveCalls('woo', 'open-data');

		$this->assertSame('woo', $this->slugs(catalogs: $catalogs, cache: $cache, register: '2')->getCatalogSlugForSchema(schemaId: '7'));
		$this->assertSame('open-data', $this->slugs(catalogs: $catalogs, cache: $cache, register: '3')->getCatalogSlugForSchema(schemaId: '7'));
		$this->assertNull($this->slugs(catalogs: $catalogs, cache: $cache)->getCatalogSlugForSchema(schemaId: ''));
	}//end testTheKeyFollowsTheConfiguredCatalogues()
}//end class
