<?php

/**
 * What a harvester readiness check reads about the sitemaps and the standard version.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/woo-index-harvester-readiness/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\SitemapService;
use OCA\OpenCatalogi\Service\SitemapStandards;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\SitemapStandards
 */
class SitemapStandardsTest extends TestCase {

	/**
	 * The file names come from the sitemap service unchanged.
	 *
	 * @return void
	 */
	public function testSitemapFilesAreTheServicesFiles(): void {
		$sitemaps = $this->createMock(SitemapService::class);
		$sitemaps->method('sitemapFiles')->willReturn(['sitemapindex.xml' => 'Index']);

		$standards = new SitemapStandards($sitemaps, $this->createMock(StandardsVersionService::class));

		$this->assertSame(['sitemapindex.xml' => 'Index'], $standards->sitemapFiles());
	}//end testSitemapFilesAreTheServicesFiles()

	/**
	 * Validation always asks for page one of the given catalog and file.
	 *
	 * @return void
	 */
	public function testValidateFirstPageAsksForPageOne(): void {
		$sitemaps = $this->createMock(SitemapService::class);
		$sitemaps->expects($this->once())->method('validateDiwooOutput')
			->with('woo', 'sitemap-1.xml', 1)
			->willReturn(['valid' => true]);

		$standards = new SitemapStandards($sitemaps, $this->createMock(StandardsVersionService::class));

		$this->assertSame(['valid' => true], $standards->validateFirstPage('woo', 'sitemap-1.xml'));
	}//end testValidateFirstPageAsksForPageOne()

	/**
	 * The version comparison is the version service's answer.
	 *
	 * @return void
	 */
	public function testVersionComparisonIsTheVersionServicesAnswer(): void {
		$versions = $this->createMock(StandardsVersionService::class);
		$versions->method('diwooVersion')->willReturn(['declared' => '2.0', 'published' => '2.1', 'status' => 'behind']);

		$standards = new SitemapStandards($this->createMock(SitemapService::class), $versions);

		$this->assertSame(['declared' => '2.0', 'published' => '2.1', 'status' => 'behind'], $standards->versionComparison());
	}//end testVersionComparisonIsTheVersionServicesAnswer()
}//end class
