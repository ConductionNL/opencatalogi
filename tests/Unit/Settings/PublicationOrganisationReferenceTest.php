<?php

/**
 * A publication's organisation points at OpenRegister's shared organisation projection.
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

namespace Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The publication schema's `organization` is a uuid reference to `nc-organisation`, so extending it
 * inlines the shared record from OpenRegister instead of a copy this app keeps.
 */
class PublicationOrganisationReferenceTest extends TestCase {

	/**
	 * The publication schema's organization property is a uuid that references the shared projection.
	 *
	 * @return void
	 */
	public function testThePublicationOrganisationReferencesTheSharedProjection(): void {
		$register = json_decode((string)file_get_contents(dirname(__DIR__, 3).'/lib/Settings/publication_register.json'), true);
		$organisation = $register['components']['schemas']['publication']['properties']['organization'] ?? null;

		$this->assertIsArray($organisation, 'the publication schema declares organization');
		$this->assertSame('nc-organisation', $organisation['$ref'] ?? null);
		$this->assertSame('uuid', $organisation['format'] ?? null);
		$this->assertSame('string', $organisation['type'] ?? null);

	}//end testThePublicationOrganisationReferencesTheSharedProjection()
}//end class
