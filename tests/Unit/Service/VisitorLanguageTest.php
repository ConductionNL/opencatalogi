<?php

/**
 * Tests for VisitorLanguage when OpenRegister's language service is unusable.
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
 *
 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenCatalogi\Service\VisitorLanguage;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * A language service that predates translations is treated as absent.
 *
 * @covers \OCA\OpenCatalogi\Service\VisitorLanguage
 */
class VisitorLanguageTest extends TestCase {

	/**
	 * A service without setPreferredLanguage() answers in the source language and sets nothing.
	 *
	 * @return void
	 */
	public function testALanguageServiceWithoutPreferredLanguageIsNotUsed(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn(new \stdClass());
		$language = new VisitorLanguage(container: $container);

		$this->assertSame(PublicationQueryService::SOURCE_LANGUAGE, $language->applyVisitorLanguage(queryParams: ['_lang' => 'en'], acceptLanguage: 'en'));
		$this->assertSame(
			['Content-Language' => PublicationQueryService::SOURCE_LANGUAGE, 'X-Source-Language' => PublicationQueryService::SOURCE_LANGUAGE],
			$language->languageHeaders()
		);
	}//end testALanguageServiceWithoutPreferredLanguageIsNotUsed()
}//end class
