<?php

/**
 * OpenCatalogi's own Woo request intake is gone.
 *
 * In the release after the hand-over to dossiq, OpenCatalogi removes its
 * request routes, the controller behind them, its own intake and the
 * statutory term it armed. The `wooRequest` schema stays, read-only, for the
 * record; new requests reach dossiq through the forward alone.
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

use OCA\OpenCatalogi\Contract\InformationRequestStoreInterface;
use OCA\OpenCatalogi\Contract\IntakeForwardInterface;
use PHPUnit\Framework\TestCase;

/**
 * Reads appinfo/routes.php as shipped and checks which classes still load.
 */
class RouteRemovalTest extends TestCase {

	/**
	 * The classes the removal takes out (REQ-WHD-006).
	 */
	private const REMOVED_CLASSES = [
		'OCA\\OpenCatalogi\\Controller\\WooRequestController',
		'OCA\\OpenCatalogi\\Service\\Disclosure\\WooRequestIntake',
		'OCA\\OpenCatalogi\\Service\\Disclosure\\StatutoryTerm',
		'OCA\\OpenCatalogi\\Service\\Disclosure\\WooRequestService',
		'OCA\\OpenCatalogi\\Contract\\InformationRequestIntakeInterface',
		'OCA\\OpenCatalogi\\Contract\\StatutoryTermInterface',
		'OCA\\OpenCatalogi\\Middleware\\HandoverMiddleware',
	];

	/**
	 * The route table as the framework reads it.
	 *
	 * @return array<string, mixed> The routes array.
	 */
	private function routes(): array {
		$routes = require dirname(__DIR__, 3) . '/appinfo/routes.php';
		$this->assertIsArray(actual: $routes);

		return $routes;
	}//end routes()

	/**
	 * No route name starts with `wooRequest#` and no URL serves `/api/woo/requests`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/tasks.md#task-6.1
	 */
	public function testNoWooRequestRouteRemains(): void {
		$names = [];
		foreach ($this->routes() as $group) {
			foreach ((array)$group as $route) {
				if (is_array($route) === false) {
					continue;
				}

				$names[] = (string)($route['name'] ?? '');
				$this->assertStringNotContainsString(
					needle: '/api/woo/requests',
					haystack: (string)($route['url'] ?? ''),
					message: 'A Woo request route still answers: ' . (string)($route['name'] ?? '')
				);
			}
		}

		$this->assertNotSame(expected: [], actual: $names, message: 'The route table was not read.');
		$this->assertSame(
			expected: [],
			actual: array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'wooRequest#')))
		);
	}//end testNoWooRequestRouteRemains()

	/**
	 * The controller, the own intake, the statutory term and the hand-over middleware no longer load.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/tasks.md#task-6.1
	 */
	public function testTheIntakeClassesAreGone(): void {
		foreach (self::REMOVED_CLASSES as $class) {
			$this->assertFalse(condition: class_exists($class) || interface_exists($class), message: $class . ' is still shipped.');
		}
	}//end testTheIntakeClassesAreGone()

	/**
	 * The record and the forward stay: the store keeps the read-only requests, the forward takes new ones to dossiq.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/tasks.md#task-6.1
	 */
	public function testTheStoreAndTheForwardStay(): void {
		$this->assertTrue(condition: interface_exists(InformationRequestStoreInterface::class));
		$this->assertTrue(condition: interface_exists(IntakeForwardInterface::class));
		$this->assertTrue(condition: class_exists('OCA\\OpenCatalogi\\Service\\Disclosure\\DossiqRequestForward'));
		$this->assertTrue(condition: class_exists('OCA\\OpenCatalogi\\Service\\Disclosure\\WooRequestStore'));
	}//end testTheStoreAndTheForwardStay()
}//end class
