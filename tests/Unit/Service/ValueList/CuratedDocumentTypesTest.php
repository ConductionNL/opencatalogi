<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\ValueList;

use OCA\OpenCatalogi\Contract\DocumentTypeVocabularyInterface;
use OCA\OpenCatalogi\Service\ValueList\CuratedDocumentTypes;
use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the curated list of document types an officer may choose from.
 *
 * @covers \OCA\OpenCatalogi\Service\ValueList\CuratedDocumentTypes
 */
class CuratedDocumentTypesTest extends TestCase {

	/**
	 * Build the list over a vocabulary and a choice store.
	 *
	 * @param array<int, array{code: string, label: string, uri: string}> $members The vocabulary's document types.
	 * @param array|\Throwable                                           $choices The stored choices by uri, or what the store throws.
	 *
	 * @return CuratedDocumentTypes
	 */
	private function curated(array $members, array|\Throwable $choices): CuratedDocumentTypes {
		$vocabulary = $this->createMock(DocumentTypeVocabularyInterface::class);
		$vocabulary->method('documentsoortList')->willReturn($members);
		$store = $this->createMock(ValueListChoiceStore::class);
		$method = $store->method('forScheme')->with(CuratedDocumentTypes::SCHEME);
		if ($choices instanceof \Throwable) {
			$method->willThrowException($choices);
		} else {
			$method->willReturn($choices);
		}

		return new CuratedDocumentTypes($vocabulary, $store);
	}

	/**
	 * A member of the vocabulary.
	 *
	 * @param string $code The code.
	 * @param string $label The source label.
	 *
	 * @return array{code: string, label: string, uri: string}
	 */
	private static function member(string $code, string $label): array {
		return ['code' => $code, 'label' => $label, 'uri' => 'https://example.test/' . $code];
	}

	/**
	 * Without choices every document type is offered, in source order.
	 *
	 * @return void
	 */
	public function testWithoutChoicesEveryTypeIsOfferedInSourceOrder(): void {
		$members = [self::member('brief', 'Brief'), self::member('besluit', 'Besluit')];

		$this->assertSame($members, $this->curated($members, [])->visible());
	}

	/**
	 * A stored choice relabels and reorders entries, and hides the ones switched off.
	 *
	 * @return void
	 */
	public function testStoredChoicesRelabelReorderAndHide(): void {
		$list = $this->curated(
			[self::member('brief', 'Brief'), self::member('besluit', 'Besluit'), self::member('nota', 'Nota')],
			[
				'https://example.test/brief' => ['localLabel' => 'Schrijven', 'order' => 2, 'hidden' => false, 'explanation' => '', 'active' => true],
				'https://example.test/besluit' => ['localLabel' => '', 'order' => 1, 'hidden' => false, 'explanation' => '', 'active' => true],
				'https://example.test/nota' => ['localLabel' => '', 'order' => null, 'hidden' => true, 'explanation' => '', 'active' => true],
			]
		);

		$this->assertSame(
			[
				['code' => 'besluit', 'label' => 'Besluit', 'uri' => 'https://example.test/besluit'],
				['code' => 'brief', 'label' => 'Schrijven', 'uri' => 'https://example.test/brief'],
			],
			$list->visible()
		);
	}

	/**
	 * The vocabulary's own keys are dropped, so the members answer as a list.
	 *
	 * @return void
	 */
	public function testAKeyedVocabularyAnswersAsAList(): void {
		$members = ['x' => self::member('brief', 'Brief'), 'y' => self::member('besluit', 'Besluit')];

		$this->assertSame(array_values($members), $this->curated($members, [])->visible());
	}

	/**
	 * When the choices cannot be read the members are offered in the vocabulary's order.
	 *
	 * @return void
	 */
	public function testUnreadableChoicesFallBackToTheVocabularyOrder(): void {
		$members = [self::member('brief', 'Brief'), self::member('besluit', 'Besluit')];

		$this->assertSame($members, $this->curated($members, new \RuntimeException('store down'))->visible());
	}
}
