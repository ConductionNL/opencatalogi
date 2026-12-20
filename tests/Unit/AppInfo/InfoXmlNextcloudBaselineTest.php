<?php

/**
 * The Nextcloud baseline of appinfo/info.xml is the one OpenRegister installs on.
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
 * @spec openspec/specs/app-packaging/spec.md
 */

declare(strict_types=1);

namespace Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Tests for the <nextcloud> dependency of appinfo/info.xml.
 */
class InfoXmlNextcloudBaselineTest extends TestCase {

	/**
	 * The minimum is 32 and the maximum stays at or above it.
	 *
	 * @return void
	 */
	public function testTheNextcloudBaselineIsThirtyTwoWithTheSupportedCeiling(): void {
		$xml = simplexml_load_string(data: (string)file_get_contents(filename: __DIR__ . '/../../../appinfo/info.xml'));
		$this->assertNotFalse(condition: $xml);

		$nextcloud = $xml->dependencies->nextcloud;
		$this->assertSame(expected: '32', actual: (string)$nextcloud['min-version']);
		$this->assertGreaterThanOrEqual(expected: 32, actual: (int)$nextcloud['max-version']);
	}//end testTheNextcloudBaselineIsThirtyTwoWithTheSupportedCeiling()
}//end class
