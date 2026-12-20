<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * The Marketplace page reads `/api/store/items`. Without a store route that
 * path fell through to the public catalog route, which answered 404 "The
 * catalog "store" does not exist", and the page showed that the store
 * register gave no answer (#3215).
 *
 * @spec openspec/specs/marketplace/spec.md#requirement-the-marketplace-entry-opens-a-working-store-page-mkt-001
 */
class StoreRoutesTest extends TestCase {
	/**
	 * The store's search and install routes, by URL and verb.
	 *
	 * @var array<string, string>
	 */
	private const STORE_ROUTES = [
		'/api/store/items' => 'GET',
		'/api/store/items/{slug}/install' => 'POST',
	];

	/**
	 * Each store route is declared, at OpenRegister's store generic, before the
	 * first catalog wildcard, because the first route that matches wins.
	 *
	 * @return void
	 */
	public function testTheStoreRoutesComeBeforeTheCatalogWildcard(): void {
		$routes = (include dirname(__DIR__, 3) . '/appinfo/routes.php')['routes'];
		$wildcard = $this->firstIndex(routes: $routes, match: static fn (array $route): bool => str_starts_with($route['url'], '/api/{catalogSlug}'));
		$this->assertNotNull($wildcard, 'the catalog wildcard this test guards against is gone; revisit the test');

		foreach (self::STORE_ROUTES as $url => $verb) {
			$index = $this->firstIndex(routes: $routes, match: static fn (array $route): bool => $route['url'] === $url && $route['verb'] === $verb);
			$this->assertNotNull($index, "no $verb $url route");
			$this->assertStringStartsWith('OCA\\OpenCatalogi\\AppHost\\Controller\\GenericStore#', $routes[$index]['name']);
			$this->assertLessThan($wildcard, $index, "$verb $url must come before the /api/{catalogSlug} routes");
		}

	}//end testTheStoreRoutesComeBeforeTheCatalogWildcard()

	/**
	 * The index of the first route that matches, or null.
	 *
	 * @param array<int, array<string, mixed>> $routes The routes.
	 * @param callable                         $match  The test.
	 *
	 * @return int|null
	 */
	private function firstIndex(array $routes, callable $match): ?int {
		foreach ($routes as $index => $route) {
			if ($match($route) === true) {
				return $index;
			}
		}

		return null;

	}//end firstIndex()
}//end class
