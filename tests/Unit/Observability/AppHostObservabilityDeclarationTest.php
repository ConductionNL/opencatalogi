<?php

/**
 * Tests the declarations that make OpenCatalogi's health and metrics endpoints
 * come from OpenRegister's AppHost engine and not from bespoke controllers.
 *
 * The engine itself is OpenRegister's; what OpenCatalogi owns, and what these
 * tests pin, is the manifest block it reads, the route aliases and the
 * absence of the old controllers.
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
 * @spec openspec/specs/adopt-apphost/spec.md
 */

declare(strict_types=1);

namespace Unit\Observability;

use PHPUnit\Framework\TestCase;

class AppHostObservabilityDeclarationTest extends TestCase {

	/**
	 * Read the observability block of the shipped manifest.
	 *
	 * @return array<string, mixed>
	 */
	private function observability(): array {
		$manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/src/manifest.json'), true);
		$this->assertIsArray($manifest);
		$this->assertArrayHasKey('observability', $manifest);

		return $manifest['observability'];
	}//end observability()

	/**
	 * Index the declared health checks by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function healthChecks(): array {
		$checks = [];
		foreach ($this->observability()['health']['checks'] as $check) {
			$checks[$check['id']] = $check;
		}

		return $checks;
	}//end healthChecks()

	/**
	 * Healthy instance, database failure and filesystem failure all follow from
	 * the declared checks and their severities under the adr006 policy.
	 *
	 * @return void
	 */
	public function testHealthDeclaresADatabaseAndAFilesystemCheckUnderTheAdr006Policy(): void {
		$health = $this->observability()['health'];
		$this->assertSame('adr006', $health['statusCodePolicy']);

		$checks = $this->healthChecks();
		$this->assertSame(['database', 'filesystem'], array_keys($checks));
	}//end testHealthDeclaresADatabaseAndAFilesystemCheckUnderTheAdr006Policy()

	/**
	 * A database failure is critical (the 503), a filesystem failure only degrades (the 200).
	 *
	 * @return void
	 */
	public function testADatabaseFailureIsCriticalAndAFilesystemFailureIsDegraded(): void {
		$checks = $this->healthChecks();

		$this->assertSame('database', $checks['database']['type']);
		$this->assertSame('critical', $checks['database']['severity']);
		$this->assertSame('filesystem', $checks['filesystem']['type']);
		$this->assertSame('degraded', $checks['filesystem']['severity']);
	}//end testADatabaseFailureIsCriticalAndAFilesystemFailureIsDegraded()

	/**
	 * The metrics block merges the domain provider and counts search requests declaratively.
	 *
	 * @return void
	 */
	public function testMetricsMergeTheProviderAndCountSearchRequestsFromTheMetricsTable(): void {
		$byKind = [];
		foreach ($this->observability()['metrics'] as $descriptor) {
			$kind = $descriptor['kind'] ?? ($descriptor['source']['kind'] ?? '');
			$byKind[$kind][] = $descriptor;
		}

		$this->assertArrayHasKey('provider', $byKind, 'the provider descriptor is declared');
		$this->assertArrayHasKey('tableCount', $byKind, 'search requests are a declarative table count');

		$search = $byKind['tableCount'][0];
		$this->assertSame('search_requests_total', $search['name']);
		$this->assertSame('openregister_metrics', $search['source']['table']);
	}//end testMetricsMergeTheProviderAndCountSearchRequestsFromTheMetricsTable()

	/**
	 * Both endpoints keep their URL and resolve to the engine's generic controllers.
	 *
	 * @return void
	 */
	public function testTheHealthAndMetricsRoutesResolveToTheAppHostGenerics(): void {
		$routes = require dirname(__DIR__, 3).'/appinfo/routes.php';
		$byUrl  = [];
		foreach ($routes['routes'] as $route) {
			$byUrl[$route['url']] = $route;
		}

		$this->assertSame('OCA\OpenCatalogi\AppHost\Controller\GenericHealth#index', $byUrl['/api/health']['name']);
		$this->assertSame('GET', $byUrl['/api/health']['verb']);
		$this->assertSame('OCA\OpenCatalogi\AppHost\Controller\GenericMetrics#index', $byUrl['/api/metrics']['name']);
		$this->assertSame('GET', $byUrl['/api/metrics']['verb']);
	}//end testTheHealthAndMetricsRoutesResolveToTheAppHostGenerics()

	/**
	 * Neither bespoke controller is shipped any more.
	 *
	 * @return void
	 */
	public function testNoBespokeHealthOrMetricsControllerRemains(): void {
		$controllers = dirname(__DIR__, 3).'/lib/Controller';

		$this->assertFileDoesNotExist($controllers.'/HealthController.php');
		$this->assertFileDoesNotExist($controllers.'/MetricsController.php');
	}//end testNoBespokeHealthOrMetricsControllerRemains()
}//end class
