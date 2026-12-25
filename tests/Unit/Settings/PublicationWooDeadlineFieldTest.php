<?php

/**
 * The publication schema carries an optional Woo deadline.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/woo-deadline-field/specs/woo-compliance/spec.md#requirement-a-publication-may-carry-its-statutory-woo-deadline-req-wdf-001
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters -- PHPUnit assertion helpers take positional arguments.

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The shipped publication register, read as JSON.
 */
class PublicationWooDeadlineFieldTest extends TestCase {

	/**
	 * The publication schema as shipped.
	 *
	 * @return array<string, mixed>
	 */
	private function publicationSchema(): array {
		$file = dirname(__DIR__, 3) . '/lib/Settings/publication_register.json';
		$data = json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

		return $data['components']['schemas']['publication'];
	}//end publicationSchema()

	/**
	 * The deadline is an optional date-time with a title and a description.
	 *
	 * @return void
	 */
	public function testAPublicationMayCarryAWooDeadline(): void {
		$schema   = $this->publicationSchema();
		$deadline = $schema['properties']['wooDeadline'] ?? null;

		$this->assertIsArray($deadline);
		$this->assertSame('string', $deadline['type']);
		$this->assertSame('date-time', $deadline['format']);
		$this->assertNotSame('', (string)($deadline['title'] ?? ''));
		$this->assertNotSame('', (string)($deadline['description'] ?? ''));
		$this->assertNotContains('wooDeadline', $schema['required']);
	}//end testAPublicationMayCarryAWooDeadline()

	/**
	 * The register and the schema moved past the versions on main before this change.
	 *
	 * @return void
	 */
	public function testTheVersionsMovedPastTheOnesBeforeTheChange(): void {
		$file = dirname(__DIR__, 3) . '/lib/Settings/publication_register.json';
		$data = json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

		$this->assertTrue(version_compare($data['info']['version'], '0.7.5', '>'));
		$this->assertTrue(version_compare($this->publicationSchema()['version'], '0.0.10', '>'));
	}//end testTheVersionsMovedPastTheOnesBeforeTheChange()
}//end class
