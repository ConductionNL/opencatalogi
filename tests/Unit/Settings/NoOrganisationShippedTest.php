<?php

/**
 * The app ships no organisation schema and no organisation seed: organisations are OpenRegister's shared record.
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
 * @spec openspec/specs/shared-organisation/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Walks every register descriptor and example set the app ships.
 *
 * @coversNothing
 */
final class NoOrganisationShippedTest extends TestCase {

	/**
	 * Every shipped descriptor, with its components.
	 *
	 * @return array<string, array<string, mixed>> The components by file.
	 */
	private static function descriptors(): array {
		$root = dirname(__DIR__, 3) . '/lib/Settings';
		$files = array_merge(
			[$root . '/publication_register.json'],
			glob($root . '/register.d/*.json') ?: [],
			glob($root . '/example-sets/*/*.json') ?: [],
			glob($root . '/example-sets/*.json') ?: []
		);

		$out = [];
		foreach ($files as $file) {
			$decoded = json_decode((string)file_get_contents($file), true);
			if (is_array($decoded) === true && is_array($decoded['components'] ?? null) === true) {
				$out[basename(dirname($file)) . '/' . basename($file)] = $decoded['components'];
			}
		}

		return $out;
	}//end descriptors()

	public function testNoDescriptorCreatesAnOrganizationSchema(): void {
		$descriptors = self::descriptors();
		$this->assertNotEmpty($descriptors);

		foreach ($descriptors as $file => $components) {
			foreach (array_keys((array)($components['schemas'] ?? [])) as $slug) {
				$this->assertNotContains(strtolower((string)$slug), ['organization', 'organisation'], $file . ' declares an organisation schema');
			}
		}
	}//end testNoDescriptorCreatesAnOrganizationSchema()

	public function testNoSeedNamesTheOrganizationSchemaOrCarriesAnOrganizationSlug(): void {
		foreach (self::descriptors() as $file => $components) {
			foreach ((array)($components['objects'] ?? []) as $object) {
				$schema = (string)($object['@self']['schema'] ?? '');
				$this->assertNotContains(strtolower($schema), ['organization', 'organisation'], $file . ' seeds an organisation');
				$this->assertArrayNotHasKey('organization', $object, $file . ' seeds an organization value');
			}
		}
	}//end testNoSeedNamesTheOrganizationSchemaOrCarriesAnOrganizationSlug()
}//end class
