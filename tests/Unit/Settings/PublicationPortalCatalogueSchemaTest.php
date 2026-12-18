<?php

/**
 * The publication declares the fields a portal's request catalogue reads.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-28-publication-lists-in-a-portal-catalogue/specs/publications/spec.md#requirement-a-publication-says-which-portal-catalogue-lists-it-req-ppc-001
 */

declare(strict_types=1);

namespace Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Reads the register files as they ship.
 *
 * @coversNothing
 */
class PublicationPortalCatalogueSchemaTest extends TestCase {

	private const SETTINGS = __DIR__ . '/../../../lib/Settings/';

	/**
	 * The publication schema of one register file.
	 *
	 * @param string $file The file under lib/Settings.
	 *
	 * @return array<string, mixed>
	 */
	private static function publication(string $file): array {
		$data = json_decode((string)file_get_contents(self::SETTINGS . $file), true, 512, JSON_THROW_ON_ERROR);

		return $data['components']['schemas']['publication'];
	}//end publication()

	/**
	 * Portal, topic and route are optional plain strings; portal and topic can be filtered on.
	 *
	 * @return void
	 */
	public function testThePublicationDeclaresTheCatalogueFields(): void {
		$properties = self::publication(file: 'register.d/publication-lists-in-a-portal-catalogue.json')['properties'];

		self::assertSame(expected: ['portal', 'topic', 'route'], actual: array_keys($properties));
		foreach ($properties as $name => $property) {
			self::assertSame(expected: 'string', actual: $property['type'], message: $name);
			self::assertNotSame(expected: '', actual: $property['title'] ?? '', message: $name);
			self::assertNotSame(expected: '', actual: $property['description'] ?? '', message: $name);
		}

		self::assertTrue(condition: $properties['portal']['facetable']);
		self::assertTrue(condition: $properties['topic']['facetable']);
	}//end testThePublicationDeclaresTheCatalogueFields()

	/**
	 * No publication has to name a portal, and the base schema does not declare the fields twice.
	 *
	 * @return void
	 */
	public function testTheFieldsAreOptional(): void {
		$base = self::publication(file: 'publication_register.json');

		self::assertSame(expected: [], actual: array_intersect(['portal', 'topic', 'route'], ($base['required'] ?? [])));
		self::assertSame(expected: [], actual: array_intersect(['portal', 'topic', 'route'], array_keys($base['properties'])));
	}//end testTheFieldsAreOptional()

	/**
	 * The schema change moves the merged version, carried by the last fragment in name order.
	 *
	 * @return void
	 */
	public function testTheMergedVersionMoves(): void {
		$fragments = glob(self::SETTINGS . 'register.d/*.json');
		sort($fragments);
		$version = null;
		foreach ($fragments as $fragment) {
			$data = json_decode((string)file_get_contents($fragment), true, 512, JSON_THROW_ON_ERROR);
			$version = ($data['components']['schemas']['publication']['version'] ?? $version);
		}

		self::assertTrue(condition: version_compare((string)$version, '0.0.21', '>='), message: (string)$version);
	}//end testTheMergedVersionMoves()
}//end class
