<?php

/**
 * The sitemap and robots.txt endpoints answer an anonymous client (WOO-009).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-all-sitemaprobots-endpoints-are-public-woo-009
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\RobotsController;
use OCA\OpenCatalogi\Controller\SitemapController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Nextcloud lets an anonymous GET through only to an action marked public and
 * exempt from the CSRF check; these tests read those marks off each action and
 * check its route is a plain GET.
 *
 * @coversNothing
 */
class SitemapEndpointsArePublicTest extends TestCase {

	/**
	 * The harvester-facing actions: the sitemap index, a sitemap page and robots.txt.
	 *
	 * @return array<string, array{0: class-string, 1: string, 2: string}> Controller, method and route name.
	 */
	public static function endpoints(): array {
		return [
			'sitemap index' => [SitemapController::class, 'index', 'sitemap#index'],
			'sitemap page' => [SitemapController::class, 'sitemap', 'sitemap#sitemap'],
			'robots.txt' => [RobotsController::class, 'index', 'robots#index'],
		];
	}

	/**
	 * Whether the action carries a Nextcloud mark, as a docblock tag or as a PHP attribute.
	 *
	 * @param ReflectionMethod $method The action.
	 * @param string           $mark   The mark, such as `PublicPage`.
	 *
	 * @return bool
	 */
	private static function marked(ReflectionMethod $method, string $mark): bool {
		if (preg_match('/@' . $mark . '\b/', (string)$method->getDocComment()) === 1) {
			return true;
		}

		foreach ($method->getAttributes() as $attribute) {
			if (str_ends_with($attribute->getName(), '\\' . $mark) === true) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Each sitemap and robots.txt action is public and needs no CSRF token, so an unauthenticated client gets it.
	 *
	 * @param class-string $controller The controller.
	 * @param string       $action     The action.
	 * @param string       $route      The route name.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-sitemap-endpoints-require-no-authentication
	 *
	 * @return void
	 */
	#[DataProvider('endpoints')]
	public function testTheEndpointAnswersAnUnauthenticatedClient(string $controller, string $action, string $route): void {
		$method = new ReflectionMethod($controller, $action);

		$this->assertTrue(condition: self::marked(method: $method, mark: 'PublicPage'), message: $route . ' must be a public page');
		$this->assertTrue(condition: self::marked(method: $method, mark: 'NoCSRFRequired'), message: $route . ' must not need a CSRF token');

		$routes = (require __DIR__ . '/../../../appinfo/routes.php')['routes'];
		$verbs = array_column(array_filter($routes, static fn (array $entry): bool => $entry['name'] === $route), 'verb');
		$this->assertSame(expected: ['GET'], actual: $verbs, message: $route . ' must be one GET route');
	}
}
