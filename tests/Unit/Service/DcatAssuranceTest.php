<?php

/**
 * Unit tests for DcatAssurance.
 *
 * Covers the optional DQV quality measurements on a dataset node (PQM-002) and
 * the profile-version violation report.
 *
 * @category Test
 * @package  Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatAssurance;
use OCA\OpenCatalogi\Service\QualityService;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DcatAssurance.
 */
class DcatAssuranceTest extends TestCase {

	private StandardsVersionService|MockObject $versions;

	/**
	 * Set up the version service double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->versions = $this->createMock(StandardsVersionService::class);

	}//end setUp()

	/**
	 * A scorer using the default (EU MQA) weights.
	 *
	 * @return QualityService
	 */
	private function scorer(): QualityService {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default = 0): int => $default
		);

		return new QualityService($config);

	}//end scorer()

	/**
	 * Without a quality scorer the dataset node is returned untouched (DQV absent by default).
	 *
	 * @return void
	 */
	public function testNodeIsUnchangedWithoutAScorer(): void {
		$node = ['@id' => 'https://host/api/woo/u1', 'dct:title' => 'A dataset'];

		$result = (new DcatAssurance($this->versions))->withQualityMeasurements($node);

		$this->assertSame($node, $result);
		$this->assertArrayNotHasKey('dqv:hasQualityMeasurement', $result);

	}//end testNodeIsUnchangedWithoutAScorer()

	/**
	 * With a scorer the node carries one measurement per dimension plus the total, and keeps its own triples.
	 *
	 * @return void
	 */
	public function testNodeCarriesMeasurementsWithAScorer(): void {
		$node = ['@id' => 'https://host/api/woo/u1', 'dct:title' => 'A dataset'];

		$result = (new DcatAssurance($this->versions, $this->scorer()))->withQualityMeasurements($node);

		$this->assertSame('A dataset', $result['dct:title']);
		$this->assertCount(count(QualityService::DIMENSIONS) + 1, $result['dqv:hasQualityMeasurement']);
		foreach ($result['dqv:hasQualityMeasurement'] as $measurement) {
			$this->assertSame('dqv:QualityMeasurement', $measurement['@type']);
		}

	}//end testNodeCarriesMeasurementsWithAScorer()

	/**
	 * A feed that declares a superseded profile is reported with both versions.
	 *
	 * @return void
	 */
	public function testBehindProfileIsReported(): void {
		$this->versions->method('dcatApNlVersion')->willReturn(
			['status' => StandardsVersionService::STATUS_BEHIND, 'declared' => '2.0', 'published' => '2.1']
		);

		$violations = (new DcatAssurance($this->versions))->profileVersionViolations();

		$this->assertSame([['axis' => 'profile-version', 'declared' => '2.0', 'published' => '2.1']], $violations);

	}//end testBehindProfileIsReported()

	/**
	 * A current profile yields no violation.
	 *
	 * @return void
	 */
	public function testCurrentProfileHasNoViolation(): void {
		$this->versions->method('dcatApNlVersion')->willReturn(
			['status' => 'current', 'declared' => '2.1', 'published' => '2.1']
		);

		$this->assertSame([], (new DcatAssurance($this->versions))->profileVersionViolations());

	}//end testCurrentProfileHasNoViolation()
}//end class
