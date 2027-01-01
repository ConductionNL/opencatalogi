<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\ValueList;

use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\ValueList\CuratedHandlingTypes;
use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the curated list of handling types an officer may choose from.
 *
 * @covers \OCA\OpenCatalogi\Service\ValueList\CuratedHandlingTypes
 */
class CuratedHandlingTypesTest extends TestCase {

	/**
	 * Build the list over a vocabulary and a choice store.
	 *
	 * @param array<string, string> $vocabulary The source labels with their uris.
	 * @param array|\Throwable      $choices    The stored choices by uri, or what the store throws.
	 *
	 * @return CuratedHandlingTypes
	 */
	private function curated(array $vocabulary, array|\Throwable $choices): CuratedHandlingTypes {
		$source = $this->createMock(TooiVocabularyService::class);
		$source->method('soortHandelingList')->willReturn($vocabulary);
		$store = $this->createMock(ValueListChoiceStore::class);
		$method = $store->method('forScheme')->with(CuratedHandlingTypes::SCHEME);
		if ($choices instanceof \Throwable) {
			$method->willThrowException($choices);
		} else {
			$method->willReturn($choices);
		}

		return new CuratedHandlingTypes($source, $store);
	}

	/**
	 * Only the curated codes are offered, matched without case or spaces, in source order.
	 *
	 * @return void
	 */
	public function testOnlyTheCuratedCodesAreOffered(): void {
		$list = $this->curated(
			[
				'Vaststelling' => 'https://example.test/vaststelling',
				'Archivering' => 'https://example.test/archivering',
				' ontvangst ' => 'https://example.test/ontvangst',
			],
			[]
		);

		$this->assertSame(
			[
				['code' => 'vaststelling', 'label' => 'Vaststelling', 'uri' => 'https://example.test/vaststelling'],
				['code' => 'ontvangst', 'label' => ' ontvangst ', 'uri' => 'https://example.test/ontvangst'],
			],
			$list->visible()
		);
	}

	/**
	 * A stored choice relabels, reorders and hides entries.
	 *
	 * @return void
	 */
	public function testStoredChoicesRelabelReorderAndHide(): void {
		$list = $this->curated(
			[
				'ontvangst' => 'https://example.test/ontvangst',
				'vaststelling' => 'https://example.test/vaststelling',
				'ondertekening' => 'https://example.test/ondertekening',
			],
			[
				'https://example.test/ontvangst' => ['localLabel' => 'Binnengekomen', 'order' => 2, 'hidden' => false, 'explanation' => '', 'active' => true],
				'https://example.test/vaststelling' => ['localLabel' => '', 'order' => 1, 'hidden' => false, 'explanation' => '', 'active' => true],
				'https://example.test/ondertekening' => ['localLabel' => '', 'order' => null, 'hidden' => true, 'explanation' => '', 'active' => true],
			]
		);

		$this->assertSame(
			[
				['code' => 'vaststelling', 'label' => 'vaststelling', 'uri' => 'https://example.test/vaststelling'],
				['code' => 'ontvangst', 'label' => 'Binnengekomen', 'uri' => 'https://example.test/ontvangst'],
			],
			$list->visible()
		);
	}

	/**
	 * When the choices cannot be read the curated members are offered as they are.
	 *
	 * @return void
	 */
	public function testUnreadableChoicesFallBackToTheCuratedMembers(): void {
		$list = $this->curated(['ontvangst' => 'https://example.test/ontvangst'], new \RuntimeException('store down'));

		$this->assertSame(
			[['code' => 'ontvangst', 'label' => 'ontvangst', 'uri' => 'https://example.test/ontvangst']],
			$list->visible()
		);
	}
}
