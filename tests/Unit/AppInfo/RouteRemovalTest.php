<?php

/**
 * OpenCatalogi's own Woo request intake is gone.
 *
 * The dossiq app mints the reference and arms the statutory term of every new Woo
 * request (REQ-WHD-002). The release after the hand-over removes the request
 * routes, their controller, the intake and the term arming, and keeps the
 * stored requests read-only for the record (REQ-WHD-006). This test keeps
 * them from growing back.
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
 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/specs/woo-request-intake/spec.md#requirement-the-release-after-removes-opencatalogis-intake-req-whd-006
 */

declare(strict_types=1);

namespace Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Reads appinfo/routes.php and lib/ as shipped.
 */
class RouteRemovalTest extends TestCase {

	/**
	 * The classes REQ-WHD-006 removes.
	 */
	private const REMOVED_CLASSES = [
		'OCA\\OpenCatalogi\\Controller\\WooRequestController',
		'OCA\\OpenCatalogi\\Service\\Disclosure\\WooRequestIntake',
		'OCA\\OpenCatalogi\\Service\\Disclosure\\StatutoryTerm',
		'OCA\\OpenCatalogi\\Service\\Disclosure\\WooRequestService',
	];

	/**
	 * The repository root.
	 *
	 * @return string
	 */
	private function root(): string {
		return dirname(__DIR__, 3);
	}//end root()

	/**
	 * No route name starts with `wooRequest#` and no route serves `/api/woo/requests`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/tasks.md#task-6.1
	 */
	public function testNoWooRequestRouteRemains(): void {
		$routes = include $this->root() . '/appinfo/routes.php';
		$this->assertIsArray(actual: $routes);

		$names = [];
		$urls  = [];
		foreach ($routes as $group) {
			foreach ((array)$group as $route) {
				if (is_array($route) === false) {
					continue;
				}

				$names[] = (string)($route['name'] ?? '');
				$urls[]  = (string)($route['url'] ?? '');
			}
		}

		$this->assertNotEmpty(actual: $names, message: 'routes.php declared no routes; the test read the wrong file.');

		foreach ($names as $name) {
			$this->assertStringStartsNotWith(prefix: 'wooRequest#', string: $name, message: 'The Woo request route "' . $name . '" came back.');
		}

		foreach ($urls as $url) {
			$this->assertStringStartsNotWith(prefix: '/api/woo/requests', string: $url, message: 'A route serves "' . $url . '" again.');
		}
	}//end testNoWooRequestRouteRemains()

	/**
	 * The controller, the intake, the statutory term and the request writer are gone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/tasks.md#task-6.1
	 */
	public function testTheIntakeClassesAreGone(): void {
		foreach (self::REMOVED_CLASSES as $class) {
			$this->assertFalse(condition: class_exists($class), message: $class . ' is back; dossiq takes the Woo requests (REQ-WHD-006).');
		}
	}//end testTheIntakeClassesAreGone()

	/**
	 * The stored requests stay readable: the schema and the forward to dossiq remain.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/tasks.md#task-6.1
	 */
	public function testTheSchemaAndTheForwardRemain(): void {
		$this->assertTrue(condition: class_exists('OCA\\OpenCatalogi\\Service\\Disclosure\\DossiqRequestForward'));
		$this->assertTrue(condition: class_exists('OCA\\OpenCatalogi\\Listener\\HandedOverRecordsListener'));

		$fragments = glob($this->root() . '/lib/Settings/register.d/*.json');
		$this->assertIsArray(actual: $fragments);

		$declared = false;
		foreach ($fragments as $fragment) {
			$decoded = json_decode((string)file_get_contents($fragment), true);
			if (isset($decoded['components']['schemas']['wooRequest']) === true) {
				$declared = true;
			}
		}

		$this->assertTrue(condition: $declared, message: 'The wooRequest schema must stay declared, read-only, for the stored requests.');
	}//end testTheSchemaAndTheForwardRemain()
}//end class
