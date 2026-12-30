<?php

/**
 * The quality score is advisory: nothing that publishes, depublishes, retains or
 * decides visibility may read it.
 *
 * @category Test
 * @package  Unit\Architecture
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
 * @spec openspec/specs/publication-quality/spec.md#requirement-score-is-advisory-privacy-safe-and-derived-storage-only-pqm-004
 */

declare(strict_types=1);

namespace Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * No class on the publish, depublish, retention or visibility path refers to the quality scorer.
 */
class QualityAdvisoryArchitectureTest extends TestCase {

	/**
	 * The file-name patterns of the classes that decide whether a publication is public or kept.
	 *
	 * @var array<int, string>
	 */
	private const GATING_FILES = [
		'lib/Service/Publication*.php',
		'lib/Service/Retention*.php',
		'lib/Service/Publish*.php',
		'lib/Service/ChecksPublicationWindow.php',
		'lib/Controller/Publication*.php',
		'lib/Controller/Depublication*.php',
		'lib/Controller/Retention*.php',
		'lib/Controller/Publish*.php',
		'lib/Listener/Publication*.php',
		'lib/Listener/Publisher*.php',
	];

	/**
	 * The gating files that exist in the repository.
	 *
	 * @return array<int, string>
	 */
	private function gatingFiles(): array {
		$root = dirname(__DIR__, 3);
		$files = [];
		foreach (self::GATING_FILES as $pattern) {
			$files = array_merge($files, (glob($root . '/' . $pattern) ?: []));
		}

		// The score's own consumers are not gates.
		return array_values(array_filter($files, static fn (string $file): bool => basename($file) !== 'PublicationQuality.php'));
	}//end gatingFiles()

	/**
	 * Publishing, depublishing, retention and visibility never read the quality score.
	 *
	 * @return void
	 */
	public function testNothingThatGatesPublicationReadsTheQualityScore(): void {
		$files = $this->gatingFiles();
		$this->assertGreaterThan(20, count($files), 'the gating classes were not found');

		$readers = [];
		foreach ($files as $file) {
			if (preg_match('/QualityService|PublicationQuality|scoreDataset|dqvMeasurements/', (string)file_get_contents($file)) === 1) {
				$readers[] = basename($file);
			}
		}

		$this->assertSame([], $readers, 'the quality score is advisory and must not gate publication');
	}//end testNothingThatGatesPublicationReadsTheQualityScore()
}//end class
