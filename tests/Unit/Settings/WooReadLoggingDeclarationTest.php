<?php

/**
 * The five Woo schemas opt in to OpenRegister's read logging.
 *
 * @category Test
 * @package  Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Settings;

use OCA\OpenCatalogi\Repair\SeedProcessingActivity;
use OCA\OpenCatalogi\Service\RegisterConfigurationFile;
use OCA\OpenCatalogi\Service\SettingsService;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Read against the register the app imports: the monolith with every fragment merged in (REQ-WAB-001).
 */
#[CoversNothing]
class WooReadLoggingDeclarationTest extends TestCase {

	/**
	 * The five schemas, with the version each had before this change.
	 */
	private const BEFORE = [
		'wooAssessment' => '0.6.0',
		'wooBatch'      => '0.3.0',
		'depublication' => '0.2.2',
		'wooRequest'    => '0.2.0',
		'publication'   => '0.0.8',
	];

	/**
	 * The merged register, as SettingsService builds it for the import.
	 *
	 * @return array The register document.
	 */
	public static function mergedRegister(): array {
		$root  = dirname(__DIR__, 3);
		$read  = new ReflectionMethod(RegisterConfigurationFile::class, 'readConfigurationFile');
		$merge = new ReflectionMethod(RegisterConfigurationFile::class, 'mergeRegisterFragments');

		return $merge->invoke(new RegisterConfigurationFile(), $read->invoke(new RegisterConfigurationFile(), $root.'/lib/Settings/publication_register.json'), $root.'/lib/Settings/register.d');

	}//end mergedRegister()

	/**
	 * Each schema declares logReads with the seeded activity, and its version is bumped.
	 *
	 * @return void
	 */
	public function testTheFiveSchemasOptIn(): void {
		$schemas = self::mergedRegister()['components']['schemas'];

		foreach (self::BEFORE as $slug => $before) {
			$processing = ($schemas[$slug]['configuration']['x-openregister-processing'] ?? null);
			$this->assertIsArray($processing, $slug.' does not declare x-openregister-processing');
			$this->assertTrue($processing['logReads'], $slug);
			$this->assertSame(expected: SeedProcessingActivity::CODE, actual: $processing['activity'], message: $slug);
			$this->assertSame(expected: SeedProcessingActivity::CODE, actual: $processing['attribution']['default'], message: $slug);
			$this->assertTrue(version_compare($schemas[$slug]['version'], $before, '>'), $slug.' version was not bumped past '.$before);
		}

		$this->assertTrue(($schemas['publication']['configuration']['autoPublish'] ?? null) !== null, 'the merge dropped publication autoPublish');

	}//end testTheFiveSchemasOptIn()

	/**
	 * No later fragment's version overwrites the bump with a lower one: a fragment
	 * that sorts after this one may only raise a schema's version further.
	 *
	 * @return void
	 */
	public function testTheFragmentIsMergedLast(): void {
		$directory = dirname(__DIR__, 3).'/lib/Settings/register.d/';
		$fragment  = json_decode((string) file_get_contents($directory.'woo-x-access-boundary-hardening.json'), true, 512, JSON_THROW_ON_ERROR);
		$schemas   = self::mergedRegister()['components']['schemas'];

		foreach ($fragment['components']['schemas'] as $slug => $schema) {
			$this->assertTrue(
				condition: version_compare($schemas[$slug]['version'], $schema['version'], '>='),
				message: $slug.' merged at '.$schemas[$slug]['version'].', below this fragment\'s '.$schema['version']
			);
			$this->assertSame(
				expected: $schema['configuration']['x-openregister-processing'],
				actual: $schemas[$slug]['configuration']['x-openregister-processing'],
				message: $slug
			);
		}

	}//end testTheFragmentIsMergedLast()
}//end class
