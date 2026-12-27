<?php

/**
 * OpenCatalogi MinimumOpenRegisterVersionTest.
 *
 * The minimum OpenRegister version has one home, the setup check's
 * OpenRegisterCompatibility, and the old constant is gone.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @version GIT: <git_id>
 *
 * @link https://github.com/ConductionNL/opencatalogi
 *
 * @spec openspec/specs/admin-settings/spec.md#requirement-minimum-openregister-version-constant-deleted-set-or-004
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\AppInfo\OpenRegisterCompatibility;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Tests that SettingsService and its interface carry no minimum-version constant.
 */
class MinimumOpenRegisterVersionTest extends TestCase {
	private const FILES = [
		'lib/Service/SettingsService.php',
		'lib/Contract/SettingsServiceInterface.php',
	];

	/**
	 * Neither file defines or uses the old constant.
	 *
	 * @return void
	 */
	public function testNeitherFileMentionsTheOldConstant(): void {
		foreach (self::FILES as $file) {
			$source = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
			$this->assertIsString($source);
			$this->assertStringNotContainsString('MIN_OPENREGISTER_VERSION', $source, $file);
		}
	}//end testNeitherFileMentionsTheOldConstant()

	/**
	 * The three version-taking methods of the service default to the setup check's one version.
	 *
	 * @return void
	 */
	public function testTheDefaultMinimumComesFromTheSetupCheck(): void {
		foreach (['isOpenRegisterInstalled' => 'minVersion', 'installOrUpdateOpenRegister' => 'minVersion', 'initialize' => 'minORVersion'] as $method => $argument) {
			$parameter = (new ReflectionMethod('OCA\OpenCatalogi\Service\SettingsService', $method))->getParameters()[0];
			$this->assertSame($argument, $parameter->getName());
			$this->assertSame(OpenRegisterCompatibility::REQUIRED_VERSION, $parameter->getDefaultValue(), $method);
		}
	}//end testTheDefaultMinimumComesFromTheSetupCheck()
}//end class
