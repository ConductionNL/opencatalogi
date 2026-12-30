<?php

/**
 * ValueListMerge test: choices applied to a list, the organisation's order, and the visible members.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\ValueList
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/tasks.md#task-1.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\ValueList;

use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use OCA\OpenCatalogi\Service\ValueList\ValueListMerge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The merge is real; the store is a double answering the choices.
 */
#[CoversClass(ValueListMerge::class)]
#[UsesClass(ValueListChoiceStore::class)]
class ValueListMergeTest extends TestCase {

	/**
	 * A choice with the given fields over a neutral base.
	 *
	 * @param array<string, mixed> $fields The fields that differ.
	 *
	 * @return array<string, mixed> The choice.
	 */
	private function choice(array $fields): array {
		return ($fields + ['order' => null, 'localLabel' => '', 'explanation' => '', 'hidden' => false, 'active' => true]);

	}//end choice()

	/**
	 * The list's own code, URI and label stay; a choice adds its label, explanation and flags.
	 *
	 * @return void
	 */
	public function testMergeAppliesAChoiceOverTheNormativeEntry(): void {
		$source = [['code' => 'a', 'uri' => 'u:a', 'label' => 'Alpha', 'status' => 'deprecated']];
		$choices = ['u:a' => $this->choice(fields: ['localLabel' => 'Own alpha', 'explanation' => 'Why', 'hidden' => true, 'order' => 3])];

		$merged = (new ValueListMerge())->merge(source: $source, choices: $choices);

		$this->assertSame(
			expected: [
				[
					'code' => 'a',
					'uri' => 'u:a',
					'sourceLabel' => 'Alpha',
					'label' => 'Own alpha',
					'explanation' => 'Why',
					'order' => 3,
					'hidden' => true,
					'active' => true,
					'status' => 'deprecated',
				],
			],
			actual: $merged
		);

	}//end testMergeAppliesAChoiceOverTheNormativeEntry()

	/**
	 * An entry without a choice keeps the source label, is not hidden, and is not active.
	 *
	 * @return void
	 */
	public function testMergeLeavesAnEntryWithoutAChoiceAsTheListHasIt(): void {
		$merged = (new ValueListMerge())->merge(source: [['code' => 'a', 'uri' => 'u:a', 'label' => 'Alpha']], choices: []);

		$this->assertSame(expected: 'Alpha', actual: $merged[0]['label']);
		$this->assertSame(expected: '', actual: $merged[0]['explanation']);
		$this->assertNull(actual: $merged[0]['order']);
		$this->assertFalse(condition: $merged[0]['hidden']);
		$this->assertFalse(condition: $merged[0]['active']);
		$this->assertSame(expected: 'active', actual: $merged[0]['status']);

	}//end testMergeLeavesAnEntryWithoutAChoiceAsTheListHasIt()

	/**
	 * An empty local label falls back to the source label.
	 *
	 * @return void
	 */
	public function testMergeFallsBackToTheSourceLabelWhenTheLocalLabelIsEmpty(): void {
		$merged = (new ValueListMerge())->merge(
			source: [['code' => 'a', 'uri' => 'u:a', 'label' => 'Alpha']],
			choices: ['u:a' => $this->choice(fields: ['explanation' => 'Only text'])]
		);

		$this->assertSame(expected: 'Alpha', actual: $merged[0]['label']);

	}//end testMergeFallsBackToTheSourceLabelWhenTheLocalLabelIsEmpty()

	/**
	 * Ordered entries come first, lowest first; the rest follow in the list's own order.
	 *
	 * @return void
	 */
	public function testMergeOrdersByChoiceThenBySourcePosition(): void {
		$source = [
			['code' => 'a', 'uri' => 'u:a', 'label' => 'A'],
			['code' => 'b', 'uri' => 'u:b', 'label' => 'B'],
			['code' => 'c', 'uri' => 'u:c', 'label' => 'C'],
			['code' => 'd', 'uri' => 'u:d', 'label' => 'D'],
		];
		$choices = [
			'u:c' => $this->choice(fields: ['order' => 1]),
			'u:d' => $this->choice(fields: ['order' => 2]),
		];

		$merged = (new ValueListMerge())->merge(source: $source, choices: $choices);

		$this->assertSame(expected: ['c', 'd', 'a', 'b'], actual: array_column($merged, 'code'));

	}//end testMergeOrdersByChoiceThenBySourcePosition()

	/**
	 * Entries with the same order keep the list's own order.
	 *
	 * @return void
	 */
	public function testMergeKeepsSourceOrderForEqualOrders(): void {
		$source = [
			['code' => 'a', 'uri' => 'u:a', 'label' => 'A'],
			['code' => 'b', 'uri' => 'u:b', 'label' => 'B'],
		];
		$choices = ['u:a' => $this->choice(fields: ['order' => 5]), 'u:b' => $this->choice(fields: ['order' => 5])];

		$merged = (new ValueListMerge())->merge(source: $source, choices: $choices);

		$this->assertSame(expected: ['a', 'b'], actual: array_column($merged, 'code'));

	}//end testMergeKeepsSourceOrderForEqualOrders()

	/**
	 * The visible members drop the hidden ones, use the own labels and follow the organisation's order.
	 *
	 * @return void
	 */
	public function testVisibleDropsHiddenMembersAndAnswersInTheOrganisationsOrder(): void {
		$members = [
			['code' => 'a', 'label' => 'A', 'uri' => 'u:a'],
			['code' => 'b', 'label' => 'B', 'uri' => 'u:b'],
			['code' => 'c', 'label' => 'C', 'uri' => 'u:c'],
		];
		$store = $this->createMock(originalClassName: ValueListChoiceStore::class);
		$store->expects($this->once())->method('forScheme')->with('informatiecategorieen')->willReturn(
			[
				'u:a' => $this->choice(fields: ['hidden' => true]),
				'u:c' => $this->choice(fields: ['order' => 1, 'localLabel' => 'Own C']),
			]
		);

		$visible = (new ValueListMerge())->visible(members: $members, store: $store, scheme: 'informatiecategorieen');

		$this->assertSame(
			expected: [
				['code' => 'c', 'label' => 'Own C', 'uri' => 'u:c'],
				['code' => 'b', 'label' => 'B', 'uri' => 'u:b'],
			],
			actual: $visible
		);

	}//end testVisibleDropsHiddenMembersAndAnswersInTheOrganisationsOrder()

	/**
	 * When the choices cannot be read the members answer in the list's own order, so a picker never empties.
	 *
	 * @return void
	 */
	public function testVisibleAnswersTheListUnchangedWhenTheChoicesCannotBeRead(): void {
		$members = [['code' => 'a', 'label' => 'A', 'uri' => 'u:a']];
		$store = $this->createMock(originalClassName: ValueListChoiceStore::class);
		$store->method('forScheme')->willThrowException(new RuntimeException('OpenRegister is not there'));

		$visible = (new ValueListMerge())->visible(members: $members, store: $store, scheme: 'informatiecategorieen');

		$this->assertSame(expected: $members, actual: $visible);

	}//end testVisibleAnswersTheListUnchangedWhenTheChoicesCannotBeRead()
}//end class
