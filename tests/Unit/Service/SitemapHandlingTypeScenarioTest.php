<?php

/**
 * Scenario tests for the DiWoo handling type of a sitemap document (WOO-TOOI-003).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-diwoosoorthandeling-is-bound-to-the-diwoo-value-list-woo-tooi-003
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\SitemapClassificationElements;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Unit\Support\RecordedTooiRegister;

/**
 * The handling type of a document resolves through the recorded DiWoo documenthandelingen value list.
 *
 * @covers \OCA\OpenCatalogi\Service\SitemapClassificationElements
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 */
class SitemapHandlingTypeScenarioTest extends TestCase {

	/**
	 * The value-list member `ontvangst`, as the recorded documenthandelingen list names it.
	 *
	 * @var string
	 */
	private const ONTVANGST = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_dfcee535';

	/**
	 * The value-list member `vaststelling`, as the recorded documenthandelingen list names it.
	 *
	 * @var string
	 */
	private const VASTSTELLING = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_641ecd76';

	/**
	 * The elements builder over the recorded value lists; the handling type needs no OpenRegister.
	 *
	 * @return SitemapClassificationElements
	 */
	private function elements(): SitemapClassificationElements {
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(value: []);

		return new SitemapClassificationElements(
			tooiVocabulary: RecordedTooiRegister::service(),
			openRegister: new OpenRegisterLookup(container: $this->createMock(originalClassName: ContainerInterface::class), appManager: $apps)
		);
	}

	/**
	 * A publication that declares no handling type reads `ontvangst`, resolved as a member of the value list.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-default-handling-type-resolves-through-the-value-list
	 *
	 * @return void
	 */
	public function testTheDefaultHandlingTypeResolvesThroughTheValueList(): void {
		$element = $this->elements()->handling(publication: ['title' => 'Besluit'], handlingTime: '2026-03-02T09:00:00+00:00');

		$this->assertSame(
			expected: ['#text' => 'ontvangst', '@resource' => self::ONTVANGST],
			actual: $element['diwoo:documenthandeling']['diwoo:soortHandeling']
		);
		$this->assertSame(expected: '2026-03-02T09:00:00+00:00', actual: $element['diwoo:documenthandeling']['diwoo:atTime']);
	}

	/**
	 * A publication that declares `vaststelling` reads `vaststelling`, with that member's URI from the value list.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-declared-handling-type-is-honoured
	 *
	 * @return void
	 */
	public function testADeclaredHandlingTypeIsHonoured(): void {
		$element = $this->elements()->handling(publication: ['soortHandeling' => 'vaststelling'], handlingTime: '');

		$this->assertSame(
			expected: ['#text' => 'vaststelling', '@resource' => self::VASTSTELLING],
			actual: $element['diwoo:documenthandeling']['diwoo:soortHandeling']
		);
	}

	/**
	 * A declared handling type that is not on the value list is not emitted as a literal.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-declared-handling-type-is-honoured
	 *
	 * @return void
	 */
	public function testAHandlingTypeOffTheValueListIsNotEmitted(): void {
		$this->assertNull(actual: $this->elements()->handling(publication: ['soortHandeling' => 'goedkeuring'], handlingTime: ''));
	}
}
