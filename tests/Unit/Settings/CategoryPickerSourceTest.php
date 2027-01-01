<?php

/**
 * Tests that every Woo category picker reads the administrator's order.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use OCA\OpenCatalogi\Service\RegisterConfigurationFile;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The merged publication schema's `wooCategory` names GET /api/woo/categories as its option source.
 *
 * The data widget, the edit dialog and the create dialog all read a property's
 * `x-options-from` (nextcloud-vue `fieldsFromSchema`), and that route answers
 * the categories in the administrator's order without the hidden ones.
 */
final class CategoryPickerSourceTest extends TestCase {

	/**
	 * The publication schema with every fragment merged in.
	 *
	 * @return array<string, mixed>
	 */
	private function publication(): array {
		$root = dirname(__DIR__, 3).'/lib/Settings';
		$base = json_decode(
			json: (string)file_get_contents($root.'/publication_register.json'),
			associative: true,
			flags: JSON_THROW_ON_ERROR
		);

		$merge  = new ReflectionMethod(objectOrMethod: RegisterConfigurationFile::class, method: 'mergeRegisterFragments');
		$merged = $merge->invoke(new RegisterConfigurationFile(), $base, $root.'/register.d');

		return $merged['components']['schemas']['publication'];
	}//end publication()

	/**
	 * The category picker reads the curated list, by code and label, and the enum stays as the fallback.
	 *
	 * @return void
	 */
	public function testTheCategoryPickerReadsTheCuratedList(): void {
		$property = $this->publication()['properties']['wooCategory'];

		self::assertSame(
			expected: [
				'url'          => '/apps/opencatalogi/api/woo/categories',
				'responsePath' => 'results',
				'valueField'   => 'code',
				'labelField'   => 'label',
			],
			actual: $property['x-options-from']
		);
		self::assertContains(needle: 'infocat001', haystack: $property['enum']);
		self::assertContains(needle: 'infocat018', haystack: $property['enum']);
	}//end testTheCategoryPickerReadsTheCuratedList()

	/**
	 * The source is a route the app serves, and the schema change moved the version.
	 *
	 * @return void
	 */
	public function testTheSourceIsServedAndTheVersionMoved(): void {
		$routes = (string)file_get_contents(dirname(__DIR__, 3).'/appinfo/routes.php');

		self::assertStringContainsString(
			needle: "['name' => 'woo#categories', 'url' => '/api/woo/categories', 'verb' => 'GET']",
			haystack: $routes
		);
		self::assertTrue(
			condition: version_compare((string)$this->publication()['version'], '0.0.22', '>='),
			message: (string)$this->publication()['version']
		);
	}//end testTheSourceIsServedAndTheVersionMoved()
	/**
	 * The document type picker reads the curated documentsoorten, storing the resource address (REQ-WVL-002).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function testTheDocumentTypePickerReadsTheCuratedList(): void {
		$publication = $this->publication();
		$routes = (string)file_get_contents(dirname(__DIR__, 3).'/appinfo/routes.php');

		self::assertSame(
			expected: [
				'url'          => '/apps/opencatalogi/api/woo/documentsoorten',
				'responsePath' => 'results',
				'valueField'   => 'uri',
				'labelField'   => 'label',
			],
			actual: $publication['properties']['documentsoort']['x-options-from']
		);
		self::assertStringContainsString(
			needle: "['name' => 'documentsoorten#index', 'url' => '/api/woo/documentsoorten', 'verb' => 'GET']",
			haystack: $routes
		);
		self::assertTrue(
			condition: version_compare((string)$publication['version'], '0.0.23', '>='),
			message: (string)$publication['version']
		);
	}//end testTheDocumentTypePickerReadsTheCuratedList()

	/**
	 * The kind of handling picker reads the curated documenthandelingen, storing the code (REQ-WVL-002).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function testTheHandlingPickerReadsTheCuratedList(): void {
		$publication = $this->publication();
		$property = $publication['properties']['soortHandeling'];

		self::assertSame(
			expected: [
				'url'          => '/apps/opencatalogi/api/woo/documenthandelingen',
				'responsePath' => 'results',
				'valueField'   => 'code',
				'labelField'   => 'label',
			],
			actual: $property['x-options-from']
		);
		self::assertSame(expected: ['ontvangst', 'vaststelling', 'ondertekening'], actual: $property['enum']);
		self::assertTrue(
			condition: version_compare((string)$publication['version'], '0.0.24', '>='),
			message: (string)$publication['version']
		);
	}//end testTheHandlingPickerReadsTheCuratedList()

	/**
	 * The publisher and responsible-organisation pickers read the activated organisations, storing the uuid (REQ-WVL-005).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function testTheOrganisationPickersReadTheActivatedOrganisations(): void {
		$publication = $this->publication();
		$routes = (string)file_get_contents(dirname(__DIR__, 3).'/appinfo/routes.php');
		$source = [
			'url'          => '/apps/opencatalogi/api/woo/organisations/publishers',
			'responsePath' => 'results',
			'valueField'   => 'uuid',
			'labelField'   => 'name',
		];

		foreach (['organization', 'responsibleOrganization'] as $key) {
			$property = $publication['properties'][$key];
			self::assertSame(expected: $source, actual: $property['x-options-from'], message: $key);
			self::assertSame(expected: 'nc-organisation', actual: $property['$ref'], message: $key.' still references the shared organisation');
		}

		self::assertStringContainsString(
			needle: "['name' => 'organisationActivation#publishers', 'url' => '/api/woo/organisations/publishers', 'verb' => 'GET']",
			haystack: $routes
		);
		self::assertTrue(
			condition: version_compare((string)$publication['version'], '0.0.25', '>='),
			message: (string)$publication['version']
		);
	}//end testTheOrganisationPickersReadTheActivatedOrganisations()
}//end class
