<?php

/**
 * Unit tests for SitemapDocumentMapper::mandatoryGaps: the DiWoo elements a publication cannot fill.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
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

namespace Unit\Service;

use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\SitemapDocumentMapper;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @covers \OCA\OpenCatalogi\Service\SitemapDocumentMapper
 * @uses \OCA\OpenCatalogi\Service\SitemapDocumentFields
 * @uses \OCA\OpenCatalogi\Service\SitemapOrganisationElements
 * @uses \OCA\OpenCatalogi\Service\SitemapClassificationElements
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 */
class SitemapDocumentMapperTest extends TestCase {

	/**
	 * A publication without an organisation, a usable title, a category or a known handling misses all four.
	 *
	 * The title is a language map without a Dutch entry and without any non-empty string, so
	 * no title can be read from it. The first non-empty string of such a map does count.
	 *
	 * @return void
	 */
	public function testAPublicationWithNothingUsableMissesEveryMandatoryElement(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getInstalledApps')->willReturn([]);
		$mapper = new SitemapDocumentMapper(
			\Unit\Support\RecordedTooiRegister::service(),
			$this->createMock(WooCategoryRegistry::class),
			new OpenRegisterLookup($this->createMock(ContainerInterface::class), $appManager)
		);
		$axes = (new \ReflectionClassConstant(SitemapDocumentMapper::class, 'OPTIONAL_AXES'))->getValue();

		$gaps = $mapper->mandatoryGaps(['title' => ['en' => '', 'de' => ['nested']], 'soortHandeling' => 'no such handling']);

		$this->assertSame(['publisher', 'title', 'wooCategory', 'soortHandeling'], array_keys($gaps));
		$this->assertSame($axes['diwoo:titelcollectie'][1], $gaps['title']);
		$this->assertSame($axes['diwoo:classificatiecollectie'][1], $gaps['wooCategory']);
		$this->assertSame($axes['diwoo:documenthandelingen'][1], $gaps['soortHandeling']);
		$this->assertNotSame('', $gaps['publisher']);

		$withTitle = $mapper->mandatoryGaps(['title' => ['en' => '', 'de' => 'Besluit parkeren'], 'soortHandeling' => 'no such handling']);
		$this->assertArrayNotHasKey('title', $withTitle, 'A non-Dutch title string is still a title.');
	}//end testAPublicationWithNothingUsableMissesEveryMandatoryElement()

	/**
	 * A publisher the TOOI list knows but that has no name is still a gap, and says so.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function testAPublisherWithAnIdentifierButNoNameIsAGap(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getInstalledApps')->willReturn([]);
		$mapper = new SitemapDocumentMapper(
			\Unit\Support\RecordedTooiRegister::service(),
			$this->createMock(WooCategoryRegistry::class),
			new OpenRegisterLookup($this->createMock(ContainerInterface::class), $appManager)
		);

		$gaps = $mapper->mandatoryGaps(['tooiIdentifier' => 'https://identifier.overheid.nl/tooi/id/gemeente/gm0363']);

		$this->assertSame('organisation has no name', $gaps['publisher']);
	}//end testAPublisherWithAnIdentifierButNoNameIsAGap()
}//end class
