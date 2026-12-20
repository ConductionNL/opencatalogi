<?php

/**
 * Tests for the items one harvest fetch collects and the batch it hands to OpenRegister.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use OCA\OpenCatalogi\Harvest\HarvestItems;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Harvest\HarvestItems
 */
class HarvestItemsTest extends TestCase {

	/**
	 * Items keyed by their external id, skips with their message, and the checkpoint all reach the batch.
	 *
	 * @return void
	 */
	public function testTheBatchCarriesItemsSkipsAndTheCheckpoint(): void {
		$items = new HarvestItems();
		$items->add(externalId: 'a', item: ['title' => 'A']);
		$items->addKeyed(item: ['identifier' => 'b', 'title' => 'B'], key: 'identifier');
		$items->skip(externalId: 'c', message: 'No title.');
		$items->checkpoint = 'page-3';

		$batch = $items->batch(complete: false);

		$this->assertSame(['a' => ['title' => 'A'], 'b' => ['identifier' => 'b', 'title' => 'B']], $batch->items);
		$this->assertFalse($batch->complete);
		$this->assertSame('page-3', $batch->checkpoint);
		$this->assertSame([['externalId' => 'c', 'message' => 'No title.']], $batch->errors);
		$this->assertTrue($items->batch(complete: true)->complete);
	}//end testTheBatchCarriesItemsSkipsAndTheCheckpoint()

	/**
	 * An item without a usable key is skipped with a message naming the key, never added.
	 *
	 * @return void
	 */
	public function testAnItemWithoutItsKeyIsSkipped(): void {
		$items = new HarvestItems();
		$items->addKeyed(item: ['title' => 'no id'], key: 'identifier');
		$items->addKeyed(item: ['identifier' => ''], key: 'identifier');
		$items->addKeyed(item: ['identifier' => 42], key: 'identifier');
		$items->addKeyed(item: 'not an item', key: 'identifier');

		$batch = $items->batch(complete: true);

		$this->assertSame([], $batch->items);
		$this->assertCount(4, $batch->errors);
		$this->assertSame(['externalId' => null, 'message' => 'An item without identifier was skipped.'], $batch->errors[0]);
		$this->assertNull($batch->checkpoint);
	}//end testAnItemWithoutItsKeyIsSkipped()

	/**
	 * A later item with the same external id replaces the earlier one.
	 *
	 * @return void
	 */
	public function testALaterItemWithTheSameIdReplacesTheEarlierOne(): void {
		$items = new HarvestItems();
		$items->add(externalId: 'a', item: ['v' => 1]);
		$items->addKeyed(item: ['id' => 'a', 'v' => 2], key: 'id');

		$this->assertSame(['a' => ['id' => 'a', 'v' => 2]], $items->batch(complete: true)->items);
	}//end testALaterItemWithTheSameIdReplacesTheEarlierOne()
}//end class
