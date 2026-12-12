<?php

/**
 * Unit tests for PublicationLinks.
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
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Portal\PublicationLinker;
use OCA\OpenCatalogi\Service\Publication\CatalogSchemaSlugs;
use OCA\OpenCatalogi\Service\Publication\PublicationLinks;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The public page and the officer page of a publication.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\PublicationLinks
 */
class PublicationLinksTest extends TestCase {

	/** @var PublicationLinker&MockObject */
	private PublicationLinker $linker;

	/** @var CatalogSchemaSlugs&MockObject */
	private CatalogSchemaSlugs $catalogs;

	/** @var IURLGenerator&MockObject */
	private IURLGenerator $urls;

	/** @var IAppConfig&MockObject */
	private IAppConfig $config;

	private PublicationLinks $links;

	/**
	 * Wire the links to mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->linker = $this->createMock(PublicationLinker::class);
		$this->catalogs = $this->createMock(CatalogSchemaSlugs::class);
		$this->urls = $this->createMock(IURLGenerator::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params): string => 'https://nc.test/' . $route . '?' . http_build_query($params)
		);
		$this->links = new PublicationLinks(linker: $this->linker, catalogs: $this->catalogs, urls: $this->urls, config: $this->config);
	}//end setUp()

	/**
	 * Without a uuid both pages are empty and nothing is looked up.
	 *
	 * @return void
	 */
	public function testWithoutAUuidBothPagesAreEmpty(): void {
		$this->linker->expects($this->never())->method('publicUrl');
		$this->catalogs->expects($this->never())->method('getCatalogSlugForSchema');

		$this->assertSame(['publicUrl' => '', 'officerUrl' => ''], $this->links->for(uuid: '', schema: '7'));
	}//end testWithoutAUuidBothPagesAreEmpty()

	/**
	 * A catalogue listing the schema opens the publication itself in that catalogue.
	 *
	 * @return void
	 */
	public function testTheCatalogueListingTheSchemaOpensThePublication(): void {
		$this->linker->method('publicUrl')->with('u-1')->willReturn('https://portal.test/publicaties/u-1');
		$this->catalogs->method('getCatalogSlugForSchema')->with('7')->willReturn('woo');
		$this->config->expects($this->never())->method('getValueString');

		$this->assertSame(
			[
				'publicUrl'  => 'https://portal.test/publicaties/u-1',
				'officerUrl' => 'https://nc.test/opencatalogi.ui.publicationsPage?catalogSlug=woo&id=u-1',
			],
			$this->links->for(uuid: 'u-1', schema: '7')
		);
	}//end testTheCatalogueListingTheSchemaOpensThePublication()

	/**
	 * Without a listing catalogue the default catalogue's publications open, trimmed.
	 *
	 * @return void
	 */
	public function testWithoutAListingCatalogueTheDefaultCatalogueOpens(): void {
		$this->linker->method('publicUrl')->willReturn('https://portal.test/publicaties/u-1');
		$this->catalogs->method('getCatalogSlugForSchema')->willReturn(null);
		$this->config->method('getValueString')->with('opencatalogi', 'publication_url_catalog', '')->willReturn('  publicaties ');

		$this->assertSame(
			'https://nc.test/opencatalogi.ui.publicationsIndex?catalogSlug=publicaties',
			$this->links->for(uuid: 'u-1', schema: '7')['officerUrl']
		);
	}//end testWithoutAListingCatalogueTheDefaultCatalogueOpens()

	/**
	 * Without a listing catalogue and without a default the officer page is empty.
	 *
	 * @return void
	 */
	public function testWithoutAnyCatalogueTheOfficerPageIsEmpty(): void {
		$this->linker->method('publicUrl')->willReturn('https://portal.test/publicaties/u-1');
		$this->catalogs->method('getCatalogSlugForSchema')->willReturn(null);
		$this->config->method('getValueString')->willReturn('   ');
		$this->urls->expects($this->never())->method('linkToRouteAbsolute');

		$this->assertSame(
			['publicUrl' => 'https://portal.test/publicaties/u-1', 'officerUrl' => ''],
			$this->links->for(uuid: 'u-1', schema: '7')
		);
	}//end testWithoutAnyCatalogueTheOfficerPageIsEmpty()
}//end class
