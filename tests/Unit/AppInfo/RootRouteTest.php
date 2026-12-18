<?php

/**
 * One route serves `GET /`.
 *
 * Nextcloud's router takes the first route whose path and verb match, so a
 * second `GET /` entry is never reached. `ui#dashboard` was such an entry
 * behind the AppHost `GenericDashboard#page` route until #2411.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/spa-deep-link-routing/spec.md#requirement-serve-the-spa-shell-for-every-top-level-deep-link-route-spa-001
 */

declare(strict_types=1);

namespace Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * The app root has exactly one GET route, the AppHost dashboard.
 */
class RootRouteTest extends TestCase {

	/**
	 * Exactly one GET route answers `/`, and it is GenericDashboard#page.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/spa-deep-link-routing/spec.md#requirement-serve-the-spa-shell-for-every-top-level-deep-link-route-spa-001
	 */
	public function testOneGetRouteServesTheRoot(): void {
		$file = include dirname(__DIR__, 3) . '/appinfo/routes.php';
		$this->assertIsArray(actual: $file);

		$names = [];
		foreach (($file['routes'] ?? []) as $route) {
			if (($route['url'] ?? '') === '/' && ($route['verb'] ?? 'GET') === 'GET') {
				$names[] = (string)$route['name'];
			}
		}

		$this->assertSame(
			expected: ['OCA\\OpenCatalogi\\AppHost\\Controller\\GenericDashboard#page'],
			actual: $names,
			message: 'GET / must be declared once: a later entry for the same path is never reached'
		);

	}//end testOneGetRouteServesTheRoot()
}//end class
